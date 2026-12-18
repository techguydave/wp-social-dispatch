<?php
/**
 * Storage for the events made on platforms.
 *
 * @package SocialDispatch
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Events;

use SocialDispatch\Database\Schema;
use SocialDispatch\Workflow\PlatformRecord;

/**
 * Reads and writes `socdis_event_occurrences`.
 *
 * Since 2.2.0 it is also what the Workflow asks before a draft is taken off
 * its post: the rows are the plugin's only record of the events a target made.
 *
 * @since 2.0.0
 */
final class OccurrenceRepository implements PlatformRecord {

	/**
	 * {@inheritDoc}
	 *
	 * An event or the message beside it counts while its row names what the
	 * platform made and does not say it was deleted there, whether it is
	 * live or was left behind when its date went from WordPress.
	 *
	 * @since 2.2.0
	 *
	 * @param int $target_id The target.
	 * @return bool True while such a row exists.
	 */
	public function holds( int $target_id ): bool {
		$wpdb  = Schema::db();
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE target_id = %d AND status <> %s AND remote_id IS NOT NULL AND remote_id <> ''", Schema::occurrences(), $target_id, OccurrenceRow::DELETED ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table; asked right before a delete, so never cached.
		return Schema::int( $count ) > 0;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.2.0
	 *
	 * @param int $target_id The target.
	 * @return void
	 */
	public function forget( int $target_id ): void {
		$wpdb = Schema::db();
		$wpdb->delete( Schema::occurrences(), array( 'target_id' => $target_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
	}

	/**
	 * Every date recorded for a target.
	 *
	 * @since 2.0.0
	 *
	 * @param int $target_id The target.
	 * @return array<string, OccurrenceRow> Rows by date key, earliest first. The message beside the event is not a date and is not among them.
	 */
	public function for_target( int $target_id ): array {
		$wpdb = Schema::db();
		$rows = Schema::rows( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE target_id = %d AND occurrence_key <> %s ORDER BY starts_at ASC, id ASC', Schema::occurrences(), $target_id, OccurrenceRow::MESSAGE ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
		$out  = array();
		foreach ( $rows as $row ) {
			$found              = self::row( $row );
			$out[ $found->key ] = $found;
		}
		return $out;
	}

	/**
	 * The message posted beside a target's event, when there is one.
	 *
	 * @since 2.0.0
	 *
	 * @param int $target_id The target.
	 * @return OccurrenceRow|null Its row; null when no message was ever posted beside the event.
	 */
	public function message( int $target_id ): ?OccurrenceRow {
		$wpdb = Schema::db();
		$row  = Schema::row( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE target_id = %d AND occurrence_key = %s', Schema::occurrences(), $target_id, OccurrenceRow::MESSAGE ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
		return null === $row ? null : self::row( $row );
	}

	/**
	 * Builds a row from what the database returned.
	 *
	 * @since 2.0.0
	 *
	 * @param array<mixed> $row The database row.
	 * @return OccurrenceRow The row.
	 */
	private static function row( array $row ): OccurrenceRow {
		return new OccurrenceRow(
			Schema::int( $row['id'] ?? 0 ),
			Schema::int( $row['target_id'] ?? 0 ),
			is_string( $row['occurrence_key'] ?? null ) ? $row['occurrence_key'] : '',
			Schema::to_timestamp( $row['starts_at'] ?? null ) ?? 0,
			Schema::to_timestamp( $row['ends_at'] ?? null ) ?? 0,
			is_string( $row['remote_id'] ?? null ) ? $row['remote_id'] : null,
			is_string( $row['remote_url'] ?? null ) ? $row['remote_url'] : null,
			is_string( $row['status'] ?? null ) ? $row['status'] : OccurrenceRow::DELETED,
			is_string( $row['content_hash'] ?? null ) ? $row['content_hash'] : ''
		);
	}

	/**
	 * Records an event that now exists on the platform, or what was last sent to it.
	 *
	 * @since 2.0.0
	 *
	 * @param int         $target_id  The target.
	 * @param Occurrence  $occurrence The date; or, under the key OccurrenceRow::MESSAGE, when the message beside the event was posted (since 2.0.0).
	 * @param string|null $remote_id  The platform's ID of the event.
	 * @param string|null $remote_url Its address.
	 * @param string      $hash       The hash of the target's content as sent.
	 * @return void
	 */
	public function save_live( int $target_id, Occurrence $occurrence, ?string $remote_id, ?string $remote_url, string $hash ): void {
		$wpdb = Schema::db();
		$now  = Schema::to_datetime( time() );
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table; one statement so two workers cannot both insert the date.
			$wpdb->prepare(
				'INSERT INTO %i (target_id, occurrence_key, starts_at, ends_at, remote_id, remote_url, status, content_hash, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s, %s, %s, %s, %s)
				ON DUPLICATE KEY UPDATE starts_at = VALUES(starts_at), ends_at = VALUES(ends_at), remote_id = VALUES(remote_id), remote_url = VALUES(remote_url), status = VALUES(status), content_hash = VALUES(content_hash), updated_at = VALUES(updated_at)',
				Schema::occurrences(),
				$target_id,
				$occurrence->key,
				Schema::to_datetime( $occurrence->start ),
				Schema::to_datetime( $occurrence->end ),
				$remote_id ?? '',
				esc_url_raw( $remote_url ?? '', array( 'https' ) ),
				OccurrenceRow::LIVE,
				$hash,
				$now,
				$now
			) ?? ''
		);
	}

	/**
	 * Changes what a row says about its event.
	 *
	 * @since 2.0.0
	 *
	 * @param int    $row_id The row.
	 * @param string $status One of OccurrenceRow's constants.
	 * @return void
	 */
	public function set_status( int $row_id, string $status ): void {
		$wpdb = Schema::db();
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
			Schema::occurrences(),
			array(
				'status'     => $status,
				'updated_at' => Schema::to_datetime( time() ),
			),
			array( 'id' => $row_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * The targets that have an event on a platform.
	 *
	 * @since 2.0.0
	 *
	 * @param int $limit Most targets to return.
	 * @return list<int> Target IDs, lowest first.
	 */
	public function live_target_ids( int $limit = 500 ): array {
		$wpdb = Schema::db();
		$ids  = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT target_id FROM %i WHERE status = %s AND occurrence_key <> %s ORDER BY target_id ASC LIMIT %d', Schema::occurrences(), OccurrenceRow::LIVE, OccurrenceRow::MESSAGE, $limit ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
		return array_values( array_map( 'absint', $ids ) );
	}
}
