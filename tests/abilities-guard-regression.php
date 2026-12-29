<?php
/**
 * WordPress Abilities: read tools only by default — regression on DEV (WordPress 6.9+).
 *
 * Run: wp-site dev eval-file wp-content/plugins/goldt-webmcp-bridge/tests/abilities-guard-regression.php
 *
 * Uses its own tool module (qaguard.getNote = read, qaguard.createNote = write; the write tool
 * only counts calls, nothing is stored), its own users (never user 1) and its own tokens, and
 * removes them again. The mode is switched in this process only (pre_option filters) — the
 * site's stored settings are not changed, except the notice markers, which are restored.
 * No e-mail leaves the site. No secret is printed.
 *
 * Covers: default read_only; a write tool is no Ability (absent from the registry and every
 * listing); a listing probe writes no activity-log row; an execution attempt is refused with a
 * clear message and writes exactly one row (channel "abilities"); the Abilities REST run route;
 * mode "all" runs the write tool; a read tool works in both modes; the other refusals of the
 * Abilities path are logged (Read-only for AI, blocked user, missing capability); our own REST
 * tool endpoint and MCP endpoint (Tools_Endpoint::dispatch + Bearer token) behave the same in
 * both modes — the token's scopes decide; the update marker, the one-time admin notice and the
 * note next to the MCP switch.
 *
 * @package GoldtWebMCP
 */

// phpcs:disable WordPress.WP.CapitalPDangit.MisspelledInText, WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals, WordPress.PHP.DevelopmentFunctions, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, Generic.Files.OneObjectStructurePerFile, Universal.Files.SeparateFunctionsFromOO, WordPress.Files.FileName, WordPress.Security.ValidatedSanitizedInput, Squiz.Commenting -- CLI test script (runs inside wp eval-file).
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

use GoldtWebMCP\Admin\Abilities_Notice;
use GoldtWebMCP\Admin\Mcp_Settings;
use GoldtWebMCP\Core\Abilities_Bridge;
use GoldtWebMCP\Core\Audit_Log;
use GoldtWebMCP\MCP\Mcp_Metadata;
use GoldtWebMCP\OAuth\OAuth_Server;

if ( ! class_exists( Abilities_Bridge::class ) || ! method_exists( Abilities_Bridge::class, 'mode' ) ) {
	echo "SKIP the Abilities read-only mode is not in this build\n";
	return;
}
if ( ! Abilities_Bridge::api_available() ) {
	echo "SKIP this WordPress has no Abilities API\n";
	return;
}
require_once ABSPATH . 'wp-admin/includes/user.php';
add_filter( 'pre_wp_mail', '__return_false' );

if ( ! class_exists( 'GoldtWMCP_QA_Guard_Module' ) ) {
	/**
	 * Test module: one read tool, one write tool (counts calls only).
	 */
	class GoldtWMCP_QA_Guard_Module extends \GoldtWebMCP\Modules\Module_Base {
		protected $module_name = 'qaguard';
		public static $writes  = 0;
		protected function register_tools() {
			$this->register_tool(
				'getNote',
				array(
					'description'    => 'QA fixture: read a note.',
					'input_schema'   => array(
						'type'       => 'object',
						'properties' => array( 'id' => array( 'type' => 'integer' ) ),
					),
					'required_scope' => 'read',
					'callback'       => static function () {
						return array( 'note' => 'qa guard note' );
					},
				)
			);
			$this->register_tool(
				'createNote',
				array(
					'description'    => 'QA fixture: create a note (counts the call, stores nothing).',
					'input_schema'   => array(
						'type'       => 'object',
						'properties' => array( 'title' => array( 'type' => 'string' ) ),
					),
					'required_scope' => 'write',
					'callback'       => static function ( $p ) {
						++GoldtWMCP_QA_Guard_Module::$writes;
						return array(
							'created' => true,
							'title'   => (string) ( $p['title'] ?? '' ),
						);
					},
				)
			);
		}
	}
}

