<?php
/**
 * Undo handlers for tool calls (servio-audit-v1 §7).
 *
 * @package GoldtWebMCP
 */

namespace GoldtWebMCP\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registry of undo handlers (one per full tool name) and the undo itself.
 *
 * A handler (array):
 *   label        string    what the undo does, for people.
 *   capture      callable( array $args, int $user_id ): ?array   read-only snapshot BEFORE the write.
 *   target       callable( array $args, mixed $result, ?array $before ): array{type, id, label}
 *   fingerprint  callable( array $target ): string   state of the fields the tool changes (conflict check).
 *   undo         callable( array $entry ): true|\WP_Error   runs AS the undoing user, through the
 *                function the WordPress screen uses, with its own permission check.
 *   destructive  bool|callable( array $entry ): bool   the reverse removes something → user confirmation.
 *   undoable     callable( array $args, mixed $result, ?array $before ): string   '' or a reason code.
 *   needs_before bool (default true)   a missing snapshot makes the call not undoable.
 *   notes        string[]   side effects that stay (mail_sent, notification_sent …).
 *
 * Add-ons register with the filter goldtwmcp_undo_handlers, with register(), or with an
 * 'undo' key in register_tool() (+ 'not_undoable' => code for tools that cannot be undone).
 *
 * @since 1.4.0
 */
class Undo_Registry {

	/**
	 * Handlers registered with register().
	 *
	 * @var array<string,array>
	 */
	private static $handlers = array();

	/**
	 * Were the built-in WordPress handlers registered?
	 *
	 * @var bool
	 */
	private static $builtins = false;

	/**
	 * Resolved handlers (filter applied once per request).
	 *
	 * @var array<string,array>|null
	 */
	private static $resolved = null;

	/**
	 * Register a handler.
	 *
	 * @param string $tool    Full tool name.
	 * @param array  $handler Handler.
	 * @return void
	 */
	public static function register( $tool, array $handler ) {
		self::$handlers[ (string) $tool ] = $handler;
		self::$resolved                   = null;
	}

	/**
	 * Handler of a tool, or null.
	 *
	 * @param string $tool Full tool name.
	 * @return array|null
	 */
	public static function get( $tool ) {
		if ( ! self::$builtins ) {
			self::$builtins = true;
			if ( class_exists( WP_Undo_Handlers::class ) ) {
				WP_Undo_Handlers::register();
			}
		}
		if ( null === self::$resolved ) {
			/**
			 * Undo handlers by full tool name.
			 *
			 * @since 1.4.0
			 * @param array<string,array> $handlers Handlers.
			 */
			self::$resolved = (array) apply_filters( 'goldtwmcp_undo_handlers', self::$handlers );
		}
		$h = self::$resolved[ (string) $tool ] ?? null;
		if ( ! $h ) {
			$def = self::tool_definition( (string) $tool );
			$h   = is_array( $def['undo'] ?? null ) ? $def['undo'] : null;
		}
		return ( is_array( $h ) && isset( $h['undo'] ) && is_callable( $h['undo'] ) ) ? $h : null;
	}

	/**
	 * Does the tool have an undo handler?
	 *
	 * @param string $tool Full tool name.
	 * @return bool
	 */
	public static function has( $tool ) {
		return null !== self::get( $tool );
	}

	/**
	 * Forget the resolved handlers (tests).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$resolved = null;
	}

	/**
	 * Tool definition from the modules (for the 'undo' / 'not_undoable' keys).
	 *
	 * @param string $tool Full tool name.
	 * @return array|null
	 */
	private static function tool_definition( $tool ) {
		$plugin = class_exists( '\GoldtWebMCP_Plugin' ) ? \GoldtWebMCP_Plugin::instance() : null;
		$ep     = $plugin ? $plugin->get_tools_endpoint() : null;
		$def    = $ep ? $ep->resolve_tool( $tool ) : null;
		if ( ! $def ) {
			return null;
		}
		$tools = $def['module']->get_tools();
		return $tools[ $def['method'] ] ?? null;
	}

	/**
	 * Why a successful call cannot be undone ('' = it can).
	 *
	 * @param array      $h      Handler.
	 * @param array      $args   Arguments.
	 * @param mixed      $result Result.
	 * @param array|null $before Snapshot.
	 * @return string
	 */
	public static function why_not( array $h, array $args, $result, $before ) {
		if ( isset( $h['undoable'] ) && is_callable( $h['undoable'] ) ) {
			$why = (string) call_user_func( $h['undoable'], $args, $result, $before );
			if ( '' !== $why ) {
				return $why;
			}
		}
		if ( ( $h['needs_before'] ?? true ) && null === $before ) {
			return 'no_snapshot';
		}
		return '';
	}

