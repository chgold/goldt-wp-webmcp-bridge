<?php
/**
 * Read-only for AI — the 1.6.1 admin notice for updated sites. Unit + HTTP on a live site.
 *
 * Run: sudo -u wordpress-dev wp eval-file wp-content/plugins/goldt-webmcp-bridge/tests/read-only-notice-regression.php
 *
 * Covers: when the notice applies (off because of the upgrade / an administrator's own choice /
 * switch on / constant or filter decides), who sees it (manage_options only), where (Dashboard,
 * Plugins, Goldnat AI Connect screens — not other screens, not the front end), the button
 * (POST + nonce + capability, turns on the same option the Settings page saves), the "Keep
 * changes allowed" link and the X (remembered per user), and the Settings page path
 * (save_admin_choice). HTTP goes to the site's own admin_url() with session cookies of fixture
 * users this test creates (never user 1) and removes again. Cookies and nonces are never printed.
 * The switch and the "chosen" marker are restored to their values before the test.
 *
 * @package GoldtWebMCP
 */

// phpcs:disable WordPress.Security.EscapeOutput, WordPress.Security.ValidatedSanitizedInput, WordPress.NamingConventions.PrefixAllGlobals, WordPress.PHP.DevelopmentFunctions, WordPress.WP.GlobalVariablesOverride, WordPress.DB.DirectDatabaseQuery -- CLI test script (runs inside wp eval-file).
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
use GoldtWebMCP\Core\Read_Only_Mode;
use GoldtWebMCP\Admin\Read_Only_Notice;

if ( ! class_exists( Read_Only_Notice::class ) || ! method_exists( Read_Only_Mode::class, 'off_after_upgrade' ) ) {
	echo "SKIP Goldnat AI Connect 1.6.1 is not active\n";
	return;
}
require_once ABSPATH . 'wp-admin/includes/user.php';
add_filter( 'pre_wp_mail', '__return_false' );

$before_on     = get_option( Read_Only_Mode::OPTION, null );
$before_chosen = get_option( Read_Only_Mode::OPT_CHOSEN, null );
$fail          = 0;
$pass          = 0;
$users         = array();
$last_http     = '';
$check         = static function ( $ok, $label ) use ( &$fail, &$pass, &$last_http ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( ! $ok && '' !== $last_http ? ' [last HTTP answer: ' . $last_http . ']' : '' ) . "\n";
	$ok ? ++$pass : ++$fail;
};
$user          = static function ( $role ) use ( &$users ) {
	$login = 'qa_ron_' . $role . '_' . wp_generate_password( 6, false, false );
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
$flush         = static function () {
	wp_cache_delete( Read_Only_Mode::OPTION, 'options' );
	wp_cache_delete( Read_Only_Mode::OPT_CHOSEN, 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
};
// State "updated from an older version": stored off, no administrator choice.
$upgraded = static function () use ( $flush ) {
	// Forget this process's cached copy first: the site may have changed the option over HTTP,
	// and update_option() skips the write when the cached value already equals the new one.
	$flush();
	update_option( Read_Only_Mode::OPTION, '0' );
	delete_option( Read_Only_Mode::OPT_CHOSEN );
	$flush();
};
$opt      = static function ( $name ) use ( $flush ) {
	$flush();
	global $wpdb;
	return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
};
// A signed-in browser session for a fixture user: cookies for the site's own admin URL.
$session = static function ( $uid ) {
	$exp     = time() + HOUR_IN_SECONDS;
	$token   = WP_Session_Tokens::get_instance( $uid )->create( $exp );
	$secure  = 'https' === wp_parse_url( admin_url(), PHP_URL_SCHEME );
	$auth    = wp_generate_auth_cookie( $uid, $exp, $secure ? 'secure_auth' : 'auth', $token );
	$logged  = wp_generate_auth_cookie( $uid, $exp, 'logged_in', $token );
	$cookies = array(
		new WP_Http_Cookie(
			array(
				'name'  => $secure ? SECURE_AUTH_COOKIE : AUTH_COOKIE,
				'value' => $auth,
			)
		),
		new WP_Http_Cookie(
			array(
				'name'  => LOGGED_IN_COOKIE,
				'value' => $logged,
			)
		),
	);
	return array(
		'uid'     => $uid,
		'cookies' => $cookies,
		'logged'  => $logged,
	);
};
// A nonce exactly as WordPress makes it for that session (user + session token).
$nonce      = static function ( array $s, $action ) {
	$prev                        = get_current_user_id();
	$prev_cookie                 = $_COOKIE[ LOGGED_IN_COOKIE ] ?? null;
	$_COOKIE[ LOGGED_IN_COOKIE ] = $s['logged'];
	wp_set_current_user( $s['uid'] );
	$n = wp_create_nonce( $action );
	wp_set_current_user( $prev );
	if ( null === $prev_cookie ) {
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
	} else {
		$_COOKIE[ LOGGED_IN_COOKIE ] = $prev_cookie;
	}
	return $n;
};
$req        = static function ( array $s, $method, $url, array $body = array() ) use ( &$last_http ) {
	$args = array(
		'method'      => $method,
		'cookies'     => $s['cookies'] ?? array(),
		'timeout'     => 60,
		'redirection' => 0,
		'headers'     => array( 'User-Agent' => 'qa-ro-banner-test' ),
	);
	if ( $body ) {
		$args['body'] = $body;
	}
	$r = wp_remote_request( $url, $args );
	if ( is_wp_error( $r ) ) {
		return array(
			'code'     => 0,
			'body'     => 'transport: ' . $r->get_error_message(),
			'location' => '',
		);
	}
	$out       = array(
		'code'     => (int) wp_remote_retrieve_response_code( $r ),
		'body'     => (string) wp_remote_retrieve_body( $r ),
		'location' => (string) wp_remote_retrieve_header( $r, 'location' ),
	);
	$last_http = $method . ' ' . wp_parse_url( $url, PHP_URL_PATH ) . ' = ' . $out['code'] . ( 200 !== $out['code'] ? ' ' . substr( trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $out['body'] ) ) ), 0, 160 ) : '' );
	return $out;
};
$has_notice = static function ( array $r ) {
	return false !== strpos( $r['body'], 'goldtwmcp-read-only-notice' );
};

