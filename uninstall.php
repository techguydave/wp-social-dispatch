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

$socdis_settings = get_option( 'socdis_settings', array() );

if ( ! is_array( $socdis_settings ) || empty( $socdis_settings['remove_data_on_uninstall'] ) ) {
	return;
}

// The capability is removed only together with the data it protects.
$socdis_admin = get_role( 'administrator' );
if ( null !== $socdis_admin ) {
	$socdis_admin->remove_cap( 'socdis_manage_settings' );
}

// Queued jobs go first, so none runs against a table that no longer exists.
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	foreach ( array( 'socdis_job_send', 'socdis_job_poll', 'socdis_job_edit', 'socdis_job_delete', 'socdis_job_health', 'socdis_job_prune_audit' ) as $socdis_hook ) {
		as_unschedule_all_actions( $socdis_hook, array(), 'social-dispatch' );
	}
}

/**
 * Drops the plugin's tables.
 *
 * A function, because WordPress includes this file from inside a function, so
 * `global` at file level would depend on how the file was loaded.
 *
 * @since 0.2.0
 *
 * @return void
 */
function socdis_uninstall_drop_tables(): void {
	global $wpdb;
	if ( ! $wpdb instanceof wpdb ) {
		return;
	}
	foreach ( array( 'socdis_accounts', 'socdis_targets', 'socdis_grants', 'socdis_audit_log' ) as $table ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $table ) ?? '' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removing the plugin's own tables is the point of uninstalling with data removal on.
	}
}
socdis_uninstall_drop_tables();

$socdis_posts = get_posts(
	array(
		'post_type'      => 'socdis_social_post',
		'post_status'    => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
	)
);
foreach ( $socdis_posts as $socdis_post_id ) {
	wp_delete_post( (int) $socdis_post_id, true );
}

delete_option( 'socdis_db_version' );
delete_option( 'socdis_settings' );
// App IDs and encrypted app secrets of the OAuth platforms, and the mock platform's log.
delete_option( 'socdis_app_meta' );
delete_option( 'socdis_app_threads' );
delete_option( 'socdis_mock_log' );
delete_option( 'socdis_mock_deletes' );
delete_metadata( 'user', 0, 'socdis_notices', '', true );
