<?php
/**
 * Unit tests for platform text counting.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Unit\Adapters;

use PHPUnit\Framework\TestCase;
use SocialDispatch\Adapters\Capabilities;
use SocialDispatch\Adapters\TextMeter;

/**
 * Protects the text limits of docs/PLATFORM-CAPABILITIES.md: each platform counts differently.
 *
 * @since 0.2.0
 * @covers \SocialDispatch\Adapters\TextMeter
 */
final class TextMeterTest extends TestCase {

	/**
	 * Rule: "characters" are UTF-16 code units, so an emoji outside the basic plane counts as two.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_characters_are_utf16_code_units(): void {
		$this->assertSame( 5, TextMeter::characters( 'héllo' ) );
		$this->assertSame( 2, TextMeter::characters( '😀' ) );
		$this->assertSame( 3, TextMeter::characters( "a\nb" ) );
		$this->assertSame( 0, TextMeter::characters( '' ) );
	}

	/**
	 * Rule: Bluesky counts grapheme clusters, so a family emoji or an accented letter built from two code points is one.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_graphemes_count_what_a_reader_sees(): void {
		$this->assertSame( 1, TextMeter::graphemes( "👨\u{200D}👩\u{200D}👧" ) );
		$this->assertSame( 1, TextMeter::graphemes( "e\u{0301}" ) );
		$this->assertSame( 5, TextMeter::graphemes( 'hello' ) );
		$this->assertSame( 21, TextMeter::bytes( "👨\u{200D}👩\u{200D}👧 ab" ) );
	}

	/**
	 * Rule: Threads counts emoji as their UTF-8 bytes and everything else as one per character.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_threads_counts_emoji_as_bytes(): void {
		$this->assertSame( 5, TextMeter::threads( 'héllo' ) );
		$this->assertSame( 4, TextMeter::threads( '😀' ) );
		$this->assertSame( 6, TextMeter::threads( 'a😀b' ) );
		// A heart with a variation selector: 3 bytes and 3 bytes.
		$this->assertSame( 6, TextMeter::threads( "\u{2764}\u{FE0F}" ) );
	}

	/**
	 * Rule: length() uses the unit a capability row names.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_length_uses_the_named_unit(): void {
		$family = "👨\u{200D}👩\u{200D}👧";
		$this->assertSame( 8, TextMeter::length( $family, Capabilities::UNIT_CHARACTERS ) );
		$this->assertSame( 1, TextMeter::length( $family, Capabilities::UNIT_GRAPHEMES ) );
		$this->assertSame( 18, TextMeter::length( $family, Capabilities::UNIT_THREADS ) );
		$this->assertSame( 8, TextMeter::length( $family, 'unknown' ) );
	}

	/**
	 * Rule: text that is not valid UTF-8 is measured in bytes, the safe upper bound, instead of slipping through as zero.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_invalid_utf8_is_counted_in_bytes(): void {
		$this->assertSame( 3, TextMeter::characters( "a\xFFb" ) );
		$this->assertSame( 3, TextMeter::graphemes( "a\xFFb" ) );
		$this->assertSame( 3, TextMeter::threads( "a\xFFb" ) );
	}
}
