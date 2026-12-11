<?php
/**
 * Built-in undo handlers for the WordPress content tools (servio-audit-v1 §7).
 *
 * @package GoldtWebMCP
 */

namespace GoldtWebMCP\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Undo handlers for the WordPress content tools of the `wordpress` module (Goldnat AI
 * Connect Pro and any add-on that registers the same names). Every reverse runs through
 * the function the WordPress screen uses, as the undoing user, with the screen's own
 * capability check (SEC-26):
 *
 * - create post / page / duplicate        → wp_trash_post()            (edit.php "Trash")
 * - update post / page, schedule, featured → wp_update_post() + set_post_thumbnail()
 * - trash post / page, deletePost (trash)  → wp_untrash_post() + previous status
 * - restore post / page                    → wp_trash_post()
 * - comment status (approve/hold/spam/trash) → wp_set_comment_status() / wp_untrash_comment() / wp_unspam_comment()
 * - create comment / reply                 → wp_trash_comment()
 * - update comment                         → wp_update_comment()
 * - create term / category / tag           → wp_delete_term()            (terms have no trash)
 * - update term                            → wp_update_term()
 *
 * @since 1.4.0
 */
class WP_Undo_Handlers {

	/**
	 * Register the handlers (plugins_loaded, before any call).
	 *
	 * @return void
	 */
	public static function register() {
		$m = 'wordpress'; // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Tool namespace.

		$create_post = array(
			'label'        => __( 'Move the new item to the trash', 'goldt-webmcp-bridge' ),
			'needs_before' => false,
			'target'       => array( __CLASS__, 'post_target' ),
			'fingerprint'  => array( __CLASS__, 'post_fingerprint' ),
			'undo'         => array( __CLASS__, 'undo_trash_post' ),
			'destructive'  => true,
			'notes'        => array( 'published' ),
		);
		foreach ( array( 'createPost', 'createPage', 'duplicatePost', 'duplicatePage' ) as $t ) {
			Undo_Registry::register( "$m.$t", $create_post );
		}

		$update_post = array(
			'label'       => __( 'Restore the previous title, content, status and date', 'goldt-webmcp-bridge' ),
			'capture'     => array( __CLASS__, 'post_capture' ),
			'target'      => array( __CLASS__, 'post_target' ),
			'fingerprint' => array( __CLASS__, 'post_fingerprint' ),
			'undo'        => array( __CLASS__, 'undo_restore_post' ),
			'destructive' => false,
		);
		foreach ( array( 'updatePost', 'updatePage', 'schedulePost', 'unschedulePost', 'approvePendingPost', 'setFeaturedMedia' ) as $t ) {
			Undo_Registry::register( "$m.$t", $update_post );
		}

		$untrash = array(
			'label'       => __( 'Take the item out of the trash (previous status)', 'goldt-webmcp-bridge' ),
			'capture'     => array( __CLASS__, 'post_capture' ),
			'target'      => array( __CLASS__, 'post_target' ),
			'fingerprint' => array( __CLASS__, 'post_fingerprint' ),
			'undo'        => array( __CLASS__, 'undo_untrash_post' ),
			'destructive' => false,
			'undoable'    => array( __CLASS__, 'trashed_not_deleted' ),
		);
		foreach ( array( 'trashPost', 'trashPage', 'deletePost' ) as $t ) {
			Undo_Registry::register( "$m.$t", $untrash );
		}

		$retrash = $create_post;
		unset( $retrash['notes'] );
		$retrash['label'] = __( 'Move the item back to the trash', 'goldt-webmcp-bridge' );
		foreach ( array( 'restorePost', 'restorePage' ) as $t ) {
			Undo_Registry::register( "$m.$t", $retrash );
		}

		$comment_status = array(
			'label'       => __( 'Set the comment back to its previous status', 'goldt-webmcp-bridge' ),
			'capture'     => array( __CLASS__, 'comment_capture' ),
			'target'      => array( __CLASS__, 'comment_target' ),
			'fingerprint' => array( __CLASS__, 'comment_fingerprint' ),
			'undo'        => array( __CLASS__, 'undo_comment_status' ),
			'destructive' => false,
		);
		foreach ( array( 'approveComment', 'unapproveComment', 'spamComment', 'unspamComment', 'trashComment' ) as $t ) {
			Undo_Registry::register( "$m.$t", $comment_status );
		}

		$new_comment = array(
			'label'        => __( 'Move the new comment to the trash', 'goldt-webmcp-bridge' ),
			'needs_before' => false,
			'target'       => array( __CLASS__, 'comment_target' ),
			'fingerprint'  => array( __CLASS__, 'comment_fingerprint' ),
			'undo'         => array( __CLASS__, 'undo_trash_comment' ),
			'destructive'  => true,
			'notes'        => array( 'mail_sent' ),
		);
		foreach ( array( 'createComment', 'replyToComment' ) as $t ) {
			Undo_Registry::register( "$m.$t", $new_comment );
		}

		Undo_Registry::register(
			"$m.updateComment",
			array(
				'label'       => __( 'Restore the previous comment text and status', 'goldt-webmcp-bridge' ),
				'capture'     => array( __CLASS__, 'comment_capture' ),
				'target'      => array( __CLASS__, 'comment_target' ),
				'fingerprint' => array( __CLASS__, 'comment_fingerprint' ),
				'undo'        => array( __CLASS__, 'undo_update_comment' ),
				'destructive' => false,
			)
		);

		$new_term = array(
			'label'        => __( 'Delete the new category / tag', 'goldt-webmcp-bridge' ),
			'needs_before' => false,
			'target'       => array( __CLASS__, 'term_target' ),
			'fingerprint'  => array( __CLASS__, 'term_fingerprint' ),
			'undo'         => array( __CLASS__, 'undo_delete_term' ),
			'destructive'  => true,
			'notes'        => array( 'term_removed' ),
		);
		foreach ( array( 'createTerm', 'createCategory', 'createTag' ) as $t ) {
			Undo_Registry::register( "$m.$t", $new_term );
		}

		Undo_Registry::register(
			"$m.updateTerm",
			array(
				'label'       => __( 'Restore the previous name, slug, description and parent', 'goldt-webmcp-bridge' ),
				'capture'     => array( __CLASS__, 'term_capture' ),
				'target'      => array( __CLASS__, 'term_target' ),
				'fingerprint' => array( __CLASS__, 'term_fingerprint' ),
				'undo'        => array( __CLASS__, 'undo_update_term' ),
				'destructive' => false,
			)
		);
	}

