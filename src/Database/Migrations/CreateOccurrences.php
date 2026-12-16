<?php
/**
 * Migration 3: the table of event dates.
 *
 * @package SocialDispatch
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Database\Migrations;

use SocialDispatch\Database\Migration;
use SocialDispatch\Database\Schema;

/**
 * Creates `socdis_event_occurrences` (docs/ARCHITECTURE.md, section 13).
 *
 * A target on an events account makes one event on its platform per date:
 * one for a single event, several for a repeating one. Each is a row here,
 * with the platform's ID of that event. Nothing existing changes.
 *
 * @since 2.0.0
 */
final class CreateOccurrences implements Migration {

	/**
	 * The schema version this migration brings the site to.
	 *
	 * @since 2.0.0
	 *
	 * @return int 3.
	 */
	public function version(): int {
		return 3;
	}

	/**
	 * Creates the table.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function up(): void {
		$wpdb = Schema::db();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset     = $wpdb->get_charset_collate();
		$occurrences = Schema::occurrences();

		// dbDelta() needs this exact layout: one column per line, two spaces after PRIMARY KEY.
		dbDelta(
			"CREATE TABLE {$occurrences} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
target_id bigint(20) unsigned NOT NULL,
occurrence_key varchar(40) NOT NULL,
starts_at datetime NOT NULL,
ends_at datetime NOT NULL,
remote_id varchar(190) NULL,
remote_url varchar(2048) NULL,
status varchar(20) NOT NULL DEFAULT 'live',
content_hash char(64) NOT NULL DEFAULT '',
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY target_occurrence (target_id,occurrence_key),
KEY status (status)
) {$charset};"
		);
	}
}
