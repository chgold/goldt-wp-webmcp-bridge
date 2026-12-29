<?php
/**
 * Action audit log (servio-audit-v1).
 *
 * @package GoldtWebMCP
 */

namespace GoldtWebMCP\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One row per AI tool call — allowed, refused, failed, waiting for the user's
 * confirmation, executed after the confirmation — written from the ONE place every
 * call passes (Module_Base::execute_tool) plus the refusal points before a module
 * is reached (REST endpoint, in-process gateway). Covers core, Pro and every add-on.
 *
 * - Secrets are never stored; personal data is masked (redact()).
 * - Rows are buffered and written with one multi-row INSERT at the end of the request.
 * - Write calls with an undo handler (Undo_Registry) keep a snapshot of what they
 *   changed for the undo window, and a fingerprint of the object right after the
 *   write (conflict detection).
 *
 * Spec: /workspace/.specs/ACTION-AUDIT-LOG-SPEC.md.
 *
 * @since 1.4.0
 */
class Audit_Log {

	const VERSION          = 'servio-audit-v1';
	const DB_VERSION       = '1.0.0';
	const DB_OPTION        = 'goldtwmcp_audit_db_version';
	const OPT_RETENTION    = 'goldtwmcp_audit_retention_days';
	const OPT_UNDO_DAYS    = 'goldtwmcp_audit_undo_days';
	const OPT_LOG_READS    = 'goldtwmcp_audit_log_reads';
	const OPT_IP_MODE      = 'goldtwmcp_audit_ip_mode';
	const CRON_HOOK        = 'goldtwmcp_audit_cleanup';
	const DEFAULT_RETAIN   = 90;
	const DEFAULT_UNDO     = 30;
	const HEADER_AUDIT_ID  = 'X-Servio-Audit-Id';
	const ARGS_MAX_BYTES   = 2048;
	const RESULT_MAX_BYTES = 1024;
	const TEXT_MAX_CHARS   = 200;

	/**
	 * Keys whose values are never stored (case-insensitive, anywhere in the key).
	 */
	const SECRET_KEY_PATTERN = '/(password|passwd|pass_?phrase|secret|token|api[_-]?key|auth|bearer|credential|cookie|session|otp|totp|2fa|^pin$|cvv|cvc|card_?number|iban|private[_-]?key|signature|nonce|code_verifier|grant_code)/i';

	/**
	 * Keys whose values are personal data and are masked.
	 */
	const PII_KEY_PATTERN = '/(e-?mail|phone|mobile|address|birthday|birth_?date|dob|^ip$|ip_address)/i';

	/**
	 * Open frames (a tool call in progress).
	 *
	 * @var array<int,array>
	 */
	private static $stack = array();

	/**
	 * Annotation for the next frame (a confirmed execution started from the confirm page).
	 *
	 * @var array|null
	 */
	private static $next = null;

	/**
	 * Rows waiting for the end of the request.
	 *
	 * @var array<int,array>
	 */
	private static $buffer = array();

	/**
	 * Was the shutdown writer hooked?
	 *
	 * @var bool
	 */
	private static $hooked = false;

	/**
	 * Audit id of the last finished REST call (response header).
	 *
	 * @var string
	 */
	private static $last_audit_id = '';

	/**
	 * Time of the last rate-limit row per user (one per minute at most).
	 *
	 * @var array<int,int>
	 */
	private static $rate_rows = array();

	/**
	 * Audit channel of the transport serving the current call ('' = from the confirmation
	 * context, i.e. rest / inprocess). 1.4.0: 'mcp' while the native MCP endpoint dispatches.
	 *
	 * @var string
	 */
	private static $channel = '';

	/**
	 * Set (or clear with '') the transport channel recorded on the rows of the current call.
	 *
	 * @since 1.4.0
	 * @param string $channel Channel ('' | 'mcp').
	 * @return void
	 */
	public static function set_channel( $channel ) {
		self::$channel = substr( sanitize_key( (string) $channel ), 0, 20 );
	}

	// ------------------------------------------------------------------ setup.

	/**
	 * Hooks (called once from the plugin's run()).
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'goldtwmcp_confirmation_event', array( __CLASS__, 'on_confirmation_event' ), 10, 5 );
		add_action( self::CRON_HOOK, array( __CLASS__, 'cleanup' ) );
		add_action( 'delete_user', array( __CLASS__, 'on_delete_user' ) );
		add_action( 'wpmu_delete_user', array( __CLASS__, 'on_delete_user' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_policy_content' ) );
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( strtotime( 'tomorrow 03:10:00' ), 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'goldtwmcp_audit_log';
	}

	/**
	 * Is the table installed at the current schema version?
	 *
	 * @return bool
	 */
	public static function installed() {
		return self::DB_VERSION === get_option( self::DB_OPTION );
	}

