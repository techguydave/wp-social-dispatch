<?php
/**
 * Security tests for what a link card and an embed tell about the post a link points at.
 *
 * @package SocialDispatch\Tests
 * @since   2.0.1
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Security;

use SocialDispatch\Adapters\ContentBuilder;
use SocialDispatch\Plugin;
use SocialDispatch\Tests\Integration\IntegrationTestCase;
use SocialDispatch\Tests\Integration\SendJobTest;

/**
 * Protects threat 20 of docs/ARCHITECTURE.md, section 10, for link cards and embeds (section 2, "Embeds").
 *
 * A link card and an embed describe a link to this site with the linked
 * post's title and first words. The link is the author's to set, and
 * WordPress resolves `?p=123` to any post of any type. Before 2.0.1 the only
 * tests were "published" and "no password", which also hold for content no
 * visitor can open: a reusable block, a form entry, a coupon, somebody
 * else's social post. Anyone who could set a link on an account that takes
 * embeds could read those through the card.
 *
 * @since 2.0.1
 * @group security
 * @covers \SocialDispatch\Adapters\ContentBuilder
 * @covers \SocialDispatch\Rest\TargetPresenter
 */
final class LinkCardTest extends IntegrationTestCase {

	/**
	 * What a card says when it has nothing to say.
	 *
	 * @since 2.0.1
	 * @var array{title: string, description: string}
	 */
	private const NOTHING = array(
		'title'       => '',
		'description' => '',
	);

	/**
	 * The account the tests share to; its platform takes embeds.
	 *
	 * @since 2.0.1
	 * @var int
	 */
	private int $account = 0;

	/**
	 * An author who holds Create on the account.
	 *
	 * @since 2.0.1
	 * @var int
	 */
	private int $author = 0;

	/**
	 * Sets up an account on a platform that takes embeds, and an author who may share there.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		add_filter( 'socdis_register_adapters', array( SendJobTest::class, 'with_mock' ) );
		Plugin::instance()->registry()->flush();
		$this->account = $this->account();
		$this->author  = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->grant( $this->account, 'user', (string) $this->author, 'create' );
		register_post_type( 'socdis_test_vault', array( 'public' => false ) );
	}

	/**
	 * Removes the test's post type and turns the mock platform off again.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function tear_down(): void {
		unregister_post_type( 'socdis_test_vault' );
		remove_filter( 'socdis_register_adapters', array( SendJobTest::class, 'with_mock' ) );
		Plugin::instance()->registry()->flush();
		parent::tear_down();
	}

	/**
	 * Makes a published post of a type no visitor can open.
	 *
	 * @since 2.0.1
	 *
	 * @param string $type The post type.
	 * @return int The post ID.
	 */
	private static function hidden( string $type ): int {
		return self::factory()->post->create(
			array(
				'post_type'    => $type,
				'post_status'  => 'publish',
				'post_title'   => 'Coupon SPRING50',
				'post_content' => 'Half price for members who ask before Friday.',
				'post_excerpt' => '',
			)
		);
	}

	/**
	 * Post types whose published posts no visitor can open.
	 *
	 * @since 2.0.1
	 *
	 * @return array<string, array{string}> One post type per case.
	 */
	public static function hidden_types(): array {
		return array(
			'a reusable block'          => array( 'wp_block' ),
			'a type that is not public' => array( 'socdis_test_vault' ),
			'another social post'       => array( 'socdis_social_post' ),
		);
	}

	/**
	 * Rule: a link describes itself only when it points at a post any visitor can open (threat 20).
	 *
	 * @since 2.0.1
	 * @dataProvider hidden_types
	 *
	 * @param string $type A post type that is not public.
	 * @return void
	 */
	public function test_a_post_no_visitor_can_open_describes_nothing( string $type ): void {
		$hidden = self::hidden( $type );

		$this->assertSame( self::NOTHING, ContentBuilder::link_card( home_url( '/?p=' . $hidden ) ) );
		$this->assertSame( self::NOTHING, ContentBuilder::link_card( home_url( '/?post_type=' . $type . '&p=' . $hidden ) ) );
	}

	/**
	 * Rule: a published post of a public type still describes itself, and so does the post a target shares, whatever its type: its author already sees it.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_a_public_post_and_the_shared_post_describe_themselves(): void {
		$public = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'Spring sale',
				'post_excerpt' => 'Twenty percent off.',
			)
		);
		$this->assertSame(
			array(
				'title'       => 'Spring sale',
				'description' => 'Twenty percent off.',
			),
			ContentBuilder::link_card( (string) get_permalink( $public ) )
		);

		$hidden = self::hidden( 'socdis_test_vault' );
		$this->assertSame(
			array(
				'title'       => 'Coupon SPRING50',
				'description' => 'Half price for members who ask before Friday.',
			),
			ContentBuilder::link_card( home_url( '/?p=' . $hidden ), $hidden ),
			'The post a target shares describes itself.'
		);
		$this->assertSame( self::NOTHING, ContentBuilder::link_card( home_url( '/?p=' . $hidden ), $public ), 'Only the shared post is let through, not whatever the link names.' );

		$draft = self::factory()->post->create(
			array(
				'post_type'   => 'socdis_test_vault',
				'post_status' => 'draft',
				'post_title'  => 'Not ready',
			)
		);
		$this->assertSame( self::NOTHING, ContentBuilder::link_card( home_url( '/?p=' . $draft ), $draft ), 'A shared post that is not published stays silent, as before.' );
	}

	/**
	 * Rule: an author who points a share's link at a post they cannot open learns nothing from the API, and nothing of it is sent (threat 20).
	 *
	 * @since 2.0.1
	 * @dataProvider hidden_types
	 *
	 * @param string $type A post type that is not public.
	 * @return void
	 */
	public function test_an_author_cannot_read_a_hidden_post_through_a_link( string $type ): void {
		$hidden = self::hidden( $type );
		$item   = self::body( $this->rest( $this->author, 'POST', '/items', array( 'text' => 'My own words' ) ) );
		$this->assertIsInt( $item['id'] ?? null );
		$rows = self::rows( self::body( $this->rest( $this->author, 'POST', '/items/' . $item['id'] . '/targets', array( 'account_id' => $this->account ) ) )['targets'] ?? null );
		$this->assertIsInt( $rows[0]['id'] ?? null );

		$saved   = self::body(
			$this->rest(
				$this->author,
				'POST',
				'/targets/' . $rows[0]['id'],
				array(
					'override' => array(
						'link'  => home_url( '/?p=' . $hidden ),
						'embed' => array(),
					),
				)
			)
		);
		$content = $saved['content'] ?? null;
		$this->assertIsArray( $content );
		$this->assertSame( home_url( '/?p=' . $hidden ), $content['link'] ?? null, 'The link itself is the author\'s to set.' );
		$this->assertSame( self::NOTHING, $saved['embed_defaults'] ?? null );
		$this->assertStringNotContainsString( 'SPRING50', (string) wp_json_encode( $saved ) );
		$this->assertStringNotContainsString( 'Half price', (string) wp_json_encode( $saved ) );

		$target = Plugin::instance()->targets()->find( $rows[0]['id'] );
		$this->assertNotNull( $target );
		$content = Plugin::instance()->content_builder()->build( $target );
		$this->assertSame( '', $content->link_title );
		$this->assertSame( '', $content->link_description );
		$this->assertNotNull( $content->embed );
		$this->assertSame( '', $content->embed->title );
		$this->assertSame( '', $content->embed->description );
	}
}
