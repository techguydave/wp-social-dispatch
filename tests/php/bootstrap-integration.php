<?php
/**
 * Bootstrap for the integration and security suites.
 *
 * Runs inside wp-env's tests container, where WordPress and its test library
 * are available. Loads the WordPress test framework, activates the plugin the
 * way WordPress would, and leaves a real database for each test to use.
 *
 * @package SocialDispatch\Tests
 * @since   0.1.0
 */

declare( strict_types = 1 );

$sd_root = dirname( __DIR__, 2 );

require_once $sd_root . '/vendor/autoload.php';
require_once $sd_root . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';

// wp-env exports WP_TESTS_DIR; fall back to the Composer copy of the test library.
$sd_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( false === $sd_tests_dir || '' === $sd_tests_dir ) {
	$sd_tests_dir = $sd_root . '/vendor/wp-phpunit/wp-phpunit';
}

require_once $sd_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $sd_root ): void {
		require $sd_root . '/social-dispatch.php';
	}
);

require $sd_tests_dir . '/includes/bootstrap.php';

// Run the activation routine once, as WordPress does when the plugin is activated.
SocialDispatch\Plugin::activate();
