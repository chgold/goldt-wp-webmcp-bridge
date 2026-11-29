<?php
/**
 * SEC-25 regression (1.2.17): the core read tools enforce what WordPress itself enforces before
 * showing the same object — media of unreadable posts, menus outside theme locations, Site Health data.
 * Creates its own fixtures (users, posts, attachments, a menu) and deletes them again.
 *
 *   wp eval-file wp-content/plugins/goldt-webmcp-bridge/tests/sec25-view-checks.php
 *
 * @package GoldtWebMCP
 */

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.NamingConventions.PrefixAllGlobals, WordPress.PHP.DiscouragedPHPFunctions, WordPress.PHP.DevelopmentFunctions, WordPress.DB.DirectDatabaseQuery -- CLI test script (runs inside wp eval-file).
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
if ( ! function_exists( 'goldtwmcp_tool_gateway' ) ) {
	echo "SKIP the GoldT WebMCP Bridge is not active\n";
	return;
}
$gw    = goldtwmcp_tool_gateway();
$fail  = 0;
$pass  = 0;
$users = array();
$posts = array();
$check = static function ( $ok, $label ) use ( &$fail, &$pass ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	$ok ? ++$pass : ++$fail;
};
$user = static function ( $role ) use ( &$users ) {
	$login = 'qa_sec25_' . $role . '_' . wp_generate_password( 6, false, false );
	$id    = wp_insert_user(
		array(
			'user_login' => $login,
			'user_pass'  => wp_generate_password( 24 ),
			'user_email' => $login . '@example.invalid',
			'role'       => $role,
		)
	);
	if ( is_wp_error( $id ) ) {
		throw new \RuntimeException( 'fixture user: ' . $id->get_error_code() );
	}
	$users[] = (int) $id;
	return (int) $id;
};
$post = static function ( array $args ) use ( &$posts ) {
	$id = wp_insert_post(
		array_merge(
			array(
				'post_title'   => 'QA SEC-25 ' . wp_generate_password( 6, false, false ),
				'post_content' => 'qa-sec25 body',
				'post_status'  => 'publish',
				'post_type'    => 'post',
			),
			$args
		),
		true
	);
	if ( is_wp_error( $id ) ) {
		throw new \RuntimeException( 'fixture post: ' . $id->get_error_code() );
	}
	$posts[] = (int) $id;
	return (int) $id;
};
$call = static function ( $uid, $tool, array $args = array() ) use ( $gw ) {
	return $gw->call_as( $uid, $tool, $args, array( 'caller' => 'qa-sec25', 'rate_bucket' => 'qa-sec25-' . wp_generate_password( 6, false, false ) ) );
};
$data = static function ( array $r ) {
	$res = $r['result'] ?? array();
	return isset( $res['data'] ) ? $res['data'] : $res;
};
$cleanup = static function () use ( &$users, &$posts ) {
	foreach ( array_reverse( $posts ) as $id ) {
		wp_delete_post( $id, true );
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $users as $id ) {
		wp_delete_user( $id );
	}
};
try {
	$admin = $user( 'administrator' );
	$auth  = $user( 'author' );
	$sub   = $user( 'subscriber' );

	$draft   = $post( array( 'post_status' => 'draft', 'post_author' => $auth ) );
	$private = $post( array( 'post_status' => 'private', 'post_author' => $auth ) );
	$public  = $post( array( 'post_author' => $auth ) );
	$att     = static function ( $parent ) use ( $post, $auth ) {
		return $post(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_parent'    => $parent,
				'post_author'    => $auth,
				'post_mime_type' => 'image/png',
				'guid'           => home_url( '/qa-sec25.png' ),
			)
		);
	};
	$att_draft   = $att( $draft );
	$att_private = $att( $private );
	$att_public  = $att( $public );

	// getMedia: attachments of a draft / private post are hidden from a subscriber (REST rule).
	$r = $call( $sub, 'wordpress.getMedia', array( 'id' => $att_draft ) );
	$check( ! $r['success'] && 404 === $r['status'], 'getMedia: subscriber, attachment of another user\'s draft -> 404' );
	$r = $call( $sub, 'wordpress.getMedia', array( 'id' => $att_private ) );
	$check( ! $r['success'] && 404 === $r['status'], 'getMedia: subscriber, attachment of a private post -> 404' );
	$r = $call( $sub, 'wordpress.getMedia', array( 'id' => $att_public ) );
	$check( $r['success'] && (int) ( $data( $r )['id'] ?? 0 ) === $att_public, 'getMedia: subscriber, attachment of a published post -> shown' );
	$r = $call( $auth, 'wordpress.getMedia', array( 'id' => $att_draft ) );
	$check( $r['success'], 'getMedia: the author sees the attachment of his own draft' );

	// listMedia / searchMedia filter the same way.
	$ids = static function ( $r ) use ( $data ) {
		return array_map( static fn( $m ) => (int) $m['id'], (array) ( $data( $r )['media'] ?? array() ) );
	};
	$r = $call( $sub, 'wordpress.listMedia', array( 'author' => $auth, 'per_page' => 50 ) );
	$l = $ids( $r );
	$check( $r['success'] && in_array( $att_public, $l, true ) && ! in_array( $att_draft, $l, true ) && ! in_array( $att_private, $l, true ), 'listMedia: subscriber sees only the attachment of the published post' );
	$r = $call( $sub, 'wordpress.searchMedia', array( 'search' => 'QA SEC-25', 'per_page' => 100 ) );
	$l = $ids( $r );
	$check( $r['success'] && ! in_array( $att_draft, $l, true ) && ! in_array( $att_private, $l, true ), 'searchMedia: no attachment of a draft / private post for a subscriber' );
	$r = $call( $admin, 'wordpress.listMedia', array( 'author' => $auth, 'per_page' => 50 ) );
	$l = $ids( $r );
	$check( in_array( $att_draft, $l, true ) && in_array( $att_private, $l, true ), 'listMedia: an administrator still sees every attachment' );

	// getMenus: a menu in no theme location is visible to menu managers only.
	$menu_name = 'QA SEC-25 hidden menu ' . wp_generate_password( 4, false, false );
	$menu_id   = wp_create_nav_menu( $menu_name );
	if ( is_wp_error( $menu_id ) ) {
		throw new \RuntimeException( 'fixture menu' );
	}
	try {
		$names = static function ( $r ) use ( $data ) {
			return array_map( static fn( $m ) => (string) $m['name'], (array) $data( $r ) );
		};
		$r = $call( $sub, 'wordpress.getMenus' );
		$check( $r['success'] && ! in_array( $menu_name, $names( $r ), true ), 'getMenus: a menu in no theme location is hidden from a subscriber' );
		$r = $call( $admin, 'wordpress.getMenus' );
		$check( $r['success'] && in_array( $menu_name, $names( $r ), true ), 'getMenus: an administrator (edit_theme_options) still sees it' );
	} finally {
		wp_delete_nav_menu( $menu_id );
	}

	// getSiteInfo: the PHP version is Site Health information.
	$r = $call( $sub, 'wordpress.getSiteInfo' );
	$d = $data( $r );
	$check( $r['success'] && array_key_exists( 'php_version', $d ) && null === $d['php_version'], 'getSiteInfo: no PHP version for a subscriber' );
	$r = $call( $admin, 'wordpress.getSiteInfo' );
	$check( $r['success'] && PHP_VERSION === ( $data( $r )['php_version'] ?? '' ), 'getSiteInfo: an administrator still gets the PHP version' );

	// One owner per tool name: the manifest advertises the definition that really runs (1.2.17).
	$ep  = \GoldtWebMCP_Plugin::instance()->get_tools_endpoint();
	$rp  = new \ReflectionProperty( $ep, 'modules' );
	$rp->setAccessible( true );
	$own = array();
	foreach ( $rp->getValue( $ep ) as $mods ) {
		foreach ( $mods as $m ) {
			foreach ( $m->get_tools() as $t ) {
				$own[ $t['name'] ][] = $t;
			}
		}
	}
	$dups = array_keys( array_filter( $own, static fn( $l ) => count( $l ) > 1 ) );
	$check( ! $dups, 'no tool name is registered by two modules (' . implode( ', ', $dups ) . ')' );
	$man  = \GoldtWebMCP_Plugin::instance()->get_manifest_instance();
	$mr   = new \ReflectionProperty( $man, 'tools' );
	$mr->setAccessible( true );
	$mt   = $mr->getValue( $man );
	$diff = array();
	foreach ( $own as $n => $l ) {
		if ( isset( $mt[ $n ] ) && wp_json_encode( $mt[ $n ]['input_schema'] ) !== wp_json_encode( $l[0]['input_schema'] ) ) {
			$diff[] = $n;
		}
	}
	$check( ! $diff, 'the manifest schema of every tool is the schema of the handler that runs (' . implode( ', ', array_slice( $diff, 0, 5 ) ) . ')' );

	// Unchanged (OK sample): getPost of another user's draft stays hidden.
	$r = $call( $sub, 'wordpress.getPost', array( 'identifier' => $draft ) );
	$check( ! $r['success'], 'getPost: subscriber, another user\'s draft -> refused (unchanged)' );
} catch ( \Throwable $e ) {
	echo 'FAIL exception ' . get_class( $e ) . ': ' . $e->getMessage() . "\n";
	++$fail;
}
$cleanup();
echo $fail ? "FAILED: {$fail} (passed {$pass})\n" : "OK ({$pass} checks)\n";
if ( $fail ) {
	exit( 1 );
}
