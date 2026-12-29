<?php
/**
 * One-click connect (1.7.0) — install link + copy button.
 *
 *   sudo -u wordpress-dev wp eval-file wp-content/plugins/goldt-webmcp-bridge/tests/connect-links-regression.php
 *
 * Covers: the Claude install link (documented format, percent-encoded, only the site's own MCP
 * address, no secret / token / user id, request input ignored), the organization link, a site
 * name with HTML / quotes / a very long title, hidden when the MCP address is off or the filter
 * says no, the profile section only on the user's own profile (subscriber included, never user 1),
 * the read-only line, the admin page block, and that the OAuth metadata still says S256 only, no
 * registration_endpoint. Creates its own users and removes them; restores options.
 *
 * @package GoldtWebMCP
 */

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.NamingConventions.PrefixAllGlobals, WordPress.PHP.DevelopmentFunctions, WordPress.Security.NonceVerification -- CLI test script (runs inside wp eval-file).
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
use GoldtWebMCP\Admin\Connect_Links;
use GoldtWebMCP\Core\Read_Only_Mode;
use GoldtWebMCP\MCP\Mcp_Metadata;

if ( ! class_exists( Connect_Links::class ) ) {
	echo "SKIP Goldnat AI Connect 1.7.0 is not active\n";
	return;
}
require_once ABSPATH . 'wp-admin/includes/user.php';

