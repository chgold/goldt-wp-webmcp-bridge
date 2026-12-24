<?php
/**
 * Core module providing WordPress content tools.
 *
 * @package GoldtWebMCP
 */

namespace GoldtWebMCP\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/trait-core-id-guard.php';

/**
 * Core module for WordPress posts, pages, and user tools.
 *
 * @package GoldtWebMCP
 */
class Core_Module extends Module_Base {

	use Core_Id_Guard;

	/**
	 * Module name identifier.
	 *
	 * @var string
	 */
	protected $module_name = 'wordpress';

	/**
	 * Register all core WordPress tools.
	 *
	 * @return void
	 */
	protected function register_tools() {
		$render_prop = array(
			'type'        => 'string',
			'enum'        => array( 'raw', 'full', 'excerpt' ),
			'default'     => 'raw',
			'description' => 'How to return the post content. "raw" (default, safe) returns the stored post_content verbatim so dynamic blocks (WooCommerce, page-builder widgets, shortcodes) are NOT executed and cannot leak product/user/order data. "full" runs the_content filter and executes blocks/shortcodes — use only when you explicitly need the rendered HTML. "excerpt" returns just the excerpt.',
		);

		// Sector tools (after 1.7.0): a public content type other than "post", public taxonomy terms and
		// published fields — only what the site shows every visitor (Core\Content_Fields).
		$content_props = array(
			'post_type' => array(
				'type'        => 'string',
				'default'     => 'post',
				'description' => 'Content type to list: "post" (default) or another public content type of this site (see getPostTypes), e.g. a property, course or car model type. Only types the site shows to every visitor; pages, media and shop products have their own tools. Any other value is refused with 400 and the allowed list.',
			),
			'terms'     => array(
				'type'                 => 'object',
				'description'          => 'Taxonomy filters: public taxonomy of that content type (see getTaxonomies) => one term slug or a list of slugs (any of them). Several taxonomies must all match. Example: {"city": ["haifa", "tel-aviv"], "property_type": "apartment"}.',
				'additionalProperties' => array(
					'type'  => array( 'string', 'array' ),
					'items' => array( 'type' => 'string' ),
				),
			),
			'fields'    => array(
				'type'                 => 'object',
				'description'          => 'Field filters, only on the fields each result carries in "fields" (fields the site publishes through the WordPress REST API or that the administrator opened for AI): field key => a value (exact match) or {"eq": value} or {"min": number, "max": number}. Any other key is refused with 400 and the allowed list. Example: {"rooms": {"min": 3}, "price": {"max": 2000000}}.',
				'additionalProperties' => array(
					'type' => array( 'string', 'number', 'object' ),
				),
			),
		);

		$this->register_tool(
			'searchPosts',
			array(
				'description'    => 'Search WordPress posts — or another public content type of the site (post_type) — with filters: text, category, tag, author, taxonomy terms (terms) and published fields (fields). Only content the current user may view. Returns raw post_content by default; use render=full only when you specifically need blocks and shortcodes executed.',
				'required_scope' => 'read',
				'input_schema'   => array(
					'type'       => 'object',
					'properties' => array(
						'search'   => array(
							'type'        => 'string',
							'description' => 'Search query',
						),
						'category' => array(
							'type'        => 'string',
							'description' => 'Category slug to filter by',
						),
						'tag'      => array(
							'type'        => 'string',
							'description' => 'Tag slug to filter by',
						),
						'author'   => array(
							'type'        => 'integer',
							'description' => 'Author ID to filter by',
						),
						'limit'    => array(
							'type'        => 'integer',
							'description' => 'Maximum number of posts to return',
							'default'     => 10,
						),
						'offset'   => array(
							'type'        => 'integer',
							'description' => 'Number of posts to skip',
							'default'     => 0,
						),
						'render'   => $render_prop,
					) + $content_props,
				),
			)
		);

		$this->register_tool(
			'getPost',
			array(
				'description'    => 'Get a single WordPress post by ID or slug. Returns raw post_content by default; use render=full only when you specifically need blocks and shortcodes executed.',
				'required_scope' => 'read',
				'input_schema'   => array(
					'type'       => 'object',
					'required'   => array( 'identifier' ),
					'properties' => array(
						'identifier' => array(
							'type'        => array( 'integer', 'string' ),
							'description' => 'Post ID or slug',
						),
						'render'     => $render_prop,
					),
				),
			)
		);

		$this->register_tool(
			'searchPages',
			array(
				'description'    => 'Search WordPress pages. Returns raw post_content by default; use render=full only when you specifically need blocks and shortcodes executed.',
				'required_scope' => 'read',
				'input_schema'   => array(
					'type'       => 'object',
					'properties' => array(
						'search' => array(
							'type'        => 'string',
							'description' => 'Search query',
						),
						'parent' => array(
							'type'        => 'integer',
							'description' => 'Parent page ID',
						),
						'limit'  => array(
							'type'        => 'integer',
							'description' => 'Maximum number of pages',
							'default'     => 10,
						),
						'render' => $render_prop,
					),
				),
			)
		);

		$this->register_tool(
			'getPage',
			array(
				'description'    => 'Get a single WordPress page by ID or slug. Returns raw post_content by default; use render=full only when you specifically need blocks and shortcodes executed.',
				'required_scope' => 'read',
				'input_schema'   => array(
					'type'       => 'object',
					'required'   => array( 'identifier' ),
					'properties' => array(
						'identifier' => array(
							'type'        => array( 'integer', 'string' ),
							'description' => 'Page ID or slug',
						),
						'render'     => $render_prop,
					),
				),
			)
		);

		$this->register_tool(
			'getCurrentUser',
			array(
				'description'    => 'Get information about the current authenticated user',
				'required_scope' => 'read',
				'input_schema'   => array(
					'type'       => 'object',
					'properties' => new \stdClass(),
				),
			)
		);

		$this->register_tool(
			'listCategories',
			array(
				'description'    => 'List post categories. Use search (matches name OR slug, case-insensitive substring) to resolve a category id from its name/slug — the common pre-step for createPost.',
				'required_scope' => 'read',
				'input_schema'   => array(
					'type'       => 'object',
					'properties' => array(
						'search'  => array(
							'type'        => 'string',
							'description' => 'Optional — filter categories whose name OR slug contains this string (case-insensitive). Omit for all.',
						),
						'parent'  => array(
							'type'        => 'integer',
							'description' => 'Optional — only return direct children of this parent category id.',
						),
						'orderby' => array(
							'type'        => 'string',
							'enum'        => array( 'name', 'slug', 'count', 'id' ),
							'default'     => 'name',
							'description' => 'Sort field.',
						),
						'limit'   => array(
							'type'        => 'integer',
							'default'     => 100,
							'description' => 'Max categories to return (1-500).',
						),
					),
				),
			)
		);

		$this->register_tool(
			'listTags',
			array(
				'description'    => 'List post tags. Use search (matches name OR slug, case-insensitive substring) to resolve a tag id from its name/slug — the common pre-step for createPost.',
				'required_scope' => 'read',
				'input_schema'   => array(
					'type'       => 'object',
					'properties' => array(
						'search'  => array(
							'type'        => 'string',
							'description' => 'Optional — filter tags whose name OR slug contains this string (case-insensitive). Omit for all.',
						),
						'orderby' => array(
							'type'        => 'string',
							'enum'        => array( 'name', 'slug', 'count', 'id' ),
							'default'     => 'name',
							'description' => 'Sort field.',
						),
						'limit'   => array(
							'type'        => 'integer',
							'default'     => 100,
							'description' => 'Max tags to return (1-500).',
						),
					),
				),
			)
		);

		// Cheap read-only stats tool. Powers the declarative brief metric
		// `content.published.daily` (see register_brief_metrics below). Safe
		// to call on a schedule — one indexed COUNT(*) over wp_posts.
		$this->register_tool(
			'getContentStats',
			array(
				'description'    => 'Count published posts within a calendar day range. Accepts explicit local dates + IANA timezone so the collector can pin the window unambiguously (no local-time guessing). Counts post_type=post AND post_status=publish, with post_date_gmt inside the UTC bounds derived from the given local dates. Read-only.',
				'required_scope' => 'read',
				'input_schema'   => array(
					'type'       => 'object',
					'properties' => array(
						'from'     => array(
							'type'        => 'string',
							'description' => 'Local start date YYYY-MM-DD (inclusive). Default: today in site timezone.',
						),
						'to'       => array(
							'type'        => 'string',
							'description' => 'Local end date YYYY-MM-DD (inclusive). Default: same as from.',
						),
						'timezone' => array(
							'type'        => 'string',
							'description' => 'IANA timezone name (e.g. Asia/Jerusalem). Default: site timezone.',
						),
					),
				),
			)
		);

		// v1.2.6 additions — 15 planned tools per Deep Research v1 approve flow.

		$this->register_tool(
			'listPosts',
			array(
				'description'    => 'List WordPress posts — or another public content type of the site (post_type) — with filters (status, category, date, author, taxonomy terms, published fields, per_page). Only content the current user may view. Cursor-agnostic — use offset for pagination.',
				'required_scope' => 'read',
				'input_schema'   => array(
					'type'       => 'object',
					'properties' => array(
						'status'   => array(
							'type'        => 'string',
							'description' => 'publish | future | draft | pending | private | any (default publish; any other value is refused with 400)',
						),
						'category' => array(
							'type'        => 'string',
							'description' => 'Category slug',
						),
						'author'   => array( 'type' => 'integer' ),
						'after'    => array(
							'type'        => 'string',
							'description' => 'ISO date; posts after',
						),
						'before'   => array( 'type' => 'string' ),
						'per_page' => array(
							'type'    => 'integer',
							'default' => 10,
						),
						'offset'   => array(
							'type'    => 'integer',
							'default' => 0,
						),
						'render'   => $render_prop,
					) + $content_props,
				),
			)
		);

		$this->register_tool(
			'listPages',
			array(
				'description'    => 'List WordPress pages with filters (status, parent hierarchy, date, per_page).',
				'required_scope' => 'read',
				'input_schema'   => array(
					'type'       => 'object',
					'properties' => array(
						'status'   => array( 'type' => 'string' ),
						'parent'   => array(
							'type'        => 'integer',
							'description' => 'Parent page ID (0 = top-level)',
						),
						'per_page' => array(
							'type'    => 'integer',
							'default' => 10,
						),
						'offset'   => array(
							'type'    => 'integer',
							'default' => 0,
						),
						'render'   => $render_prop,
					),
				),
			)
		);

		$this->register_tool(
			'getCategories',
			array(
				'description'    => 'Fetch all category taxonomies with names, descriptions, post counts and hierarchy. Cheaper than listCategories when you need the full tree.',
				'required_scope' => 'read',
				'input_schema'   => array(
					'type'       => 'object',
					'properties' => array(
						'hide_empty' => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'parent'     => array( 'type' => 'integer' ),
					),
				),
			)
		);

		$this->register_tool(
			'getTags',
			array(
				'description'    => 'Fetch all tag taxonomies with names, descriptions and post counts.',
				'required_scope' => 'read',
				'input_schema'   => array(
					'type'       => 'object',
					'properties' => array(
						'hide_empty' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			)
		);

		$this->register_tool(
			'getMedia',
			array(
				'description'    => 'Get details of a media item (image, video, PDF) by ID: URL, title, description, alt text, size, MIME type, image sizes.',
				'required_scope' => 'read',
				'input_schema'   => array(
					'type'       => 'object',
					'required'   => array( 'id' ),
					'properties' => array( 'id' => array( 'type' => 'integer' ) ),
				),
			)
		);

		$this->register_tool(
			'listMedia',
			array(
				'description'    => 'List media library items with filters (mime_type, upload date, author).',
				'required_scope' => 'read',
				'input_schema'   => array(
					'type'       => 'object',
					'properties' => array(
						'mime_type' => array(
							'type'        => 'string',
							'description' => 'e.g. image/jpeg, application/pdf',
						),
						'author'    => array( 'type' => 'integer' ),
						'per_page'  => array(
							'type'    => 'integer',
							'default' => 20,
						),
						'offset'    => array(
							'type'    => 'integer',
							'default' => 0,
						),
					),
				),
			)
		);

		$this->register_tool(
			'searchMedia',
			array(
				'description'    => 'Search media items by name, title, description or MIME type. Returns files with URLs + sizes.',
				'required_scope' => 'read',
				'input_schema'   => array(
					'type'       => 'object',
					'required'   => array( 'search' ),
					'properties' => array(
						'search'    => array( 'type' => 'string' ),
						'mime_type' => array( 'type' => 'string' ),
						'per_page'  => array(
							'type'    => 'integer',
							'default' => 20,
						),
					),
				),
			)
		);

		$this->register_tool(
			'getComments',
			array(
				'description'    => 'Fetch comments filtered by post, status, or author. Returns content, date, author, approval state.',
				'required_scope' => 'read',
				'input_schema'   => array(
					'type'       => 'object',
					'properties' => array(
						'post_id'  => array( 'type' => 'integer' ),
						'status'   => array(
							'type'        => 'string',
							'description' => 'approve | hold | spam | trash | all',
						),
						'author'   => array( 'type' => 'integer' ),
						'per_page' => array(
							'type'    => 'integer',
							'default' => 20,
						),
						'offset'   => array(
							'type'    => 'integer',
							'default' => 0,
						),
						'order'    => array(
							'type'        => 'string',
							'description' => 'asc (oldest first) | desc (newest first, default)',
						),
					),
				),
			)
		);

		$this->register_tool(
			'listComments',
			array(
				'description'    => 'Alias for getComments — enumerate all comments across the site with filters. With post_id the answer carries the exact total and has_more for paging (offset/per_page, order=asc for reading order).',
				'required_scope' => 'read',
				'input_schema'   => array(
					'type'       => 'object',
					'properties' => array(
						'post_id'  => array( 'type' => 'integer' ),
						'status'   => array( 'type' => 'string' ),
						'per_page' => array(
							'type'    => 'integer',
							'default' => 20,
						),
						'offset'   => array(
							'type'    => 'integer',
							'default' => 0,
						),
						'order'    => array(
							'type'        => 'string',
							'description' => 'asc (oldest first) | desc (newest first, default)',
						),
					),
				),
			)
		);

		$this->register_tool(
			'getUsers',
			array(
				'description'    => 'List users (id, name, slug, post_count; never e-mail). Like the WordPress REST API: without the list_users capability only authors with published posts are listed, the role filter is refused and search matches display name / slug only.',
				'required_scope' => 'read',
				'input_schema'   => array(
					'type'       => 'object',
					'properties' => array(
						'role'     => array(
							'type'        => 'string',
							'description' => 'administrator | editor | author | contributor | subscriber (needs the list_users capability)',
						),
						'search'   => array( 'type' => 'string' ),
						'per_page' => array(
							'type'    => 'integer',
							'default' => 20,
						),
					),
				),
			)
		);

		$this->register_tool(
			'getSiteInfo',
			array(
				'description'    => 'Get general site info: name, tagline, URL, admin URL, language, timezone, WordPress version, PHP version. Helps AI understand the site context.',
				'required_scope' => 'read',
				'input_schema'   => array(
					'type'       => 'object',
					'properties' => new \stdClass(),
				),
			)
		);

		$this->register_tool(
			'getSiteSettings',
			array(
				'description'    => 'Get safe subset of site settings: date format, time format, default category, comments enabled, comment moderation, permalink structure. Excludes sensitive settings (email, admin_email).',
				'required_scope' => 'read',
				'input_schema'   => array(
					'type'       => 'object',
					'properties' => new \stdClass(),
				),
			)
		);

		$this->register_tool(
			'getMenus',
			array(
				'description'    => 'Fetch all site nav menus with items (labels, URLs, parent hierarchy) and their theme locations.',
				'required_scope' => 'read',
				'input_schema'   => array(
					'type'       => 'object',
					'properties' => new \stdClass(),
				),
			)
		);

		$this->register_tool(
			'getPostTypes',
			array(
				'description'    => 'List all registered post types (built-in + custom): name, label, hierarchical, supports_thumbnail, taxonomies.',
				'required_scope' => 'read',
				'input_schema'   => array(
					'type'       => 'object',
					'properties' => array(
						'public_only' => array(
							'type'    => 'boolean',
							'default' => true,
						),
					),
				),
			)
		);

		$this->register_tool(
			'getTaxonomies',
			array(
				'description'    => 'List all registered taxonomies (built-in + custom): name, label, hierarchical, associated post types.',
				'required_scope' => 'read',
				'input_schema'   => array(
					'type'       => 'object',
					'properties' => array(
						'public_only' => array(
							'type'    => 'boolean',
							'default' => true,
						),
					),
				),
			)
		);

		// Register declarative brief metrics for goldnat.ai. Constants only:
		// no local-time math (which would guess on the wrong clock — see the
		// UTC-vs-user-timezone trap in manifest-format.md). {{periodStart}},
		// {{periodEnd}} and {{timezone}} are substituted by the collector.
		$this->register_brief_metrics();
	}

	/**
	 * Register the declarative brief metrics exposed by this module.
	 *
	 * Kept separate so subclasses / Pro modules can override without touching
	 * the tool-registration flow above.
	 *
	 * @return void
	 */
	protected function register_brief_metrics() {
		if ( ! $this->manifest || ! method_exists( $this->manifest, 'register_brief_metric' ) ) {
			return;
		}

		$this->manifest->register_brief_metric(
			array(
				'key'         => 'content.published.daily',
				'tool'        => $this->module_name . '.getContentStats',
				'args'        => array(
					'from'     => '{{periodStart}}',
					'to'       => '{{periodEnd}}',
					'timezone' => '{{timezone}}',
				),
				'valuePath'   => 'data.published_count',
				'granularity' => 'day',
			)
		);
	}

	/**
	 * Execute the listCategories tool.
	 *
	 * @param array $params Tool parameters.
	 * @return array
	 */
	public function execute_listCategories( $params ) {
		return $this->list_taxonomy_terms( 'category', $params, true );
	}

	/**
	 * Execute the listTags tool.
	 *
	 * @param array $params Tool parameters.
	 * @return array
	 */
	public function execute_listTags( $params ) {
		return $this->list_taxonomy_terms( 'post_tag', $params, false );
	}

	/**
	 * Shared implementation for taxonomy-term list tools.
	 *
	 * @param string $taxonomy      WP taxonomy name (category | post_tag).
	 * @param array  $params        Tool parameters.
	 * @param bool   $supports_parent Whether to expose the parent filter.
	 * @return array
	 */
	private function list_taxonomy_terms( $taxonomy, $params, $supports_parent ) {
		$search = isset( $params['search'] ) ? sanitize_text_field( (string) $params['search'] ) : '';
		$limit  = isset( $params['limit'] ) ? absint( $params['limit'] ) : 100;
		if ( $limit < 1 ) {
			$limit = 100;
		}
		if ( $limit > 500 ) {
			$limit = 500;
		}
		$orderby       = isset( $params['orderby'] ) ? sanitize_key( (string) $params['orderby'] ) : 'name';
		$valid_orderby = array( 'name', 'slug', 'count', 'id' );
		if ( ! in_array( $orderby, $valid_orderby, true ) ) {
			$orderby = 'name';
		}

		$args = array(
			'taxonomy'   => $taxonomy,
			'hide_empty' => false,
			'orderby'    => $orderby,
			'order'      => 'ASC',
			'number'     => $limit,
		);
		if ( $supports_parent && isset( $params['parent'] ) ) {
			$args['parent'] = absint( $params['parent'] );
		}

		$terms = \get_terms( $args );
		if ( \is_wp_error( $terms ) ) {
			return array(
				'error'   => 'query_failed',
				'message' => $terms->get_error_message(),
			);
		}

		if ( '' !== $search ) {
			$needle = mb_strtolower( $search );
			$terms  = array_values(
				array_filter(
					$terms,
					function ( $term ) use ( $needle ) {
						return false !== mb_stripos( $term->name, $needle )
							|| false !== mb_stripos( $term->slug, $needle );
					}
				)
			);
		}

		$out = array();
		foreach ( $terms as $t ) {
			$row = array(
				'id'          => (int) $t->term_id,
				'name'        => $t->name,
				'slug'        => $t->slug,
				'count'       => (int) $t->count,
				'description' => $t->description,
			);
			if ( $supports_parent ) {
				$row['parent'] = (int) $t->parent;
			}
			$out[] = $row;
		}

		return array(
			'taxonomy' => $taxonomy,
			'count'    => count( $out ),
			'terms'    => $out,
		);
	}

	/**
	 * Execute the searchPosts tool.
	 *
	 * @param array $params Tool parameters.
	 * @return array|\WP_Error
	 */
	public function execute_searchPosts( $params ) {
		// Validate and sanitize limit parameter.
		$limit = isset( $params['limit'] ) ? absint( $params['limit'] ) : 10;
		if ( $limit < 1 ) {
			$limit = 10;
		}
		if ( $limit > 100 ) {
			$limit = 100; // Cap at 100 to prevent resource exhaustion.
		}

		// Validate and sanitize offset parameter.
		$offset = isset( $params['offset'] ) ? absint( $params['offset'] ) : 0;

		$filters = $this->content_filters( $params, isset( $params['search'] ) && ! empty( $params['search'] ) );
		if ( \is_wp_error( $filters ) ) {
			return $filters;
		}

		$args = array(
			'post_type'      => $filters['post_type'],
			'post_status'    => 'publish',
			'posts_per_page' => $limit,
			'offset'         => $offset,
		) + $filters['query'];

		if ( isset( $params['search'] ) && ! empty( $params['search'] ) ) {
			$args['s'] = sanitize_text_field( $params['search'] );
		}

		if ( isset( $params['category'] ) ) {
			$args['category_name'] = sanitize_text_field( $params['category'] );
		}

		if ( isset( $params['tag'] ) ) {
			$args['tag'] = sanitize_text_field( $params['tag'] );
		}

		if ( isset( $params['author'] ) ) {
			$args['author'] = absint( $params['author'] );
		}

		$query = new \WP_Query( $args );

		if ( ! $query->have_posts() ) {
			return $this->success_response( array(), 'No posts found' );
		}

		$render = $this->resolve_render( $params );

		$posts = array();
		while ( $query->have_posts() ) {
			$query->the_post();
			$posts[] = $this->format_post( \get_post(), $render );
		}
		\wp_reset_postdata();

		return $this->success_response( $posts, sprintf( 'Found %d posts', count( $posts ) ) );
	}

	/**
	 * Execute the getPost tool.
	 *
	 * @param array $params Tool parameters.
	 * @return array|\WP_Error
	 */
	public function execute_getPost( $params ) {
		// Validate required parameter.
		if ( ! isset( $params['identifier'] ) ) {
			return $this->error_response( 'Missing required parameter: identifier', 'missing_parameter' );
		}

		$identifier = $params['identifier'];

		// Reject empty identifiers.
		if ( '' === $identifier || null === $identifier ) {
			return $this->error_response( 'Parameter "identifier" cannot be empty', 'invalid_parameter' );
		}

		if ( is_numeric( $identifier ) ) {
			$post_id = (int) $identifier;
			if ( $post_id <= 0 || trim( (string) $identifier ) !== (string) $post_id ) {
				return new \WP_Error( 'invalid_param', 'identifier must be a positive integer ID or a slug.', array( 'status' => 400 ) );
			}
			$post = \get_post( $post_id );
		} else {
			$post = \get_page_by_path( sanitize_title( $identifier ), OBJECT, 'post' );
		}

		if ( ! $post || 'post' !== $post->post_type ) {
			return new \WP_Error( 'post_not_found', 'Post not found', array( 'status' => 404 ) );
		}

		// Enforce per-post visibility: non-published posts require explicit read capability.
		if ( 'publish' !== $post->post_status && ! \current_user_can( 'read_post', $post->ID ) ) {
			return new \WP_Error( 'post_not_found', 'Post not found', array( 'status' => 404 ) );
		}

		return $this->success_response( $this->format_post( $post, $this->resolve_render( $params ) ) );
	}

	/**
	 * Execute the searchPages tool.
	 *
	 * @param array $params Tool parameters.
	 * @return array|\WP_Error
	 */
	public function execute_searchPages( $params ) {
		// Validate and sanitize limit parameter.
		$limit = isset( $params['limit'] ) ? absint( $params['limit'] ) : 10;
		if ( $limit < 1 ) {
			$limit = 10;
		}
		if ( $limit > 100 ) {
			$limit = 100; // Cap at 100 to prevent resource exhaustion.
		}

		$args = array(
			'post_type'      => 'page',
			'post_status'    => 'publish',
			'posts_per_page' => $limit,
		);

		if ( isset( $params['search'] ) && ! empty( $params['search'] ) ) {
			$args['s'] = sanitize_text_field( $params['search'] );
		}

		if ( isset( $params['parent'] ) ) {
			$args['post_parent'] = absint( $params['parent'] );
		}

		$query = new \WP_Query( $args );

		if ( ! $query->have_posts() ) {
			return $this->success_response( array(), 'No pages found' );
		}

		$render = $this->resolve_render( $params );

		$pages = array();
		while ( $query->have_posts() ) {
			$query->the_post();
			$pages[] = $this->format_post( \get_post(), $render );
		}
		\wp_reset_postdata();

		return $this->success_response( $pages, sprintf( 'Found %d pages', count( $pages ) ) );
	}

	/**
	 * Execute the getPage tool.
	 *
	 * @param array $params Tool parameters.
	 * @return array|\WP_Error
	 */
	public function execute_getPage( $params ) {
		// Validate required parameter.
		if ( ! isset( $params['identifier'] ) ) {
			return $this->error_response( 'Missing required parameter: identifier', 'missing_parameter' );
		}

		$identifier = $params['identifier'];

		// Reject empty identifiers.
		if ( '' === $identifier || null === $identifier ) {
			return $this->error_response( 'Parameter "identifier" cannot be empty', 'invalid_parameter' );
		}

		if ( is_numeric( $identifier ) ) {
			$page_id = (int) $identifier;
			if ( $page_id <= 0 || trim( (string) $identifier ) !== (string) $page_id ) {
				return new \WP_Error( 'invalid_param', 'identifier must be a positive integer ID or a slug.', array( 'status' => 400 ) );
			}
			$page = \get_post( $page_id );
		} else {
			$page = \get_page_by_path( sanitize_title( $identifier ), OBJECT, 'page' );
		}

		if ( ! $page || 'page' !== $page->post_type ) {
			return new \WP_Error( 'page_not_found', 'Page not found', array( 'status' => 404 ) );
		}

		// Enforce per-page visibility: non-published pages require explicit read capability.
		if ( 'publish' !== $page->post_status && ! \current_user_can( 'read_post', $page->ID ) ) {
			return new \WP_Error( 'page_not_found', 'Page not found', array( 'status' => 404 ) );
		}

		return $this->success_response( $this->format_post( $page, $this->resolve_render( $params ) ) );
	}

	/**
	 * Execute the getCurrentUser tool.
	 *
	 * @param array $params Tool parameters (unused).
	 * @return array|\WP_Error
	 */
	public function execute_getCurrentUser( $params ) {
		$current_user = \wp_get_current_user();

		if ( ! $current_user || 0 === $current_user->ID ) {
			return $this->error_response( 'No authenticated user', 'no_user' );
		}

		return $this->success_response(
			array(
				'id'           => $current_user->ID,
				'username'     => $current_user->user_login,
				'email'        => $current_user->user_email,
				'display_name' => $current_user->display_name,
				'roles'        => $current_user->roles,
				'capabilities' => array_keys( $current_user->allcaps ),
			)
		);
	}

	/**
	 * Execute the getContentStats tool.
	 *
	 * Returns the count of published posts whose `post_date_gmt` falls inside the
	 * UTC window derived from the caller-supplied LOCAL dates + IANA timezone.
	 * Everything else about "which day" is decided by the caller — this handler
	 * never invents "today" or "yesterday" of its own.
	 *
	 * Definition (documented in the returned payload for auditability):
	 *   - post_type  = 'post'    (custom post types are not counted)
	 *   - post_status = 'publish' (drafts / scheduled / private do NOT count)
	 *
	 * @param array $params Tool parameters.
	 * @return array|\WP_Error
	 */
	public function execute_getContentStats( $params ) {
		$default_tz = \wp_timezone_string();
		$tz_name    = isset( $params['timezone'] ) && '' !== $params['timezone']
			? (string) $params['timezone']
			: $default_tz;

		try {
			$tz = new \DateTimeZone( $tz_name );
		} catch ( \Exception $e ) {
			return $this->error_response( sprintf( 'Invalid timezone "%s"', $tz_name ), 'invalid_timezone' );
		}

		$today_local = ( new \DateTimeImmutable( 'now', $tz ) )->format( 'Y-m-d' );
		$from_local  = isset( $params['from'] ) && '' !== $params['from']
			? (string) $params['from']
			: $today_local;
		$to_local    = isset( $params['to'] ) && '' !== $params['to']
			? (string) $params['to']
			: $from_local;

		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from_local )
			|| ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to_local ) ) {
			return $this->error_response( 'from/to must be YYYY-MM-DD', 'invalid_date' );
		}

