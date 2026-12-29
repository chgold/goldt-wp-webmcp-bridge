<?php
/**
 * Regression test (1.3.0): user confirmation v2 — standing grants + signed runtime
 * (servio-runtime-v1). Mirrors tests/confirmation-v2-regression.php of the XenForo core.
 *
 *   /workspace/bin/wp-site dev eval-file tests/confirmation-v2-regression.php
 *
 * Throw-away module "qav2" (two destructive tools, one financial tool; the side effect
 * is a counter option, so every check can prove whether something really ran). Requests
 * are sent through the tools endpoint exactly as the REST / Servio routes do, with the
 * request headers in $_SERVER. The runtime's signature is made with a key pair created
 * for this run; the public key reaches the verifier through the filter
 * `goldtwmcp_runtime_test_keys`, which the plugin applies only under WP-CLI — a web
 * request can never switch a test key on (checked below with a real HTTP request).
 *
 * Fixtures (users, tokens, pending actions, grants, log rows, counters, options) are
 * removed / restored at the end. Exit status 0 = every check passed.
 *
 * @package GoldtWebMCP
 */

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.NamingConventions.PrefixAllGlobals, WordPress.PHP.DiscouragedPHPFunctions, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, Squiz.PHP.DisallowMultipleAssignments.Found, Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.PHP.YodaConditions.NotYoda, WordPress.Files.FileName, Universal.NamingConventions.NoReservedKeywordParameterNames, WordPress.Security.ValidatedSanitizedInput, Squiz.Commenting, Generic.Commenting -- CLI test script (runs inside wp eval-file, not in a request).
if ( ! defined( 'WP_CLI' ) ) {
	exit;
}

use GoldtWebMCP\Core\Confirmation;
use GoldtWebMCP\Core\Grant_Policy;
use GoldtWebMCP\Core\Runtime_Signature;

class QAV2_Module extends \GoldtWebMCP\Modules\Module_Base {

	protected $module_name = 'qav2';

	protected function register_tools() {
		$schema = array(
			'type'       => 'object',
			'required'   => array( 'thing_id' ),
			'properties' => array( 'thing_id' => array( 'type' => 'integer' ) ),
		);
		$this->register_tool(
			'deleteThing',
			array(
				'description'    => 'Delete a thing.',
				'input_schema'   => $schema,
				'required_scope' => 'delete',
				'confirmation'   => array( 'summary' => 'Delete thing #{thing_id}' ),
			)
		);
		$this->register_tool(
			'purgeThing',
			array(
				'description'    => 'Purge a thing.',
				'input_schema'   => $schema,
				'required_scope' => 'delete',
				'confirmation'   => array( 'summary' => 'Purge thing #{thing_id}' ),
			)
		);
		$this->register_tool(
			'refundThing',
			array(
				'description'    => 'Refund a thing.',
				'input_schema'   => $schema,
				'required_scope' => 'write',
				'confirmation'   => array(
					'risk'    => 'financial',
					'summary' => 'Refund thing #{thing_id}',
				),
			)
		);
	}

	private function bump( $what ) {
		$n = (int) get_option( 'qav2_counter_' . $what, 0 ) + 1;
		update_option( 'qav2_counter_' . $what, $n, false );
		return array(
			'done'  => $what,
			'count' => $n,
		);
	}

	public function execute_deleteThing( $p ) {
		return $this->bump( 'delete' ) + array( 'thing_id' => (int) $p['thing_id'] );
	}

	public function execute_purgeThing( $p ) {
		return $this->bump( 'purge' ) + array( 'thing_id' => (int) $p['thing_id'] );
	}

	public function execute_refundThing( $p ) {
		return $this->bump( 'refund' ) + array( 'thing_id' => (int) $p['thing_id'] );
	}
}

$GLOBALS['qav2'] = array(
	'pass'  => 0,
	'fail'  => 0,
	'group' => array(),
);

function qav2_check( $group, $ok, $label, $extra = null ) {
	$GLOBALS['qav2']['group'][ $group ] = ( $GLOBALS['qav2']['group'][ $group ] ?? 0 ) + 1;
	if ( $ok ) {
		++$GLOBALS['qav2']['pass'];
		echo "  ok   [{$group}] {$label}\n";
		return;
	}
	++$GLOBALS['qav2']['fail'];
	echo "  FAIL [{$group}] {$label}" . ( null !== $extra ? ' → ' . substr( (string) wp_json_encode( $extra ), 0, 300 ) : '' ) . "\n";
}

function qav2_count( $what ) {
	wp_cache_delete( 'qav2_counter_' . $what, 'options' );
	return (int) get_option( 'qav2_counter_' . $what, 0 );
}

function qav2_b64( $raw ) {
	return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
}

/**
 * Put one HTTP request into $_SERVER (as Apache would) and sign it when asked.
 *
 * $o: sign (bool), key (secret key), kid, ts, nonce, runtime, sign_body, sign_host,
 *     sign_path, sign_auth, server_host, server_uri, method, headers (name => value).
 */
function qav2_server( $token, $path, $body, array $o ) {
	foreach ( array_keys( $_SERVER ) as $k ) {
		if ( 0 === strpos( $k, 'HTTP_X_SERVIO_' ) ) {
			unset( $_SERVER[ $k ] );
		}
	}
	$home   = wp_parse_url( home_url( '/' ) );
	$host   = strtolower( $home['host'] ) . ( empty( $home['port'] ) ? '' : ':' . $home['port'] );
	$folder = rtrim( (string) ( $home['path'] ?? '' ), '/' );
	$uri    = $folder . $path;
	$method = $o['method'] ?? 'POST';
	$auth   = '' !== (string) $token ? 'Bearer ' . $token : '';

	$_SERVER['REQUEST_METHOD'] = $method;
	$_SERVER['HTTP_HOST']      = $o['server_host'] ?? $host;
	$_SERVER['REQUEST_URI']    = $o['server_uri'] ?? $uri;
	if ( '' !== $auth ) {
		$_SERVER['HTTP_AUTHORIZATION'] = $auth;
	} else {
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
	}
	if ( ! empty( $o['sign'] ) ) {
		$ts    = (string) ( $o['ts'] ?? time() );
		$nonce = $o['nonce'] ?? qav2_b64( random_bytes( 16 ) );
		$msg   = "servio-runtime-v1\n" . $method . "\n" . ( $o['sign_host'] ?? $host ) . "\n" . ( $o['sign_path'] ?? $uri ) . "\n" . $ts . "\n" . $nonce . "\n"
			. hash( 'sha256', $o['sign_body'] ?? $body ) . "\n" . hash( 'sha256', $o['sign_auth'] ?? $auth );
		$_SERVER['HTTP_X_SERVIO_RUNTIME']       = $o['runtime'] ?? 'goldnat';
		$_SERVER['HTTP_X_SERVIO_RUNTIME_KID']   = $o['kid'] ?? $GLOBALS['qav2_kid'];
		$_SERVER['HTTP_X_SERVIO_RUNTIME_TS']    = $ts;
		$_SERVER['HTTP_X_SERVIO_RUNTIME_NONCE'] = $nonce;
		$_SERVER['HTTP_X_SERVIO_RUNTIME_SIG']   = qav2_b64( sodium_crypto_sign_detached( $msg, $o['key'] ?? $GLOBALS['qav2_sk'] ) );
		$GLOBALS['qav2_last']                   = array(
			'nonce' => $nonce,
			'ts'    => $ts,
			'sig'   => $_SERVER['HTTP_X_SERVIO_RUNTIME_SIG'],
		);
	}
	foreach ( (array) ( $o['headers'] ?? array() ) as $name => $value ) {
		$_SERVER[ 'HTTP_' . strtoupper( str_replace( '-', '_', $name ) ) ] = $value;
	}
	Runtime_Signature::reset();
}

function qav2_answer( $r ) {
	if ( is_wp_error( $r ) ) {
		$d = $r->get_error_data();
		return array(
			'code'    => is_array( $d ) && isset( $d['status'] ) ? (int) $d['status'] : 400,
			'json'    => array( 'code' => $r->get_error_code() ),
			'headers' => array(),
			'raw'     => $r->get_error_code(),
		);
	}
	$r = rest_ensure_response( $r );
	return array(
		'code'    => (int) $r->get_status(),
		'json'    => (array) $r->get_data(),
		'headers' => (array) $r->get_headers(),
		'raw'     => (string) wp_json_encode( $r->get_data() ),
	);
}

/** One tool call: [code, json, headers, raw]. */
function qav2_call( $token, $uid, $tool, array $args, array $o = array() ) {
	$body = (string) wp_json_encode( $args );
	qav2_server( $token, '/api/aiconnect-tools?name=' . $tool, $body, $o );
	wp_set_current_user( $uid );
	$req = new WP_REST_Request( 'POST', '/goldt-webmcp-bridge/v1/tools/' . $tool );
	$req->set_url_params( array( 'tool' => $tool ) );
	$req->set_header( 'Content-Type', 'application/json' );
	$req->set_body( $body );
	$out = qav2_answer( $GLOBALS['qav2_endpoint']->execute_tool( $req ) );
	wp_set_current_user( 0 );
	return $out;
}

/** One grants-API call. */
function qav2_grants( $token, $uid, $method, $route, $body, array $o = array() ) {
	$o['method'] = $method;
	qav2_server( $token, '/wp-json/goldt-webmcp-bridge/v1/' . $route, $body, $o );
	wp_set_current_user( $uid );
	$req = new WP_REST_Request( $method, '/goldt-webmcp-bridge/v1/' . $route );
	$req->set_header( 'Content-Type', 'application/json' );
	$req->set_body( $body );
	$fn  = array(
		'POST grants'        => 'exchange_grant',
		'GET grants'         => 'list_grants',
		'POST grants/revoke' => 'revoke_grant',
	);
	$out = qav2_answer( $GLOBALS['qav2_endpoint']->{$fn[ $method . ' ' . $route ]}( $req ) );
	wp_set_current_user( 0 );
	return $out;
}

function qav2_hdr( array $r, $name ) {
	foreach ( $r['headers'] as $k => $v ) {
		if ( strtolower( $k ) === strtolower( $name ) ) {
			return (string) $v;
		}
	}
	return '';
}

function qav2_as( $uid, callable $fn ) {
	// What the user does on the site's own pages carries no access token: the header the last
	// simulated agent call left behind is taken away (Confirmation::confirm() / reject() refuse a
	// request that carries a Bearer token — tests/confirmation-guard-regression.php).
	$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? null;
	unset( $_SERVER['HTTP_AUTHORIZATION'] );
	wp_set_current_user( $uid );
	try {
		return $fn();
	} finally {
		wp_set_current_user( 0 );
		if ( null !== $auth ) {
			$_SERVER['HTTP_AUTHORIZATION'] = $auth;
		}
	}
}

