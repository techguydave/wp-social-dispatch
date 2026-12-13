<?php
/**
 * Fails the build unless Psalm's taint analysis still detects the deliberately vulnerable canary.
 *
 * A taint run that reports nothing on the plugin proves little on its own: the
 * stubs could have stopped loading. This script reads Psalm's JSON report for
 * tests/taint-canary and checks that every expected taint type was reported.
 *
 * Usage:
 *   php bin/check-taint-canary.php reports/psalm-canary.json
 *
 * @package SocialDispatch\Tools
 * @since   0.1.0
 */

declare( strict_types = 1 );

// phpcs:disable WordPress.WP.AlternativeFunctions -- CLI tool that runs without WordPress.
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output, not HTML.

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

/**
 * Issue types the canary must trigger, one per sink class the plugin relies on.
 *
 * @since 0.1.0
 * @var list<string>
 */
const SD_CANARY_EXPECTED = array(
	'TaintedHtml',
	'TaintedSql',
	'TaintedRedirect',
	'TaintedSSRF',
);

$sd_report = $argv[1] ?? '';
$sd_raw    = '' !== $sd_report && is_readable( $sd_report ) ? file_get_contents( $sd_report ) : false;
$sd_issues = is_string( $sd_raw ) ? json_decode( $sd_raw, true ) : null;
if ( ! is_array( $sd_issues ) ) {
	fwrite( STDERR, 'taint canary: Psalm report missing or not JSON; the taint run did not complete.' . PHP_EOL );
	exit( 1 );
}

$sd_found = array();
foreach ( $sd_issues as $sd_issue ) {
	if ( is_array( $sd_issue ) && isset( $sd_issue['type'] ) && is_string( $sd_issue['type'] ) ) {
		$sd_found[ $sd_issue['type'] ] = true;
	}
}

$sd_missing = array_values( array_diff( SD_CANARY_EXPECTED, array_keys( $sd_found ) ) );
if ( array() !== $sd_missing ) {
	fwrite( STDERR, 'taint canary: Psalm no longer reports ' . implode( ', ', $sd_missing ) . '. Check psalm-canary.xml and tests/psalm stubs.' . PHP_EOL );
	exit( 1 );
}

echo 'Taint canary detected: ' . implode( ', ', SD_CANARY_EXPECTED ) . PHP_EOL;
