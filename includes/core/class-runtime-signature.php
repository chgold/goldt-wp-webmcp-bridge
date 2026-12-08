<?php
/**
 * Signed runtime (servio-runtime-v1): a trusted client runtime proves itself by an
 * Ed25519 signature over the request.
 *
 * @package GoldtWebMCP
 */

namespace GoldtWebMCP\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A trusted client runtime (goldnat) proves that a call really comes from it with an
 * Ed25519 signature over the request, independent of the access token: users connect
 * with the token of the site's prompt page, and the same token could be pasted into
 * any other AI app — which must never get the one-time confirm secret. An OAuth client
 * id proves nothing, so the signature is the ONLY way to be a trusted runtime.
 *
 * Request headers:
 *   X-Servio-Runtime        runtime name ("goldnat")
 *   X-Servio-Runtime-Kid    key id = first 16 hex chars of sha256(x), x = the public key as base64url text
 *   X-Servio-Runtime-Ts     unix seconds; |now - ts| <= 300
 *   X-Servio-Runtime-Nonce  16 random bytes, base64url; accepted once within 10 minutes
 *   X-Servio-Runtime-Sig    base64url(Ed25519 signature) over
 *       "servio-runtime-v1\n" METHOD "\n" host "\n" path?query "\n" ts "\n" nonce "\n"
 *       sha256_hex(body) "\n" sha256_hex(Authorization header value)
 *     METHOD upper case; host lower case with the port when the URL has one; body = the
 *     raw request body ("" when none); Authorization = the header value exactly as sent
 *     ("" when there is none).
 *
 * What this site puts into the string (WordPress specifics):
 *   host  the Host header it receives, OR the host[:port] of its own Site Address /
 *         WordPress Address (Settings › General) — so a reverse proxy that changes the
 *         Host header does not break it. X-Forwarded-Host is never read.
 *   path  REQUEST_URI exactly as received, including the query string and the site's
 *         folder (e.g. /blog/api/aiconnect-tools?name=wordpress.deletePost or
 *         /blog/wp-json/goldt-webmcp-bridge/v1/tools/wordpress.deletePost, and with
 *         plain permalinks /blog/index.php?rest_route=/goldt-webmcp-bridge/v1/…). When a
 *         proxy strips the site's folder, the folder of the Site Address (or WordPress
 *         Address) + that URI is accepted too.
 *   auth  the Authorization header as PHP receives it (HTTP_AUTHORIZATION, then
 *         REDIRECT_HTTP_AUTHORIZATION, then apache_request_headers()). A host that
 *         strips the header makes Bearer calls fail anyway; the usual fix is the
 *         .htaccess line WordPress itself writes since 5.6:
 *         RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
 *
 * Keys: pinned below + refreshed from the fixed URL KEYS_URL (https, a constant of this
 * plugin — never request data; wp_safe_remote_get, no redirect, 10 s, 64 KiB; cached
 * 24 h; an unknown key id triggers one look at most every 10 minutes; any failure
 * keeps the pinned keys).
 *
 * A missing signature = an ordinary (generic) call. A present but INVALID signature is
 * never trusted: the call is handled as unsigned and one line is kept in a small ring
 * log (option, not autoloaded) with the canonical parts this site used — no token, no
 * secret, no signature, no nonce.
 *
 * @since 1.3.0
 */
class Runtime_Signature {

	const VERSION     = 'servio-runtime-v1';
	const MAX_SKEW    = 300;
	const NONCE_TTL   = 600;
	const NONCE_TABLE = 'goldtwmcp_runtime_nonces';

	/**
	 * The fixed key document of the goldnat runtime (https, constant).
	 */
	const KEYS_URL       = 'https://goldnat.ai/api/servio/runtime-keys.json';
	const KEYS_URLS      = array( 'goldnat' => self::KEYS_URL );
	const KEYS_TTL       = 86400;
	const KEYS_RETRY     = 600;
	const KEYS_MAX_BYTES = 65536;
	const KEYS_TIMEOUT   = 10;

	/**
	 * Public keys shipped with the plugin: runtime => [kid => x (base64url, 32 bytes)].
	 */
	const PINNED = array(
		'goldnat' => array(
			'd441e5ef4fe2046d' => '-kFdPokO4pJA3BwzOGJvNboV7XJMZHbi5_vCEg6PJ4Q',
		),
	);

