<?php
/**
 * Public content types and fields the post tools may list (feature/sector-tools, after 1.7.0).
 *
 * The tools listPosts and searchPosts can list a public content type other than "post" (a property, a course,
 * a car model …) and filter it by taxonomy terms and fields. The rules are the site's own:
 * only content types WordPress shows to every visitor (public + publicly queryable), only public
 * taxonomies of that type, and only fields the site already publishes through the WordPress REST
 * API (registered with show_in_rest) or that the administrator listed on the settings page.
 * Nothing is listed by default.
 *
 * @package GoldtWebMCP
 */

namespace GoldtWebMCP\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Listable post types, filterable taxonomies and readable fields.
 */
class Content_Fields {

	/** Option: list of array{key: string, label: string} (the administrator's allow-list). */
	const OPTION = 'goldtwmcp_content_fields';

	/** Most keys the list holds. */
	const MAX_KEYS = 30;

	/** Longest value returned for one field (characters). */
	const MAX_VALUE_LENGTH = 500;

	/**
	 * Content types with their own tools and their own visibility rules: never listed through the
	 * post tools (pages and media have their tools; a shop's products follow the shop's catalog rules).
	 *
	 * @var string[]
	 */
	const OWN_TOOLS = array( 'page', 'attachment', 'product', 'product_variation' );

	/**
	 * Keys never read, whatever the list says: edit locks and WordPress internals.
	 *
	 * @var string[]
	 */
	const NEVER = array( '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_trash_meta_status', '_wp_trash_meta_time', '_wp_desired_post_slug', '_wp_page_template', '_wp_attached_file', '_wp_attachment_metadata', '_pingme', '_encloseme' );

	/**
	 * The content type a listing may show, or null. The same answer for a type that does not exist
	 * and one that is not public, so the answer does not reveal which content types the site has.
	 *
	 * @param string $name       Post type name.
	 * @param bool   $for_search True when the call carries a search text: the site search leaves out
	 *                           types marked "exclude from search", so does the tool.
	 * @return \WP_Post_Type|null
	 */
	public static function listable_type( $name, $for_search = false ) {
		$name = sanitize_key( (string) $name );
		if ( '' === $name || in_array( $name, self::OWN_TOOLS, true ) ) {
			return null;
		}
		$type = get_post_type_object( $name );
		if ( ! $type || ! $type->public || ! $type->publicly_queryable ) {
			return null;
		}
		if ( $for_search && $type->exclude_from_search ) {
			return null;
		}
		/**
		 * Filters whether the post tools may list a public content type.
		 *
		 * @param bool          $listable True for a public, publicly queryable type.
		 * @param \WP_Post_Type $type     The content type.
		 */
		return apply_filters( 'goldtwmcp_listable_post_type', true, $type ) ? $type : null;
	}

	/**
	 * Names of the content types a listing may show.
	 *
	 * @param bool $for_search See listable_type().
	 * @return string[]
	 */
	public static function listable_types( $for_search = false ) {
		$out = array();
		foreach ( get_post_types( array( 'public' => true ) ) as $name ) {
			if ( self::listable_type( $name, $for_search ) ) {
				$out[] = $name;
			}
		}
		return $out;
	}

	/**
	 * May a listing of $post_type be filtered by this taxonomy? Only a public taxonomy attached to
	 * the type (what the site's own archive pages and the REST API offer to every visitor).
	 *
	 * @param string $taxonomy  Taxonomy name.
	 * @param string $post_type Post type name.
	 * @return bool
	 */
	public static function taxonomy_allowed( $taxonomy, $post_type ) {
		$tax = get_taxonomy( $taxonomy );
		return $tax && $tax->public && $tax->publicly_queryable && is_object_in_taxonomy( $post_type, $taxonomy );
	}

	/**
	 * Names of the taxonomies a listing of $post_type may be filtered by.
	 *
	 * @param string $post_type Post type name.
	 * @return string[]
	 */
	public static function taxonomies( $post_type ) {
		$out = array();
		foreach ( get_object_taxonomies( $post_type ) as $taxonomy ) {
			if ( self::taxonomy_allowed( $taxonomy, $post_type ) ) {
				$out[] = $taxonomy;
			}
		}
		return $out;
	}

