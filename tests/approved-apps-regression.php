<?php
/**
 * Approved apps (1.5.0) — admin-registered OAuth clients for n8n and other automation tools.
 * Live HTTP regression on DEV (or TESTS with APPS_TEST_BASE):
 *
 *   /workspace/bin/wp-site dev eval-file wp-content/plugins/goldt-webmcp-bridge/tests/approved-apps-regression.php
 *   APPS_TEST_BASE=https://tests.gold-t.co.il/wp1 /workspace/bin/wp-site tests eval-file …
 *
 * Creates its own contributor (never user 1, never an administrator), a 10-minute WordPress session of that
 * contributor for the real consent screen, and its own apps; removes all of them again. No e-mail leaves the
 * site. Secrets and tokens are never printed.
 *
 * Covers: redirect URI rules (https / loopback http only, exact, no wildcard), AS metadata (client_secret_basic /
 * client_secret_post next to none, no registration_endpoint), the real authorize → consent → approve → code flow
 * with PKCE S256 and iss, an unregistered redirect → 400 page without Location (also on deny), the token endpoint's
 * client authentication (none / wrong / Basic / post / mismatching body id → 401 / 400), refresh with and without
 * the secret, MCP tools/list + a read call with the app's token, a destructive call → pending_confirmation, the
 * built-in public client unaffected, the manifest not listing approved apps, delete → 401 on MCP + refresh refused.
 *
 * @package GoldtWebMCP
 */

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.NamingConventions.PrefixAllGlobals, WordPress.PHP.DevelopmentFunctions, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.PHP.DiscouragedPHPFunctions -- CLI test script (runs inside wp eval-file).
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

use GoldtWebMCP\MCP\Mcp_Metadata;
use GoldtWebMCP\OAuth\Approved_Apps;
use GoldtWebMCP\OAuth\OAuth_Server;

if ( ! class_exists( Approved_Apps::class ) ) {
	echo "SKIP approved apps are not in this build\n";
	return;
}
require_once ABSPATH . 'wp-admin/includes/user.php';
add_filter( 'pre_wp_mail', '__return_false' );

global $wpdb;
$base  = getenv( 'APPS_TEST_BASE' ) ? rtrim( getenv( 'APPS_TEST_BASE' ), '/' ) : untrailingslashit( home_url() );
$fail  = 0;
$pass  = 0;
$users = array();
$apps  = array();
$posts = array();
$check = static function ( $ok, $label ) use ( &$fail, &$pass ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	$ok ? ++$pass : ++$fail;
};
$req   = static function ( $method, $url, $body = null, array $headers = array() ) {
	$r = wp_remote_request(
		$url,
		array(
			'method'      => $method,
			'headers'     => $headers,
			'body'        => $body,
			'timeout'     => 60,
			'redirection' => 0,
			'sslverify'   => false,
		)
	);
	if ( is_wp_error( $r ) ) {
		return array(
			'code' => 0,
			'loc'  => '',
			'raw'  => $r->get_error_message(),
			'j'    => null,
			'h'    => array(),
		);
	}
	$raw = (string) wp_remote_retrieve_body( $r );
	return array(
		'code' => (int) wp_remote_retrieve_response_code( $r ),
		'loc'  => (string) wp_remote_retrieve_header( $r, 'location' ),
		'raw'  => $raw,
		'j'    => json_decode( $raw, true ),
		'h'    => wp_remote_retrieve_headers( $r ),
	);
};
$token_url = $base . '/api/aiconnect-oauth';
$authz_url = $base . '/?goldtwmcp_oauth_authorize=1';
$mcp_url   = $base . '/api/aiconnect-mcp';
$b64url    = static function ( $bin ) {
	return rtrim( strtr( base64_encode( $bin ), '+/', '-_' ), '=' );
};

