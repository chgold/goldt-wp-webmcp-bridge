<?php
/**
 * Admin page "Connect AI apps (MCP)" — the native MCP endpoint URL and its switches.
 *
 * @package GoldtWebMCP
 * @since   1.4.0
 */

namespace GoldtWebMCP\Admin;

use GoldtWebMCP\Core\Abilities_Bridge;
use GoldtWebMCP\MCP\Mcp_Metadata;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Goldnat AI Connect › Connect AI apps (MCP).
 */
class Mcp_Settings {

	/** Admin page slug. */
	const PAGE = 'goldtwmcp-mcp';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'add_menu' ), 21 );
	}

	/**
	 * Submenu under Goldnat AI Connect.
	 *
	 * @return void
	 */
	public function add_menu() {
		add_submenu_page(
			'goldt-webmcp-bridge',
			esc_html__( 'Connect AI apps (MCP)', 'goldt-webmcp-bridge' ),
			esc_html__( 'Connect AI apps (MCP)', 'goldt-webmcp-bridge' ),
			'manage_options',
			self::PAGE,
			array( $this, 'render' )
		);
	}

	/**
	 * Save (POST + nonce + manage_options).
	 *
	 * @return bool Saved.
	 */
	private function save() {
		if ( ! isset( $_POST['goldtwmcp_save_mcp'] ) || ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		check_admin_referer( 'goldtwmcp_mcp_settings' );
		update_option( Mcp_Metadata::OPT_ENABLED, isset( $_POST[ Mcp_Metadata::OPT_ENABLED ] ) ? '1' : '0' );
		update_option( Mcp_Metadata::OPT_CIMD, isset( $_POST[ Mcp_Metadata::OPT_CIMD ] ) ? '1' : '0' );
		// WordPress Abilities: off | read tools only (default) | all tools. Saved as the administrator's own choice.
		$abilities = isset( $_POST['goldtwmcp_abilities_choice'] ) ? sanitize_key( wp_unslash( $_POST['goldtwmcp_abilities_choice'] ) ) : '';
		if ( in_array( $abilities, array( 'off', Abilities_Bridge::MODE_READ, Abilities_Bridge::MODE_ALL ), true ) ) {
			Abilities_Bridge::save_admin_choice( $abilities );
		}
		$hosts = isset( $_POST[ Mcp_Metadata::OPT_CIMD_HOSTS ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ Mcp_Metadata::OPT_CIMD_HOSTS ] ) ) : '';
		update_option( Mcp_Metadata::OPT_CIMD_HOSTS, strtolower( preg_replace( '/[^A-Za-z0-9.\-\s]/', '', $hosts ) ) );
		$origins = isset( $_POST[ Mcp_Metadata::OPT_ORIGINS ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ Mcp_Metadata::OPT_ORIGINS ] ) ) : '';
		$clean   = array();
		foreach ( preg_split( '/[\r\n,]+/', $origins ) as $line ) {
			$line = strtolower( rtrim( trim( $line ), '/' ) );
			if ( preg_match( '#^https?://[a-z0-9.\-]+(:\d{1,5})?$#', $line ) ) {
				$clean[] = $line;
			}
		}
		update_option( Mcp_Metadata::OPT_ORIGINS, implode( "\n", array_unique( $clean ) ) );
		return true;
	}

	/**
	 * Render the page.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Connect AI apps (MCP)', 'goldt-webmcp-bridge' ) . '</h1>';
		if ( $this->save() ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Settings saved!', 'goldt-webmcp-bridge' ) . '</p></div>';
		}
		$url = Mcp_Metadata::endpoint_url();
		echo '<div class="card" style="max-width:800px">';
		echo '<h2>' . esc_html__( 'Your site\'s MCP address', 'goldt-webmcp-bridge' ) . '</h2>';
		echo '<p><input type="text" readonly class="large-text code" value="' . esc_attr( $url ) . '"></p>';
		echo '<ol>';
		echo '<li>' . esc_html__( 'In Claude: Settings › Connectors › Add custom connector (in ChatGPT or another MCP app: add an MCP server / connector).', 'goldt-webmcp-bridge' ) . '</li>';
		echo '<li>' . esc_html__( 'Paste the address above and save.', 'goldt-webmcp-bridge' ) . '</li>';
		echo '<li>' . esc_html__( 'Click Connect: this site opens, you sign in and approve. The app then works with your own account\'s permissions.', 'goldt-webmcp-bridge' ) . '</li>';
		echo '</ol>';
		echo '<p class="description">' . esc_html__( 'Every member connects with their own account. Actions that delete things or move money still wait for the member\'s own approval on this site, and every action is in the AI activity log.', 'goldt-webmcp-bridge' ) . '</p>';
		echo '</div>';

		echo '<form method="post">';
		wp_nonce_field( 'goldtwmcp_mcp_settings' );
		echo '<table class="form-table"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'MCP address', 'goldt-webmcp-bridge' ) . '</th><td><label><input type="checkbox" name="' . esc_attr( Mcp_Metadata::OPT_ENABLED ) . '" value="1" ' . checked( Mcp_Metadata::enabled(), true, false ) . '> ' . esc_html__( 'AI apps may connect directly through the MCP address.', 'goldt-webmcp-bridge' ) . '</label>';
		if ( ! Mcp_Metadata::enabled() && Abilities_Bridge::api_available() && Abilities_Bridge::enabled() ) {
			// The MCP address being off does not remove the tools from WordPress Abilities.
			echo '<p class="description" id="goldtwmcp-mcp-off-abilities-note"><strong>' . esc_html__( 'Note:', 'goldt-webmcp-bridge' ) . '</strong> ' . esc_html__( 'The MCP address is off, but these tools are still offered to other plugins on this site as WordPress Abilities (the MCP server of another plugin can use them). To stop that too, choose "Off" under "Tools through other plugins (WordPress Abilities)" below.', 'goldt-webmcp-bridge' ) . '</p>';
		}
		echo '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Apps that introduce themselves', 'goldt-webmcp-bridge' ) . '</th><td><label><input type="checkbox" name="' . esc_attr( Mcp_Metadata::OPT_CIMD ) . '" value="1" ' . checked( '0' !== (string) get_option( Mcp_Metadata::OPT_CIMD, '1' ), true, false ) . '> ' . esc_html__( 'Accept apps that identify with a client metadata document on their own website (how Claude connects). Without it, only the built-in app list can connect.', 'goldt-webmcp-bridge' ) . '</label></td></tr>';
		echo '<tr><th scope="row"><label for="goldtwmcp_cimd_hosts">' . esc_html__( 'Only these app websites', 'goldt-webmcp-bridge' ) . '</label></th><td><textarea id="goldtwmcp_cimd_hosts" name="' . esc_attr( Mcp_Metadata::OPT_CIMD_HOSTS ) . '" rows="3" class="large-text code">' . esc_textarea( (string) get_option( Mcp_Metadata::OPT_CIMD_HOSTS, '' ) ) . '</textarea><p class="description">' . esc_html__( 'One host per line, for example claude.ai. Empty = any app website.', 'goldt-webmcp-bridge' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="goldtwmcp_mcp_origins">' . esc_html__( 'Browser pages allowed', 'goldt-webmcp-bridge' ) . '</label></th><td><textarea id="goldtwmcp_mcp_origins" name="' . esc_attr( Mcp_Metadata::OPT_ORIGINS ) . '" rows="3" class="large-text code">' . esc_textarea( (string) get_option( Mcp_Metadata::OPT_ORIGINS, '' ) ) . '</textarea><p class="description">' . esc_html__( 'Only for MCP apps that run inside a web browser. One origin per line, for example https://app.example. This site is always allowed.', 'goldt-webmcp-bridge' ) . '</p></td></tr>';
		// 1.4.0: WordPress Abilities (WordPress 6.9+). Read tools only by default: a call through
		// the Abilities registry comes from another plugin, without a connection of ours.
		$choice = ! Abilities_Bridge::enabled() ? 'off' : Abilities_Bridge::mode();
		$locked = Abilities_Bridge::mode_decided_elsewhere();
		echo '<tr><th scope="row">' . esc_html__( 'Tools through other plugins (WordPress Abilities)', 'goldt-webmcp-bridge' ) . '</th><td><fieldset id="goldtwmcp-abilities-choice">';
		echo '<p class="description" style="margin-bottom:8px">' . esc_html__( 'These tools are also offered as WordPress Abilities (group "Goldnat AI Connect"), so the WordPress MCP Adapter, AI features of WordPress and other plugins on this site can use them. Such a call does not come through a connection you approved here: the connection permissions, the approved apps list and the approval screen do not apply to it.', 'goldt-webmcp-bridge' ) . '</p>';
		$options = array(
			Abilities_Bridge::MODE_READ => __( 'Only tools that read (recommended)', 'goldt-webmcp-bridge' ),
			Abilities_Bridge::MODE_ALL  => __( 'All tools, including tools that change things', 'goldt-webmcp-bridge' ),
			'off'                       => __( 'Off: do not offer the tools to other plugins', 'goldt-webmcp-bridge' ),
		);
		foreach ( $options as $value => $label ) {
			echo '<label style="display:block;margin:4px 0"><input type="radio" name="goldtwmcp_abilities_choice" value="' . esc_attr( $value ) . '" ' . checked( $choice, $value, false ) . '> ' . esc_html( $label ) . '</label>';
		}
		echo '</fieldset>';
		if ( $locked ) {
			echo '<p class="description"><em>' . esc_html__( 'Which tools are offered is fixed by this site\'s code (the goldtwmcp_abilities_mode filter).', 'goldt-webmcp-bridge' ) . '</em></p>';
		}
		if ( Abilities_Bridge::api_available() ) {
			echo '<p class="description">' . esc_html__( 'Each tool runs as the signed-in user, within that user\'s own permissions, and is written to the AI activity log — refused attempts too. Actions that delete things or move money still wait for the user\'s own approval on this site.', 'goldt-webmcp-bridge' ) . '</p>';
		} else {
			echo '<p class="description">' . esc_html__( 'This WordPress version has no Abilities API yet (it comes with WordPress 6.9). The setting takes effect after you update WordPress.', 'goldt-webmcp-bridge' ) . '</p>';
		}
		echo '</td></tr>';
		echo '</tbody></table>';
		echo '<p><button type="submit" name="goldtwmcp_save_mcp" value="1" class="button button-primary">' . esc_html__( 'Save', 'goldt-webmcp-bridge' ) . '</button></p>';
		echo '</form></div>';
	}
}
