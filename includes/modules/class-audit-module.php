<?php
/**
 * Audit log tools: listActionLog + undoAction (servio-audit-v1 §10).
 *
 * @package GoldtWebMCP
 */

namespace GoldtWebMCP\Modules;

use GoldtWebMCP\Core\Audit_Log;
use GoldtWebMCP\Core\Undo_Registry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The agent's view of the activity log of ITS user, and undo of one of those actions.
 *
 * - listActionLog (read): only rows of the calling user — no IP, no snapshot.
 * - undoAction (write): undoes one row of the calling user (an administrator: any row)
 *   through the registered undo handler, which uses the WordPress screen's function and
 *   capability check. A reverse that removes something (create → trash, new term →
 *   delete), or `force` over a later change, answers 202: the USER confirms.
 *
 * @since 1.4.0
 */
class Audit_Module extends Module_Base {

	/**
	 * Module name (tool namespace).
	 *
	 * @var string
	 */
	protected $module_name = 'wordpress'; // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Tool namespace.

	/**
	 * Module version.
	 *
	 * @var string
	 */
	protected $module_version = '1.4.0';

	/**
	 * Register undoAction? Set by the plugin before the module is built: true when another module
	 * (Pro / an add-on) registered a write tool — on a core-only site there is nothing to undo and
	 * the free core stays read-only (SEC-02).
	 *
	 * @var bool
	 */
	public static $offer_undo = true;

	/**
	 * Register the tools.
	 *
	 * @return void
	 */
	protected function register_tools() {
		$this->register_tool(
			'listActionLog',
			array(
				'description'    => 'List what AI agents did on this site on behalf of the signed-in user (newest first): tool, time, result, the item acted on and whether it can be undone. Only the user\'s own actions. Use the audit_id with wordpress.undoAction.',
				'required_scope' => 'read',
				'input_schema'   => array(
					'type'       => 'object',
					'properties' => array(
						'limit'         => array(
							'type'        => 'integer',
							'description' => 'Rows to return (1-50, default 20).',
						),
						'before_id'     => array(
							'type'        => 'integer',
							'description' => 'Paging: the "next_before_id" of the previous answer.',
						),
						'tool'          => array(
							'type'        => 'string',
							'description' => 'Only this tool (full name, e.g. wordpress.updatePost).',
						),
						'outcome'       => array(
							'type'        => 'string',
							'description' => 'Only this result: success, denied, error, pending_confirmation, rejected, replayed.',
						),
						'undoable_only' => array(
							'type'        => 'boolean',
							'description' => 'Only actions that can still be undone.',
						),
					),
				),
			)
		);

		if ( ! self::$offer_undo ) {
			return;
		}
		$this->register_tool(
			'undoAction',
			array(
				'description'    => 'Undo one earlier AI action of the signed-in user, by its audit_id (from wordpress.listActionLog or the X-Servio-Audit-Id response header). Restores the previous values, takes the item out of the trash, or moves an item the AI created to the trash — through the same WordPress functions and permission checks as the admin screens. Refused with undo_conflict when someone changed the item afterwards (force=true then asks the USER to confirm overwriting that change). E-mails, notifications, payments and permanent deletions cannot be undone.',
				'required_scope' => 'write',
				'input_schema'   => array(
					'type'       => 'object',
					'properties' => array(
						'audit_id' => array(
							'type'        => 'string',
							'description' => 'The 26-character audit id of the action to undo.',
						),
						'force'    => array(
							'type'        => 'boolean',
							'description' => 'Undo even though the item changed after the AI action (overwrites that later change). Always needs the user\'s confirmation.',
						),
					),
					'required'   => array( 'audit_id' ),
				),
				'confirmation'   => array(
					'required' => array( __CLASS__, 'undo_needs_confirmation' ),
					'risk'     => 'destructive',
					'summary'  => 'Undo the AI action {audit_id}',
					'preview'  => array( __CLASS__, 'undo_preview' ),
				),
				'not_undoable'   => 'undo_of_undo',
			)
		);
	}

	/**
	 * A destructive reverse, or a forced undo, needs the user's confirmation.
	 *
	 * @param array $args Validated arguments.
	 * @return bool
	 */
	public static function undo_needs_confirmation( array $args ) {
		if ( ! empty( $args['force'] ) && 'false' !== $args['force'] ) {
			return true;
		}
		$row = Audit_Log::get( (string) ( $args['audit_id'] ?? '' ) );
		return $row ? Undo_Registry::is_destructive( $row ) : false;
	}