	/**
	 * What a user sees as the app's name for a signed call.
	 */
	const LABELS = array( 'goldnat' => 'goldnat (goldnat.ai)' );

	/**
	 * The runtime's own OAuth clients (the grant-request code only travels to their
	 * registered redirect URIs).
	 */
	const CLIENTS = array( 'goldnat' => array( 'goldnat', 'goldnat-master' ) );

	const LOG_OPTION = 'goldtwmcp_runtime_signature_log';
	const LOG_MAX    = 50;

	/**
	 * Result for this PHP request (a nonce is consumed once).
	 *
	 * @var array{runtime: string, reason: string}|null
	 */
	private static $memo = null;

	/**
	 * Raw body of this HTTP request when a route already read it (the Servio route).
	 *
	 * @var string|null
	 */
	private static $raw_body = null;

	/**
	 * The raw body of this HTTP request, as received (set by a route that re-encodes the
	 * arguments before it hands them on).
	 *
	 * @param string $body Raw body.
	 * @return void
	 */
	public static function set_raw_body( $body ) {
		self::$raw_body = (string) $body;
	}

	/**
	 * Runtimes this plugin knows a key for.
	 *
	 * @return string[]
	 */
	public static function known_runtimes() {
		return array_keys( self::PINNED );
	}

	/**
	 * Display name of a runtime.
	 *
	 * @param string $runtime Runtime.
	 * @return string
	 */
	public static function label( $runtime ) {
		return self::LABELS[ $runtime ] ?? (string) $runtime;
	}

	/**
	 * OAuth client ids that belong to the runtime itself.
	 *
	 * @param string $runtime Runtime.
	 * @return string[]
	 */
	public static function clients_of( $runtime ) {
		return self::CLIENTS[ $runtime ] ?? array( (string) $runtime );
	}

	/**
	 * Can this server verify signatures at all? (ext-sodium, or the sodium_compat WordPress bundles).
	 *
	 * @return bool
	 */
	public static function available() {
		return function_exists( 'sodium_crypto_sign_verify_detached' ) || class_exists( '\ParagonIE_Sodium_Compat' );
	}

	/**
	 * The runtime that validly signed the current HTTP request ('' = unsigned or not valid).
	 *
	 * @param string|null $body Raw request body as received (null = read php://input).
	 * @return string
	 */
	public static function current( $body = null ) {
		$out = self::verify( $body );
		return $out['runtime'];
	}

	/**
	 * Verify the current request once.
	 *
	 * @param string|null $body Raw request body (null = read php://input).
	 * @return array{runtime: string, reason: string} reason: '' (valid) | unsigned | why it was refused.
	 */
	public static function verify( $body = null ) {
		if ( null === self::$memo ) {
			try {
				if ( null !== self::$raw_body ) {
					$body = self::$raw_body;
				} elseif ( null === $body ) {
					$body = (string) file_get_contents( 'php://input' );
				}
				self::$memo = self::do_verify( (string) $body );
			} catch ( \Throwable $e ) {
				// Fail closed: an error in the check is never a trusted call.
				self::$memo = array(
					'runtime' => '',
					'reason'  => 'error',
				);
			}
		}
		return self::$memo;
	}

	/**
	 * Forget the result of this PHP request (the next verify() checks again — and a
	 * nonce that was already used is then a replay). Used by the regression tests,
	 * which send several requests from one process.
	 *
	 * @return void
	 */
	public static function reset() {
		self::$memo     = null;
		self::$raw_body = null;
	}

