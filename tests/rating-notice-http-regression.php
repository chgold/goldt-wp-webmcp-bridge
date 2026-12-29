<?php
/**
 * Rating request (admin notice) — real admin page loads over HTTP, English and Hebrew admin.
 *
 * Run: wp-site dev eval-file wp-content/plugins/goldt-webmcp-bridge/tests/rating-notice-http-regression.php
 *
 * Why this file exists: in 1.8.0's first candidate the notice passed every in-process check and
 * never appeared in a browser. wp-admin/admin-header.php fires admin_enqueue_scripts BEFORE it
 * fills WP_Screen::$parent_base (set_parentage()), the notice asked "is this one of our screens?"
 * at that moment, got "no", and remembered the answer for the rest of the page load. So this test
 * loads every Goldnat AI Connect admin screen the way a browser does (session cookies of fixture
 * users) and looks at the HTML that comes back.
 *
 * Covers: the notice AND its script on every screen of the plugin, in an English and in a Hebrew
 * admin; absent for a user who cannot manage the site, on other screens, on the front end, after
 * "Don't ask again", during the 30 days of "Maybe later", after "Rate"; the three answers through
 * the signed links of the page itself (wrong nonce / no capability = refused, nothing stored);
 * the X (admin-ajax); "Rate" leads to WordPress.org's reviews page of this plugin in a new tab;
 * the answer is one per site. Also: the X script of the plugin's two other notices is present on
 * the plugin's own screens (same root cause).
 *
 * The HTTP requests reach the copy of the plugin the SITE runs (not a worktree loaded by WP-CLI).
 * Uses its own users (never user 1) and its own rows in the activity log, and removes them. The
 * site's stored answer (and the activation time, when it had to be moved back) are put back
 * exactly as they were. Cookies and nonces are never printed.
 *
 * @package GoldtWebMCP
 */

// phpcs:disable WordPress.WP.CapitalPDangit.MisspelledInText, WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals, WordPress.PHP.DevelopmentFunctions, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, Squiz.Commenting, WordPress.Security.ValidatedSanitizedInput, WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions, WordPress.Security.NonceVerification -- CLI test script (runs inside wp eval-file).
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

use GoldtWebMCP\Admin\Abilities_Notice;
use GoldtWebMCP\Admin\Rating_Notice;
use GoldtWebMCP\Admin\Read_Only_Notice;
use GoldtWebMCP\Core\Audit_Log;

if ( ! class_exists( Rating_Notice::class ) ) {
	echo "SKIP the rating notice is not in this build\n";
	return;
}
if ( ! Audit_Log::installed() ) {
	echo "SKIP the AI activity log table is not installed on this site\n";
	return;
}
require_once ABSPATH . 'wp-admin/includes/user.php';
add_filter( 'pre_wp_mail', '__return_false' );

global $wpdb;
$fail  = 0;
$pass  = 0;
$check = static function ( $ok, $label ) use ( &$fail, &$pass ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	$ok ? ++$pass : ++$fail;
};
// The stored row itself (other processes answer the HTTP requests: no object cache in between).
$raw   = static function ( $name ) use ( $wpdb ) {
	return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
};
$state = static function () use ( $raw ) {
	$v = maybe_unserialize( $raw( Rating_Notice::OPTION ) );
	return is_array( $v ) ? $v : array();
};
// One option row as stored (value + autoload), and putting it back exactly (null = no row).
$row   = static function ( $name ) use ( $wpdb ) {
	return $wpdb->get_row( $wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", $name ), ARRAY_A );
};
$put   = static function ( $name, $stored ) use ( $wpdb ) {
	delete_option( $name );
	if ( is_array( $stored ) ) {
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => $name,
				'option_value' => $stored['option_value'],
				'autoload'     => $stored['autoload'],
			)
		);
	}
	wp_cache_delete( $name, 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
};
$clear = static function () use ( $put ) {
	$put( Rating_Notice::OPTION, null );
};