global $wpdb, $wp_current_filter;
$fail  = 0;
$pass  = 0;
$users = array();
$check = static function ( $ok, $label ) use ( &$fail, &$pass ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	$ok ? ++$pass : ++$fail;
};
$user  = static function ( $role ) use ( &$users ) {
	$login = 'qa_guard_' . $role . '_' . wp_generate_password( 6, false, false );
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

$plugin   = GoldtWebMCP_Plugin::instance();
$endpoint = $plugin->get_tools_endpoint();
$previous = get_current_user_id();
$endpoint->register_module( new GoldtWMCP_QA_Guard_Module( $plugin->get_manifest_instance() ) );

const QA_READ  = 'qaguard.getNote';
const QA_WRITE = 'qaguard.createNote';
$a_read        = Abilities_Bridge::ability_name( QA_READ );
$a_write       = Abilities_Bridge::ability_name( QA_WRITE );

// What the site has stored (read before the overrides; restored at the end).
$saved_origin = get_option( Abilities_Bridge::OPT_ORIGIN, null );
$saved_chosen = get_option( Abilities_Bridge::OPT_CHOSEN, null );
$saved_mode   = get_option( Abilities_Bridge::OPT_MODE, null );
$saved_on     = get_option( Abilities_Bridge::OPT_ENABLED, null );

// In-process overrides (nothing stored): the mode, Read-only for AI, the blocked users, the MCP switch.
$over = array(
	Abilities_Bridge::OPT_MODE    => null,
	'goldtwmcp_ai_read_only'      => '0',
	'goldtwmcp_blacklisted_users' => null,
	Mcp_Metadata::OPT_ENABLED     => null,
	Abilities_Bridge::OPT_ENABLED => '1',
	Audit_Log::OPT_LOG_READS      => '1',
);
foreach ( array_keys( $over ) as $opt ) {
	add_filter(
		'pre_option_' . $opt,
		static function ( $pre ) use ( &$over, $opt ) {
			return null === $over[ $opt ] ? $pre : $over[ $opt ];
		}
	);
}

$bridge = null;
// Build the Abilities of our category again for a mode (what a fresh request would register).
$register = static function ( $mode ) use ( &$over, &$bridge, $plugin, $endpoint, &$wp_current_filter ) {
	$over[ Abilities_Bridge::OPT_MODE ] = $mode;
	foreach ( wp_get_abilities( array( 'category' => Abilities_Bridge::CATEGORY ) ) as $a ) {
		wp_unregister_ability( $a->get_name() );
	}
	$bridge              = new Abilities_Bridge( $endpoint, $plugin->get_tool_gateway(), $plugin->get_manifest_instance() );
	$wp_current_filter[] = 'wp_abilities_api_init';
	$bridge->register_abilities();
	array_pop( $wp_current_filter );
	Abilities_Bridge::reset_request_state();
};
$rows     = static function ( $uid, $tool ) use ( $wpdb ) {
	Audit_Log::flush();
	return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Audit_Log::table() . ' WHERE user_id = %d AND tool = %s ORDER BY log_id ASC', $uid, $tool ), ARRAY_A );
};
$token    = static function ( $uid, array $scopes ) {
	$t = ( new OAuth_Server() )->create_access_token( 'claude-ai', $uid, $scopes, 'oauth' );
	if ( is_wp_error( $t ) || empty( $t['access_token'] ) ) {
		throw new \RuntimeException( 'fixture token' );
	}
	return (string) $t['access_token'];
};
// Our own entrances: Tools_Endpoint::dispatch() with a Bearer token ('' = REST tool endpoint, 'mcp' = MCP endpoint).
$own = static function ( $uid, $tok, $tool, array $args, $channel ) use ( $endpoint ) {
	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $tok;
	wp_set_current_user( $uid );
	try {
		$out = $endpoint->dispatch( $tool, $args, (string) wp_json_encode( $args ), $channel );
	} finally {
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
	}
	return array(
		'status' => (int) $out['status'],
		'code'   => is_wp_error( $out['result'] ) ? (string) $out['result']->get_error_code() : '',
	);
};

