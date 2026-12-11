<?php
/**
 * User confirmation v2: the rules of standing grants and of in-band approval.
 *
 * @package GoldtWebMCP
 */

namespace GoldtWebMCP\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The rules in one place (spec: CONFIRMATION-FLOW-SPEC.md §10-§18).
 *
 *  - Scope: 'tool' (one tool) or 'category' (every DESTRUCTIVE tool). A FINANCIAL tool
 *    is grantable only per tool — never through a category grant.
 *  - Duration: '1h' / 'today' (end of the day in the site's time zone — WordPress has no
 *    per-user time zone) / 'conversation' (24 h at most; the client runtime drops the
 *    token when the conversation ends) / 'permanent' (until the user removes it; site
 *    option, default on).
 *  - Site options: new grants on/off, kill switch (no grant is honoured, nothing is
 *    deleted), category grants on/off, permanent grants on/off, a "never" tool list,
 *    an e-mail on a new grant (default off), trusted runtimes (default: goldnat), and
 *    the roles that hold the capability `goldtwmcp_standing_grant`.
 *  - A trusted runtime is recognised ONLY by the signature of its request
 *    (Runtime_Signature) — never by the OAuth client id of the token.
 *  - Secrets (grant tokens "sgr_…", confirm secrets "csec_…", grant codes "sgc_…") are
 *    random 256-bit values; only their HMAC is stored. They travel in HTTP headers,
 *    never in a tool argument or a JSON body, so a runtime can keep them from the model.
 *
 * A grant only skips the confirmation step. Scope, the user's own capabilities and the
 * tool's own checks run on every call exactly as before.
 *
 * @since 1.3.0
 */
class Grant_Policy {

	const HEADER_GRANT         = 'X-Servio-Grant';
	const HEADER_GRANT_STATUS  = 'X-Servio-Grant-Status';
	const HEADER_GRANT_EXPIRES = 'X-Servio-Grant-Expires';
	const HEADER_SECRET        = 'X-Servio-Confirm-Secret';
	const HEADER_DECISION      = 'X-Servio-Confirm-Decision';
	const HEADER_REMEMBER      = 'X-Servio-Remember';

	const SCOPES               = array( 'tool', 'category' );
	const DURATIONS            = array( 'once', '1h', 'today', 'conversation', 'permanent' );
	const CATEGORY_DESTRUCTIVE = 'category:destructive';
	const CONVERSATION_MAX     = 86400;
	const GRANT_CODE_TTL       = 300;

	/**
	 * The capability a user needs to give (and use) standing grants.
	 */
	const CAPABILITY = 'goldtwmcp_standing_grant';

	/**
	 * Response headers the gate wants on the answer of this call (set by the gate, read
	 * by the REST route / the Servio route; never part of a JSON body).
	 *
	 * @var array<string,string>
	 */
	private static $response_headers = array();

	// --------------------------------------------------------------- options.

	/**
	 * May users create NEW grants? (existing grants keep working unless the kill switch is on).
	 *
	 * @return bool
	 */
	public static function grants_enabled() {
		return (bool) \get_option( 'goldtwmcp_grants_enabled', 1 );
	}

	/**
	 * Kill switch: no grant of any kind is honoured (every sensitive call asks again). Nothing is deleted.
	 *
	 * @return bool
	 */
	public static function killed() {
		return (bool) \get_option( 'goldtwmcp_grants_kill_switch', 0 );
	}

	/**
	 * Are "all destructive tools" grants allowed?
	 *
	 * @return bool
	 */
	public static function category_allowed() {
		return (bool) \get_option( 'goldtwmcp_grants_category', 1 );
	}

	/**
	 * Are "until I remove it" grants allowed? Switching it off stops existing ones at once.
	 *
	 * @return bool
	 */
	public static function permanent_allowed() {
		return (bool) \get_option( 'goldtwmcp_grants_permanent', 1 );
	}

