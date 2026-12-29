<?php
/**
 * Admin notice for sites updated to the read-only default of WordPress Abilities.
 *
 * @package GoldtWebMCP
 * @since   1.8.0
 */

namespace GoldtWebMCP\Admin;

use GoldtWebMCP\Core\Abilities_Bridge;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Until this version every tool was offered to other plugins as a WordPress Ability. From now on
 * only tools that read are (Abilities_Bridge::mode(), default read_only) — also on a site that is
 * updated. This notice tells an administrator of an updated site, once, what changed and where
 * the setting is.
 *
 * Shown only when ALL of these hold:
 *   - the user can manage_options (not in the network admin),
 *   - the site had the plugin before the change (Abilities_Bridge::changed_by_update()),
 *   - WordPress has the Abilities API and the tools are offered there (not switched off),
 *   - no administrator saved the setting yet, and no filter decides it,
 *   - the user has not dismissed it ("Got it" or the X — remembered per user),
 *   - the screen is the Dashboard, the Plugins screen or a Goldnat AI Connect screen.
 * Never on the front end. No upsell. Nothing is changed from the notice itself: the choice is
 * made on the settings page (Connect AI apps (MCP)).
 */
class Abilities_Notice {

	/** Action (admin-post.php link + admin-ajax.php for the X) that hides the notice for this user. */
	const ACTION_DISMISS = 'goldtwmcp_abilities_notice_dismiss';

	/** User meta: the time this user dismissed the notice. */
	const USER_META = 'goldtwmcp_abilities_notice_dismissed';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_init', array( __CLASS__, 'ensure_origin' ) );
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_post_' . self::ACTION_DISMISS, array( $this, 'handle_dismiss' ) );
		add_action( 'wp_ajax_' . self::ACTION_DISMISS, array( $this, 'handle_dismiss' ) );
	}

	/**
	 * A site that has the plugin but not the origin marker was updated without the version
	 * hook running yet (files replaced by hand): store it as an updated site.
	 *
	 * @return void
	 */
	public static function ensure_origin() {
		if ( false === get_option( Abilities_Bridge::OPT_ORIGIN ) ) {
			Abilities_Bridge::on_upgrade();
		}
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
		if ( ! Read_Only_Notice::is_allowed_screen( $screen_id, $parent_base ) ) {
			return false;
		}
		if ( ! Abilities_Bridge::changed_by_update() || ! Abilities_Bridge::api_available() || ! Abilities_Bridge::enabled() ) {
			return false;
		}
		if ( '1' === (string) get_option( Abilities_Bridge::OPT_CHOSEN, '0' ) || Abilities_Bridge::mode_decided_elsewhere() ) {
			return false;
		}
		return '' === (string) get_user_meta( $user_id, self::USER_META, true );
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
	 * Print the notice (admin_notices).
	 *
	 * @return void
	 */
	public function render() {
		list( $id, $parent ) = self::current_screen_parts();
		if ( ! self::should_show( get_current_user_id(), $id, $parent ) ) {
			return;
		}
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$back = admin_url();
		if ( '' !== $uri && '/' === $uri[0] ) {
			// Absolute on the site's own admin host, so the redirect never depends on a relative path.
			$a    = wp_parse_url( admin_url() );
			$back = ( $a['scheme'] ?? 'https' ) . '://' . ( $a['host'] ?? '' ) . ( isset( $a['port'] ) ? ':' . $a['port'] : '' ) . $uri;
		}
		$dismiss  = wp_nonce_url(
			add_query_arg(
				array(
					'action'      => self::ACTION_DISMISS,
					'redirect_to' => rawurlencode( $back ),
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION_DISMISS
		);
		$settings = admin_url( 'admin.php?page=' . Mcp_Settings::PAGE );
		?>
		<div class="notice notice-info is-dismissible goldtwmcp-abilities-notice">
			<p>
				<strong><?php esc_html_e( 'Goldnat AI Connect', 'goldt-webmcp-bridge' ); ?>:</strong>
				<?php esc_html_e( 'From this version, other plugins on this site that use WordPress Abilities (for example the MCP server of another plugin) get only the tools that read. Tools that change something are no longer offered to them, because such a call does not come through a connection you approved in Goldnat AI Connect.', 'goldt-webmcp-bridge' ); ?>
				<?php esc_html_e( 'Apps connected through Goldnat AI Connect itself work as before.', 'goldt-webmcp-bridge' ); ?>
			</p>
			<p>
				<a href="<?php echo esc_url( $settings ); ?>" class="button button-primary"><?php esc_html_e( 'Open the setting', 'goldt-webmcp-bridge' ); ?></a>
				<a href="<?php echo esc_url( $dismiss ); ?>" class="goldtwmcp-abilities-dismiss" style="margin-left: 12px; margin-right: 12px;"><?php esc_html_e( 'Got it', 'goldt-webmcp-bridge' ); ?></a>
			</p>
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
		list( $id, $parent ) = self::current_screen_parts();
		if ( ! self::should_show( get_current_user_id(), $id, $parent ) ) {
			return;
		}
		wp_register_script( 'goldtwmcp-abilities-notice', false, array( 'jquery', 'common' ), GOLDTWMCP_VERSION, true );
		wp_enqueue_script( 'goldtwmcp-abilities-notice' );
		$data = array(
			'url'    => admin_url( 'admin-ajax.php' ),
			'action' => self::ACTION_DISMISS,
			'nonce'  => wp_create_nonce( self::ACTION_DISMISS ),
		);
		wp_add_inline_script(
			'goldtwmcp-abilities-notice',
			'(function($,d){$(document).on("click",".goldtwmcp-abilities-notice .notice-dismiss",function(){'
			. '$.post(d.url,{action:d.action,_ajax_nonce:d.nonce});});})(jQuery,' . wp_json_encode( $data ) . ');'
		);
	}

	/**
	 * "Got it" / the X: hide the notice for this user (nonce + manage_options).
	 *
	 * @return void
	 */
	public function handle_dismiss() {
		$ajax = wp_doing_ajax();
		if ( $ajax ) {
			check_ajax_referer( self::ACTION_DISMISS );
		} else {
			check_admin_referer( self::ACTION_DISMISS );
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
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce checked above (check_admin_referer).
		$raw = isset( $_REQUEST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : '';
		wp_safe_redirect( wp_validate_redirect( $raw, admin_url() ) );
		exit;
	}
}
