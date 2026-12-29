<?php
/**
 * The bundled libraries are really in the package, and the rate limiter never stops a request
 * because of them — regression.
 *
 * Run: wp-site dev eval-file wp-content/plugins/goldt-webmcp-bridge/tests/vendor-files-regression.php
 * (in its own process: part B needs a process in which Predis has not opened a connection yet).
 *
 * Why: vendor/psr/http-message was committed as a gitlink (a nested repository, mode 160000), so
 * every package built from a clean git checkout (versions 1.2.17 to 1.7.0 of our own ZIP) had
 * that folder empty. On a site with a Redis server on the default address Predis then loaded
 * Predis\Connection\Resource\Stream, which implements Psr\Http\Message\StreamInterface, and PHP
 * stopped with `Error: Interface "Psr\Http\Message\StreamInterface" not found` — an \Error, which
 * the limiter's `catch ( \Exception )` did not catch.
 *
 * Covers: (A) every library named in vendor/composer/installed.json has its files and there is
 * no empty folder under vendor/ (the git side — no gitlink in the tree, the files are tracked,
 * our own copy is the one that loads — is tests/unit/vendor-tree.php, which runs without
 * WordPress as the user who owns the checkout); (B) the missing
 * interface, simulated (an autoloader that answers for that one interface the way PHP does when
 * the file is not there, and a small stand-in Redis server on a free local port so the connection
 * succeeds): the request is served by the transient counters with the same limits, no error; the
 * same for an \Error thrown by any later Redis command; (C) with the files in place,
 * Predis\Connection\Resource\Stream loads and the limiter really talks to the stand-in server.
 *
 * Uses its own identifiers and removes what it wrote (option, transients); the PHP error log is
 * pointed at a temporary file for this process only. No user is involved.
 *
 * @package GoldtWebMCP
 */

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals, WordPress.PHP.DevelopmentFunctions, WordPress.PHP.IniSet, WordPress.PHP.DiscouragedPHPFunctions, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors, WordPress.Security.EscapeOutput.ExceptionNotEscaped, Squiz.Commenting, Squiz.PHP.CommentedOutCode, Generic.CodeAnalysis.EmptyStatement, Generic.Commenting.DocComment, Generic.CodeAnalysis.UnusedFunctionParameter -- CLI test script (runs inside wp eval-file).
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

use GoldtWebMCP\Core\Rate_Limiter;

global $wpdb;
$fail  = 0;
$pass  = 0;
$check = static function ( $ok, $label ) use ( &$fail, &$pass ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	$ok ? ++$pass : ++$fail;
};

$root      = dirname( __DIR__ );
$iface     = 'Psr\Http\Message\StreamInterface';
$stream    = 'Predis\Connection\Resource\Stream';
$can_quiet = method_exists( Rate_Limiter::class, 'forget_redis' );

// ---------------------------------------------------- A. the files are in the tree.
$installed = json_decode( (string) file_get_contents( $root . '/vendor/composer/installed.json' ), true );
$packages  = is_array( $installed ) && isset( $installed['packages'] ) ? $installed['packages'] : array();
$check( count( $packages ) >= 2, 'A: vendor/composer/installed.json names the bundled libraries (' . count( $packages ) . ')' );
foreach ( $packages as $package ) {
	$dir   = realpath( $root . '/vendor/composer/' . $package['install-path'] );
	$found = 0;
	$dirs  = array();
	foreach ( (array) ( $package['autoload']['psr-4'] ?? array() ) as $paths ) {
		foreach ( (array) $paths as $path ) {
			$dirs[] = rtrim( $dir . '/' . $path, '/' );
		}
	}
	foreach ( $dirs as $src ) {
		$found += is_dir( $src ) ? count( (array) glob( $src . '/*.php' ) ) : 0;
	}
	$check( false !== $dir && $found > 0, 'A: ' . $package['name'] . ' ' . $package['version'] . ' has its PHP files (' . $found . ' in its source folder)' );
}
$empty = array();
$walk  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/vendor', FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST );
foreach ( $walk as $item ) {
	if ( $item->isDir() && 2 === count( (array) scandir( $item->getPathname() ) ) ) {
		$empty[] = substr( $item->getPathname(), strlen( $root ) + 1 );
	}
}
$check( array() === $empty, 'A: no empty folder under vendor/' . ( $empty ? ': ' . implode( ', ', $empty ) : '' ) );

