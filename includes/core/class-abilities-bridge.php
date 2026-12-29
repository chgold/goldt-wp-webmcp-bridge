<?php
/**
 * WordPress Abilities API bridge (1.4.0): every Goldnat tool — core and installed add-ons —
 * registered as a WordPress Ability in the "goldnat" category.
 *
 * @package GoldtWebMCP
 * @since   1.4.0
 */

namespace GoldtWebMCP\Core;

use GoldtWebMCP\MCP\Mcp_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the published tools (the manifest's list, definitions from
 * Tools_Endpoint::get_all_tools — core and every add-on registered through the core) as
 * WordPress Abilities, so the WordPress MCP Adapter,
 * the core AI Client and any Abilities API consumer can see and run our tools.
 *
 * One path, no second permission system:
 *   permission_callback  signed-in user + Tool_Gateway::check_access() — the in-process
 *                        access layers (blocked user, capability behind the tool's scope).
 *                        Licence / edition: a tool of an unlicensed add-on is not in the
 *                        registry, so it is not an Ability either. The tool's own content
 *                        checks (SEC-25 view checks, current_user_can on the object) run
 *                        inside execution, as the same user.
 *   execute_callback     Tool_Gateway::call() — the same executor, audit row (channel
 *                        "abilities"), the user's REST rate-limit bucket and the confirmation
 *                        gate. A destructive / financial tool NEVER runs from an Ability
 *                        call: it answers WP_Error confirmation_required with the confirm URL
 *                        the user opens on this site. Nothing auto-confirms.
 *
 * Only when the Abilities API exists (WordPress 6.9+): feature-detected with function_exists,
 * so older WordPress versions load the plugin as before. Admin switch on
 * "Connect AI apps" (option goldtwmcp_abilities_enabled, default on).
 *
 * @since 1.4.0
 */
class Abilities_Bridge {

	/** Option: expose our tools as WordPress Abilities ('1', default) or not ('0'). */
	const OPT_ENABLED = 'goldtwmcp_abilities_enabled';

	/** Ability category slug and ability namespace. */
	const CATEGORY = 'goldnat';

	/** Audit channel + in-process caller name of an Ability call. */
	const CHANNEL = 'abilities';
	const CALLER  = 'wp-abilities';

	/** JSON Schema types the WordPress validator accepts. */
	const WP_TYPES = array( 'array', 'object', 'string', 'number', 'integer', 'boolean', 'null' );

	/**
	 * Tools endpoint (the tool registry).
	 *
	 * @var \GoldtWebMCP\API\Tools_Endpoint
	 */
	private $endpoint;

	/**
	 * Manifest (what this site publishes: a tool whose dependency is missing on this site is
	 * registered for a clean 424 but left out of the manifest — Capability-Aware Manifest v1).
	 *
	 * @var Manifest|null
	 */
	private $manifest;

	/**
	 * Gateway (the executor + access layers).
	 *
	 * @var Tool_Gateway
	 */
	private $gateway;

	/**
	 * Ability name => full tool name, for what this request registered.
	 *
	 * @var array<string,string>
	 */
	private $map = array();

	/**
	 * Did WordPress open the Abilities registry (our register_abilities() ran)?
	 *
	 * @var bool
	 */
	private $opened = false;

	/**
	 * Guard: sync() is running.
	 *
	 * @var bool
	 */
	private $syncing = false;

	/**
	 * Constructor.
	 *
	 * @param \GoldtWebMCP\API\Tools_Endpoint $endpoint Tool registry.
	 * @param Tool_Gateway                    $gateway  Executor.
	 * @param Manifest|null                   $manifest Published tool list (null = every registered tool).
	 */
	public function __construct( $endpoint, Tool_Gateway $gateway, $manifest = null ) {
		$this->endpoint = $endpoint;
		$this->gateway  = $gateway;
		$this->manifest = $manifest;
	}

	/**
	 * The tools to offer: the registry entries of the tools the manifest publishes.
	 *
	 * @return array<string,array> Full tool name => get_all_tools() entry.
	 */
	public function tools() {
		$all = $this->endpoint->get_all_tools();
		return $this->manifest ? $this->manifest->published( $all ) : $all;
	}

	/**
	 * Does this WordPress have the Abilities API?
	 *
	 * @return bool
	 */
	public static function api_available() {
		return function_exists( 'wp_register_ability' ) && function_exists( 'wp_register_ability_category' );
	}

	/**
	 * Is exposure switched on (admin option, then the goldtwmcp_abilities_enabled filter)?
	 *
	 * @return bool
	 */
	public static function enabled() {
		/**
		 * Filter: expose Goldnat tools as WordPress Abilities (overrides the admin option).
		 *
		 * @since 1.4.0
		 * @param bool $enabled Option value.
		 */
		return (bool) \apply_filters( 'goldtwmcp_abilities_enabled', '0' !== (string) \get_option( self::OPT_ENABLED, '1' ) );
	}

	/**
	 * Hooks (nothing at all without the Abilities API or with the switch off).
	 *
	 * @return void
	 */
	public function init() {
		if ( ! self::api_available() || ! self::enabled() ) {
			return;
		}
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
		// Tools registered after the registry was opened become Abilities too (sync()).
		add_action( 'goldtwmcp_tool_registered', array( $this, 'sync' ), 10, 1 );
		add_action( 'goldtwmcp_module_registered', array( $this, 'sync' ), 10, 0 );
		add_action( 'init', array( $this, 'sync' ), PHP_INT_MAX, 0 );
		add_action( 'wp_loaded', array( $this, 'sync' ), 21, 0 );
	}

	/**
	 * The "goldnat" category.
	 *
	 * @return void
	 */
	public function register_category() {
		if ( function_exists( 'wp_has_ability_category' ) && \wp_has_ability_category( self::CATEGORY ) ) {
			return;
		}
		\wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Goldnat AI Connect', 'goldt-webmcp-bridge' ),
				'description' => __( 'Site tools of Goldnat AI Connect and its installed add-ons. Each runs as the signed-in user, within that user\'s own permissions; actions that delete things or move money wait for the user\'s own approval on this site, and every call is in the AI activity log.', 'goldt-webmcp-bridge' ),
			)
		);
	}

	/**
	 * Every published tool as an Ability.
	 *
	 * Add-ons publish tools whose dependency is optional to the manifest on wp_loaded
	 * (Capability-Aware Manifest v1). When the Abilities registry starts earlier (a plugin
	 * asks for abilities during init), every registered tool is offered now and the ones the
	 * manifest does not publish are removed again on wp_loaded — so the final list equals
	 * the manifest either way.
	 *
	 * WordPress fires this action once, the first time anybody asks for abilities. A tool
	 * that is registered after that moment (an add-on that can only decide on `init` which
	 * tools it has — the Elementor add-on's V4 tools on init 20, while the MCP Adapter opens
	 * the registry on init 20 under WP-CLI) is added by sync(), see there.
	 *
	 * @return void
	 */
	public function register_abilities() {
		$this->opened = true;
		$early        = ! \did_action( 'wp_loaded' );
		$this->add_missing( $early ? $this->endpoint->get_all_tools() : $this->tools() );
		if ( $early ) {
			add_action( 'wp_loaded', array( $this, 'prune_unpublished' ), 20 );
		}
	}

	/**
	 * Register the Abilities that are missing for these tools (never one twice).
	 *
	 * Every Ability gets the same arguments (ability_args()): the permission callback and the
	 * execute callback of the shared gateway — a tool added late is gated exactly like one
	 * added at the start.
	 *
	 * @since 1.7.0 (unreleased, after 1.7.0)
	 * @param array<string,array> $tools Full tool name => get_all_tools() entry.
	 * @return int How many were added.
	 */
	private function add_missing( array $tools ) {
		$added = 0;
		foreach ( $tools as $tool => $def ) {
			$name = self::ability_name( (string) $tool );
			if ( '' === $name || isset( $this->map[ $name ] ) ) {
				continue; // Not representable, or two tools map to one name: the first one wins (as in the registry).
			}
			if ( function_exists( 'wp_has_ability' ) && \wp_has_ability( $name ) ) {
				continue;
			}
			$ability = $this->register_one( $name, $this->ability_args( (string) $tool, (array) $def ) );
			if ( $ability ) {
				$this->map[ $name ] = (string) $tool;
				++$added;
			}
		}
		return $added;
	}

	/**
	 * Register one Ability. WordPress accepts wp_register_ability() only while its
	 * wp_abilities_api_init action runs; afterwards the same registry is used directly
	 * (wp_register_ability() itself only checks the moment and calls this method).
	 *
	 * @since 1.7.0 (unreleased, after 1.7.0)
	 * @param string $name Ability name.
	 * @param array  $args wp_register_ability() arguments.
	 * @return object|null The Ability, or null.
	 */
	private function register_one( $name, array $args ) {
		if ( \doing_action( 'wp_abilities_api_init' ) ) {
			return \wp_register_ability( $name, $args );
		}
		if ( ! class_exists( '\WP_Abilities_Registry' ) ) {
			return null;
		}
		$registry = \WP_Abilities_Registry::get_instance();
		return $registry && is_callable( array( $registry, 'register' ) ) ? $registry->register( $name, $args ) : null;
	}

	/**
	 * Bring the Abilities in line with the tools once more: add the ones of tools that were
	 * registered after WordPress opened the Abilities registry.
	 *
	 * WordPress opens the registry once, on the first request for abilities, and our tools
	 * were taken at that moment only — a tool an add-on registered later in the same request
	 * was in the tool list (manifest, our MCP endpoint) but was no Ability. Called whenever a
	 * tool or a module is registered (Module_Base::register_tool(),
	 * Tools_Endpoint::register_module()) and again at the end of `init` and on wp_loaded, so
	 * a late tool is an Ability from the moment it exists. Does nothing until the registry
	 * was opened (register_abilities() then takes everything), and never opens it itself.
	 *
	 * @since 1.7.0 (unreleased, after 1.7.0)
	 * @param string $only Full name of the one tool that was just registered ('' = look at all).
	 * @return int How many Abilities were added.
	 */
	public function sync( $only = '' ) {
		if ( ! $this->opened || $this->syncing || ! self::enabled() ) {
			return 0;
		}
		$this->syncing = true;
		try {
			// Before wp_loaded every registered tool is offered (the unpublished ones are removed
			// on wp_loaded, as for the first round); from wp_loaded on only what the manifest publishes.
			$tools = \did_action( 'wp_loaded' ) ? $this->tools() : $this->endpoint->get_all_tools();
			if ( is_string( $only ) && '' !== $only ) {
				// A tool of a module that is not in the registry yet is taken when the module is added.
				$tools = isset( $tools[ $only ] ) ? array( $only => $tools[ $only ] ) : array();
			}
			return $this->add_missing( $tools );
		} finally {
			$this->syncing = false;
		}
	}

	/**
	 * On wp_loaded: add what was registered late, and remove the abilities of tools the
	 * manifest does not publish (a missing optional dependency on this site).
	 *
	 * @return void
	 */
	public function prune_unpublished() {
		$this->sync();
		$published = $this->tools();
		foreach ( $this->map as $name => $tool ) {
			if ( ! isset( $published[ $tool ] ) ) {
				if ( \wp_has_ability( $name ) ) {
					\wp_unregister_ability( $name );
				}
				unset( $this->map[ $name ] );
			}
		}
	}

	/**
	 * Ability names registered in this request (ability name => tool name).
	 *
	 * @return array<string,string>
	 */
	public function registered() {
		return $this->map;
	}

	/**
	 * Ability name of a tool: "{module}.getPost" → "goldnat/{module}-get-post", "{module}_admin.listPlugins"
	 * → "goldnat/{module}-admin-list-plugins", "listACFFields" → "list-acf-fields".
	 * Empty when the result is not a valid ability name.
	 *
	 * @param string $tool Full tool name.
	 * @return string
	 */
	public static function ability_name( $tool ) {
		$slug = (string) preg_replace( '/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '-', (string) $tool );
		$slug = strtolower( (string) preg_replace( '/[^A-Za-z0-9]+/', '-', $slug ) );
		$slug = trim( (string) preg_replace( '/-+/', '-', $slug ), '-' );
		if ( '' === $slug ) {
			return '';
		}
		$name = self::CATEGORY . '/' . $slug;
		return preg_match( '/^[a-z0-9-]+\/[a-z0-9-]+$/', $name ) ? $name : '';
	}

	/**
	 * The wp_register_ability() arguments for one tool.
	 *
	 * @param string $tool Full tool name.
	 * @param array  $def  get_all_tools() entry.
	 * @return array
	 */
	public function ability_args( $tool, array $def ) {
		$scope = (string) ( $def['required_scope'] ?? 'write' );
		$conf  = isset( $def['confirmation'] ) && is_array( $def['confirmation'] ) ? $def['confirmation'] : null;
		$read  = 'read' === $scope;

		$annotations = array(
			'readonly'    => $read,
			// Same rule as the native MCP endpoint (destructiveHint).
			'destructive' => ! $read && ( null !== $conf || in_array( $scope, array( 'delete', 'admin' ), true ) ),
			'idempotent'  => $read ? true : null,
		);

		$description = trim( (string) ( $def['description'] ?? '' ) );
		if ( '' === $description ) {
			$description = Mcp_Server::title_of( $tool );
		}

		$meta = array(
			'annotations'  => $annotations,
			// Exposure only — it never grants execution; permission_callback + the gateway decide.
			'show_in_rest' => true,
			'public'       => true,
			'mcp'          => array(
				'public' => true,
				'type'   => 'tool',
			),
			'goldnat'      => array(
				'tool'         => $tool,
				'scope'        => $scope,
				'confirmation' => $conf ? ( is_callable( $conf['required'] ?? null ) ? 'conditional' : 'required' ) : 'none',
				'risk'         => $conf ? (string) ( $conf['risk'] ?? 'destructive' ) : '',
			),
		);

		/**
		 * Filter: the Ability metadata of one Goldnat tool (for example to keep write tools out
		 * of MCP with meta.mcp.public = false). Exposure only — permissions are not affected.
		 *
		 * @since 1.4.0
		 * @param array  $meta Ability meta.
		 * @param string $tool Full tool name.
		 * @param array  $def  Registry entry.
		 */
		$meta = (array) \apply_filters( 'goldtwmcp_ability_meta', $meta, $tool, $def );

		return array(
			'label'               => Mcp_Server::title_of( $tool ),
			'description'         => $description,
			'category'            => self::CATEGORY,
			'input_schema'        => self::input_schema( isset( $def['input_schema'] ) && is_array( $def['input_schema'] ) ? $def['input_schema'] : array(), null !== $conf ),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'The tool result: the same JSON the Goldnat tool endpoint returns for this tool.',
			),
			'execute_callback'    => function ( $input = null ) use ( $tool ) {
				return $this->execute( $tool, $input );
			},
			'permission_callback' => function () use ( $tool ) {
				// The Abilities API passes the prepared input; the access decision does not depend on it.
				return $this->permission( $tool );
			},
			'meta'                => $meta,
		);
	}

	/**
	 * Our tool schema as an Ability input schema: object at the root, the confirmation
	 * arguments for a gated tool (same as the native MCP endpoint), `default: {}` so a call
	 * without input means "no arguments", empty "properties" maps dropped, every property
	 * typed (the WordPress validator needs a type), and "format" removed — the arguments
	 * must reach our executor exactly as our other transports pass them (WordPress would
	 * otherwise rewrite text-field / uri values before our own validation).
	 *
	 * @param array $schema Tool input_schema.
	 * @param bool  $gated  Tool needs the user's confirmation.
	 * @return array
	 */
	public static function input_schema( array $schema, $gated ) {
		if ( $gated ) {
			$props = isset( $schema['properties'] ) && is_array( $schema['properties'] ) ? $schema['properties'] : array();
			if ( ! isset( $props['confirmation_id'] ) ) {
				$props['confirmation_id'] = array(
					'type'        => 'string',
					'pattern'     => '^conf_[a-z0-9]{32}$',
					'description' => 'Only after the user says they confirmed on the site: the confirmation_id you got with confirmation_required. It reports the result; it never runs the action by itself.',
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
		$schema         = self::wp_schema( $schema, true );
		$schema['type'] = 'object';
		if ( ! array_key_exists( 'default', $schema ) ) {
			$schema['default'] = array();
		}
		return $schema;
	}

	/**
	 * Recursive part of input_schema().
	 *
	 * @param array $node Schema node.
	 * @param bool  $root Root node.
	 * @return array
	 */
	private static function wp_schema( array $node, $root = false ) {
		unset( $node['format'] );
		$typed = isset( $node['type'] ) && ( is_string( $node['type'] ) ? in_array( $node['type'], self::WP_TYPES, true ) : is_array( $node['type'] ) );
		if ( ! $root && ! $typed && ! isset( $node['anyOf'] ) && ! isset( $node['oneOf'] ) ) {
			$node['type'] = self::WP_TYPES; // Any JSON value (the tool validates it itself).
		}
		if ( is_array( $node['type'] ?? null ) ) {
			$node['type'] = array_values( array_intersect( $node['type'], self::WP_TYPES ) );
			if ( empty( $node['type'] ) ) {
				$node['type'] = self::WP_TYPES;
			}
		}
		if ( isset( $node['properties'] ) ) {
			if ( ! is_array( $node['properties'] ) || empty( $node['properties'] ) ) {
				unset( $node['properties'] );
			} else {
				foreach ( $node['properties'] as $key => $sub ) {
					$node['properties'][ $key ] = self::wp_schema( is_array( $sub ) ? $sub : array() );
				}
			}
		}
		if ( isset( $node['required'] ) && is_array( $node['required'] ) ) {
			$node['required'] = array_values( array_filter( $node['required'], 'is_string' ) );
			if ( empty( $node['required'] ) ) {
				unset( $node['required'] );
			}
		}
		if ( isset( $node['items'] ) && is_array( $node['items'] ) && array_values( $node['items'] ) !== $node['items'] ) {
			$node['items'] = self::wp_schema( $node['items'] );
		}
		foreach ( array( 'anyOf', 'oneOf' ) as $k ) {
			if ( isset( $node[ $k ] ) && is_array( $node[ $k ] ) ) {
				foreach ( $node[ $k ] as $i => $sub ) {
					$node[ $k ][ $i ] = self::wp_schema( is_array( $sub ) ? $sub : array() );
				}
			}
		}
		if ( isset( $node['additionalProperties'] ) && is_array( $node['additionalProperties'] ) ) {
			$node['additionalProperties'] = self::wp_schema( $node['additionalProperties'] );
		}
		return $node;
	}

	/**
	 * Permission callback: a signed-in user (as our REST tool endpoint requires) + the
	 * gateway's access layers for this tool. No rate count, no audit row (the Abilities API
	 * also asks this when it only lists abilities).
	 *
	 * @param string $tool Full tool name.
	 * @return bool|\WP_Error
	 */
	public function permission( $tool ) {
		if ( ! self::enabled() ) {
			return new \WP_Error( 'goldtwmcp_abilities_disabled', __( 'The site administrator has turned off Goldnat tools for WordPress Abilities.', 'goldt-webmcp-bridge' ), array( 'status' => 403 ) );
		}
		if ( ! \is_user_logged_in() ) {
			return new \WP_Error( 'no_user', __( 'Sign in to use this tool.', 'goldt-webmcp-bridge' ), array( 'status' => 401 ) );
		}
		$access = $this->gateway->check_access( $tool );
		if ( ! $access['allowed'] && Read_Only_Mode::LAYER === $access['layer'] ) {
			// 1.6.0: the same clear refusal as the tool and MCP endpoints.
			return Read_Only_Mode::error();
		}
		if ( ! $access['allowed'] ) {
			return new \WP_Error(
				'not_found' === $access['layer'] ? 'tool_not_found' : 'access_denied',
				'not_found' === $access['layer'] ? 'Tool not found' : 'Access denied (' . $access['layer'] . ')',
				array( 'status' => 'not_found' === $access['layer'] ? 404 : 403 )
			);
		}
		return true;
	}

	/**
	 * Execute callback: the tool through the gateway, as the current user.
	 *
	 * @param string $tool  Full tool name.
	 * @param mixed  $input Prepared input.
	 * @return array|\WP_Error
	 */
	public function execute( $tool, $input ) {
		if ( is_object( $input ) ) {
			$input = json_decode( (string) \wp_json_encode( $input ), true );
		}
		$args = is_array( $input ) ? $input : array();

		Audit_Log::set_channel( self::CHANNEL );
		try {
			$out = $this->gateway->call(
				$tool,
				$args,
				array(
					'channel'     => self::CHANNEL,
					'caller'      => self::CALLER,
					// The user's own REST bucket: switching transport never buys more calls.
					'rate_shared' => true,
				)
			);
		} finally {
			Audit_Log::set_channel( '' );
		}
		return self::to_ability_result( $out );
	}

	/**
	 * A gateway result as an Ability result (array) or WP_Error.
	 *
	 * @param array $out Tool_Gateway::call() result.
	 * @return array|\WP_Error
	 */
	public static function to_ability_result( array $out ) {
		$audit_id = (string) ( $out['audit_id'] ?? '' );
		if ( ! empty( $out['success'] ) ) {
			return is_array( $out['result'] ?? null ) ? $out['result'] : array();
		}

		if ( 202 === (int) ( $out['status'] ?? 0 ) && isset( $out['confirmation'] ) && is_array( $out['confirmation'] ) ) {
			$c       = $out['confirmation'];
			$summary = rtrim( (string) ( $c['summary'] ?? '' ), '.' );
			$message = 'Not executed: this action needs the user\'s own confirmation. '
				. ( '' !== $summary ? 'Waiting: "' . $summary . '". ' : '' )
				. 'Ask the user to open ' . (string) ( $c['confirm_url'] ?? '' ) . ' (signed in to the site) to approve or decline. '
				. 'Do not call it again on your own and do not say it was done. When the user says they confirmed, call it again with the same input plus confirmation_id "' . (string) ( $c['confirmation_id'] ?? '' ) . '" to get the result.';
			return new \WP_Error(
				'confirmation_required',
				$message,
				array(
					'status'       => 202,
					'confirmation' => $c,
					'audit_id'     => $audit_id,
				)
			);
		}

		$data = array( 'status' => (int) ( $out['status'] ?? 400 ) );
		if ( '' !== $audit_id ) {
			$data['audit_id'] = $audit_id;
		}
		if ( isset( $out['retry_after'] ) ) {
			$data['retry_after'] = (int) $out['retry_after'];
		}
		if ( isset( $out['error'] ) && is_array( $out['error'] ) ) {
			return new \WP_Error( (string) ( $out['error']['code'] ?? 'tool_error' ), (string) ( $out['error']['message'] ?? '' ), $data );
		}
		// A tool that answered { success: false, … } without a WP_Error.
		$result         = is_array( $out['result'] ?? null ) ? $out['result'] : array();
		$data['result'] = $result;
		$code           = isset( $result['code'] ) && is_string( $result['code'] ) ? $result['code'] : 'tool_error';
		$message        = isset( $result['message'] ) && is_string( $result['message'] ) ? $result['message'] : ( isset( $result['error'] ) && is_string( $result['error'] ) ? $result['error'] : 'The tool reported a failure.' );
		return new \WP_Error( $code, $message, $data );
	}
}
