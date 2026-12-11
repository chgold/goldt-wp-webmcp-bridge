<?php
/**
 * OAuth Client ID Metadata Documents (CIMD) — clients that identify with an HTTPS URL.
 *
 * @package GoldtWebMCP
 * @since   1.4.0
 */

namespace GoldtWebMCP\OAuth;

use GoldtWebMCP\MCP\Mcp_Metadata;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * An MCP client (Claude, Claude Code, …) may send an https URL as client_id. The URL points to
 * a JSON document the client publishes itself (draft-ietf-oauth-client-id-metadata-document,
 * MCP authorization 2026-07-28). The document IS the client's registration: its redirect_uris
 * are the only ones accepted (exact match, SEC-22) — an authorization request never adds one.
 *
 * Spec: /workspace/.specs/NATIVE-MCP-ENDPOINT-SPEC.md §4.5.
 */
class Cimd {

	/** Internal client_id prefix (the URL itself does not fit the 80-char columns). */
	const PREFIX = 'cimd-';

	/** Re-read the document after this many seconds. */
	const FRESH_SECONDS = 3600;

	/** A stored copy may stand in for a failed re-read for this long. */
	const STALE_OK_SECONDS = 86400;

	/** Largest document accepted (bytes). */
	const MAX_BYTES = 65536;

