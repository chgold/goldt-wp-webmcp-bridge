<?php
/**
 * Regression test: permission levels an add-on brings (filter goldtwmcp_addon_scopes) and an add-on's own
 * confirm address (filter goldtwmcp_confirm_url).
 *
 * An add-on scope is for a tool that fits none of the built-in levels (a shop customer's action on their own
 * cart). It must never widen anything: a built-in level cannot be replaced or re-labelled, a badly named or
 * unlabelled scope is ignored, it is always gated by a capability (default `read` = an account with a role;
 * never a guest), a read-only token does not reach the add-on's tool, an app the administrator approved by
 * hand keeps exactly the levels chosen for it, and a confirm address on another host is ignored.
 *
 * Own fixtures (a subscriber, an approved app), removed again.
 *
 *   wp --path=/workspace/platforms/wordpress eval-file tests/addon-scopes-regression.php
 *
 * @package GoldtWebMCP
 */

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.NamingConventions.PrefixAllGlobals, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.DB.DirectDatabaseQuery -- CLI test script.
if ( ! defined( 'WP_CLI' ) ) {
	exit;
}
use GoldtWebMCP\OAuth\Scopes;
use GoldtWebMCP\OAuth\Approved_Apps;
use GoldtWebMCP\Core\Confirmation;

