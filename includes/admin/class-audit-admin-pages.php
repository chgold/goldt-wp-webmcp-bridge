<?php
/**
 * AI activity log screens: admin log (all rows, CSV, settings) + member page (own rows).
 *
 * @package GoldtWebMCP
 */

namespace GoldtWebMCP\Admin;

use GoldtWebMCP\Core\Audit_Log;
use GoldtWebMCP\Core\Undo_Registry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Goldnat AI Connect › AI activity log (manage_options) and Users › My AI activity (any
 * signed-in user who has AI activity). Undo = POST + nonce in the browser session; a
 * request that carries an Authorization header (an agent's token) is refused.
 *
 * @since 1.4.0
 */
class Audit_Admin_Pages {

	const ADMIN_SLUG  = 'goldtwmcp-ai-activity';
	const MEMBER_SLUG = 'goldtwmcp-my-ai-activity';
	const PER_PAGE    = 50;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'add_menus' ), 21 );
		add_action( 'admin_post_goldtwmcp_audit_undo', array( $this, 'handle_undo' ) );
		add_action( 'admin_post_goldtwmcp_audit_export', array( $this, 'handle_export' ) );
		add_action( 'admin_post_goldtwmcp_audit_settings', array( $this, 'handle_settings' ) );
	}

	/**
	 * Menus.
	 *
	 * @return void
	 */
	public function add_menus() {
		add_submenu_page(
			'goldt-webmcp-bridge',
			esc_html__( 'AI activity log', 'goldt-webmcp-bridge' ),
			esc_html__( 'AI activity log', 'goldt-webmcp-bridge' ),
			'manage_options',
			self::ADMIN_SLUG,
			array( $this, 'render_admin' )
		);
		$parent = current_user_can( 'list_users' ) ? 'users.php' : 'profile.php';
		add_submenu_page(
			$parent,
			esc_html__( 'My AI activity', 'goldt-webmcp-bridge' ),
			esc_html__( 'My AI activity', 'goldt-webmcp-bridge' ),
			'read',
			self::MEMBER_SLUG,
			array( $this, 'render_member' )
		);
	}

	/**
	 * Screen URL with arguments.
	 *
	 * @param bool  $admin Admin screen.
	 * @param array $args  Query args.
	 * @return string
	 */
	private function url( $admin, array $args = array() ) {
		$base = $admin ? admin_url( 'admin.php?page=' . self::ADMIN_SLUG ) : admin_url( ( current_user_can( 'list_users' ) ? 'users.php' : 'profile.php' ) . '?page=' . self::MEMBER_SLUG );
		return add_query_arg( $args, $base );
	}

	/**
	 * Filters from the query string.
	 *
	 * @param bool $admin Admin screen (member: own rows only).
	 * @return array
	 */
	private function filters( $admin ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list filters.
		$get = static function ( $k ) {
			return isset( $_GET[ $k ] ) ? sanitize_text_field( wp_unslash( $_GET[ $k ] ) ) : '';
		};
		$f   = array(
			'user_id'     => $admin ? absint( $get( 'user_id' ) ) : (int) get_current_user_id(),
			'tool'        => $get( 'tool' ),
			'client_id'   => $get( 'client_id' ),
			'outcome'     => sanitize_key( $get( 'outcome' ) ),
			'target_type' => sanitize_key( $get( 'target_type' ) ),
			'target_id'   => $get( 'target_id' ),
			'from'        => $get( 'from' ),
			'to'          => $get( 'to' ),
		);
		if ( $admin && '' !== $get( 'user' ) && ! $f['user_id'] ) {
			$u            = get_user_by( 'login', $get( 'user' ) );
			$f['user_id'] = $u ? (int) $u->ID : -1;
		}
		if ( $admin && ! isset( $_GET['filtered'] ) && '' === $f['from'] ) {
			// First load: the last 7 days, never the whole log.
			$f['from'] = wp_date( 'Y-m-d', time() - 7 * DAY_IN_SECONDS );
		}
		// phpcs:enable
		return $f;
	}

	/**
	 * Admin screen.
	 *
	 * @return void
	 */
	public function render_admin() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'goldt-webmcp-bridge' ) );
		}
		$this->render( true );
	}

	/**
	 * Member screen (own rows).
	 *
	 * @return void
	 */
	public function render_member() {
		if ( ! is_user_logged_in() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'goldt-webmcp-bridge' ) );
		}
		$this->render( false );
	}

	/**
	 * Shared list / detail screen.
	 *
	 * @param bool $admin Admin screen.
	 * @return void
	 */
	private function render( $admin ) {
		Audit_Log::maybe_install();
		Audit_Log::flush();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view parameters; the notice codes come from our own redirect.
		$view   = isset( $_GET['audit_id'] ) ? strtoupper( sanitize_key( wp_unslash( $_GET['audit_id'] ) ) ) : '';
		$notice = isset( $_GET['undo'] ) ? sanitize_key( wp_unslash( $_GET['undo'] ) ) : '';
		$msg    = isset( $_GET['msg'] ) ? sanitize_text_field( wp_unslash( $_GET['msg'] ) ) : '';
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable
		echo '<div class="wrap goldtwmcp-audit">';
		echo '<h1>' . esc_html( $admin ? __( 'AI activity log', 'goldt-webmcp-bridge' ) : __( 'My AI activity', 'goldt-webmcp-bridge' ) ) . '</h1>';
		echo '<p class="description">' . esc_html(
			$admin
				? __( 'Everything AI agents did on this site — allowed, refused, failed and waiting for confirmation. Changes can be undone while the undo window is open.', 'goldt-webmcp-bridge' )
				: __( 'What AI agents did on this site on your behalf. You can undo changes while the undo window is open.', 'goldt-webmcp-bridge' )
		) . '</p>';
		$this->style();
		if ( 'done' === $notice ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'The action was undone.', 'goldt-webmcp-bridge' ) . ( '' !== $msg ? ' ' . esc_html( $msg ) : '' ) . '</p></div>';
		} elseif ( '' !== $notice ) {
			echo '<div class="notice notice-error"><p>' . esc_html( '' !== $msg ? $msg : __( 'The action could not be undone.', 'goldt-webmcp-bridge' ) ) . '</p></div>';
		}
		if ( 'saved' === $notice ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Settings saved.', 'goldt-webmcp-bridge' ) . '</p></div>';
		}

		if ( '' !== $view ) {
			$this->render_detail( $admin, $view );
			echo '</div>';
			return;
		}

		$filters = $this->filters( $admin );
		$res     = Audit_Log::query( $filters, self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE );
		$this->render_filters( $admin, $filters );
		$this->render_table( $admin, $res['rows'] );
		$pages = (int) ceil( $res['total'] / self::PER_PAGE );
		/* translators: 1: number of rows, 2: page, 3: pages */
		echo '<p class="goldtwmcp-audit-count">' . esc_html( sprintf( __( '%1$d actions · page %2$d of %3$d', 'goldt-webmcp-bridge' ), $res['total'], $paged, max( 1, $pages ) ) ) . ' ';
		if ( $paged > 1 ) {
			echo '<a class="button" href="' . esc_url( add_query_arg( 'paged', $paged - 1 ) ) . '">&larr; ' . esc_html__( 'Newer', 'goldt-webmcp-bridge' ) . '</a> ';
		}
		if ( $paged < $pages ) {
			echo '<a class="button" href="' . esc_url( add_query_arg( 'paged', $paged + 1 ) ) . '">' . esc_html__( 'Older', 'goldt-webmcp-bridge' ) . ' &rarr;</a>';
		}
		echo '</p>';
		if ( $admin ) {
			$this->render_settings();
		}
		echo '</div>';
	}

	/**
	 * Inline styles (small, scoped).
	 *
	 * @return void
	 */
	private function style() {
		echo '<style>.goldtwmcp-audit .badge{display:inline-block;padding:1px 8px;border-radius:10px;font-size:12px;line-height:18px;background:#f0f0f1;color:#1d2327}.goldtwmcp-audit .b-success{background:#e7f6ec;color:#0a6b2d}.goldtwmcp-audit .b-denied,.goldtwmcp-audit .b-error,.goldtwmcp-audit .b-rejected{background:#fcf0f1;color:#8a1f23}.goldtwmcp-audit .b-pending_confirmation{background:#fcf9e8;color:#6b5000}.goldtwmcp-audit .b-undone{background:#eef3fb;color:#1d4f91}.goldtwmcp-audit .filters input,.goldtwmcp-audit .filters select{margin:0 6px 6px 0}.goldtwmcp-audit td small{color:#646970}.goldtwmcp-audit pre{white-space:pre-wrap;word-break:break-word;background:#f6f7f7;padding:8px;max-height:280px;overflow:auto}.goldtwmcp-audit .undo-note{color:#646970;font-size:12px}</style>';
	}

	/**
	 * Filter form.
	 *
	 * @param bool  $admin   Admin screen.
	 * @param array $filters Filters.
	 * @return void
	 */
	private function render_filters( $admin, array $filters ) {
		$outcomes = array(
			''                     => __( 'Any result', 'goldt-webmcp-bridge' ),
			'success'              => __( 'Done', 'goldt-webmcp-bridge' ),
			'denied'               => __( 'Refused', 'goldt-webmcp-bridge' ),
			'error'                => __( 'Failed', 'goldt-webmcp-bridge' ),
			'pending_confirmation' => __( 'Waiting for confirmation', 'goldt-webmcp-bridge' ),
			'rejected'             => __( 'Rejected by the user', 'goldt-webmcp-bridge' ),
			'replayed'             => __( 'Repeated (not run again)', 'goldt-webmcp-bridge' ),
		);
		echo '<form method="get" class="filters">';
		echo '<input type="hidden" name="page" value="' . esc_attr( $admin ? self::ADMIN_SLUG : self::MEMBER_SLUG ) . '">';
		echo '<input type="hidden" name="filtered" value="1">';
		if ( $admin ) {
			$user = $filters['user_id'] > 0 ? get_userdata( (int) $filters['user_id'] ) : null;
			echo '<input type="text" name="user" placeholder="' . esc_attr__( 'User name', 'goldt-webmcp-bridge' ) . '" value="' . esc_attr( $user ? $user->user_login : '' ) . '">';
			echo '<input type="text" name="client_id" placeholder="' . esc_attr__( 'AI app', 'goldt-webmcp-bridge' ) . '" value="' . esc_attr( $filters['client_id'] ) . '">';
		}
		echo '<input type="text" name="tool" placeholder="' . esc_attr__( 'Tool name, e.g. updatePost', 'goldt-webmcp-bridge' ) . '" value="' . esc_attr( $filters['tool'] ) . '">';
		echo '<select name="outcome">';
		foreach ( $outcomes as $k => $label ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $filters['outcome'], $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '<label>' . esc_html__( 'From', 'goldt-webmcp-bridge' ) . ' <input type="date" name="from" value="' . esc_attr( $filters['from'] ) . '"></label> ';
		echo '<label>' . esc_html__( 'To', 'goldt-webmcp-bridge' ) . ' <input type="date" name="to" value="' . esc_attr( $filters['to'] ) . '"></label> ';
		submit_button( __( 'Filter', 'goldt-webmcp-bridge' ), 'secondary', '', false );
		if ( $admin ) {
			$export = wp_nonce_url( add_query_arg( array_merge( array( 'action' => 'goldtwmcp_audit_export' ), array_filter( $filters ) ), admin_url( 'admin-post.php' ) ), 'goldtwmcp_audit_export' );
			echo ' <a class="button" href="' . esc_url( $export ) . '">' . esc_html__( 'Export CSV', 'goldt-webmcp-bridge' ) . '</a>';
		}
		echo '</form>';
	}

	/**
	 * Plain label of an outcome.
	 *
	 * @param string $o Outcome.
	 * @return string
	 */
	private function outcome_label( $o ) {
		$l = array(
			'success'              => __( 'Done', 'goldt-webmcp-bridge' ),
			'denied'               => __( 'Refused', 'goldt-webmcp-bridge' ),
			'error'                => __( 'Failed', 'goldt-webmcp-bridge' ),
			'pending_confirmation' => __( 'Waiting for confirmation', 'goldt-webmcp-bridge' ),
			'rejected'             => __( 'Rejected by the user', 'goldt-webmcp-bridge' ),
			'replayed'             => __( 'Repeated (not run again)', 'goldt-webmcp-bridge' ),
		);
		return $l[ $o ] ?? $o;
	}

	/**
	 * The list.
	 *
	 * @param bool  $admin Admin screen.
	 * @param array $rows  Rows.
	 * @return void
	 */
	private function render_table( $admin, array $rows ) {
		echo '<table class="widefat striped"><thead><tr>';
		$cols = array( __( 'When', 'goldt-webmcp-bridge' ) );
		if ( $admin ) {
			$cols[] = __( 'User', 'goldt-webmcp-bridge' );
		}
		$cols = array_merge( $cols, array( __( 'AI app', 'goldt-webmcp-bridge' ), __( 'Tool', 'goldt-webmcp-bridge' ), __( 'Item', 'goldt-webmcp-bridge' ), __( 'Result', 'goldt-webmcp-bridge' ), __( 'Undo', 'goldt-webmcp-bridge' ) ) );
		foreach ( $cols as $c ) {
			echo '<th>' . esc_html( $c ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( empty( $rows ) ) {
			echo '<tr><td colspan="' . count( $cols ) . '">' . esc_html__( 'No AI activity in this period.', 'goldt-webmcp-bridge' ) . '</td></tr>';
		}
		foreach ( $rows as $r ) {
			$detail = $this->url( $admin, array( 'audit_id' => $r['audit_id'] ) );
			echo '<tr>';
			echo '<td><a href="' . esc_url( $detail ) . '">' . esc_html( wp_date( 'Y-m-d H:i:s', (int) $r['log_date'] ) ) . '</a></td>';
			if ( $admin ) {
				echo '<td>' . esc_html( '' !== $r['username'] ? $r['username'] : '#' . $r['user_id'] ) . '</td>';
			}
			$app = '' !== $r['runtime'] ? $r['runtime'] . ' (' . $r['client_id'] . ')' : ( '' !== $r['client_id'] ? $r['client_id'] : $r['channel'] );
			echo '<td>' . esc_html( $app ) . '</td>';
			echo '<td><code>' . esc_html( $r['tool'] ) . '</code>' . ( '' !== $r['undo_of'] ? '<br><small>' . esc_html__( 'undo of an earlier action', 'goldt-webmcp-bridge' ) . '</small>' : '' ) . '</td>';
			$item = '' !== $r['target_type'] ? $r['target_type'] . ' #' . $r['target_id'] : '—';
			$lbl  = '' !== $r['target_type'] ? Audit_Log::visible_label( $r ) : '';
			echo '<td>' . esc_html( $item ) . ( '' !== $lbl ? '<br><small>' . esc_html( $lbl ) . '</small>' : '' ) . '</td>';
			$via = '' !== $r['via'] ? ' <small>(' . esc_html( $r['via'] ) . ')</small>' : '';
			echo '<td><span class="badge b-' . esc_attr( $r['outcome'] ) . '">' . esc_html( $this->outcome_label( $r['outcome'] ) ) . '</span>' . $via . ( '' !== $r['error_code'] ? '<br><small>' . esc_html( $r['error_code'] ) . '</small>' : '' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $via is escaped above.
			echo '<td>';
			$this->render_undo_cell( $admin, $r, false );
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Undo button / state of one row.
	 *
	 * @param bool  $admin  Admin screen.
	 * @param array $r      Row.
	 * @param bool  $detail Detail view (longer text).
	 * @return void
	 */
	private function render_undo_cell( $admin, array $r, $detail ) {
		switch ( (string) $r['undo_state'] ) {
			case 'available':
				$days = Audit_Log::undo_days();
				if ( (int) $r['log_date'] < time() - $days * DAY_IN_SECONDS ) {
					echo '<span class="undo-note">' . esc_html__( 'Undo window closed', 'goldt-webmcp-bridge' ) . '</span>';
					return;
				}
				$conflict = Undo_Registry::conflict( $r );
				$this->undo_form( $admin, $r, false, $conflict );
				if ( $conflict && 'undo_conflict' === $conflict->get_error_code() ) {
					echo '<div class="undo-note">' . esc_html( $conflict->get_error_message() ) . '</div>';
					if ( 'changed_since' === ( $conflict->get_error_data()['reason'] ?? '' ) ) {
						$this->undo_form( $admin, $r, true, $conflict );
					}
				} elseif ( $conflict ) {
					echo '<div class="undo-note">' . esc_html( $conflict->get_error_message() ) . '</div>';
				}
				return;
			case 'undone':
				$by = (int) $r['undone_by'] > 0 ? get_userdata( (int) $r['undone_by'] ) : null;
				/* translators: 1: date, 2: user */
				echo '<span class="badge b-undone">' . esc_html( sprintf( __( 'Undone %1$s by %2$s', 'goldt-webmcp-bridge' ), wp_date( 'Y-m-d H:i', (int) $r['undone_date'] ), $by ? $by->user_login : '#' . (int) $r['undone_by'] ) ) . '</span>';
				return;
			case 'not_undoable':
				echo '<span class="undo-note" title="' . esc_attr( Undo_Registry::reason_text( $r['undo_reason'] ) ) . '">' . esc_html__( 'Cannot be undone', 'goldt-webmcp-bridge' ) . ( $detail ? ' — ' . esc_html( Undo_Registry::reason_text( $r['undo_reason'] ) ) : '' ) . '</span>';
				return;
			case 'expired':
				echo '<span class="undo-note">' . esc_html__( 'Undo window closed', 'goldt-webmcp-bridge' ) . '</span>';
				return;
			default:
				echo '<span class="undo-note">—</span>';
		}
	}

	/**
	 * Undo form (POST + nonce, with a browser confirm dialog).
	 *
	 * @param bool           $admin    Admin screen.
	 * @param array          $r        Row.
	 * @param bool           $force    Force over a later change.
	 * @param \WP_Error|null $conflict Conflict.
	 * @return void
	 */
	private function undo_form( $admin, array $r, $force, $conflict ) {
		if ( ! $force && $conflict ) {
			return;
		}
		$h     = Undo_Registry::get( (string) $r['tool'] );
		$text  = Undo_Registry::describe( $r );
		$notes = array_map( array( Undo_Registry::class, 'note_text' ), (array) ( $h['notes'] ?? array() ) );
		if ( $force ) {
			array_unshift( $notes, __( 'This overwrites the later change.', 'goldt-webmcp-bridge' ) );
		}
		$ask = $text . ( $notes ? "\n\n" . implode( "\n", $notes ) : '' );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline" onsubmit="return confirm(' . esc_attr( wp_json_encode( $ask ) ) . ');">';
		echo '<input type="hidden" name="action" value="goldtwmcp_audit_undo">';
		echo '<input type="hidden" name="audit_id" value="' . esc_attr( $r['audit_id'] ) . '">';
		echo '<input type="hidden" name="screen" value="' . ( $admin ? 'admin' : 'member' ) . '">';
		if ( $force ) {
			echo '<input type="hidden" name="force" value="1">';
		}
		wp_nonce_field( 'goldtwmcp_audit_undo_' . $r['audit_id'] );
		echo '<button type="submit" class="button ' . ( $force ? 'button-link-delete' : 'button-secondary' ) . '">' . esc_html( $force ? __( 'Undo anyway', 'goldt-webmcp-bridge' ) : __( 'Undo', 'goldt-webmcp-bridge' ) ) . '</button>';
		echo '</form>';
	}

	/**
	 * Detail view.
	 *
	 * @param bool   $admin    Admin screen.
	 * @param string $audit_id Audit id.
	 * @return void
	 */
	private function render_detail( $admin, $audit_id ) {
		$r = Audit_Log::get( $audit_id );
		if ( ! $r || ( ! $admin && (int) get_current_user_id() !== (int) $r['user_id'] ) ) {
			echo '<p>' . esc_html__( 'No such action in the log.', 'goldt-webmcp-bridge' ) . '</p>';
			return;
		}
		echo '<p><a href="' . esc_url( $this->url( $admin ) ) . '">&larr; ' . esc_html__( 'Back to the list', 'goldt-webmcp-bridge' ) . '</a></p>';
		$rows = array(
			__( 'Audit id', 'goldt-webmcp-bridge' )     => $r['audit_id'],
			__( 'When', 'goldt-webmcp-bridge' )         => wp_date( 'Y-m-d H:i:s', (int) $r['log_date'] ),
			__( 'User', 'goldt-webmcp-bridge' )         => ( '' !== $r['username'] ? $r['username'] : '' ) . ' (#' . $r['user_id'] . ')',
			__( 'AI app', 'goldt-webmcp-bridge' )       => trim( $r['client_id'] . ( '' !== $r['runtime'] ? ' · ' . $r['runtime'] : '' ) ),
			__( 'Channel', 'goldt-webmcp-bridge' )      => $r['channel'] . ( '' !== $r['caller'] ? ' · ' . $r['caller'] : '' ),
			__( 'Tool', 'goldt-webmcp-bridge' )         => $r['tool'],
			__( 'Result', 'goldt-webmcp-bridge' )       => $this->outcome_label( $r['outcome'] ) . ' (HTTP ' . $r['http_status'] . ( '' !== $r['error_code'] ? ', ' . $r['error_code'] : '' ) . ( '' !== $r['denied_layer'] ? ', ' . $r['denied_layer'] : '' ) . ')',
			__( 'Confirmation', 'goldt-webmcp-bridge' ) => trim( $r['confirmation_id'] . ( '' !== $r['via'] ? ' · ' . $r['via'] : '' ) . ( (int) $r['grant_id'] > 0 ? ' · grant #' . $r['grant_id'] : '' ) ),
			__( 'Item', 'goldt-webmcp-bridge' )         => '' !== $r['target_type'] ? $r['target_type'] . ' #' . $r['target_id'] . ' — ' . Audit_Log::visible_label( $r ) : '',
			__( 'Duration', 'goldt-webmcp-bridge' )     => $r['duration_ms'] . ' ms',
		);
		if ( $admin ) {
			$rows[ __( 'IP address', 'goldt-webmcp-bridge' ) ] = $r['ip_address'];
		}
		if ( '' !== $r['undo_of'] ) {
			$rows[ __( 'Undo of', 'goldt-webmcp-bridge' ) ] = $r['undo_of'];
		}
		echo '<table class="widefat striped" style="max-width:900px"><tbody>';
		foreach ( $rows as $k => $v ) {
			if ( '' === trim( (string) $v ) ) {
				continue;
			}
			echo '<tr><th style="width:180px">' . esc_html( $k ) . '</th><td>' . esc_html( (string) $v ) . '</td></tr>';
		}
		echo '<tr><th>' . esc_html__( 'Undo', 'goldt-webmcp-bridge' ) . '</th><td>';
		$this->render_undo_cell( $admin, $r, true );
		if ( '' !== (string) $r['undo_audit_id'] ) {
			echo ' <a href="' . esc_url( $this->url( $admin, array( 'audit_id' => $r['undo_audit_id'] ) ) ) . '">' . esc_html__( 'the undo', 'goldt-webmcp-bridge' ) . '</a>';
		}
		echo '</td></tr></tbody></table>';
		echo '<h3>' . esc_html__( 'Input (shortened, secrets and personal data masked)', 'goldt-webmcp-bridge' ) . '</h3><pre>' . esc_html( $this->pretty( (string) $r['args_summary'] ) ) . '</pre>';
		echo '<h3>' . esc_html__( 'Answer (shortened)', 'goldt-webmcp-bridge' ) . '</h3><pre>' . esc_html( $this->pretty( (string) $r['result_summary'] ) ) . '</pre>';
		if ( $admin && 'available' === $r['undo_state'] && '' !== (string) $r['before_data'] ) {
			echo '<h3>' . esc_html__( 'Previous values (kept until the undo window closes)', 'goldt-webmcp-bridge' ) . '</h3><pre>' . esc_html( $this->pretty( Audit_Log::summarize( json_decode( (string) $r['before_data'], true ), 4000 ) ) ) . '</pre>';
		}
	}

	/**
	 * Pretty-print a JSON summary.
	 *
	 * @param string $json JSON.
	 * @return string
	 */
	private function pretty( $json ) {
		$d = json_decode( $json, true );
		return null === $d ? $json : (string) wp_json_encode( $d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * Settings box (admin).
	 *
	 * @return void
	 */
	private function render_settings() {
		echo '<h2>' . esc_html__( 'Settings', 'goldt-webmcp-bridge' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="goldtwmcp_audit_settings">';
		wp_nonce_field( 'goldtwmcp_audit_settings' );
		echo '<table class="form-table"><tbody>';
		echo '<tr><th>' . esc_html__( 'Keep the log for', 'goldt-webmcp-bridge' ) . '</th><td><input type="number" min="0" max="3650" name="retention" value="' . esc_attr( (string) Audit_Log::retention_days() ) . '"> ' . esc_html__( 'days (0 = keep forever; at least 7)', 'goldt-webmcp-bridge' ) . '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Undo window', 'goldt-webmcp-bridge' ) . '</th><td><input type="number" min="0" max="3650" name="undo_days" value="' . esc_attr( (string) Audit_Log::undo_days() ) . '"> ' . esc_html__( 'days (0 = undo off; never longer than the log is kept)', 'goldt-webmcp-bridge' ) . '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Read-only actions', 'goldt-webmcp-bridge' ) . '</th><td><label><input type="checkbox" name="log_reads" value="1"' . checked( Audit_Log::log_reads(), true, false ) . '> ' . esc_html__( 'Also log successful read-only actions (refused reads are always logged)', 'goldt-webmcp-bridge' ) . '</label></td></tr>';
		$mode = (string) get_option( Audit_Log::OPT_IP_MODE, 'full' );
		echo '<tr><th>' . esc_html__( 'IP addresses', 'goldt-webmcp-bridge' ) . '</th><td><select name="ip_mode">';
		foreach (
			array(
				'full'      => __( 'Store the full address', 'goldt-webmcp-bridge' ),
				'truncated' => __( 'Store a shortened address', 'goldt-webmcp-bridge' ),
				'none'      => __( 'Do not store', 'goldt-webmcp-bridge' ),
			) as $k => $label
		) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $mode, $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></td></tr></tbody></table>';
		submit_button( __( 'Save settings', 'goldt-webmcp-bridge' ) );
		echo '</form>';
	}

	/**
	 * Refuse requests that carry an agent's token (the screen is for people in a browser).
	 *
	 * @return void
	 */
	private function refuse_token_requests() {
		if ( ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) || ! empty( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
			wp_die( esc_html__( 'This action is only available in your browser session.', 'goldt-webmcp-bridge' ), 403 );
		}
	}

	/**
	 * POST: undo one row.
	 *
	 * @return void
	 */
	public function handle_undo() {
		$this->refuse_token_requests();
		$audit_id = isset( $_POST['audit_id'] ) ? strtoupper( sanitize_key( wp_unslash( $_POST['audit_id'] ) ) ) : '';
		check_admin_referer( 'goldtwmcp_audit_undo_' . $audit_id );
		if ( ! is_user_logged_in() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'goldt-webmcp-bridge' ), 403 );
		}
		$admin = isset( $_POST['screen'] ) && 'admin' === $_POST['screen'] && current_user_can( 'manage_options' );
		$res   = Undo_Registry::undo(
			$audit_id,
			array(
				'force'   => ! empty( $_POST['force'] ),
				'channel' => 'ui',
			)
		);
		$args  = array( 'audit_id' => $audit_id );
		if ( \is_wp_error( $res ) ) {
			$args['undo'] = 'failed';
			$args['msg']  = $res->get_error_message();
		} else {
			$args['undo'] = 'done';
			$args['msg']  = implode( ' ', (array) $res['notes'] );
		}
		wp_safe_redirect( $this->url( $admin, $args ) );
		exit;
	}

	/**
	 * POST: save the settings.
	 *
	 * @return void
	 */
	public function handle_settings() {
		$this->refuse_token_requests();
		check_admin_referer( 'goldtwmcp_audit_settings' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'goldt-webmcp-bridge' ), 403 );
		}
		$ret = isset( $_POST['retention'] ) ? absint( $_POST['retention'] ) : Audit_Log::DEFAULT_RETAIN;
		$ret = 0 === $ret ? 0 : max( 7, min( 3650, $ret ) );
		$und = isset( $_POST['undo_days'] ) ? min( 3650, absint( $_POST['undo_days'] ) ) : Audit_Log::DEFAULT_UNDO;
		if ( $ret > 0 && $und > $ret ) {
			$und = $ret;
		}
		$mode = isset( $_POST['ip_mode'] ) ? sanitize_key( wp_unslash( $_POST['ip_mode'] ) ) : 'full';
		update_option( Audit_Log::OPT_RETENTION, $ret );
		update_option( Audit_Log::OPT_UNDO_DAYS, $und );
		update_option( Audit_Log::OPT_LOG_READS, empty( $_POST['log_reads'] ) ? 0 : 1 );
		update_option( Audit_Log::OPT_IP_MODE, in_array( $mode, array( 'full', 'truncated', 'none' ), true ) ? $mode : 'full' );
		wp_safe_redirect( $this->url( true, array( 'undo' => 'saved' ) ) );
		exit;
	}

	/**
	 * GET (nonce): CSV of the filtered rows, admins only.
	 *
	 * @return void
	 */
	public function handle_export() {
		$this->refuse_token_requests();
		check_admin_referer( 'goldtwmcp_audit_export' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'goldt-webmcp-bridge' ), 403 );
		}
		Audit_Log::flush();
		$f = array();
		foreach ( array( 'user_id', 'tool', 'client_id', 'outcome', 'target_type', 'target_id', 'from', 'to' ) as $k ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce checked above.
			$f[ $k ] = isset( $_GET[ $k ] ) ? sanitize_text_field( wp_unslash( $_GET[ $k ] ) ) : '';
		}
		$f['user_id'] = absint( $f['user_id'] );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="ai-activity-' . gmdate( 'Ymd-His' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming CSV to the browser.
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- UTF-8 BOM for spreadsheet apps.
		fputcsv( $out, self::csv_header() );
		$written = 0;
		$offset  = 0;
		do {
			$res = Audit_Log::query( $f, 1000, $offset );
			foreach ( $res['rows'] as $r ) {
				fputcsv( $out, self::csv_row( $r ) );
				++$written;
			}
			$offset += 1000;
			$got     = count( $res['rows'] );
		} while ( 1000 === $got && $written < 50000 );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Streaming CSV.
		exit;
	}

	/**
	 * CSV header.
	 *
	 * @return string[]
	 */
	public static function csv_header() {
		return array( 'audit_id', 'date_utc', 'user_id', 'username', 'client_id', 'runtime', 'channel', 'tool', 'outcome', 'http_status', 'error_code', 'denied_layer', 'confirmation_id', 'via', 'target_type', 'target_id', 'target_label', 'undo_state', 'undo_reason', 'undo_of', 'ip_address', 'args_summary' );
	}

	/**
	 * One CSV row, safe against formula injection.
	 *
	 * @param array $r Row.
	 * @return string[]
	 */
	public static function csv_row( array $r ) {
		$vals = array( $r['audit_id'], gmdate( 'Y-m-d H:i:s', (int) $r['log_date'] ), $r['user_id'], $r['username'], $r['client_id'], $r['runtime'], $r['channel'], $r['tool'], $r['outcome'], $r['http_status'], $r['error_code'], $r['denied_layer'], $r['confirmation_id'], $r['via'], $r['target_type'], $r['target_id'], $r['target_label'], $r['undo_state'], $r['undo_reason'], $r['undo_of'], $r['ip_address'], (string) $r['args_summary'] );
		return array_map( array( __CLASS__, 'csv_cell' ), $vals );
	}

	/**
	 * Prefix cells a spreadsheet would run as a formula.
	 *
	 * @param mixed $v Value.
	 * @return string
	 */
	public static function csv_cell( $v ) {
		$v = (string) $v;
		return ( '' !== $v && false !== strpos( "=+-@\t\r", $v[0] ) ) ? "'" . $v : $v;
	}
}
