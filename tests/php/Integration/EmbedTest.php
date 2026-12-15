<?php
/**
 * Integration tests for embeds: storage, approval and building.
 *
 * @package SocialDispatch\Tests
 * @since   1.5.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration;

use SocialDispatch\Adapters\Capabilities;
use SocialDispatch\Adapters\Content;
use SocialDispatch\Adapters\ContentBuilder;
use SocialDispatch\Adapters\Embed;
use SocialDispatch\Adapters\Validator;
use SocialDispatch\Targets\EffectiveContent;
use SocialDispatch\Targets\OverrideInput;
use SocialDispatch\Targets\Target;
use SocialDispatch\Workflow\State;

/**
 * Protects Phase 13 (docs/ARCHITECTURE.md, "Embeds"): the embed is part of the approved content, its fields follow the post until changed, and it is checked against the platform's limits.
 *
 * @since 1.5.0
 * @covers \SocialDispatch\Targets\EffectiveContent
 * @covers \SocialDispatch\Targets\OverrideInput
 * @covers \SocialDispatch\Adapters\ContentBuilder
 * @covers \SocialDispatch\Adapters\Validator
 * @covers \SocialDispatch\Adapters\Embed
 */
final class EmbedTest extends IntegrationTestCase {

	/**
	 * A target of a post, with an override.
	 *
	 * @since 1.5.0
	 *
	 * @param int                       $item_id  The post.
	 * @param array<string, mixed>|null $override The override.
	 * @return Target The target, not stored.
	 */
	private static function target( int $item_id, ?array $override ): Target {
		return new Target( 1, $item_id, 1, 1, 'Author', null, State::Draft, $override, null, null, null, null );
	}

	/**
	 * A published post with a title and an excerpt.
	 *
	 * @since 1.5.0
	 *
	 * @return int The post ID.
	 */
	private static function post(): int {
		return self::factory()->post->create(
			array(
				'post_title'   => 'Spring sale',
				'post_content' => 'Everything is cheaper this week.',
				'post_excerpt' => 'Twenty percent off.',
				'post_status'  => 'publish',
			)
		);
	}

	/**
	 * Rule: a target without an embed keeps the hash it had before 1.5.0; turning the embed on, or changing any of its fields, changes the hash, so it needs approval again.
	 *
	 * @since 1.5.0
	 *
	 * @return void
	 */
	public function test_the_embed_is_part_of_the_approved_content(): void {
		$post      = self::post();
		$effective = new EffectiveContent();

		$plain = $effective->resolve( self::target( $post, null ) );
		$this->assertArrayNotHasKey( 'embed', $plain );
		$this->assertSame( hash( 'sha256', (string) wp_json_encode( $plain ) ), $effective->hash( self::target( $post, null ) ), 'Without an embed the resolved content, and so the hash, is as before.' );
		$this->assertSame( $effective->hash( self::target( $post, null ) ), $effective->hash( self::target( $post, array( 'embed' => 'yes' ) ) ), 'Something that is not an embed changes nothing.' );

		$on     = $effective->hash( self::target( $post, array( 'embed' => array() ) ) );
		$titled = $effective->hash( self::target( $post, array( 'embed' => array( 'title' => 'New' ) ) ) );
		$red    = $effective->hash( self::target( $post, array( 'embed' => array( 'color' => 0xED4245 ) ) ) );
		$this->assertNotSame( $effective->hash( self::target( $post, null ) ), $on );
		$this->assertNotSame( $on, $titled );
		$this->assertNotSame( $on, $red );
		$this->assertSame( $red, $effective->hash( self::target( $post, array( 'embed' => array( 'color' => '#ed4245' ) ) ) ), 'The same colour written two ways is the same content.' );
	}

	/**
	 * Rule: stored embed text is cleaned like any other text field: one line for the title, tags removed from both.
	 *
	 * @since 1.5.0
	 *
	 * @return void
	 */
	public function test_override_input_cleans_the_embed(): void {
		$clean = OverrideInput::sanitize(
			array(
				'embed' => array(
					'title'       => "<b>Big</b>\nnews",
					'description' => "Line one\n<script>alert(1)</script>Line two",
					'color'       => '#57F287',
					'url'         => 'https://evil.example/',
				),
			)
		);
		$this->assertSame(
			array(
				'embed' => array(
					'title'       => 'Big news',
					'description' => "Line one\nLine two",
					'color'       => 0x57F287,
				),
			),
			$clean
		);
		$this->assertSame( array( 'embed' => array() ), OverrideInput::sanitize( array( 'embed' => array( 'color' => 'red' ) ) ) );
		$this->assertArrayNotHasKey( 'embed', OverrideInput::sanitize( array( 'embed' => 'on' ) ), 'Only an object turns the embed on.' );
	}