$users   = array();
$make    = static function ( $role, $locale = '' ) use ( &$users ) {
	$login = 'qa_rateh_' . $role . '_' . wp_generate_password( 6, false, false );
	$id    = wp_insert_user(
		array(
			'user_login' => $login,
			'user_pass'  => wp_generate_password( 24 ),
			'user_email' => $login . '@example.invalid',
			'role'       => $role,
			'locale'     => $locale,
		)
	);
	if ( is_wp_error( $id ) ) {
		throw new \RuntimeException( 'fixture user: ' . $id->get_error_code() );
	}
	$users[] = (int) $id;
	return (int) $id;
};
$quiet   = static function ( $uid ) {
	// The plugin's notices with something to decide come first; this user has answered them.
	update_user_meta( $uid, Read_Only_Notice::USER_META, (string) time() );
	update_user_meta( $uid, Abilities_Notice::USER_META, (string) time() );
};
$session = static function ( $uid ) {
	$exp    = time() + HOUR_IN_SECONDS;
	$token  = WP_Session_Tokens::get_instance( $uid )->create( $exp );
	$secure = 'https' === wp_parse_url( admin_url(), PHP_URL_SCHEME );
	$logged = wp_generate_auth_cookie( $uid, $exp, 'logged_in', $token );
	return array(
		'uid'     => $uid,
		'logged'  => $logged,
		'cookies' => array(
			new WP_Http_Cookie(
				array(
					'name'  => $secure ? SECURE_AUTH_COOKIE : AUTH_COOKIE,
					'value' => wp_generate_auth_cookie( $uid, $exp, $secure ? 'secure_auth' : 'auth', $token ),
				)
			),
			new WP_Http_Cookie(
				array(
					'name'  => LOGGED_IN_COOKIE,
					'value' => $logged,
				)
			),
		),
	);
};
// A nonce exactly as WordPress makes it for that session (user + session token).
$nonce  = static function ( array $s, $action ) {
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
$req    = static function ( array $s, $method, $url, array $body = array() ) {
	$args = array(
		'method'      => $method,
		'cookies'     => $s['cookies'] ?? array(),
		'timeout'     => 60,
		'redirection' => 0,
		'headers'     => array( 'User-Agent' => 'qa-rating-notice-test' ),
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
	return array(
		'code'     => (int) wp_remote_retrieve_response_code( $r ),
		'body'     => (string) wp_remote_retrieve_body( $r ),
		'location' => (string) wp_remote_retrieve_header( $r, 'location' ),
	);
};
$has    = static function ( array $r ) {
	return false !== strpos( $r['body'], 'is-dismissible goldtwmcp-rating-notice' );
};
$script = static function ( array $r ) {
	return false !== strpos( $r['body'], 'var n=".goldtwmcp-rating-notice"' ) && false !== strpos( $r['body'], '"action":"' . Rating_Notice::ACTION . '"' );
};
$any    = static function ( array $r ) {
	return false !== strpos( $r['body'], 'goldtwmcp-rating' );
};
// The href of one of the notice's links, as the page printed it.
$link = static function ( array $r, $css ) {
	if ( 1 !== preg_match( '/<a [^>]*class="[^"]*' . preg_quote( $css, '/' ) . '[^"]*"[^>]*>/', $r['body'], $m ) ) {
		return array( '', '' );
	}
	return array( 1 === preg_match( '/href="([^"]+)"/', $m[0], $h ) ? html_entity_decode( $h[1] ) : '', $m[0] );
};

$own     = Read_Only_Notice::MENU_SLUG;
$a       = admin_url();
$screens = array(
	'main page'             => $own,
	'Settings'              => 'ai-connect-settings',
	'Connect AI apps (MCP)' => \GoldtWebMCP\Admin\Mcp_Settings::PAGE,
	'Approved apps'         => \GoldtWebMCP\Admin\Approved_Apps_Page::PAGE,
	'AI permissions'        => \GoldtWebMCP\Admin\Grant_Settings::PAGE,
	'AI activity log'       => \GoldtWebMCP\Admin\Audit_Admin_Pages::ADMIN_SLUG,
	'Token Registry'        => \GoldtWebMCP\Admin\Token_Registry_Admin::PAGE_SLUG,
	'OAuth Tokens'          => 'ai-connect-oauth',
);
$table   = Audit_Log::table();
$marker  = 'qarateh.' . strtolower( wp_generate_password( 8, false, false ) );
$now     = time();
$day     = DAY_IN_SECONDS;

$answer_before    = $row( Rating_Notice::OPTION );
$installed_before = $row( 'goldtwmcp_installed' );
$previous         = get_current_user_id();

try {
	// ------------------------------------------------------------ fixtures: users + real use.
	$admin    = $make( 'administrator', 'en_US' );
	$admin_he = $make( 'administrator', 'he_IL' );
	$admin3   = $make( 'administrator', 'en_US' ); // Has not answered the plugin's other notices.
	$editor   = $make( 'editor', 'en_US' );
	$quiet( $admin );
	$quiet( $admin_he );
	$check( $admin > 1 && $admin_he > 1 && $editor > 1, 'fixture users: administrators (English, Hebrew) and an editor (not user 1)' );

	for ( $i = 0; $i < Rating_Notice::MIN_CALLS; $i++ ) {
		$wpdb->insert(
			$table,
			array(
				'audit_id' => strtoupper( substr( md5( $marker . $i ), 0, 26 ) ),
				'log_date' => $now - $i,
				'user_id'  => $admin,
				'tool'     => $marker,
				'outcome'  => 'success',
			)
		);
	}
	$was = (int) ( $installed_before['option_value'] ?? 0 );
	if ( $was <= 0 || $now - $was < ( Rating_Notice::MIN_DAYS + 1 ) * $day ) {
		$put(
			'goldtwmcp_installed',
			array(
				'option_value' => (string) ( $now - 400 * $day ),
				'autoload'     => $installed_before['autoload'] ?? 'off',
			)
		);
		echo "NOTE activation time moved back for the test (put back at the end)\n";
	}
	$clear();
	$usage = Rating_Notice::usage();
	$check( Rating_Notice::eligible( Rating_Notice::state(), $usage['installed'], $usage['calls'], $usage['last_call'], $now ), 'the site meets the conditions (25 successful calls, recent, 14+ days, not answered)' );

	$sa  = $session( $admin );
	$she = $session( $admin_he );
	$s3  = $session( $admin3 );
	$se  = $session( $editor );

	// The real order of a page load, in this process: enqueue first, parent filled later.
	wp_set_current_user( $admin );
	set_current_screen( 'toplevel_page_' . $own );
	$had_parent             = $GLOBALS['parent_file'] ?? null;
	$GLOBALS['parent_file'] = $own;
	list( , $early )        = Read_Only_Notice::current_screen_parts();
	$check( '' === (string) get_current_screen()->parent_base && $own === $early, 'at admin_enqueue_scripts WordPress has not filled the screen\'s parent yet: the menu\'s answer is used' );
	$GLOBALS['parent_file'] = 'users.php?x=1';
	list( , $early )        = Read_Only_Notice::current_screen_parts();
	$check( 'users' === $early, 'the menu\'s answer is read the way WordPress reads it (users.php?x=1 = users)' );
	get_current_screen()->set_parentage( 'index.php' );
	list( , $late ) = Read_Only_Notice::current_screen_parts();
	$check( 'index' === $late, 'once WordPress filled the parent, that one is used' );
	if ( null === $had_parent ) {
		unset( $GLOBALS['parent_file'] );
	} else {
		$GLOBALS['parent_file'] = $had_parent;
	}
	$GLOBALS['current_screen'] = null;
	wp_set_current_user( $previous );

	// ------------------------------------------------------------ every screen, both languages.
	foreach (
		array(
			'English' => array( $sa, 'lang="en-US"' ),
			'Hebrew'  => array( $she, 'lang="he-IL"' ),
		) as $lang => $who
	) {
		foreach ( $screens as $name => $slug ) {
			$r = $req( $who[0], 'GET', $a . 'admin.php?page=' . $slug );
			if ( 200 !== $r['code'] ) {
				echo 'NOTE ' . $slug . ' answered ' . $r['code'] . ' ' . substr( trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $r['body'] ) ) ), 0, 160 ) . "\n";
			}
			$check( 200 === $r['code'] && false !== strpos( $r['body'], $who[1] ) && $has( $r ) && $script( $r ), "http ({$lang} admin): {$name} shows the notice and loads its script" );
			$check( false !== strpos( $r['body'], 'id="wpfooter"' ) && false === strpos( $r['body'], 'wp-die-message' ), "http ({$lang} admin): {$name} is a complete page (no fatal error)" );
		}
	}
	$r = $req( $she, 'GET', $a . 'admin.php?page=' . $own );
	$check( $has( $r ) && false === strpos( $r['body'], 'Maybe later' ) && false === strpos( $r['body'], 'Rate on WordPress.org' ), 'http (Hebrew admin): the notice is translated' );

	// ------------------------------------------------------------ the notice as printed.
	$r                  = $req( $sa, 'GET', $a . 'admin.php?page=ai-connect-settings' );
	list( $rate, $tag ) = $link( $r, 'goldtwmcp-rating-rate' );
	list( $later )      = $link( $r, 'goldtwmcp-rating-later' );
	list( $never )      = $link( $r, 'goldtwmcp-rating-never' );
	$check( '' !== $rate && false !== strpos( $tag, 'target="_blank"' ) && 1 === preg_match( '/rel="[^"]*noopener[^"]*"/', $tag ), 'http: "Rate on WordPress.org" opens in a new tab with rel noopener' );
	$check( 0 === strpos( $rate, $a . 'admin-post.php?' ) && false !== strpos( $rate, 'choice=rate' ) && false !== strpos( $rate, '_wpnonce=' ) && false !== strpos( $later, 'choice=later' ) && false !== strpos( $never, 'choice=never' ), 'http: three signed links (rate / later / never) to admin-post.php' );
	$check( 1 === substr_count( $r['body'], 'is-dismissible goldtwmcp-rating-notice' ), 'http: printed once' );

	// ------------------------------------------------------------ who does not see it, and where.
	foreach (
		array(
			'Dashboard'          => 'index.php',
			'Plugins'            => 'plugins.php',
			'Posts'              => 'edit.php',
			'Settings > General' => 'options-general.php',
			'Users'              => 'users.php',
			'Profile'            => 'profile.php',
		) as $name => $path
	) {
		$r = $req( $sa, 'GET', $a . $path );
		$check( 200 === $r['code'] && ! $any( $r ), "http: not on another screen ({$name})" );
	}
	$r = $req( $sa, 'GET', home_url( '/' ) );
	$check( ! $any( $r ), 'http: never on the front end (signed-in administrator)' );
	$r = $req( $se, 'GET', $a . 'index.php' );
	$check( 200 === $r['code'] && ! $any( $r ), 'http: an editor does not see it (Dashboard)' );
	$r = $req( $se, 'GET', $a . 'admin.php?page=' . $own );
	$check( 403 === $r['code'] && ! $any( $r ), 'http: an editor cannot open the plugin\'s screen at all' );
	$r = $req( array(), 'GET', $a . 'admin.php?page=' . $own );
	$check( 302 === $r['code'] && ! $any( $r ), 'http: nobody signed in = sign-in page' );

	// One notice at a time; and the X of the plugin's other notices works on our screens too.
	wp_set_current_user( $admin3 );
	$ro = Read_Only_Notice::should_show( $admin3, 'toplevel_page_' . $own, $own );
	$ab = Abilities_Notice::should_show( $admin3, 'toplevel_page_' . $own, $own );
	wp_set_current_user( $previous );
	if ( $ro || $ab ) {
		$r = $req( $s3, 'GET', $a . 'admin.php?page=' . $own );
		$check( 200 === $r['code'] && ! $any( $r ), 'http: another notice of the plugin is shown: the rating request waits' );
		if ( $ro ) {
			$check( false !== strpos( $r['body'], 'goldtwmcp-read-only-notice"' ) && false !== strpos( $r['body'], '".goldtwmcp-read-only-notice .notice-dismiss"' ), 'http: the read-only notice on the plugin\'s screen has its X script' );
		}
		if ( $ab ) {
			$check( false !== strpos( $r['body'], 'goldtwmcp-abilities-notice"' ) && false !== strpos( $r['body'], '".goldtwmcp-abilities-notice .notice-dismiss"' ), 'http: the Abilities notice on the plugin\'s screen has its X script' );
		}
	} else {
		echo "SKIP one-notice-at-a-time over HTTP (no other notice applies to this site right now)\n";
	}

	// ------------------------------------------------------------ refusals: nothing is stored.
	$bad = preg_replace( '/_wpnonce=[^&]+/', '_wpnonce=0000000000', $never );
	$r   = $req( $sa, 'GET', $bad );
	$check( 403 === $r['code'] && array() === $state(), '"don\'t ask again" with a wrong nonce = refused, nothing stored' );
	$r = $req( $sa, 'GET', remove_query_arg( '_wpnonce', $later ) );
	$check( 403 === $r['code'] && array() === $state(), '"maybe later" without a nonce = refused, nothing stored' );
	$r = $req( $se, 'GET', $never );
	$check( 403 === $r['code'] && array() === $state(), 'the administrator\'s link in an editor\'s session = refused, nothing stored' );
	$r = $req( $se, 'GET', add_query_arg( '_wpnonce', $nonce( $se, Rating_Notice::ACTION ), remove_query_arg( '_wpnonce', $never ) ) );
	$check( 403 === $r['code'] && array() === $state(), 'an editor with a valid nonce of their own = 403 (cannot manage the site), nothing stored' );
	$r = $req(
		$sa,
		'POST',
		$a . 'admin-ajax.php',
		array(
			'action'      => Rating_Notice::ACTION,
			'choice'      => 'later',
			'_ajax_nonce' => '0000000000',
		)
	);
	$check( 403 === $r['code'] && array() === $state(), 'the X with a wrong nonce = 403, nothing stored' );
	$r = $req(
		$se,
		'POST',
		$a . 'admin-ajax.php',
		array(
			'action'      => Rating_Notice::ACTION,
			'choice'      => 'never',
			'_ajax_nonce' => $nonce( $se, Rating_Notice::ACTION ),
		)
	);
	$check( 403 === $r['code'] && array() === $state(), 'the X request from an editor = 403, nothing stored' );
	$r = $req( array(), 'GET', $never );
	$check( 200 !== $r['code'] && array() === $state(), 'the link with no session = not accepted, nothing stored' );
	$r = $req( $sa, 'GET', add_query_arg( 'choice', 'bogus', $later ) );
	$check( array() === $state(), 'an unknown answer stores nothing' );

	// ------------------------------------------------------------ "Maybe later".
	$r  = $req( $sa, 'GET', $later );
	$st = $state();
	$check( 302 === $r['code'] && false !== strpos( $r['location'], 'page=ai-connect-settings' ) && 0 === strpos( $r['location'], $a ), '"maybe later": back to the page the notice was on' );
	$check( 'later' === ( $st['state'] ?? '' ) && abs( (int) ( $st['until'] ?? 0 ) - ( time() + 30 * $day ) ) < 120 && (int) ( $st['by'] ?? 0 ) === $admin, '"maybe later": stored for the site, quiet for 30 days' );
	$r = $req( $sa, 'GET', $a . 'admin.php?page=' . $own );
	$check( 200 === $r['code'] && ! $any( $r ), 'http: during the 30 days the notice and its script are gone' );
	$r = $req( $she, 'GET', $a . 'admin.php?page=ai-connect-settings' );
	$check( 200 === $r['code'] && ! $any( $r ), 'http: the answer is per site — another administrator is not asked either' );
	$check( '' === (string) get_user_meta( $admin, Rating_Notice::OPTION, true ) && null !== $raw( Rating_Notice::OPTION ), 'stored as one option of the site (not per user)' );
	// The 30 days are over.
	$st['until'] = time() - 60;
	$put(
		Rating_Notice::OPTION,
		array(
			'option_value' => maybe_serialize( $st ),
			'autoload'     => 'off',
		)
	);
	$r = $req( $she, 'GET', $a . 'admin.php?page=' . $own );
	$check( 200 === $r['code'] && $has( $r ) && $script( $r ), 'http: after the 30 days it is shown again (the site is still in use)' );

	// The X = "Maybe later" (admin-ajax).
	$clear();
	$r  = $req(
		$sa,
		'POST',
		$a . 'admin-ajax.php',
		array(
			'action'      => Rating_Notice::ACTION,
			'choice'      => 'later',
			'_ajax_nonce' => $nonce( $sa, Rating_Notice::ACTION ),
		)
	);
	$st = $state();
	$check( 200 === $r['code'] && false !== strpos( $r['body'], '"success":true' ) && 'later' === ( $st['state'] ?? '' ), 'the X: stored as "maybe later"' );

	// ------------------------------------------------------------ "Don't ask again".
	$clear();
	$r     = $req( $sa, 'GET', $a . 'admin.php?page=ai-connect-settings' );
	$never = $link( $r, 'goldtwmcp-rating-never' )[0];
	$rate  = $link( $r, 'goldtwmcp-rating-rate' )[0];
	$r     = $req( $sa, 'GET', $never );
	$check( 302 === $r['code'] && 'never' === ( $state()['state'] ?? '' ), '"don\'t ask again": stored' );
	$r = $req( $sa, 'GET', $a . 'admin.php?page=' . $own );
	$check( 200 === $r['code'] && ! $any( $r ), 'http: after "don\'t ask again" the notice and its script are gone' );
	$r = $req( $she, 'GET', $a . 'admin.php?page=' . \GoldtWebMCP\Admin\Mcp_Settings::PAGE );
	$check( 200 === $r['code'] && ! $any( $r ), 'http: ...for every administrator of the site' );
	$req( $sa, 'GET', $later );
	$check( 'never' === ( $state()['state'] ?? '' ), 'a stale "maybe later" link does not reopen it' );

	// ------------------------------------------------------------ "Rate on WordPress.org".
	$clear();
	$r = $req( $sa, 'GET', $rate );
	$check( 302 === $r['code'] && 'https://wordpress.org/support/plugin/goldt-webmcp-bridge/reviews/#new-post' === $r['location'], '"rate": leads to WordPress.org\'s reviews page of this plugin' );
	$check( 'rated' === ( $state()['state'] ?? '' ), '"rate": stored' );
	$r = $req( $sa, 'GET', $a . 'admin.php?page=' . $own );
	$check( 200 === $r['code'] && ! $any( $r ), 'http: after "rate" the notice is never shown again' );
	$r = $req( $sa, 'GET', add_query_arg( 'redirect_to', rawurlencode( 'https://example.org/' ), $rate ) );
	$check( 'https://wordpress.org/support/plugin/goldt-webmcp-bridge/reviews/#new-post' === $r['location'], '"rate": the target is fixed (never taken from the request)' );
	$clear();
	$r = $req( $sa, 'GET', add_query_arg( 'redirect_to', rawurlencode( 'https://example.org/' ), remove_query_arg( 'redirect_to', $later ) ) );
	$check( 302 === $r['code'] && 0 === strpos( $r['location'], $a ), '"maybe later": never redirects to another site' );
} catch ( \Throwable $e ) {
	echo 'FAIL exception: ' . get_class( $e ) . ': ' . $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() . "\n";
	++$fail;
} finally {
	wp_set_current_user( $previous );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE tool = %s", $marker ) );
	foreach ( $users as $uid ) {
		WP_Session_Tokens::get_instance( $uid )->destroy_all();
		wp_delete_user( $uid );
	}
	$put( Rating_Notice::OPTION, $answer_before );
	if ( $row( 'goldtwmcp_installed' ) !== $installed_before ) {
		$put( 'goldtwmcp_installed', $installed_before );
	}
	$left  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE tool = %s", $marker ) );
	$left += (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE 'qa\\_rateh\\_%'" );
	$check( 0 === $left && $row( Rating_Notice::OPTION ) === $answer_before && $row( 'goldtwmcp_installed' ) === $installed_before, 'cleanup: fixture rows and users removed; the site\'s stored answer and activation time as before' );
}

echo "\nrating-notice-http-regression: {$pass} passed, {$fail} failed\n";
if ( $fail > 0 ) {
	WP_CLI::halt( 1 );
}