	/**
	 * Create / upgrade the table (dbDelta, idempotent). Runs on activation and on the
	 * first request after an update (plugins_loaded).
	 *
	 * @return void
	 */
	public static function maybe_install() {
		if ( self::installed() ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$cc    = $wpdb->get_charset_collate();
		$table = self::table();
		dbDelta(
			"CREATE TABLE {$table} (
            log_id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            audit_id CHAR(26) NOT NULL,
            log_date INT(10) UNSIGNED NOT NULL,
            user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            username VARCHAR(60) NOT NULL DEFAULT '',
            client_id VARCHAR(80) NOT NULL DEFAULT '',
            runtime VARCHAR(40) NOT NULL DEFAULT '',
            channel VARCHAR(20) NOT NULL DEFAULT '',
            caller VARCHAR(100) NOT NULL DEFAULT '',
            module VARCHAR(60) NOT NULL DEFAULT '',
            tool VARCHAR(191) NOT NULL DEFAULT '',
            access VARCHAR(5) NOT NULL DEFAULT 'read',
            outcome VARCHAR(24) NOT NULL DEFAULT '',
            http_status SMALLINT(5) UNSIGNED NOT NULL DEFAULT 200,
            error_code VARCHAR(64) NOT NULL DEFAULT '',
            denied_layer VARCHAR(32) NOT NULL DEFAULT '',
            confirmation_id VARCHAR(40) NOT NULL DEFAULT '',
            via VARCHAR(20) NOT NULL DEFAULT '',
            grant_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            target_type VARCHAR(40) NOT NULL DEFAULT '',
            target_id VARCHAR(64) NOT NULL DEFAULT '',
            target_label VARCHAR(150) NOT NULL DEFAULT '',
            args_summary TEXT NULL,
            result_summary TEXT NULL,
            ip_address VARCHAR(45) NOT NULL DEFAULT '',
            duration_ms INT(10) UNSIGNED NOT NULL DEFAULT 0,
            undo_state VARCHAR(16) NOT NULL DEFAULT 'none',
            undo_reason VARCHAR(60) NOT NULL DEFAULT '',
            before_data MEDIUMTEXT NULL,
            after_hash CHAR(64) NOT NULL DEFAULT '',
            undone_date INT(10) UNSIGNED NOT NULL DEFAULT 0,
            undone_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            undo_audit_id CHAR(26) NOT NULL DEFAULT '',
            undo_of CHAR(26) NOT NULL DEFAULT '',
            PRIMARY KEY  (log_id),
            UNIQUE KEY audit_id (audit_id),
            KEY log_date (log_date),
            KEY user_date (user_id,log_date),
            KEY tool_date (tool,log_date),
            KEY outcome_date (outcome,log_date),
            KEY target (target_type,target_id),
            KEY undo_state (undo_state,log_date)
        ) $cc;"
		);
		add_option( self::OPT_RETENTION, self::DEFAULT_RETAIN );
		add_option( self::OPT_UNDO_DAYS, self::DEFAULT_UNDO );
		add_option( self::OPT_LOG_READS, 1 );
		add_option( self::OPT_IP_MODE, 'full' );
		update_option( self::DB_OPTION, self::DB_VERSION, false );
	}

	// --------------------------------------------------------------- settings.

	/**
	 * Days rows are kept (0 = forever).
	 *
	 * @return int
	 */
	public static function retention_days() {
		$d = (int) get_option( self::OPT_RETENTION, self::DEFAULT_RETAIN );
		return 0 === $d ? 0 : max( 7, min( 3650, $d ) );
	}

	/**
	 * Days an action can be undone (0 = undo off). Never longer than the retention.
	 *
	 * @return int
	 */
	public static function undo_days() {
		$d   = max( 0, min( 3650, (int) get_option( self::OPT_UNDO_DAYS, self::DEFAULT_UNDO ) ) );
		$ret = self::retention_days();
		return ( $ret > 0 && $d > $ret ) ? $ret : $d;
	}

	/**
	 * Are successful read calls stored?
	 *
	 * @return bool
	 */
	public static function log_reads() {
		return (bool) get_option( self::OPT_LOG_READS, 1 );
	}

	// ----------------------------------------------------------------- frames.

	/**
	 * A tool call starts (Module_Base::execute_tool). Returns the frame index, or -1
	 * when the call is the confirmed execution of a call that is already open (same
	 * tool): that run belongs to the outer row.
	 *
	 * @param string $tool  Full tool name.
	 * @param array  $def   Tool definition (required_scope, confirmation …).
	 * @param array  $args  Arguments as sent.
	 * @return int
	 */
	public static function start( $tool, array $def, array $args ) {
		$top = end( self::$stack );
		if ( false !== $top && $top['tool'] === $tool ) {
			return -1;
		}
		$ctx   = Confirmation::get_context();
		$frame = array(
			'audit_id'        => self::new_id(),
			'tool'            => (string) $tool,
			'module'          => (string) strstr( (string) $tool, '.', true ),
			'access'          => 'read' === ( $def['required_scope'] ?? 'write' ) ? 'read' : 'write',
			'user_id'         => (int) \get_current_user_id(),
			'args'            => $args,
			'started'         => microtime( true ),
			'channel'         => '' !== self::$channel ? self::$channel : (string) ( $ctx['channel'] ?? '' ),
			'client_id'       => (string) ( $ctx['client_id'] ?? '' ),
			'runtime'         => (string) ( $ctx['runtime'] ?? '' ),
			'caller'          => '',
			'confirmation_id' => '',
			'via'             => '',
			'grant_id'        => 0,
			'before'          => null,
			'captured'        => false,
			'undo_of'         => '',
			'risk'            => is_array( $def['confirmation'] ?? null ) ? (string) ( $def['confirmation']['risk'] ?? '' ) : '',
			'not_undoable'    => isset( $def['not_undoable'] ) ? (string) $def['not_undoable'] : '',
		);
		// The in-process caller's name, also when a transport channel ('abilities') is recorded.
		if ( 'inprocess' === ( $ctx['channel'] ?? '' ) ) {
			$frame['caller'] = $frame['client_id'];
		}
		if ( null !== self::$next ) {
			$frame         = array_merge( $frame, self::$next );
			self::$next    = null;
			$frame['tool'] = (string) $tool;
		}
		self::$stack[] = $frame;
		return count( self::$stack ) - 1;
	}

	/**
	 * Run $fn as one audited call (the callers of Module_Base::execute_tool: REST endpoint,
	 * in-process gateway, confirmed execution). A module whose own execute_tool() override
	 * answers before reaching Module_Base is recorded here too.
	 *
	 * @param string   $tool Full tool name.
	 * @param array    $def  Tool definition.
	 * @param array    $args Arguments.
	 * @param callable $runner Runs the tool, returns its result.
	 * @return mixed
	 * @throws \Throwable The tool's own exception, re-thrown after the row is recorded.
	 */
	public static function run( $tool, array $def, array $args, callable $runner ) {
		$frame = self::start( $tool, $def, $args );
		try {
			$result = $runner();
		} catch ( \Throwable $e ) {
			self::finish( $frame, new \WP_Error( 'tool_execution_error', $e->getMessage(), array( 'status' => 500 ) ) );
			throw $e;
		}
		self::finish( $frame, $result );
		return $result;
	}

	/**
	 * Audit id of the innermost open call ('' when none) — undoAction links its row.
	 *
	 * @return string
	 */
	public static function current_audit_id() {
		$top = end( self::$stack );
		return false === $top ? '' : (string) $top['audit_id'];
	}

