<?php
/**
 * Security tests for the Phase 7 screens.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Security;

use SocialDispatch\Access\MetaCapabilities;
use SocialDispatch\Adapters\Data;
use SocialDispatch\Admin\DashboardWidget;
use SocialDispatch\Admin\HelpTabs;
use SocialDispatch\Admin\PlatformIcons;
use SocialDispatch\Admin\SharedTo;
use SocialDispatch\Database\Schema;
use SocialDispatch\Plugin;
use SocialDispatch\PostTypes\SocialPost;
use SocialDispatch\Support\RateLimiter;
use SocialDispatch\Tests\Integration\IntegrationTestCase;
use WPDieException;

/**
 * Protects who may reach the accounts, audit log and calendar screens and their routes (section 4.4, threats 1, 18 and 19), what the "Shared to" column shows, and who gets the Dashboard widget.
 *
 * @since 0.2.0
 * @group security
 * @covers \SocialDispatch\Plugin
 * @covers \SocialDispatch\Rest\AuditController
 * @covers \SocialDispatch\Rest\GrantsController::batch
 * @covers \SocialDispatch\Admin\SharedTo
 * @covers \SocialDispatch\Admin\PlatformIcons
 * @covers \SocialDispatch\Admin\HelpTabs
 * @covers \SocialDispatch\Admin\DashboardWidget
 */
final class ScreensSecurityTest extends IntegrationTestCase {

	/**
	 * Creates a user.
	 *
	 * @since 0.2.0
	 *
	 * @param string $role The role.
	 * @return int The user ID.
	 */
	private function user( string $role ): int {
		return self::factory()->user->create( array( 'role' => $role ) );
	}

	/**
	 * A save of the permissions screen that would hand out every right.
	 *
	 * @since 0.2.0
	 *
	 * @param int $account The account.
	 * @param int $user_id Who would get the right.
	 * @return array<string, mixed> The request body.
	 */
	private static function save( int $account, int $user_id ): array {
		return array(
			'accounts' => array(
				array(
					'id'    => $account,
					'label' => 'Taken over',
				),
			),
			'grants'   => array(
				array(
					'account_id'     => $account,
					'principal_type' => 'user',
					'principal'      => (string) $user_id,
					'action'         => 'send',
					'granted'        => true,
				),
			),
		);
	}

	/**
	 * Returns the capability stored for each sub-item of the plugin's menu.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, string> Page slug to capability.
	 */
	private static function submenu_capabilities(): array {
		global $submenu;

		$capabilities = array();
		$entries      = is_array( $submenu ) && is_array( $submenu[ Plugin::MENU_SLUG ] ?? null ) ? $submenu[ Plugin::MENU_SLUG ] : array();
		foreach ( $entries as $entry ) {
			if ( is_array( $entry ) && is_string( $entry[1] ?? null ) && is_string( $entry[2] ?? null ) ) {
				$capabilities[ $entry[2] ] = $entry[1];
			}
		}
		return $capabilities;
	}

