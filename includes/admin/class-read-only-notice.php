<?php
/**
 * Admin notice for sites updated to 1.6.x: "AI agents can change content — turn on read-only?"
 *
 * @package GoldtWebMCP
 * @since   1.6.1
 */

namespace GoldtWebMCP\Admin;

use GoldtWebMCP\Core\Read_Only_Mode;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read-only for AI starts ON for a new install and OFF for a site that was updated (1.6.0).
 * This notice tells an administrator of an updated site, once, that agents can change content,
 * and offers to turn the switch on (the same option the Settings page saves).
 *
 * Shown only when ALL of these hold:
 *   - the user can manage_options (not in the network admin),
 *   - the switch is off because of the upgrade (Read_Only_Mode::off_after_upgrade(): stored off,
 *     never changed by an administrator, not decided by GOLDTWMCP_AI_READ_ONLY or a filter),
 *   - the user has not dismissed it ("Keep changes allowed" or the X — remembered per user),
 *   - the screen is the Dashboard, the Plugins screen or a Goldnat AI Connect screen.
 * Never on the front end (admin_notices only fires in wp-admin). No upsell.
 */
class Read_Only_Notice {

	/** POST action (admin-post.php) that turns the switch on. */
	const ACTION_ON = 'goldtwmcp_read_only_on';

	/** Action (admin-post.php link + admin-ajax.php for the X) that hides the notice for this user. */
	const ACTION_KEEP = 'goldtwmcp_read_only_keep';

	/** User meta: the time this user dismissed the notice. */
	const USER_META = 'goldtwmcp_read_only_notice_dismissed';

	/** Query arg on the redirect after the button: on | decided. */
	const RESULT_ARG = 'goldtwmcp_read_only';

