<?php
/**
 * Native remote MCP endpoint (1.4.0, servio-mcp-v1) — live HTTP regression on DEV.
 *
 *   sudo -u wordpress-dev wp eval-file wp-content/plugins/goldt-webmcp-bridge/tests/mcp-endpoint-regression.php
 *
 * Talks HTTP to the local site (MCP_TEST_BASE, default http://localhost:8081). Creates its own users
 * (never user 1), tokens, a post + comments and removes them again. No e-mail leaves the site.
 * Tokens are never printed.
 *
 * Spec: /workspace/.specs/NATIVE-MCP-ENDPOINT-SPEC.md §9.
 *
 * @package GoldtWebMCP
 */

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.NamingConventions.PrefixAllGlobals, WordPress.PHP.DevelopmentFunctions, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- CLI test script (runs inside wp eval-file).
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

use GoldtWebMCP\MCP\Mcp_Metadata;
use GoldtWebMCP\MCP\Mcp_Server;
use GoldtWebMCP\OAuth\Cimd;
use GoldtWebMCP\OAuth\OAuth_Server;
use GoldtWebMCP\Core\Audit_Log;
use GoldtWebMCP\Core\Confirmation;

if ( ! class_exists( Mcp_Server::class ) ) {
	echo "SKIP native MCP endpoint is not in this build\n";
	return;
}
require_once ABSPATH . 'wp-admin/includes/user.php';
add_filter( 'pre_wp_mail', '__return_false' );

global $wpdb;
$base  = getenv( 'MCP_TEST_BASE' ) ? rtrim( getenv( 'MCP_TEST_BASE' ), '/' ) : 'http://localhost:8081';
$url   = $base . '/api/aiconnect-mcp';
$fail  = 0;
$pass  = 0;
$users = array();
$posts = array();
$cimd  = array();
$check = static function ( $ok, $label ) use ( &$fail, &$pass ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	$ok ? ++$pass : ++$fail;
};
$user  = static function ( $role ) use ( &$users ) {
	$login = 'qa_mcp_' . $role . '_' . wp_generate_password( 6, false, false );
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
$token = static function ( $uid, array $scopes, $client = 'claude-ai' ) {
	$t = ( new OAuth_Server() )->create_access_token( $client, $uid, $scopes, 'oauth' );
	if ( ! is_array( $t ) ) {
		throw new \RuntimeException( 'fixture token' );
	}
	return (string) $t['access_token'];
};
/**
 * One HTTP request to the endpoint.
 */
$http = static function ( $tok, $body, array $headers = array(), $method = 'POST', $target = null ) use ( $url ) {
	$h = array_merge(
		array(
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json, text/event-stream',
		),
		$headers
	);
	if ( $tok ) {
		$h['Authorization'] = 'Bearer ' . $tok;
	}
	$r = wp_remote_request(
		$target ? $target : $url,
		array(
			'method'      => $method,
			'headers'     => $h,
			'body'        => 'POST' === $method ? ( is_string( $body ) ? $body : wp_json_encode( $body ) ) : null,
			'timeout'     => 60,
			'redirection' => 0,
		)
	);
	if ( is_wp_error( $r ) ) {
		return array(
			'code' => 0,
			'h'    => array(),
			'raw'  => $r->get_error_message(),
			'j'    => null,
		);
	}
	$raw = (string) wp_remote_retrieve_body( $r );
	return array(
		'code' => (int) wp_remote_retrieve_response_code( $r ),
		'h'    => wp_remote_retrieve_headers( $r ),
		'raw'  => $raw,
		'j'    => json_decode( $raw, true ),
	);
};
$rid    = 0;
$legacy = static function ( $tok, $method, array $params = array() ) use ( $http, &$rid ) {
	$body = array(
		'jsonrpc' => '2.0',
		'id'      => ++$rid,
		'method'  => $method,
	);
	if ( $params ) {
		$body['params'] = $params;
	}
	return $http( $tok, $body, array( 'MCP-Protocol-Version' => '2025-06-18' ) );
};
$modern = static function ( $tok, $method, array $params = array(), array $caps = array(), array $hdr_override = array() ) use ( $http, &$rid ) {
	$params['_meta'] = array(
		'io.modelcontextprotocol/protocolVersion'    => '2026-07-28',
		'io.modelcontextprotocol/clientInfo'         => array(
			'name'    => 'goldnat-qa',
			'version' => '1',
		),
		'io.modelcontextprotocol/clientCapabilities' => $caps ? $caps : new \stdClass(),
	);
	$headers = array(
		'MCP-Protocol-Version' => '2026-07-28',
		'Mcp-Method'           => $method,
	);
	if ( isset( $params['name'] ) ) {
		$headers['Mcp-Name'] = $params['name'];
	}
	foreach ( $hdr_override as $k => $v ) {
		if ( null === $v ) {
			unset( $headers[ $k ] );
		} else {
			$headers[ $k ] = $v;
		}
	}
	return $http(
		$tok,
		array(
			'jsonrpc' => '2.0',
			'id'      => ++$rid,
			'method'  => $method,
			'params'  => $params,
		),
		$headers
	);
};
$hdr    = static function ( $res, $name ) {
	$h = $res['h'];
	if ( is_object( $h ) && method_exists( $h, 'offsetGet' ) ) {
		$v = $h->offsetGet( $name );
		return is_array( $v ) ? implode( ', ', $v ) : (string) $v;
	}
	return '';
};
$audit_rows = static function ( $uid, $since ) use ( $wpdb ) {
	Audit_Log::flush();
	return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Audit_Log::table() . ' WHERE user_id = %d AND log_date >= %d ORDER BY log_id', $uid, $since ), ARRAY_A );
};

