<?php
/**
 * Brings the database schema up to date.
 *
 * See docs/ARCHITECTURE.md, section 2.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Database;

use SocialDispatch\Database\Migrations\ArrangeMedia;
use SocialDispatch\Database\Migrations\AttachRecords;
use SocialDispatch\Database\Migrations\CreateOccurrences;
use SocialDispatch\Database\Migrations\CreateTables;

/**
 * Runs pending migrations in order and records the version reached.
 *
 * @since 0.2.0
 */
final class Migrator {

	/**
	 * Option that stores the schema version.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const VERSION_OPTION = 'socdis_db_version';

	/**
	 * Option held while a request migrates, so two requests never run the same migration at once.
	 *
	 * @since 1.2.0
	 * @var string
	 */
	public const LOCK_OPTION = 'socdis_migration_lock';

	/**
	 * Seconds after which a lock is taken to be left behind by a request that died.
	 *
	 * @since 1.2.0
	 * @var int
	 */
	public const LOCK_SECONDS = 600;

	/**
	 * Every migration, in order.
	 *
	 * @since 0.2.0
	 * @since 1.2.0 Migration 2 gives every share of a post its own record.
	 * @since 2.3.0 Migration 4 turns accounts' own media lists into shared media and arrangements.
	 *
	 * @return list<Migration> The migrations.
	 */
	public static function migrations(): array {
		return array( new CreateTables(), new AttachRecords(), new CreateOccurrences(), new ArrangeMedia() );
	}

	/**
	 * The schema version this code expects.
	 *
	 * @since 0.2.0
	 *
	 * @return int The latest version.
	 */
	public static function latest(): int {
		$latest = 0;
		foreach ( self::migrations() as $migration ) {
			$latest = max( $latest, $migration->version() );
		}
		return $latest;
	}

	/**
	 * The schema version the database has.
	 *
	 * @since 0.2.0
	 *
	 * @return int The installed version; 0 before the first run.
	 */
	public static function installed(): int {
		return Schema::int( get_option( self::VERSION_OPTION, 0 ) );
	}

	/**
	 * Runs every migration newer than the installed version.
	 *
	 * The version is saved after each migration, so a failure part-way leaves
	 * the database at the last completed step and the next run resumes there.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public static function migrate(): void {
		$installed = self::installed();
		foreach ( self::migrations() as $migration ) {
			if ( $migration->version() <= $installed ) {
				continue;
			}
			$migration->up();
			update_option( self::VERSION_OPTION, $migration->version(), true );
			$installed = $migration->version();
		}
	}

	/**
	 * Migrates when the code is newer than the database, for example after an update.
	 *
	 * Runs on every request until it is done, so it takes a lock first:
	 * migration 2 creates records, and two requests at once would create two.
	 *
	 * @since 0.2.0
	 * @since 1.2.0 Takes a lock.
	 *
	 * @return void
	 */
	public static function maybe_migrate(): void {
		if ( self::installed() >= self::latest() || ! self::lock() ) {
			return;
		}
		try {
			// Another request may have finished while this one waited for the lock.
			wp_cache_delete( self::VERSION_OPTION, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			if ( self::installed() < self::latest() ) {
				self::migrate();
			}
		} finally {
			delete_option( self::LOCK_OPTION );
		}
	}

	/**
	 * Takes the migration lock.
	 *
	 * Inserted straight into the options table, because only an insert that
	 * fails on the existing name is atomic; add_option() is not.
	 *
	 * @since 1.2.0
	 *
	 * @return bool True when this request holds the lock.
	 */
	private static function lock(): bool {
		$wpdb = Schema::db();
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$taken = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, self::LOCK_OPTION, (string) time(), 'off' ) ?? '' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- an atomic lock; no API offers one.
			if ( 1 === $taken ) {
				return true;
			}
			$since = Schema::int( $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::LOCK_OPTION ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read past the option cache, which may hold another request's view.
			if ( time() - $since < self::LOCK_SECONDS ) {
				return false;
			}
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, self::LOCK_OPTION, (string) $since ) ?? '' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- clears a lock left by a request that died.
		}
		return false;
	}
}
