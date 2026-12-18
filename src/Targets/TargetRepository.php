<?php
/**
 * Reads and writes the socdis_targets table.
 *
 * See docs/ARCHITECTURE.md, sections 2, 3 and 5.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Targets;

use SocialDispatch\Database\Schema;
use SocialDispatch\PostTypes\Records;
use SocialDispatch\Workflow\State;
use SocialDispatch\Workflow\TargetStore;

/**
 * Target storage. Only the Workflow changes `state`, through update_if_state(),
 * and only the Workflow deletes a row, through delete_if_state() (since 2.2.0).
 *
 * @since 0.2.0
 */
final class TargetRepository implements TargetStore {

	/**
	 * Columns update_if_state() may write.
	 *
	 * @since 0.2.0
	 * @var list<string>
	 */
	private const WRITABLE = array(
		'state',
		'last_draft_editor_id',
		'override',
		'scheduled_at',
		'authorized_by',
		'authorized_via',
		'authorized_hash',
		'remote_id',
		'remote_url',
		'remote_state',
		'attempts',
		'last_error',
		'rejection_comment',
		'sent_at',
		'deleted_at',
	);

	/**
	 * Columns that hold JSON.
	 *
	 * @since 0.2.0
	 * @var list<string>
	 */
	private const JSON_COLUMNS = array( 'override', 'remote_state' );

	/**
	 * Columns that hold UTC datetimes, written from Unix times.
	 *
	 * @since 0.2.0
	 * @var list<string>
	 */
	private const TIME_COLUMNS = array( 'scheduled_at', 'sent_at', 'deleted_at' );

	/**
	 * How deep atomically() calls are nested, so only the outermost one commits.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private int $depth = 0;

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param int $target_id The target.
	 * @return Target|null The target.
	 */
	public function find( int $target_id ): ?Target {
		$wpdb = Schema::db();
		if ( $target_id <= 0 ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::targets(), $target_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table; never cached, because jobs must see the latest state.
		$row = Schema::row( $row );
		return null === $row ? null : self::hydrate( $row );
	}

	/**
	 * Lists the targets of a WordPress item.
	 *
	 * @since 0.2.0
	 *
	 * @param int $item_id The item.
	 * @return list<Target> The targets, by ID.
	 */
	public function for_item( int $item_id ): array {
		$wpdb    = Schema::db();
		$rows    = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE item_id = %d ORDER BY id', Schema::targets(), $item_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
		$targets = array();
		foreach ( Schema::rows( $rows ) as $row ) {
			$targets[] = self::hydrate( $row );
		}
		return $targets;
	}

	/**
	 * Lists targets for the Social Posts list and the calendar, newest first, with optional search and a time range.
	 *
	 * Paged by ID ("before"), not by offset, because the caller drops the rows
	 * the user may not see and then asks for more. The search looks at the
	 * item's title and text, which the caller only ever shows for rows it kept.
	 *
	 * @since 0.2.0
	 * @since 1.2.0 Finds attached records by their source's title, and takes a kind.
	 * @since 2.0.1 Reads the kind and the source from the exact meta keys, and the source of attached records only.
	 *
	 * @param int[]    $account_ids Accounts to include; an empty list returns nothing.
	 * @param int      $item_id     Only this item, or 0 for all.
	 * @param string   $search      Words to find in the item's title or text, or the title of the post it announces; '' for none.
	 * @param string   $kind        Only records of this kind (Records::STANDALONE or Records::ATTACHED); '' for both.
	 * @param int|null $from        Only targets scheduled at or after this Unix time, or null.
	 * @param int|null $to          Only targets scheduled before this Unix time, or null.
	 * @param int      $before      Only targets with a lower ID, or 0 to start from the newest.
	 * @param int      $limit       Maximum rows.
	 * @return list<Target> The targets.
	 */
	public function search( array $account_ids, int $item_id, string $search, string $kind, ?int $from, ?int $to, int $before, int $limit ): array {
		$wpdb = Schema::db();
		if ( array() === $account_ids ) {
			return array();
		}
		$like = '' === $search ? '' : '%' . $wpdb->esc_like( $search ) . '%';
		// A side of the range that is not asked for still needs a real date in the query: MySQL refuses to compare a DATETIME column with ''.
		$start   = (string) Schema::to_datetime( $from ?? 0 );
		$end     = (string) Schema::to_datetime( $to ?? 0 );
		$bounded = array( null === $from ? 0 : 1, null === $to ? 0 : 1 );
		$rows    = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table; the queue must show the latest state.
			$wpdb->prepare(
				// The kind join tells the two kinds apart; the source join, made for attached records only, finds one by the title of the post it announces. Both compare the key and the kind byte for byte as well, because the table's own comparison ignores case and accents and would take a key that merely looks like the plugin's (threat 2).
				'SELECT t.* FROM %i t LEFT JOIN %i p ON p.ID = t.item_id LEFT JOIN %i k ON k.post_id = t.item_id AND k.meta_key = %s AND CAST( k.meta_key AS BINARY ) = %s AND CAST( k.meta_value AS BINARY ) = %s LEFT JOIN %i m ON m.post_id = k.post_id AND m.meta_key = %s AND CAST( m.meta_key AS BINARY ) = %s LEFT JOIN %i s ON s.ID = m.meta_value WHERE t.account_id IN (' . implode( ', ', array_fill( 0, count( $account_ids ), '%d' ) ) . ") AND ( %d = 0 OR t.item_id = %d ) AND ( %s = '' OR p.post_title LIKE %s OR p.post_content LIKE %s OR s.post_title LIKE %s ) AND ( %s = '' OR ( %s = %s AND k.meta_id IS NOT NULL ) OR ( %s = %s AND k.meta_id IS NULL ) ) AND ( %d = 0 OR t.scheduled_at >= %s ) AND ( %d = 0 OR t.scheduled_at < %s ) AND ( %d = 0 OR t.id < %d ) ORDER BY t.id DESC LIMIT %d",
				array_merge( array( Schema::targets(), $wpdb->posts, $wpdb->postmeta, Records::KIND_META, Records::KIND_META, Records::ATTACHED, $wpdb->postmeta, Records::SOURCE_META, Records::SOURCE_META, $wpdb->posts ), $account_ids, array( $item_id, $item_id, $like, $like, $like, $like, $kind, $kind, Records::ATTACHED, $kind, Records::STANDALONE, $bounded[0], $start, $bounded[1], $end, $before, $before, max( 1, $limit ) ) )
			),
			ARRAY_A
		);
		$targets = array();
		foreach ( Schema::rows( $rows ) as $row ) {
			$targets[] = self::hydrate( $row );
		}
		return $targets;
	}

