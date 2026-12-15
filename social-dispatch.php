<?php
/**
 * Plugin Name:       Social Dispatch
 * Plugin URI:        https://github.com/techguydave/wp-social-dispatch
 * Description:       Share posts to Facebook Pages, Instagram, Threads, Bluesky and Discord, with per-account permissions, approvals, scheduling and an audit log.
 * Version:           1.4.0-beta.1
 * Requires at least: 7.2
 * Requires PHP:      8.2
 * Author:            techguydave
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       social-dispatch
 * Domain Path:       /languages
 * Update URI:        false
 *
 * Main plugin file: the entry point WordPress loads. It defines the plugin's
 * constants, loads the Composer autoloader and Action Scheduler, and hands
 * control to SocialDispatch\Plugin. No logic lives here, so that everything
 * else stays testable without loading this file.
 *
 * `Update URI: false` stops WordPress from ever offering a WordPress.org
 * plugin that happens to share this slug as an "update" to this one.
 *
 * @package SocialDispatch
 * @since   0.1.0
 */

declare( strict_types = 1 );

// Refuse direct requests: this file must only run inside WordPress.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin version. Kept in step with the header above by bin/version.php.
 *
 * @since 0.1.0
 * @var string
 */
const SOCDIS_VERSION = '1.4.0-beta.1';

/**
 * Absolute path to this file, used for activation hooks and asset URLs.
 *
 * @since 0.1.0
 * @var string
 */
const SOCDIS_PLUGIN_FILE = __FILE__;

/*
 * Absolute path to the plugin directory, with a trailing slash. Defined with
 * define() because plugin_dir_path() cannot appear in a const expression.
 */
define( 'SOCDIS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

// Without the Composer autoloader nothing works. This only happens when someone
// installs from a source checkout without running `composer install`, so tell
// administrators how to fix it instead of failing with a fatal error.
if ( ! is_readable( SOCDIS_PLUGIN_DIR . 'vendor/autoload.php' ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html__( 'Social Dispatch is missing its dependencies. Install it from a release ZIP, or run "composer install --no-dev" in the plugin folder.', 'social-dispatch' )
			);
		}
	);
	return;
}

require_once SOCDIS_PLUGIN_DIR . 'vendor/autoload.php';

// Action Scheduler must be loaded while plugins load (not later), because it
// negotiates with any other copies bundled by other plugins and the newest wins.
require_once SOCDIS_PLUGIN_DIR . 'vendor/woocommerce/action-scheduler/action-scheduler.php';

register_activation_hook( SOCDIS_PLUGIN_FILE, array( SocialDispatch\Plugin::class, 'activate' ) );
register_deactivation_hook( SOCDIS_PLUGIN_FILE, array( SocialDispatch\Plugin::class, 'deactivate' ) );

SocialDispatch\Plugin::instance()->boot();
