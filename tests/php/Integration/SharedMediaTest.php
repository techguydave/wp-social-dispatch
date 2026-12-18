<?php
/**
 * Integration tests for a social post's shared media and each account's arrangement of it.
 *
 * @package SocialDispatch\Tests
 * @since   2.3.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration;

use SocialDispatch\Adapters\Data;
use SocialDispatch\Database\Migrations\ArrangeMedia;
use SocialDispatch\Media\SharedMedia;
use SocialDispatch\Plugin;
use SocialDispatch\PostTypes\Records;
use SocialDispatch\Targets\EffectiveContent;
use SocialDispatch\Targets\Target;
use SocialDispatch\Targets\TargetRepository;
use SocialDispatch\Workflow\State;

/**
 * Protects backlog B4 (docs/ARCHITECTURE.md, section 2, "Shared media"): every
 * account posts the shared media unless it arranges it, a change to the
 * shared media is a change of content, and older lists are moved over
 * without changing what anything posts.
 *
 * @since 2.3.0
 * @covers \SocialDispatch\Media\SharedMedia
 * @covers \SocialDispatch\Database\Migrations\ArrangeMedia
 * @covers \SocialDispatch\Rest\ItemsController
 * @covers \SocialDispatch\Rest\TargetsController
 * @covers \SocialDispatch\Targets\EffectiveContent
 * @covers \SocialDispatch\Targets\OverrideInput
 */
final class SharedMediaTest extends IntegrationTestCase {

	/**
	 * The author, who holds Create and may browse the Media Library.
	 *
	 * @since 2.3.0
	 * @var int
	 */
	private int $author;

	/**
	 * The first account.
	 *
	 * @since 2.3.0
	 * @var int
	 */
	private int $first;

	/**
	 * The second account.
	 *
	 * @since 2.3.0
	 * @var int
	 */
	private int $second;

	/**
	 * Files written by a test, removed afterwards.
	 *
	 * @since 2.3.0
	 * @var list<string>
	 */
	private array $files = array();

