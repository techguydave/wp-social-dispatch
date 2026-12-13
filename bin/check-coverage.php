<?php
/**
 * Fails the build when line coverage of a protected directory drops below its floor.
 *
 * Reads a Clover report from PHPUnit and sums covered and total statements per
 * directory listed in SD_COVERAGE_FLOORS. A listed directory with no files in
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
 * where an untested line is an unverified rule.
 *
 * @since 0.1.0
 * @var array<string, float>
 */
const SD_COVERAGE_FLOORS = array(
	'src/Permissions' => 90.0,
	'src/Workflow'    => 90.0,
);

$sd_root   = dirname( __DIR__ );
$sd_report = $argv[1] ?? '';

if ( '' === $sd_report || ! is_readable( $sd_report ) ) {
	fwrite( STDERR, 'coverage: Clover report not found. Run `composer test:coverage` first.' . PHP_EOL );
	exit( 1 );
}

$sd_previous = libxml_use_internal_errors( true );
$sd_xml      = simplexml_load_file( $sd_report );
libxml_use_internal_errors( $sd_previous );
if ( false === $sd_xml ) {
	fwrite( STDERR, 'coverage: the Clover report is not valid XML.' . PHP_EOL );
	exit( 1 );
}

$sd_totals = array();
foreach ( array_keys( SD_COVERAGE_FLOORS ) as $sd_dir ) {
	$sd_totals[ $sd_dir ] = array(
		'files'   => 0,
		'total'   => 0,
		'covered' => 0,
	);
}

$sd_files = $sd_xml->xpath( '//file' );
foreach ( is_array( $sd_files ) ? $sd_files : array() as $sd_file ) {
	$sd_path = str_replace( '\\', '/', (string) $sd_file['name'] );
	$sd_rel  = str_starts_with( $sd_path, $sd_root . '/' ) ? substr( $sd_path, strlen( $sd_root ) + 1 ) : $sd_path;
	foreach ( array_keys( SD_COVERAGE_FLOORS ) as $sd_dir ) {
		if ( ! str_starts_with( $sd_rel, $sd_dir . '/' ) ) {
			continue;
		}
		$sd_metrics = $sd_file->metrics;
		if ( null === $sd_metrics ) {
			continue;
		}
		++$sd_totals[ $sd_dir ]['files'];
		$sd_totals[ $sd_dir ]['total']   += (int) $sd_metrics['statements'];
		$sd_totals[ $sd_dir ]['covered'] += (int) $sd_metrics['coveredstatements'];
	}
}

$sd_failed = false;
foreach ( SD_COVERAGE_FLOORS as $sd_dir => $sd_floor ) {
	$sd_t = $sd_totals[ $sd_dir ];
	if ( 0 === $sd_t['files'] ) {
		fwrite( STDERR, sprintf( 'FAIL %s: no files in the report', $sd_dir ) . PHP_EOL );
		$sd_failed = true;
		continue;
	}
	// A directory with no executable statements (only enums or interfaces) counts as fully covered.
	$sd_pct = 0 === $sd_t['total'] ? 100.0 : 100.0 * $sd_t['covered'] / $sd_t['total'];
	$sd_ok  = $sd_pct >= $sd_floor;
	$sd_out = sprintf( '%s %s: %.2f%% of %d lines (floor %.0f%%)', $sd_ok ? 'ok  ' : 'FAIL', $sd_dir, $sd_pct, $sd_t['total'], $sd_floor );
	if ( $sd_ok ) {
		echo $sd_out . PHP_EOL;
	} else {
		fwrite( STDERR, $sd_out . PHP_EOL );
		$sd_failed = true;
	}
}

exit( $sd_failed ? 1 : 0 );
