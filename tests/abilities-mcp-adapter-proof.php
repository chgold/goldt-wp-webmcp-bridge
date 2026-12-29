<?php
/**
 * WordPress MCP Adapter → Goldnat Abilities, end to end over HTTP (DEV only).
 *
 * Run: wp-site dev eval-file wp-content/plugins/goldt-webmcp-bridge/tests/abilities-mcp-adapter-proof.php
 *
 * Needs the MCP Adapter plugin (wordpress.org/plugins/mcp-adapter) active. Creates its own
 * administrator (never user 1), a post and a tag, talks JSON-RPC over HTTPS to the adapter's
 * default server (ABIL_MCP_BASE, default the site's REST URL) and removes everything again.
 * Sign-in: a WordPress session of that user (auth cookie + REST nonce, made here for the test —
 * DEV's Wordfence turns application passwords off). No secret is printed.
 *
 * Proves: one read ability runs through the adapter (goldnat/wordpress-get-post), one write
 * ability (goldnat/wordpress-delete-tag) answers confirmation_required with the confirm URL
 * and does not run, and both calls are in the AI activity log with channel "abilities".
 *
 * @package GoldtWebMCP
 */

// phpcs:disable WordPress.WP.CapitalPDangit.MisspelledInText, WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals, WordPress.PHP.DevelopmentFunctions, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- CLI test script (runs inside wp eval-file).
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

use GoldtWebMCP\Core\Audit_Log;

if ( ! function_exists( 'wp_get_ability' ) || ! wp_get_ability( 'mcp-adapter/execute-ability' ) ) {
	echo "SKIP the MCP Adapter plugin is not active\n";
	return;
}
require_once ABSPATH . 'wp-admin/includes/user.php';
add_filter( 'pre_wp_mail', '__return_false' );

global $wpdb;
$base  = getenv( 'ABIL_MCP_BASE' ) ? (string) getenv( 'ABIL_MCP_BASE' ) : rest_url( 'mcp/mcp-adapter-default-server' );
$fail  = 0;
$pass  = 0;
$check = static function ( $ok, $label ) use ( &$fail, &$pass ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	$ok ? ++$pass : ++$fail;
};