	/**
	 * Fingerprint of a target now ('' when the handler has none or the object is gone).
	 *
	 * @param array $h      Handler.
	 * @param array $target Target.
	 * @return string
	 */
	public static function fingerprint( array $h, array $target ) {
		if ( empty( $target ) || ! isset( $h['fingerprint'] ) || ! is_callable( $h['fingerprint'] ) ) {
			return '';
		}
		try {
			$fp = call_user_func( $h['fingerprint'], $target );
		} catch ( \Throwable $e ) {
			return '';
		}
		return null === $fp || false === $fp ? '' : hash( 'sha256', (string) $fp );
	}

	/**
	 * Reason code for a write tool without a handler.
	 *
	 * @param string $tool     Full tool name.
	 * @param string $risk     Confirmation risk (financial / destructive / '').
	 * @param string $declared Declared not_undoable code.
	 * @return string
	 */
	public static function default_reason( $tool, $risk, $declared = '' ) {
		if ( '' !== (string) $declared ) {
			return substr( sanitize_key( (string) $declared ), 0, 60 );
		}
		if ( 'financial' === $risk ) {
			return 'financial';
		}
		$name = (string) substr( (string) strrchr( '.' . $tool, '.' ), 1 );
		if ( preg_match( '/^(send|email|mail|notify|invite)/i', $name ) ) {
			return 'mail_sent';
		}
		if ( preg_match( '/^(refund|charge|capture|pay)/i', $name ) ) {
			return 'financial';
		}
		if ( preg_match( '/^(delete|purge|empty|remove)/i', $name ) ) {
			return 'permanent_delete';
		}
		if ( preg_match( '/(User|Users|Role|Password)$/', $name ) ) {
			return 'user_account';
		}
		if ( preg_match( '/(Settings|Options|Option)$/', $name ) ) {
			return 'settings';
		}
		if ( preg_match( '/^(translate|fetch|import|sync)/i', $name ) ) {
			return 'external_call';
		}
		return 'no_handler';
	}

	/**
	 * Plain-language text of a reason code.
	 *
	 * @param string $code Code.
	 * @return string
	 */
	public static function reason_text( $code ) {
		$t = array(
			'mail_sent'         => __( 'An e-mail or message already reached people.', 'goldt-webmcp-bridge' ),
			'notification_sent' => __( 'Notifications were already delivered.', 'goldt-webmcp-bridge' ),
			'financial'         => __( 'Payments and refunds are undone with the shop\'s own refund or cancel flow.', 'goldt-webmcp-bridge' ),
			'external_call'     => __( 'An outside service was called.', 'goldt-webmcp-bridge' ),
			'permanent_delete'  => __( 'It was deleted for good (not moved to the trash).', 'goldt-webmcp-bridge' ),
			'user_account'      => __( 'Changes to user accounts are not undone automatically.', 'goldt-webmcp-bridge' ),
			'settings'          => __( 'Site settings are restored by hand — the previous values are in the details.', 'goldt-webmcp-bridge' ),
			'no_handler'        => __( 'The plugin that owns this action does not support undo yet.', 'goldt-webmcp-bridge' ),
			'no_snapshot'       => __( 'The previous state could not be saved before the change.', 'goldt-webmcp-bridge' ),
			'undo_off'          => __( 'Undo is switched off on this site.', 'goldt-webmcp-bridge' ),
			'nothing_changed'   => __( 'Nothing was changed.', 'goldt-webmcp-bridge' ),
		);
		return $t[ $code ] ?? __( 'This action cannot be undone.', 'goldt-webmcp-bridge' );
	}

	/**
	 * Plain-language text of a side-effect note.
	 *
	 * @param string $note Note code.
	 * @return string
	 */
	public static function note_text( $note ) {
		$t = array(
			'mail_sent'         => __( 'E-mails that were already sent are not recalled.', 'goldt-webmcp-bridge' ),
			'notification_sent' => __( 'Notifications that were already delivered are not recalled.', 'goldt-webmcp-bridge' ),
			'published'         => __( 'It was public for a while — readers, feeds and caches may have seen it.', 'goldt-webmcp-bridge' ),
			'term_removed'      => __( 'The category or tag is deleted (terms have no trash).', 'goldt-webmcp-bridge' ),
		);
		return $t[ $note ] ?? (string) $note;
	}

	/**
	 * Is the reverse of this row destructive (needs the user's confirmation on the agent path)?
	 *
	 * @param array $row Audit row.
	 * @return bool
	 */
	public static function is_destructive( array $row ) {
		$h = self::get( (string) $row['tool'] );
		if ( ! $h ) {
			return false;
		}
		$d = $h['destructive'] ?? false;
		return is_callable( $d ) ? (bool) call_user_func( $d, $row ) : (bool) $d;
	}

