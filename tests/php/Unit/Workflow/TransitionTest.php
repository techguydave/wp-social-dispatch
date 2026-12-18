<?php
/**
 * Unit tests for the Transition table.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Unit\Workflow;

use PHPUnit\Framework\TestCase;
use SocialDispatch\Permissions\TargetAbility;
use SocialDispatch\Workflow\State;
use SocialDispatch\Workflow\Transition;

/**
 * Protects ARCHITECTURE.md section 3 by reading its transition table and
 * checking every row's source and target states against Transition.
 *
 * @since 0.2.0
 * @covers \SocialDispatch\Workflow\Transition
 */
final class TransitionTest extends TestCase {

	/**
	 * The document's rows T1 to T20, keyed by number.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array{0: list<string>, 1: string}> Source states and target text.
	 */
	private static function document_rows(): array {
		$doc = file_get_contents( dirname( __DIR__, 4 ) . '/docs/ARCHITECTURE.md' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file, no WordPress in the unit suite.
		preg_match_all( '/^\| (T\d+a?) \| ([^|]+) \| ([^|]+) \|/m', false === $doc ? '' : $doc, $matches, PREG_SET_ORDER );
		$rows = array();
		foreach ( $matches as $match ) {
			preg_match_all( '/`([a-z_]+)`/', $match[2], $from );
			$rows[ $match[1] ] = array( $from[1], trim( $match[3] ) );
		}
		return $rows;
	}

	/**
	 * Section 3: every transition matches its row in the document.
	 *
	 * @since 0.2.0
	 * @since 2.2.0 The document also lists T20, the removal of a draft.
	 *
	 * @return void
	 */
	public function test_matches_the_document(): void {
		$rows = self::document_rows();
		$this->assertCount( 21, $rows, 'T1 to T20 plus T9a.' );

		$seen = array();
		foreach ( Transition::cases() as $transition ) {
			$number = $transition->number();
			$this->assertArrayHasKey( $number, $rows );
			$seen[ $number ] = true;

			$sources = array();
			foreach ( $transition->sources() as $state ) {
				$sources[] = $state->value;
			}
			if ( Transition::Repost === $transition ) {
				$this->assertSame( array( 'deleted' ), $sources );
				$this->assertSame( '`deleting` then `scheduled`', $rows[ $number ][1] );
				$this->assertSame( State::Scheduled, $transition->to() );
				continue;
			}
			$this->assertSame( $rows[ $number ][0], $sources, $number );
			$expected_to = Transition::DeleteAndRepost === $transition ? '`deleting` then `scheduled`' : '`' . $transition->to()->value . '`';
			$this->assertSame( $expected_to, $rows[ $number ][1], $number );
		}
		// T1 and T20 make and remove the row itself, so they are no change of state: Workflow::create() and Workflow::remove().
		$this->assertSame( array( array(), '`draft`' ), $rows['T1'] );
		$this->assertSame( array( array( 'draft' ), '(none)' ), $rows['T20'], 'Since 2.2.0: only a draft is removed.' );
		unset( $rows['T1'], $rows['T20'] );
		$this->assertSame( array_keys( $rows ), array_keys( $seen ) );
	}

	/**
	 * Rule: only user transitions carry an ability; job transitions carry none.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_abilities(): void {
		$this->assertSame( TargetAbility::Submit, Transition::Submit->ability() );
		$this->assertSame( TargetAbility::Send, Transition::Send->ability() );
		$this->assertSame( TargetAbility::Approve, Transition::Approve->ability() );
		$this->assertSame( TargetAbility::Reject, Transition::Reject->ability() );
		$this->assertSame( TargetAbility::Withdraw, Transition::Withdraw->ability() );
		$this->assertSame( TargetAbility::Unschedule, Transition::Unschedule->ability() );
		$this->assertSame( TargetAbility::Reschedule, Transition::Reschedule->ability() );
		$this->assertSame( TargetAbility::Retry, Transition::Retry->ability() );
		$this->assertSame( TargetAbility::EditContent, Transition::Edit->ability() );
		$this->assertSame( TargetAbility::Delete, Transition::Delete->ability() );
		$this->assertSame( TargetAbility::DeleteAndRepost, Transition::DeleteAndRepost->ability() );
		foreach ( array( Transition::Claim, Transition::Revoke, Transition::Publish, Transition::Requeue, Transition::Fail, Transition::EditSynced, Transition::Deleted, Transition::DeleteFailed, Transition::Repost ) as $system ) {
			$this->assertNull( $system->ability(), $system->value );
		}
	}

	/**
	 * Rule: leaves() is true exactly for the source states.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_leaves(): void {
		foreach ( Transition::cases() as $transition ) {
			foreach ( State::cases() as $state ) {
				$this->assertSame( in_array( $state, $transition->sources(), true ), $transition->leaves( $state ) );
			}
		}
		$this->assertTrue( Transition::Withdraw->leaves( State::Failed ) );
		$this->assertFalse( Transition::Withdraw->leaves( State::Sent ) );
	}
}
