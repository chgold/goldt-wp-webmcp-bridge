<?php
/**
 * Site settings of confirmation v2: who may give standing permissions and how.
 *
 * @package GoldtWebMCP
 */

namespace GoldtWebMCP\Admin;

use GoldtWebMCP\Core\Grant_Policy;
use GoldtWebMCP\Core\Runtime_Signature;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Goldnat AI Connect › AI permissions (manage_options).
 *
 * Switches: new permissions on/off, emergency stop (no permission is honoured, nothing
 * is deleted), "all hard-to-undo actions" permissions, "until I remove it" permissions,
 * actions that always ask, e-mail on a new permission, trusted AI apps (recognised by
 * the signature of their requests) and the roles that hold the capability
 * goldtwmcp_standing_grant. Also shows the last refused request signatures.
 *
 * @since 1.3.0
 */
class Grant_Settings {

	const PAGE = 'goldtwmcp-ai-permissions';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'add_menu' ), 20 );
	}

	/**
	 * Submenu under Goldnat AI Connect.
	 *
	 * @return void
	 */
	public function add_menu() {
		add_submenu_page(
			'goldt-webmcp-bridge',
			esc_html__( 'AI permissions', 'goldt-webmcp-bridge' ),
			esc_html__( 'AI permissions', 'goldt-webmcp-bridge' ),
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
		if ( ! isset( $_POST['goldtwmcp_save_grants'] ) || ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		check_admin_referer( 'goldtwmcp_grant_settings' );
		foreach ( array( 'goldtwmcp_grants_enabled', 'goldtwmcp_grants_kill_switch', 'goldtwmcp_grants_category', 'goldtwmcp_grants_permanent', 'goldtwmcp_grants_email' ) as $option ) {
			update_option( $option, isset( $_POST[ $option ] ) ? 1 : 0 );
		}
		$never = isset( $_POST['goldtwmcp_grants_never'] ) ? sanitize_textarea_field( wp_unslash( $_POST['goldtwmcp_grants_never'] ) ) : '';
		update_option( 'goldtwmcp_grants_never', preg_replace( '/[^A-Za-z0-9._*,\s-]/', '', $never ) );
		$runtimes = isset( $_POST['goldtwmcp_trusted_runtimes'] ) ? sanitize_text_field( wp_unslash( $_POST['goldtwmcp_trusted_runtimes'] ) ) : '';
		update_option( 'goldtwmcp_trusted_runtimes', strtolower( preg_replace( '/[^A-Za-z0-9_,\s-]/', '', $runtimes ) ) );
		$roles = isset( $_POST['goldtwmcp_grants_roles'] ) && is_array( $_POST['goldtwmcp_grants_roles'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['goldtwmcp_grants_roles'] ) ) : array();
		update_option( 'goldtwmcp_grants_roles', array_values( array_intersect( $roles, array_keys( wp_roles()->roles ) ) ) );
		return true;
	}

	/**
	 * One checkbox row.
	 *
	 * @param string $option  Option name.
	 * @param bool   $checked Current value.
	 * @param string $label   Label.
	 * @param string $help    Description.
	 * @return void
	 */
	private function checkbox( $option, $checked, $label, $help ) {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><label><input type="checkbox" name="' . esc_attr( $option ) . '" value="1" ' . checked( $checked, true, false ) . '> ' . esc_html( $help ) . '</label></td></tr>';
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
		echo '<div class="wrap"><h1>' . esc_html__( 'AI permissions', 'goldt-webmcp-bridge' ) . '</h1>';
		if ( $this->save() ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Settings saved!', 'goldt-webmcp-bridge' ) . '</p></div>';
		}
		echo '<p>' . esc_html__( 'Actions that delete things or move money always need the user\'s own approval. Here you decide whether users may tell an AI app to stop asking for a while. A permission never lets an app do more than the user\'s own account may do.', 'goldt-webmcp-bridge' ) . '</p>';
		echo '<form method="post">';
		wp_nonce_field( 'goldtwmcp_grant_settings' );
		echo '<table class="form-table"><tbody>';
		$this->checkbox( 'goldtwmcp_grants_kill_switch', Grant_Policy::killed(), __( 'Emergency stop', 'goldt-webmcp-bridge' ), __( 'Pause every permission now: each action asks the user again. Nothing is deleted.', 'goldt-webmcp-bridge' ) );
		$this->checkbox( 'goldtwmcp_grants_enabled', Grant_Policy::grants_enabled(), __( 'New permissions', 'goldt-webmcp-bridge' ), __( 'Users may give new permissions ("approve and remember").', 'goldt-webmcp-bridge' ) );
		$this->checkbox( 'goldtwmcp_grants_category', Grant_Policy::category_allowed(), __( 'All hard-to-undo actions', 'goldt-webmcp-bridge' ), __( 'Allow one permission for all hard-to-undo actions. Money actions are always approved one action at a time.', 'goldt-webmcp-bridge' ) );
		$this->checkbox( 'goldtwmcp_grants_permanent', Grant_Policy::permanent_allowed(), __( 'Until removed', 'goldt-webmcp-bridge' ), __( 'Allow permissions without an end date ("until I remove it"). Switching this off pauses the existing ones at once.', 'goldt-webmcp-bridge' ) );
		$this->checkbox( 'goldtwmcp_grants_email', Grant_Policy::email_on_grant(), __( 'E-mail', 'goldt-webmcp-bridge' ), __( 'Also e-mail the user about every new permission (a notice in the dashboard is always shown).', 'goldt-webmcp-bridge' ) );

		echo '<tr><th scope="row">' . esc_html__( 'Who may give permissions', 'goldt-webmcp-bridge' ) . '</th><td>';
		$chosen = Grant_Policy::grant_roles();
		foreach ( wp_roles()->get_names() as $role => $name ) {
			echo '<label style="display:block"><input type="checkbox" name="goldtwmcp_grants_roles[]" value="' . esc_attr( $role ) . '" ' . checked( in_array( $role, $chosen, true ), true, false ) . '> ' . esc_html( translate_user_role( $name ) ) . '</label>';
		}
		echo '<p class="description">' . esc_html__( 'Users in these roles hold the capability goldtwmcp_standing_grant. Everyone else approves every action each time.', 'goldt-webmcp-bridge' ) . '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Actions that always ask', 'goldt-webmcp-bridge' ) . '</th><td><textarea name="goldtwmcp_grants_never" rows="3" class="large-text code">' . esc_textarea( (string) get_option( 'goldtwmcp_grants_never', '' ) ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'Tool names, one per line (module.* covers a whole module). No permission can cover them.', 'goldt-webmcp-bridge' ) . '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Trusted AI apps', 'goldt-webmcp-bridge' ) . '</th><td><input type="text" name="goldtwmcp_trusted_runtimes" class="regular-text code" value="' . esc_attr( implode( ', ', Grant_Policy::trusted_runtimes() ) ) . '">';
		echo '<p class="description">' . esc_html__( 'Apps that may show the approval inside the app itself. An app is recognised only by the digital signature of its requests, never by a name it states. Empty = users approve on this site only.', 'goldt-webmcp-bridge' ) . '</p></td></tr>';
		echo '</tbody></table>';
		submit_button( esc_html__( 'Save Settings', 'goldt-webmcp-bridge' ), 'primary', 'goldtwmcp_save_grants' );
		echo '</form>';

		$log = array_reverse( array_slice( Runtime_Signature::get_log(), -10 ) );
		if ( $log ) {
			echo '<h2>' . esc_html__( 'Refused request signatures (latest)', 'goldt-webmcp-bridge' ) . '</h2><table class="widefat striped"><tbody>';
			foreach ( $log as $line ) {
				echo '<tr><td>' . esc_html( gmdate( 'Y-m-d H:i:s', (int) $line['t'] ) ) . ' UTC</td><td>' . esc_html( (string) $line['reason'] ) . '</td><td><code>' . esc_html( (string) wp_json_encode( $line['info'], JSON_UNESCAPED_SLASHES ) ) . '</code></td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div>';
	}
}
