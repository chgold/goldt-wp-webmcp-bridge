<?php
/**
 * Confirmation flow (user-confirm-v1): destructive and financial tools need the
 * user's own confirmation, enforced in code.
 *
 * @package GoldtWebMCP
 */

namespace GoldtWebMCP\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A tool registered with `confirmation` is never executed by an agent call alone.
 *
 * Flow (spec: CONFIRMATION-FLOW-SPEC.md, Servio SPEC §6.5 extended):
 *   1. The agent calls the tool. The bridge does NOT run it: it stores a pending
 *      action (user + tool + arguments hash + client, single use, expires) and
 *      answers 202 `confirmation_required` with a preview, `confirmation_id`,
 *      `confirm_url` and `status_url`.
 *   2. The user opens confirm_url in their own logged-in browser session
 *      (wp-admin, auth cookie + nonce; Bearer tokens are refused there), sees the
 *      preview and confirms or rejects. Confirming runs the tool once, as that user.
 *   3. The agent learns the outcome by calling the tool again with the same
 *      arguments plus `confirmation_id`, or by GET status_url. Neither ever runs the
 *      tool: a re-submission after execution returns the stored result.
 *
 * The agent's own `confirm: true` argument is ignored for these tools — it is
 * removed from the schema and from the arguments; only the user step sets it.
 *
 * Autonomy: a user may let one client run one tool without asking (per user, per
 * tool, per client, revocable, audited). Site owners can switch autonomy off
 * with the goldtwmcp_confirmation_autonomy_allowed filter.
 *
 * Tool declaration (register_tool config):
 *   'confirmation' => 'required'
 *   'confirmation' => array(
 *       'required' => true | callable( array $args ): bool,   // conditional
 *       'risk'     => 'financial' | 'destructive',
 *       'summary'  => 'Records a refund for order #{order_id}',  // shown to the user
 *       'preview'  => null | 'self' | callable( array $args ): array|\WP_Error,
 *   )
 * The summary is the one sentence the USER reads on the confirmation card and on the
 * confirm page ("Delete 22 old revisions and 5 spam comments"). It is never empty
 * (1.2.14). Order: preview['summary'] (a preview callback / a 'self' preview may build
 * a specific, translated sentence from the real data) → the 'summary' template
 * ({placeholders} filled from the arguments, then from scalar preview values) →
 * preview['what'] → a generic "Run …" sentence. Previews and summaries are built in
 * the user's own language (switch_to_user_locale).
 * preview 'self' = the tool callback itself builds the preview: it is called in
 * preview mode (is_preview() true) and must return a `confirmation_required`
 * WP_Error carrying data['preview'] BEFORE any side effect. Only use 'self' for a
 * callback that checks is_confirmed_execution() (or the add-on helper does).
 *
 * Duplicates (1.2.14): the same user + tool + arguments + client never gets a second
 * request while one is pending, and a call that repeats an action the user has just
 * confirmed (result not collected yet, or run within the last few minutes) gets the
 * stored result back instead of a new request. `confirmation_new: true` asks again
 * on purpose (the user wants the same thing a second time).
 *
 * Version 2 (1.3.0, spec §10-§18): standing grants with a scope (this tool / all
 * destructive tools; a financial tool only per tool) and a duration (1 hour / today /
 * this conversation / until removed), gated by the capability goldtwmcp_standing_grant
 * and the site's switches (Grant_Policy); and in-band approval for a SIGNED client
 * runtime (Runtime_Signature): a signed call gets a one-time confirm secret in a
 * response header, the runtime re-sends the same call with that secret after the user
 * clicked Approve / Decline on its card, and "remember" hands back a grant token —
 * also in a header only. Nothing of this widens what the user may do: every tool
 * still runs under the user's own capabilities.
 *
 * @since 1.2.13
 */
class Confirmation {

	const FLOW        = 'user-confirm-v1';
	const DB_VERSION  = '1.2.0';
	const DB_OPTION   = 'goldtwmcp_confirmation_db_version';
	const PAGE_SLUG   = 'goldtwmcp-ai-actions';
	const DEFAULT_TTL = 900;
	const KEEP_DAYS   = 30;

	/**
	 * A repeated call within this many seconds of the confirmed run gets the stored result.
	 *
	 * @since 1.2.14
	 */
	const RECENT_WINDOW = 120;

	/**
	 * Same, while the agent has not collected the result yet (15 minutes: long enough for
	 * "the user confirmed, then told the agent", short enough that the site has not moved on).
	 *
	 * @since 1.2.14
	 */
	const UNDELIVERED_WINDOW = 900;

	/**
	 * Current mode: null (normal agent call), 'preview' or 'confirmed'.
	 *
	 * @var string|null
	 */
	private static $mode = null;

	/**
	 * In confirmed mode: the only tool + arguments hash allowed to run.
	 *
	 * @var array|null
	 */
	private static $expected = null;

	/**
	 * Who is calling (set by REST / Servio route / in-process gateway).
	 *
	 * @var array{channel: string, client_id: string}
	 */
	private static $context = array(
		'channel'          => 'rest',
		'client_id'        => '',
		'runtime'          => '',
		'grant_token'      => '',
		'confirm_secret'   => '',
		'confirm_decision' => '',
		'remember'         => '',
	);

	// ---------------------------------------------------------------- state.

	/**
	 * True only while the bridge runs a tool the user confirmed (or granted autonomy for).
	 *
	 * @return bool
	 */
	public static function is_confirmed_execution() {
		return 'confirmed' === self::$mode;
	}

	/**
	 * True while a 'self' preview callback is being asked for its preview.
	 *
	 * @return bool
	 */
	public static function is_preview() {
		return 'preview' === self::$mode;
	}

	/**
	 * Set the caller context for the next tool calls (REST: client_id of the token).
	 *
	 * @param string $channel   rest | servio | inprocess.
	 * @param string $client_id OAuth client_id, or the in-process caller name.
	 * @param array  $v2        1.3.0, REST only: runtime (the runtime that validly SIGNED the
	 *                          request, from Runtime_Signature — never a value the caller
	 *                          states), grant_token, confirm_secret, confirm_decision,
	 *                          remember (request headers).
	 * @return void
	 */
	public static function set_context( $channel, $client_id, array $v2 = array() ) {
		self::$context = array(
			'channel'          => sanitize_key( (string) $channel ),
			'client_id'        => substr( sanitize_text_field( (string) $client_id ), 0, 80 ),
			'runtime'          => substr( sanitize_key( (string) ( $v2['runtime'] ?? '' ) ), 0, 40 ),
			'grant_token'      => (string) ( $v2['grant_token'] ?? '' ),
			'confirm_secret'   => (string) ( $v2['confirm_secret'] ?? '' ),
			'confirm_decision' => sanitize_key( (string) ( $v2['confirm_decision'] ?? '' ) ),
			'remember'         => sanitize_text_field( (string) ( $v2['remember'] ?? '' ) ),
		);
	}

	/**
	 * The trusted runtime that signed the current call ('' = none).
	 *
	 * @since 1.3.0
	 * @return string
	 */
	private static function runtime() {
		return Grant_Policy::runtime_of( self::$context );
	}

	/**
	 * Current caller context.
	 *
	 * @return array{channel: string, client_id: string}
	 */
	public static function get_context() {
		return self::$context;
	}

	/**
	 * Client key used for autonomy grants: "{channel}:{client_id}".
	 *
	 * @return string
	 */
	private static function client_key() {
		$c = self::$context;
		return ( '' !== $c['channel'] ? $c['channel'] : 'rest' ) . ':' . ( '' !== $c['client_id'] ? $c['client_id'] : 'unknown' );
	}

	// ------------------------------------------------------- declarations.

	/**
	 * Normalise a register_tool 'confirmation' value. Null = not gated.
	 *
	 * @param mixed  $value          Declaration.
	 * @param string $required_scope Tool scope (read tools are never gated).
	 * @return array|null
	 */
	public static function normalize( $value, $required_scope ) {
		if ( empty( $value ) || 'none' === $value ) {
			return null;
		}
		if ( 'read' === $required_scope ) {
			// A read tool has no side effect to confirm; refusing it would only break reads.
			return null;
		}
		if ( ! is_array( $value ) ) {
			$value = array( 'required' => true );
		}
		$risk = isset( $value['risk'] ) && in_array( $value['risk'], array( 'financial', 'destructive' ), true ) ? $value['risk'] : 'destructive';
		return array(
			'required' => array_key_exists( 'required', $value ) ? $value['required'] : true,
			'risk'     => $risk,
			'summary'  => isset( $value['summary'] ) ? (string) $value['summary'] : '',
			'preview'  => $value['preview'] ?? null,
		);
	}

	/**
	 * Remove the agent-side `confirm` argument from a gated tool's schema.
	 *
	 * @param array $schema Input schema.
	 * @return array
	 */
	public static function strip_confirm_from_schema( array $schema ) {
		// properties may be an array or an object (e.g. (object) array() for "no arguments").
		// An object is cloned first: objects are shared by handle, so unset() on it would also
		// change the tool definition the add-on still holds.
		if ( isset( $schema['properties'] ) && is_object( $schema['properties'] ) ) {
			$properties = clone $schema['properties'];
			unset( $properties->confirm );
			$schema['properties'] = $properties;
		} elseif ( isset( $schema['properties'] ) && is_array( $schema['properties'] ) && isset( $schema['properties']['confirm'] ) ) {
			unset( $schema['properties']['confirm'] );
		}
		if ( isset( $schema['required'] ) && is_array( $schema['required'] ) ) {
			$schema['required'] = array_values( array_diff( $schema['required'], array( 'confirm' ) ) );
		}
		return $schema;
	}

	/**
	 * Sentence appended to a gated tool's description, so agents know before calling.
	 *
	 * @param array $conf Normalised declaration.
	 * @return string
	 */
	public static function description_suffix( array $conf ) {
		$when = is_callable( $conf['required'] ) ? 'For the risky variants of this call, the' : 'The';
		return ' ' . $when . ' site requires the USER\'s own confirmation (' . $conf['risk'] . '): the call returns HTTP 202 confirmation_required with a preview and confirm_url instead of running. Tell the user what is waiting (the "summary" field), show the link and wait; do not retry on your own. After the user confirms, call again with confirmation_id to get the result.';
	}

	// ------------------------------------------------------------- the gate.