	// ---------------------------------------------------------------- helpers.

	/**
	 * First integer id among $keys in the result (or its data) and then the arguments.
	 *
	 * @param array $keys   Keys in order.
	 * @param array $args   Arguments.
	 * @param mixed $result Result.
	 * @return int
	 */
	private static function find_id( array $keys, array $args, $result ) {
		$scan = array();
		if ( is_array( $result ) ) {
			if ( isset( $result['data'] ) && is_array( $result['data'] ) ) {
				$scan[] = $result['data'];
			}
			$scan[] = $result;
		}
		$scan[] = $args;
		foreach ( $scan as $src ) {
			foreach ( $keys as $k ) {
				if ( isset( $src[ $k ] ) && is_numeric( $src[ $k ] ) && (int) $src[ $k ] > 0 ) {
					return (int) $src[ $k ];
				}
			}
		}
		return 0;
	}

	/**
	 * A forbidden error (the screen's own refusal).
	 *
	 * @param string $what Text.
	 * @return \WP_Error
	 */
	private static function forbidden( $what ) {
		return new \WP_Error( 'forbidden', $what, array( 'status' => 403 ) );
	}

	// ------------------------------------------------------------------ posts.

	/**
	 * Post id of a call.
	 *
	 * @param array $args   Arguments.
	 * @param mixed $result Result.
	 * @return int
	 */
	private static function post_id( array $args, $result = null ) {
		return self::find_id( array( 'post_id', 'page_id', 'new_id', 'new_post_id', 'id', 'ID' ), $args, $result );
	}

