<?php
/**
 * WebMCP Manifest Generator
 *
 * Generates WebMCP-compliant manifest for AI agent integration
 *
 * @package AIConnect
 * @since 0.1.0
 */

namespace GoldtWebMCP\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WebMCP manifest generator class.
 *
 * @package GoldtWebMCP
 */
class Manifest {

	/**
	 * Manifest metadata
	 *
	 * @var array
	 */
	private $manifest_data;

	/**
	 * Registered tools
	 *
	 * @var array
	 */
	private $tools = array();

	/**
	 * Registered resources
	 *
	 * @var array
	 */
	private $resources = array();

	/**
	 * Registered prompts
	 *
	 * @var array
	 */
	private $prompts = array();

	/**
	 * Registered brief metrics (declarative telemetry — no LLM in the loop).
	 *
	 * @var array
	 */
	private $brief_metrics = array();

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->manifest_data = array(
			'schema_version' => '1.0',
			'name'           => 'goldt-webmcp-bridge',
			'version'        => GOLDTWMCP_VERSION,
			'description'    => 'Goldnat AI Connect bridge for WordPress (Servio Protocol) — manage content, users, and e-commerce.',
			'api_version'    => 'v1',
			'capabilities'   => array(
				'tools'     => true,
				'resources' => false,
				'prompts'   => false,
			),
		);
	}

	/**
	 * Register a tool
	 *
	 * @param string $name Tool identifier.
	 * @param array  $config Tool configuration.
	 * @return bool
	 */
	public function register_tool( $name, $config ) {
		if ( empty( $name ) || empty( $config ) ) {
			return false;
		}

		// One owner per tool name (1.2.17): the FIRST module that registers a name is the one the REST
		// endpoint and the gateway execute (Tools_Endpoint::find_module_for_tool, get_all_tools), so the
		// manifest keeps that definition too. Before 1.2.17 a later same-named tool replaced the
		// description / schema here while the first one still ran (the listComments tool: Pro's schema
		// was advertised, the core handler executed).
		if ( isset( $this->tools[ $name ] ) ) {
			return false;
		}

		// Validate required fields.
		$required_fields = array( 'description', 'input_schema' );
		foreach ( $required_fields as $field ) {
			if ( ! isset( $config[ $field ] ) ) {
				return false;
			}
		}

		// Set defaults.
		$tool = array(
			'name'         => $name,
			'description'  => $config['description'],
			'input_schema' => $config['input_schema'],
		);

		// Optional fields.
		if ( isset( $config['examples'] ) ) {
			$tool['examples'] = $config['examples'];
		}

		if ( isset( $config['dangerous'] ) ) {
			$tool['dangerous'] = (bool) $config['dangerous'];
		}

		// Confirmation flow (1.2.13): "required" | "conditional"; absent = none.
		if ( isset( $config['confirmation'] ) && in_array( $config['confirmation'], array( 'required', 'conditional' ), true ) ) {
			$tool['confirmation'] = $config['confirmation'];
			$tool['risk']         = isset( $config['risk'] ) ? (string) $config['risk'] : 'destructive';
		}

		$this->tools[ $name ] = $tool;

		return true;
	}

	/**
	 * Register a resource
	 *
	 * @param string $uri Resource URI.
	 * @param array  $config Resource configuration.
	 * @return bool
	 */
	public function register_resource( $uri, $config ) {
		if ( empty( $uri ) || empty( $config ) ) {
			return false;
		}

		// Validate required fields.
		if ( ! isset( $config['name'] ) || ! isset( $config['description'] ) ) {
			return false;
		}

		$resource = array(
			'uri'         => $uri,
			'name'        => $config['name'],
			'description' => $config['description'],
		);

		// Optional fields.
		if ( isset( $config['mime_type'] ) ) {
			$resource['mime_type'] = $config['mime_type'];
		}

		$this->resources[ $uri ] = $resource;

		return true;
	}

	/**
	 * Register a prompt
	 *
	 * @param string $name Prompt identifier.
	 * @param array  $config Prompt configuration.
	 * @return bool
	 */
	public function register_prompt( $name, $config ) {
		if ( empty( $name ) || empty( $config ) ) {
			return false;
		}

		// Validate required fields.
		if ( ! isset( $config['description'] ) ) {
			return false;
		}

		$prompt = array(
			'name'        => $name,
			'description' => $config['description'],
		);

		// Optional fields.
		if ( isset( $config['arguments'] ) ) {
			$prompt['arguments'] = $config['arguments'];
		}

		$this->prompts[ $name ] = $prompt;

		return true;
	}

	/**
	 * Register a declarative brief metric.
	 *
	 * Brief metrics let goldnat.ai collect scalar values from named tools on a schedule,
	 * without a language model in the loop. Each entry declares WHICH tool to call, WHICH
	 * args to pass (with {{periodStart}}, {{periodEnd}}, {{timezone}} substituted per
	 * collection), and WHICH dotted path inside the JSON response holds the number.
	 *
	 * See docs-site/site-owners/manifest-format.md (brief section) for the full spec.
	 *
	 * @param array $config {
	 *     Metric configuration.
	 *
	 *     @type string $key         Required. Canonical dotted key, matching
	 *                               `^[a-z0-9]+(\.[a-z0-9_]+)+$`. E.g. `content.published.daily`.
	 *     @type string $tool        Required. Manifest tool name WITHOUT site prefix, e.g.
	 *                               `wordpress.getContentStats`.
	 *     @type array  $args        Optional. Constant args, may contain {{...}} placeholders.
	 *     @type string $valuePath   Required. Dotted path into the tool response — supports
	 *                               object keys and numeric array indices only. E.g. `data.published_count`.
	 *     @type string $unit        Optional. Free-form (max 24 chars). Currency codes
	 *                               (ILS/USD/EUR/GBP) are formatted as currency. Omit for pure counts.
	 *     @type string $granularity Optional. hour|day|week|month. Default: day.
	 * }
	 * @return bool
	 */
	public function register_brief_metric( $config ) {
		if ( ! is_array( $config ) ) {
			return false;
		}
		if ( empty( $config['key'] ) || empty( $config['tool'] ) || empty( $config['valuePath'] ) ) {
			return false;
		}
		if ( ! preg_match( '/^[a-z0-9]+(\.[a-z0-9_]+)+$/', (string) $config['key'] ) ) {
			return false;
		}

		$metric = array(
			'key'       => (string) $config['key'],
			'tool'      => (string) $config['tool'],
			'valuePath' => (string) $config['valuePath'],
		);

		if ( ! empty( $config['args'] ) && is_array( $config['args'] ) ) {
			$metric['args'] = $config['args'];
		}
		if ( isset( $config['unit'] ) && is_string( $config['unit'] ) && '' !== $config['unit'] ) {
			$metric['unit'] = substr( $config['unit'], 0, 24 );
		}
		if ( isset( $config['granularity'] )
			&& in_array( $config['granularity'], array( 'hour', 'day', 'week', 'month' ), true ) ) {
			$metric['granularity'] = $config['granularity'];
		}

		// Cap total metrics per manifest to 50 (matches goldnat.ai collector limit).
		// Re-registering an existing key is an override and never counts as new.
		if ( ! isset( $this->brief_metrics[ $metric['key'] ] ) && count( $this->brief_metrics ) >= 50 ) {
			return false;
		}

		// Later registrations for the same key win (allows overrides via filters).
		$this->brief_metrics[ $metric['key'] ] = $metric;

		return true;
	}

	/**
	 * Get all registered brief metrics.
	 *
	 * @return array
	 */
	public function get_brief_metrics() {
		return array_values( $this->brief_metrics );
	}

	/**
	 * Get all registered tools
	 *
	 * @return array
	 */
	public function get_tools() {
		return array_values( $this->tools );
	}

	/**
	 * Keep only the registry entries of the tools this manifest publishes.
	 *
	 * The tool registry (Tools_Endpoint::get_all_tools) also holds tools whose optional
	 * dependency is missing: they stay registered so a direct call gets a clean 424, but
	 * the manifest leaves them out (Capability-Aware Manifest v1). Every other list of
	 * tools (native MCP tools/list, WordPress Abilities) uses this filter so it offers
	 * exactly what the manifest offers.
	 *
	 * @param array<string,array> $registry Full tool name => registry entry.
	 * @return array<string,array> The published subset, in manifest order.
	 */
	public function published( array $registry ) {
		$out = array();
		foreach ( $this->tools as $t ) {
			$name = (string) ( $t['name'] ?? '' );
			if ( '' !== $name && isset( $registry[ $name ] ) ) {
				$out[ $name ] = $registry[ $name ];
			}
		}
		return $out;
	}

	/**
	 * Get all registered resources
	 *
	 * @return array
	 */
	public function get_resources() {
		return array_values( $this->resources );
	}

	/**
	 * Get all registered prompts
	 *
	 * @return array
	 */
	public function get_prompts() {
		return array_values( $this->prompts );
	}

	/**
	 * Build dynamic instructions for the AI agent based on registered tools and settings.
	 *
	 * @return string
	 */
	private function get_translation_instructions() {
		$provider = \get_option( 'goldtwmcp_translation_provider', 'ai_self' );

		if ( 'mymemory' === $provider ) {
			return "## TRANSLATION (translation.translate)\n"
				. 'Accepts text of ANY length — automatically split into chunks if needed. '
				. "Pass the full text without worrying about length.\n"
				. 'IMPORTANT: Translation uses the MyMemory free API, which is limited to ~5,000 characters/day. '
				. 'If you receive a quota_exceeded error, inform the user that the daily translation limit has been reached and suggest trying again tomorrow. '
				. "Use translation sparingly — prefer translating only what the user specifically asks for, not entire posts.\n\n";
		}

		if ( 'ai_self' === $provider ) {
			return "## TRANSLATION\n"
				. 'You have built-in translation capabilities. When the user asks you to translate content, '
				. 'translate it directly using your own language abilities — no external tool is needed. '
				. "You can translate between any languages.\n\n";
		}

		return '';
	}

	/**
	 * Agent instructions for tools that need the user's confirmation.
	 *
	 * @return string
	 */
	private function get_confirmation_instructions() {
		foreach ( $this->tools as $t ) {
			if ( isset( $t['confirmation'] ) ) {
				return "## ACTIONS THAT NEED THE USER'S CONFIRMATION\n"
					. 'Tools marked confirmation=required (or conditional) never run from your call alone. '
					. 'They answer HTTP 202 with code confirmation_required, a summary, a preview, confirm_url and confirmation_id. '
					. 'Tell the user what is waiting in the words of "summary" (one plain sentence written for the user, in their language; "user_message" is the same with what to do next), show the confirm_url, and say nothing has happened yet. '
					. 'Never show the user the "message" field - it is an instruction for you. '
					. 'Do not call the tool again on your own, do not loop, and never say it was done. '
					. 'When the user says they confirmed, call the same tool with the same arguments plus confirmation_id (or GET status_url): '
					. 'you then get the real result, marked confirmation.already_executed=true - the action ran exactly once and your call did not run it again. '
					. 'If you repeat the call without confirmation_id right after the user confirmed, you get that same stored result, not a new request; '
					. 'send "confirmation_new": true only when the user explicitly asks to do the very same thing a second time. '
					. "A rejected or expired confirmation is final - ask the user before starting again.\n\n";
			}
		}
		return '';
	}

	/**
	 * Generate complete WebMCP manifest
	 *
	 * @return array
	 */
	public function generate() {
		$manifest = $this->manifest_data;

		// Add tools if registered.
		if ( ! empty( $this->tools ) ) {
			$manifest['tools'] = $this->get_tools();
			// servio-audit-v1 (1.4.0): tools whose calls can be undone.
			foreach ( $manifest['tools'] as $i => $t ) {
				if ( Undo_Registry::has( (string) $t['name'] ) ) {
					$manifest['tools'][ $i ]['undo'] = 'available';
				}
			}
			// Action audit log + undo (top-level object: capabilities is a closed set).
			$manifest['audit'] = Audit_Log::manifest_block();
			// 1.6.0: site-level "read-only for AI" (top-level object, like audit).
			$manifest['site_policy'] = Read_Only_Mode::manifest_block();
			// Drafts-only for AI: same top-level object, its own key.
			if ( Drafts_Only_Mode::enabled() ) {
				$drafts_block                           = Drafts_Only_Mode::manifest_block();
				$manifest['site_policy']['drafts_only'] = true;
				$manifest['site_policy']['drafts_only_published_items'] = $drafts_block['published_items'];
				$manifest['site_policy']['drafts_only_message']         = $drafts_block['message'];
			}
		}

		// Build dynamic instructions for the AI agent.
		if ( ! empty( $this->tools ) ) {
			$tool_names               = array_map(
				function ( $t ) {
					return $t['name'];
				},
				$this->get_tools()
			);
			$site_name                = \get_bloginfo( 'name' );
			$manifest['instructions'] = "You have access to {$site_name} via Goldnat AI Connect.\n\n"
				. "## AVAILABLE TOOLS\n"
				. 'You have ONLY these tools: ' . implode( ', ', $tool_names ) . ".\n"
				. "Do NOT claim to have any capabilities beyond the tools listed above.\n\n"
				. "## SEARCH TIPS\n"
				. "- Empty search → returns latest content\n"
				. "- No results? Try removing filters or broadening date range\n"
				. "- 'Recent content' without date → try last week, then last month\n\n"
				. $this->get_translation_instructions()
				. $this->get_confirmation_instructions()
				. "\n## ACTIVITY LOG AND UNDO\n"
				. 'Every action you take is recorded in the site\'s AI activity log (the user and the site admin can see it). '
				. 'Each tool answer carries the header X-Servio-Audit-Id. If the user asks to take back something you did, '
				. 'call the listActionLog tool (undoable_only=true) and the undoAction tool with that audit_id. '
				. "Do not undo on your own initiative. E-mails, notifications, payments and permanent deletions cannot be undone — say so.\n";
		}

		// Confirmation flow descriptor (only when at least one tool needs the user's confirmation).
		$gated = array_values(
			array_filter(
				$this->get_tools(),
				static function ( $t ) {
					return isset( $t['confirmation'] );
				}
			)
		);
		if ( ! empty( $gated ) ) {
			// Top-level object (capabilities is a closed set in the Servio manifest schema).
			$manifest['confirmation'] = array(
				'flow'                => Confirmation::FLOW,
				'pending_status_code' => 202,
				'error_code'          => 'confirmation_required',
				'status_url_template' => \rest_url( 'goldt-webmcp-bridge/v1/confirmations/{confirmation_id}' ),
				'confirmed_by'        => 'user',
				'user_text'           => 'summary (one sentence for the user, in the user\'s language) and user_message; "message" is for the agent only',
				'duplicates'          => 'a pending request is reused; after the user confirmed, the same call returns the stored result (confirmation.already_executed) instead of a new request; "confirmation_new": true asks again on purpose',
				'autonomy'            => 'per-user, per-tool, per-client grant, revocable by the user',
				'ttl_seconds'         => Confirmation::DEFAULT_TTL,
				'confirm_page'        => Confirmation::page_url(),
				'tools'               => array_map(
					static function ( $t ) {
						return $t['name'];
					},
					$gated
				),
				// Confirmation v2 (1.3.0): inline approval + grant tokens for a SIGNED client
				// runtime (headers only). Same shape as the XenForo core.
				'version'             => 2,
			) + Grant_Policy::manifest_block();
		}

		// Add resources if registered.
		if ( ! empty( $this->resources ) ) {
			$manifest['resources'] = $this->get_resources();
		}

		// Add prompts if registered.
		if ( ! empty( $this->prompts ) ) {
			$manifest['prompts']                 = $this->get_prompts();
			$manifest['capabilities']['prompts'] = true;
		}

		// Add the brief section — the declarative telemetry contract with
		// goldnat.ai (see manifest-format.md). Emitted only when at least one
		// metric is registered AND points at a tool that is actually in this
		// manifest; invalid metrics were already rejected at registration.
		$brief_metrics = array_values(
			array_filter(
				$this->get_brief_metrics(),
				function ( $metric ) {
					return isset( $this->tools[ $metric['tool'] ] );
				}
			)
		);
		if ( ! empty( $brief_metrics ) ) {
			$manifest['brief'] = array( 'metrics' => $brief_metrics );
		}

		// Add server info.
		$manifest['server'] = array(
			'url'         => \home_url( '/api/aiconnect-tools' ),
			'description' => 'Goldnat AI Connect for WordPress — Servio Protocol API',
		);

		// Add authentication info.
		$site_url    = \get_site_url();
		$scopes_data = \GoldtWebMCP\OAuth\Scopes::get_all_scopes();
		$scopes      = array();
		foreach ( $scopes_data as $scope => $data ) {
			$scopes[ $scope ] = $data['description'];
		}

		// Build the list of OAuth clients registered in the database so AI agents
		// can discover which client_id values are accepted by this site.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Constant query, table name from $wpdb->prefix; manifest is generated per-request.
		$rows               = $wpdb->get_results(
			"SELECT client_id, client_name FROM {$wpdb->prefix}goldtwmcp_oauth_clients WHERE client_id NOT LIKE 'cimd-%' AND client_id NOT LIKE 'app-%' ORDER BY client_name",
			ARRAY_A
		);
		$registered_clients = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				$registered_clients[ $r['client_id'] ] = $r['client_name'];
			}
		}

		$manifest['auth'] = array(
			'type'                  => 'oauth2',
			'flow'                  => 'authorization_code',
			'authorization_url'     => $site_url . '/?goldtwmcp_oauth_authorize',
			'token_url'             => \home_url( '/api/aiconnect-oauth' ),
			// RFC 7009 token revocation. Platforms that hold tokens on a user's
			// behalf (e.g. goldnat) call this when access is cut on their side.
			'revocation_url'        => \rest_url( 'goldt-webmcp-bridge/v1/oauth/revoke' ),
			// Legacy key kept for older clients; same endpoint.
			'revoke_url'            => \rest_url( 'goldt-webmcp-bridge/v1/oauth/revoke' ),
			'pkce_required'         => true,
			'code_challenge_method' => 'S256',
			'redirect_uri'          => 'urn:ietf:wg:oauth:2.0:oob',
			'scopes'                => $scopes,
			'registered_clients'    => $registered_clients,
		);

		// Native remote MCP endpoint (1.4.0, servio-mcp-v1): the URL an MCP client connects to.
		if ( \GoldtWebMCP\MCP\Mcp_Metadata::enabled() ) {
			$manifest['mcp'] = array(
				'endpoint'                    => \GoldtWebMCP\MCP\Mcp_Metadata::endpoint_url(),
				'transport'                   => 'streamable-http',
				'protocol_versions'           => array_merge( array( \GoldtWebMCP\MCP\Mcp_Server::MODERN_VERSION ), \GoldtWebMCP\MCP\Mcp_Server::LEGACY_VERSIONS ),
				'protected_resource_metadata' => \GoldtWebMCP\MCP\Mcp_Metadata::prm_url(),
				'issuer'                      => \GoldtWebMCP\MCP\Mcp_Metadata::issuer(),
				'client_id_metadata_document' => \GoldtWebMCP\MCP\Mcp_Metadata::cimd_enabled(),
			);
		}

		// Add usage instructions.
		$manifest['usage'] = array(
			'tools_endpoint' => \home_url( '/api/aiconnect-tools?name={tool_name}' ),
			'example'        => \home_url( '/api/aiconnect-tools?name=wordpress.searchPosts' ),
			'method'         => 'POST',
			'headers'        => array(
				'Authorization' => 'Bearer {access_token}',
				'Content-Type'  => 'application/json',
			),
		);

		return \apply_filters( 'goldtwmcp_manifest', $manifest );
	}

	/**
	 * Generate manifest as JSON
	 *
	 * @param bool $pretty Pretty print JSON.
	 * @return string
	 */
	public function generate_json( $pretty = false ) {
		$manifest = $this->generate();
		$options  = $pretty ? JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES : JSON_UNESCAPED_SLASHES;
		return wp_json_encode( $manifest, $options );
	}

	/**
	 * Set manifest metadata
	 *
	 * @param string $key Metadata key.
	 * @param mixed  $value Metadata value.
	 * @return void
	 */
	public function set_metadata( $key, $value ) {
		$allowed_keys = array( 'name', 'version', 'description', 'schema_version', 'api_version' );

		if ( in_array( $key, $allowed_keys, true ) ) {
			$this->manifest_data[ $key ] = $value;
		}
	}

	/**
	 * Get manifest metadata
	 *
	 * @param string $key Metadata key (optional).
	 * @return mixed
	 */
	public function get_metadata( $key = null ) {
		if ( null === $key ) {
			return $this->manifest_data;
		}

		return isset( $this->manifest_data[ $key ] ) ? $this->manifest_data[ $key ] : null;
	}
}
