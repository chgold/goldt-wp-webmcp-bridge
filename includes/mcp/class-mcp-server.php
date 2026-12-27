<?php
/**
 * Native remote MCP endpoint (servio-mcp-v1) — Streamable HTTP, JSON responses, stateless.
 *
 * @package GoldtWebMCP
 * @since   1.4.0
 */

namespace GoldtWebMCP\MCP;

use GoldtWebMCP\Core\Audit_Log;
use GoldtWebMCP\Core\Confirmation;
use GoldtWebMCP\Core\Undo_Registry;
use GoldtWebMCP\OAuth\OAuth_Server;
use GoldtWebMCP\OAuth\Scopes;
use GoldtWebMCP\OAuth\Token_Registry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * {home}/api/aiconnect-mcp — the URL a user pastes into Claude, ChatGPT or any MCP client.
 *
 * - Dual-era: MCP 2026-07-28 (stateless, per-request _meta, server/discover, MRTR) and the
 *   legacy initialize handshake (2025-11-25, 2025-06-18, 2025-03-26). No sessions, no SSE.
 * - Auth: the plugin's own OAuth 2.0 + PKCE server (Bearer only), discovered through
 *   RFC 9728 / RFC 8414 metadata (Mcp_Metadata).
 * - tools/call goes through Tools_Endpoint::dispatch() — the same path as the Servio REST
 *   tool endpoint (scope, capability ceiling, confirmation gate, grants, audit, the tool's own
 *   checks). Nothing here decides permissions on its own.
 * - A tool that needs the user's confirmation never runs from MCP: the 202 envelope becomes a
 *   tool result (or an MRTR URL elicitation to the site's confirm page); the retry only asks
 *   the gate for the status.
 *
 * Spec: /workspace/.specs/NATIVE-MCP-ENDPOINT-SPEC.md.
 */
class Mcp_Server {

	/** Current MCP revision (stateless). */
	const MODERN_VERSION = '2026-07-28';

	/** Legacy (initialize-based) revisions served. Newest first. */
	const LEGACY_VERSIONS = array( '2025-11-25', '2025-06-18', '2025-03-26' );

	/** Largest request body accepted. */
	const MAX_BODY = 1048576;

	/** _meta keys. */
	const META_VERSION      = 'io.modelcontextprotocol/protocolVersion';
	const META_CLIENT_CAPS  = 'io.modelcontextprotocol/clientCapabilities';
	const META_SERVER_INFO  = 'io.modelcontextprotocol/serverInfo';
	const META_AUDIT_ID     = 'ai.goldnat/auditId';
	const ELICIT_KEY        = 'goldnat_confirm';
	const STATE_HMAC_PREFIX = 'servio-mcp-state:';

	/**
	 * The REST tool endpoint (owner of the modules and of dispatch()).
	 *
	 * @var \GoldtWebMCP\API\Tools_Endpoint
	 */
	private $tools;

	/**
	 * Published tool list (Capability-Aware Manifest v1). Null = every registered tool.
	 *
	 * @var \GoldtWebMCP\Core\Manifest|null
	 */
	private $manifest;

	/**
	 * Validated token of this request: user_id, client_id, scopes.
	 *
	 * @var array|null
	 */
	private $token = null;

	/**
	 * Constructor.
	 *
	 * @param \GoldtWebMCP\API\Tools_Endpoint $tools    Tools endpoint.
	 * @param \GoldtWebMCP\Core\Manifest|null $manifest Published tool list (same filter as the
	 *                                                  manifest and the Abilities bridge).
	 */
	public function __construct( $tools, $manifest = null ) {
		$this->tools    = $tools;
		$this->manifest = $manifest;
	}

	/**
	 * The tools this server offers: the registry entries of the tools the manifest
	 * publishes. Tools left out of the manifest (missing optional dependency) are not
	 * listed; a direct tools/call still gets the endpoint's 424.
	 *
	 * @return array<string,array> Full tool name => get_all_tools() entry.
	 */
	public function published_tools() {
		$all = $this->tools->get_all_tools();
		return $this->manifest ? $this->manifest->published( $all ) : $all;
	}

	// ------------------------------------------------------------------ HTTP.

	/**
	 * Serve the current HTTP request (template_redirect). The caller exits afterwards.
	 *
	 * @return void
	 */
	public function serve() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( \sanitize_text_field( \wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		$body   = '';
		if ( 'POST' === $method ) {
			$body = (string) file_get_contents( 'php://input', false, null, 0, self::MAX_BODY + 1 );
		}
		$res = $this->handle(
			array(
				'method'  => $method,
				'headers' => self::request_headers(),
				'body'    => $body,
			)
		);
		self::emit( $res );
	}

	/**
	 * Request headers, lower-case names.
	 *
	 * @return array<string,string>
	 */
	private static function request_headers() {
		$out = array();
		foreach ( $_SERVER as $key => $value ) {
			if ( ! is_string( $value ) ) {
				continue;
			}
			if ( 0 === strpos( $key, 'HTTP_' ) ) {
				$out[ strtolower( str_replace( '_', '-', substr( $key, 5 ) ) ) ] = (string) \wp_unslash( $value );
			}
		}
		if ( ! isset( $out['authorization'] ) && isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
			$out['authorization'] = (string) \wp_unslash( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared / validated as a token, never output.
		}
		if ( ! isset( $out['content-type'] ) && isset( $_SERVER['CONTENT_TYPE'] ) ) {
			$out['content-type'] = (string) \wp_unslash( $_SERVER['CONTENT_TYPE'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only inspected.
		}
		return $out;
	}

	/**
	 * Send a handle() answer.
	 *
	 * @param array $res {status, headers, body}.
	 * @return void
	 */
	private static function emit( array $res ) {
		foreach ( (array) $res['headers'] as $name => $value ) {
			header( $name . ': ' . preg_replace( '/[\r\n]+/', ' ', (string) $value ) );
		}
		// After the headers: PHP turns any response carrying WWW-Authenticate into a 401, which
		// would hide the 403 insufficient_scope step-up.
		\status_header( (int) $res['status'] );
		if ( null !== $res['body'] ) {
			header( 'Content-Type: application/json; charset=utf-8' );
			echo $res['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON document built with wp_json_encode().
		}
	}

	/**
	 * Handle one HTTP request to the endpoint.
	 *
	 * @param array $req {method, headers (lower-case names), body}.
	 * @return array{status: int, headers: array<string,string>, body: string|null}
	 */
	public function handle( array $req ) {
		$method  = strtoupper( (string) $req['method'] );
		$headers = (array) $req['headers'];
		$origin  = isset( $headers['origin'] ) ? (string) $headers['origin'] : '';
		$cors    = array();
		if ( '' !== $origin && Mcp_Metadata::origin_allowed( $origin ) ) {
			$cors = array(
				'Access-Control-Allow-Origin'   => rtrim( $origin, '/' ),
				'Vary'                          => 'Origin',
				'Access-Control-Expose-Headers' => 'WWW-Authenticate, X-Servio-Audit-Id, Retry-After',
			);
		}

		// 1. Method.
		if ( 'OPTIONS' === $method ) {
			if ( '' !== $origin && empty( $cors ) ) {
				return self::http( 403, array(), null );
			}
			return self::http(
				204,
				$cors + array(
					'Access-Control-Allow-Methods' => 'POST, OPTIONS',
					'Access-Control-Allow-Headers' => 'Authorization, Content-Type, Accept, MCP-Protocol-Version, Mcp-Method, Mcp-Name',
					'Access-Control-Max-Age'       => '600',
				),
				null
			);
		}
		if ( 'POST' !== $method ) {
			return self::http( 405, $cors + array( 'Allow' => 'POST' ), self::rpc_error( null, -32000, 'Method not allowed: this MCP endpoint accepts POST only (no SSE stream).' ) );
		}

		// 2. Origin (DNS-rebinding guard).
		if ( '' !== $origin && empty( $cors ) ) {
			return self::http( 403, array(), self::rpc_error( null, -32000, 'Origin not allowed.' ) );
		}

		// 3. Switched off by the admin.
		if ( ! Mcp_Metadata::enabled() ) {
			return self::http( 404, $cors, self::rpc_error( null, -32601, 'The MCP endpoint is switched off on this site.' ) );
		}

		// Parse first (only to echo the request id in an auth error; nothing runs before auth).
		$body = (string) $req['body'];
		$msg  = null;
		if ( strlen( $body ) <= self::MAX_BODY ) {
			$msg = json_decode( $body, true );
		}
		$id = ( is_array( $msg ) && array_key_exists( 'id', $msg ) && ( is_string( $msg['id'] ) || is_int( $msg['id'] ) ) ) ? $msg['id'] : null;

		// 4. Auth: Bearer header only.
		$auth = $this->authenticate( $headers );
		if ( true !== $auth ) {
			return self::http( 401, $cors + array( 'WWW-Authenticate' => $auth ), self::rpc_error( $id, -32000, 'Authorization required: connect with OAuth (see WWW-Authenticate resource_metadata).' ) );
		}
		$blocked = (array) \get_option( 'goldtwmcp_blacklisted_users', array() );
		if ( in_array( (int) \get_current_user_id(), array_map( 'intval', $blocked ), true ) ) {
			return self::http( 403, $cors, self::rpc_error( $id, -32000, 'Your access to Goldnat AI Connect has been revoked.' ) );
		}

		// 5. Body.
		if ( strlen( $body ) > self::MAX_BODY ) {
			return self::http( 413, $cors, self::rpc_error( null, -32600, 'Request body too large.' ) );
		}
		if ( ! is_array( $msg ) ) {
			return self::http( 400, $cors, self::rpc_error( null, -32700, 'Parse error.' ) );
		}
		if ( ! empty( $msg ) && array_values( $msg ) === $msg ) {
			return self::http( 400, $cors, self::rpc_error( null, -32600, 'Batch requests are not supported.' ) );
		}

		// 6. Client responses and notifications: accepted, nothing to answer.
		if ( ! isset( $msg['method'] ) ) {
			if ( null !== $id && ( array_key_exists( 'result', $msg ) || array_key_exists( 'error', $msg ) ) ) {
				return self::http( 202, $cors, null );
			}
			return self::http( 400, $cors, self::rpc_error( $id, -32600, 'Invalid request.' ) );
		}
		if ( ! is_string( $msg['method'] ) || ( isset( $msg['jsonrpc'] ) && '2.0' !== $msg['jsonrpc'] ) ) {
			return self::http( 400, $cors, self::rpc_error( $id, -32600, 'Invalid request.' ) );
		}
		if ( ! array_key_exists( 'id', $msg ) ) {
			return self::http( 202, $cors, null );
		}
		if ( null === $id ) {
			return self::http( 400, $cors, self::rpc_error( null, -32600, 'Invalid request id.' ) );
		}

		$rpc_method = $msg['method'];
		$params     = ( isset( $msg['params'] ) && is_array( $msg['params'] ) ) ? $msg['params'] : array();
		$meta       = ( isset( $params['_meta'] ) && is_array( $params['_meta'] ) ) ? $params['_meta'] : array();
		$h_version  = trim( (string) ( $headers['mcp-protocol-version'] ?? '' ) );
		$modern     = isset( $meta[ self::META_VERSION ] ) && 'initialize' !== $rpc_method;

		// 7. Era.
		if ( $modern ) {
			$m_version = (string) $meta[ self::META_VERSION ];
			if ( '' === $h_version ) {
				return self::http( 400, $cors, self::rpc_error( $id, -32020, 'Header mismatch: the MCP-Protocol-Version header is required.' ) );
			}
			if ( $h_version !== $m_version ) {
				return self::http( 400, $cors, self::rpc_error( $id, -32020, 'Header mismatch: MCP-Protocol-Version header does not match _meta protocolVersion.' ) );
			}
			if ( self::MODERN_VERSION !== $m_version ) {
				return self::http( 400, $cors, self::unsupported_version( $id, $m_version ) );
			}
			$h_method = (string) ( $headers['mcp-method'] ?? '' );
			if ( $h_method !== $rpc_method ) {
				return self::http( 400, $cors, self::rpc_error( $id, -32020, '' === $h_method ? 'Header mismatch: the Mcp-Method header is required.' : 'Header mismatch: Mcp-Method header does not match the body method.' ) );
			}
			if ( 'tools/call' === $rpc_method ) {
				$h_name = self::decode_header_value( (string) ( $headers['mcp-name'] ?? '' ) );
				if ( null === $h_name || ! isset( $params['name'] ) || $h_name !== (string) $params['name'] ) {
					return self::http( 400, $cors, self::rpc_error( $id, -32020, 'Header mismatch: Mcp-Name header is missing or does not match params.name.' ) );
				}
			}
			$version = self::MODERN_VERSION;
		} else {
			if ( '' !== $h_version && ! in_array( $h_version, self::LEGACY_VERSIONS, true ) && 'initialize' !== $rpc_method ) {
				return self::http( 400, $cors, self::unsupported_version( $id, $h_version ) );
			}
			$version = '' !== $h_version && in_array( $h_version, self::LEGACY_VERSIONS, true ) ? $h_version : '2025-03-26';
		}

		$caps = ( isset( $meta[ self::META_CLIENT_CAPS ] ) && is_array( $meta[ self::META_CLIENT_CAPS ] ) ) ? $meta[ self::META_CLIENT_CAPS ] : array();

		switch ( $rpc_method ) {
			case 'initialize':
				$requested = isset( $params['protocolVersion'] ) ? (string) $params['protocolVersion'] : '';
				$result    = array(
					'protocolVersion' => in_array( $requested, self::LEGACY_VERSIONS, true ) ? $requested : self::LEGACY_VERSIONS[0],
					'capabilities'    => $this->capabilities(),
					'serverInfo'      => $this->server_info(),
					'instructions'    => $this->instructions(),
				);
				return self::http( 200, $cors, self::rpc_result( $id, $result ) );
			case 'server/discover':
				$result = array(
					'supportedVersions' => array_merge( array( self::MODERN_VERSION ), self::LEGACY_VERSIONS ),
					'capabilities'      => $this->capabilities(),
					'instructions'      => $this->instructions(),
					'ttlMs'             => 300000,
					'cacheScope'        => 'private',
				);
				return self::http( 200, $cors, self::rpc_result( $id, $this->finish( $result, $modern ) ) );
			case 'ping':
				return self::http( 200, $cors, self::rpc_result( $id, $this->finish( array(), $modern ) ) );
			case 'tools/list':
				$result = array( 'tools' => $this->list_tools() );
				if ( $modern ) {
					$result['ttlMs']      = 60000;
					$result['cacheScope'] = 'private';
				}
				return self::http( 200, $cors, self::rpc_result( $id, $this->finish( $result, $modern ) ) );
			case 'tools/call':
				return $this->call_tool( $id, $params, $modern, $caps, $cors, $body );
		}
		return self::http( $modern ? 404 : 200, $cors, self::rpc_error( $id, -32601, 'Method not found: ' . $rpc_method ) );
	}

	// ----------------------------------------------------------------- auth.

	/**
	 * Validate the Bearer token and make its user the current WordPress user.
	 *
	 * @param array $headers Lower-case request headers.
	 * @return true|string True, or the WWW-Authenticate value of the 401.
	 */
	private function authenticate( array $headers ) {
		$challenge = 'Bearer resource_metadata="' . Mcp_Metadata::prm_url() . '", scope="' . implode( ' ', Mcp_Metadata::scopes() ) . '"';
		$header    = trim( (string) ( $headers['authorization'] ?? '' ) );
		if ( 0 !== stripos( $header, 'Bearer ' ) ) {
			return $challenge;
		}
		$token = trim( substr( $header, 7 ) );
		$data  = '' !== $token ? ( new OAuth_Server() )->validate_token( $token ) : new \WP_Error( 'invalid_token', 'empty' );
		if ( \is_wp_error( $data ) ) {
			return $challenge . ', error="invalid_token", error_description="The access token is invalid, expired or revoked"';
		}
		\wp_set_current_user( (int) $data['user_id'] );
		$this->token = array(
			'user_id'   => (int) $data['user_id'],
			'client_id' => (string) $data['client_id'],
			'scopes'    => array_values( (array) $data['scopes'] ),
		);
		$ip          = isset( $_SERVER['REMOTE_ADDR'] ) ? \sanitize_text_field( \wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : null;
		$ua          = isset( $headers['user-agent'] ) ? \sanitize_text_field( $headers['user-agent'] ) : null;
		Token_Registry::touch( $token, $ip, $ua );
		return true;
	}

	// ---------------------------------------------------------------- tools.

	/**
	 * The tools/list answer: what this token AND this user may call now, deterministic order.
	 *
	 * @return array
	 */
	public function list_tools() {
		$scopes = (array) ( $this->token['scopes'] ?? array() );
		$uid    = (int) \get_current_user_id();
		$out    = array();
		foreach ( $this->published_tools() as $name => $def ) {
			$scope = (string) ( $def['required_scope'] ?? 'write' );
			if ( ! in_array( $scope, $scopes, true ) || ! Scopes::user_can_use_scope( $scope, $uid ) ) {
				continue;
			}
			$out[ $name ] = self::tool_definition( (string) $name, $def );
		}
		ksort( $out, SORT_STRING );
		return array_values( $out );
	}

	/**
	 * One MCP tool definition from a registry entry.
	 *
	 * @param string $name Full tool name.
	 * @param array  $def  get_all_tools() entry.
	 * @return array
	 */
	public static function tool_definition( $name, array $def ) {
		$scope  = (string) ( $def['required_scope'] ?? 'write' );
		$conf   = isset( $def['confirmation'] ) && is_array( $def['confirmation'] ) ? $def['confirmation'] : null;
		$read   = 'read' === $scope;
		$risk   = $conf ? (string) ( $conf['risk'] ?? 'destructive' ) : '';
		$module = (string) strstr( $name, '.', true );
		$title  = self::title_of( $name );

		$schema = self::input_schema( isset( $def['input_schema'] ) && is_array( $def['input_schema'] ) ? $def['input_schema'] : array(), null !== $conf );

		$annotations = array(
			'title'           => $title,
			'readOnlyHint'    => $read,
			'destructiveHint' => ! $read && ( null !== $conf || in_array( $scope, array( 'delete', 'admin' ), true ) ),
			'openWorldHint'   => 'translation' === strtolower( $module ),
		);
		if ( $read ) {
			$annotations['idempotentHint'] = true;
		}
		$meta = array( 'ai.goldnat/scope' => $scope );
		if ( $conf ) {
			$meta['ai.goldnat/confirmation'] = is_callable( $conf['required'] ?? null ) ? 'conditional' : 'required';
			$meta['ai.goldnat/risk']         = $risk;
		}
		if ( class_exists( Undo_Registry::class ) && Undo_Registry::has( $name ) ) {
			$meta['ai.goldnat/undo'] = 'available';
		}
		return array(
			'name'        => $name,
			'title'       => $title,
			'description' => (string) ( $def['description'] ?? '' ),
			'inputSchema' => $schema,
			'annotations' => $annotations,
			'_meta'       => $meta,
		);
	}

	/**
	 * "{module}.searchPosts" → "Search posts".
	 *
	 * @param string $name Full tool name.
	 * @return string
	 */
	public static function title_of( $name ) {
		$short = false !== strpos( $name, '.' ) ? substr( $name, strpos( $name, '.' ) + 1 ) : $name;
		$words = strtolower( trim( (string) preg_replace( '/(?<=[a-z0-9])(?=[A-Z])|[_\-.]+/', ' ', $short ) ) );
		return ucfirst( $words );
	}

	/**
	 * The tool's JSON Schema as an MCP inputSchema: an object at the root, every empty
	 * "properties" map emitted as {} (PHP would print []), and — for a tool that needs the
	 * user's confirmation — the optional confirmation_id / confirmation_new arguments.
	 *
	 * @param array $schema Tool input_schema.
	 * @param bool  $gated  Tool needs the user's confirmation.
	 * @return array
	 */
	public static function input_schema( array $schema, $gated ) {
		$schema = self::schema_objects( $schema );
		if ( ! isset( $schema['type'] ) ) {
			$schema['type'] = 'object';
		}
		if ( $gated ) {
			$props = ( isset( $schema['properties'] ) && is_array( $schema['properties'] ) ) ? $schema['properties'] : array();
			if ( ! isset( $props['confirmation_id'] ) ) {
				$props['confirmation_id'] = array(
					'type'        => 'string',
					'pattern'     => '^conf_[a-z0-9]{32}$',
					'description' => 'Only after the user says they confirmed on the site: the confirmation_id you got with pending_confirmation. It reports the result; it never runs the action by itself.',
				);
			}
			if ( ! isset( $props['confirmation_new'] ) ) {
				$props['confirmation_new'] = array(
					'type'        => 'boolean',
					'description' => 'true only when the user explicitly asks to do the very same thing again.',
				);
			}
			$schema['properties'] = $props;
		}
		if ( isset( $schema['properties'] ) && is_array( $schema['properties'] ) && empty( $schema['properties'] ) ) {
			$schema['properties'] = new \stdClass();
		}
		return $schema;
	}

	/**
	 * Recursively turn empty schema maps into objects.
	 *
	 * @param mixed $node Schema node.
	 * @return mixed
	 */
	private static function schema_objects( $node ) {
		if ( ! is_array( $node ) ) {
			return $node;
		}
		foreach ( $node as $key => $value ) {
			if ( in_array( $key, array( 'properties', 'patternProperties', '$defs', 'definitions' ), true ) && is_array( $value ) ) {
				if ( empty( $value ) ) {
					$node[ $key ] = new \stdClass();
					continue;
				}
				foreach ( $value as $prop => $sub ) {
					$value[ $prop ] = ( is_array( $sub ) && empty( $sub ) ) ? new \stdClass() : self::schema_objects( $sub );
				}
				$node[ $key ] = $value;
			} elseif ( is_array( $value ) && ! in_array( $key, array( 'required', 'enum', 'type', 'examples', 'default', 'const' ), true ) ) {
				$node[ $key ] = self::schema_objects( $value );
			}
		}
		return $node;
	}

	/**
	 * The tools/call method.
	 *
	 * @param int|string $id     Request id.
	 * @param array      $params Request params.
	 * @param bool       $modern Modern era.
	 * @param array      $caps   Client capabilities (modern).
	 * @param array      $cors   CORS headers.
	 * @param string     $raw    Raw body.
	 * @return array
	 */
	private function call_tool( $id, array $params, $modern, array $caps, array $cors, $raw ) {
		$name = isset( $params['name'] ) && is_string( $params['name'] ) ? $params['name'] : '';
		if ( '' === $name ) {
			return self::http( 200, $cors, self::rpc_error( $id, -32602, 'Missing tool name (params.name).' ) );
		}
		$args = $params['arguments'] ?? array();
		if ( ! is_array( $args ) || ( ! empty( $args ) && array_values( $args ) === $args ) ) {
			return self::http( 200, $cors, self::rpc_error( $id, -32602, 'params.arguments must be an object.' ) );
		}

		$client_id = (string) ( $this->token['client_id'] ?? '' );
		Confirmation::set_context( 'rest', $client_id );

		// Per-user rate limit + blocked user — the same check the REST tool endpoint runs.
		$probe = new \WP_REST_Request( 'POST', '/goldt-webmcp-bridge/v1/tools/' . $name );
		$probe->set_param( 'tool', $name );
		Audit_Log::set_channel( 'mcp' );
		$perm = $this->tools->check_permission( $probe );
		Audit_Log::set_channel( '' );
		if ( \is_wp_error( $perm ) ) {
			$data    = (array) $perm->get_error_data();
			$status  = (int) ( $data['status'] ?? 403 );
			$headers = $cors;
			if ( 429 === $status && isset( $data['retry_after'] ) ) {
				$headers['Retry-After'] = (string) (int) $data['retry_after'];
			}
			return self::http(
				$status,
				$headers,
				self::rpc_error(
					$id,
					-32000,
					$perm->get_error_message(),
					array(
						'code'        => $perm->get_error_code(),
						'retry_after' => $data['retry_after'] ?? null,
						'limit'       => $data['limit'] ?? null,
					)
				)
			);
		}

		// MRTR retry of a confirmation: the state must be ours, this user's, this client's, this call's.
		$retry    = false;
		$decision = '';
		if ( array_key_exists( 'requestState', $params ) ) {
			$conf_id = $this->verify_state( (string) $params['requestState'], $name, $args );
			if ( '' === $conf_id ) {
				return self::http( 200, $cors, self::rpc_error( $id, -32602, 'Invalid or expired requestState.' ) );
			}
			$retry                   = true;
			$args['confirmation_id'] = $conf_id; // Asks the gate for the status: it never executes by itself.
			$answer                  = $params['inputResponses'][ self::ELICIT_KEY ] ?? null;
			$decision                = is_array( $answer ) && isset( $answer['action'] ) ? (string) $answer['action'] : '';
		}

		$out     = $this->tools->dispatch( $name, $args, $raw, 'mcp' );
		$headers = $cors;
		foreach ( (array) $out['headers'] as $h => $v ) {
			if ( 0 === stripos( (string) $h, 'X-Servio-' ) ) {
				$headers[ $h ] = (string) $v;
			}
		}
		$audit_id = (string) ( $out['headers'][ Audit_Log::HEADER_AUDIT_ID ] ?? '' );
		$result   = $out['result'];

		if ( empty( $out['found'] ) ) {
			return self::http( 200, $headers, self::rpc_error( $id, -32602, 'Unknown tool: ' . $name ) );
		}

		if ( \is_wp_error( $result ) ) {
			$required = (string) ( $out['required_scope'] ?? '' );
			if ( 'insufficient_scope' === $result->get_error_code() && '' !== $required && Scopes::user_can_use_scope( $required, (int) \get_current_user_id() ) ) {
				// Step-up: the user may hold this scope — the client re-authorizes with it.
				$headers['WWW-Authenticate'] = 'Bearer error="insufficient_scope", scope="' . $required . '", resource_metadata="' . Mcp_Metadata::prm_url() . '", error_description="This tool needs the ' . $required . ' permission"';
				return self::http( 403, $headers, self::rpc_error( $id, -32000, $result->get_error_message(), array( 'code' => 'insufficient_scope' ) ) );
			}
			return self::http( 200, $headers, self::rpc_result( $id, $this->finish( self::error_result( $result, $audit_id ), $modern ) ) );
		}

		if ( 202 === (int) $out['status'] && is_array( $result ) ) {
			$url_elicitation = $modern && isset( $caps['elicitation'] ) && is_array( $caps['elicitation'] ) && isset( $caps['elicitation']['url'] );
			if ( $url_elicitation && ! ( $retry && in_array( $decision, array( 'decline', 'cancel' ), true ) ) ) {
				return self::http( 200, $headers, self::rpc_result( $id, $this->finish( $this->input_required( $name, $params['arguments'] ?? array(), $result ), $modern ) ) );
			}
			return self::http( 200, $headers, self::rpc_result( $id, $this->finish( self::pending_result( $result, $audit_id, $retry ? $decision : '' ), $modern ) ) );
		}

		return self::http( 200, $headers, self::rpc_result( $id, $this->finish( self::success_result( $result, $audit_id, $modern ), $modern ) ) );
	}

	/**
	 * A successful tool result.
	 *
	 * @param mixed  $result   Tool result.
	 * @param string $audit_id Audit id.
	 * @param bool   $modern   Modern era (structuredContent may be any JSON).
	 * @return array
	 */
	private static function success_result( $result, $audit_id, $modern ) {
		$text = \wp_json_encode( $result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$out  = array(
			'content' => array(
				array(
					'type' => 'text',
					'text' => false === $text ? '' : $text,
				),
			),
			'isError' => false,
		);
		if ( is_array( $result ) && ! empty( $result ) && ( array_values( $result ) !== $result || $modern ) ) {
			$out['structuredContent'] = $result;
		}
		if ( '' !== $audit_id ) {
			$out['_meta'] = array( self::META_AUDIT_ID => $audit_id );
		}
		return $out;
	}

	/**
	 * A tool execution error (isError: true).
	 *
	 * @param \WP_Error $error    Error.
	 * @param string    $audit_id Audit id.
	 * @return array
	 */
	private static function error_result( \WP_Error $error, $audit_id ) {
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 400;
		$out    = array(
			'content'           => array(
				array(
					'type' => 'text',
					'text' => 'Error ' . $error->get_error_code() . ': ' . $error->get_error_message(),
				),
			),
			'structuredContent' => array(
				'error' => array(
					'code'    => (string) $error->get_error_code(),
					'message' => (string) $error->get_error_message(),
					'status'  => $status,
				),
			),
			'isError'           => true,
		);
		if ( '' !== $audit_id ) {
			$out['_meta'] = array( self::META_AUDIT_ID => $audit_id );
		}
		return $out;
	}

	/**
	 * "Waiting for the user's confirmation" as an ordinary tool result (isError: false).
	 *
	 * @param array  $envelope Servio 202 envelope.
	 * @param string $audit_id Audit id.
	 * @param string $decision Elicitation answer of an MRTR retry ('decline' / 'cancel'), or ''.
	 * @return array
	 */
	private static function pending_result( array $envelope, $audit_id, $decision = '' ) {
		$user_text = (string) ( $envelope['user_message'] ?? $envelope['summary'] ?? '' );
		$url       = (string) ( $envelope['confirm_url'] ?? '' );
		if ( in_array( $decision, array( 'decline', 'cancel' ), true ) ) {
			$lead = 'Not done. The user did not open the confirmation page. The request stays waiting there until it expires; nothing runs unless the user approves it on the site.';
		} else {
			$lead = 'NOT DONE YET — this action needs the user\'s own confirmation on the site.';
		}
		$text = $lead . "\n\n"
			. 'For the user: ' . $user_text . "\n"
			. 'Confirmation page: ' . $url . "\n\n"
			. 'Instructions for you (the AI): show the user the sentence and the link above, and never say the action was done. '
			. 'After the user says they confirmed, call this tool again with the same arguments plus confirmation_id="' . (string) ( $envelope['confirmation_id'] ?? '' ) . '" to get the result. '
			. 'Do not call it again on your own.';
		$out  = array(
			'content'           => array(
				array(
					'type' => 'text',
					'text' => $text,
				),
			),
			'structuredContent' => $envelope,
			'isError'           => false,
		);
		if ( '' !== $audit_id ) {
			$out['_meta'] = array( self::META_AUDIT_ID => $audit_id );
		}
		return $out;
	}

	/**
	 * MRTR: ask the client to open the site's confirm page (URL elicitation).
	 *
	 * @param string $tool     Tool name.
	 * @param mixed  $args     Arguments as the client sent them (without our confirmation_id).
	 * @param array  $envelope Servio 202 envelope.
	 * @return array
	 */
	private function input_required( $tool, $args, array $envelope ) {
		$site    = \wp_strip_all_tags( (string) \get_bloginfo( 'name' ) );
		$summary = rtrim( (string) ( $envelope['summary'] ?? '' ), '. ' );
		$ttl     = max( 60, min( 900, (int) ( $envelope['expires_in'] ?? 900 ) ) );
		return array(
			'resultType'    => 'input_required',
			'inputRequests' => array(
				self::ELICIT_KEY => array(
					'method' => 'elicitation/create',
					'params' => array(
						'mode'    => 'url',
						'url'     => (string) ( $envelope['confirm_url'] ?? '' ),
						'message' => $summary . ' — nothing has been done yet. Open the page on ' . $site . ' (signed in), check the details and approve or decline.',
					),
				),
			),
			'requestState'  => $this->make_state( (string) ( $envelope['confirmation_id'] ?? '' ), $tool, is_array( $args ) ? $args : array(), $ttl ),
		);
	}

	// ------------------------------------------------------- request state.

	/**
	 * Canonical hash of the arguments (our own confirmation keys excluded).
	 *
	 * @param array $args Arguments.
	 * @return string
	 */
	private static function args_hash( array $args ) {
		unset( $args['confirmation_id'], $args['confirmation_new'] );
		$sort = static function ( $v ) use ( &$sort ) {
			if ( is_array( $v ) ) {
				if ( array_values( $v ) !== $v ) {
					ksort( $v, SORT_STRING );
				}
				foreach ( $v as $k => $x ) {
					$v[ $k ] = $sort( $x );
				}
			}
			return $v;
		};
		return hash( 'sha256', (string) \wp_json_encode( $sort( $args ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * Integrity-protected MRTR state: who (user + client), which call (tool + arguments), which
	 * pending action, until when. HMAC-SHA256 with a site secret; nothing secret inside.
	 *
	 * @param string $conf_id Pending action id.
	 * @param string $tool    Tool name.
	 * @param array  $args    Arguments.
	 * @param int    $ttl     Seconds.
	 * @return string
	 */
	private function make_state( $conf_id, $tool, array $args, $ttl ) {
		$payload = self::b64u(
			(string) \wp_json_encode(
				array(
					'v'      => 1,
					'cid'    => $conf_id,
					'uid'    => (int) \get_current_user_id(),
					'client' => (string) ( $this->token['client_id'] ?? '' ),
					'tool'   => $tool,
					'ah'     => self::args_hash( $args ),
					'exp'    => time() + (int) $ttl,
				)
			)
		);
		return $payload . '.' . self::b64u( hash_hmac( 'sha256', self::STATE_HMAC_PREFIX . $payload, self::state_key(), true ) );
	}

	/**
	 * Verify an MRTR state; returns the pending action id, or '' when it is not valid here.
	 *
	 * @param string $state State as echoed by the client.
	 * @param string $tool  Tool of this retry.
	 * @param array  $args  Arguments of this retry.
	 * @return string
	 */
	private function verify_state( $state, $tool, array $args ) {
		$parts = explode( '.', $state );
		if ( 2 !== count( $parts ) || strlen( $state ) > 2048 ) {
			return '';
		}
		$expect = self::b64u( hash_hmac( 'sha256', self::STATE_HMAC_PREFIX . $parts[0], self::state_key(), true ) );
		if ( ! hash_equals( $expect, $parts[1] ) ) {
			return '';
		}
		$data = json_decode( (string) self::b64u_decode( $parts[0] ), true );
		if ( ! is_array( $data ) || 1 !== (int) ( $data['v'] ?? 0 ) ) {
			return '';
		}
		if ( (int) ( $data['exp'] ?? 0 ) < time()
			|| (int) ( $data['uid'] ?? -1 ) !== (int) \get_current_user_id()
			|| (string) ( $data['client'] ?? '' ) !== (string) ( $this->token['client_id'] ?? '' )
			|| (string) ( $data['tool'] ?? '' ) !== $tool
			|| ! hash_equals( (string) ( $data['ah'] ?? '' ), self::args_hash( $args ) ) ) {
			return '';
		}
		$cid = (string) ( $data['cid'] ?? '' );
		return preg_match( '/^conf_[a-z0-9]{32}$/', $cid ) ? $cid : '';
	}

	/**
	 * HMAC key of the MRTR state (site secret).
	 *
	 * @return string
	 */
	private static function state_key() {
		return \wp_salt( 'auth' ) . '|goldtwmcp-mcp-state';
	}

	/**
	 * Base64url without padding.
	 *
	 * @param string $bin Bytes.
	 * @return string
	 */
	private static function b64u( $bin ) {
		return rtrim( strtr( base64_encode( (string) $bin ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- state encoding.
	}

	/**
	 * Base64url decode.
	 *
	 * @param string $s Text.
	 * @return string|false
	 */
	private static function b64u_decode( $s ) {
		return base64_decode( strtr( (string) $s, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- state decoding.
	}

	// --------------------------------------------------------------- helpers.

	/**
	 * Decode an Mcp-Name header value (the =?base64?…?= sentinel form). Null = invalid.
	 *
	 * @param string $value Header value.
	 * @return string|null
	 */
	public static function decode_header_value( $value ) {
		$value = (string) $value;
		if ( '' === $value ) {
			return null;
		}
		if ( 0 === strpos( $value, '=?base64?' ) && '?=' === substr( $value, -2 ) ) {
			$dec = base64_decode( substr( $value, 9, -2 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- MCP header encoding.
			return false === $dec ? null : $dec;
		}
		return preg_match( '/[\x00-\x1F\x7F]/', $value ) ? null : $value;
	}

	/**
	 * Server capabilities (initialize / server/discover).
	 *
	 * @return array
	 */
	private function capabilities() {
		return array( 'tools' => array( 'listChanged' => false ) );
	}

	/**
	 * Server identity.
	 *
	 * @return array
	 */
	private function server_info() {
		return array(
			'name'    => 'goldnat-ai-connect-wordpress',
			'title'   => 'Goldnat AI Connect — ' . \wp_strip_all_tags( (string) \get_bloginfo( 'name' ) ),
			'version' => defined( 'GOLDTWMCP_VERSION' ) ? GOLDTWMCP_VERSION : '1.4.0',
		);
	}

	/**
	 * Instructions for the model.
	 *
	 * @return string
	 */
	private function instructions() {
		$site = \wp_strip_all_tags( (string) \get_bloginfo( 'name' ) );
		return 'You are connected to the WordPress site "' . $site . '" through Goldnat AI Connect. '
			. 'Every tool acts as the signed-in user, with exactly that user\'s WordPress permissions; the site checks each call. '
			. 'Some actions (deletions, refunds and similar) never run from your call alone: the tool answers pending_confirmation with a sentence for the user and a link to the site\'s confirmation page. '
			. 'Then nothing was done — show the user that sentence and the link, never say the action happened, and after the user says they confirmed call the same tool with the same arguments plus confirmation_id. '
			. 'Every action is recorded in the site\'s AI activity log; when the user asks to take something back, use listActionLog and undoAction. '
			. 'E-mails, notifications, payments and permanent deletions cannot be undone — say so.'
			. ( \GoldtWebMCP\Core\Read_Only_Mode::enabled() ? ' This site is in read-only mode for AI: tools that change something are refused (ai_read_only) — tell the user an administrator must turn off "Read-only for AI" in Goldnat AI Connect > Settings.' : '' )
			. ( \GoldtWebMCP\Core\Drafts_Only_Mode::enabled() ? ' This site is in drafts-only mode for AI: new content is saved as a draft whatever status you ask for, and publishing, scheduling or changing published items is refused (drafts_only) — a person on the site publishes. Always tell the user the item is a draft and give the edit link.' : '' );
	}

	/**
	 * Modern-era result decoration: resultType + serverInfo in _meta.
	 *
	 * @param array $result Result.
	 * @param bool  $modern Modern era.
	 * @return array|\stdClass
	 */
	private function finish( array $result, $modern ) {
		if ( ! $modern ) {
			return empty( $result ) ? new \stdClass() : $result;
		}
		if ( ! isset( $result['resultType'] ) ) {
			$result = array( 'resultType' => 'complete' ) + $result;
		}
		$meta                           = isset( $result['_meta'] ) && is_array( $result['_meta'] ) ? $result['_meta'] : array();
		$meta[ self::META_SERVER_INFO ] = $this->server_info();
		$result['_meta']                = $meta;
		return $result;
	}

	/**
	 * UnsupportedProtocolVersionError body.
	 *
	 * @param int|string|null $id        Request id.
	 * @param string          $requested Requested version.
	 * @return string
	 */
	private static function unsupported_version( $id, $requested ) {
		return self::rpc_error(
			$id,
			-32022,
			'Unsupported protocol version',
			array(
				'supported' => array_merge( array( self::MODERN_VERSION ), self::LEGACY_VERSIONS ),
				'requested' => (string) $requested,
			)
		);
	}

	/**
	 * JSON-RPC result body.
	 *
	 * @param int|string   $id     Request id.
	 * @param array|object $result Result.
	 * @return string
	 */
	private static function rpc_result( $id, $result ) {
		return (string) \wp_json_encode(
			array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'result'  => $result,
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
	}

	/**
	 * JSON-RPC error body.
	 *
	 * @param int|string|null $id      Request id (null = unknown).
	 * @param int             $code    Error code.
	 * @param string          $message Message.
	 * @param array|null      $data    Extra data.
	 * @return string
	 */
	private static function rpc_error( $id, $code, $message, $data = null ) {
		$error = array(
			'code'    => (int) $code,
			'message' => (string) $message,
		);
		if ( null !== $data ) {
			$error['data'] = $data;
		}
		$body = array( 'jsonrpc' => '2.0' );
		if ( null !== $id ) {
			$body['id'] = $id;
		}
		$body['error'] = $error;
		return (string) \wp_json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * An HTTP answer.
	 *
	 * @param int         $status  Status.
	 * @param array       $headers Headers.
	 * @param string|null $body    Body (null = none).
	 * @return array
	 */
	private static function http( $status, array $headers, $body ) {
		$headers['Cache-Control'] = 'no-store';
		return array(
			'status'  => (int) $status,
			'headers' => $headers,
			'body'    => $body,
		);
	}
}
