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
 *   php bin/version.php bump [beta|rc]
 *   php bin/version.php next [beta|rc]
 *   php bin/version.php assert-tag <vX.Y.Z[-beta.N|-rc.N]>
 *   php bin/version.php dev-base
 *   php bin/version.php build-number [<revision>]
 *
 * Commit messages follow Conventional Commits 1.0.0
 * (bin/conventional-commits.php), and `bump` reads the commits made since the
 * last version bump, and the version always comes from them: a breaking
 * change is a major release, `feat` a minor one, `fix` (and `perf`, `revert`)
 * a patch. Nobody names a level or a number: the script refuses one, so a
 * plan or a phase list can never set a version. The same commits are
 * written into the new changelog section, each as its description with the
 * details from its body under it (anything found under "Unreleased" is kept
 * and comes first, but entries are not meant to be written by hand). `next` prints the version `bump` would move to and
 * changes nothing.
 *
 * Pre-releases are `-beta.N` and `-rc.N` only. From a stable version,
 * `bump beta` and `bump rc` start the first one of the version the commits
 * call for; from a pre-release they move to the next one of the version in
 * progress, or start the first one of a higher version when the commits since
 * call for more. `bump` with no argument on a pre-release releases its final
 * version (raised the same way), and folds the changelog sections of its
 * pre-releases into the final section.
 *
 * SOCDIS_VERSION_REPO and SOCDIS_VERSION_REV name another repository
 * directory and revision to read the commits from (the default is this
 * checkout's HEAD); .github/scripts/classify-change.sh uses them to replay a
 * bump on a copy of the files.
 *
 * @package SocialDispatch\Tools
 * @since   0.1.0
 */

declare( strict_types = 1 );

// phpcs:disable WordPress.WP.AlternativeFunctions -- CLI tool that runs without WordPress.
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output, not HTML.
// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Counting the commits for a build number needs Git; this tool runs on a developer's machine and in CI, never on a site, and the command it runs is a constant.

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

require_once __DIR__ . '/conventional-commits.php';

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

/**
 * Fails unless a pre-release identifier is one this project publishes.
 *
 * Releases use `beta.N` and `rc.N` only. Anything else (above all the
 * `dev.<run>.g<sha>` stamp of a CI build) must never be tagged or bumped to.
 *
 * @since 0.2.0
 *
 * @param string $version Version to check.
 * @return void
 */
function socdis_version_assert_prerelease( string $version ): void {
	$pre = socdis_version_parts( $version )[3];
	if ( '' !== $pre && 1 !== preg_match( '/^(?:beta|rc)\.[1-9]\d*$/', $pre ) ) {
		socdis_version_fail( sprintf( 'pre-release "%s" is not allowed: use -beta.N or -rc.N, with N starting at 1', $pre ) );
	}
}

/**
 * Works out the next beta or release candidate of the version in progress.
 *
 * @since 0.2.0
 *
 * @param string $current Current version.
 * @param string $kind    Either 'beta' or 'rc'.
 * @return string The next version.
 */
function socdis_version_next_prerelease( string $current, string $kind ): string {
	$parts = socdis_version_parts( $current );
	$core  = $parts[0] . '.' . $parts[1] . '.' . $parts[2];
	if ( 1 !== preg_match( '/^(beta|rc)\.(\d+)$/', $parts[3], $m ) ) {
		socdis_version_fail( sprintf( '%s is not a pre-release, so there is no next %s of it', $current, $kind ) );
	}
	if ( $m[1] === $kind ) {
		return $core . '-' . $kind . '.' . ( (int) $m[2] + 1 );
	}
	if ( 'rc' === $kind ) {
		return $core . '-rc.1';
	}
	socdis_version_fail( sprintf( '%s is already a release candidate; a beta cannot follow it', $current ) );
}

/**
 * Works out the version a CI development build is a build of.
 *
 * A development build holds changes made after the current release, so it is
 * stamped as a build of the next one: the next patch after a stable version,
 * the next beta after a beta, the next release candidate after a release
 * candidate. With `-dev.<run>.g<sha>` appended, PHP's version_compare(), which
 * WordPress uses when a ZIP is uploaded over an installed plugin, then ranks
 * the build above the current release and below the next one.
 *
 * @since 0.2.0
 *
 * @param string $current Current version.
 * @return string The version to put before `-dev.`.
 */
function socdis_version_dev_base( string $current ): string {
	socdis_version_assert_prerelease( $current );
	$parts = socdis_version_parts( $current );
	if ( '' === $parts[3] ) {
		return $parts[0] . '.' . $parts[1] . '.' . ( $parts[2] + 1 );
	}
	return socdis_version_next_prerelease( $current, (string) strstr( $parts[3], '.', true ) );
}

/**
 * Splits the body of a changelog section into its "### Heading" groups.
 *
 * @since 0.2.0
 *
 * @param string $body Section text without its "## [...]" line.
 * @return array<string, list<string>> Heading ('' for text before the first heading) => lines.
 */
function socdis_version_changelog_groups( string $body ): array {
	$groups  = array();
	$heading = '';
	foreach ( explode( "\n", trim( $body, "\n" ) ) as $line ) {
		if ( 1 === preg_match( '/^### (.+?)\s*$/', $line, $m ) ) {
			$heading = $m[1];
			continue;
		}
		if ( '' === trim( $line ) ) {
			continue;
		}
		$groups[ $heading ][] = rtrim( $line );
	}
	return $groups;
}

/**
 * Moves the Unreleased section of the changelog into a section for a version.
 *
 * For a final version, the sections of its own pre-releases are folded in
 * (oldest first) and removed, so the final section, which becomes the release
 * notes, lists everything since the previous final release.
 *
 * Entries generated from the commits since the last bump are added after the
 * entries written by hand, under the same headings.
 *
 * @since 0.2.0
 * @since 1.3.1 Takes the entries generated from commits.
 *
 * @param string                      $text      Contents of CHANGELOG.md.
 * @param string                      $version   The version being released.
 * @param string                      $date      Release date, YYYY-MM-DD.
 * @param array<string, list<string>> $generated Heading => entries from socdis_commit_changelog_groups().
 * @return string The new contents.
 */
function socdis_version_release_changelog( string $text, string $version, string $date, array $generated = array() ): string {
	$parts    = socdis_version_parts( $version );
	$core     = $parts[0] . '.' . $parts[1] . '.' . $parts[2];
	$sections = preg_split( '/^(?=## \[)/m', $text );
	if ( false === $sections ) {
		socdis_version_fail( 'cannot parse CHANGELOG.md' );
	}

	$unreleased = null;
	$sources    = array();
	foreach ( $sections as $index => $section ) {
		if ( 1 !== preg_match( '/^## \[([^\]]+)\]/', $section, $m ) ) {
			continue;
		}
		if ( 'Unreleased' === $m[1] ) {
			$unreleased = $index;
			$sources[]  = $index;
		} elseif ( '' === $parts[3] && str_starts_with( $m[1], $core . '-' ) ) {
			$sources[] = $index;
		}
	}
	if ( null === $unreleased ) {
		socdis_version_fail( 'CHANGELOG.md has no "## [Unreleased]" section to release' );
	}

	// The file lists the newest section first; entries are merged oldest first.
	$merged = array();
	foreach ( array_reverse( $sources ) as $index ) {
		$body = (string) preg_replace( '/^[^\n]*\n?/', '', $sections[ $index ], 1 );
		foreach ( socdis_version_changelog_groups( $body ) as $heading => $lines ) {
			$merged[ $heading ] = array_merge( $merged[ $heading ] ?? array(), $lines );
		}
	}
	foreach ( $generated as $heading => $lines ) {
		// A line already written by hand is not repeated.
		$merged[ $heading ] = array_values( array_unique( array_merge( $merged[ $heading ] ?? array(), $lines ) ) );
	}
	if ( array() === $merged ) {
		socdis_version_fail( 'nothing to release: no commit since the last bump is a feat, fix, perf, revert or breaking change, and CHANGELOG.md has nothing under "## [Unreleased]"' );
	}

	// Breaking changes first, then Keep a Changelog's order; any other heading follows in the order it was found.
	$order  = array( '', SOCDIS_COMMIT_BREAKING_HEADING, 'Added', 'Changed', 'Deprecated', 'Removed', 'Fixed', 'Security' );
	$sorted = array();
	foreach ( array_merge( $order, array_keys( $merged ) ) as $heading ) {
		$heading = (string) $heading;
		if ( isset( $merged[ $heading ] ) && ! isset( $sorted[ $heading ] ) ) {
			$sorted[ $heading ] = $merged[ $heading ];
		}
	}

	$out = "## [Unreleased]\n\n## [" . $version . '] - ' . $date . "\n\n";
	foreach ( $sorted as $heading => $lines ) {
		$out .= ( '' === $heading ? '' : '### ' . $heading . "\n\n" ) . implode( "\n", $lines ) . "\n\n";
	}

	foreach ( $sources as $index ) {
		$sections[ $index ] = $index === $unreleased ? $out : '';
	}
	return rtrim( implode( '', $sections ), "\n" ) . "\n";
}

/**
 * Reads the commits made since the last version bump.
 *
 * @since 1.3.1
 *
 * @param string $root Repository root.
 * @return array{commits: list<array{type: string, scope: string, breaking: bool, description: string, details: list<string>, notes: list<string>}>, skipped: list<string>}|null
 *         The parsed commits (oldest first) and the first lines of those that are not Conventional Commits, or null when the history cannot be read.
 */
function socdis_version_unreleased_commits( string $root ): ?array {
	$repo = getenv( 'SOCDIS_VERSION_REPO' );
	$rev  = getenv( 'SOCDIS_VERSION_REV' );
	$log  = socdis_commit_log( is_string( $repo ) && '' !== $repo ? $repo : $root, '', is_string( $rev ) && '' !== $rev ? $rev : 'HEAD' );
	if ( null === $log ) {
		return null;
	}

	$found = array(
		'commits' => array(),
		'skipped' => array(),
	);
	foreach ( $log as $commit ) {
		$parsed = socdis_commit_parse( $commit['message'] );
		if ( is_array( $parsed ) ) {
			$found['commits'][] = $parsed;
		} else {
			$found['skipped'][] = substr( $commit['hash'], 0, 7 ) . ' ' . strtok( $commit['message'], "\n" );
		}
	}
	return $found;
}

/**
 * Works out the version after a stable one from what the commits call for.
 *
 * Rule: a breaking change is a major release, `feat` a minor one, anything
 * else that users see a patch. Before 1.0.0 a breaking change is a minor
 * release, as SemVer allows while the major version is zero.
 *
 * @since 1.3.1
 *
 * @param string $current A stable version.
 * @param int    $level   3 for major, 2 for minor, 1 for patch.
 * @return string The next version.
 */
function socdis_version_derive( string $current, int $level ): string {
	$parts = socdis_version_parts( $current );
	if ( 3 === $level && $parts[0] > 0 ) {
		return ( $parts[0] + 1 ) . '.0.0';
	}
	if ( $level >= 2 ) {
		return $parts[0] . '.' . ( $parts[1] + 1 ) . '.0';
	}
	return $parts[0] . '.' . $parts[1] . '.' . ( $parts[2] + 1 );
}

/**
 * Works out the final version of a pre-release, given the commits since it.
 *
 * A pre-release's own version already holds the changes before it, so it is
 * raised only when the commits since call for more than it is: a breaking
 * change raises `X.Y.Z` (unless Y and Z are 0) to the next major version, and
 * a `feat` raises it (unless Z is 0) to the next minor one.
 *
 * Rule: every version comes from the commits, during pre-releases too.
 *
 * @since 2.1.1
 *
 * @param string $current The current pre-release version.
 * @param int    $level   3 for major, 2 for minor, 1 for patch, 0 for none.
 * @return string The final version, `X.Y.Z`.
 */
function socdis_version_final( string $current, int $level ): string {
	$parts = socdis_version_parts( $current );
	if ( 3 === $level && $parts[0] > 0 && 0 !== $parts[1] + $parts[2] ) {
		return ( $parts[0] + 1 ) . '.0.0';
	}
	if ( 2 <= $level && 0 !== $parts[2] ) {
		return $parts[0] . '.' . ( $parts[1] + 1 ) . '.0';
	}
	return $parts[0] . '.' . $parts[1] . '.' . $parts[2];
}

/**
 * Counts a development build: the commits on `dev` since the last stable release.
 *
 * A development build is stamped `<next>-dev.<n>.g<sha>`, and `<n>` is the
 * number of first-parent commits from the commit that last set a stable
 * version (the bump that was promoted) to the revision being built. It starts
 * again after every stable release, as `<next>` moves on, and climbs with
 * every merge into `dev`, so WordPress orders the builds of one version by
 * when they were merged. A pull request's build uses the number of the commit
 * it was merged onto (HEAD^1 of CI's merge commit), so it sorts between that
 * development build and the next.
 *
 * The command is a constant: the revision reaches Git through an environment
 * variable that the shell expands inside double quotes.
 *
 * Rule: a development build's number counts the commits on dev since the last
 *       stable release.
 *
 * @since 2.1.1
 *
 * @param string $root     Repository root.
 * @param string $revision The revision being built.
 * @return int|null The count, or null when Git failed, the clone is shallow, or no commit sets a stable version.
 */
function socdis_version_build_number( string $root, string $revision ): ?int {
	$pipes   = array();
	$process = proc_open(
		'[ "$(git rev-parse --is-shallow-repository)" = false ] || exit 3; for c in $(git log --format=%H "-G^[[:space:]]*\*[[:space:]]*Version:" "$SOCDIS_BUILD_REV" -- social-dispatch.php); do v="$(git show "$c:social-dispatch.php" | sed -n -E "s/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*([0-9A-Za-z.+-]+)[[:space:]]*\$/\1/p" | head -n 1)"; if printf "%s" "$v" | grep -Eq "^[0-9]+\.[0-9]+\.[0-9]+\$"; then exec git rev-list --count --first-parent "$c..$SOCDIS_BUILD_REV"; fi; done; exit 4',
		array(
			1 => array( 'pipe', 'w' ),
			2 => array( 'file', '/dev/null', 'w' ),
		),
		$pipes,
		$root,
		array_merge( getenv(), array( 'SOCDIS_BUILD_REV' => $revision ) )
	);
	if ( ! is_resource( $process ) ) {
		return null;
	}
	$output = stream_get_contents( $pipes[1] );
	fclose( $pipes[1] );
	if ( 0 !== proc_close( $process ) || false === $output || 1 !== preg_match( '/^\d+$/', trim( $output ) ) ) {
		return null;
	}
	return (int) trim( $output );
}

$socdis_command = $argv[1] ?? 'check';

switch ( $socdis_command ) {
	case 'check':
		echo 'Version ' . socdis_version_check( $socdis_root ) . ' is consistent and valid SemVer.' . PHP_EOL;
		break;

	case 'current':
		echo socdis_version_check( $socdis_root ) . PHP_EOL;
		break;

	case 'dev-base':
		// Used by bin/build-zip.sh --dev.
		echo socdis_version_dev_base( socdis_version_check( $socdis_root ) ) . PHP_EOL;
		break;

	case 'build-number':
		// Used by dev-build.yml, and by CI for a pull request's build (with HEAD^1).
		$socdis_build = socdis_version_build_number( $socdis_root, $argv[2] ?? 'HEAD' );
		if ( null === $socdis_build ) {
			socdis_version_fail( 'the build number cannot be counted: it needs the full Git history (fetch-depth: 0) and a commit that sets a stable version' );
		}
		echo $socdis_build . PHP_EOL;
		break;

	case 'assert-tag':
		// Used by the release workflow: the tag must name exactly the header
		// version, and the changelog must have a section for it.
		$socdis_tag     = $argv[2] ?? '';
		$socdis_version = socdis_version_check( $socdis_root );
		socdis_version_assert_prerelease( $socdis_version );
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

	case 'next':
	case 'bump':
		$socdis_current = socdis_version_check( $socdis_root );
		$socdis_arg     = $argv[2] ?? '';
		$socdis_parts   = socdis_version_parts( $socdis_current );
		$socdis_stable  = '' === $socdis_parts[3];
		if ( ! in_array( $socdis_arg, array( '', 'beta', 'rc' ), true ) ) {
			socdis_version_fail( sprintf( 'versions come from the commits: %s takes no argument, "beta" or "rc", not "%s"', $socdis_command, $socdis_arg ) );
		}
		$socdis_history = socdis_version_unreleased_commits( $socdis_root );
		if ( null === $socdis_history ) {
			socdis_version_fail( 'the commits since the last bump cannot be read (no Git history here, or a shallow clone); the version comes from them, so fetch the full history first' );
		}
		$socdis_commits = $socdis_history['commits'];
		$socdis_level   = array() === $socdis_commits ? 0 : max( array_map( 'socdis_commit_level', $socdis_commits ) );
		$socdis_names   = array( 'no', 'a patch', 'a minor', 'a major' );

		fwrite( STDERR, sprintf( 'version: %d Conventional Commit(s) since the last bump call for %s release.', count( $socdis_commits ), $socdis_names[ $socdis_level ] ) . PHP_EOL );
		if ( array() !== $socdis_history['skipped'] ) {
			fwrite( STDERR, "version: warning: these commits are not Conventional Commits and are left out of the version and the changelog:\n  " . implode( "\n  ", $socdis_history['skipped'] ) . PHP_EOL );
		}

		if ( $socdis_stable ) {
			if ( 0 === $socdis_level ) {
				socdis_version_fail( 'nothing to release: no commit since the last bump is a feat, fix, perf, revert or breaking change' );
			}
			$socdis_derived = socdis_version_derive( $socdis_current, $socdis_level );
			$socdis_next    = '' === $socdis_arg ? $socdis_derived : $socdis_derived . '-' . $socdis_arg . '.1';
		} else {
			$socdis_core  = $socdis_parts[0] . '.' . $socdis_parts[1] . '.' . $socdis_parts[2];
			$socdis_final = socdis_version_final( $socdis_current, $socdis_level );
			if ( '' === $socdis_arg ) {
				$socdis_next = $socdis_final;
			} elseif ( $socdis_final !== $socdis_core ) {
				// The commits since call for a higher version: its first pre-release.
				$socdis_next = $socdis_final . '-' . $socdis_arg . '.1';
			} else {
				$socdis_next = socdis_version_next_prerelease( $socdis_current, $socdis_arg );
			}
		}
		socdis_version_assert_prerelease( $socdis_next );
		if ( socdis_version_compare( $socdis_next, $socdis_current ) <= 0 ) {
			socdis_version_fail( sprintf( '%s is not greater than the current version %s', $socdis_next, $socdis_current ) );
		}

		if ( 'next' === $socdis_command ) {
			echo $socdis_next . PHP_EOL;
			break;
		}

		// Worked out before any file is written, so a changelog that cannot be
		// released leaves the version strings untouched.
		$socdis_changelog = socdis_version_release_changelog( socdis_version_read( $socdis_root . '/CHANGELOG.md' ), $socdis_next, gmdate( 'Y-m-d' ), socdis_commit_changelog_groups( $socdis_commits ) );

		$socdis_file = $socdis_root . '/social-dispatch.php';
		$socdis_text = socdis_version_read( $socdis_file );
		$socdis_text = (string) preg_replace( '/^(\s*\*\s*Version:\s*)\S+/m', '${1}' . $socdis_next, $socdis_text, 1 );
		$socdis_text = (string) preg_replace( "/^const SOCDIS_VERSION = '[^']+';/m", "const SOCDIS_VERSION = '" . $socdis_next . "';", $socdis_text, 1 );
		file_put_contents( $socdis_file, $socdis_text );

		$socdis_file = $socdis_root . '/readme.txt';
		file_put_contents( $socdis_file, (string) preg_replace( '/^(Stable tag:\s*)\S+/mi', '${1}' . $socdis_next, socdis_version_read( $socdis_file ), 1 ) );

		$socdis_file = $socdis_root . '/package.json';
		file_put_contents( $socdis_file, (string) preg_replace( '/("version":\s*")[^"]+(")/', '${1}' . $socdis_next . '${2}', socdis_version_read( $socdis_file ), 1 ) );

		file_put_contents( $socdis_root . '/CHANGELOG.md', $socdis_changelog );

		socdis_version_check( $socdis_root );
		echo 'Bumped ' . $socdis_current . ' -> ' . $socdis_next . '. Review CHANGELOG.md, then commit as "chore(release): ' . $socdis_next . '".' . PHP_EOL;
		break;

	default:
		socdis_version_fail( 'unknown command "' . $socdis_command . '" (use check, current, bump, next, dev-base or assert-tag)' );
}
