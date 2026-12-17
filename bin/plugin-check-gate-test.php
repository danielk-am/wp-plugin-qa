<?php
/**
 * Meta-test for bin/ci-plugin-check.php: verifies the gate's own contract.
 *
 * Usage: php plugin-check-gate-test.php [slug]
 * Exit 0 when every case behaves as specified.
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

$slug = isset( $argv[1] ) && '' !== $argv[1] ? $argv[1] : 'wpqa-gate-test';
putenv( 'PCP_WAIVED=' ); // Default policy: nothing waived.

$report  = tempnam( sys_get_temp_dir(), 'wpqa-pcp-' );
$warning = array(
	'type'    => 'WARNING',
	'code'    => 'plugin_header_requires_plugins_not_in_directory',
	'message' => 'The plugin declares a required plugin, but it could not be found in the WordPress.org plugin directory.',
);

// array( report content, expected exit code (0 = must exit 0, 1 = must exit non-zero), label )
$cases = array(
	array( "Success: Checks complete. No errors found.\n", 0, 'clean official report' ),
	array( json_encode( array( $warning ) ), 1, 'private dependency warning (default policy blocks)' ),
	array( json_encode( array( array( 'type' => 'WARNING', 'code' => 'other', 'message' => 'Other warning' ) ) ), 1, 'unrecognized warning' ),
	array( json_encode( array( array( 'type' => 'ERROR', 'code' => 'error', 'message' => 'Error' ) ) ), 1, 'error' ),
	array( '{}', 1, 'object instead of findings array' ),
	array( '[]', 0, 'valid empty findings array' ),
	array( "FILE: sample.php\n[]\n", 0, 'file-scoped empty findings array' ),
	array( '', 1, 'empty report' ),
	array( 'unexpected output', 1, 'malformed report' ),
	array( json_encode( array( array( 'type' => 'ERROR', 'code' => 'x', 'message' => 'E' ), array( 'type' => 'WARNING', 'code' => 'plugin_header_requires_plugins_not_in_directory', 'message' => 'w' ) ) ), 1, 'error present beside waived warning' ),
	array( json_encode( array( $warning ) ), 0, 'explicitly waived private dependency warning' ),
);

$failures = 0;
$case_index = 0;
try {
	foreach ( $cases as $case ) {
		++$case_index;
		putenv( 11 === $case_index ? 'PCP_WAIVED=plugin_header_requires_plugins_not_in_directory' : 'PCP_WAIVED=' );
		file_put_contents( $report, $case[0] );

		$command = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/ci-plugin-check.php' ) . ' ' . escapeshellarg( $report ) . ' ' . escapeshellarg( $slug );
		$pipes   = array();
		$process = proc_open( $command, array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		if ( ! is_resource( $process ) ) {
			throw new RuntimeException( 'Could not start gate.' );
		}
		stream_get_contents( $pipes[1] );
		stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$status = proc_close( $process );

		$passed = 0 === $case[1] ? 0 === $status : 0 !== $status;
		echo ( $passed ? 'PASS ' : 'FAIL ' ) . $case[2] . "\n";
		if ( ! $passed ) {
			++$failures;
		}
	}
} finally {
	putenv( 'PCP_WAIVED=' );
	unlink( $report );
}

exit( $failures ? 1 : 0 );
