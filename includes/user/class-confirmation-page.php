<?php
/**
 * The user's own confirm page for AI actions that need confirmation.
 *
 * @package GoldtWebMCP
 */

namespace GoldtWebMCP\User;

use GoldtWebMCP\Core\Confirmation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Users › AI actions (Profile › AI actions for users without list_users).
 *
 * Here — and only here — a pending action is confirmed or rejected. A decision
 * needs the user's own browser session: a valid logged-in auth cookie for the
 * same user, a per-action nonce, a POST, and no Authorization header (an agent
 * holding the user's Bearer token cannot confirm its own request).
 *
 * The page also lists the user's autonomy grants (revocable) and the recent audit
 * trail, and every admin screen shows a notice while actions are waiting.
 *
 * 1.3.0 (confirmation v2): "Approve and remember" with a duration and a scope, "also
 * apply to the other waiting requests", the view "My AI apps' permissions"
 * (?view=permissions: every grant with its scope, expiry and last use, Remove), the
 * grant-request view of a trusted runtime's settings toggle (?view=grant-request), and
 * a notice + admin-bar item after every new grant. The page answers on
 * admin.php?page=goldtwmcp-ai-actions for every role.
 *
 * @since 1.2.13
 */
class Confirmation_Page {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'add_menu' ), 50 );
		add_action( 'admin_notices', array( $this, 'pending_notice' ) );
		add_action( 'admin_notices', array( $this, 'grant_notice' ) );
		add_action( 'admin_bar_menu', array( $this, 'admin_bar_item' ), 90 );
		// Schema upgrades (1.2.14 adds a column) without waiting for the next gated call.
		add_action( 'admin_init', array( '\\GoldtWebMCP\\Core\\Confirmation', 'maybe_install' ) );
	}

	/**
	 * Parent menu for the current user.
	 *
	 * @return string
	 */
	private function parent() {
		return current_user_can( 'list_users' ) ? 'users.php' : 'profile.php';
	}

	/**
	 * Add the submenu and the POST handler (runs before any output).
	 *
	 * @return void
	 */
	public function add_menu() {
		$hook = add_submenu_page(
			$this->parent(),
			__( 'AI actions awaiting your confirmation', 'goldt-webmcp-bridge' ),
			__( 'AI actions', 'goldt-webmcp-bridge' ),
			'read',
			Confirmation::PAGE_SLUG,
			array( $this, 'render' )
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, array( $this, 'handle_post' ) );
		}
	}

	/**
	 * Is this a decision made by the user in their own browser session?
	 *
	 * @return bool
	 */
	public static function is_human_session() {
		if ( ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) || ! empty( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
			return false;
		}
		$uid = (int) get_current_user_id();
		return $uid > 0 && (int) wp_validate_auth_cookie( '', 'logged_in' ) === $uid;
	}

	/**
	 * Handle confirm / reject / revoke (POST, nonce, own session), then redirect.
	 *
	 * @return void
	 */
	public function handle_post() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'POST' !== $method || ! isset( $_POST['goldtwmcp_decision'] ) ) {
			return;
		}
		if ( ! self::is_human_session() ) {
			wp_die( esc_html__( 'Confirmations must be made by you in your own signed-in browser session.', 'goldt-webmcp-bridge' ), 403 );
		}
		$decision = sanitize_key( wp_unslash( $_POST['goldtwmcp_decision'] ) );
		$base     = admin_url( $this->parent() . '?page=' . Confirmation::PAGE_SLUG );

		if ( 'revoke_grant' === $decision ) {
			$grant_id = isset( $_POST['grant_id'] ) ? absint( wp_unslash( $_POST['grant_id'] ) ) : 0;
			check_admin_referer( 'goldtwmcp_revoke_grant_' . $grant_id );
			$ok = Confirmation::revoke_grant( $grant_id, get_current_user_id() );
			wp_safe_redirect( add_query_arg( 'goldtwmcp_msg', $ok ? 'revoked' : 'revoke_failed', Confirmation::page_url( 'permissions' ) ) );
			exit;
		}
		if ( 'grant_allow' === $decision || 'grant_deny' === $decision ) {
			$this->handle_grant_request( 'grant_allow' === $decision );
			return;
		}

		$id = isset( $_POST['confirmation_id'] ) ? sanitize_text_field( wp_unslash( $_POST['confirmation_id'] ) ) : '';
		check_admin_referer( 'goldtwmcp_confirm_' . $id );
		$action = Confirmation::get_action( $id );
		if ( ! $action || (int) get_current_user_id() !== (int) $action['user_id'] ) {
			wp_die( esc_html__( 'This action does not belong to you.', 'goldt-webmcp-bridge' ), 403 );
		}
		$back = add_query_arg( 'confirmation_id', rawurlencode( $id ), $base );
		if ( 'reject' === $decision ) {
			$ok = Confirmation::reject( $id );
			wp_safe_redirect( add_query_arg( 'goldtwmcp_msg', $ok ? 'rejected' : 'not_pending', $back ) );
			exit;
		}
		if ( 'confirm' === $decision ) {
			// "Approve and remember for …" (1.3.0). The 1.2.13 checkbox still means "until I remove it".
			$duration = isset( $_POST['remember_duration'] ) ? sanitize_key( wp_unslash( $_POST['remember_duration'] ) ) : 'once';
			if ( ! empty( $_POST['grant_autonomy'] ) && 'once' === $duration ) {
				$duration = 'permanent';
			}
			$grant = false;
			if ( in_array( $duration, array( '1h', 'today', 'permanent' ), true ) ) {
				$grant = array(
					'duration'      => $duration,
					'scope'         => isset( $_POST['remember_scope'] ) && 'category' === sanitize_key( wp_unslash( $_POST['remember_scope'] ) ) ? 'category' : 'tool',
					'apply_waiting' => ! empty( $_POST['apply_waiting'] ),
				);
			}
			$out = Confirmation::confirm( $id, $grant );
			$msg = $out['ok'] ? 'executed' : ( 'failed' === $out['status'] ? 'failed' : 'not_pending' );
			$url = add_query_arg( 'goldtwmcp_msg', $msg, $back );
			if ( isset( $out['grant'] ) ) {
				$url = add_query_arg( 'goldtwmcp_grant', empty( $out['grant']['grant_id'] ) ? 'refused' : 'saved', $url );
				if ( ! empty( $out['applied'] ) ) {
					$url = add_query_arg( 'goldtwmcp_applied', (int) $out['applied'], $url );
				}
			}
			wp_safe_redirect( $url );
			exit;
		}
	}

	/**
	 * The validated grant request of this page view, or the reason it is refused.
	 * Nothing here ever redirects: an invalid request gets an error page (SEC-22).
	 *
	 * @since 1.3.0
	 * @param array $in Raw request values (GET on view, POST on decision).
	 * @return array{problem: string, req: array, runtime: string, risk: string}
	 */
	private function read_grant_request( array $in ) {
		$req = array();
		foreach ( array( 'client_id', 'scope', 'tool', 'duration', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method' ) as $k ) {
			$req[ $k ] = isset( $in[ $k ] ) && is_string( $in[ $k ] ) ? trim( wp_unslash( $in[ $k ] ) ) : '';
		}
		// The redirect URI is only ever compared (exact match) with the registered ones.
		foreach ( array_keys( $req ) as $k ) {
			$req[ $k ] = sanitize_text_field( $req[ $k ] );
		}
		if ( \GoldtWebMCP\Core\Grant_Policy::CATEGORY_DESTRUCTIVE === $req['scope'] ) {
			$req['scope'] = 'category';
		}
		$oauth   = new \GoldtWebMCP\OAuth\OAuth_Server();
		$problem = '';
		$runtime = '';
		$risk    = 'destructive';
		$user_id = get_current_user_id();
		// The code may only travel to an address registered for the runtime's OWN client
		// (exact match), and only a call that runtime signs can exchange it.
		if ( '' === $req['client_id'] || $oauth->validate_client( $req['client_id'] ) !== $req['client_id'] ) {
			$problem = 'client_not_trusted';
		} elseif ( '' === $req['redirect_uri'] ) {
			$problem = 'redirect_uri';
		} else {
			$runtime = \GoldtWebMCP\Core\Grant_Policy::grant_request_runtime( $req['client_id'], $req['redirect_uri'], $oauth );
			if ( '' === $runtime ) {
				$problem = $oauth->validate_redirect_uri( $req['client_id'], $req['redirect_uri'] ) ? 'client_not_trusted' : 'redirect_uri';
			} elseif ( 'S256' !== $req['code_challenge_method'] || ! preg_match( '/^[A-Za-z0-9_-]{43}$/', $req['code_challenge'] ) ) {
				$problem = 'pkce';
			}
		}
		if ( '' === $problem ) {
			if ( 'tool' === $req['scope'] ) {
				$def = Confirmation::tool_definition( $req['tool'] );
				if ( ! $def || ! \GoldtWebMCP\OAuth\Scopes::user_can_use_scope( $def['required_scope'], $user_id ) ) {
					$problem = 'tool';
				} else {
					$risk = $def['risk'];
				}
			} elseif ( 'category' !== $req['scope'] ) {
				$problem = 'bad_scope';
			}
		}
		if ( '' === $problem ) {
			$refusal = \GoldtWebMCP\Core\Grant_Policy::refusal( 'tool' === $req['scope'] ? $req['tool'] : '', $risk, $req['scope'], $req['duration'] );
			if ( null !== $refusal ) {
				$problem = $refusal;
			} elseif ( ! \GoldtWebMCP\Core\Grant_Policy::user_may_grant( $user_id ) ) {
				$problem = 'no_permission';
			}
		}
		return array(
			'problem' => $problem,
			'req'     => $req,
			'runtime' => $runtime,
			'risk'    => $risk,
		);
	}

	/**
	 * Allow / Don't allow on the grant-request view (POST + nonce, own session).
	 *
	 * @since 1.3.0
	 * @param bool $allow The user clicked Allow.
	 * @return void
	 */
	private function handle_grant_request( $allow ) {
		check_admin_referer( 'goldtwmcp_grant_request' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified on the line above.
		$r = $this->read_grant_request( $_POST );
		if ( '' !== $r['problem'] ) {
			wp_die( esc_html( $this->grant_problem_text( $r['problem'] ) ), 400 );
		}
		$req  = $r['req'];
		$args = array(
			'error' => 'access_denied',
			'state' => $req['state'],
		);
		if ( $allow ) {
			$out = Confirmation::create_grant_request( get_current_user_id(), $req['client_id'], $req['tool'], $r['risk'], $req['scope'], $req['duration'], $req['code_challenge'], $r['runtime'] );
			if ( empty( $out['code'] ) ) {
				wp_die( esc_html( $this->grant_problem_text( (string) ( $out['error'] ?? '' ) ) ), 400 );
			}
			$args = array(
				'grant_code' => $out['code'],
				'state'      => $req['state'],
			);
		}
		if ( 0 !== stripos( $req['redirect_uri'], 'https://' ) ) {
			// Copy-the-code address of the runtime's own client: show the code, no redirect.
			$text = $allow
				/* translators: %s: one-time code */
				? sprintf( __( 'Allowed. Copy this one-time code into the app (valid for 5 minutes): %s', 'goldt-webmcp-bridge' ), $args['grant_code'] )
				: __( 'Not allowed. Nothing was changed.', 'goldt-webmcp-bridge' );
			wp_die( esc_html( $text ), '', array( 'response' => 200 ) );
		}
		// The address was matched exactly against the URIs registered for the runtime's client.
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Registered redirect URI of the trusted runtime (exact match, SEC-22); it is on another host by design.
		wp_redirect( add_query_arg( array_map( 'rawurlencode', $args ), $req['redirect_uri'] ) );
		exit;
	}

	/**
	 * Why a grant request was refused, in the user's language.
	 *
	 * @since 1.3.0
	 * @param string $problem Reason code.
	 * @return string
	 */
	private function grant_problem_text( $problem ) {
		/* translators: %s: short technical reason, e.g. redirect_uri */
		return sprintf( __( 'This permission request cannot be used (%s). Nothing was changed.', 'goldt-webmcp-bridge' ), $problem );
	}

	/**
	 * Notice after a new grant ("goldnat may now run … without asking you") — the safety
	 * signal against a hijacked session. Shown on every dashboard screen until the user
	 * opens the permissions view.
	 *
	 * @since 1.3.0
	 * @return void
	 */
	public function grant_notice() {
		if ( ! is_user_logged_in() ) {
			return;
		}
		$notices = get_user_meta( get_current_user_id(), 'goldtwmcp_grant_notices', true );
		if ( empty( $notices ) || ! is_array( $notices ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		if ( isset( $_GET['page'], $_GET['view'] ) && Confirmation::PAGE_SLUG === $_GET['page'] && 'permissions' === $_GET['view'] ) {
			return; // The permissions view shows them itself and marks them as seen.
		}
		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'New AI permission', 'goldt-webmcp-bridge' ) . '</strong></p><ul style="list-style:disc;padding-inline-start:1.5em">';
		foreach ( $notices as $n ) {
			echo '<li>' . esc_html( Confirmation::grant_sentence( (string) $n['client'], (string) $n['tool'] ) ) . '</li>';
		}
		echo '</ul><p><a class="button" href="' . esc_url( Confirmation::page_url( 'permissions' ) ) . '">' . esc_html__( 'Manage permissions', 'goldt-webmcp-bridge' ) . '</a></p></div>';
	}

	/**
	 * Admin-bar item while a new grant has not been looked at (front end too).
	 *
	 * @since 1.3.0
	 * @param \WP_Admin_Bar $bar Admin bar.
	 * @return void
	 */
	public function admin_bar_item( $bar ) {
		if ( ! is_user_logged_in() ) {
			return;
		}
		$notices = get_user_meta( get_current_user_id(), 'goldtwmcp_grant_notices', true );
		if ( empty( $notices ) || ! is_array( $notices ) ) {
			return;
		}
		$bar->add_node(
			array(
				'id'    => 'goldtwmcp-grant-notice',
				'title' => esc_html(
					sprintf(
						/* translators: %d: number of new permissions */
						_n( '%d new AI permission', '%d new AI permissions', count( $notices ), 'goldt-webmcp-bridge' ),
						count( $notices )
					)
				),
				'href'  => Confirmation::page_url( 'permissions' ),
			)
		);
	}

	/**
	 * Notice on every admin screen while actions are waiting.
	 *
	 * @return void
	 */
	public function pending_notice() {
		if ( ! is_user_logged_in() || ! Confirmation::installed() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		if ( isset( $_GET['page'] ) && Confirmation::PAGE_SLUG === $_GET['page'] ) {
			return;
		}
		$pending = Confirmation::list_actions( get_current_user_id(), 'pending', 20 );
		if ( empty( $pending ) ) {
			return;
		}
		$url = admin_url( $this->parent() . '?page=' . Confirmation::PAGE_SLUG );
		echo '<div class="notice notice-warning"><p><strong>'
			. esc_html(
				sprintf(
					/* translators: %d: number of actions */
					_n( '%d AI action is waiting for your confirmation.', '%d AI actions are waiting for your confirmation.', count( $pending ), 'goldt-webmcp-bridge' ),
					count( $pending )
				)
			)
			. '</strong> <a href="' . esc_url( $url ) . '">' . esc_html__( 'Review', 'goldt-webmcp-bridge' ) . '</a></p></div>';
	}

	/**
	 * Render the page.
	 *
	 * @return void
	 */
	public function render() {
		$user_id = get_current_user_id();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view selection.
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		if ( 'permissions' === $view ) {
			$this->render_permissions( $user_id );
			return;
		}
		if ( 'grant-request' === $view ) {
			$this->render_grant_request();
			return;
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'AI actions awaiting your confirmation', 'goldt-webmcp-bridge' ) . '</h1>';
		$this->render_message();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view selection.
		$id = isset( $_GET['confirmation_id'] ) ? sanitize_text_field( wp_unslash( $_GET['confirmation_id'] ) ) : '';
		if ( '' !== $id ) {
			$action = Confirmation::get_action( $id );
			if ( ! $action || (int) $action['user_id'] !== (int) $user_id ) {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'Unknown action, or it belongs to another account.', 'goldt-webmcp-bridge' ) . '</p></div></div>';
				return;
			}
			$this->render_action( $action );
			echo '</div>';
			return;
		}

		echo '<p>' . esc_html__( 'An AI agent connected to your account asked to run these actions. Nothing has happened yet: each one runs only if you confirm it here.', 'goldt-webmcp-bridge' ) . '</p>';
		$pending = Confirmation::list_actions( $user_id, 'pending', 50 );
		if ( empty( $pending ) ) {
			echo '<p><em>' . esc_html__( 'Nothing is waiting.', 'goldt-webmcp-bridge' ) . '</em></p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Action', 'goldt-webmcp-bridge' ) . '</th><th>' . esc_html__( 'Risk', 'goldt-webmcp-bridge' ) . '</th><th>' . esc_html__( 'Agent', 'goldt-webmcp-bridge' ) . '</th><th>' . esc_html__( 'Expires (UTC)', 'goldt-webmcp-bridge' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $pending as $a ) {
				$link = add_query_arg( 'confirmation_id', rawurlencode( $a['id'] ), admin_url( $this->parent() . '?page=' . Confirmation::PAGE_SLUG ) );
				echo '<tr><td><strong>' . esc_html( Confirmation::summary_of( $a ) ) . '</strong><br><code>' . esc_html( $a['tool'] ) . '</code></td><td>' . esc_html( $this->risk_label( $a['risk'] ) ) . '</td><td>' . esc_html( \GoldtWebMCP\Core\Grant_Policy::client_label( (string) ( $a['runtime'] ?? '' ), (string) $a['client_key'] ) ) . '</td><td>' . esc_html( $a['expires_at'] ) . '</td><td><a class="button button-primary" href="' . esc_url( $link ) . '">' . esc_html__( 'Review', 'goldt-webmcp-bridge' ) . '</a></td></tr>';
			}
			echo '</tbody></table>';
		}

		echo '<p><a class="button" href="' . esc_url( Confirmation::page_url( 'permissions' ) ) . '">' . esc_html__( 'My AI apps\' permissions', 'goldt-webmcp-bridge' ) . '</a></p>';
		$this->render_log( $user_id );
		echo '</div>';
	}

	/**
	 * View "My AI apps' permissions": every grant in force, Remove, recent activity.
	 *
	 * @since 1.3.0
	 * @param int $user_id User.
	 * @return void
	 */
	private function render_permissions( $user_id ) {
		echo '<div class="wrap"><h1>' . esc_html__( 'My AI apps\' permissions', 'goldt-webmcp-bridge' ) . '</h1>';
		$this->render_message();
		$notices = get_user_meta( $user_id, 'goldtwmcp_grant_notices', true );
		if ( ! empty( $notices ) && is_array( $notices ) ) {
			echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'New AI permission', 'goldt-webmcp-bridge' ) . '</strong></p><ul style="list-style:disc;padding-inline-start:1.5em">';
			foreach ( $notices as $n ) {
				echo '<li>' . esc_html( Confirmation::grant_sentence( (string) $n['client'], (string) $n['tool'] ) ) . '</li>';
			}
			echo '</ul><p>' . esc_html__( 'If this was not you, remove it below.', 'goldt-webmcp-bridge' ) . '</p></div>';
			delete_user_meta( $user_id, 'goldtwmcp_grant_notices' );
		}
		echo '<p>' . esc_html__( 'These AI apps may run the listed actions on your account without asking you each time. They can never do more than your own account may do. Remove a permission at any time: the next request asks you again.', 'goldt-webmcp-bridge' ) . '</p>';
		if ( \GoldtWebMCP\Core\Grant_Policy::killed() ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The site administrator has paused all permissions: every action asks you again for now.', 'goldt-webmcp-bridge' ) . '</p></div>';
		} elseif ( ! \GoldtWebMCP\Core\Grant_Policy::user_may_grant( $user_id ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Your account may not give standing permissions on this site, so every action asks you each time.', 'goldt-webmcp-bridge' ) . '</p></div>';
		}
		$this->render_grants( $user_id );
		echo '<p><a href="' . esc_url( Confirmation::page_url() ) . '">' . esc_html__( 'AI actions awaiting your confirmation', 'goldt-webmcp-bridge' ) . '</a></p>';
		$this->render_log( $user_id );
		echo '</div>';
	}

	/**
	 * View of a trusted runtime's grant request (its settings toggle): what is asked,
	 * Allow / Don't allow. An invalid request shows an error and never redirects.
	 *
	 * @since 1.3.0
	 * @return void
	 */
	private function render_grant_request() {
		echo '<div class="wrap"><h1>' . esc_html__( 'Permission request from an AI app', 'goldt-webmcp-bridge' ) . '</h1>';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view; the decision is a POST with a nonce.
		$r = $this->read_grant_request( $_GET );
		if ( '' !== $r['problem'] ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $this->grant_problem_text( $r['problem'] ) ) . '</p></div></div>';
			return;
		}
		$req    = $r['req'];
		$client = \GoldtWebMCP\Core\Grant_Policy::client_label( $r['runtime'], 'rest:' . $req['client_id'] );
		$what   = 'category' === $req['scope']
			/* translators: %s: AI app name */
			? sprintf( __( '%s asks to run every hard-to-undo action on your account without asking you each time.', 'goldt-webmcp-bridge' ), $client )
			/* translators: 1: AI app name, 2: tool name */
			: sprintf( __( '%1$s asks to run %2$s on your account without asking you each time.', 'goldt-webmcp-bridge' ), $client, $req['tool'] );
		echo '<div class="notice notice-warning inline" style="margin:16px 0;padding:12px 16px"><p style="font-size:1.2em;margin:0 0 4px"><strong>' . esc_html( $what ) . '</strong></p>';
		echo '<p style="margin:0">' . esc_html( $this->duration_label( $req['duration'] ) ) . ' — ' . esc_html__( 'You can remove it at any time on your permissions page. It never lets the app do more than your own account may do.', 'goldt-webmcp-bridge' ) . '</p></div>';
		echo '<form method="post" action="' . esc_url( Confirmation::page_url( 'grant-request' ) ) . '">';
		wp_nonce_field( 'goldtwmcp_grant_request' );
		foreach ( $req as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		echo '<p><button type="submit" name="goldtwmcp_decision" value="grant_allow" class="button button-primary">' . esc_html__( 'Allow', 'goldt-webmcp-bridge' ) . '</button> ';
		echo '<button type="submit" name="goldtwmcp_decision" value="grant_deny" class="button">' . esc_html__( 'Don\'t allow', 'goldt-webmcp-bridge' ) . '</button></p></form></div>';
	}

	/**
	 * A duration in the user's language.
	 *
	 * @since 1.3.0
	 * @param string $duration 1h | today | conversation | permanent.
	 * @return string
	 */
	private function duration_label( $duration ) {
		$labels = array(
			'once'         => __( 'This time only', 'goldt-webmcp-bridge' ),
			'1h'           => __( 'For 1 hour', 'goldt-webmcp-bridge' ),
			'today'        => __( 'Until the end of today', 'goldt-webmcp-bridge' ),
			'conversation' => __( 'For this conversation (24 hours at most)', 'goldt-webmcp-bridge' ),
			'permanent'    => __( 'Until I remove it', 'goldt-webmcp-bridge' ),
		);
		return $labels[ $duration ] ?? (string) $duration;
	}

	/**
	 * Result message after a redirect.
	 *
	 * @return void
	 */
	private function render_message() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Message key after our own redirect.
		$msg      = isset( $_GET['goldtwmcp_msg'] ) ? sanitize_key( wp_unslash( $_GET['goldtwmcp_msg'] ) ) : '';
		$messages = array(
			'executed'      => array( 'success', __( 'Confirmed. The action ran once.', 'goldt-webmcp-bridge' ) ),
			'failed'        => array( 'error', __( 'Confirmed, but the action failed. See the result below.', 'goldt-webmcp-bridge' ) ),
			'rejected'      => array( 'success', __( 'Rejected. The action will not run.', 'goldt-webmcp-bridge' ) ),
			'not_pending'   => array( 'error', __( 'This action was already decided or has expired.', 'goldt-webmcp-bridge' ) ),
			'revoked'       => array( 'success', __( 'Permission removed. The agent must ask you again.', 'goldt-webmcp-bridge' ) ),
			'revoke_failed' => array( 'error', __( 'That permission was not found.', 'goldt-webmcp-bridge' ) ),
		);
		if ( isset( $messages[ $msg ] ) ) {
			echo '<div class="notice notice-' . esc_attr( $messages[ $msg ][0] ) . '"><p>' . esc_html( $messages[ $msg ][1] ) . '</p></div>';
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Message keys after our own redirect.
		$grant   = isset( $_GET['goldtwmcp_grant'] ) ? sanitize_key( wp_unslash( $_GET['goldtwmcp_grant'] ) ) : '';
		$applied = isset( $_GET['goldtwmcp_applied'] ) ? absint( wp_unslash( $_GET['goldtwmcp_applied'] ) ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( 'saved' === $grant ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Permission saved. You can remove it at any time on your permissions page.', 'goldt-webmcp-bridge' ) . ' <a href="' . esc_url( Confirmation::page_url( 'permissions' ) ) . '">' . esc_html__( 'Manage permissions', 'goldt-webmcp-bridge' ) . '</a></p></div>';
		} elseif ( 'refused' === $grant ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'The action ran, but the permission was not saved: it is not allowed for this action or for your account.', 'goldt-webmcp-bridge' ) . '</p></div>';
		}
		if ( $applied > 0 ) {
			echo '<div class="notice notice-success"><p>' . esc_html(
				sprintf(
					/* translators: %d: number of requests */
					_n( '%d other waiting request was approved and ran as well.', '%d other waiting requests were approved and ran as well.', $applied, 'goldt-webmcp-bridge' ),
					$applied
				)
			) . '</p></div>';
		}
	}

	/**
	 * One action: preview + decision form.
	 *
	 * @param array $action Action row.
	 * @return void
	 */
	private function render_action( array $action ) {
		$preview = json_decode( (string) $action['preview_json'], true );
		$preview = is_array( $preview ) ? $preview : array();
		// The sentence the user decides on, in plain words - never the tool's technical text.
		echo '<div class="notice notice-' . esc_attr( 'pending' === $action['status'] ? 'warning' : 'info' ) . ' inline" style="margin:16px 0;padding:12px 16px"><p style="font-size:1.3em;margin:0 0 4px"><strong>' . esc_html( Confirmation::summary_of( $action ) ) . '</strong></p>';
		if ( 'pending' === $action['status'] ) {
			echo '<p style="margin:0">' . esc_html__( 'Nothing has been done yet. It runs once, only if you confirm it below.', 'goldt-webmcp-bridge' ) . '</p>';
		}
		echo '</div>';
		echo '<table class="form-table"><tbody>';
		$this->render_preview_rows( $preview, Confirmation::summary_of( $action ) );
		echo '<tr><th>' . esc_html__( 'Risk', 'goldt-webmcp-bridge' ) . '</th><td><strong>' . esc_html( $this->risk_label( $action['risk'] ) ) . '</strong></td></tr>';
		$client = \GoldtWebMCP\Core\Grant_Policy::client_label( (string) ( $action['runtime'] ?? '' ), (string) $action['client_key'] );
		echo '<tr><th>' . esc_html__( 'Requested by', 'goldt-webmcp-bridge' ) . '</th><td>' . esc_html( $client ) . '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Requested (UTC)', 'goldt-webmcp-bridge' ) . '</th><td>' . esc_html( $action['created_at'] ) . '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Expires (UTC)', 'goldt-webmcp-bridge' ) . '</th><td>' . esc_html( $action['expires_at'] ) . '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Status', 'goldt-webmcp-bridge' ) . '</th><td>' . esc_html( $this->status_label( $action['status'] ) ) . '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Technical details', 'goldt-webmcp-bridge' ) . '</th><td><details><summary><code>' . esc_html( $action['tool'] ) . '</code></summary><pre style="white-space:pre-wrap;max-width:900px">' . esc_html( (string) wp_json_encode( $preview, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . '</pre></details></td></tr>';
		if ( in_array( $action['status'], array( 'executed', 'failed' ), true ) ) {
			$result = json_decode( (string) $action['result_json'], true );
			echo '<tr><th>' . esc_html__( 'Result', 'goldt-webmcp-bridge' ) . '</th><td><pre style="white-space:pre-wrap;max-width:900px">' . esc_html( (string) wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . '</pre></td></tr>';
		}
		echo '</tbody></table>';

		if ( 'pending' !== $action['status'] ) {
			return;
		}
		$form_url = admin_url( $this->parent() . '?page=' . Confirmation::PAGE_SLUG );
		echo '<form method="post" action="' . esc_url( $form_url ) . '">';
		wp_nonce_field( 'goldtwmcp_confirm_' . $action['id'] );
		echo '<input type="hidden" name="confirmation_id" value="' . esc_attr( $action['id'] ) . '">';
		// "Approve and remember" (1.3.0): only when this user may give standing permissions
		// for this tool right now. A money action can be remembered for itself only.
		if ( Confirmation::grants_offered_for( get_current_user_id(), $action['tool'], $action['risk'] ) ) {
			echo '<fieldset style="margin:12px 0;padding:10px 14px;border:1px solid #c3c4c7;background:#fff;max-width:900px"><legend><strong>'
				. esc_html(
					sprintf(
						/* translators: %s: AI app name */
						__( 'Remember my approval for %s:', 'goldt-webmcp-bridge' ),
						$client
					)
				)
				. '</strong></legend><p><select name="remember_duration">';
			foreach ( array( 'once', '1h', 'today', 'permanent' ) as $d ) {
				if ( 'permanent' === $d && ! \GoldtWebMCP\Core\Grant_Policy::permanent_allowed() ) {
					continue;
				}
				echo '<option value="' . esc_attr( $d ) . '">' . esc_html( $this->duration_label( $d ) ) . '</option>';
			}
			echo '</select> ';
			$category = 'financial' !== $action['risk'] && null === \GoldtWebMCP\Core\Grant_Policy::refusal( $action['tool'], $action['risk'], 'category', '1h' );
			if ( $category ) {
				echo '<select name="remember_scope"><option value="tool">' . esc_html__( 'Only this action', 'goldt-webmcp-bridge' ) . '</option><option value="category">' . esc_html__( 'All hard-to-undo actions (never money actions)', 'goldt-webmcp-bridge' ) . '</option></select>';
			} else {
				echo '<input type="hidden" name="remember_scope" value="tool">' . esc_html__( 'Only this action', 'goldt-webmcp-bridge' );
			}
			echo '</p>';
			$others = count( Confirmation::covered_waiting( get_current_user_id(), Confirmation::hypothetical_grant( $action, $category ? 'category' : 'tool' ), $action['id'] ) );
			if ( $others > 0 ) {
				echo '<p><label><input type="checkbox" name="apply_waiting" value="1" checked> ' . esc_html__( 'Also apply to the other waiting requests this rule covers', 'goldt-webmcp-bridge' ) . '</label></p>';
			}
			echo '<p class="description">' . esc_html__( 'You can remove it at any time on your permissions page. It never lets the app do more than your own account may do.', 'goldt-webmcp-bridge' ) . '</p></fieldset>';
		}
		echo '<p><button type="submit" name="goldtwmcp_decision" value="confirm" class="button button-primary">' . esc_html__( 'Confirm and run', 'goldt-webmcp-bridge' ) . '</button> ';
		echo '<button type="submit" name="goldtwmcp_decision" value="reject" class="button">' . esc_html__( 'Reject', 'goldt-webmcp-bridge' ) . '</button></p>';
		echo '</form>';
	}

	/**
	 * Risk in the user's language.
	 *
	 * @since 1.2.14
	 * @param string $risk financial | destructive.
	 * @return string
	 */
	private function risk_label( $risk ) {
		return 'financial' === $risk
			? __( 'Money - this moves or records money', 'goldt-webmcp-bridge' )
			: __( 'Hard to undo - this deletes or changes something important', 'goldt-webmcp-bridge' );
	}

	/**
	 * Status in the user's language.
	 *
	 * @since 1.2.14
	 * @param string $status Action status.
	 * @return string
	 */
	private function status_label( $status ) {
		$labels = array(
			'pending'   => __( 'Waiting for your decision', 'goldt-webmcp-bridge' ),
			'executing' => __( 'Running now', 'goldt-webmcp-bridge' ),
			'executed'  => __( 'Confirmed by you - it ran once', 'goldt-webmcp-bridge' ),
			'failed'    => __( 'Confirmed by you - it ran once and failed', 'goldt-webmcp-bridge' ),
			'rejected'  => __( 'Rejected by you - it did not run', 'goldt-webmcp-bridge' ),
			'expired'   => __( 'Expired - it did not run', 'goldt-webmcp-bridge' ),
		);
		return $labels[ $status ] ?? (string) $status;
	}

	/**
	 * The preview as readable rows: the tool's own "details" lines (plain sentences),
	 * then simple values with their names in words. Nested data stays under
	 * "Technical details".
	 *
	 * @since 1.2.14
	 * @param array  $preview Preview.
	 * @param string $summary The sentence already shown above (not repeated).
	 * @return void
	 */
	private function render_preview_rows( array $preview, $summary ) {
		$lines = array();
		if ( isset( $preview['what'] ) && is_string( $preview['what'] ) && '' !== trim( $preview['what'] ) && trim( $preview['what'] ) !== $summary ) {
			$lines[] = $preview['what'];
		}
		if ( isset( $preview['details'] ) && is_array( $preview['details'] ) ) {
			foreach ( $preview['details'] as $line ) {
				if ( is_string( $line ) && '' !== trim( $line ) ) {
					$lines[] = $line;
				}
			}
		}
		if ( $lines ) {
			echo '<tr><th>' . esc_html__( 'What will happen', 'goldt-webmcp-bridge' ) . '</th><td><ul style="margin:0;list-style:disc;padding-inline-start:1.2em">';
			foreach ( $lines as $line ) {
				echo '<li>' . esc_html( $line ) . '</li>';
			}
			echo '</ul></td></tr>';
		}
		foreach ( $preview as $key => $value ) {
			if ( in_array( $key, array( 'what', 'details', 'summary', 'arguments' ), true ) || ! is_scalar( $value ) || '' === (string) $value ) {
				continue;
			}
			if ( is_bool( $value ) ) {
				$value = $value ? __( 'Yes', 'goldt-webmcp-bridge' ) : __( 'No', 'goldt-webmcp-bridge' );
			}
			echo '<tr><th>' . esc_html( ucfirst( str_replace( '_', ' ', (string) $key ) ) ) . '</th><td>' . esc_html( (string) $value ) . '</td></tr>';
		}
	}

	/**
	 * Autonomy grants with revoke buttons.
	 *
	 * @param int $user_id User.
	 * @return void
	 */
	private function render_grants( $user_id ) {
		echo '<h2>' . esc_html__( 'Agents you let act without asking', 'goldt-webmcp-bridge' ) . '</h2>';
		$grants = Confirmation::list_grants( $user_id );
		if ( empty( $grants ) ) {
			echo '<p><em>' . esc_html__( 'None. Every action above needs your confirmation.', 'goldt-webmcp-bridge' ) . '</em></p>';
			return;
		}
		$form_url = Confirmation::page_url( 'permissions' );
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Agent', 'goldt-webmcp-bridge' ) . '</th><th>' . esc_html__( 'May run without asking', 'goldt-webmcp-bridge' ) . '</th><th>' . esc_html__( 'Since (UTC)', 'goldt-webmcp-bridge' ) . '</th><th>' . esc_html__( 'Until', 'goldt-webmcp-bridge' ) . '</th><th>' . esc_html__( 'Used', 'goldt-webmcp-bridge' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $grants as $g ) {
			$what  = \GoldtWebMCP\Core\Grant_Policy::CATEGORY_DESTRUCTIVE === $g['tool']
				? esc_html__( 'All hard-to-undo actions (never money actions)', 'goldt-webmcp-bridge' )
				: '<code>' . esc_html( $g['tool'] ) . '</code>';
			$until = empty( $g['expires_at'] ) ? __( 'Until I remove it', 'goldt-webmcp-bridge' ) : $g['expires_at'] . ' UTC';
			if ( ! \GoldtWebMCP\Core\Grant_Policy::in_force( $g ) ) {
				$until .= ' — ' . __( 'paused by the site administrator', 'goldt-webmcp-bridge' );
			}
			$used = (int) $g['use_count'] > 0 ? (int) $g['use_count'] . ' × · ' . $g['last_used_at'] . ' UTC' : '—';
			echo '<tr><td>' . esc_html( \GoldtWebMCP\Core\Grant_Policy::client_label( (string) $g['runtime'], (string) $g['client_key'] ) );
			if ( '' !== (string) $g['token_prefix'] ) {
				echo '<br><small>' . esc_html__( 'held by the app only', 'goldt-webmcp-bridge' ) . '</small>';
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $what is built from escaped parts above.
			echo '</td><td>' . $what . '</td><td>' . esc_html( $g['granted_at'] ) . '</td><td>' . esc_html( $until ) . '</td><td>' . esc_html( $used ) . '</td><td>';
			echo '<form method="post" action="' . esc_url( $form_url ) . '">';
			wp_nonce_field( 'goldtwmcp_revoke_grant_' . (int) $g['id'] );
			echo '<input type="hidden" name="grant_id" value="' . esc_attr( (string) (int) $g['id'] ) . '">';
			echo '<button type="submit" name="goldtwmcp_decision" value="revoke_grant" class="button">' . esc_html__( 'Remove', 'goldt-webmcp-bridge' ) . '</button></form></td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Recent audit events.
	 *
	 * @param int $user_id User.
	 * @return void
	 */
	private function render_log( $user_id ) {
		$rows = Confirmation::list_log( $user_id, 30 );
		if ( empty( $rows ) ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Recent activity', 'goldt-webmcp-bridge' ) . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html__( 'When (UTC)', 'goldt-webmcp-bridge' ) . '</th><th>' . esc_html__( 'Event', 'goldt-webmcp-bridge' ) . '</th><th>' . esc_html__( 'Tool', 'goldt-webmcp-bridge' ) . '</th><th>' . esc_html__( 'Agent', 'goldt-webmcp-bridge' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			echo '<tr><td>' . esc_html( $r['created_at'] ) . '</td><td>' . esc_html( $r['event'] ) . '</td><td><code>' . esc_html( $r['tool'] ) . '</code></td><td>' . esc_html( $r['client_key'] ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}
}
