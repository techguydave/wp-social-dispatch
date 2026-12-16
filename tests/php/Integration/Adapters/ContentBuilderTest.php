<?php
/**
 * Integration tests for content resolution.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Adapters;

use SocialDispatch\Adapters\Content;
use SocialDispatch\Adapters\ContentBuilder;
use SocialDispatch\Plugin;
use SocialDispatch\Targets\EffectiveContent;
use SocialDispatch\Tests\Integration\IntegrationTestCase;
use SocialDispatch\Tests\Integration\SendJobTest;
use SocialDispatch\Workflow\Transition;

/**
 * Protects threat 16: media comes from the Media Library by ID, and its type is read from the file, not its name.
 *
 * @since 0.2.0
 * @covers \SocialDispatch\Adapters\ContentBuilder
 * @covers \SocialDispatch\Adapters\Content
 * @covers \SocialDispatch\Adapters\Media
 */
final class ContentBuilderTest extends IntegrationTestCase {

	/**
	 * A 1×1 PNG.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

	/**
	 * Adds a file to the Media Library.
	 *
	 * @since 0.2.0
	 *
	 * @param string $name  File name.
	 * @phpstan-param non-empty-string $name
	 * @param string $bytes File content.
	 * @param string $mime  The MIME type the attachment claims.
	 * @return int The attachment ID.
	 */
	private function attachment( string $name, string $bytes, string $mime ): int {
		$upload = wp_upload_bits( $name, null, $bytes );
		$this->assertFalse( $upload['error'] );
		$id = wp_insert_attachment(
			array(
				'post_mime_type' => $mime,
				'post_title'     => $name,
				'post_status'    => 'inherit',
			),
			$upload['file']
		);
		$this->assertIsInt( $id );
		return $id;
	}

	/**
	 * Builds the content of a target on a post, with an override.
	 *
	 * @since 0.2.0
	 *
	 * @param int                  $post     The item.
	 * @param array<string, mixed> $override The target's override.
	 * @return Content The content.
	 */
	private function build( int $post, array $override ): Content {
		$account = $this->account();
		$author  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$created = Plugin::instance()->workflow()->create( $post, $account, $author, 'Admin' );
		$this->assertNotNull( $created->target );
		return ( new ContentBuilder( new EffectiveContent() ) )->build( $created->target->with_override( $override ) );
	}

	/**
	 * Rule: a shared post is announced with its title, as plain text, and link, and a link to one of the site's own published posts carries a title and description for a link card.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_shared_post_has_a_link_and_card_text(): void {
		$post    = self::factory()->post->create(
			array(
				'post_title'   => 'Big <em>news</em>',
				'post_content' => 'The <strong>body</strong> of the post. [gallery]',
				'post_excerpt' => '',
				'post_status'  => 'publish',
			)
		);
		$content = $this->build( $post, array() );

		$this->assertSame( 'Big news', $content->text, 'The title goes out as plain text, without the tags and entities a web page would show it with (since 2.0.0).' );
		$this->assertSame( get_permalink( $post ), $content->link );
		$this->assertSame( 'Big news', $content->link_title );
		$this->assertSame( 'The body of the post.', $content->link_description );
		$this->assertSame( 'en-US', $content->locale );
		$this->assertStringEndsWith( "\n\n" . $content->link, $content->text_with_link() );
		$this->assertSame( array(), $content->media );

		$same = new Content( 'Read ' . $content->link . ' now', $content->link );
		$this->assertSame( 'Read ' . $content->link . ' now', $same->text_with_link(), 'A link already in the text is not repeated.' );
		$this->assertSame( 'https://example.org/', ( new Content( '  ', 'https://example.org/' ) )->text_with_link() );
	}

	/**
	 * Rule: a draft or password-protected post is not described in a link card (threat 20: unpublished content stays private).
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_unpublished_posts_are_not_described(): void {
		$post    = self::factory()->post->create(
			array(
				'post_title'    => 'Secret plans',
				'post_content'  => 'Do not share.',
				'post_status'   => 'publish',
				'post_password' => 'hunter2',
			)
		);
		$content = $this->build( $post, array() );
		$this->assertSame( '', $content->link_title );
		$this->assertSame( '', $content->link_description );
	}

	/**
	 * Rule: media is described from the file itself; a file whose content does not match its name is not passed off as an image, and a missing file is reported.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_media_is_described_from_the_file(): void {
		$png  = $this->attachment( 'pixel.png', (string) base64_decode( self::PNG, true ), 'image/png' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- a test image.
		$fake = $this->attachment( 'script.png', '<?php echo 1;', 'image/png' );
		$gone = $this->attachment( 'gone.png', (string) base64_decode( self::PNG, true ), 'image/png' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- a test image.
		wp_delete_file( (string) get_attached_file( $gone ) );
		$post = self::factory()->post->create();

		$content = $this->build(
			$post,
			array(
				'text'  => 'With media',
				'media' => array( $png, $fake, $gone, $post, 999999 ),
				'alt'   => array( (string) $png => 'One pixel' ),
			)
		);

		$this->assertCount( 2, $content->media );
		$this->assertSame( array( $gone, $post, 999999 ), $content->missing );
		$this->assertSame( 'image/png', $content->media[0]->mime );
		$this->assertTrue( $content->media[0]->is_image() );
		$this->assertSame( 'One pixel', $content->media[0]->alt );
		$this->assertSame( 'pixel.png', $content->media[0]->filename() );
		$this->assertGreaterThan( 0, $content->media[0]->bytes );
		$this->assertSame( wp_get_attachment_url( $png ), $content->media[0]->url );
		$this->assertFalse( $content->media[1]->is_image(), 'PHP code named .png is not an image.' );
		$this->assertFalse( $content->media[1]->is_video() );
		$this->assertCount( 1, $content->images() );
		$this->assertCount( 0, $content->videos() );
	}

	/**
	 * Rule: a target with missing media cannot be submitted or sent.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_missing_media_blocks_sending(): void {
		add_filter( 'socdis_register_adapters', array( SendJobTest::class, 'with_mock' ) );
		Plugin::instance()->registry()->flush();
		$account  = $this->account();
		$author   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$post     = self::factory()->post->create( array( 'post_author' => $author ) );
		$gone     = $this->attachment( 'gone.png', (string) base64_decode( self::PNG, true ), 'image/png' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- a test image.
		$workflow = Plugin::instance()->workflow();
		$created  = $workflow->create( $post, $account, $author, 'Admin' );
		$this->assertNotNull( $created->target );
		$this->assertTrue( $workflow->edit_content( $created->target->id, $author, array( 'media' => array( $gone ) ) )->is_ok() );
		wp_delete_file( (string) get_attached_file( $gone ) );

		$refused = $workflow->apply( $created->target->id, Transition::Send, $author );
		remove_filter( 'socdis_register_adapters', array( SendJobTest::class, 'with_mock' ) );
		Plugin::instance()->registry()->flush();

		$this->assertSame( 'content_invalid', $refused->reason );
		$this->assertStringContainsString( 'no longer in the Media Library', (string) $refused->detail );
	}
}
