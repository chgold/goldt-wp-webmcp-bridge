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
 * Read tools only, by default (option goldtwmcp_abilities_mode: read_only | all):
 * whoever runs an Ability — the MCP server of another plugin, an AI feature of WordPress, the
 * Abilities REST route — comes WITHOUT a token of ours, so the connection's scopes, the
 * approved-apps list and our consent screen never saw that caller. Our own entrances (the REST
 * tool endpoint and the MCP endpoint) do not pass through here: they call
 * Tools_Endpoint::dispatch() with a Bearer token, and the token's scopes decide. So every
 * execution that reaches this class "came through another plugin", and in read_only mode
 *   - a tool that is not `read` (Read_Only_Mode::is_write — the classification the scopes use)
 *     is not registered as an Ability at all (absent from every listing), and
 *   - the gateway refuses it anyway (layer abilities_read_only, 403) if it is reached —
 *     a direct call of the execute callback, or the mode changed during the request.
 * Refusals at the permission step are written to the AI activity log (channel "abilities")
 * when they belong to an execution attempt, never when a consumer only lists abilities.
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

	/** Option: which tools other plugins get through WordPress Abilities ('read_only', default | 'all'). */
	const OPT_MODE      = 'goldtwmcp_abilities_mode';
	const MODE_READ     = 'read_only';
	const MODE_ALL      = 'all';
	const OPT_CHOSEN    = 'goldtwmcp_abilities_mode_chosen';
	const OPT_ORIGIN    = 'goldtwmcp_abilities_guard_origin';
	const ORIGIN_FRESH  = 'fresh';
	const ORIGIN_UPDATE = 'upgrade';

	/** Refusal of a write tool in read_only mode. */
	const CODE   = 'abilities_read_only';
	const LAYER  = 'abilities_read_only';
	const STATUS = 403;

	/** Route of the Abilities REST "run" controller (group 1 = ability name). */
	const REST_RUN_PATTERN = '#^/wp-abilities/v1/abilities/([a-zA-Z0-9\-/]+?)/run$#';

	/**
	 * Abilities WordPress reported as invoked (wp_ability_invoked, WordPress 7.1+) and whose
	 * permission callback has not run yet: ability name => true.
	 *
	 * @var array<string,bool>
	 */
	private static $invoked = array();

	/**
	 * Ability the current REST request asks to run ('' = none).
	 *
	 * @var string
	 */
	private static $rest_run = '';

	/**
	 * Refusals already written in this request (tool + arguments + user), so one attempt is one row
	 * although WordPress may ask the permission callback again (the REST "Allow" header).
	 *
	 * @var array<string,bool>
	 */
	private static $logged = array();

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
	 * Which tools do other plugins get through WordPress Abilities: 'read_only' (default — also
	 * for a site that never saved the setting, so an update is read-only too) or 'all'.
	 *
	 * @since 1.8.0
	 * @return string
	 */
	public static function mode() {
		$mode = self::MODE_ALL === (string) \get_option( self::OPT_MODE, self::MODE_READ ) ? self::MODE_ALL : self::MODE_READ;
		/**
		 * Filter: the tools other plugins get through WordPress Abilities ('read_only' | 'all').
		 * Any other value means 'read_only'.
		 *
		 * @since 1.8.0
		 * @param string $mode Option value.
		 */
		$mode = \apply_filters( 'goldtwmcp_abilities_mode', $mode );
		return self::MODE_ALL === $mode ? self::MODE_ALL : self::MODE_READ;
	}

	/**
	 * Are only read tools offered through WordPress Abilities?
	 *
	 * @since 1.8.0
	 * @return bool
	 */
	public static function read_only() {
		return self::MODE_READ === self::mode();
	}

	/**
	 * Is the mode decided by code (the filter), so the admin screen cannot change it?
	 *
	 * @since 1.8.0
	 * @return bool
	 */
	public static function mode_decided_elsewhere() {
		return (bool) \has_filter( 'goldtwmcp_abilities_mode' );
	}

	/**
	 * Save the administrator's own choice (the "Connect AI apps (MCP)" page only — never reachable
	 * from a tool).
	 *
	 * @since 1.8.0
	 * @param string $choice 'off' | 'read_only' | 'all'.
	 * @return void
	 */
	public static function save_admin_choice( $choice ) {
		$choice = (string) $choice;
		\update_option( self::OPT_ENABLED, 'off' === $choice ? '0' : '1' );
		if ( 'off' !== $choice ) {
			\update_option( self::OPT_MODE, self::MODE_ALL === $choice ? self::MODE_ALL : self::MODE_READ );
		}
		\update_option( self::OPT_CHOSEN, '1' );
	}

	/**
	 * Activation: remember whether this site starts with the read-only default (a new install)
	 * or had the plugin before it (an update — the administrator gets a one-time notice).
	 *
	 * @since 1.8.0
	 * @param bool $fresh True when the site never had the plugin.
	 * @return void
	 */
	public static function on_activate( $fresh ) {
		\add_option( self::OPT_ORIGIN, $fresh ? self::ORIGIN_FRESH : self::ORIGIN_UPDATE );
	}

	/**
	 * Update from a version that offered every tool as an Ability: the mode is not stored, so it
	 * is read_only from now on (the safer default); the origin marker lets the notice explain it.
	 *
	 * @since 1.8.0
	 * @return void
	 */
	public static function on_upgrade() {
		\add_option( self::OPT_ORIGIN, self::ORIGIN_UPDATE );
	}

	/**
	 * Did this site have the plugin before the read-only default (so the default changed what
	 * other plugins can run)? A site without the marker never went through an activation of a
	 * version that has it: it is an updated site.
	 *
	 * @since 1.8.0
	 * @return bool
	 */
	public static function changed_by_update() {
		return self::ORIGIN_FRESH !== (string) \get_option( self::OPT_ORIGIN, self::ORIGIN_UPDATE );
	}

	/**
	 * The refusal an agent — and through it the site owner — reads.
	 *
	 * @since 1.8.0
	 * @return string
	 */
	public static function read_only_message() {
		return __( 'Not executed: this site offers only tools that read to other plugins through WordPress Abilities, and this tool changes something. Nothing was changed. To allow it, a site administrator can open Goldnat AI Connect > Connect AI apps (MCP) > "Tools through other plugins (WordPress Abilities)" and choose "All tools". Connections made through Goldnat AI Connect itself are not affected by this setting.', 'goldt-webmcp-bridge' );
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
		// Telling an execution attempt from a listing probe (see is_execution_attempt()).
		add_action( 'wp_ability_invoked', array( __CLASS__, 'on_ability_invoked' ), 10, 1 );
		add_filter( 'rest_request_before_callbacks', array( $this, 'on_rest_request' ), 10, 3 );
	}

	/**
	 * Should this tool be registered as an Ability? In read_only mode a tool that changes
	 * something is left out, so no consumer lists it as something it could run.
	 *
	 * @since 1.8.0
	 * @param array $def Registry entry (required_scope).
	 * @return bool
	 */
	public static function offers( array $def ) {
		return ! ( self::read_only() && Read_Only_Mode::is_write( array( 'required_scope' => $def['required_scope'] ?? 'write' ) ) );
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
	 * Register the Abilities that are missing for these tools (never one twice, never one the
	 * read-only default hides).
	 *
	 * Every Ability gets the same arguments (ability_args()): the permission callback and the
	 * execute callback of the shared gateway — a tool added late is gated exactly like one
	 * added at the start.
	 *
	 * @since 1.8.0
	 * @param array<string,array> $tools Full tool name => get_all_tools() entry.
	 * @return int How many were added.
	 */
	private function add_missing( array $tools ) {
		$added = 0;
		foreach ( $tools as $tool => $def ) {
			if ( ! self::offers( (array) $def ) ) {
				continue; // Read tools only (the default): a write tool is no Ability at all.
			}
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
	 * @since 1.8.0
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
	 * @since 1.8.0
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
			// Drafts-only for AI: the optional acknowledge_live argument, while it is in use.
			'input_schema'        => self::input_schema( Drafts_Only_Mode::listed_schema( isset( $def['input_schema'] ) && is_array( $def['input_schema'] ) ? $def['input_schema'] : array(), $def ), null !== $conf ),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => 'The tool result: the same JSON the Goldnat tool endpoint returns for this tool.',
			),
			'execute_callback'    => function ( $input = null ) use ( $tool ) {
				return $this->execute( $tool, $input );
			},
			'permission_callback' => function ( $input = null ) use ( $tool ) {
				// The Abilities API passes the prepared input; the access decision does not depend
				// on it — it only goes into the activity-log row of a refused attempt.
				return $this->permission( $tool, $input );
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
	 * gateway's access layers for this tool. No rate count.
	 *
	 * The Abilities API also asks this when a consumer only lists abilities, so a refusal is
	 * written to the activity log only when it belongs to an execution attempt
	 * (is_execution_attempt()); a refusal for a visitor who is not signed in is never stored
	 * (anyone could fill the table — the same rule as our own endpoints).
	 *
	 * @param string $tool  Full tool name.
	 * @param mixed  $input Prepared input (only for the activity-log row of a refusal).
	 * @return bool|\WP_Error
	 */
	public function permission( $tool, $input = null ) {
		$tool   = (string) $tool;
		$denial = $this->denial( $tool );
		if ( null === $denial ) {
			unset( self::$invoked[ self::ability_name( $tool ) ] );
			return true;
		}
		if ( \is_user_logged_in() && self::is_execution_attempt( self::ability_name( $tool ) ) ) {
			$this->log_refusal( $tool, $input, $denial['error'], $denial['layer'] );
		}
		return $denial['error'];
	}

	/**
	 * Why the current user may not run $tool as an Ability, or null.
	 *
	 * @since 1.8.0
	 * @param string $tool Full tool name.
	 * @return array{error: \WP_Error, layer: string}|null
	 */
	private function denial( $tool ) {
		if ( ! self::enabled() ) {
			return array(
				'error' => new \WP_Error( 'goldtwmcp_abilities_disabled', __( 'The site administrator has turned off Goldnat tools for WordPress Abilities.', 'goldt-webmcp-bridge' ), array( 'status' => 403 ) ),
				'layer' => 'abilities_disabled',
			);
		}
		if ( ! \is_user_logged_in() ) {
			return array(
				'error' => new \WP_Error( 'no_user', __( 'Sign in to use this tool.', 'goldt-webmcp-bridge' ), array( 'status' => 401 ) ),
				'layer' => 'guest',
			);
		}
		$access = $this->gateway->check_access( $tool, array( 'channel' => self::CHANNEL ) );
		if ( $access['allowed'] ) {
			return null;
		}
		$layer = (string) $access['layer'];
		if ( Read_Only_Mode::LAYER === $layer ) {
			// 1.6.0: the same clear refusal as the tool and MCP endpoints.
			return array(
				'error' => Read_Only_Mode::error(),
				'layer' => $layer,
			);
		}
		if ( self::LAYER === $layer ) {
			return array(
				'error' => new \WP_Error(
					self::CODE,
					self::read_only_message(),
					array(
						'status' => self::STATUS,
						'layer'  => self::LAYER,
					)
				),
				'layer' => $layer,
			);
		}
		return array(
			'error' => new \WP_Error(
				'not_found' === $layer ? 'tool_not_found' : 'access_denied',
				'not_found' === $layer ? 'Tool not found' : 'Access denied (' . $layer . ')',
				array( 'status' => 'not_found' === $layer ? 404 : 403 )
			),
			'layer' => $layer,
		);
	}

	/**
	 * One activity-log row for a refused execution attempt (channel "abilities", the same fields
	 * as a refusal on our own endpoints). Once per tool + arguments + user in a request.
	 *
	 * @since 1.8.0
	 * @param string    $tool  Full tool name.
	 * @param mixed     $input Input of the attempt.
	 * @param \WP_Error $error The refusal.
	 * @param string    $layer Refusing layer.
	 * @return string Audit id ('' when not stored).
	 */
	private function log_refusal( $tool, $input, \WP_Error $error, $layer ) {
		if ( is_object( $input ) ) {
			$input = json_decode( (string) \wp_json_encode( $input ), true );
		}
		$args = is_array( $input ) ? $input : array();
		$key  = md5( $tool . '|' . (int) \get_current_user_id() . '|' . (string) \wp_json_encode( $args ) . '|' . $layer );
		if ( isset( self::$logged[ $key ] ) ) {
			return '';
		}
		self::$logged[ $key ] = true;
		$data                 = $error->get_error_data();
		$status               = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 403;
		$before               = Confirmation::get_context();
		Audit_Log::set_channel( self::CHANNEL );
		Confirmation::set_context( 'inprocess', self::CALLER );
		try {
			$id = Audit_Log::record_denied( $tool, $args, (string) $error->get_error_code(), $status, (string) $layer );
			Audit_Log::take_last_audit_id();
		} finally {
			Audit_Log::set_channel( '' );
			Confirmation::set_context( (string) ( $before['channel'] ?? '' ), (string) ( $before['client_id'] ?? '' ), is_array( $before ) ? $before : array() );
		}
		return (string) $id;
	}

	/**
	 * WordPress 7.1+: an ability's execute() started (fires before the permission check).
	 *
	 * @since 1.8.0
	 * @param string $name Ability name.
	 * @return void
	 */
	public static function on_ability_invoked( $name ) {
		$name = (string) $name;
		if ( 0 === strpos( $name, self::CATEGORY . '/' ) ) {
			self::$invoked[ $name ] = true;
		}
	}

	/**
	 * The Abilities REST route "…/abilities/{name}/run": the request IS an execution attempt.
	 * When it names a tool that is no Ability only because of the read-only mode, the user gets
	 * our clear refusal (and one activity-log row) instead of WordPress's bare "not found".
	 *
	 * @since 1.8.0
	 * @param mixed            $response Result so far.
	 * @param array            $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public function on_rest_request( $response, $handler, $request ) {
		if ( ! $request instanceof \WP_REST_Request || ! preg_match( self::REST_RUN_PATTERN, (string) $request->get_route(), $m ) ) {
			return $response;
		}
		self::$rest_run = (string) $m[1];
		if ( \is_wp_error( $response ) || 0 !== strpos( self::$rest_run, self::CATEGORY . '/' ) || ! \is_user_logged_in() ) {
			return $response;
		}
		if ( ! self::read_only() || ( function_exists( 'wp_has_ability' ) && \wp_has_ability( self::$rest_run ) ) ) {
			return $response;
		}
		foreach ( $this->tools() as $tool => $def ) {
			if ( self::ability_name( (string) $tool ) !== self::$rest_run ) {
				continue;
			}
			// Only when the read-only mode is the ONE thing in the way (it is the gateway's last
			// layer): a user who could not use the tool anyway keeps WordPress's "not found".
			$denial = $this->denial( (string) $tool );
			if ( null !== $denial && self::LAYER === $denial['layer'] ) {
				$input = $request->get_json_params();
				$this->log_refusal( (string) $tool, is_array( $input ) && isset( $input['input'] ) ? $input['input'] : $request->get_param( 'input' ), $denial['error'], self::LAYER );
				return $denial['error'];
			}
			break;
		}
		return $response;
	}

	/**
	 * Is the permission callback running for an EXECUTION attempt of this ability (not for a
	 * consumer that only lists abilities and asks which ones the user may run)?
	 *
	 *   1. WordPress 7.1+ fired wp_ability_invoked for it (WP_Ability::execute() started);
	 *   2. the request is the Abilities REST "run" route of this ability;
	 *   3. the call stack contains WP_Ability::execute() (WordPress 6.9 / 7.0, no action yet) or
	 *      the WordPress MCP Adapter's tools/call path, which checks the permission itself
	 *      before it executes.
	 * Anything else is treated as a listing probe and not logged. Limit: a consumer that checks
	 * the permission on its own before calling execute(), and is not one of the above, is seen
	 * as a probe — the filter goldtwmcp_abilities_execution_attempt lets it be recognised.
	 *
	 * @since 1.8.0
	 * @param string $ability Ability name.
	 * @return bool
	 */
	public static function is_execution_attempt( $ability ) {
		$ability = (string) $ability;
		$attempt = false;
		if ( isset( self::$invoked[ $ability ] ) ) {
			unset( self::$invoked[ $ability ] );
			$attempt = true;
		} elseif ( '' !== self::$rest_run && self::$rest_run === $ability ) {
			$attempt = true;
		} else {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Reads class / function names of the call stack only (no arguments), and only when a call is refused.
			foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 40 ) as $frame ) {
				$class = isset( $frame['class'] ) ? ltrim( (string) $frame['class'], '\\' ) : '';
				if ( ( 'WP_Ability' === $class && 'execute' === $frame['function'] )
					|| 'WP\\MCP\\Handlers\\Tools\\ToolsHandler' === $class
					|| 'WP\\MCP\\Abilities\\ExecuteAbilityAbility' === $class ) {
					$attempt = true;
					break;
				}
			}
		}
		/**
		 * Filter: is this permission check part of an execution attempt (true) or a listing probe?
		 * Only attempts are written to the AI activity log.
		 *
		 * @since 1.8.0
		 * @param bool   $attempt Detected value.
		 * @param string $ability Ability name.
		 */
		return (bool) \apply_filters( 'goldtwmcp_abilities_execution_attempt', $attempt, $ability );
	}

	/**
	 * Tests only: forget what this request recorded about invocations and logged refusals.
	 *
	 * @since 1.8.0
	 * @return void
	 */
	public static function reset_request_state() {
		self::$invoked  = array();
		self::$rest_run = '';
		self::$logged   = array();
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
