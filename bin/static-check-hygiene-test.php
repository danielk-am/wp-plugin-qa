<?php
/**
 * Unit tests for the wpqa-static-check.php secrets and productisation hygiene gate.
 *
 * Run: php bin/static-check-hygiene-test.php
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

$script = __DIR__ . '/wpqa-static-check.php';
$base   = sys_get_temp_dir() . '/wpqa-hygiene-test-' . uniqid( '', true );
mkdir( $base, 0777, true );

function wpqa_test_cleanup( string $dir ): void {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	$it = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ( $it as $item ) {
		if ( $item->isDir() ) {
			rmdir( $item->getPathname() );
		} else {
			unlink( $item->getPathname() );
		}
	}
	rmdir( $dir );
}

function wpqa_test_run( string $script, string $cwd, string $main_file, string $slug ): array {
	$cmd = sprintf(
		'cd %s && php %s --main-file %s --slug %s --woo false 2>&1',
		escapeshellarg( $cwd ),
		escapeshellarg( $script ),
		escapeshellarg( $main_file ),
		escapeshellarg( $slug )
	);
	$out  = array();
	$code = 0;
	exec( $cmd, $out, $code );
	return array( $code, implode( "\n", $out ) );
}

function wpqa_test_make_plugin( string $dir, string $slug, string $extra_php = '' ): void {
	mkdir( $dir, 0777, true );
	$php = "<?php\n/**\n * Plugin Name: Sample Plugin\n * Version: 1.0.0\n * Requires at least: 6.9\n * Requires PHP: 8.1\n * Text Domain: {$slug}\n */\n{$extra_php}\n";
	file_put_contents( $dir . '/' . $slug . '.php', $php );
}

$failures = 0;

function wpqa_assert( string $name, bool $cond, string $detail = '' ): void {
	global $failures;
	if ( $cond ) {
		echo "PASS {$name}\n";
	} else {
		fwrite( STDERR, "FAIL {$name}" . ( '' !== $detail ? " — {$detail}" : '' ) . "\n" );
		++$failures;
	}
}

try {
	// 1. Clean product plugin passes.
	$d1 = $base . '/clean-alkamy';
	wpqa_test_make_plugin( $d1, 'alkamy-demo' );
	list( $c1, $o1 ) = wpqa_test_run( $script, $d1, 'alkamy-demo.php', 'alkamy-demo' );
	wpqa_assert( 'clean alkamy-* plugin passes', 0 === $c1, $o1 );

	// 2. Hardcoded GitHub PAT fails for any plugin.
	$d2 = $base . '/secret-pat';
	wpqa_test_make_plugin( $d2, 'alkamy-secret', '$token = "' . 'ghp_' . str_repeat( 'A', 36 ) . '";' );
	list( $c2, $o2 ) = wpqa_test_run( $script, $d2, 'alkamy-secret.php', 'alkamy-secret' );
	wpqa_assert( 'hardcoded GitHub PAT blocked', 1 === $c2 && false !== strpos( $o2, 'GitHub PAT' ), $o2 );

	// 3. Hardcoded Stripe live key in compiled build/ JS fails.
	$d3 = $base . '/secret-build';
	wpqa_test_make_plugin( $d3, 'alkamy-build' );
	mkdir( $d3 . '/build', 0777, true );
	file_put_contents( $d3 . '/build/index.js', 'const k="' . 'sk_live_' . str_repeat( '9', 24 ) . '";' );
	list( $c3, $o3 ) = wpqa_test_run( $script, $d3, 'alkamy-build.php', 'alkamy-build' );
	wpqa_assert( 'hardcoded Stripe live key in build/ blocked', 1 === $c3 && false !== strpos( $o3, 'Stripe live key' ), $o3 );

	// 4. Reference archive name (gplvault) fails on alkamy-* plugin.
	$d4 = $base . '/gplvault-leak';
	wpqa_test_make_plugin( $d4, 'alkamy-ref' );
	file_put_contents( $d4 . '/README.md', 'Migrated from GPLVault archive.' );
	list( $c4, $o4 ) = wpqa_test_run( $script, $d4, 'alkamy-ref.php', 'alkamy-ref' );
	wpqa_assert( 'gplvault mention blocked on alkamy-*', 1 === $c4 && false !== strpos( $o4, 'reference archive source' ), $o4 );

	// 5. Client-specific prefix (tsa_) fails on alkamy-* plugin.
	$d5 = $base . '/tsa-leak';
	wpqa_test_make_plugin( $d5, 'alkamy-client', '$k = "tsa_legacy_option";' );
	list( $c5, $o5 ) = wpqa_test_run( $script, $d5, 'alkamy-client.php', 'alkamy-client' );
	wpqa_assert( 'tsa_ prefix blocked on alkamy-*', 1 === $c5 && false !== strpos( $o5, 'client-specific prefix' ), $o5 );

	// 6. Client-owned tsa-* plugin is allowed to use tsa_ prefix (no false positive).
	$d6 = $base . '/tsa-own';
	wpqa_test_make_plugin( $d6, 'tsa-custom-module', '$k = "tsa_custom_option";' );
	list( $c6, $o6 ) = wpqa_test_run( $script, $d6, 'tsa-custom-module.php', 'tsa-custom-module' );
	wpqa_assert( 'tsa-* client plugin allowed to use tsa_ prefix', 0 === $c6, $o6 );
} finally {
	wpqa_test_cleanup( $base );
}

exit( $failures > 0 ? 1 : 0 );