function qav2_events( $event, $uid, $action_id = null ) {
	global $wpdb;
	$sql = $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}goldtwmcp_confirmation_log WHERE event = %s AND user_id = %d", $event, $uid );
	if ( null !== $action_id ) {
		$sql .= $wpdb->prepare( ' AND action_id = %s', $action_id );
	}
	return (int) $wpdb->get_var( $sql );
}

function qav2_grant_row( $id ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}goldtwmcp_autonomy_grants WHERE id = %d", $id ), ARRAY_A );
}

function qav2_last_log() {
	wp_cache_delete( Runtime_Signature::LOG_OPTION, 'options' );
	$log = Runtime_Signature::get_log();
	return $log ? end( $log ) : array();
}

/** The ring log keeps one line per second: wait for the next second before a call whose log line is checked. */
function qav2_tick() {
	$log  = Runtime_Signature::get_log();
	$last = $log ? end( $log ) : null;
	while ( $last && (int) $last['t'] >= time() ) {
		usleep( 100000 );
	}
}

global $wpdb;
$plugin                   = GoldtWebMCP_Plugin::instance();
$GLOBALS['qav2_endpoint'] = $plugin->get_tools_endpoint();
$oauth                    = new \GoldtWebMCP\OAuth\OAuth_Server();
$tag                      = 'qav2' . wp_rand( 1000, 9999 );
$users                    = array();
$tokens                   = array();

// The run's own signing key. The public key is offered through the WP-CLI-only filter.
$pair                = sodium_crypto_sign_keypair();
$GLOBALS['qav2_sk']  = sodium_crypto_sign_secretkey( $pair );
$qav2_x              = qav2_b64( sodium_crypto_sign_publickey( $pair ) );
$GLOBALS['qav2_kid'] = 'test-' . substr( hash( 'sha256', $qav2_x ), 0, 16 );
add_filter(
	'goldtwmcp_runtime_test_keys',
	static function ( $keys, $runtime ) use ( $qav2_x ) {
		if ( 'goldnat' === $runtime ) {
			$keys[ $GLOBALS['qav2_kid'] ] = $qav2_x;
		}
		return $keys;
	},
	10,
	2
);
$other_pair = sodium_crypto_sign_keypair();
$other_sk   = sodium_crypto_sign_secretkey( $other_pair );

// Site options the run changes — restored at the end.
$option_names = array( 'goldtwmcp_grants_roles', 'goldtwmcp_grants_enabled', 'goldtwmcp_grants_kill_switch', 'goldtwmcp_grants_category', 'goldtwmcp_grants_permanent', 'goldtwmcp_grants_never', 'goldtwmcp_grants_email', 'goldtwmcp_trusted_runtimes', 'goldtwmcp_runtime_keys_goldnat', Runtime_Signature::LOG_OPTION );
$saved        = array();
foreach ( $option_names as $name ) {
	$saved[ $name ] = get_option( $name, null );
}
update_option( 'goldtwmcp_grants_roles', array( 'editor' ) );
update_option( 'goldtwmcp_grants_enabled', 1 );
update_option( 'goldtwmcp_grants_kill_switch', 0 );
update_option( 'goldtwmcp_grants_category', 1 );
update_option( 'goldtwmcp_grants_permanent', 1 );
update_option( 'goldtwmcp_grants_never', '' );
update_option( 'goldtwmcp_grants_email', 0 );
update_option( 'goldtwmcp_trusted_runtimes', 'goldnat' );
// No look at the key server during the run (an unknown key id would trigger one); checked on its own below.
update_option(
	'goldtwmcp_runtime_keys_goldnat',
	array(
		'tried'   => time() + 3600,
		'fetched' => time(),
		'keys'    => array(),
	),
	false
);

register_shutdown_function(
	function () use ( &$users, &$tokens, $saved ) {
		global $wpdb;
		foreach ( $saved as $name => $value ) {
			if ( null === $value ) {
				delete_option( $name );
			} else {
				update_option( $name, $value, in_array( $name, array( 'goldtwmcp_runtime_keys_goldnat', Runtime_Signature::LOG_OPTION ), true ) ? false : null );
			}
		}
		require_once ABSPATH . 'wp-admin/includes/user.php';
		foreach ( $tokens as $t ) {
			$wpdb->delete( $wpdb->prefix . 'goldtwmcp_oauth_tokens', array( 'token' => $t ) );
		}
		foreach ( $users as $uid ) {
			$wpdb->delete( $wpdb->prefix . 'aiconnect_token_registry', array( 'user_id' => (int) $uid ) );
			$wpdb->delete( $wpdb->prefix . 'goldtwmcp_pending_actions', array( 'user_id' => (int) $uid ) );
			$wpdb->delete( $wpdb->prefix . 'goldtwmcp_autonomy_grants', array( 'user_id' => (int) $uid ) );
			$wpdb->delete( $wpdb->prefix . 'goldtwmcp_confirmation_log', array( 'user_id' => (int) $uid ) );
			wp_delete_user( $uid );
		}
		foreach ( array( 'delete', 'purge', 'refund' ) as $c ) {
			delete_option( 'qav2_counter_' . $c );
		}
		echo "\ncleanup: removed " . count( $users ) . ' users, ' . count( $tokens ) . " tokens, their requests, grants and log rows; site options restored\n";
		foreach ( $GLOBALS['qav2']['group'] as $g => $n ) {
			echo "  {$g}: {$n}\n";
		}
		echo "RESULT: {$GLOBALS['qav2']['pass']} passed, {$GLOBALS['qav2']['fail']} failed\n";
		exit( $GLOBALS['qav2']['fail'] ? 1 : 0 );
	}
);

$make  = function ( $suffix ) use ( $tag, &$users ) {
	$id      = (int) wp_insert_user(
		array(
			'user_login' => $tag . '_' . $suffix,
			'user_email' => $tag . '_' . $suffix . '@example.invalid',
			'user_pass'  => wp_generate_password( 24 ),
			'role'       => 'editor',
		)
	);
	$users[] = $id;
	return $id;
};
$issue = function ( $uid, array $scopes, $client = 'claude-ai' ) use ( $oauth, &$tokens ) {
	$t        = $oauth->create_access_token( $client, $uid, $scopes, 'oauth' );
	$tokens[] = $t['access_token'];
	return $t['access_token'];
};
$u1    = $make( 'a' );
$u2    = $make( 'b' );
$all   = array( 'read', 'write', 'delete' );
$tok   = $issue( $u1, $all );              // The user's connection: client claude-ai (the prompt page's token).
$tok_c = $issue( $u1, $all, 'chatgpt' );   // The same user, another client.
$tok_w = $issue( $u1, array( 'read', 'write' ) );
$tok2  = $issue( $u2, $all );
$S     = array( 'sign' => true );

Confirmation::maybe_install();
$GLOBALS['qav2_endpoint']->register_module( new QAV2_Module( $plugin->get_manifest_instance() ) );
$D = 'qav2.deleteThing';
$P = 'qav2.purgeThing';
$R = 'qav2.refundThing';

echo "== Manifest ==\n";
$c = $plugin->get_manifest_instance()->generate()['confirmation'] ?? array();
qav2_check( 'manifest', 2 === ( $c['version'] ?? 0 ) && 'X-Servio-Confirm-Secret' === ( $c['inline']['secret_header'] ?? '' ) && 'X-Servio-Confirm-Decision' === ( $c['inline']['decision_header'] ?? '' ) && 'X-Servio-Remember' === ( $c['inline']['remember_header'] ?? '' ) && 900 === ( $c['inline']['secret_ttl_seconds'] ?? 0 ), 'confirmation.version 2 + inline headers (same shape as XenForo)', $c['inline'] ?? null );
qav2_check( 'manifest', array( 'version' => 'servio-runtime-v1', 'required' => true, 'runtimes' => array( 'goldnat' ), 'max_skew_seconds' => 300, 'nonce_ttl_seconds' => 600 ) === ( $c['runtime_signature'] ?? null ), 'confirmation.runtime_signature: servio-runtime-v1, required, runtimes [goldnat], 300 / 600', $c['runtime_signature'] ?? null );
$g = $c['grants'] ?? array();
qav2_check( 'manifest', true === ( $g['enabled'] ?? null ) && 'X-Servio-Grant' === ( $g['header'] ?? '' ) && 'X-Servio-Grant-Status' === ( $g['status_header'] ?? '' ) && array( 'tool', 'category:destructive' ) === ( $g['scopes'] ?? null ) && array( 'tool' ) === ( $g['financial_scopes'] ?? null ) && array( 'once', '1h', 'today', 'conversation', 'permanent' ) === ( $g['durations'] ?? null ), 'grants block: headers, scopes, financial per tool only, durations', $g );
qav2_check( 'manifest', false !== strpos( (string) ( $g['request_url'] ?? '' ), 'view=grant-request' ) && false !== strpos( (string) ( $g['manage_url'] ?? '' ), 'view=permissions' ) && '/grants' === substr( (string) ( $g['exchange_url'] ?? '' ), -7 ) && '/grants/revoke' === substr( (string) ( $g['revoke_url'] ?? '' ), -14 ), 'grants block: request / exchange / revoke / manage URLs', $g );
qav2_check( 'manifest', false === strpos( (string) wp_json_encode( $c ), 'csec_' ) && false === strpos( (string) wp_json_encode( $c ), 'sgr_' ), 'the manifest holds no secret' );

