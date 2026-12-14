<?php
/**
 * The append-only audit log.
 *
 * See docs/ARCHITECTURE.md, section 2 and threat 19: entries are only ever
 * inserted; the retention pruner is the single delete path, and it records
 * its own run.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Audit;

use SocialDispatch\Crypto\Scrubber;
use SocialDispatch\Database\Schema;
use SocialDispatch\Targets\Target;
use SocialDispatch\Workflow\AuditSink;

/**
 * Writes scrubbed audit entries.
 *
 * @since 0.2.0
 */
final class AuditLog implements AuditSink {

	/**
	 * Allowed results.
	 *
	 * @since 0.2.0
	 * @var list<string>
	 */
	public const RESULTS = array( 'ok', 'denied', 'error' );

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param string               $event   Event name.
	 * @param string               $result  "ok", "denied" or "error".
	 * @param int                  $user_id Acting user; 0 for the system.
	 * @param Target|null          $target  The target concerned.
	 * @param array<string, mixed> $context Extra details.
	 * @return void
	 */
	public function record( string $event, string $result, int $user_id, ?Target $target, array $context = array() ): void {
		$this->log( $event, $result, $user_id, $target?->account_id, $target?->id, $target?->item_id, $context );
	}

	/**
	 * Writes one entry.
	 *
	 * @since 0.2.0
	 *
	 * @param string               $event      Event name, such as "grant.add".
	 * @param string               $result     "ok", "denied" or "error".
	 * @param int                  $user_id    Acting user; 0 for the system.
	 * @param int|null             $account_id Account concerned.
	 * @param int|null             $target_id  Target concerned.
	 * @param int|null             $item_id    WordPress item concerned.
	 * @param array<string, mixed> $context    Extra details; scrubbed before storage.
	 * @return void
	 */
	public function log( string $event, string $result, int $user_id, ?int $account_id, ?int $target_id, ?int $item_id, array $context = array() ): void {
		$wpdb = Schema::db();
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom append-only table.
			Schema::audit_log(),
			array(
				'created_at' => Schema::to_datetime( time() ),
				'user_id'    => max( 0, $user_id ),
				'user_login' => false === $user ? '' : substr( $user->user_login, 0, 60 ),
				'event'      => 1 === preg_match( '/^[a-z0-9_.]{1,64}$/', $event ) ? $event : 'unknown',
				'account_id' => $account_id,
				'target_id'  => $target_id,
				'item_id'    => $item_id,
				'result'     => in_array( $result, self::RESULTS, true ) ? $result : 'error',
				'context'    => wp_json_encode( Scrubber::shared()->scrub_array( $context ) ),
				'ip_hash'    => self::ip_hash(),
			)
		);
	}

	/**
	 * Deletes entries older than the retention period, and records that it did.
	 *
	 * @since 0.2.0
	 *
	 * @param int $days Entries older than this many days are removed.
	 * @return int The number removed.
	 */
	public function prune( int $days ): int {
		$wpdb    = Schema::db();
		$cutoff  = Schema::to_datetime( time() - max( 1, $days ) * DAY_IN_SECONDS );
		$removed = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', Schema::audit_log(), $cutoff ) ?? '' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the retention pruner is the only delete path (threat 19).
		$count   = is_int( $removed ) ? $removed : 0;
		$this->log(
			'audit.prune',
			'ok',
			0,
			null,
			null,
			null,
			array(
				'removed' => $count,
				'days'    => $days,
			)
		);
		return $count;
	}

	/**
	 * Lists entries for the audit log screen, newest first.
	 *
	 * Read-only: nothing here changes or removes an entry (threat 19). The
	 * address hash is left out; it is for linking entries during an
	 * investigation in the database, not for display.
	 *
	 * @since 0.2.0
	 *
	 * @param string $event    Only events that start with this, or '' for all.
	 * @param string $result   Only this result, or '' for all.
	 * @param int    $account  Only this account, or 0 for all.
	 * @param int    $page     The page, from 1.
	 * @param int    $per_page Entries a page.
	 * @return array{total: int, entries: list<array<string, mixed>>} The number of matching entries and one page of them.
	 */
	public function search( string $event, string $result, int $account, int $page, int $per_page ): array {
		$wpdb     = Schema::db();
		$like     = '' === $event ? '' : $wpdb->esc_like( $event ) . '%';
		$result   = in_array( $result, self::RESULTS, true ) ? $result : '';
		$per_page = max( 1, $per_page );
		$total    = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE ( %s = '' OR event LIKE %s ) AND ( %s = '' OR result = %s ) AND ( %d = 0 OR account_id = %d )", Schema::audit_log(), $like, $like, $result, $result, $account, $account ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table; the screen must show the latest entries.
		$rows     = $wpdb->get_results( $wpdb->prepare( "SELECT id, created_at, user_id, user_login, event, account_id, target_id, item_id, result, context FROM %i WHERE ( %s = '' OR event LIKE %s ) AND ( %s = '' OR result = %s ) AND ( %d = 0 OR account_id = %d ) ORDER BY id DESC LIMIT %d OFFSET %d", Schema::audit_log(), $like, $like, $result, $result, $account, $account, $per_page, ( max( 1, $page ) - 1 ) * $per_page ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table; the screen must show the latest entries.
		$entries  = array();
		foreach ( Schema::rows( $rows ) as $row ) {
			$context   = is_string( $row['context'] ?? null ) ? json_decode( $row['context'], true ) : null;
			$entries[] = array(
				'id'         => Schema::int( $row['id'] ?? 0 ),
				'created_at' => Schema::to_timestamp( $row['created_at'] ?? null ),
				'user_id'    => Schema::int( $row['user_id'] ?? 0 ),
				'user_login' => is_string( $row['user_login'] ?? null ) ? $row['user_login'] : '',
				'event'      => is_string( $row['event'] ?? null ) ? $row['event'] : '',
				'account_id' => is_numeric( $row['account_id'] ?? null ) ? Schema::int( $row['account_id'] ) : null,
				'target_id'  => is_numeric( $row['target_id'] ?? null ) ? Schema::int( $row['target_id'] ) : null,
				'item_id'    => is_numeric( $row['item_id'] ?? null ) ? Schema::int( $row['item_id'] ) : null,
				'result'     => is_string( $row['result'] ?? null ) ? $row['result'] : '',
				'context'    => is_array( $context ) ? $context : array(),
			);
		}
		return array(
			'total'   => Schema::int( $total ),
			'entries' => $entries,
		);
	}

	/**
	 * A keyed hash of the client address: lets entries from one address be
	 * linked without storing the address itself.
	 *
	 * @since 0.2.0
	 *
	 * @return string 64 hex characters, or '' outside a web request.
	 */
	private static function ip_hash(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return '';
		}
		return hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) );
	}
}