	/**
	 * Snapshot of a post before the write.
	 *
	 * @param array $args    Arguments.
	 * @param int   $user_id User (unused).
	 * @return array|null
	 */
	public static function post_capture( array $args, $user_id = 0 ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Handler signature.
		$post = get_post( self::post_id( $args ) );
		if ( ! $post ) {
			return null;
		}
		return array(
			'ID'             => (int) $post->ID,
			'post_title'     => $post->post_title,
			'post_content'   => $post->post_content,
			'post_excerpt'   => $post->post_excerpt,
			'post_status'    => $post->post_status,
			'post_date'      => $post->post_date,
			'post_date_gmt'  => $post->post_date_gmt,
			'post_parent'    => (int) $post->post_parent,
			'menu_order'     => (int) $post->menu_order,
			'thumbnail_id'   => (int) get_post_thumbnail_id( $post->ID ),
			'categories'     => 'post' === $post->post_type ? wp_get_post_categories( $post->ID ) : array(),
			'tags'           => 'post' === $post->post_type ? wp_get_post_tags( $post->ID, array( 'fields' => 'names' ) ) : array(),
			'trash_previous' => (string) get_post_meta( $post->ID, '_wp_trash_meta_status', true ),
		);
	}

	/**
	 * Target of a post call.
	 *
	 * @param array      $args   Arguments.
	 * @param mixed      $result Result.
	 * @param array|null $before Snapshot.
	 * @return array
	 */
	public static function post_target( array $args, $result = null, $before = null ) {
		$id   = is_array( $before ) && ! empty( $before['ID'] ) ? (int) $before['ID'] : self::post_id( $args, $result );
		$post = $id ? get_post( $id ) : null;
		if ( ! $post ) {
			return array();
		}
		return array(
			'type'  => 'page' === $post->post_type ? 'page' : 'post',
			'id'    => (string) $post->ID,
			'label' => '' !== $post->post_title ? $post->post_title : '#' . $post->ID,
		);
	}

	/**
	 * State of the fields the post tools change.
	 *
	 * @param array $target Target.
	 * @return string|null
	 */
	public static function post_fingerprint( array $target ) {
		$post = get_post( (int) $target['id'] );
		if ( ! $post ) {
			return null;
		}
		return wp_json_encode(
			array(
				$post->post_title,
				$post->post_content,
				$post->post_excerpt,
				$post->post_status,
				$post->post_date_gmt,
				(int) $post->post_parent,
				(int) $post->menu_order,
				(int) get_post_thumbnail_id( $post->ID ),
			)
		);
	}

	/**
	 * Undo a create / restore: move to the trash (edit.php "Trash").
	 *
	 * @param array $entry Row + target + before.
	 * @return true|\WP_Error
	 */
	public static function undo_trash_post( array $entry ) {
		$id   = (int) $entry['target']['id'];
		$post = get_post( $id );
		if ( ! $post ) {
			return new \WP_Error( 'undo_target_gone', __( 'The item no longer exists.', 'goldt-webmcp-bridge' ), array( 'status' => 410 ) );
		}
		if ( ! current_user_can( 'delete_post', $id ) ) {
			return self::forbidden( __( 'You may not move this item to the trash.', 'goldt-webmcp-bridge' ) );
		}
		if ( 'trash' === $post->post_status ) {
			return true;
		}
		return wp_trash_post( $id ) ? true : new \WP_Error( 'undo_failed', __( 'Could not move the item to the trash.', 'goldt-webmcp-bridge' ), array( 'status' => 500 ) );
	}

