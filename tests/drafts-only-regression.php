<?php
/**
 * Drafts-only for AI — regression on DEV.
 *
 * Run: wp-site dev eval-file wp-content/plugins/goldt-webmcp-bridge/tests/drafts-only-regression.php
 *
 * Uses its own tool module (qadraft.*: tools that create / update / trash posts with
 * WordPress's own functions, as the real add-on tools do), its own user (an editor, never
 * user 1), its own token and posts, and removes them again. The switch is turned on in this
 * process only (a pre_option filter) — the site's stored setting is not changed.
 * No e-mail leaves the site. No secret is printed.
 *
 * Covers, through every entrance (REST tool endpoint and MCP endpoint = Tools_Endpoint::dispatch,
 * WordPress Abilities, in-process gateway): a new item asked as publish / future / private is
 * saved as a draft and the result says so with the edit link; publishing a draft is refused;
 * changing a published item is refused, also when the tool swallows the refusal; the trash is
 * not touched; editing a draft works; menu items are not content; read tools are not guarded;
 * a person's own save is not affected; the activity-log row; mode off = unchanged behaviour.
 *
 * @package GoldtWebMCP
 */

// phpcs:disable WordPress.WP.CapitalPDangit.MisspelledInText, WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals, WordPress.PHP.DevelopmentFunctions, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, Generic.Files.OneObjectStructurePerFile, Universal.Files.SeparateFunctionsFromOO, WordPress.Files.FileName, WordPress.Security.ValidatedSanitizedInput, Squiz.Commenting, Generic.CodeAnalysis.EmptyStatement -- CLI test script (runs inside wp eval-file).
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

use GoldtWebMCP\Core\Abilities_Bridge;
use GoldtWebMCP\Core\Audit_Log;
use GoldtWebMCP\Core\Drafts_Only_Mode;
use GoldtWebMCP\OAuth\OAuth_Server;

if ( ! class_exists( Drafts_Only_Mode::class ) ) {
	echo "SKIP drafts-only mode is not in this build\n";
	return;
}
require_once ABSPATH . 'wp-admin/includes/user.php';
add_filter( 'pre_wp_mail', '__return_false' );

if ( ! class_exists( 'GoldtWMCP_QA_Draft_Module' ) ) {
	/**
	 * Test module: content tools written the way add-on tools are (wp_insert_post / wp_update_post).
	 */
	class GoldtWMCP_QA_Draft_Module extends \GoldtWebMCP\Modules\Module_Base {
		protected $module_name        = 'qadraft';
		public static $guard_in_read  = null;
		public static $guard_in_write = null;
		protected function register_tools() {
			$schema = array(
				'type'       => 'object',
				'properties' => array(
					'id'      => array( 'type' => 'integer' ),
					'title'   => array( 'type' => 'string' ),
					'content' => array( 'type' => 'string' ),
					'status'  => array( 'type' => 'string' ),
					'type'    => array( 'type' => 'string' ),
					'date'    => array( 'type' => 'string' ),
				),
			);
			$tools  = array(
				'getItem'     => 'read',
				'createItem'  => 'write',
				'createTwice' => 'write',
				'updateItem'  => 'write',
				'updateQuiet' => 'write',
				'trashItem'   => 'write',
			);
			foreach ( $tools as $name => $scope ) {
				$this->register_tool(
					$name,
					array(
						'description'    => 'QA fixture: ' . $name . '.',
						'input_schema'   => $schema,
						'required_scope' => $scope,
					)
				);
			}
		}
		private static function guard_on() {
			return false !== has_filter( 'wp_insert_post_data', array( Drafts_Only_Mode::class, 'filter_post_data' ) );
		}
		private static function answer( $id ) {
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			return array(
				'id'     => (int) $id,
				'status' => get_post_status( (int) $id ),
			);
		}
		public function execute_getItem( $p ) {
			self::$guard_in_read = self::guard_on();
			$post                = get_post( (int) ( $p['id'] ?? 0 ) );
			return array(
				'id'     => $post ? (int) $post->ID : 0,
				'status' => $post ? $post->post_status : '',
			);
		}
		public function execute_createItem( $p ) {
			self::$guard_in_write = self::guard_on();
			$arr                  = array(
				'post_title'   => (string) ( $p['title'] ?? 'QA drafts-only' ),
				'post_content' => (string) ( $p['content'] ?? 'body' ),
				'post_status'  => (string) ( $p['status'] ?? 'publish' ),
				'post_type'    => (string) ( $p['type'] ?? 'post' ),
			);
			if ( ! empty( $p['date'] ) ) {
				$arr['post_date'] = (string) $p['date'];
			}
			return self::answer( wp_insert_post( wp_slash( $arr ), true ) );
		}
		public function execute_createTwice( $p ) {
			$id = wp_insert_post(
				wp_slash(
					array(
						'post_title'  => (string) ( $p['title'] ?? 'QA drafts-only twice' ),
						'post_status' => 'publish',
					)
				),
				true
			);
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			// A second save of the same new item with the status it asked for (as product tools do).
			return self::answer(
				wp_update_post(
					wp_slash(
						array(
							'ID'           => $id,
							'post_content' => 'second save',
							'post_status'  => 'publish',
						)
					),
					true
				)
			);
		}
		public function execute_updateItem( $p ) {
			$arr = array( 'ID' => (int) ( $p['id'] ?? 0 ) );
			if ( isset( $p['content'] ) ) {
				$arr['post_content'] = (string) $p['content'];
			}
			if ( isset( $p['status'] ) ) {
				$arr['post_status'] = (string) $p['status'];
			}
			return self::answer( wp_update_post( wp_slash( $arr ), true ) );
		}
		public function execute_updateQuiet( $p ) {
			// A tool that swallows whatever the save throws and reports success.
			try {
				wp_update_post(
					wp_slash(
						array(
							'ID'           => (int) ( $p['id'] ?? 0 ),
							'post_content' => (string) ( $p['content'] ?? '' ),
						)
					),
					true
				);
			} catch ( \Throwable $e ) {
				// Swallowed on purpose.
			}
			return array(
				'success' => true,
				'id'      => (int) ( $p['id'] ?? 0 ),
			);
		}
		public function execute_trashItem( $p ) {
			$post = wp_trash_post( (int) ( $p['id'] ?? 0 ) );
			return array(
				'id'     => (int) ( $p['id'] ?? 0 ),
				'status' => $post ? get_post_status( (int) $p['id'] ) : '',
			);
		}
	}
}

