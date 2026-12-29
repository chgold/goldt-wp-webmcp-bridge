<?php
/**
 * Rating request (admin notice) — regression on DEV.
 *
 * Run: wp-site dev eval-file wp-content/plugins/goldt-webmcp-bridge/tests/rating-notice-regression.php
 *
 * Covers: the eligibility rule on plain numbers (answers, snooze, days since activation, number
 * of successful calls, recent use), what usage() reads from the AI activity log, who sees the
 * notice and where (administrators, our own screens only), the three answers (rate / later /
 * never) and that "rate" and "never" are final, the off switch (filter), the notice's HTML
 * (WordPress.org reviews page, new tab, no incentive).
 *
 * Uses its own users (an administrator and an editor — never user 1) and its own rows in the
 * activity log, and removes them again. The site's stored answer is not touched: the option is
 * kept in memory for this process (pre_option / pre_update_option filters).
 *
 * @package GoldtWebMCP
 */

// phpcs:disable WordPress.WP.CapitalPDangit.MisspelledInText, WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals, WordPress.PHP.DevelopmentFunctions, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, Squiz.Commenting, WordPress.Security.ValidatedSanitizedInput, WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions -- CLI test script (runs inside wp eval-file).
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
require_once ABSPATH . 'wp-admin/includes/user.php';
add_filter( 'pre_wp_mail', '__return_false' );

global $wpdb;
$fail  = 0;
$pass  = 0;
$check = static function ( $ok, $label ) use ( &$fail, &$pass ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	$ok ? ++$pass : ++$fail;
};

// The site's answer lives in memory for this process; nothing is written to wp_options.
$mem = array();
add_filter(
	'pre_option_' . Rating_Notice::OPTION,
	static function () use ( &$mem ) {
		return $mem;
	}
);
add_filter(
	'pre_update_option_' . Rating_Notice::OPTION,
	static function ( $value, $old ) use ( &$mem ) {
		$mem = $value;
		return $old; // Same as the old value: WordPress writes nothing.
	},
	10,
	2
);
$installed = time() - 400 * DAY_IN_SECONDS;
add_filter(
	'pre_option_goldtwmcp_installed',
	static function () use ( &$installed ) {
		return $installed;
	}
);
$stored_before = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Rating_Notice::OPTION ) );

