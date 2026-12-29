<?php
/**
 * The bundled libraries are ordinary tracked files — no WordPress needed.
 *
 * Run: php tests/unit/vendor-tree.php   (as the user who owns the checkout)
 *
 * vendor/psr/http-message was once committed as a gitlink (a nested repository, mode 160000):
 * a build made from a clean git checkout then ships the folder empty, and
 * Predis\Connection\Resource\Stream (which implements Psr\Http\Message\StreamInterface) cannot
 * be declared. This test fails when (1) any gitlink exists in the tree, (2) a library named in
 * vendor/composer/installed.json has no tracked PHP file in its source folder, (3) a folder
 * under vendor/ is empty, or (4) the stream class does not load from this package's own files.
 * The behaviour of the rate limiter is in tests/vendor-files-regression.php.
 *
 * @package GoldtWebMCP
 */

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.NamingConventions.PrefixAllGlobals, WordPress.PHP.DiscouragedPHPFunctions, WordPress.WP.AlternativeFunctions, Squiz.Commenting, Generic.Commenting.DocComment -- CLI test script.
if ( 'cli' !== PHP_SAPI ) {
	exit;
}

$root  = dirname( __DIR__, 2 );
$fail  = 0;
$pass  = 0;
$check = static function ( $ok, $label ) use ( &$fail, &$pass ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	$ok ? ++$pass : ++$fail;
};

// 1. No gitlink; what git tracks.
$tracked = null;
if ( file_exists( $root . '/.git' ) ) {
	$out = array();
	$rc  = 1;
	exec( 'git -c safe.directory=* -C ' . escapeshellarg( $root ) . ' ls-files -s 2>&1', $out, $rc );
	$check( 0 === $rc && count( $out ) > 50, 'git lists the tracked files of this tree (' . count( $out ) . ')' . ( 0 === $rc ? '' : ' — git said: ' . implode( ' ', array_slice( $out, 0, 2 ) ) ) );
	if ( 0 === $rc ) {
		$tracked = array();
		$links   = array();
		foreach ( $out as $line ) {
			$rel = (string) substr( $line, strpos( $line, "\t" ) + 1 );
			if ( 0 === strpos( $line, '160000 ' ) ) {
				$links[] = $rel;
			} else {
				$tracked[ $rel ] = true;
			}
		}
		$check( array() === $links, 'no gitlink (nested repository, mode 160000) in the tree' . ( $links ? ': ' . implode( ', ', $links ) : '' ) );
		$check( ! file_exists( $root . '/.gitmodules' ), 'no .gitmodules' );
	}
} else {
	echo "SKIP git: this copy is not a git checkout; the folder checks still run\n";
}

// 2. Every bundled library has its files (and git tracks them).
$installed = json_decode( (string) file_get_contents( $root . '/vendor/composer/installed.json' ), true );
$packages  = is_array( $installed ) && isset( $installed['packages'] ) ? $installed['packages'] : array();
$check( count( $packages ) >= 2, 'vendor/composer/installed.json names the bundled libraries (' . count( $packages ) . ')' );
foreach ( $packages as $package ) {
	$dir     = realpath( $root . '/vendor/composer/' . $package['install-path'] );
	$on_disk = 0;
	$in_git  = 0;
	foreach ( (array) ( $package['autoload']['psr-4'] ?? array() ) as $paths ) {
		foreach ( (array) $paths as $psr_dir ) {
			$src = rtrim( $dir . '/' . $psr_dir, '/' );
			foreach ( is_dir( $src ) ? (array) glob( $src . '/*.php' ) : array() as $file ) {
				++$on_disk;
				$in_git += isset( $tracked[ substr( $file, strlen( $root ) + 1 ) ] ) ? 1 : 0;
			}
		}
	}
	$check( false !== $dir && $on_disk > 0 && ( null === $tracked || $in_git === $on_disk ), $package['name'] . ' ' . $package['version'] . ': ' . $on_disk . ' PHP files in its source folder' . ( null === $tracked ? '' : ', ' . $in_git . ' of them tracked by git' ) );
	$check( false !== $dir && ! file_exists( $dir . '/.git' ), $package['name'] . ': no nested .git' );
}

// 3. No empty folder under vendor/ (what a gitlink looks like in a clean checkout).
$empty = array();
$walk  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/vendor', FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST );
foreach ( $walk as $item ) {
	if ( $item->isDir() && 2 === count( (array) scandir( $item->getPathname() ) ) ) {
		$empty[] = substr( $item->getPathname(), strlen( $root ) + 1 );
	}
}
$check( array() === $empty, 'no empty folder under vendor/' . ( $empty ? ': ' . implode( ', ', $empty ) : '' ) );

// 4. The class that needs the interface loads, from this package's own files.
require $root . '/vendor/autoload.php';
$stream = 'Predis\Connection\Resource\Stream';
$iface  = 'Psr\Http\Message\StreamInterface';
$loaded = false;
try {
	$loaded = class_exists( $stream );
} catch ( \Throwable $e ) {
	echo 'INFO ' . get_class( $e ) . ': ' . $e->getMessage() . "\n";
}
$check( $loaded && in_array( $iface, (array) class_implements( $stream ), true ), $stream . ' loads and implements ' . $iface );
$from = $loaded ? (string) ( new ReflectionClass( $iface ) )->getFileName() : '';
$own  = 'vendor/psr/http-message/src/StreamInterface.php';
$check( $loaded && realpath( $root . '/' . $own ) === realpath( $from ), 'the interface comes from this package: ' . $own );
$check( null === $tracked || isset( $tracked[ $own ] ), $own . ' is an ordinary tracked file' );

echo "\nvendor-tree: {$pass} passed, {$fail} failed\n";
exit( $fail > 0 ? 1 : 0 );
