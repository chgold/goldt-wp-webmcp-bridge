<?php
/**
 * WordPress Abilities: a tool that is registered AFTER WordPress opened the Abilities registry is an
 * Ability too — regression on DEV (WordPress 6.9+).
 *
 * The bug (core 1.7.0 with the Elementor add-on 1.5.0): WordPress opens the Abilities registry once, the first
 * time anybody asks for an ability, and our bridge took the tools that existed at that moment only. Under
 * WP-CLI the MCP Adapter asks on `init` priority 20, and the Elementor add-on registers its V4 tools on `init`
 * priority 20 as well, a moment later — 12 tools were in the tool list but were no Abilities.
 *
 * Run it in TWO steps of one command — the file first loads before WordPress (--require) and opens the
 * registry itself on `init` priority 1, long before the late tools exist, then checks:
 *
 *   wp --require=wp-content/plugins/goldt-webmcp-bridge/tests/abilities-late-tools-regression.php \
 *      eval-file wp-content/plugins/goldt-webmcp-bridge/tests/abilities-late-tools-regression.php
 *
 * Without --require the part "during init" is skipped (said in the output) and the rest still runs.
 *
 * Uses its own tool modules (nothing is stored: the write tools only count calls), its own users (never
 * user 1), and removes them again. The mode is switched in this process only. No secret is printed.
 *
 * Covers: a late tool on a module that is already registered and a late module are Abilities from the moment
 * they exist (during init, and after wp_loaded); a tool the manifest does not publish is removed on wp_loaded
 * / never added after it; the read-only default never registers a write tool (when this build has it); no
 * Ability is registered twice; with the switch off nothing is added; every late Ability runs through the
 * shared gateway — guest refused, the user's own permissions, a destructive tool answers
 * confirmation_required and does not run, the audit row has channel "abilities"; every published tool of the
 * site is an Ability (the Elementor V4 tools included when that add-on is active).
 *
 * @package GoldtWebMCP
 */

// phpcs:disable WordPress.WP.CapitalPDangit.MisspelledInText, WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals, WordPress.PHP.DevelopmentFunctions, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, Generic.Files.OneObjectStructurePerFile, Squiz.Commenting, Universal.Files.SeparateFunctionsFromOO, WordPress.Files.FileName -- CLI test script (runs inside wp eval-file).
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

if ( ! function_exists( 'goldtwmcp_qa_late_module' ) ) {
	/**
	 * A throw-away module (the class is declared when the bridge's base class exists).
	 *
	 * @param string $name     Module name.
	 * @param mixed  $manifest The site's manifest (published) or null (not published).
	 * @return object
	 */
	function goldtwmcp_qa_late_module( $name, $manifest ) {
		if ( ! class_exists( 'GoldtWMCP_QA_Late_Module' ) ) {
			class GoldtWMCP_QA_Late_Module extends \GoldtWebMCP\Modules\Module_Base {
				public static $next = 'qalate';
				public static $runs = array();
				public function __construct( $manifest ) {
					$this->module_name = self::$next;
					parent::__construct( $manifest );
				}
				protected function register_tools() {
					$this->add( 'getLate', 'read' );
					$this->add( 'makeLate', 'write' );
					$this->add( 'dropLate', 'delete', 'required' );
				}
				public function add( $tool, $scope, $confirmation = null ) {
					$module = $this->module_name;
					$config = array(
						'description'    => 'QA fixture (late tool).',
						'input_schema'   => array(
							'type'       => 'object',
							'properties' => array( 'id' => array( 'type' => 'integer' ) ),
						),
						'required_scope' => $scope,
						'callback'       => static function () use ( $module, $tool ) {
							$key                                    = $module . '.' . $tool;
							GoldtWMCP_QA_Late_Module::$runs[ $key ] = ( GoldtWMCP_QA_Late_Module::$runs[ $key ] ?? 0 ) + 1;
							return array(
								'ok'   => true,
								'tool' => $key,
							);
						},
					);
					if ( null !== $confirmation ) {
						$config['confirmation'] = $confirmation;
					}
					return $this->register_tool( $tool, $config );
				}
			}
		}
		GoldtWMCP_QA_Late_Module::$next = $name;
		return new GoldtWMCP_QA_Late_Module( $manifest );
	}
}

