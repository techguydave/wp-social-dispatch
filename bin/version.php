<?php
/**
 * Keeps the plugin's version strings in step, and bumps them.
 *
 * The single source of truth is the `Version:` line in social-dispatch.php.
 * This script checks (or rewrites) every other place a version appears:
 * the SOCDIS_VERSION constant, `Stable tag` in readme.txt, `version` in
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
const SOCDIS_SEMVER = '/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-((?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*)(?:\.(?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*))*))?(?:\+([0-9a-zA-Z-]+(?:\.[0-9a-zA-Z-]+)*))?$/';

$socdis_root = dirname( __DIR__ );

/**
 * Prints a message to STDERR and exits with a failure code.
 *
 * @since 0.1.0
 *
 * @param string $message The message.
 * @return never
 */
function socdis_version_fail( string $message ): never {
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
function socdis_version_read( string $path ): string {
	$contents = file_get_contents( $path );
	if ( false === $contents ) {
		socdis_version_fail( 'cannot read ' . $path );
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
function socdis_version_match( string $pattern, string $subject, string $location ): string {
	if ( 1 !== preg_match( $pattern, $subject, $m ) ) {
		socdis_version_fail( 'no version found in ' . $location );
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
function socdis_version_collect( string $root ): array {
	$plugin    = socdis_version_read( $root . '/social-dispatch.php' );
	$readme    = socdis_version_read( $root . '/readme.txt' );
	$package   = json_decode( socdis_version_read( $root . '/package.json' ), true );
	$changelog = socdis_version_read( $root . '/CHANGELOG.md' );

	if ( ! is_array( $package ) || ! isset( $package['version'] ) || ! is_string( $package['version'] ) ) {
		socdis_version_fail( 'package.json has no version' );
	}

	return array(
		'social-dispatch.php header'   => socdis_version_match( '/^\s*\*\s*Version:\s*(\S+)\s*$/m', $plugin, 'the plugin header' ),
		'SOCDIS_VERSION constant'      => socdis_version_match( "/^const SOCDIS_VERSION = '([^']+)';/m", $plugin, 'the SOCDIS_VERSION constant' ),
		'readme.txt Stable tag'        => socdis_version_match( '/^Stable tag:\s*(\S+)\s*$/mi', $readme, 'readme.txt' ),
		'package.json version'         => $package['version'],
		'CHANGELOG.md latest released' => socdis_version_match( '/^## \[(\d[^\]]*)\]/m', $changelog, 'CHANGELOG.md (a "## [X.Y.Z] - date" heading)' ),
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
function socdis_version_parts( string $version ): array {
	if ( 1 !== preg_match( SOCDIS_SEMVER, $version, $m ) ) {
		socdis_version_fail( sprintf( '"%s" is not valid SemVer', $version ) );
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
function socdis_version_compare( string $a, string $b ): int {
	$x = socdis_version_parts( $a );
	$y = socdis_version_parts( $b );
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
function socdis_version_check( string $root ): string {
	$found   = socdis_version_collect( $root );
	$version = $found['social-dispatch.php header'];
	if ( 1 !== preg_match( SOCDIS_SEMVER, $version ) ) {
		socdis_version_fail( sprintf( '"%s" is not a valid SemVer 2.0.0 version', $version ) );
	}
	$bad = array_filter( $found, static fn ( string $v ): bool => $v !== $version );
	if ( array() !== $bad ) {
		$lines = array();
		foreach ( $found as $where => $v ) {
			$lines[] = sprintf( '  %-30s %s', $where, $v );
		}
		socdis_version_fail( "version strings disagree:\n" . implode( "\n", $lines ) );
	}
	return $version;
}

$socdis_command = $argv[1] ?? 'check';

switch ( $socdis_command ) {
	case 'check':
		echo 'Version ' . socdis_version_check( $socdis_root ) . ' is consistent and valid SemVer.' . PHP_EOL;
		break;

	case 'current':
		echo socdis_version_check( $socdis_root ) . PHP_EOL;
		break;

	case 'assert-tag':
		// Used by the release workflow: the tag must name exactly the header
		// version, and the changelog must have a section for it.
		$socdis_tag     = $argv[2] ?? '';
		$socdis_version = socdis_version_check( $socdis_root );
		if ( 'v' . $socdis_version !== $socdis_tag ) {
			socdis_version_fail( sprintf( 'tag "%s" does not match the plugin version "v%s"', $socdis_tag, $socdis_version ) );
		}
		$socdis_previous = array_slice( $argv, 3 );
		foreach ( $socdis_previous as $socdis_old_tag ) {
			$socdis_old = ltrim( $socdis_old_tag, 'v' );
			if ( 1 === preg_match( SOCDIS_SEMVER, $socdis_old ) && socdis_version_compare( $socdis_version, $socdis_old ) <= 0 ) {
				socdis_version_fail( sprintf( 'version %s is not greater than existing release %s', $socdis_version, $socdis_old_tag ) );
			}
		}
		echo 'Tag ' . $socdis_tag . ' matches the plugin version.' . PHP_EOL;
		break;

	case 'bump':
		$socdis_current = socdis_version_check( $socdis_root );
		$socdis_arg     = $argv[2] ?? '';
		$socdis_parts   = socdis_version_parts( $socdis_current );
		$socdis_next    = match ( $socdis_arg ) {
			'major' => ( $socdis_parts[0] + 1 ) . '.0.0',
			'minor' => $socdis_parts[0] . '.' . ( $socdis_parts[1] + 1 ) . '.0',
			// A patch bump of a pre-release releases that version, per SemVer precedence.
			'patch' => '' === $socdis_parts[3] ? $socdis_parts[0] . '.' . $socdis_parts[1] . '.' . ( $socdis_parts[2] + 1 ) : $socdis_parts[0] . '.' . $socdis_parts[1] . '.' . $socdis_parts[2],
			default => $socdis_arg,
		};
		if ( 1 !== preg_match( SOCDIS_SEMVER, $socdis_next ) || str_contains( $socdis_next, '+' ) ) {
			socdis_version_fail( 'usage: bump <major|minor|patch|X.Y.Z[-pre]> (build metadata is not allowed in releases)' );
		}
		if ( socdis_version_compare( $socdis_next, $socdis_current ) <= 0 ) {
			socdis_version_fail( sprintf( '%s is not greater than the current version %s', $socdis_next, $socdis_current ) );
		}

		$socdis_file = $socdis_root . '/social-dispatch.php';
		$socdis_text = socdis_version_read( $socdis_file );
		$socdis_text = (string) preg_replace( '/^(\s*\*\s*Version:\s*)\S+/m', '${1}' . $socdis_next, $socdis_text, 1 );
		$socdis_text = (string) preg_replace( "/^const SOCDIS_VERSION = '[^']+';/m", "const SOCDIS_VERSION = '" . $socdis_next . "';", $socdis_text, 1 );
		file_put_contents( $socdis_file, $socdis_text );

		$socdis_file = $socdis_root . '/readme.txt';
		file_put_contents( $socdis_file, (string) preg_replace( '/^(Stable tag:\s*)\S+/mi', '${1}' . $socdis_next, socdis_version_read( $socdis_file ), 1 ) );

		$socdis_file = $socdis_root . '/package.json';
		file_put_contents( $socdis_file, (string) preg_replace( '/("version":\s*")[^"]+(")/', '${1}' . $socdis_next . '${2}', socdis_version_read( $socdis_file ), 1 ) );

		// The Unreleased section becomes the new version's section, and a fresh
		// empty Unreleased section is added above it (Keep a Changelog).
		$socdis_file = $socdis_root . '/CHANGELOG.md';
		$socdis_text = socdis_version_read( $socdis_file );
		if ( ! str_contains( $socdis_text, '## [Unreleased]' ) ) {
			socdis_version_fail( 'CHANGELOG.md has no "## [Unreleased]" section to release' );
		}
		$socdis_text = str_replace( '## [Unreleased]', "## [Unreleased]\n\n## [" . $socdis_next . '] - ' . gmdate( 'Y-m-d' ), $socdis_text );
		file_put_contents( $socdis_file, $socdis_text );

		socdis_version_check( $socdis_root );
		echo 'Bumped ' . $socdis_current . ' -> ' . $socdis_next . '. Review CHANGELOG.md, then commit and tag v' . $socdis_next . '.' . PHP_EOL;
		break;

	default:
		socdis_version_fail( 'unknown command "' . $socdis_command . '" (use check, current, bump or assert-tag)' );
}
