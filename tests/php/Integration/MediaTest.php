<?php
/**
 * Integration tests for image conversion, cropping and the media collection.
 *
 * @package SocialDispatch\Tests
 * @since   1.4.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration;

use SocialDispatch\Adapters\Capabilities;
use SocialDispatch\Adapters\Content;
use SocialDispatch\Adapters\ContentBuilder;
use SocialDispatch\Adapters\Media;
use SocialDispatch\Adapters\Validator;
use SocialDispatch\Media\Collection;
use SocialDispatch\Media\ImageEdit;
use SocialDispatch\Media\Preparer;
use SocialDispatch\Targets\EffectiveContent;
use SocialDispatch\Targets\OverrideInput;
use SocialDispatch\Targets\Target;
use SocialDispatch\Workflow\State;
use WP_Taxonomy;

/**
 * Protects Phase 12 (docs/ARCHITECTURE.md, "Media edits"): an edit is part of the approved content, the prepared file is what is sent, and only readable attachments join the collection.
 *
 * @since 1.4.0
 * @covers \SocialDispatch\Media\Preparer
 * @covers \SocialDispatch\Media\FlatteningGd
 * @covers \SocialDispatch\Media\Collection
 * @covers \SocialDispatch\Rest\MediaController
 * @covers \SocialDispatch\Targets\EffectiveContent
 * @covers \SocialDispatch\Targets\OverrideInput
 * @covers \SocialDispatch\Adapters\ContentBuilder
 * @covers \SocialDispatch\Adapters\Validator
 */
final class MediaTest extends IntegrationTestCase {

	/**
	 * Files written by a test, removed afterwards.
	 *
	 * @since 1.4.0
	 * @var list<string>
	 */
	private array $files = array();

	/**
	 * Removes the files a test wrote, prepared ones included.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function tear_down(): void {
		foreach ( $this->files as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test cleanup.
			}
		}
		$dir = Preparer::dir();
		if ( null !== $dir ) {
			foreach ( (array) glob( $dir['path'] . '/*' ) as $file ) {
				if ( is_string( $file ) && 'index.php' !== basename( $file ) ) {
					unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test cleanup.
				}
			}
		}
		parent::tear_down();
	}

	/**
	 * Uploads a PNG whose left half is transparent and right half red.
	 *
	 * @since 1.4.0
	 *
	 * @param positive-int $width  Width in pixels.
	 * @param positive-int $height Height in pixels.
	 * @param int          $owner  Post the attachment belongs to.
	 * @return int The attachment ID.
	 */
	private function png( int $width, int $height, int $owner = 0 ): int {
		$image = imagecreatetruecolor( $width, $height );
		$this->assertInstanceOf( \GdImage::class, $image );
		imagesavealpha( $image, true );
		imagealphablending( $image, false );
		imagefill( $image, 0, 0, (int) imagecolorallocatealpha( $image, 0, 0, 0, 127 ) );
		imagefilledrectangle( $image, intdiv( $width, 2 ), 0, $width - 1, $height - 1, (int) imagecolorallocate( $image, 255, 0, 0 ) );
		$file = get_temp_dir() . 'socdis-test-' . wp_generate_password( 8, false ) . '.png';
		imagepng( $image, $file );
		$this->files[] = $file;
		$id            = self::factory()->attachment->create_upload_object( $file, $owner );
		$this->assertIsInt( $id );
		$path = get_attached_file( $id );
		$this->assertIsString( $path );
		$this->files[] = $path;
		return $id;
	}