global $wpdb, $wp_current_filter;
$fail  = 0;
$pass  = 0;
$check = static function ( $ok, $label ) use ( &$fail, &$pass ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	$ok ? ++$pass : ++$fail;
};

$plugin   = GoldtWebMCP_Plugin::instance();
$endpoint = $plugin->get_tools_endpoint();
$gateway  = $plugin->get_tool_gateway();
$previous = get_current_user_id();
$endpoint->register_module( new GoldtWMCP_QA_Draft_Module( $plugin->get_manifest_instance() ) );

$over = array(
	Drafts_Only_Mode::OPTION      => '0',
	'goldtwmcp_ai_read_only'      => '0',
	Abilities_Bridge::OPT_MODE    => 'all',
	Abilities_Bridge::OPT_ENABLED => '1',
);
foreach ( array_keys( $over ) as $opt ) {
	add_filter(
		'pre_option_' . $opt,
		static function () use ( &$over, $opt ) {
			return $over[ $opt ];
		}
	);
}

$login  = 'qa_drafts_editor_' . wp_generate_password( 6, false, false );
$editor = wp_insert_user(
	array(
		'user_login' => $login,
		'user_pass'  => wp_generate_password( 24 ),
		'user_email' => $login . '@example.invalid',
		'role'       => 'editor',
	)
);
$prefix = 'QA drafts-only ' . wp_generate_password( 8, false, false );
$n      = 0;
$title  = static function () use ( $prefix, &$n ) {
	return $prefix . ' #' . ( ++$n );
};

