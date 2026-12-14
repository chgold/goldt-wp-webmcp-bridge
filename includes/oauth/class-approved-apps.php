<?php
/**
 * Approved apps — OAuth clients an administrator registers by hand (1.5.0).
 *
 * For automation tools such as n8n that cannot register themselves (no Client ID Metadata Document)
 * and that we deliberately do not let register through a request (no Dynamic Client Registration,
 * SEC-22: a request never registers a redirect URI). The administrator types the app's exact
 * callback URL(s); the app then signs in with the normal OAuth 2.0 + PKCE flow, gets a refresh
 * token, and acts only as the user who approved it (same scopes ceiling, confirmation, audit).
 *
 * Client id: "app-" + 24 hex. Optional client secret (confidential client): shown once, stored as a
 * SHA-256 hash only. Token endpoint authentication: client_secret_basic or client_secret_post.
 *
 * @package GoldtWebMCP
 * @since   1.5.0
 */

namespace GoldtWebMCP\OAuth;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Approved apps (admin-registered OAuth clients).
 */
class Approved_Apps {

	/** Client id prefix of an approved app. */
	const PREFIX = 'app-';

	/** Prefix of a client secret (helps secret scanners; never stored). */
	const SECRET_PREFIX = 'gwcs_';

	/** At most this many redirect URIs per app. */
	const MAX_URIS = 5;

	/** Longest redirect URI accepted (the codes table column is 500). */
	const MAX_URI_LENGTH = 500;

	/**
	 * Is this client id one of the approved apps' id shape?
	 *
	 * @param string $client_id Client id.
	 * @return bool
	 */
	public static function is_app_id( $client_id ) {
		return 1 === preg_match( '/^app-[a-f0-9]{24}$/', (string) $client_id );
	}

	/**
	 * Hash of a client secret as stored (hex SHA-256; the secret has 192 random bits).
	 *
	 * @param string $secret Secret.
	 * @return string
	 */
	public static function hash_secret( $secret ) {
		return hash( 'sha256', (string) $secret );
	}

	/**
	 * Check one redirect URI an administrator typed: absolute https URL, or http on a loopback host
	 * (127.0.0.1, [::1], localhost — a self-hosted tool on the same computer, RFC 8252 §7.3);
	 * no fragment, no user-info, no wildcard, no spaces, at most 500 characters.
	 *
	 * @param string $uri URI.
	 * @return bool
	 */
	public static function redirect_uri_valid( $uri ) {
		$uri = (string) $uri;
		if ( '' === $uri || strlen( $uri ) > self::MAX_URI_LENGTH || preg_match( '/[\s*<>"\'\\\\]/', $uri ) ) {
			return false;
		}
		if ( false === filter_var( $uri, FILTER_VALIDATE_URL ) ) {
			return false;
		}
		return Cimd::redirect_uri_acceptable( $uri );
	}