echo "\n== Signature: unsigned / signed / tampered / replayed / stale / unknown key ==\n";
$r    = qav2_call( $tok, $u1, $D, array( 'thing_id' => 1 ) );
$cid1 = (string) ( $r['json']['confirmation_id'] ?? '' );
qav2_check( 'signature', 202 === $r['code'] && '' === qav2_hdr( $r, 'X-Servio-Confirm-Secret' ) && empty( $r['json']['inline_approval'] ) && '' !== (string) ( $r['json']['confirm_url'] ?? '' ) && 0 === qav2_count( 'delete' ), 'unsigned call: 202 with confirm_url, NO secret, nothing ran', $r['code'] );
$r    = qav2_call( $tok, $u1, $D, array( 'thing_id' => 1 ), $S );
$sec1 = qav2_hdr( $r, 'X-Servio-Confirm-Secret' );
$row  = Confirmation::get_action( $cid1 );
qav2_check( 'signature', 202 === $r['code'] && 1 === preg_match( '/^csec_[A-Za-z0-9_-]{43}$/', $sec1 ) && true === ( $r['json']['inline_approval'] ?? null ) && $cid1 === ( $r['json']['confirmation_id'] ?? '' ) && 'no-store' === qav2_hdr( $r, 'Cache-Control' ), 'signed call (client claude-ai): 202 + one-time secret in the header, inline_approval, same request', array( $r['code'], '' !== $sec1 ) );
qav2_check( 'signature', '' !== $sec1 && false === strpos( $r['raw'], $sec1 ) && false === strpos( $r['raw'], 'csec_' ), 'the secret is not in the JSON body (the model never sees it)' );
qav2_check( 'signature', $row && Grant_Policy::hash_secret( $sec1 ) === $row['confirm_secret_hash'] && 'goldnat' === $row['runtime'] && false === strpos( (string) wp_json_encode( $row ), $sec1 ), 'only the HMAC of the secret is stored; the request now belongs to runtime goldnat' );
$replay = $GLOBALS['qav2_last'];
qav2_tick();
$r = qav2_call( $tok, $u1, $D, array( 'thing_id' => 2 ), $S + array( 'sign_body' => '{"thing_id":1}' ) );
$l = qav2_last_log();
qav2_check( 'signature', 202 === $r['code'] && '' === qav2_hdr( $r, 'X-Servio-Confirm-Secret' ) && 'bad_signature' === ( $l['reason'] ?? '' ), 'tampered body (signed for other arguments): handled as unsigned, logged bad_signature', array( $r['code'], $l['reason'] ?? '' ) );
$logged = (string) wp_json_encode( $l );
qav2_check( 'signature', false === strpos( $logged, $tok ) && false === strpos( $logged, $GLOBALS['qav2_last']['sig'] ) && false === strpos( $logged, $GLOBALS['qav2_last']['nonce'] ) && false !== strpos( $logged, 'aiconnect-tools' ) && isset( $l['info']['hosts'], $l['info']['body_bytes'] ), 'the log line has the canonical parts the site used — no token, signature or nonce' );
qav2_tick();
$r = qav2_call( $tok, $u1, $D, array( 'thing_id' => 1 ), $S + array( 'nonce' => $replay['nonce'], 'ts' => $replay['ts'] ) );
$l = qav2_last_log();
qav2_check( 'signature', 202 === $r['code'] && '' === qav2_hdr( $r, 'X-Servio-Confirm-Secret' ) && 'replay' === ( $l['reason'] ?? '' ), 'replayed request (same nonce): not trusted, logged replay', array( $r['code'], $l['reason'] ?? '' ) );
qav2_tick();
$r = qav2_call( $tok, $u1, $D, array( 'thing_id' => 1 ), $S + array( 'ts' => time() - 400 ) );
$l = qav2_last_log();
qav2_check( 'signature', '' === qav2_hdr( $r, 'X-Servio-Confirm-Secret' ) && 'stale' === ( $l['reason'] ?? '' ), 'stale timestamp (400 s old): not trusted', $l['reason'] ?? '' );
$r = qav2_call( $tok, $u1, $D, array( 'thing_id' => 1 ), $S + array( 'ts' => time() + 400 ) );
qav2_check( 'signature', '' === qav2_hdr( $r, 'X-Servio-Confirm-Secret' ), 'timestamp 400 s in the future: not trusted' );
qav2_tick();
$r = qav2_call( $tok, $u1, $D, array( 'thing_id' => 1 ), $S + array( 'kid' => 'test-0123456789abcdef' ) );
$l = qav2_last_log();
qav2_check( 'signature', '' === qav2_hdr( $r, 'X-Servio-Confirm-Secret' ) && 'unknown_kid' === ( $l['reason'] ?? '' ), 'unknown key id: not trusted', $l['reason'] ?? '' );
$r = qav2_call( $tok, $u1, $D, array( 'thing_id' => 1 ), $S + array( 'key' => $other_sk ) );
qav2_check( 'signature', '' === qav2_hdr( $r, 'X-Servio-Confirm-Secret' ), 'known key id, signature made with another key: not trusted' );
$r = qav2_call( $tok, $u1, $D, array( 'thing_id' => 1 ), $S + array( 'sign_host' => 'evil.example' ) );
qav2_check( 'signature', '' === qav2_hdr( $r, 'X-Servio-Confirm-Secret' ), 'signed for another host: not trusted' );
$r = qav2_call( $tok, $u1, $D, array( 'thing_id' => 1 ), $S + array( 'sign_auth' => 'Bearer ' . $tok2 ) );
qav2_check( 'signature', '' === qav2_hdr( $r, 'X-Servio-Confirm-Secret' ), 'signature bound to another access token: not trusted' );
$r = qav2_call( $tok, $u1, $D, array( 'thing_id' => 1 ), $S + array( 'runtime' => 'othernat' ) );
qav2_check( 'signature', '' === qav2_hdr( $r, 'X-Servio-Confirm-Secret' ), 'a runtime name the site does not know: not trusted' );
update_option( 'goldtwmcp_trusted_runtimes', '' );
$r  = qav2_call( $tok, $u1, $D, array( 'thing_id' => 1 ), $S );
$m0 = $plugin->get_manifest_instance()->generate()['confirmation']['runtime_signature']['runtimes'] ?? null;
qav2_check( 'signature', '' === qav2_hdr( $r, 'X-Servio-Confirm-Secret' ) && array() === $m0, 'site owner removed goldnat from the trusted apps: a valid signature gets no secret; manifest runtimes []', $m0 );
update_option( 'goldtwmcp_trusted_runtimes', 'goldnat' );
$home = wp_parse_url( home_url( '/' ) );
$r    = qav2_call( $tok, $u1, $D, array( 'thing_id' => 1 ), $S + array( 'server_host' => 'localhost:8081' ) );
qav2_check( 'signature', '' !== qav2_hdr( $r, 'X-Servio-Confirm-Secret' ), 'reverse proxy changed the Host header: the host of the Site Address is accepted' );
$folder = rtrim( (string) ( $home['path'] ?? '' ), '/' );
if ( '' !== $folder ) {
	$r = qav2_call( $tok, $u1, $D, array( 'thing_id' => 1 ), $S + array( 'server_uri' => '/api/aiconnect-tools?name=' . $D ) );
	qav2_check( 'signature', '' !== qav2_hdr( $r, 'X-Servio-Confirm-Secret' ), 'site in a folder (' . $folder . ') and the proxy strips it: folder + URI is accepted' );
}
// The secret of $cid1 was rotated by the valid calls above: take the newest.
$r     = qav2_call( $tok, $u1, $D, array( 'thing_id' => 1 ), $S );
$sec1b = qav2_hdr( $r, 'X-Servio-Confirm-Secret' );
qav2_check( 'signature', '' !== $sec1b && $sec1b !== $sec1 && $cid1 === ( $r['json']['confirmation_id'] ?? '' ) && true === ( $r['json']['reused'] ?? null ), 'the same call again: same request, a NEW secret' );

echo "\n== Inline decision ==\n";
$r = qav2_call( $tok, $u1, $D, array( 'thing_id' => 1, 'confirmation_id' => $cid1, 'confirm' => true, 'confirm_secret' => $sec1b, 'grant_token' => 'x' ), $S );
qav2_check( 'inline', 200 !== $r['code'] && 0 === qav2_count( 'delete' ) && 0 === qav2_events( 'confirmed_inline', $u1 ), 'confirm:true / the secret sent as tool ARGUMENTS by the model: nothing runs', $r['code'] );
$r     = qav2_call( $tok, $u1, $D, array( 'thing_id' => 1 ), $S );
$sec1b = qav2_hdr( $r, 'X-Servio-Confirm-Secret' );
$r     = qav2_call( $tok, $u1, $D, array( 'thing_id' => 1, 'confirmation_id' => $cid1 ), array( 'headers' => array( 'X-Servio-Confirm-Secret' => $sec1b ) ) );
qav2_check( 'inline', 403 === $r['code'] && 'confirmation_secret_not_allowed' === $r['json']['code'] && 0 === qav2_count( 'delete' ) && 1 === qav2_events( 'secret_refused', $u1, $cid1 ), 'UNSIGNED call with the right secret: 403 confirmation_secret_not_allowed, nothing runs', $r['json'] );
$r = qav2_call( $tok_c, $u1, $D, array( 'thing_id' => 1, 'confirmation_id' => $cid1 ), $S + array( 'headers' => array( 'X-Servio-Confirm-Secret' => $sec1b ) ) );
qav2_check( 'inline', in_array( $r['code'], array( 403, 409 ), true ) && 0 === qav2_count( 'delete' ), 'signed, but through another connection (client) of the same user: refused', $r['json'] );
$r = qav2_call( $tok2, $u2, $D, array( 'thing_id' => 1, 'confirmation_id' => $cid1 ), $S + array( 'headers' => array( 'X-Servio-Confirm-Secret' => $sec1b ) ) );
qav2_check( 'inline', 404 === $r['code'] && 0 === qav2_count( 'delete' ), 'another user with the secret: 404', $r['json'] );
$r = qav2_call( $tok, $u1, $D, array( 'thing_id' => 1, 'confirmation_id' => $cid1 ), $S + array( 'headers' => array( 'X-Servio-Confirm-Secret' => 'csec_' . str_repeat( 'A', 43 ) ) ) );
qav2_check( 'inline', 403 === $r['code'] && 'confirmation_secret_invalid' === $r['json']['code'] && 1 === qav2_events( 'secret_mismatch', $u1, $cid1 ) && 0 === qav2_count( 'delete' ), 'a wrong secret: 403 confirmation_secret_invalid (logged secret_mismatch)', $r['json'] );
$r = qav2_call( $tok, $u1, $D, array( 'thing_id' => 1, 'confirmation_id' => $cid1 ), $S + array( 'headers' => array( 'X-Servio-Confirm-Secret' => $sec1 ) ) );
qav2_check( 'inline', 403 === $r['code'] && 0 === qav2_count( 'delete' ), 'the replaced (old) secret no longer works: 403' );
$r = qav2_call( $tok, $u1, $D, array( 'thing_id' => 99, 'confirmation_id' => $cid1 ), $S + array( 'headers' => array( 'X-Servio-Confirm-Secret' => $sec1b ) ) );
qav2_check( 'inline', 409 === $r['code'] && 'confirmation_mismatch' === $r['json']['code'] && 0 === qav2_count( 'delete' ), 'other arguments with the right secret: 409 confirmation_mismatch, nothing runs', $r['json'] );
$r = qav2_call( $tok, $u1, $D, array( 'thing_id' => 1, 'confirmation_id' => $cid1 ), $S + array( 'headers' => array( 'X-Servio-Confirm-Secret' => $sec1b, 'X-Servio-Confirm-Decision' => 'approve' ) ) );
qav2_check( 'inline', 200 === $r['code'] && 1 === qav2_count( 'delete' ) && 1 === qav2_events( 'confirmed_inline', $u1, $cid1 ) && 'executed' === ( $r['json']['confirmation']['status'] ?? '' ) && 1 === ( $r['json']['thing_id'] ?? 0 ) && '' === qav2_hdr( $r, 'X-Servio-Grant' ), 'inline Approve: 200, the action REALLY ran once, logged confirmed_inline, no grant', array( $r['code'], $r['json'] ) );
$row = Confirmation::get_action( $cid1 );
qav2_check( 'inline', 'executed' === $row['status'] && '' === $row['confirm_secret_hash'], 'the secret is erased after the decision' );
$r = qav2_call( $tok, $u1, $D, array( 'thing_id' => 1, 'confirmation_id' => $cid1 ), $S + array( 'headers' => array( 'X-Servio-Confirm-Secret' => $sec1b ) ) );
qav2_check( 'inline', 409 === $r['code'] && 'confirmation_secret_used' === $r['json']['code'] && 1 === qav2_count( 'delete' ), 'the same secret again (replay): 409 confirmation_secret_used, never runs twice', $r['json'] );
$r    = qav2_call( $tok, $u1, $D, array( 'thing_id' => 2 ), $S );
$cid2 = (string) $r['json']['confirmation_id'];
$r    = qav2_call( $tok, $u1, $D, array( 'thing_id' => 2, 'confirmation_id' => $cid2 ), $S + array( 'headers' => array( 'X-Servio-Confirm-Secret' => qav2_hdr( $r, 'X-Servio-Confirm-Secret' ), 'X-Servio-Confirm-Decision' => 'reject' ) ) );
qav2_check( 'inline', 410 === $r['code'] && 'confirmation_rejected' === $r['json']['code'] && 1 === qav2_count( 'delete' ) && 1 === qav2_events( 'rejected_inline', $u1, $cid2 ), 'inline Decline: 410 confirmation_rejected, nothing ran, logged rejected_inline', $r['json'] );
qav2_as( $u1, static function () { Confirmation::set_context( 'inprocess', 'qa-inproc' ); } );
$_SERVER['HTTP_X_SERVIO_CONFIRM_SECRET'] = 'csec_' . str_repeat( 'B', 43 );
$gw = qav2_as( $u1, static fn() => goldtwmcp_tool_gateway()->call( $D, array( 'thing_id' => 3 ), array( 'caller' => 'qa-inproc', 'user_id' => $u1 ) ) );
unset( $_SERVER['HTTP_X_SERVIO_CONFIRM_SECRET'] );
qav2_check( 'inline', 202 === (int) ( $gw['status'] ?? 0 ) && empty( $gw['confirmation']['inline_approval'] ) && array() === Grant_Policy::take_response_headers(), 'in-process caller (site assistant): 202, never a secret', $gw['status'] ?? null );