$login   = 'qa_abil_mcp_' . wp_generate_password( 6, false, false );
$uid     = wp_insert_user(
	array(
		'user_login' => $login,
		'user_pass'  => wp_generate_password( 24 ),
		'user_email' => $login . '@example.invalid',
		'role'       => 'administrator',
	)
);
$post_id = 0;
$tag_id  = 0;
// The site's own choice for the Abilities channel (read tools only by default): restored at the end.
$mode_before = get_option( 'goldtwmcp_abilities_mode', null );
try {
	if ( is_wp_error( $uid ) ) {
		throw new \RuntimeException( 'fixture user: ' . $uid->get_error_code() );
	}
	// A real WordPress session of the fixture user: auth cookies + the REST nonce bound to it.
	$expires                     = time() + HOUR_IN_SECONDS;
	$token                       = WP_Session_Tokens::get_instance( $uid )->create( $expires );
	$secure                      = wp_generate_auth_cookie( $uid, $expires, 'secure_auth', $token );
	$plain                       = wp_generate_auth_cookie( $uid, $expires, 'auth', $token );
	$logged                      = wp_generate_auth_cookie( $uid, $expires, 'logged_in', $token );
	$_COOKIE[ LOGGED_IN_COOKIE ] = $logged;
	wp_set_current_user( $uid );
	$nonce = wp_create_nonce( 'wp_rest' );
	wp_set_current_user( 0 );
	unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
	$auth    = array(
		'cookie' => SECURE_AUTH_COOKIE . '=' . rawurlencode( $secure ) . '; ' . AUTH_COOKIE . '=' . rawurlencode( $plain ) . '; ' . LOGGED_IN_COOKIE . '=' . rawurlencode( $logged ),
		'nonce'  => $nonce,
	);
	$post_id = wp_insert_post(
		array(
			'post_title'  => 'QA abilities via MCP Adapter ' . wp_generate_password( 6, false, false ),
			'post_status' => 'publish',
			'post_author' => $uid,
		)
	);
	$term    = wp_insert_term( 'qa-abil-mcp-' . wp_generate_password( 6, false, false ), 'post_tag' );
	$tag_id  = is_wp_error( $term ) ? 0 : (int) $term['term_id'];

	$session = '';
	$proto   = ''; // negotiated protocol version: an HTTP client MUST send it on every request after initialize (MCP 2025-06-18).
	$rpc     = static function ( $method, $params, $id = 1 ) use ( $base, $auth, &$session, &$proto ) {
		$headers = array(
			'Cookie'       => $auth['cookie'],
			'X-WP-Nonce'   => $auth['nonce'],
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json, text/event-stream',
		);
		if ( '' !== $session ) {
			$headers['Mcp-Session-Id'] = $session;
		}
		if ( '' !== $proto ) {
			$headers['MCP-Protocol-Version'] = $proto;
		}
		$res = wp_remote_post(
			$base,
			array(
				'headers' => $headers,
				'timeout' => 60,
				'body'    => wp_json_encode(
					array(
						'jsonrpc' => '2.0',
						'id'      => $id,
						'method'  => $method,
						'params'  => (object) $params,
					)
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			return array(
				'http'  => 0,
				'error' => $res->get_error_message(),
			);
		}
		$sid = wp_remote_retrieve_header( $res, 'mcp-session-id' );
		if ( $sid ) {
			$session = (string) $sid;
		}
		$body = (string) wp_remote_retrieve_body( $res );
		$json = json_decode( $body, true );
		if ( 'initialize' === $method && is_array( $json ) && ! empty( $json['result']['protocolVersion'] ) ) {
			$proto = (string) $json['result']['protocolVersion'];
		}
		return array(
			'http' => (int) wp_remote_retrieve_response_code( $res ),
			'json' => is_array( $json ) ? $json : array( 'raw' => substr( $body, 0, 300 ) ),
		);
	};

	$init = $rpc(
		'initialize',
		array(
			'protocolVersion' => '2025-06-18',
			'capabilities'    => new \stdClass(),
			'clientInfo'      => array(
				'name'    => 'goldnat-qa',
				'version' => '1.0',
			),
		)
	);
	$check( 200 === $init['http'] && isset( $init['json']['result'] ), 'initialize over HTTPS as the signed-in user (HTTP ' . $init['http'] . ')' );
	$list  = $rpc( 'tools/list', array(), 2 );
	$names = array();
	foreach ( (array) ( $list['json']['result']['tools'] ?? array() ) as $t ) {
		$names[] = (string) ( $t['name'] ?? '' );
	}
	echo '  adapter tools: ' . implode( ', ', $names ) . "\n";
	$exec_tool = '';
	$disc_tool = '';
	foreach ( $names as $n ) {
		if ( false !== strpos( $n, 'execute-ability' ) ) {
			$exec_tool = $n;
		}
		if ( false !== strpos( $n, 'discover-abilities' ) ) {
			$disc_tool = $n;
		}
	}
	$check( '' !== $exec_tool && '' !== $disc_tool, 'adapter offers discover + execute' );

	$disc  = $rpc(
		'tools/call',
		array(
			'name'      => $disc_tool,
			'arguments' => new \stdClass(),
		),
		3
	);
	$dtext = wp_json_encode( $disc['json'] );
	$check( false !== strpos( (string) $dtext, 'goldnat\/wordpress-get-post' ) || false !== strpos( (string) $dtext, 'goldnat/wordpress-get-post' ), 'discover lists goldnat abilities' );

	// Read ability.
	$read  = $rpc(
		'tools/call',
		array(
			'name'      => $exec_tool,
			'arguments' => array(
				'ability_name' => 'goldnat/wordpress-get-post',
				'parameters'   => array( 'identifier' => (int) $post_id ),
			),
		),
		4
	);
	$rtext = (string) wp_json_encode( $read['json'] );
	$check( 200 === $read['http'] && false !== strpos( $rtext, 'QA abilities via MCP Adapter' ) && empty( $read['json']['result']['isError'] ), 'read ability through the adapter returns the post' );

	// Default mode (read tools only): a write ability is not offered at all through the adapter.
	delete_option( 'goldtwmcp_abilities_mode' );
	$hidden = $rpc(
		'tools/call',
		array(
			'name'      => $exec_tool,
			'arguments' => array(
				'ability_name' => 'goldnat/wordpress-delete-tag',
				'parameters'   => array( 'term_id' => $tag_id ),
			),
		),
		6
	);
	$htext  = (string) wp_json_encode( $hidden['json'], JSON_UNESCAPED_SLASHES );
	$check( false !== strpos( $htext, 'not found' ) && false === strpos( $htext, 'confirmation_id=conf_' ), 'read-only default: the write ability is not offered through the adapter' );
	clean_term_cache( $tag_id, 'post_tag' );
	$check( get_term( $tag_id, 'post_tag' ) instanceof WP_Term, 'read-only default: tag NOT deleted' );

	// The site owner chose "all tools" for this channel: the write ability exists and asks the user to confirm.
	update_option( 'goldtwmcp_abilities_mode', 'all' );

	// Write (destructive) ability: confirmation, nothing runs.
	$write = $rpc(
		'tools/call',
		array(
			'name'      => $exec_tool,
			'arguments' => array(
				'ability_name' => 'goldnat/wordpress-delete-tag',
				'parameters'   => array( 'term_id' => $tag_id ),
			),
		),
		5
	);
	$wtext = (string) wp_json_encode( $write['json'], JSON_UNESCAPED_SLASHES );
	echo '  write answer: ' . substr( preg_replace( '/conf_[a-z0-9]{32}/', 'conf_…', $wtext ), 0, 600 ) . "\n";
	$check( false !== strpos( $wtext, 'confirmation' ) && false !== strpos( $wtext, 'confirmation_id=conf_' ), 'write ability through the adapter: confirmation required, with the confirm URL' );
	clean_term_cache( $tag_id, 'post_tag' );
	$check( get_term( $tag_id, 'post_tag' ) instanceof WP_Term, 'tag NOT deleted' );

	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT tool, channel, caller, outcome, http_status FROM ' . Audit_Log::table() . ' WHERE user_id = %d ORDER BY log_id', $uid ), ARRAY_A );
	foreach ( $rows as $r ) {
		echo '  audit: ' . implode( ' | ', $r ) . "\n";
	}
	$tools_logged = wp_list_pluck(
		array_filter(
			$rows,
			static function ( $r ) {
				return 'abilities' === $r['channel'];
			}
		),
		'tool'
	);
	$check( in_array( 'wordpress.getPost', $tools_logged, true ) && in_array( 'wordpress.deleteTag', $tools_logged, true ), 'both calls in the AI activity log, channel abilities' );
} catch ( \Throwable $e ) {
	$check( false, 'exception: ' . $e->getMessage() );
} finally {
	if ( null === $mode_before ) {
		delete_option( 'goldtwmcp_abilities_mode' );
	} else {
		update_option( 'goldtwmcp_abilities_mode', $mode_before );
	}
	if ( ! is_wp_error( $uid ) && $uid ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}goldtwmcp_pending_actions WHERE user_id = %d", $uid ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Audit_Log::table() . ' WHERE user_id = %d', $uid ) );
	}
	if ( $tag_id ) {
		wp_delete_term( $tag_id, 'post_tag' );
	}
	if ( $post_id ) {
		wp_delete_post( $post_id, true );
	}
	if ( ! is_wp_error( $uid ) && $uid ) {
		WP_Session_Tokens::get_instance( $uid )->destroy_all();
		wp_delete_user( $uid );
	}
}
echo "\nMCP Adapter proof: {$pass} passed, {$fail} failed\n";
if ( $fail > 0 ) {
	exit( 1 );
}