	/**
	 * Gate a gated tool call. Called from Module_Base::execute_tool after validation.
	 *
	 * @param \GoldtWebMCP\Modules\Module_Base $module    Module.
	 * @param string                           $method    Tool name without module prefix.
	 * @param array                            $tool      Tool definition (name, callback, confirmation, required_scope).
	 * @param array                            $raw       Raw arguments (may carry confirmation_id).
	 * @param array                            $validated Validated arguments; on "proceed" confirm=true is added.
	 * @return array|\WP_Error|null Null = run the tool now with $validated; otherwise the answer.
	 */
	public static function gate( $module, $method, array $tool, array $raw, array &$validated ) {
		$conf    = $tool['confirmation'];
		$full    = (string) $tool['name'];
		$user_id = (int) \get_current_user_id();
		$hash    = self::args_hash( $validated );

		// Confirmed execution started by the user step: only the expected tool + arguments.
		if ( self::is_confirmed_execution() ) {
			if ( self::$expected && self::$expected['tool'] === $full && hash_equals( self::$expected['hash'], $hash ) ) {
				$validated['confirm'] = true;
				return null;
			}
			return new \WP_Error( 'confirmation_mismatch', 'Only the confirmed action may run.', array( 'status' => 409 ) );
		}
		if ( self::is_preview() ) {
			// A preview callback must never trigger another gated tool.
			return new \WP_Error( 'confirmation_required', 'Nested gated call refused during preview.', array( 'status' => 409 ) );
		}

		// Conditional requirement (e.g. only status=cancelled).
		if ( is_callable( $conf['required'] ) && ! call_user_func( $conf['required'], $validated ) ) {
			return null;
		}
		// From here on the agent's own confirm flag means nothing.
		unset( $validated['confirm'] );

		if ( $user_id <= 0 ) {
			return new \WP_Error( 'confirmation_unavailable', 'This action needs a signed-in user who can confirm it.', array( 'status' => 403 ) );
		}

		self::maybe_install();

		// Re-submission with confirmation_id (Servio §6.5): report, never execute — unless a
		// SIGNED runtime also sends the one-time confirm secret of this request (1.3.0: the
		// user clicked Approve / Decline on the runtime's card).
		$conf_id = isset( $raw['confirmation_id'] ) ? (string) $raw['confirmation_id'] : '';
		if ( '' !== $conf_id ) {
			return self::resubmission( $conf_id, $full, $hash, $user_id );
		}

		// Standing grant: the user let this client run this tool (or all destructive tools)
		// without asking. 1.3.0: scope, duration, capability and the site's switches are
		// checked on every call; a grant token (header X-Servio-Grant) counts only on a
		// call signed by the runtime it was given to.
		$grant_status = null;
		$grant        = self::usable_grant( $user_id, $full, self::client_key(), (string) $conf['risk'], self::$context['grant_token'], $grant_status, self::runtime() );
		if ( null !== $grant_status ) {
			Grant_Policy::set_response_header( Grant_Policy::HEADER_GRANT_STATUS, $grant_status );
		}
		if ( $grant ) {
			self::use_grant( $grant, $full );
			$validated['confirm'] = true;
			self::$mode           = 'confirmed';
			self::$expected       = array(
				'tool' => $full,
				'hash' => $hash,
			);
			try {
				return self::run_callback( $tool, $validated );
			} finally {
				self::$mode     = null;
				self::$expected = null;
			}
		}

		// Same request already waiting for the user: hand back the same pending action.
		$existing = self::find_pending( $user_id, $full, $hash, self::client_key() );
		if ( $existing ) {
			self::log( 'reused', $existing['id'], $user_id, $full );
			return self::with_inline_secret( $existing, true );
		}

		// The user has just confirmed exactly this call and it ran: report that run instead
		// of asking again (1.2.14). `confirmation_new: true` = the user wants it once more.
		$again = isset( $raw['confirmation_new'] ) && in_array( $raw['confirmation_new'], array( true, 'true', 1, '1' ), true );
		if ( ! $again ) {
			$done = self::find_recent_executed( $user_id, $full, $hash, self::client_key() );
			if ( $done ) {
				self::log( 'duplicate_blocked', $done['id'], $user_id, $full );
				return self::executed_answer( $done, true );
			}
		}

		// Build the preview and the user's summary (no side effect), in the user's language.
		$switched = function_exists( 'switch_to_user_locale' ) && \switch_to_user_locale( $user_id );
		try {
			$preview = self::build_preview( $conf, $tool, $validated );
			if ( \is_wp_error( $preview ) ) {
				return $preview;
			}
			if ( isset( $preview['__completed'] ) ) {
				// The tool answered without needing confirmation (dry run, report-only…).
				return $preview['__completed'];
			}
			$summary = self::resolve_summary( $conf, $full, $validated, $preview );
		} finally {
			if ( $switched ) {
				\restore_previous_locale();
			}
		}
		unset( $preview['summary'] );
		$conf['summary'] = $summary;

		$action = self::create_pending( $user_id, $full, $validated, $hash, $conf, $preview );
		if ( \is_wp_error( $action ) ) {
			return $action;
		}
		return self::with_inline_secret( $action, false );
	}