echo "\n== Approve and remember (grant token) ==\n";
$r    = qav2_call( $tok, $u1, $D, array( 'thing_id' => 10 ), $S );
$cid  = (string) $r['json']['confirmation_id'];
$r    = qav2_call( $tok, $u1, $D, array( 'thing_id' => 10, 'confirmation_id' => $cid ), $S + array( 'headers' => array( 'X-Servio-Confirm-Secret' => qav2_hdr( $r, 'X-Servio-Confirm-Secret' ), 'X-Servio-Remember' => 'scope=tool; duration=1h' ) ) );
$gtok = qav2_hdr( $r, 'X-Servio-Grant' );
$gid  = (int) ( $r['json']['confirmation']['grant']['grant_id'] ?? 0 );
$g    = qav2_grant_row( $gid );
qav2_check( 'grant', 200 === $r['code'] && 2 === qav2_count( 'delete' ) && 1 === preg_match( '/^sgr_[A-Za-z0-9_-]{43}$/', $gtok ) && false === strpos( $r['raw'], $gtok ) && '' !== qav2_hdr( $r, 'X-Servio-Grant-Expires' ), 'approve + remember: executed, grant token ONLY in the X-Servio-Grant header', array( $r['code'], $r['json']['confirmation'] ?? null ) );
qav2_check( 'grant', $g && 'goldnat' === $g['runtime'] && 'inline_signed' === $g['granted_via'] && 'rest:claude-ai' === $g['client_key'] && $D === $g['tool'] && '1h' === $g['duration'] && abs( strtotime( $g['expires_at'] . ' UTC' ) - ( time() + 3600 ) ) < 120, 'grant row: this tool, runtime goldnat, the token\'s client, ~1 hour', $g ? array_intersect_key( $g, array_flip( array( 'runtime', 'granted_via', 'client_key', 'tool', 'duration', 'expires_at' ) ) ) : null );
qav2_check( 'grant', $g && Grant_Policy::hash_secret( $gtok ) === $g['token_hash'] && false === strpos( (string) wp_json_encode( $g ), $gtok ), 'the grant token is stored as HMAC only' );
$notices = get_user_meta( $u1, 'goldtwmcp_grant_notices', true );
qav2_check( 'grant', is_array( $notices ) && 1 === count( $notices ) && 'goldnat (goldnat.ai)' === $notices[0]['client'] && $D === $notices[0]['tool'] && 1 === qav2_events( 'grant_token_issued', $u1 ), 'the user gets a notice naming "goldnat (goldnat.ai)"; audit event grant_token_issued', $notices );
$r = qav2_call( $tok, $u1, $D, array( 'thing_id' => 11 ), $S + array( 'headers' => array( 'X-Servio-Grant' => $gtok ) ) );
$g = qav2_grant_row( $gid );
qav2_check( 'grant', 200 === $r['code'] && 3 === qav2_count( 'delete' ) && 1 === (int) $g['use_count'] && 1 === qav2_events( 'autonomous_execute', $u1 ), 'next signed call with the token: runs at once (200), counted + logged autonomous_execute', $r['code'] );
$r = qav2_call( $tok, $u1, $D, array( 'thing_id' => 12 ), $S );
qav2_check( 'grant', 202 === $r['code'] && 3 === qav2_count( 'delete' ), 'signed WITHOUT the token: 202 (a token-bound grant needs its token)', $r['code'] );
$r = qav2_call( $tok, $u1, $D, array( 'thing_id' => 12 ), array( 'headers' => array( 'X-Servio-Grant' => $gtok ) ) );
qav2_check( 'grant', 202 === $r['code'] && 'unsigned' === qav2_hdr( $r, 'X-Servio-Grant-Status' ) && 3 === qav2_count( 'delete' ), 'the token on an UNSIGNED call: 202 + X-Servio-Grant-Status unsigned, nothing runs', qav2_hdr( $r, 'X-Servio-Grant-Status' ) );
$r = qav2_call( $tok_c, $u1, $D, array( 'thing_id' => 12 ), $S + array( 'headers' => array( 'X-Servio-Grant' => $gtok ) ) );
qav2_check( 'grant', 202 === $r['code'] && 'other_client' === qav2_hdr( $r, 'X-Servio-Grant-Status' ) && 3 === qav2_count( 'delete' ) && qav2_events( 'grant_token_refused', $u1 ) >= 1, 'the token through ANOTHER connection (client), even signed: other_client (logged)', qav2_hdr( $r, 'X-Servio-Grant-Status' ) );
$r = qav2_call( $tok2, $u2, $D, array( 'thing_id' => 12 ), $S + array( 'headers' => array( 'X-Servio-Grant' => $gtok ) ) );
qav2_check( 'grant', 202 === $r['code'] && 'other_client' === qav2_hdr( $r, 'X-Servio-Grant-Status' ) && 3 === qav2_count( 'delete' ), 'the token presented for ANOTHER user: refused', qav2_hdr( $r, 'X-Servio-Grant-Status' ) );
$r = qav2_call( $tok, $u1, $P, array( 'thing_id' => 12 ), $S + array( 'headers' => array( 'X-Servio-Grant' => $gtok ) ) );
qav2_check( 'grant', 202 === $r['code'] && 'not_covering' === qav2_hdr( $r, 'X-Servio-Grant-Status' ) && 0 === qav2_count( 'purge' ), 'a tool grant does not cover another tool: 202 + not_covering', qav2_hdr( $r, 'X-Servio-Grant-Status' ) );
$r = qav2_call( $tok, $u1, $D, array( 'thing_id' => 12 ), $S + array( 'headers' => array( 'X-Servio-Grant' => 'sgr_' . str_repeat( 'Z', 43 ) ) ) );
qav2_check( 'grant', 202 === $r['code'] && 'invalid' === qav2_hdr( $r, 'X-Servio-Grant-Status' ), 'an unknown token: invalid' );
$r = qav2_call( $tok_w, $u1, $D, array( 'thing_id' => 12 ), $S + array( 'headers' => array( 'X-Servio-Grant' => $gtok ) ) );
qav2_check( 'ceiling', 403 === $r['code'] && 'insufficient_scope' === $r['json']['code'] && 3 === qav2_count( 'delete' ), 'a grant never widens the token: without the delete scope the call is refused before the gate', $r['json'] );
wp_update_user( array( 'ID' => $u1, 'role' => 'subscriber' ) );
update_option( 'goldtwmcp_grants_roles', array( 'editor', 'subscriber' ) );
$r = qav2_call( $tok, $u1, $D, array( 'thing_id' => 12 ), $S + array( 'headers' => array( 'X-Servio-Grant' => $gtok ) ) );
qav2_check( 'ceiling', 403 === $r['code'] && 'insufficient_capability' === $r['json']['code'] && 3 === qav2_count( 'delete' ), 'a grant never widens the user: demoted to subscriber, the same token + grant is refused (insufficient_capability)', $r['json'] );
wp_update_user( array( 'ID' => $u1, 'role' => 'editor' ) );
update_option( 'goldtwmcp_grants_roles', array( 'editor' ) );

