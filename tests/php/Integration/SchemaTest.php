<?php
/**
 * Integration tests for the database schema.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration;

use SocialDispatch\Database\Migrator;
use SocialDispatch\Database\Schema;
use WP_UnitTestCase;

/**
 * Protects the data model in ARCHITECTURE.md section 2.
 *
 * @since 0.2.0
 * @group integration
 * @covers \SocialDispatch\Database\Migrator
 * @covers \SocialDispatch\Database\Migrations\CreateTables
 * @covers \SocialDispatch\Database\Schema
 */
final class SchemaTest extends WP_UnitTestCase {

	/**
	 * Section 2: activation creates the four tables and records the schema version.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_activation_creates_tables(): void {
		$wpdb = Schema::db();
		foreach ( Schema::all() as $table ) {
			$this->assertSame( $table, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema check.
		}
		$this->assertSame( Migrator::latest(), Migrator::installed() );
		$this->assertGreaterThan( 0, Migrator::latest() );
	}

	/**
	 * Section 2: the unique keys that make target creation and claims safe exist.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_unique_keys(): void {
		$wpdb = Schema::db();
		$keys = array(
			Schema::targets()     => 'item_account',
			Schema::accounts()    => 'platform_remote',
			Schema::grants()      => 'grant_unique',
			// Since 2.0.0: one row per date of an event on a target, so a date is never made twice.
			Schema::occurrences() => 'target_occurrence',
		);
		foreach ( $keys as $table => $key ) {
			$row = $wpdb->get_row( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, $key ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema check.
			$this->assertIsArray( $row, $key );
			$this->assertEquals( 0, $row['Non_unique'], $key );
		}
	}

	/**
	 * Rule: running migrations again changes nothing and keeps the version.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_migrations_are_idempotent(): void {
		Migrator::maybe_migrate();
		Migrator::migrate();
		$this->assertSame( Migrator::latest(), Migrator::installed() );
	}
}