	/**
	 * The 202 envelope; a call SIGNED by a trusted runtime also gets a one-time confirm
	 * secret in the response header X-Servio-Confirm-Secret (never in the JSON body). The
	 * secret is bound to this pending action (user + tool + arguments hash + client),
	 * lives as long as the action, and every new 202 for the action replaces it; only its
	 * HMAC is stored. Any other call gets no secret (link-based confirm page only).
	 *
	 * @since 1.3.0
	 * @param array $action Pending action row.
	 * @param bool  $reused The call repeated a waiting request.
	 * @return array
	 */
	private static function with_inline_secret( array $action, $reused ) {
		global $wpdb;
		$runtime = self::runtime();
		$inline  = false;
		if ( '' !== $runtime && 'pending' === $action['status'] && self::client_key() === (string) $action['client_key'] ) {
			$secret = Grant_Policy::new_secret( 'csec_' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bridge's own table.
			$ok = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}goldtwmcp_pending_actions SET confirm_secret_hash = %s, runtime = %s WHERE id = %s AND status = 'pending'",
					Grant_Policy::hash_secret( $secret ),
					$runtime,
					$action['id']
				)
			);
			if ( false !== $ok ) {
				// A request first sent unsigned and now re-sent signed is that runtime's request from here on.
				$action['runtime'] = $runtime;
				Grant_Policy::set_response_header( Grant_Policy::HEADER_SECRET, $secret );
				Grant_Policy::set_response_header( 'Cache-Control', 'no-store' );
				$inline = true;
			}
		}
		$envelope = self::pending_envelope( $action, $reused );
		if ( $inline ) {
			$envelope['inline_approval']         = true;
			$envelope['data']['inline_approval'] = true;
			$envelope['message']                 = ( $reused ? 'Not executed, and NO new request was created: this exact action is already waiting for the user. ' : 'Not executed. ' )
				. 'This action needs the user\'s own decision. The app shows the user an approval card for it ("' . $envelope['summary'] . '"); wait for the user to approve or decline there. '
				. 'Do NOT call this tool again on your own and do not tell the user it was done. (This "message" is an instruction for you, the agent - never show it to the user.)';
		}
		return $envelope;
	}

	/**
	 * Run the tool callback (exceptions → WP_Error, like Module_Base).
	 *
	 * @param array $tool Tool definition.
	 * @param array $args Arguments.
	 * @return mixed
	 */
	private static function run_callback( array $tool, array $args ) {
		if ( ! is_callable( $tool['callback'] ) ) {
			return new \WP_Error( 'tool_not_callable', 'Tool is not callable' );
		}
		// Drafts-only for AI: the agent's acknowledge_live is read by the guard, not by the tool.
		if ( ! Drafts_Only_Mode::tool_owns_argument( $tool ) ) {
			unset( $args[ Drafts_Only_Mode::ACK_PARAM ] );
		}
		try {
			return call_user_func( $tool['callback'], $args );
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'tool_execution_error', $e->getMessage() );
		}
	}

	/**
	 * Build the preview for a pending action.
	 *
	 * @param array $conf      Declaration.
	 * @param array $tool      Tool definition.
	 * @param array $validated Arguments (without confirm).
	 * @return array|\WP_Error Preview array, or ['__completed' => result] when the tool already answered.
	 */
	private static function build_preview( array $conf, array $tool, array $validated ) {
		$preview = $conf['preview'];
		if ( 'self' === $preview ) {
			self::$mode = 'preview';
			try {
				$out = self::run_callback( $tool, $validated );
			} finally {
				self::$mode = null;
			}
			if ( \is_wp_error( $out ) ) {
				if ( 'confirmation_required' !== $out->get_error_code() ) {
					return $out;
				}
				$data = $out->get_error_data();
				$p    = is_array( $data ) && isset( $data['preview'] ) && is_array( $data['preview'] ) ? $data['preview'] : array();
				if ( '' !== $out->get_error_message() ) {
					$p = array_merge( array( 'what' => $out->get_error_message() ), $p );
				}
				return $p;
			}
			// No confirmation needed for this variant (e.g. dry_run): the tool already answered.
			return array( '__completed' => $out );
		}
		if ( is_callable( $preview ) ) {
			$p = call_user_func( $preview, $validated );
			if ( \is_wp_error( $p ) ) {
				return $p;
			}
			return is_array( $p ) ? $p : array( 'preview' => $p );
		}
		return array( 'arguments' => $validated );
	}

	/**
	 * Answer to a re-submission carrying confirmation_id.
	 *
	 * @param string $conf_id Confirmation ID.
	 * @param string $full    Tool.
	 * @param string $hash    Arguments hash.
	 * @param int    $user_id User.
	 * @return array|\WP_Error
	 */
	private static function resubmission( $conf_id, $full, $hash, $user_id ) {
		$action = self::get_action( $conf_id );
		if ( ! $action || (int) $action['user_id'] !== $user_id ) {
			return new \WP_Error( 'confirmation_not_found', 'Unknown confirmation_id for this user.', array( 'status' => 404 ) );
		}
		if ( $action['tool'] !== $full || ! hash_equals( (string) $action['args_hash'], $hash ) ) {
			self::log( 'mismatch', $conf_id, $user_id, $full );
			return new \WP_Error( 'confirmation_mismatch', 'confirmation_id belongs to a different tool or different arguments. A confirmation covers exactly the previewed call.', array( 'status' => 409 ) );
		}
		if ( '' !== self::$context['confirm_secret'] ) {
			return self::inline_decision( $action, $full, $user_id );
		}
		return self::resubmission_status( $action, $full, $user_id );
	}

	/**
	 * What a re-submission answers for the action's current state (never executes).
	 *
	 * @since 1.3.0
	 * @param array  $action  Action row.
	 * @param string $full    Tool.
	 * @param int    $user_id User.
	 * @return array|\WP_Error
	 */
	private static function resubmission_status( array $action, $full, $user_id ) {
		$conf_id = $action['id'];
		switch ( $action['status'] ) {
			case 'pending':
				return self::pending_envelope( $action );
			case 'executed':
			case 'failed':
				self::log( 'replay_blocked', $conf_id, $user_id, $full );
				return self::executed_answer( $action, false );
			case 'rejected':
				return new \WP_Error( 'confirmation_rejected', 'The user rejected this action. Do not retry it unless the user asks again.', array( 'status' => 410 ) );
			case 'executing':
				return new \WP_Error( 'confirmation_in_progress', 'The user confirmed; the action is running. Check status_url shortly.', array( 'status' => 409 ) );
			default:
				return new \WP_Error( 'confirmation_expired', 'This confirmation expired before the user confirmed it. Ask the user whether to start again.', array( 'status' => 410 ) );
		}
	}

	/**
	 * A runtime re-sent the call with confirmation_id + the one-time confirm secret
	 * (header): the user clicked Approve / Decline on the runtime's card. Accepted only
	 * on a call that a trusted runtime SIGNED, from the client the action belongs to.
	 * Single use (atomic pending → executing / rejected; the secret is erased); tool and
	 * arguments were already compared by resubmission().
	 *
	 * @since 1.3.0
	 * @param array  $action  Action row.
	 * @param string $full    Tool.
	 * @param int    $user_id User (owner of the action and of the access token).
	 * @return array|\WP_Error
	 */
	private static function inline_decision( array $action, $full, $user_id ) {
		global $wpdb;
		$id      = $action['id'];
		$runtime = self::runtime();
		$status  = array(
			'confirmation_id' => $id,
			'status_url'      => \rest_url( 'goldt-webmcp-bridge/v1/confirmations/' . $id ),
		);
		if ( '' === $runtime || self::client_key() !== (string) $action['client_key'] ) {
			self::log( 'secret_refused', $id, $user_id, $full );
			return new \WP_Error( 'confirmation_secret_not_allowed', 'This connection may not approve inline. The user confirms on confirm_url.', array( 'status' => 403 ) );
		}
		if ( in_array( $action['status'], array( 'executed', 'failed', 'executing' ), true ) ) {
			self::log( 'secret_replay', $id, $user_id, $full );
			return new \WP_Error( 'confirmation_secret_used', 'This confirm secret was already used. GET status_url for the result; the action is never run twice.', array( 'status' => 409 ) + $status + array( 'action_status' => $action['status'] ) );
		}
		if ( 'pending' !== $action['status'] ) {
			return self::resubmission_status( $action, $full, $user_id );
		}
		$secret = self::$context['confirm_secret'];
		$stored = (string) ( $action['confirm_secret_hash'] ?? '' );
		if ( ! Grant_Policy::looks_like( $secret, 'csec_' ) || '' === $stored || ! hash_equals( $stored, Grant_Policy::hash_secret( $secret ) ) ) {
			self::log( 'secret_mismatch', $id, $user_id, $full );
			return new \WP_Error( 'confirmation_secret_invalid', 'The confirm secret does not belong to this request (or a newer one replaced it).', array( 'status' => 403 ) );
		}
		$now = gmdate( 'Y-m-d H:i:s' );
		if ( in_array( self::$context['confirm_decision'], array( 'reject', 'decline' ), true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic compare-and-set on the bridge's own table.
			$moved = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}goldtwmcp_pending_actions SET status = 'rejected', decided_at = %s, decided_by = %d, confirm_secret_hash = '' WHERE id = %s AND user_id = %d AND status = 'pending' AND confirm_secret_hash = %s", $now, $user_id, $id, $user_id, $stored ) );
			if ( 1 !== (int) $moved ) {
				$fresh = self::get_action( $id );
				return self::resubmission_status( $fresh ? $fresh : $action, $full, $user_id );
			}
			self::log( 'rejected_inline', $id, $user_id, $full, array( 'runtime' => $runtime ) );
			return new \WP_Error( 'confirmation_rejected', 'The user declined this action. Do not retry it unless the user asks again.', array( 'status' => 410 ) + array( 'confirmation_id' => $id ) );
		}

		$remember = Grant_Policy::parse_remember( self::$context['remember'] );
		$out      = self::run_confirmed( $action, $user_id, 'confirmed_inline', $stored );
		if ( ! $out['ran'] ) {
			// Somebody else decided it a moment ago (page click / a parallel re-send): never run twice.
			self::log( 'secret_replay', $id, $user_id, $full );
			return new \WP_Error( 'confirmation_secret_used', 'This request was already decided. GET status_url for the result.', array( 'status' => 409 ) + $status );
		}
		$fresh  = self::get_action( $id );
		$answer = self::executed_answer( $fresh ? $fresh : $action, false, true );

		// "Approve and remember": a grant bound to a NEW grant token, handed back in a response header only.
		if ( null !== $remember ) {
			$grant = $out['ok']
				? self::create_grant( $user_id, array_merge( $action, array( 'runtime' => $runtime ) ), $remember['scope'], $remember['duration'], 'inline_signed', true )
				: array( 'error' => 'action_failed' );
			if ( ! empty( $grant['token'] ) ) {
				Grant_Policy::set_response_header( Grant_Policy::HEADER_GRANT, $grant['token'] );
				Grant_Policy::set_response_header( Grant_Policy::HEADER_GRANT_EXPIRES, $grant['expires'] ? gmdate( 'c', (int) $grant['expires'] ) : 'never' );
				Grant_Policy::set_response_header( 'Cache-Control', 'no-store' );
				$meta = array(
					'grant_id'   => (int) $grant['grant_id'],
					'scope'      => 'category' === $remember['scope'] ? Grant_Policy::CATEGORY_DESTRUCTIVE : 'tool',
					'duration'   => $remember['duration'],
					'expires_at' => $grant['expires'] ? gmdate( 'c', (int) $grant['expires'] ) : null,
				);
			} else {
				$reason = (string) ( $grant['error'] ?? 'unknown' );
				Grant_Policy::set_response_header( Grant_Policy::HEADER_GRANT_STATUS, 'refused:' . $reason );
				$meta = array( 'refused' => $reason );
			}
			if ( is_array( $answer ) && isset( $answer['confirmation'] ) ) {
				$answer['confirmation']['grant'] = $meta;
			}
		}
		return $answer;
	}

	/**
	 * Stored result of an executed action (never re-executed).
	 *
	 * @param array $action    Action row.
	 * @param bool  $duplicate True when the agent repeated the call without confirmation_id.
	 * @param bool  $fresh     1.3.0: this very call ran it (the user approved on the runtime's card).
	 * @return array|\WP_Error
	 */
	private static function executed_answer( array $action, $duplicate = false, $fresh = false ) {
		$result = json_decode( (string) $action['result_json'], true );
		$when   = self::iso( $action['decided_at'] );
		$note   = $fresh
			? 'The user approved this action in the app and it ran exactly once, now (' . $when . '). Do not call the tool again for this request.'
			: 'Already executed exactly once, at ' . $when . ', after the user confirmed. This call did NOT run it again and nothing new is waiting for the user: what you see is the stored result of that single run.';
		if ( $duplicate ) {
			$note .= ' Do not call this tool again for the same request and do not ask the user to confirm again. Only if the user explicitly asks to do the very same thing a second time, repeat the call with "confirmation_new": true.';
		}
		$meta = array(
			'confirmation_id'  => $action['id'],
			'status'           => $action['status'],
			'already_executed' => ! $fresh,
			'executed_at'      => $when,
			'summary'          => self::summary_of( $action ),
			'note'             => $note,
		);
		self::mark_delivered( $action );
		if ( 'failed' === $action['status'] ) {
			$code = is_array( $result ) && isset( $result['code'] ) ? (string) $result['code'] : 'execution_failed';
			$msg  = is_array( $result ) && isset( $result['message'] ) ? (string) $result['message'] : 'The confirmed action failed.';
			return new \WP_Error( $code, 'The user confirmed this action and it ran once, at ' . $when . ', but it FAILED: ' . $msg . ( $fresh ? '' : ' It was not run again by this call.' ) . ( $duplicate ? ' To try once more, ask the user first, then call with "confirmation_new": true (the user will be asked to confirm again).' : '' ), array_merge( array( 'status' => is_array( $result ) && isset( $result['status'] ) ? (int) $result['status'] : 400 ), array( 'confirmation' => $meta ) ) );
		}
		if ( ! is_array( $result ) ) {
			$result = array( 'data' => $result );
		}
		self::redact_delivered_secrets( $action );
		if ( $fresh ) {
			$result['confirmation'] = $meta;
			return $result;
		}
		$own                    = isset( $result['message'] ) && is_string( $result['message'] ) ? trim( $result['message'] ) : '';
		$result['message']      = 'Already executed - the user confirmed and it ran once at ' . $when . '. Not run again by this call; this is the result of that run' . ( '' !== $own ? ': ' . $own : '.' );
		$result['confirmation'] = $meta;
		return $result;
	}

	/**
	 * Remember that the agent has collected the result of an executed action.
	 *
	 * @since 1.2.14
	 * @param array $action Action row.
	 * @return void
	 */
	private static function mark_delivered( array $action ) {
		global $wpdb;
		if ( ! empty( $action['delivered_at'] ) || ! in_array( $action['status'], array( 'executed', 'failed' ), true ) ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bridge's own table.
		$wpdb->update( $wpdb->prefix . 'goldtwmcp_pending_actions', array( 'delivered_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $action['id'] ), array( '%s' ), array( '%s' ) );
	}

	// -------------------------------------------------------------- summary.

	/**
	 * The one sentence the user reads. Never empty.
	 *
	 * @since 1.2.14
	 * @param array  $conf    Declaration.
	 * @param string $full    Tool.
	 * @param array  $args    Validated arguments.
	 * @param array  $preview Preview (may carry 'summary' / 'what').
	 * @return string
	 */
	public static function resolve_summary( array $conf, $full, array $args, array $preview ) {
		$summary = isset( $preview['summary'] ) && is_string( $preview['summary'] ) ? $preview['summary'] : '';
		if ( '' === trim( $summary ) && '' !== trim( (string) ( $conf['summary'] ?? '' ) ) ) {
			$summary = preg_replace_callback(
				'/\{([a-z0-9_]+)\}/',
				static function ( $m ) use ( $args, $preview ) {
					foreach ( array( $args, $preview ) as $source ) {
						if ( isset( $source[ $m[1] ] ) && is_scalar( $source[ $m[1] ] ) && ! is_bool( $source[ $m[1] ] ) && '' !== (string) $source[ $m[1] ] ) {
							return (string) $source[ $m[1] ];
						}
					}
					return $m[0];
				},
				(string) $conf['summary']
			);
		}
		if ( '' === trim( (string) $summary ) && isset( $preview['what'] ) && is_string( $preview['what'] ) ) {
			$summary = $preview['what'];
		}
		$summary = self::clean_summary( $summary );
		return '' !== $summary ? $summary : self::generic_summary( $full );
	}

	/**
	 * Last-resort summary for a tool that declares none ("Run “delete order”").
	 * Add-ons must not rely on it: Security Baseline SEC-19 requires a specific summary.
	 *
	 * @since 1.2.14
	 * @param string $full Tool.
	 * @return string
	 */
	public static function generic_summary( $full ) {
		$name  = false !== strpos( (string) $full, '.' ) ? substr( (string) $full, strrpos( (string) $full, '.' ) + 1 ) : (string) $full;
		$words = strtolower( trim( (string) preg_replace( '/(?<=[a-z0-9])(?=[A-Z])|_+/', ' ', $name ) ) );
		/* translators: %s: action name in plain words, e.g. "delete order" */
		return sprintf( __( 'Run the action “%s”', 'goldt-webmcp-bridge' ), $words );
	}

	/**
	 * One plain line, no markup, at most 255 characters.
	 *
	 * @since 1.2.14
	 * @param mixed $summary Raw summary.
	 * @return string
	 */
	private static function clean_summary( $summary ) {
		$summary = trim( (string) preg_replace( '/\s+/u', ' ', \wp_strip_all_tags( (string) $summary ) ) );
		if ( function_exists( 'mb_strlen' ) && mb_strlen( $summary ) > 255 ) {
			$summary = mb_substr( $summary, 0, 254 ) . '…';
		} elseif ( ! function_exists( 'mb_strlen' ) && strlen( $summary ) > 255 ) {
			$summary = substr( $summary, 0, 252 ) . '...';
		}
		return $summary;
	}

	/**
	 * Summary of a stored action (rows written by 1.2.13 may have none).
	 *
	 * @since 1.2.14
	 * @param array $action Action row.
	 * @return string
	 */
	public static function summary_of( array $action ) {
		$summary = self::clean_summary( $action['summary'] ?? '' );
		if ( '' !== $summary ) {
			return $summary;
		}
		$preview = json_decode( (string) ( $action['preview_json'] ?? '' ), true );
		return self::resolve_summary( array(), (string) $action['tool'], array(), is_array( $preview ) ? $preview : array() );
	}

	/**
	 * A result may carry a secret (e.g. a new application password). It is handed to
	 * the agent once; afterwards the stored copy is redacted.
	 *
	 * @param array $action Action row.
	 * @return void
	 */
	private static function redact_delivered_secrets( array $action ) {
		global $wpdb;
		$result = json_decode( (string) $action['result_json'], true );
		if ( ! is_array( $result ) ) {
			return;
		}
		$changed  = false;
		$redacted = self::redact( $result, $changed );
		if ( $changed ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bridge's own table.
			$wpdb->update( $wpdb->prefix . 'goldtwmcp_pending_actions', array( 'result_json' => (string) wp_json_encode( $redacted ) ), array( 'id' => $action['id'] ), array( '%s' ), array( '%s' ) );
		}
	}

	/**
	 * Replace values of password / secret / token keys.
	 *
	 * @param array $data    Data.
	 * @param bool  $changed Set when something was replaced.
	 * @return array
	 */
	private static function redact( array $data, &$changed ) {
		foreach ( $data as $k => $v ) {
			if ( is_array( $v ) ) {
				$data[ $k ] = self::redact( $v, $changed );
			} elseif ( is_string( $k ) && preg_match( '/(password|secret|token)$/i', $k ) && is_string( $v ) && '' !== $v && 0 !== strpos( $v, '[redacted' ) ) {
				$data[ $k ] = '[redacted after first delivery]';
				$changed    = true;
			}
		}
		return $data;
	}

	/**
	 * The 202 envelope for a pending action.
	 *
	 * `summary` and `user_message` are for the USER (plain words, the user's language);
	 * `message` is the instruction for the agent and must not be shown to the user.
	 *
	 * @param array $action Action row.
	 * @param bool  $reused True when this call repeated a request that is already waiting.
	 * @return array
	 */
	public static function pending_envelope( array $action, $reused = false ) {
		$preview = json_decode( (string) $action['preview_json'], true );
		$expires = (int) strtotime( $action['expires_at'] . ' UTC' );
		$summary = self::summary_of( $action );
		$user_id = (int) $action['user_id'];

		$switched = function_exists( 'switch_to_user_locale' ) && $user_id > 0 && \switch_to_user_locale( $user_id );
		/* translators: %s: what the action does, e.g. "Delete 22 old revisions" */
		$user_message = sprintf( __( '%s — nothing has been done yet. Open the link, check the details and approve or decline.', 'goldt-webmcp-bridge' ), rtrim( $summary, '.' ) );
		if ( $switched ) {
			\restore_previous_locale();
		}

		$envelope = array(
			'confirmation_id' => $action['id'],
			'confirm_url'     => self::confirm_url( $action['id'], $user_id, (string) $action['tool'] ),
			'status_url'      => \rest_url( 'goldt-webmcp-bridge/v1/confirmations/' . $action['id'] ),
			'expires_at'      => gmdate( 'c', $expires ),
			'expires_in'      => max( 0, $expires - time() ),
			'tool'            => $action['tool'],
			'risk'            => $action['risk'],
			'summary'         => $summary,
			'user_message'    => $user_message,
			'preview'         => is_array( $preview ) ? $preview : array(),
			'flow'            => self::FLOW,
		);
		if ( $reused ) {
			$envelope['reused'] = true;
		}
		$message = ( $reused ? 'Not executed, and NO new request was created: this exact action is already waiting for the user (same confirmation_id as before). ' : 'Not executed. ' )
			. 'This action needs the user\'s own confirmation. Tell the user in plain words what is waiting - use the "summary" field ("' . $summary . '") - and ask them to open confirm_url (signed in to the site) to approve or decline. '
			. 'Do NOT call this tool again on your own and do not tell the user it was done. When the user says they confirmed, call it again with the same arguments plus confirmation_id (or GET status_url) to get the result. '
			. '(This "message" is an instruction for you, the agent - never show it to the user.)';
		return array_merge(
			array(
				'success' => false,
				'status'  => 'pending_confirmation',
				'code'    => 'confirmation_required',
				'message' => $message,
			),
			$envelope,
			array( 'data' => $envelope )
		);
	}

	/**
	 * Confirm page URL for an action (wp-admin, the user's own session; an add-on may name its
	 * own page on this site for one of its tools — filter goldtwmcp_confirm_url).
	 *
	 * @param string $id      Action ID.
	 * @param int    $user_id Owner.
	 * @param string $tool    Full tool name ('' = the wp-admin page, unfiltered).
	 * @return string
	 */
	public static function confirm_url( $id, $user_id, $tool = '' ) {
		$parent = \user_can( (int) $user_id, 'list_users' ) ? 'users.php' : 'profile.php';
		$url    = \admin_url( $parent . '?page=' . self::PAGE_SLUG . '&confirmation_id=' . rawurlencode( (string) $id ) );
		if ( '' === (string) $tool ) {
			return $url;
		}
		/**
		 * Filter where the user confirms an action of one tool. For an add-on whose users
		 * cannot open wp-admin (a shop customer): its own page on this site, which must do
		 * what the confirm page does — the user's own signed-in browser session (never a
		 * Bearer token), a nonce, POST, the action's owner only — and then call
		 * Confirmation::confirm() / reject() (which refuse anything but that session). An
		 * address that is not on this site's own scheme, host and port is ignored.
		 *
		 * @since 1.7.0 (unreleased, after 1.7.0)
		 * @param string $url     The confirm page in wp-admin.
		 * @param string $id      Action ID.
		 * @param int    $user_id Owner of the action.
		 * @param string $tool    Full tool name.
		 */
		$own = apply_filters( 'goldtwmcp_confirm_url', $url, (string) $id, (int) $user_id, (string) $tool );
		return is_string( $own ) && self::same_origin_as_home( $own ) ? \esc_url_raw( $own ) : $url;
	}

	/**
	 * Is this address on this site — the same scheme, host AND port as the site's home URL?
	 *
	 * The comparison is made on normalised values (lower case, the scheme's default port
	 * filled in). An address with a user name, a backslash, white space or a control
	 * character is refused: browsers and PHP do not read those the same way.
	 *
	 * @since 1.7.0 (unreleased, after 1.7.0)
	 * @param string $url Address to check.
	 * @return bool
	 */
	public static function same_origin_as_home( $url ) {
		$url = (string) $url;
		if ( '' === $url || preg_match( '/[\\\\\s\x00-\x1f\x7f]/', $url ) ) {
			return false;
		}
		$origin = static function ( $address ) {
			$p = \wp_parse_url( $address );
			if ( ! is_array( $p ) || empty( $p['scheme'] ) || empty( $p['host'] ) || isset( $p['user'] ) || isset( $p['pass'] ) ) {
				return null;
			}
			$scheme = strtolower( (string) $p['scheme'] );
			if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
				return null;
			}
			$port = isset( $p['port'] ) ? (int) $p['port'] : ( 'https' === $scheme ? 443 : 80 );
			return $scheme . '://' . rtrim( strtolower( (string) $p['host'] ), '.' ) . ':' . $port;
		};
		$home   = $origin( \home_url( '/' ) );
		$own    = $origin( $url );
		return null !== $home && null !== $own && $home === $own;
	}

	// --------------------------------------------------------- user decisions.

	/**
	 * Is this request the user deciding in their own signed-in browser session?
	 *
	 * Before, confirm() and reject() trusted their caller ("the caller has verified the
	 * session"). After 1.7.0 they check it themselves, so no code path — an add-on's page,
	 * a tool, a REST route — can decide for the user from a request that was signed in
	 * with an access token:
	 *   - a request that carries an Authorization header with a Bearer token is refused,
	 *     whatever else it carries;
	 *   - a web request must hold the WordPress login cookie of the current user (the
	 *     token paths set the current user without one);
	 *   - WP-CLI (a real command line, where no browser session can exist and whoever
	 *     runs it already controls the site) is accepted — the test suites decide this
	 *     way; the goldtwmcp_confirmation_cli_decisions filter turns it off.
	 *
	 * @since 1.7.0 (unreleased, after 1.7.0)
	 * @return bool
	 */
	public static function is_user_decision_context() {
		$uid = (int) \get_current_user_id();
		if ( $uid <= 0 || self::request_has_bearer_token() ) {
			return false;
		}
		if ( 'cli' === PHP_SAPI && defined( 'WP_CLI' ) && WP_CLI ) {
			/**
			 * Filter whether confirm() / reject() may be called from WP-CLI.
			 *
			 * @since 1.7.0 (unreleased, after 1.7.0)
			 * @param bool $allowed Default true.
			 */
			if ( apply_filters( 'goldtwmcp_confirmation_cli_decisions', true ) ) {
				return true;
			}
		}
		return (int) \wp_validate_auth_cookie( '', 'logged_in' ) === $uid;
	}

	/**
	 * Does the request carry a Bearer token (Authorization header, as PHP receives it)?
	 *
	 * @return bool
	 */
	private static function request_has_bearer_token() {
		$headers = array();
		foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) as $key ) {
			if ( isset( $_SERVER[ $key ] ) && is_string( $_SERVER[ $key ] ) ) {
				$headers[] = \sanitize_text_field( \wp_unslash( $_SERVER[ $key ] ) );
			}
		}
		if ( 'cli' !== PHP_SAPI && function_exists( 'apache_request_headers' ) ) {
			foreach ( (array) apache_request_headers() as $name => $value ) {
				if ( 'authorization' === strtolower( (string) $name ) ) {
					$headers[] = \sanitize_text_field( (string) $value );
				}
			}
		}
		foreach ( $headers as $header ) {
			if ( 0 === stripos( ltrim( $header ), 'bearer' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The user confirms: run the action once, as the user. The caller verifies the nonce
	 * and that the current user owns the action; this method itself refuses anything but
	 * the user's own signed-in browser session (is_user_decision_context()).
	 *
	 * @param string     $id    Action ID.
	 * @param bool|array $grant False = this time only. True (1.2.13 form) = also let this client
	 *                          run this tool without asking, until removed. Array (1.3.0) =
	 *                          array( 'scope' => tool|category, 'duration' => 1h|today|permanent,
	 *                          'apply_waiting' => bool ).
	 * @return array{ok: bool, status: string, result?: mixed, error?: string, grant?: array, applied?: int}
	 */
	public static function confirm( $id, $grant = false ) {
		$user_id = (int) \get_current_user_id();
		if ( ! self::is_user_decision_context() ) {
			self::log( 'decision_refused', substr( (string) $id, 0, 40 ), $user_id, '', array( 'decision' => 'confirm' ) );
			return array(
				'ok'     => false,
				'status' => 'not_allowed',
				'error'  => 'An action is confirmed only by its owner, in their own signed-in browser session.',
			);
		}
		$action = self::get_action( $id );
		if ( ! $action || (int) $action['user_id'] !== $user_id ) {
			return array(
				'ok'     => false,
				'status' => 'not_found',
				'error'  => 'Unknown action.',
			);
		}
		$out = self::run_confirmed( $action, $user_id, 'confirmed' );
		if ( ! $out['ran'] ) {
			$action = self::get_action( $id );
			self::log( 'replay_blocked', $id, $user_id, $action['tool'] ?? '', array( 'status' => $action['status'] ?? '' ) );
			return array(
				'ok'     => false,
				'status' => (string) ( $action['status'] ?? 'unknown' ),
				'error'  => 'This action can no longer be confirmed (already decided or expired).',
			);
		}
		$answer = array(
			'ok'     => $out['ok'],
			'status' => $out['ok'] ? 'executed' : 'failed',
			'result' => $out['result'],
		);
		if ( true === $grant ) {
			$grant = array(
				'scope'    => 'tool',
				'duration' => 'permanent',
			);
		}
		if ( is_array( $grant ) && 'once' !== ( $grant['duration'] ?? 'once' ) ) {
			$scope           = 'category' === ( $grant['scope'] ?? 'tool' ) ? 'category' : 'tool';
			$made            = self::create_grant( $user_id, $action, $scope, (string) $grant['duration'], 'confirm_page', false );
			$answer['grant'] = $made;
			if ( ! empty( $made['grant_id'] ) && ! empty( $grant['apply_waiting'] ) ) {
				$answer['applied'] = self::apply_grant_to_waiting( $user_id, (int) $made['grant_id'], $id );
			}
		}
		return $answer;
	}

	/**
	 * Move a pending action to "executing" (atomic, single use), run it once as its owner
	 * and store the outcome.
	 *
	 * @since 1.3.0
	 * @param array  $action      Action row (status pending).
	 * @param int    $user_id     Owner (= current user).
	 * @param string $event       Audit event: confirmed | confirmed_inline | confirmed_via_grant.
	 * @param string $secret_hash When set, the stored confirm-secret hash must still be this one.
	 * @return array{ran: bool, ok: bool, result: mixed}
	 */
	private static function run_confirmed( array $action, $user_id, $event, $secret_hash = '' ) {
		global $wpdb;
		$id  = $action['id'];
		$now = gmdate( 'Y-m-d H:i:s' );
		// Single use: only one request can move pending → executing. The confirm secret is erased.
		$sql  = "UPDATE {$wpdb->prefix}goldtwmcp_pending_actions SET status = 'executing', decided_at = %s, decided_by = %d, confirm_secret_hash = '' WHERE id = %s AND user_id = %d AND status = 'pending' AND expires_at > %s";
		$args = array( $now, $user_id, $id, $user_id, $now );
		if ( '' !== $secret_hash ) {
			$sql   .= ' AND confirm_secret_hash = %s';
			$args[] = $secret_hash;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Atomic compare-and-set on the bridge's own table; $sql is built from literals above.
		$moved = $wpdb->query( $wpdb->prepare( $sql, $args ) );
		if ( 1 !== (int) $moved ) {
			return array(
				'ran'    => false,
				'ok'     => false,
				'result' => null,
			);
		}
		$runtime = (string) ( $action['runtime'] ?? '' );
		self::use_action_context( $action );
		self::log( $event, $id, $user_id, $action['tool'], '' !== $runtime ? array( 'runtime' => $runtime ) : array() );

		$args   = json_decode( (string) $action['args_json'], true );
		$args   = is_array( $args ) ? $args : array();
		$result = self::execute_as_confirmed( $action['tool'], $args );

		$failed = \is_wp_error( $result ) || ( is_array( $result ) && array_key_exists( 'success', $result ) && false === $result['success'] );
		if ( \is_wp_error( $result ) ) {
			$data   = $result->get_error_data();
			$stored = array(
				'code'    => $result->get_error_code(),
				'message' => $result->get_error_message(),
				'status'  => is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 400,
			);
		} else {
			$stored = $result;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bridge's own table.
		$wpdb->update(
			$wpdb->prefix . 'goldtwmcp_pending_actions',
			array(
				'status'      => $failed ? 'failed' : 'executed',
				'result_json' => (string) wp_json_encode( $stored ),
			),
			array( 'id' => $id ),
			array( '%s', '%s' ),
			array( '%s' )
		);
		self::log( $failed ? 'execution_failed' : 'executed', $id, $user_id, $action['tool'] );
		return array(
			'ran'    => true,
			'ok'     => ! $failed,
			'result' => $stored,
		);
	}

	/**
	 * Run a tool in confirmed mode through the module (validation, add-on checks and
	 * audit run again; the capability check inside the tool runs as the user).
	 *
	 * @param string $full Tool.
	 * @param array  $args Arguments.
	 * @return mixed
	 */
	private static function execute_as_confirmed( $full, array $args ) {
		$plugin   = class_exists( '\GoldtWebMCP_Plugin' ) ? \GoldtWebMCP_Plugin::instance() : null;
		$endpoint = $plugin ? $plugin->get_tools_endpoint() : null;
		$def      = $endpoint ? $endpoint->resolve_tool( $full ) : null;
		if ( ! $def ) {
			return new \WP_Error( 'tool_not_found', 'The tool is no longer available on this site.', array( 'status' => 404 ) );
		}
		$user_id = (int) \get_current_user_id();
		$blocked = \get_option( 'goldtwmcp_blacklisted_users', array() );
		if ( is_array( $blocked ) && in_array( $user_id, array_map( 'intval', $blocked ), true ) ) {
			return new \WP_Error( 'access_denied', 'Your access to Goldnat AI Connect has been revoked.', array( 'status' => 403 ) );
		}
		if ( ! \GoldtWebMCP\OAuth\Scopes::user_can_use_scope( $def['required_scope'], $user_id ) ) {
			return new \WP_Error( 'insufficient_capability', 'Your account no longer has the permissions this action needs.', array( 'status' => 403 ) );
		}
		// 1.6.0: the site was switched to read-only for AI after the action was asked for.
		if ( Read_Only_Mode::blocks( array( 'required_scope' => $def['required_scope'] ) ) ) {
			return Read_Only_Mode::error();
		}
		$previous       = self::$mode;
		self::$mode     = 'confirmed';
		self::$expected = array(
			'tool' => $full,
			'hash' => self::args_hash( $args ),
		);
		$tools          = $def['module']->get_tools();
		try {
			// Action audit log (1.4.0): the confirmed run is one row with via=confirmed and this
			// confirmation_id (the confirmation event annotated the next call).
			return Audit_Log::run(
				$full,
				(array) ( $tools[ $def['method'] ] ?? array( 'required_scope' => $def['required_scope'] ) ),
				$args,
				static function () use ( $def, $args ) {
					return $def['module']->execute_tool( $def['method'], $args );
				}
			);
		} finally {
			self::$mode     = $previous;
			self::$expected = null;
		}
	}

	/**
	 * The user rejects a pending action.
	 *
	 * @param string $id Action ID.
	 * @return bool
	 */
	public static function reject( $id ) {
		global $wpdb;
		$user_id = (int) \get_current_user_id();
		if ( ! self::is_user_decision_context() ) {
			self::log( 'decision_refused', substr( (string) $id, 0, 40 ), $user_id, '', array( 'decision' => 'reject' ) );
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bridge's own table.
		$moved = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}goldtwmcp_pending_actions SET status = 'rejected', decided_at = %s, decided_by = %d, confirm_secret_hash = '' WHERE id = %s AND user_id = %d AND status = 'pending'",
				gmdate( 'Y-m-d H:i:s' ),
				$user_id,
				$id,
				$user_id
			)
		);
		if ( 1 === (int) $moved ) {
			$action = self::get_action( $id );
			if ( $action ) {
				self::use_action_context( $action );
			}
			self::log( 'rejected', $id, $user_id, $action['tool'] ?? '' );
			return true;
		}
		return false;
	}

	/**
	 * Log decisions under the client that asked (not the browser session).
	 *
	 * @param array $action Action row.
	 * @return void
	 */
	private static function use_action_context( array $action ) {
		$parts = explode( ':', (string) $action['client_key'], 2 );
		self::set_context( $parts[0], $parts[1] ?? '' );
	}

	// ---------------------------------------------------------------- grants.

	/**
	 * May autonomy be used for this tool on this site?
	 *
	 * @param string $tool Tool.
	 * @param array  $conf Declaration.
	 * @return bool
	 */
	public static function autonomy_allowed( $tool, array $conf ) {
		/**
		 * Filter whether users may let an agent run a confirmation tool without asking.
		 *
		 * @since 1.2.13
		 * @param bool   $allowed Default true.
		 * @param string $tool    Full tool name.
		 * @param string $risk    financial | destructive.
		 */
		return (bool) apply_filters( 'goldtwmcp_confirmation_autonomy_allowed', true, $tool, $conf['risk'] ?? 'destructive' );
	}

	/**
	 * May this user be offered "approve and remember" for this tool right now?
	 *
	 * @since 1.3.0
	 * @param int    $user_id User.
	 * @param string $tool    Full tool name.
	 * @param string $risk    financial | destructive.
	 * @return bool
	 */
	public static function grants_offered_for( $user_id, $tool, $risk ) {
		return Grant_Policy::user_may_grant( $user_id ) && null === Grant_Policy::refusal( $tool, $risk, 'tool', '1h' );
	}

	/**
	 * Grant autonomy (user + tool + client), until removed — the 1.2.13 form, kept for
	 * callers of that version. Subject to the same rules as every grant.
	 *
	 * @param int    $user_id User.
	 * @param string $tool    Tool.
	 * @param string $client  Client key (channel:client_id).
	 * @param string $via     Where it was granted.
	 * @return bool
	 */
	public static function grant( $user_id, $tool, $client, $via = 'confirm_page' ) {
		$def  = self::tool_definition( $tool );
		$made = self::create_grant(
			(int) $user_id,
			array(
				'tool'       => (string) $tool,
				'risk'       => $def ? $def['risk'] : 'destructive',
				'client_key' => (string) $client,
				'runtime'    => '',
			),
			'tool',
			Grant_Policy::permanent_allowed() ? 'permanent' : 'today',
			$via,
			false
		);
		return ! empty( $made['grant_id'] );
	}

	/**
	 * Risk of a registered gated tool, or null when the tool is unknown / not gated.
	 *
	 * @since 1.3.0
	 * @param string $full Full tool name.
	 * @return array{risk: string}|null
	 */
	public static function tool_definition( $full ) {
		$plugin   = class_exists( '\GoldtWebMCP_Plugin' ) ? \GoldtWebMCP_Plugin::instance() : null;
		$endpoint = $plugin ? $plugin->get_tools_endpoint() : null;
		$def      = $endpoint ? $endpoint->resolve_tool( (string) $full ) : null;
		if ( ! $def ) {
			return null;
		}
		$tools = $def['module']->get_tools();
		$conf  = $tools[ $def['method'] ]['confirmation'] ?? null;
		if ( empty( $conf ) ) {
			return null;
		}
		return array(
			'risk'           => (string) ( $conf['risk'] ?? 'destructive' ),
			'required_scope' => (string) $def['required_scope'],
		);
	}

	/**
	 * Create a grant for the client (and runtime) of a confirmation row.
	 *
	 * The user must hold the capability goldtwmcp_standing_grant; the site's switches,
	 * the "never" list and the financial rule are applied (Grant_Policy::refusal()).
	 * A token-less grant of the same user + client + runtime + target is extended; a
	 * token-bound grant is always a new row (each token is separately revocable).
	 *
	 * @since 1.3.0
	 * @param int    $user_id    User.
	 * @param array  $row        tool, risk, client_key, runtime.
	 * @param string $scope      tool | category.
	 * @param string $duration   1h | today | conversation | permanent.
	 * @param string $via        confirm_page | inline_signed | permissions_page | grant_request.
	 * @param bool   $with_token Bind the grant to a new grant token (signed runtime only).
	 * @return array{grant_id: int, token: ?string, expires: int, error?: string}
	 */
	public static function create_grant( $user_id, array $row, $scope, $duration, $via, $with_token ) {
		global $wpdb;
		self::maybe_install();
		$user_id = (int) $user_id;
		$tool    = (string) $row['tool'];
		$risk    = (string) ( $row['risk'] ?? 'destructive' );
		$client  = substr( (string) $row['client_key'], 0, 120 );
		$runtime = substr( (string) ( $row['runtime'] ?? '' ), 0, 40 );
		$fail    = static function ( $error ) {
			return array(
				'grant_id' => 0,
				'token'    => null,
				'expires'  => 0,
				'error'    => $error,
			);
		};
		if ( ! Grant_Policy::user_may_grant( $user_id ) ) {
			return $fail( 'no_permission' );
		}
		$refusal = Grant_Policy::refusal( $tool, $risk, $scope, $duration );
		if ( null === $refusal && '' === $client ) {
			$refusal = 'no_client';
		}
		if ( null === $refusal && $with_token && '' === $runtime ) {
			$refusal = 'client_not_trusted';
		}
		if ( null !== $refusal ) {
			self::log( 'grant_refused', '', $user_id, $tool, array( 'reason' => $refusal ) );
			return $fail( $refusal );
		}
		$table   = $wpdb->prefix . 'goldtwmcp_autonomy_grants';
		$target  = Grant_Policy::grant_target( $tool, $scope );
		$expires = Grant_Policy::expires_for( $duration );
		$cols    = array(
			'scope_type' => $scope,
			'duration'   => $duration,
			'expires_at' => $expires ? gmdate( 'Y-m-d H:i:s', $expires ) : null,
		);
		$id      = 0;
		$token   = null;
		if ( ! $with_token ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Must be live; table name from $wpdb->prefix.
			$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE user_id = %d AND client_key = %s AND tool = %s AND runtime = %s AND revoked_at IS NULL AND state = 'active' AND token_hash = '' AND ( expires_at IS NULL OR expires_at > %s ) LIMIT 1", $user_id, $client, $target, $runtime, gmdate( 'Y-m-d H:i:s' ) ) );
		}
		if ( $id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bridge's own table.
			$wpdb->update( $table, $cols, array( 'id' => $id ) );
		} else {
			$insert = $cols + array(
				'user_id'     => $user_id,
				'tool'        => substr( $target, 0, 191 ),
				'client_key'  => $client,
				'runtime'     => $runtime,
				'granted_at'  => gmdate( 'Y-m-d H:i:s' ),
				'granted_via' => substr( (string) $via, 0, 40 ),
				'state'       => 'active',
			);
			if ( $with_token ) {
				$token                  = Grant_Policy::new_secret( 'sgr_' );
				$insert['token_hash']   = Grant_Policy::hash_secret( $token );
				$insert['token_prefix'] = substr( $token, 0, 10 );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Bridge's own table.
			if ( ! $wpdb->insert( $table, $insert ) ) {
				return $fail( 'not_created' );
			}
			$id = (int) $wpdb->insert_id;
		}
		self::log(
			$with_token ? 'grant_token_issued' : 'autonomy_granted',
			'',
			$user_id,
			$target,
			array(
				'grant_id' => $id,
				'client'   => $client,
				'runtime'  => $runtime,
				'duration' => $duration,
				'via'      => (string) $via,
			)
		);
		self::notify_grant( $user_id, $id, $target, $client, $runtime, $expires );
		return array(
			'grant_id' => $id,
			'token'    => $token,
			'expires'  => $expires,
		);
	}

	/**
	 * A new grant is a safety signal against a hijacked session. WordPress has no alert
	 * centre, so the user gets a notice on every dashboard screen and a red item in the
	 * admin bar ("goldnat may now run … without asking you — Manage") until they open
	 * their permissions page; the site owner can also switch on an e-mail (default off).
	 * Never blocks the grant.
	 *
	 * @since 1.3.0
	 * @param int    $user_id  User.
	 * @param int    $grant_id Grant.
	 * @param string $target   Tool or category:destructive.
	 * @param string $client   Client key.
	 * @param string $runtime  Runtime ('' = none).
	 * @param int    $expires  Unix time, 0 = until removed.
	 * @return void
	 */
	private static function notify_grant( $user_id, $grant_id, $target, $client, $runtime, $expires ) {
		try {
			$notices   = \get_user_meta( $user_id, 'goldtwmcp_grant_notices', true );
			$notices   = is_array( $notices ) ? $notices : array();
			$notices[] = array(
				'grant_id' => (int) $grant_id,
				'tool'     => (string) $target,
				'client'   => Grant_Policy::client_label( $runtime, $client ),
				'expires'  => (int) $expires,
				'time'     => time(),
			);
			\update_user_meta( $user_id, 'goldtwmcp_grant_notices', array_slice( $notices, -10 ) );

			$user = Grant_Policy::email_on_grant() ? \get_userdata( $user_id ) : null;
			if ( $user && $user->user_email ) {
				$switched = function_exists( 'switch_to_user_locale' ) && \switch_to_user_locale( $user_id );
				/* translators: %s: site name */
				$subject = sprintf( __( '[%s] An AI app may now act without asking you', 'goldt-webmcp-bridge' ), \wp_specialchars_decode( \get_bloginfo( 'name' ), ENT_QUOTES ) );
				$body    = self::grant_sentence( Grant_Policy::client_label( $runtime, $client ), $target ) . "\n\n"
					. __( 'If this was not you, remove the permission now:', 'goldt-webmcp-bridge' ) . "\n" . self::page_url( 'permissions' ) . "\n";
				if ( $switched ) {
					\restore_previous_locale();
				}
				\wp_mail( $user->user_email, $subject, $body );
			}
		} catch ( \Throwable $e ) {
			unset( $e ); // A failed notification never blocks the grant.
		}
	}

	/**
	 * "{client} may now run {what} without asking you." in the current locale.
	 *
	 * @since 1.3.0
	 * @param string $client Client label.
	 * @param string $target Tool or category:destructive.
	 * @return string
	 */
	public static function grant_sentence( $client, $target ) {
		if ( Grant_Policy::CATEGORY_DESTRUCTIVE === $target ) {
			/* translators: %s: AI app name */
			return sprintf( __( '%s may now run every hard-to-undo action without asking you.', 'goldt-webmcp-bridge' ), $client );
		}
		/* translators: 1: AI app name, 2: tool name */
		return sprintf( __( '%1$s may now run %2$s without asking you.', 'goldt-webmcp-bridge' ), $client, $target );
	}

	/**
	 * The grant that lets this call run without asking, or null.
	 *
	 * @since 1.3.0
	 * @param int         $user_id User.
	 * @param string      $tool    Full tool name.
	 * @param string      $client  Client key.
	 * @param string      $risk    financial | destructive.
	 * @param string      $token   Value of X-Servio-Grant ('' = none).
	 * @param string|null $status  Out: value for X-Servio-Grant-Status when a presented token was not usable.
	 * @param string      $runtime The runtime that signed the call ('' = unsigned).
	 * @return array|null
	 */
	public static function usable_grant( $user_id, $tool, $client, $risk = 'destructive', $token = '', &$status = null, $runtime = '' ) {
		global $wpdb;
		$status = null;
		if ( ! self::installed() ) {
			return null;
		}
		if ( '' !== (string) $token ) {
			$checked = self::check_presented_token( $user_id, $tool, $client, $risk, (string) $token, $runtime );
			if ( is_array( $checked ) ) {
				return $checked;
			}
			$status = $checked;
		}
		if ( Grant_Policy::killed() || ! Grant_Policy::user_may_grant( $user_id ) || Grant_Policy::never_grantable( $tool ) || ! self::autonomy_allowed( $tool, array( 'risk' => $risk ) ) ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Must be live (a revoke takes effect on the next call).
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}goldtwmcp_autonomy_grants WHERE user_id = %d AND client_key = %s AND tool IN (%s, %s) AND revoked_at IS NULL AND state = 'active' AND token_hash = '' ORDER BY id DESC LIMIT 10", (int) $user_id, (string) $client, (string) $tool, Grant_Policy::CATEGORY_DESTRUCTIVE ), ARRAY_A );
		foreach ( $rows as $row ) {
			// A grant given to a signed runtime is used only by calls that runtime signs.
			if ( '' !== (string) $row['runtime'] && (string) $row['runtime'] !== (string) $runtime ) {
				continue;
			}
			if ( Grant_Policy::in_force( $row ) && Grant_Policy::covers( $row, $tool, $risk ) ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * A grant token in X-Servio-Grant: the grant row when it is usable for THIS call, else
	 * a status for X-Servio-Grant-Status: invalid | unsigned | other_client | revoked | off |
	 * expired | not_covering. A token of another user, client or runtime is refused and logged.
	 *
	 * @since 1.3.0
	 * @param int    $user_id User.
	 * @param string $tool    Tool.
	 * @param string $client  Client key.
	 * @param string $risk    Risk.
	 * @param string $token   Token.
	 * @param string $runtime Runtime that signed the call.
	 * @return array|string
	 */
	private static function check_presented_token( $user_id, $tool, $client, $risk, $token, $runtime ) {
		global $wpdb;
		if ( ! Grant_Policy::looks_like( $token, 'sgr_' ) ) {
			return 'invalid';
		}
		if ( '' === (string) $runtime ) {
			// Honoured only on a call signed by a trusted runtime (the runtime keeps the token).
			return 'unsigned';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Must be live.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}goldtwmcp_autonomy_grants WHERE token_hash = %s LIMIT 1", Grant_Policy::hash_secret( $token ) ), ARRAY_A );
		if ( ! $row ) {
			return 'invalid';
		}
		if ( (int) $row['user_id'] !== (int) $user_id || (string) $row['client_key'] !== (string) $client || (string) $row['runtime'] !== (string) $runtime ) {
			self::log( 'grant_token_refused', '', (int) $row['user_id'], $tool, array( 'grant_id' => (int) $row['id'] ) );
			return 'other_client';
		}
		if ( ! empty( $row['revoked_at'] ) ) {
			return 'revoked';
		}
		if ( Grant_Policy::killed() || ! Grant_Policy::user_may_grant( $user_id ) ) {
			return 'off';
		}
		if ( ! Grant_Policy::in_force( $row ) ) {
			return empty( $row['expires_at'] ) ? 'off' : 'expired';
		}
		if ( Grant_Policy::never_grantable( $tool ) || ! self::autonomy_allowed( $tool, array( 'risk' => $risk ) ) || ! Grant_Policy::covers( $row, $tool, $risk ) ) {
			return 'not_covering';
		}
		return $row;
	}

	/**
	 * A run under a grant: counted on the grant + an audit event.
	 *
	 * @since 1.3.0
	 * @param array  $grant Grant row.
	 * @param string $tool  Tool that runs.
	 * @return void
	 */
	private static function use_grant( array $grant, $tool ) {
		global $wpdb;
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bridge's own table.
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}goldtwmcp_autonomy_grants SET use_count = use_count + 1, last_used_at = %s, last_used_ip = %s WHERE id = %d", gmdate( 'Y-m-d H:i:s' ), substr( $ip, 0, 45 ), (int) $grant['id'] ) );
		self::log( 'autonomous_execute', '', (int) $grant['user_id'], $tool, array( 'grant_id' => (int) $grant['id'] ) );
	}

	/**
	 * Revoke one of the user's grants: from the next call on, the tool asks again.
	 *
	 * @param int    $grant_id Grant ID.
	 * @param int    $user_id  Owner.
	 * @param string $via      user_page | runtime.
	 * @return bool
	 */
	public static function revoke_grant( $grant_id, $user_id, $via = 'user_page' ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bridge's own table.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}goldtwmcp_autonomy_grants WHERE id = %d AND user_id = %d AND revoked_at IS NULL", (int) $grant_id, (int) $user_id ), ARRAY_A );
		if ( ! $row ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bridge's own table.
		$wpdb->update( $wpdb->prefix . 'goldtwmcp_autonomy_grants', array( 'revoked_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => (int) $grant_id ), array( '%s' ), array( '%d' ) );
		self::use_action_context( $row );
		self::log(
			'runtime' === $via ? 'grant_revoked_runtime' : 'autonomy_revoked',
			'',
			(int) $user_id,
			(string) $row['tool'],
			array(
				'grant_id' => (int) $grant_id,
				'client'   => $row['client_key'],
			)
		);
		return true;
	}

	/**
	 * The runtime revokes its own grant token (end of a conversation, toggle off).
	 *
	 * @since 1.3.0
	 * @param int    $user_id User of the access token.
	 * @param string $client  Client key of the access token.
	 * @param string $token   Grant token.
	 * @return bool
	 */
	public static function revoke_by_token( $user_id, $client, $token ) {
		global $wpdb;
		if ( ! self::installed() || ! Grant_Policy::looks_like( $token, 'sgr_' ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Must be live.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}goldtwmcp_autonomy_grants WHERE token_hash = %s LIMIT 1", Grant_Policy::hash_secret( $token ) ), ARRAY_A );
		if ( ! $row || (int) $row['user_id'] !== (int) $user_id || (string) $row['client_key'] !== (string) $client ) {
			return false;
		}
		return ! empty( $row['revoked_at'] ) || self::revoke_grant( (int) $row['id'], (int) $user_id, 'runtime' );
	}

	/**
	 * Active token-less grant for user + tool + client (exact tool; the 1.2.13 lookup).
	 *
	 * @param int    $user_id User.
	 * @param string $tool    Tool.
	 * @param string $client  Client key.
	 * @return array|null
	 */
	public static function find_grant( $user_id, $tool, $client ) {
		global $wpdb;
		if ( ! self::installed() ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Must be live (a revoke takes effect on the next call).
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}goldtwmcp_autonomy_grants WHERE user_id = %d AND tool = %s AND client_key = %s AND revoked_at IS NULL AND state = 'active' ORDER BY id DESC LIMIT 10", (int) $user_id, (string) $tool, (string) $client ), ARRAY_A );
		foreach ( $rows as $row ) {
			if ( Grant_Policy::in_force( $row ) ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * The user's grants that are in force (newest first).
	 *
	 * @param int $user_id User.
	 * @return array
	 */
	public static function list_grants( $user_id ) {
		global $wpdb;
		if ( ! self::installed() ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bridge's own table.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}goldtwmcp_autonomy_grants WHERE user_id = %d AND revoked_at IS NULL AND state = 'active' AND ( expires_at IS NULL OR expires_at > %s ) ORDER BY id DESC LIMIT 100", (int) $user_id, gmdate( 'Y-m-d H:i:s' ) ), ARRAY_A );
		return $rows;
	}

	// ------------------------------------------- apply a new grant to waiting requests.

	/**
	 * The user's other requests that are still WAITING (pending, not expired), from the
	 * same client (and the same runtime, for a runtime's grant), that $grant covers: the
	 * same tool for a per-tool grant; every destructive tool for a category grant (a
	 * financial tool only by its own per-tool grant); never a tool on the "never" list.
	 * Other users, other clients, decided or expired requests: never.
	 *
	 * @since 1.3.0
	 * @param int    $user_id    User.
	 * @param array  $grant      A stored grant row, or hypothetical_grant().
	 * @param string $exclude_id Confirmation to leave out.
	 * @return array
	 */
	public static function covered_waiting( $user_id, array $grant, $exclude_id = '' ) {
		global $wpdb;
		if ( $user_id <= 0 || Grant_Policy::killed() || ! Grant_Policy::in_force( $grant ) || ! self::installed() ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Must be live.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}goldtwmcp_pending_actions WHERE user_id = %d AND client_key = %s AND status = 'pending' AND expires_at > %s AND id <> %s ORDER BY created_at ASC LIMIT 100", (int) $user_id, (string) $grant['client_key'], gmdate( 'Y-m-d H:i:s' ), (string) $exclude_id ), ARRAY_A );
		$out  = array();
		foreach ( $rows as $r ) {
			if ( '' !== (string) ( $grant['runtime'] ?? '' ) && (string) $r['runtime'] !== (string) $grant['runtime'] ) {
				continue;
			}
			$risk = '' !== (string) $r['risk'] ? (string) $r['risk'] : 'destructive';
			if ( Grant_Policy::never_grantable( $r['tool'] ) || ! self::autonomy_allowed( $r['tool'], array( 'risk' => $risk ) ) || ! Grant_Policy::covers( $grant, $r['tool'], $risk ) ) {
				continue;
			}
			$out[] = $r;
		}
		return $out;
	}

	/**
	 * The grant "Approve and remember" would create for this request (for counting before it exists).
	 *
	 * @since 1.3.0
	 * @param array  $action Action row.
	 * @param string $scope  tool | category.
	 * @return array
	 */
	public static function hypothetical_grant( array $action, $scope ) {
		return array(
			'tool'       => Grant_Policy::grant_target( (string) $action['tool'], 'category' === $scope ? 'category' : 'tool' ),
			'client_key' => (string) $action['client_key'],
			'runtime'    => (string) ( $action['runtime'] ?? '' ),
			'revoked_at' => null,
			'state'      => 'active',
			'expires_at' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
		);
	}

	/**
	 * Approve (and run) the other waiting requests the user's new grant covers. Each one
	 * passes the same checks as a confirmation by hand, is logged (confirmed_via_grant +
	 * executed / execution_failed) and counted on the grant. Each request runs once,
	 * whoever gets there first (atomic pending → executing).
	 *
	 * @since 1.3.0
	 * @param int    $user_id    User (= current user).
	 * @param int    $grant_id   The new grant.
	 * @param string $exclude_id The request the user has just approved.
	 * @return int Requests approved.
	 */
	public static function apply_grant_to_waiting( $user_id, $grant_id, $exclude_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Must be live.
		$grant = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}goldtwmcp_autonomy_grants WHERE id = %d AND user_id = %d", (int) $grant_id, (int) $user_id ), ARRAY_A );
		if ( ! $grant || ! Grant_Policy::user_may_grant( $user_id ) || (int) \get_current_user_id() !== (int) $user_id ) {
			return 0;
		}
		$n = 0;
		foreach ( self::covered_waiting( (int) $user_id, $grant, (string) $exclude_id ) as $r ) {
			$out = self::run_confirmed( $r, (int) $user_id, 'confirmed_via_grant' );
			if ( $out['ran'] ) {
				++$n;
				self::use_grant( $grant, (string) $r['tool'] );
			}
		}
		return $n;
	}

	// ------------------------------------------------- grant request (settings toggle).

	/**
	 * The user allowed a grant request of a trusted runtime on the grant-request page
	 * (own session + nonce). A grant row waits in state 'awaiting_exchange' with a
	 * one-time grant code (5 minutes, PKCE S256); the runtime exchanges it with a SIGNED
	 * call for the grant token.
	 *
	 * @since 1.3.0
	 * @param int    $user_id   User.
	 * @param string $client_id Client of the user's connection.
	 * @param string $tool      Full tool name ('' for a category request).
	 * @param string $risk      Risk of the tool.
	 * @param string $scope     tool | category.
	 * @param string $duration  Duration.
	 * @param string $challenge PKCE S256 challenge.
	 * @param string $runtime   The runtime the code is for.
	 * @return array{code: ?string, grant_id: int, error?: string}
	 */
	public static function create_grant_request( $user_id, $client_id, $tool, $risk, $scope, $duration, $challenge, $runtime ) {
		global $wpdb;
		self::maybe_install();
		$fail = static function ( $error ) {
			return array(
				'code'     => null,
				'grant_id' => 0,
				'error'    => $error,
			);
		};
		if ( ! Grant_Policy::user_may_grant( $user_id ) ) {
			return $fail( 'no_permission' );
		}
		if ( '' === (string) $runtime || ! in_array( $runtime, Grant_Policy::verifiable_runtimes(), true ) ) {
			return $fail( 'client_not_trusted' );
		}
		$refusal = Grant_Policy::refusal( 'category' === $scope ? '' : $tool, $risk, $scope, $duration );
		if ( null !== $refusal ) {
			return $fail( $refusal );
		}
		$code    = Grant_Policy::new_secret( 'sgc_' );
		$target  = Grant_Policy::grant_target( $tool, $scope );
		$expires = Grant_Policy::expires_for( $duration );
		$client  = 'rest:' . substr( (string) $client_id, 0, 80 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Bridge's own table.
		$ok = $wpdb->insert(
			$wpdb->prefix . 'goldtwmcp_autonomy_grants',
			array(
				'user_id'         => (int) $user_id,
				'tool'            => substr( $target, 0, 191 ),
				'client_key'      => $client,
				'runtime'         => substr( (string) $runtime, 0, 40 ),
				'granted_at'      => gmdate( 'Y-m-d H:i:s' ),
				'granted_via'     => 'grant_request',
				'scope_type'      => $scope,
				'duration'        => $duration,
				'expires_at'      => $expires ? gmdate( 'Y-m-d H:i:s', $expires ) : null,
				'state'           => 'awaiting_exchange',
				'code_hash'       => Grant_Policy::hash_secret( $code ),
				'code_challenge'  => substr( (string) $challenge, 0, 128 ),
				'code_expires_at' => gmdate( 'Y-m-d H:i:s', time() + Grant_Policy::GRANT_CODE_TTL ),
			)
		);
		if ( ! $ok ) {
			return $fail( 'not_created' );
		}
		$id = (int) $wpdb->insert_id;
		self::log(
			'grant_requested',
			'',
			(int) $user_id,
			$target,
			array(
				'grant_id' => $id,
				'client'   => $client,
				'runtime'  => (string) $runtime,
			)
		);
		return array(
			'code'     => $code,
			'grant_id' => $id,
		);
	}

	/**
	 * The runtime exchanges the one-time grant code (+ PKCE verifier) for the grant
	 * token. Same user + same client as the access token, the runtime the user approved,
	 * single use (atomic state change).
	 *
	 * @since 1.3.0
	 * @param int    $user_id   User of the access token.
	 * @param string $client_id Client of the access token.
	 * @param string $code      Grant code.
	 * @param string $verifier  PKCE verifier.
	 * @param string $runtime   Runtime that signed the call.
	 * @return array{token?: string, row?: array, error?: string}
	 */
	public static function exchange_grant_code( $user_id, $client_id, $code, $verifier, $runtime ) {
		global $wpdb;
		$bad = array( 'error' => 'invalid_grant' );
		if ( ! self::installed() || ! Grant_Policy::looks_like( $code, 'sgc_' ) || '' === (string) $runtime ) {
			return $bad;
		}
		$table = $wpdb->prefix . 'goldtwmcp_autonomy_grants';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Must be live; table name from $wpdb->prefix.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE code_hash = %s AND state = 'awaiting_exchange' LIMIT 1", Grant_Policy::hash_secret( $code ) ), ARRAY_A );
		if ( ! $row || (int) $row['user_id'] !== (int) $user_id || 'rest:' . (string) $client_id !== (string) $row['client_key'] || (string) $row['runtime'] !== (string) $runtime ) {
			return $bad;
		}
		if ( (int) strtotime( $row['code_expires_at'] . ' UTC' ) < time() || ! Grant_Policy::user_may_grant( $user_id ) || Grant_Policy::killed() ) {
			return $bad;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE S256 (RFC 7636).
		$expected = rtrim( strtr( base64_encode( hash( 'sha256', (string) $verifier, true ) ), '+/', '-_' ), '=' );
		if ( '' === (string) $verifier || ! hash_equals( (string) $row['code_challenge'], $expected ) ) {
			return $bad;
		}
		$token = Grant_Policy::new_secret( 'sgr_' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Atomic single use; table name from $wpdb->prefix.
		$moved = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET state = 'active', code_hash = '', token_hash = %s, token_prefix = %s WHERE id = %d AND state = 'awaiting_exchange'", Grant_Policy::hash_secret( $token ), substr( $token, 0, 10 ), (int) $row['id'] ) );
		if ( 1 !== (int) $moved ) {
			return $bad;
		}
		self::use_action_context( $row );
		self::log(
			'grant_token_issued',
			'',
			(int) $user_id,
			(string) $row['tool'],
			array(
				'grant_id' => (int) $row['id'],
				'runtime'  => (string) $runtime,
				'via'      => 'grant_request',
			)
		);
		self::notify_grant( (int) $user_id, (int) $row['id'], (string) $row['tool'], (string) $row['client_key'], (string) $runtime, empty( $row['expires_at'] ) ? 0 : (int) strtotime( $row['expires_at'] . ' UTC' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Bridge's own table.
		$fresh = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $row['id'] ), ARRAY_A );
		return array(
			'token' => $token,
			'row'   => $fresh ? $fresh : $row,
		);
	}

	/**
	 * A grant row without secrets (grants API).
	 *
	 * @since 1.3.0
	 * @param array $row Grant row.
	 * @return array
	 */
	public static function public_grant( array $row ) {
		$category = Grant_Policy::CATEGORY_DESTRUCTIVE === (string) $row['tool'];
		return array(
			'grant_id'     => (int) $row['id'],
			'scope'        => $category ? Grant_Policy::CATEGORY_DESTRUCTIVE : 'tool',
			'tool'         => $category ? null : (string) $row['tool'],
			'duration'     => (string) $row['duration'],
			'token_bound'  => '' !== (string) $row['token_prefix'],
			'created_at'   => self::iso( $row['granted_at'] ),
			'expires_at'   => self::iso( $row['expires_at'] ),
			'last_used_at' => self::iso( $row['last_used_at'] ),
			'use_count'    => (int) $row['use_count'],
		);
	}

	/**
	 * URL of the user's AI-actions page (wp-admin; works for every role).
	 *
	 * @since 1.3.0
	 * @param string $view '' (waiting requests) | permissions | grant-request.
	 * @return string
	 */
	public static function page_url( $view = '' ) {
		$url = \admin_url( 'admin.php?page=' . self::PAGE_SLUG );
		return '' !== $view ? $url . '&view=' . rawurlencode( $view ) : $url;
	}

	// ----------------------------------------------------------------- store.

	/**
	 * Stable hash of the arguments (key order independent).
	 *
	 * @param array $args Arguments.
	 * @return string
	 */
	public static function args_hash( array $args ) {
		unset( $args['confirm'], $args['confirmation_id'] );
		return hash( 'sha256', (string) wp_json_encode( self::ksort_deep( $args ) ) );
	}

	/**
	 * Recursive ksort.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function ksort_deep( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		ksort( $value );
		foreach ( $value as $k => $v ) {
			$value[ $k ] = self::ksort_deep( $v );
		}
		return $value;
	}

	/**
	 * Pending-action lifetime in seconds (60 s … 24 h, default 15 min).
	 *
	 * @param string $tool Tool.
	 * @return int
	 */
	public static function ttl( $tool ) {
		/**
		 * Filter how long a pending action waits for the user.
		 *
		 * @since 1.2.13
		 * @param int    $seconds Default 900.
		 * @param string $tool    Full tool name.
		 */
		$ttl = (int) apply_filters( 'goldtwmcp_confirmation_ttl', self::DEFAULT_TTL, $tool );
		return max( 60, min( DAY_IN_SECONDS, $ttl ) );
	}

	/**
	 * Store a new pending action.
	 *
	 * @param int    $user_id User.
	 * @param string $full    Tool.
	 * @param array  $args    Arguments.
	 * @param string $hash    Arguments hash.
	 * @param array  $conf    Declaration.
	 * @param array  $preview Preview.
	 * @return array|\WP_Error
	 */
	private static function create_pending( $user_id, $full, array $args, $hash, array $conf, array $preview ) {
		global $wpdb;
		$id      = 'conf_' . strtolower( wp_generate_password( 32, false, false ) );
		$now     = time();
		$summary = self::clean_summary( $conf['summary'] ?? '' );
		if ( '' === $summary ) {
			$summary = self::resolve_summary( $conf, $full, $args, $preview );
		}
		$row = array(
			'id'           => $id,
			'user_id'      => (int) $user_id,
			'tool'         => $full,
			'args_json'    => (string) wp_json_encode( $args ),
			'args_hash'    => $hash,
			'preview_json' => (string) wp_json_encode( $preview ),
			'summary'      => $summary,
			'risk'         => $conf['risk'],
			'client_key'   => self::client_key(),
			'status'       => 'pending',
			'created_at'   => gmdate( 'Y-m-d H:i:s', $now ),
			'expires_at'   => gmdate( 'Y-m-d H:i:s', $now + self::ttl( $full ) ),
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Bridge's own table.
		$ok = $wpdb->insert( $wpdb->prefix . 'goldtwmcp_pending_actions', $row );
		if ( ! $ok ) {
			return new \WP_Error( 'confirmation_unavailable', 'The action could not be queued for confirmation, so it was not run.', array( 'status' => 503 ) );
		}
		self::log( 'requested', $id, (int) $user_id, $full );
		/**
		 * Fires when an action waits for the user's confirmation.
		 *
		 * @since 1.2.13
		 * @param array $row Pending action.
		 */
		do_action( 'goldtwmcp_confirmation_requested', $row );
		return $row;
	}

	/**
	 * Pending (not expired) action with the same user + tool + arguments + client.
	 *
	 * @param int    $user_id User.
	 * @param string $full    Tool.
	 * @param string $hash    Hash.
	 * @param string $client  Client key.
	 * @return array|null
	 */
	private static function find_pending( $user_id, $full, $hash, $client ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Must be live.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}goldtwmcp_pending_actions WHERE user_id = %d AND tool = %s AND args_hash = %s AND client_key = %s AND status = 'pending' AND expires_at > %s ORDER BY created_at DESC LIMIT 1", (int) $user_id, $full, $hash, $client, gmdate( 'Y-m-d H:i:s' ) ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * The same call, confirmed by the user and already run: within RECENT_WINDOW of the
	 * run, or within UNDELIVERED_WINDOW while the agent has not collected the result.
	 *
	 * @since 1.2.14
	 * @param int    $user_id User.
	 * @param string $full    Tool.
	 * @param string $hash    Hash.
	 * @param string $client  Client key.
	 * @return array|null
	 */
	private static function find_recent_executed( $user_id, $full, $hash, $client ) {
		global $wpdb;
		/**
		 * Filter how long (seconds) a repeated identical call gets the stored result of the
		 * confirmed run instead of a new confirmation request. 0 switches it off.
		 *
		 * @since 1.2.14
		 * @param int    $seconds Default 120.
		 * @param string $tool    Full tool name.
		 */
		$recent = max( 0, min( DAY_IN_SECONDS, (int) apply_filters( 'goldtwmcp_confirmation_duplicate_window', self::RECENT_WINDOW, $full ) ) );
		if ( 0 === $recent ) {
			return null;
		}
		$undelivered = max( $recent, self::UNDELIVERED_WINDOW );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Must be live.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}goldtwmcp_pending_actions WHERE user_id = %d AND tool = %s AND args_hash = %s AND client_key = %s AND status IN ('executed','failed') AND ( decided_at > %s OR ( delivered_at IS NULL AND decided_at > %s ) ) ORDER BY decided_at DESC LIMIT 1",
				(int) $user_id,
				$full,
				$hash,
				$client,
				gmdate( 'Y-m-d H:i:s', time() - $recent ),
				gmdate( 'Y-m-d H:i:s', time() - $undelivered )
			),
			ARRAY_A
		);
		return $row ? $row : null;
	}

	/**
	 * Action by ID (expires a pending row whose time is up).
	 *
	 * @param string $id Action ID.
	 * @return array|null
	 */
	public static function get_action( $id ) {
		global $wpdb;
		$id = (string) $id;
		if ( ! preg_match( '/^conf_[a-z0-9]{32}$/', $id ) || ! self::installed() ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Must be live.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}goldtwmcp_pending_actions WHERE id = %s", $id ), ARRAY_A );
		if ( ! $row ) {
			return null;
		}
		if ( 'pending' === $row['status'] && strtotime( $row['expires_at'] . ' UTC' ) <= time() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bridge's own table.
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}goldtwmcp_pending_actions SET status = 'expired' WHERE id = %s AND status = 'pending'", $id ) );
			self::log( 'expired', $id, (int) $row['user_id'], $row['tool'] );
			$row['status'] = 'expired';
		}
		return $row;
	}

	/**
	 * The user's actions (newest first).
	 *
	 * @param int    $user_id User.
	 * @param string $status  pending | all.
	 * @param int    $limit   Max rows.
	 * @return array
	 */
	public static function list_actions( $user_id, $status = 'pending', $limit = 50 ) {
		global $wpdb;
		if ( ! self::installed() ) {
			return array();
		}
		if ( 'pending' === $status ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Expire stale rows first (lazy); table name from $wpdb->prefix.
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}goldtwmcp_pending_actions SET status = 'expired' WHERE user_id = %d AND status = 'pending' AND expires_at <= %s", (int) $user_id, gmdate( 'Y-m-d H:i:s' ) ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb->prefix.
			return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}goldtwmcp_pending_actions WHERE user_id = %d AND status = 'pending' ORDER BY created_at DESC LIMIT %d", (int) $user_id, (int) $limit ), ARRAY_A );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb->prefix.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}goldtwmcp_pending_actions WHERE user_id = %d ORDER BY created_at DESC LIMIT %d", (int) $user_id, (int) $limit ), ARRAY_A );
	}

	/**
	 * Public status of an action for its owner (REST status_url).
	 *
	 * @param array $action Action row.
	 * @return array
	 */
	public static function public_status( array $action ) {
		$out = array(
			'confirmation_id' => $action['id'],
			'tool'            => $action['tool'],
			'status'          => $action['status'],
			'risk'            => $action['risk'],
			'summary'         => self::summary_of( $action ),
			'created_at'      => self::iso( $action['created_at'] ),
			'expires_at'      => self::iso( $action['expires_at'] ),
			'decided_at'      => self::iso( $action['decided_at'] ),
		);
		if ( in_array( $action['status'], array( 'executed', 'failed' ), true ) ) {
			$out['result'] = json_decode( (string) $action['result_json'], true );
			$out['note']   = 'executed' === $action['status']
				? 'The user confirmed and the action ran exactly once. Do not call the tool again for this request.'
				: 'The user confirmed and the action ran once but failed. It is not retried automatically.';
			self::mark_delivered( $action );
			self::redact_delivered_secrets( $action );
		}
		if ( 'pending' === $action['status'] ) {
			$out['confirm_url'] = self::confirm_url( $action['id'], (int) $action['user_id'], (string) $action['tool'] );
		}
		return $out;
	}

	/**
	 * MySQL UTC datetime → ISO 8601 (or null).
	 *
	 * @param string|null $dt Datetime.
	 * @return string|null
	 */
	private static function iso( $dt ) {
		if ( empty( $dt ) ) {
			return null;
		}
		return gmdate( 'c', (int) strtotime( $dt . ' UTC' ) );
	}

	/**
	 * Audit log row.
	 *
	 * @param string $event   Event.
	 * @param string $id      Action ID ('' for grant events).
	 * @param int    $user_id User the action belongs to.
	 * @param string $tool    Tool.
	 * @param array  $detail  Extra.
	 * @return void
	 */
	public static function log( $event, $id, $user_id, $tool, array $detail = array() ) {
		global $wpdb;
		if ( ! self::installed() ) {
			return;
		}
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Append-only audit table.
		$wpdb->insert(
			$wpdb->prefix . 'goldtwmcp_confirmation_log',
			array(
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
				'event'      => substr( (string) $event, 0, 32 ),
				'action_id'  => (string) $id,
				'user_id'    => (int) $user_id,
				'actor_id'   => (int) \get_current_user_id(),
				'tool'       => substr( (string) $tool, 0, 191 ),
				'client_key' => self::client_key(),
				'ip'         => substr( $ip, 0, 45 ),
				'detail'     => $detail ? (string) wp_json_encode( $detail ) : null,
			)
		);
		/**
		 * Fires for every confirmation-flow audit event.
		 *
		 * @since 1.2.13
		 */
		do_action( 'goldtwmcp_confirmation_event', $event, $id, (int) $user_id, (string) $tool, $detail );
	}

	/**
	 * Audit rows for a user (newest first).
	 *
	 * @param int $user_id User.
	 * @param int $limit   Max rows.
	 * @return array
	 */
	public static function list_log( $user_id, $limit = 30 ) {
		global $wpdb;
		if ( ! self::installed() ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bridge's own table.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}goldtwmcp_confirmation_log WHERE user_id = %d ORDER BY id DESC LIMIT %d", (int) $user_id, (int) $limit ), ARRAY_A );
	}

	/**
	 * Delete decided / expired actions older than KEEP_DAYS (the audit log stays).
	 *
	 * @return void
	 */
	public static function cleanup() {
		global $wpdb;
		if ( ! self::installed() ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bridge's own table.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}goldtwmcp_pending_actions WHERE status <> 'pending' AND created_at < %s", gmdate( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS ) ) );
		// Grant requests whose one-time code was never exchanged (1.3.0).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bridge's own table.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}goldtwmcp_autonomy_grants WHERE state = 'awaiting_exchange' AND code_expires_at < %s", gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ) );
		Runtime_Signature::cleanup();
	}

	// ---------------------------------------------------------------- schema.

	/**
	 * Are the tables installed at the current schema version?
	 *
	 * @return bool
	 */
	public static function installed() {
		return self::DB_VERSION === get_option( self::DB_OPTION );
	}

	/**
	 * Create / upgrade the tables (dbDelta, idempotent). 1.1.0 (bridge 1.2.14) adds
	 * pending_actions.delivered_at; 1.2.0 (bridge 1.3.0) adds the confirm secret + runtime
	 * of a request, scope / duration / expiry / token / runtime / usage of a grant and the
	 * nonce table of the signed runtime. Grants of 1.2.13–1.2.18 stay as they are: this
	 * tool, this client, until removed.
	 *
	 * @return void
	 */
	public static function maybe_install() {
		if ( self::installed() ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$cc = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}goldtwmcp_pending_actions (
            id VARCHAR(40) NOT NULL,
            user_id BIGINT(20) UNSIGNED NOT NULL,
            tool VARCHAR(191) NOT NULL,
            args_json LONGTEXT NOT NULL,
            args_hash CHAR(64) NOT NULL,
            preview_json LONGTEXT NULL,
            summary VARCHAR(255) NOT NULL DEFAULT '',
            risk VARCHAR(20) NOT NULL DEFAULT 'destructive',
            client_key VARCHAR(120) NOT NULL DEFAULT '',
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            created_at DATETIME NOT NULL,
            expires_at DATETIME NOT NULL,
            decided_at DATETIME NULL,
            decided_by BIGINT(20) UNSIGNED NULL,
            result_json LONGTEXT NULL,
            delivered_at DATETIME NULL,
            confirm_secret_hash CHAR(64) NOT NULL DEFAULT '',
            runtime VARCHAR(40) NOT NULL DEFAULT '',
            PRIMARY KEY  (id),
            KEY user_status (user_id,status),
            KEY lookup (user_id,tool,args_hash)
        ) $cc;"
		);
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}goldtwmcp_autonomy_grants (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT(20) UNSIGNED NOT NULL,
            tool VARCHAR(191) NOT NULL,
            client_key VARCHAR(120) NOT NULL,
            granted_at DATETIME NOT NULL,
            granted_via VARCHAR(40) NOT NULL DEFAULT '',
            revoked_at DATETIME NULL,
            scope_type VARCHAR(20) NOT NULL DEFAULT 'tool',
            duration VARCHAR(20) NOT NULL DEFAULT 'permanent',
            expires_at DATETIME NULL,
            state VARCHAR(20) NOT NULL DEFAULT 'active',
            runtime VARCHAR(40) NOT NULL DEFAULT '',
            token_hash CHAR(64) NOT NULL DEFAULT '',
            token_prefix VARCHAR(16) NOT NULL DEFAULT '',
            code_hash CHAR(64) NOT NULL DEFAULT '',
            code_challenge VARCHAR(128) NOT NULL DEFAULT '',
            code_expires_at DATETIME NULL,
            last_used_at DATETIME NULL,
            last_used_ip VARCHAR(45) NOT NULL DEFAULT '',
            use_count INT(10) UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY user_tool (user_id,tool),
            KEY token_hash (token_hash),
            KEY code_hash (code_hash)
        ) $cc;"
		);
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}goldtwmcp_runtime_nonces (
            nonce_hash CHAR(64) NOT NULL,
            expires_at BIGINT(20) UNSIGNED NOT NULL,
            PRIMARY KEY  (nonce_hash),
            KEY expires_at (expires_at)
        ) $cc;"
		);
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}goldtwmcp_confirmation_log (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            created_at DATETIME NOT NULL,
            event VARCHAR(32) NOT NULL,
            action_id VARCHAR(40) NOT NULL DEFAULT '',
            user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            actor_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            tool VARCHAR(191) NOT NULL DEFAULT '',
            client_key VARCHAR(120) NOT NULL DEFAULT '',
            ip VARCHAR(45) NOT NULL DEFAULT '',
            detail TEXT NULL,
            PRIMARY KEY  (id),
            KEY user_id (user_id),
            KEY action_id (action_id)
        ) $cc;"
		);
		update_option( self::DB_OPTION, self::DB_VERSION, false );
	}
}
