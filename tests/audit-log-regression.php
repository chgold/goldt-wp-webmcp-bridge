<?php
/**
 * Action audit log + undo (1.4.0, servio-audit-v1) — unit + integration on a live site.
 *
 *   sudo -u wordpress-dev wp eval-file wp-content/plugins/goldt-webmcp-bridge/tests/audit-log-regression.php
 *
 * Needs Goldnat AI Connect Pro active (the content tools that are undone). Creates its own
 * users / posts / terms and removes them again. Never acts as user 1. No e-mail leaves the
 * site (pre_wp_mail short-circuits every message while the test runs).
 *
 * @package GoldtWebMCP
 */

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.NamingConventions.PrefixAllGlobals, WordPress.PHP.DevelopmentFunctions, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- CLI test script (runs inside wp eval-file).
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
use GoldtWebMCP\Core\Audit_Log;
use GoldtWebMCP\Core\Undo_Registry;
use GoldtWebMCP\Core\Confirmation;
use GoldtWebMCP\Admin\Audit_Admin_Pages;

if ( ! class_exists( Audit_Log::class ) || ! function_exists( 'goldtwmcp_tool_gateway' ) ) {
	echo "SKIP Goldnat AI Connect 1.4.0 is not active\n";
	return;
}
require_once ABSPATH . 'wp-admin/includes/user.php';
add_filter( 'pre_wp_mail', '__return_false' );

