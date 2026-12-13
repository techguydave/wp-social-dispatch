<?php
/**
 * Keeps the plugin's version strings in step, and bumps them.
 *
 * The single source of truth is the `Version:` line in social-dispatch.php.
 * This script checks (or rewrites) every other place a version appears:
 * the SD_VERSION constant, `Stable tag` in readme.txt, `version` in
 * package.json, and the newest released section of CHANGELOG.md. CI runs
 * `check` on every push; maintainers run `bump` before tagging a release.
 *
 * Usage:
 *   php bin/version.php check
 *   php bin/version.php current
 *   php bin/version.php bump <major|minor|patch|X.Y.Z[-pre]>
 *   php bin/version.php assert-tag <vX.Y.Z[-pre]>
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
 * SemVer 2.0.0 pattern, from https://semver.org (no leading "v").
 *
 * @since 0.1.0
 * @var string
 */
const SD_SEMVER = '/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-((?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*)(?:\.(?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*))*))?(?:\+([0-9a-zA-Z-]+(?:\.[0-9a-zA-Z-]+)*))?$/';

$sd_root = dirname( __DIR__ );

/**
 * Prints a message to STDERR and exits with a failure code.
 *
 * @since 0.1.0
 *
 * @param string $message The message.
 * @return never
 */
function sd_version_fail( string $message ): never {
	fwrite( STDERR, 'version: ' . $message . PHP_EOL );
	exit( 1 );
}

/**
 * Reads a file or fails.
 *
 * @since 0.1.0
 *
 * @param string $path Absolute path.
 * @return string The contents.
 */
function sd_version_read( string $path ): string {
	$contents = file_get_contents( $path );
	if ( false === $contents ) {
		sd_version_fail( 'cannot read ' . $path );
	}
	return $contents;
}

/**
 * Extracts the first capture group of a pattern, or fails naming the file.
 *
 * @since 0.1.0
 *
 * @param string $pattern  Regular expression with one capture group.
 * @param string $subject  Text to search.
 * @param string $location Human-readable location for the error message.
 * @return string The captured text.
 */
function sd_version_match( string $pattern, string $subject, string $location ): string {
	if ( 1 !== preg_match( $pattern, $subject, $m ) ) {
		sd_version_fail( 'no version found in ' . $location );
	}
	return $m[1];
}

/**
 * Collects the version from every location.
 *
 * @since 0.1.0
 *
 * @param string $root Repository root.
 * @return array<string, string> Location => version.
 */
function sd_version_collect( string $root ): array {
	$plugin    = sd_version_read( $root . '/social-dispatch.php' );
	$readme    = sd_version_read( $root . '/readme.txt' );
	$package   = json_decode( sd_version_read( $root . '/package.json' ), true );
	$changelog = sd_version_read( $root . '/CHANGELOG.md' );

	if ( ! is_array( $package ) || ! isset( $package['version'] ) || ! is_string( $package['version'] ) ) {
		sd_version_fail( 'package.json has no version' );
	}

	return array(
		'social-dispatch.php header'   => sd_version_match( '/^\s*\*\s*Version:\s*(\S+)\s*$/m', $plugin, 'the plugin header' ),
		'SD_VERSION constant'          => sd_version_match( "/^const SD_VERSION = '([^']+)';/m", $plugin, 'the SD_VERSION constant' ),
		'readme.txt Stable tag'        => sd_version_match( '/^Stable tag:\s*(\S+)\s*$/mi', $readme, 'readme.txt' ),
		'package.json version'         => $package['version'],
		'CHANGELOG.md latest released' => sd_version_match( '/^## \[(\d[^\]]*)\]/m', $changelog, 'CHANGELOG.md (a "## [X.Y.Z] - date" heading)' ),
	);
}

/**
 * Splits a SemVer string into its numeric core and pre-release, or exits.
 *
 * @since 0.1.0
 *
 * @param string $version Version to split.
 * @return array{0: int, 1: int, 2: int, 3: string} Major, minor, patch and pre-release ('' when none).
 */
function sd_version_parts( string $version ): array {
	if ( 1 !== preg_match( SD_SEMVER, $version, $m ) ) {
		sd_version_fail( sprintf( '"%s" is not valid SemVer', $version ) );
	}
	return array( (int) $m[1], (int) $m[2], (int) $m[3], $m[4] ?? '' );
}

/**
 * Compares two SemVer strings, following the SemVer 2.0.0 precedence rules.
 *
 * @since 0.1.0
 *
 * @param string $a First version.
 * @param string $b Second version.
 * @return int Negative, zero or positive.
 */
function sd_version_compare( string $a, string $b ): int {
	$x = sd_version_parts( $a );
	$y = sd_version_parts( $b );
	for ( $i = 0; $i < 3; $i++ ) {
		$cmp = $x[ $i ] <=> $y[ $i ];
		if ( 0 !== $cmp ) {
			return $cmp;
		}
	}
	$xp = $x[3];
	$yp = $y[3];
	if ( '' === $xp || '' === $yp ) {
		// A version without a pre-release ranks above one with a pre-release.
		return ( '' === $xp ? 1 : 0 ) - ( '' === $yp ? 1 : 0 );
	}
	$xs = explode( '.', $xp );
	$ys = explode( '.', $yp );
	$n  = max( count( $xs ), count( $ys ) );
	for ( $i = 0; $i < $n; $i++ ) {
		if ( ! isset( $xs[ $i ] ) || ! isset( $ys[ $i ] ) ) {
			return isset( $xs[ $i ] ) ? 1 : -1;
		}
		$xn  = ctype_digit( $xs[ $i ] );
		$yn  = ctype_digit( $ys[ $i ] );
		$cmp = match ( true ) {
			$xn && $yn => (int) $xs[ $i ] <=> (int) $ys[ $i ],
			$xn        => -1,
			$yn        => 1,
			default    => strcmp( $xs[ $i ], $ys[ $i ] ),
		};
		if ( 0 !== $cmp ) {
			return $cmp;
		}
	}
	return 0;
}

