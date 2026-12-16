<?php
/**
 * Unit tests for embed settings.
 *
 * @package SocialDispatch\Tests
 * @since   1.5.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Unit\Adapters;

use PHPUnit\Framework\TestCase;
use SocialDispatch\Adapters\Content;
use SocialDispatch\Adapters\Embed;
use SocialDispatch\Adapters\Media;

/**
 * Protects the embed section of docs/PLATFORM-CAPABILITIES.md (Discord): what is stored for an embed, and the message text sent with one.
 *
 * @since 1.5.0
 * @covers \SocialDispatch\Adapters\Embed
 * @covers \SocialDispatch\Adapters\Content
 */
final class EmbedTest extends TestCase {

	/**
	 * Rule: an override without an embed array has the embed off, so older targets keep their content hash.
	 *
	 * @since 1.5.0
	 *
	 * @return void
	 */
	public function test_no_array_means_no_embed(): void {
		$this->assertNull( Embed::settings( null ) );
		$this->assertNull( Embed::settings( 'on' ) );
		$this->assertNull( Embed::settings( true ) );
		$this->assertSame( array(), Embed::settings( array() ), 'An empty array is an embed with every field following the post.' );
	}

	/**
	 * Rule: only known keys of the right type are kept, in a fixed order, so the same embed always hashes the same.
	 *
	 * @since 1.5.0
	 *
	 * @return void
	 */
	public function test_settings_keep_known_keys_in_a_fixed_order(): void {
		$this->assertSame(
			array(
				'title'       => 'Title',
				'description' => 'Text',
				'color'       => 0x5865F2,
			),
			Embed::settings(
				array(
					'color'       => '#5865f2',
					'url'         => 'https://evil.example/',
					'description' => 'Text',
					'title'       => 'Title',
					'image'       => 99,
				)
			)
		);
		$this->assertSame( array(), Embed::settings( array( 'title' => array( 'x' ) ) ) );
		$this->assertSame( 20000, strlen( Embed::settings( array( 'title' => str_repeat( 'é', 20000 ) ) )['title'] ?? '' ), 'Stored text is cut at 10,000 characters.' );
	}

	/**
	 * Rule: a colour is a number from 0 to 0xFFFFFF or a "#rrggbb" string; anything else means the platform's default.
	 *
	 * @since 1.5.0
	 *
	 * @dataProvider colors
	 *
	 * @param mixed    $given    The stored colour.
	 * @param int|null $expected The colour kept.
	 * @return void
	 */
	public function test_colours( mixed $given, ?int $expected ): void {
		$this->assertSame( $expected, Embed::settings( array( 'color' => $given ) )['color'] ?? null );
	}

	/**
	 * Colours and what is kept.
	 *
	 * @since 1.5.0
	 *
	 * @return array<string, array{mixed, int|null}> Cases.
	 */
	public static function colors(): array {
		return array(
			'number'        => array( 5793266, 5793266 ),
			'zero'          => array( 0, 0 ),
			'white'         => array( 16777215, 16777215 ),
			'too big'       => array( 16777216, null ),
			'negative'      => array( -1, null ),
			'hex'           => array( '#ED4245', 0xED4245 ),
			'hex without #' => array( 'ed4245', 0xED4245 ),
			'short hex'     => array( '#fff', null ),
			'name'          => array( 'red', null ),
			'trailing text' => array( "#ed4245\n", null ),
			'number string' => array( '5793266', null ),
			'float'         => array( 1.5, null ),
			'not set'       => array( null, null ),
		);
	}

	/**
	 * Rule: an embed with no title, description, link or image is empty, and whitespace alone does not count.
	 *
	 * @since 1.5.0
	 *
	 * @return void
	 */
	public function test_empty_embeds(): void {
		$this->assertTrue( ( new Embed() )->is_empty() );
		$this->assertTrue( ( new Embed( '  ', "\n", '', 0x5865F2 ) )->is_empty(), 'A colour alone shows nothing.' );
		$this->assertFalse( ( new Embed( 'Title' ) )->is_empty() );
		$this->assertFalse( ( new Embed( '', 'Text' ) )->is_empty() );
		$this->assertFalse( ( new Embed( '', '', 'https://example.org/' ) )->is_empty() );
		$this->assertFalse( ( new Embed( '', '', '', null, new Media( 1, '/tmp/a.png', 'https://example.org/a.png', 'image/png', 10 ) ) )->is_empty() );
	}

	/**
	 * Rule: when the embed's title opens the post's link, the link is left out of the text so Discord does not draw a second card; otherwise the text is sent as before.
	 *
	 * @since 1.5.0
	 *
	 * @return void
	 */
	public function test_message_text_drops_the_link_the_embed_carries(): void {
		$link = 'https://example.org/post/';
		$this->assertSame( 'Hello', ( new Content( ' Hello ', $link, embed: new Embed( 'Title', '', $link ) ) )->message_text() );
		$this->assertSame( "Hello\n\n" . $link, ( new Content( 'Hello', $link ) )->message_text(), 'Without an embed the link is added.' );
		$this->assertSame( "Hello\n\n" . $link, ( new Content( 'Hello', $link, embed: new Embed( 'Title' ) ) )->message_text(), 'An embed without the link keeps it in the text.' );
		$this->assertSame( '', ( new Content( '', $link, embed: new Embed( 'Title', '', $link ) ) )->message_text() );
	}
}
