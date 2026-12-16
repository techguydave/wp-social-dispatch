<?php
/**
 * Security tests for the meta that ties a social post record to the post it announces.
 *
 * @package SocialDispatch\Tests
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Security;

use SocialDispatch\Events\UpdateRequests;
use SocialDispatch\Notifications\NoticeStore;
use SocialDispatch\PostTypes\Records;
use SocialDispatch\PostTypes\SocialPost;
use SocialDispatch\Tests\Integration\IntegrationTestCase;

/**
 * Protects threats 2 and 20 of docs/ARCHITECTURE.md, section 10, for records (section 2).
 *
 * A record's `socdis_kind` and `socdis_source` decide whose title, link
 * and image it shows and who may edit it. WordPress lets anyone who may edit
 * a post add, change and delete its unprotected meta, so before 2.0.0 the
 * author of a social post could point it at any other post and read that
 * post through the plugin, or plant a record that later became someone
 * else's share. The plugin's meta keys are protected now.
 *
 * @since 2.0.0
 * @group security
 * @covers \SocialDispatch\PostTypes\Records
 * @covers \SocialDispatch\Rest\ItemsController
 * @covers \SocialDispatch\Rest\TargetsController
 */
final class RecordMetaTest extends IntegrationTestCase {

	/**
	 * The account the tests share to.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private int $account = 0;

	/**
	 * An author who holds Create and Approve on the account.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private int $author = 0;

	/**
	 * An editor who holds Create on the account.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	private int $editor = 0;

	/**
	 * Sets up an account, an author who may share and approve there, and an editor.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		$this->account = $this->account();
		$this->author  = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->editor  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->grant( $this->account, 'user', (string) $this->author, 'create', 'approve' );
		$this->grant( $this->account, 'user', (string) $this->editor, 'create' );
	}

	/**
	 * Writes a social post with one target as the author and submits it, so that the author's Approve right shows its content.
	 *
	 * @since 2.0.0
	 *
	 * @return array{record: int, target: int} The new IDs; the target is in `pending_approval`.
	 */
	private function own_share(): array {
		$item = self::body( $this->rest( $this->author, 'POST', '/items', array( 'text' => 'My own words' ) ) );
		$this->assertIsInt( $item['id'] ?? null );
		$rows = self::rows( self::body( $this->rest( $this->author, 'POST', '/items/' . $item['id'] . '/targets', array( 'account_id' => $this->account ) ) )['targets'] ?? null );
		$this->assertIsInt( $rows[0]['id'] ?? null );
		$this->assertSame( 200, $this->rest( $this->author, 'POST', '/targets/' . $rows[0]['id'] . '/submit' )->get_status() );
		return array(
			'record' => $item['id'],
			'target' => $rows[0]['id'],
		);
	}

