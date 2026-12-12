<?php
/**
 * Security regression runner for git-remote-updater.
 *
 * Runs each scenario from cases.php in its own PHP process (handlers call
 * exit()), then asserts the expected post-fix evidence from expectations.php.
 *
 * Usage: php tests/security/run-pocs.php [--verbose]
 *
 * @package git-remote-updater
 */

$poc_verbose = in_array( '--verbose', $argv, true );
$poc_cases   = require __DIR__ . '/cases.php';
$poc_expect  = require __DIR__ . '/expectations.php';

$poc_passed = 0;
$poc_failed = 0;
$poc_failures = [];

/**
 * Run one scenario in a child process.
 *
 * @param string $name Scenario name.
 *
 * @return array{exit:int,stdout:string,stderr:string}
 */
function poc_run_child( $name ) {
	$command = [ PHP_BINARY, __DIR__ . '/poc-case.php', $name ];
	$pipes   = [];
	$process = proc_open(
		$command,
		[
			1 => [ 'pipe', 'w' ],
			2 => [ 'pipe', 'w' ],
		],
		$pipes,
		__DIR__
	);

	if ( ! is_resource( $process ) ) {
		fwrite( STDERR, "unable to start child process for {$name}\n" );
		exit( 2 );
	}

	$stdout = stream_get_contents( $pipes[1] );
	fclose( $pipes[1] );
	$stderr = stream_get_contents( $pipes[2] );
	fclose( $pipes[2] );
	$exit = proc_close( $process );

	return [
		'exit'   => $exit,
		'stdout' => (string) $stdout,
		'stderr' => (string) $stderr,
	];
}

/**
 * Extract the JSON state dumped by wp-stubs.php.
 *
 * @param string $stdout Child stdout.
 *
 * @return array|null
 */
function poc_parse_state( $stdout ) {
	if ( preg_match( '/RESULT (\{.*\})\s*$/', $stdout, $matches ) ) {
		$state = json_decode( $matches[1], true );
		if ( is_array( $state ) ) {
			return $state;
		}
	}

	return null;
}

echo "Git Remote Updater — security regression harness\n";
echo str_repeat( '=', 52 ) . "\n";

foreach ( array_keys( $poc_cases ) as $name ) {
	$child = poc_run_child( $name );
	$state = poc_parse_state( $child['stdout'] );

	if ( null === $state ) {
		++$poc_failed;
		$poc_failures[] = $name;
		echo "FAIL  {$name}\n";
		echo "      no RESULT payload (child exit {$child['exit']})\n";
		if ( '' !== trim( $child['stderr'] ) ) {
			echo '      stderr: ' . trim( $child['stderr'] ) . "\n";
		}
		continue;
	}

	list( $passed, $detail ) = $poc_expect[ $name ]( $state, $child['stdout'], $child['stderr'], $child['exit'] );

	if ( $passed ) {
		++$poc_passed;
		echo "PASS  {$name}\n";
		echo "      {$detail}\n";
	} else {
		++$poc_failed;
		$poc_failures[] = $name;
		echo "FAIL  {$name}\n";
		echo "      {$detail}\n";
		if ( $poc_verbose ) {
			echo '      state: ' . json_encode( $state ) . "\n";
		}
	}
}

echo str_repeat( '=', 52 ) . "\n";
echo "Passed: {$poc_passed}  Failed: {$poc_failed}\n";

if ( $poc_failed > 0 ) {
	echo 'Failing scenarios: ' . implode( ', ', $poc_failures ) . "\n";
	exit( 1 );
}

echo "All regression checks passed.\n";
exit( 0 );