	/**
	 * The check itself.
	 *
	 * @param string $body Raw body.
	 * @return array{runtime: string, reason: string}
	 */
	private static function do_verify( $body ) {
		$h = array(
			'runtime' => Grant_Policy::header( 'X-Servio-Runtime' ),
			'kid'     => Grant_Policy::header( 'X-Servio-Runtime-Kid' ),
			'ts'      => Grant_Policy::header( 'X-Servio-Runtime-Ts' ),
			'nonce'   => Grant_Policy::header( 'X-Servio-Runtime-Nonce' ),
			'sig'     => Grant_Policy::header( 'X-Servio-Runtime-Sig' ),
		);
		if ( '' === $h['runtime'] && '' === $h['sig'] ) {
			return array(
				'runtime' => '',
				'reason'  => 'unsigned',
			);
		}
		$runtime = strtolower( $h['runtime'] );
		$method  = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		$auth    = self::authorization();
		$hosts   = self::host_candidates();
		$paths   = self::path_candidates();
		// Diagnosis without secrets: what THIS site puts into the canonical string.
		$info = array(
			'runtime'       => substr( $runtime, 0, 40 ),
			'kid'           => substr( preg_replace( '/[^A-Za-z0-9_-]/', '', $h['kid'] ), 0, 40 ),
			'method'        => $method,
			'hosts'         => $hosts,
			'paths'         => array_map( array( __CLASS__, 'safe_path' ), $paths ),
			'body_bytes'    => strlen( $body ),
			'body_sha256'   => substr( hash( 'sha256', $body ), 0, 12 ),
			'authorization' => '' === $auth ? 'none' : ( 0 === stripos( $auth, 'Bearer ' ) ? 'bearer' : 'other' ),
		);

		if ( ! isset( self::PINNED[ $runtime ] ) || ! in_array( $runtime, Grant_Policy::trusted_runtimes(), true ) ) {
			return self::refuse( 'unknown_runtime', $info );
		}
		if (
			! preg_match( '/^[0-9]{9,11}$/', $h['ts'] ) || ! preg_match( '/^[A-Za-z0-9_-]{16,64}$/', $h['nonce'] )
			|| ! preg_match( '/^[A-Za-z0-9_-]{86}={0,2}$/', $h['sig'] ) || ! preg_match( '/^[A-Za-z0-9_-]{4,40}$/', $h['kid'] )
		) {
			return self::refuse( 'malformed', $info );
		}
		$ts           = (int) $h['ts'];
		$skew         = time() - $ts;
		$info['skew'] = $skew;
		if ( abs( $skew ) > self::MAX_SKEW ) {
			return self::refuse( 'stale', $info );
		}
		$public = self::public_key( $runtime, $h['kid'] );
		if ( null === $public ) {
			return self::refuse( 'unknown_kid', $info );
		}
		$sig = self::b64d( $h['sig'] );
		if ( 64 !== strlen( $sig ) ) {
			return self::refuse( 'malformed', $info );
		}

		$tail = "\n" . $h['ts'] . "\n" . $h['nonce'] . "\n" . hash( 'sha256', $body ) . "\n" . hash( 'sha256', $auth );
		$ok   = false;
		foreach ( $hosts as $host ) {
			foreach ( $paths as $path ) {
				if ( self::verify_detached( $sig, self::VERSION . "\n" . $method . "\n" . $host . "\n" . $path . $tail, $public ) ) {
					$ok = true;
					break 2;
				}
			}
		}
		if ( ! $ok ) {
			return self::refuse( 'bad_signature', $info );
		}
		if ( ! self::consume_nonce( $runtime, $h['nonce'] ) ) {
			return self::refuse( 'replay', $info );
		}
		return array(
			'runtime' => $runtime,
			'reason'  => '',
		);
	}

	/**
	 * Refuse + log.
	 *
	 * @param string $reason Reason.
	 * @param array  $info   Canonical parts (no secrets).
	 * @return array{runtime: string, reason: string}
	 */
	private static function refuse( $reason, array $info ) {
		self::log( $reason, $info );
		return array(
			'runtime' => '',
			'reason'  => $reason,
		);
	}

	/**
	 * Ed25519 verification (never throws).
	 *
	 * @param string $sig     64-byte signature.
	 * @param string $message Message.
	 * @param string $key     32-byte public key.
	 * @return bool
	 */
	private static function verify_detached( $sig, $message, $key ) {
		try {
			if ( function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
				return (bool) sodium_crypto_sign_verify_detached( $sig, $message, $key );
			}
			if ( class_exists( '\ParagonIE_Sodium_Compat' ) ) {
				return (bool) \ParagonIE_Sodium_Compat::crypto_sign_verify_detached( $sig, $message, $key );
			}
		} catch ( \Throwable $e ) {
			return false;
		}
		return false;
	}

	// ------------------------------------------------- canonical host / path.