try {
	$admin = $user( 'administrator' );
	$sub   = $user( 'subscriber' );

	// ---------------------------------------------------------------- the default.
	$over[ Abilities_Bridge::OPT_MODE ] = null;
	$check( null !== $saved_mode || Abilities_Bridge::MODE_READ === Abilities_Bridge::mode(), 'no stored setting: the mode is read_only (new install and updated site alike)' );
	$over[ Abilities_Bridge::OPT_MODE ] = 'something-else';
	$check( Abilities_Bridge::MODE_READ === Abilities_Bridge::mode() && Abilities_Bridge::read_only(), 'an unknown stored value means read_only' );
	$over[ Abilities_Bridge::OPT_MODE ] = 'all';
	$check( Abilities_Bridge::MODE_ALL === Abilities_Bridge::mode() && ! Abilities_Bridge::read_only(), 'stored "all": every tool' );
	$check( Abilities_Bridge::offers( array( 'required_scope' => 'write' ) ) && Abilities_Bridge::offers( array( 'required_scope' => 'read' ) ), 'mode all offers read and write tools' );
	$over[ Abilities_Bridge::OPT_MODE ] = 'read_only';
	$check( Abilities_Bridge::offers( array( 'required_scope' => 'read' ) ) && ! Abilities_Bridge::offers( array( 'required_scope' => 'write' ) ) && ! Abilities_Bridge::offers( array( 'required_scope' => 'delete' ) ) && ! Abilities_Bridge::offers( array( 'required_scope' => 'admin' ) ) && ! Abilities_Bridge::offers( array() ), 'read_only offers a tool only when its scope is read (same rule as Read-only for AI; undeclared = write)' );

	// ---------------------------------------------------------------- read_only: listing.
	$register( 'read_only' );
	$check( wp_has_ability( $a_read ), 'read_only: the read tool is an Ability' );
	$check( ! wp_has_ability( $a_write ), 'read_only: the write tool is NOT an Ability (absent, not "listed but refused")' );
	$all_tools = $endpoint->get_all_tools();
	$leaks     = array();
	foreach ( $bridge->registered() as $name => $tool ) {
		if ( 'read' !== (string) ( $all_tools[ $tool ]['required_scope'] ?? 'write' ) ) {
			$leaks[] = $tool;
		}
	}
	$check( empty( $leaks ) && count( $bridge->registered() ) > 0, 'read_only: every registered Ability is a read tool (' . count( $bridge->registered() ) . ' abilities, ' . count( $leaks ) . ' write)' );
	$listed = array();
	foreach ( wp_get_abilities( array( 'category' => Abilities_Bridge::CATEGORY ) ) as $a ) {
		$listed[] = $a->get_name();
	}
	$check( in_array( $a_read, $listed, true ) && ! in_array( $a_write, $listed, true ), 'read_only: the registry listing has the read tool and not the write tool' );
	wp_set_current_user( $admin );
	$list_req = rest_do_request( new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities' ) );
	$list_txt = (string) wp_json_encode( $list_req->get_data() );
	$check( 200 === $list_req->get_status() && false === strpos( $list_txt, 'qaguard-create-note' ), 'read_only: the Abilities REST listing does not contain the write tool' );

	// ---------------------------------------------------------------- read_only: probe vs attempt.
	$n0 = count( $rows( $admin, QA_WRITE ) );
	$p  = $bridge->permission( QA_WRITE, array( 'title' => 'probe' ) );
	$check( is_wp_error( $p ) && Abilities_Bridge::CODE === $p->get_error_code() && 403 === (int) $p->get_error_data()['status'], 'read_only: the permission step refuses the write tool (abilities_read_only, 403)' );
	$check( is_wp_error( $p ) && false !== strpos( $p->get_error_message(), 'WordPress Abilities' ) && false !== strpos( $p->get_error_message(), 'Connect AI apps (MCP)' ), 'the refusal tells where the switch is' );
	$check( count( $rows( $admin, QA_WRITE ) ) === $n0, 'a listing probe (permission asked outside an execution) writes NO activity-log row' );

	$r = $bridge->execute( QA_WRITE, array( 'title' => 'attempt' ) );
	$check( is_wp_error( $r ) && Abilities_Bridge::CODE === $r->get_error_code(), 'read_only: executing the write tool is refused (abilities_read_only)' );
	$check( 0 === GoldtWMCP_QA_Guard_Module::$writes, 'read_only: the write tool did not run' );
	$got = $rows( $admin, QA_WRITE );
	$row = end( $got );
	$check( count( $got ) === $n0 + 1, 'the refused execution wrote exactly one activity-log row (' . ( count( $got ) - $n0 ) . ')' );
	$check( $row && 'abilities' === $row['channel'] && 'denied' === $row['outcome'] && Abilities_Bridge::LAYER === $row['denied_layer'] && Abilities_Bridge::CODE === $row['error_code'] && 403 === (int) $row['http_status'] && 'write' === $row['access'] && 'wp-abilities' === $row['caller'] && (int) $row['user_id'] === $admin, 'row: channel abilities, denied, layer + code abilities_read_only, 403, write, caller wp-abilities, the user' );
	$check( $row && false !== strpos( (string) $row['args_summary'], 'attempt' ), 'row: the arguments of the attempt' );

	// WordPress reports the invocation (7.1+): the refusal at the permission step is one row.
	Abilities_Bridge::reset_request_state();
	$n1 = count( $rows( $admin, QA_WRITE ) );
	Abilities_Bridge::on_ability_invoked( $a_write );
	$bridge->permission( QA_WRITE, array( 'title' => 'invoked' ) );
	$check( count( $rows( $admin, QA_WRITE ) ) === $n1 + 1, 'permission refusal inside an invocation: one row' );
	$bridge->permission( QA_WRITE, array( 'title' => 'invoked' ) );
	$check( count( $rows( $admin, QA_WRITE ) ) === $n1 + 1, 'asked again in the same request (same call): still one row' );
	Abilities_Bridge::on_ability_invoked( 'other/plugin-ability' );
	$bridge->permission( QA_WRITE, array( 'title' => 'other' ) );
	$check( count( $rows( $admin, QA_WRITE ) ) === $n1 + 1, 'another plugin\'s invocation does not turn our probe into an attempt' );

	// The Abilities REST "run" route for the hidden write tool: clear refusal + one row.
	Abilities_Bridge::reset_request_state();
	$n2  = count( $rows( $admin, QA_WRITE ) );
	$req = new WP_REST_Request( 'POST', '/wp-abilities/v1/abilities/' . $a_write . '/run' );
	$req->set_header( 'Content-Type', 'application/json' );
	$req->set_body( (string) wp_json_encode( array( 'input' => array( 'title' => 'rest run' ) ) ) );
	$res  = rest_do_request( $req );
	$data = (array) $res->get_data();
	$check( 403 === $res->get_status() && Abilities_Bridge::CODE === ( $data['code'] ?? '' ), 'REST run route, read_only: 403 abilities_read_only (' . $res->get_status() . ' ' . ( $data['code'] ?? '' ) . ')' );
	$check( count( $rows( $admin, QA_WRITE ) ) === $n2 + 1 && 0 === GoldtWMCP_QA_Guard_Module::$writes, 'REST run route: one row, nothing ran' );
	Abilities_Bridge::reset_request_state();
	wp_set_current_user( $sub );
	$req2 = new WP_REST_Request( 'POST', '/wp-abilities/v1/abilities/' . $a_write . '/run' );
	$res2 = rest_do_request( $req2 );
	$check( 404 === $res2->get_status() && 0 === count( $rows( $sub, QA_WRITE ) ), 'REST run route, a user without the capability: WordPress\'s own "not found", no row' );

	// Read tool in read_only.
	wp_set_current_user( $admin );
	Abilities_Bridge::reset_request_state();
	$ab_read = wp_get_ability( $a_read );
	$out     = $ab_read->execute( array( 'id' => 1 ) );
	$check( is_array( $out ) && 'qa guard note' === ( $out['note'] ?? '' ), 'read_only: the read Ability runs' );
	$rr = $rows( $admin, QA_READ );
	$rr = end( $rr );
	$check( $rr && 'abilities' === $rr['channel'] && 'success' === $rr['outcome'], 'read call: row with channel abilities, success' );

	// Our own entrances in read_only (Abilities mode): the token's scopes decide, nothing else.
	$tok_rw = $token( $admin, array( 'read', 'write' ) );
	$tok_r  = $token( $admin, array( 'read' ) );
	$own_ro = array(
		'rest_write' => $own( $admin, $tok_rw, QA_WRITE, array( 'title' => 'own rest' ), '' ),
		'mcp_write'  => $own( $admin, $tok_rw, QA_WRITE, array( 'title' => 'own mcp' ), 'mcp' ),
		'rest_scope' => $own( $admin, $tok_r, QA_WRITE, array( 'title' => 'no scope' ), '' ),
		'mcp_scope'  => $own( $admin, $tok_r, QA_WRITE, array( 'title' => 'no scope' ), 'mcp' ),
		'rest_read'  => $own( $admin, $tok_r, QA_READ, array( 'id' => 1 ), '' ),
		'mcp_read'   => $own( $admin, $tok_r, QA_READ, array( 'id' => 1 ), 'mcp' ),
	);
	$check( 200 === $own_ro['rest_write']['status'] && 200 === $own_ro['mcp_write']['status'] && 2 === GoldtWMCP_QA_Guard_Module::$writes, 'read_only (Abilities): our REST tool endpoint and MCP endpoint still run the write tool with a write token' );
	$check( 403 === $own_ro['rest_scope']['status'] && 'insufficient_scope' === $own_ro['rest_scope']['code'] && 403 === $own_ro['mcp_scope']['status'] && 'insufficient_scope' === $own_ro['mcp_scope']['code'], 'read_only (Abilities): a read-only token is refused there by its scope (insufficient_scope)' );
	$check( 200 === $own_ro['rest_read']['status'] && 200 === $own_ro['mcp_read']['status'], 'read_only (Abilities): read tool on our endpoints works' );
	$own_rows = $rows( $admin, QA_WRITE );
	$chan     = array();
	foreach ( $own_rows as $o ) {
		if ( 'success' === $o['outcome'] ) {
			$chan[] = $o['channel'];
		}
	}
	sort( $chan );
	$check( array( 'mcp', 'rest' ) === $chan, 'the two own calls are logged with their own channels (rest, mcp), not abilities' );

	// ---------------------------------------------------------------- all.
	GoldtWMCP_QA_Guard_Module::$writes = 0;
	$register( 'all' );
	wp_set_current_user( $admin );
	$check( wp_has_ability( $a_write ) && wp_has_ability( $a_read ), 'all: read and write tools are Abilities' );
	$ab_write = wp_get_ability( $a_write );
	$ann      = $ab_write ? (array) $ab_write->get_meta_item( 'annotations' ) : array();
	$check( $ab_write && false === ( $ann['readonly'] ?? null ), 'all: the write Ability is annotated readonly = false' );
	$n3  = count( $rows( $admin, QA_WRITE ) );
	$out = $ab_write ? $ab_write->execute( array( 'title' => 'allowed' ) ) : null;
	$check( is_array( $out ) && true === ( $out['created'] ?? null ) && 1 === GoldtWMCP_QA_Guard_Module::$writes, 'all: the write Ability runs' );
	$got = $rows( $admin, QA_WRITE );
	$row = end( $got );
	$check( count( $got ) === $n3 + 1 && 'success' === $row['outcome'] && 'abilities' === $row['channel'], 'all: one success row, channel abilities' );
	$out = wp_get_ability( $a_read )->execute( array( 'id' => 1 ) );
	$check( is_array( $out ) && 'qa guard note' === ( $out['note'] ?? '' ), 'all: the read Ability runs' );

	$own_all = array(
		'rest_write' => $own( $admin, $tok_rw, QA_WRITE, array( 'title' => 'own rest' ), '' ),
		'mcp_write'  => $own( $admin, $tok_rw, QA_WRITE, array( 'title' => 'own mcp' ), 'mcp' ),
		'rest_scope' => $own( $admin, $tok_r, QA_WRITE, array( 'title' => 'no scope' ), '' ),
		'mcp_scope'  => $own( $admin, $tok_r, QA_WRITE, array( 'title' => 'no scope' ), 'mcp' ),
		'rest_read'  => $own( $admin, $tok_r, QA_READ, array( 'id' => 1 ), '' ),
		'mcp_read'   => $own( $admin, $tok_r, QA_READ, array( 'id' => 1 ), 'mcp' ),
	);
	$check( $own_all === $own_ro, 'our REST tool endpoint and MCP endpoint answer exactly the same in both modes' );

	// Other refusals on the Abilities path are logged when they are execution attempts.
	wp_set_current_user( $admin );
	Abilities_Bridge::reset_request_state();
	$over['goldtwmcp_ai_read_only'] = '1';
	$n4                             = count( $rows( $admin, QA_WRITE ) );
	$probe                          = $ab_write->check_permissions( array( 'title' => 'probe ro' ) );
	$check( true !== $probe && count( $rows( $admin, QA_WRITE ) ) === $n4, 'Read-only for AI: a permission probe is refused and writes no row' );
	$out = $ab_write->execute( array( 'title' => 'ro attempt' ) );
	$got = $rows( $admin, QA_WRITE );
	$row = end( $got );
	$check( is_wp_error( $out ) && count( $got ) === $n4 + 1 && 'read_only' === $row['denied_layer'] && 'ai_read_only' === $row['error_code'] && 'abilities' === $row['channel'], 'Read-only for AI: the refused Ability execution is one row (layer read_only, channel abilities)' );
	$over['goldtwmcp_ai_read_only'] = '0';

	Abilities_Bridge::reset_request_state();
	wp_set_current_user( $sub );
	$out = $ab_write->execute( array( 'title' => 'subscriber attempt' ) );
	$got = $rows( $sub, QA_WRITE );
	$row = end( $got );
	$check( is_wp_error( $out ) && 1 === count( $got ) && 'scope' === $row['denied_layer'] && 'abilities' === $row['channel'] && 'denied' === $row['outcome'], 'missing capability: the refused Ability execution is one row (layer scope)' );
	$ab_write->check_permissions( array( 'title' => 'subscriber probe' ) );
	$check( 1 === count( $rows( $sub, QA_WRITE ) ), 'missing capability: a probe adds no row' );

	Abilities_Bridge::reset_request_state();
	$over['goldtwmcp_blacklisted_users'] = array( $sub );
	$out                                 = wp_get_ability( $a_read )->execute( array( 'id' => 1 ) );
	$got                                 = $rows( $sub, QA_READ );
	$row                                 = end( $got );
	$check( is_wp_error( $out ) && 1 === count( $got ) && 'master' === $row['denied_layer'] && 'abilities' === $row['channel'], 'blocked user: the refused Ability execution is one row (layer master)' );
	$over['goldtwmcp_blacklisted_users'] = null;

	Abilities_Bridge::reset_request_state();
	wp_set_current_user( $admin );
	$over[ Abilities_Bridge::OPT_ENABLED ] = '0';
	$n5                                    = count( $rows( $admin, QA_READ ) );
	$out                                   = wp_get_ability( $a_read )->execute( array( 'id' => 1 ) );
	$got                                   = $rows( $admin, QA_READ );
	$row                                   = end( $got );
	$check( is_wp_error( $out ) && count( $got ) === $n5 + 1 && 'abilities_disabled' === $row['denied_layer'], 'Abilities switched off during the request: the refused execution is one row (layer abilities_disabled)' );
	$over[ Abilities_Bridge::OPT_ENABLED ] = '1';

	wp_set_current_user( 0 );
	Abilities_Bridge::reset_request_state();
	$out = wp_get_ability( $a_read )->execute( array( 'id' => 1 ) );
	$check( is_wp_error( $out ), 'visitor: refused (never stored — a visitor has no row)' );

	// ---------------------------------------------------------------- update marker + notice.
	wp_set_current_user( $admin );
	$over[ Abilities_Bridge::OPT_MODE ]    = null;
	$over[ Abilities_Bridge::OPT_ENABLED ] = null;
	update_option( Abilities_Bridge::OPT_ENABLED, '1' );
	delete_option( Abilities_Bridge::OPT_ORIGIN );
	delete_option( Abilities_Bridge::OPT_CHOSEN );
	delete_option( Abilities_Bridge::OPT_MODE );
	$check( Abilities_Bridge::changed_by_update(), 'a site without the marker counts as updated' );
	Abilities_Bridge::on_activate( true );
	$check( 'fresh' === get_option( Abilities_Bridge::OPT_ORIGIN ) && ! Abilities_Bridge::changed_by_update(), 'activation of a new install: marker "fresh"' );
	$check( ! Abilities_Notice::should_show( $admin, 'dashboard', '' ), 'new install: no notice' );
	Abilities_Bridge::on_upgrade();
	$check( 'fresh' === get_option( Abilities_Bridge::OPT_ORIGIN ), 'a later update keeps the marker of a new install' );
	delete_option( Abilities_Bridge::OPT_ORIGIN );
	Abilities_Bridge::on_upgrade();
	$check( 'upgrade' === get_option( Abilities_Bridge::OPT_ORIGIN ) && Abilities_Bridge::changed_by_update(), 'update: marker "upgrade"' );
	$check( false === get_option( Abilities_Bridge::OPT_MODE ) && Abilities_Bridge::MODE_READ === Abilities_Bridge::mode(), 'update: nothing stored for the mode, so it is read_only' );
	delete_option( Abilities_Bridge::OPT_ORIGIN );
	Abilities_Notice::ensure_origin();
	$check( 'upgrade' === get_option( Abilities_Bridge::OPT_ORIGIN ), 'files replaced without the update hook: the admin screen stores "upgrade"' );

	$check( Abilities_Notice::should_show( $admin, 'dashboard', '' ) && Abilities_Notice::should_show( $admin, 'plugins', '' ) && Abilities_Notice::should_show( $admin, 'x', 'goldt-webmcp-bridge' ), 'updated site: the administrator sees the notice (Dashboard, Plugins, our screens)' );
	$check( ! Abilities_Notice::should_show( $admin, 'edit-post', 'edit' ), 'not on other screens' );
	$check( ! Abilities_Notice::should_show( $sub, 'dashboard', '' ), 'not for a user who cannot manage options' );
	$over[ Abilities_Bridge::OPT_ENABLED ] = '0';
	$check( ! Abilities_Notice::should_show( $admin, 'dashboard', '' ), 'not when the tools are not offered as Abilities at all' );
	$over[ Abilities_Bridge::OPT_ENABLED ] = null;

	$notice = new Abilities_Notice();
	require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
	require_once ABSPATH . 'wp-admin/includes/screen.php';
	require_once ABSPATH . 'wp-admin/includes/template.php';
	set_current_screen( 'dashboard' );
	ob_start();
	$notice->render();
	$html = (string) ob_get_clean();
	$check( false !== strpos( $html, 'goldtwmcp-abilities-notice' ) && false !== strpos( $html, 'page=' . Mcp_Settings::PAGE ) && false !== strpos( $html, 'is-dismissible' ), 'the notice is printed, dismissible, and links to the setting' );
	update_user_meta( $admin, Abilities_Notice::USER_META, (string) time() );
	ob_start();
	$notice->render();
	$html = (string) ob_get_clean();
	$check( '' === trim( $html ) && ! Abilities_Notice::should_show( $admin, 'dashboard', '' ), 'after "Got it": not shown again to this user' );
	$admin2 = $user( 'administrator' );
	$check( Abilities_Notice::should_show( $admin2, 'dashboard', '' ), 'another administrator still sees it once' );
	Abilities_Bridge::save_admin_choice( 'all' );
	$check( 'all' === get_option( Abilities_Bridge::OPT_MODE ) && '1' === (string) get_option( Abilities_Bridge::OPT_ENABLED ) && ! Abilities_Notice::should_show( $admin2, 'dashboard', '' ), 'the administrator chose "All tools" on the settings page: stored, and the notice is over for everyone' );
	Abilities_Bridge::save_admin_choice( 'read_only' );
	$check( 'read_only' === get_option( Abilities_Bridge::OPT_MODE ), 'choice "read tools only": stored' );
	Abilities_Bridge::save_admin_choice( 'off' );
	$check( '0' === (string) get_option( Abilities_Bridge::OPT_ENABLED ) && 'read_only' === get_option( Abilities_Bridge::OPT_MODE ), 'choice "off": the off switch, the mode is kept' );
	update_option( Abilities_Bridge::OPT_ENABLED, '1' );

	// ---------------------------------------------------------------- settings page.
	$page                              = new Mcp_Settings();
	$over[ Mcp_Metadata::OPT_ENABLED ] = '0';
	ob_start();
	$page->render();
	$html = (string) ob_get_clean();
	$check( false !== strpos( $html, 'goldtwmcp-mcp-off-abilities-note' ), 'MCP address off while Abilities are offered: a note next to the MCP switch' );
	$check( 3 === substr_count( $html, 'name="goldtwmcp_abilities_choice"' ) && 1 === preg_match( '/value="read_only"\s+checked/', $html ), 'the setting has three choices; "read tools only" is selected' );
	$over[ Mcp_Metadata::OPT_ENABLED ] = '1';
	ob_start();
	$page->render();
	$html = (string) ob_get_clean();
	$check( false === strpos( $html, 'goldtwmcp-mcp-off-abilities-note' ), 'MCP address on: no note' );
} catch ( \Throwable $e ) {
	echo 'FAIL exception: ' . get_class( $e ) . ': ' . $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() . "\n";
	++$fail;
} finally {
	wp_set_current_user( $previous );
	unset( $_SERVER['HTTP_AUTHORIZATION'] );
	Audit_Log::flush();
	foreach ( array(
		Abilities_Bridge::OPT_ORIGIN  => $saved_origin,
		Abilities_Bridge::OPT_CHOSEN  => $saved_chosen,
		Abilities_Bridge::OPT_MODE    => $saved_mode,
		Abilities_Bridge::OPT_ENABLED => $saved_on,
	) as $opt => $val ) {
		if ( null === $val ) {
			delete_option( $opt );
		} else {
			update_option( $opt, $val );
		}
	}
	foreach ( $users as $u ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}goldtwmcp_oauth_tokens WHERE user_id = %d", $u ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Audit_Log::table() . ' WHERE user_id = %d', $u ) );
		wp_delete_user( $u );
	}
}

echo "\nabilities-guard-regression: {$pass} passed, {$fail} failed\n";
if ( $fail > 0 ) {
	WP_CLI::halt( 1 );
}