global $wpdb;
$gw    = goldtwmcp_tool_gateway();
$table = Audit_Log::table();
$fail  = 0;
$pass  = 0;
$users = array();
$posts = array();
$terms = array();
$check = static function ( $ok, $label ) use ( &$fail, &$pass ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	$ok ? ++$pass : ++$fail;
};
$user  = static function ( $role ) use ( &$users ) {
	$login = 'qa_audit_' . $role . '_' . wp_generate_password( 6, false, false );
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
$call  = static function ( $uid, $tool, array $args = array() ) use ( $gw ) {
	$r = $gw->call_as( $uid, $tool, $args, array( 'caller' => 'qa-audit', 'rate_bucket' => 'qa-audit-' . wp_generate_password( 6, false, false ) ) );
	Audit_Log::flush();
	return $r;
};
$row   = static function ( $audit_id ) {
	Audit_Log::flush();
	return Audit_Log::get( (string) $audit_id );
};
$as    = static function ( $uid, callable $fn ) {
	$prev = get_current_user_id();
	wp_set_current_user( $uid );
	try {
		return $fn();
	} finally {
		wp_set_current_user( $prev );
	}
};
$has_pro = isset( $gw->list_tools()['wordpress.updatePost'] );

try {
	$check( Audit_Log::installed() && $wpdb->get_var( "SHOW TABLES LIKE '{$table}'" ) === $table, 'schema: table installed at ' . Audit_Log::DB_VERSION );
	$check( 90 === Audit_Log::retention_days() || (int) get_option( Audit_Log::OPT_RETENTION ) === Audit_Log::retention_days(), 'settings: retention default 90 (or the admin value)' );
	$check( isset( $gw->list_tools()['wordpress.undoAction'] ) && isset( $gw->list_tools()['wordpress.listActionLog'] ), 'tools: wordpress.undoAction + wordpress.listActionLog registered' );
	$manifest = \GoldtWebMCP_Plugin::instance()->get_manifest_instance()->generate();
	$check( isset( $manifest['audit']['version'] ) && 'servio-audit-v1' === $manifest['audit']['version'] && ! isset( $manifest['capabilities']['audit_log'] ), 'manifest: top-level audit block (capabilities unchanged)' );

	// ── redaction (unit) ──
	$s = Audit_Log::summarize(
		array(
			'password'     => 'hunter2',
			'api_key'      => 'k-123',
			'email'        => 'john.doe@example.com',
			'note'         => 'call me at +972 54-123-4567, token Bearer abc.def.ghi, key wpc_ABCDEFGH12345678',
			'content'      => str_repeat( 'א', 500 ),
			'nested'       => array( 'client_secret' => 's3cr3t' ),
		),
		Audit_Log::ARGS_MAX_BYTES
	);
	$check( false === strpos( $s, 'hunter2' ) && false === strpos( $s, 'k-123' ) && false === strpos( $s, 's3cr3t' ), 'redaction: secret keys never stored' );
	$check( false === strpos( $s, 'john.doe@' ) && false !== strpos( $s, 'j***@example.com' ), 'redaction: e-mail masked' );
	$check( false === strpos( $s, '123-4567' ) && false === strpos( $s, 'abc.def.ghi' ) && false === strpos( $s, 'ABCDEFGH12345678' ), 'redaction: phone, bearer token and token prefix masked in free text' );
	$check( false !== strpos( $s, '(500 chars)' ) && strlen( $s ) <= Audit_Log::ARGS_MAX_BYTES && false !== json_decode( '"' . 'x' . '"' ), 'redaction: long text cut, summary within 2 KB' );
	$big = Audit_Log::summarize( array( 'x' => str_repeat( 'שלום ', 2000 ), 'y' => str_repeat( 'b', 3000 ) ), 300 );
	$check( strlen( $big ) <= 300 && mb_check_encoding( $big, 'UTF-8' ), 'redaction: byte cut lands on a UTF-8 boundary' );
	$check( "'=SUM(A1)" === Audit_Admin_Pages::csv_cell( '=SUM(A1)' ) && "'@x" === Audit_Admin_Pages::csv_cell( '@x' ) && 'abc' === Audit_Admin_Pages::csv_cell( 'abc' ), 'CSV: formula cells prefixed' );

	$editor  = $user( 'editor' );
	$editor2 = $user( 'editor' );
	$author  = $user( 'author' );
	$sub     = $user( 'subscriber' );
	$admin   = $user( 'administrator' );

	// ── denied (gateway layer) ──
	$r = $call( $sub, 'wordpress.updatePost', array( 'post_id' => 1, 'title' => 'x' ) );
	$d = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE user_id = %d ORDER BY log_id DESC LIMIT 1", $sub ), ARRAY_A );
	$check( empty( $r['success'] ) && $d && 'denied' === $d['outcome'] && 'scope' === $d['denied_layer'] && 'wordpress.updatePost' === $d['tool'] && 'inprocess' === $d['channel'] && 'qa-audit' === $d['caller'], 'denied: refused call logged (outcome denied, layer scope, channel + caller)' );

	// ── read call logged ──
	$r = $call( $editor, 'wordpress.getCurrentUser' );
	$check( ! empty( $r['success'] ) && ! empty( $r['audit_id'] ) && ( $x = $row( $r['audit_id'] ) ) && 'read' === $x['access'] && 'none' === $x['undo_state'], 'read: success logged, access=read, undo none, audit_id in the gateway result' );

	if ( ! $has_pro ) {
		echo "SKIP Pro not active — undo integration tests skipped\n";
	} else {
		// ── create → undo (trash) ──
		$r   = $call( $editor, 'wordpress.createPost', array( 'title' => 'QA audit create', 'content' => 'hello', 'status' => 'draft' ) );
		$cid = (int) ( $r['result']['id'] ?? 0 );
		$posts[] = $cid;
		$x   = $row( $r['audit_id'] ?? '' );
		$check( $cid > 0 && $x && 'success' === $x['outcome'] && 'available' === $x['undo_state'] && 'post' === $x['target_type'] && (string) $cid === $x['target_id'] && '' !== $x['after_hash'], 'create: row success, undo available, target post, fingerprint stored' );
		$check( Undo_Registry::is_destructive( $x ), 'create: reverse is destructive (needs confirmation on the agent path)' );

		// agent path: undoAction of a destructive reverse → 202
		$u = $call( $editor, 'wordpress.undoAction', array( 'audit_id' => $x['audit_id'] ) );
		$check( 202 === (int) ( $u['status'] ?? 0 ) && 'confirmation' === ( $u['denied_layer'] ?? '' ), 'undoAction: destructive reverse answers 202 (user confirms)' );
		$pend = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE user_id = %d AND tool = 'wordpress.undoAction' ORDER BY log_id DESC LIMIT 1", $editor ), ARRAY_A );
		$check( $pend && 'pending_confirmation' === $pend['outcome'] && '' !== $pend['confirmation_id'], 'undoAction 202: logged pending_confirmation with confirmation_id' );
		// the user confirms on the confirm page → executed once, logged via=confirmed
		$conf = $as(
			$editor,
			static function () use ( $pend ) {
				return Confirmation::confirm( $pend['confirmation_id'] );
			}
		);
		Audit_Log::flush();
		$exec = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE confirmation_id = %s AND outcome = 'success' ORDER BY log_id DESC LIMIT 1", $pend['confirmation_id'] ), ARRAY_A );
		$check( ! empty( $conf['ok'] ) && 'trash' === get_post_status( $cid ), 'confirmed undo: the new post is in the trash (wp_trash_post)' );
		$check( $exec && 'confirmed' === $exec['via'] && 'confirm' === $exec['channel'] && $x['audit_id'] === $exec['undo_of'], 'confirmed undo: row via=confirmed, channel=confirm, undo_of = the create' );
		$x2 = $row( $x['audit_id'] );
		$check( 'undone' === $x2['undo_state'] && (int) $x2['undone_by'] === $editor && $exec['audit_id'] === $x2['undo_audit_id'], 'confirmed undo: original row undone, undone_by, link to the undo row' );
		$again = $as( $editor, static fn() => Undo_Registry::undo( $x['audit_id'] ) );
		$check( is_wp_error( $again ) && 'undo_not_available' === $again->get_error_code(), 'undo twice: refused (already undone)' );

		// ── update → undo restores previous values ──
		$pid     = wp_insert_post(
			array(
				'post_title'   => 'QA audit original',
				'post_content' => 'original body',
				'post_status'  => 'draft',
				'post_author'  => $editor,
			)
		);
		$posts[] = $pid;
		$r       = $call( $editor, 'wordpress.updatePost', array( 'post_id' => $pid, 'title' => 'QA audit changed', 'content' => 'changed body' ) );
		$x       = $row( $r['audit_id'] ?? '' );
		$before  = $x ? json_decode( (string) $x['before_data'], true ) : null;
		$check( $x && 'available' === $x['undo_state'] && is_array( $before ) && 'QA audit original' === $before['post_title'], 'update: snapshot of the previous values captured before the write' );
		$check( ! Undo_Registry::is_destructive( $x ), 'update: reverse is not destructive' );
		// another member cannot see / undo it
		$other = $as( $author, static fn() => Undo_Registry::undo( $x['audit_id'] ) );
		$check( is_wp_error( $other ) && 'not_found' === $other->get_error_code() && 'QA audit changed' === get_post( $pid )->post_title, 'permission: another member gets not_found, nothing changed' );
		// agent path, non-destructive: runs directly
		$u  = $call( $editor, 'wordpress.undoAction', array( 'audit_id' => $x['audit_id'] ) );
		$pp = get_post( $pid );
		$check( ! empty( $u['success'] ) && 'QA audit original' === $pp->post_title && 'original body' === $pp->post_content, 'undoAction (non-destructive): previous title + content restored via wp_update_post' );
		$ux = $row( $u['audit_id'] ?? '' );
		$check( $ux && $x['audit_id'] === $ux['undo_of'] && 'undone' === $row( $x['audit_id'] )['undo_state'] && $ux['audit_id'] === $row( $x['audit_id'] )['undo_audit_id'], 'undoAction: its row links undo_of, the original points back' );

		// ── conflict: someone edits after the AI ──
		$r = $call( $editor, 'wordpress.updatePost', array( 'post_id' => $pid, 'title' => 'QA audit AI title' ) );
		$x = $row( $r['audit_id'] ?? '' );
		wp_update_post(
			array(
				'ID'         => $pid,
				'post_title' => 'QA audit human title',
			)
		);
		$c = $as( $editor, static fn() => Undo_Registry::undo( $x['audit_id'] ) );
		$check( is_wp_error( $c ) && 'undo_conflict' === $c->get_error_code() && 'changed_since' === ( $c->get_error_data()['reason'] ?? '' ) && 'QA audit human title' === get_post( $pid )->post_title, 'conflict: later human edit → 409 undo_conflict, nothing overwritten' );
		$u = $call( $editor, 'wordpress.undoAction', array( 'audit_id' => $x['audit_id'], 'force' => true ) );
		$check( 202 === (int) ( $u['status'] ?? 0 ) && 'QA audit human title' === get_post( $pid )->post_title, 'conflict: force via the agent needs the user\'s confirmation (202)' );
		$f = $as( $editor, static fn() => Undo_Registry::undo( $x['audit_id'], array( 'force' => true, 'channel' => 'ui' ) ) );
		$check( is_array( $f ) && ! empty( $f['forced'] ) && 'QA audit original' === get_post( $pid )->post_title, 'conflict: explicit force from the screen restores (after the warning)' );

		// ── later actions on the same item: undo the newest first ──
		$r1 = $call( $editor, 'wordpress.updatePost', array( 'post_id' => $pid, 'title' => 'QA step 1' ) );
		$r2 = $call( $editor, 'wordpress.updatePost', array( 'post_id' => $pid, 'title' => 'QA step 2' ) );
		$c  = $as( $editor, static fn() => Undo_Registry::undo( $r1['audit_id'] ) );
		$check( is_wp_error( $c ) && 'later_actions' === ( $c->get_error_data()['reason'] ?? '' ) && in_array( $r2['audit_id'], (array) $c->get_error_data()['later_ids'], true ), 'conflict: older action with a later undoable one → later_actions + ids' );
		$ok2 = $as( $editor, static fn() => Undo_Registry::undo( $r2['audit_id'] ) );
		$ok1 = $as( $editor, static fn() => Undo_Registry::undo( $r1['audit_id'] ) );
		$check( is_array( $ok2 ) && is_array( $ok1 ) && 'QA audit original' === get_post( $pid )->post_title, 'undo newest then older: back to the original title' );

		// ── native permission: a member who lost the right cannot undo ──
		$apid    = wp_insert_post(
			array(
				'post_title'  => 'QA author post',
				'post_status' => 'draft',
				'post_author' => $author,
			)
		);
		$posts[] = $apid;
		$r       = $call( $author, 'wordpress.updatePost', array( 'post_id' => $apid, 'title' => 'QA author changed' ) );
		$au      = get_userdata( $author );
		$au->set_role( 'subscriber' );
		$p = $as( $author, static fn() => Undo_Registry::undo( $r['audit_id'] ) );
		$check( is_wp_error( $p ) && 'forbidden' === $p->get_error_code() && 'QA author changed' === get_post( $apid )->post_title, 'permission: own row but native edit_post lost → forbidden, nothing changed' );
		$a = $as( $admin, static fn() => Undo_Registry::undo( $r['audit_id'] ) );
		$check( is_array( $a ) && 'QA author post' === get_post( $apid )->post_title && (int) $row( $r['audit_id'] )['undone_by'] === $admin, 'permission: an administrator (not user 1) may undo any row' );

		// ── trash → undo restores the previous status ──
		$tpid    = wp_insert_post(
			array(
				'post_title'  => 'QA trash me',
				'post_status' => 'pending',
				'post_author' => $editor,
			)
		);
		$posts[] = $tpid;
		$r       = $call( $editor, 'wordpress.trashPost', array( 'id' => $tpid ) );
		$x       = $row( $r['audit_id'] ?? '' );
		$u       = $as( $editor, static fn() => Undo_Registry::undo( $x['audit_id'] ) );
		$check( 'trash' !== get_post_status( $tpid ) && 'pending' === get_post_status( $tpid ) && is_array( $u ), 'trash: undo takes it out of the trash with its previous status (pending)' );

		// ── term create → undo deletes the term ──
		$r = $call( $editor, 'wordpress.createTag', array( 'name' => 'qa-audit-tag-' . wp_generate_password( 5, false, false ) ) );
		$x = $row( $r['audit_id'] ?? '' );
		$tid = (int) ( $x['target_id'] ?? 0 );
		$terms[] = $tid;
		$u = $as( $editor, static fn() => Undo_Registry::undo( $x['audit_id'] ) );
		$check( $tid > 0 && is_array( $u ) && ! get_term( $tid ), 'term: undo of createTag deletes the new tag (wp_delete_term)' );

		// ── error outcome ──
		$r = $call( $editor, 'wordpress.updatePost', array( 'post_id' => 99999999, 'title' => 'x' ) );
		$x = $row( $r['audit_id'] ?? '' );
		$check( $x && 'error' === $x['outcome'] && 'none' === $x['undo_state'], 'error: failed call logged as error, nothing to undo' );

		// ── pending confirmation of a gated content tool ──
		$gp      = wp_insert_post(
			array(
				'post_title'  => 'QA gated page',
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_author' => $editor,
			)
		);
		$posts[] = $gp;
		$r       = $call( $editor, 'wordpress.deletePage', array( 'id' => $gp ) );
		$x       = $row( $r['audit_id'] ?? '' );
		$check( 202 === (int) ( $r['status'] ?? 0 ) && $x && 'pending_confirmation' === $x['outcome'] && 0 === strpos( (string) $x['confirmation_id'], 'conf_' ) && get_post( $gp ), 'confirmation: 202 logged with confirmation_id, nothing deleted' );

		// ── listActionLog: own rows only ──
		$l    = $call( $editor2, 'wordpress.listActionLog', array( 'limit' => 50 ) );
		$mine = $call( $editor, 'wordpress.listActionLog', array( 'limit' => 50, 'undoable_only' => false ) );
		$ids  = wp_list_pluck( (array) ( $mine['result']['actions'] ?? array() ), 'audit_id' );
		$leak = false;
		foreach ( (array) ( $l['result']['actions'] ?? array() ) as $a1 ) {
			$leak = $leak || in_array( $a1['audit_id'], $ids, true );
		}
		$first = $mine['result']['actions'][0] ?? array();
		$check( ! empty( $mine['success'] ) && count( $ids ) > 5 && ! $leak && ! isset( $first['ip_address'] ) && ! isset( $first['before_data'] ), 'listActionLog: own rows only, no IP, no snapshot' );
	}

	// ── retention + undo window ──
	$old  = Audit_Log::base_row(
		array(
			'audit_id'        => Audit_Log::new_id(),
			'tool'            => 'qa.old',
			'module'          => 'qa',
			'access'          => 'write',
			'user_id'         => $editor,
			'channel'         => 'rest',
			'client_id'       => 'qa',
			'runtime'         => '',
			'caller'          => '',
			'confirmation_id' => '',
			'via'             => '',
			'grant_id'        => 0,
			'undo_of'         => '',
		),
		'success',
		200,
		'',
		''
	);
	$mid                = $old;
	$old['log_date']    = time() - ( Audit_Log::retention_days() + 2 ) * DAY_IN_SECONDS;
	$mid['audit_id']    = Audit_Log::new_id();
	$mid['log_date']    = time() - ( Audit_Log::undo_days() + 2 ) * DAY_IN_SECONDS;
	$mid['undo_state']  = 'available';
	$mid['before_data'] = '{"x":1}';
	Audit_Log::insert_now( $old );
	Audit_Log::insert_now( $mid );
	$c = Audit_Log::cleanup();
	$m = Audit_Log::get( $mid['audit_id'] );
	$check( null === Audit_Log::get( $old['audit_id'] ) && $c['deleted'] >= 1, 'retention: rows older than the retention are deleted' );
	$check( $m && 'expired' === $m['undo_state'] && null === $m['before_data'], 'undo window: expired rows lose their snapshot' );

	// ── GDPR: deleting the user deletes the rows ──
	$n_before = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE user_id = %d", $editor ) );
	wp_delete_user( $editor );
	$users    = array_diff( $users, array( $editor ) );
	$n_after  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE user_id = %d", $editor ) );
	$check( $n_before > 0 && 0 === $n_after, 'GDPR: deleting the account deletes its rows (' . $n_before . ' → 0)' );
	$check( isset( apply_filters( 'wp_privacy_personal_data_erasers', array() )['goldtwmcp-audit'] ) && isset( apply_filters( 'wp_privacy_personal_data_exporters', array() )['goldtwmcp-audit'] ), 'GDPR: personal-data exporter + eraser registered' );
} catch ( \Throwable $e ) {
	$check( false, 'exception: ' . $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() );
} finally {
	foreach ( $posts as $p ) {
		if ( $p ) {
			wp_delete_post( (int) $p, true );
		}
	}
	foreach ( $terms as $t ) {
		if ( $t && get_term( $t ) ) {
			wp_delete_term( $t, 'post_tag' );
		}
	}
	foreach ( $users as $u ) {
		$wpdb->delete( $table, array( 'user_id' => (int) $u ) );
		wp_delete_user( (int) $u );
	}
	$wpdb->query( "DELETE FROM {$table} WHERE tool = 'qa.old'" );
	remove_filter( 'pre_wp_mail', '__return_false' );
}
echo "\n{$pass} passed, {$fail} failed\n";