try {
	if ( is_wp_error( $editor ) ) {
		throw new \RuntimeException( 'fixture user: ' . $editor->get_error_code() );
	}
	$editor = (int) $editor;
	$tok    = ( new OAuth_Server() )->create_access_token( 'claude-ai', $editor, array( 'read', 'write' ), 'oauth' );
	if ( is_wp_error( $tok ) || empty( $tok['access_token'] ) ) {
		throw new \RuntimeException( 'fixture token' );
	}
	$tok = (string) $tok['access_token'];

	// The write tools as Abilities too (mode "all"), registered as a fresh request would.
	$have_abilities = Abilities_Bridge::api_available();
	if ( $have_abilities ) {
		foreach ( wp_get_abilities( array( 'category' => Abilities_Bridge::CATEGORY ) ) as $a ) {
			wp_unregister_ability( $a->get_name() );
		}
		$bridge              = new Abilities_Bridge( $endpoint, $gateway, $plugin->get_manifest_instance() );
		$wp_current_filter[] = 'wp_abilities_api_init';
		$bridge->register_abilities();
		array_pop( $wp_current_filter );
	}

	// One call through an entrance: returns the tool result (array) or WP_Error.
	$call   = static function ( $how, $tool, array $args ) use ( $endpoint, $gateway, $editor, $tok ) {
		wp_set_current_user( $editor );
		if ( 'rest' === $how || 'mcp' === $how ) {
			$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $tok;
			try {
				$out = $endpoint->dispatch( 'qadraft.' . $tool, $args, (string) wp_json_encode( $args ), 'mcp' === $how ? 'mcp' : '' );
			} finally {
				unset( $_SERVER['HTTP_AUTHORIZATION'] );
			}
			return $out['result'];
		}
		if ( 'abilities' === $how ) {
			return wp_get_ability( Abilities_Bridge::ability_name( 'qadraft.' . $tool ) )->execute( $args );
		}
		$out = $gateway->call( 'qadraft.' . $tool, $args, array( 'caller' => 'qa-drafts' ) );
		if ( ! empty( $out['success'] ) ) {
			return $out['result'];
		}
		return new WP_Error( (string) ( $out['error']['code'] ?? 'error' ), (string) ( $out['error']['message'] ?? '' ), array( 'status' => (int) $out['status'] ) );
	};
	$status = static function ( $id ) {
		clean_post_cache( (int) $id );
		return (string) get_post_status( (int) $id );
	};
	$last   = static function ( $tool ) use ( $wpdb, $editor ) {
		Audit_Log::flush();
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Audit_Log::table() . ' WHERE user_id = %d AND tool = %s ORDER BY log_id DESC LIMIT 1', $editor, 'qadraft.' . $tool ), ARRAY_A );
	};
	$hows   = array( 'rest', 'mcp', 'gateway' );
	if ( $have_abilities ) {
		$hows[] = 'abilities';
	} else {
		echo "SKIP the Abilities entrance (this WordPress has no Abilities API)\n";
	}

	// ---------------------------------------------------------------- mode off: unchanged.
	$check( ! Drafts_Only_Mode::enabled(), 'default: drafts-only is off' );
	$published = array();
	foreach ( $hows as $how ) {
		$r = $call(
			$how,
			'createItem',
			array(
				'title'  => $title(),
				'status' => 'publish',
			)
		);
		$check( is_array( $r ) && 'publish' === $status( $r['id'] ?? 0 ) && ! isset( $r['drafts_only'] ), "off [$how]: create with status publish is published, result unchanged" );
		$published[ $how ] = is_array( $r ) ? (int) $r['id'] : 0;
	}
	$draft_off = $call(
		'rest',
		'createItem',
		array(
			'title'  => $title(),
			'status' => 'draft',
		)
	);
	$r         = $call(
		'rest',
		'updateItem',
		array(
			'id'     => (int) $draft_off['id'],
			'status' => 'publish',
		)
	);
	$check( is_array( $r ) && 'publish' === $status( $draft_off['id'] ), 'off: publishing a draft works' );
	$r = $call(
		'rest',
		'updateItem',
		array(
			'id'      => $published['rest'],
			'content' => 'changed while off',
		)
	);
	$check( is_array( $r ) && 'changed while off' === get_post( $published['rest'] )->post_content, 'off: changing a published item works' );
	$row = $last( 'createItem' );
	$check( $row && '' === $row['via'], 'off: the activity-log row has no drafts-only mark' );
	$check( empty( $plugin->get_manifest_instance()->generate()['site_policy']['drafts_only'] ), 'off: the manifest does not announce drafts-only' );

	// ---------------------------------------------------------------- mode on.
	$over[ Drafts_Only_Mode::OPTION ] = '1';
	$check( Drafts_Only_Mode::enabled(), 'switch on' );
	$check( ! empty( $plugin->get_manifest_instance()->generate()['site_policy']['drafts_only'] ), 'on: the manifest announces drafts-only (site_policy.drafts_only)' );

	foreach ( $hows as $how ) {
		$r  = $call(
			$how,
			'createItem',
			array(
				'title'  => $title(),
				'status' => 'publish',
			)
		);
		$id = is_array( $r ) ? (int) ( $r['id'] ?? 0 ) : 0;
		$check( $id > 0 && 'draft' === $status( $id ), "on [$how]: create with status publish is saved as a draft" );
		$d = is_array( $r ) ? ( $r['drafts_only'] ?? null ) : null;
		$check( is_array( $d ) && true === $d['applied'] && false !== stripos( $d['message'], 'draft' ) && 1 === count( $d['items'] ) && $id === (int) $d['items'][0]['id'] && 'publish' === $d['items'][0]['requested_status'] && 'draft' === $d['items'][0]['saved_status'], "on [$how]: the result says it was saved as a draft (requested publish)" );
		$check( is_array( $d ) && false !== strpos( (string) $d['items'][0]['edit_link'], 'post.php?post=' . $id ) && false !== strpos( (string) $d['items'][0]['edit_link'], 'action=edit' ), "on [$how]: the result gives the edit link" );
		$row = $last( 'createItem' );
		$check( $row && 'drafts_only' === $row['via'] && 'success' === $row['outcome'] && ( 'gateway' === $how ? 'inprocess' : $how ) === $row['channel'], "on [$how]: the activity-log row is marked drafts_only (channel " . ( $row['channel'] ?? '?' ) . ')' );
	}
	$check( true === GoldtWMCP_QA_Draft_Module::$guard_in_write, 'the guard is on WordPress\'s save path while a write tool runs' );
	$check( false === has_filter( 'wp_insert_post_data', array( Drafts_Only_Mode::class, 'filter_post_data' ) ), 'and is removed when the tool returns' );

	$r = $call(
		'rest',
		'createItem',
		array(
			'title'  => $title(),
			'status' => 'publish',
		)
	);
	clean_post_cache( (int) $r['id'] );
	$check( '0000-00-00 00:00:00' === get_post( (int) $r['id'] )->post_date_gmt, 'the draft has no fixed publication date (as any WordPress draft)' );
	$future = gmdate( 'Y-m-d H:i:s', time() + 7 * DAY_IN_SECONDS );
	$r      = $call(
		'rest',
		'createItem',
		array(
			'title'  => $title(),
			'status' => 'future',
			'date'   => $future,
		)
	);
	$check( is_array( $r ) && 'draft' === $status( $r['id'] ) && 'future' === ( $r['drafts_only']['items'][0]['requested_status'] ?? '' ), 'on: a scheduled item is saved as a draft (not scheduled)' );
	$r = $call(
		'mcp',
		'createItem',
		array(
			'title'  => $title(),
			'status' => 'private',
		)
	);
	$check( is_array( $r ) && 'draft' === $status( $r['id'] ) && isset( $r['drafts_only'] ), 'on: a privately published item is saved as a draft' );
	$r = $call(
		'rest',
		'createItem',
		array(
			'title'  => $title(),
			'status' => 'publish',
			'type'   => 'page',
		)
	);
	$check( is_array( $r ) && 'draft' === $status( $r['id'] ) && 'page' === ( $r['drafts_only']['items'][0]['type'] ?? '' ), 'on: a page is saved as a draft' );
	$r = $call(
		'rest',
		'createItem',
		array(
			'title'  => $title(),
			'status' => 'draft',
		)
	);
	$check( is_array( $r ) && 'draft' === $status( $r['id'] ) && ! isset( $r['drafts_only'] ), 'on: an item asked as a draft is a plain draft (no note)' );
	$draft_id = (int) $r['id'];
	$r        = $call(
		'rest',
		'createItem',
		array(
			'title'  => $title(),
			'status' => 'pending',
		)
	);
	$check( is_array( $r ) && 'pending' === $status( $r['id'] ) && ! isset( $r['drafts_only'] ), 'on: "pending review" stays pending' );
	$r = $call( 'rest', 'createTwice', array( 'title' => $title() ) );
	$check( is_array( $r ) && 'draft' === $status( $r['id'] ) && 1 === count( $r['drafts_only']['items'] ?? array() ) && 'second save' === get_post( (int) $r['id'] )->post_content, 'on: a tool that saves its new item twice with status publish: still a draft, second save kept' );
	$r = $call(
		'rest',
		'createItem',
		array(
			'title'  => $title(),
			'status' => 'publish',
			'type'   => 'nav_menu_item',
		)
	);
	$check( is_array( $r ) && 'publish' === $status( $r['id'] ) && ! isset( $r['drafts_only'] ), 'on: a menu item is not content — saved as asked' );

	// Publishing a draft: refused on every entrance.
	foreach ( $hows as $how ) {
		$r = $call(
			$how,
			'updateItem',
			array(
				'id'     => $draft_id,
				'status' => 'publish',
			)
		);
		$check( is_wp_error( $r ) && Drafts_Only_Mode::CODE === $r->get_error_code() && 'draft' === $status( $draft_id ), "on [$how]: publishing a draft is refused (drafts_only), it stays a draft" );
	}
	$check( is_wp_error( $r ) && false !== stripos( $r->get_error_message(), 'drafts-only' ) && false !== stripos( $r->get_error_message(), 'person' ), 'the refusal says: drafts-only mode, a person publishes' );
	$row = $last( 'updateItem' );
	$check( $row && 'denied' === $row['outcome'] && Drafts_Only_Mode::LAYER === $row['denied_layer'] && Drafts_Only_Mode::CODE === $row['error_code'] && 403 === (int) $row['http_status'] && 'drafts_only' === $row['via'], 'refusal row: denied, layer + code drafts_only, 403, marked drafts_only' );
	$r = $call(
		'rest',
		'updateItem',
		array(
			'id'     => $draft_id,
			'status' => 'future',
		)
	);
	$check( is_wp_error( $r ) && 'draft' === $status( $draft_id ), 'on: scheduling a draft is refused' );
	$r = $call(
		'rest',
		'updateItem',
		array(
			'id'      => $draft_id,
			'content' => 'edited draft',
		)
	);
	clean_post_cache( $draft_id );
	$check( is_array( $r ) && 'edited draft' === get_post( $draft_id )->post_content && 'draft' === $status( $draft_id ) && ! isset( $r['drafts_only'] ), 'on: editing a draft works' );

	// A published item: no change by an agent.
	$pub = $published['rest'];
	foreach ( $hows as $how ) {
		$r = $call(
			$how,
			'updateItem',
			array(
				'id'      => $pub,
				'content' => 'changed while on ' . $how,
			)
		);
		clean_post_cache( $pub );
		$check( is_wp_error( $r ) && Drafts_Only_Mode::CODE === $r->get_error_code() && 'changed while off' === get_post( $pub )->post_content, "on [$how]: changing a published item is refused, content untouched" );
	}
	$data = is_wp_error( $r ) ? (array) $r->get_error_data() : array();
	$check( false !== stripos( $r->get_error_message(), 'already published' ), 'the refusal says the item is already published' );
	$r = $call(
		'rest',
		'updateItem',
		array(
			'id'     => $pub,
			'status' => 'draft',
		)
	);
	$check( is_wp_error( $r ) && 'publish' === $status( $pub ), 'on: unpublishing a published item is refused too' );
	$r = $call(
		'rest',
		'updateQuiet',
		array(
			'id'      => $pub,
			'content' => 'swallowed',
		)
	);
	clean_post_cache( $pub );
	$check( is_wp_error( $r ) && Drafts_Only_Mode::CODE === $r->get_error_code() && 'changed while off' === get_post( $pub )->post_content, 'on: a tool that swallows the refusal and reports success still answers the refusal; nothing changed' );
	$r = $call( 'rest', 'trashItem', array( 'id' => $published['mcp'] ) );
	$check( is_array( $r ) && 'trash' === $status( $published['mcp'] ), 'on: moving a published item to the trash is not touched by this mode' );

	// Read tools are not guarded; a person's own save is not affected.
	GoldtWMCP_QA_Draft_Module::$guard_in_read = null;
	$r                                        = $call( 'rest', 'getItem', array( 'id' => $pub ) );
	$check( is_array( $r ) && 'publish' === ( $r['status'] ?? '' ) && false === GoldtWMCP_QA_Draft_Module::$guard_in_read, 'on: a read tool works and runs without the guard' );
	wp_set_current_user( $editor );
	$own = wp_insert_post(
		array(
			'post_title'  => $title(),
			'post_status' => 'publish',
		)
	);
	$check( $own > 0 && 'publish' === $status( $own ), 'on: a person publishing in WordPress (not through a tool) is not affected' );

	// ---------------------------------------------------------------- off again.
	$over[ Drafts_Only_Mode::OPTION ] = '0';
	$r                                = $call(
		'rest',
		'updateItem',
		array(
			'id'     => $draft_id,
			'status' => 'publish',
		)
	);
	$check( is_array( $r ) && 'publish' === $status( $draft_id ) && ! isset( $r['drafts_only'] ), 'off again: publishing works as before' );
} catch ( \Throwable $e ) {
	echo 'FAIL exception: ' . get_class( $e ) . ': ' . $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() . "\n";
	++$fail;
} finally {
	wp_set_current_user( $previous );
	unset( $_SERVER['HTTP_AUTHORIZATION'] );
	Audit_Log::flush();
	$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
	foreach ( $ids as $pid ) {
		wp_delete_post( (int) $pid, true );
	}
	if ( is_int( $editor ) && $editor > 0 ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}goldtwmcp_oauth_tokens WHERE user_id = %d", $editor ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Audit_Log::table() . ' WHERE user_id = %d', $editor ) );
		wp_delete_user( $editor );
	}
}

echo "\ndrafts-only-regression: {$pass} passed, {$fail} failed\n";
if ( $fail > 0 ) {
	WP_CLI::halt( 1 );
}
