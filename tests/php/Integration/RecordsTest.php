<?php
/**
 * Integration tests for social post records: one record per share, standalone or attached.
 *
 * @package SocialDispatch\Tests
 * @since   1.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration;

use SocialDispatch\Adapters\Data;
use SocialDispatch\Admin\SocialPostsScreen;
use SocialDispatch\Database\Migrations\AttachRecords;
use SocialDispatch\Database\Migrator;
use SocialDispatch\Notifications\NoticeStore;
use SocialDispatch\Plugin;
use SocialDispatch\PostTypes\Records;
use SocialDispatch\PostTypes\SocialPost;
use SocialDispatch\Rest\TargetPresenter;
use SocialDispatch\Targets\EffectiveContent;
use SocialDispatch\Targets\ItemState;
use SocialDispatch\Targets\Target;
use WP_Screen;

/**
 * Protects the Phase 10 rules (docs/ARCHITECTURE.md, section 2): every share has a record, an attached record takes its
 * content and edit rights from the post it announces, existing shares are migrated without changing approved content,
 * and the Social Posts list shows one row per post.
 *
 * @since 1.2.0
 * @covers \SocialDispatch\PostTypes\Records
 * @covers \SocialDispatch\Database\Migrations\AttachRecords
 * @covers \SocialDispatch\Database\Migrator
 * @covers \SocialDispatch\Rest\ItemsController
 * @covers \SocialDispatch\Rest\TargetsController
 * @covers \SocialDispatch\Targets\ItemState
 * @covers \SocialDispatch\Targets\EffectiveContent
 * @covers \SocialDispatch\Admin\ItemLifecycle
 * @covers \SocialDispatch\Admin\SocialPostsScreen
 */
final class RecordsTest extends IntegrationTestCase {

	/**
	 * The account the tests share to.
	 *
	 * @since 1.2.0
	 * @var int
	 */
	private int $account = 0;

	/**
	 * An author with the Create right on the account.
	 *
	 * @since 1.2.0
	 * @var int
	 */
	private int $author = 0;

	/**
	 * Sets up an account and an author who may share to it.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		$this->account = $this->account();
		$this->author  = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->grant( $this->account, 'user', (string) $this->author, 'create' );
	}

	/**
	 * Makes a published blog post by the author.
	 *
	 * @since 1.2.0
	 *
	 * @param string $title The title.
	 * @return int The post ID.
	 */
	private function blog_post( string $title = 'Spring sale' ): int {
		return self::factory()->post->create(
			array(
				'post_author' => $this->author,
				'post_title'  => $title,
				'post_status' => 'publish',
			)
		);
	}

	/**
	 * Reads a target.
	 *
	 * @since 1.2.0
	 *
	 * @param int $id Target ID.
	 * @return Target The target.
	 */
	private function target( int $id ): Target {
		$target = Plugin::instance()->targets()->find( $id );
		$this->assertNotNull( $target );
		return $target;
	}