	/**
	 * May this key be on the administrator's list at all?
	 *
	 * @param string $key Meta key.
	 * @return bool
	 */
	public static function key_allowed( $key ) {
		if ( '' === $key || strlen( $key ) > 191 || in_array( $key, self::NEVER, true ) ) {
			return false;
		}
		return ! preg_match( '/pass(word)?|secret|token|api[_-]?key|licen[cs]e/i', $key );
	}

	/**
	 * The administrator's allow-list: meta key => label.
	 *
	 * @return array<string, string>
	 */
	public static function allowlist() {
		$out = array();
		foreach ( (array) get_option( self::OPTION, array() ) as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['key'] ) || ! is_string( $row['key'] ) || ! self::key_allowed( $row['key'] ) ) {
				continue;
			}
			$out[ $row['key'] ] = isset( $row['label'] ) && is_string( $row['label'] ) && '' !== $row['label'] ? $row['label'] : $row['key'];
			if ( count( $out ) >= self::MAX_KEYS ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Fields of $post_type a listing may show and filter: meta the site registered for the REST API
	 * (show_in_rest, for this type or for every type) plus the administrator's list. Key => label.
	 *
	 * @param string $post_type Post type name.
	 * @return array<string, string>
	 */
	public static function fields( $post_type ) {
		$out = array();
		foreach ( array( '', $post_type ) as $subtype ) {
			foreach ( (array) get_registered_meta_keys( 'post', $subtype ) as $key => $args ) {
				if ( ! empty( $args['show_in_rest'] ) && self::key_allowed( (string) $key ) ) {
					$out[ (string) $key ] = (string) $key;
				}
			}
		}
		return self::allowlist() + $out;
	}

	/**
	 * Parse the settings textarea: one field per line, "meta_key | Label" (the label is optional).
	 *
	 * @param string $text Raw textarea text (already unslashed).
	 * @return array<int, array{key: string, label: string}>
	 */
	public static function parse_lines( $text ) {
		$rows = array();
		$seen = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
			$parts = explode( '|', $line, 2 );
			$key   = trim( sanitize_text_field( $parts[0] ) );
			if ( ! self::key_allowed( $key ) || isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$label        = isset( $parts[1] ) ? trim( sanitize_text_field( $parts[1] ) ) : '';
			$rows[]       = array(
				'key'   => $key,
				'label' => '' !== $label ? $label : $key,
			);
			if ( count( $rows ) >= self::MAX_KEYS ) {
				break;
			}
		}
		return $rows;
	}

	/**
	 * The text of the settings textarea for the saved list.
	 *
	 * @return string
	 */
	public static function lines() {
		$lines = array();
		foreach ( self::allowlist() as $key => $label ) {
			$lines[] = $key === $label ? $key : $key . ' | ' . $label;
		}
		return implode( "\n", $lines );
	}

	/**
	 * The readable fields of one post that have a value, as plain text.
	 *
	 * @param \WP_Post $post Post the user may read.
	 * @return array<int, array{key: string, label: string, value: string}>
	 */
	public static function values( $post ) {
		$out = array();
		foreach ( self::fields( $post->post_type ) as $key => $label ) {
			$value = self::plain( get_post_meta( $post->ID, $key, true ) );
			if ( '' === $value ) {
				continue;
			}
			$out[] = array(
				'key'   => $key,
				'label' => $label,
				'value' => $value,
			);
		}
		return $out;
	}

	/**
	 * A stored meta value as short plain text ('' when it is empty or not a plain value).
	 *
	 * @param mixed $value Stored value.
	 * @return string
	 */
	private static function plain( $value ) {
		if ( is_array( $value ) ) {
			$parts = array();
			foreach ( $value as $v ) {
				if ( ! is_scalar( $v ) ) {
					return '';
				}
				$parts[] = (string) $v;
			}
			$value = implode( ', ', $parts );
		}
		if ( is_bool( $value ) ) {
			$value = $value ? '1' : '';
		}
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = trim( wp_strip_all_tags( (string) $value ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, self::MAX_VALUE_LENGTH ) : substr( $value, 0, self::MAX_VALUE_LENGTH );
	}
}
