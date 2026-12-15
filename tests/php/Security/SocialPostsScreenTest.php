<?php
/**
 * Security tests for the Social Posts list and edit screens.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Security;

use SocialDispatch\Access\MetaCapabilities;
use SocialDispatch\Admin\SocialPostsScreen;
use SocialDispatch\Plugin;
use SocialDispatch\PostTypes\SocialPost;
use SocialDispatch\Tests\Integration\IntegrationTestCase;
use WPDieException;
use WP_Query;
use WP_Screen;

/**
 * Section 4.4 on WordPress's own screens for social posts: no grants, no
 * screens; and the text of someone else's post is not listed.
 *
 * @since 0.2.0
 * @group security
 * @covers \SocialDispatch\Admin\SocialPostsScreen
 * @covers \SocialDispatch\PostTypes\SocialPost
 * @covers \SocialDispatch\Access\MetaCapabilities
 */
final class SocialPostsScreenTest extends IntegrationTestCase {

	/**
	 * Leaves the admin screen the tests entered.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function tear_down(): void {
		unset( $GLOBALS['current_screen'] );
		parent::tear_down();
	}

	/**
	 * Builds the screen as the plugin does.
	 *
	 * @since 0.2.0
	 *
	 * @return SocialPostsScreen The screen.
	 */
	private function screen(): SocialPostsScreen {
		return new SocialPostsScreen( Plugin::instance()->shared_to() );
	}

	/**
	 * Creates a social post with text.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $author The author.
	 * @param string $text   The text.
	 * @return int The post ID.
	 */
	private function post( int $author, string $text ): int {
		return self::factory()->post->create(
			array(
				'post_type'    => SocialPost::TYPE,
				'post_status'  => 'draft',
				'post_author'  => $author,
				'post_title'   => '',
				'post_content' => $text,
			)
		);
	}

	/**
	 * Provides the screens WordPress shows for the post type.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array{string}> Screen IDs.
	 */
	public static function screens(): array {
		return array(
			'list' => array( 'edit-' . SocialPost::TYPE ),
			'edit' => array( SocialPost::TYPE ),
		);
	}

	/**
	 * Example 11: a user who may edit posts but holds no grant is refused the screens with a 403.
	 *
	 * @since 0.2.0
	 * @dataProvider screens
	 *
	 * @param string $screen_id The screen.
	 * @return void
	 */
	public function test_screens_are_refused_without_a_grant( string $screen_id ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->expectException( WPDieException::class );
		$this->screen()->refuse_without_access( WP_Screen::get( $screen_id ) );
	}

	/**
	 * A grant holder reaches the screens, and other post types' screens are left alone.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_screens_open_with_a_grant_and_other_screens_are_untouched(): void {
		$account = $this->account();
		$this->grant( $account, 'role', 'author', 'create' );
		$screen = $this->screen();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$screen->refuse_without_access( WP_Screen::get( 'edit-' . SocialPost::TYPE ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$screen->refuse_without_access( WP_Screen::get( 'edit-post' ) );

		$this->assertTrue( SocialPostsScreen::is_screen( WP_Screen::get( SocialPost::TYPE ) ) );
		$this->assertFalse( SocialPostsScreen::is_screen( WP_Screen::get( 'edit-post' ) ) );
	}

	/**
	 * Section 4.4: the Social Posts menu entry is there for grant holders and gone for everyone else, even users who may edit posts.
	 *
	 * @since 0.2.0
	 * @since 1.2.0 The entry is the plugin's Social Posts page; WordPress's own list entry is gone for everyone.
	 *
	 * @return void
	 */
	public function test_menu_entry_needs_a_grant(): void {
		$account = $this->account();
		$this->grant( $account, 'role', 'author', 'create' );

		$this->assertTrue( $this->has_menu_entry( 'author' ) );
		$this->assertFalse( $this->has_menu_entry( 'editor' ) );
		$this->assertTrue( $this->has_menu_entry( 'administrator' ) );
	}

