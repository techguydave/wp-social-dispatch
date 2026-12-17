<?php
/**
 * Reads and writes the socdis_grants table.
 *
 * See docs/ARCHITECTURE.md, sections 2 and 4.1.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Grants;

use SocialDispatch\Database\Schema;
use SocialDispatch\Permissions\GrantSource;

/**
 * Grant storage. Only GrantService writes, after its permission check.
 *
 * @since 0.2.0
 */
final class GrantRepository implements GrantSource {

	/**
	 * Rows already read in this request, by account.
	 *
	 * @since 0.2.0
	 * @var array<int, list<array{principal_type: string, principal: string, action: string}>>
	 */
	private array $cache = array();

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param int $account_id The account.
	 * @return list<array{principal_type: string, principal: string, action: string}> The rows.
	 */
	public function grants_for_account( int $account_id ): array {
		$wpdb = Schema::db();
		if ( isset( $this->cache[ $account_id ] ) ) {
			return $this->cache[ $account_id ];
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT principal_type, principal, action FROM %i WHERE account_id = %d ORDER BY id', Schema::grants(), $account_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table; cached per request above.
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'principal_type' => is_string( $row['principal_type'] ?? null ) ? $row['principal_type'] : '',
				'principal'      => is_string( $row['principal'] ?? null ) ? $row['principal'] : '',
				'action'         => is_string( $row['action'] ?? null ) ? $row['action'] : '',
			);
		}
		$this->cache[ $account_id ] = $out;
		return $out;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param int      $user_id The user.
	 * @param string[] $roles   The user's roles.
	 * @return list<int> Account IDs.
	 */
	public function accounts_granted_to( int $user_id, array $roles ): array {
		$wpdb = Schema::db();
		if ( array() === $roles ) {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT account_id FROM %i WHERE principal_type = 'user' AND principal = %s", Schema::grants(), (string) $user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
		} else {
			$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
				$wpdb->prepare(
					"SELECT DISTINCT account_id FROM %i WHERE ( principal_type = 'user' AND principal = %s ) OR ( principal_type = 'role' AND principal IN (" . implode( ', ', array_fill( 0, count( $roles ), '%s' ) ) . ') )',
					array_merge( array( Schema::grants(), (string) $user_id ), $roles )
				)
			);
		}
		return array_values( array_map( 'absint', is_array( $ids ) ? $ids : array() ) );
	}

	/**
	 * Adds a grant; an existing identical grant is left as it is.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $account_id     The account.
	 * @param string $principal_type 'role' or 'user'.
	 * @param string $principal      Role slug or user ID.
	 * @param string $action         Action name.
	 * @param int    $granted_by     The granting user.
	 * @return bool True when a new row was added.
	 */
	public function add( int $account_id, string $principal_type, string $principal, string $action, int $granted_by ): bool {
		$wpdb = Schema::db();
		unset( $this->cache[ $account_id ] );
		$added = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (account_id, principal_type, principal, action, granted_by, created_at) VALUES (%d, %s, %s, %s, %d, %s)', Schema::grants(), $account_id, $principal_type, $principal, $action, $granted_by, Schema::to_datetime( time() ) ) ?? '' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
		return 1 === $added;
	}

	/**
	 * Removes a grant.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $account_id     The account.
	 * @param string $principal_type 'role' or 'user'.
	 * @param string $principal      Role slug or user ID.
	 * @param string $action         Action name.
	 * @return bool True when a row was removed.
	 */
	public function remove( int $account_id, string $principal_type, string $principal, string $action ): bool {
		$wpdb = Schema::db();
		unset( $this->cache[ $account_id ] );
		$removed = $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
			Schema::grants(),
			array(
				'account_id'     => $account_id,
				'principal_type' => $principal_type,
				'principal'      => $principal,
				'action'         => $action,
			),
			array( '%d', '%s', '%s', '%s' )
		);
		return 1 === $removed;
	}

	/**
	 * Whether anyone has been given a right on any account, as a role or by name.
	 *
	 * @since 2.1.0
	 *
	 * @return bool True when the grants table holds a row.
	 */
	public function any(): bool {
		$wpdb = Schema::db();
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', Schema::grants() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
	}

	/**
	 * The users who have a grant of their own on any account.
	 *
	 * @since 2.0.1
	 *
	 * @return list<int> User IDs, lowest first.
	 */
	public function granted_users(): array {
		$wpdb = Schema::db();
		$ids  = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT principal FROM %i WHERE principal_type = 'user'", Schema::grants() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
		$ids  = array_values( array_filter( array_map( 'absint', is_array( $ids ) ? $ids : array() ) ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * Removes every user grant of a user who was deleted, or taken off the site.
	 *
	 * @since 0.2.0
	 *
	 * @param int $user_id The user.
	 * @return void
	 */
	public function remove_user( int $user_id ): void {
		$wpdb        = Schema::db();
		$this->cache = array();
		$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
			Schema::grants(),
			array(
				'principal_type' => 'user',
				'principal'      => (string) $user_id,
			),
			array( '%s', '%s' )
		);
	}
}