// ------------------------------------------------------------------ step 1: loaded before WordPress (--require).
if ( ! function_exists( 'did_action' ) || ! did_action( 'plugins_loaded' ) ) {
	$GLOBALS['goldtwmcp_qa_late'] = array( 'required' => true );
	// Somebody asks for abilities early: WordPress opens the registry now, once.
	WP_CLI::add_wp_hook(
		'init',
		static function () {
			if ( ! function_exists( 'wp_get_abilities' ) || ! class_exists( 'GoldtWebMCP_Plugin' ) ) {
				return;
			}
			$before                                 = (int) did_action( 'wp_abilities_api_init' );
			$n                                      = count( wp_get_abilities() );
			$GLOBALS['goldtwmcp_qa_late']['opened'] = array(
				'by_us'     => 0 === $before && 1 === (int) did_action( 'wp_abilities_api_init' ),
				'abilities' => $n,
				'tools'     => count( GoldtWebMCP_Plugin::instance()->get_tools_endpoint()->get_all_tools() ),
			);
		},
		1
	);
	// Later in the same init: tools appear that did not exist when the registry was opened.
	WP_CLI::add_wp_hook(
		'init',
		static function () {
			if ( ! function_exists( 'wp_has_ability' ) || ! class_exists( 'GoldtWebMCP_Plugin' ) || empty( $GLOBALS['goldtwmcp_qa_late']['opened'] ) ) {
				return;
			}
			$plugin   = GoldtWebMCP_Plugin::instance();
			$endpoint = $plugin->get_tools_endpoint();
			$name     = array( '\\GoldtWebMCP\\Core\\Abilities_Bridge', 'ability_name' );
			$has      = static function ( $tool ) use ( $name ) {
				return wp_has_ability( (string) call_user_func( $name, $tool ) );
			};
			// (a) a late MODULE, published.
			$m = goldtwmcp_qa_late_module( 'qalate', $plugin->get_manifest_instance() );
			$endpoint->register_module( $m );
			$GLOBALS['goldtwmcp_qa_late']['module'] = array(
				'read'   => $has( 'qalate.getLate' ),
				'write'  => $has( 'qalate.makeLate' ),
				'delete' => $has( 'qalate.dropLate' ),
			);
			// (b) a late TOOL on a module that is already registered (what the Elementor add-on does).
			$m->add( 'getLater', 'read' );
			$GLOBALS['goldtwmcp_qa_late']['tool'] = $has( 'qalate.getLater' );
			// (c) a late module the manifest does not publish.
			$endpoint->register_module( goldtwmcp_qa_late_module( 'qahidden', null ) );
			$GLOBALS['goldtwmcp_qa_late']['hidden_during_init'] = $has( 'qahidden.getLate' );
			$GLOBALS['goldtwmcp_qa_late']['wp_loaded']          = (int) did_action( 'wp_loaded' );
		},
		15
	);
	return;
}

// ------------------------------------------------------------------ step 2: the checks (eval-file).
use GoldtWebMCP\Core\Abilities_Bridge;
use GoldtWebMCP\Core\Audit_Log;

if ( ! class_exists( Abilities_Bridge::class ) ) {
	echo "SKIP Abilities bridge is not in this build\n";
	return;
}
if ( ! Abilities_Bridge::api_available() ) {
	echo "SKIP this WordPress has no Abilities API\n";
	return;
}
require_once ABSPATH . 'wp-admin/includes/user.php';
add_filter( 'pre_wp_mail', '__return_false' );

