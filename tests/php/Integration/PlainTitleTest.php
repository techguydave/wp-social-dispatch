<?php
/**
 * Tests for the title of a shared post as it goes to a platform.
 *
 * @package SocialDispatch\Tests
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration;

use SocialDispatch\Adapters\ContentBuilder;
use SocialDispatch\Rest\TargetPresenter;
use SocialDispatch\Targets\EffectiveContent;
use SocialDispatch\Targets\Target;
use SocialDispatch\Workflow\State;

/**
 * Protects the rule that a platform gets a post's title as plain text, the way its author typed it, and never the HTML entities WordPress makes of it for a web page.
 *
 * @since 2.0.0
 * @covers \SocialDispatch\Targets\EffectiveContent
 * @covers \SocialDispatch\Adapters\ContentBuilder
 * @covers \SocialDispatch\Rest\TargetPresenter
 */
final class PlainTitleTest extends IntegrationTestCase {

	/**
	 * A published post.
	 *
	 * @since 2.0.0
	 *
	 * @param string $title   Its title, as stored.
	 * @param string $content Its content, as stored.
	 * @return int The post ID.
	 */
	private static function post( string $title, string $content = 'See you there.' ): int {
		return self::factory()->post->create(
			array(
				'post_title'   => wp_slash( $title ),
				'post_content' => wp_slash( $content ),
				'post_excerpt' => '',
				'post_status'  => 'publish',
			)
		);
	}

	/**
	 * Rule: a dash, an apostrophe and quotes in a title reach the platform as typed, not as the entities WordPress shows them with (Dave's report 2026-12-15: "Cool Event - Rad Edition" arrived as "Cool Event &#8211; Rad Edition").
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_a_title_is_sent_as_its_author_typed_it(): void {
		$post = self::post( 'Cool Event - Rad Edition: Dave\'s "big" one' );
		$this->assertStringContainsString( '&#8211;', get_the_title( $post ), 'WordPress itself turns the dash into an entity for a web page.' );

		$resolved = ( new EffectiveContent() )->resolve( new Target( 1, $post, 1, 1, 'Author', null, State::Draft, null, null, null, null, null ) );
		$this->assertSame( 'Cool Event - Rad Edition: Dave\'s "big" one', $resolved['text'] );
	}

	/**
	 * Rule: an entity stored in a title becomes its character, and tags are dropped; a tag typed as text stays text.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_entities_and_tags_in_a_stored_title_become_plain_text(): void {
		$post = get_post( self::post( 'Tom &amp; Jerry <em>live</em> &lt;b&gt; &#8211; 5&nbsp;pm' ) );
		$this->assertInstanceOf( \WP_Post::class, $post );
		$this->assertSame( "Tom & Jerry live <b> – 5\u{00A0}pm", EffectiveContent::plain_title( $post ) );
		$this->assertSame( '', EffectiveContent::plain( '  <p> </p> ' ) );
	}

	/**
	 * Rule: the title and description that a link card or an embed takes from the shared post are plain text too, and so is the title the screens list a post by.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_a_link_card_and_the_list_show_the_same_plain_title(): void {
		$post = self::post( 'Night ride - Dave\'s route', 'Tom &amp; Jerry\'s cafe stop.' );
		$link = get_permalink( $post );
		$this->assertIsString( $link );

		$card = ContentBuilder::link_card( $link );
		$this->assertSame( 'Night ride - Dave\'s route', $card['title'] );
		$this->assertSame( 'Tom & Jerry\'s cafe stop.', $card['description'] );
		$this->assertSame( 'Night ride - Dave\'s route', TargetPresenter::item_title( $post ) );
	}
}
