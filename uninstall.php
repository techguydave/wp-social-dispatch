<?php
/**
 * Uninstall routine.
 *
 * WordPress runs this file when an administrator deletes the plugin. Data is
 * removed only when the "Remove all data on uninstall" setting is on, so that
 * deleting and reinstalling (for example to fix a broken update) never loses
 * accounts, grants, targets or the audit log by accident. Credentials are
 * wiped whenever an account is disconnected, whatever this setting says.
 *
 * @package SocialDispatch
 * @since   0.1.0
 */

declare( strict_types = 1 );

// Only WordPress's uninstall process may run this file.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// The plugin itself is not loaded during uninstall, so its autoloader is loaded here.
if ( ! is_readable( __DIR__ . '/vendor/autoload.php' ) ) {
	return;
}
require_once __DIR__ . '/vendor/autoload.php';

SocialDispatch\Uninstaller::run();
