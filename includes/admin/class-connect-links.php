<?php
/**
 * One-click connect (1.7.0): "Connect to Claude" install link + copy button.
 *
 * @package GoldtWebMCP
 * @since   1.7.0
 */

namespace GoldtWebMCP\Admin;

use GoldtWebMCP\Core\Read_Only_Mode;
use GoldtWebMCP\MCP\Mcp_Metadata;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lets a person connect an AI app to this site without copying and pasting the MCP address.
 *
 * Claude documents an install link that opens its "Add custom connector" dialog with the name
 * and the URL prefilled (https://claude.com/docs/connectors/building/directory-vs-custom,
 * "Custom connector install link"). Claude shows that the values came from an external link and
 * the person still confirms them; the OAuth sign-in on this site is unchanged (PKCE S256, exact
 * redirect_uri from the app's client metadata document — SEC-22 — and no Dynamic Client
 * Registration). Other apps have no documented prefill link: they get a copy button.
 *
 * Security (forum #700 post 6710):
 * - the link is built ONLY from this site's own MCP endpoint (Mcp_Metadata::endpoint_url()) and
 *   site name — never from request input;
 * - it carries no secret, token or user id: the MCP address is already public (Protected
 *   Resource Metadata);
 * - it is an outbound link and changes nothing on this site (no nonce needed);
 * - it is shown only when the MCP endpoint is on, and only to a signed-in user on their own
 *   profile (every member connects with their own account and permissions).
 */
class Connect_Links {

	/** Claude's personal connector page (install-link base). */
	const CLAUDE_PERSONAL = 'https://claude.ai/customize/connectors';

	/** Claude's organization connector page (Team / Enterprise owners). */
	const CLAUDE_ORG = 'https://claude.ai/admin-settings/connectors';

	/** Longest connector name we send. */
	const NAME_MAX = 60;

	/**
	 * Hook the profile section.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'show_user_profile', array( $this, 'render_profile_section' ) );
	}

	/**
	 * May the connect buttons be shown at all?
	 *
	 * @return bool
	 */
	public static function available() {
		if ( ! Mcp_Metadata::enabled() ) {
			return false;
		}
		/**
		 * Filter: show the one-click connect buttons (admin MCP page + users' profile).
		 *
		 * @param bool $show Default true.
		 */
		return (bool) apply_filters( 'goldtwmcp_connect_links_enabled', true );
	}

	/**
	 * Connector name: the site title (plain text, shortened), else the host.
	 *
	 * @return string
	 */
	public static function connector_name() {
		$name = trim( wp_strip_all_tags( html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ) ) );
		if ( '' === $name ) {
			$name = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		}
		if ( function_exists( 'mb_substr' ) ) {
			$name = mb_substr( $name, 0, self::NAME_MAX, 'UTF-8' );
		} else {
			$name = substr( $name, 0, self::NAME_MAX );
		}
		return $name;
	}

	/**
	 * Claude install link for this site's MCP endpoint.
	 *
	 * @param bool $organization True for the Team / Enterprise owner path.
	 * @return string Raw URL (escape on output).
	 */
	public static function claude_install_url( $organization = false ) {
		$base = $organization ? self::CLAUDE_ORG : self::CLAUDE_PERSONAL;
		return $base
			. '?modal=add-custom-connector'
			. '&connectorName=' . rawurlencode( self::connector_name() )
			. '&connectorUrl=' . rawurlencode( Mcp_Metadata::endpoint_url() );
	}

	/**
	 * The connect block (buttons, address, copy button).
	 *
	 * @param bool $for_admin True on the administrator's MCP page (adds the organization link).
	 * @return void
	 */
	public static function render_block( $for_admin = false ) {
		if ( ! self::available() ) {
			return;
		}
		$url = Mcp_Metadata::endpoint_url();
		$id  = 'goldtwmcp-mcp-url-' . ( $for_admin ? 'admin' : 'profile' );

		echo '<div class="goldtwmcp-connect">';
		echo '<p><a class="button button-primary button-hero" target="_blank" rel="noopener noreferrer" href="' . esc_url( self::claude_install_url( false ) ) . '">' . esc_html__( 'Connect to Claude', 'goldt-webmcp-bridge' ) . '</a></p>';
		echo '<p class="description">' . esc_html__( 'Claude opens with this site already filled in. Click Add, then Connect: this site opens, you sign in and approve. Nothing to copy.', 'goldt-webmcp-bridge' ) . '</p>';
		if ( $for_admin ) {
			echo '<p><a target="_blank" rel="noopener noreferrer" href="' . esc_url( self::claude_install_url( true ) ) . '">' . esc_html__( 'Claude Team or Enterprise owner? Add it for your whole organization', 'goldt-webmcp-bridge' ) . '</a></p>';
		}

		echo '<h3>' . esc_html__( 'ChatGPT and other AI apps', 'goldt-webmcp-bridge' ) . '</h3>';
		echo '<p><input type="text" readonly class="large-text code" id="' . esc_attr( $id ) . '" value="' . esc_attr( $url ) . '"> ';
		echo '<button type="button" class="button goldtwmcp-copy" data-target="' . esc_attr( $id ) . '" data-done="' . esc_attr__( 'Copied', 'goldt-webmcp-bridge' ) . '">' . esc_html__( 'Copy address', 'goldt-webmcp-bridge' ) . '</button></p>';
		echo '<p class="description">' . esc_html__( 'In ChatGPT: Settings › Apps › Advanced settings › Developer mode, then create an app and paste the address. In other MCP apps: add an MCP server or connector and paste it.', 'goldt-webmcp-bridge' ) . '</p>';

		if ( class_exists( Read_Only_Mode::class ) && Read_Only_Mode::enabled() ) {
			echo '<p class="description"><strong>' . esc_html__( 'Read-only for AI is on: connected apps can read this site but cannot change anything.', 'goldt-webmcp-bridge' ) . '</strong></p>';
		}
		echo '</div>';
		self::print_copy_script();
	}

	/**
	 * Section on the signed-in user's own profile.
	 *
	 * @param \WP_User $user Profile owner.
	 * @return void
	 */
	public function render_profile_section( $user ) {
		if ( ! self::available() || ! ( $user instanceof \WP_User ) || (int) $user->ID !== get_current_user_id() ) {
			return;
		}
		echo '<h2 id="goldtwmcp-connect">' . esc_html__( 'Connect an AI app', 'goldt-webmcp-bridge' ) . '</h2>';
		echo '<p>' . esc_html__( 'Connect Claude, ChatGPT or another AI app to this site with your own account. The app gets only your permissions, and actions that delete things or move money still wait for your own approval here.', 'goldt-webmcp-bridge' ) . '</p>';
		self::render_block( false );
	}

	/**
	 * Tiny inline copy helper (once per page).
	 *
	 * @return void
	 */
	private static function print_copy_script() {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;
		$js   = "document.addEventListener('click',function(e){var b=e.target.closest&&e.target.closest('.goldtwmcp-copy');if(!b){return;}var i=document.getElementById(b.getAttribute('data-target'));if(!i){return;}var ok=function(){b.textContent=b.getAttribute('data-done');};i.focus();i.select();if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(i.value).then(ok,function(){document.execCommand('copy');ok();});}else{document.execCommand('copy');ok();}});";
		wp_print_inline_script_tag( $js );
	}
}
