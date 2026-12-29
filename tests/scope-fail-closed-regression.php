<?php
/**
 * Regression test: a scope nobody defines opens nothing (fail-closed).
 *
 * From the independent security review of 2026-12-29:
 *   1. Scopes::user_can_use_scope() answered "allowed" for every name that was not in the capability map —
 *      a name nobody defines, even for a signed-out visitor. Now: a scope that is neither built-in nor
 *      brought by an add-on that is active right now is DENIED. So a token that still carries the scope of
 *      a deactivated / unlicensed add-on does not pass for a tool that needs it, and an app the
 *      administrator approved by hand with such a scope cannot ask for it any more.
 *   2. An add-on scope whose capability list is empty or names `exist` (every visitor holds `exist`) is
 *      ignored.
 *   3. The personal token (connection prompt) carries the built-in scopes only — an add-on scope is given
 *      on the consent screen alone.
 *
 * Own fixtures (a subscriber, an administrator, an approved app, two tokens, a throw-away module), removed
 * again.
 *
 *   wp --path=/workspace/platforms/wordpress eval-file tests/scope-fail-closed-regression.php
 *
 * Exit status 0 = every check passed, 1 = at least one failed.
 *
 * @package GoldtWebMCP
 */

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.NamingConventions.PrefixAllGlobals, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.DB.DirectDatabaseQuery, Generic.Files.OneObjectStructurePerFile, Squiz.Commenting, WordPress.Files.FileName -- CLI test script.
if ( ! defined( 'WP_CLI' ) ) {
	exit;
}
use GoldtWebMCP\OAuth\Scopes;
use GoldtWebMCP\OAuth\Approved_Apps;

/**
 * Throw-away module: one tool behind an add-on scope, one behind a name nobody defines, one read tool.
 */
class QASfc_Module extends \GoldtWebMCP\Modules\Module_Base {
	public static $addon_scope = '';
	protected $module_name     = 'qasfc';

	protected function register_tools() {
		foreach ( array(
			'ownThing'  => self::$addon_scope,
			'typoThing' => 'no_such_scope_qa',
			'getThing'  => 'read',
		) as $t => $scope ) {
			$this->register_tool(
				$t,
				array(
					'description'    => 'qa',
					'input_schema'   => array(
						'type'       => 'object',
						'properties' => array(),
					),
					'required_scope' => $scope,
					'callback'       => array( $this, 'ok' ),
				)
			);
		}
	}

	public function ok() {
		return array( 'ok' => true );
	}
}