	/**
	 * Right before the tool's callback runs (all checks passed): capture what the undo
	 * handler needs. Read-only, as the same user.
	 *
	 * @param string $tool      Full tool name.
	 * @param array  $validated Validated arguments.
	 * @return void
	 */
	public static function before_execute( $tool, array $validated ) {
		if ( Confirmation::is_preview() ) {
			return;
		}
		$i = self::frame_for( $tool );
		if ( null === $i || self::$stack[ $i ]['captured'] || 'write' !== self::$stack[ $i ]['access'] ) {
			return;
		}
		self::$stack[ $i ]['captured'] = true;
		self::$stack[ $i ]['args']     = $validated;
		$h                             = Undo_Registry::get( $tool );
		if ( ! $h || ! isset( $h['capture'] ) || ! is_callable( $h['capture'] ) ) {
			return;
		}
		try {
			$before = call_user_func( $h['capture'], $validated, (int) \get_current_user_id() );
		} catch ( \Throwable $e ) {
			$before = null;
		}
		self::$stack[ $i ]['before'] = is_array( $before ) ? self::strip_secrets( $before ) : null;
	}

	/**
	 * Annotate the open call (or the next one) — used by the confirmation flow and by
	 * undoAction.
	 *
	 * @param array $data Keys: via, confirmation_id, grant_id, channel, undo_of.
	 * @return void
	 */
	public static function annotate( array $data ) {
		$data = array_intersect_key( $data, array_flip( array( 'via', 'confirmation_id', 'grant_id', 'channel', 'undo_of' ) ) );
		if ( empty( self::$stack ) ) {
			self::$next = array_merge( (array) self::$next, $data );
			return;
		}
		$k                 = count( self::$stack ) - 1;
		self::$stack[ $k ] = array_merge( self::$stack[ $k ], $data );
	}

	/**
	 * Drafts-only for AI changed the outcome of the open call (an item saved as a draft, or a
	 * save refused): recorded in the row's `via` ("drafts_only", or "{how}+drafts" next to how
	 * a confirmed call ran). When the agent took an item off the public site, the mark is
	 * "drafts_unpub" (or "{how}+unpub"). When the agent changed a publicly live or a scheduled item with its
	 * acknowledgement (acknowledge_live), the mark is "drafts_live_ack" (or "{how}+live_ack").
	 * The stronger mark wins: live_ack, then unpub, then the plain mark.
	 *
	 * @since 1.8.0
	 * @param bool|string $mark true = the agent proceeded on a live or scheduled item; 'unpublished' = the
	 *                          agent unpublished an item; false = the plain mark.
	 * @return void
	 */
	public static function mark_drafts_only( $mark = false ) {
		if ( empty( self::$stack ) ) {
			return;
		}
		$k   = count( self::$stack ) - 1;
		$via = (string) ( self::$stack[ $k ]['via'] ?? '' );
		if ( false !== strpos( $via, 'live_ack' ) ) {
			return;
		}
		$how = in_array( $via, array( 'drafts_only', 'drafts_unpub' ), true ) ? '' : (string) preg_replace( '/\+(drafts|unpub)$/', '', $via );
		if ( true === $mark ) {
			self::$stack[ $k ]['via'] = '' === $how ? 'drafts_live_ack' : substr( $how, 0, 11 ) . '+live_ack';
			return;
		}
		if ( false !== strpos( $via, 'unpub' ) ) {
			return;
		}
		if ( 'unpublished' === $mark ) {
			self::$stack[ $k ]['via'] = '' === $how ? 'drafts_unpub' : substr( $how, 0, 14 ) . '+unpub';
			return;
		}
		if ( false !== strpos( $via, 'drafts' ) ) {
			return;
		}
		self::$stack[ $k ]['via'] = '' === $via ? 'drafts_only' : substr( $via, 0, 13 ) . '+drafts';
	}

	/**
	 * Confirmation-flow events → how a gated call ran.
	 *
	 * @param string $event   Event.
	 * @param string $id      Pending action id.
	 * @param int    $user_id User.
	 * @param string $tool    Tool.
	 * @param array  $detail  Detail.
	 * @return void
	 */
	public static function on_confirmation_event( $event, $id, $user_id, $tool, $detail ) {
		$detail = is_array( $detail ) ? $detail : array();
		switch ( (string) $event ) {
			case 'confirmed':
			case 'confirmed_via_grant':
				$data = array(
					'via'             => 'confirmed_via_grant' === $event ? 'grant' : 'confirmed',
					'confirmation_id' => (string) $id,
				);
				if ( empty( self::$stack ) ) {
					$data['channel'] = 'confirm';
				}
				self::annotate( $data );
				break;
			case 'confirmed_inline':
				self::annotate(
					array(
						'via'             => 'inline',
						'confirmation_id' => (string) $id,
					)
				);
				break;
			case 'autonomous_execute':
				self::annotate(
					array(
						'via'      => 'grant',
						'grant_id' => (int) ( $detail['grant_id'] ?? 0 ),
					)
				);
				break;
		}
	}

	/**
	 * The call ends: build the row and queue it.
	 *
	 * @param int   $index  Frame index from start().
	 * @param mixed $result Tool result (array, WP_Error, pending envelope).
	 * @return void
	 */
	public static function finish( $index, $result ) {
		if ( $index < 0 || ! isset( self::$stack[ $index ] ) ) {
			return;
		}
		$f           = self::$stack[ $index ];
		self::$stack = array_slice( self::$stack, 0, $index );

		list( $outcome, $status, $code, $layer ) = self::classify( $result );
		if ( 'pending_confirmation' === $outcome && is_array( $result ) ) {
			$f['confirmation_id'] = (string) ( $result['confirmation_id'] ?? ( $result['data']['confirmation_id'] ?? '' ) );
		}
		if ( 'read' === $f['access'] && 'success' === $outcome && ! self::log_reads() ) {
			return;
		}

		$row                   = self::base_row( $f, $outcome, $status, $code, $layer );
		$row['duration_ms']    = (int) round( ( microtime( true ) - $f['started'] ) * 1000 );
		$row['args_summary']   = self::summarize( $f['args'], self::ARGS_MAX_BYTES );
		$row['result_summary'] = self::summarize( self::result_for_summary( $result ), self::RESULT_MAX_BYTES );

		// Undo bookkeeping (write calls that changed something).
		if ( 'write' === $f['access'] && 'success' === $outcome && '' === $f['undo_of'] ) {
			$h = Undo_Registry::get( $f['tool'] );
			if ( $h ) {
				$target = array();
				try {
					$target = isset( $h['target'] ) && is_callable( $h['target'] ) ? (array) call_user_func( $h['target'], (array) $f['args'], $result, $f['before'] ) : array();
				} catch ( \Throwable $e ) {
					$target = array();
				}
				self::apply_target( $row, $target );
				$why = Undo_Registry::why_not( $h, (array) $f['args'], $result, $f['before'] );
				if ( '' !== $why ) {
					$row['undo_state']  = 'not_undoable';
					$row['undo_reason'] = $why;
				} elseif ( self::undo_days() <= 0 ) {
					$row['undo_state']  = 'not_undoable';
					$row['undo_reason'] = 'undo_off';
				} else {
					$row['undo_state']  = 'available';
					$row['before_data'] = null !== $f['before'] ? (string) wp_json_encode( $f['before'] ) : null;
					$row['after_hash']  = Undo_Registry::fingerprint( $h, $target );
				}
			} else {
				$row['undo_state']  = 'not_undoable';
				$row['undo_reason'] = Undo_Registry::default_reason( $f['tool'], $f['risk'], $f['not_undoable'] );
				self::apply_target( $row, self::guess_target( $f['args'], $result ) );
			}
		} else {
			self::apply_target( $row, self::guess_target( $f['args'], $result ) );
		}

		self::$last_audit_id = $row['audit_id'];
		self::queue( $row );
	}

