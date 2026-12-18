<?php
/**
 * Unit tests for how one account arranges a social post's shared media.
 *
 * @package SocialDispatch\Tests
 * @since   2.3.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Unit\Media;

use PHPUnit\Framework\TestCase;
use SocialDispatch\Media\SharedMedia;

/**
 * Protects the rules of shared media (docs/ARCHITECTURE.md, section 2, "Shared media").
 *
 * @since 2.3.0
 * @covers \SocialDispatch\Media\SharedMedia
 */
final class SharedMediaTest extends TestCase {

	/**
	 * Rule: an account with no choices posts the shared media as it is, so content approved before 2.3.0 keeps its hash.
	 *
	 * @since 2.3.0
	 *
	 * @return void
	 */
	public function test_no_choices_give_the_shared_media(): void {
		$this->assertSame( array( 3, 1, 2 ), SharedMedia::arrange( array( 3, 1, 2 ), array() ) );
		$this->assertSame( array(), SharedMedia::arrange( array(), array( 'text' => 'Hello' ) ) );
	}

	/**
	 * Rule: an account's own media follows the shared media, and a shared attachment it leaves out is not posted (B4).
	 *
	 * @since 2.3.0
	 *
	 * @return void
	 */
	public function test_additions_follow_and_left_out_media_is_dropped(): void {
		$this->assertSame(
			array( 1, 3, 4, 5 ),
			SharedMedia::arrange(
				array( 1, 2, 3 ),
				array(
					'extra_media'  => array( 4, 5, 1 ),
					'hidden_media' => array( 2 ),
				)
			)
		);
	}

	/**
	 * Rule: an attachment the account adds itself is posted even when it also names it as left out; only a shared one can be left out.
	 *
	 * @since 2.3.0
	 *
	 * @return void
	 */
	public function test_only_shared_media_can_be_left_out(): void {
		$this->assertSame(
			array( 1, 4 ),
			SharedMedia::arrange(
				array( 1 ),
				array(
					'extra_media'  => array( 4 ),
					'hidden_media' => array( 4 ),
				)
			)
		);
	}

	/**
	 * Rule: the account's own order arranges all of its media, the shared and its own together (Dave's example: three shared and two for Facebook, five to arrange).
	 *
	 * @since 2.3.0
	 *
	 * @return void
	 */
	public function test_an_order_arranges_shared_and_own_media_together(): void {
		$this->assertSame(
			array( 5, 1, 4, 3, 2 ),
			SharedMedia::arrange(
				array( 1, 2, 3 ),
				array(
					'extra_media' => array( 4, 5 ),
					'media_order' => array( 5, 1, 4, 3, 2 ),
				)
			)
		);
	}

	/**
	 * Rule: shared media added after an account chose its order goes to the end of that account's list, and names the order holds that are no longer posted are passed over.
	 *
	 * @since 2.3.0
	 *
	 * @return void
	 */
	public function test_media_shared_later_goes_to_the_end(): void {
		$this->assertSame(
			array( 2, 1, 6 ),
			SharedMedia::arrange(
				array( 1, 2, 6 ),
				array( 'media_order' => array( 9, 2, 1 ) )
			)
		);
	}

	/**
	 * Rule: anything but positive whole numbers is passed over, each ID counts once, and lists are capped.
	 *
	 * @since 2.3.0
	 *
	 * @return void
	 */
	public function test_ids_read_only_whole_numbers_once(): void {
		$this->assertSame( array( 3, 7, 12 ), SharedMedia::ids( array( 3, '7', '-4', '2.5', 0, -1, 3, null, array( 9 ), 'x', '12' ), 10 ) );
		$this->assertSame( array(), SharedMedia::ids( 'not a list', 10 ) );
		$this->assertSame( array( 1, 2 ), SharedMedia::ids( array( 1, 2, 3 ), 2 ) );
		$this->assertCount( SharedMedia::MAX, SharedMedia::arrange( array(), array( 'extra_media' => range( 1, 30 ) ) ) );
	}

	/**
	 * Rule: an account's complete list from before 2.3.0 becomes choices that lay out to exactly that list, so the migration changes nothing that is posted.
	 *
	 * @since 2.3.0
	 *
	 * @return void
	 */
	public function test_choices_lay_out_to_the_wanted_list(): void {
		$cases = array(
			array( array(), array( 4, 5 ) ),
			array( array( 1 ), array( 4, 5 ) ),
			array( array( 1, 2, 3 ), array( 3, 1 ) ),
			array( array( 1, 2, 3 ), array( 1, 2, 3, 4 ) ),
			array( array( 1, 2 ), array( 4, 2, 1 ) ),
			array( array( 1, 2 ), array() ),
		);
		foreach ( $cases as $case ) {
			list( $shared, $wanted ) = $case;
			$this->assertSame( $wanted, SharedMedia::arrange( $shared, SharedMedia::choices_for( $shared, $wanted ) ) );
		}
	}

	/**
	 * Rule: the choices hold only what is needed, so a list that matches the shared media leaves nothing behind.
	 *
	 * @since 2.3.0
	 *
	 * @return void
	 */
	public function test_choices_hold_only_what_is_needed(): void {
		$this->assertSame( array(), SharedMedia::choices_for( array( 1, 2 ), array( 1, 2 ) ) );
		$this->assertSame( array( 'extra_media' => array( 3 ) ), SharedMedia::choices_for( array( 1, 2 ), array( 1, 2, 3 ) ) );
		$this->assertSame( array( 'hidden_media' => array( 1 ) ), SharedMedia::choices_for( array( 1, 2 ), array( 2 ) ) );
		$this->assertSame( array( 'media_order' => array( 2, 1 ) ), SharedMedia::choices_for( array( 1, 2 ), array( 2, 1 ) ) );
	}
}