try {
	$admin  = $user( 'administrator' );
	$admin2 = $user( 'administrator' );
	$editor = $user( 'editor' );
	$dash   = 'dashboard';
	$ours   = Read_Only_Notice::MENU_SLUG;
	$check( 1 !== $admin && 1 !== $admin2 && 1 !== $editor, 'fixtures: test users are never user 1' );

	// ── screens (unit) ──
	$check( Read_Only_Notice::is_allowed_screen( 'dashboard', '' ), 'screen: Dashboard allowed' );
	$check( Read_Only_Notice::is_allowed_screen( 'plugins', 'plugins' ), 'screen: Plugins allowed' );
	$check( Read_Only_Notice::is_allowed_screen( 'toplevel_page_goldt-webmcp-bridge', $ours ), 'screen: Goldnat AI Connect main page allowed' );
	$check( Read_Only_Notice::is_allowed_screen( 'x_page_ai-connect-settings', $ours ), 'screen: a Goldnat AI Connect sub-page allowed (any translated prefix)' );
	$check( ! Read_Only_Notice::is_allowed_screen( 'edit-post', 'edit' ), 'screen: Posts list not allowed' );
	$check( ! Read_Only_Notice::is_allowed_screen( 'options-general', 'options-general' ), 'screen: Settings > General not allowed' );
	$check( ! Read_Only_Notice::is_allowed_screen( 'profile', 'profile' ), 'screen: Profile not allowed' );
	$check( ! Read_Only_Notice::is_allowed_screen( '', '' ), 'screen: no screen (front end) not allowed' );

	// ── when it applies (unit) ──
	$upgraded();
	$check( Read_Only_Mode::off_after_upgrade(), 'applies: stored off + no administrator choice = off because of the update' );
	$check( Read_Only_Notice::should_show( $admin, $dash, '' ), 'show: administrator on the Dashboard of an updated site' );
	$check( ! Read_Only_Notice::should_show( $editor, $dash, '' ), 'show: not to an editor (no manage_options)' );
	$check( ! Read_Only_Notice::should_show( 0, $dash, '' ), 'show: not to a visitor' );
	$check( ! Read_Only_Notice::should_show( $admin, 'edit-post', 'edit' ), 'show: not on other admin screens' );

	update_option( Read_Only_Mode::OPTION, '1' );
	$flush();
	$check( ! Read_Only_Notice::should_show( $admin, $dash, '' ), 'show: not when the switch is on' );

	delete_option( Read_Only_Mode::OPTION );
	delete_option( Read_Only_Mode::OPT_CHOSEN );
	Read_Only_Mode::on_activate( true );
	$flush();
	$check( ! Read_Only_Notice::should_show( $admin, $dash, '' ), 'show: not on a new install (starts read-only)' );

	delete_option( Read_Only_Mode::OPTION );
	$flush();
	$check( ! Read_Only_Mode::off_after_upgrade(), 'applies: no stored value = not "off because of the update"' );

	// Settings page path: a real change is an administrator's choice; saving the same value is not.
	$upgraded();
	Read_Only_Mode::save_admin_choice( false );
	$check( null === $opt( Read_Only_Mode::OPT_CHOSEN ), 'settings: saving the form without changing the switch is not a choice (notice stays)' );
	Read_Only_Mode::save_admin_choice( true );
	$check( '1' === $opt( Read_Only_Mode::OPTION ) && '1' === $opt( Read_Only_Mode::OPT_CHOSEN ), 'settings: turning it on records the choice' );
	Read_Only_Mode::save_admin_choice( false );
	$flush();
	$check( '0' === $opt( Read_Only_Mode::OPTION ) && ! Read_Only_Mode::off_after_upgrade(), 'settings: turned off again by an administrator = deliberate, no notice' );
	$check( ! Read_Only_Notice::should_show( $admin, $dash, '' ), 'show: not after an administrator chose "off" himself' );

	// Filter decides.
	$upgraded();
	$filter = static function ( $on ) {
		return $on;
	};
	add_filter( 'goldtwmcp_ai_read_only', $filter );
	$check( Read_Only_Mode::decided_elsewhere() && ! Read_Only_Notice::should_show( $admin, $dash, '' ), 'show: not when a goldtwmcp_ai_read_only filter decides' );
	remove_filter( 'goldtwmcp_ai_read_only', $filter );
	$check( Read_Only_Notice::should_show( $admin, $dash, '' ), 'show: back once the filter is gone' );

	// Per-user dismissal (unit).
	update_user_meta( $admin2, Read_Only_Notice::USER_META, (string) time() );
	$check( ! Read_Only_Notice::should_show( $admin2, $dash, '' ) && Read_Only_Notice::should_show( $admin, $dash, '' ), 'dismiss: remembered per user (other administrators still see it)' );
	delete_user_meta( $admin2, Read_Only_Notice::USER_META );

	// ── HTTP on the site itself ──
	$sa      = $session( $admin );
	$sa2     = $session( $admin2 );
	$se      = $session( $editor );
	$a       = admin_url();
	$post_to = admin_url( 'admin-post.php' );
	$upgraded();

	$r = $req( $sa, 'GET', $a . 'index.php' );
	if ( 200 !== $r['code'] ) {
		echo 'NOTE admin request answered ' . $r['code'] . ' ' . substr( wp_strip_all_tags( $r['body'] ), 0, 200 ) . "\n";
	}
	$check( 200 === $r['code'] && $has_notice( $r ), 'http: Dashboard shows the notice to an administrator' );
	$check( false !== strpos( $r['body'], 'name="action" value="' . Read_Only_Notice::ACTION_ON . '"' ) && false !== strpos( $r['body'], 'method="post"' ), 'http: the button is a POST form' );
	$check( false !== strpos( $r['body'], 'action=' . Read_Only_Notice::ACTION_KEEP ) && false !== strpos( $r['body'], 'goldtwmcp-read-only-keep' ), 'http: "Keep changes allowed" link present' );
	$check( false !== strpos( $r['body'], 'is-dismissible goldtwmcp-read-only-notice' ) && false !== strpos( $r['body'], '.goldtwmcp-read-only-notice .notice-dismiss' ), 'http: dismissible (X), and the X is remembered via admin-ajax' );
	$r = $req( $sa, 'GET', $a . 'plugins.php' );
	$check( 200 === $r['code'] && $has_notice( $r ), 'http: Plugins screen shows it' );
	$r = $req( $sa, 'GET', $a . 'admin.php?page=ai-connect-settings' );
	$check( 200 === $r['code'] && $has_notice( $r ), 'http: Goldnat AI Connect > Settings shows it' );
	$r = $req( $sa, 'GET', $a . 'admin.php?page=goldt-webmcp-bridge' );
	$check( 200 === $r['code'] && $has_notice( $r ), 'http: Goldnat AI Connect main page shows it' );
	$r = $req( $sa, 'GET', $a . 'edit.php' );
	$check( 200 === $r['code'] && ! $has_notice( $r ), 'http: Posts screen does not' );
	$r = $req( $sa, 'GET', $a . 'options-general.php' );
	$check( 200 === $r['code'] && ! $has_notice( $r ), 'http: Settings > General does not' );
	$r = $req( $sa, 'GET', home_url( '/' ) );
	$check( ! $has_notice( $r ), 'http: front end never shows it (signed-in administrator)' );
	$r = $req( $se, 'GET', $a . 'index.php' );
	$check( 200 === $r['code'] && ! $has_notice( $r ), 'http: an editor does not see it' );

	// Button refusals: nothing changes.
	$r = $req( $sa, 'POST', $post_to, array( 'action' => Read_Only_Notice::ACTION_ON ) );
	$check( in_array( $r['code'], array( 403, 400 ), true ) && '0' === $opt( Read_Only_Mode::OPTION ), 'button: no nonce = refused, switch unchanged' );
	$r = $req(
		$se,
		'POST',
		$post_to,
		array(
			'action'   => Read_Only_Notice::ACTION_ON,
			'_wpnonce' => $nonce( $se, Read_Only_Notice::ACTION_ON ),
		)
	);
	$check( 403 === $r['code'] && '0' === $opt( Read_Only_Mode::OPTION ), 'button: an editor with a valid nonce = 403, switch unchanged' );
	$r = $req(
		$sa,
		'GET',
		add_query_arg(
			array(
				'action'   => Read_Only_Notice::ACTION_ON,
				'_wpnonce' => $nonce( $sa, Read_Only_Notice::ACTION_ON ),
			),
			$post_to
		)
	);
	$check( 405 === $r['code'] && '0' === $opt( Read_Only_Mode::OPTION ), 'button: GET (even with a nonce) = 405, switch unchanged' );
	$r = $req(
		$sa,
		'POST',
		$post_to,
		array(
			'action'      => Read_Only_Notice::ACTION_ON,
			'_wpnonce'    => $nonce( $sa, Read_Only_Notice::ACTION_ON ),
			'redirect_to' => 'https://evil.example/',
		)
	);
	$check( 302 === $r['code'] && 0 === strpos( $r['location'], $a ) && false === strpos( $r['location'], 'evil.example' ), 'button: a foreign redirect_to is replaced by the Dashboard' );
	$check( '1' === $opt( Read_Only_Mode::OPTION ) && '1' === $opt( Read_Only_Mode::OPT_CHOSEN ), 'button: turned on the same option the Settings page uses + recorded the choice' );
	$check( Read_Only_Mode::enabled(), 'button: Read_Only_Mode::enabled() is now true (write tools refused)' );

	// The button from the Plugins screen: back to the Plugins screen with a confirmation.
	$upgraded();
	$r = $req( $sa, 'GET', $a . 'plugins.php' );
	preg_match( '/name="_wpnonce" value="([^"]+)"/', substr( $r['body'], (int) strpos( $r['body'], 'goldtwmcp-read-only-notice' ) ), $m );
	preg_match( '/name="redirect_to" value="([^"]+)"/', substr( $r['body'], (int) strpos( $r['body'], 'goldtwmcp-read-only-notice' ) ), $m2 );
	$r = $req(
		$sa,
		'POST',
		$post_to,
		array(
			'action'      => Read_Only_Notice::ACTION_ON,
			'_wpnonce'    => html_entity_decode( $m[1] ?? '' ),
			'redirect_to' => html_entity_decode( $m2[1] ?? '' ),
		)
	);
	$check( 302 === $r['code'] && false !== strpos( $r['location'], 'plugins.php' ) && false !== strpos( $r['location'], Read_Only_Notice::RESULT_ARG . '=on' ), 'button: the form as printed works and returns to the Plugins screen' );
	$check( 0 === strpos( $r['location'], 'http' ), 'button: the redirect is an absolute URL on the site' );
	$loc = $r['location'];
	$r   = $req( $sa, 'GET', $loc );
	$check( 200 === $r['code'] && ! $has_notice( $r ) && false !== strpos( $r['body'], 'notice-success' ), 'button: after it, the notice is gone and a confirmation is shown' );
	$r = $req( $sa2, 'GET', $a . 'index.php' );
	$check( 200 === $r['code'] && ! $has_notice( $r ), 'button: switch on = no other administrator sees the notice' );

	// "Keep changes allowed" link.
	$upgraded();
	$r = $req( $sa, 'GET', $a . 'index.php' );
	preg_match( '/href="([^"]*action=' . Read_Only_Notice::ACTION_KEEP . '[^"]*)"/', $r['body'], $mk );
	$keep = html_entity_decode( $mk[1] ?? '' );
	$r    = $req( $sa, 'GET', remove_query_arg( '_wpnonce', $keep ) );
	$check( in_array( $r['code'], array( 403, 400 ), true ) && '' === (string) get_user_meta( $admin, Read_Only_Notice::USER_META, true ), 'keep: without the nonce = refused' );
	$r = $req( $sa, 'GET', $keep );
	wp_cache_delete( $admin, 'user_meta' );
	$check( 302 === $r['code'] && '' !== (string) get_user_meta( $admin, Read_Only_Notice::USER_META, true ), 'keep: the link remembers the dismissal for this user' );
	$check( '0' === $opt( Read_Only_Mode::OPTION ), 'keep: the switch stays off' );
	$r = $req( $sa, 'GET', $a . 'index.php' );
	$check( 200 === $r['code'] && ! $has_notice( $r ), 'keep: the notice does not come back for this administrator' );
	$r = $req( $sa, 'GET', $a . 'plugins.php' );
	$check( 200 === $r['code'] && ! $has_notice( $r ), 'keep: not on the Plugins screen either' );
	$r = $req( $sa2, 'GET', $a . 'index.php' );
	$check( 200 === $r['code'] && $has_notice( $r ), 'keep: another administrator still sees it' );

	// The X (admin-ajax).
	$r = $req( $sa2, 'POST', $a . 'admin-ajax.php', array( 'action' => Read_Only_Notice::ACTION_KEEP ) );
	wp_cache_delete( $admin2, 'user_meta' );
	$check( '' === (string) get_user_meta( $admin2, Read_Only_Notice::USER_META, true ), 'x: without the nonce = refused' );
	$r = $req(
		$se,
		'POST',
		$a . 'admin-ajax.php',
		array(
			'action'      => Read_Only_Notice::ACTION_KEEP,
			'_ajax_nonce' => $nonce( $se, Read_Only_Notice::ACTION_KEEP ),
		)
	);
	wp_cache_delete( $editor, 'user_meta' );
	$check( 403 === $r['code'] && '' === (string) get_user_meta( $editor, Read_Only_Notice::USER_META, true ), 'x: an editor = 403' );
	$r = $req(
		$sa2,
		'POST',
		$a . 'admin-ajax.php',
		array(
			'action'      => Read_Only_Notice::ACTION_KEEP,
			'_ajax_nonce' => $nonce( $sa2, Read_Only_Notice::ACTION_KEEP ),
		)
	);
	wp_cache_delete( $admin2, 'user_meta' );
	$j = json_decode( $r['body'], true );
	$check( 200 === $r['code'] && ! empty( $j['success'] ) && '' !== (string) get_user_meta( $admin2, Read_Only_Notice::USER_META, true ), 'x: the X remembers the dismissal' );
	$r = $req( $sa2, 'GET', $a . 'index.php' );
	$check( 200 === $r['code'] && ! $has_notice( $r ), 'x: the notice does not come back' );

	// Constant decides (last: a constant cannot be undefined in this process).
	$upgraded();
	delete_user_meta( $admin, Read_Only_Notice::USER_META );
	if ( ! defined( 'GOLDTWMCP_AI_READ_ONLY' ) ) {
		define( 'GOLDTWMCP_AI_READ_ONLY', false );
	}
	$check( Read_Only_Mode::decided_elsewhere() && ! Read_Only_Notice::should_show( $admin, $dash, '' ), 'show: not when GOLDTWMCP_AI_READ_ONLY decides' );
} catch ( \Throwable $e ) {
	$check( false, 'exception: ' . get_class( $e ) . ' ' . $e->getMessage() );
} finally {
	foreach ( $users as $uid ) {
		WP_Session_Tokens::get_instance( $uid )->destroy_all();
		wp_delete_user( $uid );
	}
	if ( null === $before_on ) {
		delete_option( Read_Only_Mode::OPTION );
	} else {
		update_option( Read_Only_Mode::OPTION, $before_on );
	}
	if ( null === $before_chosen ) {
		delete_option( Read_Only_Mode::OPT_CHOSEN );
	} else {
		update_option( Read_Only_Mode::OPT_CHOSEN, $before_chosen );
	}
	$flush();
}
echo "\n" . $pass . ' passed, ' . $fail . " failed\n";
if ( $fail > 0 ) {
	exit( 1 );
}
