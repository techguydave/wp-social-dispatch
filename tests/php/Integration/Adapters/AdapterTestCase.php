<?php
/**
 * Shared helpers for adapter tests.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Adapters;

use SocialDispatch\Accounts\Account;
use SocialDispatch\Adapters\Connection;
use SocialDispatch\Adapters\Media;
use SocialDispatch\Targets\Target;
use SocialDispatch\Tests\Integration\IntegrationTestCase;
use SocialDispatch\Workflow\State;

/**
 * Builds the accounts, media and targets adapters are handed.
 *
 * Adapters are given a FakeRequester, so these tests check exactly what
 * would be sent to a platform and how each kind of answer is understood,
 * without any network.
 *
 * @since 0.2.0
 */
abstract class AdapterTestCase extends IntegrationTestCase {

	/**
	 * Credentials an adapter stored through Connection::update(), newest last.
	 *
	 * @since 0.2.0
	 * @var list<array{credentials: array<string, string>, expires_at: int|null}>
	 */
	protected array $saved = array();

	/**
	 * Temporary files to remove.
	 *
	 * @since 0.2.0
	 * @var list<string>
	 */
	protected array $files = array();

	/**
	 * Forgets recorded credentials.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		$this->saved = array();
	}

	/**
	 * Removes temporary files.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function tear_down(): void {
		foreach ( $this->files as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a test's own temporary file.
			}
		}
		$this->files = array();
		parent::tear_down();
	}

	/**
	 * Builds a connection to an account that exists only in memory.
	 *
	 * @since 0.2.0
	 *
	 * @param string                $platform    Platform slug.
	 * @param string                $remote_id   Platform-side ID.
	 * @param array<string, string> $credentials Credentials.
	 * @param array<string, mixed>  $settings    Account settings.
	 * @return Connection The connection; what the adapter saves lands in $this->saved.
	 */
	protected function connection( string $platform, string $remote_id, array $credentials, array $settings = array() ): Connection {
		$account = new Account( 7, $platform, 'Label', $remote_id, 'Name', Account::ACTIVE, null, $settings, array(), 1 );
		return new Connection(
			$account,
			$credentials,
			function ( array $all, ?int $expires_at ): void {
				$this->saved[] = array(
					'credentials' => $all,
					'expires_at'  => $expires_at,
				);
			}
		);
	}

	/**
	 * Builds a media item backed by a small real file.
	 *
	 * @since 0.2.0
	 *
	 * @param string $mime  MIME type to claim.
	 * @param string $alt   Alternative text.
	 * @param int    $bytes Size to claim; 0 for the file's real size.
	 * @return Media The item.
	 */
	protected function media( string $mime = 'image/jpeg', string $alt = 'A cat', int $bytes = 0 ): Media {
		$extension     = 'video/mp4' === $mime ? 'mp4' : ( 'image/png' === $mime ? 'png' : 'jpg' );
		$path          = get_temp_dir() . 'socdis-' . wp_generate_uuid4() . '.' . $extension;
		$this->files[] = $path;
		file_put_contents( $path, 'FILE-BYTES-' . $extension ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test's own temporary file.
		return new Media( 11, $path, 'https://example.org/uploads/' . basename( $path ), $mime, $bytes > 0 ? $bytes : 14, 1200, 800, $alt );
	}

	/**
	 * Builds a target with a live post.
	 *
	 * @since 0.2.0
	 *
	 * @param string|null          $remote_id    The live post's ID.
	 * @param array<string, mixed> $remote_state What a pending publish stored.
	 * @return Target The target.
	 */
	protected static function remote_target( ?string $remote_id, array $remote_state = array() ): Target {
		return new Target( 3, 5, 7, 1, 'Author', null, null === $remote_id ? State::Sending : State::Sent, null, null, 1, 'send', null, 1, $remote_id, null, null, null, $remote_state );
	}
}