	/**
	 * Rule: sharing a post stores its targets under one attached record, made on the first share and reused after.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function test_sharing_a_post_creates_one_attached_record(): void {
		$post   = $this->blog_post();
		$second = $this->account( 'page-2' );
		$this->grant( $second, 'user', (string) $this->author, 'create' );

		$this->assertSame( 0, Records::record_for( $post ), 'Opening a post that was never shared creates nothing.' );
		$opened = self::body( $this->rest( $this->author, 'GET', '/items/' . $post ) );
		$this->assertSame( 0, $opened['record_id'] );
		$this->assertSame( 0, Records::record_for( $post ) );

		$this->assertSame( 201, $this->rest( $this->author, 'POST', '/items/' . $post . '/targets', array( 'account_id' => $this->account ) )->get_status() );
		$body = self::body( $this->rest( $this->author, 'POST', '/items/' . $post . '/targets', array( 'account_id' => $second ) ) );

		$record = Records::record_for( $post );
		$this->assertGreaterThan( 0, $record );
		$this->assertSame( SocialPost::TYPE, get_post_type( $record ) );
		$this->assertSame( Records::ATTACHED, Records::kind( $record ) );
		$this->assertSame( $post, Records::source( $record ) );
		$this->assertSame( $post, $body['id'], 'The sidebar keeps matching the post it is open on.' );
		$this->assertSame( $record, $body['record_id'] );
		$this->assertSame( Records::ATTACHED, $body['kind'] );
		$this->assertSame( $post, $body['source_id'] );
		$this->assertFalse( $body['is_social_post'] );
		$this->assertSame( 'Spring sale', $body['title'] );
		$this->assertIsArray( $body['targets'] );
		$this->assertCount( 2, $body['targets'] );
		foreach ( Plugin::instance()->targets()->for_item( $record ) as $target ) {
			$this->assertSame( $record, $target->item_id );
		}
		$this->assertSame( array(), Plugin::instance()->targets()->for_item( $post ), 'Nothing is stored under the post itself.' );
		$this->assertSame( 'draft', get_post_status( $record ), 'A record is never public.' );
	}

	/**
	 * Rule: a user who may not add the account gets the usual refusal and no empty record.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function test_a_refused_share_leaves_no_record(): void {
		$post     = $this->blog_post();
		$stranger = self::factory()->user->create( array( 'role' => 'author' ) );

		$this->assertSame( 403, $this->rest( $stranger, 'POST', '/items/' . $post . '/targets', array( 'account_id' => $this->account ) )->get_status() );
		$this->assertSame( 0, Records::record_for( $post ) );
	}

	/**
	 * Section 4.2: an attached record is edited by whoever may edit the post it announces, whoever made the record.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function test_edit_rights_follow_the_source(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$other  = self::factory()->user->create( array( 'role' => 'author' ) );
		$post   = $this->blog_post();
		// Made by an editor, so the record's own author differs from the post's.
		$record = Records::ensure( $post, $editor );

		$this->assertTrue( user_can( $this->author, 'edit_post', $record ), 'The post\'s author edits its record.' );
		$this->assertFalse( user_can( $other, 'edit_post', $record ), 'Another author edits neither the post nor its record.' );
		$this->assertSame( $record, Records::ensure( $post, $other ), 'A post keeps one record.' );

		wp_delete_post( $post, true );
		$this->assertTrue( user_can( $editor, 'edit_post', $record ), 'Once the post is gone, the record\'s own rules apply.' );
		$this->assertFalse( user_can( $this->author, 'edit_post', $record ) );
	}

	/**
	 * Rule: an attached record has no text of its own to change.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function test_attached_record_text_cannot_be_written(): void {
		$post   = $this->blog_post();
		$record = Records::ensure( $post, $this->author );

		$this->assertSame( 403, $this->rest( $this->author, 'POST', '/items/' . $record, array( 'text' => 'Changed' ) )->get_status() );
		$this->assertSame( '', get_post_field( 'post_content', $record ) );
	}

	/**
	 * Rule: an attached record announces its source with the source's title, image and link, as shares did before records.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function test_attached_record_takes_the_source_content(): void {
		$post   = $this->blog_post( 'Autumn menu' );
		$record = Records::ensure( $post, $this->author );
		$base   = ( new EffectiveContent() )->inherited( $record );

		$this->assertSame( ( new EffectiveContent() )->inherited( $post ), $base );
		$this->assertSame( 'Autumn menu', $base['text'] );
		$this->assertSame( get_permalink( $post ), $base['link'] );
		$this->assertSame( 'Autumn menu', TargetPresenter::item_title( $record ) );

		wp_update_post(
			array(
				'ID'         => $post,
				'post_title' => 'Winter menu',
			)
		);
		$this->assertSame( 'Winter menu', TargetPresenter::item_title( $record ), 'The live title is read from the post.' );
		wp_delete_post( $post, true );
		$this->assertSame( 'Autumn menu', TargetPresenter::item_title( $record ), 'The copy made with the record names it once the post is gone.' );
	}

	/**
	 * Threat 23: trashing the announced post stops sending from its record, keeps its targets and warns the user.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function test_trashing_the_source_stops_its_record(): void {
		$post = $this->blog_post();
		$this->rest( $this->author, 'POST', '/items/' . $post . '/targets', array( 'account_id' => $this->account ) );
		$this->rest( $this->author, 'POST', '/items/' . $post . '/publish' );
		$record = Records::record_for( $post );

		wp_set_current_user( $this->author );
		wp_trash_post( $post );

		$this->assertSame( ItemState::TRASHED, ItemState::of( $record ) );
		$this->assertNotNull( ItemState::problem( $record ) );
		$this->assertNotSame( 'trash', get_post_status( $record ), 'The record itself is not trashed.' );
		$this->assertCount( 1, Plugin::instance()->targets()->for_item( $record ), 'Targets are kept.' );
		$warnings = array_values( array_filter( ( new NoticeStore() )->all( $this->author ), static fn ( array $notice ): bool => 'warning' === $notice['type'] ) );
		$this->assertCount( 1, $warnings );
		$this->assertStringContainsString( 'Spring sale', $warnings[0]['message'] );
		$this->assertStringContainsString( 'socdis_item=' . $record, $warnings[0]['url'] );
		$this->assertContains( 'item.trashed', array_column( $this->audit_events(), 'event' ) );

		wp_untrash_post( $post );
		$this->assertSame( ItemState::PRESENT, ItemState::of( $record ) );
		wp_delete_post( $post, true );
		$this->assertSame( ItemState::DELETED, ItemState::of( $record ), 'A record whose post was deleted publishes nothing.' );
	}

	/**
	 * Rule: the item says whether the shared post opens for visitors (since 2.2.0), so the screens can warn that its link leads nowhere yet.
	 *
	 * @since 2.2.0
	 *
	 * @return void
	 */
	public function test_item_says_whether_the_post_opens_for_visitors(): void {
		$post = self::factory()->post->create(
			array(
				'post_author' => $this->author,
				'post_title'  => 'Not out yet',
				'post_status' => 'draft',
			)
		);
		$this->assertFalse( self::body( $this->rest( $this->author, 'GET', '/items/' . $post ) )['source_public'], 'A post that was never shared answers too.' );

		$this->rest( $this->author, 'POST', '/items/' . $post . '/targets', array( 'account_id' => $this->account ) );
		$record = Records::record_for( $post );
		$this->assertFalse( self::body( $this->rest( $this->author, 'GET', '/items/' . $post ) )['source_public'] );
		$this->assertFalse( self::body( $this->rest( $this->author, 'GET', '/items/' . $record ) )['source_public'], 'The record answers for the post it announces.' );

		wp_publish_post( $post );
		$this->assertTrue( self::body( $this->rest( $this->author, 'GET', '/items/' . $post ) )['source_public'] );
		$this->assertTrue( self::body( $this->rest( $this->author, 'GET', '/items/' . $record ) )['source_public'] );

		// A social post has no page of its own, so there is no link to warn about.
		$this->assertTrue( self::body( $this->rest( $this->author, 'POST', '/items', array( 'text' => 'Fresh bread at noon.' ) ) )['source_public'] );

		// Submitted, so the author still sees the target once the post is in the trash.
		$this->rest( $this->author, 'POST', '/items/' . $post . '/publish' );
		wp_set_current_user( $this->author );
		wp_trash_post( $post );
		$gone = self::body( $this->rest( $this->author, 'GET', '/items/' . $record ) );
		$this->assertSame( ItemState::TRASHED, $gone['status'] );
		$this->assertFalse( $gone['source_public'], 'What is in the trash opens for nobody.' );
	}

