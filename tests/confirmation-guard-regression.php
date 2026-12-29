<?php
/**
 * Regression test: who may decide a waiting action, and where the user is sent to decide.
 *
 * From the independent security review of 2026-12-29:
 *   - Confirmation::confirm() / reject() trusted their caller. They now check the request themselves: only
 *     the owner's own signed-in browser session (the WordPress login cookie of that user) — never a request
 *     that carries a Bearer token, never a "current user" that was set without a session. WP-CLI (a real
 *     command line) is accepted; the goldtwmcp_confirmation_cli_decisions filter turns that off, which is
 *     how this test reaches the cookie rule.
 *   - The confirm address an add-on gives (filter goldtwmcp_confirm_url) was compared by host only. It must
 *     now have the same scheme, host AND port as the site's home URL; anything else → the wp-admin page.
 *
 * Own fixtures (two editors, a throw-away module, waiting actions, login sessions), removed again.
 *
 *   wp --path=/workspace/platforms/wordpress eval-file tests/confirmation-guard-regression.php
 *
 * Exit status 0 = every check passed, 1 = at least one failed.
 *
 * @package GoldtWebMCP
 */

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.NamingConventions.PrefixAllGlobals, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.DB.DirectDatabaseQuery, Generic.Files.OneObjectStructurePerFile, Squiz.Commenting, WordPress.Security.ValidatedSanitizedInput, WordPress.Files.FileName -- CLI test script.
if ( ! defined( 'WP_CLI' ) ) {
	exit;
}
use GoldtWebMCP\Core\Confirmation;

/**
 * Throw-away module: one tool that always needs the user's confirmation and counts its runs.
 */
class QACg_Module extends \GoldtWebMCP\Modules\Module_Base {
	public static $runs    = 0;
	protected $module_name = 'qacg';

	protected function register_tools() {
		$this->register_tool(
			'deleteThing',
			array(
				'description'    => 'qa',
				'input_schema'   => array(
					'type'       => 'object',
					'required'   => array( 'thing_id' ),
					'properties' => array( 'thing_id' => array( 'type' => 'integer' ) ),
				),
				'required_scope' => 'delete',
				'confirmation'   => 'required',
				'callback'       => array( $this, 'run' ),
			)
		);
	}

	public function run() {
		++self::$runs;
		return array( 'ok' => true );
	}
}