echo "\n== Financial vs category ==\n";
$r   = qav2_call( $tok, $u1, $R, array( 'thing_id' => 20 ), $S );
$cid = (string) $r['json']['confirmation_id'];
$r   = qav2_call( $tok, $u1, $R, array( 'thing_id' => 20, 'confirmation_id' => $cid ), $S + array( 'headers' => array( 'X-Servio-Confirm-Secret' => qav2_hdr( $r, 'X-Servio-Confirm-Secret' ), 'X-Servio-Remember' => 'scope=category; duration=today' ) ) );
qav2_check( 'financial', 200 === $r['code'] && 1 === qav2_count( 'refund' ) && '' === qav2_hdr( $r, 'X-Servio-Grant' ) && 'refused:financial_per_tool_only' === qav2_hdr( $r, 'X-Servio-Grant-Status' ) && 'financial_per_tool_only' === ( $r['json']['confirmation']['grant']['refused'] ?? '' ), 'money action + "all destructive": the action runs, the grant is refused (financial_per_tool_only)', qav2_hdr( $r, 'X-Servio-Grant-Status' ) );
$r    = qav2_call( $tok, $u1, $R, array( 'thing_id' => 21 ), $S );
$cid  = (string) $r['json']['confirmation_id'];
$r    = qav2_call( $tok, $u1, $R, array( 'thing_id' => 21, 'confirmation_id' => $cid ), $S + array( 'headers' => array( 'X-Servio-Confirm-Secret' => qav2_hdr( $r, 'X-Servio-Confirm-Secret' ), 'X-Servio-Remember' => 'scope=tool; duration=today' ) ) );
$ftok = qav2_hdr( $r, 'X-Servio-Grant' );
$r2   = qav2_call( $tok, $u1, $R, array( 'thing_id' => 22 ), $S + array( 'headers' => array( 'X-Servio-Grant' => $ftok ) ) );
qav2_check( 'financial', '' !== $ftok && 200 === $r2['code'] && 3 === qav2_count( 'refund' ), 'money action remembered for itself ("today"): the next refund runs at once' );
$r    = qav2_call( $tok, $u1, $P, array( 'thing_id' => 23 ), $S );
$cid  = (string) $r['json']['confirmation_id'];
$r    = qav2_call( $tok, $u1, $P, array( 'thing_id' => 23, 'confirmation_id' => $cid ), $S + array( 'headers' => array( 'X-Servio-Confirm-Secret' => qav2_hdr( $r, 'X-Servio-Confirm-Secret' ), 'X-Servio-Remember' => 'scope=category; duration=today' ) ) );
$ctok = qav2_hdr( $r, 'X-Servio-Grant' );
$cg   = qav2_grant_row( (int) ( $r['json']['confirmation']['grant']['grant_id'] ?? 0 ) );
$end  = ( new DateTime( 'now', wp_timezone() ) )->setTime( 23, 59, 59 )->getTimestamp();
qav2_check( 'category', 200 === $r['code'] && 1 === qav2_count( 'purge' ) && '' !== $ctok && $cg && 'category:destructive' === $cg['tool'] && abs( strtotime( $cg['expires_at'] . ' UTC' ) - $end ) < 120, 'approve + remember "all destructive, today": token issued, ends at 23:59:59 site time', $cg ? $cg['expires_at'] : null );
$r = qav2_call( $tok, $u1, $D, array( 'thing_id' => 24 ), $S + array( 'headers' => array( 'X-Servio-Grant' => $ctok ) ) );
qav2_check( 'category', 200 === $r['code'] && 4 === qav2_count( 'delete' ), 'the category token covers another destructive tool — REAL effect', $r['code'] );
$r = qav2_call( $tok, $u1, $R, array( 'thing_id' => 25 ), $S + array( 'headers' => array( 'X-Servio-Grant' => $ctok ) ) );
qav2_check( 'category', 202 === $r['code'] && 'not_covering' === qav2_hdr( $r, 'X-Servio-Grant-Status' ) && 3 === qav2_count( 'refund' ), 'the category token NEVER covers a money action: 202 + not_covering', qav2_hdr( $r, 'X-Servio-Grant-Status' ) );
update_option( 'goldtwmcp_grants_category', 0 );
$r  = qav2_call( $tok, $u1, $D, array( 'thing_id' => 26 ), $S + array( 'headers' => array( 'X-Servio-Grant' => $ctok ) ) );
$m0 = $plugin->get_manifest_instance()->generate()['confirmation']['grants']['scopes'] ?? null;
qav2_check( 'category', 202 === $r['code'] && 4 === qav2_count( 'delete' ) && array( 'tool' ) === $m0, 'site owner switches category grants off: the category token stops at once; manifest scopes [tool]', array( $r['code'], $m0 ) );
update_option( 'goldtwmcp_grants_category', 1 );

echo "\n== Site switches, permanent, expiry, capability ==\n";
update_option( 'goldtwmcp_grants_never', "qav2.deleteThing\n" );
$r = qav2_call( $tok, $u1, $D, array( 'thing_id' => 30 ), $S + array( 'headers' => array( 'X-Servio-Grant' => $gtok ) ) );
qav2_check( 'stop', 202 === $r['code'] && 'not_covering' === qav2_hdr( $r, 'X-Servio-Grant-Status' ) && 4 === qav2_count( 'delete' ), 'tool on the "always ask" list: the grant is ignored (202)', qav2_hdr( $r, 'X-Servio-Grant-Status' ) );
update_option( 'goldtwmcp_grants_never', '' );
update_option( 'goldtwmcp_grants_kill_switch', 1 );
$r  = qav2_call( $tok, $u1, $D, array( 'thing_id' => 30 ), $S + array( 'headers' => array( 'X-Servio-Grant' => $gtok ) ) );
$m0 = $plugin->get_manifest_instance()->generate()['confirmation']['grants']['enabled'] ?? null;
qav2_check( 'stop', 202 === $r['code'] && 'off' === qav2_hdr( $r, 'X-Servio-Grant-Status' ) && 4 === qav2_count( 'delete' ) && false === $m0, 'emergency stop on: every grant stops at once (202, status off), manifest grants.enabled=false', qav2_hdr( $r, 'X-Servio-Grant-Status' ) );
update_option( 'goldtwmcp_grants_kill_switch', 0 );
$r    = qav2_call( $tok, $u1, $P, array( 'thing_id' => 31 ), $S );
$cid  = (string) $r['json']['confirmation_id'];
$r    = qav2_call( $tok, $u1, $P, array( 'thing_id' => 31, 'confirmation_id' => $cid ), $S + array( 'headers' => array( 'X-Servio-Confirm-Secret' => qav2_hdr( $r, 'X-Servio-Confirm-Secret' ), 'X-Servio-Remember' => 'scope=tool; duration=permanent' ) ) );
$ptok = qav2_hdr( $r, 'X-Servio-Grant' );
$pid  = (int) ( $r['json']['confirmation']['grant']['grant_id'] ?? 0 );
$pg   = qav2_grant_row( $pid );
qav2_check( 'permanent', '' !== $ptok && 'never' === qav2_hdr( $r, 'X-Servio-Grant-Expires' ) && $pg && null === $pg['expires_at'] && 'permanent' === $pg['duration'], 'permanent ("until I remove it"): no expiry, X-Servio-Grant-Expires never' );
update_option( 'goldtwmcp_grants_permanent', 0 );
$r  = qav2_call( $tok, $u1, $P, array( 'thing_id' => 32 ), $S + array( 'headers' => array( 'X-Servio-Grant' => $ptok ) ) );
$m0 = $plugin->get_manifest_instance()->generate()['confirmation']['grants']['durations'] ?? array();
qav2_check( 'permanent', 202 === $r['code'] && 'off' === qav2_hdr( $r, 'X-Servio-Grant-Status' ) && 2 === qav2_count( 'purge' ) && ! in_array( 'permanent', $m0, true ), 'site owner switches permanent grants off: the permanent grant stops at once; the manifest no longer offers it', array( $r['code'], qav2_hdr( $r, 'X-Servio-Grant-Status' ) ) );
$cid = (string) $r['json']['confirmation_id'];
$r   = qav2_call( $tok, $u1, $P, array( 'thing_id' => 32, 'confirmation_id' => $cid ), $S + array( 'headers' => array( 'X-Servio-Confirm-Secret' => qav2_hdr( $r, 'X-Servio-Confirm-Secret' ), 'X-Servio-Remember' => 'scope=tool; duration=permanent' ) ) );
qav2_check( 'permanent', 200 === $r['code'] && 3 === qav2_count( 'purge' ) && 'refused:permanent_off' === qav2_hdr( $r, 'X-Servio-Grant-Status' ) && '' === qav2_hdr( $r, 'X-Servio-Grant' ), 'asking for a permanent grant while it is off: the action runs, the grant is refused (permanent_off)', qav2_hdr( $r, 'X-Servio-Grant-Status' ) );
update_option( 'goldtwmcp_grants_permanent', 1 );
$r = qav2_call( $tok, $u1, $P, array( 'thing_id' => 33 ), $S + array( 'headers' => array( 'X-Servio-Grant' => $ptok ) ) );
qav2_check( 'permanent', 200 === $r['code'] && 4 === qav2_count( 'purge' ), 'switched on again: the same permanent grant works again (nothing was deleted)' );
$wpdb->update( $wpdb->prefix . 'goldtwmcp_autonomy_grants', array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 5 ) ), array( 'id' => $gid ) );
$r = qav2_call( $tok, $u1, $D, array( 'thing_id' => 34 ), $S + array( 'headers' => array( 'X-Servio-Grant' => $gtok ) ) );
qav2_check( 'stop', 202 === $r['code'] && 'expired' === qav2_hdr( $r, 'X-Servio-Grant-Status' ) && 4 === qav2_count( 'delete' ), 'expired grant: 202 + status expired', qav2_hdr( $r, 'X-Servio-Grant-Status' ) );
update_option( 'goldtwmcp_grants_roles', array() );
$r = qav2_call( $tok, $u1, $P, array( 'thing_id' => 35 ), $S + array( 'headers' => array( 'X-Servio-Grant' => $ptok ) ) );
qav2_check( 'capability', 202 === $r['code'] && 'off' === qav2_hdr( $r, 'X-Servio-Grant-Status' ) && 4 === qav2_count( 'purge' ), 'user without the capability goldtwmcp_standing_grant: an existing grant is not honoured (off)', qav2_hdr( $r, 'X-Servio-Grant-Status' ) );
$cid = (string) $r['json']['confirmation_id'];
$r   = qav2_call( $tok, $u1, $P, array( 'thing_id' => 35, 'confirmation_id' => $cid ), $S + array( 'headers' => array( 'X-Servio-Confirm-Secret' => qav2_hdr( $r, 'X-Servio-Confirm-Secret' ), 'X-Servio-Remember' => 'scope=tool; duration=1h' ) ) );
qav2_check( 'capability', 200 === $r['code'] && 5 === qav2_count( 'purge' ) && 'refused:no_permission' === qav2_hdr( $r, 'X-Servio-Grant-Status' ) && '' === qav2_hdr( $r, 'X-Servio-Grant' ), 'user without the capability: inline approval still works, "remember" is refused (no_permission)', qav2_hdr( $r, 'X-Servio-Grant-Status' ) );
qav2_check( 'capability', false === Confirmation::grants_offered_for( $u1, $P, 'destructive' ) && ! user_can( $u1, Grant_Policy::CAPABILITY ), 'the confirm page does not offer "remember" to that user' );
update_option( 'goldtwmcp_grants_roles', array( 'editor' ) );
qav2_check( 'capability', user_can( $u1, Grant_Policy::CAPABILITY ) && true === Confirmation::grants_offered_for( $u1, $P, 'destructive' ), 'role added by the site owner: the capability is back' );
update_option( 'goldtwmcp_grants_enabled', 0 );
$r   = qav2_call( $tok, $u1, $P, array( 'thing_id' => 36 ), $S + array( 'headers' => array( 'X-Servio-Grant' => $ptok ) ) );
$off = Confirmation::grants_offered_for( $u1, $D, 'destructive' );
qav2_check( 'stop', 200 === $r['code'] && 6 === qav2_count( 'purge' ) && false === $off, '"new permissions" off: existing grants keep working, new ones are not offered' );
update_option( 'goldtwmcp_grants_enabled', 1 );

