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

function wpqa_test_run( string $script, string $cwd, string $main_file, string $slug, string $extra_args = '' ): array {
	$cmd = sprintf(
		'cd %s && php %s --main-file %s --slug %s --woo false %s 2>&1',
		escapeshellarg( $cwd ),
		escapeshellarg( $script ),
		escapeshellarg( $main_file ),
		escapeshellarg( $slug ),
		$extra_args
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

	// 7. Missing distribution headers emit warnings without blocking in auto mode.
	wpqa_assert(
		'auto mode warns on missing Author/License/Update URI headers',
		0 === $c1 && false !== strpos( $o1, 'Author header missing' ) && false !== strpos( $o1, 'Update URI header missing' ),
		$o1
	);

	// 8. --distribution self-hosted blocks missing Update URI.
	list( $c8, $o8 ) = wpqa_test_run( $script, $d1, 'alkamy-demo.php', 'alkamy-demo', '--distribution self-hosted' );
	wpqa_assert( 'self-hosted blocks missing Update URI', 1 === $c8 && false !== strpos( $o8, 'Update URI header missing' ), $o8 );

	// 9. --distribution self-hosted accepts valid GitHub Update URI and full headers cleanly.
	$d9 = $base . '/self-hosted-ok';
	mkdir( $d9, 0777, true );
	file_put_contents(
		$d9 . '/alkamy-complete.php',
		"<?php\n/**\n * Plugin Name: Complete Plugin\n * Plugin URI: https://example.com/alkamy-complete\n * Description: Demo.\n * Version: 1.0.0\n * Requires at least: 6.9\n * Tested up to: 7.0\n * Requires PHP: 8.2\n * Author: Example Studio\n * Author URI: https://example.com\n * License: GPL-2.0-or-later\n * License URI: https://www.gnu.org/licenses/gpl-2.0.html\n * Text Domain: alkamy-complete\n * Update URI: https://github.com/example-owner/alkamy-complete\n */\n"
	);
	file_put_contents( $d9 . '/readme.txt', "=== Complete Plugin ===\nTags: demo\n\nShort summary.\n\n== Description ==\n" );
	list( $c9, $o9 ) = wpqa_test_run( $script, $d9, 'alkamy-complete.php', 'alkamy-complete', '--distribution self-hosted' );
	wpqa_assert( 'complete self-hosted plugin passes with zero warnings', 0 === $c9 && false === strpos( $o9, 'WARNING:' ), $o9 );

	// 10. --distribution wp-org blocks Update URI header.
	list( $c10, $o10 ) = wpqa_test_run( $script, $d9, 'alkamy-complete.php', 'alkamy-complete', '--distribution wp-org' );
	wpqa_assert( 'wp-org blocks Update URI header', 1 === $c10 && false !== strpos( $o10, 'must be omitted for --distribution wp-org' ), $o10 );

	// 11. --type theme checks style.css headers with --distribution self-hosted.
	$d11 = $base . '/theme-ok';
	mkdir( $d11, 0777, true );
	file_put_contents(
		$d11 . '/style.css',
		"/*\nTheme Name: Example Block Theme\nTheme URI: https://example.com/example-block\nAuthor: Example Studio\nAuthor URI: https://example.com\nDescription: Standalone block theme.\nVersion: 1.0.0\nRequires at least: 6.9\nTested up to: 7.0\nRequires PHP: 8.2\nLicense: GPL-2.0-or-later\nLicense URI: https://www.gnu.org/licenses/gpl-2.0.html\nText Domain: example-block\nUpdate URI: https://github.com/example-owner/example-block\n*/\n"
	);
	file_put_contents( $d11 . '/readme.txt', "=== Example Block Theme ===\n\nShort summary.\n\n== Description ==\n" );
	list( $c11, $o11 ) = wpqa_test_run( $script, $d11, 'style.css', 'example-block', '--type theme --distribution self-hosted' );
	wpqa_assert( 'complete self-hosted theme passes with zero warnings', 0 === $c11 && false === strpos( $o11, 'WARNING:' ), $o11 );

	// 12. Invalid Tested up to version format fails.
	$d12 = $base . '/bad-tested';
	mkdir( $d12, 0777, true );
	file_put_contents(
		$d12 . '/alkamy-bad.php',
		"<?php\n/**\n * Plugin Name: Bad Version\n * Version: 1.0.0\n * Requires at least: 6.9\n * Tested up to: latest\n * Requires PHP: 8.2\n * Text Domain: alkamy-bad\n */\n"
	);
	list( $c12, $o12 ) = wpqa_test_run( $script, $d12, 'alkamy-bad.php', 'alkamy-bad' );
	wpqa_assert( 'non-numeric Tested up to blocked', 1 === $c12 && false !== strpos( $o12, 'Tested up to header is not a version number' ), $o12 );
} finally {
	wpqa_test_cleanup( $base );
}

exit( $failures > 0 ? 1 : 0 );
