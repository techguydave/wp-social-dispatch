<?php
/**
 * Security tests for the attachments a user may add to a target.
 *
 * @package SocialDispatch\Tests
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Security;

use SocialDispatch\Media\SharedMedia;
use SocialDispatch\PostTypes\Records;
use SocialDispatch\Targets\OverrideInput;
use SocialDispatch\Tests\Integration\IntegrationTestCase;

/**
 * Protects threats 2 and 16 of docs/ARCHITECTURE.md, section 10, for a target's media.
 *
 * A target's media is shown to everyone who may view the target and goes
 * to the platform, so naming an attachment by its ID must not be a way to
 * see or publish a file the user could not see otherwise. Someone who may
 * browse the Media Library chooses freely, as in WordPress's own picker.
 *
 * @since 2.0.0
 * @group security
 * @covers \SocialDispatch\Targets\OverrideInput
 * @covers \SocialDispatch\Rest\TargetsController
 * @covers \SocialDispatch\Rest\TargetPresenter
 */
final class MediaAccessTest extends IntegrationTestCase {

	/**
	 * The account the tests share to.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private int $account = 0;

	/**
	 * A contributor who holds Create: may write posts, may not browse the Media Library.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private int $contributor = 0;

	/**
	 * An editor whose files the contributor has no business with.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private int $editor = 0;

	/**
	 * Sets up an account, a contributor who may share to it and an editor.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		$this->account     = $this->account();
		$this->contributor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$this->editor      = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->grant( $this->account, 'user', (string) $this->contributor, 'create' );
		$this->assertFalse( user_can( $this->contributor, 'upload_files' ) );
	}

	/**
	 * Adds an image to the Media Library as the editor.
	 *
	 * @since 2.0.0
	 *
	 * @param int $parent_id The post it is attached to; 0 for none.
	 * @return int The attachment ID.
	 */
	private function image( int $parent_id = 0 ): int {
		$id = self::factory()->attachment->create_object(
			array(
				'file'           => 'photo-' . wp_generate_password( 6, false ) . '.jpg',
				'post_parent'    => $parent_id,
				'post_mime_type' => 'image/jpeg',
				'post_author'    => $this->editor,
			)
		);
		$this->assertIsInt( $id );
		return $id;
	}

	/**
	 * Writes a social post with one draft target, as a user.
	 *
	 * @since 2.0.0
	 *
	 * @param int $user_id The author.
	 * @return array{item: int, target: int} The new IDs.
	 */
	private function compose( int $user_id ): array {
		$item = self::body( $this->rest( $user_id, 'POST', '/items', array( 'text' => 'With a picture' ) ) );
		$this->assertIsInt( $item['id'] ?? null );
		$rows = self::rows( self::body( $this->rest( $user_id, 'POST', '/items/' . $item['id'] . '/targets', array( 'account_id' => $this->account ) ) )['targets'] ?? null );
		$this->assertIsInt( $rows[0]['id'] ?? null );
		return array(
			'item'   => $item['id'],
			'target' => $rows[0]['id'],
		);
	}

	/**
	 * Saves a target's media as a user and reads back what was kept.
	 *
	 * @since 2.0.0
	 *
	 * @param int   $user_id   The user.
	 * @param int   $target_id The target.
	 * @param int[] $media     The attachment IDs asked for.
	 * @return array{media: mixed, previews: list<mixed>} The stored media, and the IDs whose preview the response shows.
	 */
	private function save_media( int $user_id, int $target_id, array $media ): array {
		$response = $this->rest( $user_id, 'POST', '/targets/' . $target_id, array( 'override' => array( 'media' => $media ) ) );
		$this->assertSame( 200, $response->get_status() );
		$body     = self::body( $response );
		$override = is_array( $body['override'] ?? null ) ? $body['override'] : array();
		return array(
			'media'    => $override['media'] ?? null,
			'previews' => array_column( self::rows( $body['media_preview'] ?? null ), 'id' ),
		);
	}

