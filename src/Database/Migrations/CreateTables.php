<?php
/**
 * Migration 1: creates the four custom tables.
 *
 * Section 2 of docs/ARCHITECTURE.md describes every column.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Database\Migrations;

use SocialDispatch\Database\Migration;
use SocialDispatch\Database\Schema;

/**
 * Creates socdis_accounts, socdis_targets, socdis_grants and socdis_audit_log.
 *
 * @since 0.2.0
 */
final class CreateTables implements Migration {

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @return int 1.
	 */
	#[\Override]
	public function version(): int {
		return 1;
	}

	/**
	 * {@inheritDoc}
	 *
	 * The dbDelta() function is idempotent, so running this again only fills in what is missing.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	#[\Override]
	public function up(): void {
		$wpdb = Schema::db();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset  = $wpdb->get_charset_collate();
		$accounts = Schema::accounts();
		$targets  = Schema::targets();
		$grants   = Schema::grants();
		$audit    = Schema::audit_log();

		// dbDelta() needs this exact layout: one column per line, two spaces after PRIMARY KEY.
		dbDelta(
			"CREATE TABLE {$accounts} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
platform varchar(32) NOT NULL,
label varchar(190) NOT NULL DEFAULT '',
remote_id varchar(190) NOT NULL,
remote_name varchar(190) NOT NULL DEFAULT '',
credentials longtext NULL,
token_expires_at datetime NULL,
status varchar(20) NOT NULL DEFAULT 'active',
settings longtext NULL,
health longtext NULL,
created_by bigint(20) unsigned NOT NULL DEFAULT 0,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY platform_remote (platform,remote_id),
KEY status (status)
) {$charset};
CREATE TABLE {$targets} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
item_id bigint(20) unsigned NOT NULL,
account_id bigint(20) unsigned NOT NULL,
author_id bigint(20) unsigned NOT NULL DEFAULT 0,
author_name varchar(190) NOT NULL DEFAULT '',
last_draft_editor_id bigint(20) unsigned NULL,
state varchar(24) NOT NULL,
override longtext NULL,
scheduled_at datetime NULL,
authorized_by bigint(20) unsigned NULL,
authorized_via varchar(10) NULL,
authorized_hash char(64) NULL,
remote_id varchar(190) NULL,
remote_url varchar(2048) NULL,
remote_state longtext NULL,
attempts smallint(5) unsigned NOT NULL DEFAULT 0,
last_error text NULL,
rejection_comment text NULL,
sent_at datetime NULL,
deleted_at datetime NULL,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY item_account (item_id,account_id),
KEY state (state),
KEY account_id (account_id),
KEY author_id (author_id),
KEY scheduled_at (scheduled_at)
) {$charset};
CREATE TABLE {$grants} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
account_id bigint(20) unsigned NOT NULL,
principal_type varchar(4) NOT NULL,
principal varchar(190) NOT NULL,
action varchar(10) NOT NULL,
granted_by bigint(20) unsigned NOT NULL DEFAULT 0,
created_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY grant_unique (account_id,principal_type,principal,action),
KEY principal (principal_type,principal)
) {$charset};
CREATE TABLE {$audit} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
created_at datetime NOT NULL,
user_id bigint(20) unsigned NOT NULL DEFAULT 0,
user_login varchar(60) NOT NULL DEFAULT '',
event varchar(64) NOT NULL,
account_id bigint(20) unsigned NULL,
target_id bigint(20) unsigned NULL,
item_id bigint(20) unsigned NULL,
result varchar(10) NOT NULL,
context longtext NULL,
ip_hash char(64) NOT NULL DEFAULT '',
PRIMARY KEY  (id),
KEY created_at (created_at),
KEY account_id (account_id),
KEY target_id (target_id),
KEY event (event)
) {$charset};"
		);
	}
}
