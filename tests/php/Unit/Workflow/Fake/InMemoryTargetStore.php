<?php
/**
 * In-memory TargetStore for Workflow unit tests.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Unit\Workflow\Fake;

use SocialDispatch\Targets\Target;
use SocialDispatch\Workflow\State;
use SocialDispatch\Workflow\TargetStore;

/**
 * Keeps targets in an array, with real conditional updates and rollback.
 *
 * @since 0.2.0
 */
final class InMemoryTargetStore implements TargetStore {

	/**
	 * Stored targets by ID.
	 *
	 * @since 0.2.0
	 * @var array<int, Target>
	 */
	public array $rows = array();

	/**
	 * Columns written by the last successful update, for assertions.
	 *
	 * @since 0.2.0
	 * @var array<string, mixed>
	 */
	public array $last_changes = array();

	/**
	 * When set, update_if_state() and delete_if_state() fail as if another worker won the race.
	 *
	 * @since 0.2.0
	 * @var bool
	 */
	public bool $lose_race = false;

	/**
	 * Next ID to hand out.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private int $next_id = 1;

	/**
	 * Stores a target as given.
	 *
	 * @since 0.2.0
	 *
	 * @param Target $target The target.
	 * @return void
	 */
	public function put( Target $target ): void {
		$this->rows[ $target->id ] = $target;
		$this->next_id             = max( $this->next_id, $target->id + 1 );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param int $target_id The target.
	 * @return Target|null The target.
	 */
	public function find( int $target_id ): ?Target {
		return $this->rows[ $target_id ] ?? null;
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
		foreach ( $this->rows as $row ) {
			if ( $row->item_id === $item_id && $row->account_id === $account_id ) {
				return 0;
			}
		}
		$id                = $this->next_id++;
		$this->rows[ $id ] = new Target( $id, $item_id, $account_id, $author_id, $author_name, null, State::Draft, null, null, null, null, null );
		return $id;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param int                  $target_id Target.
	 * @param State                $expected  Expected state.
	 * @param array<string, mixed> $changes   Changes.
	 * @return bool Whether it was updated.
	 */
	public function update_if_state( int $target_id, State $expected, array $changes ): bool {
		$row = $this->rows[ $target_id ] ?? null;
		if ( $this->lose_race || null === $row || $row->state !== $expected ) {
			return false;
		}
		$values = get_object_vars( $row );
		foreach ( $changes as $column => $value ) {
			if ( array_key_exists( $column, $values ) ) {
				$values[ $column ] = $value;
			}
		}
		// The constructor still type-checks every column at run time.
		$this->rows[ $target_id ] = ( new \ReflectionClass( Target::class ) )->newInstanceArgs( array_values( $values ) );
		$this->last_changes       = $changes;
		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.2.0
	 *
	 * @param int   $target_id Target.
	 * @param State $expected  Expected state.
	 * @return bool Whether it was deleted.
	 */
	public function delete_if_state( int $target_id, State $expected ): bool {
		$row = $this->rows[ $target_id ] ?? null;
		if ( $this->lose_race || null === $row || $row->state !== $expected ) {
			return false;
		}
		unset( $this->rows[ $target_id ] );
		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param callable(): bool $work The work.
	 * @return bool The result.
	 */
	public function atomically( callable $work ): bool {
		$saved = $this->rows;
		try {
			$ok = $work();
		} catch ( \Throwable $e ) {
			$ok = false;
		}
		if ( ! $ok ) {
			$this->rows = $saved;
		}
		return $ok;
	}
}
