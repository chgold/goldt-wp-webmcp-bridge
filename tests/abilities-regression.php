<?php
/**
 * WordPress Abilities bridge (1.4.0) — regression on DEV (WordPress 6.9+).
 *
 * Run: wp-site dev eval-file wp-content/plugins/goldt-webmcp-bridge/tests/abilities-regression.php
 *
 * Creates its own users (never user 1), a tag and a post, and removes them again.
 * No e-mail leaves the site. No secret is printed.
 *
 * Covers: registration count vs the tool registry and the manifest, names / category /
 * annotations / schema, permission denial (subscriber, blocked user, guest, switch off),
 * a read ability that runs, a destructive ability that answers confirmation_required with
 * the confirm URL and does NOT run, the audit row (channel "abilities"), the shared REST
 * rate bucket. Behaviour without the Abilities API: tests/unit/abilities-no-api.php.
 *
 * @package GoldtWebMCP
 */

// phpcs:disable WordPress.WP.CapitalPDangit.MisspelledInText, WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals, WordPress.PHP.DevelopmentFunctions, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- CLI test script (runs inside wp eval-file).
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

use GoldtWebMCP\Core\Abilities_Bridge;
use GoldtWebMCP\Core\Audit_Log;
use GoldtWebMCP\Core\Rate_Limiter;

if ( ! class_exists( Abilities_Bridge::class ) ) {
	echo "SKIP Abilities bridge is not in this build\n";
	return;
}
if ( ! Abilities_Bridge::api_available() ) {
	echo "SKIP this WordPress has no Abilities API\n";
	return;
}
require_once ABSPATH . 'wp-admin/includes/user.php';
add_filter( 'pre_wp_mail', '__return_false' );

