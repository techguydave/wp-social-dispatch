<?php
/**
 * Migration 2: gives every existing share of a post its own record.
 *
 * @package SocialDispatch
 * @since   1.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Database\Migrations;

use SocialDispatch\Database\Migration;
use SocialDispatch\Database\Schema;
use SocialDispatch\PostTypes\Records;
use SocialDispatch\PostTypes\SocialPost;

/**
 * Before 1.2.0 the targets of a shared post pointed at the post itself.
 * This creates an attached socdis_social_post record for each such post and
 * moves its targets to it, so every share has a record (docs/ARCHITECTURE.md,
 * section 2). Content, approvals and live posts are unchanged: an attached
 * record resolves to its source's content, so authorised hashes still match.
 *
 * Safe to run twice: a post that already has a record keeps it, and targets
 * already on a record are left alone.
 *
 * @since 1.2.0
 */
final class AttachRecords implements Migration {

	/**
	 * The schema version this migration brings the site to.
	 *
	 * @since 1.2.0
	 *
	 * @return int 2.
	 */
	public function version(): int {
		return 2;
	}

	/**
	 * Creates the records and moves the targets.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function up(): void {
		$wpdb = Schema::db();
		// Items that are not records, including posts deleted since they were shared: their targets are kept too (threat 23).
		$items = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table; a one-time migration.
			$wpdb->prepare(
				'SELECT t.item_id, MIN( t.author_id ) AS author_id FROM %i t LEFT JOIN %i p ON p.ID = t.item_id WHERE p.ID IS NULL OR p.post_type <> %s GROUP BY t.item_id',
				Schema::targets(),
				$wpdb->posts,
				SocialPost::TYPE
			),
			ARRAY_A
		);
		foreach ( Schema::rows( $items ) as $row ) {
			$source = Schema::int( $row['item_id'] ?? 0 );
			if ( $source <= 0 ) {
				continue;
			}
			$author = Schema::int( $row['author_id'] ?? 0 );
			$post   = get_post( $source );
			$record = Records::ensure( $source, $author > 0 ? $author : ( $post instanceof \WP_Post ? (int) $post->post_author : 0 ) );
			if ( $record <= 0 ) {
				continue;
			}
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET item_id = %d WHERE item_id = %d', Schema::targets(), $record, $source ) ?? '' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table; a one-time migration.
		}
	}
}
