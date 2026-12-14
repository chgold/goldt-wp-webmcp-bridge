<?php
/**
 * Native MCP endpoint — URLs, OAuth discovery documents and settings (servio-mcp-v1).
 *
 * @package GoldtWebMCP
 * @since   1.4.0
 */

namespace GoldtWebMCP\MCP;

use GoldtWebMCP\OAuth\Scopes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Where the MCP endpoint lives and what it tells clients about authorization.
 *
 * - Protected Resource Metadata (RFC 9728): {home}/.well-known/oauth-protected-resource
 * - Authorization Server Metadata (RFC 8414, OIDC-compatible shape):
 *   {home}/.well-known/oauth-authorization-server and (sub-folder installs) {home}/.well-known/openid-configuration
 *
 * Spec: /workspace/.specs/NATIVE-MCP-ENDPOINT-SPEC.md §2, §4.
 */
class Mcp_Metadata {

	/** Option: the remote MCP endpoint is on ('1', default) or off ('0'). */
	const OPT_ENABLED = 'goldtwmcp_mcp_enabled';

	/** Option: apps may identify with a Client ID Metadata Document ('1', default). */
	const OPT_CIMD = 'goldtwmcp_mcp_cimd_enabled';

	/** Option: CIMD hosts allowed (one per line; empty = any https host). */
	const OPT_CIMD_HOSTS = 'goldtwmcp_mcp_cimd_hosts';

	/** Option: extra browser origins allowed to call the endpoint (one per line). */
	const OPT_ORIGINS = 'goldtwmcp_mcp_allowed_origins';

	/** Query-var values handled by GoldtWebMCP_Plugin::handle_aiconnect_api(). */
	const EP_MCP  = 'mcp';
	const EP_PRM  = 'oauth-protected-resource';
	const EP_ASM  = 'oauth-authorization-server';
	const EP_JWKS = 'jwks';

	/**
	 * Is the remote MCP endpoint switched on?
	 *
	 * @return bool
	 */
	public static function enabled() {
		/**
		 * Filter: switch the native MCP endpoint on / off (overrides the admin option).
		 *
		 * @param bool $enabled Option value.
		 */
		return (bool) \apply_filters( 'goldtwmcp_mcp_enabled', '0' !== (string) \get_option( self::OPT_ENABLED, '1' ) );
	}

	/**
	 * May apps identify with a Client ID Metadata Document?
	 *
	 * @return bool
	 */
	public static function cimd_enabled() {
		return self::enabled() && (bool) \apply_filters( 'goldtwmcp_mcp_cimd_enabled', '0' !== (string) \get_option( self::OPT_CIMD, '1' ) );
	}

