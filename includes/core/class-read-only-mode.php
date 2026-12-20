<?php
/**
 * Site-level "read-only for AI" switch.
 *
 * @package GoldtWebMCP
 */

namespace GoldtWebMCP\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One switch for the whole site: when it is on, AI agents can still read, but every
 * tool that changes something (any tool whose required_scope is not `read`, in the
 * core, in Goldnat AI Connect Pro and in every add-on) is refused before it runs —
 * no change, no pending confirmation, one audit row with layer `read_only`.
 *
 * Enforced server-side in the shared executor, on every entrance:
 *   - REST tool endpoint and the native MCP endpoint (Tools_Endpoint::dispatch_inner),
 *   - in-process gateway + WordPress Abilities (Tool_Gateway::denied_layer),
 *   - the confirmed run of an action the user confirms later (Confirmation::execute_as_confirmed),
 *   - Module_Base::run_tool (defence in depth, for a module called directly).
 *
 * Default (1.6.0): ON for a new install (activation on a site that never had the plugin),
 * OFF for a site that upgrades (behaviour unchanged). Option `goldtwmcp_ai_read_only`
 * ('1' / '0'); filter `goldtwmcp_ai_read_only`; constant GOLDTWMCP_AI_READ_ONLY (true / false)
 * forces it for hosts and staging copies.
 *
 * @since 1.6.0
 */
class Read_Only_Mode {

	const OPTION = 'goldtwmcp_ai_read_only';
	const CODE   = 'ai_read_only';
	const LAYER  = 'read_only';
	const STATUS = 403;

	/**
	 * Set to '1' the first time an administrator changes the switch himself (Settings page or the
	 * admin notice). Until then an upgraded site that is off is "off because it was updated" (1.6.1).
	 */
	const OPT_CHOSEN = 'goldtwmcp_ai_read_only_chosen';

	/**
	 * Is the site in read-only mode for AI?
	 *
	 * @return bool
	 */
	public static function enabled() {
		if ( defined( 'GOLDTWMCP_AI_READ_ONLY' ) ) {
			$on = (bool) GOLDTWMCP_AI_READ_ONLY;
		} else {
			$on = '1' === (string) \get_option( self::OPTION, '0' );
		}
		/**
		 * Filter the site-level read-only switch for AI agents.
		 *
		 * @since 1.6.0
		 * @param bool $on True = every write tool is refused.
		 */
		return (bool) \apply_filters( 'goldtwmcp_ai_read_only', $on );
	}

	/**
	 * Is the setting forced by the constant (the admin checkbox cannot change it)?
	 *
	 * @return bool
	 */
	public static function forced() {
		return defined( 'GOLDTWMCP_AI_READ_ONLY' );
	}

	/**
	 * Save the switch (admin settings page only — never reachable from a tool).
	 *
	 * @param bool $on New value.
	 * @return void
	 */
	public static function set( $on ) {
		\update_option( self::OPTION, $on ? '1' : '0' );
	}

	/**
	 * Is the switch decided outside the admin screens — by the constant or by a filter? Then no
	 * screen of the plugin may offer to change it (1.6.1).
	 *
	 * @return bool
	 */
	public static function decided_elsewhere() {
		return self::forced() || \has_filter( 'goldtwmcp_ai_read_only' );
	}

	/**
	 * Save the switch as an administrator's own choice (Settings page, admin notice). Records that
	 * the administrator decided when the value really changes, so a deliberate "off" is never
	 * mistaken for "off because the site was updated" (1.6.1).
	 *
	 * @param bool $on New value.
	 * @return void
	 */
	public static function save_admin_choice( $on ) {
		$before = (string) \get_option( self::OPTION, '' );
		self::set( $on );
		if ( ( $on ? '1' : '0' ) !== $before ) {
			\update_option( self::OPT_CHOSEN, '1' );
		}
	}

	/**
	 * Is the switch off only because the site was updated from a version without it (1.6.0 keeps
	 * writes allowed on upgrade) — stored off, never changed by an administrator, and not decided
	 * by the constant or a filter? (1.6.1)
	 *
	 * @return bool
	 */
	public static function off_after_upgrade() {
		if ( self::decided_elsewhere() ) {
			return false;
		}
		return '0' === (string) \get_option( self::OPTION, '' ) && '1' !== (string) \get_option( self::OPT_CHOSEN, '0' );
	}

	/**
	 * Does a tool with this definition change anything? Everything that is not
	 * declared `read` counts as a write (fail closed, same rule as the audit log).
	 *
	 * @param array $def Tool definition (required_scope).
	 * @return bool
	 */
	public static function is_write( array $def ) {
		return 'read' !== (string) ( $def['required_scope'] ?? 'write' );
	}

	/**
	 * Would the switch refuse this tool?
	 *
	 * @param array $def Tool definition.
	 * @return bool
	 */
	public static function blocks( array $def ) {
		return self::is_write( $def ) && self::enabled();
	}

	/**
	 * The message an agent (and through it the user) reads.
	 *
	 * @return string
	 */
	public static function message() {
		return 'This site is in read-only mode for AI: an administrator has turned off changes by AI agents '
			. '(Goldnat AI Connect > Settings > "Read-only for AI"). Nothing was changed. '
			. 'Reading still works. To allow changes, an administrator must turn the switch off.';
	}

	/**
	 * The refusal as a WP_Error (403, code ai_read_only).
	 *
	 * @return \WP_Error
	 */
	public static function error() {
		return new \WP_Error(
			self::CODE,
			self::message(),
			array(
				'status' => self::STATUS,
				'layer'  => self::LAYER,
			)
		);
	}

	/**
	 * Manifest block: tells the agent up front that writes are off.
	 *
	 * @return array
	 */
	public static function manifest_block() {
		return array(
			'read_only' => self::enabled(),
			'message'   => self::enabled() ? 'Read-only for AI is on: tools that change something are refused (403 ai_read_only).' : '',
		);
	}

	/**
	 * Activation: a new install starts read-only; an existing install keeps its value.
	 *
	 * @param bool $fresh True when the site never had the plugin (no stored version / install time).
	 * @return void
	 */
	public static function on_activate( $fresh ) {
		\add_option( self::OPTION, $fresh ? '1' : '0' );
	}

	/**
	 * Upgrade from a version without the switch: keep today's behaviour (off).
	 *
	 * @return void
	 */
	public static function on_upgrade() {
		\add_option( self::OPTION, '0' );
	}
}