	/**
	 * Threats 2 and 16: without the right to browse the Media Library, a user adds only attachments they could see anyway. A file of someone else's unpublished post is left out, and its name, address and thumbnail are not shown.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_a_user_without_the_media_library_adds_only_what_they_may_see(): void {
		$ids    = $this->compose( $this->contributor );
		$draft  = self::factory()->post->create(
			array(
				'post_author' => $this->editor,
				'post_status' => 'draft',
			)
		);
		$hidden = $this->image( $draft );
		$public = $this->image( self::factory()->post->create( array( 'post_author' => $this->editor ) ) );
		$loose  = $this->image();
		$here   = $this->image( $ids['item'] );
		$this->assertFalse( user_can( $this->contributor, 'read_post', $hidden ) );
		$this->assertFalse( user_can( $this->contributor, 'read_post', $here ), 'An attachment is read by the rights of its own author, so this one is kept only because it belongs to the post being shared.' );

		$saved = $this->save_media( $this->contributor, $ids['target'], array( $hidden, $public, $loose, $here, 999999 ) );

		$this->assertSame( array( $public, $loose, $here ), $saved['media'] );
		$this->assertSame( array( $public, $loose, $here ), $saved['previews'] );
		$this->assertStringNotContainsString( (string) wp_get_attachment_url( $hidden ), (string) wp_json_encode( $this->rest( $this->contributor, 'GET', '/targets/' . $ids['target'] )->get_data() ) );
	}

	/**
	 * Rule: media the target posts already, or that its post gives as its featured image, is kept without a further check, since whoever views the target sees it already.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_media_the_target_already_has_is_kept(): void {
		$ids    = $this->compose( $this->contributor );
		$draft  = self::factory()->post->create(
			array(
				'post_author' => $this->editor,
				'post_status' => 'draft',
			)
		);
		$chosen = $this->image( $draft );
		$thumb  = $this->image( $draft );
		$other  = $this->image( $draft );
		// An editor with the Media Library gave the target one file and the post its featured image.
		$this->grant( $this->account, 'user', (string) $this->editor, 'create' );
		set_post_thumbnail( $ids['item'], $thumb );
		$this->assertSame( array( $chosen ), $this->save_media( $this->editor, $ids['target'], array( $chosen ) )['media'] );

		$saved = $this->save_media( $this->contributor, $ids['target'], array( $thumb, $chosen, $other ) );

		$this->assertSame( array( $thumb, $chosen ), $saved['media'], 'What was there is kept, in the order asked for; the third file is new to the target and not the contributor\'s to add.' );
	}

	/**
	 * Rule: someone who may browse the Media Library chooses any attachment, as in WordPress's own media picker.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_a_user_with_the_media_library_chooses_freely(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->grant( $this->account, 'user', (string) $author, 'create' );
		$this->assertTrue( user_can( $author, 'upload_files' ) );
		$ids    = $this->compose( $author );
		$draft  = self::factory()->post->create(
			array(
				'post_author' => $this->editor,
				'post_status' => 'draft',
			)
		);
		$hidden = $this->image( $draft );

		$this->assertSame( array( $hidden ), $this->save_media( $author, $ids['target'], array( $hidden ) )['media'] );
	}

	/**
	 * Rule: an override without a media list is not touched, and IDs that are no IDs are dropped.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_the_check_leaves_everything_else_alone(): void {
		$override = array(
			'text' => 'Only words',
			'link' => '',
		);
		$this->assertSame( $override, OverrideInput::usable_media( $override, array(), $this->contributor, 0 ) );

		$loose = $this->image();
		$this->assertSame(
			array( 'media' => array( $loose ) ),
			OverrideInput::usable_media( array( 'media' => array( 0, -3, 'x', $loose ) ), array(), $this->contributor, 0 )
		);
		$this->assertSame(
			array( 'media' => array() ),
			OverrideInput::usable_media( array( 'media' => array( $this->image( self::factory()->post->create( array( 'post_status' => 'draft' ) ) ) ) ), array(), $this->contributor, 0 ),
			'With no post being shared, belonging to "post 0" does not count.'
		);
	}

	/**
	 * Threats 2 and 16 (since 2.3.0): the same rule holds for media an account adds to the shared media, and for the shared media of the post itself.
	 *
	 * @since 2.3.0
	 *
	 * @return void
	 */
	public function test_added_and_shared_media_follow_the_same_rule(): void {
		$ids    = $this->compose( $this->contributor );
		$draft  = self::factory()->post->create(
			array(
				'post_author' => $this->editor,
				'post_status' => 'draft',
			)
		);
		$hidden = $this->image( $draft );
		$loose  = $this->image();

		$response = $this->rest( $this->contributor, 'POST', '/targets/' . $ids['target'], array( 'override' => array( 'extra_media' => array( $hidden, $loose ) ) ) );
		$this->assertSame( 200, $response->get_status() );
		$body = self::body( $response );
		$this->assertSame( array( 'extra_media' => array( $loose ) ), $body['override'] ?? null );

		$item = self::body( $this->rest( $this->contributor, 'POST', '/items/' . $ids['item'], array( 'media' => array( $hidden, $loose ) ) ) );
		$this->assertSame( array( $loose ), $item['media'] ?? null );
		$this->assertSame( array( $loose ), array_column( self::rows( $item['media_preview'] ?? null ), 'id' ) );
		$this->assertStringNotContainsString( (string) wp_get_attachment_url( $hidden ), (string) wp_json_encode( $item ) );
	}

	/**
	 * Rule (since 2.3.0): only someone who may edit a post sets its shared media, a shared post only once it has a record, and the text of a shared post stays its own.
	 *
	 * @since 2.3.0
	 *
	 * @return void
	 */
	public function test_only_editors_of_a_social_post_set_its_shared_media(): void {
		$ids     = $this->compose( $this->contributor );
		$picture = $this->image();
		$other   = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$this->grant( $this->account, 'user', (string) $other, 'create', 'approve' );

		$this->assertSame( 403, $this->rest( $other, 'POST', '/items/' . $ids['item'], array( 'media' => array( $picture ) ) )->get_status() );
		$this->assertNull( SharedMedia::of( $ids['item'] ) );
		$this->assertNull( self::body( $this->rest( $other, 'GET', '/items/' . $ids['item'] ) )['media'] ?? null, 'Someone who may not edit the post is not given its shared media; they read each account\'s media from its target.' );

		$blog = self::factory()->post->create(
			array(
				'post_author' => $this->contributor,
				'post_status' => 'draft',
			)
		);
		$this->assertSame( 403, $this->rest( $this->contributor, 'POST', '/items/' . $blog, array( 'media' => array( $picture ) ) )->get_status(), 'Not shared to any account yet, so there is no record to keep it.' );
		$this->rest( $this->contributor, 'POST', '/items/' . $blog . '/targets', array( 'account_id' => $this->account ) );
		$this->assertSame( 403, $this->rest( $other, 'POST', '/items/' . $blog, array( 'media' => array( $picture ) ) )->get_status() );
		$this->assertSame( 403, $this->rest( $this->contributor, 'POST', '/items/' . $blog, array( 'text' => 'Not the post\'s own words' ) )->get_status() );
		$saved = $this->rest( $this->contributor, 'POST', '/items/' . $blog, array( 'media' => array( $picture ) ) );
		$this->assertSame( 200, $saved->get_status() );
		$this->assertSame( array( $picture ), self::body( $saved )['media'] ?? null );
		$this->assertSame( array( $picture ), SharedMedia::of( Records::record_for( $blog ) ) );
	}
}
