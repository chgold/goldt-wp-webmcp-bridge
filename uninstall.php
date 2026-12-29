<?php
/**
 * Uninstall Goldnat AI Connect
 *
 * Security-sensitive data (JWT secrets, tokens) is always deleted.
 * Other data (OAuth clients, settings) is deleted only if user opted in via Settings.
 *
 * @package GoldtWebMCP
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

$goldtwmcp_delete_all = get_option( 'goldtwmcp_delete_on_uninstall', 0 );

delete_option( 'goldtwmcp_jwt_secret' );

// Confirmation flow (1.2.13): pending actions hold tool arguments and autonomy grants
// are permissions — both always go. The audit log is kept unless the user opted in.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}goldtwmcp_pending_actions" );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}goldtwmcp_autonomy_grants" );
delete_option( 'goldtwmcp_confirmation_db_version' );
// Confirmation v2 (1.3.0): replay nonces, cached runtime keys, the signature log and the
// "new permission" notices always go.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}goldtwmcp_runtime_nonces" );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'goldtwmcp_runtime_keys_%'" );
delete_option( 'goldtwmcp_runtime_signature_log' );
delete_metadata( 'user', 0, 'goldtwmcp_grant_notices', '', true );

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query(
	"DELETE FROM {$wpdb->options} 
     WHERE option_name LIKE 'goldtwmcp_refresh_%'"
);

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query(
	"DELETE FROM {$wpdb->options} 
     WHERE option_name LIKE 'goldtwmcp_auth_code_%'"
);

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query(
	"DELETE FROM {$wpdb->options} 
     WHERE option_name LIKE '_transient_goldtwmcp_%' 
        OR option_name LIKE '_transient_timeout_goldtwmcp_%'"
);

if ( $goldtwmcp_delete_all ) {

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query(
		"DELETE FROM {$wpdb->options} 
         WHERE option_name LIKE 'goldtwmcp_client_%'"
	);

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}goldtwmcp_confirmation_log" );
	// Action audit log (1.4.0): like the confirmation log, kept unless the admin chose to delete everything.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}goldtwmcp_audit_log" );
	foreach ( array( 'goldtwmcp_audit_db_version', 'goldtwmcp_audit_retention_days', 'goldtwmcp_audit_undo_days', 'goldtwmcp_audit_log_reads', 'goldtwmcp_audit_ip_mode' ) as $goldtwmcp_option ) {
		delete_option( $goldtwmcp_option );
	}
	wp_clear_scheduled_hook( 'goldtwmcp_audit_cleanup' );
	foreach ( array( 'goldtwmcp_grants_enabled', 'goldtwmcp_grants_kill_switch', 'goldtwmcp_grants_category', 'goldtwmcp_grants_permanent', 'goldtwmcp_grants_email', 'goldtwmcp_grants_never', 'goldtwmcp_grants_roles', 'goldtwmcp_trusted_runtimes' ) as $goldtwmcp_option ) {
		delete_option( $goldtwmcp_option );
	}
	// Native MCP endpoint + WordPress Abilities switches (1.4.0).
	foreach ( array( 'goldtwmcp_mcp_enabled', 'goldtwmcp_mcp_cimd_enabled', 'goldtwmcp_mcp_cimd_hosts', 'goldtwmcp_mcp_allowed_origins', 'goldtwmcp_abilities_enabled' ) as $goldtwmcp_option ) {
		delete_option( $goldtwmcp_option );
	}
	delete_option( 'goldtwmcp_rate_limit_per_minute' );
	delete_option( 'goldtwmcp_rate_limit_per_hour' );
	delete_option( 'goldtwmcp_delete_on_uninstall' );
	delete_option( 'goldtwmcp_plan' );
	delete_option( 'goldtwmcp_version' );
	delete_option( 'goldtwmcp_installed' );
	delete_option( 'goldtwmcp_ai_read_only' );
	delete_option( 'goldtwmcp_drafts_only' );
	delete_option( 'goldtwmcp_drafts_only_published' );
	delete_option( 'goldtwmcp_redis_state' );
	delete_option( 'goldtwmcp_rating_notice' );
	// 1.6.1: the administrator's own choice of the switch + the per-user "keep changes allowed" dismissal.
	delete_option( 'goldtwmcp_ai_read_only_chosen' );
	delete_metadata( 'user', 0, 'goldtwmcp_read_only_notice_dismissed', '', true );
	// WordPress Abilities mode (read tools only | all), the administrator's choice, the update marker and the notice dismissal.
	delete_option( 'goldtwmcp_abilities_mode' );
	delete_option( 'goldtwmcp_abilities_mode_chosen' );
	delete_option( 'goldtwmcp_abilities_guard_origin' );
	delete_metadata( 'user', 0, 'goldtwmcp_abilities_notice_dismissed', '', true );
	delete_option( 'goldtwmcp_welcome_notice' );
	// Sector tools: the administrator's allow-list of content fields.
	delete_option( 'goldtwmcp_content_fields' );

	if ( class_exists( 'Redis' ) && defined( 'REDIS_HOST' ) ) {
		try {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
			$goldtwmcp_redis = new Redis();
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
			$goldtwmcp_redis->connect( REDIS_HOST, defined( 'REDIS_PORT' ) ? REDIS_PORT : 6379 );

			if ( defined( 'REDIS_PASSWORD' ) ) {
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
				$goldtwmcp_redis->auth( REDIS_PASSWORD );
			}

			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
			$goldtwmcp_keys = $goldtwmcp_redis->keys( 'goldtwmcp:*' );
			if ( ! empty( $goldtwmcp_keys ) ) {
				foreach ( $goldtwmcp_keys as $goldtwmcp_key ) {
					// phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
					$goldtwmcp_redis->del( $goldtwmcp_key );
				}
			}

			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
			$goldtwmcp_redis->close();
		} catch ( Exception $e ) {
			// Silently fail - Redis cleanup is not critical.
			unset( $e );
		}
	}
}

wp_cache_flush();
flush_rewrite_rules();

if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
	error_log( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		sprintf(
			'Goldnat AI Connect: Uninstalled. Full cleanup: %s',
			$goldtwmcp_delete_all ? 'YES' : 'NO (data preserved)'
		)
	);
}
