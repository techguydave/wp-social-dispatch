<?php
/**
 * App credentials for OAuth platforms.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters;

use SocialDispatch\Crypto\Cipher;
use SocialDispatch\Crypto\CryptoException;
use SocialDispatch\Crypto\Scrubber;
use SocialDispatch\Crypto\Secret;

/**
 * Stores each platform app's ID and secret, encrypted, in an option.
 *
 * They are typed into the plugin's screen, so no file on the server needs
 * editing. The secret is never returned by any route (threat 15); the
 * screens are told only the app ID and that a secret is stored. An app may
 * also carry one setting that is not a secret, such as the ID of a Meta
 * login configuration; it is kept in the same option so the three cannot
 * drift apart.
 *
 * @since 0.2.0
 */
final class AppCredentials {

	/**
	 * Option name prefix; the app key follows.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const OPTION_PREFIX = 'socdis_app_';

	/**
	 * Builds the store.
	 *
	 * @since 0.2.0
	 *
	 * @param Cipher $cipher Credential encryption.
	 */
	public function __construct( private readonly Cipher $cipher ) {
	}

	/**
	 * Saves an app's credentials.
	 *
	 * @since 0.2.0
	 *
	 * @param string $key    App key, such as "meta".
	 * @param string $id     The app ID.
	 * @param Secret $secret The app secret.
	 * @param string $config The app's extra setting, such as a Meta configuration ID; empty when it has none.
	 * @return void
	 *
	 * @throws CryptoException When no encryption key is configured.
	 */
	public function save( string $key, string $id, Secret $secret, string $config = '' ): void {
		$option = self::option( $key );
		$json   = wp_json_encode(
			array(
				'id'     => $id,
				'secret' => $secret->reveal(),
				'config' => $config,
			)
		);
		// Not autoloaded: only connect flows read it.
		update_option( $option, $this->cipher->encrypt( new Secret( false === $json ? '' : $json ), Cipher::option_binding( $option ) ), false );
	}

	/**
	 * The app ID.
	 *
	 * @since 0.2.0
	 *
	 * @param string $key App key.
	 * @return string The ID; empty when nothing usable is stored.
	 */
	public function id( string $key ): string {
		return $this->read( $key )['id'];
	}

	/**
	 * The app secret.
	 *
	 * @since 0.2.0
	 *
	 * @param string $key App key.
	 * @return Secret The secret; empty when nothing usable is stored.
	 */
	public function secret( string $key ): Secret {
		return new Secret( $this->read( $key )['secret'] );
	}

	/**
	 * The app's extra setting, which is not a secret.
	 *
	 * @since 0.2.0
	 *
	 * @param string $key App key.
	 * @return string The setting; empty when none is stored.
	 */
	public function config( string $key ): string {
		return $this->read( $key )['config'];
	}

	/**
	 * Whether both the ID and the secret are stored and readable.
	 *
	 * @since 0.2.0
	 *
	 * @param string $key App key.
	 * @return bool True when a connect flow can use them.
	 */
	public function has( string $key ): bool {
		$stored = $this->read( $key );
		return '' !== $stored['id'] && '' !== $stored['secret'];
	}

	/**
	 * Removes an app's credentials.
	 *
	 * @since 0.2.0
	 *
	 * @param string $key App key.
	 * @return void
	 */
	public function forget( string $key ): void {
		delete_option( self::option( $key ) );
	}

	/**
	 * The option an app's credentials live in.
	 *
	 * @since 0.2.0
	 *
	 * @param string $key App key.
	 * @return string The option name.
	 */
	public static function option( string $key ): string {
		return self::OPTION_PREFIX . sanitize_key( $key );
	}

	/**
	 * Reads and decrypts an app's credentials.
	 *
	 * @since 0.2.0
	 *
	 * @param string $key App key.
	 * @return array{id: string, secret: string, config: string} All empty when nothing usable is stored.
	 */
	private function read( string $key ): array {
		$option = self::option( $key );
		$stored = get_option( $option, '' );
		$empty  = array(
			'id'     => '',
			'secret' => '',
			'config' => '',
		);
		if ( ! is_string( $stored ) || '' === $stored ) {
			return $empty;
		}
		try {
			$decoded = json_decode( $this->cipher->decrypt( $stored, Cipher::option_binding( $option ) )->reveal(), true );
		} catch ( CryptoException $e ) {
			// A changed key makes the value unreadable; the screen then asks for the secret again.
			return $empty;
		}
		$id     = Data::str( is_array( $decoded ) ? $decoded : null, 'id' );
		$secret = Data::str( is_array( $decoded ) ? $decoded : null, 'secret' );
		Scrubber::shared()->register( new Secret( $secret ) );
		return array(
			'id'     => $id,
			'secret' => $secret,
			'config' => Data::str( is_array( $decoded ) ? $decoded : null, 'config' ),
		);
	}
}
