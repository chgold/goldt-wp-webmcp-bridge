<?php
/**
 * OAuth scopes class file.
 *
 * @package GoldtWebMCP
 */

namespace GoldtWebMCP\OAuth;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages available OAuth scopes and their descriptions.
 *
 * @package GoldtWebMCP
 */
class Scopes {

	/**
	 * Get all available OAuth scopes with labels and descriptions.
	 *
	 * @return array
	 */
	public static function get_all_scopes() {
		$scopes = array(
			'read'         => array(
				'label'       => __( 'Read content', 'goldt-webmcp-bridge' ),
				'description' => __( 'Read posts, pages, and other content', 'goldt-webmcp-bridge' ),
			),
			'write'        => array(
				'label'       => __( 'Write content', 'goldt-webmcp-bridge' ),
				'description' => __( 'Create and update posts and pages', 'goldt-webmcp-bridge' ),
			),
			'delete'       => array(
				'label'       => __( 'Delete content', 'goldt-webmcp-bridge' ),
				'description' => __( 'Delete posts and pages', 'goldt-webmcp-bridge' ),
			),
			'manage_users' => array(
				'label'       => __( 'Manage users', 'goldt-webmcp-bridge' ),
				'description' => __( 'View and manage user accounts', 'goldt-webmcp-bridge' ),
			),
			'admin'        => array(
				'label'       => __( 'Site administration', 'goldt-webmcp-bridge' ),
				'description' => __( 'Use administrator-only tools: change site-wide settings, create users and change user roles. Only granted to users who can manage the site (manage_options), and every tool still checks the matching WordPress capability on each call.', 'goldt-webmcp-bridge' ),
			),
		);
		foreach ( self::get_addon_scopes() as $key => $def ) {
			$scopes[ $key ] = array(
				'label'       => $def['label'],
				'description' => $def['description'],
				'addon'       => true,
			);
		}
		return $scopes;
	}

	/**
	 * The built-in scopes (an add-on cannot replace one). Every other scope exists only
	 * while an add-on brings it (get_addon_scopes()).
	 */
	const BUILT_IN = array( 'read', 'write', 'delete', 'manage_users', 'admin' );

	/**
	 * Names an add-on may not take: the built-in scopes and the OpenID / OAuth standard ones.
	 */
	const RESERVED = array( 'read', 'write', 'delete', 'manage_users', 'admin', 'offline_access', 'openid', 'profile', 'email' );