	/**
	 * A call refused BEFORE a module was reached (REST endpoint, gateway layers).
	 *
	 * @param string $tool    Full tool name (as asked).
	 * @param array  $args    Arguments.
	 * @param string $code    Error code.
	 * @param int    $status  HTTP status.
	 * @param string $layer   Refusing layer.
	 * @return string Audit id ('' when not stored).
	 */
	public static function record_denied( $tool, array $args, $code, $status, $layer ) {
		$user_id = (int) \get_current_user_id();
		if ( $user_id <= 0 ) {
			// Unauthenticated requests are not stored: anyone could fill the table.
			return '';
		}
		if ( 'rate_limit' === $layer ) {
			$last = self::$rate_rows[ $user_id ] ?? (int) get_transient( 'goldtwmcp_audit_rl_' . $user_id );
			if ( $last && time() - $last < 60 ) {
				return '';
			}
			self::$rate_rows[ $user_id ] = time();
			set_transient( 'goldtwmcp_audit_rl_' . $user_id, time(), 120 );
		}
		$ctx    = Confirmation::get_context();
		$f      = array(
			'audit_id'        => self::new_id(),
			'tool'            => substr( (string) $tool, 0, 191 ),
			'module'          => (string) strstr( (string) $tool, '.', true ),
			'access'          => 'write',
			'user_id'         => $user_id,
			'channel'         => '' !== self::$channel ? self::$channel : (string) ( $ctx['channel'] ?? '' ),
			'client_id'       => (string) ( $ctx['client_id'] ?? '' ),
			'runtime'         => (string) ( $ctx['runtime'] ?? '' ),
			'caller'          => 'inprocess' === ( $ctx['channel'] ?? '' ) ? (string) ( $ctx['client_id'] ?? '' ) : '',
			'confirmation_id' => '',
			'via'             => '',
			'grant_id'        => 0,
			'undo_of'         => '',
		);
		$plugin = class_exists( '\GoldtWebMCP_Plugin' ) ? \GoldtWebMCP_Plugin::instance() : null;
		$ep     = $plugin ? $plugin->get_tools_endpoint() : null;
		$def    = $ep ? $ep->resolve_tool( (string) $tool ) : null;
		if ( $def && 'read' === $def['required_scope'] ) {
			$f['access'] = 'read';
		}
		$row                 = self::base_row( $f, 'denied', (int) $status, (string) $code, (string) $layer );
		$row['args_summary'] = self::summarize( $args, self::ARGS_MAX_BYTES );
		self::$last_audit_id = $row['audit_id'];
		self::queue( $row );
		return $row['audit_id'];
	}

	/**
	 * Audit id of the last call (for the X-Servio-Audit-Id response header).
	 *
	 * @return string
	 */
	public static function take_last_audit_id() {
		$id                  = self::$last_audit_id;
		self::$last_audit_id = '';
		return $id;
	}

	/**
	 * Store a row now (not buffered) and return its audit id — used for the undo row of
	 * the admin / member screen, whose id the original row must point to.
	 *
	 * @param array $row Row (base_row() shape).
	 * @return string
	 */
	public static function insert_now( array $row ) {
		self::maybe_install();
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Append-only audit table of the bridge.
		$wpdb->insert( self::table(), $row );
		return (string) $row['audit_id'];
	}

	/**
	 * Row skeleton shared by every writer.
	 *
	 * @param array  $f       Frame.
	 * @param string $outcome Outcome.
	 * @param int    $status  HTTP status.
	 * @param string $code    Error code.
	 * @param string $layer   Denied layer.
	 * @return array
	 */
	public static function base_row( array $f, $outcome, $status, $code, $layer ) {
		$user = $f['user_id'] > 0 ? get_userdata( (int) $f['user_id'] ) : null;
		return array(
			'audit_id'        => (string) $f['audit_id'],
			'log_date'        => time(),
			'user_id'         => (int) $f['user_id'],
			'username'        => $user ? substr( (string) $user->user_login, 0, 60 ) : '',
			'client_id'       => substr( (string) $f['client_id'], 0, 80 ),
			'runtime'         => substr( (string) $f['runtime'], 0, 40 ),
			'channel'         => substr( '' !== (string) $f['channel'] ? (string) $f['channel'] : 'rest', 0, 20 ),
			'caller'          => substr( (string) $f['caller'], 0, 100 ),
			'module'          => substr( (string) $f['module'], 0, 60 ),
			'tool'            => substr( (string) $f['tool'], 0, 191 ),
			'access'          => 'read' === $f['access'] ? 'read' : 'write',
			'outcome'         => (string) $outcome,
			'http_status'     => max( 0, min( 999, (int) $status ) ),
			'error_code'      => substr( (string) $code, 0, 64 ),
			'denied_layer'    => substr( (string) $layer, 0, 32 ),
			'confirmation_id' => substr( (string) $f['confirmation_id'], 0, 40 ),
			'via'             => substr( (string) $f['via'], 0, 20 ),
			'grant_id'        => (int) $f['grant_id'],
			'target_type'     => '',
			'target_id'       => '',
			'target_label'    => '',
			'args_summary'    => '',
			'result_summary'  => '',
			'ip_address'      => self::ip(),
			'duration_ms'     => 0,
			'undo_state'      => 'none',
			'undo_reason'     => '',
			'before_data'     => null,
			'after_hash'      => '',
			'undo_of'         => substr( (string) $f['undo_of'], 0, 26 ),
		);
	}