	/**
	 * Makes a private page of the editor's that the author may not read.
	 *
	 * @since 2.0.0
	 *
	 * @return int The page ID.
	 */
	private function secret_page(): int {
		$page = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'private',
				'post_author' => $this->editor,
				'post_title'  => 'Secret merger with Acme',
			)
		);
		$this->assertFalse( user_can( $this->author, 'read_post', $page ) );
		return $page;
	}

	/**
	 * Sends the edit screen's form for a post, as WordPress's own handler receives it from a logged-in user.
	 *
	 * The handler takes custom fields to add, change and delete whether or
	 * not the post type shows the Custom Fields box, so it is how a user
	 * would try to write the plugin's meta.
	 *
	 * @since 2.0.0
	 *
	 * @param int                  $user_id The logged-in user.
	 * @param int                  $post_id The post being saved.
	 * @param array<string, mixed> $fields  The custom field parts of the form: `metakeyinput` and `metavalue` to add one, `meta` to change and `deletemeta` to delete.
	 * @return bool Whether WordPress took the form: its nonce is good and the user may edit the post.
	 */
	private function save_edit_form( int $user_id, int $post_id, array $fields ): bool {
		require_once ABSPATH . 'wp-admin/includes/post.php';
		wp_set_current_user( $user_id );
		$nonce = wp_create_nonce( 'update-post_' . $post_id );
		if ( false === wp_verify_nonce( $nonce, 'update-post_' . $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return false;
		}
		$_POST = array(
			'post_ID'   => $post_id,
			'post_type' => get_post_type( $post_id ),
			'_wpnonce'  => $nonce,
		) + $fields;
		edit_post();
		$_POST = array();
		return true;
	}

	/**
	 * Reads the ID of one meta row of a post.
	 *
	 * @since 2.0.0
	 *
	 * @param int    $post_id The post.
	 * @param string $key     The meta key.
	 * @return int The row's ID; 0 when the post has no such meta.
	 */
	private static function meta_id( int $post_id, string $key ): int {
		require_once ABSPATH . 'wp-admin/includes/post.php';
		foreach ( self::rows( has_meta( $post_id ) ) as $row ) {
			if ( ( $row['meta_key'] ?? null ) === $key ) {
				return absint( is_numeric( $row['meta_id'] ?? null ) ? $row['meta_id'] : 0 );
			}
		}
		return 0;
	}

	/**
	 * Threats 2 and 20: nobody may add, change or delete the plugin's meta through WordPress's meta capabilities, not even an administrator; other custom fields are left to WordPress.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_the_plugins_meta_keys_are_protected(): void {
		$ids   = $this->own_share();
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );

		foreach ( array( Records::KIND_META, Records::SOURCE_META, UpdateRequests::META, NoticeStore::META_KEY, 'socdis_anything_added_later' ) as $key ) {
			$this->assertTrue( is_protected_meta( $key, 'post' ), $key );
			$this->assertTrue( is_protected_meta( $key, 'user' ), $key );
			foreach ( array( $this->author, $admin ) as $user ) {
				foreach ( array( 'add_post_meta', 'edit_post_meta', 'delete_post_meta' ) as $cap ) {
					$this->assertFalse( user_can( $user, $cap, $ids['record'], $key ), "$cap $key" );
				}
			}
		}

		$this->assertFalse( is_protected_meta( 'colour', 'post' ) );
		$this->assertFalse( is_protected_meta( 'social_dispatch_note', 'post' ), 'Only the exact prefix is the plugin\'s.' );
		$this->assertTrue( is_protected_meta( '_edit_lock', 'post' ), 'What WordPress protects stays protected.' );
		$this->assertTrue( user_can( $this->author, 'add_post_meta', $ids['record'], 'colour' ) );
		$this->assertSame( 'fallback', Records::protect_meta( 'fallback', 12 ), 'A key that is not text is left to whoever asked.' );
	}

	/**
	 * Threats 2 and 20: the author of a social post cannot point it at someone else's private page through the edit screen's form, so the plugin keeps showing the record's own words and never the page's title or link.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_the_edit_form_cannot_point_a_record_at_another_post(): void {
		$ids    = $this->own_share();
		$secret = $this->secret_page();
		$this->assertSame( Records::STANDALONE, get_post_meta( $ids['record'], Records::KIND_META, true ) );

		$this->assertTrue(
			$this->save_edit_form(
				$this->author,
				$ids['record'],
				array(
					'metakeyinput' => Records::SOURCE_META,
					'metavalue'    => (string) $secret,
				)
			)
		);
		$kind = self::meta_id( $ids['record'], Records::KIND_META );
		$this->assertGreaterThan( 0, $kind );
		$this->assertTrue(
			$this->save_edit_form(
				$this->author,
				$ids['record'],
				array(
					'meta' => array(
						$kind => array(
							'key'   => Records::KIND_META,
							'value' => Records::ATTACHED,
						),
					),
				)
			)
		);
		$this->assertTrue( $this->save_edit_form( $this->author, $ids['record'], array( 'deletemeta' => array( $kind => 'Delete' ) ) ) );

		$this->assertSame( '', get_post_meta( $ids['record'], Records::SOURCE_META, true ), 'No source was added.' );
		$this->assertSame( Records::STANDALONE, get_post_meta( $ids['record'], Records::KIND_META, true ), 'The kind was neither changed nor deleted.' );
		$this->assertSame( 0, Records::source( $ids['record'] ) );
		$this->assertSame( 0, Records::record_for( $secret ) );

		$shown = $this->rest( $this->author, 'GET', '/targets/' . $ids['target'] );
		$this->assertSame( 200, $shown->get_status() );
		$content = self::body( $shown )['content'] ?? null;
		$this->assertIsArray( $content );
		$this->assertSame( 'My own words', $content['text'] ?? null );
		$this->assertSame( '', $content['link'] ?? null );
		$this->assertStringNotContainsString( 'Secret merger', (string) wp_json_encode( $shown->get_data() ) );
		$this->assertStringNotContainsString( 'Secret merger', (string) wp_json_encode( $this->rest( $this->author, 'GET', '/queue', array( 'search' => 'merger' ) )->get_data() ) );
	}

	/**
	 * Threats 2 and 20: XML-RPC's custom fields take the plugin's meta no more than the edit screen does.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_xmlrpc_cannot_point_a_record_at_another_post(): void {
		require_once ABSPATH . 'wp-admin/includes/post.php';
		require_once ABSPATH . 'wp-includes/class-IXR.php';
		require_once ABSPATH . 'wp-includes/class-wp-xmlrpc-server.php';
		$ids    = $this->own_share();
		$secret = $this->secret_page();
		$kind   = self::meta_id( $ids['record'], Records::KIND_META );
		wp_set_current_user( $this->author );

		( new \wp_xmlrpc_server() )->set_custom_fields(
			$ids['record'],
			array(
				array(
					'key'   => Records::SOURCE_META,
					'value' => (string) $secret,
				),
				array(
					'id'    => $kind,
					'key'   => Records::KIND_META,
					'value' => Records::ATTACHED,
				),
				array( 'id' => $kind ),
			)
		);

		$this->assertSame( '', get_post_meta( $ids['record'], Records::SOURCE_META, true ) );
		$this->assertSame( Records::STANDALONE, get_post_meta( $ids['record'], Records::KIND_META, true ) );
	}

	/**
	 * Threat 2: a source ID on a record that is not of the attached kind names nothing, so a record planted before 2.0.0 cannot become the share of a post that is shared later.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_a_stray_source_on_a_standalone_record_claims_no_post(): void {
		$ids  = $this->own_share();
		$post = self::factory()->post->create(
			array(
				'post_author' => $this->editor,
				'post_title'  => 'The editor announces this',
				'post_status' => 'publish',
			)
		);
		// The plugin's own writes ask nobody: this stands for meta typed in before the keys were protected.
		update_post_meta( $ids['record'], Records::SOURCE_META, $post );

		$this->assertSame( 0, Records::record_for( $post ) );
		$this->assertSame( 0, Records::source( $ids['record'] ) );
		$this->assertTrue( user_can( $this->author, 'edit_post', $ids['record'] ), 'The record is still its author\'s own.' );

		$shared = $this->rest( $this->editor, 'POST', '/items/' . $post . '/targets', array( 'account_id' => $this->account ) );
		$this->assertSame( 201, $shared->get_status() );
		$record = self::body( $shared )['record_id'] ?? null;
		$this->assertIsInt( $record );
		$this->assertNotSame( $ids['record'], $record, 'The editor\'s share got a record of its own.' );
		$this->assertSame( Records::ATTACHED, Records::kind( $record ) );
		$this->assertSame( $post, Records::source( $record ) );
		$this->assertSame( $record, Records::record_for( $post ) );
		$this->assertSame( SocialPost::TYPE, get_post_type( $record ) );

		$rows = self::rows( self::body( $shared )['targets'] ?? null );
		$this->assertCount( 1, $rows, 'The planted record\'s target did not come along.' );
		$content = $rows[0]['content'] ?? null;
		$this->assertIsArray( $content );
		$this->assertSame( 'The editor announces this', $content['text'] ?? null );
	}
}
