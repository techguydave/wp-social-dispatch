<?php
/**
 * Unit tests for the stored shape of an image conversion or crop.
 *
 * @package SocialDispatch\Tests
 * @since   1.4.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Unit\Media;

use PHPUnit\Framework\TestCase;
use SocialDispatch\Media\ImageEdit;

/**
 * Protects the rule that only a well-formed edit is stored and hashed (docs/ARCHITECTURE.md, "Media edits").
 *
 * @since 1.4.0
 * @covers \SocialDispatch\Media\ImageEdit
 */
final class ImageEditTest extends TestCase {

	/**
	 * Rule: an edit keeps only the fields it uses, in a fixed shape.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function test_a_full_edit_keeps_its_fields(): void {
		$edit = ImageEdit::from(
			array(
				'type' => 'image/jpeg',
				'fit'  => true,
				'crop' => array( 0.25, 0, 0.5, 1 ),
			)
		);
		$this->assertNotNull( $edit );
		$this->assertSame(
			array(
				'type' => 'image/jpeg',
				'fit'  => true,
				'crop' => array( 0.25, 0.0, 0.5, 1.0 ),
			),
			$edit->to_array()
		);
	}

	/**
	 * Rule: unknown types, a `fit` that is not exactly true and malformed crops are dropped; with nothing left there is no edit.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function test_bad_fields_are_dropped(): void {
		$this->assertNull( ImageEdit::from( 'image/jpeg' ) );
		$this->assertNull( ImageEdit::from( array() ) );
		$this->assertNull( ImageEdit::from( array( 'type' => 'image/gif' ) ) );
		$this->assertNull( ImageEdit::from( array( 'fit' => 'yes' ) ) );
		$this->assertNull( ImageEdit::from( array( 'crop' => array( 0, 0, 0.5 ) ) ) );
		$this->assertNull( ImageEdit::from( array( 'crop' => array( '0', 0, 0.5, 0.5 ) ) ) );

		$edit = ImageEdit::from(
			array(
				'type' => 'image/png',
				'fit'  => 1,
				'crop' => array( 0, 0, 2, 1 ),
			)
		);
		$this->assertNotNull( $edit );
		$this->assertSame( array( 'type' => 'image/png' ), $edit->to_array() );
	}

	/**
	 * Rule: a crop must stay inside the image and keep at least 5% of each side.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function test_crops_outside_the_image_or_too_small_are_refused(): void {
		$this->assertNull( ImageEdit::from( array( 'crop' => array( -0.1, 0, 0.5, 0.5 ) ) ) );
		$this->assertNull( ImageEdit::from( array( 'crop' => array( 0, -0.1, 0.5, 0.5 ) ) ) );
		$this->assertNull( ImageEdit::from( array( 'crop' => array( 0.6, 0, 0.5, 0.5 ) ) ) );
		$this->assertNull( ImageEdit::from( array( 'crop' => array( 0, 0.6, 0.5, 0.5 ) ) ) );
		$this->assertNull( ImageEdit::from( array( 'crop' => array( 0, 0, 0.04, 0.5 ) ) ) );
		$this->assertNull( ImageEdit::from( array( 'crop' => array( 0, 0, 0.5, 0.04 ) ) ) );
		$this->assertNotNull( ImageEdit::from( array( 'crop' => array( 0, 0, 0.05, 0.05 ) ) ) );
	}

	/**
	 * Rule: a crop that keeps the whole image is no change, and values are rounded so tiny differences do not change the hash.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function test_a_whole_image_crop_is_no_crop_and_values_are_rounded(): void {
		$this->assertNull( ImageEdit::from( array( 'crop' => array( 0, 0, 1, 1 ) ) ) );

		$edit = ImageEdit::from( array( 'crop' => array( 0.123456, 0.2, 0.876544, 0.5 ) ) );
		$this->assertNotNull( $edit );
		$this->assertSame( array( 0.1235, 0.2, 0.8765, 0.5 ), $edit->crop );

		// Rounding can carry a side just past the edge; it is clamped back inside.
		$edge = ImageEdit::from( array( 'crop' => array( 0.50004, 0, 0.50004, 1 ) ) );
		$this->assertNotNull( $edge );
		$this->assertSame( array( 0.5, 0.0, 0.5, 1.0 ), $edge->crop );
	}
}