$pass  = 0;
$fail  = 0;
$check = static function ( $ok, $label, $extra = null ) use ( &$pass, &$fail ) {
	$ok ? ++$pass : ++$fail;
	echo ( $ok ? '  ok   ' : '  FAIL ' ) . $label . ( ! $ok && null !== $extra ? ' → ' . substr( (string) wp_json_encode( $extra ), 0, 300 ) : '' ) . "\n";
};
$tag   = 'qaas' . wp_rand( 1000, 9999 );
$scope = 'qa_own_' . wp_rand( 100, 999 );
$uid   = 0;
$app   = '';
$add   = static function ( $scopes ) use ( $scope ) {
	$scopes[ $scope ]       = array(
		'label'       => 'QA: act on my own things',
		'description' => 'QA description <b>bold</b>',
	);
	$scopes['qa_cap_gated'] = array(
		'label'        => 'QA gated',
		'capabilities' => array( 'manage_options' ),
	);
	// None of these may come through.
	$scopes['read']         = array( 'label' => 'HIJACKED read' );
	$scopes['admin']        = array( 'label' => 'HIJACKED admin', 'capabilities' => array( 'read' ) );
	$scopes['offline_access'] = array( 'label' => 'x' );
	$scopes['Bad-Name']     = array( 'label' => 'x' );
	$scopes['ab']           = array( 'label' => 'too short' );
	$scopes['qa_no_label']  = array( 'description' => 'no label' );
	$scopes['qa_not_array'] = 'x';
	return $scopes;
};
try {
	$before = Scopes::get_all_scopes();
	$caps0  = Scopes::get_scope_capabilities();
	$uid = (int) wp_insert_user(
		array(
			'user_login' => $tag . '_sub',
			'user_pass'  => wp_generate_password( 24 ),
			'user_email' => $tag . '_sub@example.invalid',
			'role'       => 'subscriber',
		)
	);
	add_filter( 'goldtwmcp_addon_scopes', $add );
	$all   = Scopes::get_all_scopes();
	$addon = Scopes::get_addon_scopes();
	$check( isset( $all[ $scope ] ) && 'QA: act on my own things' === $all[ $scope ]['label'] && 'QA description bold' === $all[ $scope ]['description'] && ! empty( $all[ $scope ]['addon'] ), 'A1 an add-on scope is listed with its own label and description (tags stripped)' );
	$check( $before['read'] === $all['read'] && $before['admin'] === $all['admin'] && ! isset( $addon['read'] ) && ! isset( $addon['admin'] ) && ! isset( $addon['offline_access'] ), 'A2 a built-in level cannot be replaced or re-labelled; reserved names are not taken' );
	$check( ! isset( $all['Bad-Name'] ) && ! isset( $all['ab'] ) && ! isset( $all['qa_no_label'] ) && ! isset( $all['qa_not_array'] ), 'A3 a badly named scope, one without a label and a non-array are ignored' );
	$caps = Scopes::get_scope_capabilities();
	$check( array( 'read' ) === $caps[ $scope ] && array( 'manage_options' ) === $caps['qa_cap_gated'] && $caps['admin'] === $caps0['admin'] && $caps['write'] === $caps0['write'], 'A4 an add-on scope is always gated (default: the capability "read"); the built-in gates are unchanged' );
	$check( Scopes::user_can_use_scope( $scope, $uid ) && ! Scopes::user_can_use_scope( $scope, 0 ) && ! Scopes::user_can_use_scope( 'qa_cap_gated', $uid ), 'A5 an account with a role may hold it; a guest may not; a capability-gated one follows its capability' );
	$check( array( 'read', $scope ) === Scopes::filter_for_user( array( 'read', 'write', 'delete', 'manage_users', 'admin', $scope, 'qa_cap_gated' ), $uid ), 'A6 a subscriber is granted read + the add-on scope — never write / delete / admin through it' );
	$check( Scopes::is_addon_scope( $scope ) && ! Scopes::is_addon_scope( 'read' ) && ! Scopes::is_addon_scope( 'nosuch' ), 'A7 is_addon_scope' );

	$oauth = new \GoldtWebMCP\OAuth\OAuth_Server();
	$check( $oauth->validate_scopes( 'claude-ai', array( 'read', $scope ) ) && ! $oauth->validate_scopes( 'claude-ai', array( 'read', 'nosuch' ) ) && ! $oauth->validate_scopes( 'no-such-client', array( $scope ) ), 'A8 a built-in app may ask for an add-on scope; an unknown scope and an unknown app are refused as before' );
	$made = Approved_Apps::create( 'QA app ' . $tag, array( 'https://qa.example.invalid/cb' ), array( 'read' ), false );
	$app  = is_array( $made ) ? (string) $made['client_id'] : '';
	$check( '' !== $app && $oauth->validate_scopes( $app, array( 'read' ) ) && ! $oauth->validate_scopes( $app, array( 'read', $scope ) ), 'A9 an app the administrator approved with "read" only may NOT ask for the add-on scope' );
	$made2 = Approved_Apps::create( 'QA app2 ' . $tag, array( 'https://qa.example.invalid/cb' ), array( 'read', $scope ), false );
	$app2  = is_array( $made2 ) ? (string) $made2['client_id'] : '';
	$check( '' !== $app2 && $oauth->validate_scopes( $app2, array( 'read', $scope ) ), 'A10 … and one approved with it may' );
	if ( '' !== $app2 ) {
		Approved_Apps::delete( $app2 );
	}
	remove_filter( 'goldtwmcp_addon_scopes', $add );
	$check( Scopes::get_all_scopes() === $before && ! Scopes::user_can_use_scope( 'admin', $uid ), 'A11 without the add-on the scope list is exactly as before' );
	$check( ! $oauth->validate_scopes( 'claude-ai', array( 'read', $scope ) ), 'A12 … and nobody may ask for the scope any more' );

	// The confirm address.
	$base = Confirmation::confirm_url( 'conf_x', $uid );
	$check( false !== strpos( $base, 'wp-admin/profile.php' ) && $base === Confirmation::confirm_url( 'conf_x', $uid, 'some.tool' ), 'C1 default: the confirm page in wp-admin (with or without a tool name)' );
	$own = static function ( $url, $id, $user, $tool ) {
		return 'qa.ownTool' === $tool ? home_url( '/my-account/?confirm=' . rawurlencode( $id ) ) : ( 'qa.evilTool' === $tool ? 'https://evil.example/confirm?id=' . $id : ( 'qa.jsTool' === $tool ? 'javascript:alert(1)' : $url ) );
	};
	add_filter( 'goldtwmcp_confirm_url', $own, 10, 4 );
	$check( home_url( '/my-account/?confirm=conf_x' ) === Confirmation::confirm_url( 'conf_x', $uid, 'qa.ownTool' ), 'C2 an add-on names its own page on this site for its own tool' );
	$check( $base === Confirmation::confirm_url( 'conf_x', $uid, 'qa.evilTool' ) && $base === Confirmation::confirm_url( 'conf_x', $uid, 'qa.jsTool' ) && $base === Confirmation::confirm_url( 'conf_x', $uid, 'other.tool' ) && $base === Confirmation::confirm_url( 'conf_x', $uid ), 'C3 an address on another host or with another scheme is ignored; other tools keep the wp-admin page' );
	remove_filter( 'goldtwmcp_confirm_url', $own, 10 );
} finally {
	remove_filter( 'goldtwmcp_addon_scopes', $add );
	global $wpdb;
	if ( '' !== $app ) {
		Approved_Apps::delete( $app );
	}
	if ( $uid ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$wpdb->delete( $wpdb->prefix . 'goldtwmcp_oauth_tokens', array( 'user_id' => $uid ) );
		$wpdb->delete( $wpdb->prefix . 'aiconnect_token_registry', array( 'user_id' => $uid ) );
		wp_delete_user( $uid );
	}
}
echo "\nRESULT: {$pass} passed, {$fail} failed\n";
