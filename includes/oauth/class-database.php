<?php
/**
 * OAuth database schema manager class file.
 *
 * @package GoldtWebMCP
 */

namespace GoldtWebMCP\OAuth;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * OAuth Database Schema Manager
 */
class Database {

	/**
	 * Full OAuth scope set every built-in AI client may request.
	 *
	 * Which of these a token actually receives is decided per user at grant
	 * time (Scopes::filter_for_user()) and re-checked on every tool call, so
	 * the client software never widens what the WordPress user can do.
	 *
	 * @var array<int,string>
	 */
	const FULL_SCOPES = array( 'read', 'write', 'delete', 'manage_users', 'admin' );

	/**
	 * Client IDs of the built-in (pre-registered) AI clients.
	 *
	 * @var array<int,string>
	 */
	const BUILTIN_CLIENT_IDS = array( 'goldnat-master', 'claude-ai', 'chatgpt', 'gemini', 'grok', 'perplexity', 'copilot', 'meta-ai', 'deepseek' );

	/**
	 * Official OAuth callback URLs of the built-in clients whose vendor publishes one.
	 *
	 * Until 1.2.15 every built-in client held only the out-of-band URI, so a
	 * product that redirects back to its own site was refused by the exact
	 * match in OAuth_Server::validate_redirect_uri(). Only URLs taken from the
	 * vendor's own documentation are listed:
	 * - claude-ai: https://claude.ai/api/mcp/auth_callback (Anthropic connector
	 *   docs, "Callback URLs" — claude.ai, Claude Desktop, mobile).
	 * - goldnat-master: https://goldnat.ai/oauth/callback (the redirect_uri
	 *   goldnat.ai's OAuth client sends).
	 * The other built-in clients keep OOB only until their callback is verified.
	 *
	 * @var array<string,array<int,string>>
	 */
	const OFFICIAL_REDIRECT_URIS = array(
		'claude-ai'      => array( 'https://claude.ai/api/mcp/auth_callback' ),
		'goldnat-master' => array( 'https://goldnat.ai/oauth/callback' ),
	);

	/**
	 * Get current database version
	 */
	public static function get_version() {
		return get_option( 'goldtwmcp_oauth_db_version', '0.0.0' );
	}

	/**
	 * Set database version.
	 *
	 * @param string $version Version string to save.
	 * @return void
	 */
	public static function set_version( $version ) {
		update_option( 'goldtwmcp_oauth_db_version', $version );
	}

	/**
	 * Create OAuth tables
	 */
	public static function create_tables() {
		global $wpdb;
		$charset_collate = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$sql_clients = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}goldtwmcp_oauth_clients (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            client_id VARCHAR(80) NOT NULL,
            client_name VARCHAR(255) NOT NULL,
            client_type VARCHAR(20) NOT NULL DEFAULT 'public',
            redirect_uris TEXT DEFAULT NULL,
            allowed_scopes TEXT DEFAULT NULL,
            metadata_url VARCHAR(500) DEFAULT NULL,
            metadata_fetched_at DATETIME DEFAULT NULL,
            client_secret_hash VARCHAR(64) DEFAULT NULL,
            created_by BIGINT(20) UNSIGNED DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY client_id (client_id)
        ) $charset_collate;";