	/**
	 * Builds the plugin's menu as a user of a role and looks for the Social Posts entry.
	 *
	 * @since 0.2.0
	 *
	 * @param string $role The role.
	 * @return bool Whether the entry is in the plugin's menu.
	 */
	private function has_menu_entry( string $role ): bool {
		global $menu, $submenu;

		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		$menu    = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reset the menu the test inspects.
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reset the menu the test inspects.

		Plugin::instance()->register_admin_page();
		_add_post_type_submenus();
		$this->screen()->hide_menu_without_access();
		$slugs = $this->submenu_slugs( Plugin::MENU_SLUG );
		$this->assertNotContains( 'edit.php?post_type=' . SocialPost::TYPE, $slugs, 'WordPress\'s own list is replaced by the Social Posts page.' );

		return in_array( Plugin::POSTS_SLUG, $slugs, true );
	}

	/**
	 * Returns the slugs of a menu's sub-items.
	 *
	 * Read in its own scope so static analysis does not carry over the empty
	 * array the test assigned before the menu was registered.
	 *
	 * @since 0.2.0
	 *
	 * @param string $parent_slug The top-level menu's slug.
	 * @return list<string> Slugs of its sub-items.
	 */
	private function submenu_slugs( string $parent_slug ): array {
		global $submenu;

		$slugs   = array();
		$entries = is_array( $submenu ) && isset( $submenu[ $parent_slug ] ) && is_array( $submenu[ $parent_slug ] ) ? $submenu[ $parent_slug ] : array();
		foreach ( $entries as $entry ) {
			if ( is_array( $entry ) && isset( $entry[2] ) && is_string( $entry[2] ) ) {
				$slugs[] = $entry[2];
			}
		}
		return $slugs;
	}

	/**
	 * Section 4.2, addition 1: WordPress's "Add" screen and button need Create on an account as well as edit_posts.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_adding_a_post_needs_create_on_an_account(): void {
		$account = $this->account();
		$this->grant( $account, 'role', 'author', 'create' );
		$this->grant( $account, 'role', 'editor', 'approve' );
		$this->grant( $account, 'role', 'subscriber', 'create' );

		$type = get_post_type_object( SocialPost::TYPE );
		$this->assertNotNull( $type );
		$this->assertSame( MetaCapabilities::COMPOSE, $type->cap->create_posts );

		$this->assertTrue( user_can( self::factory()->user->create( array( 'role' => 'author' ) ), MetaCapabilities::COMPOSE ) );
		$this->assertFalse( user_can( self::factory()->user->create( array( 'role' => 'editor' ) ), MetaCapabilities::COMPOSE ), 'Approve alone is not Create.' );
		$this->assertFalse( user_can( self::factory()->user->create( array( 'role' => 'subscriber' ) ), MetaCapabilities::COMPOSE ), 'Create without edit_posts is not enough.' );
	}

	/**
	 * Rule: the text of someone else's social post is content. Without edit_others_posts the list holds only the user's own posts.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_list_holds_only_posts_the_user_may_edit(): void {
		$account = $this->account();
		$this->grant( $account, 'role', 'author', 'create' );
		$jane   = self::factory()->user->create( array( 'role' => 'author' ) );
		$bob    = self::factory()->user->create( array( 'role' => 'author' ) );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$mine   = $this->post( $jane, 'Jane writes' );
		$theirs = $this->post( $bob, 'Bob writes' );

		$screen = $this->screen();

		wp_set_current_user( $jane );
		// Any admin screen: the list screen itself now sends everything but the trash to the Social Posts page.
		set_current_screen( 'dashboard' );
		$this->assertSame( array( $mine ), $this->listed( $screen ) );
		$this->assertSame( array(), $screen->views( array( 'all' => '<a>All (2)</a>' ) ), 'Counts of posts the list does not show are left out.' );
		$this->assertSame( 'Jane writes', $screen->title_from_text( '', $mine ) );
		$this->assertSame( '', $screen->title_from_text( '', $theirs ) );

		wp_set_current_user( $editor );
		$listed = $this->listed( $screen );
		sort( $listed );
		$this->assertSame( array( $mine, $theirs ), $listed );
		$this->assertSame( array( 'all' => '<a>All (2)</a>' ), $screen->views( array( 'all' => '<a>All (2)</a>' ) ) );
	}

	/**
	 * Runs the list's query as the current user.
	 *
	 * @since 0.2.0
	 *
	 * @param SocialPostsScreen $screen The screen.
	 * @return list<int> IDs of the listed posts.
	 */
	private function listed( SocialPostsScreen $screen ): array {
		global $wp_the_query;

		$query        = new WP_Query();
		$wp_the_query = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Makes this the main query, as edit.php does.
		add_action( 'pre_get_posts', array( $screen, 'list_own_posts_only' ) );
		$ids = $query->query(
			array(
				'post_type'   => SocialPost::TYPE,
				'post_status' => 'draft',
				'fields'      => 'ids',
			)
		);
		remove_action( 'pre_get_posts', array( $screen, 'list_own_posts_only' ) );

		return array_values( array_map( 'absint', $ids ) );
	}