	/**
	 * Outcome of a result: [outcome, http status, error code, denied layer].
	 *
	 * @param mixed $result Result.
	 * @return array
	 */
	private static function classify( $result ) {
		if ( \is_wp_error( $result ) ) {
			$data   = $result->get_error_data();
			$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 400;
			$code   = (string) $result->get_error_code();
			if ( 'confirmation_rejected' === $code ) {
				return array( 'rejected', $status, $code, 'confirmation' );
			}
			if ( Drafts_Only_Mode::CODE === $code || Drafts_Only_Mode::CODE_LIVE === $code ) {
				return array( 'denied', $status, $code, Drafts_Only_Mode::LAYER );
			}
			if ( in_array( $status, array( 401, 403 ), true ) || in_array( $code, array( 'insufficient_scope', 'insufficient_capability', 'forbidden', 'access_denied', 'rest_forbidden' ), true ) ) {
				return array( 'denied', $status, $code, 'content:' . $status );
			}
			return array( 'error', $status, $code, '' );
		}
		if ( is_array( $result ) && 'pending_confirmation' === ( $result['status'] ?? null ) ) {
			return array( 'pending_confirmation', 202, 'confirmation_required', 'confirmation' );
		}
		if ( is_array( $result ) && ! empty( $result['confirmation']['already_executed'] ) ) {
			return array( 'replayed', 200, '', '' );
		}
		if ( is_array( $result ) && array_key_exists( 'success', $result ) && false === $result['success'] ) {
			$code = (string) ( $result['error']['code'] ?? ( $result['code'] ?? 'error' ) );
			return array( 'error', 400, $code, '' );
		}
		return array( 'success', 200, '', '' );
	}

	/**
	 * What of a result goes into the summary.
	 *
	 * @param mixed $result Result.
	 * @return array
	 */
	private static function result_for_summary( $result ) {
		if ( \is_wp_error( $result ) ) {
			return array(
				'code'    => $result->get_error_code(),
				'message' => $result->get_error_message(),
			);
		}
		if ( is_array( $result ) && 'pending_confirmation' === ( $result['status'] ?? null ) ) {
			return array(
				'status'          => 'pending_confirmation',
				'confirmation_id' => $result['confirmation_id'] ?? '',
				'summary'         => $result['summary'] ?? '',
			);
		}
		return is_array( $result ) ? $result : array( 'value' => $result );
	}

	/**
	 * Index of the open frame for $tool (innermost first).
	 *
	 * @param string $tool Tool.
	 * @return int|null
	 */
	private static function frame_for( $tool ) {
		for ( $i = count( self::$stack ) - 1; $i >= 0; $i-- ) {
			if ( self::$stack[ $i ]['tool'] === $tool ) {
				return $i;
			}
		}
		return null;
	}

	/**
	 * Copy a target into a row.
	 *
	 * @param array $row    Row (by reference).
	 * @param array $target type / id / label.
	 * @return void
	 */
	private static function apply_target( array &$row, array $target ) {
		if ( empty( $target['type'] ) || ! isset( $target['id'] ) || '' === (string) $target['id'] ) {
			return;
		}
		$row['target_type']  = substr( sanitize_key( (string) $target['type'] ), 0, 40 );
		$row['target_id']    = substr( (string) $target['id'], 0, 64 );
		$row['target_label'] = self::cut( wp_strip_all_tags( (string) ( $target['label'] ?? '' ) ), 150 );
	}

	/**
	 * Best-effort target of a call without a handler (ids in the arguments / result).
	 *
	 * @param array $args   Arguments.
	 * @param mixed $result Result.
	 * @return array
	 */
	private static function guess_target( array $args, $result ) {
		$keys = array(
			'post_id'    => 'post',
			'page_id'    => 'page',
			'comment_id' => 'comment',
			'term_id'    => 'term',
			'user_id'    => 'user',
			'order_id'   => 'order',
			'product_id' => 'product',
			'media_id'   => 'attachment',
		);
		$scan = array( $args );
		if ( is_array( $result ) ) {
			$scan[] = is_array( $result['data'] ?? null ) ? $result['data'] : $result;
		}
		foreach ( $scan as $src ) {
			foreach ( $keys as $k => $type ) {
				if ( isset( $src[ $k ] ) && is_scalar( $src[ $k ] ) && '' !== (string) $src[ $k ] ) {
					return array(
						'type' => $type,
						'id'   => (string) $src[ $k ],
					);
				}
			}
		}
		return array();
	}

	// ------------------------------------------------------------- redaction.

	/**
	 * Redacted, size-limited JSON of $data.
	 *
	 * @param mixed $data      Data.
	 * @param int   $max_bytes Byte limit.
	 * @return string
	 */
	public static function summarize( $data, $max_bytes ) {
		$json = wp_json_encode( self::redact( is_array( $data ) ? $data : array( 'value' => $data ) ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $json ) ) {
			return '';
		}
		return strlen( $json ) > $max_bytes ? mb_strcut( $json, 0, $max_bytes - 3, 'UTF-8' ) . '...' : $json;
	}

	/**
	 * Mask secrets, personal data and long texts (depth ≤ 4).
	 *
	 * @param array $data  Data.
	 * @param int   $depth Depth.
	 * @return array
	 */
	public static function redact( array $data, $depth = 0 ) {
		if ( $depth > 4 ) {
			return array( '__truncated__' => true );
		}
		/**
		 * Extra key patterns (regex) whose values are never stored.
		 *
		 * @since 1.4.0
		 * @param string[] $patterns Patterns.
		 */
		$extra = (array) apply_filters( 'goldtwmcp_audit_redact_keys', array() );
		$out   = array();
		$n     = 0;
		foreach ( $data as $k => $v ) {
			if ( ++$n > 40 ) {
				$out['__more__'] = count( $data ) - 40;
				break;
			}
			$key = (string) $k;
			if ( self::key_is_secret( $key, $extra ) ) {
				$out[ $k ] = '***';
				continue;
			}
			if ( is_array( $v ) ) {
				$out[ $k ] = self::redact( $v, $depth + 1 );
			} elseif ( is_object( $v ) ) {
				$out[ $k ] = '[' . get_class( $v ) . ']';
			} elseif ( is_string( $v ) ) {
				$out[ $k ] = preg_match( self::PII_KEY_PATTERN, $key ) ? self::mask_pii( $v ) : self::scrub_string( $v );
			} else {
				$out[ $k ] = $v;
			}
		}
		return $out;
	}