$fail   = 0;
$pass   = 0;
$users  = array();
$check  = static function ( $ok, $label ) use ( &$fail, &$pass ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	$ok ? ++$pass : ++$fail;
};
$mk     = static function ( $role ) use ( &$users ) {
	$login = 'qa_cl_' . $role . '_' . wp_generate_password( 6, false, false );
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
$render = static function ( $cb ) {
	ob_start();
	$cb();
	return (string) ob_get_clean();
};

$name_before = get_option( 'blogname' );
$mcp_before  = get_option( Mcp_Metadata::OPT_ENABLED, null );
$ro_before   = get_option( Read_Only_Mode::OPTION, null );

try {
	update_option( Mcp_Metadata::OPT_ENABLED, '1' );
	$endpoint = Mcp_Metadata::endpoint_url();

	// 1. Personal install link: documented format.
	$_GET['connectorUrl']  = 'https://evil.example/mcp'; // Request input must be ignored.
	$_GET['connectorName'] = 'Evil';
	$install                  = Connect_Links::claude_install_url( false );
	unset( $_GET['connectorUrl'], $_GET['connectorName'] );
	$parts = wp_parse_url( $install );
	parse_str( isset( $parts['query'] ) ? $parts['query'] : '', $q );
	$check( 'https' === $parts['scheme'] && 'claude.ai' === $parts['host'] && '/customize/connectors' === $parts['path'], 'personal link goes to claude.ai/customize/connectors' );
	$check( isset( $q['modal'] ) && 'add-custom-connector' === $q['modal'], 'modal=add-custom-connector' );
	$check( isset( $q['connectorUrl'] ) && $q['connectorUrl'] === $endpoint, 'connectorUrl = this site\'s MCP endpoint (request input ignored)' );
	$check( false !== strpos( $install, 'connectorUrl=' . rawurlencode( $endpoint ) ), 'connectorUrl is percent-encoded' );
	$check( array( 'modal', 'connectorName', 'connectorUrl' ) === array_keys( $q ), 'only the three documented parameters' );
	$check( ! preg_match( '/token|secret|code|user|client_id|password/i', implode( '|', array_keys( $q ) ) ), 'no secret / token / user parameter' );

	// 2. Organization link.
	$org = wp_parse_url( Connect_Links::claude_install_url( true ) );
	$check( 'claude.ai' === $org['host'] && '/admin-settings/connectors' === $org['path'], 'organization link goes to claude.ai/admin-settings/connectors' );

	// 3. Site name: HTML stripped, quotes kept as text, long title shortened, empty -> host.
	update_option( 'blogname', 'Tom &amp; "Jerry" <b>Shop</b>' );
	$check( 'Tom & "Jerry" Shop' === Connect_Links::connector_name(), 'site name: tags stripped, entities decoded' );
	parse_str( (string) wp_parse_url( Connect_Links::claude_install_url(), PHP_URL_QUERY ), $q2 );
	$check( 'Tom & "Jerry" Shop' === $q2['connectorName'], 'name survives the round trip through the link' );
	update_option( 'blogname', str_repeat( 'א', 100 ) );
	$check( Connect_Links::NAME_MAX === mb_strlen( Connect_Links::connector_name(), 'UTF-8' ), 'long (Hebrew) name shortened to ' . Connect_Links::NAME_MAX . ' characters' );
	update_option( 'blogname', '' );
	$check( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) === Connect_Links::connector_name(), 'empty site name -> host' );
	update_option( 'blogname', 'QA <script>alert(1)</script> site' );

	// 4. Profile section: own profile only, any role (subscriber too).
	$sub   = $mk( 'subscriber' );
	$admin = $mk( 'administrator' );
	$cl    = new Connect_Links();
	wp_set_current_user( $sub );
	$html = $render(
		static function () use ( $cl, $sub ) {
			$cl->render_profile_section( get_userdata( $sub ) );
		}
	);
	$check( false !== strpos( $html, 'goldtwmcp-connect' ) && false !== strpos( $html, esc_url( Connect_Links::claude_install_url() ) ), 'subscriber sees the button on their own profile' );
	$check( false === strpos( $html, '<script>alert(1)' ), 'site name is never printed raw' );
	$check( false !== strpos( $html, 'rel="noopener noreferrer"' ) && false !== strpos( $html, 'target="_blank"' ), 'opens in a new tab with noopener noreferrer' );
	$check( false === strpos( $html, 'admin-settings/connectors' ), 'no organization link on a profile' );
	wp_set_current_user( $admin );
	$html = $render(
		static function () use ( $cl, $sub ) {
			$cl->render_profile_section( get_userdata( $sub ) );
		}
	);
	$check( '' === $html, 'administrator editing someone else\'s profile: nothing shown' );

	// 5. Admin block has the organization link.
	$html = $render(
		static function () {
			Connect_Links::render_block( true );
		}
	);
	$check( false !== strpos( $html, 'admin-settings/connectors' ) && false !== strpos( $html, 'goldtwmcp-copy' ), 'admin block: organization link + copy button' );

	// 6. Read-only line.
	update_option( Read_Only_Mode::OPTION, '1' );
	$on   = Read_Only_Mode::enabled();
	$html = $render(
		static function () {
			Connect_Links::render_block( false );
		}
	);
	$check( ! $on || false !== strpos( $html, 'Read-only for AI is on' ), 'read-only line shown when the switch is on' );

	// 7. Hidden when the MCP address is off / filter says no.
	update_option( Mcp_Metadata::OPT_ENABLED, '0' );
	$check( ! Connect_Links::available(), 'MCP address off -> not available' );
	wp_set_current_user( $sub );
	$html = $render(
		static function () use ( $cl, $sub ) {
			$cl->render_profile_section( get_userdata( $sub ) );
		}
	);
	$check( '' === $html, 'MCP address off -> nothing on the profile' );
	update_option( Mcp_Metadata::OPT_ENABLED, '1' );
	add_filter( 'goldtwmcp_connect_links_enabled', '__return_false' );
	$check( ! Connect_Links::available(), 'filter goldtwmcp_connect_links_enabled=false -> hidden' );
	remove_filter( 'goldtwmcp_connect_links_enabled', '__return_false' );

	// 8. OAuth unchanged: S256 only, no Dynamic Client Registration.
	$as = Mcp_Metadata::authorization_server();
	$check( array( 'S256' ) === $as['code_challenge_methods_supported'], 'authorization server: PKCE S256 only' );
	$check( ! isset( $as['registration_endpoint'] ), 'authorization server: no registration_endpoint (no DCR)' );
} finally {
	wp_set_current_user( 0 );
	update_option( 'blogname', $name_before );
	null === $mcp_before ? delete_option( Mcp_Metadata::OPT_ENABLED ) : update_option( Mcp_Metadata::OPT_ENABLED, $mcp_before );
	null === $ro_before ? delete_option( Read_Only_Mode::OPTION ) : update_option( Read_Only_Mode::OPTION, $ro_before );
	foreach ( $users as $u ) {
		wp_delete_user( $u );
	}
}
echo "\n{$pass} passed, {$fail} failed\n";
if ( $fail > 0 ) {
	exit( 1 );
}