	/**
	 * The Authorization header value exactly as PHP received it ('' = none).
	 *
	 * @return string
	 */
	public static function authorization() {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Hashed only (it must be the exact value the runtime signed); never output or stored.
		if ( isset( $_SERVER['HTTP_AUTHORIZATION'] ) && '' !== $_SERVER['HTTP_AUTHORIZATION'] ) {
			return (string) wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] );
		}
		if ( isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) && '' !== $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) {
			return (string) wp_unslash( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] );
		}
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( function_exists( 'apache_request_headers' ) ) {
			$headers = apache_request_headers();
			if ( is_array( $headers ) ) {
				foreach ( $headers as $k => $v ) {
					if ( 'authorization' === strtolower( (string) $k ) ) {
						return (string) $v;
					}
				}
			}
		}
		return '';
	}

	/**
	 * Lower-case host[:port] values the runtime may have called: the Host header and the
	 * hosts of the site's own addresses.
	 *
	 * @return string[]
	 */
	public static function host_candidates() {
		$out = array();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated by the pattern below.
		$host = isset( $_SERVER['HTTP_HOST'] ) ? strtolower( trim( (string) wp_unslash( $_SERVER['HTTP_HOST'] ) ) ) : '';
		if ( '' !== $host && preg_match( '/^[a-z0-9.\-\[\]:]{1,255}$/', $host ) ) {
			$out[] = $host;
		}
		foreach ( self::site_parts() as $p ) {
			if ( '' !== $p['host'] ) {
				$out[] = $p['host'];
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Path?query as received; + the site's folder in front when a proxy stripped it.
	 *
	 * @return string[]
	 */
	public static function path_candidates() {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Part of the signed string (must be exact); never output unescaped.
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		if ( '' === $uri || '/' !== $uri[0] ) {
			$uri = '/' . ltrim( $uri, '/' );
		}
		$out = array( $uri );
		foreach ( self::site_parts() as $p ) {
			if ( '' !== $p['path'] && 0 !== strpos( $uri, $p['path'] . '/' ) ) {
				$out[] = $p['path'] . $uri;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Host[:port] and folder of the Site Address and of the WordPress Address.
	 *
	 * @return array<int,array{host: string, path: string}>
	 */
	private static function site_parts() {
		$out = array();
		foreach ( array( \home_url( '/' ), \site_url( '/' ) ) as $url ) {
			$p    = \wp_parse_url( $url );
			$host = strtolower( (string) ( $p['host'] ?? '' ) );
			if ( '' !== $host && ! empty( $p['port'] ) ) {
				$host .= ':' . (int) $p['port'];
			}
			$out[] = array(
				'host' => $host,
				'path' => rtrim( (string) ( $p['path'] ?? '' ), '/' ),
			);
		}
		return $out;
	}

	/**
	 * The path for the log: the value of a token-like query parameter never reaches it.
	 *
	 * @param string $path Path?query.
	 * @return string
	 */
	public static function safe_path( $path ) {
		$path = preg_replace( '/([?&](?:token|access_token|key|code|grant_code|code_verifier)=)[^&]*/i', '$1…', (string) $path );
		return substr( (string) $path, 0, 300 );
	}

	// ------------------------------------------------------- nonce (replay).

	/**
	 * True = first use. The table keeps only a hash of runtime + nonce, for NONCE_TTL seconds.
	 *
	 * @param string $runtime Runtime.
	 * @param string $nonce   Nonce.
	 * @return bool
	 */
	private static function consume_nonce( $runtime, $nonce ) {
		global $wpdb;
		Confirmation::maybe_install();
		$table = $wpdb->prefix . self::NONCE_TABLE;
		$now   = time();
		if ( 1 === wp_rand( 1, 50 ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Bridge's own table; name from $wpdb->prefix.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE expires_at < %d", $now ) );
		}
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Atomic insert-or-ignore on the bridge's own table.
		$n = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (nonce_hash, expires_at) VALUES (%s, %d)", hash( 'sha256', $runtime . "\n" . $nonce ), $now + self::NONCE_TTL ) );
		$wpdb->suppress_errors( $suppress );
		// No table (broken install) = a replay cannot be ruled out, so the call is not trusted.
		return 1 === (int) $n;
	}

	/**
	 * Drop expired nonces (daily cron).
	 *
	 * @return void
	 */
	public static function cleanup() {
		global $wpdb;
		if ( ! Confirmation::installed() ) {
			return;
		}
		$table = $wpdb->prefix . self::NONCE_TABLE;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Bridge's own table; name from $wpdb->prefix.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE expires_at < %d", time() ) );
	}

	// ------------------------------------------------------------------ keys.

	/**
	 * Raw 32-byte public key of $runtime with id $kid, or null.
	 *
	 * @param string $runtime Runtime.
	 * @param string $kid     Key id.
	 * @return string|null
	 */
	public static function public_key( $runtime, $kid ) {
		$keys = self::keys_of( $runtime, false );
		if ( ! isset( $keys[ $kid ] ) ) {
			// Unknown key id: the runtime may have rotated its key — one (rate limited) look at the key document.
			$keys = self::keys_of( $runtime, true );
		}
		if ( ! isset( $keys[ $kid ] ) ) {
			return null;
		}
		$raw = self::b64d( $keys[ $kid ] );
		return 32 === strlen( $raw ) ? $raw : null;
	}

	/**
	 * Keys of a runtime: pinned + cached document (+ test keys on the command line only).
	 *
	 * @param string $runtime     Runtime.
	 * @param bool   $unknown_kid The caller met a key id it does not know.
	 * @return array<string,string> kid => x
	 */
	public static function keys_of( $runtime, $unknown_kid = false ) {
		$keys = self::PINNED[ $runtime ] ?? array();
		if ( ! $keys ) {
			return array();
		}
		$cache = \get_option( 'goldtwmcp_runtime_keys_' . $runtime, array() );
		$cache = is_array( $cache ) ? $cache : array();
		$age   = time() - (int) ( $cache['fetched'] ?? 0 );
		$tried = time() - (int) ( $cache['tried'] ?? 0 );
		if ( ( $age > self::KEYS_TTL || $unknown_kid ) && $tried > self::KEYS_RETRY ) {
			$cache = self::refresh( $runtime, $cache );
		}
		foreach ( (array) ( $cache['keys'] ?? array() ) as $kid => $x ) {
			if ( is_string( $x ) && self::valid_key( (string) $kid, $x ) ) {
				$keys[ (string) $kid ] = $x;
			}
		}
		return $keys + self::test_keys( $runtime );
	}

	/**
	 * Fetch the runtime's key document. The address is a constant of this class (never
	 * request data), https only, through WordPress's safe HTTP API (private / reserved
	 * addresses refused), time and size limited, no redirect. Any failure keeps the
	 * keys we had.
	 *
	 * @param string $runtime Runtime.
	 * @param array  $cache   Current cache.
	 * @return array
	 */
	private static function refresh( $runtime, array $cache ) {
		$cache['tried'] = time();
		// Remember the attempt first: a slow key server is asked at most once per KEYS_RETRY.
		\update_option( 'goldtwmcp_runtime_keys_' . $runtime, $cache, false );
		$url = self::KEYS_URLS[ $runtime ] ?? '';
		if ( '' !== $url && 0 === strpos( $url, 'https://' ) ) {
			$doc = self::fetch_key_document( $url );
			if ( is_array( $doc ) ) {
				$keys = array();
				foreach ( (array) ( $doc['keys'] ?? array() ) as $k ) {
					if (
						is_array( $k ) && count( $keys ) < 8
						&& 'Ed25519' === ( $k['alg'] ?? '' ) && 'sig' === ( $k['use'] ?? 'sig' )
						&& is_string( $k['kid'] ?? null ) && is_string( $k['x'] ?? null ) && self::valid_key( $k['kid'], $k['x'] )
					) {
						$keys[ $k['kid'] ] = $k['x'];
					}
				}
				if ( $keys ) {
					$cache['keys']    = $keys;
					$cache['fetched'] = time();
					\update_option( 'goldtwmcp_runtime_keys_' . $runtime, $cache, false );
				}
			}
		}
		return $cache;
	}

	/**
	 * GET the key document (constant https URL).
	 *
	 * @param string $url One of KEYS_URLS.
	 * @return array|null
	 */
	private static function fetch_key_document( $url ) {
		$response = \wp_safe_remote_get(
			$url,
			array(
				'timeout'             => self::KEYS_TIMEOUT,
				'redirection'         => 0,
				'limit_response_size' => self::KEYS_MAX_BYTES,
				'reject_unsafe_urls'  => true,
				'headers'             => array( 'Accept' => 'application/json' ),
			)
		);
		if ( \is_wp_error( $response ) || 200 !== (int) \wp_remote_retrieve_response_code( $response ) ) {
			return null; // Not reachable, not 200, or it tried to redirect.
		}
		$text = (string) \wp_remote_retrieve_body( $response );
		if ( '' === $text || strlen( $text ) > self::KEYS_MAX_BYTES ) {
			return null;
		}
		$doc = json_decode( $text, true );
		return is_array( $doc ) ? $doc : null;
	}

	/**
	 * X is 32 bytes base64url and kid is the first 16 hex chars of sha256(x).
	 *
	 * @param string $kid Key id.
	 * @param string $x   Public key (base64url).
	 * @return bool
	 */
	public static function valid_key( $kid, $x ) {
		return (bool) preg_match( '/^[A-Za-z0-9_-]{43}$/', (string) $x ) && 32 === strlen( self::b64d( (string) $x ) )
			&& hash_equals( substr( hash( 'sha256', (string) $x ), 0, 16 ), (string) $kid );
	}

	/**
	 * Keys of the regression tests. Only on the command line (WP-CLI): the filter below is
	 * not even applied in a web request, so no request, option, upload or plugin setting
	 * can switch a test key on for the site's HTTP traffic. Key ids must start with
	 * "test-" and at most four are taken.
	 *
	 * @param string $runtime Runtime.
	 * @return array<string,string>
	 */
	private static function test_keys( $runtime ) {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'cli' !== PHP_SAPI ) {
			return array();
		}
		/**
		 * Test keys for the signed-runtime regression suite (WP-CLI only).
		 *
		 * @since 1.3.0
		 * @param array  $keys    "test-<kid>" => x (base64url).
		 * @param string $runtime Runtime name.
		 */
		$keys = \apply_filters( 'goldtwmcp_runtime_test_keys', array(), $runtime );
		$out  = array();
		foreach ( (array) $keys as $kid => $x ) {
			$kid = (string) $kid;
			if ( 0 === strpos( $kid, 'test-' ) && is_string( $x ) && self::valid_key( substr( $kid, 5 ), $x ) && count( $out ) < 4 ) {
				$out[ $kid ] = $x;
			}
		}
		return $out;
	}

	// --------------------------------------------------------------- helpers.

	/**
	 * Base64url decode ('' on failure).
	 *
	 * @param string $v Value.
	 * @return string
	 */
	public static function b64d( $v ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding a public key / signature (base64url).
		$raw = base64_decode( strtr( rtrim( (string) $v, '=' ), '-_', '+/' ), true );
		return false === $raw ? '' : $raw;
	}

	/**
	 * Keep one line per refused signature: time, reason, runtime, kid and the canonical
	 * components this site used. No token, no secret, no signature, no nonce. A ring of
	 * LOG_MAX lines in an option that is not autoloaded (shown to the administrator on
	 * the AI permissions settings page).
	 *
	 * @param string $reason Reason.
	 * @param array  $info   Canonical parts.
	 * @return void
	 */
	private static function log( $reason, array $info ) {
		$log = \get_option( self::LOG_OPTION, array() );
		$log = is_array( $log ) ? $log : array();
		// At most one line per second: a flood of bad signatures must not become a flood of writes.
		$last = end( $log );
		if ( is_array( $last ) && (int) ( $last['t'] ?? 0 ) >= time() ) {
			return;
		}
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$log[] = array(
			't'      => time(),
			'reason' => (string) $reason,
			'info'   => $info + array( 'ip' => substr( $ip, 0, 45 ) ),
		);
		\update_option( self::LOG_OPTION, array_slice( $log, -self::LOG_MAX ), false );
	}

	/**
	 * The ring log (newest last).
	 *
	 * @return array
	 */
	public static function get_log() {
		$log = \get_option( self::LOG_OPTION, array() );
		return is_array( $log ) ? $log : array();
	}
}