// ---------------------------------------------------- B and C need the limiter and a server.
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
$log_file   = tempnam( sys_get_temp_dir(), 'goldtwmcp-vendor-log-' );
$srv_file   = '';
$proc       = null;
$missing    = null;
$tag        = 'qa_vendor_' . strtolower( wp_generate_password( 8, false, false ) );
$errors     = array();
$count_fail = static function ( $message ) use ( &$errors ) {
	$errors[] = (string) $message;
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

$lines   = static function () use ( $log_file ) {
	clearstatcache();
	return substr_count( (string) file_get_contents( $log_file ), 'Goldnat AI Connect: Redis' );
};
$state   = static function () use ( $opt ) {
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( $opt, 'options' );
	wp_cache_delete( 'notoptions', 'options' );
	return get_option( $opt, null );
};
$request = static function () {
	Rate_Limiter::forget_redis();
	return new Rate_Limiter();
};
$key     = static function ( $id, $window ) {
	return sprintf( 'goldtwmcp_rate_%s_%s_%s_%d', 'api_request', $id, $window, 'minute' === $window ? floor( time() / 60 ) : floor( time() / 3600 ) );
};
// Put a client that throws an \Error on every command where the limiter keeps its client.
$broken = static function () {
	$client = new class() {
		public $calls = 0;
		public function __call( $name, $args ) {
			++$this->calls;
			throw new \Error( 'Interface "Psr\Http\Message\StreamInterface" not found' );
		}
	};
	$prop   = new ReflectionProperty( Rate_Limiter::class, 'client' );
	$prop->setAccessible( true );
	$prop->setValue( null, $client );
	return $client;
};

try {
	if ( ! $can_quiet ) {
		throw new \RuntimeException( 'this build has no Rate_Limiter::forget_redis()' );
	}
	$srv_file = tempnam( sys_get_temp_dir(), 'goldtwmcp-vendor-srv-' );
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
	putenv( 'REDIS_PASSWORD' );

	// ------------------------------------------------ B. the interface file is not there.
	$fresh = ! interface_exists( $iface, false ) && ! class_exists( $stream, false );
	$check( $fresh, 'B: this process has not loaded the Redis stream class yet (run this test in its own process)' );
	if ( $fresh ) {
		// What PHP does when it needs the interface and no file declares it.
		$missing = static function ( $name ) use ( $iface ) {
			if ( $iface === $name ) {
				throw new \Error( 'Interface "' . $iface . '" not found' );
			}
		};
		spl_autoload_register( $missing, true, true );
		delete_option( $opt );

		$thrown = null;
		$r      = null;
		$rl     = $request();
		try {
			$r = $rl->is_rate_limited( $tag . '_b' );
			$rl->record_request( $tag . '_b' );
		} catch ( \Throwable $e ) {
			$thrown = $e;
		}
		$check( null === $thrown, 'B: a Redis server answers but the interface is missing: the rate check does not stop the request' . ( $thrown ? ' — ' . get_class( $thrown ) . ': ' . $thrown->getMessage() : '' ) );
		$check( 1 === count( $errors ) && false !== strpos( $errors[0], 'StreamInterface' ), 'B: it was this failure (the missing interface), noticed once: ' . ( $errors[0] ?? 'none' ) );
		$check( ! class_exists( $stream, false ), 'B: the stream class could not be declared (as in a package without the folder)' );
		$check( is_array( $r ) && empty( $r['limited'] ) && ! $rl->is_using_redis(), 'B: the request is allowed and the limiter is not on Redis' );
		$check( 1 === (int) get_transient( $key( $tag . '_b', 'minute' ) ) && 1 === (int) get_transient( $key( $tag . '_b', 'hour' ) ), 'B: the request was counted in the transient counters (same keys)' );
		$s = $state();
		$check( is_array( $s ) && (int) $s['down_until'] > time() && (int) $s['down_until'] <= time() + Rate_Limiter::RETRY_AFTER, 'B: remembered like "no server" for ' . Rate_Limiter::RETRY_AFTER . ' seconds' );
		$check( 1 === $lines(), 'B: one log line (a Redis host is configured here), like an unreachable server' );
		for ( $i = 0; $i < 10; $i++ ) {
			$rl = $request();
			$rl->is_rate_limited( $tag . '_b' );
			$rl->record_request( $tag . '_b' );
		}
		$check( 1 === count( $errors ) && 1 === $lines(), 'B: ten more requests: no new attempt, no new line' );
		$check( 11 === (int) get_transient( $key( $tag . '_b', 'minute' ) ), 'B: all of them counted (11)' );
		$limit = 12;
		$r     = $request()->is_rate_limited( $tag . '_b' );
		$request()->record_request( $tag . '_b' );
		$r2 = $request()->is_rate_limited( $tag . '_b' );
		$check( empty( $r['limited'] ) && ! empty( $r2['limited'] ) && 'rate_limit_per_minute' === $r2['reason'] && 12 === (int) $r2['limit'] && 60 === (int) $r2['retry_after'], 'B: the limit still holds on the fallback (the 13th request of the minute is refused)' );
		$limit = 1000;

		spl_autoload_unregister( $missing );
		$missing = null;
	}

	// An \Error from any later command of a client that did connect.
	$calls = array(
		'the rate check'      => static function ( $rl, $id ) {
			return $rl->is_rate_limited( $id );
		},
		'recording a request' => static function ( $rl, $id ) {
			$rl->record_request( $id );
			return (int) get_transient( sprintf( 'goldtwmcp_rate_%s_%s_%s_%d', 'api_request', $id, 'minute', floor( time() / 60 ) ) );
		},
		'the remaining count' => static function ( $rl, $id ) {
			return $rl->get_remaining_requests( $id );
		},
		'the reset'           => static function ( $rl, $id ) {
			$rl->reset_limits( $id );
			return (int) get_transient( sprintf( 'goldtwmcp_rate_%s_%s_%s_%d', 'api_request', $id, 'minute', floor( time() / 60 ) ) );
		},
	);
	set_transient( $key( $tag . '_e', 'minute' ), 4, 60 );
	set_transient( $key( $tag . '_e', 'hour' ), 4, 3600 );
	foreach ( $calls as $what => $call ) {
		$errors = array();
		$rl     = $request();
		$client = $broken();
		$thrown = null;
		$got    = null;
		try {
			$got = $call( $rl, $tag . '_e' );
		} catch ( \Throwable $e ) {
			$thrown = $e;
		}
		$right = null === $thrown;
		if ( 'the rate check' === $what ) {
			$right = $right && is_array( $got ) && empty( $got['limited'] );
		} elseif ( 'recording a request' === $what ) {
			$right = $right && 5 === $got;
		} elseif ( 'the remaining count' === $what ) {
			$right = $right && is_array( $got ) && 995 === (int) $got['remaining_per_minute'] && false === $got['using_redis'];
		} else {
			$right = $right && 0 === $got;
		}
		$check( $right && $client->calls >= 1 && 1 === count( $errors ) && ! $rl->is_using_redis(), "B: an \\Error from the Redis client during $what: answered from the transient counters, no error" . ( $thrown ? ' — ' . get_class( $thrown ) . ': ' . $thrown->getMessage() : '' ) );
	}

	// ------------------------------------------------ C. with the tracked files it works.
	delete_option( $opt );
	$errors = array();
	$loaded = false;
	try {
		$loaded = class_exists( $stream );
	} catch ( \Throwable $e ) {
		echo 'INFO ' . get_class( $e ) . ': ' . $e->getMessage() . "\n";
	}
	$check( $loaded && in_array( $iface, (array) class_implements( $stream ), true ), 'C: ' . $stream . ' loads and implements ' . $iface );
	// On a site where another plugin bundles the same interface, PHP may take that copy; which
	// copy our own package gives is checked without WordPress in tests/unit/vendor-tree.php.
	echo 'INFO the interface was loaded from ' . ( $loaded ? ( new ReflectionClass( $iface ) )->getFileName() : '-' ) . "\n";
	$rl = $request();
	$check( $rl->is_using_redis() && array() === $errors, 'C: the limiter connects to the Redis server (stand-in) without an error' );
	$rl->reset_limits( $tag . '_c' );
	$rl->record_request( $tag . '_c' );
	$rl->record_request( $tag . '_c' );
	$rem = $request()->get_remaining_requests( $tag . '_c' );
	$check( true === $rem['using_redis'] && 998 === (int) $rem['remaining_per_minute'] && false === get_transient( $key( $tag . '_c', 'minute' ) ) && array() === $errors && null === $state(), 'C: the counters are kept in Redis, nothing failed, nothing stored' );
} catch ( \Throwable $e ) {
	echo 'FAIL exception: ' . get_class( $e ) . ': ' . $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() . "\n";
	++$fail;
} finally {
	if ( null !== $missing ) {
		spl_autoload_unregister( $missing );
	}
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
	if ( $can_quiet ) {
		Rate_Limiter::forget_redis();
	}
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

echo "\nvendor-files-regression: {$pass} passed, {$fail} failed\n";
if ( $fail > 0 ) {
	WP_CLI::halt( 1 );
}
