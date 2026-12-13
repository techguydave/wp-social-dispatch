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
const SD_ALLOWED_LICENSES = array(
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

$sd_root     = dirname( __DIR__ );
$sd_problems = array();
$sd_checked  = 0;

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
function sd_license_allowed( string $expression ): bool {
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
			if ( ! in_array( trim( $part, ' ()' ), SD_ALLOWED_LICENSES, true ) ) {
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
$sd_installed_raw = file_get_contents( $sd_root . '/vendor/composer/installed.json' );
$sd_installed     = is_string( $sd_installed_raw ) ? json_decode( $sd_installed_raw, true ) : null;
if ( ! is_array( $sd_installed ) || ! isset( $sd_installed['packages'] ) || ! is_array( $sd_installed['packages'] ) ) {
	fwrite( STDERR, 'licenses: could not read vendor/composer/installed.json. Run `composer install` first.' . PHP_EOL );
	exit( 1 );
}
$sd_dev_names = isset( $sd_installed['dev-package-names'] ) && is_array( $sd_installed['dev-package-names'] ) ? $sd_installed['dev-package-names'] : array();
foreach ( $sd_installed['packages'] as $sd_pkg ) {
	if ( ! is_array( $sd_pkg ) || ! isset( $sd_pkg['name'] ) || ! is_string( $sd_pkg['name'] ) || in_array( $sd_pkg['name'], $sd_dev_names, true ) ) {
		continue;
	}
	++$sd_checked;
	$sd_licenses = isset( $sd_pkg['license'] ) && is_array( $sd_pkg['license'] ) ? array_filter( $sd_pkg['license'], 'is_string' ) : array();
	// Composer lists alternatives (OR) as separate entries.
	$sd_joined = implode( ' OR ', $sd_licenses );
	if ( ! sd_license_allowed( $sd_joined ) ) {
		$sd_problems[] = sprintf( 'composer %s: %s', $sd_pkg['name'], '' === $sd_joined ? '(none)' : $sd_joined );
	}
}

// npm: production packages are the lockfile entries without "dev": true.
$sd_lock_raw = file_get_contents( $sd_root . '/package-lock.json' );
$sd_lock     = is_string( $sd_lock_raw ) ? json_decode( $sd_lock_raw, true ) : null;
if ( ! is_array( $sd_lock ) || ! isset( $sd_lock['packages'] ) || ! is_array( $sd_lock['packages'] ) ) {
	fwrite( STDERR, 'licenses: could not read package-lock.json.' . PHP_EOL );
	exit( 1 );
}
foreach ( $sd_lock['packages'] as $sd_path => $sd_pkg ) {
	if ( '' === $sd_path || ! is_array( $sd_pkg ) || ! empty( $sd_pkg['dev'] ) ) {
		continue;
	}
	++$sd_checked;
	$sd_license = isset( $sd_pkg['license'] ) && is_string( $sd_pkg['license'] ) ? $sd_pkg['license'] : '';
	if ( ! sd_license_allowed( $sd_license ) ) {
		$sd_problems[] = sprintf( 'npm %s: %s', (string) $sd_path, '' === $sd_license ? '(none)' : $sd_license );
	}
}

if ( array() !== $sd_problems ) {
	fwrite( STDERR, 'Licences not on the allowlist in bin/check-licenses.php:' . PHP_EOL . '  ' . implode( PHP_EOL . '  ', $sd_problems ) . PHP_EOL );
	exit( 1 );
}

echo sprintf( 'Licences ok for %d production dependencies.', $sd_checked ) . PHP_EOL;
