<?php
/**
 * Security tests for the admin page.
 *
 * @package SocialDispatch\Tests
 * @since   0.1.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Security;

use SocialDispatch\Access\MetaCapabilities;
use SocialDispatch\Plugin;
use WPDieException;
use WP_UnitTestCase;

/**
 * Example 11 (in part): users without grants get no plugin screens, even by
 * requesting the page directly.
 *
 * @since 0.1.0
 * @group security
 * @covers \SocialDispatch\Plugin::render_admin_page
 */
final class AdminPageAccessTest extends WP_UnitTestCase {

	/**
	 * Provides the roles that must be refused.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, array{string}> Role names.
	 */
	public static function roles_without_access(): array {
		return array(
			'subscriber'  => array( 'subscriber' ),
			'contributor' => array( 'contributor' ),
			'author'      => array( 'author' ),
			'editor'      => array( 'editor' ),
		);
	}

	/**
	 * Rendering the page directly is refused with a 403, not just hidden.
	 *
	 * @since 0.1.0
	 * @dataProvider roles_without_access
	 *
	 * @param string $role Role of the requesting user.
	 * @return void
	 */
	public function test_direct_page_render_is_refused( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );

		$this->expectException( WPDieException::class );
		Plugin::instance()->render_admin_page();
	}

	/**
	 * Rule (section 4.4): the plugin's script is offered only where it has a screen and only to its users. Someone with no grant gets none on the Dashboard or on a post's screens, and a hook suffix that is no text (other code firing WordPress's hook its own way) loads nothing instead of stopping the page with an error.
	 *
	 * @since 2.0.0
	 * @covers \SocialDispatch\Plugin::enqueue_admin_assets
	 *
	 * @return void
	 */
	public function test_outsiders_and_odd_hooks_get_no_script(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertFalse( current_user_can( MetaCapabilities::USE_PLUGIN ) );

		foreach ( array( 'index.php', 'post.php', 'post-new.php', 'edit.php', '', null, 7, array( 'index.php' ) ) as $suffix ) {
			Plugin::instance()->enqueue_admin_assets( $suffix );
			$this->assertFalse( wp_script_is( Plugin::SCRIPT_HANDLE, 'enqueued' ), (string) wp_json_encode( $suffix ) );
		}
	}

	/**
	 * The menu entry requires the plugin's use capability, which users without grants lack.
	 *
	 * WordPress records every add_menu_page() call and hides entries whose
	 * stored capability the user lacks, so the rule to protect is that the
	 * stored capability is socdis_use_plugin, which map_meta_cap grants only
	 * to settings managers and grant holders (section 4.4).
	 *
	 * @since 0.1.0
	 * @since 0.2.0 The menu capability is socdis_use_plugin.
	 *
	 * @return void
	 */
	public function test_menu_requires_settings_capability(): void {
		global $menu;

		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $subscriber );
		set_current_screen( 'dashboard' );
		$menu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reset the menu the test inspects.

		Plugin::instance()->register_admin_page();

		$capabilities = $this->menu_capabilities( Plugin::MENU_SLUG );

		$this->assertSame( array( MetaCapabilities::USE_PLUGIN ), $capabilities );
		$this->assertFalse( user_can( $subscriber, MetaCapabilities::USE_PLUGIN ) );
		$this->assertTrue( user_can( self::factory()->user->create( array( 'role' => 'administrator' ) ), MetaCapabilities::USE_PLUGIN ) );
	}

	/**
	 * Returns the capability stored for each top-level menu entry with a slug.
	 *
	 * Read in its own scope so static analysis does not carry over the empty
	 * array the test assigned before the menu was registered.
	 *
	 * @since 0.1.0
	 *
	 * @param string $slug Menu slug to look for.
	 * @return list<string> Capabilities of the matching entries.
	 */
	private function menu_capabilities( string $slug ): array {
		global $menu;

		$capabilities = array();
		if ( ! is_array( $menu ) ) {
			return $capabilities;
		}

		foreach ( $menu as $entry ) {
			if ( is_array( $entry ) && isset( $entry[1], $entry[2] ) && $slug === $entry[2] && is_string( $entry[1] ) ) {
				$capabilities[] = $entry[1];
			}
		}

		return $capabilities;
	}
}
