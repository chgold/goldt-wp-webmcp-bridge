<?php
/**
 * Rate limiter without / with Redis — regression on DEV.
 *
 * Run: wp-site dev eval-file wp-content/plugins/goldt-webmcp-bridge/tests/redis-fallback-regression.php
 *
 * A site with no Redis server must not pay a connection attempt, or write a log line, on every
 * request: the limiter looks for Redis only when a rate check is needed, once per request,
 * remembers "no server" for a few minutes in one autoloaded option, and writes at most one log
 * line a day — only when the site owner configured a Redis host (REDIS_HOST).
 *
 * Covers: (A) no Redis, never configured — zero log lines, one attempt per memory period, rate
 * limits correct on transients (per identifier); (B) Redis configured but unreachable — one log
 * line, then silence across many requests and attempts, a second line only a day later;
 * (C) Redis present (a small stand-in server speaking the Redis protocol, started by this test
 * on a free local port and stopped by it) — counters live in Redis, nothing logged, no state
 * stored; the server going away in the middle falls back to transients without an error.
 *
 * Uses its own identifiers and removes what it wrote (option, transients); the PHP error log
 * is pointed at a temporary file for this process only. No user is involved.
 *
 * @package GoldtWebMCP
 */

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals, WordPress.PHP.DevelopmentFunctions, WordPress.PHP.IniSet, WordPress.PHP.DiscouragedPHPFunctions, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors, Squiz.Commenting, Squiz.PHP.CommentedOutCode, Generic.CodeAnalysis.EmptyStatement, Generic.Commenting.DocComment -- CLI test script (runs inside wp eval-file).
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

use GoldtWebMCP\Core\Rate_Limiter;

if ( ! method_exists( Rate_Limiter::class, 'forget_redis' ) ) {
	echo "SKIP the quiet Redis lookup is not in this build\n";
	return;
}

global $wpdb;
$fail  = 0;
$pass  = 0;
$check = static function ( $ok, $label ) use ( &$fail, &$pass ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	$ok ? ++$pass : ++$fail;
};

$opt        = Rate_Limiter::STATE_OPTION;
$had_state  = get_option( $opt, null );
$env        = array(
	'REDIS_HOST'     => getenv( 'REDIS_HOST' ),
	'REDIS_PORT'     => getenv( 'REDIS_PORT' ),
	'REDIS_PASSWORD' => getenv( 'REDIS_PASSWORD' ),
);
$ini        = array(
	'error_log'  => ini_get( 'error_log' ),
	'log_errors' => ini_get( 'log_errors' ),
);
$log_file   = tempnam( sys_get_temp_dir(), 'goldtwmcp-redis-log-' );
$srv_file   = '';
$proc       = null;
$tag        = 'qa_redis_' . strtolower( wp_generate_password( 8, false, false ) );
$attempts   = 0;
$count_fail = static function () use ( &$attempts ) {
	++$attempts;
};
$limit      = 1000;
$per_minute = static function () use ( &$limit ) {
	return $limit;
};
add_action( 'goldtwmcp_rate_limiter_error', $count_fail );
add_filter( 'goldtwmcp_rate_limit_per_minute', $per_minute );
add_filter( 'goldtwmcp_redis_log_failure', '__return_true' );
ini_set( 'log_errors', '1' );
ini_set( 'error_log', $log_file );

