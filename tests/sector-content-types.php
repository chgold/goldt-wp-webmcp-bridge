<?php
/**
 * Sector tools (after 1.7.0): listPosts / searchPosts on a public content type, with taxonomy and field
 * filters — only what the site shows the acting user. Registers its own content types, taxonomies and
 * fields for this process, creates its own posts and users and deletes them again. Never user 1.
 *
 * Run: wp eval-file wp-content/plugins/goldt-webmcp-bridge/tests/sector-content-types.php
 * (from a git worktree: see tests/load-from-worktree.php)
 *
 * @package GoldtWebMCP
 */

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.NamingConventions.PrefixAllGlobals, WordPress.PHP.DevelopmentFunctions, WordPress.WP.GlobalVariablesOverride, WordPress.DB.SlowDBQuery, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI test script (runs inside wp eval-file).
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
if ( ! function_exists( 'goldtwmcp_tool_gateway' ) || ! class_exists( '\GoldtWebMCP\Core\Content_Fields' ) ) {
	echo "SKIP the Goldnat AI Connect copy that is loaded has no sector tools\n";
	return;
}
$gw    = goldtwmcp_tool_gateway();
$fail  = 0;
$pass  = 0;
$check = static function ( $ok, $label ) use ( &$fail, &$pass ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	$ok ? ++$pass : ++$fail;
};
$run   = 'qasc' . wp_rand( 1000, 9999 );

// Content types / taxonomies / fields of this process only.
register_post_type(
	'qa_property',
	array(
		'public'      => true,
		'label'       => 'QA properties',
		'has_archive' => true,
		'supports'    => array( 'title', 'editor', 'custom-fields' ),
	)
);
register_post_type( 'qa_internal', array( 'public' => false ) );
register_post_type(
	'qa_nosearch',
	array(
		'public'              => true,
		'exclude_from_search' => true,
	)
);
register_taxonomy( 'qa_city', array( 'qa_property' ), array( 'public' => true ) );
register_taxonomy( 'qa_agent_note', array( 'qa_property' ), array( 'public' => false ) );
register_taxonomy( 'qa_other', array( 'post' ), array( 'public' => true ) );
register_post_meta(
	'qa_property',
	'qa_rooms',
	array(
		'show_in_rest' => true,
		'single'       => true,
		'type'         => 'integer',
	)
);
register_post_meta(
	'qa_property',
	'qa_not_rest',
	array(
		'show_in_rest' => false,
		'single'       => true,
		'type'         => 'string',
	)
);