	/**
	 * Remove the values under secret keys only (snapshot for undo keeps real content).
	 *
	 * @param array $data  Data.
	 * @param int   $depth Depth.
	 * @return array
	 */
	public static function strip_secrets( array $data, $depth = 0 ) {
		$extra = (array) apply_filters( 'goldtwmcp_audit_redact_keys', array() );
		foreach ( $data as $k => $v ) {
			if ( self::key_is_secret( (string) $k, $extra ) ) {
				unset( $data[ $k ] );
			} elseif ( is_array( $v ) && $depth < 6 ) {
				$data[ $k ] = self::strip_secrets( $v, $depth + 1 );
			}
		}
		return $data;
	}

	/**
	 * Does a key name a secret?
	 *
	 * @param string $key   Key.
	 * @param array  $extra Extra patterns.
	 * @return bool
	 */
	private static function key_is_secret( $key, array $extra ) {
		if ( preg_match( self::SECRET_KEY_PATTERN, $key ) ) {
			return true;
		}
		foreach ( $extra as $p ) {
			if ( is_string( $p ) && '' !== $p && @preg_match( $p, $key ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A broken add-on pattern must not break logging.
				return true;
			}
		}
		return false;
	}

	/**
	 * Credential-looking values, e-mails and phone numbers inside free text; long text cut.
	 *
	 * @param string $s String.
	 * @return string
	 */
	public static function scrub_string( $s ) {
		$s = (string) $s;
		$s = preg_replace( '/\bBearer\s+[A-Za-z0-9._~+\/=-]+/i', 'Bearer ***', $s );
		$s = preg_replace( '/\beyJ[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]*/', '***jwt***', $s );
		$s = preg_replace( '/\b(wpc|wpr|sgr|sgc|csec|xfc|xfr)_[A-Za-z0-9_-]{8,}/', '$1_***', $s );
		$s = preg_replace( '/[A-Za-z0-9_-]{40,}/', '***', $s );
		$s = preg_replace_callback(
			'/([A-Za-z0-9._%+-])[A-Za-z0-9._%+-]*@([A-Za-z0-9.-]+\.[A-Za-z]{2,})/',
			static function ( $m ) {
				return $m[1] . '***@' . $m[2];
			},
			$s
		);
		$s = preg_replace_callback(
			'/\+?\d[\d \-().]{7,}\d/',
			static function ( $m ) {
				$digits = preg_replace( '/\D/', '', $m[0] );
				return strlen( $digits ) >= 9 ? '***' . substr( $digits, -2 ) : $m[0];
			},
			$s
		);
		return self::cut( $s, self::TEXT_MAX_CHARS );
	}

	/**
	 * Mask a personal value.
	 *
	 * @param string $s Value.
	 * @return string
	 */
	public static function mask_pii( $s ) {
		$s = (string) $s;
		if ( false !== strpos( $s, '@' ) ) {
			return self::scrub_string( $s );
		}
		$len = mb_strlen( $s, 'UTF-8' );
		return $len <= 2 ? '***' : mb_substr( $s, 0, 1, 'UTF-8' ) . '***' . ( $len > 6 ? mb_substr( $s, -2, null, 'UTF-8' ) : '' );
	}

	/**
	 * Cut to $chars characters with a length note.
	 *
	 * @param string $s     Text.
	 * @param int    $chars Limit.
	 * @return string
	 */
	private static function cut( $s, $chars ) {
		$len = mb_strlen( (string) $s, 'UTF-8' );
		return $len > $chars ? mb_substr( (string) $s, 0, $chars, 'UTF-8' ) . '…(' . $len . ' chars)' : (string) $s;
	}

	/**
	 * Request IP per the admin's choice (full / truncated / none).
	 *
	 * @return string
	 */
	private static function ip() {
		$mode = (string) get_option( self::OPT_IP_MODE, 'full' );
		if ( 'none' === $mode ) {
			return '';
		}
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		if ( 'truncated' === $mode && '' !== $ip ) {
			if ( false !== strpos( $ip, ':' ) ) {
				$parts = explode( ':', $ip );
				return implode( ':', array_slice( $parts, 0, 3 ) ) . '::';
			}
			return preg_replace( '/\.\d+$/', '.0', $ip );
		}
		return substr( $ip, 0, 45 );
	}

	/**
	 * 26-character random id (Crockford base32, sortable by time).
	 *
	 * @return string
	 */
	public static function new_id() {
		$alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
		$ms       = (int) floor( microtime( true ) * 1000 );
		$out      = '';
		for ( $i = 0; $i < 10; $i++ ) {
			$out = $alphabet[ $ms % 32 ] . $out;
			$ms  = intdiv( $ms, 32 );
		}
		$bytes = random_bytes( 16 );
		for ( $i = 0; $i < 16; $i++ ) {
			$out .= $alphabet[ ord( $bytes[ $i ] ) % 32 ];
		}
		return $out;
	}

	// ----------------------------------------------------------------- writer.

	/**
	 * Queue a row; written at the end of the request (WP-CLI: at once).
	 *
	 * @param array $row Row.
	 * @return void
	 */
	private static function queue( array $row ) {
		self::$buffer[] = $row;
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			self::flush();
			return;
		}
		if ( ! self::$hooked ) {
			self::$hooked = true;
			add_action( 'shutdown', array( __CLASS__, 'flush' ), 1 );
		}
	}