		$sql_codes = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}goldtwmcp_oauth_codes (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            code VARCHAR(128) NOT NULL,
            client_id VARCHAR(80) NOT NULL,
            user_id BIGINT(20) UNSIGNED NOT NULL,
            redirect_uri VARCHAR(500) DEFAULT NULL,
            code_challenge VARCHAR(128) DEFAULT NULL,
            code_challenge_method VARCHAR(10) DEFAULT NULL,
            scopes TEXT DEFAULT NULL,
            expires_at DATETIME NOT NULL,
            used_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY code (code),
            KEY expires_at (expires_at),
            KEY client_id (client_id),
            KEY user_id (user_id)
        ) $charset_collate;";

		$sql_tokens = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}goldtwmcp_oauth_tokens (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            token VARCHAR(255) NOT NULL,
            refresh_token VARCHAR(255) DEFAULT NULL,
            client_id VARCHAR(80) NOT NULL,
            user_id BIGINT(20) UNSIGNED NOT NULL,
            scopes TEXT DEFAULT NULL,
            expires_at DATETIME NOT NULL,
            refresh_token_expires_at DATETIME DEFAULT NULL,
            revoked_at DATETIME DEFAULT NULL,
            rotated_at DATETIME DEFAULT NULL,
            rotated_to_id BIGINT(20) UNSIGNED DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY token (token),
            UNIQUE KEY refresh_token (refresh_token),
            KEY user_id (user_id),
            KEY client_id (client_id),
            KEY expires_at (expires_at)
        ) $charset_collate;";

		$sql_token_registry = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}aiconnect_token_registry (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            token_prefix VARCHAR(16) NOT NULL,
            user_id BIGINT(20) UNSIGNED NOT NULL,
            client_id VARCHAR(80) NOT NULL,
            scope VARCHAR(255) NOT NULL,
            issued_at BIGINT(20) UNSIGNED NOT NULL,
            expires_at BIGINT(20) UNSIGNED NOT NULL,
            last_used_at BIGINT(20) UNSIGNED DEFAULT NULL,
            revoked_at BIGINT(20) UNSIGNED DEFAULT NULL,
            revoked_by BIGINT(20) UNSIGNED DEFAULT NULL,
            source ENUM('generator','oauth','refresh') NOT NULL DEFAULT 'oauth',
            ip_address VARCHAR(45) DEFAULT NULL,
            PRIMARY KEY (id),
            KEY token_prefix (token_prefix),
            KEY user_id (user_id),
            KEY revoked_at (revoked_at)
        ) $charset_collate;";

		dbDelta( $sql_clients );
		dbDelta( $sql_codes );
		dbDelta( $sql_tokens );
		dbDelta( $sql_token_registry );

		self::insert_default_clients();
		self::set_version( '1.4.0' );
	}

	/**
	 * Check if all required OAuth tables exist
	 *
	 * @return bool True if all tables exist, false otherwise
	 */
	public static function tables_exist() {
		global $wpdb;

		$required_tables = array(
			$wpdb->prefix . 'goldtwmcp_oauth_clients',
			$wpdb->prefix . 'goldtwmcp_oauth_codes',
			$wpdb->prefix . 'goldtwmcp_oauth_tokens',
			$wpdb->prefix . 'aiconnect_token_registry',
		);

		foreach ( $required_tables as $table ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Checking table existence
			$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
			if ( $exists !== $table ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Run database upgrades if needed
	 */
	public static function maybe_upgrade() {
		$current_version = self::get_version();

		if ( version_compare( $current_version, '1.1.0', '<' ) ) {
			self::upgrade_to_1_1_0();
		}

		if ( version_compare( $current_version, '1.2.0', '<' ) ) {
			self::upgrade_to_1_2_0();
		}

		if ( version_compare( $current_version, '1.3.0', '<' ) ) {
			self::upgrade_to_1_3_0();
		}

		if ( version_compare( $current_version, '1.4.0', '<' ) ) {
			self::upgrade_to_1_4_0();
		}

		if ( version_compare( $current_version, '2.0.0', '<' ) ) {
			self::upgrade_to_2_0_0();
		}

		if ( version_compare( $current_version, '2.0.1', '<' ) ) {
			self::upgrade_to_2_0_1();
		}

		if ( version_compare( $current_version, '2.0.2', '<' ) ) {
			self::upgrade_to_2_0_2();
		}

		if ( version_compare( $current_version, '2.0.3', '<' ) ) {
			self::upgrade_to_2_0_3();
		}

		if ( version_compare( $current_version, '2.0.4', '<' ) ) {
			self::upgrade_to_2_0_4();
		}

		if ( version_compare( $current_version, '2.0.5', '<' ) ) {
			self::upgrade_to_2_0_5();
		}

		if ( version_compare( $current_version, '2.0.6', '<' ) ) {
			self::upgrade_to_2_0_6();
		}

		if ( version_compare( $current_version, '2.0.7', '<' ) ) {
			self::upgrade_to_2_0_7();
		}

		if ( version_compare( $current_version, '2.0.8', '<' ) ) {
			self::upgrade_to_2_0_8();
		}

		if ( version_compare( $current_version, '2.0.9', '<' ) ) {
			self::upgrade_to_2_0_9();
		}

		if ( version_compare( $current_version, '2.0.10', '<' ) ) {
			self::upgrade_to_2_0_10();
		}

		if ( version_compare( $current_version, '2.0.11', '<' ) ) {
			self::upgrade_to_2_0_11();
		}

		if ( version_compare( $current_version, '2.0.12', '<' ) ) {
			self::upgrade_to_2_0_12();
		}
	}

	/**
	 * Upgrade to version 2.0.12 (plugin 1.5.0) — approved apps: OAuth clients the administrator
	 * registers by hand get an optional client secret (stored as a SHA-256 hash only) and the id
	 * of the administrator who added them. Idempotent (adds only the missing columns).
	 */
	private static function upgrade_to_2_0_12() {
		global $wpdb;
		$table = $wpdb->prefix . 'goldtwmcp_oauth_clients';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Schema upgrade; table name from $wpdb->prefix, fragments are constants.
		$columns = $wpdb->get_col( 'SHOW COLUMNS FROM `' . esc_sql( $table ) . '`' );
		if ( ! is_array( $columns ) || empty( $columns ) ) {
			self::set_version( '2.0.12' );
			return;
		}
		$additions = array(
			'client_secret_hash' => 'ADD COLUMN client_secret_hash VARCHAR(64) DEFAULT NULL AFTER metadata_fetched_at',
			'created_by'         => 'ADD COLUMN created_by BIGINT(20) UNSIGNED DEFAULT NULL AFTER client_secret_hash',
		);
		foreach ( $additions as $column => $fragment ) {
			if ( ! in_array( $column, $columns, true ) ) {
				$wpdb->query( 'ALTER TABLE `' . esc_sql( $table ) . '` ' . $fragment );
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		self::set_version( '2.0.12' );
	}

	/**
	 * Upgrade to version 2.0.11 (plugin 1.4.0) — clients identified by a Client ID Metadata
	 * Document (native MCP endpoint, servio-mcp-v1): the document URL and when it was read.
	 * Idempotent: a column that already exists is not added again.
	 *
	 * @return void
	 */
	private static function upgrade_to_2_0_11() {
		global $wpdb;

		$table = $wpdb->prefix . 'goldtwmcp_oauth_clients';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Schema upgrade; table name from $wpdb->prefix, fragments are constants.
		$columns = $wpdb->get_col( 'SHOW COLUMNS FROM `' . esc_sql( $table ) . '`' );
		if ( ! is_array( $columns ) || empty( $columns ) ) {
			self::set_version( '2.0.11' );
			return;
		}
		$additions = array(
			'metadata_url'        => 'ADD COLUMN metadata_url VARCHAR(500) DEFAULT NULL AFTER allowed_scopes',
			'metadata_fetched_at' => 'ADD COLUMN metadata_fetched_at DATETIME DEFAULT NULL AFTER metadata_url',
		);
		foreach ( $additions as $column => $fragment ) {
			if ( ! in_array( $column, $columns, true ) ) {
				$wpdb->query( 'ALTER TABLE `' . esc_sql( $table ) . '` ' . $fragment );
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		self::set_version( '2.0.11' );
	}

	/**
	 * Upgrade to version 2.0.10 — official callback URLs of the built-in clients.
	 *
	 * See OFFICIAL_REDIRECT_URIS. Union only: OOB and any URL an admin added
	 * stay; other clients are not touched; matching stays exact.
	 * Idempotent: a row that already holds every URL is not written.
	 *
	 * @return void
	 */
	private static function upgrade_to_2_0_10() {
		self::apply_official_redirect_uris();
		self::set_version( '2.0.10' );
	}

	/**
	 * Add OFFICIAL_REDIRECT_URIS to the matching client rows (union).
	 *
	 * @return int Number of rows changed.
	 */
	public static function apply_official_redirect_uris() {
		global $wpdb;

		$table   = $wpdb->prefix . 'goldtwmcp_oauth_clients';
		$changed = 0;

		foreach ( self::OFFICIAL_REDIRECT_URIS as $client_id => $uris ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Schema data upgrade; table name from $wpdb->prefix.
			$raw = $wpdb->get_var( $wpdb->prepare( "SELECT redirect_uris FROM {$table} WHERE client_id = %s", $client_id ) );
			if ( null === $raw ) {
				continue;
			}
			$current = json_decode( (string) $raw, true );
			if ( ! is_array( $current ) ) {
				$current = ( '' !== (string) $raw ) ? array( (string) $raw ) : array();
			}
			$merged = $current;
			foreach ( $uris as $uri ) {
				if ( ! in_array( $uri, $merged, true ) ) {
					$merged[] = $uri;
				}
			}
			if ( $merged === $current ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema data upgrade.
			$wpdb->update(
				$table,
				array( 'redirect_uris' => wp_json_encode( array_values( $merged ) ) ),
				array( 'client_id' => $client_id )
			);
			++$changed;
		}

		return $changed;
	}

	/**
	 * Upgrade to version 2.0.9 — refresh-token rotation grace window.
	 *
	 * Adds `rotated_at` (when a refresh exchange retired this row) and
	 * `rotated_to_id` (the row that replaced it) to the OAuth tokens table, so a
	 * client that repeats a refresh with the refresh token it just used (lost
	 * response, retry, two workers) gets the same new pair back for a short
	 * time instead of being logged out. See OAuth_Server::exchange_refresh_token().
	 *
	 * Idempotent: a column that already exists is not added again.
	 *
	 * @return void
	 */
	private static function upgrade_to_2_0_9() {
		global $wpdb;

		$table = $wpdb->prefix . 'goldtwmcp_oauth_tokens';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Schema upgrade; table name from $wpdb->prefix, fragments are constants.
		$columns = $wpdb->get_col( 'SHOW COLUMNS FROM `' . esc_sql( $table ) . '`' );
		if ( ! is_array( $columns ) || empty( $columns ) ) {
			// Table missing (fresh install runs create_tables, which has the columns).
			self::set_version( '2.0.9' );
			return;
		}
		$additions = array(
			'rotated_at'    => 'ADD COLUMN rotated_at DATETIME DEFAULT NULL AFTER revoked_at',
			'rotated_to_id' => 'ADD COLUMN rotated_to_id BIGINT(20) UNSIGNED DEFAULT NULL AFTER rotated_at',
		);
		foreach ( $additions as $column => $fragment ) {
			if ( ! in_array( $column, $columns, true ) ) {
				$wpdb->query( 'ALTER TABLE `' . esc_sql( $table ) . '` ' . $fragment );
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		self::set_version( '2.0.9' );
	}

	/**
	 * Upgrade to version 2.0.8 — every built-in AI client may request the
	 * full scope set.
	 *
	 * Until now only goldnat-master could request delete / manage_users /
	 * admin; the other eight built-in clients (claude-ai, chatgpt, gemini,
	 * grok, copilot, deepseek, perplexity, meta-ai) were limited to
	 * read/write. Which AI product connects makes no difference: what a token
	 * receives is capped by the WordPress user's own capabilities
	 * (Scopes::filter_for_user() at grant time, re-checked per tool call).
	 *
	 * Each built-in client row gets the union of its current allowed_scopes
	 * and FULL_SCOPES (nothing is removed). Admin-created custom clients are
	 * not touched. Existing tokens keep the scopes they were issued with —
	 * users re-authorize to receive new scopes.
	 *
	 * Idempotent: rows that already hold every scope are skipped.
	 *
	 * @return void
	 */
	private static function upgrade_to_2_0_8() {
		global $wpdb;

		$clients_table = $wpdb->prefix . 'goldtwmcp_oauth_clients';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results( "SELECT id, client_id, allowed_scopes FROM {$clients_table}", ARRAY_A );

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				if ( ! in_array( (string) $row['client_id'], self::BUILTIN_CLIENT_IDS, true ) ) {
					continue;
				}
				$allowed = json_decode( (string) $row['allowed_scopes'], true );
				$allowed = is_array( $allowed ) ? array_map( 'strval', $allowed ) : array();
				$merged  = array_values( array_unique( array_merge( $allowed, self::FULL_SCOPES ) ) );
				if ( count( $merged ) === count( array_unique( $allowed ) ) ) {
					continue;
				}
				$wpdb->update(
					$clients_table,
					array( 'allowed_scopes' => wp_json_encode( $merged ) ),
					array( 'id' => (int) $row['id'] ),
					array( '%s' ),
					array( '%d' )
				);
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		self::set_version( '2.0.8' );
	}

	/**
	 * Upgrade to version 2.0.7 — grant the `admin` scope to full-access clients.
	 *
	 * Pro and add-on tools (createUser, updateUser, updateSiteSettings,
	 * WooCommerce updateStoreSettings, ...) declare required_scope 'admin',
	 * but no client was ever allowed to request it, so those tools could not
	 * be called. Every client whose allowed_scopes already include the full
	 * set (identified by 'manage_users' — today the built-in goldnat-master
	 * client) gets 'admin' appended. Clients limited to read/write are left
	 * unchanged.
	 *
	 * Existing access/refresh tokens are NOT touched: they keep the scopes they
	 * were issued with. Users must re-authorize to receive `admin`, and only
	 * users holding the admin capability ever receive it.
	 *
	 * Idempotent: rows that already contain 'admin' are skipped.
	 *
	 * @return void
	 */
	private static function upgrade_to_2_0_7() {
		global $wpdb;

		$clients_table = $wpdb->prefix . 'goldtwmcp_oauth_clients';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results( "SELECT id, allowed_scopes FROM {$clients_table}", ARRAY_A );

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$allowed = json_decode( (string) $row['allowed_scopes'], true );
				if ( ! is_array( $allowed ) || ! in_array( 'manage_users', $allowed, true ) || in_array( 'admin', $allowed, true ) ) {
					continue;
				}
				$allowed[] = 'admin';
				$wpdb->update(
					$clients_table,
					array( 'allowed_scopes' => wp_json_encode( array_values( $allowed ) ) ),
					array( 'id' => (int) $row['id'] ),
					array( '%s' ),
					array( '%d' )
				);
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		self::set_version( '2.0.7' );
	}

	/**
	 * Upgrade to version 2.0.6 — drop the "Master" suffix from the OAuth
	 * client display name.
	 *
	 * 2.0.4 renamed the display name from 'WebMCP Master' to 'Goldnat Master'
	 * to mirror the client_id. 2.0.5 then renamed the client_id itself
	 * (webmcp-master → goldnat-master), which made the trailing 'Master' in
	 * the display name redundant with the identifier. This migration strips
	 * it so the consent screen simply reads 'Goldnat' — matching the label
	 * used elsewhere in the plugin (get_agent_clients()).
	 *
	 * Idempotent: the WHERE clause matches only rows still holding the
	 * interim display name, so re-running or running on a site an admin
	 * already renamed manually is a no-op.
	 *
	 * @return void
	 */
	private static function upgrade_to_2_0_6() {
		global $wpdb;

		$clients_table = $wpdb->prefix . 'goldtwmcp_oauth_clients';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->update(
			$clients_table,
			array( 'client_name' => 'Goldnat' ),
			array(
				'client_id'   => 'goldnat-master',
				'client_name' => 'Goldnat Master',
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		self::set_version( '2.0.6' );
	}

	/**
	 * Upgrade to version 2.0.5 — rename OAuth client_id webmcp-master to goldnat-master.
	 *
	 * The 2.0.4 migration renamed the display name only. This one renames the
	 * identifier itself so the plugin exposes no "webmcp" string to AI agents,
	 * neither in the manifest nor in the OAuth authorize/token flows.
	 *
	 * Data touched:
	 *   1. oauth_clients               — the 'webmcp-master' row becomes 'goldnat-master'.
	 *   2. oauth_tokens                — every issued/refreshed token that referenced
	 *                                    the old client_id is re-pointed at the new one.
	 *   3. aiconnect_token_registry    — same re-point in the audit registry.
	 *
	 * Ordering matters. We insert the new 'goldnat-master' row BEFORE moving
	 * tokens so bearer-auth requests in flight always find a valid client.
	 * The old 'webmcp-master' row is deleted LAST, only after every token has
	 * been migrated away from it.
	 *
	 *   1. INSERT-IF-MISSING new client 'goldnat-master' (uses existing row's
	 *      data if the 2.0.4 migration already renamed the display name).
	 *   2. UPDATE oauth_tokens SET client_id='goldnat-master' WHERE
	 *      client_id='webmcp-master'.
	 *   3. UPDATE aiconnect_token_registry SET client_id='goldnat-master'
	 *      WHERE client_id='webmcp-master'.
	 *   4. DELETE FROM oauth_clients WHERE client_id='webmcp-master'.
	 *
	 * User impact: existing agents keep working — their tokens continue to
	 * validate because the client they reference (now 'goldnat-master')
	 * exists. Only agents that hard-coded the legacy client_id in NEW
	 * authorize requests get 'invalid_client' — they need to reconnect
	 * using 'goldnat-master'. Per the release note this is accepted
	 * behaviour; the alternative (permanent alias) leaks the legacy
	 * identifier forever.
	 *
	 * Idempotent:
	 *   - Step 1 no-ops when 'goldnat-master' already exists.
	 *   - Step 2/3 no-op when no rows still reference 'webmcp-master'.
	 *   - Step 4 no-ops when 'webmcp-master' row is gone.
	 * Re-running the migration on a fully-migrated site is safe.
	 *
	 * @return void
	 */
	private static function upgrade_to_2_0_5() {
		global $wpdb;

		$clients_table  = $wpdb->prefix . 'goldtwmcp_oauth_clients';
		$tokens_table   = $wpdb->prefix . 'goldtwmcp_oauth_tokens';
		$registry_table = $wpdb->prefix . 'aiconnect_token_registry';

		// Step 1: ensure 'goldnat-master' exists in oauth_clients.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$new_exists = $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM {$clients_table} WHERE client_id = %s", 'goldnat-master' )
		);

		if ( ! $new_exists ) {
			$old = $wpdb->get_row(
				$wpdb->prepare( "SELECT * FROM {$clients_table} WHERE client_id = %s", 'webmcp-master' ),
				ARRAY_A
			);

			if ( $old ) {
				// Reuse the existing row's config (scopes, redirect_uris, etc.),
				// just rebrand the identifier and display name. The display
				// name landed on 'Goldnat' — the trailing 'Master' from the
				// interim rebrand is intentionally dropped here; 2.0.6 will
				// also strip it from sites that already migrated via 2.0.5.
				unset( $old['id'] );
				$old['client_id']   = 'goldnat-master';
				$old['client_name'] = 'Goldnat';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- One-time migration.
				$wpdb->insert( $clients_table, $old );
			} else {
				// Neither identifier present — seed a fresh master client.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- One-time migration.
				$wpdb->insert(
					$clients_table,
					array(
						'client_id'      => 'goldnat-master',
						'client_name'    => 'Goldnat',
						'client_type'    => 'public',
						'redirect_uris'  => wp_json_encode( array( 'urn:ietf:wg:oauth:2.0:oob' ) ),
						'allowed_scopes' => wp_json_encode( array( 'read', 'write', 'delete', 'manage_users', 'admin' ) ),
					)
				);
			}
		}

		// Step 2: migrate access + refresh tokens.
		$wpdb->update(
			$tokens_table,
			array( 'client_id' => 'goldnat-master' ),
			array( 'client_id' => 'webmcp-master' )
		);

		// Step 3: migrate audit registry.
		$wpdb->update(
			$registry_table,
			array( 'client_id' => 'goldnat-master' ),
			array( 'client_id' => 'webmcp-master' )
		);

		// Step 4: remove the legacy client row (now orphaned — every token
		// that referenced it has been repointed above).
		$wpdb->delete(
			$clients_table,
			array( 'client_id' => 'webmcp-master' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		self::set_version( '2.0.5' );
	}

	/**
	 * Upgrade to version 2.0.4 — rebrand OAuth client display name.
	 *
	 * The 'webmcp-master' OAuth client was seeded (in 1.4.0 and again in
	 * insert_default_clients()) with client_name 'WebMCP Master'. That name
	 * is shown on the consent screen every time a user authorises this
	 * client, so it needed to move to the current 'Goldnat AI Connect /
	 * Servio Protocol' branding.
	 *
	 * The client_id itself stays 'webmcp-master' — it's referenced by
	 * existing OAuth authorization codes, access tokens, and refresh
	 * tokens, so renaming it would invalidate every active integration.
	 * Only the human-readable display name changes.
	 *
	 * Idempotent: the WHERE clause matches only rows still holding the
	 * legacy display name, so re-running the migration (or running it on
	 * a site an admin already patched by hand) is a no-op.
	 *
	 * @return void
	 */
	private static function upgrade_to_2_0_4() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time OAuth client rename on upgrade.
		$wpdb->update(
			"{$wpdb->prefix}goldtwmcp_oauth_clients",
			array( 'client_name' => 'Goldnat Master' ),
			array(
				'client_id'   => 'webmcp-master',
				'client_name' => 'WebMCP Master',
			)
		);

		self::set_version( '2.0.4' );
	}

	/**
	 * Upgrade to version 1.4.0 - Seed the master default OAuth client.
	 *
	 * Historical: this used to seed client_id 'webmcp-master' with client_name
	 * 'WebMCP Master'. Sites that arrived at this upgrade path AFTER the
	 * rebrand pipeline (2.0.4 renamed the display name, 2.0.5 renamed the
	 * client_id itself, 2.0.6 dropped the interim 'Master' suffix) get the
	 * current identifier directly: 'goldnat-master' with display name
	 * 'Goldnat'.
	 *
	 * Idempotent: only inserts when neither identifier is present, so sites
	 * that already have either 'goldnat-master' (post-migration) or
	 * 'webmcp-master' (pre-migration) are not touched. The 2.0.5 + 2.0.6
	 * migrations consolidate them regardless.
	 *
	 * @return void
	 */
	private static function upgrade_to_1_4_0() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- OAuth setup, runs once on upgrade.
		$exists = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}goldtwmcp_oauth_clients WHERE client_id IN ( %s, %s )",
				'goldnat-master',
				'webmcp-master'
			)
		);

		if ( ! $exists ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- OAuth setup, inserting master client.
			$wpdb->insert(
				"{$wpdb->prefix}goldtwmcp_oauth_clients",
				array(
					'client_id'      => 'goldnat-master',
					'client_name'    => 'Goldnat',
					'client_type'    => 'public',
					'redirect_uris'  => wp_json_encode( array( 'urn:ietf:wg:oauth:2.0:oob' ) ),
					'allowed_scopes' => wp_json_encode( array( 'read', 'write', 'delete', 'manage_users', 'admin' ) ),
				)
			);
		}

		self::set_version( '1.4.0' );
	}

	/**
	 * Upgrade to version 1.3.0 - Add token registry sidecar table.
	 *
	 * Idempotent: uses dbDelta + IF NOT EXISTS so it is safe to run when an
	 * earlier partial install already created the table.
	 *
	 * @return void
	 */
	private static function upgrade_to_1_3_0() {
		global $wpdb;
		$charset_collate = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$sql_token_registry = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}aiconnect_token_registry (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            token_prefix VARCHAR(16) NOT NULL,
            user_id BIGINT(20) UNSIGNED NOT NULL,
            client_id VARCHAR(80) NOT NULL,
            scope VARCHAR(255) NOT NULL,
            issued_at BIGINT(20) UNSIGNED NOT NULL,
            expires_at BIGINT(20) UNSIGNED NOT NULL,
            last_used_at BIGINT(20) UNSIGNED DEFAULT NULL,
            revoked_at BIGINT(20) UNSIGNED DEFAULT NULL,
            revoked_by BIGINT(20) UNSIGNED DEFAULT NULL,
            source ENUM('generator','oauth','refresh') NOT NULL DEFAULT 'oauth',
            ip_address VARCHAR(45) DEFAULT NULL,
            PRIMARY KEY (id),
            KEY token_prefix (token_prefix),
            KEY user_id (user_id),
            KEY revoked_at (revoked_at)
        ) $charset_collate;";

		dbDelta( $sql_token_registry );

		self::ensure_token_registry_columns();

		self::set_version( '1.3.0' );
	}

	/**
	 * ALTER missing columns into the token registry table.
	 *
	 * Defensive: handles the case where a prior partial install created the
	 * table with a subset of the columns. dbDelta should normally cover this
	 * but the ENUM column in particular can be missed across MySQL/MariaDB
	 * variants, so we double-check explicitly.
	 *
	 * @return void
	 */
	private static function ensure_token_registry_columns() {
		global $wpdb;
		$table = $wpdb->prefix . 'aiconnect_token_registry';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name from $wpdb->prefix; schema introspection.
		$columns = $wpdb->get_results( 'SHOW COLUMNS FROM `' . esc_sql( $table ) . '`', ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table built from $wpdb->prefix only.
		if ( ! is_array( $columns ) ) {
			return;
		}

		$names = array();
		foreach ( $columns as $col ) {
			if ( isset( $col['Field'] ) ) {
				$names[ $col['Field'] ] = true;
			}
		}

		$additions = array(
			'token_prefix' => 'ADD COLUMN token_prefix VARCHAR(16) NOT NULL AFTER id',
			'user_id'      => 'ADD COLUMN user_id BIGINT(20) UNSIGNED NOT NULL AFTER token_prefix',
			'client_id'    => 'ADD COLUMN client_id VARCHAR(80) NOT NULL AFTER user_id',
			'scope'        => 'ADD COLUMN scope VARCHAR(255) NOT NULL AFTER client_id',
			'issued_at'    => 'ADD COLUMN issued_at BIGINT(20) UNSIGNED NOT NULL AFTER scope',
			'expires_at'   => 'ADD COLUMN expires_at BIGINT(20) UNSIGNED NOT NULL AFTER issued_at',
			'last_used_at' => 'ADD COLUMN last_used_at BIGINT(20) UNSIGNED DEFAULT NULL AFTER expires_at',
			'revoked_at'   => 'ADD COLUMN revoked_at BIGINT(20) UNSIGNED DEFAULT NULL AFTER last_used_at',
			'revoked_by'   => 'ADD COLUMN revoked_by BIGINT(20) UNSIGNED DEFAULT NULL AFTER revoked_at',
			'source'       => "ADD COLUMN source ENUM('generator','oauth','refresh') NOT NULL DEFAULT 'oauth' AFTER revoked_by",
			'ip_address'   => 'ADD COLUMN ip_address VARCHAR(45) DEFAULT NULL AFTER source',
		);

		foreach ( $additions as $column => $sql_fragment ) {
			if ( ! isset( $names[ $column ] ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Schema repair; fragment is a constant whitelist value.
				$wpdb->query( 'ALTER TABLE `' . esc_sql( $table ) . '` ' . $sql_fragment ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table from $wpdb->prefix; $sql_fragment is a whitelisted constant string.
			}
		}
	}

	/**
	 * Upgrade to version 1.1.0 - Add refresh token support
	 */
	private static function upgrade_to_1_1_0() {
		global $wpdb;

		// Check if columns already exist.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Schema upgrade check
		$columns = $wpdb->get_results( "SHOW COLUMNS FROM {$wpdb->prefix}goldtwmcp_oauth_tokens LIKE 'refresh_token'" );

		if ( empty( $columns ) ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query(
				"ALTER TABLE {$wpdb->prefix}goldtwmcp_oauth_tokens
				ADD COLUMN refresh_token VARCHAR(255) DEFAULT NULL AFTER token,
				ADD COLUMN refresh_token_expires_at DATETIME DEFAULT NULL AFTER expires_at,
				ADD UNIQUE KEY refresh_token (refresh_token)"
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		}

		self::set_version( '1.1.0' );
	}

	/**
	 * Upgrade to version 1.2.0 - Add popular AI clients
	 */
	private static function upgrade_to_1_2_0() {
		global $wpdb;

		$new_clients = array(
			array(
				'client_id'      => 'grok',
				'client_name'    => 'Grok (xAI)',
				'client_type'    => 'public',
				'redirect_uris'  => wp_json_encode( array( 'urn:ietf:wg:oauth:2.0:oob' ) ),
				'allowed_scopes' => wp_json_encode( array( 'read', 'write' ) ),
			),
			array(
				'client_id'      => 'perplexity',
				'client_name'    => 'Perplexity AI',
				'client_type'    => 'public',
				'redirect_uris'  => wp_json_encode( array( 'urn:ietf:wg:oauth:2.0:oob' ) ),
				'allowed_scopes' => wp_json_encode( array( 'read', 'write' ) ),
			),
			array(
				'client_id'      => 'copilot',
				'client_name'    => 'Microsoft Copilot',
				'client_type'    => 'public',
				'redirect_uris'  => wp_json_encode( array( 'urn:ietf:wg:oauth:2.0:oob' ) ),
				'allowed_scopes' => wp_json_encode( array( 'read', 'write' ) ),
			),
			array(
				'client_id'      => 'meta-ai',
				'client_name'    => 'Meta AI (Facebook)',
				'client_type'    => 'public',
				'redirect_uris'  => wp_json_encode( array( 'urn:ietf:wg:oauth:2.0:oob' ) ),
				'allowed_scopes' => wp_json_encode( array( 'read', 'write' ) ),
			),
			array(
				'client_id'      => 'deepseek',
				'client_name'    => 'DeepSeek AI',
				'client_type'    => 'public',
				'redirect_uris'  => wp_json_encode( array( 'urn:ietf:wg:oauth:2.0:oob' ) ),
				'allowed_scopes' => wp_json_encode( array( 'read', 'write' ) ),
			),
		);

		foreach ( $new_clients as $client ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- OAuth setup, runs once on upgrade, no caching needed
			$exists = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM {$wpdb->prefix}goldtwmcp_oauth_clients WHERE client_id = %s",
					$client['client_id']
				)
			);

			if ( ! $exists ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- OAuth setup, inserting new AI clients
				$wpdb->insert(
					"{$wpdb->prefix}goldtwmcp_oauth_clients",
					$client
				);
			}
		}

		self::set_version( '1.2.0' );
	}

	/**
	 * Insert default OAuth clients (Claude, ChatGPT, etc.)
	 */
	private static function insert_default_clients() {
		global $wpdb;

		$clients = array(
			array(
				'client_id'      => 'goldnat-master',
				'client_name'    => 'Goldnat',
				'client_type'    => 'public',
				'redirect_uris'  => wp_json_encode( array( 'urn:ietf:wg:oauth:2.0:oob' ) ),
				'allowed_scopes' => wp_json_encode( self::FULL_SCOPES ),
			),
			array(
				'client_id'      => 'claude-ai',
				'client_name'    => 'Claude AI (Anthropic)',
				'client_type'    => 'public',
				'redirect_uris'  => wp_json_encode( array( 'urn:ietf:wg:oauth:2.0:oob' ) ),
				'allowed_scopes' => wp_json_encode( self::FULL_SCOPES ),
			),
			array(
				'client_id'      => 'chatgpt',
				'client_name'    => 'ChatGPT (OpenAI)',
				'client_type'    => 'public',
				'redirect_uris'  => wp_json_encode( array( 'urn:ietf:wg:oauth:2.0:oob' ) ),
				'allowed_scopes' => wp_json_encode( self::FULL_SCOPES ),
			),
			array(
				'client_id'      => 'gemini',
				'client_name'    => 'Gemini (Google)',
				'client_type'    => 'public',
				'redirect_uris'  => wp_json_encode( array( 'urn:ietf:wg:oauth:2.0:oob' ) ),
				'allowed_scopes' => wp_json_encode( self::FULL_SCOPES ),
			),
			array(
				'client_id'      => 'grok',
				'client_name'    => 'Grok (xAI)',
				'client_type'    => 'public',
				'redirect_uris'  => wp_json_encode( array( 'urn:ietf:wg:oauth:2.0:oob' ) ),
				'allowed_scopes' => wp_json_encode( self::FULL_SCOPES ),
			),
			array(
				'client_id'      => 'perplexity',
				'client_name'    => 'Perplexity AI',
				'client_type'    => 'public',
				'redirect_uris'  => wp_json_encode( array( 'urn:ietf:wg:oauth:2.0:oob' ) ),
				'allowed_scopes' => wp_json_encode( self::FULL_SCOPES ),
			),
			array(
				'client_id'      => 'copilot',
				'client_name'    => 'Microsoft Copilot',
				'client_type'    => 'public',
				'redirect_uris'  => wp_json_encode( array( 'urn:ietf:wg:oauth:2.0:oob' ) ),
				'allowed_scopes' => wp_json_encode( self::FULL_SCOPES ),
			),
			array(
				'client_id'      => 'meta-ai',
				'client_name'    => 'Meta AI (Facebook)',
				'client_type'    => 'public',
				'redirect_uris'  => wp_json_encode( array( 'urn:ietf:wg:oauth:2.0:oob' ) ),
				'allowed_scopes' => wp_json_encode( self::FULL_SCOPES ),
			),
			array(
				'client_id'      => 'deepseek',
				'client_name'    => 'DeepSeek AI',
				'client_type'    => 'public',
				'redirect_uris'  => wp_json_encode( array( 'urn:ietf:wg:oauth:2.0:oob' ) ),
				'allowed_scopes' => wp_json_encode( self::FULL_SCOPES ),
			),
		);

		foreach ( $clients as $client ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- OAuth setup, runs once on activation, no caching needed
			$exists = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM {$wpdb->prefix}goldtwmcp_oauth_clients WHERE client_id = %s",
					$client['client_id']
				)
			);

			if ( ! $exists ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- OAuth setup, inserting default clients
				$wpdb->insert(
					"{$wpdb->prefix}goldtwmcp_oauth_clients",
					$client
				);
			}
		}
	}

	/**
	 * Upgrade to version 2.0.0 — add forensic columns to token registry.
	 *
	 * Adds last_used_ip, last_used_ua, and refresh_expires_at.
	 * Idempotent: uses SHOW COLUMNS check before each ALTER.
	 *
	 * @return void
	 */
	private static function upgrade_to_2_0_0() {
		global $wpdb;
		$table = $wpdb->prefix . 'aiconnect_token_registry';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name from $wpdb->prefix; schema introspection.
		$columns = $wpdb->get_results( 'SHOW COLUMNS FROM `' . esc_sql( $table ) . '`', ARRAY_A );
		if ( ! is_array( $columns ) ) {
			self::set_version( '2.0.0' );
			return;
		}

		$names = array();
		foreach ( $columns as $col ) {
			if ( isset( $col['Field'] ) ) {
				$names[ $col['Field'] ] = true;
			}
		}

		$new_columns = array(
			'last_used_ip'       => 'ADD COLUMN last_used_ip VARCHAR(45) NULL AFTER last_used_at',
			'last_used_ua'       => 'ADD COLUMN last_used_ua VARCHAR(255) NULL AFTER last_used_ip',
			'refresh_expires_at' => 'ADD COLUMN refresh_expires_at BIGINT(20) UNSIGNED NULL AFTER expires_at',
		);

		foreach ( $new_columns as $column => $sql_fragment ) {
			if ( ! isset( $names[ $column ] ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Schema upgrade; fragment is a whitelisted constant string.
				$wpdb->query( 'ALTER TABLE `' . esc_sql( $table ) . '` ' . $sql_fragment );
			}
		}

		// Add last_used_at index if it doesn't exist.
		$indexes = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			'SHOW INDEX FROM `' . esc_sql( $table ) . '` WHERE Key_name = \'last_used_at\'',
			ARRAY_A
		);
		if ( empty( $indexes ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->query( 'ALTER TABLE `' . esc_sql( $table ) . '` ADD INDEX last_used_at (last_used_at)' );
		}

		self::set_version( '2.0.0' );
	}

	/**
	 * Upgrade to version 2.0.1 — backfill refresh_expires_at from oauth_tokens.
	 *
	 * Joins the registry against oauth_tokens on token prefix to populate
	 * refresh_expires_at where it is currently NULL.
	 * Idempotent: WHERE clause limits to NULL rows only.
	 *
	 * @return void
	 */
	private static function upgrade_to_2_0_1() {
		global $wpdb;

		$registry   = $wpdb->prefix . 'aiconnect_token_registry';
		$oauth_toks = $wpdb->prefix . 'goldtwmcp_oauth_tokens';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query(
			"UPDATE `{$registry}` r
			 INNER JOIN `{$oauth_toks}` t ON LEFT(t.token, 16) = r.token_prefix
			 SET r.refresh_expires_at = UNIX_TIMESTAMP(t.refresh_token_expires_at)
			 WHERE r.refresh_expires_at IS NULL
			   AND t.refresh_token_expires_at IS NOT NULL"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		self::set_version( '2.0.1' );
	}

	/**
	 * Upgrade to version 2.0.2 — backfill registry rows for pre-existing oauth tokens.
	 *
	 * Any oauth_token that has no corresponding registry row (e.g. issued before
	 * the registry existed) gets a synthetic row so it appears in the UI.
	 * Idempotent: uses LEFT JOIN / IS NULL to find missing rows only.
	 *
	 * @return void
	 */
	private static function upgrade_to_2_0_2() {
		global $wpdb;

		$registry   = $wpdb->prefix . 'aiconnect_token_registry';
		$oauth_toks = $wpdb->prefix . 'goldtwmcp_oauth_tokens';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query(
			"INSERT INTO `{$registry}` (token_prefix, user_id, client_id, scope, issued_at, expires_at, refresh_expires_at, source, revoked_at, revoked_by)
			 SELECT
			   LEFT(t.token, 16),
			   t.user_id,
			   t.client_id,
			   '',
			   UNIX_TIMESTAMP(t.created_at),
			   UNIX_TIMESTAMP(t.expires_at),
			   UNIX_TIMESTAMP(t.refresh_token_expires_at),
			   'oauth',
			   CASE WHEN t.revoked_at IS NOT NULL THEN UNIX_TIMESTAMP(t.revoked_at) ELSE NULL END,
			   CASE WHEN t.revoked_at IS NOT NULL THEN 0 ELSE NULL END
			 FROM `{$oauth_toks}` t
			 LEFT JOIN `{$registry}` r ON LEFT(t.token, 16) = r.token_prefix
			 WHERE r.id IS NULL
			   AND UNIX_TIMESTAMP(t.created_at) > 0"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		self::set_version( '2.0.2' );
	}

	/**
	 * Upgrade to version 2.0.3 — auto-revoke legacy backfilled tokens.
	 *
	 * Tokens inserted by 2.0.2 (never used, no IP signature) are considered
	 * forgotten/leaked and are revoked as a security baseline. The cascade into
	 * oauth_tokens is handled by the registry revoke path.
	 *
	 * Identification of backfilled rows:
	 *   revoked_at IS NULL AND last_used_at IS NULL AND last_used_ip IS NULL
	 *   AND last_used_ua IS NULL AND source = 'oauth' AND revoked_by IS NULL
	 *   AND ip_address IS NULL
	 *
	 * Idempotent: only touches rows matching the backfill signature.
	 *
	 * @return void
	 */
	private static function upgrade_to_2_0_3() {
		global $wpdb;

		$registry   = $wpdb->prefix . 'aiconnect_token_registry';
		$oauth_toks = $wpdb->prefix . 'goldtwmcp_oauth_tokens';
		$now        = time();
		$now_mysql  = gmdate( 'Y-m-d H:i:s', $now );

		// Collect prefixes of legacy rows so we can cascade into oauth_tokens.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$prefixes = $wpdb->get_col(
			"SELECT token_prefix FROM `{$registry}`
			 WHERE revoked_at IS NULL
			   AND last_used_at IS NULL
			   AND last_used_ip IS NULL
			   AND last_used_ua IS NULL
			   AND ip_address IS NULL
			   AND source = 'oauth'"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( ! empty( $prefixes ) ) {
			// Revoke in registry.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE `{$registry}`
					 SET revoked_at = %d, revoked_by = 0
					 WHERE revoked_at IS NULL
					   AND last_used_at IS NULL
					   AND last_used_ip IS NULL
					   AND last_used_ua IS NULL
					   AND ip_address IS NULL
					   AND source = 'oauth'",
					$now
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			// Cascade into oauth_tokens.
			$safe_prefixes = array_filter(
				$prefixes,
				function ( $p ) {
					return is_string( $p ) && strlen( $p ) >= 4 && strlen( $p ) <= 32;
				}
			);

			if ( ! empty( $safe_prefixes ) ) {
				$placeholders = implode( ', ', array_fill( 0, count( $safe_prefixes ), '%s' ) );
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE `{$oauth_toks}`
						 SET revoked_at = %s
						 WHERE revoked_at IS NULL
						   AND LEFT(token, 16) IN ({$placeholders})",
						array_merge( array( $now_mysql ), $safe_prefixes )
					)
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			}
		}

		self::set_version( '2.0.3' );
	}

	/**
	 * Drop all OAuth tables
	 */
	public static function drop_tables() {
		global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- OAuth cleanup on uninstall
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}aiconnect_token_registry" );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- OAuth cleanup on uninstall
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}goldtwmcp_oauth_tokens" );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- OAuth cleanup on uninstall
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}goldtwmcp_oauth_codes" );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- OAuth cleanup on uninstall
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}goldtwmcp_oauth_clients" );

		delete_option( 'goldtwmcp_oauth_db_version' );
	}

	/**
	 * Clean expired codes and tokens
	 */
	public static function cleanup() {
		global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- OAuth cleanup cron job
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->prefix}goldtwmcp_oauth_codes 
             WHERE expires_at < %s",
				current_time( 'mysql' )
			)
		);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- OAuth cleanup cron job
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->prefix}goldtwmcp_oauth_tokens 
             WHERE expires_at < %s AND revoked_at IS NULL",
				current_time( 'mysql' )
			)
		);
	}
}