	/**
	 * Rule: an embed follows the post (title, excerpt, link, first image) until a field is changed for the account; the link is left out of the text it would repeat.
	 *
	 * @since 1.5.0
	 *
	 * @return void
	 */
	public function test_the_embed_follows_the_post_until_changed(): void {
		$post    = self::post();
		$builder = new ContentBuilder( new EffectiveContent() );

		$this->assertNull( $builder->build( self::target( $post, null ) )->embed, 'The embed is off unless turned on.' );

		$content = $builder->build( self::target( $post, array( 'embed' => array() ) ) );
		$this->assertNotNull( $content->embed );
		$this->assertSame( 'Spring sale', $content->embed->title );
		$this->assertSame( 'Twenty percent off.', $content->embed->description );
		$this->assertSame( get_permalink( $post ), $content->embed->url );
		$this->assertNull( $content->embed->color );
		$this->assertNull( $content->embed->image );
		$this->assertSame( $content->text, $content->message_text(), 'The embed carries the link, so the text does not repeat it.' );

		$changed = $builder->build(
			self::target(
				$post,
				array(
					'embed' => array(
						'title'       => 'Sale!',
						'description' => '',
						'color'       => 0x5865F2,
					),
				)
			)
		)->embed;
		$this->assertNotNull( $changed );
		$this->assertSame( 'Sale!', $changed->title );
		$this->assertSame( '', $changed->description, 'An emptied field stays empty: it does not fall back to the excerpt.' );
		$this->assertSame( 0x5865F2, $changed->color );
	}

	/**
	 * Rule: an embed of a draft carries no title or excerpt of its own (threat 20), and a standalone record has empty fields to fill in.
	 *
	 * @since 1.5.0
	 *
	 * @return void
	 */
	public function test_unpublished_posts_give_no_embed_defaults(): void {
		$draft = self::factory()->post->create(
			array(
				'post_title'   => 'Secret plans',
				'post_excerpt' => 'Do not share.',
				'post_status'  => 'draft',
			)
		);
		$this->assertSame(
			array(
				'title'       => '',
				'description' => '',
			),
			ContentBuilder::link_card( (string) get_permalink( $draft ) )
		);
		$this->assertSame(
			array(
				'title'       => '',
				'description' => '',
			),
			ContentBuilder::link_card( 'https://example.org/elsewhere/' )
		);
	}

	/**
	 * Rule: an embed is checked against the platform: one that cannot take embeds, an empty card and text over Discord's limits are reported; whitespace at the ends is not counted.
	 *
	 * @since 1.5.0
	 *
	 * @return void
	 */
	public function test_embeds_are_checked_against_the_platform(): void {
		$caps  = new Capabilities( text_limit: 2000, embeds: true );
		$plain = new Capabilities( text_limit: 2000 );
		$check = static fn ( Embed $embed, Capabilities $with ): array => Validator::problems( new Content( 'Hi', embed: $embed ), $with, 'Hi' );

		$this->assertSame( array(), $check( new Embed( 'Title' ), $caps ) );
		$this->assertSame( array( 'This platform cannot send an embed.' ), $check( new Embed( 'Title' ), $plain ) );
		$this->assertSame( array( 'The embed is empty: give it a title, a description, a link or an image.' ), $check( new Embed( ' ', '', '', 0xFFFFFF ), $caps ) );
		$this->assertSame( array(), $check( new Embed( '  ' . str_repeat( 'a', Embed::TITLE_LIMIT ) . "\n", str_repeat( 'b', Embed::DESCRIPTION_LIMIT ) ), $caps ) );
		$this->assertSame(
			array(
				'The embed title is too long: 257 of 256 characters.',
				'The embed description is too long: 4097 of 4096 characters.',
			),
			$check( new Embed( str_repeat( 'a', 257 ), str_repeat( 'b', 4097 ) ), $caps )
		);
	}
}
