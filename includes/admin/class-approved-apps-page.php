<?php
/**
 * Admin page "Approved apps" — OAuth clients the administrator registers by hand (1.5.0).
 *
 * @package GoldtWebMCP
 * @since   1.5.0
 */

namespace GoldtWebMCP\Admin;

use GoldtWebMCP\MCP\Mcp_Metadata;
use GoldtWebMCP\OAuth\Approved_Apps;
use GoldtWebMCP\OAuth\Scopes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Goldnat AI Connect › Approved apps.
 */
class Approved_Apps_Page {

	/** Admin page slug. */
	const PAGE = 'goldtwmcp-approved-apps';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'add_menu' ), 22 );
	}

	/**
	 * Submenu under Goldnat AI Connect.
	 *
	 * @return void
	 */
	public function add_menu() {
		add_submenu_page(
			'goldt-webmcp-bridge',
			esc_html__( 'Approved apps', 'goldt-webmcp-bridge' ),
			esc_html__( 'Approved apps', 'goldt-webmcp-bridge' ),
			'manage_options',
			self::PAGE,
			array( $this, 'render' )
		);
	}

	/**
	 * Handle add / delete (POST + nonce + manage_options). Returns the notices to show and, after an
	 * add, the new credentials (shown once).
	 *
	 * @return array{notices: array<int, array{0: string, 1: string}>, created: array|null}
	 */
	private function handle_post() {
		$out = array(
			'notices' => array(),
			'created' => null,
		);
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			return $out;
		}

		if ( isset( $_POST['goldtwmcp_add_app'] ) ) {
			check_admin_referer( 'goldtwmcp_add_app' );
			$name   = isset( $_POST['app_name'] ) ? sanitize_text_field( wp_unslash( $_POST['app_name'] ) ) : '';
			// Not sanitize_textarea_field(): it strips %XX octets and would change a valid URL. Every line is
			// validated by Approved_Apps::redirect_uri_valid() (absolute URL, https or loopback http, no
			// whitespace / quotes / angle brackets / wildcard) and only stored as JSON, always escaped on output.
			$text   = isset( $_POST['app_redirect_uris'] ) ? (string) wp_unslash( $_POST['app_redirect_uris'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated per line, see above.
			$scopes = isset( $_POST['app_scopes'] ) && is_array( $_POST['app_scopes'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['app_scopes'] ) ) : array();
			$secret = ! empty( $_POST['app_confidential'] );
			$parsed = Approved_Apps::parse_uris( $text );
			if ( ! empty( $parsed['invalid'] ) ) {
				$out['notices'][] = array(
					'error',
					/* translators: %s: the callback URLs that were refused, comma separated */
					sprintf( __( 'Not accepted: %s. A callback URL must be the exact https address the app gives you (no * and no #), or http://localhost / http://127.0.0.1 for a tool on this computer.', 'goldt-webmcp-bridge' ), implode( ', ', $parsed['invalid'] ) ),
				);
				return $out;
			}
			$result = Approved_Apps::create( $name, $parsed['uris'], $scopes, $secret );
			if ( is_wp_error( $result ) ) {
				$out['notices'][] = array( 'error', $result->get_error_message() );
				return $out;
			}
			$result['name']   = $name;
			$out['created']   = $result;
			$out['notices'][] = array( 'success', __( 'App added.', 'goldt-webmcp-bridge' ) );
			return $out;
		}

		if ( isset( $_POST['goldtwmcp_delete_app'] ) ) {
			$client_id = sanitize_text_field( wp_unslash( $_POST['goldtwmcp_delete_app'] ) );
			check_admin_referer( 'goldtwmcp_delete_app_' . $client_id );
			$count = Approved_Apps::delete( $client_id );
			if ( $count < 0 ) {
				$out['notices'][] = array( 'error', __( 'No such app.', 'goldt-webmcp-bridge' ) );
			} else {
				$out['notices'][] = array(
					'success',
					/* translators: %d: number of connections that were disconnected */
					sprintf( _n( 'App deleted. %d connection was disconnected.', 'App deleted. %d connections were disconnected.', $count, 'goldt-webmcp-bridge' ), $count ),
				);
			}
		}
		return $out;
	}

	/**
	 * One read-only copy field.
	 *
	 * @param string $label Label.
	 * @param string $value Value.
	 * @return void
	 */
	private function field( $label, $value ) {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><input type="text" readonly class="large-text code" onfocus="this.select()" value="' . esc_attr( $value ) . '"></td></tr>';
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
		$state  = $this->handle_post();
		$scopes = Scopes::get_all_scopes();

		echo '<div class="wrap"><h1>' . esc_html__( 'Approved apps', 'goldt-webmcp-bridge' ) . '</h1>';
		foreach ( $state['notices'] as $notice ) {
			echo '<div class="notice notice-' . esc_attr( $notice[0] ) . '"><p>' . esc_html( $notice[1] ) . '</p></div>';
		}
		echo '<p style="max-width:800px">' . esc_html__( 'For tools such as n8n that sign in with OAuth but cannot introduce themselves to this site. You add the app here with its exact callback URL. Every person who connects it still signs in and approves with their own account, and the app can then do only what that person may do. Actions that delete things or move money still wait for the person\'s own approval on this site.', 'goldt-webmcp-bridge' ) . '</p>';

		if ( is_array( $state['created'] ) ) {
			echo '<div class="card" style="max-width:800px;border-left:4px solid #00a32a">';
			echo '<h2>' . esc_html( $state['created']['name'] ) . '</h2>';
			echo '<table class="form-table"><tbody>';
			$this->field( __( 'Client ID', 'goldt-webmcp-bridge' ), $state['created']['client_id'] );
			if ( '' !== $state['created']['client_secret'] ) {
				$this->field( __( 'Client secret', 'goldt-webmcp-bridge' ), $state['created']['client_secret'] );
			}
			echo '</tbody></table>';
			if ( '' !== $state['created']['client_secret'] ) {
				echo '<p><strong>' . esc_html__( 'Copy the client secret now. It is shown only once; this site keeps only a fingerprint of it. If you lose it, delete the app and add it again.', 'goldt-webmcp-bridge' ) . '</strong></p>';
			}
			echo '</div>';
		}

		// Connection details + n8n steps.
		echo '<div class="card" style="max-width:800px">';
		echo '<h2>' . esc_html__( 'Connection details', 'goldt-webmcp-bridge' ) . '</h2>';
		echo '<table class="form-table"><tbody>';
		$this->field( __( 'MCP address', 'goldt-webmcp-bridge' ), Mcp_Metadata::endpoint_url() );
		$this->field( __( 'Authorization URL', 'goldt-webmcp-bridge' ), Mcp_Metadata::authorization_endpoint() );
		$this->field( __( 'Access token URL', 'goldt-webmcp-bridge' ), Mcp_Metadata::token_endpoint() );
		echo '</tbody></table>';
		echo '<h3>' . esc_html__( 'Connect n8n', 'goldt-webmcp-bridge' ) . '</h3><ol>';
		echo '<li>' . esc_html__( 'In n8n, create a credential of type "MCP OAuth2 API". Copy the "OAuth Redirect URL" it shows (for example https://n8n.example.com/rest/oauth2-credential/callback).', 'goldt-webmcp-bridge' ) . '</li>';
		echo '<li>' . esc_html__( 'Here, add an app: a name, that exact URL as the callback URL, the permission levels, and keep "Issue a client secret" on. Copy the client ID and the secret.', 'goldt-webmcp-bridge' ) . '</li>';
		echo '<li>' . esc_html__( 'In the n8n credential: turn "Use Dynamic Client Registration" off; Grant Type: PKCE; Authorization URL and Access Token URL: from the table above; Client ID and Client Secret: from this page; Scope: the permission levels separated by spaces, for example "read write"; Authentication: Header. Click "Connect my account", sign in to this site and approve.', 'goldt-webmcp-bridge' ) . '</li>';
		echo '<li>' . esc_html__( 'In an "MCP Client" node: Server Transport: HTTP Streamable; MCP Endpoint URL: the MCP address above; Authentication: MCP OAuth2; choose that credential. n8n renews the sign-in by itself.', 'goldt-webmcp-bridge' ) . '</li>';
		echo '</ol>';
		echo '<p class="description">' . esc_html__( 'A tool that answers "waiting for confirmation" did nothing yet: the person opens the link and approves on this site. To cut an app off, delete it below; every connection it holds stops at once.', 'goldt-webmcp-bridge' ) . '</p>';
		echo '</div>';

		// Add form.
		echo '<h2>' . esc_html__( 'Add an app', 'goldt-webmcp-bridge' ) . '</h2>';
		echo '<form method="post">';
		wp_nonce_field( 'goldtwmcp_add_app' );
		echo '<table class="form-table"><tbody>';
		echo '<tr><th scope="row"><label for="goldtwmcp_app_name">' . esc_html__( 'Name', 'goldt-webmcp-bridge' ) . '</label></th><td><input type="text" id="goldtwmcp_app_name" name="app_name" class="regular-text" maxlength="100" required placeholder="n8n"><p class="description">' . esc_html__( 'Shown to people on the sign-in approval screen.', 'goldt-webmcp-bridge' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="goldtwmcp_app_uris">' . esc_html__( 'Callback URLs', 'goldt-webmcp-bridge' ) . '</label></th><td><textarea id="goldtwmcp_app_uris" name="app_redirect_uris" rows="3" class="large-text code" required placeholder="https://n8n.example.com/rest/oauth2-credential/callback"></textarea><p class="description">' . esc_html__( 'One per line, exactly as the app shows it (up to 5). https only; http only for localhost / 127.0.0.1 (a tool on this computer). No wildcards.', 'goldt-webmcp-bridge' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Permission levels', 'goldt-webmcp-bridge' ) . '</th><td>';
		foreach ( $scopes as $key => $info ) {
			echo '<label style="display:block"><input type="checkbox" name="app_scopes[]" value="' . esc_attr( $key ) . '" ' . checked( in_array( $key, array( 'read', 'write' ), true ), true, false ) . '> ' . esc_html( $info['label'] ) . ' <code>' . esc_html( $key ) . '</code></label>';
		}
		echo '<p class="description">' . esc_html__( 'The most the app may ask for. Each person still gets only what their own account allows.', 'goldt-webmcp-bridge' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Client secret', 'goldt-webmcp-bridge' ) . '</th><td><label><input type="checkbox" name="app_confidential" value="1" checked> ' . esc_html__( 'Issue a client secret (recommended; n8n needs one). Turn off only for an app that cannot keep a secret.', 'goldt-webmcp-bridge' ) . '</label></td></tr>';
		echo '</tbody></table>';
		echo '<p><button type="submit" name="goldtwmcp_add_app" value="1" class="button button-primary">' . esc_html__( 'Add app', 'goldt-webmcp-bridge' ) . '</button></p>';
		echo '</form>';

		// List.
		$apps = Approved_Apps::all();
		echo '<h2>' . esc_html__( 'Apps', 'goldt-webmcp-bridge' ) . '</h2>';
		if ( empty( $apps ) ) {
			echo '<p>' . esc_html__( 'No approved apps yet.', 'goldt-webmcp-bridge' ) . '</p></div>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Name', 'goldt-webmcp-bridge' ), __( 'Client ID', 'goldt-webmcp-bridge' ), __( 'Callback URLs', 'goldt-webmcp-bridge' ), __( 'Permission levels', 'goldt-webmcp-bridge' ), __( 'Client secret', 'goldt-webmcp-bridge' ), __( 'Active connections', 'goldt-webmcp-bridge' ), '' ) as $head ) {
			echo '<th>' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $apps as $app ) {
			echo '<tr><td>' . esc_html( $app['client_name'] ) . '</td>';
			echo '<td><code>' . esc_html( $app['client_id'] ) . '</code></td>';
			echo '<td>' . implode( '<br>', array_map( 'esc_html', array_map( 'strval', $app['redirect_uris'] ) ) ) . '</td>';
			echo '<td>' . esc_html( implode( ', ', array_map( 'strval', $app['allowed_scopes'] ) ) ) . '</td>';
			echo '<td>' . ( 'confidential' === $app['client_type'] ? esc_html__( 'Yes', 'goldt-webmcp-bridge' ) : esc_html__( 'No', 'goldt-webmcp-bridge' ) ) . '</td>';
			echo '<td>' . esc_html( (string) (int) $app['live_tokens'] ) . '</td>';
			echo '<td><form method="post" onsubmit="return confirm(this.dataset.msg)" data-msg="' . esc_attr__( 'Delete this app and disconnect everyone who connected it?', 'goldt-webmcp-bridge' ) . '">';
			wp_nonce_field( 'goldtwmcp_delete_app_' . $app['client_id'] );
			echo '<button type="submit" name="goldtwmcp_delete_app" value="' . esc_attr( $app['client_id'] ) . '" class="button button-link-delete">' . esc_html__( 'Delete', 'goldt-webmcp-bridge' ) . '</button></form></td></tr>';
		}
		echo '</tbody></table></div>';
	}
}