	/**
	 * Scopes an add-on brings for its own tools (filter goldtwmcp_addon_scopes).
	 *
	 * An add-on scope is for tools that fit none of the built-in levels — for example a
	 * shop customer's action on their OWN cart: not `read` (it changes something) and not
	 * `write` (a customer account holds no editing capability). It is asked for by the
	 * app, shown on the consent screen with the add-on's own label, given only to a user
	 * who holds one of its capabilities (default: `read`, i.e. any account with a role on
	 * this site — never a guest), and checked again on every call like every other scope.
	 * A scope whose capability list is empty or names `exist` (which every visitor holds)
	 * is ignored; the personal token (connection prompt) never carries an add-on scope.
	 * A token without it cannot call the add-on's tool: a read-only token stays read-only.
	 *
	 * @return array<string,array{label:string,description:string,capabilities:array<int,string>}>
	 */
	public static function get_addon_scopes() {
		/**
		 * Filter the scopes add-ons bring.
		 *
		 * @param array $scopes key => array( 'label' => string, 'description' => string,
		 *                      'capabilities' => string[] any-of, default array( 'read' ) ).
		 *                      The key: lowercase letters, digits and underscores, 3–31 characters.
		 */
		$raw = apply_filters( 'goldtwmcp_addon_scopes', array() );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $key => $def ) {
			$key = (string) $key;
			if ( ! preg_match( '/^[a-z][a-z0-9_]{2,30}$/', $key ) || in_array( $key, self::RESERVED, true ) || ! is_array( $def ) ) {
				continue;
			}
			$label = trim( wp_strip_all_tags( (string) ( $def['label'] ?? '' ) ) );
			if ( '' === $label ) {
				continue;
			}
			// The capability list (any-of). Not given at all → `read` (an account with a role).
			// Given but unusable → the scope is refused, never silently widened: an empty
			// list, an empty or non-string entry, or `exist` (WordPress grants `exist` to
			// everyone, a signed-out visitor included).
			if ( array_key_exists( 'capabilities', $def ) ) {
				$caps = self::clean_capabilities( $def['capabilities'] );
				if ( null === $caps ) {
					continue;
				}
			} else {
				$caps = array( 'read' );
			}
			$out[ $key ] = array(
				'label'        => $label,
				'description'  => trim( wp_strip_all_tags( (string) ( $def['description'] ?? '' ) ) ),
				'capabilities' => $caps,
			);
		}
		return $out;
	}

	/**
	 * A usable any-of capability list for an add-on scope, or null when it is not one.
	 *
	 * Every entry must be a real capability name: a non-empty string that is not `exist`
	 * (held by everyone, guests included). One bad entry refuses the whole list — an
	 * any-of list is as wide as its widest entry.
	 *
	 * @param mixed $caps What the add-on gave.
	 * @return array<int,string>|null
	 */
	private static function clean_capabilities( $caps ) {
		if ( ! is_array( $caps ) || ! $caps ) {
			return null;
		}
		$out = array();
		foreach ( $caps as $cap ) {
			if ( ! is_string( $cap ) ) {
				return null;
			}
			$cap = trim( $cap );
			if ( '' === $cap || 'exist' === strtolower( $cap ) ) {
				return null;
			}
			$out[] = $cap;
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Is this a scope an add-on brought?
	 *
	 * @param string $scope Scope identifier.
	 * @return bool
	 */
	public static function is_addon_scope( $scope ) {
		$addon = self::get_addon_scopes();
		return isset( $addon[ (string) $scope ] );
	}

	/**
	 * Capability a WordPress user must hold to be granted, and to use, the
	 * `admin` scope.
	 *
	 * @return string
	 */
	public static function get_admin_capability() {
		/**
		 * Filter the WordPress capability required for the `admin` OAuth scope.
		 *
		 * @param string $capability Default 'manage_options'.
		 */
		$cap = apply_filters( 'goldtwmcp_admin_scope_capability', 'manage_options' );
		return is_string( $cap ) && '' !== $cap ? $cap : 'manage_options';
	}

	/**
	 * WordPress capabilities that gate the privileged scopes.
	 *
	 * A user is entitled to a gated scope only while holding AT LEAST ONE of
	 * the listed capabilities. The same map is used at grant time (consent /
	 * authorization code) and again on every tool call, so an OAuth client —
	 * whichever AI product it is — can never act beyond the WordPress user's
	 * own permissions. `read` is not gated (individual tools check their own
	 * capabilities, e.g. read_post).
	 *
	 * `write` (since 1.2.12) needs at least one editing capability — content,
	 * comments, media, terms, menus, settings or a shop's products/orders — so a
	 * subscriber or shop customer gets a read-only token, as with the connection
	 * prompt. Every write tool still checks its own WordPress capability on
	 * each call; this is the second, token-level line.
	 *
	 * A scope an add-on brings is gated by the add-on's own capability list and is
	 * granted in ONE place only: the consent screen, where the user reads the
	 * add-on's words for it. The connection prompt (personal token) carries the
	 * built-in scopes only — a shop customer's personal token stays read-only.
	 * A scope that is neither built-in nor brought by an active add-on is refused
	 * everywhere (user_can_use_scope()).
	 *
	 * @return array<string,array<int,string>> Scope => any-of capability list.
	 */
	public static function get_scope_capabilities() {
		$map = array(
			'write'        => array(
				'edit_posts',
				'edit_pages',
				'upload_files',
				'moderate_comments',
				'manage_categories',
				'edit_theme_options',
				'manage_options',
				'edit_products',
				'manage_woocommerce',
				'edit_shop_orders',
				'edit_shop_payments',
			),
			'delete'       => array( 'delete_posts', 'delete_pages' ),
			'manage_users' => array( 'list_users', 'edit_users' ),
		);

		/**
		 * Filter the any-of capability lists that gate the `write`, `delete`
		 * and `manage_users` OAuth scopes (an add-on whose staff role has none
		 * of the listed capabilities adds its own here). The `admin` scope is
		 * controlled by the separate goldtwmcp_admin_scope_capability filter.
		 *
		 * @param array $map Scope => array of capabilities (any-of).
		 */
		$map = apply_filters( 'goldtwmcp_scope_capabilities', $map );
		$map = is_array( $map ) ? $map : array();

		$map['admin'] = array( self::get_admin_capability() );

		// An add-on scope is always gated by its own capability list (never left "ungated").
		foreach ( self::get_addon_scopes() as $key => $def ) {
			$map[ $key ] = $def['capabilities'];
		}

		return $map;
	}

	/**
	 * Whether a user currently holds the WordPress capability behind a scope.
	 *
	 * A built-in scope that is not gated (`read`) returns true. A scope that is neither
	 * built-in nor brought by an add-on that is active right now is DENIED (after 1.7.0):
	 * a name nobody defines gates nothing, so it must not open anything either — this is
	 * what stops a token that still carries the scope of a deactivated or unlicensed
	 * add-on, and a tool registered with a mistyped scope.
	 *
	 * @param string $scope   Scope identifier.
	 * @param int    $user_id WordPress user ID.
	 * @return bool
	 */
	public static function user_can_use_scope( $scope, $user_id ) {
		if ( ! is_string( $scope ) || '' === $scope ) {
			return false;
		}
		$map = self::get_scope_capabilities();

		if ( ! isset( $map[ $scope ] ) ) {
			return in_array( $scope, self::BUILT_IN, true );
		}

		foreach ( (array) $map[ $scope ] as $cap ) {
			if ( is_string( $cap ) && '' !== $cap && user_can( (int) $user_id, $cap ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Drop scopes the given user is not entitled to receive.
	 *
	 * `write`, `delete`, `manage_users` and `admin` are removed for users who lack the
	 * matching WordPress capability (see get_scope_capabilities()), so a user
	 * who approves a consent request asking for more than they can do simply
	 * receives a token capped at their own permissions.
	 *
	 * @param array $scopes  Requested scopes.
	 * @param int   $user_id WordPress user ID.
	 * @return array
	 */
	public static function filter_for_user( $scopes, $user_id ) {
		$scopes = array_values( array_unique( array_map( 'strval', (array) $scopes ) ) );

		return array_values(
			array_filter(
				$scopes,
				static function ( $scope ) use ( $user_id ) {
					return self::user_can_use_scope( $scope, $user_id );
				}
			)
		);
	}

	/**
	 * Get human-readable label for a scope.
	 *
	 * @param string $scope Scope identifier.
	 * @return string
	 */
	public static function get_scope_label( $scope ) {
		$scopes = self::get_all_scopes();
		return isset( $scopes[ $scope ]['label'] ) ? $scopes[ $scope ]['label'] : ucfirst( $scope );
	}

	/**
	 * Get description for a scope.
	 *
	 * @param string $scope Scope identifier.
	 * @return string
	 */
	public static function get_scope_description( $scope ) {
		$scopes = self::get_all_scopes();
		return isset( $scopes[ $scope ]['description'] ) ? $scopes[ $scope ]['description'] : '';
	}

	/**
	 * Validate whether a scope is recognized.
	 *
	 * @param string $scope Scope identifier to validate.
	 * @return bool
	 */
	public static function validate_scope( $scope ) {
		$scopes = self::get_all_scopes();
		return isset( $scopes[ $scope ] );
	}
}
