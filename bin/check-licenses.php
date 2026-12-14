<?php
/**
 * Fails the build when a dependency that ships in the plugin has a licence outside the allowlist.
 *
 * Only production dependencies are checked: Composer packages that
 * vendor/composer/installed.json does not list as dev packages, and npm
 * packages in package-lock.json not marked "dev".
 * Development tools never reach the release ZIP, so their licences do not
 * affect what users receive.
 *
 * Usage:
 *   php bin/check-licenses.php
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
 * SPDX identifiers that can be distributed inside a GPL-2.0-or-later plugin.
 *
 * Apache-2.0 and the GPL-3.0 family are compatible because the plugin is
 * "or later", so the combined work can be distributed under GPL-3.0.
 *
 * @since 0.1.0
 * @var list<string>
 */
const SOCDIS_ALLOWED_LICENSES = array(
	'0BSD',
	'Apache-2.0',
	'BSD-2-Clause',
	'BSD-3-Clause',
	'CC0-1.0',
	'GPL-2.0-only',
	'GPL-2.0-or-later',
	'GPL-3.0-only',
	'GPL-3.0-or-later',
	'ISC',
	'LGPL-2.1-only',
	'LGPL-2.1-or-later',
	'LGPL-3.0-only',
	'LGPL-3.0-or-later',
	'MIT',
	'Unlicense',
);

$socdis_root     = dirname( __DIR__ );
$socdis_problems = array();
$socdis_checked  = 0;

/**
 * Whether an SPDX expression is acceptable.
 *
 * "A OR B" passes when any alternative is allowed; "A AND B" needs every part.
 *
 * @since 0.1.0
 *
 * @param string $expression SPDX expression, such as "MIT" or "(MIT OR GPL-3.0)".
 * @return bool True when the expression is allowed.
 */
function socdis_license_allowed( string $expression ): bool {
	$expression = trim( $expression, " ()\t" );
	if ( '' === $expression ) {
		return false;
	}
	$choices = preg_split( '/\s+OR\s+/i', $expression );
	foreach ( false === $choices ? array() : $choices as $choice ) {
		$parts = preg_split( '/\s+AND\s+/i', trim( $choice, ' ()' ) );
		$parts = false === $parts ? array() : $parts;
		$all   = array() !== $parts;
		foreach ( $parts as $part ) {
			if ( ! in_array( trim( $part, ' ()' ), SOCDIS_ALLOWED_LICENSES, true ) ) {
				$all = false;
			}
		}
		if ( $all ) {
			return true;
		}
	}
	return false;
}

// Composer: installed.json lists every installed package and names the dev-only ones.
$socdis_installed_raw = file_get_contents( $socdis_root . '/vendor/composer/installed.json' );
$socdis_installed     = is_string( $socdis_installed_raw ) ? json_decode( $socdis_installed_raw, true ) : null;
if ( ! is_array( $socdis_installed ) || ! isset( $socdis_installed['packages'] ) || ! is_array( $socdis_installed['packages'] ) ) {
	fwrite( STDERR, 'licenses: could not read vendor/composer/installed.json. Run `composer install` first.' . PHP_EOL );
	exit( 1 );
}
$socdis_dev_names = isset( $socdis_installed['dev-package-names'] ) && is_array( $socdis_installed['dev-package-names'] ) ? $socdis_installed['dev-package-names'] : array();
foreach ( $socdis_installed['packages'] as $socdis_pkg ) {
	if ( ! is_array( $socdis_pkg ) || ! isset( $socdis_pkg['name'] ) || ! is_string( $socdis_pkg['name'] ) || in_array( $socdis_pkg['name'], $socdis_dev_names, true ) ) {
		continue;
	}
	++$socdis_checked;
	$socdis_licenses = isset( $socdis_pkg['license'] ) && is_array( $socdis_pkg['license'] ) ? array_filter( $socdis_pkg['license'], 'is_string' ) : array();
	// Composer lists alternatives (OR) as separate entries.
	$socdis_joined = implode( ' OR ', $socdis_licenses );
	if ( ! socdis_license_allowed( $socdis_joined ) ) {
		$socdis_problems[] = sprintf( 'composer %s: %s', $socdis_pkg['name'], '' === $socdis_joined ? '(none)' : $socdis_joined );
	}
}

// npm: production packages are the lockfile entries without "dev": true.
$socdis_lock_raw = file_get_contents( $socdis_root . '/package-lock.json' );
$socdis_lock     = is_string( $socdis_lock_raw ) ? json_decode( $socdis_lock_raw, true ) : null;
if ( ! is_array( $socdis_lock ) || ! isset( $socdis_lock['packages'] ) || ! is_array( $socdis_lock['packages'] ) ) {
	fwrite( STDERR, 'licenses: could not read package-lock.json.' . PHP_EOL );
	exit( 1 );
}
foreach ( $socdis_lock['packages'] as $socdis_path => $socdis_pkg ) {
	if ( '' === $socdis_path || ! is_array( $socdis_pkg ) || ! empty( $socdis_pkg['dev'] ) ) {
		continue;
	}
	++$socdis_checked;
	$socdis_license = isset( $socdis_pkg['license'] ) && is_string( $socdis_pkg['license'] ) ? $socdis_pkg['license'] : '';
	if ( ! socdis_license_allowed( $socdis_license ) ) {
		$socdis_problems[] = sprintf( 'npm %s: %s', (string) $socdis_path, '' === $socdis_license ? '(none)' : $socdis_license );
	}
}

if ( array() !== $socdis_problems ) {
	fwrite( STDERR, 'Licences not on the allowlist in bin/check-licenses.php:' . PHP_EOL . '  ' . implode( PHP_EOL . '  ', $socdis_problems ) . PHP_EOL );
	exit( 1 );
}

echo sprintf( 'Licences ok for %d production dependencies.', $socdis_checked ) . PHP_EOL;
