<?php
/**
 * Read-only for AI (1.6.0) — unit + integration on a live site.
 *
 *   sudo -u wordpress-dev wp eval-file wp-content/plugins/goldt-webmcp-bridge/tests/read-only-mode-regression.php
 *
 * Covers: fresh install = on / upgrade = off, the gateway (in-process + Abilities), the REST tool
 * endpoint and the native MCP endpoint over HTTP (READ_ONLY_TEST_BASE, default http://localhost:8081),
 * a pending confirmation confirmed after the switch was turned on, the manifest block and the audit row.
 * Creates its own users (never user 1), tokens and posts and removes them again; restores the
 * switch to its value before the test. Tokens are never printed. No e-mail leaves the site.
 *
 * @package GoldtWebMCP
 */

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.NamingConventions.PrefixAllGlobals, WordPress.PHP.DevelopmentFunctions, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- CLI test script (runs inside wp eval-file).
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
use GoldtWebMCP\Core\Read_Only_Mode;
use GoldtWebMCP\Core\Audit_Log;
use GoldtWebMCP\Core\Confirmation;
use GoldtWebMCP\OAuth\OAuth_Server;

if ( ! class_exists( Read_Only_Mode::class ) || ! function_exists( 'goldtwmcp_tool_gateway' ) ) {
	echo "SKIP Goldnat AI Connect 1.6.0 is not active\n";
	return;
}
require_once ABSPATH . 'wp-admin/includes/user.php';
add_filter( 'pre_wp_mail', '__return_false' );

