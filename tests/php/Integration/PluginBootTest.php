<?php
/**
 * Integration tests for plugin activation and boot.
 *
 * @package SocialDispatch\Tests
 * @since   0.1.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration;

use SocialDispatch\Plugin;
use WP_UnitTestCase;

/**
 * Protects activation and the admin shell inside a real WordPress.
 *
 * @since 0.1.0
 * @group integration
 * @covers \SocialDispatch\Plugin
 */
final class PluginBootTest extends WP_UnitTestCase {

	/**
	 * Activation gives administrators the global settings capability.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function test_activation_grants_settings_capability_to_administrators(): void {
		$role = get_role( 'administrator' );
		$this->assertNotNull( $role );
		$this->assertTrue( $role->has_cap( Plugin::CAP_MANAGE_SETTINGS ) );

		foreach ( array( 'editor', 'author', 'contributor', 'subscriber' ) as $name ) {
			$other = get_role( $name );
			$this->assertNotNull( $other );
			$this->assertFalse( $other->has_cap( Plugin::CAP_MANAGE_SETTINGS ), $name );
		}
	}

	/**
	 * Booting twice must not register hooks twice.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function test_boot_is_idempotent(): void {
		$before = did_action( 'socdis_booted' );
		Plugin::instance()->boot();
		$this->assertSame( $before, did_action( 'socdis_booted' ) );
		// Priority 9: ahead of WordPress adding the Social Posts sub-item.
		$this->assertSame( 9, has_action( 'admin_menu', array( Plugin::instance(), 'register_admin_page' ) ) );
	}
}