$pass   = 0;
$fail   = 0;
$check  = static function ( $ok, $label, $extra = null ) use ( &$pass, &$fail ) {
	$ok ? ++$pass : ++$fail;
	echo ( $ok ? '  ok   ' : '  FAIL ' ) . $label . ( ! $ok && null !== $extra ? ' → ' . substr( (string) wp_json_encode( $extra ), 0, 300 ) : '' ) . "\n";
};
$tag    = 'qasfc' . wp_rand( 1000, 9999 );
$scope  = 'qa_own_' . wp_rand( 100, 999 );
$users  = array();
$tokens = array();
$apps   = array();
$add    = static function ( $scopes ) use ( $scope ) {
	$scopes[ $scope ]    = array(
		'label'       => 'QA: act on my own things',
		'description' => 'QA description',
	);
	$scopes['qa_exist']  = array(
		'label'        => 'QA exist',
		'capabilities' => array( 'exist' ),
	);
	$scopes['qa_mixed']  = array(
		'label'        => 'QA mixed',
		'capabilities' => array( 'manage_options', 'exist' ),
	);
	$scopes['qa_upper']  = array(
		'label'        => 'QA upper',
		'capabilities' => array( ' Exist ' ),
	);
	$scopes['qa_empty']  = array(
		'label'        => 'QA empty',
		'capabilities' => array(),
	);
	$scopes['qa_blank']  = array(
		'label'        => 'QA blank',
		'capabilities' => array( '' ),
	);
	$scopes['qa_nonstr'] = array(
		'label'        => 'QA non-string',
		'capabilities' => array( true ),
	);
	$scopes['qa_string'] = array(
		'label'        => 'QA not a list',
		'capabilities' => 'read',
	);
	$scopes['qa_gated']  = array(
		'label'        => 'QA gated',
		'capabilities' => array( 'manage_options' ),
	);
	return $scopes;
};
$rest   = static function ( $endpoint, $token, $uid, $tool ) {
	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
	wp_set_current_user( $uid );
	$req = new WP_REST_Request( 'POST', '/goldt-webmcp-bridge/v1/tools/' . $tool );
	$req->set_url_params( array( 'tool' => $tool ) );
	$req->set_header( 'Content-Type', 'application/json' );
	$req->set_body( '{}' );
	$r = $endpoint->execute_tool( $req );
	unset( $_SERVER['HTTP_AUTHORIZATION'] );
	wp_set_current_user( 0 );
	if ( is_wp_error( $r ) ) {
		$d = $r->get_error_data();
		return array( is_array( $d ) && isset( $d['status'] ) ? (int) $d['status'] : 400, $r->get_error_code() );
	}
	if ( $r instanceof WP_REST_Response && $r->get_status() >= 400 ) {
		$d = $r->get_data();
		return array( (int) $r->get_status(), (string) ( is_array( $d ) ? ( $d['code'] ?? '' ) : '' ) );
	}
	return array( $r instanceof WP_REST_Response ? (int) $r->get_status() : 200, 'ok' );
};
try {
	$make  = static function ( $role ) use ( $tag, &$users ) {
		$id      = (int) wp_insert_user(
			array(
				'user_login' => $tag . '_' . $role,
				'user_pass'  => wp_generate_password( 24 ),
				'user_email' => $tag . '_' . $role . '@example.invalid',
				'role'       => $role,
			)
		);
		$users[] = $id;
		return $id;
	};
	$sub   = $make( 'subscriber' );
	$admin = $make( 'administrator' );
	$oauth = new \GoldtWebMCP\OAuth\OAuth_Server();

	echo "== 1. A scope nobody defines is denied ==\n";
	$check( ! Scopes::user_can_use_scope( 'no_such_scope_qa', 0 ) && ! Scopes::user_can_use_scope( 'no_such_scope_qa', $sub ) && ! Scopes::user_can_use_scope( 'no_such_scope_qa', $admin ), 'F1 an unknown scope is denied — guest, subscriber and administrator alike' );
	$check( ! Scopes::user_can_use_scope( '', $admin ) && ! Scopes::user_can_use_scope( null, $admin ) && ! Scopes::user_can_use_scope( array( 'read' ), $admin ) && ! Scopes::user_can_use_scope( 'offline_access', $admin ) && ! Scopes::user_can_use_scope( 'READ', $admin ), 'F2 an empty / non-string / reserved-but-not-a-level / differently-cased name is denied' );
	$check( Scopes::user_can_use_scope( 'read', 0 ) && Scopes::user_can_use_scope( 'read', $sub ) && ! Scopes::user_can_use_scope( 'write', $sub ) && ! Scopes::user_can_use_scope( 'admin', $sub ) && Scopes::user_can_use_scope( 'write', $admin ) && Scopes::user_can_use_scope( 'delete', $admin ) && Scopes::user_can_use_scope( 'manage_users', $admin ) && Scopes::user_can_use_scope( 'admin', $admin ), 'F3 the built-in scopes behave as before (read is open; the others follow the capability)' );
	$check( array( 'read' ) === Scopes::filter_for_user( array( 'read', 'write', 'no_such_scope_qa', $scope ), $sub ) && array( 'read', 'write' ) === Scopes::filter_for_user( array( 'read', 'write', 'no_such_scope_qa', $scope ), $admin ), 'F4 consent drops an unknown scope (and an add-on scope while no add-on brings it)' );
	$check( ! $oauth->validate_scopes( 'claude-ai', array( 'read', 'no_such_scope_qa' ) ) && ! $oauth->validate_scopes( 'claude-ai', array( 'read', $scope ) ) && $oauth->validate_scopes( 'claude-ai', array( 'read', 'write' ) ), 'F5 an app cannot ask for a scope nobody defines' );

	echo "\n== 2. An add-on scope needs a real capability ==\n";
	add_filter( 'goldtwmcp_addon_scopes', $add );
	$addon = Scopes::get_addon_scopes();
	$check( isset( $addon[ $scope ] ) && array( 'read' ) === $addon[ $scope ]['capabilities'] && isset( $addon['qa_gated'] ) && array( 'manage_options' ) === $addon['qa_gated']['capabilities'], 'G1 no list → the capability "read"; a real capability is kept' );
	$check( ! isset( $addon['qa_exist'] ) && ! isset( $addon['qa_mixed'] ) && ! isset( $addon['qa_upper'] ), 'G2 a scope gated by "exist" (alone, among others, or in another case) is ignored' );
	$check( ! isset( $addon['qa_empty'] ) && ! isset( $addon['qa_blank'] ) && ! isset( $addon['qa_nonstr'] ) && ! isset( $addon['qa_string'] ), 'G3 an empty list, an empty or non-string entry and a non-list are ignored' );
	$all = Scopes::get_all_scopes();
	$map = Scopes::get_scope_capabilities();
	$bad = array( 'qa_exist', 'qa_mixed', 'qa_upper', 'qa_empty', 'qa_blank', 'qa_nonstr', 'qa_string' );
	$ok  = true;
	foreach ( $bad as $b ) {
		$ok = $ok && ! isset( $all[ $b ] ) && ! isset( $map[ $b ] ) && ! Scopes::user_can_use_scope( $b, 0 ) && ! Scopes::user_can_use_scope( $b, $sub ) && ! Scopes::user_can_use_scope( $b, $admin ) && ! Scopes::is_addon_scope( $b ) && ! $oauth->validate_scopes( 'claude-ai', array( 'read', $b ) );
	}
	$check( $ok, 'G4 a refused scope is nowhere: not listed, not gated, held by nobody (guest included), not askable' );
	$check( Scopes::user_can_use_scope( $scope, $sub ) && ! Scopes::user_can_use_scope( $scope, 0 ) && ! Scopes::user_can_use_scope( 'qa_gated', $sub ) && Scopes::user_can_use_scope( 'qa_gated', $admin ), 'G5 a good add-on scope: an account with a role holds it, a guest never; a gated one follows its capability' );

	echo "\n== 3. The personal token carries no add-on scope ==\n";
	$endpoint = GoldtWebMCP_Plugin::instance()->get_tools_endpoint();
	$derive   = new ReflectionMethod( $endpoint, 'derive_scopes_from_caps' );
	$derive->setAccessible( true );
	wp_set_current_user( $sub );
	$got_sub = $derive->invoke( $endpoint );
	wp_set_current_user( $admin );
	$got_admin = $derive->invoke( $endpoint );
	wp_set_current_user( 0 );
	$check( array( 'read' ) === $got_sub, 'P1 subscriber: read only — although the account could be given the add-on scope on the consent screen', $got_sub );
	$check( array( 'read', 'write', 'delete', 'manage_users', 'admin' ) === $got_admin, 'P2 administrator: the five built-in scopes, no add-on scope', $got_admin );
	wp_set_current_user( $sub );
	$resp = $endpoint->generate_prompt( new WP_REST_Request( 'POST', '/goldt-webmcp-bridge/v1/generate-prompt' ) );
	wp_set_current_user( 0 );
	$data = $resp instanceof WP_REST_Response ? (array) $resp->get_data() : array();
	if ( ! empty( $data['access_token'] ) ) {
		$tokens[] = (string) $data['access_token'];
	}
	$row = ! empty( $data['access_token'] ) ? $oauth->validate_token( (string) $data['access_token'] ) : null;
	$check( array( 'read' ) === ( $data['scopes'] ?? null ) && is_array( $row ) && array( 'read' ) === array_values( (array) ( $row['scopes'] ?? array() ) ) && false === strpos( (string) ( $data['prompt'] ?? '' ), $scope ), 'P3 the personal token really made for a subscriber: stored scopes = read; the add-on scope is not in the prompt', array( $data['scopes'] ?? null, is_array( $row ) ? ( $row['scopes'] ?? null ) : $row ) );

	echo "\n== 4. A token that still carries a vanished scope ==\n";
	QASfc_Module::$addon_scope = $scope;
	$endpoint->register_module( new QASfc_Module( null ) );
	$t        = $oauth->create_access_token( 'goldnat-master', $sub, array( 'read', $scope, 'no_such_scope_qa' ), 'oauth' );
	$tok      = (string) $t['access_token'];
	$tokens[] = $tok;
	$t2       = $oauth->create_access_token( 'goldnat-master', $sub, array( 'read' ), 'oauth' );
	$tok_ro   = (string) $t2['access_token'];
	$tokens[] = $tok_ro;
	$gateway  = goldtwmcp_tool_gateway();
	$r        = $rest( $endpoint, $tok, $sub, 'qasfc.ownThing' );
	$check( 200 === $r[0], 'T1 while the add-on brings the scope: a token with it calls the add-on tool', $r );
	$r = $rest( $endpoint, $tok_ro, $sub, 'qasfc.ownThing' );
	$check( 403 === $r[0] && 'insufficient_scope' === $r[1], 'T2 … a read-only token does not (insufficient_scope)', $r );
	$r = $rest( $endpoint, $tok, $sub, 'qasfc.typoThing' );
	$check( 403 === $r[0] && 'insufficient_capability' === $r[1], 'T3 a tool behind a name nobody defines is refused even for a token that carries that name', $r );
	$g = $gateway->check_access_as( $sub, 'qasfc.typoThing' );
	$check( is_array( $g ) && false === $g['allowed'] && 'scope' === $g['layer'], 'T4 … and through the internal gateway (on-site assistant path) too', $g );
	$g = $gateway->check_access_as( $sub, 'qasfc.ownThing' );
	$check( is_array( $g ) && true === $g['allowed'], 'T5 the internal gateway still allows the add-on tool for an entitled user while the scope exists', $g );
	$made = Approved_Apps::create( 'QA app ' . $tag, array( 'https://qa.example.invalid/cb' ), array( 'read', $scope ), false );
	$app  = is_array( $made ) ? (string) $made['client_id'] : '';
	if ( '' !== $app ) {
		$apps[] = $app;
	}
	$check( '' !== $app && $oauth->validate_scopes( $app, array( 'read', $scope ) ), 'T6 an app approved by hand with the add-on scope may ask for it while the add-on is active' );

	remove_filter( 'goldtwmcp_addon_scopes', $add ); // The add-on is deactivated / loses its licence.
	$check( ! Scopes::user_can_use_scope( $scope, $sub ) && ! Scopes::user_can_use_scope( $scope, $admin ) && ! Scopes::user_can_use_scope( $scope, 0 ), 'T7 the add-on is gone: nobody holds its scope any more' );
	$r = $rest( $endpoint, $tok, $sub, 'qasfc.ownThing' );
	$check( 403 === $r[0] && 'insufficient_capability' === $r[1], 'T8 … the old token that still carries it is refused for the tool that needs it', $r );
	$g = $gateway->check_access_as( $sub, 'qasfc.ownThing' );
	$check( is_array( $g ) && false === $g['allowed'] && 'scope' === $g['layer'], 'T9 … the internal gateway refuses it too', $g );
	$r = $rest( $endpoint, $tok, $sub, 'qasfc.getThing' );
	$check( 200 === $r[0], 'T10 … while the same token still reads', $r );
	$check( '' !== $app && ! $oauth->validate_scopes( $app, array( 'read', $scope ) ) && $oauth->validate_scopes( $app, array( 'read' ) ), 'T11 the app approved by hand can no longer ask for the vanished scope (its other levels still work)' );
} finally {
	remove_filter( 'goldtwmcp_addon_scopes', $add );
	global $wpdb;
	foreach ( $apps as $a ) {
		Approved_Apps::delete( $a );
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $tokens as $t ) {
		$wpdb->delete( $wpdb->prefix . 'goldtwmcp_oauth_tokens', array( 'token' => $t ) );
	}
	foreach ( $users as $u ) {
		if ( $u ) {
			$wpdb->delete( $wpdb->prefix . 'goldtwmcp_oauth_tokens', array( 'user_id' => $u ) );
			$wpdb->delete( $wpdb->prefix . 'aiconnect_token_registry', array( 'user_id' => $u ) );
			wp_delete_user( $u );
		}
	}
}
echo "\nRESULT: {$pass} passed, {$fail} failed\n";
exit( $fail ? 1 : 0 );
