<?php
/**
 * Fails the build when line coverage of a protected directory drops below its floor.
 *
 * Reads a Clover report from PHPUnit and sums covered and total statements per
 * directory listed in SOCDIS_COVERAGE_FLOORS. A listed directory with no files in
 * the report also fails, so coverage cannot pass by dropping files from it.
 *
 * Usage:
 *   php bin/check-coverage.php reports/coverage/clover.xml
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
 * Minimum line coverage, in percent, for each directory relative to the repo root.
 *
 * These directories hold the permission, state machine and security rules,
 * where an untested line is an unverified rule. Both stood at 100% when the
 * floors were raised from 90 to 98 (2.0.0); raise them when the code allows,
 * never lower them to make a build pass.
 *
 * @since 0.1.0
 * @since 2.0.0 98% for both; it was 90%.
 * @var array<string, float>
 */
const SOCDIS_COVERAGE_FLOORS = array(
	'src/Permissions' => 98.0,
	'src/Workflow'    => 98.0,
);

$socdis_root   = dirname( __DIR__ );
$socdis_report = $argv[1] ?? '';

if ( '' === $socdis_report || ! is_readable( $socdis_report ) ) {
	fwrite( STDERR, 'coverage: Clover report not found. Run `composer test:coverage` first.' . PHP_EOL );
	exit( 1 );
}

$socdis_previous = libxml_use_internal_errors( true );
$socdis_xml      = simplexml_load_file( $socdis_report );
libxml_use_internal_errors( $socdis_previous );
if ( false === $socdis_xml ) {
	fwrite( STDERR, 'coverage: the Clover report is not valid XML.' . PHP_EOL );
	exit( 1 );
}

$socdis_totals = array();
foreach ( array_keys( SOCDIS_COVERAGE_FLOORS ) as $socdis_dir ) {
	$socdis_totals[ $socdis_dir ] = array(
		'files'   => 0,
		'total'   => 0,
		'covered' => 0,
	);
}

$socdis_files = $socdis_xml->xpath( '//file' );
foreach ( is_array( $socdis_files ) ? $socdis_files : array() as $socdis_file ) {
	$socdis_path = str_replace( '\\', '/', (string) $socdis_file['name'] );
	$socdis_rel  = str_starts_with( $socdis_path, $socdis_root . '/' ) ? substr( $socdis_path, strlen( $socdis_root ) + 1 ) : $socdis_path;
	foreach ( array_keys( SOCDIS_COVERAGE_FLOORS ) as $socdis_dir ) {
		if ( ! str_starts_with( $socdis_rel, $socdis_dir . '/' ) ) {
			continue;
		}
		$socdis_metrics = $socdis_file->metrics;
		if ( null === $socdis_metrics ) {
			continue;
		}
		++$socdis_totals[ $socdis_dir ]['files'];
		$socdis_totals[ $socdis_dir ]['total']   += (int) $socdis_metrics['statements'];
		$socdis_totals[ $socdis_dir ]['covered'] += (int) $socdis_metrics['coveredstatements'];
	}
}

$socdis_failed = false;
foreach ( SOCDIS_COVERAGE_FLOORS as $socdis_dir => $socdis_floor ) {
	$socdis_t = $socdis_totals[ $socdis_dir ];
	if ( 0 === $socdis_t['files'] ) {
		fwrite( STDERR, sprintf( 'FAIL %s: no files in the report', $socdis_dir ) . PHP_EOL );
		$socdis_failed = true;
		continue;
	}
	// A directory with no executable statements (only enums or interfaces) counts as fully covered.
	$socdis_pct = 0 === $socdis_t['total'] ? 100.0 : 100.0 * $socdis_t['covered'] / $socdis_t['total'];
	$socdis_ok  = $socdis_pct >= $socdis_floor;
	$socdis_out = sprintf( '%s %s: %.2f%% of %d lines (floor %.0f%%)', $socdis_ok ? 'ok  ' : 'FAIL', $socdis_dir, $socdis_pct, $socdis_t['total'], $socdis_floor );
	if ( $socdis_ok ) {
		echo $socdis_out . PHP_EOL;
	} else {
		fwrite( STDERR, $socdis_out . PHP_EOL );
		$socdis_failed = true;
	}
}

exit( $socdis_failed ? 1 : 0 );
