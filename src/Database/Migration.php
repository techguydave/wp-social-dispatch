<?php
/**
 * One numbered schema change.
 *
 * See docs/ARCHITECTURE.md, section 2: migrations are numbered classes run in
 * order, tracked by the `socdis_db_version` option.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Database;

/**
 * A schema migration.
 *
 * @since 0.2.0
 */
interface Migration {

	/**
	 * The version this migration brings the schema to.
	 *
	 * @since 0.2.0
	 *
	 * @return int The version number.
	 */
	public function version(): int;

	/**
	 * Applies the change. Must be safe to run again after a partial failure.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function up(): void;
}