global $wpdb;
$fail  = 0;
$pass  = 0;
$users = array();
$check = static function ( $ok, $label ) use ( &$fail, &$pass ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	$ok ? ++$pass : ++$fail;
};
$user  = static function ( $role ) use ( &$users ) {
	$login = 'qa_abil_' . $role . '_' . wp_generate_password( 6, false, false );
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

$plugin = GoldtWebMCP_Plugin::instance();
$tools  = $plugin->get_tools_endpoint()->get_all_tools();
$bridge = $plugin->get_abilities_bridge();
// Read tools only is the default: these checks are about every tool as an Ability, so the
// Abilities of our category are built again in mode "all" — for this process only (a
// pre_option filter; the site's stored setting is not changed). The read-only default itself:
// tests/abilities-guard-regression.php.
if ( method_exists( Abilities_Bridge::class, 'mode' ) ) {
	add_filter(
		'pre_option_' . Abilities_Bridge::OPT_MODE,
		static function () {
			return Abilities_Bridge::MODE_ALL;
		}
	);
	foreach ( wp_get_abilities( array( 'category' => Abilities_Bridge::CATEGORY ) ) as $a ) {
		wp_unregister_ability( $a->get_name() );
	}
	$bridge                         = new Abilities_Bridge( $plugin->get_tools_endpoint(), $plugin->get_tool_gateway(), $plugin->get_manifest_instance() );
	$GLOBALS['wp_current_filter'][] = 'wp_abilities_api_init';
	$bridge->register_abilities();
	array_pop( $GLOBALS['wp_current_filter'] );
}
$tag_id   = 0;
$post_id  = 0;
$previous = get_current_user_id();

try {
	// ---------------------------------------------------------------- registration.
	$abilities = wp_get_abilities( array( 'category' => Abilities_Bridge::CATEGORY ) );
	$check( count( $abilities ) === count( $bridge->tools() ), 'one ability per published tool (' . count( $abilities ) . ' / ' . count( $bridge->tools() ) . ')' );
	$hidden = array_diff( array_keys( $tools ), array_keys( $bridge->tools() ) );
	$leak   = array();
	foreach ( $hidden as $h ) {
		if ( wp_has_ability( Abilities_Bridge::ability_name( $h ) ) ) {
			$leak[] = $h;
		}
	}
	$check( empty( $leak ), 'a tool left out of the manifest (missing dependency) is no ability either (' . count( $hidden ) . ' hidden)' );
	$manifest = $plugin->get_manifest()->get_data();
	$m_tools  = isset( $manifest['tools'] ) && is_array( $manifest['tools'] ) ? $manifest['tools'] : array();
	$m_names  = array();
	foreach ( $m_tools as $k => $t ) {
		$m_names[] = is_array( $t ) && isset( $t['name'] ) ? (string) $t['name'] : (string) $k;
	}
	$check( count( $m_names ) === count( $abilities ), 'ability count equals manifest tool count (' . count( $m_names ) . ')' );
	$missing = array();
	foreach ( $m_names as $n ) {
		if ( ! wp_has_ability( Abilities_Bridge::ability_name( $n ) ) ) {
			$missing[] = $n;
		}
	}
	$check( empty( $missing ), 'every manifest tool is an ability' . ( $missing ? ' (missing: ' . implode( ', ', array_slice( $missing, 0, 5 ) ) . ')' : '' ) );
	$check( count( $bridge->registered() ) === count( $abilities ), 'bridge map matches the registry' );
	$check( wp_has_ability_category( 'goldnat' ), 'category goldnat registered' );
	$check( 'goldnat/wordpress-get-post' === Abilities_Bridge::ability_name( 'wordpress.getPost' ) && 'goldnat/wordpress-admin-list-plugins' === Abilities_Bridge::ability_name( 'wordpress_admin.listPlugins' ), 'ability names: namespace goldnat, kebab-case' );

	$read = wp_get_ability( 'goldnat/wordpress-get-post' );
	$ann  = $read ? $read->get_meta_item( 'annotations' ) : array();
	$check( $read && true === $ann['readonly'] && false === $ann['destructive'] && true === $ann['idempotent'], 'read tool: readonly + idempotent, not destructive' );
	$check( $read && true === $read->get_meta_item( 'show_in_rest' ) && true === ( $read->get_meta_item( 'mcp' )['public'] ?? null ), 'exposed to REST + MCP (exposure only)' );
	$schema = $read ? $read->get_input_schema() : array();
	$check( 'object' === ( $schema['type'] ?? '' ) && isset( $schema['properties'] ) && array( 'identifier' ) === ( $schema['required'] ?? null ), 'input schema derived from the tool schema' );

	$del = wp_get_ability( 'goldnat/wordpress-delete-tag' );
	if ( $del ) {
		$dann = $del->get_meta_item( 'annotations' );
		$check( false === $dann['readonly'] && true === $dann['destructive'], 'gated tool: destructive' );
		$dschema = $del->get_input_schema();
		$check( isset( $dschema['properties']['confirmation_id'] ) && ! isset( $dschema['properties']['confirm'] ), 'gated tool: confirmation_id argument, no agent confirm flag' );
		$check( 'required' === ( $del->get_meta_item( 'goldnat' )['confirmation'] ?? '' ), 'gated tool: meta.goldnat.confirmation = required' );
	} else {
		echo "SKIP wordpress.deleteTag is not registered (no Pro on this site)\n";
	}

	// Every schema passes the WordPress validator on an empty call or names the missing field.
	$bad = array();
	foreach ( $abilities as $a ) {
		$s = $a->get_input_schema();
		$r = rest_validate_value_from_schema( $s['default'] ?? array(), $s, 'input' );
		if ( is_wp_error( $r ) && empty( $s['required'] ) ) {
			$bad[] = $a->get_name() . ': ' . $r->get_error_message();
		}
	}
	$check( empty( $bad ), 'every input schema accepts an empty call when nothing is required' . ( $bad ? ' — ' . implode( ' | ', array_slice( $bad, 0, 3 ) ) : '' ) );

	// ---------------------------------------------------------------- permissions.
	$sub   = $user( 'subscriber' );
	$admin = $user( 'administrator' );

	wp_set_current_user( 0 );
	$check( true !== $read->check_permissions( array( 'identifier' => 1 ) ), 'guest: denied' );

	wp_set_current_user( $sub );
	$create = wp_get_ability( 'goldnat/wordpress-create-post' );
	if ( $create ) {
		$p = $create->check_permissions( array( 'title' => 'x' ) );
		$check( true !== $p, 'subscriber: write ability denied (' . ( is_wp_error( $p ) ? $p->get_error_message() : 'false' ) . ')' );
		$r = $create->execute( array( 'title' => 'qa abilities must not exist' ) );
		$check( is_wp_error( $r ), 'subscriber: execute of a write ability refused' );
		$check( 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title = %s", 'qa abilities must not exist' ) ), 'subscriber: nothing created' );
	} else {
		echo "SKIP wordpress.createPost is not registered\n";
	}
	$check( true === $read->check_permissions( array( 'identifier' => 1 ) ), 'subscriber: read ability allowed (read scope)' );

	update_option( 'goldtwmcp_blacklisted_users', array_merge( (array) get_option( 'goldtwmcp_blacklisted_users', array() ), array( $sub ) ) );
	$check( true !== $read->check_permissions( array( 'identifier' => 1 ) ), 'blocked user: denied' );
	update_option( 'goldtwmcp_blacklisted_users', array_values( array_diff( (array) get_option( 'goldtwmcp_blacklisted_users', array() ), array( $sub ) ) ) );

	update_option( Abilities_Bridge::OPT_ENABLED, '0' );
	$check( true !== $read->check_permissions( array( 'identifier' => 1 ) ), 'switch off: an already registered ability is refused' );
	update_option( Abilities_Bridge::OPT_ENABLED, '1' );

	// ---------------------------------------------------------------- read runs + audit + rate.
	wp_set_current_user( $admin );
	$post_id   = wp_insert_post(
		array(
			'post_title'  => 'QA abilities read ' . wp_generate_password( 6, false, false ),
			'post_status' => 'publish',
			'post_author' => $admin,
		)
	);
	$limiter   = new Rate_Limiter();
	$before    = $limiter->get_remaining_requests( 'user_' . $admin );
	$reads_opt = get_option( Audit_Log::OPT_LOG_READS, null );
	update_option( Audit_Log::OPT_LOG_READS, '1' );
	$got   = $read->execute( array( 'identifier' => (int) $post_id ) );
	$after = $limiter->get_remaining_requests( 'user_' . $admin );
	$check( is_array( $got ) && false !== strpos( wp_json_encode( $got ), 'QA abilities read' ), 'read ability runs and returns the post' );
	$check( (int) $after['remaining_per_minute'] === (int) $before['remaining_per_minute'] - 1, 'counted in the user\'s REST rate bucket (user_{id})' );
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Audit_Log::table() . ' WHERE user_id = %d AND tool = %s ORDER BY log_id DESC LIMIT 1', $admin, 'wordpress.getPost' ), ARRAY_A );
	$check( $row && 'abilities' === $row['channel'] && 'wp-abilities' === $row['caller'], 'audit row: channel abilities, caller wp-abilities' );

	// ---------------------------------------------------------------- destructive = confirmation.
	if ( $del ) {
		$term   = wp_insert_term( 'qa-abilities-tag-' . wp_generate_password( 6, false, false ), 'post_tag' );
		$tag_id = is_wp_error( $term ) ? 0 : (int) $term['term_id'];
		$res    = $del->execute( array( 'term_id' => $tag_id ) );
		$check( is_wp_error( $res ) && 'confirmation_required' === $res->get_error_code(), 'destructive ability answers confirmation_required' );
		$data = is_wp_error( $res ) ? (array) $res->get_error_data() : array();
		$url  = (string) ( $data['confirmation']['confirm_url'] ?? '' );
		$check( '' !== $url && 0 === strpos( $url, admin_url() ) && false !== strpos( $res->get_error_message(), $url ), 'confirm URL on this site, in the message and the data' );
		$check( 202 === (int) ( $data['status'] ?? 0 ), 'status 202' );
		clean_term_cache( $tag_id, 'post_tag' );
		$check( $tag_id > 0 && get_term( $tag_id, 'post_tag' ) instanceof WP_Term, 'tag NOT deleted (nothing ran)' );
		$again = $del->execute( array( 'term_id' => $tag_id ) );
		$check( is_wp_error( $again ) && 'confirmation_required' === $again->get_error_code() && ( $again->get_error_data()['confirmation']['confirmation_id'] ?? '' ) === ( $data['confirmation']['confirmation_id'] ?? 'x' ), 'second call: same pending action, still not run' );
		$forged = $del->execute(
			array(
				'term_id'         => $tag_id,
				'confirmation_id' => (string) ( $data['confirmation']['confirmation_id'] ?? '' ),
			)
		);
		clean_term_cache( $tag_id, 'post_tag' );
		$check( get_term( $tag_id, 'post_tag' ) instanceof WP_Term, 'agent re-sending confirmation_id does not confirm (tag still there)' );
		$arow = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Audit_Log::table() . ' WHERE audit_id = %s', (string) ( $data['audit_id'] ?? '' ) ), ARRAY_A );
		$check( $arow && 'abilities' === $arow['channel'] && 'wordpress.deleteTag' === $arow['tool'], 'audit row of the pending call (channel abilities)' );
		unset( $forged );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}goldtwmcp_pending_actions WHERE user_id = %d", $admin ) );
	}
} catch ( \Throwable $e ) {
	$check( false, 'exception: ' . $e->getMessage() );
} finally {
	wp_set_current_user( $previous );
	update_option( Abilities_Bridge::OPT_ENABLED, '1' );
	if ( isset( $reads_opt ) ) {
		update_option( Audit_Log::OPT_LOG_READS, $reads_opt );
	}
	if ( $tag_id ) {
		wp_delete_term( $tag_id, 'post_tag' );
	}
	if ( $post_id ) {
		wp_delete_post( $post_id, true );
	}
	foreach ( $users as $u ) {
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Audit_Log::table() . ' WHERE user_id = %d', $u ) );
		wp_delete_user( $u );
	}
}
echo "\nAbilities regression: {$pass} passed, {$fail} failed\n";
if ( $fail > 0 ) {
	exit( 1 );
}