$lines = static function () use ( $log_file ) {
	clearstatcache();
	$text = (string) file_get_contents( $log_file );
	return substr_count( $text, 'Redis' );
};
$state = static function () use ( $opt ) {
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( $opt, 'options' );
	wp_cache_delete( 'notoptions', 'options' );
	return get_option( $opt, null );
};
// A new request: nothing known in memory; the stored memory stays.
$request = static function () {
	Rate_Limiter::forget_redis();
	return new Rate_Limiter();
};
$expire  = static function ( $logged_ago = null ) use ( $opt, $state ) {
	$s               = (array) $state();
	$s['down_until'] = time() - 1;
	if ( null !== $logged_ago ) {
		$s['logged_at'] = time() - (int) $logged_ago;
	}
	update_option( $opt, $s, true );
};
$key     = static function ( $id, $window ) {
	return sprintf( 'goldtwmcp_rate_%s_%s_%s_%d', 'api_request', $id, $window, 'minute' === $window ? floor( time() / 60 ) : floor( time() / 3600 ) );
};
// A local port nothing listens on.
$closed = static function () {
	$s    = stream_socket_server( 'tcp://127.0.0.1:0' );
	$name = stream_socket_get_name( $s, false );
	fclose( $s );
	return (int) substr( $name, strrpos( $name, ':' ) + 1 );
};
// The rate-limit behaviour every storage must give: per identifier, counted, limited, reset.
$behaves = static function ( $where, $id ) use ( $check, &$limit ) {
	$limit = 3;
	$rl    = new Rate_Limiter();
	$rl->reset_limits( $id );
	$rl->reset_limits( $id . '_other' );
	$before = $rl->get_remaining_requests( $id );
	$ok     = true;
	for ( $i = 0; $i < 3; $i++ ) {
		$r  = $rl->is_rate_limited( $id );
		$ok = $ok && empty( $r['limited'] );
		$rl->record_request( $id );
	}
	$after = $rl->get_remaining_requests( $id );
	$check( $ok && 3 === (int) $before['remaining_per_minute'] && 0 === (int) $after['remaining_per_minute'] && 3 === (int) $before['remaining_per_hour'] - (int) $after['remaining_per_hour'], "$where: three requests are allowed and counted (minute and hour windows)" );
	$r = $rl->is_rate_limited( $id );
	$check( ! empty( $r['limited'] ) && 'rate_limit_per_minute' === $r['reason'] && 3 === (int) $r['limit'] && 3 === (int) $r['current'] && 60 === (int) $r['retry_after'], "$where: the fourth request in the minute is limited (reason, limit, retry_after)" );
	$r = $rl->is_rate_limited( $id . '_other' );
	$check( empty( $r['limited'] ), "$where: another identifier (another user) is not limited — the count is per user" );
	$r = ( new Rate_Limiter() )->is_rate_limited( $id );
	$check( ! empty( $r['limited'] ), "$where: a second limiter instance sees the same count" );
	$rl->reset_limits( $id );
	$r = $rl->is_rate_limited( $id );
	$check( empty( $r['limited'] ), "$where: reset clears the identifier" );
	$limit = 1000;
};