	/**
	 * Preview for the confirm page: what will be undone (refuses at once when it cannot run).
	 *
	 * @param array $args Validated arguments.
	 * @return array|\WP_Error
	 */
	public static function undo_preview( array $args ) {
		$row = Audit_Log::get( (string) ( $args['audit_id'] ?? '' ) );
		if ( ! $row ) {
			return new \WP_Error( 'not_found', __( 'No such action in your activity log.', 'goldt-webmcp-bridge' ), array( 'status' => 404 ) );
		}
		$ok = Undo_Registry::check( $row );
		if ( \is_wp_error( $ok ) ) {
			return $ok;
		}
		$h        = Undo_Registry::get( (string) $row['tool'] );
		$conflict = Undo_Registry::conflict( $row );
		$forced   = ! empty( $args['force'] ) && 'false' !== $args['force'];
		if ( $conflict && ( ! $forced || 'undo_target_gone' === $conflict->get_error_code() ) ) {
			return $conflict;
		}
		$details = array_map( array( Undo_Registry::class, 'note_text' ), (array) ( $h['notes'] ?? array() ) );
		if ( $conflict ) {
			array_unshift( $details, __( 'The item was changed after the AI action — that later change will be overwritten.', 'goldt-webmcp-bridge' ) );
		}
		return array(
			'summary' => Undo_Registry::describe( $row ),
			'what'    => (string) ( $h['label'] ?? '' ),
			'details' => array_values( $details ),
			'action'  => array(
				'tool' => (string) $row['tool'],
				'date' => wp_date( 'Y-m-d H:i', (int) $row['log_date'] ),
			),
		);
	}

	/**
	 * List the user's own actions.
	 *
	 * @param array $params Parameters.
	 * @return array|\WP_Error
	 */
	public function execute_listActionLog( $params ) {
		$user_id = (int) get_current_user_id();
		if ( $user_id <= 0 ) {
			return new \WP_Error( 'forbidden', 'Sign in to see your AI activity.', array( 'status' => 403 ) );
		}
		Audit_Log::flush();
		$limit   = max( 1, min( 50, (int) ( $params['limit'] ?? 20 ) ) );
		$filters = array(
			'user_id'       => $user_id,
			'tool'          => isset( $params['tool'] ) ? sanitize_text_field( (string) $params['tool'] ) : '',
			'outcome'       => isset( $params['outcome'] ) ? sanitize_key( (string) $params['outcome'] ) : '',
			'undoable_only' => ! empty( $params['undoable_only'] ) && 'false' !== $params['undoable_only'],
			'before_id'     => isset( $params['before_id'] ) ? absint( $params['before_id'] ) : 0,
		);
		$res     = Audit_Log::query( $filters, $limit, 0 );
		$rows    = array_map( array( Audit_Log::class, 'public_row' ), $res['rows'] );
		foreach ( $rows as $i => $r ) {
			if ( 'not_undoable' === $r['undo_state'] ) {
				$rows[ $i ]['undo_note'] = Undo_Registry::reason_text( $r['undo_reason'] );
			}
		}
		$last = end( $res['rows'] );
		return array(
			'actions'          => $rows,
			'count'            => count( $rows ),
			'total'            => (int) $res['total'],
			'next_before_id'   => ( $last && count( $rows ) === $limit ) ? (int) $last['log_id'] : null,
			'retention_days'   => Audit_Log::retention_days(),
			'undo_window_days' => Audit_Log::undo_days(),
		);
	}

	/**
	 * Undo one action.
	 *
	 * @param array $params Parameters.
	 * @return array|\WP_Error
	 */
	public function execute_undoAction( $params ) {
		$audit_id = strtoupper( trim( (string) ( $params['audit_id'] ?? '' ) ) );
		if ( ! preg_match( '/^[0-9A-Z]{26}$/', $audit_id ) ) {
			return new \WP_Error( 'invalid_input', 'audit_id must be the 26-character id of an action.', array( 'status' => 400 ) );
		}
		$force = ! empty( $params['force'] ) && 'false' !== $params['force'];
		if ( $force && ! \GoldtWebMCP\Core\Confirmation::is_confirmed_execution() ) {
			// Overwriting a later change is never the agent's decision alone.
			return new \WP_Error( 'confirmation_required', 'force=true needs the user\'s confirmation.', array( 'status' => 403 ) );
		}
		$self = Audit_Log::current_audit_id();
		Audit_Log::annotate( array( 'undo_of' => $audit_id ) );
		$res = Undo_Registry::undo(
			$audit_id,
			array(
				'force'         => $force,
				'channel'       => 'rest',
				'undo_audit_id' => $self,
			)
		);
		return $res;
	}
}
