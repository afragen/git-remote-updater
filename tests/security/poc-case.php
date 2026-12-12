<?php
/**
 * Runs a single security regression scenario in an isolated PHP process.
 *
 * Isolation matters because Settings::redirect() and Updater::update() end in
 * exit(). Evidence is captured by the shutdown handler in wp-stubs.php.
 *
 * Usage: php poc-case.php <scenario>
 *
 * @package git-remote-updater
 */

require __DIR__ . '/wp-stubs.php';

$poc_case = isset( $argv[1] ) ? $argv[1] : '';
$poc_cases = require __DIR__ . '/cases.php';

if ( ! isset( $poc_cases[ $poc_case ] ) ) {
	fwrite( STDERR, "unknown scenario: {$poc_case}\n" );
	exit( 2 );
}

$GLOBALS['poc']['case'] = $poc_case;

try {
	$poc_cases[ $poc_case ]();
} catch ( Throwable $e ) {
	$GLOBALS['poc']['exception'] = [
		'class'   => get_class( $e ),
		'message' => $e->getMessage(),
	];
}