	/**
	 * E-mail the user on a new grant? (default off; the notice in the dashboard is always shown).
	 *
	 * @return bool
	 */
	public static function email_on_grant() {
		return (bool) \get_option( 'goldtwmcp_grants_email', 0 );
	}

	/**
	 * Full tool names that may never be granted ("module.*" covers a module).
	 *
	 * @return string[]
	 */
	public static function never_list() {
		$raw   = (string) \get_option( 'goldtwmcp_grants_never', '' );
		$parts = preg_split( '/[\s,]+/', $raw );
		return array_values( array_filter( array_map( 'trim', is_array( $parts ) ? $parts : array() ) ) );
	}

	/**
	 * Is this tool on the "never" list?
	 *
	 * @param string $tool Full tool name.
	 * @return bool
	 */
	public static function never_grantable( $tool ) {
		$tool = (string) $tool;
		foreach ( self::never_list() as $n ) {
			if ( $n === $tool || ( '.*' === substr( $n, -2 ) && 0 === strpos( $tool, substr( $n, 0, -1 ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Roles whose users hold the capability goldtwmcp_standing_grant (default: administrator).
	 *
	 * @return string[]
	 */
	public static function grant_roles() {
		$roles = \get_option( 'goldtwmcp_grants_roles', array( 'administrator' ) );
		return is_array( $roles ) ? array_values( array_filter( array_map( 'sanitize_key', $roles ) ) ) : array( 'administrator' );
	}

	/**
	 * Filter for `user_has_cap`: the roles chosen by the site owner hold the capability.
	 * A role (or user) that was given the capability directly keeps it.
	 *
	 * @param bool[]   $allcaps All capabilities of the user.
	 * @param string[] $caps    Required primitive capabilities.
	 * @param array    $args    [0] requested capability, [1] user id.
	 * @param \WP_User $user    User.
	 * @return bool[]
	 */
	public static function filter_user_has_cap( $allcaps, $caps, $args, $user ) {
		if ( ! in_array( self::CAPABILITY, (array) $caps, true ) || ! empty( $allcaps[ self::CAPABILITY ] ) ) {
			return $allcaps;
		}
		if ( $user instanceof \WP_User && array_intersect( (array) $user->roles, self::grant_roles() ) ) {
			$allcaps[ self::CAPABILITY ] = true;
		}
		return $allcaps;
	}

	/**
	 * May this user give and use standing grants right now? Checked on every call.
	 *
	 * @param int $user_id User.
	 * @return bool
	 */
	public static function user_may_grant( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || ! \user_can( $user_id, self::CAPABILITY ) ) {
			return false;
		}
		$blocked = \get_option( 'goldtwmcp_blacklisted_users', array() );
		return ! ( is_array( $blocked ) && in_array( $user_id, array_map( 'intval', $blocked ), true ) );
	}

	// -------------------------------------------------------------- runtimes.

	/**
	 * Runtime names the site owner trusts (default: goldnat). A name without a known
	 * signing key does nothing.
	 *
	 * @return string[]
	 */
	public static function trusted_runtimes() {
		$raw   = strtolower( (string) \get_option( 'goldtwmcp_trusted_runtimes', 'goldnat' ) );
		$parts = preg_split( '/[\s,]+/', $raw );
		return array_values( array_filter( array_map( 'trim', is_array( $parts ) ? $parts : array() ) ) );
	}

	/**
	 * Trusted runtimes that can actually be verified here (listed + a signing key + sodium).
	 *
	 * @return string[]
	 */
	public static function verifiable_runtimes() {
		if ( ! Runtime_Signature::available() ) {
			return array();
		}
		return array_values( array_intersect( self::trusted_runtimes(), Runtime_Signature::known_runtimes() ) );
	}

	/**
	 * The trusted runtime that validly SIGNED the current call ('' = none). Only REST
	 * calls can be signed; in-process callers never have a runtime.
	 *
	 * @param array $context Caller context (Confirmation::get_context()).
	 * @return string
	 */
	public static function runtime_of( array $context ) {
		if ( 'rest' !== ( $context['channel'] ?? '' ) ) {
			return '';
		}
		$runtime = (string) ( $context['runtime'] ?? '' );
		return '' !== $runtime && in_array( $runtime, self::verifiable_runtimes(), true ) ? $runtime : '';
	}

	/**
	 * The app's name a user sees: the signed runtime when there is one, else the client.
	 *
	 * @param string $runtime    Runtime ('' = none).
	 * @param string $client_key "channel:client_id".
	 * @return string
	 */
	public static function client_label( $runtime, $client_key ) {
		if ( '' !== (string) $runtime ) {
			return Runtime_Signature::label( (string) $runtime );
		}
		global $wpdb;
		$parts = explode( ':', (string) $client_key, 2 );
		$id    = $parts[1] ?? $parts[0];
		if ( 'rest' === $parts[0] && '' !== $id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One row of the bridge's own client table.
			$name = $wpdb->get_var( $wpdb->prepare( "SELECT client_name FROM {$wpdb->prefix}goldtwmcp_oauth_clients WHERE client_id = %s", $id ) );
			if ( is_string( $name ) && '' !== $name ) {
				return $name;
			}
		}
		return '' !== $id ? $id : '-';
	}

	/**
	 * The runtime a grant REQUEST (a page in the user's browser — it cannot be signed)
	 * is for, or ''. The one-time code may only travel to an address registered for the
	 * runtime's OWN OAuth client (exact match), and only a call that runtime signs can
	 * exchange it. The copy-the-code address is accepted only when the request's client
	 * IS the runtime's client.
	 *
	 * @param string                          $client_id    Client of the user's connection.
	 * @param string                          $redirect_uri Redirect URI of the request.
	 * @param \GoldtWebMCP\OAuth\OAuth_Server $oauth        OAuth server.
	 * @return string
	 */
	public static function grant_request_runtime( $client_id, $redirect_uri, $oauth ) {
		if ( '' === (string) $client_id || '' === (string) $redirect_uri ) {
			return '';
		}
		foreach ( self::verifiable_runtimes() as $runtime ) {
			foreach ( Runtime_Signature::clients_of( $runtime ) as $own ) {
				if ( ! $oauth->validate_redirect_uri( $own, $redirect_uri ) ) {
					continue;
				}
				if ( $client_id === $own || 0 === stripos( $redirect_uri, 'https://' ) ) {
					return $runtime;
				}
			}
		}
		return '';
	}

	// ----------------------------------------------------------------- scope.

	/**
	 * Why this grant may NOT be created (null = it may).
	 *
	 * @param string $tool     Full tool name ('' for a category request).
	 * @param string $risk     financial | destructive.
	 * @param string $scope    tool | category.
	 * @param string $duration One of DURATIONS (not 'once').
	 * @return string|null
	 */
	public static function refusal( $tool, $risk, $scope, $duration ) {
		if ( self::killed() || ! self::grants_enabled() ) {
			return 'grants_off';
		}
		if ( ! in_array( $scope, self::SCOPES, true ) ) {
			return 'bad_scope';
		}
		if ( 'once' === $duration || ! in_array( $duration, self::DURATIONS, true ) ) {
			return 'bad_duration';
		}
		if ( 'permanent' === $duration && ! self::permanent_allowed() ) {
			return 'permanent_off';
		}
		if ( 'category' === $scope ) {
			if ( 'financial' === $risk ) {
				return 'financial_per_tool_only';
			}
			if ( ! self::category_allowed() ) {
				return 'category_off';
			}
		}
		if ( '' !== (string) $tool ) {
			if ( self::never_grantable( $tool ) ) {
				return 'never_grantable';
			}
			if ( ! Confirmation::autonomy_allowed( $tool, array( 'risk' => $risk ) ) ) {
				return 'never_grantable';
			}
		}
		return null;
	}

	/**
	 * The value stored in the grant's tool column.
	 *
	 * @param string $tool  Full tool name.
	 * @param string $scope tool | category.
	 * @return string
	 */
	public static function grant_target( $tool, $scope ) {
		return 'category' === $scope ? self::CATEGORY_DESTRUCTIVE : (string) $tool;
	}

	/**
	 * Does a stored grant cover this call? Financial tools: only an exact tool grant.
	 *
	 * @param array  $grant Grant row.
	 * @param string $tool  Full tool name.
	 * @param string $risk  financial | destructive.
	 * @return bool
	 */
	public static function covers( array $grant, $tool, $risk ) {
		$target = (string) $grant['tool'];
		if ( $target === (string) $tool ) {
			return true;
		}
		if ( 'financial' === $risk ) {
			return false;
		}
		return self::CATEGORY_DESTRUCTIVE === $target && self::category_allowed();
	}

	// -------------------------------------------------------------- duration.

	/**
	 * Expiry (unix time) of a new grant; 0 = until the user removes it.
	 *
	 * @param string $duration 1h | today | conversation | permanent.
	 * @return int
	 */
	public static function expires_for( $duration ) {
		$now = time();
		switch ( $duration ) {
			case '1h':
				return $now + HOUR_IN_SECONDS;
			case 'conversation':
				return $now + self::CONVERSATION_MAX;
			case 'today':
				try {
					$end = new \DateTime( '@' . $now );
					$end->setTimezone( \wp_timezone() );
					$end->setTime( 23, 59, 59 );
					return max( $now + 60, $end->getTimestamp() );
				} catch ( \Throwable $e ) {
					return $now + HOUR_IN_SECONDS;
				}
			default:
				return 0;
		}
	}

	/**
	 * Is a stored grant in force by state, time and the site's permanent switch?
	 *
	 * @param array $grant Grant row.
	 * @return bool
	 */
	public static function in_force( array $grant ) {
		if ( ! empty( $grant['revoked_at'] ) || 'active' !== ( $grant['state'] ?? 'active' ) ) {
			return false;
		}
		if ( empty( $grant['expires_at'] ) ) {
			return self::permanent_allowed();
		}
		return (int) strtotime( $grant['expires_at'] . ' UTC' ) > time();
	}

	// ------------------------------------------ X-Servio-Remember: "scope=tool; duration=1h".

	/**
	 * Parse the remember header. Null = absent / "once".
	 *
	 * @param string $header Header value.
	 * @return array{scope: string, duration: string}|null
	 */
	public static function parse_remember( $header ) {
		$header = trim( (string) $header );
		if ( '' === $header ) {
			return null;
		}
		$out   = array(
			'scope'    => 'tool',
			'duration' => 'once',
		);
		$parts = preg_split( '/\s*[;,]\s*/', $header );
		foreach ( is_array( $parts ) ? $parts : array() as $part ) {
			if ( false === strpos( $part, '=' ) ) {
				continue;
			}
			list( $k, $v ) = array_map( 'trim', explode( '=', $part, 2 ) );
			$k             = strtolower( $k );
			$v             = strtolower( trim( $v, '"' ) );
			if ( 'scope' === $k ) {
				$out['scope'] = self::CATEGORY_DESTRUCTIVE === $v ? 'category' : $v;
			} elseif ( 'duration' === $k ) {
				$out['duration'] = $v;
			}
		}
		return 'once' === $out['duration'] ? null : $out;
	}

	// --------------------------------------------------------------- secrets.

	/**
	 * New random secret: prefix + 43 base64url characters (256 bits).
	 *
	 * @param string $prefix sgr_ | csec_ | sgc_.
	 * @return string
	 */
	public static function new_secret( $prefix ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64url text form of random bytes.
		return $prefix . rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' );
	}

	/**
	 * HMAC-SHA256 of a secret, keyed with the site's own salt — the only thing stored.
	 *
	 * @param string $secret Secret.
	 * @return string
	 */
	public static function hash_secret( $secret ) {
		return hash_hmac( 'sha256', 'servio-secret:' . $secret, \wp_salt( 'auth' ) );
	}

	/**
	 * Does the value have the form of one of our secrets?
	 *
	 * @param string $value  Value.
	 * @param string $prefix Prefix.
	 * @return bool
	 */
	public static function looks_like( $value, $prefix ) {
		return (bool) preg_match( '/^' . preg_quote( $prefix, '/' ) . '[A-Za-z0-9_-]{40,60}$/', (string) $value );
	}

	/**
	 * One request header ($_SERVER HTTP_X_…), trimmed; '' when absent.
	 *
	 * @param string $name Header name, e.g. X-Servio-Grant.
	 * @return string
	 */
	public static function header( $name ) {
		$key = 'HTTP_' . strtoupper( str_replace( '-', '_', (string) $name ) );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared / hashed only; never output or stored as is.
		$value = isset( $_SERVER[ $key ] ) ? (string) \wp_unslash( $_SERVER[ $key ] ) : '';
		return substr( trim( $value ), 0, 512 );
	}

	// ------------------------------------------------------ response headers.

	/**
	 * Ask for a response header on the answer of this call.
	 *
	 * @param string $name  Header.
	 * @param string $value Value.
	 * @return void
	 */
	public static function set_response_header( $name, $value ) {
		self::$response_headers[ (string) $name ] = (string) $value;
	}

	/**
	 * Take (and clear) the response headers the gate asked for.
	 *
	 * @return array<string,string>
	 */
	public static function take_response_headers() {
		$out                    = self::$response_headers;
		self::$response_headers = array();
		return $out;
	}

	// -------------------------------------------------------------- manifest.

	/**
	 * Manifest blocks confirmation.inline / runtime_signature / grants (public, no secrets).
	 * Same shape as the XenForo core, so a runtime needs no per-platform code.
	 *
	 * @return array
	 */
	public static function manifest_block() {
		$durations = array( 'once', '1h', 'today', 'conversation' );
		if ( self::permanent_allowed() ) {
			$durations[] = 'permanent';
		}
		$scopes = array( 'tool' );
		if ( self::category_allowed() ) {
			$scopes[] = self::CATEGORY_DESTRUCTIVE;
		}
		return array(
			'inline'            => array(
				'secret_header'      => self::HEADER_SECRET,
				'decision_header'    => self::HEADER_DECISION,
				'remember_header'    => self::HEADER_REMEMBER,
				'secret_ttl_seconds' => Confirmation::DEFAULT_TTL,
				'trusted_runtime'    => true,
			),
			'runtime_signature' => array(
				'version'           => Runtime_Signature::VERSION,
				'required'          => true,
				'runtimes'          => self::verifiable_runtimes(),
				'max_skew_seconds'  => Runtime_Signature::MAX_SKEW,
				'nonce_ttl_seconds' => Runtime_Signature::NONCE_TTL,
			),
			'grants'            => array(
				'enabled'          => ! self::killed() && self::grants_enabled(),
				'header'           => self::HEADER_GRANT,
				'status_header'    => self::HEADER_GRANT_STATUS,
				'scopes'           => $scopes,
				'financial_scopes' => array( 'tool' ),
				'durations'        => $durations,
				'trusted_runtime'  => true,
				'request_url'      => Confirmation::page_url( 'grant-request' ),
				'exchange_url'     => \rest_url( 'goldt-webmcp-bridge/v1/grants' ),
				'revoke_url'       => \rest_url( 'goldt-webmcp-bridge/v1/grants/revoke' ),
				'manage_url'       => Confirmation::page_url( 'permissions' ),
			),
		);
	}
}
