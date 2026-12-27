<?php
/**
 * Gate for `wp plugin check --format=json` output (Plugin Check / PCP).
 *
 * Policy (protects=all): every official PCP finding blocks release. Errors and
 * warnings both count. A missing or malformed report fails rather than passing
 * silently. Optionally waive specific warning codes via the PCP_WAIVED
 * environment variable (comma-separated codes), e.g. for a private
 * dependency that the .org directory cannot see:
 *   PCP_WAIVED=plugin_header_requires_plugins_not_in_directory
 *
 * Usage: php ci-plugin-check.php <report.json> <slug>
 * Exit 0 only when the report is valid and contains no blocking findings.
 */

// CLI Plugin Check prints one JSON array per file, prefixed with FILE: headings.
$lines = file( $argv[1], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
if ( false === $lines || ! $lines ) {
	throw new RuntimeException( 'Missing Plugin Check report' );
}

$waived = array();
$env    = getenv( 'PCP_WAIVED' );
if ( false !== $env && '' !== trim( $env ) ) {
	$waived = array_filter( array_map( 'trim', explode( ',', $env ) ) );
}

$errors       = 0;
$warnings     = 0;
$reports      = 0;
$current_file = '';

if ( array( 'Success: Checks complete. No errors found.' ) === $lines ) {
	echo "PASS Plugin Check: no findings\n";
	exit( 0 );
}

foreach ( $lines as $line ) {
	if ( 0 === strpos( $line, 'FILE: ' ) ) {
		$current_file = trim( substr( $line, 6 ) );
		continue;
	}
	$items = json_decode( $line );
	if ( ! is_array( $items ) ) {
		throw new RuntimeException( 'Unexpected Plugin Check output: ' . $line );
	}
	++$reports;
	foreach ( $items as $item ) {
		if ( ! is_object( $item ) ) {
			throw new RuntimeException( 'Malformed finding' );
		}
		$item = (array) $item;
		if ( ! isset( $item['type'], $item['code'] ) ) {
			throw new RuntimeException( 'Malformed finding' );
		}
		$type     = strtoupper( $item['type'] );
		$location = '' !== $current_file ? $current_file : '';
		if ( isset( $item['line'] ) && '' !== (string) $item['line'] ) {
			$location .= ( '' !== $location ? ':' : 'line ' ) . (string) $item['line'];
		}
		$prefix  = '' !== $location ? "{$location} " : '';
		$message = isset( $item['message'] ) ? trim( preg_replace( '/\s+/', ' ', (string) $item['message'] ) ) : '';
		if ( 'ERROR' === $type ) {
			++$errors;
			echo "BLOCKING [ERROR] {$prefix}{$item['code']}: {$message}\n";
		} elseif ( 'WARNING' === $type ) {
			if ( in_array( $item['code'], $waived, true ) ) {
				echo "WAIVED Plugin Check warning: {$item['code']}\n";
				continue;
			}
			++$warnings;
			++$errors;
			echo "BLOCKING [WARNING] {$prefix}{$item['code']}: {$message}\n";
		} else {
			throw new RuntimeException( 'Unexpected finding severity' );
		}
	}
}

if ( ! $reports ) {
	throw new RuntimeException( 'No JSON reports' );
}

echo "Plugin Check: {$errors} blocking finding(s), {$warnings} warning(s) (full JSON retained).\n";
exit( $errors ? 1 : 0 );