	/** Top-level menu slug of the plugin — every Goldnat AI Connect screen has it as parent. */
	const MENU_SLUG = 'goldt-webmcp-bridge';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_post_' . self::ACTION_ON, array( $this, 'handle_turn_on' ) );
		add_action( 'admin_post_' . self::ACTION_KEEP, array( $this, 'handle_keep' ) );
		add_action( 'wp_ajax_' . self::ACTION_KEEP, array( $this, 'handle_keep' ) );
	}

	/**
	 * Is this one of the screens the notice may appear on?
	 *
	 * @param string $screen_id   WP_Screen::$id.
	 * @param string $parent_base WP_Screen::$parent_base.
	 * @return bool
	 */
	public static function is_allowed_screen( $screen_id, $parent_base ) {
		if ( in_array( (string) $screen_id, array( 'dashboard', 'plugins' ), true ) ) {
			return true;
		}
		return self::MENU_SLUG === (string) $parent_base;
	}

	/**
	 * Should this user see the notice on this screen?
	 *
	 * @param int    $user_id     User.
	 * @param string $screen_id   WP_Screen::$id.
	 * @param string $parent_base WP_Screen::$parent_base.
	 * @return bool
	 */
	public static function should_show( $user_id, $screen_id, $parent_base ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || ! user_can( $user_id, 'manage_options' ) || is_network_admin() ) {
			return false;
		}
		if ( ! self::is_allowed_screen( $screen_id, $parent_base ) ) {
			return false;
		}
		if ( Read_Only_Mode::enabled() || ! Read_Only_Mode::off_after_upgrade() ) {
			return false;
		}
		return '' === (string) get_user_meta( $user_id, self::USER_META, true );
	}

	/**
	 * The current screen's id + parent base ('' when there is no screen).
	 *
	 * WordPress fills WP_Screen::$parent_base late: wp-admin/admin-header.php fires
	 * admin_enqueue_scripts first and calls set_parentage() only further down, just before
	 * admin_notices. Until then the menu's own answer (the global $parent_file, set by
	 * wp-admin/menu.php for every admin page) is read the same way set_parentage() reads it —
	 * so the script of a notice is enqueued on exactly the pages the notice is printed on.
	 *
	 * @since 1.8.0 Public; one copy for the plugin's three notices.
	 * @return array{0:string,1:string}
	 */
	public static function current_screen_parts() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return array( '', '' );
		}
		$parent = (string) $screen->parent_base;
		if ( '' === $parent && isset( $GLOBALS['parent_file'] ) && is_string( $GLOBALS['parent_file'] ) ) {
			$parent = str_replace( '.php', '', (string) preg_replace( '/\?.*$/', '', $GLOBALS['parent_file'] ) );
		}
		return array( (string) $screen->id, $parent );
	}

	/**
	 * Is the notice shown on the current request?
	 *
	 * @return bool
	 */
	private static function shows_now() {
		list( $id, $parent ) = self::current_screen_parts();
		return self::should_show( get_current_user_id(), $id, $parent );
	}

	/**
	 * Where to come back to after the button / link: the page the notice was on.
	 *
	 * @return string
	 */
	private static function back_url() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		if ( '' === $uri || '/' !== $uri[0] ) {
			return admin_url();
		}
		// Absolute on the site's own admin host, so the redirect never depends on a relative path.
		$a      = wp_parse_url( admin_url() );
		$origin = ( $a['scheme'] ?? 'https' ) . '://' . ( $a['host'] ?? '' ) . ( isset( $a['port'] ) ? ':' . $a['port'] : '' );
		return remove_query_arg( self::RESULT_ARG, $origin . $uri );
	}

	/**
	 * Safe redirect target from the request (same site only), else the Dashboard.
	 *
	 * @return string
	 */
	private static function redirect_target() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- Nonce checked by the caller before this is read.
		$raw = isset( $_REQUEST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : '';
		return wp_validate_redirect( $raw, admin_url() );
	}

	/**
	 * Print the notice (admin_notices).
	 *
	 * @return void
	 */
	public function render() {
		list( $id, $parent ) = self::current_screen_parts();
		$uid                 = get_current_user_id();

		// After the button: a short confirmation on the screen the administrator came from.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only; nothing is changed here.
		$result = isset( $_GET[ self::RESULT_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::RESULT_ARG ] ) ) : '';
		if ( '' !== $result && user_can( $uid, 'manage_options' ) && self::is_allowed_screen( $id, $parent ) ) {
			if ( 'on' === $result && Read_Only_Mode::enabled() ) {
				echo '<div class="notice notice-success is-dismissible"><p>'
					. esc_html__( 'Read-only for AI is on: agents can read this site but cannot change anything.', 'goldt-webmcp-bridge' )
					. '</p></div>';
			} elseif ( 'decided' === $result ) {
				echo '<div class="notice notice-warning is-dismissible"><p>'
					. esc_html__( 'Read-only for AI is set by this site\'s configuration (wp-config.php or code), so it was not changed here.', 'goldt-webmcp-bridge' )
					. '</p></div>';
			}
		}

		if ( ! self::should_show( $uid, $id, $parent ) ) {
			return;
		}

		$back     = self::back_url();
		$keep_url = wp_nonce_url(
			add_query_arg(
				array(
					'action'      => self::ACTION_KEEP,
					'redirect_to' => rawurlencode( $back ),
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION_KEEP
		);
		$settings = '<a href="' . esc_url( admin_url( 'admin.php?page=ai-connect-settings' ) ) . '">' . esc_html__( 'Settings', 'goldt-webmcp-bridge' ) . '</a>';
		?>
		<div class="notice notice-warning is-dismissible goldtwmcp-read-only-notice">
			<p>
				<strong><?php esc_html_e( 'Goldnat AI Connect', 'goldt-webmcp-bridge' ); ?>:</strong>
				<?php esc_html_e( 'AI agents connected to this site can currently change content (create, edit and delete), within the permissions of the user who connected them.', 'goldt-webmcp-bridge' ); ?>
				<?php
				printf(
					/* translators: %s: link to the plugin's Settings page */
					esc_html__( 'You can let them only read. You can change this at any time in %s.', 'goldt-webmcp-bridge' ),
					wp_kses( $settings, array( 'a' => array( 'href' => array() ) ) )
				);
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin: 0 0 10px;">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_ON ); ?>">
				<input type="hidden" name="redirect_to" value="<?php echo esc_attr( $back ); ?>">
				<?php wp_nonce_field( self::ACTION_ON ); ?>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Turn on read-only for AI', 'goldt-webmcp-bridge' ); ?></button>
				<a href="<?php echo esc_url( $keep_url ); ?>" class="goldtwmcp-read-only-keep" style="margin-left: 12px; margin-right: 12px;"><?php esc_html_e( 'Keep changes allowed', 'goldt-webmcp-bridge' ); ?></a>
			</form>
		</div>
		<?php
	}

	/**
	 * The X button remembers the dismissal too (admin-ajax, nonce, same capability) — only on
	 * the requests where the notice is printed.
	 *
	 * @return void
	 */
	public function enqueue() {
		if ( ! self::shows_now() ) {
			return;
		}
		wp_register_script( 'goldtwmcp-read-only-notice', false, array( 'jquery', 'common' ), GOLDTWMCP_VERSION, true );
		wp_enqueue_script( 'goldtwmcp-read-only-notice' );
		$data = array(
			'url'    => admin_url( 'admin-ajax.php' ),
			'action' => self::ACTION_KEEP,
			'nonce'  => wp_create_nonce( self::ACTION_KEEP ),
		);
		wp_add_inline_script(
			'goldtwmcp-read-only-notice',
			'(function($,d){$(document).on("click",".goldtwmcp-read-only-notice .notice-dismiss",function(){'
			. '$.post(d.url,{action:d.action,_ajax_nonce:d.nonce});});})(jQuery,' . wp_json_encode( $data ) . ');'
		);
	}

	/**
	 * "Turn on read-only for AI" (admin-post.php, POST + nonce + manage_options).
	 *
	 * @return void
	 */
	public function handle_turn_on() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method ) {
			wp_die( esc_html__( 'Invalid request.', 'goldt-webmcp-bridge' ), '', array( 'response' => 405 ) );
		}
		check_admin_referer( self::ACTION_ON );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'goldt-webmcp-bridge' ), '', array( 'response' => 403 ) );
		}
		$result = 'decided';
		if ( ! Read_Only_Mode::decided_elsewhere() ) {
			Read_Only_Mode::save_admin_choice( true );
			$result = 'on';
		}
		wp_safe_redirect( add_query_arg( self::RESULT_ARG, $result, remove_query_arg( self::RESULT_ARG, self::redirect_target() ) ) );
		exit;
	}

	/**
	 * "Keep changes allowed" / the X: hide the notice for this user (nonce + manage_options).
	 *
	 * @return void
	 */
	public function handle_keep() {
		$ajax = wp_doing_ajax();
		if ( $ajax ) {
			check_ajax_referer( self::ACTION_KEEP );
		} else {
			check_admin_referer( self::ACTION_KEEP );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			if ( $ajax ) {
				wp_send_json_error( null, 403 );
			}
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'goldt-webmcp-bridge' ), '', array( 'response' => 403 ) );
		}
		update_user_meta( get_current_user_id(), self::USER_META, (string) time() );
		if ( $ajax ) {
			wp_send_json_success();
		}
		wp_safe_redirect( remove_query_arg( self::RESULT_ARG, self::redirect_target() ) );
		exit;
	}
}
