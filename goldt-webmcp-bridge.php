<?php
/**
 * Plugin Name: Goldnat AI Connect
 * Plugin URI: https://plugins.goldnat.ai/wordpress/wordpress-plugin
 * Description: Connect AI agents (Claude, ChatGPT, Gemini, Grok and more) to your site with OAuth 2.0 and the Servio Protocol.
 * Version: 1.8.0
 * Author: Goldnat
 * Author URI: https://goldnat.ai
 * License: GPL v3
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Text Domain: goldt-webmcp-bridge
 *
 * @package GoldtWebMCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'GOLDTWMCP_VERSION', '1.8.0' );
define( 'GOLDTWMCP_PATH', plugin_dir_path( __FILE__ ) );
define( 'GOLDTWMCP_URL', plugin_dir_url( __FILE__ ) );

// Translations shipped in languages/ (1.2.14): tell WordPress where they are, so texts the
// user reads (the confirmation summary and the confirm page) load in the user's own
// language, also after switch_to_user_locale(). A language pack from WordPress.org wins.
if ( isset( $GLOBALS['wp_textdomain_registry'] ) && method_exists( $GLOBALS['wp_textdomain_registry'], 'set_custom_path' ) ) {
	$GLOBALS['wp_textdomain_registry']->set_custom_path( 'goldt-webmcp-bridge', GOLDTWMCP_PATH . 'languages' );
}

// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
// Load Composer dependencies.
if ( file_exists( GOLDTWMCP_PATH . 'vendor/autoload.php' ) ) {
	require_once GOLDTWMCP_PATH . 'vendor/autoload.php';
}

register_activation_hook( __FILE__, 'goldtwmcp_activate' );
/**
 * Activation hook callback.
 *
 * @return void
 */
function goldtwmcp_activate() {
	// Create OAuth database tables.
	require_once GOLDTWMCP_PATH . 'includes/oauth/class-database.php';
	\GoldtWebMCP\OAuth\Database::create_tables();

	// Confirmation flow tables (1.2.13).
	require_once GOLDTWMCP_PATH . 'includes/core/class-confirmation.php';
	\GoldtWebMCP\Core\Confirmation::maybe_install();

	require_once GOLDTWMCP_PATH . 'includes/core/class-audit-log.php';
	\GoldtWebMCP\Core\Audit_Log::maybe_install();

	// Read-only for AI (1.6.0): a site that never had the plugin starts read-only; an
	// existing install (stored version or install time) keeps its behaviour.
	require_once GOLDTWMCP_PATH . 'includes/core/class-read-only-mode.php';
	\GoldtWebMCP\Core\Read_Only_Mode::on_activate( false === get_option( 'goldtwmcp_version' ) && false === get_option( 'goldtwmcp_installed' ) );

	// WordPress Abilities, read tools only by default: remember whether the site starts with
	// that default (new install) or had the plugin before (the administrator gets a notice).
	require_once GOLDTWMCP_PATH . 'includes/core/class-abilities-bridge.php';
	\GoldtWebMCP\Core\Abilities_Bridge::on_activate( false === get_option( 'goldtwmcp_version' ) && false === get_option( 'goldtwmcp_installed' ) );

	add_option( 'goldtwmcp_version', GOLDTWMCP_VERSION );
	add_option( 'goldtwmcp_installed', time() );

	// Register rewrite rules BEFORE flushing so they work immediately after activation.
	add_rewrite_rule( '^ai-connect/?$', 'index.php?goldtwmcp_info_page=1', 'top' );
	add_rewrite_rule( '^api/aiconnect-manifest/?$', 'index.php?aiconnect_endpoint=manifest', 'top' );
	add_rewrite_rule( '^api/aiconnect-tools/?$', 'index.php?aiconnect_endpoint=tools', 'top' );
	add_rewrite_rule( '^api/aiconnect-oauth/?$', 'index.php?aiconnect_endpoint=oauth', 'top' );
	flush_rewrite_rules();
}


