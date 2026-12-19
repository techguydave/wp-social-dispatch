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

use SocialDispatch\Adapters\Connection;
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
	public function __construct( private Cipher $cipher ) {
		// Not readonly: Semgrep's main PHP parser does not know `readonly`, and the parser it falls back on reads every `$wpdb->prepare( … ) ?? ''` below as an unprepared query.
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
	 * @param string               $platform    Adapter slug.
	 * @param string               $remote_id   Platform-side ID.
	 * @param string               $remote_name Platform-side display name.
	 * @param string               $label       Admin-assigned label.
	 * @param Secret               $credentials JSON credentials.
	 * @param int|null             $expires_at  Unix time the token expires, if known.
	 * @param int                  $user_id     Connecting user.
	 * @param array<string, mixed> $settings    Settings the connect step supplies, such as a Discord thread ID.
	 * @return int The account ID.
	 * @throws CryptoException When no encryption key is configured; nothing is stored then.
	 */
	public function connect( string $platform, string $remote_id, string $remote_name, string $label, Secret $credentials, ?int $expires_at, int $user_id, array $settings = array() ): int {
		$wpdb = Schema::db();
		if ( ! $this->cipher->ready() ) {
			throw new CryptoException( 'No valid encryption key is configured.' );
		}

		$now      = Schema::to_datetime( time() );
		$existing = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE platform = %s AND remote_id = %s', Schema::accounts(), $platform, $remote_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.

		if ( $existing > 0 ) {
			$before = $this->find( $existing );
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
				Schema::accounts(),
				array(
					'remote_name'      => $remote_name,
					'settings'         => wp_json_encode( array_merge( null === $before ? array( 'require_different_approver' => true ) : $before->settings, $settings ) ),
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
				'settings'         => wp_json_encode( array_merge( array( 'require_different_approver' => true ), $settings ) ),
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
	 * Every account's credentials as stored, still encrypted, for re-encryption (section 7, rotation).
	 *
	 * @since 0.2.0
	 *
	 * @return array<int, string> Account ID to stored ciphertext; accounts without credentials are left out.
	 */
	public function stored_credentials(): array {
		$wpdb   = Schema::db();
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT id, credentials FROM %i ORDER BY id', Schema::accounts() ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table; ciphertext only, never cached.
		$stored = array();
		foreach ( Schema::rows( $rows ) as $row ) {
			if ( is_string( $row['credentials'] ?? null ) && '' !== $row['credentials'] ) {
				$stored[ Schema::int( $row['id'] ?? 0 ) ] = $row['credentials'];
			}
		}
		return $stored;
	}

	/**
	 * Swaps an account's stored ciphertext for a re-encrypted one, unless it changed in the meantime.
	 *
	 * The condition keeps a token that an adapter renewed between the read
	 * and this write: that newer value is already under the current key.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $account_id The account.
	 * @param string $expected   The ciphertext that was read.
	 * @param string $replaced   The same credentials under the current key.
	 * @return bool Whether the row was changed.
	 */
	public function replace_stored_credentials( int $account_id, string $expected, string $replaced ): bool {
		$wpdb    = Schema::db();
		$changed = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
			Schema::accounts(),
			array( 'credentials' => $replaced ),
			array(
				'id'          => $account_id,
				'credentials' => $expected,
			)
		);
		return is_int( $changed ) && $changed > 0;
	}

	/**
	 * Opens an account for an adapter: the account with its decrypted credentials.
	 *
	 * @since 0.2.0
	 *
	 * @param int $account_id The account.
	 * @return Connection|null The connection; null when the account is missing or has no readable credentials.
	 */
	public function connection( int $account_id ): ?Connection {
		$account = $this->find( $account_id );
		if ( null === $account ) {
			return null;
		}
		try {
			$secret = $this->credentials( $account_id );
		} catch ( CryptoException $e ) {
			return null;
		}
		$decoded = null === $secret ? null : json_decode( $secret->reveal(), true );
		if ( ! is_array( $decoded ) ) {
			return null;
		}
		$credentials = array();
		foreach ( $decoded as $name => $value ) {
			if ( is_string( $value ) ) {
				$credentials[ (string) $name ] = $value;
			}
		}
		return new Connection(
			$account,
			$credentials,
			function ( array $changed, ?int $expires_at ) use ( $account_id ): void {
				$json = wp_json_encode( $changed );
				$this->save_credentials( $account_id, new Secret( false === $json ? '{}' : $json ), $expires_at );
			}
		);
	}

	/**
	 * Replaces an account's credentials, for example after a token refresh.
	 *
	 * Nothing is stored for a disconnected account. A platform renews a
	 * token in the middle of a job or a check, so a disconnect can land while
	 * the new token is on its way; the check is part of the write, and the
	 * disconnect's wiped credentials stay wiped (found in the fourth review).
	 *
	 * @since 0.2.0
	 * @since 2.4.0 Stores nothing for a disconnected account.
	 *
	 * @param int      $account_id  The account.
	 * @param Secret   $credentials JSON credentials.
	 * @param int|null $expires_at  Unix time they expire, if known.
	 * @return void
	 * @throws CryptoException When no encryption key is configured; nothing is stored then.
	 */
	public function save_credentials( int $account_id, Secret $credentials, ?int $expires_at ): void {
		$wpdb    = Schema::db();
		$sealed  = $this->cipher->encrypt( $credentials, Cipher::account_binding( $account_id ) );
		$expires = Schema::to_datetime( $expires_at );
		$now     = Schema::to_datetime( time() );
		if ( null === $expires ) {
			// The placeholders of prepare() cannot write NULL.
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET credentials = %s, token_expires_at = NULL, updated_at = %s WHERE id = %d AND status <> %s', Schema::accounts(), $sealed, $now, $account_id, Account::DISCONNECTED ) ?? '' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table; the condition is what keeps a disconnect made meanwhile.
		} else {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET credentials = %s, token_expires_at = %s, updated_at = %s WHERE id = %d AND status <> %s', Schema::accounts(), $sealed, $expires, $now, $account_id, Account::DISCONNECTED ) ?? '' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table; the condition is what keeps a disconnect made meanwhile.
		}
		unset( $this->cache[ $account_id ] );
	}

	/**
	 * Reconnects an account in place with credentials for a different platform-side ID.
	 *
	 * A Discord account moved to another channel, or from a webhook to a bot
	 * (2.0.0), has a new ID, but it is still a reconnect: the account ID,
	 * grants and targets stay (section 11).
	 *
	 * @since 0.2.0
	 *
	 * @param int                  $account_id  The account to reconnect.
	 * @param string               $remote_id   The new platform-side ID.
	 * @param string               $remote_name Platform-side display name.
	 * @param Secret               $credentials JSON credentials.
	 * @param int|null             $expires_at  Unix time they expire, if known.
	 * @param array<string, mixed> $settings    Settings the connect step supplies.
	 * @return bool False when the account is missing or another account already uses that platform-side ID.
	 * @throws CryptoException When no encryption key is configured; nothing is stored then.
	 */
	public function reconnect( int $account_id, string $remote_id, string $remote_name, Secret $credentials, ?int $expires_at, array $settings = array() ): bool {
		$wpdb    = Schema::db();
		$account = $this->find( $account_id );
		if ( null === $account ) {
			return false;
		}
		$taken = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE platform = %s AND remote_id = %s AND id <> %d', Schema::accounts(), $account->platform, $remote_id, $account_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
		if ( $taken > 0 ) {
			return false;
		}
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
			Schema::accounts(),
			array(
				'remote_id'        => $remote_id,
				'remote_name'      => $remote_name,
				'credentials'      => $this->cipher->encrypt( $credentials, Cipher::account_binding( $account_id ) ),
				'token_expires_at' => Schema::to_datetime( $expires_at ),
				'status'           => Account::ACTIVE,
				'settings'         => wp_json_encode( array_merge( $account->settings, $settings ) ),
				'updated_at'       => Schema::to_datetime( time() ),
			),
			array( 'id' => $account_id )
		);
		unset( $this->cache[ $account_id ] );
		return true;
	}

	/**
	 * Moves an active account to another platform-side ID inside its fixed place, such as a Discord account to another channel of its server.
	 *
	 * Only the platform-side ID, name and settings change: the account keeps
	 * its ID, grants, targets, credentials and status (`Adapters\MovesWithin`).
	 * The platform is asked about the new place before this runs, which takes
	 * a while, so the write happens only while the account is still active: a
	 * disconnect, or a refused token that left the account needing a
	 * reconnect, made in the meantime stands (found in the fourth review).
	 *
	 * @since 2.4.0
	 *
	 * @param int                  $account_id  The account.
	 * @param string               $remote_id   The new platform-side ID.
	 * @param string               $remote_name Platform-side display name.
	 * @param array<string, mixed> $settings    Settings the platform's answer supplies; settings not named keep their value.
	 * @return bool Whether the account is now active at that ID: false when it is missing or no longer active, or another account already uses the ID.
	 */
	public function move( int $account_id, string $remote_id, string $remote_name, array $settings ): bool {
		$wpdb    = Schema::db();
		$account = $this->find( $account_id );
		if ( null === $account ) {
			return false;
		}
		$taken = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE platform = %s AND remote_id = %s AND id <> %d', Schema::accounts(), $account->platform, $remote_id, $account_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
		if ( $taken > 0 ) {
			return false;
		}
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table; the WHERE on status is what keeps a disconnect made meanwhile.
			Schema::accounts(),
			array(
				'remote_id'   => $remote_id,
				'remote_name' => $remote_name,
				'settings'    => wp_json_encode( array_merge( $account->settings, $settings ) ),
				'updated_at'  => Schema::to_datetime( time() ),
			),
			array(
				'id'     => $account_id,
				'status' => Account::ACTIVE,
			)
		);
		unset( $this->cache[ $account_id ] );
		// Read again rather than trust the count: a write that changes nothing counts no row.
		$now = $this->find( $account_id );
		return null !== $now && $now->is_active() && $now->remote_id === $remote_id;
	}

	/**
	 * Stores what the last platform call or health check learned about an account.
	 *
	 * @since 0.2.0
	 *
	 * @param int                  $account_id The account.
	 * @param array<string, mixed> $health     Facts to merge into the stored ones. Scrubbed before storage.
	 * @return void
	 */
	public function save_health( int $account_id, array $health ): void {
		$wpdb    = Schema::db();
		$account = $this->find( $account_id );
		if ( null === $account ) {
			return;
		}
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
			Schema::accounts(),
			array(
				'health'     => wp_json_encode( Scrubber::shared()->scrub_array( array_merge( $account->health, $health ) ) ),
				'updated_at' => Schema::to_datetime( time() ),
			),
			array( 'id' => $account_id )
		);
		unset( $this->cache[ $account_id ] );
	}

	/**
	 * Changes an account's status, for example to needs_reconnect after an auth failure.
	 *
	 * A disconnected account keeps its status: only a reconnect brings it back
	 * (section 3). Whoever calls this read the account before asking its
	 * platform, which takes a while, so the check is part of the write itself
	 * and a disconnect made in the meantime stands (found in the fourth review).
	 *
	 * @since 0.2.0
	 * @since 2.4.0 Leaves a disconnected account as it is.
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
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s, updated_at = %s WHERE id = %d AND status <> %s', Schema::accounts(), $status, Schema::to_datetime( time() ), $account_id, Account::DISCONNECTED ) ?? '' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table; the condition is what keeps a disconnect made meanwhile.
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