$previous = get_current_user_id();
$users    = array();
$make     = static function ( $role ) use ( &$users ) {
	$login = 'qa_rate_' . $role . '_' . wp_generate_password( 6, false, false );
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
$table    = Audit_Log::table();
$marker   = 'qarate.' . strtolower( wp_generate_password( 8, false, false ) );
$day      = DAY_IN_SECONDS;
$now      = time();
$none     = array(
	'state' => '',
	'until' => 0,
);
$own      = Read_Only_Notice::MENU_SLUG;

try {
	// ------------------------------------------------------------ the rule on plain numbers.
	$check( 25 === Rating_Notice::MIN_CALLS && 14 === Rating_Notice::MIN_DAYS && 30 === Rating_Notice::RECENT_DAYS && 30 === Rating_Notice::SNOOZE_DAYS, 'thresholds: 25 successful calls, 14 days since activation, used in the last 30 days, snooze 30 days' );
	$ok = static function ( $state, $inst_days, $calls, $last_days ) use ( $now, $day ) {
		return Rating_Notice::eligible( $state, $inst_days < 0 ? 0 : $now - $inst_days * $day, $calls, $last_days < 0 ? 0 : $now - $last_days * $day, $now );
	};
	$check( true === $ok( $none, 14, 25, 0 ), 'eligible: 14 days, 25 calls, used today' );
	$check( true === $ok( $none, 400, 25, 30 ), 'eligible: last successful call exactly 30 days ago' );
	$check( false === $ok( $none, 13, 25, 0 ), 'not yet: 13 days since activation' );
	$check( false === $ok( $none, 14, 24, 0 ), 'not yet: 24 successful calls' );
	$check( false === $ok( $none, 400, 0, -1 ), 'not yet: no successful call at all' );
	$check( false === $ok( $none, 400, 25, 31 ), 'not now: the last successful call was 31 days ago (not in use)' );
	$check( false === $ok( $none, -1, 25, 0 ), 'not shown: activation time unknown' );
	$check( false === $ok( array( 'state' => 'rated' ), 400, 25, 0 ), 'never again after "rate now"' );
	$check( false === $ok( array( 'state' => 'never' ), 400, 25, 0 ), 'never again after "don\'t ask again"' );
	$check(
		false === $ok(
			array(
				'state' => 'later',
				'until' => $now + 29 * $day,
			),
			400,
			25,
			0
		),
		'"maybe later": hidden while the 30 days run'
	);
	$check(
		true === $ok(
			array(
				'state' => 'later',
				'until' => $now - 1,
			),
			400,
			25,
			0
		),
		'"maybe later": asked again after the 30 days'
	);
	$check(
		false === $ok(
			array(
				'state' => 'later',
				'until' => $now - 1,
			),
			400,
			25,
			40
		),
		'after the snooze the use rule still applies (not in use → not shown)'
	);
	$check( false === $ok( array( 'state' => 'something-else' ), 400, 25, 0 ), 'an answer this version does not know: stays quiet' );

	// ------------------------------------------------------------ users + real data.
	$admin  = $make( 'administrator' );
	$editor = $make( 'editor' );
	$check( $admin > 1 && $editor > 1, 'fixture users: an administrator and an editor (not user 1)' );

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
	$usage = Rating_Notice::usage();
	$check( Rating_Notice::MIN_CALLS === $usage['calls'] && $usage['last_call'] >= $now && $usage['installed'] === $installed, 'usage(): counts successful calls (up to 25), the time of the latest one, the activation time' );
	$wpdb->insert(
		$table,
		array(
			'audit_id' => strtoupper( substr( md5( $marker . 'x' ), 0, 26 ) ),
			'log_date' => $now,
			'user_id'  => $admin,
			'tool'     => $marker,
			'outcome'  => 'success',
		)
	);
	$check( Rating_Notice::MIN_CALLS === Rating_Notice::usage()['calls'], 'usage(): the count stops at 25 (one small read)' );

	// The other notices of the plugin (something to decide) come first; quiet them for this user.
	$other = Read_Only_Notice::should_show( $admin, 'toplevel_page_' . $own, $own ) || Abilities_Notice::should_show( $admin, 'toplevel_page_' . $own, $own );
	if ( $other ) {
		$check( false === Rating_Notice::should_show( $admin, 'toplevel_page_' . $own, $own ), 'another Goldnat AI Connect notice is shown: the rating request waits (one notice at a time)' );
		update_user_meta( $admin, Read_Only_Notice::USER_META, (string) time() );
		update_user_meta( $admin, Abilities_Notice::USER_META, (string) time() );
	} else {
		echo "SKIP one-notice-at-a-time (no other notice applies to this site right now)\n";
	}

	// ------------------------------------------------------------ who and where.
	$check( true === Rating_Notice::should_show( $admin, 'toplevel_page_' . $own, $own ), 'shown: an administrator on the plugin\'s main screen' );
	$check( true === Rating_Notice::should_show( $admin, 'goldnat-ai-connect_page_ai-connect-settings', $own ), 'shown: an administrator on another screen of the plugin' );
	$check( false === Rating_Notice::should_show( $admin, 'dashboard', 'index' ), 'not shown: the Dashboard' );
	$check( false === Rating_Notice::should_show( $admin, 'plugins', 'plugins' ), 'not shown: the Plugins screen' );
	$check( false === Rating_Notice::should_show( $admin, 'edit-post', 'edit' ), 'not shown: the posts list (not site-wide)' );
	$check( false === Rating_Notice::should_show( $admin, 'users_page_my-ai-tokens', 'users' ), 'not shown: the user\'s own tokens page' );
	$check( false === Rating_Notice::should_show( $admin, '', '' ), 'not shown: no screen' );
	$check( false === Rating_Notice::should_show( $editor, 'toplevel_page_' . $own, $own ), 'not shown: a user who cannot manage the site' );
	$check( false === Rating_Notice::should_show( 0, 'toplevel_page_' . $own, $own ), 'not shown: nobody signed in' );

	$installed = $now - 13 * $day;
	$check( false === Rating_Notice::should_show( $admin, 'toplevel_page_' . $own, $own ), 'not shown: activated 13 days ago' );
	$installed = $now - 400 * $day;
	$check( false === Rating_Notice::should_show( $admin, 'toplevel_page_' . $own, $own, $now + 40 * $day ), 'not shown: 40 days after the last successful call' );

	// ------------------------------------------------------------ the off switch.
	add_filter( 'goldtwmcp_rating_notice_enabled', '__return_false' );
	$check( Rating_Notice::disabled() && false === Rating_Notice::should_show( $admin, 'toplevel_page_' . $own, $own ), 'filter goldtwmcp_rating_notice_enabled = false: never shown' );
	remove_filter( 'goldtwmcp_rating_notice_enabled', '__return_false' );
	$check( ! Rating_Notice::disabled() && true === Rating_Notice::should_show( $admin, 'toplevel_page_' . $own, $own ), 'filter removed: shown again' );
	$src = (string) file_get_contents( GOLDTWMCP_PATH . 'includes/admin/class-rating-notice.php' );
	$check( false !== strpos( $src, "defined( 'GOLDTWMCP_DISABLE_RATING_NOTICE' ) && GOLDTWMCP_DISABLE_RATING_NOTICE" ), 'constant GOLDTWMCP_DISABLE_RATING_NOTICE switches it off (source)' );

	// ------------------------------------------------------------ the three answers.
	$check( false === Rating_Notice::apply_choice( 'bogus', $admin ) && array() === $mem, 'an unknown answer stores nothing' );

	$check( true === Rating_Notice::apply_choice( 'later', $admin, $now ), '"maybe later" is stored' );
	$st = Rating_Notice::state();
	$check( 'later' === $st['state'] && $now + 30 * $day === $st['until'], '"maybe later": snoozed for 30 days' );
	$check( false === Rating_Notice::should_show( $admin, 'toplevel_page_' . $own, $own, $now + 29 * $day ), '"maybe later": not shown on day 29' );
	for ( $i = 0; $i < 2; $i++ ) {
		$wpdb->update( $table, array( 'log_date' => $now + 30 * $day ), array( 'audit_id' => strtoupper( substr( md5( $marker . $i ), 0, 26 ) ) ) );
	}
	$check( true === Rating_Notice::should_show( $admin, 'toplevel_page_' . $own, $own, $now + 30 * $day + 60 ), '"maybe later": shown again after 30 days (the site is still in use)' );
	$admin2 = $make( 'administrator' );
	update_user_meta( $admin2, Read_Only_Notice::USER_META, (string) time() );
	update_user_meta( $admin2, Abilities_Notice::USER_META, (string) time() );
	$check( false === Rating_Notice::should_show( $admin2, 'toplevel_page_' . $own, $own, $now + 10 * $day ), 'the answer is per site: another administrator is not asked during the snooze' );

	$mem = array();
	$check( true === Rating_Notice::apply_choice( 'never', $admin, $now ) && 'never' === Rating_Notice::state()['state'], '"don\'t ask again" is stored' );
	$check( false === Rating_Notice::should_show( $admin, 'toplevel_page_' . $own, $own, $now + 400 * $day ) && false === Rating_Notice::should_show( $admin2, 'toplevel_page_' . $own, $own, $now + 400 * $day ), '"don\'t ask again": never shown again, to anyone on the site' );
	Rating_Notice::apply_choice( 'later', $admin, $now );
	$check( 'never' === Rating_Notice::state()['state'], '"don\'t ask again" is not reopened by a later "maybe later" (a stale X click)' );

	$mem = array();
	$check( true === Rating_Notice::apply_choice( 'rate', $admin, $now ) && 'rated' === Rating_Notice::state()['state'] && (int) $mem['by'] === $admin, '"rate now" is stored (who and when)' );
	$check( false === Rating_Notice::should_show( $admin, 'toplevel_page_' . $own, $own, $now + 400 * $day ), '"rate now": never shown again' );
	Rating_Notice::apply_choice( 'later', $admin, $now );
	$check( 'rated' === Rating_Notice::state()['state'], '"rate now" is not reopened by a later "maybe later"' );
	$mem = array();

	// ------------------------------------------------------------ the notice itself.
	$check( 'https://wordpress.org/support/plugin/goldt-webmcp-bridge/reviews/#new-post' === Rating_Notice::REVIEW_URL && 'goldt-webmcp-bridge' === Rating_Notice::WPORG_SLUG, 'ratings go to WordPress.org\'s reviews page of this plugin' );
	wp_set_current_user( $admin );
	$html = Rating_Notice::markup( admin_url( 'admin.php?page=' . $own ) );
	$check( false !== strpos( $html, 'is-dismissible' ) && false !== strpos( $html, 'notice-info' ), 'the notice is dismissible (X) and informational' );
	// What is printed: the HTML after wp_kses_post (render() echoes exactly that).
	$printed = wp_kses_post( $html );
	$tag     = 1 === preg_match( '/<a [^>]*goldtwmcp-rating-rate[^>]*>/', $printed, $m ) ? html_entity_decode( $m[0] ) : '';
	$check( false !== strpos( $tag, 'target="_blank"' ) && false !== strpos( $tag, 'rel="noopener noreferrer"' ) && false !== strpos( $tag, 'choice=rate' ) && false !== strpos( $tag, '_wpnonce=' ) && false !== strpos( $tag, 'admin-post.php' ), '"Rate on WordPress.org" opens in a new tab through a signed link' );
	$check( false !== strpos( html_entity_decode( $printed ), 'choice=later' ) && false !== strpos( html_entity_decode( $printed ), 'choice=never' ) && 3 === substr_count( $printed, '_wpnonce=' ) && 3 === substr_count( $printed, '<a ' ), 'three answers, each a signed link: rate, maybe later, don\'t ask again' );
	$check( html_entity_decode( wp_strip_all_tags( $printed ), ENT_QUOTES ) === html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES ) && false !== strpos( $printed, 'is-dismissible' ), 'wp_kses_post keeps the text, the links and the dismissible class' );
	$check( 0 === preg_match( '/discount|coupon|free |reward|gift|prize|5[- ]star|five[- ]star|\bpro\b|upgrade/i', wp_strip_all_tags( $html ) ), 'no incentive, no star count asked for, no upsell in the text' );
	$url = html_entity_decode( Rating_Notice::choice_url( 'never', admin_url( 'admin.php?page=' . $own ) ) );
	parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
	$check( Rating_Notice::ACTION === ( $q['action'] ?? '' ) && 1 === wp_verify_nonce( $q['_wpnonce'] ?? '', Rating_Notice::ACTION ) && false !== strpos( $url, 'admin-post.php' ), 'the links go to admin-post.php with a valid nonce for this user' );
	wp_set_current_user( $editor );
	$check( false === wp_verify_nonce( $q['_wpnonce'] ?? '', Rating_Notice::ACTION ), 'another user cannot use that link (nonce)' );
	$check( false !== strpos( $src, "current_user_can( 'manage_options' )" ) && false !== strpos( $src, 'check_admin_referer( self::ACTION )' ) && false !== strpos( $src, 'check_ajax_referer( self::ACTION )' ), 'the handler checks the nonce and manage_options (source)' );
	$check( false === strpos( $src, 'wp_remote_' ) && false === strpos( $src, 'curl_' ) && false === strpos( $src, 'file_get_contents' ), 'nothing is sent anywhere (no HTTP call in the class)' );
	$check( has_action( 'admin_notices' ) && false === has_action( 'wp_dashboard_setup', array( Rating_Notice::class, 'render' ) ), 'printed through admin_notices only (never on the front end)' );
} catch ( \Throwable $e ) {
	echo 'FAIL exception: ' . get_class( $e ) . ': ' . $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() . "\n";
	++$fail;
} finally {
	wp_set_current_user( $previous );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE tool = %s", $marker ) );
	foreach ( $users as $uid ) {
		wp_delete_user( $uid );
	}
	$left         = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE tool = %s", $marker ) );
	$left        += (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE 'qa\\_rate\\_%'" );
	$stored_after = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Rating_Notice::OPTION ) );
	$check( 0 === $left && $stored_before === $stored_after, 'cleanup: fixture rows and users removed, the site\'s stored answer untouched' );
}

echo "\nrating-notice-regression: {$pass} passed, {$fail} failed\n";
if ( $fail > 0 ) {
	WP_CLI::halt( 1 );
}