	/**
	 * The list shows where each post is shared, and offers only the actions that fit a social post.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_list_columns_and_actions(): void {
		$account = $this->account();
		$this->grant( $account, 'role', 'author', 'create' );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$post   = $this->post( $author, 'Hello' );
		$plain  = $this->post( $author, 'Nowhere yet' );
		wp_set_current_user( $author );
		$this->assertTrue( Plugin::instance()->workflow()->create( $post, $account, $author, 'Author' )->is_ok() );

		$screen  = $this->screen();
		$columns = $screen->columns(
			array(
				'cb'     => '<input type="checkbox" />',
				'title'  => 'Title',
				'author' => 'Author',
				'date'   => 'Date',
			)
		);
		$this->assertSame( array( 'cb', 'title', SocialPostsScreen::COLUMN_ACCOUNTS, 'author', 'date' ), array_keys( $columns ) );

		ob_start();
		$screen->render_column( SocialPostsScreen::COLUMN_ACCOUNTS, $post );
		$cell = (string) ob_get_clean();
		$this->assertStringEndsWith( '</svg>Test: Draft', $cell, 'The cell names the account and the state, after the platform icon.' );
		$this->assertStringContainsString( 'aria-label="mock"', $cell );

		ob_start();
		$screen->render_column( SocialPostsScreen::COLUMN_ACCOUNTS, $plain );
		$this->assertStringContainsString( 'Not shared to any account yet', (string) ob_get_clean() );

		$actions = array(
			'edit'                 => 'Edit',
			'inline hide-if-no-js' => 'Quick Edit',
			'trash'                => 'Trash',
			'view'                 => 'Preview',
		);
		$this->assertSame( array( 'edit', 'trash' ), array_keys( $screen->row_actions( $actions, get_post( $post ) ) ) );
		$this->assertSame( $actions, $screen->row_actions( $actions, get_post( self::factory()->post->create() ) ), 'Other post types keep their actions.' );
		$this->assertSame(
			array( 'trash' => 'Move to Trash' ),
			$screen->bulk_actions(
				array(
					'edit'  => 'Edit',
					'trash' => 'Move to Trash',
				)
			)
		);
		$this->assertSame( array(), $screen->post_states( array( 'draft' => 'Draft' ), get_post( $post ) ) );
	}

	/**
	 * Threat 21 still holds with the admin screens on: nothing public, and no core REST route.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_post_type_stays_private(): void {
		$type = get_post_type_object( SocialPost::TYPE );
		$this->assertNotNull( $type );
		$this->assertTrue( $type->show_ui );
		$this->assertSame( Plugin::MENU_SLUG, $type->show_in_menu );
		$this->assertFalse( $type->public );
		$this->assertFalse( $type->publicly_queryable );
		$this->assertFalse( $type->show_in_rest );
		$this->assertTrue( $type->exclude_from_search );
		$this->assertFalse( $type->show_in_nav_menus );
		$this->assertFalse( $type->show_in_admin_bar );
	}
}