		try {
			$start_local = new \DateTimeImmutable( $from_local . ' 00:00:00', $tz );
			$end_local   = new \DateTimeImmutable( $to_local . ' 23:59:59', $tz );
		} catch ( \Exception $e ) {
			return $this->error_response( 'Failed to parse date range', 'invalid_date' );
		}

		if ( $end_local < $start_local ) {
			return $this->error_response( '"to" must be >= "from"', 'invalid_range' );
		}

		$utc       = new \DateTimeZone( 'UTC' );
		$start_utc = $start_local->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
		$end_utc   = $end_local->setTimezone( $utc )->format( 'Y-m-d H:i:s' );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Single indexed COUNT, cache would be stale-by-design for a scheduled metric.
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts}
				WHERE post_type = 'post'
				  AND post_status = 'publish'
				  AND post_date_gmt BETWEEN %s AND %s",
				$start_utc,
				$end_utc
			)
		);

		return $this->success_response(
			array(
				'from'             => $from_local,
				'to'               => $to_local,
				'timezone'         => $tz_name,
				'window_utc_start' => $start_utc,
				'window_utc_end'   => $end_utc,
				'published_count'  => $count,
				'included_status'  => 'publish',
				'included_types'   => array( 'post' ),
			)
		);
	}

	/**
	 * Format a post object into a structured array.
	 *
	 * The 'render' argument controls how the post content is returned:
	 *   - 'raw'  (default): the raw `post_content` string, WITHOUT running
	 *     the `the_content` filter. This means dynamic blocks (WooCommerce
	 *     cart, product grids, page-builder widgets, …) stay as their
	 *     block-comment markers instead of being executed. This is the
	 *     correct behaviour for an AI-agent tool: it exposes what the page
	 *     *is*, not what a shopper visiting the page would see, and prevents
	 *     leaking product/user/order data through page/post tools.
	 *   - 'full': the fully rendered HTML (block markup executed, shortcodes
	 *     expanded). Only for consumers that explicitly want the visible
	 *     output.
	 *   - 'excerpt': only the post excerpt (auto-generated if not set).
	 *
	 * @param \WP_Post $post   Post object.
	 * @param string   $render One of 'raw' | 'full' | 'excerpt'. Defaults to 'raw'.
	 * @return array
	 */
	private function format_post( $post, $render = 'raw' ) {
		if ( 'full' === $render ) {
			\setup_postdata( $post );
			$content = \get_the_content( null, false, $post );
			$content = \apply_filters( 'the_content', $content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			\wp_reset_postdata();
		} elseif ( 'excerpt' === $render ) {
			$content = \get_the_excerpt( $post );
		} else {
			// 'raw' (default): return post_content verbatim, no filters, no rendering.
			$content = $post->post_content;
		}

		// Password-protected post: the public site shows neither content nor excerpt until the
		// password is entered (WordPress REST returns them empty with protected=true). Only users
		// who can edit the post see them — the same rule the WordPress REST API applies.
		$protected = \post_password_required( $post ) && ! \current_user_can( 'edit_post', $post->ID );
		if ( $protected ) {
			$content = '';
		}

		$row = array(
			'id'             => $post->ID,
			'title'          => \get_the_title( $post ),
			'content'        => $content,
			'render'         => $render,
			'protected'      => $protected,
			'excerpt'        => $protected ? '' : \get_the_excerpt( $post ),
			'slug'           => $post->post_name,
			'status'         => $post->post_status,
			'type'           => $post->post_type,
			'author'         => array(
				'id'   => $post->post_author,
				'name' => \get_the_author_meta( 'display_name', $post->post_author ),
			),
			'date'           => $post->post_date,
			'modified'       => $post->post_modified,
			'permalink'      => \get_permalink( $post ),
			'featured_image' => \get_the_post_thumbnail_url( $post, 'large' ),
			'categories'     => \wp_get_post_categories( $post->ID, array( 'fields' => 'names' ) ),
			'tags'           => \wp_get_post_tags( $post->ID, array( 'fields' => 'names' ) ),
		);

		// Sector tools: another content type carries the terms of its public taxonomies; every type
		// carries the fields the site publishes (REST) or the administrator opened. A password-protected
		// entry shows no fields, like its content.
		if ( 'post' !== $post->post_type && 'page' !== $post->post_type ) {
			$row['terms'] = array();
			foreach ( \GoldtWebMCP\Core\Content_Fields::taxonomies( $post->post_type ) as $taxonomy ) {
				$names = \wp_get_post_terms( $post->ID, $taxonomy, array( 'fields' => 'names' ) );
				if ( ! \is_wp_error( $names ) && $names ) {
					$row['terms'][ $taxonomy ] = array_values( $names );
				}
			}
		}
		if ( 'page' !== $post->post_type && ! $protected ) {
			$fields = \GoldtWebMCP\Core\Content_Fields::values( $post );
			if ( $fields ) {
				$row['fields'] = $fields;
			}
		}
		return $row;
	}

	/**
	 * Normalize the caller-supplied render argument to a supported value.
	 *
	 * @param array $params Tool parameters.
	 * @return string One of 'raw' | 'full' | 'excerpt'.
	 */
	private function resolve_render( $params ) {
		$render = isset( $params['render'] ) ? sanitize_key( (string) $params['render'] ) : 'raw';
		if ( ! in_array( $render, array( 'raw', 'full', 'excerpt' ), true ) ) {
			$render = 'raw';
		}
		return $render;
	}

	// ─────────────────────────────────────────────────────────────────────
	// v1.2.6 tool executors — 15 planned tools from Deep Research v1
	// ─────────────────────────────────────────────────────────────────────

	/**
	 * The content type and the taxonomy / field filters of a listPosts / searchPosts call (sector tools).
	 *
	 * What a visitor of the site can reach, nothing more: a public, publicly queryable content type
	 * (not one with its own tools), public taxonomies of that type, and fields the site publishes
	 * through the REST API or the administrator opened (Core\Content_Fields). Anything else is
	 * refused with 400 and the allowed values — the same answer for "does not exist" and "not public".
	 * Which posts of the type the user may see stays the callers' rule (published, or read_post).
	 *
	 * @param array $params     Tool parameters.
	 * @param bool  $for_search The call carries a search text.
	 * @return array{post_type: string, query: array}|\WP_Error
	 */
	private function content_filters( $params, $for_search ) {
		$fields_class = '\GoldtWebMCP\Core\Content_Fields';
		$name         = 'post';
		if ( isset( $params['post_type'] ) && '' !== $params['post_type'] ) {
			$name = is_scalar( $params['post_type'] ) ? sanitize_key( (string) $params['post_type'] ) : '';
		}
		$for_search = $for_search && 'post' !== $name;
		if ( ! $fields_class::listable_type( $name, $for_search ) ) {
			return new \WP_Error(
				'rest_invalid_param',
				'Invalid parameter(s): post_type (not a public content type of this site, or one that has its own tools).',
				array(
					'status'  => 400,
					'allowed' => $fields_class::listable_types( $for_search ),
				)
			);
		}

		$query = array();
		if ( isset( $params['terms'] ) && array() !== $params['terms'] && '' !== $params['terms'] ) {
			if ( ! is_array( $params['terms'] ) ) {
				return new \WP_Error( 'rest_invalid_param', 'Invalid parameter(s): terms (an object: taxonomy => term slug or list of slugs).', array( 'status' => 400 ) );
			}
			foreach ( array_slice( $params['terms'], 0, 5, true ) as $taxonomy => $slugs ) {
				$taxonomy = sanitize_key( (string) $taxonomy );
				if ( ! $fields_class::taxonomy_allowed( $taxonomy, $name ) ) {
					return new \WP_Error(
						'rest_invalid_param',
						'Invalid parameter(s): terms (not a public taxonomy of this content type).',
						array(
							'status'  => 400,
							'allowed' => $fields_class::taxonomies( $name ),
						)
					);
				}
				$clean = array();
				foreach ( array_slice( (array) $slugs, 0, 20 ) as $slug ) {
					$slug = is_scalar( $slug ) ? sanitize_title( (string) $slug ) : '';
					if ( '' !== $slug ) {
						$clean[] = $slug;
					}
				}
				if ( $clean ) {
					$query['tax_query'][] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- public taxonomies of a public content type.
						'taxonomy' => $taxonomy,
						'field'    => 'slug',
						'terms'    => $clean,
					);
				}
			}
		}

		if ( isset( $params['fields'] ) && array() !== $params['fields'] && '' !== $params['fields'] ) {
			if ( ! is_array( $params['fields'] ) ) {
				return new \WP_Error( 'rest_invalid_param', 'Invalid parameter(s): fields (an object: field key => value, {"eq": value} or {"min": number, "max": number}).', array( 'status' => 400 ) );
			}
			$allowed = $fields_class::fields( $name );
			foreach ( array_slice( $params['fields'], 0, 10, true ) as $key => $want ) {
				$key = (string) $key;
				if ( ! isset( $allowed[ $key ] ) ) {
					return new \WP_Error(
						'field_not_allowed',
						'The field "' . sanitize_text_field( $key ) . '" is not a published field of this content type and the administrator has not opened it for AI.',
						array(
							'status'         => 400,
							'allowed_fields' => array_keys( $allowed ),
						)
					);
				}
				if ( is_scalar( $want ) ) {
					$want = array( 'eq' => $want );
				}
				if ( ! is_array( $want ) ) {
					continue;
				}
				if ( isset( $want['eq'] ) && is_scalar( $want['eq'] ) ) {
					$query['meta_query'][] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- only published / allow-listed fields.
						'key'     => $key,
						'value'   => sanitize_text_field( (string) $want['eq'] ),
						'compare' => '=',
					);
				}
				foreach ( array(
					'min' => '>=',
					'max' => '<=',
				) as $bound => $compare ) {
					if ( isset( $want[ $bound ] ) && is_numeric( $want[ $bound ] ) ) {
						$query['meta_query'][] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- only published / allow-listed fields.
							'key'     => $key,
							'value'   => (float) $want[ $bound ],
							'compare' => $compare,
							'type'    => 'DECIMAL(20,6)',
						);
					}
				}
			}
		}

		return array(
			'post_type' => $name,
			'query'     => $query,
		);
	}

	/**
	 * Execute the listPosts tool.
	 *
	 * @param array $params Tool parameters.
	 * @return array
	 */
	public function execute_listPosts( $params ) {
		$status = $this->resolve_list_status( $params );
		if ( \is_wp_error( $status ) ) {
			return $status;
		}
		$filters = $this->content_filters( $params, false );
		if ( \is_wp_error( $filters ) ) {
			return $filters;
		}
		$args = array(
			'post_type'      => $filters['post_type'],
			'post_status'    => $status,
			'posts_per_page' => absint( $params['per_page'] ?? 10 ),
			'offset'         => absint( $params['offset'] ?? 0 ),
		) + $filters['query'];
		if ( isset( $params['category'] ) ) {
			$args['category_name'] = sanitize_title( (string) $params['category'] );
		}
		if ( isset( $params['author'] ) ) {
			$args['author'] = absint( $params['author'] );
		}
		if ( isset( $params['after'] ) || isset( $params['before'] ) ) {
			$args['date_query'] = array_filter(
				array(
					'after'  => isset( $params['after'] ) ? sanitize_text_field( (string) $params['after'] ) : null,
					'before' => isset( $params['before'] ) ? sanitize_text_field( (string) $params['before'] ) : null,
				)
			);
		}
		$render = $this->resolve_render( $params );
		$posts  = array_values( array_filter( \get_posts( $args ), array( $this, 'can_read_listed_post' ) ) );
		return array(
			'success' => true,
			'data'    => array(
				'posts' => array_map( fn( $p ) => $this->format_post( $p, $render ), $posts ),
				'count' => count( $posts ),
			),
		);
	}

	/**
	 * Execute the listPages tool.
	 *
	 * @param array $params Tool parameters.
	 * @return array
	 */
	public function execute_listPages( $params ) {
		$status = $this->resolve_list_status( $params );
		if ( \is_wp_error( $status ) ) {
			return $status;
		}
		$args = array(
			'post_type'      => 'page',
			'post_status'    => $status,
			'posts_per_page' => absint( $params['per_page'] ?? 10 ),
			'offset'         => absint( $params['offset'] ?? 0 ),
		);
		if ( isset( $params['parent'] ) ) {
			$args['post_parent'] = absint( $params['parent'] );
		}
		$render = $this->resolve_render( $params );
		$pages  = array_values( array_filter( \get_posts( $args ), array( $this, 'can_read_listed_post' ) ) );
		return array(
			'success' => true,
			'data'    => array(
				'pages' => array_map( fn( $p ) => $this->format_post( $p, $render ), $pages ),
				'count' => count( $pages ),
			),
		);
	}

	/**
	 * Execute the getCategories tool.
	 *
	 * @param array $params Tool parameters.
	 * @return array
	 */
	public function execute_getCategories( $params ) {
		$args = array(
			'taxonomy'   => 'category',
			'hide_empty' => (bool) ( $params['hide_empty'] ?? false ),
			'orderby'    => 'name',
			'order'      => 'ASC',
		);
		if ( isset( $params['parent'] ) ) {
			$args['parent'] = absint( $params['parent'] );
		}
		$terms = \get_terms( $args );
		if ( \is_wp_error( $terms ) ) {
			return array(
				'success' => false,
				'error'   => $terms->get_error_message(),
			);
		}
		return array(
			'success' => true,
			'data'    => array_map(
				fn( $t ) => array(
					'id'          => $t->term_id,
					'name'        => $t->name,
					'slug'        => $t->slug,
					'description' => $t->description,
					'count'       => $t->count,
					'parent'      => $t->parent,
				),
				$terms
			),
		);
	}

	/**
	 * Execute the getTags tool.
	 *
	 * @param array $params Tool parameters.
	 * @return array
	 */
	public function execute_getTags( $params ) {
		$terms = \get_terms(
			array(
				'taxonomy'   => 'post_tag',
				'hide_empty' => (bool) ( $params['hide_empty'] ?? false ),
				'orderby'    => 'name',
			)
		);
		if ( \is_wp_error( $terms ) ) {
			return array(
				'success' => false,
				'error'   => $terms->get_error_message(),
			);
		}
		return array(
			'success' => true,
			'data'    => array_map(
				fn( $t ) => array(
					'id'          => $t->term_id,
					'name'        => $t->name,
					'slug'        => $t->slug,
					'description' => $t->description,
					'count'       => $t->count,
				),
				$terms
			),
		);
	}

	/**
	 * Execute the getMedia tool.
	 *
	 * @param array $params Tool parameters.
	 * @return array|\WP_Error
	 */
	public function execute_getMedia( $params ) {
		$id   = (int) $params['id'];
		$post = \get_post( $id );
		// SEC-25: the same rule as the REST media endpoint — an attachment of a draft / private post the
		// user may not read (or a trashed / private attachment) answers like a missing one.
		if ( ! $post || 'attachment' !== $post->post_type || ! $this->can_read_attachment( $post ) ) {
			return new \WP_Error( 'not_found', 'Media ' . $id . ' not found.', array( 'status' => 404 ) );
		}
		return array(
			'success' => true,
			'data'    => $this->format_media( $post ),
		);
	}

	/**
	 * Execute the listMedia tool.
	 *
	 * @param array $params Tool parameters.
	 * @return array
	 */
	public function execute_listMedia( $params ) {
		$args = array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'posts_per_page' => absint( $params['per_page'] ?? 20 ),
			'offset'         => absint( $params['offset'] ?? 0 ),
		);
		if ( isset( $params['mime_type'] ) ) {
			$args['post_mime_type'] = sanitize_text_field( (string) $params['mime_type'] );
		}
		if ( isset( $params['author'] ) ) {
			$args['author'] = absint( $params['author'] );
		}
		$items = array_values( array_filter( \get_posts( $args ), array( $this, 'can_read_attachment' ) ) );
		return array(
			'success' => true,
			'data'    => array(
				'media' => array_map( fn( $p ) => $this->format_media( $p ), $items ),
				'count' => count( $items ),
			),
		);
	}

	/**
	 * Execute the searchMedia tool.
	 *
	 * @param array $params Tool parameters.
	 * @return array
	 */
	public function execute_searchMedia( $params ) {
		$search = sanitize_text_field( (string) ( $params['search'] ?? '' ) );
		if ( '' === $search ) {
			return array(
				'success' => false,
				'error'   => 'search required',
			);
		}
		$args = array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			's'              => $search,
			'posts_per_page' => absint( $params['per_page'] ?? 20 ),
		);
		if ( isset( $params['mime_type'] ) ) {
			$args['post_mime_type'] = sanitize_text_field( (string) $params['mime_type'] );
		}
		$items = array_values( array_filter( \get_posts( $args ), array( $this, 'can_read_attachment' ) ) );
		return array(
			'success' => true,
			'data'    => array(
				'media' => array_map( fn( $p ) => $this->format_media( $p ), $items ),
				'count' => count( $items ),
			),
		);
	}

	/**
	 * Execute the getComments tool.
	 *
	 * @param array $params Tool parameters.
	 * @return array|\WP_Error
	 */
	public function execute_getComments( $params ) {
		return $this->do_list_comments( $params );
	}

	/**
	 * Execute the listComments tool.
	 *
	 * @param array $params Tool parameters.
	 * @return array|\WP_Error
	 */
	public function execute_listComments( $params ) {
		return $this->do_list_comments( $params );
	}

	/**
	 * Whether the current user may see a comment: moderators see every comment,
	 * everyone else only approved comments on posts they can read (as on the site).
	 *
	 * @param \WP_Comment $comment Comment.
	 * @return bool
	 */
	private function can_view_comment( $comment ) {
		if ( \current_user_can( 'moderate_comments' ) ) {
			return true;
		}
		if ( '1' !== (string) $comment->comment_approved ) {
			return false;
		}
		$post_id = (int) $comment->comment_post_ID;
		$post    = $post_id > 0 ? \get_post( $post_id ) : null;
		if ( ! $post ) {
			return false;
		}
		if ( 'publish' === $post->post_status && ! \post_password_required( $post ) ) {
			return true;
		}
		return \current_user_can( 'read_post', $post_id ) && ! \post_password_required( $post );
	}

	/**
	 * Shared implementation for getComments/listComments.
	 *
	 * @param array $params Tool parameters.
	 * @return array|\WP_Error
	 */
	private function do_list_comments( $params ) {
		$args = array(
			'number' => absint( $params['per_page'] ?? 20 ),
			'offset' => absint( $params['offset'] ?? 0 ),
		);
		if ( isset( $params['post_id'] ) ) {
			$args['post_id'] = absint( $params['post_id'] );
		}
		if ( isset( $params['status'] ) ) {
			$s = sanitize_key( (string) $params['status'] );
			if ( in_array( $s, array( 'approve', 'hold', 'spam', 'trash', 'all' ), true ) ) {
				$args['status'] = $s;
			}
		}
		if ( isset( $params['author'] ) ) {
			$args['user_id'] = absint( $params['author'] );
		}
		if ( isset( $params['order'] ) ) {
			$order = strtoupper( sanitize_key( (string) $params['order'] ) );
			if ( in_array( $order, array( 'ASC', 'DESC' ), true ) ) {
				$args['order']   = $order;
				$args['orderby'] = array(
					'comment_date_gmt' => $order,
					'comment_ID'       => $order,
				);
			}
		}
		if ( ! \current_user_can( 'moderate_comments' ) ) {
			// Non-moderators see what the public site shows: approved comments on posts they can read.
			if ( isset( $args['status'] ) && ! in_array( $args['status'], array( 'approve', 'all' ), true ) ) {
				return new \WP_Error( 'forbidden', 'Only users who can moderate comments may list ' . $args['status'] . ' comments.', array( 'status' => 403 ) );
			}
			$args['status'] = 'approve';
			if ( ! empty( $args['post_id'] ) ) {
				$post = \get_post( $args['post_id'] );
				if ( ! $post || ( 'publish' !== $post->post_status && ! \current_user_can( 'read_post', $args['post_id'] ) ) ) {
					return new \WP_Error( 'not_found', 'Post not found.', array( 'status' => 404 ) );
				}
				// The public site shows no comments of a password-protected post until the password is entered.
				if ( \post_password_required( $post ) ) {
					return new \WP_Error( 'password_protected', 'This post is password protected.', array( 'status' => 403 ) );
				}
			}
		}
		$comments = array_values( array_filter( \get_comments( $args ), array( $this, 'can_view_comment' ) ) );
		$data     = array(
			'comments' => array_map(
				fn( $c ) => array(
					'id'         => (int) $c->comment_ID,
					'post_id'    => (int) $c->comment_post_ID,
					'author'     => $c->comment_author,
					'author_url' => $c->comment_author_url,
					'content'    => $c->comment_content,
					'date'       => $c->comment_date,
					'approved'   => $c->comment_approved,
					'parent'     => (int) $c->comment_parent,
					'url'        => \get_comment_link( $c ),
				),
				$comments
			),
			'count'    => count( $comments ),
		);
		if ( ! empty( $args['post_id'] ) ) {
			// Exact total for one post (same visibility filter as the page above: for a
			// non-moderator every row of the count is a comment they can see), so a
			// caller can page a long comment thread without guessing.
			$count_args = $args;
			unset( $count_args['number'], $count_args['offset'], $count_args['orderby'], $count_args['order'] );
			$count_args['count'] = true;
			$total               = (int) \get_comments( $count_args );
			$data['total']       = $total;
			$data['has_more']    = ( (int) $args['offset'] + count( $comments ) ) < $total && count( $comments ) > 0;
		}
		return array(
			'success' => true,
			'data'    => $data,
		);
	}

	/**
	 * Execute the getUsers tool.
	 *
	 * Same visibility as the core REST API (/wp/v2/users): a caller without the
	 * list_users capability sees only authors with published posts of a public
	 * post type, may not filter by role, searches by display name / slug only
	 * (never login or e-mail, which would tell whether an address is registered)
	 * and gets no registration date. Users with list_users see everyone (still
	 * without e-mail — that is the Pro listUsers tool).
	 *
	 * @param array $params Tool parameters.
	 * @return array|\WP_Error
	 */
	public function execute_getUsers( $params ) {
		$can_list = \current_user_can( 'list_users' );
		$fields   = array( 'ID', 'display_name', 'user_nicename' );
		if ( $can_list ) {
			$fields[] = 'user_registered';
		}
		$args = array(
			'number' => max( 1, min( 100, absint( $params['per_page'] ?? 20 ) ) ),
			'fields' => $fields,
		);
		if ( isset( $params['role'] ) && '' !== (string) $params['role'] ) {
			if ( ! $can_list ) {
				return new \WP_Error( 'forbidden_role_filter', 'Filtering users by role requires the list_users capability (as in the WordPress REST API).', array( 'status' => 403 ) );
			}
			$args['role'] = sanitize_key( (string) $params['role'] );
		}
		if ( isset( $params['search'] ) && '' !== (string) $params['search'] ) {
			$args['search'] = '*' . sanitize_text_field( (string) $params['search'] ) . '*';
			if ( ! $can_list ) {
				$args['search_columns'] = array( 'user_nicename', 'display_name' );
			}
		}
		if ( ! $can_list ) {
			$args['has_published_posts'] = array_values(
				\get_post_types(
					array(
						'public'       => true,
						'show_in_rest' => true,
					)
				)
			);
		}
		$users = \get_users( $args );
		return array(
			'success' => true,
			'data'    => array(
				'users' => array_map(
					function ( $u ) use ( $can_list ) {
						$row = array(
							'id'         => (int) $u->ID,
							'name'       => $u->display_name,
							'slug'       => $u->user_nicename,
							'post_count' => (int) \count_user_posts( $u->ID, 'post', true ),
						);
						if ( $can_list ) {
							$row['registered'] = $u->user_registered;
						}
						return $row;
					},
					$users
				),
				'count' => count( $users ),
			),
		);
	}

	/**
	 * Execute the getSiteInfo tool.
	 *
	 * @param array $params Tool parameters.
	 * @return array
	 */
	public function execute_getSiteInfo( $params ) {
		return array(
			'success' => true,
			'data'    => array(
				'name'        => \get_bloginfo( 'name' ),
				'tagline'     => \get_bloginfo( 'description' ),
				'url'         => \home_url(),
				'admin_url'   => \admin_url(),
				'language'    => \get_bloginfo( 'language' ),
				'timezone'    => \wp_timezone_string(),
				'wp_version'  => \get_bloginfo( 'version' ),
				// SEC-25 (1.2.17): the PHP version is shown in Site Health only (view_site_health_checks).
				'php_version' => \current_user_can( 'view_site_health_checks' ) ? PHP_VERSION : null,
			),
		);
	}

	/**
	 * Execute the getSiteSettings tool.
	 *
	 * @param array $params Tool parameters.
	 * @return array
	 */
	public function execute_getSiteSettings( $params ) {
		return array(
			'success' => true,
			'data'    => array(
				'date_format'         => \get_option( 'date_format' ),
				'time_format'         => \get_option( 'time_format' ),
				'start_of_week'       => (int) \get_option( 'start_of_week' ),
				'default_category'    => (int) \get_option( 'default_category' ),
				'default_post_format' => \get_option( 'default_post_format' ),
				'comments_open'       => (bool) \get_option( 'default_comment_status' ),
				'comment_moderation'  => (bool) \get_option( 'comment_moderation' ),
				'permalink_structure' => \get_option( 'permalink_structure' ),
				'posts_per_page'      => (int) \get_option( 'posts_per_page' ),
			),
		);
	}

	/**
	 * Execute the getMenus tool.
	 *
	 * @param array $params Tool parameters.
	 * @return array
	 */
	public function execute_getMenus( $params ) {
		$menus     = \wp_get_nav_menus();
		$locations = \get_nav_menu_locations();
		// SEC-25 (1.2.17): menus are managed with edit_theme_options (the REST menus endpoint
		// requires it too). Everyone else sees what the site shows: menus placed in a theme
		// location, without items that are broken or point to content they may not read.
		$manager = \current_user_can( 'edit_theme_options' );
		$out     = array();
		foreach ( $menus as $menu ) {
			$locs = array_keys( array_filter( $locations, fn( $mid ) => (int) $mid === (int) $menu->term_id ) );
			if ( ! $manager && ! $locs ) {
				continue;
			}
			$items = \wp_get_nav_menu_items( $menu->term_id );
			$items = $items ? $items : array();
			if ( ! $manager ) {
				$items = array_values(
					array_filter(
						$items,
						static function ( $i ) {
							if ( ! empty( $i->_invalid ) ) {
								return false;
							}
							return 'post_type' !== $i->type || \current_user_can( 'read_post', (int) $i->object_id );
						}
					)
				);
			}
			$out[] = array(
				'id'        => (int) $menu->term_id,
				'name'      => $menu->name,
				'slug'      => $menu->slug,
				'locations' => $locs,
				'items'     => array_map(
					fn( $i ) => array(
						'id'     => (int) $i->ID,
						'label'  => $i->title,
						'url'    => $i->url,
						'parent' => (int) $i->menu_item_parent,
						'order'  => (int) $i->menu_order,
					),
					$items
				),
			);
		}
		return array(
			'success' => true,
			'data'    => $out,
		);
	}

	/**
	 * Execute the getPostTypes tool.
	 *
	 * @param array $params Tool parameters.
	 * @return array
	 */
	public function execute_getPostTypes( $params ) {
		$public_only = (bool) ( $params['public_only'] ?? true );
		$args        = $public_only ? array( 'public' => true ) : array();
		$types       = \get_post_types( $args, 'objects' );
		return array(
			'success' => true,
			'data'    => array_map(
				fn( $t ) => array(
					'name'         => $t->name,
					'label'        => $t->label,
					'public'       => (bool) $t->public,
					'hierarchical' => (bool) $t->hierarchical,
					'has_archive'  => (bool) $t->has_archive,
					'supports'     => \get_all_post_type_supports( $t->name ),
					'taxonomies'   => \get_object_taxonomies( $t->name ),
				),
				array_values( $types )
			),
		);
	}

	/**
	 * Execute the getTaxonomies tool.
	 *
	 * @param array $params Tool parameters.
	 * @return array
	 */
	public function execute_getTaxonomies( $params ) {
		$public_only = (bool) ( $params['public_only'] ?? true );
		$args        = $public_only ? array( 'public' => true ) : array();
		$taxes       = \get_taxonomies( $args, 'objects' );
		return array(
			'success' => true,
			'data'    => array_map(
				fn( $t ) => array(
					'name'         => $t->name,
					'label'        => $t->label,
					'public'       => (bool) $t->public,
					'hierarchical' => (bool) $t->hierarchical,
					'object_type'  => $t->object_type,
				),
				array_values( $taxes )
			),
		);
	}

	/**
	 * Listing visibility (listPosts / listPages): a draft, pending, private or
	 * scheduled entry is listed only for users who may read it — the rule
	 * getPost / getPage already apply (1.2.11; before, any read-scope user could
	 * list other authors' drafts and private posts with status=any).
	 *
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	private function can_read_listed_post( $post ) {
		return 'publish' === $post->post_status || \current_user_can( 'read_post', $post->ID );
	}

	/**
	 * May the current user see this attachment (SEC-25, 1.2.17)?
	 *
	 * WordPress' own rule (map_meta_cap read_post + the REST media endpoint): an attachment
	 * inherits the status of the post it is attached to, so the media of a draft or private
	 * post is visible only to users who may read that post; a trashed attachment only to
	 * users who may edit it.
	 *
	 * @param \WP_Post $post Attachment.
	 * @return bool
	 */
	private function can_read_attachment( $post ) {
		if ( \current_user_can( 'edit_post', $post->ID ) ) {
			return true;
		}
		if ( 'trash' === $post->post_status ) {
			return false;
		}
		return \current_user_can( 'read_post', $post->ID );
	}

	/**
	 * Post statuses listPosts / listPages accept.
	 *
	 * @var string[]
	 */
	const LIST_STATUSES = array( 'publish', 'future', 'draft', 'pending', 'private', 'any' );

	/**
	 * The status a listPosts / listPages call asks for (1.3.0). No status (or an empty one)
	 * means publish; an unsupported one (trash, a typo, ...) is refused with 400 and the
	 * allowed values, as the WordPress REST API answers an invalid status (rest_invalid_param).
	 * Before, an unsupported status silently listed published posts.
	 *
	 * @param array $params Tool parameters.
	 * @return string|\WP_Error
	 */
	private function resolve_list_status( $params ) {
		if ( ! isset( $params['status'] ) || '' === $params['status'] ) {
			return 'publish';
		}
		$s = is_scalar( $params['status'] ) ? sanitize_key( (string) $params['status'] ) : '';
		if ( in_array( $s, self::LIST_STATUSES, true ) ) {
			return $s;
		}
		$allowed = implode( ', ', self::LIST_STATUSES );
		return new \WP_Error(
			'rest_invalid_param',
			'Invalid parameter(s): status (status is not one of ' . $allowed . ').',
			array(
				'status'  => 400,
				'params'  => array( 'status' => 'status is not one of ' . $allowed . '.' ),
				'allowed' => self::LIST_STATUSES,
			)
		);
	}

	/**
	 * Format an attachment post for tool output.
	 *
	 * @param \WP_Post $post Attachment post.
	 * @return array
	 */
	private function format_media( $post ) {
		$meta = \wp_get_attachment_metadata( $post->ID );
		$meta = $meta ? $meta : array();
		return array(
			'id'          => (int) $post->ID,
			'title'       => \get_the_title( $post ),
			'alt'         => \get_post_meta( $post->ID, '_wp_attachment_image_alt', true ),
			'caption'     => $post->post_excerpt,
			'description' => $post->post_content,
			'url'         => \wp_get_attachment_url( $post->ID ),
			'mime_type'   => $post->post_mime_type,
			'date'        => $post->post_date,
			'author_id'   => (int) $post->post_author,
			'width'       => $meta['width'] ?? null,
			'height'      => $meta['height'] ?? null,
			'sizes'       => isset( $meta['sizes'] ) ? array_keys( $meta['sizes'] ) : array(),
		);
	}
}