	/**
	 * Connects two accounts on the mock platform and lets the author share to both.
	 *
	 * @since 2.3.0
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		// The mock platform, which can change a live post.
		add_filter( 'socdis_register_adapters', array( SendJobTest::class, 'with_mock' ) );
		Plugin::instance()->registry()->flush();
		$this->first  = $this->account( 'page-1' );
		$this->second = $this->account( 'page-2' );
		$this->author = self::factory()->user->create( array( 'role' => 'author' ) );
		// Manage lets the author change a live post too.
		$this->grant( $this->first, 'user', (string) $this->author, 'create', 'manage' );
		$this->grant( $this->second, 'user', (string) $this->author, 'create' );
	}

	/**
	 * Removes the files a test wrote and turns the mock platform off again.
	 *
	 * @since 2.3.0
	 *
	 * @return void
	 */
	public function tear_down(): void {
		foreach ( $this->files as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test cleanup.
			}
		}
		remove_filter( 'socdis_register_adapters', array( SendJobTest::class, 'with_mock' ) );
		Plugin::instance()->registry()->flush();
		parent::tear_down();
	}

	/**
	 * Adds a small PNG to the Media Library, with a real file, as a platform needs one.
	 *
	 * @since 2.3.0
	 *
	 * @return int The attachment ID.
	 */
	private function image(): int {
		$picture = imagecreatetruecolor( 8, 8 );
		$this->assertInstanceOf( \GdImage::class, $picture );
		$file = get_temp_dir() . 'socdis-shared-' . wp_generate_password( 8, false ) . '.png';
		imagepng( $picture, $file );
		$this->files[] = $file;
		$id            = self::factory()->attachment->create_upload_object( $file );
		$this->assertIsInt( $id );
		$this->files[] = (string) get_attached_file( $id );
		return $id;
	}

	/**
	 * Writes a social post shared to both accounts, as drafts.
	 *
	 * @since 2.3.0
	 *
	 * @return array{0: int, 1: int, 2: int} The post and the two targets.
	 */
	private function social_post(): array {
		$item = Data::int( self::body( $this->rest( $this->author, 'POST', '/items', array( 'text' => 'Fresh bread' ) ) ), 'id' );
		$this->rest( $this->author, 'POST', '/items/' . $item . '/targets', array( 'account_id' => $this->first ) );
		$body = self::body( $this->rest( $this->author, 'POST', '/items/' . $item . '/targets', array( 'account_id' => $this->second ) ) );
		$ids  = array_column( self::rows( $body['targets'] ?? null ), 'id', 'account_id' );
		$this->assertCount( 2, $ids );
		return array( $item, Data::int( $ids, (string) $this->first ), Data::int( $ids, (string) $this->second ) );
	}

	/**
	 * Reads a target as it is stored now.
	 *
	 * @since 2.3.0
	 *
	 * @param int $id The target.
	 * @return Target The target.
	 */
	private function target( int $id ): Target {
		$target = Plugin::instance()->targets()->find( $id );
		$this->assertNotNull( $target );
		return $target;
	}

	/**
	 * What a target posts.
	 *
	 * @since 2.3.0
	 *
	 * @param int $id The target.
	 * @return list<int> The attachment IDs, in order.
	 */
	private function posted( int $id ): array {
		return ( new EffectiveContent() )->resolve( $this->target( $id ) )['media'];
	}

	/**
	 * Rule: the shared media goes to every account in its order, and storing it answers with the content each account had just before, like a change of the text (threat 6).
	 *
	 * @since 2.3.0
	 *
	 * @return void
	 */
	public function test_shared_media_goes_to_every_account(): void {
		list( $item, $one, $two ) = $this->social_post();
		$a                        = $this->image();
		$b                        = $this->image();
		$before                   = self::body( $this->rest( $this->author, 'GET', '/targets/' . $one ) )['content_hash'] ?? null;

		$response = $this->rest( $this->author, 'POST', '/items/' . $item, array( 'media' => array( $b, $a, $b, 0 ) ) );

		$this->assertSame( 200, $response->get_status() );
		$body = self::body( $response );
		$this->assertSame( array( $b, $a ), $body['media'] ?? null );
		$this->assertSame( array( $b, $a ), array_column( self::rows( $body['media_preview'] ?? null ), 'id' ) );
		$this->assertSame( 'Fresh bread', $body['text'] ?? null, 'Media alone leaves the text as it was.' );
		$this->assertEquals(
			(object) array(
				$one => $before,
				$two => $before,
			),
			$body['previous_content_hashes'] ?? null
		);
		$this->assertSame( array( $b, $a ), $this->posted( $one ) );
		$this->assertSame( array( $b, $a ), $this->posted( $two ) );
		$this->assertNotSame( $before, self::body( $this->rest( $this->author, 'GET', '/targets/' . $one ) )['content_hash'] ?? null );

		$this->rest( $this->author, 'POST', '/items/' . $item, array( 'media' => array() ) );
		$this->assertSame( array(), SharedMedia::of( $item ), 'An empty list is a choice: no shared media, not the featured image again.' );
		$this->assertSame( 400, $this->rest( $this->author, 'POST', '/items/' . $item, array() )->get_status() );
	}

	/**
	 * Rule (B4, Dave's example): one account adds media of its own, leaves a shared image out and orders all of it; the other account keeps the shared media as it is.
	 *
	 * @since 2.3.0
	 *
	 * @return void
	 */
	public function test_one_account_arranges_its_media(): void {
		list( $item, $one, $two )  = $this->social_post();
		list( $a, $b, $c, $d, $e ) = array( $this->image(), $this->image(), $this->image(), $this->image(), $this->image() );
		$this->rest( $this->author, 'POST', '/items/' . $item, array( 'media' => array( $a, $b, $c ) ) );

		$response = $this->rest(
			$this->author,
			'POST',
			'/targets/' . $one,
			array(
				'override' => array(
					'extra_media'  => array( $d, $e ),
					'hidden_media' => array( $b ),
					'media_order'  => array( $e, $a, $d, $c ),
				),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $e, $a, $d, $c ), $this->posted( $one ) );
		$this->assertSame( array( $a, $b, $c ), $this->posted( $two ) );
		$previews = array_column( self::rows( self::body( $response )['media_preview'] ?? null ), 'id' );
		$this->assertContains( $b, $previews, 'The image left out is still described, so the screen can offer to put it back.' );

		$f = $this->image();
		$this->rest( $this->author, 'POST', '/items/' . $item, array( 'media' => array( $a, $b, $c, $f ) ) );
		$this->assertSame( array( $e, $a, $d, $c, $f ), $this->posted( $one ), 'A shared image added later goes to the end of the account\'s own order.' );
	}

	/**
	 * Rule: a live post keeps how it arranged the shared media; only its text, link, embed and event details change.
	 *
	 * @since 2.3.0
	 *
	 * @return void
	 */
	public function test_a_live_post_keeps_its_arrangement(): void {
		list( $item, $one ) = $this->social_post();
		list( $a, $b )      = array( $this->image(), $this->image() );
		$this->rest( $this->author, 'POST', '/items/' . $item, array( 'media' => array( $a ) ) );
		$this->rest( $this->author, 'POST', '/targets/' . $one, array( 'override' => array( 'extra_media' => array( $b ) ) ) );
		$this->assertTrue(
			Plugin::instance()->targets()->update_if_state(
				$one,
				State::Draft,
				array(
					'state'     => State::Sent,
					'remote_id' => 'live-1',
				)
			)
		);

		$response = $this->rest(
			$this->author,
			'POST',
			'/targets/' . $one,
			array(
				'override'     => array(
					'text'         => 'Changed',
					'hidden_media' => array( $a ),
				),
				'content_hash' => self::body( $this->rest( $this->author, 'GET', '/targets/' . $one ) )['content_hash'] ?? '',
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$override = $this->target( $one )->override ?? array();
		$this->assertSame( 'Changed', $override['text'] ?? null );
		$this->assertSame( array( $b ), $override['extra_media'] ?? null );
		$this->assertArrayNotHasKey( 'hidden_media', $override );
	}

	/**
	 * Rule (migration 4): a social post whose accounts each had a list of their own gets the images they all post as its shared media, and every open account keeps posting exactly what it did; a live one keeps its list.
	 *
	 * @since 2.3.0
	 *
	 * @return void
	 */
	public function test_older_lists_move_over_without_changing_what_is_posted(): void {
		list( $item, $one, $two ) = $this->social_post();
		list( $a, $b, $c, $d )    = array( $this->image(), $this->image(), $this->image(), $this->image() );
		$repository               = new TargetRepository();
		$this->assertTrue( $repository->update_if_state( $one, State::Draft, array( 'override' => array( 'media' => array( $a, $b, $c ) ) ) ) );
		$this->assertTrue(
			$repository->update_if_state(
				$two,
				State::Draft,
				array(
					'state'    => State::PendingApproval,
					'override' => array(
						'text'  => 'Own words',
						'media' => array( $c, $d, $a ),
					),
				)
			)
		);
		$hashes = array(
			$one => ( new EffectiveContent() )->hash( $this->target( $one ) ),
			$two => ( new EffectiveContent() )->hash( $this->target( $two ) ),
		);

		$this->assertTrue( ArrangeMedia::convert( $repository, $item ) );

		$this->assertSame( array( $a, $c ), SharedMedia::of( $item ) );
		$this->assertSame(
			array(
				'extra_media' => array( $b ),
				'media_order' => array( $a, $b, $c ),
			),
			$this->target( $one )->override
		);
		$this->assertSame(
			array(
				'text'        => 'Own words',
				'extra_media' => array( $d ),
				'media_order' => array( $c, $d, $a ),
			),
			$this->target( $two )->override
		);
		foreach ( $hashes as $id => $hash ) {
			$this->assertSame( $hash, ( new EffectiveContent() )->hash( $this->target( $id ) ), 'What the account posts, and so its hash, is unchanged.' );
		}
		$this->assertFalse( ArrangeMedia::convert( $repository, $item ), 'Running again finds nothing left to move.' );
	}

	/**
	 * Rule (migration 4): an account of a shared blog post that swapped the featured image for other pictures now leaves the featured image out, and a live account keeps its own list.
	 *
	 * @since 2.3.0
	 *
	 * @return void
	 */
	public function test_a_swapped_featured_image_is_left_out(): void {
		list( $featured, $own ) = array( $this->image(), $this->image() );
		$blog                   = self::factory()->post->create( array( 'post_author' => $this->author ) );
		set_post_thumbnail( $blog, $featured );
		$this->rest( $this->author, 'POST', '/items/' . $blog . '/targets', array( 'account_id' => $this->first ) );
		$body       = self::body( $this->rest( $this->author, 'POST', '/items/' . $blog . '/targets', array( 'account_id' => $this->second ) ) );
		$ids        = array_column( self::rows( $body['targets'] ?? null ), 'id' );
		$record     = Records::record_for( $blog );
		$repository = new TargetRepository();
		$one        = Data::int( array( 'id' => $ids[0] ?? 0 ), 'id' );
		$two        = Data::int( array( 'id' => $ids[1] ?? 0 ), 'id' );
		$this->assertTrue( $repository->update_if_state( $one, State::Draft, array( 'override' => array( 'media' => array( $own ) ) ) ) );
		$this->assertTrue(
			$repository->update_if_state(
				$two,
				State::Draft,
				array(
					'state'    => State::Sent,
					'override' => array( 'media' => array( $own ) ),
				)
			)
		);

		$this->assertTrue( ArrangeMedia::convert( $repository, $record ) );

		$this->assertNull( SharedMedia::of( $record ), 'A shared post keeps giving its featured image.' );
		$this->assertSame(
			array(
				'extra_media'  => array( $own ),
				'hidden_media' => array( $featured ),
			),
			$this->target( $one )->override
		);
		$this->assertSame( array( 'media' => array( $own ) ), $this->target( $two )->override );
		$this->assertSame( array( $own ), $this->posted( $one ) );
		$this->assertSame( array( $own ), $this->posted( $two ) );
	}

	/**
	 * Rule (B4, Dave's choice on 2026-12-18): a shared blog post gives its featured image until shared media is chosen for it, and goes back to the featured image on request.
	 *
	 * @since 2.3.0
	 *
	 * @return void
	 */
	public function test_a_blog_post_can_choose_its_shared_media(): void {
		list( $featured, $a, $b ) = array( $this->image(), $this->image(), $this->image() );
		$blog                     = self::factory()->post->create( array( 'post_author' => $this->author ) );
		set_post_thumbnail( $blog, $featured );
		$body   = self::body( $this->rest( $this->author, 'POST', '/items/' . $blog . '/targets', array( 'account_id' => $this->first ) ) );
		$target = Data::int( self::rows( $body['targets'] ?? null )[0] ?? null, 'id' );
		$this->assertSame( array( $featured ), $body['media'] ?? null );
		$this->assertFalse( $body['media_own'] ?? null );

		$body = self::body( $this->rest( $this->author, 'POST', '/items/' . $blog, array( 'media' => array( $featured, $a, $b ) ) ) );

		$this->assertSame( array( $featured, $a, $b ), $body['media'] ?? null );
		$this->assertTrue( $body['media_own'] ?? null );
		$this->assertSame( array( $featured, $a, $b ), $this->posted( $target ) );

		$body = self::body( $this->rest( $this->author, 'POST', '/items/' . $blog, array( 'media_reset' => true ) ) );
		$this->assertSame( array( $featured ), $body['media'] ?? null );
		$this->assertFalse( $body['media_own'] ?? null );
		$this->assertSame( array( $featured ), $this->posted( $target ) );
	}
}