	/**
	 * Empties the admin menu the tests inspect.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	private static function reset_submenu(): void {
		global $menu, $submenu;

		$menu    = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reset the menu the test inspects.
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reset the menu the test inspects.
	}

	/**
	 * Threat 1: a grant holder who is not a settings manager cannot save the permissions screen; the attempt is audited and nothing changes.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_batch_save_is_refused_and_audited_for_non_managers(): void {
		$account = $this->account();
		$editor  = $this->user( 'editor' );
		$this->grant( $account, 'user', (string) $editor, 'create', 'approve' );

		$this->assertSame( 403, $this->rest( $editor, 'POST', '/grants/batch', self::save( $account, $editor ) )->get_status() );
		$this->assertSame( 401, $this->rest( 0, 'POST', '/grants/batch', self::save( $account, $editor ) )->get_status() );

		$stored = Plugin::instance()->accounts()->find( $account );
		$this->assertNotNull( $stored );
		$this->assertSame( 'Test', $stored->label );
		Plugin::instance()->resolver()->flush();
		$this->assertEqualsCanonicalizing( array( 'view', 'create', 'approve' ), Plugin::instance()->resolver()->effective( $editor, $account )->names() );
		$this->assertContains(
			array(
				'event'  => 'grant.change',
				'result' => 'denied',
			),
			$this->audit_events()
		);
	}

	/**
	 * Threat 18: saves of the permissions screen count against the same per-user limit as single grant changes.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_batch_save_is_rate_limited(): void {
		$account = $this->account();
		$admin   = $this->user( 'administrator' );
		$limit   = RateLimiter::limit( RateLimiter::GRANTS );
		for ( $i = 0; $i < $limit; $i++ ) {
			$this->assertSame( 200, $this->rest( $admin, 'POST', '/grants/batch', array() )->get_status() );
		}
		$this->assertSame( 429, $this->rest( $admin, 'POST', '/grants/batch', self::save( $account, $admin ) )->get_status() );

		$stored = Plugin::instance()->accounts()->find( $account );
		$this->assertNotNull( $stored );
		$this->assertSame( 'Test', $stored->label, 'A save over the limit applies nothing.' );
		$this->assertContains(
			array(
				'event'  => 'rate_limited',
				'result' => 'denied',
			),
			$this->audit_events()
		);
	}

	/**
	 * Threat 19: only users with the Administrator role read the audit log, whatever rights or capabilities others hold, and no method changes it.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_audit_log_is_for_administrators_and_read_only(): void {
		$account = $this->account();
		$editor  = $this->user( 'editor' );
		$this->grant( $account, 'user', (string) $editor, 'create', 'send', 'approve', 'manage', 'delete' );
		$manager = $this->user( 'editor' );
		$granted = get_userdata( $manager );
		$this->assertNotFalse( $granted );
		$granted->add_cap( Plugin::CAP_MANAGE_SETTINGS );

		$this->assertSame( 403, $this->rest( $editor, 'GET', '/audit' )->get_status() );
		$this->assertSame( 403, $this->rest( $manager, 'GET', '/audit' )->get_status(), 'Being given the settings capability does not open the log.' );
		$this->assertSame( 401, $this->rest( 0, 'GET', '/audit' )->get_status() );
		$this->assertFalse( user_can( $manager, MetaCapabilities::VIEW_AUDIT ) );
		$this->assertTrue( user_can( $manager, Plugin::CAP_MANAGE_SETTINGS ) );

		wp_set_current_user( $manager );
		try {
			Plugin::instance()->render_audit_page();
			$this->fail( 'The audit log screen must refuse a settings manager who is not an administrator.' );
		} catch ( WPDieException $refused ) {
			$this->assertStringContainsString( 'not allowed', $refused->getMessage() );
		}

		$admin = $this->user( 'administrator' );
		$this->assertTrue( user_can( $admin, MetaCapabilities::VIEW_AUDIT ) );
		$this->assertSame( 200, $this->rest( $admin, 'GET', '/audit' )->get_status() );
		foreach ( array( 'POST', 'PUT', 'PATCH', 'DELETE' ) as $method ) {
			$this->assertSame( 404, $this->rest( $admin, $method, '/audit' )->get_status(), $method . ' has no handler.' );
		}
	}

	/**
	 * Rule: the address the audit log sorts by is one of a fixed list; anything else is refused before it reaches the query.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_audit_log_sort_column_is_from_a_fixed_list(): void {
		$admin = $this->user( 'administrator' );
		$this->assertSame( 400, $this->rest( $admin, 'GET', '/audit', array( 'orderby' => 'context; DROP TABLE x' ) )->get_status() );
		$this->assertSame( 400, $this->rest( $admin, 'GET', '/audit', array( 'order' => 'sideways' ) )->get_status() );
		$this->assertSame( 200, $this->rest( $admin, 'GET', '/audit', array( 'platform' => "mock' OR '1'='1" ) )->get_status() );
		$this->assertSame( 0, self::body( $this->rest( $admin, 'GET', '/audit', array( 'platform' => "mock' OR '1'='1" ) ) )['total'] ?? null );
	}

	/**
	 * Section 4.4: the accounts screen needs the settings capability and the audit log the Administrator role, in the menu and on a direct request; the dashboard and the calendar need only the right to use the plugin.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_screens_require_their_capability(): void {
		$account = $this->account();
		$editor  = $this->user( 'editor' );
		$this->grant( $account, 'user', (string) $editor, 'create' );
		wp_set_current_user( $editor );
		set_current_screen( 'dashboard' );
		self::reset_submenu();

		Plugin::instance()->register_admin_page();
		Plugin::instance()->register_more_pages();

		$this->assertSame(
			array(
				Plugin::MENU_SLUG     => MetaCapabilities::USE_PLUGIN,
				Plugin::POSTS_SLUG    => MetaCapabilities::USE_PLUGIN,
				'post-new.php?post_type=' . SocialPost::TYPE => MetaCapabilities::COMPOSE,
				Plugin::CALENDAR_SLUG => MetaCapabilities::USE_PLUGIN,
			),
			self::submenu_capabilities(),
			'WordPress leaves out sub-items whose capability the user lacks.'
		);

		ob_start();
		Plugin::instance()->render_calendar_page();
		$this->assertStringContainsString( 'data-screen="calendar"', (string) ob_get_clean(), 'A grant holder may open the calendar.' );

		ob_start();
		Plugin::instance()->render_dashboard_page();
		$this->assertStringContainsString( 'data-screen="dashboard"', (string) ob_get_clean(), 'A grant holder may open the dashboard.' );

		try {
			Plugin::instance()->render_accounts_page();
			$this->fail( 'The accounts screen must refuse a user without the settings capability.' );
		} catch ( WPDieException $refused ) {
			$this->assertStringContainsString( 'not allowed', $refused->getMessage() );
		}
		try {
			Plugin::instance()->render_audit_page();
			$this->fail( 'The audit log screen must refuse a user without the settings capability.' );
		} catch ( WPDieException $refused ) {
			$this->assertStringContainsString( 'not allowed', $refused->getMessage() );
		}

		wp_set_current_user( $this->user( 'administrator' ) );
		self::reset_submenu();
		Plugin::instance()->register_admin_page();
		Plugin::instance()->register_more_pages();
		$this->assertSame(
			array(
				Plugin::MENU_SLUG     => MetaCapabilities::USE_PLUGIN,
				Plugin::POSTS_SLUG    => MetaCapabilities::USE_PLUGIN,
				'post-new.php?post_type=' . SocialPost::TYPE => MetaCapabilities::COMPOSE,
				Plugin::CALENDAR_SLUG => MetaCapabilities::USE_PLUGIN,
				Plugin::ACCOUNTS_SLUG => Plugin::CAP_MANAGE_SETTINGS,
				Plugin::AUDIT_SLUG    => MetaCapabilities::VIEW_AUDIT,
			),
			self::submenu_capabilities()
		);
	}

	/**
	 * Rule: the menu shows how many posts wait for the user's approval beside "Social Posts", and the top-level title stays plain so the screens keep their hook names.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_menu_bubble_counts_posts_waiting_for_approval(): void {
		$account  = $this->account();
		$author   = $this->user( 'author' );
		$approver = $this->user( 'editor' );
		$this->grant( $account, 'user', (string) $author, 'create' );
		$this->grant( $account, 'user', (string) $approver, 'approve' );
		$post = self::factory()->post->create( array( 'post_author' => $author ) );
		$this->rest( $author, 'POST', '/items/' . $post . '/targets', array( 'account_id' => $account ) );
		$this->rest( $author, 'POST', '/items/' . $post . '/publish' );

		wp_set_current_user( $approver );
		set_current_screen( 'dashboard' );
		self::reset_submenu();
		Plugin::instance()->register_admin_page();

		$titles = self::menu_titles();
		$this->assertSame( 'Social Dispatch', $titles['menu'] );
		$this->assertStringContainsString( 'Social Posts <span class="awaiting-mod count-1">', $titles['queue'] );
		$this->assertStringContainsString( '1 post waiting for your approval', $titles['queue'] );
	}

	/**
	 * Reads the titles of the plugin's top-level menu entry and of its Social Posts sub-item.
	 *
	 * Read in its own scope so static analysis does not carry over the empty
	 * arrays the test assigned before the menu was registered.
	 *
	 * @since 0.2.0
	 *
	 * @return array{menu: string, queue: string} The titles; '' when missing.
	 */
	private static function menu_titles(): array {
		global $menu, $submenu;

		$titles = array(
			'menu'  => '',
			'queue' => '',
		);
		foreach ( is_array( $menu ) ? $menu : array() as $entry ) {
			if ( is_array( $entry ) && Plugin::MENU_SLUG === ( $entry[2] ?? null ) && is_string( $entry[0] ?? null ) ) {
				$titles['menu'] = $entry[0];
			}
		}
		$entries = is_array( $submenu ) && is_array( $submenu[ Plugin::MENU_SLUG ] ?? null ) ? $submenu[ Plugin::MENU_SLUG ] : array();
		foreach ( $entries as $entry ) {
			if ( is_array( $entry ) && Plugin::POSTS_SLUG === ( $entry[2] ?? null ) && is_string( $entry[0] ?? null ) ) {
				$titles['queue'] = $entry[0];
			}
		}
		return $titles;
	}

