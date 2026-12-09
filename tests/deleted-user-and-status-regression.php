<?php
/**
 * Regression (1.3.0, QA round 646 findings):
 *  1. A token of a deleted user is refused — validate_token / the tool endpoint answer 401
 *     (invalid_token), a refresh answers invalid_grant — instead of running as a guest.
 *  2. Deleting a user (delete_user hook, the path wp-admin / REST / WP-CLI take) revokes the
 *     user's access + refresh tokens and unused authorization codes.
 *  3. listPosts / listPages with an unsupported status (trash, a typo) answer 400 with the
 *     allowed values instead of silently listing published posts.
 * Creates its own users / posts / tokens and deletes them again. Never touches user 1.
 *
 *   wp-site dev eval-file wp-content/plugins/goldt-webmcp-bridge/tests/deleted-user-and-status-regression.php
 *
 * @package GoldtWebMCP
 */

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.NamingConventions.PrefixAllGlobals, WordPress.PHP.DiscouragedPHPFunctions, WordPress.PHP.DevelopmentFunctions, WordPress.DB.DirectDatabaseQuery, WordPress.Security.ValidatedSanitizedInput -- CLI test script (runs inside wp eval-file).
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
if ( ! function_exists( 'goldtwmcp_tool_gateway' ) || ! class_exists( '\GoldtWebMCP\OAuth\OAuth_Server' ) ) {
	echo "SKIP Goldnat AI Connect is not active\n";
	return;
}
require_once ABSPATH . 'wp-admin/includes/user.php';