	/**
	 * Counts the targets waiting for approval on the given accounts.
	 *
	 * @since 0.2.0
	 *
	 * @param int[] $account_ids Accounts to count; an empty list counts nothing.
	 * @return int The number of targets.
	 */
	public function count_pending( array $account_ids ): int {
		$wpdb = Schema::db();
		if ( array() === $account_ids ) {
			return 0;
		}
		$count = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table; the menu must show the latest count.
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE state = %s AND account_id IN (' . implode( ', ', array_fill( 0, count( $account_ids ), '%d' ) ) . ')',
				array_merge( array( Schema::targets(), State::PendingApproval->value ), $account_ids )
			)
		);
		return Schema::int( $count );
	}

	/**
	 * Lists targets that have sat in one state since before a given time.
	 *
	 * Finds edits and deletes whose job never reported back, so they can be released.
	 *
	 * @since 0.2.0
	 *
	 * @param State $state  The state.
	 * @param int   $before Unix time; only targets last changed before it.
	 * @param int   $limit  Maximum rows.
	 * @return list<Target> The targets, oldest change first.
	 */
	public function stale( State $state, int $before, int $limit = 50 ): array {
		$wpdb    = Schema::db();
		$rows    = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE state = %s AND updated_at < %s ORDER BY updated_at LIMIT %d', Schema::targets(), $state->value, Schema::to_datetime( $before ), max( 1, $limit ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table; the job must see the latest state.
		$targets = array();
		foreach ( Schema::rows( $rows ) as $row ) {
			$targets[] = self::hydrate( $row );
		}
		return $targets;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param int    $item_id     Item.
	 * @param int    $account_id  Account.
	 * @param int    $author_id   Author.
	 * @param string $author_name Author name.
	 * @return int The new ID, or 0 on a duplicate.
	 */
	public function insert_draft( int $item_id, int $account_id, int $author_id, string $author_name ): int {
		$wpdb  = Schema::db();
		$now   = Schema::to_datetime( time() );
		$added = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (item_id, account_id, author_id, author_name, state, attempts, created_at, updated_at) VALUES (%d, %d, %d, %s, %s, 0, %s, %s)', Schema::targets(), $item_id, $account_id, $author_id, mb_substr( $author_name, 0, 190 ), State::Draft->value, $now, $now ) ?? '' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
		return 1 === $added ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param int                  $target_id The target.
	 * @param State                $expected  The state the caller saw.
	 * @param array<string, mixed> $changes   Column values.
	 * @return bool Whether exactly this row was updated.
	 */
	public function update_if_state( int $target_id, State $expected, array $changes ): bool {
		$wpdb = Schema::db();
		$data = array( 'updated_at' => Schema::to_datetime( time() ) );
		foreach ( $changes as $column => $value ) {
			if ( ! in_array( $column, self::WRITABLE, true ) ) {
				continue;
			}
			if ( $value instanceof State ) {
				$value = $value->value;
			} elseif ( in_array( $column, self::JSON_COLUMNS, true ) ) {
				$value = null === $value ? null : wp_json_encode( $value );
			} elseif ( in_array( $column, self::TIME_COLUMNS, true ) ) {
				$value = Schema::to_datetime( is_int( $value ) ? $value : null );
			}
			$data[ $column ] = $value;
		}

		$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table; the WHERE on state is the atomic claim (section 5).
			Schema::targets(),
			$data,
			array(
				'id'    => $target_id,
				'state' => $expected->value,
			)
		);
		return 1 === $updated;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.2.0
	 *
	 * @param int   $target_id The target.
	 * @param State $expected  The state the caller saw.
	 * @return bool Whether exactly this row was deleted.
	 */
	public function delete_if_state( int $target_id, State $expected ): bool {
		$wpdb    = Schema::db();
		$deleted = $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table; the WHERE on state is the atomic claim (section 5), as for an update.
			Schema::targets(),
			array(
				'id'    => $target_id,
				'state' => $expected->value,
			),
			array( '%d', '%s' )
		);
		return 1 === $deleted;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param callable(): bool $work The work.
	 * @return bool The work's result; false when it threw.
	 */
	public function atomically( callable $work ): bool {
		$wpdb  = Schema::db();
		$outer = 0 === $this->depth;
		if ( $outer ) {
			$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- transaction control.
		}
		++$this->depth;
		try {
			$ok = $work();
		} catch ( \Throwable $e ) {
			$ok = false;
		} finally {
			--$this->depth;
		}
		if ( $outer && $ok ) {
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- transaction control.
		} elseif ( $outer ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- transaction control.
		}
		return $ok;
	}

	/**
	 * Marks a deleted user's targets as orphaned (Example 17); the name snapshot stays.
	 *
	 * @since 0.2.0
	 *
	 * @param int $user_id The deleted user.
	 * @return void
	 */
	public function orphan_author( int $user_id ): void {
		$wpdb = Schema::db();
		$wpdb->update( Schema::targets(), array( 'author_id' => 0 ), array( 'author_id' => $user_id ), array( '%d' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
		$wpdb->update( Schema::targets(), array( 'last_draft_editor_id' => null ), array( 'last_draft_editor_id' => $user_id ), null, array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
	}

	/**
	 * Builds a Target from a row.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, mixed> $row The row.
	 * @return Target The target.
	 */
	private static function hydrate( array $row ): Target {
		return new Target(
			Schema::int( $row['id'] ?? 0 ),
			Schema::int( $row['item_id'] ?? 0 ),
			Schema::int( $row['account_id'] ?? 0 ),
			Schema::int( $row['author_id'] ?? 0 ),
			is_string( $row['author_name'] ?? null ) ? $row['author_name'] : '',
			self::nullable_int( $row['last_draft_editor_id'] ?? null ),
			State::tryFrom( is_string( $row['state'] ?? null ) ? $row['state'] : '' ) ?? State::Draft,
			self::json( $row['override'] ?? null ),
			Schema::to_timestamp( $row['scheduled_at'] ?? null ),
			self::nullable_int( $row['authorized_by'] ?? null ),
			self::nullable_string( $row['authorized_via'] ?? null ),
			self::nullable_string( $row['authorized_hash'] ?? null ),
			Schema::int( $row['attempts'] ?? 0 ),
			self::nullable_string( $row['remote_id'] ?? null ),
			self::nullable_string( $row['remote_url'] ?? null ),
			self::nullable_string( $row['last_error'] ?? null ),
			self::nullable_string( $row['rejection_comment'] ?? null ),
			self::json( $row['remote_state'] ?? null )
		);
	}

	/**
	 * Reads a nullable integer column.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $value Column value.
	 * @return int|null The integer.
	 */
	private static function nullable_int( $value ): ?int {
		return is_numeric( $value ) ? Schema::int( $value ) : null;
	}

	/**
	 * Reads a nullable text column.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $value Column value.
	 * @return string|null The text.
	 */
	private static function nullable_string( $value ): ?string {
		return is_string( $value ) ? $value : null;
	}

	/**
	 * Decodes a nullable JSON column.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $value Column value.
	 * @return array<string, mixed>|null The object, or null.
	 */
	private static function json( $value ): ?array {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$decoded = json_decode( $value, true );
		if ( ! is_array( $decoded ) ) {
			return null;
		}
		$clean = array();
		foreach ( $decoded as $key => $item ) {
			$clean[ (string) $key ] = $item;
		}
		return $clean;
	}
}
