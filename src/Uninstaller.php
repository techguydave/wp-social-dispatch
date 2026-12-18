<?php
/**
 * Removes the plugin's data when it is uninstalled.
 *
 * Called only by uninstall.php (docs/ARCHITECTURE.md, threat 24). Data is
 * removed only on a site whose "Remove all data on uninstall" setting is on,
 * so that deleting and reinstalling (for example to fix a broken update)
 * never loses accounts, grants, targets or the audit log by accident.
 *
 * It names every table, option and hook literally and uses no other class of
 * the plugin: at uninstall the plugin is not loaded and may be half deleted.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch;

use wpdb;

/**
 * The uninstall routine.
 *
 * @since 0.2.0
 */
final class Uninstaller {

	/**
	 * Removes the data of every site that asked for it, and then the notices kept with users.
	 *
	 * @since 0.2.0
	 *
	 * @return bool Whether any site's data was removed.
	 */
	public static function run(): bool {
		$removed = false;
		if ( is_multisite() ) {
			// The plugin's tables and options are per site, and so is the setting that allows their removal.
			$sites = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);
			foreach ( $sites as $site_id ) {
				switch_to_blog( absint( $site_id ) );
				$removed = self::site() || $removed;
				restore_current_blog();
			}
		} else {
			$removed = self::site();
		}

		// Notices are kept with each user, not with a site; they go once any site's data went.
		if ( $removed ) {
			delete_metadata( 'user', 0, 'socdis_notices', '', true );
		}
		return $removed;
	}

	/**
	 * Removes the current site's data, when that site's "remove data" setting is on.
	 *
	 * @since 0.2.0
	 *
	 * @return bool Whether the site's data was removed.
	 */
	public static function site(): bool {
		global $wpdb;

		$settings = get_option( 'socdis_settings', array() );
		if ( ! is_array( $settings ) || empty( $settings['remove_data_on_uninstall'] ) || ! $wpdb instanceof wpdb ) {
			return false;
		}

		// The capability is removed only together with the data it protects.
		$admin = get_role( 'administrator' );
		if ( null !== $admin ) {
			$admin->remove_cap( 'socdis_manage_settings' );
		}

		// Queued jobs go first, so none runs against a table that no longer exists.
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			foreach ( array( 'socdis_job_send', 'socdis_job_poll', 'socdis_job_edit', 'socdis_job_delete', 'socdis_job_health', 'socdis_job_prune_audit', 'socdis_job_events' ) as $hook ) {
				// By hook alone: asked by hook and group together, Action Scheduler would only match jobs queued without arguments.
				as_unschedule_all_actions( $hook );
			}
		}

		foreach ( array( 'socdis_accounts', 'socdis_targets', 'socdis_grants', 'socdis_audit_log', 'socdis_event_occurrences' ) as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $table ) ?? '' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removing the plugin's own tables is the point of uninstalling with data removal on.
		}

		// Every status by name: "any" leaves out the trash and the auto-drafts of the "Add Social Post" screen.
		$posts = get_posts(
			array(
				'post_type'      => 'socdis_social_post',
				'post_status'    => array( 'publish', 'future', 'draft', 'pending', 'private', 'trash', 'auto-draft', 'inherit' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);
		foreach ( $posts as $post_id ) {
			wp_delete_post( absint( $post_id ), true );
		}
		// Their kind and source go with each record; this also catches any left on a post that changed type.
		delete_post_meta_by_key( 'socdis_kind' );
		delete_post_meta_by_key( 'socdis_source' );
		// Since 2.0.0: the updates of live events that were waiting for approval.
		delete_post_meta_by_key( 'socdis_event_review' );
		// Since 2.0.1: who saved each shared event last.
		delete_post_meta_by_key( 'socdis_event_saved' );
		// Since 2.3.0: the media a social post gives every account.
		delete_post_meta_by_key( 'socdis_media' );

		// Since 2.1.0: who dismissed the prompt to give rights. A user option, so its key carries this site's table prefix.
		delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . 'socdis_rights_prompt', '', true );

		// The media collection (since 1.4.0): its term, and which attachments were in it. The attachments themselves stay in the Media Library.
		$term_taxonomy_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT term_taxonomy_id FROM %i WHERE taxonomy = %s', $wpdb->term_taxonomy, 'socdis_media_collection' ) ?? '' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the taxonomy is not registered while uninstalling, so the term API cannot remove it.
		foreach ( $term_taxonomy_ids as $term_taxonomy_id ) {
			$wpdb->delete( $wpdb->term_relationships, array( 'term_taxonomy_id' => absint( $term_taxonomy_id ) ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- as above.
		}
		$term_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT term_id FROM %i WHERE taxonomy = %s', $wpdb->term_taxonomy, 'socdis_media_collection' ) ?? '' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- as above.
		$wpdb->delete( $wpdb->term_taxonomy, array( 'taxonomy' => 'socdis_media_collection' ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- as above.
		foreach ( $term_ids as $term_id ) {
			$wpdb->delete( $wpdb->terms, array( 'term_id' => absint( $term_id ) ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- as above; the term was made for this taxonomy only.
		}
		// Converted and cropped images made for sending (since 1.4.0). Only files named the way the plugin names them.
		$uploads = wp_upload_dir( null, false );
		$folder  = is_string( $uploads['basedir'] ?? null ) ? $uploads['basedir'] . '/social-dispatch' : '';
		if ( '' !== $folder && is_dir( $folder ) ) {
			$files = glob( $folder . '/*' );
			foreach ( false === $files ? array() : $files as $file ) {
				if ( 1 === preg_match( '/^([0-9a-f]{32}\.(jpg|png|webp|gif)|index\.php)$/', basename( $file ) ) ) {
					wp_delete_file( $file );
				}
			}
			$left = glob( $folder . '/*' );
			if ( array() === $left ) {
				rmdir( $folder ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- the plugin's own, now empty, uploads folder; WP_Filesystem may need credentials during uninstall.
			}
		}
		delete_option( 'socdis_db_version' );
		delete_option( 'socdis_migration_lock' );
		delete_option( 'socdis_settings' );
		// App IDs and encrypted app secrets of the OAuth platforms, and the mock platform's log.
		delete_option( 'socdis_app_meta' );
		delete_option( 'socdis_app_instagram' );
		delete_option( 'socdis_app_threads' );
		delete_option( 'socdis_mock_log' );
		delete_option( 'socdis_mock_deletes' );

		// Whatever else carries the plugin's prefix: app secrets of adapters added by other plugins, and
		// transients (rate-limit counters, OAuth state, connect notices). The prefix is the plugin's own (CLAUDE.md).
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like( 'socdis_' ) . '%', $wpdb->esc_like( '_transient_socdis_' ) . '%', $wpdb->esc_like( '_transient_timeout_socdis_' ) . '%' ) ?? '' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- no API deletes options by prefix; nothing reads them afterwards.
		wp_cache_delete( 'alloptions', 'options' );
		return true;
	}
}