register_deactivation_hook( __FILE__, 'goldtwmcp_deactivate' );
/**
 * Deactivation hook callback.
 *
 * @return void
 */
function goldtwmcp_deactivate() {
	// Unschedule token cleanup cron.
	$timestamp = wp_next_scheduled( 'goldtwmcp_token_cleanup_cron' );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, 'goldtwmcp_token_cleanup_cron' );
	}
	wp_clear_scheduled_hook( 'goldtwmcp_audit_cleanup' );
	flush_rewrite_rules();
}

/**
 * Detect a plugin upgrade and force a rewrite-rules flush on next wp_loaded.
 *
 * WordPress caches the compiled rewrite-rules array in the `rewrite_rules`
 * option. The activation hook flushes that cache — but activation does NOT
 * run when a plugin is updated via wp-admin, wp-cli, or an auto-update.
 * Result: the site keeps serving old cache and any new/renamed route (like
 * /api/aiconnect-manifest) returns the homepage instead of our handler.
 *
 * Fix: compare the stored `goldtwmcp_version` option to the constant on
 * every init. If they differ (installed → new code loaded → new constant),
 * schedule a flush for the current request and persist the new version so
 * we don't loop. First request after an upgrade will be marginally slower
 * (rebuild of rewrite cache), all subsequent requests hit the fresh cache.
 *
 * @return void
 */
function goldtwmcp_maybe_flush_on_upgrade() {
	$stored = (string) get_option( 'goldtwmcp_version', '0.0.0' );
	if ( version_compare( $stored, GOLDTWMCP_VERSION, '<' ) ) {
		// Read-only for AI (1.6.0): an upgrade keeps today's behaviour (writes allowed).
		require_once GOLDTWMCP_PATH . 'includes/core/class-read-only-mode.php';
		\GoldtWebMCP\Core\Read_Only_Mode::on_upgrade();
		// WordPress Abilities: an updated site is read tools only too (the mode is not stored, the
		// default applies); the marker lets the one-time admin notice explain the change.
		require_once GOLDTWMCP_PATH . 'includes/core/class-abilities-bridge.php';
		\GoldtWebMCP\Core\Abilities_Bridge::on_upgrade();
		update_option( 'goldtwmcp_version', GOLDTWMCP_VERSION );
		// Run at wp_loaded so all init-time rules (ours + third-party) are in place.
		add_action(
			'wp_loaded',
			static function () {
				flush_rewrite_rules( false ); // false = don't rewrite .htaccess if we can't.
			},
			999
		);
	}
}
add_action( 'init', 'goldtwmcp_maybe_flush_on_upgrade', 20 );

add_action( 'plugins_loaded', 'goldtwmcp_init' );
/**
 * Initialize plugin.
 *
 * @return void
 */