	/**
	 * Section 4.4: users without grants get no "Shared to" column, and the cell says nothing about a post the user may not edit.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_shared_to_column_follows_visibility(): void {
		$account = $this->account();
		$author  = $this->user( 'author' );
		$other   = $this->user( 'author' );
		$this->grant( $account, 'user', (string) $author, 'create' );
		$this->grant( $account, 'user', (string) $other, 'create' );
		$post = self::factory()->post->create( array( 'post_author' => $author ) );
		$this->rest( $author, 'POST', '/items/' . $post . '/targets', array( 'account_id' => $account ) );
		$column = Plugin::instance()->shared_to();

		wp_set_current_user( $this->user( 'editor' ) );
		$column->register();
		$this->assertFalse( has_filter( 'manage_post_posts_columns', array( $column, 'columns' ) ), 'No grants, no column.' );

		wp_set_current_user( $author );
		$column->register();
		$this->assertNotFalse( has_filter( 'manage_post_posts_columns', array( $column, 'columns' ) ) );
		$this->assertSame(
			array( 'title', SharedTo::COLUMN, 'date' ),
			array_keys(
				$column->columns(
					array(
						'title' => 'Title',
						'date'  => 'Date',
					)
				)
			)
		);

		ob_start();
		$column->render_column( SharedTo::COLUMN, $post );
		$this->assertStringEndsWith( '</svg>Test: Draft', (string) ob_get_clean() );

		ob_start();
		$column->render_column( 'title', $post );
		$this->assertSame( '', ob_get_clean(), 'Other columns are left alone.' );

		wp_set_current_user( $other );
		ob_start();
		$column->render_column( SharedTo::COLUMN, $post );
		$cell = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'Test', $cell, 'Another author\'s post shows no accounts.' );
		$this->assertStringNotContainsString( 'Draft', $cell );
	}

	/**
	 * Rule: account labels are escaped where the "Shared to" cell prints them.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_shared_to_cell_escapes_the_label(): void {
		$account = $this->account();
		$author  = $this->user( 'author' );
		$this->grant( $account, 'user', (string) $author, 'create' );
		$this->assertTrue( Plugin::instance()->accounts()->update( $account, '<b>Bold</b> & co', array() ) );
		$post = self::factory()->post->create( array( 'post_author' => $author ) );
		$this->rest( $author, 'POST', '/items/' . $post . '/targets', array( 'account_id' => $account ) );

		wp_set_current_user( $author );
		ob_start();
		Plugin::instance()->shared_to()->render_column( SharedTo::COLUMN, $post );
		$cell = (string) ob_get_clean();
		$this->assertStringNotContainsString( '<b>', $cell );
		$this->assertStringContainsString( '&lt;b&gt;Bold&lt;/b&gt; &amp; co: Draft', $cell );
	}

	/**
	 * Section 4.4: the link to the post on its platform is part of a target's content, so the "Shared to" cell shows it only to users who may view that, only for an https address, and not once the post is deleted.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_shared_to_links_the_live_post_for_those_who_may_view_it(): void {
		$account = $this->account();
		$author  = $this->user( 'author' );
		$editor  = $this->user( 'editor' );
		$this->grant( $account, 'user', (string) $author, 'create' );
		// A right on another account opens the plugin, and none on this one shows its content (since 2.1.0 every right includes View).
		$this->grant( $this->account( 'page-2' ), 'user', (string) $editor, 'approve' );
		$post   = self::factory()->post->create( array( 'post_author' => $author ) );
		$body   = self::body( $this->rest( $author, 'POST', '/items/' . $post . '/targets', array( 'account_id' => $account ) ) );
		$target = Data::int( $body, 'targets', '0', 'id' );
		$column = Plugin::instance()->shared_to();

		$this->set_live( $target, 'sent', 'https://social.example/p/1?a=1&b=2' );
		wp_set_current_user( $author );
		ob_start();
		$column->render_column( SharedTo::COLUMN, $post );
		$this->assertStringContainsString( '<a href="https://social.example/p/1?a=1&#038;b=2" target="_blank" rel="noopener noreferrer">View post', (string) ob_get_clean() );

		// An editor may edit this post in WordPress but, with no right on its account, not view a sent target's content.
		wp_set_current_user( $editor );
		ob_start();
		$column->render_column( SharedTo::COLUMN, $post );
		$cell = (string) ob_get_clean();
		$this->assertStringContainsString( 'Test: Sent', $cell );
		$this->assertStringNotContainsString( 'social.example', $cell );

		wp_set_current_user( $author );
		$this->set_live( $target, 'sent', 'javascript:alert(1)' );
		ob_start();
		$column->render_column( SharedTo::COLUMN, $post );
		$this->assertStringNotContainsString( '<a ', (string) ob_get_clean(), 'Only an https address is linked.' );

		$this->set_live( $target, 'deleted', 'https://social.example/p/1' );
		ob_start();
		$column->render_column( SharedTo::COLUMN, $post );
		$this->assertStringNotContainsString( '<a ', (string) ob_get_clean(), 'A deleted post has nothing to link to.' );
	}

	/**
	 * Puts a target in a state with an address on its platform, as a finished send job would.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $target The target.
	 * @param string $state  The state.
	 * @param string $url    The address of the post on the platform.
	 * @return void
	 */
	private function set_live( int $target, string $state, string $url ): void {
		$wpdb = Schema::db();
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test setup in the plugin's own table.
			Schema::targets(),
			array(
				'state'      => $state,
				'remote_url' => $url,
			),
			array( 'id' => $target )
		);
	}

	/**
	 * Rule: every platform has a bundled icon made of path data only, and an unknown platform gets the generic shape, so no icon is loaded from another host or carries markup.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_platform_icons_are_bundled_path_data(): void {
		foreach ( array( 'facebook', 'instagram', 'threads', 'bluesky', 'discord', 'mock', PlatformIcons::FALLBACK ) as $platform ) {
			$this->assertMatchesRegularExpression( '/^[A-Za-z0-9 .,\-]+$/', PlatformIcons::path( $platform ), $platform );
		}
		$this->assertNotSame( PlatformIcons::path( PlatformIcons::FALLBACK ), PlatformIcons::path( 'discord' ) );
		$this->assertSame( PlatformIcons::path( PlatformIcons::FALLBACK ), PlatformIcons::path( 'a-platform-added-later' ) );

		ob_start();
		PlatformIcons::render( 'discord', 'Discord "server"' );
		$svg = (string) ob_get_clean();
		$this->assertStringContainsString( 'aria-label="Discord &quot;server&quot;"', $svg );
		$this->assertStringNotContainsString( 'http', str_replace( 'http://www.w3.org/2000/svg', '', $svg ), 'Nothing is loaded from another host.' );
	}

	/**
	 * Rule: each of the plugin's screens has Help tabs, and the accounts screen explains the rights and the different-approver setting.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_every_screen_has_help_tabs(): void {
		$this->assertSame( array( 'overview', 'states', 'rights' ), array_keys( HelpTabs::tabs( 'queue' ) ) );
		$this->assertSame( array( 'overview', 'states' ), array_keys( HelpTabs::tabs( 'calendar' ) ) );
		$this->assertSame( array( 'overview', 'rights', 'approver' ), array_keys( HelpTabs::tabs( 'accounts' ) ) );
		$this->assertSame( array( 'overview' ), array_keys( HelpTabs::tabs( 'audit' ) ) );
		$this->assertSame( array( 'overview', 'states' ), array_keys( HelpTabs::tabs( 'dashboard' ) ) );
		$this->assertSame( array(), HelpTabs::tabs( 'no-such-screen' ) );

		set_current_screen( 'toplevel_page_social-dispatch' );
		HelpTabs::add( 'accounts' );
		$tab = get_current_screen()?->get_help_tab( 'socdis-help-rights' );
		$this->assertIsArray( $tab );
		$this->assertStringContainsString( '<p>Create:', is_string( $tab['content'] ?? null ) ? $tab['content'] : '' );
	}

	/**
	 * Section 4.4: users with no grants see nothing of the plugin, so only users of the plugin get the Dashboard widget and its script, and only on the Dashboard.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public function test_dashboard_widget_is_only_for_users_of_the_plugin(): void {
		require_once ABSPATH . 'wp-admin/includes/dashboard.php';
		$account = $this->account();
		$author  = $this->user( 'author' );
		$this->grant( $account, 'user', (string) $author, 'create' );
		$widget = new DashboardWidget();
		set_current_screen( 'dashboard' );

		$boxes = static function (): array {
			$all = $GLOBALS['wp_meta_boxes'] ?? null;
			return Data::arr( is_array( $all ) ? $all : array(), 'dashboard', 'normal', 'core' );
		};

		wp_set_current_user( $this->user( 'editor' ) );
		$widget->add();
		$this->assertArrayNotHasKey( DashboardWidget::ID, $boxes(), 'No grants, no widget.' );
		$this->assertFalse( DashboardWidget::wanted( 'index.php' ), 'No grants, no script on the Dashboard.' );

		wp_set_current_user( $author );
		$widget->add();
		$this->assertArrayHasKey( DashboardWidget::ID, $boxes() );
		$this->assertTrue( DashboardWidget::wanted( 'index.php' ) );
		$this->assertFalse( DashboardWidget::wanted( 'edit.php' ), 'The script is loaded on the Dashboard only.' );

		ob_start();
		$widget->render();
		$shell = (string) ob_get_clean();
		$this->assertStringContainsString( 'id="' . DashboardWidget::ROOT . '"', $shell );
		$this->assertStringContainsString( 'page=' . Plugin::MENU_SLUG, $shell, 'The shell links to the plugin before its script runs.' );
	}
}