	/**
	 * Can the current user undo this row? Checks ownership and state only — the native
	 * permission is checked by the handler when it runs.
	 *
	 * @param array $row Audit row.
	 * @return true|\WP_Error
	 */
	public static function check( array $row ) {
		$uid = (int) \get_current_user_id();
		if ( $uid <= 0 ) {
			return new \WP_Error( 'forbidden', __( 'Sign in to undo an action.', 'goldt-webmcp-bridge' ), array( 'status' => 403 ) );
		}
		if ( (int) $row['user_id'] !== $uid && ! current_user_can( 'manage_options' ) ) {
			// Another member's row: answer as if it did not exist.
			return new \WP_Error( 'not_found', __( 'No such action in your activity log.', 'goldt-webmcp-bridge' ), array( 'status' => 404 ) );
		}
		if ( '' !== (string) $row['undo_of'] ) {
			return new \WP_Error( 'undo_not_available', __( 'An undo cannot itself be undone.', 'goldt-webmcp-bridge' ), array( 'status' => 409 ) );
		}
		switch ( (string) $row['undo_state'] ) {
			case 'available':
				break;
			case 'undone':
				return new \WP_Error( 'undo_not_available', __( 'This action was already undone.', 'goldt-webmcp-bridge' ), array( 'status' => 409 ) );
			case 'expired':
				return new \WP_Error( 'undo_expired', __( 'The undo window for this action has closed.', 'goldt-webmcp-bridge' ), array( 'status' => 410 ) );
			case 'not_undoable':
				return new \WP_Error(
					'undo_not_available',
					self::reason_text( (string) $row['undo_reason'] ),
					array(
						'status' => 409,
						'reason' => (string) $row['undo_reason'],
					)
				);
			default:
				return new \WP_Error(
					'undo_not_available',
					self::reason_text( 'nothing_changed' ),
					array(
						'status' => 409,
						'reason' => 'nothing_changed',
					)
				);
		}
		$days = Audit_Log::undo_days();
		if ( $days <= 0 || (int) $row['log_date'] < time() - $days * DAY_IN_SECONDS ) {
			return new \WP_Error( 'undo_expired', __( 'The undo window for this action has closed.', 'goldt-webmcp-bridge' ), array( 'status' => 410 ) );
		}
		if ( ! self::get( (string) $row['tool'] ) ) {
			return new \WP_Error(
				'undo_not_available',
				self::reason_text( 'no_handler' ),
				array(
					'status' => 409,
					'reason' => 'no_handler',
				)
			);
		}
		return true;
	}

	/**
	 * Conflict check: the object changed since the call, or later undoable calls on it.
	 *
	 * @param array $row Audit row.
	 * @return null|\WP_Error Null = no conflict.
	 */
	public static function conflict( array $row ) {
		$h      = self::get( (string) $row['tool'] );
		$target = self::target_of( $row );
		global $wpdb;
		$table = Audit_Log::table();
		if ( '' !== $target['type'] ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Bridge's own table.
			$later = $wpdb->get_col( $wpdb->prepare( "SELECT audit_id FROM {$table} WHERE target_type = %s AND target_id = %s AND log_id > %d AND undo_state = 'available' AND undo_of = '' ORDER BY log_id DESC LIMIT 10", $target['type'], $target['id'], (int) $row['log_id'] ) );
			if ( $later ) {
				return new \WP_Error(
					'undo_conflict',
					__( 'Later AI actions changed the same item. Undo the newest one first.', 'goldt-webmcp-bridge' ),
					array(
						'status'    => 409,
						'reason'    => 'later_actions',
						'later_ids' => array_values( $later ),
					)
				);
			}
		}
		if ( '' === (string) $row['after_hash'] ) {
			return null;
		}
		$now = self::fingerprint( $h, $target );
		if ( '' === $now ) {
			return new \WP_Error( 'undo_target_gone', __( 'The item no longer exists.', 'goldt-webmcp-bridge' ), array( 'status' => 410 ) );
		}
		if ( ! hash_equals( (string) $row['after_hash'], $now ) ) {
			return new \WP_Error(
				'undo_conflict',
				__( 'Someone changed this item after the AI did. Undoing now would overwrite that later change.', 'goldt-webmcp-bridge' ),
				array(
					'status' => 409,
					'reason' => 'changed_since',
				)
			);
		}
		return null;
	}

	/**
	 * Target of a row.
	 *
	 * @param array $row Row.
	 * @return array{type: string, id: string, label: string}
	 */
	public static function target_of( array $row ) {
		return array(
			'type'  => (string) $row['target_type'],
			'id'    => (string) $row['target_id'],
			'label' => (string) $row['target_label'],
		);
	}

