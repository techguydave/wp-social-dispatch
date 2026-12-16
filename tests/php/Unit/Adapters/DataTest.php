<?php
/**
 * Unit tests for reading values out of a platform's answer.
 *
 * @package SocialDispatch\Tests
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Unit\Adapters;

use PHPUnit\Framework\TestCase;
use SocialDispatch\Adapters\Data;

/**
 * Protects threat 22 of docs/ARCHITECTURE.md, section 10: what a platform answers is read by type, whatever it holds.
 *
 * @since 2.0.0
 * @covers \SocialDispatch\Adapters\Data
 */
final class DataTest extends TestCase {

	/**
	 * Rule (threat 22, finding 9 of the second review): a number is read as an integer whatever its size. Beyond PHP's integers it is the nearest one, never what a cast makes of it.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_an_integer_is_read_whatever_its_size(): void {
		$answer = json_decode( '{"small": 12, "text": "34", "fraction": 5.9, "negative": -7, "largest": 9223372036854775807, "edge": 9223372036854775808, "huge": 99999999999999999999, "tiny": -99999999999999999999, "endless": 1e999, "huge_text": "99999999999999999999", "tiny_text": "-99999999999999999999", "word": "many", "list": [1], "flag": true, "nested": {"n": 3}}', true );
		$this->assertIsArray( $answer );
		$this->assertIsFloat( $answer['huge'], 'JSON has no largest number: PHP reads this one as a float.' );

		$this->assertSame( 12, Data::int( $answer, 'small' ) );
		$this->assertSame( 34, Data::int( $answer, 'text' ) );
		$this->assertSame( 5, Data::int( $answer, 'fraction' ) );
		$this->assertSame( -7, Data::int( $answer, 'negative' ) );
		$this->assertSame( 3, Data::int( $answer, 'nested', 'n' ) );
		$this->assertSame( PHP_INT_MAX, Data::int( $answer, 'largest' ) );
		$this->assertSame( PHP_INT_MAX, Data::int( $answer, 'edge' ) );
		$this->assertSame( PHP_INT_MAX, Data::int( $answer, 'huge' ) );
		$this->assertSame( PHP_INT_MIN, Data::int( $answer, 'tiny' ) );
		$this->assertSame( PHP_INT_MAX, Data::int( $answer, 'endless' ) );
		$this->assertSame( PHP_INT_MAX, Data::int( $answer, 'huge_text' ) );
		$this->assertSame( PHP_INT_MIN, Data::int( $answer, 'tiny_text' ) );
		$this->assertSame( 0, Data::int( array( 'n' => NAN ), 'n' ) );

		$this->assertSame( 0, Data::int( $answer, 'word' ) );
		$this->assertSame( 0, Data::int( $answer, 'list' ) );
		$this->assertSame( 0, Data::int( $answer, 'flag' ) );
		$this->assertSame( 0, Data::int( $answer, 'missing' ) );
		$this->assertSame( 0, Data::int( $answer, 'small', 'deeper' ) );
		$this->assertSame( 0, Data::int( null, 'small' ) );
	}

	/**
	 * Rule (threat 22): text, lists and rows are read by type, and anything else reads as empty.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_other_values_are_read_by_type(): void {
		$answer = array(
			'id'    => '42',
			'count' => 7,
			'ratio' => 1.5,
			'flag'  => true,
			'rows'  => array( array( 'id' => 'a' ), 'stray', array( 'id' => 'b' ) ),
			'data'  => array( 'inner' => array( 'name' => 'Name' ) ),
		);

		$this->assertSame( '42', Data::str( $answer, 'id' ) );
		$this->assertSame( '7', Data::str( $answer, 'count' ) );
		$this->assertSame( '1.5', Data::str( $answer, 'ratio' ) );
		$this->assertSame( 'Name', Data::str( $answer, 'data', 'inner', 'name' ) );
		$this->assertSame( '', Data::str( $answer, 'flag' ) );
		$this->assertSame( '', Data::str( $answer, 'rows' ) );
		$this->assertSame( '', Data::str( $answer, 'data', 'missing', 'name' ) );
		$this->assertSame( '', Data::str( null, 'id' ) );

		$this->assertSame( array( 'name' => 'Name' ), Data::arr( $answer, 'data', 'inner' ) );
		$this->assertSame( array(), Data::arr( $answer, 'id' ) );
		$this->assertSame( array(), Data::arr( null ) );

		$this->assertSame( array( array( 'id' => 'a' ), array( 'id' => 'b' ) ), Data::rows( $answer, 'rows' ), 'What is not a row is left out.' );
		$this->assertSame( array(), Data::rows( $answer, 'id' ) );
	}
}
