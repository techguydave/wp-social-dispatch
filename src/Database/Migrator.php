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
	 * Every migration, in order.
	 *
	 * @since 0.2.0
	 *
	 * @return list<Migration> The migrations.
	 */
	public static function migrations(): array {
		return array( new CreateTables() );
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
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public static function maybe_migrate(): void {
		if ( self::installed() < self::latest() ) {
			self::migrate();
		}
	}
}