/**
 * Checks that every location agrees and is valid SemVer. Returns the version.
 *
 * @since 0.1.0
 *
 * @param string $root Repository root.
 * @return string The agreed version.
 */
function sd_version_check( string $root ): string {
	$found   = sd_version_collect( $root );
	$version = $found['social-dispatch.php header'];
	if ( 1 !== preg_match( SD_SEMVER, $version ) ) {
		sd_version_fail( sprintf( '"%s" is not a valid SemVer 2.0.0 version', $version ) );
	}
	$bad = array_filter( $found, static fn ( string $v ): bool => $v !== $version );
	if ( array() !== $bad ) {
		$lines = array();
		foreach ( $found as $where => $v ) {
			$lines[] = sprintf( '  %-30s %s', $where, $v );
		}
		sd_version_fail( "version strings disagree:\n" . implode( "\n", $lines ) );
	}
	return $version;
}

$sd_command = $argv[1] ?? 'check';

switch ( $sd_command ) {
	case 'check':
		echo 'Version ' . sd_version_check( $sd_root ) . ' is consistent and valid SemVer.' . PHP_EOL;
		break;

	case 'current':
		echo sd_version_check( $sd_root ) . PHP_EOL;
		break;

	case 'assert-tag':
		// Used by the release workflow: the tag must name exactly the header
		// version, and the changelog must have a section for it.
		$sd_tag     = $argv[2] ?? '';
		$sd_version = sd_version_check( $sd_root );
		if ( 'v' . $sd_version !== $sd_tag ) {
			sd_version_fail( sprintf( 'tag "%s" does not match the plugin version "v%s"', $sd_tag, $sd_version ) );
		}
		$sd_previous = array_slice( $argv, 3 );
		foreach ( $sd_previous as $sd_old_tag ) {
			$sd_old = ltrim( $sd_old_tag, 'v' );
			if ( 1 === preg_match( SD_SEMVER, $sd_old ) && sd_version_compare( $sd_version, $sd_old ) <= 0 ) {
				sd_version_fail( sprintf( 'version %s is not greater than existing release %s', $sd_version, $sd_old_tag ) );
			}
		}
		echo 'Tag ' . $sd_tag . ' matches the plugin version.' . PHP_EOL;
		break;

	case 'bump':
		$sd_current = sd_version_check( $sd_root );
		$sd_arg     = $argv[2] ?? '';
		$sd_parts   = sd_version_parts( $sd_current );
		$sd_next    = match ( $sd_arg ) {
			'major' => ( $sd_parts[0] + 1 ) . '.0.0',
			'minor' => $sd_parts[0] . '.' . ( $sd_parts[1] + 1 ) . '.0',
			// A patch bump of a pre-release releases that version, per SemVer precedence.
			'patch' => '' === $sd_parts[3] ? $sd_parts[0] . '.' . $sd_parts[1] . '.' . ( $sd_parts[2] + 1 ) : $sd_parts[0] . '.' . $sd_parts[1] . '.' . $sd_parts[2],
			default => $sd_arg,
		};
		if ( 1 !== preg_match( SD_SEMVER, $sd_next ) || str_contains( $sd_next, '+' ) ) {
			sd_version_fail( 'usage: bump <major|minor|patch|X.Y.Z[-pre]> (build metadata is not allowed in releases)' );
		}
		if ( sd_version_compare( $sd_next, $sd_current ) <= 0 ) {
			sd_version_fail( sprintf( '%s is not greater than the current version %s', $sd_next, $sd_current ) );
		}

		$sd_file = $sd_root . '/social-dispatch.php';
		$sd_text = sd_version_read( $sd_file );
		$sd_text = (string) preg_replace( '/^(\s*\*\s*Version:\s*)\S+/m', '${1}' . $sd_next, $sd_text, 1 );
		$sd_text = (string) preg_replace( "/^const SD_VERSION = '[^']+';/m", "const SD_VERSION = '" . $sd_next . "';", $sd_text, 1 );
		file_put_contents( $sd_file, $sd_text );

		$sd_file = $sd_root . '/readme.txt';
		file_put_contents( $sd_file, (string) preg_replace( '/^(Stable tag:\s*)\S+/mi', '${1}' . $sd_next, sd_version_read( $sd_file ), 1 ) );

		$sd_file = $sd_root . '/package.json';
		file_put_contents( $sd_file, (string) preg_replace( '/("version":\s*")[^"]+(")/', '${1}' . $sd_next . '${2}', sd_version_read( $sd_file ), 1 ) );

		// The Unreleased section becomes the new version's section, and a fresh
		// empty Unreleased section is added above it (Keep a Changelog).
		$sd_file = $sd_root . '/CHANGELOG.md';
		$sd_text = sd_version_read( $sd_file );
		if ( ! str_contains( $sd_text, '## [Unreleased]' ) ) {
			sd_version_fail( 'CHANGELOG.md has no "## [Unreleased]" section to release' );
		}
		$sd_text = str_replace( '## [Unreleased]', "## [Unreleased]\n\n## [" . $sd_next . '] - ' . gmdate( 'Y-m-d' ), $sd_text );
		file_put_contents( $sd_file, $sd_text );

		sd_version_check( $sd_root );
		echo 'Bumped ' . $sd_current . ' -> ' . $sd_next . '. Review CHANGELOG.md, then commit and tag v' . $sd_next . '.' . PHP_EOL;
		break;

	default:
		sd_version_fail( 'unknown command "' . $sd_command . '" (use check, current, bump or assert-tag)' );
}
