<?php
/**
 * Unit tests for an account's own event settings.
 *
 * @package SocialDispatch\Tests
 * @since   1.6.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Unit\Events;

use PHPUnit\Framework\TestCase;
use SocialDispatch\Adapters\TextMeter;
use SocialDispatch\Events\EventContent;

/**
 * Protects what a target may store about an event and how a description is fitted to a platform.
 *
 * @since 1.6.0
 * @covers \SocialDispatch\Events\EventContent
 */
final class EventContentTest extends TestCase {

	/**
	 * Rule: only a description and a short list of route numbers are kept; a route may be pasted as its address, and anything else is dropped.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_settings_keep_a_description_and_route_numbers_only(): void {
		$this->assertSame( array( 'routes' => array() ), EventContent::settings( null ) );
		$this->assertSame( array( 'routes' => array() ), EventContent::settings( 'x' ) );
		$this->assertSame(
			array(
				'routes'      => array( 12, 34, 56, 78 ),
				'description' => 'Bring lights.',
			),
			EventContent::settings(
				array(
					'description' => 'Bring lights.',
					'routes'      => array( 12, '34', 'https://ridewithgps.com/routes/56', 'https://ridewithgps.com/routes/78?privacy_code=abc', 12, -1, 0, '1.5', 'abc', array( 9 ), null, '9999999999999999999', 'https://ridewithgps.com/trips/90' ),
					'start'       => 5,
					'location'    => 'Elsewhere',
				)
			)
		);
		$this->assertSame( array( 'routes' => array() ), EventContent::settings( array( 'description' => array( 'x' ) ) ) );
		$this->assertCount( EventContent::MAX_ROUTES, EventContent::settings( array( 'routes' => range( 1, 40 ) ) )['routes'] );
	}

	/**
	 * Rule: a description that fits is left alone; a longer one is cut at a word with an ellipsis, leaving room for the link and the blank line before it.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function test_a_description_is_fitted_to_the_limit_with_its_link(): void {
		$link = 'https://example.org/e/';
		$this->assertSame( 'Short.', EventContent::fit( '  Short. ', 100, $link ) );
		$this->assertSame( str_repeat( 'a', 500 ), EventContent::fit( str_repeat( 'a', 500 ), 0, $link ), 'A platform without a limit takes it whole.' );

		$text = trim( str_repeat( 'word ', 60 ) );
		$cut  = EventContent::fit( $text, 100, $link );
		$this->assertStringEndsWith( 'word…', $cut );
		$this->assertLessThanOrEqual( 100, TextMeter::characters( $cut . "\n\n" . $link ) );
		$this->assertGreaterThan( 60, TextMeter::characters( $cut ) );

		$this->assertSame( 100, TextMeter::characters( EventContent::fit( str_repeat( 'a', 300 ), 100, '' ) ), 'Text without spaces is cut at the limit.' );
		$this->assertSame( '', EventContent::fit( $text, 40, $link ), 'When the link leaves no useful room, the link stands alone.' );
		$this->assertLessThanOrEqual( 50, TextMeter::characters( EventContent::fit( str_repeat( '😀', 80 ), 50, '' ) ), 'Counted as the platforms count, so an emoji cannot push it over.' );
	}
}
