<?php
/**
 * Unit tests for the State enum.
 *
 * @package SocialDispatch\Tests
 * @since   0.1.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Unit\Workflow;

use PHPUnit\Framework\TestCase;
use SocialDispatch\Workflow\State;

/**
 * Protects the state names and the state properties other code relies on.
 *
 * @since 0.1.0
 * @covers \SocialDispatch\Workflow\State
 */
final class StateTest extends TestCase {

	/**
	 * Stored state names never change: they are persisted in the targets table.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function test_state_values_match_the_architecture_doc(): void {
		$this->assertSame(
			array( 'draft', 'pending_approval', 'approved', 'scheduled', 'sending', 'sent', 'failed', 'syncing_edit', 'deleting', 'deleted', 'delete_failed' ),
			array_map( static fn ( State $s ): string => $s->value, State::cases() )
		);
	}

	/**
	 * Provides every state with its expected properties.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, array{State, bool, bool, bool}> State, in flight, live post, authorised.
	 */
	public static function state_properties(): array {
		return array(
			'draft'            => array( State::Draft, false, false, false ),
			'pending_approval' => array( State::PendingApproval, false, false, false ),
			'approved'         => array( State::Approved, false, false, true ),
			'scheduled'        => array( State::Scheduled, false, false, true ),
			'sending'          => array( State::Sending, true, false, true ),
			'sent'             => array( State::Sent, false, true, false ),
			'failed'           => array( State::Failed, false, false, true ),
			'syncing_edit'     => array( State::SyncingEdit, true, true, false ),
			'deleting'         => array( State::Deleting, true, true, false ),
			'deleted'          => array( State::Deleted, false, false, false ),
			'delete_failed'    => array( State::DeleteFailed, false, true, false ),
		);
	}

	/**
	 * Jobs own in-flight states; live-post states trigger the trash warning;
	 * authorised states carry an approval or direct send.
	 *
	 * @since 0.1.0
	 * @dataProvider state_properties
	 *
	 * @param State $state      The state under test.
	 * @param bool  $in_flight  Expected is_in_flight().
	 * @param bool  $live_post  Expected has_live_post().
	 * @param bool  $authorised Expected is_authorised().
	 * @return void
	 */
	public function test_state_properties( State $state, bool $in_flight, bool $live_post, bool $authorised ): void {
		$this->assertSame( $in_flight, $state->is_in_flight(), 'is_in_flight' );
		$this->assertSame( $live_post, $state->has_live_post(), 'has_live_post' );
		$this->assertSame( $authorised, $state->is_authorised(), 'is_authorised' );
	}
}