	/**
	 * Uploads a JPEG of random pixels, which compresses badly.
	 *
	 * @since 1.4.0
	 *
	 * @param positive-int $width  Width in pixels.
	 * @param positive-int $height Height in pixels.
	 * @return int The attachment ID.
	 */
	private function noisy_jpeg( int $width, int $height ): int {
		$image = imagecreatetruecolor( $width, $height );
		$this->assertInstanceOf( \GdImage::class, $image );
		mt_srand( 12 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand -- the same picture every run.
		for ( $x = 0; $x < $width; $x += 2 ) {
			for ( $y = 0; $y < $height; $y += 2 ) {
				imagefilledrectangle( $image, $x, $y, $x + 1, $y + 1, mt_rand( 0, 0xFFFFFF ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand -- test picture.
			}
		}
		$file = get_temp_dir() . 'socdis-test-' . wp_generate_password( 8, false ) . '.jpg';
		imagejpeg( $image, $file, 100 );
		$this->files[] = $file;
		$id            = self::factory()->attachment->create_upload_object( $file );
		$this->assertIsInt( $id );
		$path = get_attached_file( $id );
		$this->assertIsString( $path );
		$this->files[] = $path;
		return $id;
	}

	/**
	 * The attachment's own file as the builder reads it.
	 *
	 * @since 1.4.0
	 *
	 * @param int $id Attachment ID.
	 * @return Media The file.
	 */
	private static function media( int $id ): Media {
		$path = (string) get_attached_file( $id );
		$size = wp_getimagesize( $path );
		return new Media( $id, $path, (string) wp_get_attachment_url( $id ), (string) get_post_mime_type( $id ), (int) filesize( $path ), (int) ( $size[0] ?? 0 ), (int) ( $size[1] ?? 0 ), 'Alt text' );
	}

	/**
	 * A target of a post, with an override.
	 *
	 * @since 1.4.0
	 *
	 * @param int                       $item_id  The post.
	 * @param array<string, mixed>|null $override The override.
	 * @return Target The target, not stored.
	 */
	private static function target( int $item_id, ?array $override ): Target {
		return new Target( 1, $item_id, 1, 1, 'Author', null, State::Draft, $override, null, null, null, null );
	}

	/**
	 * Rule: converting to JPEG flattens transparency onto white, crops by shares of the image and keeps the attachment's ID and alternative text.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function test_convert_and_crop_writes_a_jpeg_in_the_plugin_folder(): void {
		$id   = $this->png( 400, 200 );
		$edit = ImageEdit::from(
			array(
				'type' => 'image/jpeg',
				'crop' => array( 0.25, 0, 0.5, 1 ),
			)
		);
		$this->assertNotNull( $edit );
		$result = ( new Preparer() )->prepare( self::media( $id ), $edit, null );

		$this->assertInstanceOf( Media::class, $result );
		$this->assertSame( $id, $result->id );
		$this->assertSame( 'Alt text', $result->alt );
		$this->assertSame( 'image/jpeg', $result->mime );
		$this->assertSame( array( 200, 200 ), array( $result->width, $result->height ) );
		$dir = Preparer::dir();
		$this->assertNotNull( $dir );
		$this->assertSame( $dir['path'], dirname( $result->path ) );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}\.jpg$/', basename( $result->path ) );
		$this->assertFileExists( $dir['path'] . '/index.php', 'The folder cannot be listed.' );

		$image = imagecreatefromjpeg( $result->path );
		$this->assertInstanceOf( \GdImage::class, $image );
		$left  = imagecolorsforindex( $image, (int) imagecolorat( $image, 5, 100 ) );
		$right = imagecolorsforindex( $image, (int) imagecolorat( $image, 195, 100 ) );
		$this->assertGreaterThan( 240, min( $left['red'], $left['green'], $left['blue'] ), 'Transparent areas become white.' );
		$this->assertGreaterThan( 230, $right['red'] );
		$this->assertLessThan( 30, $right['green'] );

		$again = ( new Preparer() )->prepare( self::media( $id ), $edit, null );
		$this->assertInstanceOf( Media::class, $again );
		$this->assertSame( $result->path, $again->path, 'The same edit reuses the prepared file.' );
	}

	/**
	 * Rule: "make smaller" brings a file under the platform's limit; without the platform's rules it does nothing.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function test_fit_makes_a_file_small_enough(): void {
		$id    = $this->noisy_jpeg( 1200, 1200 );
		$limit = 150000;
		$this->assertGreaterThan( $limit, self::media( $id )->bytes );
		$edit = ImageEdit::from( array( 'fit' => true ) );
		$this->assertNotNull( $edit );

		$fitted = ( new Preparer() )->prepare( self::media( $id ), $edit, new Capabilities( text_limit: 100, image_bytes: $limit ) );
		$this->assertInstanceOf( Media::class, $fitted );
		$this->assertLessThanOrEqual( $limit, $fitted->bytes );
		$this->assertSame( $fitted->bytes, filesize( $fitted->path ) );
		$this->assertSame( 'image/jpeg', $fitted->mime );
	}

	/**
	 * Rule: a file that is not an image is passed through untouched.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function test_a_video_is_not_prepared(): void {
		$video = new Media( 7, '/nowhere/clip.mp4', 'https://example.org/clip.mp4', 'video/mp4', 10 );
		$edit  = ImageEdit::from( array( 'type' => 'image/jpeg' ) );
		$this->assertNotNull( $edit );
		$this->assertSame( $video, ( new Preparer() )->prepare( $video, $edit, null ) );
	}

	/**
	 * Rule: the builder sends the prepared file, so the platform's type rule is met; without an edit the original goes and the rule complains.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function test_the_builder_sends_the_prepared_image(): void {
		$post = self::factory()->post->create( array( 'post_content' => 'Hello' ) );
		$id   = $this->png( 300, 300, $post );
		set_post_thumbnail( $post, $id );
		$caps    = new Capabilities( text_limit: 100, max_media: 1, image_types: array( 'image/jpeg' ), image_bytes: 8000000 );
		$builder = new ContentBuilder( new EffectiveContent(), new Preparer() );

		$plain = $builder->build( self::target( $post, null ), $caps );
		$this->assertSame( 'image/png', $plain->media[0]->mime );
		$this->assertNotSame( array(), Validator::problems( $plain, $caps, $plain->text ) );

		$edited = $builder->build( self::target( $post, array( 'edits' => array( (string) $id => array( 'type' => 'image/jpeg' ) ) ) ), $caps );
		$this->assertSame( 'image/jpeg', $edited->media[0]->mime );
		$this->assertSame( $id, $edited->media[0]->id );
		$this->assertSame( array(), Validator::problems( $edited, $caps, $edited->text ) );
	}

	/**
	 * Rule: an image outside the platform's shapes is flagged with the range it takes; one inside is not.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function test_an_image_of_the_wrong_shape_is_flagged(): void {
		$caps = new Capabilities( text_limit: 100, max_media: 1, image_types: array( 'image/jpeg' ), image_bytes: 8000000, image_ratio_min: 0.8, image_ratio_max: 1.91 );
		$wide = new Content( 'Hi', media: array( new Media( 1, '/x/wide.jpg', 'https://example.org/wide.jpg', 'image/jpeg', 100, 2400, 900 ) ) );
		$tall = new Content( 'Hi', media: array( new Media( 1, '/x/tall.jpg', 'https://example.org/tall.jpg', 'image/jpeg', 100, 1080, 1350 ) ) );

		$problems = Validator::problems( $wide, $caps, 'Hi' );
		$this->assertCount( 1, $problems );
		$this->assertStringContainsString( 'crop it to between 4:5 and', $problems[0] );
		$this->assertSame( array(), Validator::problems( $tall, $caps, 'Hi' ) );
	}

	/**
	 * Rule: a target without edits keeps the hash it had before 1.4.0; adding or changing a crop changes it, so it needs approval again.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function test_edits_are_part_of_the_approved_content(): void {
		$post = self::factory()->post->create( array( 'post_content' => 'Hello' ) );
		$id   = $this->png( 100, 100, $post );
		set_post_thumbnail( $post, $id );
		$effective = new EffectiveContent();

		$plain = $effective->resolve( self::target( $post, null ) );
		$this->assertArrayNotHasKey( 'edits', $plain );
		$this->assertSame( hash( 'sha256', (string) wp_json_encode( $plain ) ), $effective->hash( self::target( $post, null ) ), 'Without edits the resolved content, and so the hash, is as before.' );

		$crop_a = $effective->hash( self::target( $post, array( 'edits' => array( $id => array( 'crop' => array( 0, 0, 0.5, 1 ) ) ) ) ) );
		$crop_b = $effective->hash( self::target( $post, array( 'edits' => array( $id => array( 'crop' => array( 0.5, 0, 0.5, 1 ) ) ) ) ) );
		$this->assertNotSame( $effective->hash( self::target( $post, null ) ), $crop_a );
		$this->assertNotSame( $crop_a, $crop_b );

		$stale = $effective->hash( self::target( $post, array( 'edits' => array( $id + 1000 => array( 'type' => 'image/jpeg' ) ) ) ) );
		$this->assertSame( $effective->hash( self::target( $post, null ) ), $stale, 'An edit of an image the target does not post changes nothing.' );
	}

	/**
	 * Rule: only edits of image attachments are stored, in their checked shape.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function test_override_input_keeps_only_edits_of_images(): void {
		$image = $this->png( 50, 50 );
		$doc   = self::factory()->attachment->create( array( 'post_mime_type' => 'application/pdf' ) );
		$post  = self::factory()->post->create();

		$clean = OverrideInput::sanitize(
			array(
				'edits' => array(
					$image => array(
						'type'  => 'image/jpeg',
						'extra' => 'x',
					),
					$doc   => array( 'type' => 'image/jpeg' ),
					$post  => array( 'type' => 'image/jpeg' ),
					'abc'  => array( 'type' => 'image/jpeg' ),
				),
			)
		);
		$this->assertSame( array( 'edits' => array( (string) $image => array( 'type' => 'image/jpeg' ) ) ), $clean );
	}

	/**
	 * Rule: the collection routes need the plugin's use right and `upload_files`; only attachments the user can read join it.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function test_the_collection_takes_only_readable_attachments(): void {
		$account     = $this->account();
		$author      = self::factory()->user->create( array( 'role' => 'author' ) );
		$contributor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$this->grant( $account, 'user', (string) $author, 'create' );
		$this->grant( $account, 'user', (string) $contributor, 'create' );
		$outsider = self::factory()->user->create( array( 'role' => 'editor' ) );

		$mine    = $this->png( 20, 20 );
		$private = self::factory()->post->create( array( 'post_status' => 'private' ) );
		$hidden  = $this->png( 20, 20, $private );
		$post    = self::factory()->post->create();

		$this->assertSame( 403, $this->rest( $contributor, 'GET', '/media/collection' )->get_status(), 'No upload_files.' );
		$this->assertSame( 403, $this->rest( $outsider, 'GET', '/media/collection' )->get_status(), 'No use of the plugin.' );
		$this->assertSame( 401, $this->rest( 0, 'POST', '/media/collection', array( 'ids' => array( $mine ) ) )->get_status() );

		$added = $this->rest( $author, 'POST', '/media/collection', array( 'ids' => array( $mine, $hidden, $post, 999999 ) ) );
		$this->assertSame( 200, $added->get_status() );
		$this->assertSame( array( $mine ), self::body( $added )['added'] ?? null );

		$listed = $this->rest( $author, 'GET', '/media/collection' );
		$this->assertSame( array( $mine ), self::body( $listed )['ids'] ?? null );
		$this->assertTrue( has_term( Collection::TERM, Collection::TAXONOMY, $mine ) );
		$this->assertFalse( has_term( Collection::TERM, Collection::TAXONOMY, $hidden ) );
	}

	/**
	 * Threat 21 and rule (Phase 12): the collection is a private label on attachments. It has no page on the site, cannot be asked for in an address outside the admin and is not in WordPress's REST API; whoever may upload can file an image in it, and only settings managers can rename or remove its term.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_the_collection_is_private_and_its_term_belongs_to_settings_managers(): void {
		$taxonomy = get_taxonomy( Collection::TAXONOMY );
		$this->assertInstanceOf( WP_Taxonomy::class, $taxonomy );
		$this->assertSame( array( 'attachment' ), $taxonomy->object_type );
		$this->assertFalse( $taxonomy->public );
		$this->assertFalse( $taxonomy->publicly_queryable );
		$this->assertFalse( $taxonomy->query_var, 'Registered outside the admin, as on the front end, the collection has no query variable.' );
		$this->assertFalse( $taxonomy->rewrite );
		$this->assertFalse( $taxonomy->show_ui );
		$this->assertFalse( $taxonomy->show_in_rest );

		$collection = new Collection();
		$this->assertCount( 1, $collection->add( array( $this->png( 20, 20 ) ) ) );
		$term = term_exists( Collection::TERM, Collection::TAXONOMY );
		$this->assertIsArray( $term );
		$term_id = absint( $term['term_id'] );

		$manager     = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$author      = self::factory()->user->create( array( 'role' => 'author' ) );
		$contributor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		foreach ( array( 'edit_term', 'delete_term' ) as $change ) {
			$this->assertTrue( user_can( $manager, $change, $term_id ), $change );
			$this->assertFalse( user_can( $author, $change, $term_id ), $change );
		}
		$this->assertTrue( user_can( $author, 'assign_term', $term_id ) );
		$this->assertFalse( user_can( $contributor, 'assign_term', $term_id ), 'A contributor may not upload files.' );
	}

	/**
	 * Rule (Phase 12): the collection's filter is drawn on the Media Library list alone, and marks the choice in use.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_the_collection_filter_is_drawn_on_the_media_library_only(): void {
		$collection = new Collection();

		ob_start();
		$collection->filter_control( 'post' );
		$collection->filter_control( null );
		$this->assertSame( '', ob_get_clean() );

		ob_start();
		$collection->filter_control( 'attachment' );
		$plain = (string) ob_get_clean();
		$this->assertStringContainsString( '<select name="socdis_collection"', $plain );
		$this->assertStringContainsString( '<option value="' . Collection::TERM . '" >', $plain );

		set_query_var( 'socdis_collection', Collection::TERM );
		ob_start();
		$collection->filter_control( 'attachment' );
		$this->assertStringContainsString( '<option value="' . Collection::TERM . '" selected>', (string) ob_get_clean() );
	}
}
