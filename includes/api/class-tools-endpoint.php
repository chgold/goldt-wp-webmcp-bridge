<?php
/**
 * Tools endpoint class file.
 *
 * @package GoldtWebMCP
 */

namespace GoldtWebMCP\API;

use GoldtWebMCP\Core\Rate_Limiter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST API endpoint for tool execution and listing.
 *
 * @package GoldtWebMCP
 */
class Tools_Endpoint {

	/**
	 * Rate limiter instance.
	 *
	 * @var Rate_Limiter
	 */
	private $rate_limiter;

	/**
	 * Registered modules.
	 *
	 * @var array
	 */
	private $modules = array();

	/**
	 * Bearer auth instance.
	 *
	 * @var \GoldtWebMCP\OAuth\Bearer_Auth
	 */
	private $bearer_auth;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->rate_limiter = new Rate_Limiter();
		$this->bearer_auth  = new \GoldtWebMCP\OAuth\Bearer_Auth();
	}

	/**
	 * Register REST API routes for tool execution and listing.
	 *
	 * @return void
	 */
	public function register_routes() {
		\register_rest_route(
			'goldt-webmcp-bridge/v1',
			'/tools/(?P<tool>[a-zA-Z0-9._-]+)',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'execute_tool' ),
				'permission_callback' => array( $this, 'check_permission' ),
			)
		);

		\register_rest_route(
			'goldt-webmcp-bridge/v1',
			'/tools',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'list_tools' ),
				'permission_callback' => array( $this, 'check_permission' ),
			)
		);

		\register_rest_route(
			'goldt-webmcp-bridge/v1',
			'/confirmations/(?P<id>conf_[a-z0-9]{32})',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_confirmation_status' ),
				'permission_callback' => array( $this, 'check_permission' ),
			)
		);

		// Confirmation v2 (1.3.0): grant tokens of a SIGNED client runtime.
		\register_rest_route(
			'goldt-webmcp-bridge/v1',
			'/grants',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'exchange_grant' ),
					'permission_callback' => array( $this, 'check_permission' ),
				),
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'list_grants' ),
					'permission_callback' => array( $this, 'check_permission' ),
				),
			)
		);
		\register_rest_route(
			'goldt-webmcp-bridge/v1',
			'/grants/revoke',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'revoke_grant' ),
				'permission_callback' => array( $this, 'check_permission' ),
			)
		);

		\register_rest_route(
			'goldt-webmcp-bridge/v1',
			'/generate-prompt',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'generate_prompt' ),
				'permission_callback' => array( $this, 'check_wp_session' ),
			)
		);

		\register_rest_route(
			'goldt-webmcp-bridge/v1',
			'/my-tokens',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'list_my_tokens' ),
				'permission_callback' => array( $this, 'check_wp_session' ),
			)
		);

		\register_rest_route(
			'goldt-webmcp-bridge/v1',
			'/my-tokens/(?P<id>\d+)',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'revoke_my_token' ),
				'permission_callback' => array( $this, 'check_wp_session' ),
			)
		);

		\register_rest_route(
			'goldt-webmcp-bridge/v1',
			'/my-tokens',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'revoke_all_my_tokens' ),
				'permission_callback' => array( $this, 'check_wp_session' ),
			)
		);

		// OAuth endpoints removed - now handled by dedicated OAuth classes.
		// Direct username+password authentication DISABLED for security.
		// Use OAuth 2.0 flow instead: /?goldtwmcp_oauth_authorize.
	}

	/**
	 * Register a module with the endpoint.
	 *
	 * Multiple module instances may share the same module_name (e.g. core +
	 * Pro Posts/Pages/Media all under "WordPress"). Each module instance is
	 * appended to a list so its tools remain reachable.
	 *
	 * @param \GoldtWebMCP\Modules\Module_Base $module Module instance.
	 * @return void
	 */
	public function register_module( $module ) {
		$module_name = $module->get_module_name();
		if ( ! isset( $this->modules[ $module_name ] ) ) {
			$this->modules[ $module_name ] = array();
		}
		$this->modules[ $module_name ][] = $module;
		/**
		 * Fires when a module was added to the tool registry (its tools can be called from now on).
		 *
		 * @since 1.7.0 (unreleased, after 1.7.0)
		 * @param \GoldtWebMCP\Modules\Module_Base $module The module.
		 */
		\do_action( 'goldtwmcp_module_registered', $module );
	}

	/**
	 * Find the module instance that owns a given tool method.
	 *
	 * @param string $module_name Module namespace (e.g. "WordPress").
	 * @param string $tool_method Tool method name (e.g. "createPost").
	 * @return \GoldtWebMCP\Modules\Module_Base|null
	 */
	private function find_module_for_tool( $module_name, $tool_method ) {
		if ( ! isset( $this->modules[ $module_name ] ) ) {
			return null;
		}
		foreach ( $this->modules[ $module_name ] as $module ) {
			$tools = $module->get_tools();
			if ( isset( $tools[ $tool_method ] ) ) {
				return $module;
			}
		}
		return null;
	}

	/**
	 * Resolve a full tool name (module.tool) to its module + definition.
	 *
	 * Used by the in-process Tool_Gateway (1.2.11). Module names are matched
	 * exactly (no "{module}_{tool}" fallback): in-process callers always pass
	 * the full dotted name.
	 *
	 * @param string $tool_name Full tool name.
	 * @return array{module: \GoldtWebMCP\Modules\Module_Base, method: string, required_scope: string}|null
	 */
	public function resolve_tool( $tool_name ) {
		$tool_name = (string) $tool_name;
		if ( ! str_contains( $tool_name, '.' ) ) {
			return null;
		}
		list( $module_name, $tool_method ) = explode( '.', $tool_name, 2 );
		$module                            = $this->find_module_for_tool( $module_name, $tool_method );
		if ( ! $module ) {
			return null;
		}
		$tools = $module->get_tools();
		return array(
			'module'         => $module,
			'method'         => $tool_method,
			'required_scope' => $tools[ $tool_method ]['required_scope'] ?? 'write',
		);
	}

	/**
	 * Every registered tool by full name: module, required_scope, description, input_schema.
	 *
	 * @return array<string,array>
	 */
	public function get_all_tools() {
		$out = array();
		foreach ( $this->modules as $module_name => $module_list ) {
			foreach ( $module_list as $module ) {
				foreach ( $module->get_tools() as $tool ) {
					// The first module that defines a tool is the one REST and the gateway execute
					// (find_module_for_tool), so a later same-named definition must not replace it here.
					if ( isset( $out[ $tool['name'] ] ) ) {
						continue;
					}
					$out[ $tool['name'] ] = array(
						'module'         => $module_name,
						'required_scope' => $tool['required_scope'] ?? 'write',
						'description'    => $tool['description'],
						'input_schema'   => $tool['input_schema'],
						// 1.4.0: the native MCP endpoint maps it to annotations + the confirmation arguments.
						'confirmation'   => $tool['confirmation'] ?? null,
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Execute a tool via REST API.
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function execute_tool( $request ) {
		$json_params = $request->get_json_params();
		$params      = is_array( $json_params ) ? $json_params : array();

		return $this->to_rest_response( $this->dispatch( (string) $request->get_param( 'tool' ), $params, (string) $request->get_body() ) );
	}

	/**
	 * THE request path from a transport into the executor (1.4.0): the Servio REST tool endpoint
	 * (execute_tool, /api/aiconnect-tools) and the native MCP endpoint (tools/call) both come here,
	 * so scope, capability ceiling, confirmation gate, grants, audit and the tool's own checks are
	 * the same code for both. There is no second permission path.
	 *
	 * The caller has authenticated the Bearer token (WordPress current user = the token's user) and
	 * passed the per-user rate limit (check_permission).
	 *
	 * @since 1.4.0
	 * @param string $tool_name     Tool name as sent (module.tool, or a legacy module_tool form).
	 * @param array  $params        Tool arguments.
	 * @param string $raw_body      Raw HTTP body (a signed runtime signs exactly these bytes).
	 * @param string $audit_channel Audit channel of the transport ('' = rest; 'mcp').
	 * @return array{result: mixed, headers: array<string,string>, status: int, tool: string, required_scope: string, found: bool}
	 */
	public function dispatch( $tool_name, array $params, $raw_body = '', $audit_channel = '' ) {
		\GoldtWebMCP\Core\Audit_Log::set_channel( (string) $audit_channel );
		try {
			return $this->dispatch_inner( (string) $tool_name, $params, (string) $raw_body );
		} finally {
			\GoldtWebMCP\Core\Audit_Log::set_channel( '' );
		}
	}

	/**
	 * Body of dispatch() (split so the audit channel is always reset).
	 *
	 * @param string $tool_name Tool name as sent.
	 * @param array  $params    Tool arguments.
	 * @param string $raw_body  Raw HTTP body.
	 * @return array
	 */
	private function dispatch_inner( $tool_name, array $params, $raw_body ) {
		list($module_name, $tool_method) = $this->parse_tool_name( $tool_name );

		$full_name = (string) $module_name . '.' . (string) $tool_method;
		// Action audit log (1.4.0): who calls, from which app (set before any refusal is recorded).
		$token_data = $this->bearer_auth->get_current_token_data();
		$client_id  = is_array( $token_data ) ? (string) ( $token_data['client_id'] ?? '' ) : '';
		\GoldtWebMCP\Core\Confirmation::set_context( 'rest', $client_id );

		if ( ! isset( $this->modules[ $module_name ] ) ) {
			return $this->audited_error( $full_name, $params, 'module_not_found', sprintf( 'Module %s not found', $module_name ), 404, 'not_found' );
		}

		$module = $this->find_module_for_tool( $module_name, $tool_method );
		if ( ! $module ) {
			return $this->audited_error( $full_name, $params, 'tool_not_found', sprintf( 'Tool %s not found', $tool_method ), 404, 'not_found' );
		}

		$tools = $module->get_tools();

		$tool           = $tools[ $tool_method ];
		$required_scope = $tool['required_scope'] ?? 'write';

		if ( ! $this->check_scope( $required_scope ) ) {
			$out                   = $this->audited_error(
				$full_name,
				$params,
				'insufficient_scope',
				sprintf( 'This tool requires the "%s" scope. Please re-authorize with the required permissions.', $required_scope ),
				403,
				'scope'
			);
			$out['required_scope'] = $required_scope;
			return $out;
		}

		// A privileged scope (`delete`, `manage_users`, `admin`) only lets a
		// token reach those tools; the token's user must ALSO still hold the
		// matching WordPress capability right now (covers demoted users and
		// add-on tools without their own capability check).
		if ( ! \GoldtWebMCP\OAuth\Scopes::user_can_use_scope( $required_scope, \get_current_user_id() ) ) {
			return $this->audited_error(
				$full_name,
				$params,
				'insufficient_capability',
				'admin' === $required_scope
					? 'This tool requires a WordPress administrator account.'
					: sprintf( 'Your WordPress account does not have the permissions required by the "%s" scope.', $required_scope ),
				403,
				'capability'
			);
		}

		// 1.6.0: site-level "read-only for AI" — a write tool is refused before anything runs
		// (no change, no pending confirmation). Same refusal on the MCP endpoint (it dispatches here).
		if ( \GoldtWebMCP\Core\Read_Only_Mode::blocks( $tool ) ) {
			return $this->audited_error(
				$full_name,
				$params,
				\GoldtWebMCP\Core\Read_Only_Mode::CODE,
				\GoldtWebMCP\Core\Read_Only_Mode::message(),
				\GoldtWebMCP\Core\Read_Only_Mode::STATUS,
				\GoldtWebMCP\Core\Read_Only_Mode::LAYER
			);
		}

		// Who is calling (the confirmation flow binds a pending action / grant to the client).
		// 1.3.0: for a tool that needs confirmation, also WHO SIGNED the request (a trusted
		// client runtime is recognised by its signature only — never by the token's client id)
		// and the confirmation headers. They are headers, never tool arguments: the model
		// cannot set them, and an argument with such a name means nothing.
		$v2 = array();
		\GoldtWebMCP\Core\Grant_Policy::take_response_headers();
		if ( ! empty( $tool['confirmation'] ) ) {
			$v2 = array(
				'runtime'          => \GoldtWebMCP\Core\Runtime_Signature::current( $raw_body ),
				'grant_token'      => \GoldtWebMCP\Core\Grant_Policy::header( \GoldtWebMCP\Core\Grant_Policy::HEADER_GRANT ),
				'confirm_secret'   => \GoldtWebMCP\Core\Grant_Policy::header( \GoldtWebMCP\Core\Grant_Policy::HEADER_SECRET ),
				'confirm_decision' => \GoldtWebMCP\Core\Grant_Policy::header( \GoldtWebMCP\Core\Grant_Policy::HEADER_DECISION ),
				'remember'         => \GoldtWebMCP\Core\Grant_Policy::header( \GoldtWebMCP\Core\Grant_Policy::HEADER_REMEMBER ),
			);
		}
		\GoldtWebMCP\Core\Confirmation::set_context( 'rest', $client_id, $v2 );

		$result  = \GoldtWebMCP\Core\Audit_Log::run(
			(string) $tool['name'],
			$tool,
			$params,
			static function () use ( $module, $tool_method, $params ) {
				return $module->execute_tool( $tool_method, $params );
			}
		);
		$headers = \GoldtWebMCP\Core\Grant_Policy::take_response_headers();
		// servio-audit-v1: the row of this call, so the agent can offer "undo that".
		$audit_id = \GoldtWebMCP\Core\Audit_Log::take_last_audit_id();
		if ( '' !== $audit_id ) {
			$headers[ \GoldtWebMCP\Core\Audit_Log::HEADER_AUDIT_ID ] = $audit_id;
		}
		\GoldtWebMCP\Core\Confirmation::set_context( 'rest', $client_id );

		if ( \is_wp_error( $result ) ) {
			$data   = $result->get_error_data();
			$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 500;
		} elseif ( is_array( $result ) && 'pending_confirmation' === ( $result['status'] ?? null ) ) {
			// Not executed: waiting for the user's confirmation (Servio §6.5 — 202 Accepted).
			$status = 202;
		} else {
			$status = 200;
		}
		return array(
			'result'         => $result,
			'headers'        => $headers,
			'status'         => $status,
			'tool'           => (string) $tool['name'],
			'required_scope' => $required_scope,
			'found'          => true,
		);
	}

	/**
	 * A dispatch() outcome as the REST answer (WP_REST_Response or WP_Error), headers included.
	 *
	 * @since 1.4.0
	 * @param array $out dispatch() result.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function to_rest_response( array $out ) {
		$result  = $out['result'];
		$headers = $out['headers'];
		if ( \is_wp_error( $result ) ) {
			if ( $headers && function_exists( 'rest_convert_error_to_response' ) ) {
				$result = \rest_convert_error_to_response( $result );
				$result->set_headers( array_merge( $result->get_headers(), $headers ) );
			}
			return $result;
		}
		if ( 202 === (int) $out['status'] ) {
			$response = new \WP_REST_Response( $result, 202 );
		} else {
			$response = \rest_ensure_response( $result );
		}
		if ( $headers && $response instanceof \WP_REST_Response ) {
			// Confirm secret / grant token / grant status travel in headers only.
			$response->set_headers( array_merge( $response->get_headers(), $headers ) );
		}
		return $response;
	}

	/**
	 * A refusal before the module is reached: recorded in the audit log (dispatch() shape).
	 *
	 * @since 1.4.0
	 * @param string $tool    Full tool name.
	 * @param mixed  $params  Arguments.
	 * @param string $code    Error code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 * @param string $layer   Refusing layer.
	 * @return array
	 */
	private function audited_error( $tool, $params, $code, $message, $status, $layer ) {
		$audit_id = \GoldtWebMCP\Core\Audit_Log::record_denied( $tool, is_array( $params ) ? $params : array(), $code, $status, $layer );
		\GoldtWebMCP\Core\Audit_Log::take_last_audit_id();
		$headers = array();
		if ( '' !== $audit_id ) {
			// servio-audit-v1: a refused call carries its audit id too.
			$headers[ \GoldtWebMCP\Core\Audit_Log::HEADER_AUDIT_ID ] = $audit_id;
		}
		return array(
			'result'         => new \WP_Error( $code, $message, array( 'status' => $status ) ),
			'headers'        => $headers,
			'status'         => (int) $status,
			'tool'           => (string) $tool,
			'required_scope' => '',
			'found'          => 'not_found' !== $layer,
		);
	}

	/**
	 * Caller of the grants API: a Bearer token (user + client) AND a request signed by a
	 * trusted runtime. The token's client id alone is never enough.
	 *
	 * @since 1.3.0
	 * @param \WP_REST_Request $request REST request.
	 * @return array{0: int, 1: string, 2: string}|\WP_Error [user id, client id, runtime].
	 */
	private function grants_caller( $request ) {
		$token_data = $this->bearer_auth->get_current_token_data();
		$user_id    = (int) \get_current_user_id();
		if ( $user_id <= 0 || ! is_array( $token_data ) || (int) ( $token_data['user_id'] ?? 0 ) !== $user_id ) {
			return new \WP_Error( 'unauthorized', 'Missing or invalid access token.', array( 'status' => 401 ) );
		}
		$runtime = \GoldtWebMCP\Core\Grant_Policy::runtime_of(
			array(
				'channel' => 'rest',
				'runtime' => \GoldtWebMCP\Core\Runtime_Signature::current( (string) $request->get_body() ),
			)
		);
		if ( '' === $runtime ) {
			return new \WP_Error( 'client_not_trusted', 'Grant tokens are only for client runtimes the site trusts (signed requests).', array( 'status' => 403 ) );
		}
		return array( $user_id, (string) ( $token_data['client_id'] ?? '' ), $runtime );
	}

	/**
	 * POST /grants {grant_code, code_verifier} → the grant token, ONLY in the response
	 * header X-Servio-Grant (body: grant id, scope, expiry — never the token).
	 *
	 * @since 1.3.0
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function exchange_grant( $request ) {
		$caller = $this->grants_caller( $request );
		if ( \is_wp_error( $caller ) ) {
			return $caller;
		}
		list( $user_id, $client_id, $runtime ) = $caller;
		$in                                    = $request->get_json_params();
		$in                                    = is_array( $in ) ? $in : array();
		$out                                   = \GoldtWebMCP\Core\Confirmation::exchange_grant_code( $user_id, $client_id, (string) ( $in['grant_code'] ?? '' ), (string) ( $in['code_verifier'] ?? '' ), $runtime );
		if ( empty( $out['token'] ) ) {
			return new \WP_Error( 'invalid_grant', 'The grant code is invalid, expired, already used or not yours.', array( 'status' => 400 ) );
		}
		$grant    = \GoldtWebMCP\Core\Confirmation::public_grant( (array) $out['row'] );
		$response = new \WP_REST_Response( array( 'grant' => $grant ), 200 );
		$response->header( \GoldtWebMCP\Core\Grant_Policy::HEADER_GRANT, $out['token'] );
		$response->header( \GoldtWebMCP\Core\Grant_Policy::HEADER_GRANT_EXPIRES, $grant['expires_at'] ? $grant['expires_at'] : 'never' );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * GET /grants → this client's grants for this user (no secrets).
	 *
	 * @since 1.3.0
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function list_grants( $request ) {
		$caller = $this->grants_caller( $request );
		if ( \is_wp_error( $caller ) ) {
			return $caller;
		}
		list( $user_id, $client_id, $runtime ) = $caller;
		$out                                   = array();
		foreach ( \GoldtWebMCP\Core\Confirmation::list_grants( $user_id ) as $row ) {
			if ( 'rest:' . $client_id === (string) $row['client_key'] && in_array( (string) $row['runtime'], array( '', $runtime ), true ) ) {
				$out[] = \GoldtWebMCP\Core\Confirmation::public_grant( $row );
			}
		}
		return \rest_ensure_response(
			array(
				'grants'      => $out,
				'kill_switch' => \GoldtWebMCP\Core\Grant_Policy::killed(),
			)
		);
	}

	/**
	 * POST /grants/revoke with header X-Servio-Grant → revoked at once.
	 *
	 * @since 1.3.0
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function revoke_grant( $request ) {
		$caller = $this->grants_caller( $request );
		if ( \is_wp_error( $caller ) ) {
			return $caller;
		}
		list( $user_id, $client_id ) = $caller;
		$token                       = \GoldtWebMCP\Core\Grant_Policy::header( \GoldtWebMCP\Core\Grant_Policy::HEADER_GRANT );
		if ( ! \GoldtWebMCP\Core\Confirmation::revoke_by_token( $user_id, 'rest:' . $client_id, $token ) ) {
			return new \WP_Error( 'invalid_grant', 'Unknown grant token.', array( 'status' => 404 ) );
		}
		return \rest_ensure_response( array( 'revoked' => true ) );
	}

	/**
	 * Status of one of the caller's pending actions (GET status_url). Never executes.
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_confirmation_status( $request ) {
		$action = \GoldtWebMCP\Core\Confirmation::get_action( (string) $request->get_param( 'id' ) );
		if ( ! $action || (int) \get_current_user_id() !== (int) $action['user_id'] ) {
			return new \WP_Error( 'confirmation_not_found', 'Unknown confirmation_id for this user.', array( 'status' => 404 ) );
		}
		return \rest_ensure_response( \GoldtWebMCP\Core\Confirmation::public_status( $action ) );
	}

	/**
	 * List all registered tools via REST API.
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response
	 */
	public function list_tools( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by WP REST API callback signature.
		$tools = array();

		foreach ( $this->modules as $module_list ) {
			foreach ( $module_list as $module ) {
				$module_tools = $module->get_tools();
				foreach ( $module_tools as $tool ) {
					$tools[] = array(
						'name'         => $tool['name'],
						'description'  => $tool['description'],
						'input_schema' => $tool['input_schema'],
					);
				}
			}
		}

		return \rest_ensure_response( array( 'tools' => $tools ) );
	}

	/**
	 * Check whether the current request has permission to use the API.
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return true|\WP_Error
	 */
	public function check_permission( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by WP REST API callback signature.
		if ( ! \is_user_logged_in() ) {
			return new \WP_Error( 'no_token', 'No authentication token provided. Use OAuth 2.0 flow.', array( 'status' => 401 ) );
		}

		$user_id = \get_current_user_id();

		$blacklisted_users = \get_option( 'goldtwmcp_blacklisted_users', array() );
		$audit_tool        = ( $request instanceof \WP_REST_Request ) ? (string) $request->get_param( 'tool' ) : '';
		if ( in_array( $user_id, $blacklisted_users, true ) ) {
			if ( '' !== $audit_tool ) {
				\GoldtWebMCP\Core\Audit_Log::record_denied( $audit_tool, array(), 'access_denied', 403, 'blocked' );
			}
			return new \WP_Error( 'access_denied', 'Your access to Goldnat AI Connect has been revoked', array( 'status' => 403 ) );
		}

		$identifier = 'user_' . $user_id;

		$rate_check = $this->rate_limiter->is_rate_limited( $identifier );

		if ( $rate_check['limited'] ) {
			if ( '' !== $audit_tool ) {
				\GoldtWebMCP\Core\Audit_Log::record_denied( $audit_tool, array(), 'rate_limit_exceeded', 429, 'rate_limit' );
			}
			return new \WP_Error(
				'rate_limit_exceeded',
				sprintf( 'Rate limit exceeded: %s', $rate_check['reason'] ),
				array(
					'status'      => 429,
					'retry_after' => $rate_check['retry_after'],
					'limit'       => $rate_check['limit'],
					'current'     => $rate_check['current'],
				)
			);
		}

		$this->rate_limiter->record_request( $identifier );

		return true;
	}

	/**
	 * Check whether the current request is authenticated via WordPress session cookie.
	 *
	 * @return true|\WP_Error
	 */
	public function check_wp_session() {
		if ( ! \is_user_logged_in() ) {
			return new \WP_Error( 'not_logged_in', 'You must be logged into WordPress.', array( 'status' => 401 ) );
		}
		return true;
	}

	/**
	 * List the current user's AI tokens (registry rows + agent labels).
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response
	 */
	public function list_my_tokens( $request ) {
		$user_id = (int) \get_current_user_id();
		$status  = (string) ( $request->get_param( 'status' ) ?? 'all' );
		$allowed = array( 'active', 'unused', 'inactive', 'renewable', 'expired', 'revoked', 'all' );
		if ( ! in_array( $status, $allowed, true ) ) {
			$status = 'all';
		}

		$rows = \GoldtWebMCP\OAuth\Token_Registry::list(
			array(
				'user_id' => $user_id,
				'status'  => $status,
				'limit'   => 200,
			)
		);

		$agents = self::get_agent_clients();
		$now    = time();
		$tokens = array();
		foreach ( $rows as $row ) {
			$client       = (string) ( $row['client_id'] ?? '' );
			$expires_at   = (int) ( $row['expires_at'] ?? 0 );
			$last_used_at = isset( $row['last_used_at'] ) ? (int) $row['last_used_at'] : null;
			$revoked_at   = isset( $row['revoked_at'] ) ? (int) $row['revoked_at'] : null;
			$issued_at    = (int) ( $row['issued_at'] ?? 0 );
			$is_revoked   = ! empty( $revoked_at );
			$is_expired   = ! $is_revoked && $expires_at > 0 && $expires_at <= $now;
			$state        = $is_revoked ? 'revoked' : ( $is_expired ? 'expired' : 'active' );

			$tokens[] = array(
				'id'           => (int) $row['id'],
				'token_prefix' => (string) ( $row['token_prefix'] ?? '' ),
				'client_id'    => $client,
				'client_label' => $agents[ $client ]['label'] ?? $client,
				'scope'        => (string) ( $row['scope'] ?? '' ),
				'source'       => (string) ( $row['source'] ?? '' ),
				'issued_at'    => $issued_at,
				'expires_at'   => $expires_at,
				'last_used_at' => $last_used_at,
				'last_used_ip' => $row['last_used_ip'] ?? null,
				'revoked_at'   => $revoked_at,
				'state'        => $state,
			);
		}

		return \rest_ensure_response(
			array(
				'tokens'  => $tokens,
				'status'  => $status,
				'user_id' => $user_id,
			)
		);
	}

	/**
	 * Delete one of the current user's tokens by registry ID.
	 *
	 * Hard-deletes both the registry row and the underlying OAuth token row.
	 * The agent that held this token can no longer connect (token gone) AND
	 * the user no longer sees the row in history.
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function revoke_my_token( $request ) {
		$user_id = (int) \get_current_user_id();
		$id      = (int) $request->get_param( 'id' );
		if ( $id <= 0 ) {
			return new \WP_Error( 'invalid_id', 'Invalid token ID.', array( 'status' => 400 ) );
		}

		// Token_Registry::delete_by_id() enforces ownership internally.
		$ok = \GoldtWebMCP\OAuth\Token_Registry::delete_by_id( $id, $user_id );
		if ( ! $ok ) {
			return new \WP_Error( 'not_found', 'Token not found or already deleted.', array( 'status' => 404 ) );
		}

		return \rest_ensure_response(
			array(
				'success' => true,
				'id'      => $id,
			)
		);
	}

	/**
	 * Delete ALL of the current user's tokens (active and revoked).
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response
	 */
	public function revoke_all_my_tokens( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by WP REST callback.
		$user_id = (int) \get_current_user_id();
		$count   = \GoldtWebMCP\OAuth\Token_Registry::delete_all_for_user( $user_id );

		return \rest_ensure_response(
			array(
				'success' => true,
				'revoked' => (int) $count,
			)
		);
	}

	/**
	 * Supported AI agent clients — keyed by client_id (OAuth client identifier).
	 *
	 * Used only for nicer labels when listing existing tokens (`/my-tokens`).
	 * The prompt itself is universal (MCP + REST) so the user is not asked to
	 * pick an agent at generation time.
	 *
	 * @return array<string,array{label:string}>
	 */
	public static function get_agent_clients() {
		return array(
			'claude-ai'      => array( 'label' => 'Claude (Anthropic)' ),
			'chatgpt'        => array( 'label' => 'ChatGPT (OpenAI)' ),
			'gemini'         => array( 'label' => 'Gemini (Google)' ),
			'copilot'        => array( 'label' => 'Microsoft Copilot' ),
			'grok'           => array( 'label' => 'Grok (xAI)' ),
			'deepseek'       => array( 'label' => 'DeepSeek AI' ),
			'perplexity'     => array( 'label' => 'Perplexity AI' ),
			'meta-ai'        => array( 'label' => 'Meta AI' ),
			'goldnat-master' => array( 'label' => 'Goldnat' ),
		);
	}

	/**
	 * Derive OAuth scopes from the current WordPress user's capabilities.
	 *
	 * Mirrors the XenForo addon model: the prompt grants access at the
	 * intersection of the user's existing permissions, not at a level the
	 * user chooses in a UI. A subscriber gets read-only; an editor adds
	 * write; an admin adds delete + manage_users + admin.
	 *
	 * Only the built-in scopes. A scope an add-on brings (Scopes::get_addon_scopes()) is
	 * NOT added here: it is granted only on the consent screen, where the user reads the
	 * add-on's own words for it before agreeing. The personal token is made with one
	 * click and shows no such text, so it never carries an add-on scope.
	 *
	 * @return array<int,string>
	 */
	private function derive_scopes_from_caps() {
		// Same capability map as consent and every tool call (Scopes::get_scope_capabilities()).
		return \GoldtWebMCP\OAuth\Scopes::filter_for_user(
			\GoldtWebMCP\OAuth\Scopes::BUILT_IN,
			\get_current_user_id()
		);
	}

	/**
	 * Generate a personalized MCP connection prompt for the current WP user.
	 *
	 * Scopes are derived from the user's WordPress capabilities — there is no
	 * UI knob to elevate beyond what the user can already do. The prompt is
	 * universal (MCP + REST in one) so the user can paste it into Claude,
	 * ChatGPT, Gemini, or any agent.
	 *
	 * @param \WP_REST_Request $request REST request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function generate_prompt( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by WP REST callback.
		$user_id = \get_current_user_id();
		$scopes  = $this->derive_scopes_from_caps();

		// Token is issued under the canonical 'claude-ai' OAuth client.
		// The Bearer is agent-agnostic — any AI agent that supports MCP or REST
		// can use it. The client_id only matters for OAuth bookkeeping.
		$client_id = 'claude-ai';

		$oauth      = new \GoldtWebMCP\OAuth\OAuth_Server();
		$token_data = $oauth->create_access_token( $client_id, $user_id, $scopes, 'user-ui' );

		if ( \is_wp_error( $token_data ) ) {
			return $token_data;
		}

		$prompt = $this->build_mcp_prompt(
			$token_data['access_token'],
			$token_data['refresh_token'],
			$client_id,
			$scopes
		);

		return \rest_ensure_response(
			array(
				'prompt'        => $prompt,
				'scopes'        => $scopes,
				'access_token'  => $token_data['access_token'],
				'refresh_token' => $token_data['refresh_token'],
				'expires_in'    => $token_data['expires_in'],
			)
		);
	}

	/**
	 * Collect site-level metadata used by every prompt template.
	 *
	 * @return array
	 */
	private function collect_prompt_context() {
		$base_url      = \home_url();
		$site_name     = \get_bloginfo( 'name' );
		$parsed        = \wp_parse_url( $base_url );
		$host          = $parsed['host'] ?? 'WordPress';
		$path_part     = rtrim( $parsed['path'] ?? '', '/' );
		$site_name_mcp = '' !== $path_part ? $host . $path_part : $host;
		$site_key      = preg_replace( '/[^a-zA-Z0-9_-]/', '_', $site_name_mcp );

		$all_tools      = array();
		$tools_by_scope = array(
			'read'   => array(),
			'write'  => array(),
			'delete' => array(),
			'admin'  => array(),
		);
		foreach ( $this->modules as $module_list ) {
			foreach ( $module_list as $module ) {
				foreach ( $module->get_tools() as $tool ) {
					$scope                      = $tool['required_scope'] ?? 'write';
					$all_tools[]                = $tool;
					$tools_by_scope[ $scope ][] = $tool;
				}
			}
		}

		return array(
			'base_url'       => $base_url,
			'site_name'      => $site_name,
			'site_name_mcp'  => $site_name_mcp,
			'site_key'       => $site_key,
			'manifest_url'   => \home_url( '/api/aiconnect-manifest' ),
			'tool_root'      => \home_url( '/api/aiconnect-tools' ),
			'token_url'      => \home_url( '/api/aiconnect-oauth' ),
			'all_tools'      => $all_tools,
			'tools_by_scope' => $tools_by_scope,
		);
	}

	/**
	 * Filter tools down to those that match the granted scopes.
	 *
	 * @param array $all_tools List of tool definitions.
	 * @param array $scopes    List of granted scope strings.
	 * @return array
	 */
	private function filter_tools_by_scopes( array $all_tools, array $scopes ) {
		return array_values(
			array_filter(
				$all_tools,
				static function ( $tool ) use ( $scopes ) {
					$req = $tool['required_scope'] ?? 'write';
					return in_array( $req, $scopes, true );
				}
			)
		);
	}

	/**
	 * Build the universal connection prompt — XenForo addon style.
	 *
	 * Single prompt that contains BOTH the MCP block (Claude Desktop / WebMCP)
	 * AND the HTTP REST fallback. The user pastes it into whatever agent they
	 * use; the agent picks the path it understands. Scopes shown are exactly
	 * the user's WP capabilities — no over-grant.
	 *
	 * @param string $access_token  Bearer access token.
	 * @param string $refresh_token Refresh token.
	 * @param string $client_id     OAuth client_id used to issue the token.
	 * @param array  $scopes        Granted scope list (derived from user caps).
	 * @return string
	 */
	private function build_mcp_prompt( $access_token, $refresh_token, $client_id = 'claude-ai', array $scopes = array( 'read' ) ) {
		$ctx           = $this->collect_prompt_context();
		$granted_tools = $this->filter_tools_by_scopes( $ctx['all_tools'], $scopes );
		$read_tools    = array();
		foreach ( $granted_tools as $tool ) {
			if ( ( $tool['required_scope'] ?? 'write' ) === 'read' ) {
				$read_tools[] = $tool;
			}
		}

		$lines   = array();
		$lines[] = 'You have access to ' . $ctx['site_name'] . ' via Goldnat AI Connect.';
		$lines[] = '';
		$lines[] = '## Add site (goldnat.ai recommended)';
		$lines[] = 'Call servio_addSite (or webmcp_addSite for backward compat) with these parameters:';
		$lines[] = '  name:          "' . $ctx['site_name_mcp'] . '"';
		$lines[] = '  manifest_url:  "' . $ctx['manifest_url'] . '"';
		$lines[] = '  token_url:     "' . $ctx['token_url'] . '"';
		$lines[] = '  token:         "Bearer ' . $access_token . '"';
		$lines[] = '  refresh_token: "' . $refresh_token . '"';
		$lines[] = '';
		$lines[] = 'IMPORTANT: Paste BOTH token and refresh_token — otherwise the connection will stop working after 1 hour.';
		$lines[] = '';

		if ( ! empty( $granted_tools ) ) {
			$lines[] = 'After adding the site, call these tools by EXACT name (do not search — use directly):';
			foreach ( $granted_tools as $tool ) {
				$mcp_name = $ctx['site_key'] . '_' . str_replace( '.', '_', $tool['name'] );
				$hint     = substr( $tool['description'] ?? '', 0, 60 );
				$params   = $this->build_schema_hint( $tool );
				if ( '' !== $params ) {
					$hint .= ' — ' . $params;
				}
				$lines[] = '  ' . str_pad( $mcp_name, 50 ) . '<- ' . $hint;
			}
		} else {
			$lines[] = '(No tools available for your current permissions.)';
		}
		$lines[] = '';

		if ( ! empty( $read_tools ) ) {
			$lines[] = '## Direct URL Access (Fallback — read-only tools)';
			$lines[] = 'If MCP is not available, read-only tools can be called via POST:';
			$lines[] = '';
			foreach ( $read_tools as $tool ) {
				$lines[] = '  POST ' . $ctx['tool_root'] . '/' . $tool['name'];
				$lines[] = '  Authorization: Bearer ' . $access_token;
				$lines[] = '  Content-Type: application/json';
				$lines[] = '  Body: {}';
				$lines[] = '';
			}
		}

		$lines[] = '## Token Refresh (valid 30 days)';
		$lines[] = 'When access_token expires (after 1 hour), refresh it:';
		$lines[] = '  POST ' . $ctx['token_url'];
		$lines[] = '  Content-Type: application/json';
		$lines[] = '  {"grant_type":"refresh_token","refresh_token":"' . $refresh_token . '","client_id":"' . $client_id . '"}';
		$lines[] = 'Response contains a new access_token + new refresh_token (old pair is revoked).';
		$lines[] = '';
		$lines[] = 'IMPORTANT: Do NOT use webmcp tool search — it may return tools from other sites.';
		$lines[] = 'Call the tools listed above by their EXACT full name. Start with getCurrentUser.';
		$lines[] = "\xE2\x9A\xA0\xEF\xB8\x8F Security note: This token acts on behalf of the user who generated it. Handle it with care.";
		$lines[] = 'Documentation: https://plugins.goldnat.ai/wordpress/guide';

		return implode( "\n", $lines );
	}

	/**
	 * Derives a parameter summary from a tool's input schema.
	 *
	 * The prompt previously showed only each tool's description, so an agent was
	 * told what a tool does but never what arguments it takes.
	 *
	 * @param array $tool         Tool definition carrying an input_schema.
	 * @param int   $max_optional Cap on optional params before summarising.
	 * @return string
	 */
	private function build_schema_hint( array $tool, $max_optional = 3 ) {
		$schema     = $tool['input_schema'] ?? array();
		$properties = $schema['properties'] ?? array();
		if ( ! is_array( $properties ) || empty( $properties ) ) {
			return 'no arguments';
		}

		$required = array_flip( (array) ( $schema['required'] ?? array() ) );
		$req      = array();
		$opt      = array();

		foreach ( $properties as $name => $spec ) {
			$type = is_array( $spec ) ? ( $spec['type'] ?? 'string' ) : 'string';
			$part = $name . '=' . $type;

			if ( isset( $required[ $name ] ) ) {
				$req[] = $part;
				continue;
			}
			if ( is_array( $spec ) && isset( $spec['default'] ) ) {
				$default = $spec['default'];
				$part   .= ' (default ' . ( is_bool( $default ) ? ( $default ? 'true' : 'false' ) : (string) $default ) . ')';
			}
			$opt[] = $part;
		}

		$parts = $req;
		if ( ! empty( $req ) ) {
			$parts[ count( $parts ) - 1 ] .= ' [required]';
		}

		$shown = array_slice( $opt, 0, $max_optional );
		$parts = array_merge( $parts, $shown );

		$hint = implode( ', ', $parts );
		if ( count( $opt ) > count( $shown ) ) {
			$hint .= ', +' . ( count( $opt ) - count( $shown ) ) . ' more';
		}

		return $hint;
	}


	/**
	 * Parse tool name into module and method parts.
	 *
	 * @param string $tool_name Full tool name (e.g. 'WordPress.searchPosts').
	 * @return array Two-element array: [module_name, tool_method].
	 */
	private function parse_tool_name( $tool_name ) {
		if ( str_contains( $tool_name, '.' ) ) {
			return explode( '.', $tool_name, 2 );
		}

		foreach ( array_keys( $this->modules ) as $module_name ) {
			$prefix = $module_name . '_';
			if ( str_starts_with( $tool_name, $prefix ) ) {
				return array( $module_name, substr( $tool_name, strlen( $prefix ) ) );
			}
		}

		return array( 'wordpress', $tool_name );
	}

	/**
	 * Check whether the current token has the required scope.
	 *
	 * @param string $required_scope Required scope name.
	 * @return bool
	 */
	private function check_scope( $required_scope ) {
		return $this->bearer_auth->check_scope( $required_scope );
	}
}