	/**
	 * Write the queued rows with one multi-row INSERT. Never throws.
	 *
	 * @return int Rows written.
	 */
	public static function flush() {
		if ( empty( self::$buffer ) ) {
			return 0;
		}
		$rows         = self::$buffer;
		self::$buffer = array();
		try {
			self::maybe_install();
			global $wpdb;
			$cols   = array_keys( $rows[0] );
			$values = array();
			$params = array();
			foreach ( $rows as $row ) {
				$ph = array();
				foreach ( $cols as $c ) {
					$v = $row[ $c ] ?? null;
					if ( null === $v ) {
						$ph[] = 'NULL';
					} elseif ( is_int( $v ) ) {
						$ph[]     = '%d';
						$params[] = $v;
					} else {
						$ph[]     = '%s';
						$params[] = (string) $v;
					}
				}
				$values[] = '(' . implode( ',', $ph ) . ')';
			}
			$sql = 'INSERT INTO ' . self::table() . ' (`' . implode( '`,`', $cols ) . '`) VALUES ' . implode( ',', $values );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Column names are the fixed keys of base_row(); every value is a placeholder.
			$ok = $params ? $wpdb->query( $wpdb->prepare( $sql, $params ) ) : $wpdb->query( $sql );
			if ( false === $ok && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug log only: an audit write must never break the tool call.
				error_log( 'Goldnat AI Connect: audit log write failed: ' . $wpdb->last_error );
			}
			return (int) $ok;
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug log only.
				error_log( 'Goldnat AI Connect: audit log write failed: ' . $e->getMessage() );
			}
			return 0;
		}
	}

	// ----------------------------------------------------------------- reads.

	/**
	 * One row by audit id.
	 *
	 * @param string $audit_id Audit id.
	 * @return array|null
	 */
	public static function get( $audit_id ) {
		if ( ! self::installed() || ! preg_match( '/^[0-9A-Z]{26}$/', (string) $audit_id ) ) {
			return null;
		}
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Bridge's own table.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE audit_id = %s", (string) $audit_id ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * WHERE clause + params for the list filters.
	 *
	 * @param array $f Filters: user_id, tool, client_id, outcome, from, to (Y-m-d), target_type, target_id, undoable_only, before_id.
	 * @return array{0: string, 1: array}
	 */
	public static function where( array $f ) {
		$w = array( '1=1' );
		$p = array();
		if ( ! empty( $f['user_id'] ) ) {
			$w[] = 'user_id = %d';
			$p[] = (int) $f['user_id'];
		}
		foreach ( array( 'tool', 'client_id', 'outcome', 'target_type', 'target_id' ) as $k ) {
			if ( isset( $f[ $k ] ) && '' !== (string) $f[ $k ] ) {
				$w[] = "{$k} = %s";
				$p[] = (string) $f[ $k ];
			}
		}
		if ( ! empty( $f['from'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $f['from'] ) ) {
			$w[] = 'log_date >= %d';
			$p[] = (int) strtotime( $f['from'] . ' 00:00:00 ' . wp_timezone_string() );
		}
		if ( ! empty( $f['to'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $f['to'] ) ) {
			$w[] = 'log_date <= %d';
			$p[] = (int) strtotime( $f['to'] . ' 23:59:59 ' . wp_timezone_string() );
		}
		if ( ! empty( $f['undoable_only'] ) ) {
			$w[] = "undo_state = 'available'";
		}
		if ( ! empty( $f['before_id'] ) ) {
			$w[] = 'log_id < %d';
			$p[] = (int) $f['before_id'];
		}
		return array( implode( ' AND ', $w ), $p );
	}

	/**
	 * Rows (newest first) + total.
	 *
	 * @param array $filters Filters (where()).
	 * @param int   $limit   Limit.
	 * @param int   $offset  Offset.
	 * @return array{rows: array, total: int}
	 */
	public static function query( array $filters, $limit = 50, $offset = 0 ) {
		if ( ! self::installed() ) {
			return array(
				'rows'  => array(),
				'total' => 0,
			);
		}
		global $wpdb;
		$table         = self::table();
		list( $w, $p ) = self::where( $filters );
		$limit         = max( 1, min( 1000, (int) $limit ) );
		$offset        = max( 0, (int) $offset );
		$count_sql     = "SELECT COUNT(*) FROM {$table} WHERE {$w}";
		$rows_sql      = "SELECT * FROM {$table} WHERE {$w} ORDER BY log_id DESC LIMIT %d OFFSET %d";
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Bridge's own table; WHERE built by where() from fixed column names, values are placeholders.
		$total = (int) ( $p ? $wpdb->get_var( $wpdb->prepare( $count_sql, $p ) ) : $wpdb->get_var( $count_sql ) );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( $rows_sql, array_merge( $p, array( $limit, $offset ) ) ), ARRAY_A );
		// phpcs:enable
		return array(
			'rows'  => $rows,
			'total' => $total,
		);
	}

	/**
	 * A row as an agent / member may see it (no IP, no snapshot, no fingerprint).
	 *
	 * @param array $row Row.
	 * @return array
	 */
	public static function public_row( array $row ) {
		$out = array(
			'audit_id'    => (string) $row['audit_id'],
			'date'        => gmdate( 'c', (int) $row['log_date'] ),
			'tool'        => (string) $row['tool'],
			'outcome'     => (string) $row['outcome'],
			'client_id'   => (string) $row['client_id'],
			'undo_state'  => (string) $row['undo_state'],
			'undo_reason' => (string) $row['undo_reason'],
			'target'      => '' !== (string) $row['target_type'] ? array(
				'type'  => (string) $row['target_type'],
				'id'    => (string) $row['target_id'],
				'label' => self::visible_label( $row ),
			) : null,
		);
		if ( '' !== (string) $row['confirmation_id'] ) {
			$out['confirmation_id'] = (string) $row['confirmation_id'];
		}
		if ( '' !== (string) $row['via'] ) {
			$out['via'] = (string) $row['via'];
		}
		if ( '' !== (string) $row['error_code'] ) {
			$out['error_code'] = (string) $row['error_code'];
		}
		if ( '' !== (string) $row['undo_of'] ) {
			$out['undo_of'] = (string) $row['undo_of'];
		}
		return $out;
	}

	/**
	 * Target label, only when the current user may still see the object.
	 *
	 * @param array $row Row.
	 * @return string
	 */
	public static function visible_label( array $row ) {
		$id = (int) $row['target_id'];
		if ( current_user_can( 'manage_options' ) ) {
			return (string) $row['target_label'];
		}
		switch ( (string) $row['target_type'] ) {
			case 'post':
			case 'page':
				return $id && current_user_can( 'read_post', $id ) ? (string) $row['target_label'] : '#' . $id;
			case 'comment':
				$c = $id ? get_comment( $id ) : null;
				return $c && current_user_can( 'edit_comment', $id ) ? (string) $row['target_label'] : '#' . $id;
			default:
				return (string) $row['target_label'];
		}
	}

	// --------------------------------------------------------- retention / GDPR.

	/**
	 * Daily: delete rows past the retention, close undo windows (snapshot erased).
	 *
	 * @param int|null $now Time (tests).
	 * @return array{deleted: int, expired: int}
	 */
	public static function cleanup( $now = null ) {
		if ( ! self::installed() ) {
			return array(
				'deleted' => 0,
				'expired' => 0,
			);
		}
		global $wpdb;
		$now     = null === $now ? time() : (int) $now;
		$table   = self::table();
		$deleted = 0;
		$expired = 0;
		$started = time();
		$days    = self::retention_days();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Bridge's own table, batched retention cleanup.
		if ( $days > 0 ) {
			$cutoff = $now - $days * DAY_IN_SECONDS;
			do {
				$n        = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE log_date < %d LIMIT 5000", $cutoff ) );
				$deleted += $n;
			} while ( 5000 === $n && time() - $started < 20 );
		}
		$undo    = self::undo_days();
		$cutoff  = $now - $undo * DAY_IN_SECONDS;
		$expired = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET undo_state = 'expired', before_data = NULL WHERE undo_state = 'available' AND log_date < %d", $cutoff ) );
		// Snapshots of undone rows are not needed any more.
		$wpdb->query( "UPDATE {$table} SET before_data = NULL WHERE undo_state = 'undone' AND before_data IS NOT NULL" );
		// phpcs:enable
		return array(
			'deleted' => $deleted,
			'expired' => $expired,
		);
	}

	/**
	 * A deleted account takes its rows with it.
	 *
	 * @param int $user_id User.
	 * @return int Rows deleted.
	 */
	public static function on_delete_user( $user_id ) {
		if ( ! self::installed() || (int) $user_id <= 0 ) {
			return 0;
		}
		global $wpdb;
		self::flush();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bridge's own table.
		return (int) $wpdb->delete( self::table(), array( 'user_id' => (int) $user_id ), array( '%d' ) );
	}

	/**
	 * Personal-data exporter registration.
	 *
	 * @param array $exporters Exporters.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters['goldtwmcp-audit'] = array(
			'exporter_friendly_name' => __( 'Goldnat AI Connect — AI activity', 'goldt-webmcp-bridge' ),
			'callback'               => array( __CLASS__, 'export_personal_data' ),
		);
		return $exporters;
	}

	/**
	 * Personal-data eraser registration.
	 *
	 * @param array $erasers Erasers.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers['goldtwmcp-audit'] = array(
			'eraser_friendly_name' => __( 'Goldnat AI Connect — AI activity', 'goldt-webmcp-bridge' ),
			'callback'             => array( __CLASS__, 'erase_personal_data' ),
		);
		return $erasers;
	}

	/**
	 * Exporter: the user's own rows.
	 *
	 * @param string $email E-mail.
	 * @param int    $page  Page.
	 * @return array
	 */
	public static function export_personal_data( $email, $page = 1 ) {
		$user = get_user_by( 'email', $email );
		if ( ! $user ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$per   = 200;
		$res   = self::query( array( 'user_id' => (int) $user->ID ), $per, ( max( 1, (int) $page ) - 1 ) * $per );
		$items = array();
		foreach ( $res['rows'] as $row ) {
			$items[] = array(
				'group_id'    => 'goldtwmcp-audit',
				'group_label' => __( 'AI activity', 'goldt-webmcp-bridge' ),
				'item_id'     => 'audit-' . $row['audit_id'],
				'data'        => array(
					array(
						'name'  => __( 'Date', 'goldt-webmcp-bridge' ),
						'value' => gmdate( 'Y-m-d H:i:s', (int) $row['log_date'] ),
					),
					array(
						'name'  => __( 'Tool', 'goldt-webmcp-bridge' ),
						'value' => $row['tool'],
					),
					array(
						'name'  => __( 'Result', 'goldt-webmcp-bridge' ),
						'value' => $row['outcome'],
					),
					array(
						'name'  => __( 'AI app', 'goldt-webmcp-bridge' ),
						'value' => $row['client_id'],
					),
					array(
						'name'  => __( 'IP address', 'goldt-webmcp-bridge' ),
						'value' => $row['ip_address'],
					),
					array(
						'name'  => __( 'Arguments', 'goldt-webmcp-bridge' ),
						'value' => (string) $row['args_summary'],
					),
				),
			);
		}
		return array(
			'data' => $items,
			'done' => count( $res['rows'] ) < $per,
		);
	}

	/**
	 * Eraser: delete the user's rows.
	 *
	 * @param string $email E-mail.
	 * @param int    $page  Page (unused).
	 * @return array
	 */
	public static function erase_personal_data( $email, $page = 1 ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Eraser callback signature.
		$user = get_user_by( 'email', $email );
		$n    = $user ? self::on_delete_user( (int) $user->ID ) : 0;
		return array(
			'items_removed'  => $n > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	/**
	 * Suggested privacy-policy text.
	 *
	 * @return void
	 */
	public static function privacy_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			__( 'Goldnat AI Connect', 'goldt-webmcp-bridge' ),
			wp_kses_post(
				sprintf(
					/* translators: 1: retention days, 2: undo days */
					__( 'When you connect an AI assistant to this site, every action it takes on your behalf is recorded in an activity log: the time, your user name, the AI app, the action, a shortened summary of its input with passwords and e-mail addresses masked, the result and your IP address. The log is kept for %1$d days; changes can be undone for %2$d days. You can see your own activity under Users › My AI activity. The log is deleted when your account is deleted.', 'goldt-webmcp-bridge' ),
					self::retention_days(),
					self::undo_days()
				)
			)
		);
	}

	/**
	 * Top-level manifest block (Servio: capabilities is a closed set, so it is its own object).
	 *
	 * @return array
	 */
	public static function manifest_block() {
		return array(
			'version'          => self::VERSION,
			'retention_days'   => self::retention_days(),
			'undo_window_days' => self::undo_days(),
			'list_tool'        => 'wordpress.listActionLog',
			'undo_tool'        => 'wordpress.undoAction',
			'audit_id_header'  => self::HEADER_AUDIT_ID,
			'member_page'      => admin_url( 'users.php?page=' . \GoldtWebMCP\Admin\Audit_Admin_Pages::MEMBER_SLUG ),
		);
	}
}
