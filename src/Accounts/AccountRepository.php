<?php
/**
 * Reads and writes the socdis_accounts table.
 *
 * See docs/ARCHITECTURE.md, sections 2 and 7.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Accounts;

use SocialDispatch\Crypto\Cipher;
use SocialDispatch\Crypto\CryptoException;
use SocialDispatch\Crypto\Scrubber;
use SocialDispatch\Crypto\Secret;
use SocialDispatch\Database\Schema;

/**
 * Account storage. Credentials are encrypted on write and decrypted only on request.
 *
 * @since 0.2.0
 */
final class AccountRepository {

	/**
	 * Accounts already loaded in this request.
	 *
	 * @since 0.2.0
	 * @var array<int, Account|null>
	 */
	private array $cache = array();

	/**
	 * Builds the repository.
	 *
	 * @since 0.2.0
	 *
	 * @param Cipher $cipher Credential encryption.
	 */
	public function __construct( private readonly Cipher $cipher ) {
	}

	/**
	 * Loads an account.
	 *
	 * @since 0.2.0
	 *
	 * @param int $account_id The account.
	 * @return Account|null The account, or null when it does not exist.
	 */
	public function find( int $account_id ): ?Account {
		$wpdb = Schema::db();
		if ( $account_id <= 0 ) {
			return null;
		}
		if ( array_key_exists( $account_id, $this->cache ) ) {
			return $this->cache[ $account_id ];
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, platform, label, remote_id, remote_name, status, token_expires_at, settings, health, created_by FROM %i WHERE id = %d', Schema::accounts(), $account_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table; cached per request above.

		$row                        = Schema::row( $row );
		$this->cache[ $account_id ] = null === $row ? null : self::hydrate( $row );
		return $this->cache[ $account_id ];
	}

	/**
	 * Lists all accounts, for administrators and for filtering by visibility.
	 *
	 * @since 0.2.0
	 *
	 * @return list<Account> The accounts, by ID.
	 */
	public function all(): array {
		$wpdb     = Schema::db();
		$rows     = $wpdb->get_results( $wpdb->prepare( 'SELECT id, platform, label, remote_id, remote_name, status, token_expires_at, settings, health, created_by FROM %i ORDER BY id', Schema::accounts() ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
		$accounts = array();
		foreach ( Schema::rows( $rows ) as $row ) {
			$account                     = self::hydrate( $row );
			$this->cache[ $account->id ] = $account;
			$accounts[]                  = $account;
		}
		return $accounts;
	}

	/**
	 * Stores a newly connected account, or reconnects the existing row for the same platform account.
	 *
	 * Reconnecting keeps the ID, so grants and targets survive (section 11).
	 *
	 * @since 0.2.0
	 *
	 * @param string   $platform    Adapter slug.
	 * @param string   $remote_id   Platform-side ID.
	 * @param string   $remote_name Platform-side display name.
	 * @param string   $label       Admin-assigned label.
	 * @param Secret   $credentials JSON credentials.
	 * @param int|null $expires_at  Unix time the token expires, if known.
	 * @param int      $user_id     Connecting user.
	 * @return int The account ID.
	 * @throws CryptoException When no encryption key is configured; nothing is stored then.
	 */
	public function connect( string $platform, string $remote_id, string $remote_name, string $label, Secret $credentials, ?int $expires_at, int $user_id ): int {
		$wpdb = Schema::db();
		if ( ! $this->cipher->ready() ) {
			throw new CryptoException( 'No valid encryption key is configured.' );
		}

		$now      = Schema::to_datetime( time() );
		$existing = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE platform = %s AND remote_id = %s', Schema::accounts(), $platform, $remote_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.

		if ( $existing > 0 ) {
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
				Schema::accounts(),
				array(
					'remote_name'      => $remote_name,
					'credentials'      => $this->cipher->encrypt( $credentials, Cipher::account_binding( $existing ) ),
					'token_expires_at' => Schema::to_datetime( $expires_at ),
					'status'           => Account::ACTIVE,
					'updated_at'       => $now,
				),
				array( 'id' => $existing )
			);
			unset( $this->cache[ $existing ] );
			return $existing;
		}

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
			Schema::accounts(),
			array(
				'platform'         => $platform,
				'label'            => $label,
				'remote_id'        => $remote_id,
				'remote_name'      => $remote_name,
				'token_expires_at' => Schema::to_datetime( $expires_at ),
				'status'           => Account::ACTIVE,
				'settings'         => wp_json_encode( array( 'require_different_approver' => true ) ),
				'health'           => wp_json_encode( array() ),
				'created_by'       => $user_id,
				'created_at'       => $now,
				'updated_at'       => $now,
			)
		);
		$id = (int) $wpdb->insert_id;

		// The binding needs the row ID, so the credentials are written second.
		$wpdb->update( Schema::accounts(), array( 'credentials' => $this->cipher->encrypt( $credentials, Cipher::account_binding( $id ) ) ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
		return $id;
	}

	/**
	 * Decrypts an account's credentials, and registers them with the scrubber.
	 *
	 * @since 0.2.0
	 *
	 * @param int $account_id The account.
	 * @return Secret|null The credentials JSON, or null when there are none.
	 * @throws CryptoException When they cannot be decrypted.
	 */
	public function credentials( int $account_id ): ?Secret {
		$wpdb   = Schema::db();
		$stored = $wpdb->get_var( $wpdb->prepare( 'SELECT credentials FROM %i WHERE id = %d', Schema::accounts(), $account_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table; never cached, so plaintext is not kept around.
		if ( ! is_string( $stored ) || '' === $stored ) {
			return null;
		}
		$secret = $this->cipher->decrypt( $stored, Cipher::account_binding( $account_id ) );
		Scrubber::shared()->register( $secret );
		$decoded = json_decode( $secret->reveal(), true );
		if ( is_array( $decoded ) ) {
			// Each token inside the JSON must also be scrubbed on its own.
			array_walk_recursive(
				$decoded,
				static function ( $value ): void {
					if ( is_string( $value ) ) {
						Scrubber::shared()->register( new Secret( $value ) );
					}
				}
			);
		}
		return $secret;
	}

	/**
	 * Changes an account's status, for example to needs_reconnect after an auth failure.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $account_id The account.
	 * @param string $status     Account::ACTIVE or Account::NEEDS_RECONNECT.
	 * @return void
	 */
	public function set_status( int $account_id, string $status ): void {
		$wpdb = Schema::db();
		if ( ! in_array( $status, array( Account::ACTIVE, Account::NEEDS_RECONNECT ), true ) ) {
			return;
		}
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
			Schema::accounts(),
			array(
				'status'     => $status,
				'updated_at' => Schema::to_datetime( time() ),
			),
			array( 'id' => $account_id )
		);
		unset( $this->cache[ $account_id ] );
	}

	/**
	 * Disconnects an account: wipes its credentials and keeps the row.
	 *
	 * Grants and targets keep their reference; the account becomes read-only (section 3).
	 *
	 * @since 0.2.0
	 *
	 * @param int $account_id The account.
	 * @return void
	 */
	public function disconnect( int $account_id ): void {
		$wpdb = Schema::db();
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
			Schema::accounts(),
			array(
				'credentials'      => null,
				'token_expires_at' => null,
				'status'           => Account::DISCONNECTED,
				'updated_at'       => Schema::to_datetime( time() ),
			),
			array( 'id' => $account_id )
		);
		unset( $this->cache[ $account_id ] );
	}

	/**
	 * Changes an account's label and settings. Settings not named keep their value.
	 *
	 * The caller checks `socdis_manage_settings` first (section 9).
	 *
	 * @since 0.2.0
	 *
	 * @param int                  $account_id The account.
	 * @param string|null          $label      The new label, or null to keep it.
	 * @param array<string, mixed> $settings   Settings to change.
	 * @return bool False when the account does not exist.
	 */
	public function update( int $account_id, ?string $label, array $settings ): bool {
		$wpdb    = Schema::db();
		$account = $this->find( $account_id );
		if ( null === $account ) {
			return false;
		}
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
			Schema::accounts(),
			array(
				'label'      => mb_substr( $label ?? $account->label, 0, 190 ),
				'settings'   => wp_json_encode( array_merge( $account->settings, $settings ) ),
				'updated_at' => Schema::to_datetime( time() ),
			),
			array( 'id' => $account_id )
		);
		unset( $this->cache[ $account_id ] );
		return true;
	}

	/**
	 * Builds an Account from a row.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, mixed> $row The row.
	 * @return Account The account.
	 */
	private static function hydrate( array $row ): Account {
		return new Account(
			Schema::int( $row['id'] ?? 0 ),
			self::text( $row['platform'] ?? '' ),
			self::text( $row['label'] ?? '' ),
			self::text( $row['remote_id'] ?? '' ),
			self::text( $row['remote_name'] ?? '' ),
			self::text( $row['status'] ?? '' ),
			Schema::to_timestamp( $row['token_expires_at'] ?? null ),
			self::json( $row['settings'] ?? null ),
			self::json( $row['health'] ?? null ),
			Schema::int( $row['created_by'] ?? 0 )
		);
	}

	/**
	 * Reads a text column.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $value The column value.
	 * @return string The text.
	 */
	private static function text( $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Decodes a JSON column to an array.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $value The column value.
	 * @return array<string, mixed> The decoded object, or an empty array.
	 */
	private static function json( $value ): array {
		$decoded = is_string( $value ) ? json_decode( $value, true ) : null;
		$clean   = array();
		foreach ( is_array( $decoded ) ? $decoded : array() as $key => $item ) {
			$clean[ (string) $key ] = $item;
		}
		return $clean;
	}
}