try {
	// ---------------------------------------------------------------- redirect URI rules.
	$check( Approved_Apps::redirect_uri_valid( 'https://n8n.example.com/rest/oauth2-credential/callback' ), 'uri: https accepted' );
	$check( Approved_Apps::redirect_uri_valid( 'http://localhost:5678/rest/oauth2-credential/callback' ), 'uri: http://localhost (tool on this computer) accepted' );
	$check( Approved_Apps::redirect_uri_valid( 'http://127.0.0.1:5678/cb' ), 'uri: http://127.0.0.1 accepted' );
	$check( ! Approved_Apps::redirect_uri_valid( 'http://192.168.1.10:5678/rest/oauth2-credential/callback' ), 'uri: http on a LAN address refused' );
	$check( ! Approved_Apps::redirect_uri_valid( 'http://n8n.example.com/cb' ), 'uri: plain http on a public host refused' );
	$check( ! Approved_Apps::redirect_uri_valid( 'https://*.example.com/cb' ), 'uri: wildcard refused' );
	$check( ! Approved_Apps::redirect_uri_valid( 'https://n8n.example.com/cb#x' ), 'uri: fragment refused' );
	$check( ! Approved_Apps::redirect_uri_valid( 'https://user:pw@n8n.example.com/cb' ), 'uri: user-info refused' );
	$check( ! Approved_Apps::redirect_uri_valid( 'javascript:alert(1)' ) && ! Approved_Apps::redirect_uri_valid( '/relative/cb' ), 'uri: javascript: / relative refused' );
	$parsed = Approved_Apps::parse_uris( "https://a.example/cb\n\nhttps://a.example/cb\nhttp://10.0.0.5/cb" );
	$check( array( 'https://a.example/cb' ) === $parsed['uris'] && array( 'http://10.0.0.5/cb' ) === $parsed['invalid'], 'uri list: duplicates merged, invalid line reported' );

	// ---------------------------------------------------------------- metadata.
	$asm = $req( 'GET', $base . '/api/aiconnect-oauth/.well-known/openid-configuration' );
	$am  = (array) ( $asm['j']['token_endpoint_auth_methods_supported'] ?? array() );
	$check( 200 === $asm['code'] && in_array( 'none', $am, true ) && in_array( 'client_secret_basic', $am, true ) && in_array( 'client_secret_post', $am, true ), 'AS metadata: none + client_secret_basic + client_secret_post' );
	$check( ! isset( $asm['j']['registration_endpoint'] ), 'AS metadata: still no registration_endpoint (no DCR)' );
	$check( array( 'S256' ) === ( $asm['j']['code_challenge_methods_supported'] ?? null ), 'AS metadata: PKCE S256 only' );

	// ---------------------------------------------------------------- fixtures.
	$login = 'qa_apps_contrib_' . wp_generate_password( 6, false, false );
	$uid   = wp_insert_user(
		array(
			'user_login' => $login,
			'user_pass'  => wp_generate_password( 24 ),
			'user_email' => $login . '@example.invalid',
			'role'       => 'contributor',
		)
	);
	if ( is_wp_error( $uid ) ) {
		throw new \RuntimeException( 'fixture user' );
	}
	$users[] = (int) $uid;
	$check( 1 !== (int) $uid && ! user_can( $uid, 'manage_options' ), 'fixture: contributor, not user 1, not an administrator' );
	$draft   = wp_insert_post(
		array(
			'post_title'  => 'Approved apps confirm target',
			'post_status' => 'draft',
			'post_author' => $uid,
		)
	);
	$posts[] = (int) $draft;

	$callback = 'https://n8n.example.invalid/rest/oauth2-credential/callback';
	$app      = Approved_Apps::create( 'QA n8n', array( $callback, 'http://localhost:5678/rest/oauth2-credential/callback' ), array( 'read', 'write', 'delete' ), true );
	if ( is_wp_error( $app ) ) {
		throw new \RuntimeException( 'create app: ' . $app->get_error_code() );
	}
	$apps[] = $app['client_id'];
	$check( Approved_Apps::is_app_id( $app['client_id'] ) && 0 === strpos( $app['client_secret'], 'gwcs_' ), 'create: client id app-… and a gwcs_ secret' );
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}goldtwmcp_oauth_clients WHERE client_id = %s", $app['client_id'] ), ARRAY_A );
	$check( $row && hash( 'sha256', $app['client_secret'] ) === $row['client_secret_hash'] && false === strpos( wp_json_encode( $row ), $app['client_secret'] ), 'create: only the SHA-256 of the secret is stored' );
	$check( is_wp_error( Approved_Apps::create( 'x', array( 'http://evil.example/cb' ), array( 'read' ), true ) ), 'create: refused without a valid callback URL' );
	$check( is_wp_error( Approved_Apps::create( '', array( $callback ), array( 'read' ), true ) ), 'create: refused without a name' );
	$check( is_wp_error( Approved_Apps::create( 'x', array( $callback ), array( 'bogus' ), true ) ), 'create: refused without a known scope' );
	$pub = Approved_Apps::create( 'QA public app', array( $callback ), array( 'read' ), false );
	$apps[] = $pub['client_id'];
	$check( '' === $pub['client_secret'], 'create: public app has no secret' );

	// ---------------------------------------------------------------- real consent screen (contributor session).
	$mgr     = WP_Session_Tokens::get_instance( $uid );
	$expires = time() + 10 * MINUTE_IN_SECONDS;
	$session = $mgr->create( $expires );
	$cookie  = SECURE_AUTH_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( $uid, $expires, 'secure_auth', $session ) ) . '; '
		. AUTH_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( $uid, $expires, 'auth', $session ) ) . '; '
		. LOGGED_IN_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( $uid, $expires, 'logged_in', $session ) );

	$flow = static function ( $client_id, $redirect, $scope, $approve = true ) use ( $req, $authz_url, $cookie, $b64url ) {
		$verifier = $b64url( random_bytes( 32 ) );
		$state    = bin2hex( random_bytes( 8 ) );
		$url      = $authz_url . '&' . http_build_query(
			array(
				'client_id'             => $client_id,
				'redirect_uri'          => $redirect,
				'response_type'         => 'code',
				'scope'                 => $scope,
				'state'                 => $state,
				'code_challenge'        => $b64url( hash( 'sha256', $verifier, true ) ),
				'code_challenge_method' => 'S256',
			)
		);
		$page     = $req( 'GET', $url, null, array( 'Cookie' => $cookie ) );
		$nonce    = preg_match( '/name="_wpnonce" value="([a-f0-9]+)"/', $page['raw'], $m ) ? $m[1] : '';
		$out      = array(
			'page'     => $page,
			'verifier' => $verifier,
			'state'    => $state,
			'code'     => '',
			'loc'      => '',
		);
		if ( '' === $nonce ) {
			return $out;
		}
		$post       = $req(
			'POST',
			$url,
			array(
				'_wpnonce'                                => $nonce,
				$approve ? 'goldtwmcp_oauth_approve' : 'goldtwmcp_oauth_deny' => '1',
			),
			array( 'Cookie' => $cookie )
		);
		$out['loc'] = $post['loc'];
		parse_str( (string) wp_parse_url( $post['loc'], PHP_URL_QUERY ), $q );
		$out['code'] = (string) ( $q['code'] ?? '' );
		$out['q']    = $q;
		return $out;
	};

	$f = $flow( $app['client_id'], $callback, 'read write delete' );
	$check( 200 === $f['page']['code'] && false !== strpos( $f['page']['raw'], 'QA n8n' ) && false !== strpos( $f['page']['raw'], 'n8n.example.invalid' ), 'consent: the app name and the return host are shown to the signed-in contributor' );
	$check( '' !== $f['code'] && 0 === strpos( $f['loc'], $callback . '?' ) && ( $f['q']['state'] ?? '' ) === $f['state'] && Mcp_Metadata::issuer() === ( $f['q']['iss'] ?? '' ), 'approve: 302 to the registered callback with code, state and iss' );

	// Unregistered redirect → error page, no redirect (approve and deny).
	$bad = $req( 'GET', $authz_url . '&' . http_build_query( array( 'client_id' => $app['client_id'], 'redirect_uri' => 'https://evil.example/cb', 'response_type' => 'code', 'code_challenge' => 'x', 'code_challenge_method' => 'S256' ) ), null, array( 'Cookie' => $cookie ) );
	$check( 400 === $bad['code'] && '' === $bad['loc'], 'authorize: callback URL the admin did not add → 400 page, no Location (SEC-22)' );
	$bad2 = $req( 'POST', $authz_url . '&' . http_build_query( array( 'client_id' => $app['client_id'], 'redirect_uri' => 'https://evil.example/cb', 'response_type' => 'code', 'code_challenge' => 'x', 'code_challenge_method' => 'S256' ) ), array( 'goldtwmcp_oauth_deny' => '1' ), array( 'Cookie' => $cookie ) );
	$check( 400 === $bad2['code'] && '' === $bad2['loc'], 'deny with an unregistered callback URL → 400 page, no Location' );
	$bad3 = $req( 'GET', $authz_url . '&' . http_build_query( array( 'client_id' => $app['client_id'], 'redirect_uri' => $callback . '/x', 'response_type' => 'code', 'code_challenge' => 'x', 'code_challenge_method' => 'S256' ) ), null, array( 'Cookie' => $cookie ) );
	$check( 400 === $bad3['code'] && '' === $bad3['loc'], 'authorize: callback URL with an extra path segment → 400 (exact match)' );
	$plain = $req( 'GET', $authz_url . '&' . http_build_query( array( 'client_id' => $app['client_id'], 'redirect_uri' => $callback, 'response_type' => 'code', 'code_challenge' => 'abc', 'code_challenge_method' => 'plain' ) ), null, array( 'Cookie' => $cookie ) );
	$check( 400 === $plain['code'] && '' === $plain['loc'], 'authorize: PKCE plain refused for an approved app' );

	// ---------------------------------------------------------------- token endpoint: client authentication.
	$form  = static function ( array $p ) {
		return http_build_query( $p );
	};
	$fh    = array( 'Content-Type' => 'application/x-www-form-urlencoded' );
	$basic = static function ( $id, $secret ) {
		return 'Basic ' . base64_encode( rawurlencode( $id ) . ':' . rawurlencode( $secret ) );
	};
	$codep = array(
		'grant_type'    => 'authorization_code',
		'code'          => $f['code'],
		'redirect_uri'  => $callback,
		'code_verifier' => $f['verifier'],
	);
	$r = $req( 'POST', $token_url, $form( $codep + array( 'client_id' => $app['client_id'] ) ), $fh );
	$check( 401 === $r['code'] && 'invalid_client' === ( $r['j']['error'] ?? '' ) && false !== stripos( (string) ( $r['h']['www-authenticate'] ?? '' ), 'basic' ), 'token: confidential app without its secret → 401 invalid_client + WWW-Authenticate: Basic' );
	$r = $req( 'POST', $token_url, $form( $codep ), $fh + array( 'Authorization' => $basic( $app['client_id'], 'gwcs_wrong' ) ) );
	$check( 401 === $r['code'] && 'invalid_client' === ( $r['j']['error'] ?? '' ), 'token: wrong secret (Basic) → 401 invalid_client' );
	$r = $req( 'POST', $token_url, $form( $codep + array( 'client_id' => $pub['client_id'] ) ), $fh + array( 'Authorization' => $basic( $app['client_id'], $app['client_secret'] ) ) );
	$check( 400 === $r['code'] && 'invalid_request' === ( $r['j']['error'] ?? '' ), 'token: body client_id differs from the Basic header → 400 invalid_request' );
	$r = $req( 'POST', $token_url, $form( array_merge( $codep, array( 'code_verifier' => $b64url( random_bytes( 32 ) ) ) ) ), $fh + array( 'Authorization' => $basic( $app['client_id'], $app['client_secret'] ) ) );
	$check( 400 === $r['code'] && 'invalid_grant' === ( $r['j']['error'] ?? '' ), 'token: right secret but wrong PKCE verifier → invalid_grant' );
	$r = $req( 'POST', $token_url, $form( $codep ), $fh + array( 'Authorization' => $basic( $app['client_id'], $app['client_secret'] ) ) );
	$tok = (array) $r['j'];
	$check( 200 === $r['code'] && ! empty( $tok['access_token'] ) && ! empty( $tok['refresh_token'] ) && 'no-store' === (string) ( $r['h']['cache-control'] ?? '' ), 'token: client_secret_basic (client id only in the header, as n8n sends it) → 200 access + refresh token, no-store' );
	$granted = explode( ' ', (string) ( $tok['scope'] ?? '' ) );
	$check( ! in_array( 'delete', $granted, true ) || user_can( $uid, 'delete_posts' ), 'token: scopes capped by the contributor\'s own role' );
	$r = $req( 'POST', $token_url, $form( $codep ), $fh + array( 'Authorization' => $basic( $app['client_id'], $app['client_secret'] ) ) );
	$check( 400 === $r['code'] && 'invalid_grant' === ( $r['j']['error'] ?? '' ), 'token: the same code twice → invalid_grant' );

	$f2 = $flow( $app['client_id'], 'http://localhost:61234/rest/oauth2-credential/callback', 'read' );
	$check( '' !== $f2['code'] && 0 === strpos( $f2['loc'], 'http://localhost:61234/' ), 'authorize: registered http://localhost callback matches on another port (RFC 8252 loopback rule)' );
	$r = $req( 'POST', $token_url, $form( array( 'grant_type' => 'authorization_code', 'code' => $f2['code'], 'redirect_uri' => 'http://localhost:61234/rest/oauth2-credential/callback', 'code_verifier' => $f2['verifier'], 'client_id' => $app['client_id'], 'client_secret' => $app['client_secret'] ) ), $fh );
	$check( 200 === $r['code'] && ! empty( $r['j']['access_token'] ), 'token: client_secret_post → 200' );
	if ( ! empty( $r['j']['access_token'] ) ) {
		( new OAuth_Server() )->revoke_token( (string) $r['j']['access_token'] );
	}

	// REST route variant (application passwords must not swallow the Basic header).
	$f3 = $flow( $app['client_id'], $callback, 'read' );
	$r  = $req( 'POST', rest_url( 'goldt-webmcp-bridge/v1/oauth/token' ), $form( array( 'grant_type' => 'authorization_code', 'code' => $f3['code'], 'redirect_uri' => $callback, 'code_verifier' => $f3['verifier'] ) ), $fh + array( 'Authorization' => $basic( $app['client_id'], $app['client_secret'] ) ) );
	$check( 200 === $r['code'] && ! empty( $r['j']['access_token'] ), 'token (REST route): client_secret_basic → 200' );
	if ( ! empty( $r['j']['access_token'] ) ) {
		( new OAuth_Server() )->revoke_token( (string) $r['j']['access_token'] );
	}

	// Public approved app: PKCE alone.
	$f4 = $flow( $pub['client_id'], $callback, 'read' );
	$r  = $req( 'POST', $token_url, $form( array( 'grant_type' => 'authorization_code', 'code' => $f4['code'], 'redirect_uri' => $callback, 'code_verifier' => $f4['verifier'], 'client_id' => $pub['client_id'] ) ), $fh );
	$check( 200 === $r['code'] && ! empty( $r['j']['access_token'] ), 'token: public approved app with PKCE only → 200' );
	if ( ! empty( $r['j']['access_token'] ) ) {
		( new OAuth_Server() )->revoke_token( (string) $r['j']['access_token'] );
	}

	// Built-in public client unaffected (code minted directly; claude-ai has no secret).
	$v    = $b64url( random_bytes( 32 ) );
	$code = ( new OAuth_Server() )->create_authorization_code( 'claude-ai', $uid, 'https://claude.ai/api/mcp/auth_callback', $b64url( hash( 'sha256', $v, true ) ), 'S256', array( 'read' ) );
	$r    = $req( 'POST', $token_url, $form( array( 'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback', 'code_verifier' => $v, 'client_id' => 'claude-ai' ) ), $fh );
	$check( 200 === $r['code'] && ! empty( $r['j']['access_token'] ), 'token: built-in public client claude-ai unchanged (no secret needed)' );
	if ( ! empty( $r['j']['access_token'] ) ) {
		( new OAuth_Server() )->revoke_token( (string) $r['j']['access_token'] );
	}

	// ---------------------------------------------------------------- MCP with the app's token.
	$mcp = static function ( $access, $method, array $params = array(), $id = 1 ) use ( $req, $mcp_url ) {
		$body = array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'method'  => $method,
		);
		if ( $params ) {
			$body['params'] = $params;
		}
		return $req(
			'POST',
			$mcp_url,
			wp_json_encode( $body ),
			array(
				'Content-Type'         => 'application/json',
				'Accept'               => 'application/json, text/event-stream',
				'MCP-Protocol-Version' => '2025-06-18',
				'Authorization'        => 'Bearer ' . $access,
			)
		);
	};
	$access = (string) ( $tok['access_token'] ?? '' );
	$r      = $mcp( $access, 'initialize', array( 'protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => array( 'name' => 'qa', 'version' => '1' ) ) );
	$check( 200 === $r['code'] && isset( $r['j']['result']['serverInfo'] ), 'MCP: initialize with the app\'s token' );
	$r     = $mcp( $access, 'tools/list', array(), 2 );
	$names = array_column( (array) ( $r['j']['result']['tools'] ?? array() ), 'name' );
	$check( 200 === $r['code'] && in_array( 'wordpress.listActionLog', $names, true ), 'MCP: tools/list (' . count( $names ) . ' tools for the contributor)' );
	$r = $mcp( $access, 'tools/call', array( 'name' => 'wordpress.listActionLog', 'arguments' => array( 'limit' => 1 ) ), 3 );
	$check( 200 === $r['code'] && false === ( $r['j']['result']['isError'] ?? true ), 'MCP: read tool works with the app\'s token' );
	$audit = $wpdb->get_row( $wpdb->prepare( "SELECT client_id, channel FROM {$wpdb->prefix}goldtwmcp_audit_log WHERE user_id = %d ORDER BY log_id DESC LIMIT 1", $uid ), ARRAY_A );
	$check( $audit && $app['client_id'] === $audit['client_id'] && 'mcp' === $audit['channel'], 'audit: row with the app\'s client id, channel mcp' );
	if ( in_array( 'wordpress.deletePost', $names, true ) ) {
		$r  = $mcp( $access, 'tools/call', array( 'name' => 'wordpress.deletePost', 'arguments' => array( 'post_id' => (int) $draft, 'force' => true ) ), 4 );
		$sc = (array) ( $r['j']['result']['structuredContent'] ?? array() );
		$check( 200 === $r['code'] && 'pending_confirmation' === ( $sc['status'] ?? '' ) && get_post( $draft ), 'MCP: destructive tool → pending_confirmation, the draft is still there' );
	} else {
		echo "SKIP destructive call: wordpress.deletePost is not offered on this site (Pro tool)\n";
	}

	// ---------------------------------------------------------------- refresh.
	$rp = array(
		'grant_type'    => 'refresh_token',
		'refresh_token' => (string) ( $tok['refresh_token'] ?? '' ),
	);
	$r  = $req( 'POST', $token_url, $form( $rp + array( 'client_id' => $app['client_id'] ) ), $fh );
	$check( 401 === $r['code'] && 'invalid_client' === ( $r['j']['error'] ?? '' ), 'refresh: without the secret → 401 invalid_client' );
	$r    = $req( 'POST', $token_url, $form( $rp ), $fh + array( 'Authorization' => $basic( $app['client_id'], $app['client_secret'] ) ) );
	$tok2 = (array) $r['j'];
	$check( 200 === $r['code'] && ! empty( $tok2['access_token'] ) && $tok2['access_token'] !== $access, 'refresh: client_secret_basic → 200, new pair' );
	$r = $mcp( $access, 'tools/list', array(), 5 );
	$check( 401 === $r['code'], 'refresh: the old access token stops working (401)' );
	$r = $mcp( (string) ( $tok2['access_token'] ?? '' ), 'tools/call', array( 'name' => 'wordpress.listActionLog', 'arguments' => array( 'limit' => 1 ) ), 6 );
	$check( 200 === $r['code'] && false === ( $r['j']['result']['isError'] ?? true ), 'refresh: the new access token works on MCP' );

	// ---------------------------------------------------------------- manifest.
	$m    = $req( 'GET', $base . '/api/aiconnect-manifest' );
	$keys = array_keys( (array) ( $m['j']['auth']['registered_clients'] ?? array() ) );
	$check( 200 === $m['code'] && ! in_array( $app['client_id'], $keys, true ) && in_array( 'claude-ai', $keys, true ), 'manifest: approved apps are not published in registered_clients' );

	// ---------------------------------------------------------------- delete.
	$n = Approved_Apps::delete( $app['client_id'] );
	$check( $n >= 1, 'delete: the app\'s live connections are revoked (' . $n . ')' );
	$r = $mcp( (string) ( $tok2['access_token'] ?? '' ), 'tools/list', array(), 7 );
	$check( 401 === $r['code'], 'delete: its access token → 401 on MCP' );
	$r = $req( 'POST', $token_url, $form( array( 'grant_type' => 'refresh_token', 'refresh_token' => (string) ( $tok2['refresh_token'] ?? '' ) ) ), $fh + array( 'Authorization' => $basic( $app['client_id'], $app['client_secret'] ) ) );
	$check( in_array( $r['code'], array( 400, 401 ), true ) && empty( $r['j']['access_token'] ), 'delete: its refresh token is refused' );
	$r = $req( 'GET', $authz_url . '&' . http_build_query( array( 'client_id' => $app['client_id'], 'redirect_uri' => $callback, 'response_type' => 'code', 'code_challenge' => 'x', 'code_challenge_method' => 'S256' ) ), null, array( 'Cookie' => $cookie ) );
	$check( 400 === $r['code'] && '' === $r['loc'], 'delete: authorize for the deleted app → 400 page, no redirect' );
	$check( -1 === Approved_Apps::delete( 'claude-ai' ), 'delete: a built-in client can never be deleted here' );
} catch ( \Throwable $e ) {
	echo 'FAIL exception: ' . $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() . "\n";
	++$fail;
} finally {
	foreach ( $apps as $a ) {
		Approved_Apps::delete( $a );
	}
	foreach ( $posts as $p ) {
		wp_delete_post( $p, true );
	}
	foreach ( $users as $u ) {
		WP_Session_Tokens::get_instance( $u )->destroy_all();
		OAuth_Server::revoke_tokens_of_user( $u );
		wp_delete_user( $u );
	}
}
echo "\n{$pass} passed, {$fail} failed\n";