	/**
	 * Parse the redirect URI text area (one per line).
	 *
	 * @param string $text Raw text.
	 * @return array{uris: string[], invalid: string[]}
	 */
	public static function parse_uris( $text ) {
		$uris    = array();
		$invalid = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			if ( self::redirect_uri_valid( $line ) ) {
				if ( ! in_array( $line, $uris, true ) ) {
					$uris[] = $line;
				}
			} else {
				$invalid[] = $line;
			}
		}
		return array(
			'uris'    => $uris,
			'invalid' => $invalid,
		);
	}

	/**
	 * Register an app.
	 *
	 * @param string   $name         App name (shown on the consent screen).
	 * @param string[] $uris         Valid redirect URIs (see parse_uris).
	 * @param string[] $scopes       Scopes the app may ask for (a subset of Scopes::get_all_scopes()).
	 * @param bool     $confidential Issue a client secret.
	 * @return array{client_id: string, client_secret: string}|\WP_Error The secret is '' for a public app.
	 */
	public static function create( $name, array $uris, array $scopes, $confidential ) {
		global $wpdb;

		$name = trim( wp_strip_all_tags( (string) $name ) );
		$name = function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 100 ) : substr( $name, 0, 100 );
		if ( '' === $name ) {
			return new \WP_Error( 'name', __( 'Enter a name for the app.', 'goldt-webmcp-bridge' ) );
		}
		$uris = array_values( array_filter( $uris, array( __CLASS__, 'redirect_uri_valid' ) ) );
		if ( empty( $uris ) ) {
			return new \WP_Error( 'uris', __( 'Enter at least one callback URL (https, or http://localhost for a tool on this computer).', 'goldt-webmcp-bridge' ) );
		}
		if ( count( $uris ) > self::MAX_URIS ) {
			return new \WP_Error( 'uris', __( 'An app can have at most 5 callback URLs.', 'goldt-webmcp-bridge' ) );
		}
		$known  = array_keys( Scopes::get_all_scopes() );
		$scopes = array_values( array_intersect( $known, $scopes ) );
		if ( empty( $scopes ) ) {
			return new \WP_Error( 'scopes', __( 'Choose at least one permission level.', 'goldt-webmcp-bridge' ) );
		}

		$client_id = self::PREFIX . bin2hex( random_bytes( 12 ) );
		$secret    = $confidential ? self::SECRET_PREFIX . bin2hex( random_bytes( 24 ) ) : '';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- plugin table, admin action.
		$ok = $wpdb->insert(
			"{$wpdb->prefix}goldtwmcp_oauth_clients",
			array(
				'client_id'          => $client_id,
				'client_name'        => $name,
				'client_type'        => $confidential ? 'confidential' : 'public',
				'redirect_uris'      => wp_json_encode( $uris ),
				'allowed_scopes'     => wp_json_encode( $scopes ),
				'client_secret_hash' => $confidential ? self::hash_secret( $secret ) : null,
				'created_by'         => get_current_user_id(),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%d' )
		);
		if ( ! $ok ) {
			return new \WP_Error( 'db', __( 'The app could not be saved.', 'goldt-webmcp-bridge' ) );
		}

		return array(
			'client_id'     => $client_id,
			'client_secret' => $secret,
		);
	}

	/**
	 * All approved apps, newest first, with their count of live token pairs.
	 *
	 * @return array[]
	 */
	public static function all() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin tables, admin listing.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.client_id, c.client_name, c.client_type, c.redirect_uris, c.allowed_scopes, c.created_at,
				        (SELECT COUNT(*) FROM {$wpdb->prefix}goldtwmcp_oauth_tokens t
				          WHERE t.client_id = c.client_id AND t.revoked_at IS NULL AND t.refresh_token_expires_at > %s) AS live_tokens
				   FROM {$wpdb->prefix}goldtwmcp_oauth_clients c
				  WHERE c.client_id LIKE %s
				  ORDER BY c.id DESC",
				gmdate( 'Y-m-d H:i:s' ),
				$wpdb->esc_like( self::PREFIX ) . '%'
			),
			ARRAY_A
		);
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! self::is_app_id( $row['client_id'] ) ) {
				continue;
			}
			$row['redirect_uris']  = (array) json_decode( (string) $row['redirect_uris'], true );
			$row['allowed_scopes'] = (array) json_decode( (string) $row['allowed_scopes'], true );
			$out[]                 = $row;
		}
		return $out;
	}

	/**
	 * Delete an app: every token pair it holds is revoked (registry too), its unused codes are
	 * burned, then the client row is removed. The next call of the app answers 401.
	 *
	 * @param string $client_id Client id.
	 * @return int Token pairs revoked, or -1 when there is no such app.
	 */
	public static function delete( $client_id ) {
		global $wpdb;
		$client_id = (string) $client_id;
		if ( ! self::is_app_id( $client_id ) ) {
			return -1;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin tables, admin action.
		$exists = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}goldtwmcp_oauth_clients WHERE client_id = %s", $client_id ) );
		if ( ! $exists ) {
			return -1;
		}
		$tokens = $wpdb->get_col( $wpdb->prepare( "SELECT token FROM {$wpdb->prefix}goldtwmcp_oauth_tokens WHERE client_id = %s AND revoked_at IS NULL", $client_id ) );
		$now    = gmdate( 'Y-m-d H:i:s' );
		$count  = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}goldtwmcp_oauth_tokens SET revoked_at = %s WHERE client_id = %s AND revoked_at IS NULL", $now, $client_id ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}goldtwmcp_oauth_codes SET used_at = %s WHERE client_id = %s AND used_at IS NULL", $now, $client_id ) );
		$wpdb->delete( "{$wpdb->prefix}goldtwmcp_oauth_clients", array( 'client_id' => $client_id ), array( '%s' ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$by = get_current_user_id();
		foreach ( (array) $tokens as $token ) {
			Token_Registry::revoke( (string) $token, $by ? $by : null );
		}
		return $count;
	}

	/**
	 * Client credentials of a token request: HTTP Basic (client_secret_basic, RFC 6749 §2.3.1 —
	 * both parts form-urlencoded) or client_id / client_secret in the body (client_secret_post).
	 *
	 * @param array $params Body parameters.
	 * @return array{client_id: string, client_secret: string, basic: bool}|\WP_Error invalid_request
	 *         when the Basic header and the body name different clients.
	 */
	public static function credentials_from_request( array $params ) {
		$body_id = isset( $params['client_id'] ) ? (string) $params['client_id'] : '';
		$secret  = isset( $params['client_secret'] ) ? (string) $params['client_secret'] : '';
		$basic   = self::basic_credentials();
		if ( null === $basic ) {
			return array(
				'client_id'     => $body_id,
				'client_secret' => $secret,
				'basic'         => false,
			);
		}
		if ( '' !== $body_id && $body_id !== $basic[0] ) {
			return new \WP_Error( 'invalid_request', 'client_id in the body does not match the Authorization header', array( 'status' => 400 ) );
		}
		return array(
			'client_id'     => $basic[0],
			'client_secret' => $basic[1],
			'basic'         => true,
		);
	}

	/**
	 * Basic credentials of this request, or null.
	 *
	 * @return array{0: string, 1: string}|null
	 */
	private static function basic_credentials() {
		$header = '';
		foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) as $key ) {
			if ( ! empty( $_SERVER[ $key ] ) ) {
				$header = trim( (string) wp_unslash( $_SERVER[ $key ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- decoded and compared below, never output.
				break;
			}
		}
		if ( '' !== $header ) {
			if ( 0 !== stripos( $header, 'basic ' ) ) {
				return null;
			}
			$decoded = base64_decode( trim( substr( $header, 6 ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- RFC 7617 Basic credentials.
			if ( false === $decoded || false === strpos( $decoded, ':' ) ) {
				return null;
			}
			list( $user, $pass ) = explode( ':', $decoded, 2 );
			return array( rawurldecode( $user ), rawurldecode( $pass ) );
		}
		if ( isset( $_SERVER['PHP_AUTH_USER'] ) ) {
			$user = (string) wp_unslash( $_SERVER['PHP_AUTH_USER'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared only.
			$pass = isset( $_SERVER['PHP_AUTH_PW'] ) ? (string) wp_unslash( $_SERVER['PHP_AUTH_PW'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared only.
			return array( rawurldecode( $user ), rawurldecode( $pass ) );
		}
		return null;
	}

	/**
	 * Client authentication at the token endpoint (authorization_code and refresh_token grants).
	 *
	 * A client with a stored secret hash (confidential) must present that secret — otherwise
	 * invalid_client (401). A public client needs no secret; anything it sends is ignored.
	 *
	 * @param string      $client_id Canonical client id the code / refresh token is bound to.
	 * @param string|null $secret    Presented secret ('' or null = none).
	 * @return \WP_Error|null
	 */
	public static function client_auth_error( $client_id, $secret ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must read the live row.
		$hash = $wpdb->get_var( $wpdb->prepare( "SELECT client_secret_hash FROM {$wpdb->prefix}goldtwmcp_oauth_clients WHERE client_id = %s", (string) $client_id ) );
		if ( null === $hash || '' === (string) $hash ) {
			return null;
		}
		$secret = (string) $secret;
		if ( '' === $secret ) {
			return new \WP_Error( 'invalid_client', 'Client authentication required (client_secret_basic or client_secret_post)', array( 'status' => 401 ) );
		}
		if ( ! hash_equals( (string) $hash, self::hash_secret( $secret ) ) ) {
			return new \WP_Error( 'invalid_client', 'Client authentication failed', array( 'status' => 401 ) );
		}
		return null;
	}
}
