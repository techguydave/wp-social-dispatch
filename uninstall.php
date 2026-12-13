<?php
/**
 * Uninstall routine.
 *
 * WordPress runs this file when an administrator deletes the plugin. Data is
 * removed only when the "Remove all data on uninstall" setting is on, so that
 * deleting and reinstalling (for example to fix a broken update) never loses
 * accounts, grants, targets or the audit log by accident. Later phases add the
 * custom tables and options to the removal list.
 *
 * @package SocialDispatch
 * @since   0.1.0
 */

declare( strict_types = 1 );

// Only WordPress's uninstall process may run this file.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$sd_settings = get_option( 'sd_settings', array() );

if ( ! is_array( $sd_settings ) || empty( $sd_settings['remove_data_on_uninstall'] ) ) {
	return;
}

// The capability is removed only together with the data it protects.
$sd_admin = get_role( 'administrator' );
if ( null !== $sd_admin ) {
	$sd_admin->remove_cap( 'sd_manage_settings' );
}

delete_option( 'sd_settings' );
