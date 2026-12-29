<?php
/**
 * A gentle, dismissible request to rate the plugin on WordPress.org.
 *
 * @package GoldtWebMCP
 * @since   1.8.0
 */

namespace GoldtWebMCP\Admin;

use GoldtWebMCP\Core\Audit_Log;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Asks an administrator, once in a while and only after the plugin has really been used,
 * whether they would rate it on WordPress.org. The rating is left on WordPress.org's own
 * public reviews page; nothing is sent to us or anywhere else, and nothing is offered in
 * return.
 *
 * WordPress.org Detailed Plugin Guidelines, guideline 11 ("Plugins should not hijack the admin
 * dashboard", text read 2026-12-28): "Upgrade prompts, notices, alerts, and the like must be
 * limited in scope and used sparingly, be that contextually or only on the plugin's setting
 * page. Site wide notices or embedded dashboard widgets must be dismissible or self-dismiss
 * when resolved." Guideline 9 forbids "compensating, misleading, pressuring, extorting, or
 * blackmailing others for reviews". So:
 *
 * Shown only when ALL of these hold:
 *   - the user can manage_options (not in the network admin);
 *   - the screen is one of Goldnat AI Connect's own screens — never site-wide, never the
 *     Dashboard, never the Plugins screen, never the front end;
 *   - real, successful use: at least MIN_CALLS (25) successful AI tool calls in the AI activity
 *     log, the latest of them in the last RECENT_DAYS (30) days, and at least MIN_DAYS (14)
 *     days since the plugin was activated (option goldtwmcp_installed; a site without it: the
 *     oldest row of the activity log). 25 calls is more than one try-out session; two weeks
 *     means the site kept the plugin; "in the last 30 days" means it is still in use. All of it
 *     is read from what the plugin already stores — no new tracking;
 *   - the site has not answered yet: "Rate on WordPress.org" and "Don't ask again" end it for
 *     good, "Maybe later" (and the X) hide it for SNOOZE_DAYS (30) days. Stored per site
 *     (option goldtwmcp_rating_notice), so one administrator's answer covers the others;
 *   - no other Goldnat AI Connect notice is shown on that screen (one notice at a time);
 *   - not switched off: constant GOLDTWMCP_DISABLE_RATING_NOTICE (true) or filter
 *     goldtwmcp_rating_notice_enabled (false).
 */
class Rating_Notice {

	/** WordPress.org slug of this plugin (https://wordpress.org/plugins/goldt-webmcp-bridge/). */
	const WPORG_SLUG = 'goldt-webmcp-bridge';

	/** WordPress.org's public reviews page of the plugin — where "Rate" leads. */
	const REVIEW_URL = 'https://wordpress.org/support/plugin/goldt-webmcp-bridge/reviews/#new-post';

	/** Site option: array( state => rated | never | later, until => timestamp, at, by ). */
	const OPTION = 'goldtwmcp_rating_notice';

	/** Action for admin-post.php (the three links) and admin-ajax.php (the X). */
	const ACTION = 'goldtwmcp_rating_notice';

	const MIN_CALLS   = 25;
	const MIN_DAYS    = 14;
	const RECENT_DAYS = 30;
	const SNOOZE_DAYS = 30;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Is the request switched off for this site (constant or filter)?
	 *
	 * @return bool
	 */
	public static function disabled() {
		if ( defined( 'GOLDTWMCP_DISABLE_RATING_NOTICE' ) && GOLDTWMCP_DISABLE_RATING_NOTICE ) {
			return true;
		}
		/**
		 * Filter: may the rating request be shown on this site at all?
		 *
		 * @since 1.8.0
		 * @param bool $enabled Default true. Return false to never show it.
		 */
		return ! apply_filters( 'goldtwmcp_rating_notice_enabled', true );
	}

	/**
	 * The site's answer so far.
	 *
	 * @return array{state:string,until:int}
	 */
	public static function state() {
		$raw = get_option( self::OPTION, array() );
		$raw = is_array( $raw ) ? $raw : array();
		return array(
			'state' => isset( $raw['state'] ) ? (string) $raw['state'] : '',
			'until' => isset( $raw['until'] ) ? (int) $raw['until'] : 0,
		);
	}

	/**
	 * The rule itself, on plain numbers (no database, no clock).
	 *
	 * @param array $state     state() — the site's answer so far.
	 * @param int   $installed Time the plugin was activated (0 = unknown).
	 * @param int   $calls     Successful AI tool calls counted (the count stops at MIN_CALLS).
	 * @param int   $last_call Time of the latest successful call (0 = none).
	 * @param int   $now       Current time.
	 * @return bool
	 */
	public static function eligible( array $state, $installed, $calls, $last_call, $now ) {
		$now  = (int) $now;
		$what = (string) ( $state['state'] ?? '' );
		if ( 'rated' === $what || 'never' === $what ) {
			return false;
		}
		if ( 'later' === $what && (int) ( $state['until'] ?? 0 ) > $now ) {
			return false;
		}
		if ( '' !== $what && 'later' !== $what ) {
			return false; // An answer this version does not know: stay quiet.
		}
		if ( (int) $installed <= 0 || $now - (int) $installed < self::MIN_DAYS * DAY_IN_SECONDS ) {
			return false;
		}
		if ( (int) $calls < self::MIN_CALLS ) {
			return false;
		}
		return (int) $last_call > 0 && $now - (int) $last_call <= self::RECENT_DAYS * DAY_IN_SECONDS;
	}

	/**
	 * What the plugin already knows about its use on this site: activation time, successful
	 * tool calls (counted up to MIN_CALLS, newest first) and the time of the latest one.
	 * Two small indexed reads of the AI activity log; nothing is stored.
	 *
	 * @return array{installed:int,calls:int,last_call:int}
	 */
	public static function usage() {
		global $wpdb;
		$out = array(
			'installed' => (int) get_option( 'goldtwmcp_installed', 0 ),
			'calls'     => 0,
			'last_call' => 0,
		);
		if ( ! Audit_Log::installed() ) {
			return $out;
		}
		$table = Audit_Log::table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Read-only, the plugin's own table (name from Audit_Log::table(): $wpdb->prefix + a constant, no request input); shown-or-not decision on the plugin's own admin screens only.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS calls, MAX(log_date) AS last_call FROM ( SELECT log_date FROM {$table} WHERE outcome = %s ORDER BY log_date DESC LIMIT %d ) recent", 'success', self::MIN_CALLS ), ARRAY_A );
		if ( is_array( $row ) ) {
			$out['calls']     = (int) $row['calls'];
			$out['last_call'] = (int) $row['last_call'];
		}
		if ( $out['installed'] <= 0 ) {
			// A site from before the activation time was stored: the oldest row of the log.
			$out['installed'] = (int) $wpdb->get_var( "SELECT log_date FROM {$table} ORDER BY log_id ASC LIMIT 1" );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return $out;
	}

	/**
	 * Is this one of Goldnat AI Connect's own screens (and nothing else)?
	 *
	 * @param string $parent_base WP_Screen::$parent_base.
	 * @return bool
	 */
	public static function is_own_screen( $parent_base ) {
		return Read_Only_Notice::MENU_SLUG === (string) $parent_base;
	}

	/**
	 * Should this user see the request on this screen now?
	 *
	 * @param int      $user_id     User.
	 * @param string   $screen_id   WP_Screen::$id.
	 * @param string   $parent_base WP_Screen::$parent_base.
	 * @param int|null $now         Current time (tests).
	 * @return bool
	 */
	public static function should_show( $user_id, $screen_id, $parent_base, $now = null ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || ! user_can( $user_id, 'manage_options' ) || is_network_admin() ) {
			return false;
		}
		if ( ! self::is_own_screen( $parent_base ) || self::disabled() ) {
			return false;
		}
		$now   = null === $now ? time() : (int) $now;
		$state = self::state();
		// The cheap part first: an answered / snoozed site reads nothing from the log.
		if ( ! self::eligible( $state, $now - YEAR_IN_SECONDS, self::MIN_CALLS, $now, $now ) ) {
			return false;
		}
		// One notice at a time: ours with something to decide come first.
		if ( Read_Only_Notice::should_show( $user_id, $screen_id, $parent_base ) || Abilities_Notice::should_show( $user_id, $screen_id, $parent_base ) ) {
			return false;
		}
		$usage = self::usage();
		return self::eligible( $state, $usage['installed'], $usage['calls'], $usage['last_call'], $now );
	}

	/**
	 * Store the site's answer.
	 *
	 * @param string   $choice  rate | later | never.
	 * @param int      $user_id The administrator who answered.
	 * @param int|null $now     Current time (tests).
	 * @return bool False for an unknown choice (nothing stored).
	 */
	public static function apply_choice( $choice, $user_id, $now = null ) {
		$now   = null === $now ? time() : (int) $now;
		$map   = array(
			'rate'  => 'rated',
			'later' => 'later',
			'never' => 'never',
		);
		$state = $map[ (string) $choice ] ?? '';
		if ( '' === $state ) {
			return false;
		}
		// "Later" never reopens a question the site already closed.
		$current = self::state();
		if ( 'later' === $state && in_array( $current['state'], array( 'rated', 'never' ), true ) ) {
			return true;
		}
		update_option(
			self::OPTION,
			array(
				'state' => $state,
				'until' => 'later' === $state ? $now + self::SNOOZE_DAYS * DAY_IN_SECONDS : 0,
				'at'    => $now,
				'by'    => (int) $user_id,
			),
			false
		);
		return true;
	}

	/**
	 * The link of one choice (admin-post.php, nonce).
	 *
	 * @param string $choice rate | later | never.
	 * @param string $back   Where to return to (later / never).
	 * @return string
	 */
	public static function choice_url( $choice, $back ) {
		$args = array(
			'action' => self::ACTION,
			'choice' => (string) $choice,
		);
		if ( 'rate' !== $choice ) {
			$args['redirect_to'] = rawurlencode( (string) $back );
		}
		return wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), self::ACTION );
	}

	/**
	 * The notice's HTML.
	 *
	 * @param string $back The page the notice is on.
	 * @return string
	 */
	public static function markup( $back ) {
		$html  = '<div class="notice notice-info is-dismissible goldtwmcp-rating-notice"><p>';
		$html .= '<strong>' . esc_html__( 'Goldnat AI Connect', 'goldt-webmcp-bridge' ) . ':</strong> ';
		$html .= esc_html__( 'AI agents have been working with this site for a while now. If the plugin is useful to you, would you rate it on WordPress.org? It helps other site owners find it.', 'goldt-webmcp-bridge' );
		$html .= '</p><p>';
		$html .= '<a href="' . esc_url( self::choice_url( 'rate', $back ) ) . '" class="button button-primary goldtwmcp-rating-rate" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Rate on WordPress.org', 'goldt-webmcp-bridge' ) . '</a> ';
		$html .= '<a href="' . esc_url( self::choice_url( 'later', $back ) ) . '" class="button goldtwmcp-rating-later">' . esc_html__( 'Maybe later', 'goldt-webmcp-bridge' ) . '</a> ';
		$html .= '<a href="' . esc_url( self::choice_url( 'never', $back ) ) . '" class="goldtwmcp-rating-never" style="margin-left: 8px; margin-right: 8px;">' . esc_html__( 'Don\'t ask again', 'goldt-webmcp-bridge' ) . '</a>';
		$html .= '</p></div>';
		return $html;
	}

	/**
	 * The current screen's id + parent base ('' when there is no screen).
	 *
	 * @return array{0:string,1:string}
	 */
	private static function current_screen_parts() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return array( '', '' );
		}
		return array( (string) $screen->id, (string) $screen->parent_base );
	}

	/**
	 * Is the request shown on the current page (decided once per page load)?
	 *
	 * @return bool
	 */
	private static function shows_now() {
		static $shows = null;
		if ( null === $shows ) {
			list( $id, $parent ) = self::current_screen_parts();
			$shows               = self::should_show( get_current_user_id(), $id, $parent );
		}
		return $shows;
	}

	/**
	 * Where "Maybe later" / "Don't ask again" come back to: the page the notice is on.
	 *
	 * @return string
	 */
	private static function back_url() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		if ( '' === $uri || '/' !== $uri[0] ) {
			return admin_url( 'admin.php?page=' . Read_Only_Notice::MENU_SLUG );
		}
		$a      = wp_parse_url( admin_url() );
		$origin = ( $a['scheme'] ?? 'https' ) . '://' . ( $a['host'] ?? '' ) . ( isset( $a['port'] ) ? ':' . $a['port'] : '' );
		return $origin . $uri;
	}

	/**
	 * Print the notice (admin_notices).
	 *
	 * @return void
	 */
	public function render() {
		if ( ! self::shows_now() ) {
			return;
		}
		echo wp_kses_post( self::markup( self::back_url() ) );
	}

	/**
	 * The X is "Maybe later" (admin-ajax, nonce, same capability), and "Rate" hides the notice
	 * in the tab it was clicked in — only on the pages where the notice is printed.
	 *
	 * @return void
	 */
	public function enqueue() {
		if ( ! self::shows_now() ) {
			return;
		}
		wp_register_script( 'goldtwmcp-rating-notice', false, array( 'jquery', 'common' ), GOLDTWMCP_VERSION, true );
		wp_enqueue_script( 'goldtwmcp-rating-notice' );
		$data = array(
			'url'    => admin_url( 'admin-ajax.php' ),
			'action' => self::ACTION,
			'nonce'  => wp_create_nonce( self::ACTION ),
		);
		wp_add_inline_script(
			'goldtwmcp-rating-notice',
			'(function($,d){var n=".goldtwmcp-rating-notice";'
			. '$(document).on("click",n+" .notice-dismiss",function(){$.post(d.url,{action:d.action,choice:"later",_ajax_nonce:d.nonce});});'
			. '$(document).on("click",n+" .goldtwmcp-rating-rate",function(){$(this).closest(n).slideUp(150);});'
			. '})(jQuery,' . wp_json_encode( $data ) . ');'
		);
	}

	/**
	 * One of the three answers (admin-post.php link, or admin-ajax.php for the X): nonce +
	 * manage_options. "rate" then goes to WordPress.org's reviews page of the plugin.
	 *
	 * @return void
	 */
	public function handle() {
		$ajax = wp_doing_ajax();
		if ( $ajax ) {
			check_ajax_referer( self::ACTION );
		} else {
			check_admin_referer( self::ACTION );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			if ( $ajax ) {
				wp_send_json_error( null, 403 );
			}
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'goldt-webmcp-bridge' ), '', array( 'response' => 403 ) );
		}
		$choice = isset( $_REQUEST['choice'] ) ? sanitize_key( wp_unslash( $_REQUEST['choice'] ) ) : '';
		$stored = self::apply_choice( $choice, get_current_user_id() );
		if ( $ajax ) {
			$stored ? wp_send_json_success() : wp_send_json_error( null, 400 );
		}
		if ( $stored && 'rate' === $choice ) {
			// A fixed address on WordPress.org (never taken from the request).
			wp_redirect( self::REVIEW_URL ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Constant external URL: the plugin's reviews page on WordPress.org.
			exit;
		}
		$raw = isset( $_REQUEST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : '';
		wp_safe_redirect( wp_validate_redirect( $raw, admin_url( 'admin.php?page=' . Read_Only_Notice::MENU_SLUG ) ) );
		exit;
	}
}