	/**
	 * Does $client_id look like a CIMD URL (https, a path, no fragment / user-info / dot segments)?
	 *
	 * @param string $client_id Client id from the request.
	 * @return bool
	 */
	public static function is_url( $client_id ) {
		$client_id = (string) $client_id;
		if ( strlen( $client_id ) > 255 || 0 !== strpos( $client_id, 'https://' ) ) {
			return false;
		}
		$p = \wp_parse_url( $client_id );
		if ( ! is_array( $p ) || empty( $p['host'] ) || isset( $p['user'] ) || isset( $p['pass'] ) || isset( $p['fragment'] ) ) {
			return false;
		}
		$path = isset( $p['path'] ) ? (string) $p['path'] : '';
		if ( '' === $path || '/' === $path ) {
			return false;
		}
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '.' === $segment || '..' === $segment ) {
				return false;
			}
		}
		return ! preg_match( '/[\s<>"\\\\]/', $client_id );
	}

	/**
	 * Internal client_id for a CIMD URL (stable, fits VARCHAR(80)).
	 *
	 * @param string $url CIMD URL.
	 * @return string
	 */
	public static function internal_id( $url ) {
		return self::PREFIX . substr( hash( 'sha256', (string) $url ), 0, 32 );
	}

	/**
	 * The client_id the token endpoint binds to: a CIMD URL maps to its internal id (no fetch).
	 *
	 * @param string $client_id As sent.
	 * @return string
	 */
	public static function token_client_id( $client_id ) {
		return self::is_url( $client_id ) ? self::internal_id( $client_id ) : (string) $client_id;
	}

	/**
	 * Is this host allowed to publish client documents (admin allow-list; empty = any)?
	 *
	 * @param string $host Host.
	 * @return bool
	 */
	public static function host_allowed( $host ) {
		$list = Mcp_Metadata::option_lines( Mcp_Metadata::OPT_CIMD_HOSTS );
		/**
		 * Filter: hosts whose Client ID Metadata Documents are accepted (empty = any https host).
		 *
		 * @param string[] $list Lower-case host names.
		 */
		$list = (array) \apply_filters( 'goldtwmcp_cimd_allowed_hosts', $list );
		if ( empty( $list ) ) {
			return true;
		}
		return in_array( strtolower( (string) $host ), array_map( 'strtolower', $list ), true );
	}

	/**
	 * Resolve a CIMD client: read (or reuse) its document, validate it, store / refresh the client row.
	 *
	 * @param string $url CIMD URL (the client_id as sent).
	 * @return string|\WP_Error Internal client_id.
	 */
	public static function resolve( $url ) {
		global $wpdb;
		$url = (string) $url;
		if ( ! Mcp_Metadata::cimd_enabled() ) {
			return new \WP_Error( 'invalid_client', 'This site does not accept apps identified by a client metadata document.' );
		}
		if ( ! self::is_url( $url ) ) {
			return new \WP_Error( 'invalid_client', 'Invalid client_id.' );
		}
		$host = (string) \wp_parse_url( $url, PHP_URL_HOST );
		if ( ! self::host_allowed( $host ) ) {
			return new \WP_Error( 'invalid_client', 'This site does not accept apps published by ' . $host . '.' );
		}

		$id    = self::internal_id( $url );
		$table = $wpdb->prefix . 'goldtwmcp_oauth_clients';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- OAuth client lookup, plugin table.
		$row     = $wpdb->get_row( $wpdb->prepare( "SELECT id, metadata_url, metadata_fetched_at FROM {$wpdb->prefix}goldtwmcp_oauth_clients WHERE client_id = %s", $id ), ARRAY_A );
		$fetched = ( $row && ! empty( $row['metadata_fetched_at'] ) ) ? (int) strtotime( $row['metadata_fetched_at'] . ' UTC' ) : 0;
		if ( $row && (string) $row['metadata_url'] === $url && $fetched > 0 && ( time() - $fetched ) < self::FRESH_SECONDS ) {
			return $id;
		}

		$doc = self::fetch( $url );
		if ( ! \is_wp_error( $doc ) ) {
			$doc = self::validate_document( $url, $doc );
		}
		if ( \is_wp_error( $doc ) ) {
			if ( $row && (string) $row['metadata_url'] === $url && $fetched > 0 && ( time() - $fetched ) < self::STALE_OK_SECONDS ) {
				return $id; // A recent copy stands in for a failed re-read.
			}
			return $doc;
		}

		$data = array(
			'client_name'         => substr( $doc['client_name'] . ' (' . $host . ')', 0, 255 ),
			'client_type'         => 'public',
			'redirect_uris'       => \wp_json_encode( $doc['redirect_uris'] ),
			'allowed_scopes'      => \wp_json_encode( Mcp_Metadata::scopes() ),
			'metadata_url'        => $url,
			'metadata_fetched_at' => gmdate( 'Y-m-d H:i:s' ),
		);
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- OAuth client registry, plugin table.
		if ( $row ) {
			$wpdb->update( $table, $data, array( 'id' => (int) $row['id'] ) );
		} else {
			$wpdb->insert( $table, array( 'client_id' => $id ) + $data );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $id;
	}

	/**
	 * Read the document with the SSRF-safe fetcher (SEC-16 / SEC-16b): private / reserved
	 * addresses refused, no redirect, 5 s, at most 64 KiB.
	 *
	 * @param string $url CIMD URL.
	 * @return array|\WP_Error Decoded JSON object.
	 */
	public static function fetch( $url ) {
		$response = \wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 5,
				'redirection'         => 0,
				'reject_unsafe_urls'  => true,
				'limit_response_size' => self::MAX_BYTES,
				'headers'             => array( 'Accept' => 'application/json' ),
				'user-agent'          => 'GoldnatAIConnect/' . ( defined( 'GOLDTWMCP_VERSION' ) ? GOLDTWMCP_VERSION : '1' ) . ' (client metadata)',
			)
		);
		if ( \is_wp_error( $response ) ) {
			return new \WP_Error( 'invalid_client', 'The app\'s client metadata document could not be read.' );
		}
		$code = (int) \wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return new \WP_Error( 'invalid_client', 'The app\'s client metadata document answered HTTP ' . $code . '.' );
		}
		$body = (string) \wp_remote_retrieve_body( $response );
		if ( strlen( $body ) >= self::MAX_BYTES ) {
			return new \WP_Error( 'invalid_client', 'The app\'s client metadata document is too large.' );
		}
		$doc = json_decode( $body, true );
		if ( ! is_array( $doc ) || array_values( $doc ) === $doc ) {
			return new \WP_Error( 'invalid_client', 'The app\'s client metadata document is not a JSON object.' );
		}
		return $doc;
	}

	/**
	 * Validate a document; returns the parts we keep.
	 *
	 * @param string $url CIMD URL.
	 * @param array  $doc Decoded document.
	 * @return array{client_name: string, redirect_uris: string[]}|\WP_Error
	 */
	public static function validate_document( $url, array $doc ) {
		if ( ! isset( $doc['client_id'] ) || ! is_string( $doc['client_id'] ) || $doc['client_id'] !== $url ) {
			return new \WP_Error( 'invalid_client', 'The client metadata document does not name itself (client_id differs from its URL).' );
		}
		$name = isset( $doc['client_name'] ) && is_string( $doc['client_name'] ) ? trim( \wp_strip_all_tags( $doc['client_name'] ) ) : '';
		$name = trim( preg_replace( '/\s+/u', ' ', $name ) );
		if ( '' === $name ) {
			return new \WP_Error( 'invalid_client', 'The client metadata document has no client_name.' );
		}
		if ( function_exists( 'mb_substr' ) ) {
			$name = mb_substr( $name, 0, 100 );
		} else {
			$name = substr( $name, 0, 100 );
		}
		if ( empty( $doc['redirect_uris'] ) || ! is_array( $doc['redirect_uris'] ) ) {
			return new \WP_Error( 'invalid_client', 'The client metadata document lists no redirect_uris.' );
		}
		$uris = array();
		foreach ( $doc['redirect_uris'] as $uri ) {
			if ( ! is_string( $uri ) || ! self::redirect_uri_acceptable( $uri ) ) {
				return new \WP_Error( 'invalid_client', 'The client metadata document lists an unacceptable redirect URI.' );
			}
			$uris[] = $uri;
		}
		if ( count( $uris ) > 20 ) {
			return new \WP_Error( 'invalid_client', 'The client metadata document lists too many redirect URIs.' );
		}
		$method = $doc['token_endpoint_auth_method'] ?? 'none';
		if ( 'none' !== $method ) {
			return new \WP_Error( 'invalid_client', 'Only public clients (token_endpoint_auth_method "none") are supported.' );
		}
		if ( isset( $doc['grant_types'] ) && ( ! is_array( $doc['grant_types'] ) || ! in_array( 'authorization_code', $doc['grant_types'], true ) ) ) {
			return new \WP_Error( 'invalid_client', 'The client metadata document does not use the authorization_code grant.' );
		}
		return array(
			'client_name'   => $name,
			'redirect_uris' => array_values( array_unique( $uris ) ),
		);
	}

	/**
	 * A redirect URI a document may list: https, or http on a loopback host; no fragment.
	 *
	 * @param string $uri URI.
	 * @return bool
	 */
	public static function redirect_uri_acceptable( $uri ) {
		$p = \wp_parse_url( (string) $uri );
		if ( ! is_array( $p ) || empty( $p['scheme'] ) || empty( $p['host'] ) || isset( $p['fragment'] ) || isset( $p['user'] ) ) {
			return false;
		}
		$scheme = strtolower( $p['scheme'] );
		if ( 'https' === $scheme ) {
			return true;
		}
		return 'http' === $scheme && self::is_loopback_host( $p['host'] );
	}

	/**
	 * Loopback host (RFC 8252 §7.3; "localhost" as Claude Code uses it).
	 *
	 * @param string $host Host.
	 * @return bool
	 */
	public static function is_loopback_host( $host ) {
		return in_array( strtolower( trim( (string) $host, '[]' ) ), array( '127.0.0.1', '::1', 'localhost' ), true );
	}

	/**
	 * Servio §5.7.1 / RFC 8252 §7.3: a registered http loopback URI matches a requested one that
	 * differs ONLY in the port. Scheme, host, path and query must be identical. Never for other hosts.
	 *
	 * @param string $registered Registered URI.
	 * @param string $requested  URI of the request.
	 * @return bool
	 */
	public static function loopback_match( $registered, $requested ) {
		$a = \wp_parse_url( (string) $registered );
		$b = \wp_parse_url( (string) $requested );
		if ( ! is_array( $a ) || ! is_array( $b ) ) {
			return false;
		}
		if ( 'http' !== ( $a['scheme'] ?? '' ) || 'http' !== ( $b['scheme'] ?? '' ) ) {
			return false;
		}
		if ( ! self::is_loopback_host( $a['host'] ?? '' ) || ( $a['host'] ?? '' ) !== ( $b['host'] ?? '' ) ) {
			return false;
		}
		if ( isset( $a['user'] ) || isset( $b['user'] ) || isset( $a['fragment'] ) || isset( $b['fragment'] ) ) {
			return false;
		}
		return ( $a['path'] ?? '' ) === ( $b['path'] ?? '' ) && ( $a['query'] ?? '' ) === ( $b['query'] ?? '' );
	}

	/**
	 * Display details for the consent screen: name, publisher host, return host, loopback-only flag.
	 *
	 * @param object|array $client       Client row.
	 * @param string       $redirect_uri Redirect URI of this request.
	 * @return array{is_cimd: bool, publisher: string, return_host: string, loopback: bool}
	 */
	public static function consent_details( $client, $redirect_uri ) {
		$client = (array) $client;
		$url    = (string) ( $client['metadata_url'] ?? '' );
		$host   = (string) \wp_parse_url( (string) $redirect_uri, PHP_URL_HOST );
		return array(
			'is_cimd'     => 0 === strpos( (string) ( $client['client_id'] ?? '' ), self::PREFIX ) && '' !== $url,
			'publisher'   => '' !== $url ? (string) \wp_parse_url( $url, PHP_URL_HOST ) : '',
			'return_host' => $host,
			'loopback'    => self::is_loopback_host( $host ),
		);
	}
}