try {
	// ------------------------------------------------ A. no Redis, never configured.
	putenv( 'REDIS_HOST' );
	putenv( 'REDIS_PASSWORD' );
	putenv( 'REDIS_PORT=' . $closed() );
	delete_option( $opt );
	$check( ! Rate_Limiter::redis_configured(), 'A: no REDIS_HOST = Redis was not configured by the site owner' );
	Rate_Limiter::forget_redis();
	$one = new Rate_Limiter();
	$two = new Rate_Limiter();
	$check( 0 === $attempts && null === $state(), 'A: creating the limiter (every page view does, twice) tries nothing and stores nothing' );
	$r = $one->is_rate_limited( $tag . '_a' );
	$two->is_rate_limited( $tag . '_a' );
	$two->record_request( $tag . '_a' );
	$s = $state();
	$check( empty( $r['limited'] ) && 1 === $attempts, 'A: the first rate check tries Redis once for the whole request (both instances), then falls back' );
	$check( is_array( $s ) && (int) $s['down_until'] > time() + Rate_Limiter::RETRY_AFTER - 10 && (int) $s['down_until'] <= time() + Rate_Limiter::RETRY_AFTER && 0 === (int) $s['logged_at'], 'A: "no server" is remembered for ' . Rate_Limiter::RETRY_AFTER . ' seconds' );
	$auto = (string) $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $opt ) );
	$check( in_array( $auto, array( 'yes', 'on', 'auto', 'auto-on' ), true ), 'A: the memory is one autoloaded option (no extra query per request): autoload=' . $auto );
	$check( ! $one->is_using_redis() && false === $one->get_remaining_requests( $tag . '_a' )['using_redis'], 'A: the limiter reports it is not using Redis' );
	for ( $i = 0; $i < 25; $i++ ) {
		$rl = $request();
		$rl->is_rate_limited( $tag . '_a' );
		$rl->record_request( $tag . '_a' );
	}
	$check( 1 === $attempts, 'A: 25 more requests: no new connection attempt (still 1)' );
	$check( 0 === $lines(), 'A: zero log lines' );
	$expire();
	$request()->is_rate_limited( $tag . '_a' );
	$check( 2 === $attempts && 0 === $lines(), 'A: after the memory ran out: one new attempt, still zero log lines (never configured = never logged)' );
	$check( 26 === 1000 - (int) ( new Rate_Limiter() )->get_remaining_requests( $tag . '_a' )['remaining_per_hour'], 'A: every request was counted on the fallback (26)' );
	$check( 26 === (int) get_transient( $key( $tag . '_a', 'hour' ) ), 'A: the fallback storage is a WordPress transient per identifier and window' );
	$behaves( 'A (transients)', $tag . '_ab' );

	// ------------------------------------------------ B. configured, unreachable.
	putenv( 'REDIS_HOST=127.0.0.1' );
	putenv( 'REDIS_PORT=' . $closed() );
	delete_option( $opt );
	$attempts = 0;
	$check( Rate_Limiter::redis_configured(), 'B: REDIS_HOST set = configured' );
	$r = $request()->is_rate_limited( $tag . '_b' );
	$check( empty( $r['limited'] ) && 1 === $attempts && 1 === $lines(), 'B: first failure: the request is served, ONE log line' );
	$text = (string) file_get_contents( $log_file );
	$check( false !== strpos( $text, 'Goldnat AI Connect: Redis connection failed' ) && false !== strpos( $text, 'transients' ), 'B: the line says what failed and that transients are used meanwhile' );
	$s = $state();
	$check( is_array( $s ) && abs( (int) $s['logged_at'] - time() ) < 10, 'B: the time of the line is remembered' );
	for ( $i = 0; $i < 25; $i++ ) {
		$rl = $request();
		$rl->is_rate_limited( $tag . '_b' );
		$rl->record_request( $tag . '_b' );
	}
	$check( 1 === $attempts && 1 === $lines(), 'B: 25 more requests: no attempt, no line' );
	for ( $i = 0; $i < 5; $i++ ) {
		$expire();
		$request()->is_rate_limited( $tag . '_b' );
	}
	$check( 6 === $attempts && 1 === $lines(), 'B: five more real attempts (memory ran out each time): still ONE line' );
	$expire( Rate_Limiter::LOG_INTERVAL - 60 );
	$request()->is_rate_limited( $tag . '_b' );
	$check( 1 === $lines(), 'B: 23h59 after the line: still one' );
	$expire( Rate_Limiter::LOG_INTERVAL + 1 );
	$request()->is_rate_limited( $tag . '_b' );
	$check( 2 === $lines(), 'B: a day after the line: one more (at most one per day)' );
	$behaves( 'B (transients)', $tag . '_bb' );
	$check( 2 === $lines(), 'B: rate limiting on the fallback wrote nothing' );

	// ------------------------------------------------ C. Redis present.
	$srv_file = tempnam( sys_get_temp_dir(), 'goldtwmcp-redis-srv-' );
	file_put_contents(
		$srv_file,
		'<?php
$s = stream_socket_server( "tcp://127.0.0.1:0" );
$n = stream_socket_get_name( $s, false );
echo substr( $n, strrpos( $n, ":" ) + 1 ) . "\n";
$c = array(); $b = array(); $d = array();
function parse( &$buf ) {
	if ( "" === $buf || "*" !== $buf[0] ) { return null; }
	$p = strpos( $buf, "\r\n" ); if ( false === $p ) { return null; }
	$n = (int) substr( $buf, 1, $p - 1 ); $o = $p + 2; $a = array();
	for ( $i = 0; $i < $n; $i++ ) {
		$p = strpos( $buf, "\r\n", $o ); if ( false === $p ) { return null; }
		$l = (int) substr( $buf, $o + 1, $p - $o - 1 ); $o = $p + 2;
		if ( strlen( $buf ) < $o + $l + 2 ) { return null; }
		$a[] = substr( $buf, $o, $l ); $o += $l + 2;
	}
	$buf = (string) substr( $buf, $o );
	return $a;
}
while ( true ) {
	$r = array_merge( array( $s ), array_values( $c ) ); $w = null; $e = null;
	if ( ! stream_select( $r, $w, $e, 30 ) ) { exit( 0 ); } // Nobody talked for 30 s: stop.
	foreach ( $r as $x ) {
		if ( $x === $s ) { $k = stream_socket_accept( $s, 0 ); if ( $k ) { $c[ (int) $k ] = $k; $b[ (int) $k ] = ""; } continue; }
		$i = (int) $x; $in = fread( $x, 8192 );
		if ( "" === $in || false === $in ) { fclose( $x ); unset( $c[ $i ], $b[ $i ] ); continue; }
		$b[ $i ] .= $in;
		while ( null !== ( $a = parse( $b[ $i ] ) ) ) {
			$cmd = strtoupper( (string) $a[0] ); $key = isset( $a[1] ) ? $a[1] : "";
			if ( "PING" === $cmd ) { $out = "+PONG\r\n"; }
			elseif ( "GET" === $cmd ) { $out = isset( $d[ $key ] ) ? "$" . strlen( (string) $d[ $key ] ) . "\r\n" . $d[ $key ] . "\r\n" : "$-1\r\n"; }
			elseif ( "INCR" === $cmd ) { $d[ $key ] = ( isset( $d[ $key ] ) ? (int) $d[ $key ] : 0 ) + 1; $out = ":" . $d[ $key ] . "\r\n"; }
			elseif ( "EXPIRE" === $cmd ) { $out = ":1\r\n"; }
			elseif ( "DEL" === $cmd ) { $had = isset( $d[ $key ] ) ? 1 : 0; unset( $d[ $key ] ); $out = ":" . $had . "\r\n"; }
			else { $out = "-ERR unknown command\r\n"; }
			fwrite( $x, $out );
		}
	}
}
'
	);
	$proc = proc_open( array( PHP_BINARY, '-n', $srv_file ), array( 1 => array( 'pipe', 'w' ) ), $pipes );
	$port = is_resource( $proc ) ? (int) trim( (string) fgets( $pipes[1] ) ) : 0;
	if ( $port <= 0 ) {
		throw new \RuntimeException( 'the stand-in Redis server did not start' );
	}
	putenv( 'REDIS_HOST=127.0.0.1' );
	putenv( 'REDIS_PORT=' . $port );
	delete_option( $opt );
	$attempts = 0;
	$before   = $lines();
	$rl       = $request();
	$check( $rl->is_using_redis() && true === $rl->get_remaining_requests( $tag . '_c' )['using_redis'], 'C: a Redis server answers: the limiter uses it' );
	$behaves( 'C (Redis)', $tag . '_c' );
	$rl = $request();
	$rl->record_request( $tag . '_c' );
	$rl->record_request( $tag . '_c' );
	$check( false === get_transient( $key( $tag . '_c', 'minute' ) ) && false === get_transient( $key( $tag . '_c', 'hour' ) ), 'C: the counters are in Redis, not in transients (as before)' );
	$check( 2 === 1000 - (int) $request()->get_remaining_requests( $tag . '_c' )['remaining_per_minute'], 'C: a new request reads the same counters from Redis' );
	$check( 0 === $attempts && $lines() === $before && null === $state(), 'C: nothing failed, nothing logged, no state stored' );

	// The server goes away in the middle of a request.
	$rl = $request();
	$rl->is_rate_limited( $tag . '_c' );
	proc_terminate( $proc );
	proc_close( $proc );
	$proc = null;
	$r    = $rl->is_rate_limited( $tag . '_c2' );
	$rl->record_request( $tag . '_c2' );
	$rem = $rl->get_remaining_requests( $tag . '_c2' );
	$check( is_array( $r ) && empty( $r['limited'] ) && 1 === 1000 - (int) $rem['remaining_per_minute'] && false === $rem['using_redis'], 'C: the server went away mid-request: the call is served from transients, no error' );
	$check( 1 === $attempts && $lines() === $before + 1 && is_array( $state() ), 'C: one failure noticed, one log line (configured host), remembered' );
	$request()->is_rate_limited( $tag . '_c2' );
	$check( 1 === $attempts && $lines() === $before + 1, 'C: the next request does not try again and does not log' );
} catch ( \Throwable $e ) {
	echo 'FAIL exception: ' . get_class( $e ) . ': ' . $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() . "\n";
	++$fail;
} finally {
	if ( is_resource( $proc ) ) {
		proc_terminate( $proc );
		proc_close( $proc );
	}
	foreach ( $env as $name => $value ) {
		false === $value ? putenv( $name ) : putenv( $name . '=' . $value );
	}
	foreach ( $ini as $name => $value ) {
		ini_set( $name, (string) $value );
	}
	remove_action( 'goldtwmcp_rate_limiter_error', $count_fail );
	remove_filter( 'goldtwmcp_rate_limit_per_minute', $per_minute );
	remove_filter( 'goldtwmcp_redis_log_failure', '__return_true' );
	Rate_Limiter::forget_redis();
	if ( null === $had_state ) {
		delete_option( $opt );
	} else {
		update_option( $opt, $had_state, true );
	}
	$like = '%' . $wpdb->esc_like( 'goldtwmcp_rate_api_request_' . $tag ) . '%';
	foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) ) as $name ) {
		delete_option( $name );
	}
	@unlink( $log_file );
	if ( '' !== $srv_file ) {
		@unlink( $srv_file );
	}
}

echo "\nredis-fallback-regression: {$pass} passed, {$fail} failed\n";
if ( $fail > 0 ) {
	WP_CLI::halt( 1 );
}