echo "\n== Revoke ==\n";
$ok = qav2_as( $u1, static fn() => Confirmation::revoke_grant( $pid, $u1 ) );
$r  = qav2_call( $tok, $u1, $P, array( 'thing_id' => 40 ), $S + array( 'headers' => array( 'X-Servio-Grant' => $ptok ) ) );
qav2_check( 'revoke', $ok && 202 === $r['code'] && 'revoked' === qav2_hdr( $r, 'X-Servio-Grant-Status' ) && 6 === qav2_count( 'purge' ) && 1 === qav2_events( 'autonomy_revoked', $u1 ), 'removed on the user\'s page: the very next call is 202 + status revoked (logged autonomy_revoked)', qav2_hdr( $r, 'X-Servio-Grant-Status' ) );
qav2_check( 'revoke', false === qav2_as( $u2, static fn() => Confirmation::revoke_grant( (int) $cg['id'], $u2 ) ), 'another user cannot remove someone else\'s grant' );
$r = qav2_grants( $tok, $u1, 'POST', 'grants/revoke', '', array( 'headers' => array( 'X-Servio-Grant' => $ctok ) ) );
qav2_check( 'revoke', 403 === $r['code'] && 'client_not_trusted' === $r['json']['code'], 'runtime revoke endpoint, UNSIGNED: 403 client_not_trusted', $r['json'] );
$r  = qav2_grants( $tok, $u1, 'POST', 'grants/revoke', '', $S + array( 'headers' => array( 'X-Servio-Grant' => $ctok ) ) );
$r2 = qav2_call( $tok, $u1, $D, array( 'thing_id' => 41 ), $S + array( 'headers' => array( 'X-Servio-Grant' => $ctok ) ) );
qav2_check( 'revoke', 200 === $r['code'] && 202 === $r2['code'] && 'revoked' === qav2_hdr( $r2, 'X-Servio-Grant-Status' ) && 1 === qav2_events( 'grant_revoked_runtime', $u1 ), 'runtime revoke endpoint, signed (end of conversation): revoked at once', array( $r['code'], qav2_hdr( $r2, 'X-Servio-Grant-Status' ) ) );

echo "\n== Confirm page: remember + apply to the other waiting requests ==\n";
$wpdb->delete( $wpdb->prefix . 'goldtwmcp_pending_actions', array( 'user_id' => $u1, 'status' => 'pending' ) );
$ids = array();
foreach ( array( array( $D, 50 ), array( $D, 51 ), array( $D, 52 ), array( $P, 53 ), array( $R, 54 ) ) as $w ) {
	$r     = qav2_call( $tok, $u1, $w[0], array( 'thing_id' => $w[1] ) );
	$ids[] = (string) $r['json']['confirmation_id'];
}
$r       = qav2_call( $tok_c, $u1, $D, array( 'thing_id' => 55 ) );
$other_c = (string) $r['json']['confirmation_id'];
$r       = qav2_call( $tok2, $u2, $D, array( 'thing_id' => 56 ) );
$other_u = (string) $r['json']['confirmation_id'];
$before  = array( qav2_count( 'delete' ), qav2_count( 'purge' ), qav2_count( 'refund' ) );
$n_tool  = count( Confirmation::covered_waiting( $u1, Confirmation::hypothetical_grant( Confirmation::get_action( $ids[0] ), 'tool' ), $ids[0] ) );
$n_cat   = count( Confirmation::covered_waiting( $u1, Confirmation::hypothetical_grant( Confirmation::get_action( $ids[0] ), 'category' ), $ids[0] ) );
qav2_check( 'waiting', 2 === $n_tool && 3 === $n_cat, 'the page counts what the rule would cover: 2 for "this action", 3 for "all destructive" (never the refund)', array( $n_tool, $n_cat ) );
$out = qav2_as( $u1, static fn() => Confirmation::confirm( $ids[0], array( 'scope' => 'tool', 'duration' => '1h', 'apply_waiting' => true ) ) );
$st  = array_map( static fn( $i ) => Confirmation::get_action( $i )['status'], array_merge( $ids, array( $other_c, $other_u ) ) );
qav2_check( 'waiting', ! empty( $out['ok'] ) && 2 === ( $out['applied'] ?? 0 ) && $before[0] + 3 === qav2_count( 'delete' ) && array( 'executed', 'executed', 'executed', 'pending', 'pending', 'pending', 'pending' ) === $st, 'approve + remember "this action" + apply: the 2 other deleteThing requests ran; purge, refund, the other client\'s and the other user\'s requests still wait', array( $out['applied'] ?? null, $st ) );
qav2_check( 'waiting', 2 === qav2_events( 'confirmed_via_grant', $u1 ) && $before[1] === qav2_count( 'purge' ) && $before[2] === qav2_count( 'refund' ), 'each applied request is logged confirmed_via_grant; nothing else ran' );
$pg2 = qav2_grant_row( (int) $out['grant']['grant_id'] );
qav2_check( 'waiting', $pg2 && '' === $pg2['token_hash'] && '' === $pg2['runtime'] && 'confirm_page' === $pg2['granted_via'] && 2 === (int) $pg2['use_count'], 'the page grant is token-less, for the generic client, and counted the 2 runs' );
$r = qav2_call( $tok, $u1, $D, array( 'thing_id' => 57 ) );
qav2_check( 'waiting', 200 === $r['code'], 'generic client with a page grant: the next (unsigned) call runs at once — the 1.2.13 behaviour, now with an end time' );
$out = qav2_as( $u1, static fn() => Confirmation::confirm( $ids[4], array( 'scope' => 'category', 'duration' => '1h', 'apply_waiting' => true ) ) );
qav2_check( 'waiting', ! empty( $out['ok'] ) && empty( $out['grant']['grant_id'] ) && 'financial_per_tool_only' === ( $out['grant']['error'] ?? '' ) && 'pending' === Confirmation::get_action( $ids[3] )['status'], 'refund approved with "all destructive": it runs, no grant, the purge request still waits', $out['grant'] ?? null );
$r    = qav2_call( $tok, $u1, $P, array( 'thing_id' => 58 ), $S );
$cidr = (string) $r['json']['confirmation_id'];
$out  = qav2_as( $u1, static fn() => Confirmation::confirm( $cidr, array( 'scope' => 'tool', 'duration' => 'today' ) ) );
$rg   = qav2_grant_row( (int) ( $out['grant']['grant_id'] ?? 0 ) );
$r1   = qav2_call( $tok, $u1, $P, array( 'thing_id' => 59 ) );
$r2   = qav2_call( $tok, $u1, $P, array( 'thing_id' => 59 ), $S );
qav2_check( 'waiting', $rg && 'goldnat' === $rg['runtime'] && '' === $rg['token_hash'] && 202 === $r1['code'] && 200 === $r2['code'], 'a runtime\'s request remembered on the SITE page: the grant belongs to goldnat — only its signed calls use it', array( $rg['runtime'] ?? null, $r1['code'], $r2['code'] ) );
$wpdb->insert( $wpdb->prefix . 'goldtwmcp_autonomy_grants', array( 'user_id' => $u2, 'tool' => $D, 'client_key' => 'rest:claude-ai', 'granted_at' => gmdate( 'Y-m-d H:i:s' ), 'granted_via' => 'confirm_page' ) );
$r = qav2_call( $tok2, $u2, $D, array( 'thing_id' => 60 ) );
qav2_check( 'waiting', 200 === $r['code'], 'a grant row written by 1.2.13–1.2.18 (no scope / expiry columns) still works: this tool, until removed' );

echo "\n== Grant request (settings toggle) ==\n";
$cb = 'https://goldnat.ai/oauth/callback';
qav2_check( 'request', 'goldnat' === Grant_Policy::grant_request_runtime( 'claude-ai', $cb, $oauth ), 'connection client claude-ai + goldnat\'s registered callback → the request is for runtime goldnat' );
qav2_check( 'request', '' === Grant_Policy::grant_request_runtime( 'claude-ai', 'urn:ietf:wg:oauth:2.0:oob', $oauth ), 'client claude-ai + the copy-the-code address → refused (the code may only travel to the runtime\'s own address)' );
qav2_check( 'request', '' === Grant_Policy::grant_request_runtime( 'claude-ai', 'https://claude.ai/api/mcp/auth_callback', $oauth ), 'client claude-ai + Claude\'s own callback → refused (not an address of a trusted runtime)' );
qav2_check( 'request', '' === Grant_Policy::grant_request_runtime( 'claude-ai', 'https://evil.example/cb', $oauth ) && '' === Grant_Policy::grant_request_runtime( 'claude-ai', $cb . '/x', $oauth ), 'an unregistered redirect_uri → refused (exact match, SEC-22)' );
$verifier  = qav2_b64( random_bytes( 32 ) );
$challenge = qav2_b64( hash( 'sha256', $verifier, true ) );
$bad       = Confirmation::create_grant_request( $u1, 'claude-ai', $R, 'financial', 'category', 'today', $challenge, 'goldnat' );
qav2_check( 'request', null === $bad['code'] && 'financial_per_tool_only' === $bad['error'], 'a category request for a money action is refused' );
$req  = Confirmation::create_grant_request( $u1, 'claude-ai', $D, 'destructive', 'tool', 'conversation', $challenge, 'goldnat' );
$code = (string) $req['code'];
qav2_check( 'request', 1 === preg_match( '/^sgc_/', $code ) && 'awaiting_exchange' === qav2_grant_row( $req['grant_id'] )['state'] && null === Confirmation::usable_grant( $u1, $D, 'rest:chatgpt', 'destructive', '', $st0, 'goldnat' ), 'Allow → a one-time code; the grant is not usable before the exchange' );
$body = (string) wp_json_encode( array( 'grant_code' => $code, 'code_verifier' => 'wrong-' . $verifier ) );
$r    = qav2_grants( $tok, $u1, 'POST', 'grants', $body, $S );
qav2_check( 'request', 400 === $r['code'] && 'invalid_grant' === $r['json']['code'], 'exchange with a wrong PKCE verifier: 400 invalid_grant', $r['json'] );
$body = (string) wp_json_encode( array( 'grant_code' => $code, 'code_verifier' => $verifier ) );
$r    = qav2_grants( $tok, $u1, 'POST', 'grants', $body );
$r2   = qav2_grants( $tok, $u1, 'GET', 'grants', '' );
qav2_check( 'request', 403 === $r['code'] && 'client_not_trusted' === $r['json']['code'] && 403 === $r2['code'], 'exchange / list with the RIGHT token but unsigned: 403 client_not_trusted', array( $r['code'], $r2['code'] ) );
$r = qav2_grants( $tok2, $u2, 'POST', 'grants', $body, $S );
qav2_check( 'request', 400 === $r['code'], 'exchange by another user (signed): 400 invalid_grant' );
$r = qav2_grants( $tok_c, $u1, 'POST', 'grants', $body, $S );
qav2_check( 'request', 400 === $r['code'], 'exchange through another connection (client): 400 invalid_grant' );
$r    = qav2_grants( $tok, $u1, 'POST', 'grants', $body, $S );
$rtok = qav2_hdr( $r, 'X-Servio-Grant' );
qav2_check( 'request', 200 === $r['code'] && 1 === preg_match( '/^sgr_/', $rtok ) && false === strpos( $r['raw'], $rtok ) && 'conversation' === ( $r['json']['grant']['duration'] ?? '' ) && strtotime( (string) $r['json']['grant']['expires_at'] ) <= time() + 86400 + 60 && true === ( $r['json']['grant']['token_bound'] ?? null ), 'signed exchange: the grant token comes ONLY in X-Servio-Grant ("this conversation" = 24 h at most)', $r['json'] );
$r = qav2_grants( $tok, $u1, 'POST', 'grants', $body, $S );
qav2_check( 'request', 400 === $r['code'], 'the grant code is single use (replay: 400)' );
$n = qav2_count( 'delete' );
$r = qav2_call( $tok, $u1, $D, array( 'thing_id' => 70 ), $S + array( 'headers' => array( 'X-Servio-Grant' => $rtok ) ) );
qav2_check( 'request', 200 === $r['code'] && $n + 1 === qav2_count( 'delete' ), 'the requested grant works with its token — REAL effect' );
$r    = qav2_grants( $tok, $u1, 'GET', 'grants', '', $S );
$mine = array_column( (array) ( $r['json']['grants'] ?? array() ), 'grant_id' );
qav2_check( 'request', 200 === $r['code'] && in_array( (int) $req['grant_id'], $mine, true ) && false === strpos( $r['raw'], 'sgr_' ) && false === strpos( $r['raw'], 'token_hash' ), 'signed list: this connection\'s grants, no secrets', $mine );

