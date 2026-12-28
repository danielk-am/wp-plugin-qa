<?php
/**
 * wp-plugin-qa static compatibility gate.
 *
 * Verifies, without a WordPress install, that a plugin declares what every
 * distribution surface needs: plugin headers, WooCommerce version headers,
 * and HPOS (custom order tables) compatibility.
 *
 * Usage (from the plugin repository root):
 *   php wpqa-static-check.php --main-file <path> --slug <slug> --woo <true|false>
 *
 * Policy:
 *   ERROR   -> exit 1, blocks CI.
 *   WARNING -> printed, does not block (adopted incrementally).
 *
 * What Plugin Check (PCP) already covers deeply (escaping, nonces, i18n,
 * sanitization) is intentionally NOT duplicated here; PCP runs on the
 * installed package in the runtime job.
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

// --- Argument parsing -------------------------------------------------------

$options = array(
	'main-file' => '',
	'slug'      => '',
	'woo'       => 'false',
);

for ( $i = 1; $i < $argc; $i++ ) {
	if ( isset( $argv[ $i ], $argv[ $i + 1 ] ) && '--' === substr( $argv[ $i ], 0, 2 ) ) {
		$key = substr( $argv[ $i ], 2 );
		if ( array_key_exists( $key, $options ) ) {
			$options[ $key ] = $argv[ ++$i ];
		}
	}
}

if ( '' === $options['main-file'] || '' === $options['slug'] ) {
	fwrite( STDERR, "Usage: php wpqa-static-check.php --main-file <path> --slug <slug> [--woo <true|false>]\n" );
	exit( 1 );
}

$is_woo = ( 'true' === strtolower( $options['woo'] ) );

function wpqa_error( string $message ): void {
	fwrite( STDERR, "ERROR: {$message}\n" );
	$GLOBALS['wpqa_errors'] = ( $GLOBALS['wpqa_errors'] ?? 0 ) + 1;
}

function wpqa_warning( string $message ): void {
	echo "WARNING: {$message}\n";
	$GLOBALS['wpqa_warnings'] = ( $GLOBALS['wpqa_warnings'] ?? 0 ) + 1;
}

// --- Load the main plugin file ----------------------------------------------

$path = $options['main-file'];
if ( ! is_file( $path ) ) {
	wpqa_error( "Main plugin file not found: {$path}" );
	fwrite( STDERR, "FAIL wp-plugin-qa static gate\n" );
	exit( 1 );
}
$source = (string) file_get_contents( $path );

/**
 * Fetch one "Plugin Name:"-style header value.
 */
function wpqa_header( string $source, string $field ): ?string {
	if ( preg_match( '/^\s*\*?\s*' . preg_quote( $field, '/' ) . '\s*:\s*(.+)$/mi', $source, $m ) ) {
		return trim( $m[1] );
	}
	return null;
}

// --- Header checks ----------------------------------------------------------

if ( null === wpqa_header( $source, 'Plugin Name' ) ) {
	wpqa_error( 'Plugin Name header missing from ' . $path );
}

$version = wpqa_header( $source, 'Version' );
if ( null === $version ) {
	wpqa_error( 'Version header missing from ' . $path );
}

$requires_wp = wpqa_header( $source, 'Requires at least' );
if ( null === $requires_wp ) {
	wpqa_error( 'Requires at least (minimum WordPress version) header missing from ' . $path );
} elseif ( ! preg_match( '/^\d+(\.\d+){0,2}$/', $requires_wp ) ) {
	wpqa_error( "Requires at least header is not a version number: '{$requires_wp}'" );
}

$requires_php = wpqa_header( $source, 'Requires PHP' );
if ( null === $requires_php ) {
	wpqa_error( 'Requires PHP header missing from ' . $path );
} elseif ( ! preg_match( '/^\d+(\.\d+)?$/', $requires_php ) ) {
	wpqa_error( "Requires PHP header is not a version number: '{$requires_php}'" );
}

// --- WooCommerce compatibility checks ----------------------------------------

if ( $is_woo ) {
	$hpos_declared = (bool) preg_match(
		'/declare_compatibility\s*\(\s*([\'"])custom_order_tables\1\s*,/i',
		$source
	);
	if ( ! $hpos_declared ) {
		wpqa_error(
			"HPOS compatibility not declared. WooCommerce plugins must call "
			. "\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true ) "
			. 'on the plugins_loaded hook (guarded by class_exists).'
		);
	}

	if ( null === wpqa_header( $source, 'WC requires at least' ) ) {
		wpqa_warning( 'WC requires at least header missing (declare the minimum supported WooCommerce version).' );
	}
	if ( null === wpqa_header( $source, 'WC tested up to' ) ) {
		wpqa_warning( 'WC tested up to header missing (declare the tested WooCommerce version).' );
	}

	$blocks_declared = (bool) preg_match(
		'/declare_compatibility\s*\(\s*([\'"])cart_checkout_blocks\1\s*,/i',
		$source
	);
	if ( ! $blocks_declared ) {
		wpqa_warning( "cart_checkout_blocks compatibility not declared (add if the plugin is block-checkout compatible)." );
	}
}

// --- Distribution hygiene -----------------------------------------------------

