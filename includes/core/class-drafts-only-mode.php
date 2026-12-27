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
 *   - publishing or scheduling an existing draft is refused;
 *   - changing an item that is already published is refused (WordPress has no "save as a
 *     pending revision" for a published item: an update goes live at once). Moving it to the
 *     trash is not touched — deleting already waits for the user's own confirmation.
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
 * constant GOLDTWMCP_DRAFTS_ONLY (true / false) forces it.
 *
 * @since 1.8.0
 */
class Drafts_Only_Mode {

	const OPTION = 'goldtwmcp_drafts_only';
	const CODE   = 'drafts_only';
	const LAYER  = 'drafts_only';
	const STATUS = 403;

	/** Priority of the guard on wp_insert_post_data: after every other plugin had its say. */
	const PRIORITY = 99999;

	/**
	 * Open guards, innermost last. Each: forced (items saved as draft), pending (creations whose
	 * post id is not known yet), refusal (WP_Error or null).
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
	 * The message of a refusal.
	 *
	 * @param string $reason publish | published_item.
	 * @return string
	 */
	public static function refusal_message( $reason ) {
		if ( 'published_item' === $reason ) {
			return __( 'Not done: this site is in drafts-only mode for AI, and this item is already published. An AI agent cannot change published content here; a person on the site makes the change. Nothing was changed. You can prepare the new text as a new draft instead.', 'goldt-webmcp-bridge' );
		}
		return __( 'Not done: this site is in drafts-only mode for AI. An AI agent can save drafts; a person on the site publishes or schedules them. Nothing was changed.', 'goldt-webmcp-bridge' );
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
	 * A refusal as a WP_Error (403, code drafts_only).
	 *
	 * @param string $reason publish | published_item.
	 * @param array  $item   id / type of the item, when known.
	 * @return \WP_Error
	 */
	public static function error( $reason, array $item = array() ) {
		$data = array(
			'status' => self::STATUS,
			'layer'  => self::LAYER,
			'reason' => (string) $reason,
		);
		if ( ! empty( $item['id'] ) ) {
			$data['item'] = array(
				'id'        => (int) $item['id'],
				'type'      => (string) ( $item['type'] ?? '' ),
				'edit_link' => self::edit_link( (int) $item['id'] ),
			);
		}
		return new \WP_Error( self::CODE, self::refusal_message( $reason ), $data );
	}

	/**
	 * Manifest block: tells the agent up front that it can only save drafts.
	 *
	 * @return array
	 */
	public static function manifest_block() {
		$on = self::enabled();
		return array(
			'drafts_only' => $on,
			'message'     => $on ? 'Drafts-only for AI is on: new content is saved as a draft whatever status you ask for, publishing / scheduling and changes to published items are refused (403 drafts_only). A person on the site publishes.' : '',
		);
	}

	/**
	 * Open a guard around one tool callback. Returns false (and does nothing) when the mode is
	 * off or the tool only reads.
	 *
	 * @param array $tool Tool definition (required_scope).
	 * @return bool Guard opened — the caller must call end() with the callback's result.
	 */
	public static function begin( array $tool ) {
		if ( ! Read_Only_Mode::is_write( $tool ) || ! self::enabled() ) {
			return false;
		}
		if ( empty( self::$frames ) ) {
			\add_filter( 'wp_insert_post_data', array( __CLASS__, 'filter_post_data' ), self::PRIORITY, 2 );
			\add_action( 'wp_insert_post', array( __CLASS__, 'on_post_saved' ), 1, 2 );
		}
		self::$frames[] = array(
			'forced'  => array(),
			'pending' => array(),
			'refusal' => null,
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
		if ( empty( $frame['forced'] ) ) {
			return $result;
		}
		Audit_Log::mark_drafts_only();
		if ( ! is_array( $result ) ) {
			return $result;
		}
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
		return $result;
	}

	/**
	 * The guard on WordPress's save path (wp_insert_post_data — before anything is written).
	 *
	 * @param array $data    Slashed, sanitized post data about to be saved.
	 * @param array $postarr The array passed to wp_insert_post().
	 * @return array
	 * @throws Drafts_Only_Refusal When the save would publish, schedule or change a published item.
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

		// An item that readers already see: no change by an agent (the trash keeps its own gate).
		if ( self::is_live_status( $old ) ) {
			if ( 'trash' === $new ) {
				return $data;
			}
			self::refuse( $i, 'published_item', $post_id, $type );
		}

		// A draft / pending item: it may be edited, not published or scheduled.
		if ( self::is_live_status( $new ) ) {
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
			self::refuse( $i, 'publish', $post_id, $type );
		}
		return $data;
	}

	/**
	 * Record the refusal on the open guard and stop the save.
	 *
	 * @param int    $i       Frame index.
	 * @param string $reason  publish | published_item.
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