echo "\n== User page data + audit ==\n";
$list = Confirmation::list_grants( $u1 );
qav2_check( 'page', count( $list ) >= 3 && ! in_array( $pid, array_map( 'intval', array_column( $list, 'id' ) ), true ) && ! in_array( $gid, array_map( 'intval', array_column( $list, 'id' ) ), true ), 'the permissions page lists the grants in force (not the removed one, not the expired one)', count( $list ) );
qav2_check( 'page', 'goldnat (goldnat.ai)' === Grant_Policy::client_label( 'goldnat', 'rest:claude-ai' ) && 'Claude AI (Anthropic)' === Grant_Policy::client_label( '', 'rest:claude-ai' ), 'signed requests are shown as "goldnat (goldnat.ai)", whatever the token\'s client id' );
$events = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT event FROM {$wpdb->prefix}goldtwmcp_confirmation_log WHERE user_id = %d", $u1 ) );
$need   = array( 'requested', 'confirmed_inline', 'rejected_inline', 'secret_refused', 'secret_mismatch', 'secret_replay', 'grant_token_issued', 'autonomy_granted', 'grant_refused', 'autonomous_execute', 'grant_token_refused', 'autonomy_revoked', 'grant_revoked_runtime', 'grant_requested', 'confirmed_via_grant', 'executed' );
qav2_check( 'audit', array() === array_diff( $need, $events ), 'every decision, grant, use, refusal and removal is in the audit log', array_values( array_diff( $need, $events ) ) );
$dump = (string) wp_json_encode( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}goldtwmcp_confirmation_log WHERE user_id = %d", $u1 ), ARRAY_A ) );
qav2_check( 'audit', false === strpos( $dump, 'sgr_' ) && false === strpos( $dump, 'csec_' ) && false === strpos( $dump, 'sgc_' ) && false === strpos( $dump, $tok ), 'the audit log holds no secret and no token' );

echo "\n== The user's pages in a real browser session (cookie + nonce) ==\n";
/** A request as the signed-in user: [code, body, Location]. Redirects are not followed. */
$qav2_browser = static function ( $uid, $method, $url, array $post = array(), array $headers = array() ) {
	static $jars = array();
	if ( ! isset( $jars[ $uid ] ) ) {
		$exp          = time() + 3600;
		$session      = WP_Session_Tokens::get_instance( $uid )->create( $exp );
		$jars[ $uid ] = array(
			new WP_Http_Cookie( array( 'name' => SECURE_AUTH_COOKIE, 'value' => wp_generate_auth_cookie( $uid, $exp, 'secure_auth', $session ) ) ),
			new WP_Http_Cookie( array( 'name' => AUTH_COOKIE, 'value' => wp_generate_auth_cookie( $uid, $exp, 'auth', $session ) ) ),
			new WP_Http_Cookie( array( 'name' => LOGGED_IN_COOKIE, 'value' => wp_generate_auth_cookie( $uid, $exp, 'logged_in', $session ) ) ),
		);
	}
	$res = wp_remote_request(
		$url,
		array(
			'method'      => $method,
			'timeout'     => 30,
			'sslverify'   => false,
			'redirection' => 0,
			'cookies'     => $jars[ $uid ],
			'headers'     => $headers,
			'body'        => 'POST' === $method ? $post : null,
		)
	);
	if ( is_wp_error( $res ) ) {
		return array( 0, $res->get_error_message(), '' );
	}
	return array( (int) wp_remote_retrieve_response_code( $res ), (string) wp_remote_retrieve_body( $res ), (string) wp_remote_retrieve_header( $res, 'location' ) );
};
$qav2_nonce   = static function ( $html, $after = '' ) {
	$html = '' !== $after && false !== strpos( $html, $after ) ? substr( $html, strpos( $html, $after ) - 600 ) : $html;
	return preg_match( '/name="_wpnonce" value="([a-f0-9]+)"/', $html, $m ) ? $m[1] : '';
};
$r    = qav2_call( $tok, $u1, $R, array( 'thing_id' => 90 ), $S );
$cidp = (string) $r['json']['confirmation_id'];
qav2_call( $tok, $u1, $R, array( 'thing_id' => 91 ), $S );
list( $code, $html ) = $qav2_browser( $u1, 'GET', add_query_arg( 'confirmation_id', $cidp, Confirmation::page_url() ) );
qav2_check( 'pages', 200 === $code && false !== strpos( $html, 'Refund thing #90' ) && false !== strpos( $html, 'name="remember_duration"' ) && false !== strpos( $html, 'value="permanent"' ) && false !== strpos( $html, 'name="remember_scope"' ) && false !== strpos( $html, 'name="apply_waiting"' ), 'confirm page (an editor, admin.php?page=…): the summary, "remember for" (1 hour / today / until I remove it), scope, "also apply to the other waiting requests"' ); qav2_check( 'pages', false === strpos( $html, 'value="category"' ), 'a money action: the page offers "only this action", never "all destructive"', $code );
qav2_check( 'pages', false !== strpos( $html, 'goldnat (goldnat.ai)' ) && false === strpos( $html, 'csec_' ), 'the page names the signed app "goldnat (goldnat.ai)"; no secret in the page' );
update_option( 'goldtwmcp_grants_roles', array() );
list( $code, $html2 ) = $qav2_browser( $u1, 'GET', add_query_arg( 'confirmation_id', $cidp, Confirmation::page_url() ) );
qav2_check( 'pages', 200 === $code && false === strpos( $html2, 'name="remember_duration"' ) && false !== strpos( $html2, 'value="confirm"' ), 'a user without the capability: Approve / Reject only, no "remember"' );
update_option( 'goldtwmcp_grants_roles', array( 'editor' ) );
list( $code ) = $qav2_browser( $u1, 'POST', Confirmation::page_url(), array( 'goldtwmcp_decision' => 'reject', 'confirmation_id' => $cidp, '_wpnonce' => $qav2_nonce( $html ) ), array( 'Authorization' => 'Bearer ' . $tok ) );
qav2_check( 'pages', 403 === $code && 'pending' === Confirmation::get_action( $cidp )['status'], 'a decision that carries an Authorization header is refused (an agent cannot use the page)', $code );
list( $code ) = $qav2_browser( $u1, 'POST', Confirmation::page_url(), array( 'goldtwmcp_decision' => 'reject', 'confirmation_id' => $cidp, '_wpnonce' => 'bad' ) );
qav2_check( 'pages', 403 === $code && 'pending' === Confirmation::get_action( $cidp )['status'], 'a decision without a valid nonce is refused (CSRF)', $code );
list( $code ) = $qav2_browser( $u1, 'POST', Confirmation::page_url(), array( 'goldtwmcp_decision' => 'reject', 'confirmation_id' => $cidp, '_wpnonce' => $qav2_nonce( $html ) ) );
qav2_check( 'pages', 302 === $code && 'rejected' === Confirmation::get_action( $cidp )['status'], 'Reject on the page (session + nonce + POST): rejected', $code );
list( $code, $html ) = $qav2_browser( $u1, 'GET', Confirmation::page_url( 'permissions' ) );
$live                = Confirmation::list_grants( $u1 );
qav2_check( 'pages', 200 === $code && substr_count( $html, 'name="grant_id"' ) === count( $live ) && false !== strpos( $html, 'goldnat (goldnat.ai)' ) && false !== strpos( $html, 'qav2.deleteThing' ) && false === strpos( $html, 'sgr_' ), '"My AI apps\' permissions": every grant in force with its app, scope, until, use — and no token', array( $code, substr_count( $html, 'name="grant_id"' ), count( $live ) ) );
wp_cache_delete( $u1, 'user_meta' );
qav2_check( 'pages', false !== strpos( $html, 'New AI permission' ) && '' === (string) get_user_meta( $u1, 'goldtwmcp_grant_notices', true ), 'the page shows the "new permission" notice once and marks it as seen' );
$victim = (int) $live[0]['id'];
list( $code ) = $qav2_browser( $u2, 'POST', Confirmation::page_url( 'permissions' ), array( 'goldtwmcp_decision' => 'revoke_grant', 'grant_id' => $victim, '_wpnonce' => $qav2_nonce( $html, 'name="grant_id" value="' . $victim . '"' ) ) );
qav2_check( 'pages', null === qav2_grant_row( $victim )['revoked_at'], 'another user cannot remove the grant through the page', $code );
list( $code ) = $qav2_browser( $u1, 'POST', Confirmation::page_url( 'permissions' ), array( 'goldtwmcp_decision' => 'revoke_grant', 'grant_id' => $victim, '_wpnonce' => $qav2_nonce( $html, 'name="grant_id" value="' . $victim . '"' ) ) );
qav2_check( 'pages', 302 === $code && null !== qav2_grant_row( $victim )['revoked_at'], 'Remove on the page (session + nonce + POST): the grant is revoked', $code );
// Grant request of the runtime's settings toggle.
$gr = array( 'client_id' => 'claude-ai', 'scope' => 'category', 'duration' => 'today', 'redirect_uri' => $cb, 'state' => 'st' . $tag, 'code_challenge' => $challenge, 'code_challenge_method' => 'S256' );
list( $code, $html ) = $qav2_browser( $u1, 'GET', add_query_arg( array_map( 'rawurlencode', $gr ), Confirmation::page_url( 'grant-request' ) ) );
qav2_check( 'pages', 200 === $code && false !== strpos( $html, 'goldnat (goldnat.ai)' ) && false === stripos( $html, 'Claude AI' ) && false !== strpos( $html, 'value="grant_allow"' ), 'grant-request page: names goldnat (goldnat.ai), not the token\'s client; Allow / Don\'t allow', $code );
list( $code, $bad, $loc ) = $qav2_browser( $u1, 'GET', add_query_arg( array_map( 'rawurlencode', array( 'redirect_uri' => 'https://evil.example/cb' ) + $gr ), Confirmation::page_url( 'grant-request' ) ) );
qav2_check( 'pages', '' === $loc && false === strpos( $bad, 'value="grant_allow"' ) && false !== strpos( $bad, 'redirect_uri' ), 'an unregistered redirect_uri: an error on the site, never a redirect, no Allow button (SEC-22)', array( $code, $loc ) );
list( $code, $bad, $loc ) = $qav2_browser( $u1, 'GET', add_query_arg( array_map( 'rawurlencode', array( 'redirect_uri' => 'urn:ietf:wg:oauth:2.0:oob' ) + $gr ), Confirmation::page_url( 'grant-request' ) ) );
qav2_check( 'pages', '' === $loc && false === strpos( $bad, 'value="grant_allow"' ), 'client claude-ai + the copy-the-code address: refused' );
list( $code, , $loc ) = $qav2_browser( $u1, 'POST', Confirmation::page_url( 'grant-request' ), array( 'goldtwmcp_decision' => 'grant_allow', '_wpnonce' => 'bad' ) + $gr );
qav2_check( 'pages', 403 === $code && false === strpos( $loc, 'grant_code=' ), 'Allow without a valid nonce is refused (CSRF, SEC-23)', $code );
list( $code, , $loc ) = $qav2_browser( $u1, 'POST', Confirmation::page_url( 'grant-request' ), array( 'goldtwmcp_decision' => 'grant_allow', '_wpnonce' => $qav2_nonce( $html ), 'redirect_uri' => 'https://evil.example/cb' ) + $gr );
qav2_check( 'pages', 302 !== $code && false === strpos( $loc, 'evil.example' ), 'Allow with a swapped redirect_uri in the POST: no redirect, no code' );
list( $code, , $loc ) = $qav2_browser( $u1, 'POST', Confirmation::page_url( 'grant-request' ), array( 'goldtwmcp_decision' => 'grant_deny', '_wpnonce' => $qav2_nonce( $html ) ) + $gr );
qav2_check( 'pages', 302 === $code && 0 === strpos( $loc, $cb . '?' ) && false !== strpos( $loc, 'error=access_denied' ) && false !== strpos( $loc, 'state=st' . $tag ) && false === strpos( $loc, 'grant_code' ), 'Don\'t allow: back to the registered address with error=access_denied + state', array( $code, $loc ) );
list( $code, , $loc ) = $qav2_browser( $u1, 'POST', Confirmation::page_url( 'grant-request' ), array( 'goldtwmcp_decision' => 'grant_allow', '_wpnonce' => $qav2_nonce( $html ) ) + $gr );
parse_str( (string) wp_parse_url( $loc, PHP_URL_QUERY ), $lq );
qav2_check( 'pages', 302 === $code && 0 === strpos( $loc, $cb . '?' ) && 1 === preg_match( '/^sgc_/', (string) ( $lq['grant_code'] ?? '' ) ) && 'st' . $tag === ( $lq['state'] ?? '' ), 'Allow: redirect to the registered address with a one-time grant_code + state', array( $code, preg_replace( '/sgc_[A-Za-z0-9_-]+/', 'sgc_…', $loc ) ) );
$body = (string) wp_json_encode( array( 'grant_code' => (string) ( $lq['grant_code'] ?? '' ), 'code_verifier' => $verifier ) );
$r    = qav2_grants( $tok, $u1, 'POST', 'grants', $body, $S );
$n    = qav2_count( 'purge' );
$r2   = qav2_call( $tok, $u1, $P, array( 'thing_id' => 92 ), $S + array( 'headers' => array( 'X-Servio-Grant' => qav2_hdr( $r, 'X-Servio-Grant' ) ) ) );
qav2_check( 'pages', 200 === $r['code'] && 'category:destructive' === ( $r['json']['grant']['scope'] ?? '' ) && 200 === $r2['code'] && $n + 1 === qav2_count( 'purge' ), 'the code from the page, exchanged by a signed call: a category token that really works', array( $r['code'], $r2['code'] ) );