if ( ! is_file( 'readme.txt' ) ) {
	wpqa_warning( 'readme.txt missing (WordPress.org distribution metadata; README.md alone is not parsed by .org).' );
} else {
	$readme = (string) file_get_contents( 'readme.txt' );
	if ( preg_match( '/^Tags\s*:\s*(.+)$/mi', $readme, $m ) ) {
		$tags = array_filter( array_map( 'trim', explode( ',', $m[1] ) ) );
		if ( count( $tags ) > 5 ) {
			wpqa_warning( 'readme.txt lists ' . count( $tags ) . ' tags; Plugin Check allows at most 5.' );
		}
	}
	// Short description sits between the header block and the first == Section ==.
	if ( preg_match( '/\R\R([^\r\n=][^\r\n]*)\R\R==\s*Description\s*==/i', $readme, $m ) ) {
		$short_desc = trim( $m[1] );
		$len        = function_exists( 'mb_strlen' ) ? mb_strlen( $short_desc ) : strlen( $short_desc );
		if ( $len > 150 ) {
			wpqa_warning( "readme.txt short description is {$len} characters; Plugin Check requires <= 150." );
		}
	}
}

$text_domain = wpqa_header( $source, 'Text Domain' );
if ( null !== $text_domain && $text_domain !== $options['slug'] ) {
	wpqa_warning( "Text Domain '{$text_domain}' does not match the plugin slug '{$options['slug']}'." );
}

// --- Secrets & productisation hygiene gate -----------------------------------

$hygiene_exts  = array( 'php', 'js', 'ts', 'tsx', 'jsx', 'css', 'scss', 'json', 'txt', 'md' );
$hygiene_skip  = array( '.git', 'node_modules', 'vendor', 'wpqa-kit', 'tools', 'pdf-dependencies', 'docs', 'tests' );
$hygiene_files = array( 'package-lock.json', 'composer.lock' );
$is_product    = (bool) preg_match( '/^(alkamy|danielkam)-/i', $options['slug'] );

$secret_patterns = array(
	'private key block'  => '/-----BEGIN (?:RSA |EC |DSA |OPENSSH )?PRIVATE KEY-----/',
	'AWS access key'     => '/\bAKIA[0-9A-Z]{16}\b/',
	'GitHub PAT'         => '/\b(?:ghp_[A-Za-z0-9]{36}|github_pat_[A-Za-z0-9_]{22,})\b/',
	'Stripe live key'    => '/\bsk_live_[A-Za-z0-9]{16,}\b/',
	'Google API key'     => '/\bAIza[0-9A-Za-z_-]{35}\b/',
);

$product_leak_patterns = array(
	'reference archive source' => '/\bgplvault\b/i',
	'client-specific prefix'   => '/\btsa_[a-z0-9_]+|tsa-hello-commerce|tallship\.com\.sg|tallshipadventures/i',
);

$dir_iter = new RecursiveDirectoryIterator( '.', FilesystemIterator::SKIP_DOTS );
$filter   = new RecursiveCallbackFilterIterator(
	$dir_iter,
	static function ( SplFileInfo $current ) use ( $hygiene_skip ): bool {
		if ( $current->isDir() ) {
			return ! in_array( $current->getFilename(), $hygiene_skip, true );
		}
		return true;
	}
);
$iterator = new RecursiveIteratorIterator( $filter );

foreach ( $iterator as $file_info ) {
	if ( ! $file_info->isFile() ) {
		continue;
	}
	$filename = $file_info->getFilename();
	if ( in_array( $filename, $hygiene_files, true ) ) {
		continue;
	}
	$ext = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
	if ( ! in_array( $ext, $hygiene_exts, true ) ) {
		continue;
	}
	$rel_path = ltrim( str_replace( '\\', '/', $file_info->getPathname() ), './' );
	$contents = (string) file_get_contents( $file_info->getPathname() );

	foreach ( $secret_patterns as $label => $regex ) {
		if ( preg_match( $regex, $contents ) ) {
			wpqa_error( "Potential hardcoded {$label} detected in {$rel_path}." );
		}
	}

	if ( $is_product ) {
		foreach ( $product_leak_patterns as $label => $regex ) {
			if ( preg_match( $regex, $contents ) ) {
				wpqa_error( "Productisation hygiene violation ({$label}) detected in {$rel_path}." );
			}
		}
	}
}

// --- Verdict ------------------------------------------------------------------

$errors   = $GLOBALS['wpqa_errors'] ?? 0;
$warnings = $GLOBALS['wpqa_warnings'] ?? 0;

if ( $errors > 0 ) {
	fwrite( STDERR, "FAIL wp-plugin-qa static gate: {$errors} error(s), {$warnings} warning(s)\n" );
	exit( 1 );
}

echo "PASS wp-plugin-qa static gate";
if ( null !== $version ) {
	echo " ({$options['slug']} {$version}";
	if ( null !== $requires_wp ) {
		echo ", WP {$requires_wp}";
	}
	if ( null !== $requires_php ) {
		echo ", PHP {$requires_php}";
	}
	echo ( $is_woo ? ', WooCommerce' : '' ) . ')';
}
echo "\n";