global $wpdb;
$fail     = 0;
$pass     = 0;
$users    = array();
$check    = static function ( $ok, $label, $extra = null ) use ( &$fail, &$pass ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( ! $ok && null !== $extra ? ' → ' . substr( (string) wp_json_encode( $extra ), 0, 300 ) : '' ) . "\n";
	$ok ? ++$pass : ++$fail;
};
$user     = static function ( $role ) use ( &$users ) {
	$login = 'qa_late_' . $role . '_' . wp_generate_password( 6, false, false );
	$id    = wp_insert_user(
		array(
			'user_login' => $login,
			'user_pass'  => wp_generate_password( 24 ),
			'user_email' => $login . '@example.invalid',
			'role'       => $role,
		)
	);
	if ( is_wp_error( $id ) ) {
		throw new \RuntimeException( 'fixture user: ' . $id->get_error_code() );
	}
	$users[] = (int) $id;
	return (int) $id;
};
$has      = static function ( $tool ) {
	return wp_has_ability( Abilities_Bridge::ability_name( $tool ) );
};
$goldnat  = static function () {
	return count( wp_get_abilities( array( 'category' => Abilities_Bridge::CATEGORY ) ) );
};
$plugin   = GoldtWebMCP_Plugin::instance();
$endpoint = $plugin->get_tools_endpoint();
$bridge   = $plugin->get_abilities_bridge();
$manifest = $plugin->get_manifest_instance();
$guard    = method_exists( Abilities_Bridge::class, 'mode' ); // This build has the read-only default.
$previous = get_current_user_id();
$mode     = null; // In this process only.
if ( $guard ) {
	add_filter(
		'goldtwmcp_abilities_mode',
		static function ( $m ) use ( &$mode ) {
			return null === $mode ? $m : $mode;
		}
	);
}
$on = null;
add_filter(
	'goldtwmcp_abilities_enabled',
	static function ( $v ) use ( &$on ) {
		return null === $on ? $v : $on;
	}
);
$read_only = $guard && Abilities_Bridge::read_only();