$old_fields = get_option( 'goldtwmcp_content_fields', null );
$users      = array();
$posts      = array();
$terms      = array();
$n          = 0;
$call       = static function ( $uid, $tool, $args ) use ( $gw, &$n, $run ) {
	$r = $gw->call_as(
		$uid,
		'wordpress.' . $tool, // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- the module's tool prefix.
		$args,
		array(
			'caller'      => 'qa-sector-content',
			'rate_bucket' => $run . intdiv( $n++, 20 ),
		)
	);
	$d = (array) ( $r['result']['data'] ?? array() );
	if ( isset( $d['posts'] ) ) {
		$d = (array) $d['posts'];
	}
	return array( ! empty( $r['success'] ), $d, wp_json_encode( $r ) );
};
$ids        = static function ( $rows ) {
	$out = array_map( 'intval', array_column( $rows, 'id' ) );
	sort( $out );
	return $out;
};
$set        = static function ( array $items ) {
	sort( $items );
	return $items;
};
$mk         = static function ( $title, array $args = array(), array $meta = array(), array $city = array() ) use ( &$posts, $run ) {
	$id = wp_insert_post(
		array_merge(
			array(
				'post_title'   => "QA $title $run",
				'post_content' => 'qa sector body ' . $run,
				'post_status'  => 'publish',
				'post_type'    => 'qa_property',
			),
			$args
		),
		true
	);
	if ( is_wp_error( $id ) ) {
		throw new \RuntimeException( 'fixture post: ' . $id->get_error_code() );
	}
	foreach ( $meta as $k => $v ) {
		update_post_meta( $id, $k, $v );
	}
	if ( $city ) {
		wp_set_object_terms( $id, $city, 'qa_city' );
	}
	$posts[] = (int) $id;
	return (int) $id;
};
try {
	foreach ( array( 'subscriber', 'editor' ) as $role ) {
		$users[ $role ] = (int) wp_insert_user(
			array(
				'user_login' => 'qa_sc_' . $role . '_' . $run,
				'user_pass'  => wp_generate_password( 24 ),
				'user_email' => 'qa_sc_' . $role . '_' . $run . '@example.invalid',
				'role'       => $role,
			)
		);
	}
	foreach ( array( 'haifa', 'eilat' ) as $slug ) {
		$t       = wp_insert_term( $slug . '-' . $run, 'qa_city', array( 'slug' => $slug . '-' . $run ) );
		$terms[] = array( (int) $t['term_id'], 'qa_city' );
	}
	$t       = wp_insert_term( 'note-' . $run, 'qa_agent_note', array( 'slug' => 'note-' . $run ) );
	$terms[] = array( (int) $t['term_id'], 'qa_agent_note' );
	$haifa   = 'haifa-' . $run;
	$eilat   = 'eilat-' . $run;

	$p1 = $mk(
		'one',
		array(),
		array(
			'qa_rooms'        => 3,
			'qa_price'        => '1500000',
			'_qa_owner_phone' => '050-0000000',
			'qa_not_rest'     => 'not-rest-value',
		),
		array( $haifa )
	);
	wp_set_object_terms( $p1, array( 'note-' . $run ), 'qa_agent_note' );
	$p2     = $mk(
		'two',
		array(),
		array(
			'qa_rooms' => 5,
			'qa_price' => '2500000',
		),
		array( $eilat )
	);
	$p3     = $mk(
		'three',
		array(),
		array(
			'qa_rooms' => 4,
			'qa_price' => '900000',
		),
		array( $haifa )
	);
	$draft  = $mk( 'draft', array( 'post_status' => 'draft' ), array( 'qa_rooms' => 4 ), array( $haifa ) );
	$priv   = $mk( 'private', array( 'post_status' => 'private' ), array( 'qa_rooms' => 4 ), array( $haifa ) );
	$locked = $mk( 'locked', array( 'post_password' => 'pw' . $run ), array( 'qa_rooms' => 4 ), array( $haifa ) );
	$intern = $mk( 'internal', array( 'post_type' => 'qa_internal' ) );
	$plain  = $mk( 'plain', array( 'post_type' => 'post' ) );
	$mine   = array( $p1, $p2, $p3, $draft, $priv, $locked );
	$base   = array(
		'post_type' => 'qa_property',
		'search'    => $run,
		'limit'     => 50,
	);
	$lbase  = array(
		'post_type' => 'qa_property',
		'per_page'  => 50,
	);
	delete_option( 'goldtwmcp_content_fields' );

	// Content type.
	list( $ok, $rows ) = $call( 0, 'searchPosts', $base );
	$check( $ok && $set( array( $p1, $p2, $p3 ) ) === $ids( $rows ), 'guest searchPosts on a public content type: published entries only (draft + private left out; the site search also leaves out password-protected entries for a guest)' );
	list( $ok, $rows ) = $call( 0, 'listPosts', $lbase );
	$check( $ok && $set( array( $p1, $p2, $p3, $locked ) ) === array_values( array_intersect( $ids( $rows ), $mine ) ), 'guest listPosts on a public content type: published entries only' );
	list( , $rows ) = $call( 0, 'listPosts', $lbase + array( 'status' => 'any' ) );
	$got            = array_values( array_intersect( $ids( $rows ), $mine ) );
	$check( ! in_array( $draft, $got, true ) && ! in_array( $priv, $got, true ), 'guest listPosts status=any: still no draft / private entry (read_post)' );
	list( , $rows ) = $call( $users['subscriber'], 'listPosts', $lbase + array( 'status' => 'any' ) );
	$got            = array_values( array_intersect( $ids( $rows ), $mine ) );
	$check( ! in_array( $draft, $got, true ) && ! in_array( $priv, $got, true ), 'subscriber listPosts status=any: no draft / private entry' );
	list( , $rows ) = $call( $users['editor'], 'listPosts', $lbase + array( 'status' => 'any' ) );
	$got            = array_values( array_intersect( $ids( $rows ), $mine ) );
	$check( in_array( $draft, $got, true ) && in_array( $priv, $got, true ), 'editor listPosts status=any: sees draft + private (as wp-admin)' );
	foreach ( array( 'qa_internal', 'no_such_type_' . $run, 'page', 'attachment', 'product', 'revision', 'nav_menu_item' ) as $type ) {
		list( $ok, , $raw ) = $call( $users['editor'], 'listPosts', array( 'post_type' => $type ) );
		$bad                = ! $ok && false !== strpos( $raw, 'rest_invalid_param' ) && false === strpos( $raw, 'internal ' . $run );
		list( $ok2 )        = $call( $users['editor'], 'searchPosts', array( 'post_type' => $type ) );
		$check( $bad && ! $ok2, "post_type=$type refused (list + search), same answer as a type that does not exist" );
	}
	list( $ok )  = $call( 0, 'listPosts', array( 'post_type' => 'qa_nosearch' ) );
	list( $ok2 ) = $call(
		0,
		'searchPosts',
		array(
			'post_type' => 'qa_nosearch',
			'search'    => 'x',
		)
	);
	$check( $ok && ! $ok2, 'a type the site leaves out of its search can be listed but not searched by text' );
	list( $ok, $rows ) = $call(
		0,
		'searchPosts',
		array(
			'search' => $run,
			'limit'  => 50,
		)
	);
	$check( $ok && array( $plain ) === $ids( $rows ), 'no post_type: plain posts only, as before' );
	$row = $rows[0] ?? array();
	$check( ! array_key_exists( 'terms', $row ) && ! array_key_exists( 'fields', $row ), 'a plain post row keeps its shape (no terms / fields keys)' );

	// Taxonomy filters.
	list( $ok, $rows ) = $call( 0, 'searchPosts', $base + array( 'terms' => array( 'qa_city' => $haifa ) ) );
	$check( $ok && $set( array( $p1, $p3 ) ) === $ids( $rows ), 'terms: one public taxonomy term' );
	list( , $rows ) = $call( 0, 'listPosts', $lbase + array( 'terms' => array( 'qa_city' => array( $haifa, $eilat ) ) ) );
	$check( $set( array( $p1, $p2, $p3, $locked ) ) === $ids( $rows ), 'terms: any of several terms (listPosts)' );
	list( $ok, , $raw ) = $call( $users['editor'], 'searchPosts', $base + array( 'terms' => array( 'qa_agent_note' => 'note-' . $run ) ) );
	$check( ! $ok && false !== strpos( $raw, 'rest_invalid_param' ), 'terms: a taxonomy that is not public is refused' );
	list( $ok ) = $call( 0, 'searchPosts', $base + array( 'terms' => array( 'qa_other' => 'x' ) ) );
	$check( ! $ok, 'terms: a public taxonomy of another content type is refused' );
	list( , $rows ) = $call( 0, 'searchPosts', $base );
	$row            = array();
	foreach ( $rows as $r ) {
		if ( (int) $r['id'] === $p1 ) {
			$row = $r;
		}
	}
	$check( array( 'qa_city' ) === array_keys( (array) ( $row['terms'] ?? array() ) ), 'a row carries the terms of its public taxonomies only' );

	// Fields.
	$f = array_column( (array) ( $row['fields'] ?? array() ), 'value', 'key' );
	$check( array( 'qa_rooms' => '3' ) === $f, 'no allow-list: a row carries only the fields the site publishes through REST (show_in_rest)' );
	list( , $rows ) = $call( 0, 'searchPosts', $base + array( 'fields' => array( 'qa_rooms' => array( 'min' => 4 ) ) ) );
	$check( $set( array( $p2, $p3 ) ) === $ids( $rows ), 'fields: numeric minimum on a REST-published field' );
	foreach ( array( 'qa_price', '_qa_owner_phone', 'qa_not_rest' ) as $key ) {
		list( $ok, , $raw ) = $call( $users['editor'], 'searchPosts', $base + array( 'fields' => array( $key => 'x' ) ) );
		$check( ! $ok && false !== strpos( $raw, 'field_not_allowed' ), "fields: $key is neither REST-published nor listed → refused (also for an editor)" );
	}
	update_option( 'goldtwmcp_content_fields', \GoldtWebMCP\Core\Content_Fields::parse_lines( "qa_price | Price\napi_key_thing\n_edit_lock\n" ) );
	$check( array( 'qa_price' ) === array_keys( \GoldtWebMCP\Core\Content_Fields::allowlist() ), 'settings: lock / key-like fields never get on the list' );
	list( , $rows ) = $call(
		0,
		'listPosts',
		$lbase + array(
			'fields' => array( 'qa_price' => array( 'max' => 2000000 ) ),
			'terms'  => array( 'qa_city' => $haifa ),
		)
	);
	$check( $set( array( $p1, $p3 ) ) === $ids( $rows ), 'fields + terms together: a listed field, numeric maximum' );
	list( , $rows ) = $call( 0, 'searchPosts', $base + array( 'fields' => array( 'qa_rooms' => 3 ) ) );
	$check( array( $p1 ) === $ids( $rows ), 'fields: exact value' );
	$f = array_column( (array) ( $rows[0]['fields'] ?? array() ), 'value', 'key' );
	ksort( $f );
	$check(
		array(
			'qa_price' => '1500000',
			'qa_rooms' => '3',
		) === $f,
		'a row carries the listed + REST-published fields, nothing else'
	);
	$check( false === strpos( wp_json_encode( $rows ), '050-0000000' ) && false === strpos( wp_json_encode( $rows ), 'not-rest-value' ), 'unlisted values are nowhere in the answer' );
	list( , $rows ) = $call( 0, 'listPosts', $lbase + array( 'terms' => array( 'qa_city' => $haifa ) ) );
	$lrow           = array();
	foreach ( $rows as $r ) {
		if ( (int) $r['id'] === $locked ) {
			$lrow = $r;
		}
	}
	$check( ! empty( $lrow['protected'] ) && '' === $lrow['content'] && ! array_key_exists( 'fields', $lrow ), 'a password-protected entry: no content and no fields for a guest' );
	list( $ok, , $raw ) = $call(
		0,
		'listPosts',
		$lbase + array(
			'fields' => array( 'qa_rooms' => array( 'min' => 1 ) ),
			'status' => 'any',
		)
	);
	$check( $ok && false === strpos( $raw, "draft $run" ) && false === strpos( $raw, "private $run" ), 'field filter + status=any: a guest still gets no draft / private entry' );
	// Guest (user 0): asking for private / draft entries by status, with filters, returns none of them.
	foreach ( array( 'private', 'draft' ) as $st ) {
		list( $ok, $rows, $raw ) = $call(
			0,
			'listPosts',
			$lbase + array(
				'status' => $st,
				'terms'  => array( 'qa_city' => $haifa ),
				'fields' => array( 'qa_rooms' => 4 ),
			)
		);
		$check( $ok && array() === array_values( array_intersect( $ids( $rows ), $mine ) ) && false === strpos( $raw, "$st $run" ), "guest listPosts status=$st with term + field filters → nothing" );
	}
	list( , $rows ) = $call( 0, 'searchPosts', $base + array( 'fields' => array( 'qa_rooms' => 4 ) ) );
	$check( array( $p3 ) === $ids( $rows ), 'guest searchPosts by field value: only the published entry (draft / private / protected with the same value left out)' );
} finally {
	foreach ( $posts as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( $terms as $t ) {
		wp_delete_term( $t[0], $t[1] );
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $users as $uid ) {
		if ( $uid ) {
			wp_delete_user( $uid );
		}
	}
	if ( null === $old_fields ) {
		delete_option( 'goldtwmcp_content_fields' );
	} else {
		update_option( 'goldtwmcp_content_fields', $old_fields, false );
	}
}
echo "\n$pass passed, $fail failed\n";