try {
	$t0      = time() - 2;
	$admin   = $user( 'administrator' );
	$editor  = $user( 'editor' );
	$sub     = $user( 'subscriber' );
	$t_admin = $token( $admin, array( 'read', 'write', 'delete', 'manage_users', 'admin' ) );
	$t_read  = $token( $editor, array( 'read' ) );
	$t_sub   = $token( $sub, array( 'read' ) );

	// ------------------------------------------------------------ discovery.
	// Discovery URLs relative to the site (the test talks to $base, the site's home may be another host).
	$home_path = static function ( $u ) {
		return (string) substr( (string) $u, strlen( untrailingslashit( home_url() ) ) );
	};
	$iss_path  = $home_path( Mcp_Metadata::issuer() );
	$check( '/api/aiconnect-oauth' === $iss_path, 'issuer = {home}/api/aiconnect-oauth (own path: another plugin\'s OAuth server at the bare home URL cannot shadow ours)' );
	$check( '/.well-known/oauth-protected-resource/api/aiconnect-mcp' === $home_path( Mcp_Metadata::prm_url() ), 'WWW-Authenticate PRM pointer = RFC 9728 path-insertion form for the endpoint' );
	$prm = $http( null, null, array(), 'GET', $base . $home_path( Mcp_Metadata::prm_url() ) );
	$check( 200 === $prm['code'] && Mcp_Metadata::endpoint_url() === ( $prm['j']['resource'] ?? '' ), 'PRM: 200, resource = the MCP endpoint URL' );
	$check( array( Mcp_Metadata::issuer() ) === ( $prm['j']['authorization_servers'] ?? null ), 'PRM: authorization_servers = [issuer]' );
	$asm = $http( null, null, array(), 'GET', $base . '/.well-known/oauth-authorization-server' . $iss_path );
	$a   = (array) $asm['j'];
	$check( 200 === $asm['code'] && Mcp_Metadata::issuer() === ( $a['issuer'] ?? '' ), 'AS metadata (RFC 8414 path insertion): issuer matches' );
	$check( array( 'S256' ) === ( $a['code_challenge_methods_supported'] ?? null ), 'AS metadata: PKCE S256 only' );
	$check( true === ( $a['client_id_metadata_document_supported'] ?? null ) && in_array( 'none', (array) ( $a['token_endpoint_auth_methods_supported'] ?? array() ), true ), 'AS metadata: CIMD + public clients advertised (what Claude needs)' );
	$check( ! isset( $a['registration_endpoint'] ), 'AS metadata: no DCR registration_endpoint' );
	$check( true === ( $a['authorization_response_iss_parameter_supported'] ?? null ), 'AS metadata: iss parameter advertised (RFC 9207)' );
	$oidc = $http( null, null, array(), 'GET', $base . $iss_path . '/.well-known/openid-configuration' );
	$check( 200 === $oidc['code'] && ( $oidc['j']['issuer'] ?? '' ) === Mcp_Metadata::issuer() && isset( $oidc['j']['jwks_uri'] ), 'OIDC path-append discovery ({issuer}/.well-known/openid-configuration, works for sub-folder installs) answers with the same document' );
	$oas = $http( null, null, array(), 'GET', $base . $iss_path . '/.well-known/oauth-authorization-server' );
	$check( 200 === $oas['code'] && ( $oas['j']['issuer'] ?? '' ) === Mcp_Metadata::issuer(), '{issuer}/.well-known/oauth-authorization-server answers too' );
	$jw = $http( null, null, array(), 'GET', $a['jwks_uri'] ?? $base . '/api/aiconnect-jwks' );
	$check( '{"keys":[]}' === trim( $jw['raw'] ), 'jwks_uri: empty key set (no ID tokens)' );

	// ----------------------------------------------------------- transport.
	$r = $legacy( null, 'initialize', array( 'protocolVersion' => '2025-06-18' ) );
	$w = $hdr( $r, 'www-authenticate' );
	$check( 401 === $r['code'] && false !== strpos( $w, 'resource_metadata="' . Mcp_Metadata::prm_url() . '"' ) && false !== strpos( $w, 'scope="read write' ), 'no token: 401 + WWW-Authenticate resource_metadata + scope' );
	$r = $legacy( 'xfa_not_a_real_token_' . wp_generate_password( 20, false, false ), 'initialize' );
	$check( 401 === $r['code'] && false !== strpos( $hdr( $r, 'www-authenticate' ), 'error="invalid_token"' ), 'invalid token: 401 error="invalid_token"' );
	$r = $http( $t_admin, null, array(), 'GET' );
	$check( 405 === $r['code'] && 'POST' === $hdr( $r, 'allow' ), 'GET: 405 Allow: POST (no SSE stream)' );
	$r = $http( $t_admin, array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping' ), array( 'Origin' => 'https://evil.example' ) );
	$check( 403 === $r['code'], 'foreign Origin: 403 (DNS-rebinding guard)' );
	$r = $http( $t_admin, array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping' ), array( 'Origin' => Mcp_Metadata::site_origin(), 'MCP-Protocol-Version' => '2025-06-18' ) );
	$check( 200 === $r['code'] && Mcp_Metadata::site_origin() === $hdr( $r, 'access-control-allow-origin' ), 'site Origin: allowed + CORS echo' );
	$r = $http( $t_admin, null, array( 'Origin' => 'https://evil.example' ), 'OPTIONS' );
	$check( 403 === $r['code'], 'preflight from a foreign Origin: 403' );

	// --------------------------------------------------------------- legacy.
	$r = $legacy( $t_admin, 'initialize', array( 'protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => array( 'name' => 'qa', 'version' => '1' ) ) );
	$check( 200 === $r['code'] && '2025-06-18' === ( $r['j']['result']['protocolVersion'] ?? '' ), 'legacy initialize: negotiated 2025-06-18' );
	$check( false === ( $r['j']['result']['capabilities']['tools']['listChanged'] ?? null ) && 'goldnat-ai-connect-wordpress' === ( $r['j']['result']['serverInfo']['name'] ?? '' ), 'legacy initialize: tools capability + serverInfo' );
	$check( '' === $hdr( $r, 'mcp-session-id' ), 'no Mcp-Session-Id minted' );
	$r = $legacy( $t_admin, 'initialize', array( 'protocolVersion' => '2099-01-01' ) );
	$check( '2025-11-25' === ( $r['j']['result']['protocolVersion'] ?? '' ), 'legacy initialize: unknown version → our newest legacy version' );
	$r = $http( $t_admin, array( 'jsonrpc' => '2.0', 'method' => 'notifications/initialized' ), array( 'MCP-Protocol-Version' => '2025-06-18' ) );
	$check( 202 === $r['code'] && '' === $r['raw'], 'notification: 202 with no body' );
	$r = $legacy( $t_admin, 'ping' );
	$check( 200 === $r['code'] && false !== strpos( $r['raw'], '"result":{}' ), 'ping: {}' );
	$r = $legacy( $t_admin, 'resources/templates/list' );
	$check( 200 === $r['code'] && -32601 === ( $r['j']['error']['code'] ?? 0 ), 'legacy unknown method: 200 + -32601' );
	$r = $http( $t_admin, '[{"jsonrpc":"2.0","id":1,"method":"ping"}]' );
	$check( 400 === $r['code'] && -32600 === ( $r['j']['error']['code'] ?? 0 ), 'batch: 400 -32600' );
	$r = $http( $t_admin, '{"jsonrpc":"2.0","id":1,' );
	$check( 400 === $r['code'] && -32700 === ( $r['j']['error']['code'] ?? 0 ), 'parse error: 400 -32700' );
	$r = $http( $t_admin, array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list' ), array( 'MCP-Protocol-Version' => '1999-01-01' ) );
	$check( 400 === $r['code'] && -32022 === ( $r['j']['error']['code'] ?? 0 ), 'legacy request with an unsupported MCP-Protocol-Version: 400 -32022' );

	$r     = $legacy( $t_admin, 'tools/list' );
	$tools = (array) ( $r['j']['result']['tools'] ?? array() );
	$names = array_column( $tools, 'name' );
	$sort  = $names;
	sort( $sort, SORT_STRING );
	$check( count( $tools ) > 10 && $sort === $names, 'tools/list (admin): ' . count( $tools ) . ' tools, deterministic (sorted) order' );
	$check( false === strpos( $r['raw'], '"properties":[]' ), 'tools/list: no empty properties array (always {})' );

	// tools/list offers only what the manifest publishes (Capability-Aware Manifest v1):
	// a tool whose optional dependency is missing stays in the registry (direct call -> 424)
	// but must not be listed — same filter as the manifest and the Abilities bridge.
	$mf        = $http( null, null, array(), 'GET', $base . '/api/aiconnect-manifest' );
	$published = array_column( (array) ( $mf['j']['tools'] ?? array() ), 'name' );
	$registry  = array_keys( \GoldtWebMCP_Plugin::instance()->get_tools_endpoint()->get_all_tools() );
	$hidden    = array_values( array_diff( $registry, $published ) );
	$extra     = array_values( array_diff( $names, $published ) );
	$check( ! empty( $published ) && empty( $extra ), 'tools/list (admin): every listed tool is in the manifest (' . count( $published ) . ' published' . ( $extra ? '; leaked: ' . implode( ', ', array_slice( $extra, 0, 5 ) ) : '' ) . ')' );
	$check( empty( array_intersect( $hidden, $names ) ), 'tools/list (admin): none of the ' . count( $hidden ) . ' registry-only (capability-hidden) tools is listed' . ( $hidden ? ' (' . implode( ', ', array_slice( $hidden, 0, 5 ) ) . ')' : '' ) );
	$check( count( $names ) === count( array_intersect( $published, $names ) ) && count( $names ) <= count( $published ), 'tools/list (admin): list is a subset of the manifest, no duplicates' );
	$ok = true;
	foreach ( $tools as $t ) {
		$ok = $ok && 'object' === ( $t['inputSchema']['type'] ?? '' ) && is_bool( $t['annotations']['readOnlyHint'] ?? null ) && preg_match( '/^[A-Za-z0-9_.\-]{1,128}$/', $t['name'] );
	}
	$check( $ok, 'tools/list: every tool has an object inputSchema, readOnlyHint, an MCP-safe name' );
	$by    = array_column( $tools, null, 'name' );
	$gated = null;
	foreach ( $tools as $t ) {
		if ( 'wordpress.deleteComment' === $t['name'] || ( null === $gated && isset( $t['_meta']['ai.goldnat/confirmation'] ) ) ) {
			$gated = $t;
		}
	}
	$check( null !== $gated && true === $gated['annotations']['destructiveHint'] && isset( $gated['inputSchema']['properties']['confirmation_id'] ), 'gated tool: destructiveHint + confirmation_id argument (' . ( $gated['name'] ?? '-' ) . ')' );
	$check( isset( $by['wordpress.getCurrentUser'] ) && true === $by['wordpress.getCurrentUser']['annotations']['readOnlyHint'] && false === $by['wordpress.getCurrentUser']['annotations']['destructiveHint'], 'read tool: readOnlyHint true, destructiveHint false' );

	$r       = $legacy( $t_sub, 'tools/list' );
	$sub_ok  = true;
	foreach ( (array) ( $r['j']['result']['tools'] ?? array() ) as $t ) {
		$sub_ok = $sub_ok && 'read' === ( $t['_meta']['ai.goldnat/scope'] ?? '' );
	}
	$check( $sub_ok && ! empty( $r['j']['result']['tools'] ), 'tools/list (subscriber, read token): read tools only' );

	// --------------------------------------------------------------- modern.
	$r = $modern( $t_admin, 'server/discover' );
	$check( 200 === $r['code'] && 'complete' === ( $r['j']['result']['resultType'] ?? '' ) && in_array( '2026-07-28', (array) ( $r['j']['result']['supportedVersions'] ?? array() ), true ), 'server/discover: resultType complete, supportedVersions has 2026-07-28' );
	$check( 'goldnat-ai-connect-wordpress' === ( $r['j']['result']['_meta']['io.modelcontextprotocol/serverInfo']['name'] ?? '' ) && 'private' === ( $r['j']['result']['cacheScope'] ?? '' ), 'server/discover: serverInfo in _meta, cacheScope private' );
	$r = $modern( $t_admin, 'tools/list', array(), array(), array( 'MCP-Protocol-Version' => null ) );
	$check( 400 === $r['code'] && -32020 === ( $r['j']['error']['code'] ?? 0 ), 'modern without MCP-Protocol-Version header: 400 -32020' );
	$r = $modern( $t_admin, 'tools/list', array(), array(), array( 'Mcp-Method' => 'tools/call' ) );
	$check( 400 === $r['code'] && -32020 === ( $r['j']['error']['code'] ?? 0 ), 'Mcp-Method mismatch: 400 -32020' );
	$r = $modern( $t_admin, 'tools/call', array( 'name' => 'wordpress.getCurrentUser', 'arguments' => new \stdClass() ), array(), array( 'Mcp-Name' => null ) );
	$check( 400 === $r['code'] && -32020 === ( $r['j']['error']['code'] ?? 0 ), 'tools/call without Mcp-Name: 400 -32020' );
	$r = $modern( $t_admin, 'tools/call', array( 'name' => 'wordpress.getCurrentUser', 'arguments' => new \stdClass() ), array(), array( 'Mcp-Name' => '=?base64?' . base64_encode( 'wordpress.getCurrentUser' ) . '?=' ) );
	$check( 200 === $r['code'] && false === ( $r['j']['result']['isError'] ?? null ), 'Mcp-Name in the =?base64?…?= form accepted' );
	$r = $http(
		$t_admin,
		array(
			'jsonrpc' => '2.0',
			'id'      => 9,
			'method'  => 'tools/list',
			'params'  => array( '_meta' => array( 'io.modelcontextprotocol/protocolVersion' => '2027-01-01' ) ),
		),
		array( 'MCP-Protocol-Version' => '2027-01-01', 'Mcp-Method' => 'tools/list' )
	);
	$check( 400 === $r['code'] && -32022 === ( $r['j']['error']['code'] ?? 0 ) && in_array( '2026-07-28', (array) ( $r['j']['error']['data']['supported'] ?? array() ), true ), 'unsupported modern version: 400 -32022 + supported list' );
	$r = $modern( $t_admin, 'prompts/list' );
	$check( 404 === $r['code'] && -32601 === ( $r['j']['error']['code'] ?? 0 ), 'modern unknown method: 404 -32601' );

	// ---------------------------------------------------------------- tools.
	$since = time() - 1;
	$r     = $modern( $t_read, 'tools/call', array( 'name' => 'wordpress.getCurrentUser', 'arguments' => new \stdClass() ) );
	$res   = (array) ( $r['j']['result'] ?? array() );
	$check( 200 === $r['code'] && false === ( $res['isError'] ?? null ) && (int) ( $res['structuredContent']['data']['id'] ?? $res['structuredContent']['id'] ?? 0 ) === $editor || ( false === ( $res['isError'] ?? null ) && false !== strpos( (string) ( $res['content'][0]['text'] ?? '' ), (string) $editor ) ), 'tools/call read tool: result for the token user' );
	$audit_hdr = $hdr( $r, 'x-servio-audit-id' );
	$check( '' !== $audit_hdr && $audit_hdr === ( $res['_meta']['ai.goldnat/auditId'] ?? '' ), 'tools/call: audit id in X-Servio-Audit-Id and _meta' );
	$r = $modern( $t_read, 'tools/call', array( 'name' => 'wordpress.noSuchTool', 'arguments' => new \stdClass() ) );
	$check( 200 === $r['code'] && -32602 === ( $r['j']['error']['code'] ?? 0 ), 'unknown tool: -32602' );
	// Editor with a read-only token calls a write tool the editor could hold → 403 step-up.
	$write_tool = null;
	foreach ( $tools as $t ) {
		if ( 'write' === ( $t['_meta']['ai.goldnat/scope'] ?? '' ) && ! isset( $t['_meta']['ai.goldnat/confirmation'] ) ) {
			$write_tool = $t['name'];
			break;
		}
	}
	$r = $modern( $t_read, 'tools/call', array( 'name' => $write_tool, 'arguments' => new \stdClass() ) );
	$w = $hdr( $r, 'www-authenticate' );
	$check( 403 === $r['code'] && false !== strpos( $w, 'error="insufficient_scope"' ) && false !== strpos( $w, 'scope="write"' ), 'read token on a write tool the user could hold: 403 insufficient_scope step-up (' . $write_tool . ')' );
	if ( 403 !== $r['code'] ) {
		echo '  got ' . $r['code'] . ' ' . substr( $r['raw'], 0, 300 ) . "\n";
	}
	$r = $modern( $t_sub, 'tools/call', array( 'name' => $write_tool, 'arguments' => new \stdClass() ) );
	$check( 200 === $r['code'] && true === ( $r['j']['result']['isError'] ?? null ) && 'insufficient_scope' === ( $r['j']['result']['structuredContent']['error']['code'] ?? '' ), 'subscriber (cannot hold write): tool error, no step-up loop' );
	$rows = $audit_rows( $editor, $since );
	$mcp  = array_filter(
		$rows,
		static function ( $row ) {
			return 'mcp' === $row['channel'];
		}
	);
	$outs = array_column( $mcp, 'outcome' );
	$check( count( $mcp ) >= 2 && in_array( 'denied', $outs, true ), 'audit: MCP calls recorded with channel=mcp (' . implode( ',', $outs ) . ')' );

	// --------------------------------------------------------- confirmation.
	$pid     = wp_insert_post(
		array(
			'post_title'  => 'QA MCP confirmation ' . wp_generate_password( 6, false, false ),
			'post_status' => 'publish',
			'post_author' => $admin,
		)
	);
	$posts[] = (int) $pid;
	$cid     = wp_insert_comment(
		array(
			'comment_post_ID'  => $pid,
			'comment_content'  => 'QA MCP comment',
			'user_id'          => $admin,
			'comment_approved' => 1,
		)
	);
	$since   = time() - 1;
	$args    = array( 'comment_id' => (int) $cid );
	$r       = $legacy( $t_admin, 'tools/call', array( 'name' => 'wordpress.deleteComment', 'arguments' => $args ) );
	$res     = (array) ( $r['j']['result'] ?? array() );
	$check( 200 === $r['code'] && false === ( $res['isError'] ?? null ) && 'pending_confirmation' === ( $res['structuredContent']['status'] ?? '' ), 'gated tool (legacy client): isError=false + pending_confirmation envelope' );
	$check( false !== strpos( (string) ( $res['content'][0]['text'] ?? '' ), (string) ( $res['structuredContent']['confirm_url'] ?? 'x' ) ), 'pending text carries the confirm_url for the user' );
	$check( null !== get_comment( $cid ), 'gated tool: nothing executed (comment still there)' );
	$conf_id = (string) ( $res['structuredContent']['confirmation_id'] ?? '' );

	$caps = array( 'elicitation' => array( 'url' => new \stdClass() ) );
	$r    = $modern( $t_admin, 'tools/call', array( 'name' => 'wordpress.deleteComment', 'arguments' => $args ), $caps );
	$res  = (array) ( $r['j']['result'] ?? array() );
	$ir   = $res['inputRequests']['goldnat_confirm']['params'] ?? array();
	$check( 'input_required' === ( $res['resultType'] ?? '' ) && 'url' === ( $ir['mode'] ?? '' ) && false !== strpos( (string) ( $ir['url'] ?? '' ), $conf_id ), 'modern client with elicitation.url: MRTR input_required → URL elicitation to the confirm page (same pending action)' );
	$state = (string) ( $res['requestState'] ?? '' );
	$r     = $modern( $t_admin, 'tools/call', array( 'name' => 'wordpress.deleteComment', 'arguments' => $args, 'requestState' => $state . 'x', 'inputResponses' => array( 'goldnat_confirm' => array( 'action' => 'accept' ) ) ), $caps );
	$check( -32602 === ( $r['j']['error']['code'] ?? 0 ), 'tampered requestState refused (-32602)' );
	$t_admin2 = $token( $editor, array( 'read', 'write', 'delete' ) );
	$r        = $modern( $t_admin2, 'tools/call', array( 'name' => 'wordpress.deleteComment', 'arguments' => $args, 'requestState' => $state, 'inputResponses' => array( 'goldnat_confirm' => array( 'action' => 'accept' ) ) ), $caps );
	$check( -32602 === ( $r['j']['error']['code'] ?? 0 ), 'requestState of another user refused (-32602)' );
	$r = $modern( $t_admin, 'tools/call', array( 'name' => 'wordpress.deleteComment', 'arguments' => array( 'comment_id' => (int) $cid + 1000000 ), 'requestState' => $state, 'inputResponses' => array( 'goldnat_confirm' => array( 'action' => 'accept' ) ) ), $caps );
	$check( -32602 === ( $r['j']['error']['code'] ?? 0 ), 'requestState with other arguments refused (-32602)' );
	$r   = $modern( $t_admin, 'tools/call', array( 'name' => 'wordpress.deleteComment', 'arguments' => $args, 'requestState' => $state, 'inputResponses' => array( 'goldnat_confirm' => array( 'action' => 'accept' ) ) ), $caps );
	$res = (array) ( $r['j']['result'] ?? array() );
	$check( 'input_required' === ( $res['resultType'] ?? '' ) && null !== get_comment( $cid ), 'accept before the user confirmed on the site: still input_required, NOTHING executed (never auto-confirm)' );
	$r   = $modern( $t_admin, 'tools/call', array( 'name' => 'wordpress.deleteComment', 'arguments' => $args, 'requestState' => $state, 'inputResponses' => array( 'goldnat_confirm' => array( 'action' => 'decline' ) ) ), $caps );
	$res = (array) ( $r['j']['result'] ?? array() );
	$check( false === ( $res['isError'] ?? null ) && 0 === strpos( (string) ( $res['content'][0]['text'] ?? '' ), 'Not done' ) && null !== get_comment( $cid ), 'decline: "not done", nothing executed' );
	$r   = $legacy( $t_admin, 'tools/call', array( 'name' => 'wordpress.deleteComment', 'arguments' => $args + array( 'confirmation_id' => $conf_id ) ) );
	$res = (array) ( $r['j']['result'] ?? array() );
	$check( 'pending_confirmation' === ( $res['structuredContent']['status'] ?? '' ) && null !== get_comment( $cid ), 're-call with confirmation_id before the user confirmed: still pending, nothing executed' );

	// The user confirms on the site (the confirm page's own code path, as that user).
	wp_set_current_user( $admin );
	$decided = Confirmation::confirm( $conf_id, false );
	wp_set_current_user( 0 );
	$check( ! empty( $decided['ok'] ) && null === get_comment( $cid ), 'user confirms on the site → the action runs once' );
	$r   = $modern( $t_admin, 'tools/call', array( 'name' => 'wordpress.deleteComment', 'arguments' => $args, 'requestState' => $state, 'inputResponses' => array( 'goldnat_confirm' => array( 'action' => 'accept' ) ) ), $caps );
	$res = (array) ( $r['j']['result'] ?? array() );
	$check( 'complete' === ( $res['resultType'] ?? '' ) && false === ( $res['isError'] ?? null ), 'MRTR retry after the user confirmed: the stored result (complete), not a second run' );
	$rows = $audit_rows( $admin, $since );
	$mcp  = array_filter(
		$rows,
		static function ( $row ) {
			return 'mcp' === $row['channel'] && 'wordpress.deleteComment' === $row['tool'];
		}
	);
	$outs = array_column( $mcp, 'outcome' );
	$check( in_array( 'pending_confirmation', $outs, true ), 'audit: the MCP pending call recorded (' . implode( ',', array_unique( $outs ) ) . ')' );

	// ------------------------------------------------------- OAuth + CIMD.
	$check( Cimd::is_url( 'https://claude.ai/oauth/claude-code-client-metadata' ) && ! Cimd::is_url( 'https://claude.ai/' ) && ! Cimd::is_url( 'http://claude.ai/x' ) && ! Cimd::is_url( 'https://u:p@claude.ai/x' ) && ! Cimd::is_url( 'https://claude.ai/a/../x' ) && ! Cimd::is_url( 'claude-ai' ), 'CIMD: client_id URL shape rules' );
	$doc = array(
		'client_id'     => 'https://app.example/client.json',
		'client_name'   => '<b>Example</b> App',
		'redirect_uris' => array( 'https://app.example/cb', 'http://127.0.0.1/callback' ),
	);
	$v   = Cimd::validate_document( 'https://app.example/client.json', $doc );
	$check( is_array( $v ) && 'Example App' === $v['client_name'], 'CIMD: valid document accepted (tags stripped from the name)' );
	$check( is_wp_error( Cimd::validate_document( 'https://app.example/other.json', $doc ) ), 'CIMD: client_id must equal the document URL' );
	$check( is_wp_error( Cimd::validate_document( 'https://app.example/client.json', array( 'redirect_uris' => array( 'http://evil.example/cb' ) ) + $doc ) ), 'CIMD: plain-http non-loopback redirect refused' );
	$check( is_wp_error( Cimd::validate_document( 'https://app.example/client.json', array( 'token_endpoint_auth_method' => 'client_secret_basic' ) + $doc ) ), 'CIMD: confidential client methods refused' );
	$check( Cimd::loopback_match( 'http://localhost/callback', 'http://localhost:3118/callback' ) && ! Cimd::loopback_match( 'http://localhost/callback', 'http://localhost:3118/other' ) && ! Cimd::loopback_match( 'https://app.example/cb', 'https://app.example:444/cb' ) && ! Cimd::loopback_match( 'http://localhost/callback', 'http://127.0.0.1:3118/callback' ), 'redirect URI: loopback port rule only (RFC 8252 §7.3), never for other hosts' );
	$check( is_wp_error( Cimd::resolve( 'https://127.0.0.1/client.json' ) ), 'CIMD: a private/loopback host is never fetched (SSRF-safe fetcher)' );

	$cc_url = 'https://claude.ai/oauth/claude-code-client-metadata';
	$cc     = Cimd::resolve( $cc_url );
	$cimd[] = Cimd::internal_id( $cc_url );
	if ( is_wp_error( $cc ) ) {
		echo 'INFO real CIMD fetch not possible here: ' . $cc->get_error_message() . "\n";
	} else {
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}goldtwmcp_oauth_clients WHERE client_id = %s", $cc ), ARRAY_A );
		$check( 0 === strpos( $cc, 'cimd-' ) && $cc_url === $row['metadata_url'] && false !== strpos( $row['client_name'], '(claude.ai)' ), 'CIMD (real Claude Code document): stored as ' . $row['client_name'] );
		$srv = new OAuth_Server();
		$check( $srv->validate_redirect_uri( $cc, 'http://localhost:51234/callback' ) && ! $srv->validate_redirect_uri( $cc, 'https://evil.example/callback' ), 'CIMD client: loopback callback on any port accepted, foreign redirect refused' );

		// Code exchange with the URL as client_id (mapped to the internal id) through /api/aiconnect-oauth.
		$verifier  = wp_generate_password( 64, false, false );
		$challenge = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
		$code      = $srv->create_authorization_code( $cc, $sub, 'http://localhost:51234/callback', $challenge, 'S256', array( 'read' ) );
		$tr        = wp_remote_post(
			$base . '/api/aiconnect-oauth',
			array(
				'body'    => array(
					'grant_type'    => 'authorization_code',
					'code'          => $code,
					'client_id'     => $cc_url,
					'redirect_uri'  => 'http://localhost:51234/callback',
					'code_verifier' => $verifier,
					'resource'      => 'https://evil.example/mcp',
				),
				'timeout' => 30,
			)
		);
		$tj        = json_decode( (string) wp_remote_retrieve_body( $tr ), true );
		$check( 400 === (int) wp_remote_retrieve_response_code( $tr ) && 'invalid_target' === ( $tj['error'] ?? '' ) && 'no-store' === wp_remote_retrieve_header( $tr, 'cache-control' ), 'token endpoint: foreign resource → 400 invalid_target (no-store)' );
		$tr = wp_remote_post(
			$base . '/api/aiconnect-oauth',
			array(
				'body'    => array(
					'grant_type'    => 'authorization_code',
					'code'          => $code,
					'client_id'     => $cc_url,
					'redirect_uri'  => 'http://localhost:51234/callback',
					'code_verifier' => $verifier,
					'resource'      => Mcp_Metadata::endpoint_url(),
				),
				'timeout' => 30,
			)
		);
		$tj = json_decode( (string) wp_remote_retrieve_body( $tr ), true );
		$check( 200 === (int) wp_remote_retrieve_response_code( $tr ) && ! empty( $tj['access_token'] ) && ! empty( $tj['refresh_token'] ), 'token endpoint (form-encoded): CIMD URL as client_id + resource = MCP endpoint → token pair' );
		if ( ! empty( $tj['access_token'] ) ) {
			$r = $legacy( (string) $tj['access_token'], 'tools/list' );
			$check( 200 === $r['code'] && ! empty( $r['j']['result']['tools'] ), 'the CIMD-client token works on the MCP endpoint' );
		}

		// Authorization endpoint (HTTP, signed out): unregistered redirect → 400 page, no Location.
		$auth = static function ( array $q ) use ( $base ) {
			// The public authorization endpoint (WordPress sends other hosts to the canonical one first).
			return wp_remote_get( Mcp_Metadata::authorization_endpoint() . '&' . http_build_query( $q ), array( 'redirection' => 0, 'timeout' => 30 ) );
		};
		$ar   = $auth(
			array(
				'client_id'             => $cc_url,
				'redirect_uri'          => 'https://evil.example/cb',
				'response_type'         => 'code',
				'code_challenge'        => $challenge,
				'code_challenge_method' => 'S256',
				'state'                 => 'qa',
			)
		);
		$check( 400 === (int) wp_remote_retrieve_response_code( $ar ) && '' === (string) wp_remote_retrieve_header( $ar, 'location' ), 'authorize (CIMD): redirect not in the document → 400 page, no redirect (SEC-22)' );
		$ar = $auth(
			array(
				'client_id'             => $cc_url,
				'redirect_uri'          => 'http://localhost:51234/callback',
				'response_type'         => 'code',
				'code_challenge'        => $challenge,
				'code_challenge_method' => 'S256',
				'resource'              => 'https://evil.example/mcp',
			)
		);
		$check( 400 === (int) wp_remote_retrieve_response_code( $ar ) && false !== stripos( (string) wp_remote_retrieve_body( $ar ), 'resource' ), 'authorize: foreign resource → 400 invalid_target page' );
		$ar = $auth(
			array(
				'client_id'             => $cc_url,
				'redirect_uri'          => 'http://localhost:51234/callback',
				'response_type'         => 'code',
				'code_challenge'        => $challenge,
				'code_challenge_method' => 'plain',
			)
		);
		$check( 400 === (int) wp_remote_retrieve_response_code( $ar ), 'authorize: PKCE plain refused' );
		$ar = $auth(
			array(
				'client_id'             => $cc_url,
				'redirect_uri'          => 'http://localhost:51234/callback',
				'response_type'         => 'code',
				'code_challenge'        => $challenge,
				'code_challenge_method' => 'S256',
				'resource'              => Mcp_Metadata::endpoint_url(),
				'scope'                 => 'read write offline_access',
			)
		);
		$loc = (string) wp_remote_retrieve_header( $ar, 'location' );
		$check( 302 === (int) wp_remote_retrieve_response_code( $ar ) && false !== strpos( $loc, 'wp-login.php' ), 'authorize (valid CIMD request, signed out): sent to the login page (offline_access tolerated)' );
	}

	// ------------------------------------------------------------- manifest.
	$m  = $http( null, null, array(), 'GET', $base . '/api/aiconnect-manifest' );
	$mj = (array) $m['j'];
	$check( Mcp_Metadata::endpoint_url() === ( $mj['mcp']['endpoint'] ?? '' ), 'manifest: mcp block with the endpoint URL' );
	$leak = false;
	foreach ( array_keys( (array) ( $mj['auth']['registered_clients'] ?? array() ) ) as $k ) {
		$leak = $leak || 0 === strpos( (string) $k, 'cimd-' );
	}
	$check( ! $leak, 'manifest: CIMD clients are not listed in registered_clients' );
} catch ( \Throwable $e ) {
	echo 'FAIL exception: ' . $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() . "\n";
	++$fail;
} finally {
	foreach ( $posts as $p ) {
		wp_delete_post( $p, true );
	}
	foreach ( $users as $u ) {
		\GoldtWebMCP\OAuth\OAuth_Server::revoke_tokens_of_user( $u );
		wp_delete_user( $u );
	}
	foreach ( $cimd as $c ) {
		$wpdb->delete( $wpdb->prefix . 'goldtwmcp_oauth_clients', array( 'client_id' => $c ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}goldtwmcp_oauth_codes WHERE client_id = %s", $c ) );
	}
}
echo "\n{$pass} passed, {$fail} failed\n";