function goldtwmcp_init() {
	// Check if dependencies are loaded.
	if ( ! file_exists( GOLDTWMCP_PATH . 'vendor/autoload.php' ) ) {
		add_action(
			'admin_notices',
			function () {
				$activation_error = get_option( 'goldtwmcp_activation_error', '' );
				$github_url       = 'https://github.com/chgold/goldt-wp-webmcp-bridge/releases';

				echo '<div class="notice notice-error" style="padding: 15px;">';
				echo '<h3 style="margin-top: 0;">' . esc_html__( 'Goldnat AI Connect: Missing Dependencies', 'goldt-webmcp-bridge' ) . '</h3>';
				echo '<p><strong>' . esc_html__( 'The plugin cannot run because vendor/ directory is missing.', 'goldt-webmcp-bridge' ) . '</strong></p>';

				if ( $activation_error ) {
					echo '<p><strong>' . esc_html__( 'Error during activation:', 'goldt-webmcp-bridge' ) . '</strong> ' . esc_html( $activation_error ) . '</p>';
				}

				echo '<h4>' . esc_html__( 'How to fix this:', 'goldt-webmcp-bridge' ) . '</h4>';
				echo '<ol style="margin-left: 20px;">';
				echo '<li><strong>' . esc_html__( 'Option 1 (Recommended):', 'goldt-webmcp-bridge' ) . '</strong> ';
				/* translators: %s: GitHub Releases link */
				printf(
				/* translators: %s: GitHub Releases link */
					esc_html__( 'Download the complete plugin with vendor/ included from %s', 'goldt-webmcp-bridge' ),
					'<a href="' . esc_url( $github_url ) . '" target="_blank">' . esc_html__( 'GitHub Releases', 'goldt-webmcp-bridge' ) . '</a>'
				);
				echo '</li>';
				echo '<li><strong>' . esc_html__( 'Option 2 (Advanced):', 'goldt-webmcp-bridge' ) . '</strong> ';
				echo esc_html__( 'Run this command in the plugin directory:', 'goldt-webmcp-bridge' );
				echo '<br><code style="background: #f0f0f0; padding: 5px; display: inline-block; margin-top: 5px;">cd ' . esc_html( GOLDTWMCP_PATH ) . ' && composer install --no-dev</code>';
				echo '</li>';
				echo '</ol>';

				echo '<p><em>' . esc_html__( 'After fixing, deactivate and reactivate the plugin.', 'goldt-webmcp-bridge' ) . '</em></p>';
				echo '</div>';
			}
		);
		return;
	}

	// Run database upgrades if needed.
	require_once GOLDTWMCP_PATH . 'includes/oauth/class-database.php';
	\GoldtWebMCP\OAuth\Database::maybe_upgrade();

	// Check if OAuth tables exist.
	if ( ! \GoldtWebMCP\OAuth\Database::tables_exist() ) {
		add_action(
			'admin_notices',
			function () {
				echo '<div class="notice notice-error" style="padding: 15px;">';
				echo '<h3 style="margin-top: 0;">' . esc_html__( 'Goldnat AI Connect: Database Tables Missing', 'goldt-webmcp-bridge' ) . '</h3>';
				echo '<p>' . esc_html__( 'The OAuth database tables were not created during activation.', 'goldt-webmcp-bridge' ) . '</p>';
				echo '<p><strong>' . esc_html__( 'To fix this:', 'goldt-webmcp-bridge' ) . '</strong></p>';
				echo '<ol style="margin-left: 20px;">';
				echo '<li>' . esc_html__( 'Deactivate the plugin', 'goldt-webmcp-bridge' ) . '</li>';
				echo '<li>' . esc_html__( 'Reactivate the plugin', 'goldt-webmcp-bridge' ) . '</li>';
				echo '<li>' . esc_html__( 'If the problem persists, check that your database user has CREATE TABLE permissions', 'goldt-webmcp-bridge' ) . '</li>';
				echo '</ol>';
				echo '</div>';
			}
		);
		return;
	}

	require_once GOLDTWMCP_PATH . 'includes/class-goldtwmcp.php';
	$plugin = new GoldtWebMCP_Plugin();
	GoldtWebMCP_Plugin::set_instance( $plugin );
	$plugin->run();
}

/**
 * In-process tool gateway of the Bridge (1.2.11), or null when the Bridge is
 * not running (missing vendor/ or tables). Call after plugins_loaded 9999.
 *
 * @return \GoldtWebMCP\Core\Tool_Gateway|null
 */
function goldtwmcp_tool_gateway() {
	if ( ! class_exists( 'GoldtWebMCP_Plugin' ) ) {
		return null;
	}
	$plugin = GoldtWebMCP_Plugin::instance();
	return $plugin ? $plugin->get_tool_gateway() : null;
}

add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'goldtwmcp_action_links' );
/**
 * Add action links to plugin.
 *
 * @param array $links Plugin action links.
 * @return array
 */
function goldtwmcp_action_links( $links ) {
	$settings_link = '<a href="' . esc_url( admin_url( 'admin.php?page=goldt-webmcp-bridge' ) ) . '">' . esc_html__( 'Settings', 'goldt-webmcp-bridge' ) . '</a>';
	array_unshift( $links, $settings_link );
	return $links;
}
