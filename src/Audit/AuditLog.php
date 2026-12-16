<?php
/**
 * The append-only audit log.
 *
 * See docs/ARCHITECTURE.md, section 2 and threat 19: entries are only ever
 * inserted; the retention pruner is the single delete path, and it records
 * its own run. Since 2.0.0 an entry's details are kept to a bounded size.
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
	 * Most characters kept of one text in an entry's details.
	 *
	 * Details hold reasons and names, never content. The limit keeps an entry
	 * small whoever wrote it: some details repeat what a refused request sent.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	public const TEXT_MAX = 1000;

	/**
	 * Most details kept at one level of an entry.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	public const DETAILS_MAX = 40;

	/**
	 * How deep an entry's details may nest; anything deeper is left out.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	public const DEPTH_MAX = 3;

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
	 * @param array<string, mixed> $context    Extra details; scrubbed and kept to a bounded size before storage.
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
				'context'    => wp_json_encode( self::bounded( Scrubber::shared()->scrub_array( $context ), self::DEPTH_MAX ) ),
				'ip_hash'    => self::ip_hash(),
			)
		);
	}

	/**
	 * Keeps an entry's details to a bounded size (threat 19: nobody can bloat the log through one entry).
	 *
	 * Long texts are cut and marked with "…", a level holds at most
	 * DETAILS_MAX details, and what nests deeper than DEPTH_MAX is left out.
	 *
	 * @since 2.0.0
	 *
	 * @param array<mixed> $details The details, already scrubbed.
	 * @param int          $depth   How many more levels may nest below this one.
	 * @return array<mixed> The details, bounded.
	 */
	private static function bounded( array $details, int $depth ): array {
		$out = array();
		foreach ( array_slice( $details, 0, self::DETAILS_MAX, true ) as $key => $value ) {
			$key = is_string( $key ) ? mb_substr( $key, 0, 64 ) : $key;
			if ( is_array( $value ) ) {
				if ( $depth > 1 ) {
					$out[ $key ] = self::bounded( $value, $depth - 1 );
				}
				continue;
			}
			$out[ $key ] = is_string( $value ) && mb_strlen( $value ) > self::TEXT_MAX ? mb_substr( $value, 0, self::TEXT_MAX ) . '…' : $value;
		}
		return $out;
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
	 * The columns the log may be sorted by, as the screen names them, and the column each stands for.
	 *
	 * @since 0.2.0
	 * @var array<string, string>
	 */
	public const SORTS = array(
		'time'    => 'id',
		'user'    => 'user_login',
		'event'   => 'event',
		'result'  => 'result',
		'account' => 'account_label',
	);

	/**
	 * Reads one page of the log for the audit screen.
	 *
	 * Read-only: nothing here changes or removes an entry (threat 19). The
	 * address hash is left out; it is for linking entries during an
	 * investigation in the database, not for display.
	 *
	 * @since 0.2.0
	 * @since 2.0.0 A page past the last one is empty, however large its number.
	 *
	 * @param array{event?: string, result?: string, account?: int, user?: int, platform?: string} $filter   Narrow to an event name prefix, a result, an account, a user or the accounts of a platform; a missing or empty one does not narrow.
	 * @param string                                                                               $orderby  One of the keys of SORTS; anything else sorts by time.
	 * @param string                                                                               $order    "asc" or "desc".
	 * @param int                                                                                  $page     The page, from 1.
	 * @param int                                                                                  $per_page Entries a page.
	 * @return array{total: int, entries: list<array<string, mixed>>} The number of matching entries and one page of them, without the hashed address.
	 */
	public function search( array $filter, string $orderby, string $order, int $page, int $per_page ): array {
		$wpdb      = Schema::db();
		$event     = $filter['event'] ?? '';
		$like      = '' === $event ? '' : $wpdb->esc_like( $event ) . '%';
		$result    = in_array( $filter['result'] ?? '', self::RESULTS, true ) ? ( $filter['result'] ?? '' ) : '';
		$account   = max( 0, $filter['account'] ?? 0 );
		$user      = max( 0, $filter['user'] ?? 0 );
		$platform  = $filter['platform'] ?? '';
		$column    = self::SORTS[ $orderby ] ?? self::SORTS['time'];
		$ascending = 'asc' === $order ? 1 : 0;
		$per_page  = max( 1, $per_page );
		// No further than the last page whose first row still has an integer position: past it the offset below is a float, which reaches the database as a negative number or as zero.
		$page  = min( max( 1, $page ), intdiv( PHP_INT_MAX, $per_page ) );
		$total = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE ( %s = '' OR event LIKE %s ) AND ( %s = '' OR result = %s ) AND ( %d = 0 OR account_id = %d ) AND ( %d = 0 OR user_id = %d ) AND ( %s = '' OR account_id IN ( SELECT id FROM %i WHERE platform = %s ) )", Schema::audit_log(), $like, $like, $result, $result, $account, $account, $user, $user, $platform, Schema::accounts(), $platform ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table; the screen must show the latest entries.
		// A direction cannot be a placeholder, so the query sorts both ways and a switch leaves one of them without effect. The column is one of SORTS, quoted as an identifier.
		$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT l.id, l.created_at, l.user_id, l.user_login, l.event, l.account_id, l.target_id, l.item_id, l.result, l.context, ( SELECT a.label FROM %i a WHERE a.id = l.account_id ) AS account_label, ( SELECT a.platform FROM %i a WHERE a.id = l.account_id ) AS platform FROM %i l WHERE ( %s = '' OR l.event LIKE %s ) AND ( %s = '' OR l.result = %s ) AND ( %d = 0 OR l.account_id = %d ) AND ( %d = 0 OR l.user_id = %d ) AND ( %s = '' OR l.account_id IN ( SELECT id FROM %i WHERE platform = %s ) ) ORDER BY ( CASE WHEN %d = 1 THEN %i END ) ASC, ( CASE WHEN %d = 0 THEN %i END ) DESC, l.id DESC LIMIT %d OFFSET %d", Schema::accounts(), Schema::accounts(), Schema::audit_log(), $like, $like, $result, $result, $account, $account, $user, $user, $platform, Schema::accounts(), $platform, $ascending, $column, $ascending, $column, $per_page, ( $page - 1 ) * $per_page ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table; the screen must show the latest entries.
		$entries = array();
		foreach ( Schema::rows( $rows ) as $row ) {
			$context   = is_string( $row['context'] ?? null ) ? json_decode( $row['context'], true ) : null;
			$entries[] = array(
				'id'            => Schema::int( $row['id'] ?? 0 ),
				'created_at'    => Schema::to_timestamp( $row['created_at'] ?? null ),
				'user_id'       => Schema::int( $row['user_id'] ?? 0 ),
				'user_login'    => is_string( $row['user_login'] ?? null ) ? $row['user_login'] : '',
				'event'         => is_string( $row['event'] ?? null ) ? $row['event'] : '',
				'account_id'    => is_numeric( $row['account_id'] ?? null ) ? Schema::int( $row['account_id'] ) : null,
				'account_label' => is_string( $row['account_label'] ?? null ) ? $row['account_label'] : '',
				'platform'      => is_string( $row['platform'] ?? null ) ? $row['platform'] : '',
				'target_id'     => is_numeric( $row['target_id'] ?? null ) ? Schema::int( $row['target_id'] ) : null,
				'item_id'       => is_numeric( $row['item_id'] ?? null ) ? Schema::int( $row['item_id'] ) : null,
				'result'        => is_string( $row['result'] ?? null ) ? $row['result'] : '',
				'context'       => is_array( $context ) ? $context : array(),
			);
		}
		return array(
			'total'   => Schema::int( $total ),
			'entries' => $entries,
		);
	}

	/**
	 * Lists the users who appear in the log, for the screen's user filter.
	 *
	 * @since 0.2.0
	 *
	 * @param int $limit The most users to return.
	 * @return list<array{id: int, login: string}> Users by login name; the name is the one recorded with their latest entry.
	 */
	public function users( int $limit ): array {
		$wpdb  = Schema::db();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT user_id, MAX( user_login ) AS user_login FROM %i WHERE user_id > 0 AND user_login <> '' GROUP BY user_id ORDER BY user_login LIMIT %d", Schema::audit_log(), max( 1, $limit ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table; the filter must list who is in the log now.
		$users = array();
		foreach ( Schema::rows( $rows ) as $row ) {
			$users[] = array(
				'id'    => Schema::int( $row['user_id'] ?? 0 ),
				'login' => is_string( $row['user_login'] ?? null ) ? $row['user_login'] : '',
			);
		}
		return $users;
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