echo "\n== Key document + a real web request ==\n";
qav2_check( 'keys', Runtime_Signature::valid_key( 'd441e5ef4fe2046d', Runtime_Signature::PINNED['goldnat']['d441e5ef4fe2046d'] ) && null !== Runtime_Signature::public_key( 'goldnat', 'd441e5ef4fe2046d' ), 'the pinned goldnat key is well formed (kid = first 16 hex of sha256(x))' );
delete_option( 'goldtwmcp_runtime_keys_goldnat' );
$keys  = Runtime_Signature::keys_of( 'goldnat' );
$cache = get_option( 'goldtwmcp_runtime_keys_goldnat', array() );
qav2_check( 'keys', ! empty( $cache['fetched'] ) && isset( $cache['keys']['d441e5ef4fe2046d'] ) && isset( $keys['d441e5ef4fe2046d'] ), 'key refresh from the fixed https URL works and is cached (24 h)', array_keys( (array) ( $cache['keys'] ?? array() ) ) );
$t0 = (int) ( $cache['tried'] ?? 0 );
Runtime_Signature::keys_of( 'goldnat', true );
$cache = get_option( 'goldtwmcp_runtime_keys_goldnat', array() );
qav2_check( 'keys', $t0 === (int) $cache['tried'], 'an unknown key id does not ask the key server again within 10 minutes' );
// Real HTTP requests to this site, signed with the TEST key: the web process must not know it.
$qav2_web = static function ( $method, $url, $body ) use ( $tok ) {
	$p    = wp_parse_url( $url );
	$path = $p['path'] . ( isset( $p['query'] ) ? '?' . $p['query'] : '' );
	$host = strtolower( $p['host'] ) . ( empty( $p['port'] ) ? '' : ':' . $p['port'] );
	$ts   = (string) time();
	$nn   = qav2_b64( random_bytes( 16 ) );
	$msg  = "servio-runtime-v1\n" . $method . "\n" . $host . "\n" . $path . "\n" . $ts . "\n" . $nn . "\n" . hash( 'sha256', $body ) . "\n" . hash( 'sha256', 'Bearer ' . $tok );
	sleep( 2 ); // The site's ring log keeps one line per second.
	$web = wp_remote_request(
		$url,
		array(
			'method'    => $method,
			'timeout'   => 30,
			'sslverify' => false,
			'body'      => 'GET' === $method ? null : $body,
			'headers'   => array(
				'Authorization'          => 'Bearer ' . $tok,
				'Content-Type'           => 'application/json',
				'X-Servio-Runtime'       => 'goldnat',
				'X-Servio-Runtime-Kid'   => $GLOBALS['qav2_kid'],
				'X-Servio-Runtime-Ts'    => $ts,
				'X-Servio-Runtime-Nonce' => $nn,
				'X-Servio-Runtime-Sig'   => qav2_b64( sodium_crypto_sign_detached( $msg, $GLOBALS['qav2_sk'] ) ),
			),
		)
	);
	return array( $web, $host, $path );
};
list( $web, $w_host, $w_path ) = $qav2_web( 'GET', rest_url( 'goldt-webmcp-bridge/v1/grants' ), '' );
if ( is_wp_error( $web ) ) {
	qav2_check( 'web', false, 'real HTTP request to the site', $web->get_error_message() );
} else {
	$wb = json_decode( (string) wp_remote_retrieve_body( $web ), true );
	qav2_check( 'web', 403 === (int) wp_remote_retrieve_response_code( $web ) && 'client_not_trusted' === ( $wb['code'] ?? '' ) && '' === (string) wp_remote_retrieve_header( $web, 'x-servio-grant' ), 'real web request to the grants API signed with the TEST key: 403 — a web request cannot switch a test key on', array( wp_remote_retrieve_response_code( $web ), $wb['code'] ?? null ) );
	$l = qav2_last_log();
	qav2_check( 'web', 'unknown_kid' === ( $l['reason'] ?? '' ) && $GLOBALS['qav2_kid'] === ( $l['info']['kid'] ?? '' ) && in_array( $w_host, (array) ( $l['info']['hosts'] ?? array() ), true ) && in_array( $w_path, (array) ( $l['info']['paths'] ?? array() ), true ) && 0 === (int) ( $l['info']['body_bytes'] ?? -1 ) && 'bearer' === ( $l['info']['authorization'] ?? '' ), 'REST route: the live site computed exactly the host, path, body and Authorization the runtime signed (log line, no secrets)', $l );
}
// The Servio route (/api/aiconnect-tools?name=…) with a real tool of this site that needs confirmation, when there is one.
$real = '';
foreach ( $GLOBALS['qav2_endpoint']->get_all_tools() as $name => $def ) {
	if ( 0 !== strpos( $name, 'qav2.' ) && in_array( $def['required_scope'], array( 'write', 'delete' ), true ) && null !== Confirmation::tool_definition( $name ) ) {
		$real = $name;
		break;
	}
}
if ( '' === $real ) {
	echo "  skip [web] Servio route: this site has no tool that needs confirmation (core only)\n";
} else {
	$body                          = '{"qav2_probe":true}';
	list( $web, $w_host, $w_path ) = $qav2_web( 'POST', home_url( '/api/aiconnect-tools?name=' . $real ), $body );
	$l                             = qav2_last_log();
	qav2_check( 'web', ! is_wp_error( $web ) && '' === (string) wp_remote_retrieve_header( $web, 'x-servio-confirm-secret' ) && 'unknown_kid' === ( $l['reason'] ?? '' ) && in_array( $w_host, (array) ( $l['info']['hosts'] ?? array() ), true ) && in_array( $w_path, (array) ( $l['info']['paths'] ?? array() ), true ) && strlen( $body ) === (int) ( $l['info']['body_bytes'] ?? -1 ) && substr( hash( 'sha256', $body ), 0, 12 ) === ( $l['info']['body_sha256'] ?? '' ), 'Servio route (' . $real . '): no secret for the test key; the live site saw the signed host, path?query and the raw body bytes', $l );
}