global $wpdb;
$gw     = goldtwmcp_tool_gateway();
$server = new \GoldtWebMCP\OAuth\OAuth_Server();
$fail   = 0;
$pass   = 0;
$users  = array();
$posts  = array();
$check  = static function ( $ok, $label ) use ( &$fail, &$pass ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	$ok ? ++$pass : ++$fail;
};
$user = static function ( $role ) use ( &$users ) {
	$login = 'qa_deluser_' . $role . '_' . wp_generate_password( 6, false, false );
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
$row = static function ( $token ) use ( $wpdb ) {
	return $wpdb->get_row( $wpdb->prepare( "SELECT revoked_at, refresh_token FROM {$wpdb->prefix}goldtwmcp_oauth_tokens WHERE token = %s", $token ) );
};
$call = static function ( $uid, $tool, array $args = array() ) use ( $gw ) {
	return $gw->call_as( $uid, $tool, $args, array( 'caller' => 'qa-deluser', 'rate_bucket' => 'qa-deluser-' . wp_generate_password( 6, false, false ) ) );
};
$hook = array( '\GoldtWebMCP\OAuth\OAuth_Server', 'on_delete_user' );
$old_auth = $_SERVER['HTTP_AUTHORIZATION'] ?? null;

try {
	// ── 1. token of a user deleted WITHOUT our hook (e.g. a row removed by another tool) ──
	$check( false !== has_action( 'delete_user', $hook ) && false !== has_action( 'wpmu_delete_user', $hook ), 'hooks: delete_user + wpmu_delete_user revoke the tokens' );

	$u1 = $user( 'subscriber' );
	$t1 = $server->create_access_token( 'claude-ai', $u1, array( 'read' ) );
	$check( is_array( $t1 ) && is_array( $server->validate_token( $t1['access_token'] ) ), 'live user: token is valid' );

	remove_action( 'delete_user', $hook );
	wp_delete_user( $u1 );
	add_action( 'delete_user', $hook );
	$check( null !== $row( $t1['access_token'] ) && null === $row( $t1['access_token'] )->revoked_at, 'precondition: user gone, token row still active (hook bypassed)' );

	$v = $server->validate_token( $t1['access_token'] );
	$check( is_wp_error( $v ) && 'invalid_token' === $v->get_error_code(), 'deleted user: validate_token -> invalid_token' );
	$check( null !== $row( $t1['access_token'] )->revoked_at, 'deleted user: the token is revoked on first sight' );

	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $t1['access_token'];
	$bearer = new \GoldtWebMCP\OAuth\Bearer_Auth();
	$a      = $bearer->authenticate_request();
	$check( is_wp_error( $a ) && 401 === ( $a->get_error_data()['status'] ?? 0 ) && 'rest_invalid_token' === $a->get_error_code(), 'deleted user: tool endpoint auth -> 401 (WWW-Authenticate error="invalid_token")' );
	$check( 0 === get_current_user_id() || $u1 !== get_current_user_id(), 'deleted user: no user context is set' );

	$r = $server->exchange_refresh_token( $t1['refresh_token'], 'claude-ai' );
	$check( is_wp_error( $r ) && 'invalid_grant' === $r->get_error_code(), 'deleted user: refresh -> invalid_grant (no new pair)' );

	// Same, but the refresh comes first (the access token was never used after the deletion).
	$u2 = $user( 'author' );
	$t2 = $server->create_access_token( 'claude-ai', $u2, array( 'read', 'write' ) );
	remove_action( 'delete_user', $hook );
	wp_delete_user( $u2 );
	add_action( 'delete_user', $hook );
	$r = $server->exchange_refresh_token( $t2['refresh_token'], 'claude-ai' );
	$check( is_wp_error( $r ) && 'invalid_grant' === $r->get_error_code(), 'deleted user: refresh before any call -> invalid_grant' );
	$check( null !== $row( $t2['access_token'] )->revoked_at, 'deleted user: refresh attempt revokes the pair' );

	// ── 2. normal deletion: the hook revokes everything at once ──
	$u3 = $user( 'editor' );
	$t3 = $server->create_access_token( 'claude-ai', $u3, array( 'read' ) );
	$t4 = $server->create_access_token( 'goldnat-master', $u3, array( 'read' ) );
	$u4 = $user( 'subscriber' );
	$t5 = $server->create_access_token( 'claude-ai', $u4, array( 'read' ) );
	wp_delete_user( $u3 );
	$check( null !== $row( $t3['access_token'] )->revoked_at && null !== $row( $t4['access_token'] )->revoked_at, 'wp_delete_user: every token of the user is revoked (both clients)' );
	$check( \GoldtWebMCP\OAuth\Token_Registry::is_revoked( $t3['access_token'] ), 'wp_delete_user: token registry row revoked too' );
	$check( null === $row( $t5['access_token'] )->revoked_at && is_array( $server->validate_token( $t5['access_token'] ) ), 'wp_delete_user: tokens of other users untouched' );

	// ── 3. listPosts / listPages: unsupported status -> 400 with the allowed values ──
	$ed = $user( 'editor' );
	$pid = wp_insert_post(
		array(
			'post_title'  => 'QA deluser trash ' . wp_generate_password( 6, false, false ),
			'post_status' => 'trash',
			'post_author' => $ed,
		)
	);
	$posts[] = (int) $pid;
	foreach ( array( 'wordpress.listPosts', 'wordpress.listPages' ) as $tool ) {
		foreach ( array( 'trash', 'publishd', 'auto-draft' ) as $bad ) {
			$r = $call( $ed, $tool, array( 'status' => $bad ) );
			$check(
				! $r['success'] && 400 === $r['status'] && 'rest_invalid_param' === ( $r['error']['code'] ?? '' ) && false !== strpos( (string) ( $r['error']['message'] ?? '' ), 'publish, future, draft, pending, private, any' ),
				$tool . ' status=' . $bad . ' -> 400 rest_invalid_param with the allowed values'
			);
		}
		foreach ( array( null, '', 'publish', 'draft', 'any' ) as $ok ) {
			$args = null === $ok ? array() : array( 'status' => $ok );
			$r    = $call( $ed, $tool, $args );
			$check( $r['success'], $tool . ' status=' . var_export( $ok, true ) . ' -> 200' );
		}
	}
	$r   = $call( $ed, 'wordpress.listPosts', array( 'status' => 'any', 'per_page' => 100 ) );
	$ids = array_map( static fn( $p ) => (int) $p['id'], (array) ( $r['result']['data']['posts'] ?? array() ) );
	$check( ! in_array( (int) $pid, $ids, true ), 'listPosts status=any never lists a trashed post' );
} catch ( \Throwable $e ) {
	$check( false, 'exception: ' . $e->getMessage() );
} finally {
	if ( null === $old_auth ) {
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
	} else {
		$_SERVER['HTTP_AUTHORIZATION'] = $old_auth;
	}
	foreach ( $posts as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( $users as $id ) {
		if ( get_userdata( $id ) ) {
			wp_delete_user( $id );
		}
	}
	// Token rows of the fixture users (all revoked by now) are removed, so the registry stays clean.
	foreach ( $users as $id ) {
		\GoldtWebMCP\OAuth\Token_Registry::delete_all_for_user( $id );
		$wpdb->delete( $wpdb->prefix . 'goldtwmcp_oauth_tokens', array( 'user_id' => $id ), array( '%d' ) );
	}
}
echo "\n{$pass} passed, {$fail} failed\n";
if ( $fail > 0 ) {
	exit( 1 );
}