	/**
	 * Undo one row as the current user.
	 *
	 * @param string $audit_id Audit id.
	 * @param array  $opts     force (bool), channel ('ui' | 'rest' …), undo_audit_id (the row of
	 *                         the undoAction call, when the undo runs as a tool).
	 * @return array|\WP_Error {undone, audit_id, target, notes[]}
	 */
	public static function undo( $audit_id, array $opts = array() ) {
		Audit_Log::flush();
		$row = Audit_Log::get( (string) $audit_id );
		if ( ! $row ) {
			return new \WP_Error( 'not_found', __( 'No such action in your activity log.', 'goldt-webmcp-bridge' ), array( 'status' => 404 ) );
		}
		$ok = self::check( $row );
		if ( \is_wp_error( $ok ) ) {
			return $ok;
		}
		$conflict = self::conflict( $row );
		if ( $conflict && ( 'undo_target_gone' === $conflict->get_error_code() || empty( $opts['force'] ) ) ) {
			return $conflict;
		}
		$h               = self::get( (string) $row['tool'] );
		$entry           = $row;
		$entry['before'] = json_decode( (string) $row['before_data'], true );
		$entry['target'] = self::target_of( $row );
		try {
			$res = call_user_func( $h['undo'], $entry );
		} catch ( \Throwable $e ) {
			$res = new \WP_Error( 'undo_failed', $e->getMessage(), array( 'status' => 500 ) );
		}
		if ( \is_wp_error( $res ) ) {
			return $res;
		}
		if ( false === $res ) {
			return new \WP_Error( 'undo_failed', __( 'The undo did not complete.', 'goldt-webmcp-bridge' ), array( 'status' => 500 ) );
		}

		$undo_id = (string) ( $opts['undo_audit_id'] ?? '' );
		if ( '' === $undo_id ) {
			// From the screen: the undo row is written now so the original can point to it.
			$ctx                 = Confirmation::get_context();
			$f                   = array(
				'audit_id'        => Audit_Log::new_id(),
				'tool'            => (string) $row['tool'],
				'module'          => (string) $row['module'],
				'access'          => 'write',
				'user_id'         => (int) \get_current_user_id(),
				'channel'         => (string) ( $opts['channel'] ?? 'ui' ),
				'client_id'       => '',
				'runtime'         => '',
				'caller'          => 'undo',
				'confirmation_id' => '',
				'via'             => '',
				'grant_id'        => 0,
				'undo_of'         => (string) $row['audit_id'],
			);
			$new                 = Audit_Log::base_row( $f, 'success', 200, '', '' );
			$new['args_summary'] = Audit_Log::summarize(
				array(
					'undo_of' => (string) $row['audit_id'],
					'force'   => ! empty( $opts['force'] ),
				),
				Audit_Log::ARGS_MAX_BYTES
			);
			$new['target_type']  = (string) $row['target_type'];
			$new['target_id']    = (string) $row['target_id'];
			$new['target_label'] = (string) $row['target_label'];
			$undo_id             = Audit_Log::insert_now( $new );
			unset( $ctx );
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bridge's own table (state change of one row).
		$wpdb->update(
			Audit_Log::table(),
			array(
				'undo_state'    => 'undone',
				'undone_date'   => time(),
				'undone_by'     => (int) \get_current_user_id(),
				'undo_audit_id' => $undo_id,
				'before_data'   => null,
			),
			array(
				'audit_id'   => (string) $row['audit_id'],
				'undo_state' => 'available',
			)
		);
		$notes = array_map( array( __CLASS__, 'note_text' ), (array) ( $h['notes'] ?? array() ) );
		/**
		 * Fires after an AI action was undone.
		 *
		 * @since 1.4.0
		 * @param array $row  The original audit row.
		 * @param array $opts Options (force, channel).
		 */
		do_action( 'goldtwmcp_action_undone', $row, $opts );
		return array(
			'undone'        => true,
			'audit_id'      => (string) $row['audit_id'],
			'undo_audit_id' => $undo_id,
			'tool'          => (string) $row['tool'],
			'target'        => array(
				'type'  => (string) $row['target_type'],
				'id'    => (string) $row['target_id'],
				'label' => Audit_Log::visible_label( $row ),
			),
			'forced'        => ! empty( $opts['force'] ) && null !== $conflict,
			'notes'         => array_values( $notes ),
		);
	}

	/**
	 * One plain sentence describing the undo of a row (confirm page, screen).
	 *
	 * @param array $row Row.
	 * @return string
	 */
	public static function describe( array $row ) {
		$h     = self::get( (string) $row['tool'] );
		$label = '' !== (string) $row['target_label'] ? '“' . Audit_Log::visible_label( $row ) . '”' : '#' . $row['target_id'];
		/* translators: 1: what the undo does, 2: item */
		return sprintf( __( 'Undo the AI action on %2$s: %1$s', 'goldt-webmcp-bridge' ), $h ? (string) ( $h['label'] ?? '' ) : '', $label );
	}
}