global $wpdb;
$base   = getenv( 'READ_ONLY_TEST_BASE' ) ? rtrim( getenv( 'READ_ONLY_TEST_BASE' ), '/' ) : 'http://localhost:8081';
$gw     = goldtwmcp_tool_gateway();
$before = get_option( Read_Only_Mode::OPTION, null );
$fail   = 0;
$pass   = 0;
$users  = array();
$posts  = array();
$check  = static function ( $ok, $label ) use ( &$fail, &$pass ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	$ok ? ++$pass : ++$fail;
};
$user   = static function ( $role ) use ( &$users ) {
	$login = 'qa_ro_' . $role . '_' . wp_generate_password( 6, false, false );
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
$token  = static function ( $uid, array $scopes ) {
	$t = ( new OAuth_Server() )->create_access_token( 'claude-ai', $uid, $scopes, 'oauth' );
	if ( ! is_array( $t ) ) {
		throw new \RuntimeException( 'fixture token' );
	}
	return (string) $t['access_token'];
};
$http   = static function ( $tok, $url, $body, array $headers = array() ) {
	$h = array_merge(
		array(
			'Content-Type'  => 'application/json',
			'Accept'        => 'application/json, text/event-stream',
			'Authorization' => 'Bearer ' . $tok,
		),
		$headers
	);
	$r = wp_remote_post(
		$url,
		array(
			'headers'     => $h,
			'body'        => wp_json_encode( $body ),
			'timeout'     => 60,
			'redirection' => 0,
		)
	);
	if ( is_wp_error( $r ) ) {
		return array(
			'code' => 0,
			'j'    => null,
		);
	}
	return array(
		'code' => (int) wp_remote_retrieve_response_code( $r ),
		'j'    => json_decode( (string) wp_remote_retrieve_body( $r ), true ) ?? substr( (string) wp_remote_retrieve_body( $r ), 0, 300 ),
	);
};
$call   = static function ( $uid, $tool, array $args = array() ) use ( $gw ) {
	$r = $gw->call_as( $uid, $tool, $args, array( 'caller' => 'qa-read-only', 'rate_bucket' => 'qa-ro-' . wp_generate_password( 6, false, false ) ) );
	Audit_Log::flush();
	return $r;
};
$set    = static function ( $on ) {
	Read_Only_Mode::set( $on );
	wp_cache_delete( Read_Only_Mode::OPTION, 'options' );
	wp_cache_delete( 'alloptions', 'options' );
};
$tools   = $gw->list_tools();
$has_pro = isset( $tools['wordpress.createPost'] );

try {
	// ── defaults (unit) ──
	delete_option( Read_Only_Mode::OPTION );
	Read_Only_Mode::on_activate( true );
	$check( '1' === get_option( Read_Only_Mode::OPTION ), 'default: a fresh install starts read-only' );
	delete_option( Read_Only_Mode::OPTION );
	Read_Only_Mode::on_upgrade();
	$check( '0' === get_option( Read_Only_Mode::OPTION ), 'default: an upgrade keeps writes allowed (off)' );
	Read_Only_Mode::on_activate( true );
	$check( '0' === get_option( Read_Only_Mode::OPTION ), 'default: re-activation never changes an existing value' );
	Read_Only_Mode::on_activate( false );
	$check( '0' === get_option( Read_Only_Mode::OPTION ), 'default: activation of an existing install = off' );
	$check( Read_Only_Mode::is_write( array( 'required_scope' => 'write' ) ) && Read_Only_Mode::is_write( array( 'required_scope' => 'delete' ) ) && Read_Only_Mode::is_write( array( 'required_scope' => 'admin' ) ) && Read_Only_Mode::is_write( array() ) && ! Read_Only_Mode::is_write( array( 'required_scope' => 'read' ) ), 'unit: everything but read is a write (fail closed)' );

	$editor = $user( 'editor' );
	$admin  = $user( 'administrator' );

	// ── switch OFF: writes work ──
	$set( false );
	if ( $has_pro ) {
		$r = $call( $editor, 'wordpress.createPost', array( 'title' => 'qa read-only off ' . wp_generate_password( 4, false, false ) ) );
		$id = (int) ( $r['result']['id'] ?? $r['result']['data']['id'] ?? 0 );
		if ( $id ) {
			$posts[] = $id;
		}
		$check( ! empty( $r['success'] ) && $id > 0 && 'draft' === get_post_status( $id ), 'off: createPost works and the post is a draft by default' );
	}

	// ── switch ON ──
	$set( true );
	$check( Read_Only_Mode::enabled(), 'on: enabled() reads the option' );
	$count_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" );

	$write_tool = $has_pro ? 'wordpress.createPost' : 'wordpress.undoAction';
	$write_args = $has_pro ? array( 'title' => 'qa read-only on' ) : array( 'audit_id' => 'aud_' . str_repeat( '0', 26 ) );
	$r          = $call( $editor, $write_tool, $write_args );
	$check( false === $r['success'] && 403 === $r['status'] && 'ai_read_only' === ( $r['error']['code'] ?? '' ) && 'read_only' === $r['denied_layer'], 'on: gateway refuses ' . $write_tool . ' (403 ai_read_only, layer read_only)' );
	$check( false !== strpos( (string) ( $r['error']['message'] ?? '' ), 'Read-only for AI' ), 'on: the message names the switch' );
	$check( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ) === $count_before, 'on: nothing was created' );
	$aid = (string) ( $r['audit_id'] ?? '' );
	$row = '' !== $aid ? Audit_Log::get( $aid ) : null;
	$check( is_array( $row ) && 'read_only' === ( $row['denied_layer'] ?? $row['layer'] ?? '' ), 'on: one audit row with layer read_only' );

	$r = $call( $editor, 'wordpress.getSiteInfo' );
	$check( ! empty( $r['success'] ), 'on: read tools still work (getSiteInfo)' );
	$acc = $gw->check_access_as( $editor, $write_tool );
	$check( false === $acc['allowed'] && 'read_only' === $acc['layer'], 'on: check_access says read_only (Abilities permission)' );

	// Every registered non-read tool of every add-on is refused by the gateway check.
	$leak = array();
	foreach ( $tools as $name => $def ) {
		if ( 'read' === $def['required_scope'] ) {
			continue;
		}
		$a = $gw->check_access_as( $admin, $name );
		if ( $a['allowed'] || 'read_only' !== $a['layer'] ) {
			$leak[] = $name . '=' . ( $a['layer'] ?? 'allowed' );
		}
	}
	$check( empty( $leak ), 'on: all ' . count( array_filter( $tools, static fn( $d ) => 'read' !== $d['required_scope'] ) ) . ' write tools of core + add-ons refused for an administrator' . ( $leak ? ' — ' . implode( ', ', array_slice( $leak, 0, 5 ) ) : '' ) );

	$ab = \GoldtWebMCP_Plugin::instance();
	if ( method_exists( $ab, 'get_abilities_bridge' ) && $ab->get_abilities_bridge() ) {
		$prev = get_current_user_id();
		wp_set_current_user( $editor );
		$p = $ab->get_abilities_bridge()->permission( $write_tool );
		wp_set_current_user( $prev );
		$check( is_wp_error( $p ) && 'ai_read_only' === $p->get_error_code(), 'on: Abilities permission callback answers ai_read_only' );
	}

	$manifest = $ab->get_manifest_instance()->generate();
	$check( ! empty( $manifest['site_policy']['read_only'] ), 'on: manifest site_policy.read_only = true' );

	// REST tool endpoint + native MCP endpoint over HTTP.
	$tok = $token( $editor, array( 'read', 'write', 'delete' ) );
	$h   = $http( $tok, $base . '/?rest_route=/goldt-webmcp-bridge/v1/tools/' . $write_tool, $write_args );
	$check( 403 === $h['code'] && 'ai_read_only' === ( $h['j']['code'] ?? $h['j']['error']['code'] ?? '' ), 'on: REST tool endpoint 403 ai_read_only (HTTP ' . $h['code'] . ( 403 === $h['code'] ? '' : ' ' . substr( (string) wp_json_encode( $h['j'] ), 0, 300 ) ) . ')' );
	$h = $http( $tok, $base . '/?rest_route=/goldt-webmcp-bridge/v1/tools/wordpress.getSiteInfo', array() );
	$check( 200 === $h['code'], 'on: REST read tool 200' );
	$h    = $http(
		$tok,
		$base . '/api/aiconnect-mcp',
		array(
			'jsonrpc' => '2.0',
			'id'      => 7,
			'method'  => 'tools/call',
			'params'  => array(
				'name'      => $write_tool,
				'arguments' => (object) $write_args,
			),
		),
		array( 'MCP-Protocol-Version' => '2025-06-18' )
	);
	$text = wp_json_encode( $h['j'] );
	$check( 200 === $h['code'] && ! empty( $h['j']['result']['isError'] ) && false !== strpos( (string) $text, 'ai_read_only' ), 'on: MCP tools/call answers isError with ai_read_only' );
	$check( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ) === $count_before, 'on: nothing was created over HTTP' );

	// A pending confirmation asked while writes were allowed, confirmed after the switch went on.
	if ( $has_pro && isset( $tools['wordpress.deletePost'] ) ) {
		$set( false );
		$victim  = wp_insert_post(
			array(
				'post_title'  => 'qa read-only victim',
				'post_status' => 'draft',
				'post_author' => $editor,
			)
		);
		$posts[] = (int) $victim;
		$r       = $call( $editor, 'wordpress.deletePost', array( 'post_id' => (int) $victim, 'force' => true ) );
		$cid     = (string) ( $r['confirmation']['confirmation_id'] ?? '' );
		$check( 202 === $r['status'] && '' !== $cid, 'off: deletePost force waits for the user (202)' );
		$set( true );
		if ( '' !== $cid ) {
			$prev = get_current_user_id();
			wp_set_current_user( $editor );
			$c = Confirmation::confirm( $cid );
			wp_set_current_user( $prev );
			$check( is_array( get_post( $victim ) ? (array) get_post( $victim ) : null ), 'on: the user confirmed later — the post still exists' );
			$msg = is_wp_error( $c ) ? $c->get_error_code() : wp_json_encode( $c );
			$check( false !== strpos( (string) $msg, 'ai_read_only' ), 'on: the confirmed run answers ai_read_only' );
		}
	}

	// ── OFF again: writes work again ──
	$set( false );
	$check( ! Read_Only_Mode::enabled(), 'off: switch turned off' );
	$r = $call( $editor, $write_tool, $write_args );
	$check( 'read_only' !== $r['denied_layer'], 'off: ' . $write_tool . ' no longer refused by the switch' );
	if ( $has_pro && ! empty( $r['success'] ) ) {
		$posts[] = (int) ( $r['result']['id'] ?? $r['result']['data']['id'] ?? 0 );
	}

	// Constant / filter override.
	add_filter( 'goldtwmcp_ai_read_only', '__return_true' );
	$check( Read_Only_Mode::enabled(), 'filter: goldtwmcp_ai_read_only forces it on' );
	remove_filter( 'goldtwmcp_ai_read_only', '__return_true' );
} catch ( \Throwable $e ) {
	$check( false, 'exception: ' . $e->getMessage() );
} finally {
	if ( null === $before ) {
		delete_option( Read_Only_Mode::OPTION );
	} else {
		update_option( Read_Only_Mode::OPTION, $before );
	}
	foreach ( array_filter( $posts ) as $p ) {
		wp_delete_post( (int) $p, true );
	}
	foreach ( $users as $u ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}goldtwmcp_oauth_tokens WHERE user_id = %d", $u ) );
		wp_delete_user( $u );
	}
}
echo "\n{$pass} passed, {$fail} failed\n";
if ( $fail > 0 ) {
	exit( 1 );
}
