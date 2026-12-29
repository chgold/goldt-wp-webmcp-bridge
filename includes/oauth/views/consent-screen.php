<?php
/**
 * OAuth consent screen view.
 *
 * @package GoldtWebMCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title><?php esc_html_e( 'Authorization Request', 'goldt-webmcp-bridge' ); ?></title>
	<?php wp_head(); ?>
</head>
<body>
	<div class="consent-container">
		<div class="consent-header">
			<h1><?php esc_html_e( 'Authorization Request', 'goldt-webmcp-bridge' ); ?></h1>
			<p><?php echo esc_html( get_bloginfo( 'name' ) ); ?> &middot; Goldnat AI Connect</p>
		</div>

		<div class="client-info">
			<div class="client-name"><?php echo esc_html( $client->client_name ); ?></div>
			<p style="color: #646970; font-size: 14px;">
				<?php esc_html_e( 'is requesting access to your account', 'goldt-webmcp-bridge' ); ?>
			</p>
			<?php if ( ! empty( $goldtwmcp_cimd['is_cimd'] ) ) : ?>
				<p style="color: #646970; font-size: 13px;">
					<?php
					/* translators: %s: host name that published the app's identity document, e.g. claude.ai */
					echo esc_html( sprintf( __( 'App identity published by: %s', 'goldt-webmcp-bridge' ), $goldtwmcp_cimd['publisher'] ) );
					?>
				</p>
			<?php endif; ?>
			<?php if ( \GoldtWebMCP\OAuth\Approved_Apps::is_app_id( $client_id ) ) : ?>
				<p style="color: #646970; font-size: 13px;">
					<?php esc_html_e( 'An app approved by this site\'s administrator. It acts only as you, with your own permissions.', 'goldt-webmcp-bridge' ); ?>
				</p>
			<?php endif; ?>
			<?php if ( ! empty( $goldtwmcp_cimd['return_host'] ) ) : ?>
				<p style="color: #646970; font-size: 13px;">
					<?php
					/* translators: %s: host name the browser returns to after approval */
					echo esc_html( sprintf( __( 'After you approve, you return to: %s', 'goldt-webmcp-bridge' ), $goldtwmcp_cimd['return_host'] ) );
					?>
				</p>
			<?php endif; ?>
			<?php if ( ! empty( $goldtwmcp_cimd['loopback'] ) ) : ?>
				<p style="color: #b32d2e; font-size: 13px;">
					<?php esc_html_e( 'This app runs on your own computer. Approve only if you started the connection yourself just now.', 'goldt-webmcp-bridge' ); ?>
				</p>
			<?php endif; ?>
		</div>

		<div class="scopes-section">
			<h2><?php esc_html_e( 'This will allow the application to:', 'goldt-webmcp-bridge' ); ?></h2>
			<ul class="scope-list">
				<?php foreach ( $scopes as $goldtwmcp_scope ) : ?>
					<li class="scope-item">
						<svg class="scope-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24">
							<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
						</svg>
						<span class="scope-label"><?php echo esc_html( goldtwmcp_get_scope_label( $goldtwmcp_scope ) ); ?></span>
					</li>
				<?php endforeach; ?>
			</ul>
			<?php if ( ! empty( $withheld_scopes ) ) : ?>
				<h2><?php esc_html_e( 'Requested but not granted (your account does not have these permissions):', 'goldt-webmcp-bridge' ); ?></h2>
				<ul class="scope-list">
					<?php foreach ( $withheld_scopes as $goldtwmcp_scope ) : ?>
						<li class="scope-item">
							<svg class="scope-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24">
								<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
							</svg>
							<span class="scope-label"><?php echo esc_html( goldtwmcp_get_scope_label( $goldtwmcp_scope ) ); ?></span>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<p style="color: #646970; font-size: 13px;">
				<?php esc_html_e( 'The application can never do more than your own WordPress account is allowed to do, and every action is checked against your current permissions.', 'goldt-webmcp-bridge' ); ?>
			</p>
		</div>

		<form method="post">
			<?php wp_nonce_field( 'goldtwmcp_oauth_consent' ); ?>
			<input type="hidden" name="client_id" value="<?php echo esc_attr( $client_id ); ?>">
			<input type="hidden" name="redirect_uri" value="<?php echo esc_attr( $redirect_uri ); ?>">
			<input type="hidden" name="response_type" value="<?php echo esc_attr( $response_type ); ?>">
			<input type="hidden" name="scope" value="<?php echo esc_attr( $scope ); ?>">
			<input type="hidden" name="state" value="<?php echo esc_attr( $state ); ?>">
			<input type="hidden" name="code_challenge" value="<?php echo esc_attr( $code_challenge ); ?>">
			<input type="hidden" name="code_challenge_method" value="<?php echo esc_attr( $code_challenge_method ); ?>">

			<div class="actions">
				<button type="submit" name="goldtwmcp_oauth_deny" class="btn btn-deny">
					<?php esc_html_e( 'Deny', 'goldt-webmcp-bridge' ); ?>
				</button>
				<button type="submit" name="goldtwmcp_oauth_approve" class="btn btn-approve">
					<?php esc_html_e( 'Approve', 'goldt-webmcp-bridge' ); ?>
				</button>
			</div>
		</form>

		<div class="warning">
			<p><?php esc_html_e( 'Only approve if you trust this application. It will have access to your account data based on the permissions above.', 'goldt-webmcp-bridge' ); ?></p>
		</div>
	</div>
</body>
</html>
<?php
/**
 * Get the display label for a given OAuth scope.
 *
 * @param string $goldtwmcp_scope_name Scope identifier.
 * @return string
 */
function goldtwmcp_get_scope_label( $goldtwmcp_scope_name ) {
	$goldtwmcp_labels = array(
		'read'         => __( 'Read your posts and content', 'goldt-webmcp-bridge' ),
		'write'        => __( 'Create and modify posts', 'goldt-webmcp-bridge' ),
		'delete'       => __( 'Delete posts, pages and other content', 'goldt-webmcp-bridge' ),
		'manage_users' => __( 'View and manage user accounts', 'goldt-webmcp-bridge' ),
		'admin'        => __( 'Site administration: change site settings, create users and change roles', 'goldt-webmcp-bridge' ),
	);
	if ( isset( $goldtwmcp_labels[ $goldtwmcp_scope_name ] ) ) {
		return $goldtwmcp_labels[ $goldtwmcp_scope_name ];
	}
	// A permission level an add-on brings: the add-on's own words for it (Scopes::get_addon_scopes()).
	$goldtwmcp_addon = \GoldtWebMCP\OAuth\Scopes::get_addon_scopes();
	return isset( $goldtwmcp_addon[ $goldtwmcp_scope_name ] ) ? $goldtwmcp_addon[ $goldtwmcp_scope_name ]['label'] : ucfirst( $goldtwmcp_scope_name );
}
?>