	/**
	 * Migration 2: existing shares get a record, their targets move to it, and their content (and so their approval) is unchanged.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function test_migration_moves_existing_shares_to_records(): void {
		$post       = $this->blog_post();
		$standalone = self::factory()->post->create(
			array(
				'post_type'    => SocialPost::TYPE,
				'post_author'  => $this->author,
				'post_content' => 'Hello',
			)
		);
		// Shares made before 1.2.0: the target points at the post itself.
		$old  = Plugin::instance()->workflow()->create( $post, $this->account, $this->author, 'Author' )->target;
		$mine = Plugin::instance()->workflow()->create( $standalone, $this->account, $this->author, 'Author' )->target;
		$this->assertNotNull( $old );
		$this->assertNotNull( $mine );
		$hash = ( new EffectiveContent() )->hash( $old );

		( new AttachRecords() )->up();
		( new AttachRecords() )->up();

		$record = Records::record_for( $post );
		$this->assertGreaterThan( 0, $record );
		$moved = $this->target( $old->id );
		$this->assertSame( $record, $moved->item_id );
		$this->assertSame( $hash, ( new EffectiveContent() )->hash( $moved ), 'Approved content keeps its hash.' );
		$this->assertSame( $standalone, $this->target( $mine->id )->item_id, 'A standalone record is left alone.' );
		$this->assertSame( Records::STANDALONE, Records::kind( $standalone ), 'Records from before 1.2.0 are standalone.' );
		$found = get_posts(
			array(
				'post_type'   => SocialPost::TYPE,
				'post_status' => 'any',
				'fields'      => 'ids',
				'numberposts' => -1,
				'meta_key'    => Records::SOURCE_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test read.
				'meta_value'  => (string) $post, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- test read.
			)
		);
		$this->assertSame( array( $record ), array_map( 'absint', $found ), 'Running twice makes no second record.' );
	}

	/**
	 * Migration 2: a share of a post deleted before the update keeps its targets, under a record of its own.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function test_migration_keeps_shares_of_deleted_posts(): void {
		$post = $this->blog_post();
		$old  = Plugin::instance()->workflow()->create( $post, $this->account, $this->author, 'Author' )->target;
		$this->assertNotNull( $old );
		wp_delete_post( $post, true );

		( new AttachRecords() )->up();

		$record = Records::record_for( $post );
		$this->assertGreaterThan( 0, $record );
		$this->assertSame( $record, $this->target( $old->id )->item_id );
		$this->assertSame( ItemState::DELETED, ItemState::of( $record ) );
	}

	/**
	 * Rule: a request that finds another one migrating leaves the migration to it.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function test_migration_waits_for_a_held_lock(): void {
		update_option( Migrator::VERSION_OPTION, 1 );
		update_option( Migrator::LOCK_OPTION, (string) time(), false );

		Migrator::maybe_migrate();
		$this->assertSame( 1, Migrator::installed(), 'Nothing runs while another request holds the lock.' );

		update_option( Migrator::LOCK_OPTION, (string) ( time() - Migrator::LOCK_SECONDS - 1 ), false );
		Migrator::maybe_migrate();
		$this->assertSame( Migrator::latest(), Migrator::installed(), 'A lock left by a request that died is taken over.' );
		$this->assertFalse( get_option( Migrator::LOCK_OPTION ), 'The lock is released.' );
	}

	/**
	 * Section 4.4 and Phase 10: the Social Posts list has one row per post with the accounts the user may see inside it, and counts posts.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function test_list_has_one_row_per_post(): void {
		$second = $this->account( 'page-2' );
		$this->grant( $second, 'user', (string) $this->author, 'create' );
		$post = $this->blog_post( 'Summer fair' );
		$this->rest( $this->author, 'POST', '/items/' . $post . '/targets', array( 'account_id' => $this->account ) );
		$this->rest( $this->author, 'POST', '/items/' . $post . '/targets', array( 'account_id' => $second ) );
		$this->rest( $this->author, 'POST', '/items/' . $post . '/publish' );
		$created = self::body( $this->rest( $this->author, 'POST', '/items', array( 'text' => 'Just words' ) ) );
		$this->assertIsInt( $created['id'] );
		$this->rest( $this->author, 'POST', '/items/' . $created['id'] . '/targets', array( 'account_id' => $this->account ) );

		$all = self::body( $this->rest( $this->author, 'GET', '/queue', array( 'group' => 'post' ) ) );
		$this->assertSame( 2, $all['total'] );
		$this->assertSame( 2, $all['all'] );
		$rows = array();
		foreach ( Data::rows( $all, 'posts' ) as $row ) {
			$rows[ Data::str( $row, 'kind' ) ] = $row;
		}
		$this->assertSame( 'Summer fair', Data::str( $rows[ Records::ATTACHED ] ?? null, 'title' ) );
		$this->assertSame( 'Post', Data::str( $rows[ Records::ATTACHED ] ?? null, 'source_type' ) );
		$this->assertCount( 2, Data::rows( $rows[ Records::ATTACHED ] ?? null, 'targets' ) );
		$this->assertCount( 1, Data::rows( $rows[ Records::STANDALONE ] ?? null, 'targets' ) );
		$this->assertSame( '', Data::str( $rows[ Records::STANDALONE ] ?? null, 'source_type' ) );

		$standalone = self::body(
			$this->rest(
				$this->author,
				'GET',
				'/queue',
				array(
					'group' => 'post',
					'kind'  => Records::STANDALONE,
				)
			)
		);
		$this->assertSame( 1, $standalone['total'] );
		$found = self::body(
			$this->rest(
				$this->author,
				'GET',
				'/queue',
				array(
					'group'  => 'post',
					'search' => 'fair',
				)
			)
		);
		$this->assertSame( 1, $found['total'], 'An attached record is found by its post\'s title.' );
		$by_post = self::body( $this->rest( $this->author, 'GET', '/queue', array( 'item' => $post ) ) );
		$this->assertSame( 2, $by_post['total'], 'The post\'s own ID still finds its share.' );

		$outsider = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->grant( $this->account( 'page-3' ), 'user', (string) $outsider, 'create' );
		$this->assertSame( 0, self::body( $this->rest( $outsider, 'GET', '/queue', array( 'group' => 'post' ) ) )['total'], 'Nothing is listed or counted for a user who may see none of it.' );
	}

	/**
	 * Rule: the old Social Queue address and WordPress's own list now open the Social Posts page; the trash stays WordPress's.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function test_replaced_screens_redirect(): void {
		$posts = Plugin::screen_url( Plugin::POSTS_SLUG );
		$this->assertSame(
			add_query_arg(
				array(
					'socdis_item'  => 7,
					'socdis_state' => 'failed',
				),
				$posts
			),
			SocialPostsScreen::old_queue_target(
				array(
					'page'         => Plugin::QUEUE_SLUG,
					'socdis_item'  => '7',
					'socdis_state' => 'failed',
					'other'        => 'x',
				)
			)
		);

		$list = WP_Screen::get( 'edit-' . SocialPost::TYPE );
		$this->assertSame( $posts, SocialPostsScreen::replacement( $list, array() ) );
		$this->assertNull( SocialPostsScreen::replacement( $list, array( 'post_status' => 'trash' ) ), 'Restoring and deleting stay in WordPress\'s trash view.' );

		$record = Records::ensure( $this->blog_post(), $this->author );
		$edit   = WP_Screen::get( SocialPost::TYPE );
		$this->assertSame( add_query_arg( 'socdis_item', $record, $posts ), SocialPostsScreen::replacement( $edit, array( 'post' => (string) $record ) ) );
		$standalone = self::factory()->post->create( array( 'post_type' => SocialPost::TYPE ) );
		$this->assertNull( SocialPostsScreen::replacement( $edit, array( 'post' => (string) $standalone ) ), 'A standalone record is still written on its own edit screen.' );
	}
}
