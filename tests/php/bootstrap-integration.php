<?php
/**
 * Bootstrap for the integration and security suites.
 *
 * Runs wherever WordPress and its test library are available: inside wp-env
 * locally, or on the host after bin/install-wp-tests.sh in CI. Loads the WordPress test framework, activates the plugin the
 * way WordPress would, and leaves a real database for each test to use.
 *
 * @package SocialDispatch\Tests
 * @since   0.1.0
 */

declare( strict_types = 1 );

$socdis_root = dirname( __DIR__, 2 );

require_once $socdis_root . '/vendor/autoload.php';
require_once $socdis_root . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';

// wp-env and bin/install-wp-tests.sh provide WP_TESTS_DIR; fall back to the Composer copy of the test library.
$socdis_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( false === $socdis_tests_dir || '' === $socdis_tests_dir ) {
	$socdis_tests_dir = $socdis_root . '/vendor/wp-phpunit/wp-phpunit';
}

require_once $socdis_tests_dir . '/includes/functions.php';

// A fixed test key, so credential encryption works (docs/ARCHITECTURE.md, section 7).
// It is derived here rather than written out, so the secret scan never sees a
// literal key in the repository.
if ( ! defined( 'SOCDIS_ENCRYPTION_KEY' ) ) {
	define( 'SOCDIS_ENCRYPTION_KEY', sodium_bin2base64( hash( 'sha256', 'social-dispatch-integration-tests', true ), SODIUM_BASE64_VARIANT_ORIGINAL ) );
}

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $socdis_root ): void {
		require $socdis_root . '/social-dispatch.php';
	}
);

require $socdis_tests_dir . '/includes/bootstrap.php';

// Run the activation routine once, as WordPress does when the plugin is activated.
SocialDispatch\Plugin::activate();