try {
	wp_get_abilities(); // Whoever runs this alone: the registry is open from here on.

	// ---------------------------------------------------------------- 1. During init (recorded by step 1).
	$rec = $GLOBALS['goldtwmcp_qa_late'] ?? array();
	if ( empty( $rec['required'] ) ) {
		echo "NOTE  not started with --require: the part \"during init\" (L1–L6) was not run — see the command at the top of this file\n";
	} else {
		$o = (array) ( $rec['opened'] ?? array() );
		$check( ! empty( $o['by_us'] ) && (int) ( $o['abilities'] ?? 0 ) > 0, 'L1 the Abilities registry was opened on init priority 1 — before the late tools existed (' . (int) ( $o['abilities'] ?? 0 ) . ' abilities, ' . (int) ( $o['tools'] ?? 0 ) . ' tools then)', $o );
		$check( 0 === (int) ( $rec['wp_loaded'] ?? 1 ) && true === ( $rec['module']['read'] ?? null ), 'L2 a MODULE registered later in init: its read tool was an Ability at once', $rec['module'] ?? null );
		$check( true === ( $rec['tool'] ?? null ), 'L3 a TOOL registered later on a module that is already there (the Elementor add-on\'s way): an Ability at once' );
		if ( $read_only ) {
			$check( false === ( $rec['module']['write'] ?? null ) && false === ( $rec['module']['delete'] ?? null ), 'L4 read tools only (the default): the late write / delete tools were NOT registered', $rec['module'] ?? null );
		} else {
			$check( true === ( $rec['module']['write'] ?? null ) && true === ( $rec['module']['delete'] ?? null ), 'L4 all tools are offered on this site / in this build: the late write / delete tools were registered as well', $rec['module'] ?? null );
		}
		$check( true === ( $rec['hidden_during_init'] ?? null ) && ! $has( 'qahidden.getLate' ), 'L5 a late tool the manifest does not publish: offered during init like every early tool, removed on wp_loaded' );
		$check( $has( 'qalate.getLate' ) && $has( 'qalate.getLater' ), 'L6 the late Abilities are still there after wp_loaded' );
	}

	// ---------------------------------------------------------------- 2. After wp_loaded.
	$count = $goldnat();
	$m2    = goldtwmcp_qa_late_module( 'qalatetwo', $manifest );
	$endpoint->register_module( $m2 );
	$check( $has( 'qalatetwo.getLate' ), 'L7 a module registered after wp_loaded: its read tool is an Ability at once' );
	$m2->add( 'getLater', 'read' );
	$check( $has( 'qalatetwo.getLater' ), 'L8 a tool added to it afterwards: an Ability at once' );
	if ( $read_only ) {
		$check( ! $has( 'qalatetwo.makeLate' ) && ! $has( 'qalatetwo.dropLate' ) && $count + 2 === $goldnat(), 'L9 read tools only (the default): the write / delete tools of the late module are no Abilities (exactly 2 were added)', $goldnat() - $count );
	} else {
		$check( $has( 'qalatetwo.makeLate' ) && $has( 'qalatetwo.dropLate' ) && $count + 4 === $goldnat(), 'L9 all tools offered: exactly the 4 tools of the late module were added', $goldnat() - $count );
	}
	$endpoint->register_module( goldtwmcp_qa_late_module( 'qahiddentwo', null ) );
	$check( ! $has( 'qahiddentwo.getLate' ), 'L10 a late module the manifest does not publish, after wp_loaded: no Ability' );

	// No Ability twice, whatever fires again.
	$count  = $goldnat();
	$mapped = count( $bridge->registered() );
	$wrong  = 0;
	set_error_handler(
		static function () use ( &$wrong ) {
			++$wrong;
			return true;
		},
		E_USER_NOTICE | E_USER_WARNING | E_USER_DEPRECATED
	);
	$added = $bridge->sync();
	do_action( 'goldtwmcp_tool_registered', 'qalatetwo.getLate' );
	do_action( 'goldtwmcp_module_registered', $m2 );
	$bridge->prune_unpublished();
	restore_error_handler();
	$check( 0 === $added && $goldnat() === $count && count( $bridge->registered() ) === $mapped && 0 === $wrong, 'L11 nothing is registered twice: sync again / the same events again add nothing and WordPress reports nothing', array( $added, $goldnat() - $count, $wrong ) );
	$check( count( $bridge->registered() ) === $goldnat(), 'L12 the bridge\'s own list equals the Abilities of our category (' . $goldnat() . ')' );

	// Every published tool of the site that is offered is an Ability (the real case: add-ons that register on init).
	$missing = array();
	foreach ( $bridge->tools() as $tool => $def ) {
		$offered = ! $guard || Abilities_Bridge::offers( (array) $def );
		if ( $offered && ! $has( $tool ) ) {
			$missing[] = $tool;
		}
		if ( ! $offered && $has( $tool ) ) {
			$missing[] = 'NOT-OFFERED-BUT-PRESENT:' . $tool;
		}
	}
	$v4 = count( preg_grep( '/^elementor\.(getAtomic|addAtomic|updateAtomic|listGlobal|saveGlobal|deleteGlobal)/', array_keys( $bridge->tools() ) ) );
	$check( array() === $missing, 'L13 every published tool this site offers is an Ability, and nothing else is (' . count( $bridge->tools() ) . ' published tools; Elementor V4 tools among them: ' . $v4 . ')', array_slice( $missing, 0, 8 ) );

	// ---------------------------------------------------------------- 3. A late Ability is gated like every other.
	$sub    = $user( 'subscriber' );
	$editor = $user( 'editor' );
	$late   = wp_get_ability( Abilities_Bridge::ability_name( 'qalatetwo.getLate' ) );
	wp_set_current_user( 0 );
	$check( $late && true !== $late->check_permissions( array() ), 'L14 late read Ability, guest: refused' );
	wp_set_current_user( $sub );
	$res = $late ? $late->execute( array() ) : null;
	Audit_Log::flush();
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Audit_Log::table() . ' WHERE user_id = %d AND tool = %s ORDER BY log_id DESC LIMIT 1', $sub, 'qalatetwo.getLate' ), ARRAY_A );
	$check( is_array( $res ) && false !== strpos( (string) wp_json_encode( $res ), 'qalatetwo.getLate' ) && 1 === ( GoldtWMCP_QA_Late_Module::$runs['qalatetwo.getLate'] ?? 0 ), 'L15 late read Ability, subscriber: runs (through the shared gateway)', $res );
	$check( ! $row || 'abilities' === $row['channel'], 'L16 … its activity-log row, when reads are logged, has channel "abilities"', $row ? $row['channel'] : null );

	// The write side: needs "all tools" where this build has the read-only default.
	$mode = $guard ? Abilities_Bridge::MODE_ALL : null;
	$m3   = goldtwmcp_qa_late_module( 'qalatethree', $manifest );
	$endpoint->register_module( $m3 );
	$check( $has( 'qalatethree.getLate' ) && $has( 'qalatethree.makeLate' ) && $has( 'qalatethree.dropLate' ), 'L17 "all tools": a late module\'s read, write and delete tools are Abilities at once' );
	$write = wp_get_ability( Abilities_Bridge::ability_name( 'qalatethree.makeLate' ) );
	$drop  = wp_get_ability( Abilities_Bridge::ability_name( 'qalatethree.dropLate' ) );
	wp_set_current_user( $sub );
	$p = $write ? $write->check_permissions( array() ) : true;
	$r = $write ? $write->execute( array() ) : null;
	$check( true !== $p && is_wp_error( $r ) && 0 === ( GoldtWMCP_QA_Late_Module::$runs['qalatethree.makeLate'] ?? 0 ), 'L18 late write Ability, subscriber (no editing capability): refused, did not run' );
	wp_set_current_user( $editor );
	$r = $write ? $write->execute( array() ) : null;
	Audit_Log::flush();
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Audit_Log::table() . ' WHERE user_id = %d AND tool = %s ORDER BY log_id DESC LIMIT 1', $editor, 'qalatethree.makeLate' ), ARRAY_A );
	$check( is_array( $r ) && 1 === ( GoldtWMCP_QA_Late_Module::$runs['qalatethree.makeLate'] ?? 0 ) && $row && 'abilities' === $row['channel'], 'L19 late write Ability, editor: runs once; activity-log row with channel "abilities"', array( is_wp_error( $r ) ? $r->get_error_code() : $r, $row ? $row['channel'] : null ) );
	$r = $drop ? $drop->execute( array() ) : null;
	$check( is_wp_error( $r ) && 'confirmation_required' === $r->get_error_code() && 0 === ( GoldtWMCP_QA_Late_Module::$runs['qalatethree.dropLate'] ?? 0 ), 'L20 late destructive Ability, editor: confirmation_required — it did NOT run', is_wp_error( $r ) ? $r->get_error_code() : $r );
	if ( is_wp_error( $r ) ) {
		$conf = (string) ( $r->get_error_data()['confirmation']['confirmation_id'] ?? '' );
		if ( '' !== $conf ) {
			$wpdb->delete( $wpdb->prefix . 'goldtwmcp_pending_actions', array( 'id' => $conf ) );
		}
	}
	if ( $guard ) {
		$mode = Abilities_Bridge::MODE_READ;
		$endpoint->register_module( goldtwmcp_qa_late_module( 'qalatefour', $manifest ) );
		$check( $has( 'qalatefour.getLate' ) && ! $has( 'qalatefour.makeLate' ) && ! $has( 'qalatefour.dropLate' ), 'L21 back to "read tools only": a late module gets its read tool only' );
	}

	// The switch off: nothing is added.
	$on    = false;
	$count = $goldnat();
	$endpoint->register_module( goldtwmcp_qa_late_module( 'qalatefive', $manifest ) );
	$bridge->sync();
	$check( ! $has( 'qalatefive.getLate' ) && $count === $goldnat(), 'L22 Abilities switched off: a late tool is not registered' );
	$on = null;
} catch ( \Throwable $e ) {
	$check( false, 'exception: ' . $e->getMessage() );
} finally {
	wp_set_current_user( $previous );
	foreach ( $users as $id ) {
		$wpdb->delete( $wpdb->prefix . 'goldtwmcp_pending_actions', array( 'user_id' => (int) $id ) );
		wp_delete_user( $id );
	}
}
echo "\n$pass passed, $fail failed\n";
if ( $fail ) {
	exit( 1 );
}
