<?php
/**
 * Run the tests of a git worktree of this plugin against a site whose installed copy is another branch:
 * WP-CLI skips the installed copy and this file loads the worktree's copy at the moment WordPress would
 * load plugins.
 *
 * Run: wp --skip-plugins=goldt-webmcp-bridge --require=/path/to/worktree/tests/load-from-worktree.php eval-file /path/to/worktree/tests/sector-content-types.php
 *
 * @package GoldtWebMCP
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- CLI test helper.
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
WP_CLI::add_wp_hook(
	'muplugins_loaded',
	static function () {
		require_once dirname( __DIR__ ) . '/goldt-webmcp-bridge.php';
	},
	1
);