	/**
	 * Lines of a textarea option, trimmed, empty lines dropped, lower case.
	 *
	 * @param string $option Option name.
	 * @return string[]
	 */
	public static function option_lines( $option ) {
		$raw = (string) \get_option( $option, '' );
		$out = array();
		foreach ( preg_split( '/[\r\n,]+/', $raw ) as $line ) {
			$line = strtolower( trim( (string) $line ) );
			if ( '' !== $line ) {
				$out[] = $line;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Pretty permalinks on? (The /api/… and /.well-known/… paths need them.)
	 *
	 * @return bool
	 */
	private static function pretty() {
		return '' !== (string) \get_option( 'permalink_structure', '' );
	}

	/**
	 * URL of one of our endpoints: the pretty path, or ?aiconnect_endpoint= without pretty permalinks.
	 *
	 * @param string $pretty_path Path below home ('/api/aiconnect-mcp').
	 * @param string $endpoint    Query-var value.
	 * @return string
	 */
	private static function url( $pretty_path, $endpoint ) {
		if ( self::pretty() ) {
			return \home_url( $pretty_path );
		}
		return \add_query_arg( 'aiconnect_endpoint', $endpoint, \home_url( '/' ) );
	}

	/**
	 * The MCP endpoint — the one URL the user pastes into Claude / ChatGPT.
	 *
	 * @return string
	 */
	public static function endpoint_url() {
		return self::url( '/api/aiconnect-mcp', self::EP_MCP );
	}

	/**
	 * Protected Resource Metadata URL (sent in WWW-Authenticate resource_metadata).
	 *
	 * RFC 9728 path-insertion form for the resource {home}/api/aiconnect-mcp. Not the bare
	 * {home}/.well-known/oauth-protected-resource: other plugins claim that root path for their
	 * own MCP server (Rank Math / WP Rocket ship wp-media/mcp-oauth, switched on whenever the
	 * WordPress Abilities API exists) and their rewrite rule shadows ours.
	 *
	 * @return string
	 */
	public static function prm_url() {
		return self::url( '/.well-known/oauth-protected-resource/api/aiconnect-mcp', self::EP_PRM );
	}

	/**
	 * Issuer identifier of the authorization server: {home}/api/aiconnect-oauth (same shape as
	 * the XenForo core). An issuer with its own path keeps every discovery URL of this server
	 * ({home}/.well-known/oauth-authorization-server/api/aiconnect-oauth,
	 * {issuer}/.well-known/openid-configuration) apart from another OAuth server on the same site
	 * that uses the bare home URL as its issuer. Without pretty permalinks no /.well-known path
	 * is reachable, so the issuer is then the home URL itself (no query string allowed in an issuer).
	 *
	 * @return string
	 */
	public static function issuer() {
		if ( self::pretty() ) {
			return \untrailingslashit( \home_url( '/api/aiconnect-oauth' ) );
		}
		return \untrailingslashit( \home_url() );
	}

	/**
	 * Authorization endpoint.
	 *
	 * @return string
	 */
	public static function authorization_endpoint() {
		return \add_query_arg( 'goldtwmcp_oauth_authorize', '1', \home_url( '/' ) );
	}

	/**
	 * Token endpoint (RFC 6749 errors, form or JSON body).
	 *
	 * @return string
	 */
	public static function token_endpoint() {
		return self::url( '/api/aiconnect-oauth', 'oauth' );
	}

	/**
	 * Scopes this server knows, in a fixed order.
	 *
	 * @return string[]
	 */
	public static function scopes() {
		return array_keys( Scopes::get_all_scopes() );
	}

	/**
	 * RFC 9728 Protected Resource Metadata.
	 *
	 * @return array
	 */
	public static function protected_resource() {
		return array(
			'resource'                 => self::endpoint_url(),
			'authorization_servers'    => array( self::issuer() ),
			'scopes_supported'         => self::scopes(),
			'bearer_methods_supported' => array( 'header' ),
			'resource_name'            => 'Goldnat AI Connect — ' . \wp_strip_all_tags( (string) \get_bloginfo( 'name' ) ),
			'resource_documentation'   => 'https://plugins.goldnat.ai/wordpress/guide',
		);
	}

	/**
	 * RFC 8414 Authorization Server Metadata (+ the fields an OIDC-discovery parser requires).
	 *
	 * @return array
	 */
	public static function authorization_server() {
		return array(
			'issuer'                                     => self::issuer(),
			'authorization_endpoint'                     => self::authorization_endpoint(),
			'token_endpoint'                             => self::token_endpoint(),
			'revocation_endpoint'                        => \rest_url( 'goldt-webmcp-bridge/v1/oauth/revoke' ),
			'response_types_supported'                   => array( 'code' ),
			'response_modes_supported'                   => array( 'query' ),
			'grant_types_supported'                      => array( 'authorization_code', 'refresh_token' ),
			'code_challenge_methods_supported'           => array( 'S256' ),
			'token_endpoint_auth_methods_supported'      => array( 'none', 'client_secret_basic', 'client_secret_post' ),
			'revocation_endpoint_auth_methods_supported' => array( 'none' ),
			'scopes_supported'                           => self::scopes(),
			'client_id_metadata_document_supported'      => self::cimd_enabled(),
			'authorization_response_iss_parameter_supported' => true,
			'service_documentation'                      => 'https://plugins.goldnat.ai/wordpress/guide',
			// OIDC discovery parsers require these three; no ID token is ever issued ("openid" is not a scope).
			'jwks_uri'                                   => self::url( '/api/aiconnect-jwks', self::EP_JWKS ),
			'subject_types_supported'                    => array( 'public' ),
			'id_token_signing_alg_values_supported'      => array( 'RS256' ),
		);
	}

	/**
	 * Is $value (RFC 8707 resource) one of this site's resources: the MCP endpoint or the site base URL?
	 * Scheme and host compare case-insensitively, one trailing slash is ignored. Empty = not sent = OK.
	 *
	 * @param string $value  Value of the resource parameter.
	 * @return bool
	 */
	public static function resource_allowed( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return true;
		}
		$norm  = static function ( $u ) {
			$p = \wp_parse_url( (string) $u );
			if ( ! is_array( $p ) || empty( $p['scheme'] ) || empty( $p['host'] ) || isset( $p['fragment'] ) ) {
				return null;
			}
			$port = isset( $p['port'] ) ? ':' . (int) $p['port'] : '';
			$path = isset( $p['path'] ) ? rtrim( (string) $p['path'], '/' ) : '';
			$qs   = isset( $p['query'] ) ? '?' . $p['query'] : '';
			return strtolower( $p['scheme'] ) . '://' . strtolower( $p['host'] ) . $port . $path . $qs;
		};
		$given = $norm( $value );
		if ( null === $given ) {
			return false;
		}
		foreach ( array( self::endpoint_url(), \home_url( '/' ), self::issuer() ) as $ours ) {
			if ( $norm( $ours ) === $given ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The site's own origin (scheme://host[:port]).
	 *
	 * @return string
	 */
	public static function site_origin() {
		$p = \wp_parse_url( \home_url() );
		return strtolower( ( $p['scheme'] ?? 'https' ) . '://' . ( $p['host'] ?? '' ) ) . ( isset( $p['port'] ) ? ':' . (int) $p['port'] : '' );
	}

	/**
	 * May a browser page from $origin call the endpoint (DNS-rebinding guard)?
	 *
	 * @param string $origin Origin header value.
	 * @return bool
	 */
	public static function origin_allowed( $origin ) {
		$origin = strtolower( rtrim( trim( (string) $origin ), '/' ) );
		if ( '' === $origin ) {
			return true;
		}
		$allowed   = self::option_lines( self::OPT_ORIGINS );
		$allowed[] = self::site_origin();
		/**
		 * Filter: browser origins allowed to call the MCP endpoint (the site's own origin is always allowed).
		 *
		 * @param string[] $allowed Lower-case origins.
		 */
		$allowed = (array) \apply_filters( 'goldtwmcp_mcp_allowed_origins', $allowed );
		return in_array( $origin, array_map( 'strtolower', $allowed ), true );
	}

	/**
	 * Rewrite rules of the MCP endpoint and the discovery documents (init + activation).
	 *
	 * @return void
	 */
	public static function add_rewrite_rules() {
		\add_rewrite_rule( '^api/aiconnect-mcp/?$', 'index.php?aiconnect_endpoint=' . self::EP_MCP, 'top' );
		\add_rewrite_rule( '^api/aiconnect-jwks/?$', 'index.php?aiconnect_endpoint=' . self::EP_JWKS, 'top' );
		\add_rewrite_rule( '^\.well-known/oauth-protected-resource(/.*)?$', 'index.php?aiconnect_endpoint=' . self::EP_PRM, 'top' );
		\add_rewrite_rule( '^\.well-known/oauth-authorization-server(/.*)?$', 'index.php?aiconnect_endpoint=' . self::EP_ASM, 'top' );
		// OIDC "path appending" form of the issuer {home}/api/aiconnect-oauth — inside the site even
		// for a sub-folder install, and never shared with another plugin.
		\add_rewrite_rule( '^api/aiconnect-oauth/\.well-known/(openid-configuration|oauth-authorization-server)/?$', 'index.php?aiconnect_endpoint=' . self::EP_ASM, 'top' );
		// OIDC "path appending" discovery is what finds a sub-folder install ({home}/.well-known/openid-configuration);
		// a site at the domain root is found at /.well-known/oauth-authorization-server and keeps its
		// openid-configuration path free for an OpenID Connect provider plugin.
		$path = (string) \wp_parse_url( \home_url(), PHP_URL_PATH );
		if ( '' !== trim( $path, '/' ) && \apply_filters( 'goldtwmcp_mcp_serve_openid_configuration', true ) ) {
			\add_rewrite_rule( '^\.well-known/openid-configuration/?$', 'index.php?aiconnect_endpoint=' . self::EP_ASM, 'top' );
		}
	}

	/**
	 * After the rules were added on init: flush once when the stored rules lack the MCP rule
	 * (first run of this code on a site whose version number did not change, e.g. DEV).
	 *
	 * @return void
	 */
	public static function maybe_flush_rules() {
		$rules = \get_option( 'rewrite_rules' );
		if ( is_array( $rules ) && ( ! isset( $rules['^api/aiconnect-mcp/?$'] ) || ! isset( $rules['^api/aiconnect-oauth/\.well-known/(openid-configuration|oauth-authorization-server)/?$'] ) ) ) {
			\flush_rewrite_rules( false );
		}
	}

	/**
	 * Serve one of the public discovery documents and exit-ready (caller exits).
	 *
	 * @param string $which EP_PRM | EP_ASM | EP_JWKS.
	 * @return void
	 */
	public static function serve( $which ) {
		if ( ! self::enabled() ) {
			\status_header( 404 );
			echo \wp_json_encode( array( 'error' => 'not_found' ) );
			return;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( \sanitize_text_field( \wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			\status_header( 405 );
			header( 'Allow: GET' );
			echo \wp_json_encode( array( 'error' => 'method_not_allowed' ) );
			return;
		}
		switch ( $which ) {
			case self::EP_PRM:
				$doc = self::protected_resource();
				break;
			case self::EP_ASM:
				$doc = self::authorization_server();
				break;
			default:
				$doc = array( 'keys' => array() );
		}
		\status_header( 200 );
		header( 'Cache-Control: public, max-age=300' );
		echo \wp_json_encode( $doc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}
}
