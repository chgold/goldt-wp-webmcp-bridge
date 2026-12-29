<?php
/**
 * Site-level "drafts only" switch for AI agents.
 *
 * @package GoldtWebMCP
 */

namespace GoldtWebMCP\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One switch for the whole site (default off): when it is on, an AI agent can prepare
 * content but a person publishes it.
 *
 *   - a new post / page / public content type (WooCommerce products included) that a tool
 *     asks to publish, schedule or publish privately is saved as a DRAFT, and the tool result
 *     says so plainly and gives the edit link;
 *   - publishing or scheduling an existing draft is refused (a refusal, not a warning), and so
 *     is every other status change that puts an item in front of readers or (re-)schedules it
 *     (private → published, scheduled → published, a new date for a scheduled item);
 *   - UNPUBLISHING runs at once, with no warning step: published → draft / pending / private,
 *     scheduled → draft / pending / private. Taking something off the public site is the safe
 *     direction and what the mode is for. The result says the item is no longer public and the
 *     activity-log row is marked;
 *   - editing an item visitors do NOT see and that will not go public by itself (draft,
 *     pending, private) runs at once;
 *   - TWO cases wait for the agent's acknowledgement: changing an item that is publicly live
 *     right now and stays live (WordPress has no "save as a pending revision" for a published
 *     item: an update shows at once), and changing an item that is SCHEDULED and stays
 *     scheduled (it goes public by itself at its date, with no person looking — the very thing
 *     this mode exists to prevent). It depends on the sub-setting "Published items":
 *       · "allow with acknowledgement" (default): the first call is not executed and answers
 *         409 `published_item_live` (data.reason `published_item_live` or
 *         `scheduled_item_live`) — the item is live / scheduled, the change will show
 *         immediately / at its date, and the same call must be sent again with
 *         `"acknowledge_live": true`. With that argument the change is made and the
 *         activity-log row says the agent proceeded on a live or scheduled item.
 *         The name follows the `acknowledge_*` arguments of our other tools (acknowledge_risk,
 *         acknowledge_submission_data); it is NOT `confirm` (the user's own confirmation — an
 *         agent can never give it) and NOT `force` (permanent delete / overwrite in many tools).
 *         A tool that needs the user's confirmation still needs it: the acknowledgement is in
 *         addition (it is part of the arguments the user confirms), never instead.
 *       · "refuse": the change is refused (403 drafts_only). The stricter setting also refuses
 *         a change to a SCHEDULED item (its text would go public at its date with no person
 *         looking). Unpublishing stays allowed there too: it only reduces what visitors see,
 *         it can be put back by a person in one click, and the trash — a stronger removal —
 *         was never blocked by this mode.
 *     Moving an item to the trash is not touched — deleting already waits for the user's
 *     confirmation.
 *
 * Enforced in ONE place for every entrance (REST tool endpoint, MCP endpoint, WordPress
 * Abilities, in-process gateway, confirmed actions): Module_Base::run_tool() opens a guard
 * around the callback of every tool that is not `read`, and the guard sits on WordPress's own
 * save path — the `wp_insert_post_data` filter of wp_insert_post(), the function the editor,
 * the REST API and every tool use (wp_update_post() and WooCommerce's product save go through
 * it). The draft is written by WordPress itself, with the status changed before the write;
 * nothing is written to the database directly. Read tools are never guarded.
 *
 * Not covered (documented limits): changes that do not pass wp_insert_post() — post meta
 * (a product's price, SEO fields), terms, comments, and wp_publish_post() (no tool uses it).
 *
 * Option `goldtwmcp_drafts_only` ('1' / '0', default off); filter `goldtwmcp_drafts_only`;
 * constant GOLDTWMCP_DRAFTS_ONLY (true / false) forces it. Sub-setting: option
 * `goldtwmcp_drafts_only_published` ('acknowledge' default / 'refuse'); filter
 * `goldtwmcp_drafts_only_published`.
 *
 * @since 1.8.0
 */
class Drafts_Only_Mode {

	const OPTION = 'goldtwmcp_drafts_only';
	const CODE   = 'drafts_only';
	const LAYER  = 'drafts_only';
	const STATUS = 403;

	/** Sub-setting: what happens to a change of an item that is already published. */
	const OPTION_PUBLISHED = 'goldtwmcp_drafts_only_published';
	const PUBLISHED_ACK    = 'acknowledge';
	const PUBLISHED_REFUSE = 'refuse';

	/** The agent's "I know it is live, change it anyway" argument (accepted by every write tool). */
	const ACK_PARAM = 'acknowledge_live';

	/** Answer to a change of a published or scheduled item sent without the acknowledgement. */
	const CODE_LIVE   = 'published_item_live';
	const STATUS_LIVE = 409;

	/**
	 * The `reason` of the same answer when the item is scheduled (not public yet, but it goes
	 * public by itself at its date). The error code stays CODE_LIVE: one code, one rule for agents.
	 */
	const REASON_SCHEDULED_LIVE = 'scheduled_item_live';

	/** Priority of the guard on wp_insert_post_data: after every other plugin had its say. */
	const PRIORITY = 99999;

	/**
	 * Open guards, innermost last. Each: forced (items saved as draft), pending (creations whose
	 * post id is not known yet), refusal (WP_Error or null), ack (the call carries
	 * acknowledge_live), live (published or scheduled items changed with the acknowledgement), unpublished
	 * (items taken off the public site / whose scheduled publication was cancelled).
	 *
	 * @var array<int,array>
	 */
	private static $frames = array();

	/**
	 * Is the site in drafts-only mode for AI?
	 *
	 * @return bool
	 */
	public static function enabled() {
		if ( defined( 'GOLDTWMCP_DRAFTS_ONLY' ) ) {
			$on = (bool) GOLDTWMCP_DRAFTS_ONLY;
		} else {
			$on = '1' === (string) \get_option( self::OPTION, '0' );
		}
		/**
		 * Filter the site-level drafts-only switch for AI agents.
		 *
		 * @since 1.8.0
		 * @param bool $on True = AI agents save drafts only; a person publishes.
		 */
		return (bool) \apply_filters( 'goldtwmcp_drafts_only', $on );
	}

	/**
	 * Is the setting forced by the constant (the admin checkbox cannot change it)?
	 *
	 * @return bool
	 */
	public static function forced() {
		return defined( 'GOLDTWMCP_DRAFTS_ONLY' );
	}

	/**
	 * Save the switch (admin settings page only — never reachable from a tool).
	 *
	 * @param bool $on New value.
	 * @return void
	 */
	public static function set( $on ) {
		\update_option( self::OPTION, $on ? '1' : '0' );
	}

	/**
	 * What happens to a change of an already published item: 'acknowledge' (default — allowed
	 * when the agent sends acknowledge_live) or 'refuse'.
	 *
	 * @since 1.8.0
	 * @return string
	 */
	public static function published_policy() {
		$policy = self::PUBLISHED_REFUSE === (string) \get_option( self::OPTION_PUBLISHED, self::PUBLISHED_ACK ) ? self::PUBLISHED_REFUSE : self::PUBLISHED_ACK;
		/**
		 * Filter the drafts-only sub-setting for already published items.
		 *
		 * @since 1.8.0
		 * @param string $policy 'acknowledge' (allowed with acknowledge_live) or 'refuse'.
		 */
		$policy = (string) \apply_filters( 'goldtwmcp_drafts_only_published', $policy );
		return self::PUBLISHED_REFUSE === $policy ? self::PUBLISHED_REFUSE : self::PUBLISHED_ACK;
	}

	/**
	 * Save the sub-setting (admin settings page only — never reachable from a tool).
	 *
	 * @param string $policy 'acknowledge' | 'refuse'.
	 * @return void
	 */
	public static function set_published_policy( $policy ) {
		\update_option( self::OPTION_PUBLISHED, self::PUBLISHED_REFUSE === (string) $policy ? self::PUBLISHED_REFUSE : self::PUBLISHED_ACK );
	}

	/**
	 * Does this call carry the acknowledgement (acknowledge_live = true)?
	 *
	 * @param mixed $params Raw tool arguments.
	 * @return bool
	 */
	public static function acknowledged( $params ) {
		return is_array( $params ) && isset( $params[ self::ACK_PARAM ] ) && in_array( $params[ self::ACK_PARAM ], array( true, 'true', 1, '1' ), true );
	}

	/**
	 * Is the acknowledgement argument in use for this tool right now (mode on, sub-setting
	 * "allow with acknowledgement", a tool that is not `read`)?
	 *
	 * @param array $tool Tool definition (required_scope).
	 * @return bool
	 */
	public static function accepts_acknowledgement( array $tool ) {
		return Read_Only_Mode::is_write( $tool ) && self::enabled() && self::PUBLISHED_ACK === self::published_policy();
	}

	/**
	 * Does the tool define an argument called acknowledge_live itself (then it receives it)?
	 *
	 * @param array $tool Tool definition (input_schema as array or object).
	 * @return bool
	 */
	public static function tool_owns_argument( array $tool ) {
		$schema = isset( $tool['input_schema'] ) ? $tool['input_schema'] : null;
		$props  = is_object( $schema ) ? ( $schema->properties ?? null ) : ( is_array( $schema ) ? ( $schema['properties'] ?? null ) : null );
		if ( is_object( $props ) ) {
			return isset( $props->{self::ACK_PARAM} );
		}
		return is_array( $props ) && isset( $props[ self::ACK_PARAM ] );
	}

	/**
	 * A tool's input schema as it is listed to agents (MCP tools/list, WordPress Abilities):
	 * with the optional acknowledge_live argument while it is in use, so a client that sends
	 * only listed arguments can send it. The tool itself never receives the argument.
	 *
	 * @param array $schema Tool input_schema.
	 * @param array $tool   Tool definition (required_scope).
	 * @return array
	 */
	public static function listed_schema( array $schema, array $tool ) {
		if ( ! self::accepts_acknowledgement( $tool ) ) {
			return $schema;
		}
		$props = isset( $schema['properties'] ) ? $schema['properties'] : array();
		$props = is_object( $props ) ? get_object_vars( $props ) : ( is_array( $props ) ? $props : array() );
		if ( ! isset( $props[ self::ACK_PARAM ] ) ) {
			$props[ self::ACK_PARAM ] = array(
				'type'        => 'boolean',
				'description' => 'Drafts-only mode: needed only to change an item that is publicly live right now, or one that is scheduled for publication. Send true only after this call answered published_item_live and the user wants that item changed (a live item changes on the site immediately; a scheduled item goes public with the change at its date, by itself). Never send it on a first call; unpublishing, cancelling a schedule and editing drafts or private items do not need it.',
			);
			$schema['properties']     = $props;
		}
		return $schema;
	}

	/**
	 * Is this post type content a visitor can open (posts, pages, products, public custom
	 * types)? Menu items, orders, coupons, forms, field groups, revisions and uploaded files
	 * are not: their statuses mean something else.
	 *
	 * @param string $type Post type.
	 * @return bool
	 */
	public static function guards_type( $type ) {
		$type    = (string) $type;
		$guarded = 'attachment' !== $type && 'revision' !== $type && \post_type_exists( $type ) && \is_post_type_viewable( $type );
		/**
		 * Filter: does drafts-only mode apply to this post type?
		 *
		 * @since 1.8.0
		 * @param bool   $guarded Default: every viewable post type except attachments.
		 * @param string $type    Post type.
		 */
		return (bool) \apply_filters( 'goldtwmcp_drafts_only_post_type', $guarded, $type );
	}

	/**
	 * Does this status put content in front of readers now or later (publish, future, private,
	 * any custom public status — and a status WordPress does not know, fail closed)?
	 *
	 * @param string $status Post status.
	 * @return bool
	 */
	public static function is_live_status( $status ) {
		$status = (string) $status;
		if ( in_array( $status, array( '', 'draft', 'auto-draft', 'pending', 'trash', 'inherit', 'new' ), true ) ) {
			return false;
		}
		if ( 'future' === $status ) {
			return true;
		}
		$object = \get_post_status_object( $status );
		return ! $object || ! empty( $object->public ) || ! empty( $object->private ) || empty( $object->protected );
	}

	/**
	 * Does a visitor see an item in this status right now (published, a custom public status —
	 * and a status WordPress does not know, fail closed)? Scheduled and private items are not
	 * public: the first is not out yet, the second is for the site's own people.
	 *
	 * @since 1.8.0
	 * @param string $status Post status.
	 * @return bool
	 */
	public static function is_public_status( $status ) {
		$status = (string) $status;
		if ( 'future' === $status || 'private' === $status || ! self::is_live_status( $status ) ) {
			return false;
		}
		$object = \get_post_status_object( $status );
		return ! $object || empty( $object->private );
	}

	/**
	 * The message of a refusal.
	 *
	 * @param string $reason publish | published_item | scheduled_item | published_item_live | scheduled_item_live.
	 * @return string
	 */
	public static function refusal_message( $reason ) {
		if ( self::REASON_SCHEDULED_LIVE === $reason ) {
			return sprintf(
				/* translators: %s: the name of a tool argument, e.g. "acknowledge_live": true (not translated). */
				__( 'Not done yet: this item is scheduled for publication, so a change to it goes public by itself at its date, with no person looking — this site is in drafts-only mode for AI. Nothing was changed. If the user wants the scheduled item changed, send the same call again with %s. Otherwise move it back to draft, or prepare the new text as a new draft.', 'goldt-webmcp-bridge' ),
				'"' . self::ACK_PARAM . '": true'
			);
		}
		if ( self::CODE_LIVE === $reason ) {
			return sprintf(
				/* translators: %s: the name of a tool argument, e.g. "acknowledge_live": true (not translated). */
				__( 'Not done yet: this item is already published, so a change to it shows on the site immediately — this site is in drafts-only mode for AI, and WordPress cannot hold a change to a published item as a draft. Nothing was changed. If the user wants the published item changed now, send the same call again with %s. Otherwise prepare the new text as a new draft.', 'goldt-webmcp-bridge' ),
				'"' . self::ACK_PARAM . '": true'
			);
		}
		if ( 'scheduled_item' === $reason ) {
			return __( 'Not done: this site is in drafts-only mode for AI, and this item is scheduled for publication. An AI agent cannot change it here; a person on the site makes the change. Nothing was changed. You can move it back to draft, or prepare the new text as a new draft.', 'goldt-webmcp-bridge' );
		}
		if ( 'published_item' === $reason ) {
			return __( 'Not done: this site is in drafts-only mode for AI, and this item is already published. An AI agent cannot change published content here; a person on the site makes the change. Nothing was changed. You can prepare the new text as a new draft instead, or unpublish the item.', 'goldt-webmcp-bridge' );
		}
		return __( 'Not done: this site is in drafts-only mode for AI. A person on the site publishes or schedules; an AI agent saves drafts. Nothing was changed.', 'goldt-webmcp-bridge' );
	}

	/**
	 * The note added to the result of a tool whose new item was saved as a draft.
	 *
	 * @return string
	 */
	public static function draft_message() {
		return __( 'Saved as a DRAFT, not published: this site is in drafts-only mode for AI, so a person on the site reviews and publishes it. Tell the user it is a draft and give them the edit link. Do not say it was published, whatever status appears elsewhere in this result.', 'goldt-webmcp-bridge' );
	}

	/**
	 * The note added to the result of a tool that changed a published item with the
	 * acknowledgement.
	 *
	 * @return string
	 */
	public static function live_message() {
		return __( 'Changed on the live site: this item is published, and the change is visible to visitors now (drafts-only mode for AI; you sent the acknowledgement). Tell the user the published item was changed.', 'goldt-webmcp-bridge' );
	}

	/**
	 * The note added to the result of a tool that changed a scheduled item with the
	 * acknowledgement.
	 *
	 * @since 1.8.0
	 * @return string
	 */
	public static function scheduled_message() {
		return __( 'Changed a scheduled item: it is not public yet, but it will be published with this change at its date, by itself (drafts-only mode for AI; you sent the acknowledgement). Tell the user the scheduled item was changed and give them the edit link.', 'goldt-webmcp-bridge' );
	}

	/**
	 * The note added to the result of a tool that took an item off the public site (or cancelled
	 * its scheduled publication). Not a warning — the call ran.
	 *
	 * @since 1.8.0
	 * @return string
	 */
	public static function unpublished_message() {
		return __( 'Done: this item is no longer public — visitors do not see it now, and it will not be published until a person on the site publishes it. Tell the user it was unpublished and give them the edit link.', 'goldt-webmcp-bridge' );
	}

	/**
	 * A refusal as a WP_Error: 403 drafts_only, or 409 published_item_live (a published or a
	 * scheduled item, no acknowledgement yet — the data names the argument to send, and
	 * `reason` says which of the two: published_item_live / scheduled_item_live).
	 *
	 * @param string $reason publish | published_item | scheduled_item | published_item_live | scheduled_item_live.
	 * @param array  $item   id / type of the item, when known.
	 * @return \WP_Error
	 */
	public static function error( $reason, array $item = array() ) {
		$live = self::CODE_LIVE === $reason || self::REASON_SCHEDULED_LIVE === $reason;
		$data = array(
			'status' => $live ? self::STATUS_LIVE : self::STATUS,
			'layer'  => self::LAYER,
			'reason' => (string) $reason,
		);
		if ( $live ) {
			$data['acknowledge'] = array(
				'parameter' => self::ACK_PARAM,
				'value'     => true,
			);
		}
		if ( ! empty( $item['id'] ) ) {
			$data['item'] = array(
				'id'        => (int) $item['id'],
				'type'      => (string) ( $item['type'] ?? '' ),
				'edit_link' => self::edit_link( (int) $item['id'] ),
			);
		}
		return new \WP_Error( $live ? self::CODE_LIVE : self::CODE, self::refusal_message( $reason ), $data );
	}

	/**
	 * Manifest block: tells the agent up front that it can only save drafts.
	 *
	 * @return array
	 */
	public static function manifest_block() {
		$on = self::enabled();
		return array(
			'drafts_only'     => $on,
			'published_items' => $on ? self::published_policy() : '',
			'message'         => $on ? self::agent_summary() : '',
		);
	}

	/**
	 * The mode in one paragraph for an agent (manifest site_policy, MCP instructions).
	 *
	 * @return string
	 */
	public static function agent_summary() {
		$text = 'Drafts-only for AI is on: new content is saved as a draft whatever status you ask for, and publishing or scheduling is refused (403 drafts_only) — a person on the site publishes. Always tell the user the item is a draft and give the edit link. Unpublishing (published or scheduled → draft, pending or private) and editing drafts work as usual, with no extra step.';
		if ( self::PUBLISHED_ACK === self::published_policy() ) {
			return $text . ' Two cases need an extra step: changing an item that is publicly live right now (the change shows on the site at once) and changing an item that is scheduled for publication (it goes public with the change at its date, by itself). There the first call is not executed and answers published_item_live; only if the user wants that item changed, send the same call again with "' . self::ACK_PARAM . '": true. Never send it on a first call.';
		}
		return $text . ' Changes to items that are publicly live or scheduled are refused too.';
	}

	/**
	 * Open a guard around one tool callback. Returns false (and does nothing) when the mode is
	 * off or the tool only reads.
	 *
	 * @param array $tool         Tool definition (required_scope).
	 * @param bool  $acknowledged The call carries acknowledge_live = true.
	 * @return bool Guard opened — the caller must call end() with the callback's result.
	 */
	public static function begin( array $tool, $acknowledged = false ) {
		if ( ! Read_Only_Mode::is_write( $tool ) || ! self::enabled() ) {
			return false;
		}
		if ( empty( self::$frames ) ) {
			\add_filter( 'wp_insert_post_data', array( __CLASS__, 'filter_post_data' ), self::PRIORITY, 2 );
			\add_action( 'wp_insert_post', array( __CLASS__, 'on_post_saved' ), 1, 2 );
		}
		self::$frames[] = array(
			'forced'      => array(),
			'pending'     => array(),
			'refusal'     => null,
			'ack'         => (bool) $acknowledged,
			'live'        => array(),
			'unpublished' => array(),
		);
		return true;
	}

	/**
	 * Close the guard opened by begin() and return what the tool answers.
	 *
	 * @param mixed $result The callback's result (array, WP_Error, …).
	 * @return mixed The result; a refusal (WP_Error) when the guard refused a save, whatever the
	 *               tool made of it; with a `drafts_only` note when items were saved as drafts.
	 */
	public static function end( $result ) {
		$frame = array_pop( self::$frames );
		if ( empty( self::$frames ) ) {
			\remove_filter( 'wp_insert_post_data', array( __CLASS__, 'filter_post_data' ), self::PRIORITY );
			\remove_action( 'wp_insert_post', array( __CLASS__, 'on_post_saved' ), 1 );
		}
		if ( ! is_array( $frame ) ) {
			return $result;
		}
		if ( $frame['refusal'] instanceof \WP_Error ) {
			Audit_Log::mark_drafts_only();
			return $frame['refusal'];
		}
		if ( ! empty( $frame['live'] ) ) {
			// The agent went ahead on a published or scheduled item: the activity-log row says so.
			Audit_Log::mark_drafts_only( true );
			if ( is_array( $result ) ) {
				$changed   = array();
				$public    = false;
				$scheduled = false;
				foreach ( $frame['live'] as $item ) {
					if ( 'future' === (string) $item['status'] ) {
						$scheduled = true;
					} else {
						$public = true;
					}
					$changed[ (int) $item['id'] ] = array(
						'id'        => (int) $item['id'],
						'type'      => (string) $item['type'],
						'status'    => (string) $item['status'],
						'edit_link' => self::edit_link( (int) $item['id'] ),
					);
				}
				$result['drafts_only'] = array(
					'applied'      => false,
					'live_changed' => array(
						'acknowledged' => true,
						'message'      => trim( ( $public ? self::live_message() : '' ) . ' ' . ( $scheduled ? self::scheduled_message() : '' ) ),
						'items'        => array_values( $changed ),
					),
				);
			}
		}
		if ( ! empty( $frame['unpublished'] ) ) {
			// Not a warning: the call ran. The result and the activity-log row say what happened.
			Audit_Log::mark_drafts_only( 'unpublished' );
			if ( is_array( $result ) ) {
				$gone = array();
				foreach ( $frame['unpublished'] as $item ) {
					$gone[ (int) $item['id'] ] = array(
						'id'          => (int) $item['id'],
						'type'        => (string) $item['type'],
						'from_status' => (string) $item['from'],
						'status'      => (string) $item['to'],
						'edit_link'   => self::edit_link( (int) $item['id'] ),
					);
				}
				$note                  = isset( $result['drafts_only'] ) && is_array( $result['drafts_only'] ) ? $result['drafts_only'] : array( 'applied' => false );
				$note['unpublished']   = array(
					'message' => self::unpublished_message(),
					'items'   => array_values( $gone ),
				);
				$result['drafts_only'] = $note;
			}
		}
		if ( empty( $frame['forced'] ) ) {
			return $result;
		}
		Audit_Log::mark_drafts_only();
		if ( ! is_array( $result ) ) {
			return $result;
		}
		$live  = isset( $result['drafts_only']['live_changed'] ) ? $result['drafts_only']['live_changed'] : null;
		$gone  = isset( $result['drafts_only']['unpublished'] ) ? $result['drafts_only']['unpublished'] : null;
		$items = array();
		foreach ( $frame['forced'] as $item ) {
			$items[] = array(
				'id'               => (int) $item['id'],
				'type'             => (string) $item['type'],
				'requested_status' => (string) $item['requested'],
				'saved_status'     => 'draft',
				'edit_link'        => self::edit_link( (int) $item['id'] ),
			);
		}
		$result['drafts_only'] = array(
			'applied' => true,
			'message' => self::draft_message(),
			'items'   => $items,
		);
		if ( null !== $live ) {
			$result['drafts_only']['live_changed'] = $live;
		}
		if ( null !== $gone ) {
			$result['drafts_only']['unpublished'] = $gone;
		}
		return $result;
	}

	/**
	 * The guard on WordPress's save path (wp_insert_post_data — before anything is written).
	 *
	 * @param array $data    Slashed, sanitized post data about to be saved.
	 * @param array $postarr The array passed to wp_insert_post().
	 * @return array
	 * @throws Drafts_Only_Refusal When the save would publish or schedule, or change a publicly live or a scheduled item without the acknowledgement.
	 */
	public static function filter_post_data( $data, $postarr ) {
		$i = count( self::$frames ) - 1;
		if ( $i < 0 || ! is_array( $data ) ) {
			return $data;
		}
		$type = (string) ( $data['post_type'] ?? 'post' );
		if ( ! self::guards_type( $type ) ) {
			return $data;
		}
		$new     = (string) ( $data['post_status'] ?? '' );
		$post_id = is_array( $postarr ) ? (int) ( $postarr['ID'] ?? 0 ) : 0;
		$before  = $post_id > 0 ? \get_post( $post_id ) : null;
		$old     = $before ? (string) $before->post_status : '';

		// A new item (or the first save of WordPress's empty auto-draft).
		if ( ! $before || 'auto-draft' === $old ) {
			if ( self::is_live_status( $new ) ) {
				$data['post_status'] = 'draft';
				// As for any draft: no fixed publication date unless the caller gave one.
				$given = is_array( $postarr ) && ! empty( $postarr['post_date'] ) && '0000-00-00 00:00:00' !== $postarr['post_date'];
				if ( ! $given ) {
					$data['post_date_gmt'] = '0000-00-00 00:00:00';
				}
				if ( $before ) {
					self::$frames[ $i ]['forced'][] = array(
						'id'        => $post_id,
						'type'      => $type,
						'requested' => $new,
					);
				} else {
					self::$frames[ $i ]['pending'][] = array(
						'type'      => $type,
						'requested' => $new,
					);
				}
			}
			return $data;
		}

		// The trash keeps its own gate (deleting waits for the user's confirmation).
		if ( 'trash' === $new ) {
			return $data;
		}
		$old_live = self::is_live_status( $old );

		// 1. A status change that publishes, schedules or widens the audience (draft → published
		// / scheduled / private, private → published, scheduled → published, published →
		// scheduled): a person's job — refused, acknowledged or not. Narrowing to "private" from
		// a published or scheduled item is not publishing.
		if ( $new !== $old && self::is_live_status( $new ) && ! ( 'private' === $new && $old_live ) ) {
			if ( ! $old_live ) {
				// The item this very call created (already turned into a draft above) and saves
				// again with the status it asked for: it stays a draft.
				foreach ( self::$frames as $frame ) {
					foreach ( $frame['forced'] as $item ) {
						if ( (int) $item['id'] === $post_id ) {
							$data['post_status'] = 'draft';
							return $data;
						}
					}
				}
			}
			self::refuse( $i, 'publish', $post_id, $type );
		}
		// A scheduled item keeps the date a person gave it.
		if ( 'future' === $old && 'future' === $new && isset( $data['post_date'] ) && (string) $data['post_date'] !== (string) $before->post_date ) {
			self::refuse( $i, 'publish', $post_id, $type );
		}

		// 2. Unpublishing (published → draft / pending / private, scheduled → the same): fewer
		// readers, never more — it runs at once under both sub-settings, with no warning step.
		// The result and the activity-log row say the item is no longer public.
		if ( $new !== $old && ( self::is_public_status( $old ) || 'future' === $old ) ) {
			self::$frames[ $i ]['unpublished'][] = array(
				'id'   => $post_id,
				'type' => $type,
				'from' => $old,
				'to'   => $new,
			);
			return $data;
		}

		// 3. The one critical case: an item that is publicly live right now and stays live.
		if ( self::is_public_status( $old ) ) {
			if ( self::PUBLISHED_REFUSE === self::published_policy() ) {
				self::refuse( $i, 'published_item', $post_id, $type );
			}
			if ( empty( self::$frames[ $i ]['ack'] ) ) {
				self::refuse( $i, self::CODE_LIVE, $post_id, $type );
			}
			self::$frames[ $i ]['live'][] = array(
				'id'     => $post_id,
				'type'   => $type,
				'status' => $old,
			);
			return $data;
		}

		// 4. A scheduled item that stays scheduled: its text would go public at its date with no
		// person looking — the same gate as a live item. The stricter sub-setting refuses; the
		// default waits for the acknowledgement.
		if ( 'future' === $old ) {
			if ( self::PUBLISHED_REFUSE === self::published_policy() ) {
				self::refuse( $i, 'scheduled_item', $post_id, $type );
			}
			if ( empty( self::$frames[ $i ]['ack'] ) ) {
				self::refuse( $i, self::REASON_SCHEDULED_LIVE, $post_id, $type );
			}
			self::$frames[ $i ]['live'][] = array(
				'id'     => $post_id,
				'type'   => $type,
				'status' => $old,
			);
			return $data;
		}

		// Everything else — a draft, pending or private item that stays out of the visitors'
		// sight and does not go public by itself — is edited like any draft.
		return $data;
	}

	/**
	 * Record the refusal on the open guard and stop the save.
	 *
	 * @param int    $i       Frame index.
	 * @param string $reason  publish | published_item | scheduled_item | published_item_live | scheduled_item_live.
	 * @param int    $post_id Post id.
	 * @param string $type    Post type.
	 * @return void
	 * @throws Drafts_Only_Refusal Always.
	 */
	private static function refuse( $i, $reason, $post_id, $type ) {
		$error = self::error(
			$reason,
			array(
				'id'   => $post_id,
				'type' => $type,
			)
		);
		if ( null === self::$frames[ $i ]['refusal'] ) {
			self::$frames[ $i ]['refusal'] = $error;
		}
		throw new Drafts_Only_Refusal( $error->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Message for the JSON tool result, not HTML output.
	}

	/**
	 * After WordPress saved a post: the id of a creation the guard turned into a draft.
	 *
	 * @param int      $post_id Post id.
	 * @param \WP_Post $post    Post.
	 * @return void
	 */
	public static function on_post_saved( $post_id, $post ) {
		$i = count( self::$frames ) - 1;
		if ( $i < 0 || empty( self::$frames[ $i ]['pending'] ) || ! $post instanceof \WP_Post ) {
			return;
		}
		foreach ( self::$frames[ $i ]['pending'] as $k => $p ) {
			if ( $p['type'] === $post->post_type && 'draft' === $post->post_status ) {
				unset( self::$frames[ $i ]['pending'][ $k ] );
				self::$frames[ $i ]['forced'][] = array(
					'id'        => (int) $post_id,
					'type'      => (string) $post->post_type,
					'requested' => (string) $p['requested'],
				);
				return;
			}
		}
	}

	/**
	 * The edit screen of an item (for the user to review and publish).
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	public static function edit_link( $post_id ) {
		$link = (string) \get_edit_post_link( (int) $post_id, 'raw' );
		return '' !== $link ? $link : \admin_url( 'post.php?post=' . (int) $post_id . '&action=edit' );
	}
}

/**
 * Thrown by the drafts-only guard inside wp_insert_post() to stop a save before it is written.
 *
 * @since 1.8.0
 */
class Drafts_Only_Refusal extends \RuntimeException { // phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound, Generic.Classes.OpeningBraceSameLine.ContentAfterBrace -- Small exception type that belongs to the guard above.
}