	/**
	 * Undo an update: write the previous values back (post.php "Update").
	 *
	 * @param array $entry Row + target + before.
	 * @return true|\WP_Error
	 */
	public static function undo_restore_post( array $entry ) {
		$b    = is_array( $entry['before'] ) ? $entry['before'] : array();
		$id   = (int) ( $b['ID'] ?? $entry['target']['id'] );
		$post = get_post( $id );
		if ( ! $post || empty( $b ) ) {
			return new \WP_Error( 'undo_target_gone', __( 'The item no longer exists.', 'goldt-webmcp-bridge' ), array( 'status' => 410 ) );
		}
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return self::forbidden( __( 'You may not edit this item.', 'goldt-webmcp-bridge' ) );
		}
		$type_obj = get_post_type_object( $post->post_type );
		if ( in_array( $b['post_status'], array( 'publish', 'future', 'private' ), true ) && $post->post_status !== $b['post_status'] && $type_obj && ! current_user_can( $type_obj->cap->publish_posts ) ) {
			return self::forbidden( __( 'Restoring the previous status needs the right to publish.', 'goldt-webmcp-bridge' ) );
		}
		$data = array(
			'ID'            => $id,
			'post_title'    => $b['post_title'],
			'post_content'  => $b['post_content'],
			'post_excerpt'  => $b['post_excerpt'],
			'post_status'   => $b['post_status'],
			'post_date'     => $b['post_date'],
			'post_date_gmt' => $b['post_date_gmt'],
			'post_parent'   => (int) $b['post_parent'],
			'menu_order'    => (int) $b['menu_order'],
			'edit_date'     => true,
		);
		if ( 'post' === $post->post_type ) {
			$data['post_category'] = array_map( 'intval', (array) $b['categories'] );
			$data['tags_input']    = array_map( 'strval', (array) $b['tags'] );
		}
		$r = wp_update_post( wp_slash( $data ), true );
		if ( \is_wp_error( $r ) ) {
			return $r;
		}
		if ( (int) $b['thumbnail_id'] > 0 ) {
			set_post_thumbnail( $id, (int) $b['thumbnail_id'] );
		} else {
			delete_post_thumbnail( $id );
		}
		return true;
	}

	/**
	 * A deletePost that trashed (not forced) can be undone; a forced one cannot.
	 *
	 * @param array      $args   Arguments.
	 * @param mixed      $result Result.
	 * @param array|null $before Snapshot.
	 * @return string
	 */
	public static function trashed_not_deleted( array $args, $result, $before ) {
		$id = is_array( $before ) ? (int) ( $before['ID'] ?? 0 ) : 0;
		if ( ! $id || ! get_post( $id ) ) {
			return 'permanent_delete';
		}
		return 'trash' === get_post_status( $id ) ? '' : 'permanent_delete';
	}

	/**
	 * Undo a trash: wp_untrash_post() with the status the item had (edit.php "Restore").
	 *
	 * @param array $entry Row + target + before.
	 * @return true|\WP_Error
	 */
	public static function undo_untrash_post( array $entry ) {
		$id   = (int) $entry['target']['id'];
		$post = get_post( $id );
		if ( ! $post ) {
			return new \WP_Error( 'undo_target_gone', __( 'The item was deleted for good.', 'goldt-webmcp-bridge' ), array( 'status' => 410 ) );
		}
		if ( ! current_user_can( 'delete_post', $id ) ) {
			return self::forbidden( __( 'You may not restore this item.', 'goldt-webmcp-bridge' ) );
		}
		if ( 'trash' !== $post->post_status ) {
			return true;
		}
		add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
		$ok = wp_untrash_post( $id );
		remove_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10 );
		return $ok ? true : new \WP_Error( 'undo_failed', __( 'Could not restore the item.', 'goldt-webmcp-bridge' ), array( 'status' => 500 ) );
	}

	// --------------------------------------------------------------- comments.

	/**
	 * Comment id of a call.
	 *
	 * @param array $args   Arguments.
	 * @param mixed $result Result.
	 * @return int
	 */
	private static function comment_id( array $args, $result = null ) {
		// A NEW comment's id comes from the result only: the arguments of a reply hold the
		// PARENT comment_id, which must never become the target.
		unset( $args );
		return self::find_id( array( 'comment_id', 'new_comment_id', 'id' ), array(), $result );
	}

	/**
	 * Snapshot of a comment.
	 *
	 * @param array $args    Arguments.
	 * @param int   $user_id User.
	 * @return array|null
	 */
	public static function comment_capture( array $args, $user_id = 0 ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Handler signature.
		$c = get_comment( self::find_id( array( 'comment_id' ), $args, null ) );
		if ( ! $c ) {
			return null;
		}
		return array(
			'comment_ID'      => (int) $c->comment_ID,
			'comment_content' => $c->comment_content,
			'status'          => (string) wp_get_comment_status( $c ),
		);
	}

	/**
	 * Target of a comment call.
	 *
	 * @param array      $args   Arguments.
	 * @param mixed      $result Result.
	 * @param array|null $before Snapshot.
	 * @return array
	 */
	public static function comment_target( array $args, $result = null, $before = null ) {
		$id = is_array( $before ) && ! empty( $before['comment_ID'] ) ? (int) $before['comment_ID'] : self::comment_id( $args, $result );
		$c  = $id ? get_comment( $id ) : null;
		if ( ! $c ) {
			return array();
		}
		return array(
			'type'  => 'comment',
			'id'    => (string) $c->comment_ID,
			'label' => wp_html_excerpt( (string) $c->comment_content, 60, '…' ),
		);
	}

	/**
	 * State of a comment.
	 *
	 * @param array $target Target.
	 * @return string|null
	 */
	public static function comment_fingerprint( array $target ) {
		$c = get_comment( (int) $target['id'] );
		return $c ? wp_json_encode( array( $c->comment_content, (string) wp_get_comment_status( $c ) ) ) : null;
	}

	/**
	 * Set a comment's status the way edit-comments.php does.
	 *
	 * @param int    $id     Comment id.
	 * @param string $status approved | unapproved | spam | trash.
	 * @return bool
	 */
	private static function set_comment_status( $id, $status ) {
		$now = (string) wp_get_comment_status( $id );
		if ( $now === $status ) {
			return true;
		}
		if ( 'trash' === $now ) {
			wp_untrash_comment( $id );
		} elseif ( 'spam' === $now ) {
			wp_unspam_comment( $id );
		}
		$now = (string) wp_get_comment_status( $id );
		if ( $now === $status ) {
			return true;
		}
		switch ( $status ) {
			case 'approved':
				return (bool) wp_set_comment_status( $id, 'approve' );
			case 'unapproved':
				return (bool) wp_set_comment_status( $id, 'hold' );
			case 'spam':
				return (bool) wp_spam_comment( $id );
			case 'trash':
				return (bool) wp_trash_comment( $id );
		}
		return false;
	}

	/**
	 * Undo a comment status change.
	 *
	 * @param array $entry Row + target + before.
	 * @return true|\WP_Error
	 */
	public static function undo_comment_status( array $entry ) {
		$b  = is_array( $entry['before'] ) ? $entry['before'] : array();
		$id = (int) ( $b['comment_ID'] ?? $entry['target']['id'] );
		if ( ! get_comment( $id ) || empty( $b['status'] ) ) {
			return new \WP_Error( 'undo_target_gone', __( 'The comment no longer exists.', 'goldt-webmcp-bridge' ), array( 'status' => 410 ) );
		}
		if ( ! current_user_can( 'edit_comment', $id ) ) {
			return self::forbidden( __( 'You may not moderate this comment.', 'goldt-webmcp-bridge' ) );
		}
		return self::set_comment_status( $id, (string) $b['status'] ) ? true : new \WP_Error( 'undo_failed', __( 'Could not change the comment status.', 'goldt-webmcp-bridge' ), array( 'status' => 500 ) );
	}

	/**
	 * Undo a new comment: trash it.
	 *
	 * @param array $entry Row + target.
	 * @return true|\WP_Error
	 */
	public static function undo_trash_comment( array $entry ) {
		$id = (int) $entry['target']['id'];
		if ( ! get_comment( $id ) ) {
			return new \WP_Error( 'undo_target_gone', __( 'The comment no longer exists.', 'goldt-webmcp-bridge' ), array( 'status' => 410 ) );
		}
		if ( ! current_user_can( 'edit_comment', $id ) ) {
			return self::forbidden( __( 'You may not moderate this comment.', 'goldt-webmcp-bridge' ) );
		}
		return self::set_comment_status( $id, 'trash' ) ? true : new \WP_Error( 'undo_failed', __( 'Could not trash the comment.', 'goldt-webmcp-bridge' ), array( 'status' => 500 ) );
	}

	/**
	 * Undo a comment edit (comment.php "Update Comment" → wp_update_comment).
	 *
	 * @param array $entry Row + target + before.
	 * @return true|\WP_Error
	 */
	public static function undo_update_comment( array $entry ) {
		$b  = is_array( $entry['before'] ) ? $entry['before'] : array();
		$id = (int) ( $b['comment_ID'] ?? 0 );
		if ( ! $id || ! get_comment( $id ) ) {
			return new \WP_Error( 'undo_target_gone', __( 'The comment no longer exists.', 'goldt-webmcp-bridge' ), array( 'status' => 410 ) );
		}
		if ( ! current_user_can( 'edit_comment', $id ) ) {
			return self::forbidden( __( 'You may not edit this comment.', 'goldt-webmcp-bridge' ) );
		}
		$r = wp_update_comment(
			wp_slash(
				array(
					'comment_ID'      => $id,
					'comment_content' => (string) $b['comment_content'],
				)
			),
			true
		);
		if ( \is_wp_error( $r ) ) {
			return $r;
		}
		return self::set_comment_status( $id, (string) $b['status'] ) ? true : new \WP_Error( 'undo_failed', __( 'Could not change the comment status.', 'goldt-webmcp-bridge' ), array( 'status' => 500 ) );
	}

	// ------------------------------------------------------------------ terms.

	/**
	 * Snapshot of a term.
	 *
	 * @param array $args    Arguments.
	 * @param int   $user_id User.
	 * @return array|null
	 */
	public static function term_capture( array $args, $user_id = 0 ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Handler signature.
		$t = get_term( self::find_id( array( 'term_id' ), $args, null ) );
		if ( ! $t || \is_wp_error( $t ) ) {
			return null;
		}
		return array(
			'term_id'     => (int) $t->term_id,
			'taxonomy'    => $t->taxonomy,
			'name'        => $t->name,
			'slug'        => $t->slug,
			'description' => $t->description,
			'parent'      => (int) $t->parent,
		);
	}

	/**
	 * Target of a term call.
	 *
	 * @param array      $args   Arguments.
	 * @param mixed      $result Result.
	 * @param array|null $before Snapshot.
	 * @return array
	 */
	public static function term_target( array $args, $result = null, $before = null ) {
		$id = is_array( $before ) && ! empty( $before['term_id'] ) ? (int) $before['term_id'] : self::find_id( array( 'term_id', 'id' ), array(), $result );
		$t  = $id ? get_term( $id ) : null;
		if ( ! $t || \is_wp_error( $t ) ) {
			return array();
		}
		return array(
			'type'  => 'term',
			'id'    => (string) $t->term_id,
			'label' => $t->name . ' (' . $t->taxonomy . ')',
		);
	}

	/**
	 * State of a term (name, slug, description, parent, use count).
	 *
	 * @param array $target Target.
	 * @return string|null
	 */
	public static function term_fingerprint( array $target ) {
		$t = get_term( (int) $target['id'] );
		if ( ! $t || \is_wp_error( $t ) ) {
			return null;
		}
		return wp_json_encode( array( $t->name, $t->slug, $t->description, (int) $t->parent, (int) $t->count ) );
	}

	/**
	 * Undo a new term: delete it (edit-tags.php "Delete").
	 *
	 * @param array $entry Row + target.
	 * @return true|\WP_Error
	 */
	public static function undo_delete_term( array $entry ) {
		$t = get_term( (int) $entry['target']['id'] );
		if ( ! $t || \is_wp_error( $t ) ) {
			return new \WP_Error( 'undo_target_gone', __( 'The term no longer exists.', 'goldt-webmcp-bridge' ), array( 'status' => 410 ) );
		}
		if ( ! current_user_can( 'delete_term', (int) $t->term_id ) ) {
			return self::forbidden( __( 'You may not delete this term.', 'goldt-webmcp-bridge' ) );
		}
		$r = wp_delete_term( (int) $t->term_id, $t->taxonomy );
		if ( \is_wp_error( $r ) ) {
			return $r;
		}
		return $r ? true : new \WP_Error( 'undo_failed', __( 'The default category cannot be deleted.', 'goldt-webmcp-bridge' ), array( 'status' => 409 ) );
	}

	/**
	 * Undo a term edit (edit-tags.php "Update" → wp_update_term).
	 *
	 * @param array $entry Row + target + before.
	 * @return true|\WP_Error
	 */
	public static function undo_update_term( array $entry ) {
		$b = is_array( $entry['before'] ) ? $entry['before'] : array();
		$t = ! empty( $b['term_id'] ) ? get_term( (int) $b['term_id'] ) : null;
		if ( ! $t || \is_wp_error( $t ) ) {
			return new \WP_Error( 'undo_target_gone', __( 'The term no longer exists.', 'goldt-webmcp-bridge' ), array( 'status' => 410 ) );
		}
		if ( ! current_user_can( 'edit_term', (int) $t->term_id ) ) {
			return self::forbidden( __( 'You may not edit this term.', 'goldt-webmcp-bridge' ) );
		}
		$r = wp_update_term(
			(int) $t->term_id,
			$t->taxonomy,
			wp_slash(
				array(
					'name'        => $b['name'],
					'slug'        => $b['slug'],
					'description' => $b['description'],
					'parent'      => (int) $b['parent'],
				)
			)
		);
		return \is_wp_error( $r ) ? $r : true;
	}
}
