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
 * changing a publicly live item: default sub-setting = first call not executed (409
 * published_item_live, names acknowledge_live), second call with acknowledge_live = true is
 * executed and the activity-log row says so — also with the user's confirmation and under a
 * standing grant; changing the content of a SCHEDULED item needs the same acknowledgement
 * (409 published_item_live, reason scheduled_item_live) on every entrance, with the user's
 * confirmation and under a standing grant; UNPUBLISHING (published / scheduled → draft,
 * pending, private) and editing a private item run at once with no acknowledgement, on every
 * entrance, with the user's confirmation and under a standing grant; publishing / scheduling / re-scheduling
 * stays refused with the acknowledgement; sub-setting "refuse" = a live or scheduled item
 * cannot be changed, unpublishing still runs; also when the tool swallows the
 * refusal; the trash is not touched; editing a draft works; menu items are not content; read tools are not guarded;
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
use GoldtWebMCP\Core\Confirmation;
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
		public static $update_keys    = array();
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
			$this->register_tool(
				'updateGated',
				array(
					'description'    => 'QA fixture: updateGated (needs the user\'s confirmation).',
					'input_schema'   => $schema,
					'required_scope' => 'write',
					'confirmation'   => array(
						'risk'    => 'destructive',
						'summary' => 'QA: change item #{id}',
					),
				)
			);
			$tools = array(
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
		public function execute_updateGated( $p ) {
			return $this->execute_updateItem( $p );
		}
		public function execute_updateItem( $p ) {
			self::$update_keys = array_keys( (array) $p );
			$arr               = array( 'ID' => (int) ( $p['id'] ?? 0 ) );
			if ( isset( $p['content'] ) ) {
				$arr['post_content'] = (string) $p['content'];
			}
			if ( isset( $p['status'] ) ) {
				$arr['post_status'] = (string) $p['status'];
			}
			if ( ! empty( $p['date'] ) ) {
				$arr['post_date']     = (string) $p['date'];
				$arr['post_date_gmt'] = get_gmt_from_date( (string) $p['date'] );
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
	Drafts_Only_Mode::OPTION           => '0',
	Drafts_Only_Mode::OPTION_PUBLISHED => 'acknowledge',
	'goldtwmcp_ai_read_only'           => '0',
	Abilities_Bridge::OPT_MODE         => 'all',
	Abilities_Bridge::OPT_ENABLED      => '1',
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
	$reregister     = static function () use ( $have_abilities, $endpoint, $gateway, $plugin ) {
		global $wp_current_filter;
		if ( ! $have_abilities ) {
			return;
		}
		foreach ( wp_get_abilities( array( 'category' => Abilities_Bridge::CATEGORY ) ) as $a ) {
			wp_unregister_ability( $a->get_name() );
		}
		$bridge              = new Abilities_Bridge( $endpoint, $gateway, $plugin->get_manifest_instance() );
		$wp_current_filter[] = 'wp_abilities_api_init';
		$bridge->register_abilities();
		array_pop( $wp_current_filter );
	};
	$reregister();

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
	$policy = $plugin->get_manifest_instance()->generate()['site_policy'];
	$check( ! empty( $policy['drafts_only'] ), 'on: the manifest announces drafts-only (site_policy.drafts_only)' );
	$check( 'acknowledge' === ( $policy['drafts_only_published_items'] ?? '' ) && false !== strpos( (string) $policy['drafts_only_message'], Drafts_Only_Mode::ACK_PARAM ), 'on: the manifest says published items need acknowledge_live' );
	$reregister(); // As a fresh request with the mode on.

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

	// A published item, default sub-setting: warned first, changed only with acknowledge_live.
	$pub     = $published['rest'];
	$content = static function ( $id ) {
		clean_post_cache( (int) $id );
		return (string) get_post( (int) $id )->post_content;
	};
	$check( 'acknowledge' === Drafts_Only_Mode::published_policy(), 'default sub-setting: published items are allowed with the acknowledgement' );
	$check( 'acknowledge_live' === Drafts_Only_Mode::ACK_PARAM && 'published_item_live' === Drafts_Only_Mode::CODE_LIVE, 'the argument is acknowledge_live, the code is published_item_live' );
	$expect = 'changed while off';
	foreach ( $hows as $how ) {
		$r = $call(
			$how,
			'updateItem',
			array(
				'id'      => $pub,
				'content' => 'live change ' . $how,
			)
		);
		$check( is_wp_error( $r ) && Drafts_Only_Mode::CODE_LIVE === $r->get_error_code() && $expect === $content( $pub ), "on [$how]: first call on a published item is NOT executed (published_item_live), content untouched" );
		$check( is_wp_error( $r ) && false !== strpos( $r->get_error_message(), '"acknowledge_live": true' ) && false !== stripos( $r->get_error_message(), 'immediately' ) && false !== stripos( $r->get_error_message(), 'already published' ), "on [$how]: the notice says the item is live, the change shows immediately, and names \"acknowledge_live\": true" );
		$row = $last( 'updateItem' );
		$check( $row && 'denied' === $row['outcome'] && Drafts_Only_Mode::LAYER === $row['denied_layer'] && Drafts_Only_Mode::CODE_LIVE === $row['error_code'] && 409 === (int) $row['http_status'] && 'drafts_only' === $row['via'], "on [$how]: first-call row: denied, layer drafts_only, code published_item_live, 409" );

		GoldtWMCP_QA_Draft_Module::$update_keys = array();
		$r                                      = $call(
			$how,
			'updateItem',
			array(
				'id'               => $pub,
				'content'          => 'live change ' . $how,
				'acknowledge_live' => true,
			)
		);
		$expect                                 = 'live change ' . $how;
		$check( is_array( $r ) && $expect === $content( $pub ) && 'publish' === $status( $pub ), "on [$how]: second call with acknowledge_live = true is executed, the item stays published" );
		$l = is_array( $r ) ? ( $r['drafts_only']['live_changed'] ?? null ) : null;
		$check( is_array( $l ) && true === $l['acknowledged'] && (int) ( $l['items'][0]['id'] ?? 0 ) === $pub && false !== stripos( $l['message'], 'live' ) && false === $r['drafts_only']['applied'], "on [$how]: the result says a published item was changed on the live site" );
		$check( ! in_array( 'acknowledge_live', GoldtWMCP_QA_Draft_Module::$update_keys, true ) && in_array( 'content', GoldtWMCP_QA_Draft_Module::$update_keys, true ), "on [$how]: the tool itself does not receive acknowledge_live" );
		$row = $last( 'updateItem' );
		$check( $row && 'success' === $row['outcome'] && 'drafts_live_ack' === $row['via'] && false !== strpos( (string) $row['args_summary'], 'acknowledge_live' ), "on [$how]: the row records that the agent proceeded on a live item (via drafts_live_ack, argument logged)" );
	}
	$data = array();
	$r    = $call(
		'rest',
		'updateItem',
		array(
			'id'      => $pub,
			'content' => 'x',
		)
	);
	$data = is_wp_error( $r ) ? (array) $r->get_error_data() : array();
	$check( 409 === (int) ( $data['status'] ?? 0 ) && 'acknowledge_live' === ( $data['acknowledge']['parameter'] ?? '' ) && true === ( $data['acknowledge']['value'] ?? null ) && (int) ( $data['item']['id'] ?? 0 ) === $pub, 'the first answer is machine-readable: status 409, acknowledge.parameter, the item' );
	foreach ( array( 'true', 1, '1' ) as $loose ) {
		$check( Drafts_Only_Mode::acknowledged( array( 'acknowledge_live' => $loose ) ), 'acknowledge_live as ' . var_export( $loose, true ) . ' counts' );
	}
	foreach ( array( false, 'false', 0, 'yes', null, array() ) as $no ) {
		$check( ! Drafts_Only_Mode::acknowledged( array( 'acknowledge_live' => $no ) ), 'acknowledge_live as ' . wp_json_encode( $no ) . ' does not count' );
	}
	$r = $call(
		'rest',
		'updateItem',
		array(
			'id'      => $pub,
			'content' => 'confirm is not it',
			'confirm' => true,
			'force'   => true,
		)
	);
	$check( is_wp_error( $r ) && Drafts_Only_Mode::CODE_LIVE === $r->get_error_code() && $expect === $content( $pub ), 'confirm: true / force: true are NOT the acknowledgement' );

	// The acknowledgement never publishes, schedules or widens.
	$r = $call(
		'rest',
		'updateItem',
		array(
			'id'               => $draft_id,
			'status'           => 'publish',
			'acknowledge_live' => true,
		)
	);
	$check( is_wp_error( $r ) && Drafts_Only_Mode::CODE === $r->get_error_code() && 'draft' === $status( $draft_id ), 'acknowledge_live does not publish a draft (still refused, drafts_only)' );
	$r = $call(
		'rest',
		'updateItem',
		array(
			'id'               => $draft_id,
			'status'           => 'future',
			'date'             => $future,
			'acknowledge_live' => true,
		)
	);
	$check( is_wp_error( $r ) && Drafts_Only_Mode::CODE === $r->get_error_code() && 'draft' === $status( $draft_id ), 'acknowledge_live does not schedule a draft' );
	$r = $call(
		'rest',
		'createItem',
		array(
			'title'            => $title(),
			'status'           => 'publish',
			'acknowledge_live' => true,
		)
	);
	$check( is_array( $r ) && 'draft' === $status( $r['id'] ) && ! empty( $r['drafts_only']['applied'] ) && ! isset( $r['drafts_only']['live_changed'] ), 'acknowledge_live on a new item: still saved as a draft' );
	wp_set_current_user( $editor );
	$private   = (int) wp_insert_post(
		array(
			'post_title'  => $title(),
			'post_status' => 'private',
		)
	);
	$scheduled = (int) wp_insert_post(
		array(
			'post_title'    => $title(),
			'post_status'   => 'future',
			'post_date'     => get_date_from_gmt( $future ),
			'post_date_gmt' => $future,
		)
	);
	$check( 'private' === $status( $private ) && 'future' === $status( $scheduled ), 'fixtures: a private and a scheduled item made by a person' );
	$r = $call(
		'rest',
		'updateItem',
		array(
			'id'               => $private,
			'status'           => 'publish',
			'acknowledge_live' => true,
		)
	);
	$check( is_wp_error( $r ) && Drafts_Only_Mode::CODE === $r->get_error_code() && 'private' === $status( $private ), 'acknowledge_live does not make a private item public' );
	$r   = $call(
		'rest',
		'updateItem',
		array(
			'id'      => $private,
			'content' => 'private edited',
		)
	);
	$row = $last( 'updateItem' );
	$check( is_array( $r ) && 'private edited' === $content( $private ) && 'private' === $status( $private ) && ! isset( $r['drafts_only'] ) && $row && 'success' === $row['outcome'] && '' === $row['via'], 'a private item (not public): its text is changed at once, NO acknowledgement, no note; it stays private' );
	$r = $call(
		'rest',
		'updateItem',
		array(
			'id'               => $scheduled,
			'status'           => 'publish',
			'date'             => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ),
			'acknowledge_live' => true,
		)
	);
	$check( is_wp_error( $r ) && Drafts_Only_Mode::CODE === $r->get_error_code() && 'future' === $status( $scheduled ), 'acknowledge_live does not publish a scheduled item now' );
	$r = $call(
		'rest',
		'updateItem',
		array(
			'id'               => $scheduled,
			'date'             => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', time() + 2 * DAY_IN_SECONDS ) ),
			'acknowledge_live' => true,
		)
	);
	clean_post_cache( $scheduled );
	$check( is_wp_error( $r ) && Drafts_Only_Mode::CODE === $r->get_error_code() && get_post( $scheduled )->post_date_gmt === $future, 'acknowledge_live does not move the date of a scheduled item' );
	// A scheduled item goes public by itself at its date: a change to its content waits for
	// the same acknowledgement as a change to a live item, on every entrance.
	$sched_expect = $content( $scheduled );
	foreach ( $hows as $how ) {
		$r = $call(
			$how,
			'updateItem',
			array(
				'id'      => $scheduled,
				'content' => 'scheduled edited ' . $how,
			)
		);
		$check( is_wp_error( $r ) && Drafts_Only_Mode::CODE_LIVE === $r->get_error_code() && $sched_expect === $content( $scheduled ) && 'future' === $status( $scheduled ), "scheduled [$how]: first call on a scheduled item is NOT executed (409 published_item_live), content untouched" );
		$data = is_wp_error( $r ) ? (array) $r->get_error_data() : array();
		$check( ! in_array( $how, array( 'rest', 'mcp' ), true ) || ( 409 === (int) ( $data['status'] ?? 0 ) && Drafts_Only_Mode::REASON_SCHEDULED_LIVE === ( $data['reason'] ?? '' ) && 'acknowledge_live' === ( $data['acknowledge']['parameter'] ?? '' ) && (int) ( $data['item']['id'] ?? 0 ) === $scheduled ), "scheduled [$how]: machine-readable: 409, reason scheduled_item_live, acknowledge.parameter, the item" );
		$check( is_wp_error( $r ) && false !== strpos( $r->get_error_message(), '"acknowledge_live": true' ) && false !== stripos( $r->get_error_message(), 'scheduled' ) && false !== stripos( $r->get_error_message(), 'by itself' ) && false === stripos( $r->get_error_message(), 'already published' ), "scheduled [$how]: the notice says the item is scheduled and goes public by itself, and names \"acknowledge_live\": true" );
		$row = $last( 'updateItem' );
		$check( $row && 'denied' === $row['outcome'] && Drafts_Only_Mode::LAYER === $row['denied_layer'] && Drafts_Only_Mode::CODE_LIVE === $row['error_code'] && 409 === (int) $row['http_status'] && 'drafts_only' === $row['via'], "scheduled [$how]: first-call row: denied, layer drafts_only, 409" );
		$r            = $call(
			$how,
			'updateItem',
			array(
				'id'               => $scheduled,
				'content'          => 'scheduled edited ' . $how,
				'acknowledge_live' => true,
			)
		);
		$sched_expect = 'scheduled edited ' . $how;
		clean_post_cache( $scheduled );
		$check( is_array( $r ) && $sched_expect === $content( $scheduled ) && 'future' === $status( $scheduled ) && get_post( $scheduled )->post_date_gmt === $future, "scheduled [$how]: second call with acknowledge_live = true is executed; still scheduled, same date" );
		$l = is_array( $r ) ? ( $r['drafts_only']['live_changed'] ?? null ) : null;
		$check( is_array( $l ) && true === $l['acknowledged'] && (int) ( $l['items'][0]['id'] ?? 0 ) === $scheduled && 'future' === ( $l['items'][0]['status'] ?? '' ) && false !== stripos( $l['message'], 'scheduled' ) && false === stripos( $l['message'], 'visible to visitors now' ) && false === $r['drafts_only']['applied'], "scheduled [$how]: the result says a scheduled item was changed (not 'live now')" );
		$row = $last( 'updateItem' );
		$check( $row && 'success' === $row['outcome'] && 'drafts_live_ack' === $row['via'] && false !== strpos( (string) $row['args_summary'], 'acknowledge_live' ), "scheduled [$how]: the row records that the agent proceeded with the acknowledgement" );
	}
	$r = $call(
		'rest',
		'updateItem',
		array(
			'id'      => $scheduled,
			'content' => 'x',
			'confirm' => true,
			'force'   => true,
		)
	);
	$check( is_wp_error( $r ) && Drafts_Only_Mode::CODE_LIVE === $r->get_error_code() && $sched_expect === $content( $scheduled ), 'scheduled: confirm: true / force: true are NOT the acknowledgement' );
	$r = $call(
		'rest',
		'updateItem',
		array(
			'id'     => $private,
			'status' => 'future',
			'date'   => get_date_from_gmt( $future ),
		)
	);
	$check( is_wp_error( $r ) && Drafts_Only_Mode::CODE === $r->get_error_code() && 'private' === $status( $private ), 'scheduling a private item is refused' );
	$r = $call(
		'rest',
		'updateItem',
		array(
			'id'               => $pub,
			'status'           => 'future',
			'date'             => get_date_from_gmt( $future ),
			'acknowledge_live' => true,
		)
	);
	$check( is_wp_error( $r ) && Drafts_Only_Mode::CODE === $r->get_error_code() && 'publish' === $status( $pub ), 'acknowledge_live does not re-schedule a published item' );
	// Unpublishing: runs at once on every entrance — no acknowledgement, no warning step.
	$person = static function ( $st, array $extra = array() ) use ( $editor, $title ) {
		wp_set_current_user( $editor );
		return (int) wp_insert_post(
			array_merge(
				array(
					'post_title'   => $title(),
					'post_status'  => $st,
					'post_content' => 'by a person',
				),
				$extra
			)
		);
	};
	$sched  = array(
		'post_date'     => get_date_from_gmt( $future ),
		'post_date_gmt' => $future,
	);
	foreach ( $hows as $how ) {
		$live = $person( 'publish' );
		$r    = $call(
			$how,
			'updateItem',
			array(
				'id'     => $live,
				'status' => 'draft',
			)
		);
		$check( 'draft' === $status( $live ) && is_array( $r ), "on [$how]: unpublishing (published → draft) runs on the FIRST call, no acknowledge_live" );
		$u = is_array( $r ) ? ( $r['drafts_only']['unpublished'] ?? null ) : null;
		$check( is_array( $u ) && (int) ( $u['items'][0]['id'] ?? 0 ) === $live && 'publish' === ( $u['items'][0]['from_status'] ?? '' ) && 'draft' === ( $u['items'][0]['status'] ?? '' ) && false !== stripos( $u['message'], 'no longer public' ) && false === $r['drafts_only']['applied'] && ! isset( $r['drafts_only']['live_changed'] ), "on [$how]: the result says plainly that the item is no longer public" );
		$row = $last( 'updateItem' );
		$check( $row && 'success' === $row['outcome'] && 'drafts_unpub' === $row['via'] && 200 === (int) $row['http_status'], "on [$how]: the row records the unpublishing (success, via drafts_unpub)" );
	}
	foreach ( array( 'pending', 'private' ) as $to ) {
		$live = $person( 'publish' );
		$r    = $call(
			'rest',
			'updateItem',
			array(
				'id'      => $live,
				'status'  => $to,
				'content' => 'changed while leaving',
			)
		);
		$check( is_array( $r ) && $to === $status( $live ) && 'changed while leaving' === $content( $live ) && isset( $r['drafts_only']['unpublished'] ), "unpublishing published → $to (with a text change in the same call) runs at once" );
	}
	foreach ( array( 'draft', 'pending', 'private' ) as $to ) {
		$soon = $person( 'future', $sched );
		$r    = $call(
			'rest',
			'updateItem',
			array(
				'id'     => $soon,
				'status' => $to,
			)
		);
		$check( is_array( $r ) && $to === $status( $soon ) && 'future' === ( $r['drafts_only']['unpublished']['items'][0]['from_status'] ?? '' ), "cancelling a scheduled publication (scheduled → $to) runs at once" );
	}
	$quiet = $person( 'private' );
	$r     = $call(
		'rest',
		'updateItem',
		array(
			'id'     => $quiet,
			'status' => 'draft',
		)
	);
	$check( is_array( $r ) && 'draft' === $status( $quiet ) && ! isset( $r['drafts_only'] ), 'private → draft: was never public — runs, no note' );
	$r = $call(
		'rest',
		'updateItem',
		array(
			'id'     => $quiet,
			'status' => 'private',
		)
	);
	$check( is_wp_error( $r ) && Drafts_Only_Mode::CODE === $r->get_error_code() && 'draft' === $status( $quiet ), 'draft → private is publishing (privately): refused' );
	$live = $person( 'publish' );
	$r    = $call(
		'rest',
		'updateItem',
		array(
			'id'               => $live,
			'status'           => 'draft',
			'acknowledge_live' => true,
		)
	);
	$row  = $last( 'updateItem' );
	$check( is_array( $r ) && 'draft' === $status( $live ) && ! isset( $r['drafts_only']['live_changed'] ) && $row && 'drafts_unpub' === $row['via'], 'unpublishing with a needless acknowledge_live: runs, recorded as unpublishing (not as a live change)' );
	$r   = $call(
		'rest',
		'updateItem',
		array(
			'id'               => $draft_id,
			'content'          => 'edited draft 2',
			'acknowledge_live' => true,
		)
	);
	$row = $last( 'updateItem' );
	$check( is_array( $r ) && ! isset( $r['drafts_only'] ) && $row && '' === $row['via'], 'acknowledge_live on a draft changes nothing: no note, no mark in the row' );
	$r = $call(
		'rest',
		'updateQuiet',
		array(
			'id'      => $pub,
			'content' => 'swallowed',
		)
	);
	$check( is_wp_error( $r ) && Drafts_Only_Mode::CODE_LIVE === $r->get_error_code() && $expect === $content( $pub ), 'on: a tool that swallows the notice and reports success still answers published_item_live; nothing changed' );

	// What agents are told: the argument is listed on write tools, only while it is in use.
	$defs = $endpoint->get_all_tools();
	$mcp  = \GoldtWebMCP\MCP\Mcp_Server::tool_definition( 'qadraft.updateItem', $defs['qadraft.updateItem'] );
	$check( 'boolean' === ( $mcp['inputSchema']['properties']['acknowledge_live']['type'] ?? '' ), 'MCP tools/list: a write tool lists the optional acknowledge_live argument' );
	$mcp = \GoldtWebMCP\MCP\Mcp_Server::tool_definition( 'qadraft.getItem', $defs['qadraft.getItem'] );
	$check( ! isset( $mcp['inputSchema']['properties']['acknowledge_live'] ), 'MCP tools/list: a read tool does not' );
	if ( $have_abilities ) {
		$in = wp_get_ability( Abilities_Bridge::ability_name( 'qadraft.updateItem' ) )->get_input_schema();
		$check( isset( $in['properties']['acknowledge_live'] ), 'WordPress Abilities: the write tool lists acknowledge_live' );
	}

	// With the user's confirmation: the acknowledgement is in addition, never instead.
	$gated                   = static function ( array $args ) use ( $call, $editor, $content ) {
		$r      = $call( 'rest', 'updateGated', $args );
		$before = $content( (int) $args['id'] );
		if ( ! is_array( $r ) || 'pending_confirmation' !== ( $r['status'] ?? '' ) ) {
			return array( $r, null, $before );
		}
		$id = (string) ( $r['confirmation']['id'] ?? ( $r['confirmation_id'] ?? '' ) );
		wp_set_current_user( $editor );
		return array( $r, Confirmation::confirm( $id ), $before );
	};
	list( $r, $c, $waiting ) = $gated(
		array(
			'id'      => $pub,
			'content' => 'gated no ack',
		)
	);
	$check( is_array( $r ) && 'pending_confirmation' === ( $r['status'] ?? '' ) && $expect === $waiting, 'gated tool, no acknowledgement: it waits for the user (nothing changed)' );
	$res = is_array( $c ) ? ( $c['result'] ?? null ) : null;
	$check( is_array( $c ) && empty( $c['ok'] ) && $expect === $content( $pub ) && false !== strpos( wp_json_encode( $res ), Drafts_Only_Mode::CODE_LIVE ), 'the user confirmed, no acknowledgement: still NOT executed (published_item_live) — the user\'s confirmation does not replace it' );
	list( $r, $c, $waiting ) = $gated(
		array(
			'id'               => $pub,
			'content'          => 'gated with ack',
			'acknowledge_live' => true,
		)
	);
	$check( is_array( $r ) && 'pending_confirmation' === ( $r['status'] ?? '' ) && $expect === $waiting, 'gated tool WITH acknowledge_live: it still waits for the user\'s confirmation (the acknowledgement does not replace it)' );
	$check( is_array( $c ) && ! empty( $c['ok'] ) && 'gated with ack' === $content( $pub ), 'the user confirmed + the acknowledgement: executed' );
	Audit_Log::flush();
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Audit_Log::table() . " WHERE user_id = %d AND tool = 'qadraft.updateGated' AND outcome = 'success' ORDER BY log_id DESC LIMIT 1", $editor ), ARRAY_A );
	$check( $row && 'confirmed+live_ack' === $row['via'] && '' !== $row['confirmation_id'], 'row of the confirmed run: via confirmed+live_ack (' . ( $row['via'] ?? '?' ) . ')' );
	$expect                  = 'gated with ack';
	$live                    = $person( 'publish' );
	list( $r, $c, $waiting ) = $gated(
		array(
			'id'     => $live,
			'status' => 'draft',
		)
	);
	$check( is_array( $r ) && 'pending_confirmation' === ( $r['status'] ?? '' ), 'gated tool, unpublishing: the user\'s confirmation is still asked (that flow is untouched)' );
	$check( is_array( $c ) && ! empty( $c['ok'] ) && 'draft' === $status( $live ), 'the user confirmed: unpublished — no acknowledge_live needed' );
	Audit_Log::flush();
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Audit_Log::table() . " WHERE user_id = %d AND tool = 'qadraft.updateGated' AND outcome = 'success' ORDER BY log_id DESC LIMIT 1", $editor ), ARRAY_A );
	$check( $row && 'confirmed+unpub' === $row['via'], 'row of the confirmed unpublishing: via confirmed+unpub (' . ( $row['via'] ?? '?' ) . ')' );
	// The same for a scheduled item.
	list( $r, $c, $waiting ) = $gated(
		array(
			'id'      => $scheduled,
			'content' => 'scheduled gated no ack',
		)
	);
	$res                     = is_array( $c ) ? ( $c['result'] ?? null ) : null;
	$check( is_array( $r ) && 'pending_confirmation' === ( $r['status'] ?? '' ) && is_array( $c ) && empty( $c['ok'] ) && $sched_expect === $content( $scheduled ) && false !== strpos( wp_json_encode( $res ), Drafts_Only_Mode::CODE_LIVE ), 'scheduled: the user confirmed, no acknowledgement: still NOT executed — the user\'s confirmation does not replace it' );
	list( $r, $c, $waiting ) = $gated(
		array(
			'id'               => $scheduled,
			'content'          => 'scheduled gated with ack',
			'acknowledge_live' => true,
		)
	);
	$check( is_array( $r ) && 'pending_confirmation' === ( $r['status'] ?? '' ) && $sched_expect === $waiting && is_array( $c ) && ! empty( $c['ok'] ) && 'scheduled gated with ack' === $content( $scheduled ) && 'future' === $status( $scheduled ), 'scheduled: gated tool WITH acknowledge_live waits for the user, then runs; still scheduled' );

	// A standing grant (the user let this app run the tool without asking): the call runs
	// inside the confirmation gate — the drafts-only guard is there too.
	add_filter(
		'user_has_cap',
		static function ( $caps, $_c, $_a, $user ) use ( $editor ) {
			if ( $user instanceof WP_User && (int) $user->ID === $editor ) {
				$caps[ \GoldtWebMCP\Core\Grant_Policy::CAPABILITY ] = true;
			}
			return $caps;
		},
		10,
		4
	);
	wp_set_current_user( $editor );
	$r  = $call(
		'rest',
		'updateGated',
		array(
			'id'               => $pub,
			'content'          => 'grant setup',
			'acknowledge_live' => true,
		)
	);
	$id = is_array( $r ) ? (string) ( $r['confirmation']['id'] ?? ( $r['confirmation_id'] ?? '' ) ) : '';
	wp_set_current_user( $editor );
	$c       = '' !== $id ? Confirmation::confirm( $id, true ) : null;
	$expect  = 'grant setup' === $content( $pub ) ? 'grant setup' : $expect;
	$r       = $call(
		'rest',
		'updateGated',
		array(
			'id'      => $pub,
			'content' => 'under grant no ack',
		)
	);
	$granted = ! ( is_array( $r ) && 'pending_confirmation' === ( $r['status'] ?? '' ) );
	if ( ! $granted ) {
		echo "SKIP standing grant: this user / site does not get a grant here (the call waited for the user again)\n";
	} else {
		$check( is_wp_error( $r ) && Drafts_Only_Mode::CODE_LIVE === $r->get_error_code() && $expect === $content( $pub ), 'standing grant, no acknowledgement: NOT executed (published_item_live) — the guard covers a granted call' );
		$r = $call(
			'rest',
			'createItem',
			array(
				'title'  => $title(),
				'status' => 'publish',
			)
		);
		$r = $call(
			'rest',
			'updateGated',
			array(
				'id'      => $draft_id,
				'status'  => 'publish',
				'content' => 'grant publish',
			)
		);
		$check( is_wp_error( $r ) && Drafts_Only_Mode::CODE === $r->get_error_code() && 'draft' === $status( $draft_id ), 'standing grant: publishing a draft is refused too' );
		$r = $call(
			'rest',
			'updateGated',
			array(
				'id'               => $pub,
				'content'          => 'under grant with ack',
				'acknowledge_live' => true,
			)
		);
		$check( is_array( $r ) && 'under grant with ack' === $content( $pub ), 'standing grant + acknowledge_live: executed' );
		$expect = $content( $pub );
		$live   = $person( 'publish' );
		$r      = $call(
			'rest',
			'updateGated',
			array(
				'id'     => $live,
				'status' => 'draft',
			)
		);
		$check( is_array( $r ) && 'draft' === $status( $live ) && isset( $r['drafts_only']['unpublished'] ), 'standing grant: unpublishing runs at once, no acknowledge_live' );
		$r = $call(
			'rest',
			'updateGated',
			array(
				'id'      => $scheduled,
				'content' => 'scheduled under grant',
			)
		);
		$check( is_wp_error( $r ) && Drafts_Only_Mode::CODE_LIVE === $r->get_error_code() && 'scheduled under grant' !== $content( $scheduled ) && 'future' === $status( $scheduled ), 'standing grant, no acknowledgement: editing a scheduled item is NOT executed (published_item_live) — the guard covers a granted call' );
		$r = $call(
			'rest',
			'updateGated',
			array(
				'id'               => $scheduled,
				'content'          => 'scheduled under grant',
				'acknowledge_live' => true,
			)
		);
		$check( is_array( $r ) && 'scheduled under grant' === $content( $scheduled ) && 'future' === $status( $scheduled ), 'standing grant + acknowledge_live: the scheduled item is changed, still scheduled' );
	}

	// Sub-setting "refuse": the stricter, earlier behaviour.
	$over[ Drafts_Only_Mode::OPTION_PUBLISHED ] = 'refuse';
	$check( 'refuse' === Drafts_Only_Mode::published_policy(), 'sub-setting: refuse' );
	$check( 'refuse' === ( $plugin->get_manifest_instance()->generate()['site_policy']['drafts_only_published_items'] ?? '' ), 'refuse: the manifest says so' );
	foreach ( $hows as $how ) {
		$r = $call(
			$how,
			'updateItem',
			array(
				'id'               => $pub,
				'content'          => 'changed while refuse ' . $how,
				'acknowledge_live' => true,
			)
		);
		$check( is_wp_error( $r ) && Drafts_Only_Mode::CODE === $r->get_error_code() && $expect === $content( $pub ), "refuse [$how]: changing a published item is refused (drafts_only) even with acknowledge_live" );
	}
	$check( false !== stripos( $r->get_error_message(), 'already published' ) && false === strpos( $r->get_error_message(), 'acknowledge_live' ), 'refuse: the refusal says the item is already published and offers no argument' );
	$row = $last( 'updateItem' );
	$check( $row && 'denied' === $row['outcome'] && Drafts_Only_Mode::CODE === $row['error_code'] && 403 === (int) $row['http_status'], 'refuse: row denied, drafts_only, 403' );
	foreach ( $hows as $how ) {
		$live = $person( 'publish' );
		$r    = $call(
			$how,
			'updateItem',
			array(
				'id'     => $live,
				'status' => 'draft',
			)
		);
		$check( is_array( $r ) && 'draft' === $status( $live ) && isset( $r['drafts_only']['unpublished'] ), "refuse [$how]: unpublishing is still allowed (it only reduces what visitors see)" );
	}
	$soon = $person( 'future', $sched );
	$r    = $call(
		'rest',
		'updateItem',
		array(
			'id'      => $soon,
			'content' => 'scheduled while refuse',
		)
	);
	$check( is_wp_error( $r ) && Drafts_Only_Mode::CODE === $r->get_error_code() && 'by a person' === $content( $soon ) && false !== stripos( $r->get_error_message(), 'scheduled' ), 'refuse: changing a scheduled item is refused (its text would go public with no person looking)' );
	$r = $call(
		'rest',
		'updateItem',
		array(
			'id'     => $soon,
			'status' => 'draft',
		)
	);
	$check( is_array( $r ) && 'draft' === $status( $soon ), 'refuse: cancelling a scheduled publication is allowed' );
	$r = $call(
		'rest',
		'updateItem',
		array(
			'id'      => $private,
			'content' => 'private while refuse',
		)
	);
	$check( is_array( $r ) && 'private while refuse' === $content( $private ), 'refuse: a private item (never public) can still be edited' );
	$r = $call(
		'rest',
		'updateItem',
		array(
			'id'     => $draft_id,
			'status' => 'publish',
		)
	);
	$check( is_wp_error( $r ) && 'draft' === $status( $draft_id ), 'refuse: publishing a draft is refused as always' );
	$mcp = \GoldtWebMCP\MCP\Mcp_Server::tool_definition( 'qadraft.updateItem', $defs['qadraft.updateItem'] );
	$check( ! isset( $mcp['inputSchema']['properties']['acknowledge_live'] ), 'refuse: acknowledge_live is not listed' );
	$r = $call(
		'rest',
		'updateQuiet',
		array(
			'id'      => $pub,
			'content' => 'swallowed',
		)
	);
	$check( is_wp_error( $r ) && Drafts_Only_Mode::CODE === $r->get_error_code() && $expect === $content( $pub ), 'refuse: a tool that swallows the refusal and reports success still answers the refusal; nothing changed' );
	add_filter( 'goldtwmcp_drafts_only_published', '__return_empty_string' );
	$check( 'acknowledge' === Drafts_Only_Mode::published_policy(), 'an unknown value from the filter falls back to the default' );
	remove_filter( 'goldtwmcp_drafts_only_published', '__return_empty_string' );
	$over[ Drafts_Only_Mode::OPTION_PUBLISHED ] = 'acknowledge';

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
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}goldtwmcp_pending_actions WHERE user_id = %d", $editor ) );
		foreach ( array( 'goldtwmcp_autonomy_grants', 'goldtwmcp_confirmation_log' ) as $t ) {
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . $t ) ) ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}{$t} WHERE user_id = %d", $editor ) );
			}
		}
		wp_delete_user( $editor );
	}
}

echo "\ndrafts-only-regression: {$pass} passed, {$fail} failed\n";
if ( $fail > 0 ) {
	WP_CLI::halt( 1 );
}
