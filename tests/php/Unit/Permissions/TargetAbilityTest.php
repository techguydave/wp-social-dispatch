<?php
/**
 * Unit tests for TargetAbility.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Unit\Permissions;

use PHPUnit\Framework\TestCase;
use SocialDispatch\Permissions\TargetAbility;

/**
 * Protects the names of the target-level meta capabilities.
 *
 * @since 0.2.0
 * @covers \SocialDispatch\Permissions\TargetAbility
 */
final class TargetAbilityTest extends TestCase {

	/**
	 * Rule: target capabilities are "socdis_{ability}_target" and map back to the ability.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_capability_names_round_trip(): void {
		$this->assertSame( 'socdis_approve_target', TargetAbility::Approve->capability() );
		$this->assertSame( 'socdis_delete_and_repost_target', TargetAbility::DeleteAndRepost->capability() );
		foreach ( TargetAbility::cases() as $ability ) {
			$this->assertSame( $ability, TargetAbility::from_capability( $ability->capability() ) );
		}
		$this->assertNull( TargetAbility::from_capability( 'socdis_approve' ) );
		$this->assertNull( TargetAbility::from_capability( 'edit_posts' ) );
		$this->assertSame( 'socdis_remove_target', TargetAbility::Remove->capability() );
		$this->assertCount( 13, TargetAbility::cases() );
	}
}