$pass   = 0;
$fail   = 0;
$check  = static function ( $ok, $label, $extra = null ) use ( &$pass, &$fail ) {
	$ok ? ++$pass : ++$fail;
	echo ( $ok ? '  ok   ' : '  FAIL ' ) . $label . ( ! $ok && null !== $extra ? ' → ' . substr( (string) wp_json_encode( $extra ), 0, 300 ) : '' ) . "\n";
};
$tag    = 'qacg' . wp_rand( 1000, 9999 );
$users  = array();
$ids    = array();
$saved  = array( $_SERVER, $_COOKIE );
$no_cli = '__return_false';
$status = static function ( $id ) {
	$a = Confirmation::get_action( $id );
	return $a ? (string) $a['status'] : '';
};
$events = static function ( $id, $event ) {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}goldtwmcp_confirmation_log WHERE action_id = %s AND event = %s", $id, $event ) );
};
$cookie = static function ( $uid ) {
	$exp   = time() + 600;
	$token = WP_Session_Tokens::get_instance( $uid )->create( $exp );
	return wp_generate_auth_cookie( $uid, $exp, 'logged_in', $token );
};
try {
	$make     = static function ( $n ) use ( $tag, &$users ) {
		$id      = (int) wp_insert_user(
			array(
				'user_login' => $tag . '_' . $n,
				'user_pass'  => wp_generate_password( 24 ),
				'user_email' => $tag . '_' . $n . '@example.invalid',
				'role'       => 'editor',
			)
		);
		$users[] = $id;
		return $id;
	};
	$owner    = $make( 'owner' );
	$other    = $make( 'other' );
	$endpoint = GoldtWebMCP_Plugin::instance()->get_tools_endpoint();
	$endpoint->register_module( new QACg_Module( null ) );
	$gateway = goldtwmcp_tool_gateway();
	$ask     = static function ( $n ) use ( $gateway, $owner, &$ids ) {
		$g     = $gateway->call_as( $owner, 'qacg.deleteThing', array( 'thing_id' => $n ), array( 'caller' => 'qa-test' ) );
		$id    = (string) ( $g['confirmation']['confirmation_id'] ?? '' );
		$ids[] = $id;
		return $id;
	};

	echo "== 1. A request that carries a Bearer token never decides ==\n";
	$id = $ask( 1 );
	$check( '' !== $id && 'pending' === $status( $id ) && 0 === QACg_Module::$runs, 'B0 a waiting action exists; nothing ran' );
	wp_set_current_user( $owner );
	foreach ( array(
		'HTTP_AUTHORIZATION'          => 'Bearer anything',
		'REDIRECT_HTTP_AUTHORIZATION' => 'Bearer anything',
		'HTTP_AUTHORIZATION '         => 'bearer lower-case',
	) as $key => $value ) {
		$key             = trim( $key );
		$_SERVER[ $key ] = $value;
		$out             = Confirmation::confirm( $id );
		$rej             = Confirmation::reject( $id );
		$check( false === $out['ok'] && 'not_allowed' === $out['status'] && false === $rej && 'pending' === $status( $id ) && 0 === QACg_Module::$runs, "B1 {$key}: {$value} → confirm refused (not_allowed), reject refused, the action still waits, nothing ran", array( $out, $rej, $status( $id ) ) );
		unset( $_SERVER[ $key ] );
	}
	// Even with the owner's valid login cookie next to it.
	$_COOKIE[ LOGGED_IN_COOKIE ]   = $cookie( $owner );
	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer anything';
	add_filter( 'goldtwmcp_confirmation_cli_decisions', $no_cli );
	$out = Confirmation::confirm( $id );
	$check( 'not_allowed' === $out['status'] && false === Confirmation::reject( $id ) && 'pending' === $status( $id ) && 0 === QACg_Module::$runs, 'B2 a Bearer token together with the login cookie is refused as well', $out );
	unset( $_SERVER['HTTP_AUTHORIZATION'], $_COOKIE[ LOGGED_IN_COOKIE ] );
	$check( $events( $id, 'decision_refused' ) >= 8, 'B3 every refused attempt is in the confirmation log (decision_refused)', $events( $id, 'decision_refused' ) );

	echo "\n== 2. A \"current user\" without a browser session never decides ==\n";
	// The command-line exception is off from here (filter), so the web rule applies: the login cookie.
	wp_set_current_user( $owner ); // What a token path does: a user, no cookie.
	$out = Confirmation::confirm( $id );
	$check( 'not_allowed' === $out['status'] && false === Confirmation::reject( $id ) && 'pending' === $status( $id ) && 0 === QACg_Module::$runs, 'S1 no login cookie → refused', $out );
	$_COOKIE[ LOGGED_IN_COOKIE ] = $cookie( $other );
	$out                         = Confirmation::confirm( $id );
	$check( 'not_allowed' === $out['status'] && false === Confirmation::reject( $id ) && 'pending' === $status( $id ), 'S2 the login cookie of ANOTHER user → refused', $out );
	$_COOKIE[ LOGGED_IN_COOKIE ] = 'garbage|1|x|y';
	$out                         = Confirmation::confirm( $id );
	$check( 'not_allowed' === $out['status'] && 'pending' === $status( $id ), 'S3 a forged cookie → refused', $out );
	wp_set_current_user( 0 );
	$_COOKIE[ LOGGED_IN_COOKIE ] = $cookie( $owner );
	$out                         = Confirmation::confirm( $id );
	$check( 'not_allowed' === $out['status'] && false === Confirmation::reject( $id ) && 'pending' === $status( $id ), 'S4 nobody signed in → refused', $out );
	wp_set_current_user( $other );
	$_COOKIE[ LOGGED_IN_COOKIE ] = $cookie( $other );
	$out                         = Confirmation::confirm( $id );
	$check( 'not_found' === $out['status'] && false === Confirmation::reject( $id ) && 'pending' === $status( $id ) && 0 === QACg_Module::$runs, 'S5 another user in their own real session → still not theirs (not_found), nothing ran', $out );

	echo "\n== 3. The owner in their own browser session decides ==\n";
	wp_set_current_user( $owner );
	$_COOKIE[ LOGGED_IN_COOKIE ] = $cookie( $owner );
	$out                         = Confirmation::confirm( $id );
	$check( true === $out['ok'] && 'executed' === $out['status'] && 1 === QACg_Module::$runs && 'executed' === $status( $id ), 'O1 owner + own login cookie → confirmed, ran once', $out );
	$out = Confirmation::confirm( $id );
	$check( false === $out['ok'] && 1 === QACg_Module::$runs, 'O2 a second confirm does not run it again', $out );
	$id2 = $ask( 2 );
	wp_set_current_user( $owner );
	$check( true === Confirmation::reject( $id2 ) && 'rejected' === $status( $id2 ) && 1 === QACg_Module::$runs, 'O3 owner + own login cookie → rejected' );
	unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
	remove_filter( 'goldtwmcp_confirmation_cli_decisions', $no_cli );
	$id3 = $ask( 3 );
	wp_set_current_user( $owner );
	$out = Confirmation::confirm( $id3 );
	$check( true === $out['ok'] && 2 === QACg_Module::$runs, 'O4 from the command line (WP-CLI, no token) the owner still decides — the test suites and site tools rely on it', $out );
	$check( true === Confirmation::is_user_decision_context(), 'O5 is_user_decision_context(): true for a signed-in user on the command line' );
	wp_set_current_user( 0 );
	$check( false === Confirmation::is_user_decision_context(), 'O6 … false for nobody' );

	echo "\n== 4. The add-on's confirm address: same scheme, host and port as the site ==\n";
	$home         = home_url( '/' );
	$p            = wp_parse_url( $home );
	$scheme       = strtolower( (string) $p['scheme'] );
	$host         = strtolower( (string) $p['host'] );
	$port         = isset( $p['port'] ) ? (int) $p['port'] : ( 'https' === $scheme ? 443 : 80 );
	$hp           = $host . ( isset( $p['port'] ) ? ':' . $port : '' );
	$other_scheme = 'https' === $scheme ? 'http' : 'https';
	$base         = Confirmation::confirm_url( 'conf_x', $owner );
	$try          = '';
	$own          = static function ( $url, $cid, $user, $tool ) use ( &$try ) {
		return 'qacg.ownTool' === $tool ? $try : $url;
	};
	add_filter( 'goldtwmcp_confirm_url', $own, 10, 4 );
	$good = array(
		'same origin'                  => home_url( '/my-account/?confirm=conf_x' ),
		'host in another case'         => $scheme . '://' . strtoupper( $hp ) . '/my-account/?c=1',
		'the default port spelled out' => isset( $p['port'] ) ? $scheme . '://' . $hp . '/x' : $scheme . '://' . $host . ':' . $port . '/x',
	);
	foreach ( $good as $label => $u ) {
		$try = $u;
		$got = Confirmation::confirm_url( 'conf_x', $owner, 'qacg.ownTool' );
		$check( $got !== $base && esc_url_raw( $u ) === $got && Confirmation::same_origin_as_home( $u ), "U1 accepted: {$label}", array( $u, $got ) );
	}
	$bad = array(
		'another host'                     => 'https://evil.example/confirm?id=1',
		'the other scheme'                 => $other_scheme . '://' . $host . '/my-account/',
		'another port'                     => $scheme . '://' . $host . ':8444/my-account/',
		'the other scheme\'s default port' => $scheme . '://' . $host . ':' . ( 443 === $port ? 80 : 443 ) . '/my-account/',
		'a sub-domain'                     => $scheme . '://pay.' . $hp . '/x',
		'the host as a prefix'             => $scheme . '://' . $host . '.evil.example/x',
		'a user name before the host'      => $scheme . '://' . $host . '@evil.example/x',
		'a user name on our host'          => $scheme . '://user:pass@' . $hp . '/x',
		'a backslash'                      => $scheme . '://' . $hp . '\\@evil.example/x',
		'white space'                      => $scheme . '://' . $hp . "/x\n",
		'no scheme'                        => '//' . $hp . '/my-account/',
		'a relative path'                  => '/my-account/',
		'javascript:'                      => 'javascript:alert(1)',
		'data:'                            => 'data:text/html,x',
		'empty'                            => '',
	);
	foreach ( $bad as $label => $u ) {
		$try = $u;
		$check( Confirmation::confirm_url( 'conf_x', $owner, 'qacg.ownTool' ) === $base && ! Confirmation::same_origin_as_home( $u ), "U2 ignored (wp-admin page instead): {$label}", $u );
	}
	foreach ( array(
		'an array' => array( 'x' ),
		'null'     => null,
		'false'    => false,
	) as $label => $u ) {
		$try = $u;
		$check( Confirmation::confirm_url( 'conf_x', $owner, 'qacg.ownTool' ) === $base, "U3 ignored: {$label}" );
	}
	remove_filter( 'goldtwmcp_confirm_url', $own, 10 );
} finally {
	remove_filter( 'goldtwmcp_confirmation_cli_decisions', $no_cli );
	list( $_SERVER, $_COOKIE ) = $saved;
	wp_set_current_user( 0 );
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( array_filter( $ids ) as $i ) {
		$wpdb->delete( $wpdb->prefix . 'goldtwmcp_pending_actions', array( 'id' => $i ) );
		$wpdb->delete( $wpdb->prefix . 'goldtwmcp_confirmation_log', array( 'action_id' => $i ) );
	}
	foreach ( $users as $u ) {
		if ( $u ) {
			WP_Session_Tokens::get_instance( $u )->destroy_all();
			$wpdb->delete( $wpdb->prefix . 'goldtwmcp_oauth_tokens', array( 'user_id' => $u ) );
			$wpdb->delete( $wpdb->prefix . 'aiconnect_token_registry', array( 'user_id' => $u ) );
			wp_delete_user( $u );
		}
	}
}
echo "\nRESULT: {$pass} passed, {$fail} failed\n";
exit( $fail ? 1 : 0 );
