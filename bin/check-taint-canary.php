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
const SOCDIS_CANARY_EXPECTED = array(
	'TaintedHtml',
	'TaintedSql',
	'TaintedRedirect',
	'TaintedSSRF',
);

$socdis_report = $argv[1] ?? '';
$socdis_raw    = '' !== $socdis_report && is_readable( $socdis_report ) ? file_get_contents( $socdis_report ) : false;
$socdis_issues = is_string( $socdis_raw ) ? json_decode( $socdis_raw, true ) : null;
if ( ! is_array( $socdis_issues ) ) {
	fwrite( STDERR, 'taint canary: Psalm report missing or not JSON; the taint run did not complete.' . PHP_EOL );
	exit( 1 );
}

$socdis_found = array();
foreach ( $socdis_issues as $socdis_issue ) {
	if ( is_array( $socdis_issue ) && isset( $socdis_issue['type'] ) && is_string( $socdis_issue['type'] ) ) {
		$socdis_found[ $socdis_issue['type'] ] = true;
	}
}

$socdis_missing = array_values( array_diff( SOCDIS_CANARY_EXPECTED, array_keys( $socdis_found ) ) );
if ( array() !== $socdis_missing ) {
	fwrite( STDERR, 'taint canary: Psalm no longer reports ' . implode( ', ', $socdis_missing ) . '. Check psalm-canary.xml and tests/psalm stubs.' . PHP_EOL );
	exit( 1 );
}

echo 'Taint canary detected: ' . implode( ', ', SOCDIS_CANARY_EXPECTED ) . PHP_EOL;
