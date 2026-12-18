<?php
/**
 * Connects and reconnects accounts.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Accounts;

use SocialDispatch\Adapters\Adapter;
use SocialDispatch\Adapters\AuthStrategy;
use SocialDispatch\Adapters\ConnectedAccount;
use SocialDispatch\Adapters\ConnectException;
use SocialDispatch\Adapters\ConnectRequest;
use SocialDispatch\Adapters\ListsChoices;
use SocialDispatch\Adapters\Registry;
use SocialDispatch\Audit\AuditLog;
use SocialDispatch\Crypto\CryptoException;
use SocialDispatch\Crypto\Scrubber;
use SocialDispatch\Crypto\Secret;

/**
 * Runs a platform's connect flow and stores the accounts it yields.
 *
 * Callers (the REST route and the OAuth callback) have already checked that
 * the user holds `socdis_manage_settings`. This class owns the OAuth `state`
 * rules of docs/ARCHITECTURE.md, section 9 (threat 10).
 *
 * @since 0.2.0
 */
final class ConnectService {

	/**
	 * Seconds an OAuth flow may take.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	public const STATE_TTL = 600;

	/**
	 * The admin-post.php action of the OAuth callback.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const CALLBACK_ACTION = 'socdis_oauth_callback';

	/**
	 * Platforms whose callback URL names the platform in `action` and has no second parameter.
	 *
	 * Meta's unified login for Instagram passes the user through
	 * business.facebook.com, which cuts the redirect address at its first
	 * `&`. What is left then matches nothing registered with the app and
	 * Meta answers "URL Blocked". The other platforms keep the address they
	 * have always had, because sites have already registered it.
	 *
	 * @since 0.2.0
	 * @var list<string>
	 */
	public const SINGLE_PARAMETER = array( 'instagram' );

	/**
	 * Builds the service.
	 *
	 * @since 0.2.0
	 *
	 * @param Registry          $registry The adapters.
	 * @param AccountRepository $accounts Account storage.
	 * @param AuditLog          $audit    The audit log.
	 */
	public function __construct(
		private readonly Registry $registry,
		private readonly AccountRepository $accounts,
		private readonly AuditLog $audit,
	) {
	}

	/**
	 * The fixed OAuth callback URL of this site for a platform.
	 *
	 * @since 0.2.0
	 *
	 * @param string $platform Platform slug.
	 * @return string The URL, which must be registered with the platform exactly as given.
	 */
	public static function redirect_uri( string $platform ): string {
		if ( in_array( $platform, self::SINGLE_PARAMETER, true ) ) {
			return add_query_arg( 'action', self::CALLBACK_ACTION . '_' . $platform, admin_url( 'admin-post.php' ) );
		}
		return add_query_arg(
			array(
				'action'   => self::CALLBACK_ACTION,
				'platform' => rawurlencode( $platform ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * The admin-post.php actions a platform can send the user back to.
	 *
	 * @since 0.2.0
	 *
	 * @return list<string> The shared action, then one per platform of SINGLE_PARAMETER.
	 */
	public static function callback_actions(): array {
		$actions = array( self::CALLBACK_ACTION );
		foreach ( self::SINGLE_PARAMETER as $platform ) {
			$actions[] = self::CALLBACK_ACTION . '_' . $platform;
		}
		return $actions;
	}

	/**
	 * Which platform a callback belongs to.
	 *
	 * @since 0.2.0
	 *
	 * @param string $action   The `action` parameter of the callback.
	 * @param string $platform The `platform` parameter of the callback; empty when absent.
	 * @return string The platform slug; empty when the callback names none. The state check that follows decides whether it is genuine.
	 */
	public static function callback_platform( string $action, string $platform ): string {
		foreach ( self::SINGLE_PARAMETER as $single ) {
			if ( self::CALLBACK_ACTION . '_' . $single === $action ) {
				return $single;
			}
		}
		// A single-parameter platform is never accepted on the shared address: its redirect URI would not match the one the flow started with.
		return self::CALLBACK_ACTION === $action && ! in_array( $platform, self::SINGLE_PARAMETER, true ) ? $platform : '';
	}

	/**
	 * Lists what a connect form's field may be set to, from what was typed in the others.
	 *
	 * Nothing is stored: the list is read with what was typed and returned.
	 *
	 * @since 2.4.0
	 *
	 * @param string                $platform Platform slug.
	 * @param string                $field    The field's name.
	 * @param array<string, string> $input    Form fields.
	 * @return array{choices: list<array{value: string, label: string, group: string}>, more: bool} The choices.
	 *
	 * @throws ConnectException When the platform's form has no list for that field, or the list cannot be read.
	 */
	public function choices( string $platform, string $field, #[\SensitiveParameter] array $input ): array {
		$strategy = $this->adapter( $platform )->auth();
		$listed   = false;
		foreach ( $strategy->fields() as $known ) {
			$listed = $listed || ( $known['name'] === $field && isset( $known['choices'] ) );
		}
		if ( ! $listed || ! $strategy instanceof ListsChoices ) {
			throw new ConnectException( esc_html__( 'That field has no list to choose from.', 'social-dispatch' ) );
		}
		return $strategy->choices( $field, new ConnectRequest( $input ) );
	}

	/**
	 * Starts connecting: finishes at once for a form, or returns where to send the user for OAuth.
	 *
	 * @since 0.2.0
	 *
	 * @param string                $platform   Platform slug.
	 * @param int                   $user_id    The connecting user.
	 * @param array<string, string> $input      Form fields.
	 * @param int                   $account_id An existing account to reconnect in place; 0 for a new connection.
	 * @return array{accounts: list<int>, redirect: string} The IDs connected, or the platform URL to visit.
	 *
	 * @throws ConnectException With a message for the user.
	 */
	public function start( string $platform, int $user_id, #[\SensitiveParameter] array $input, int $account_id = 0 ): array {
		$adapter  = $this->adapter( $platform );
		$strategy = $adapter->auth();
		$existing = $account_id > 0 ? $this->accounts->find( $account_id ) : null;
		if ( $account_id > 0 && ( null === $existing || $existing->platform !== $platform ) ) {
			throw new ConnectException( esc_html__( 'That account cannot be reconnected here.', 'social-dispatch' ) );
		}

		if ( AuthStrategy::FORM === $strategy->type() ) {
			return array(
				'accounts' => $this->store( $adapter, $strategy->complete( new ConnectRequest( $input ) ), $user_id, $account_id ),
				'redirect' => '',
			);
		}

		$redirect_uri = self::redirect_uri( $platform );
		if ( ! str_starts_with( $redirect_uri, 'https://' ) ) {
			throw new ConnectException( esc_html__( 'This platform only connects to sites served over HTTPS.', 'social-dispatch' ) );
		}
		$state    = bin2hex( random_bytes( 32 ) );
		$verifier = bin2hex( random_bytes( 32 ) );
		// One pending flow per user; starting another replaces it. Only the hash of the state is kept.
		set_transient(
			self::state_key( $user_id ),
			array(
				'hash'     => hash( 'sha256', $state ),
				'platform' => $platform,
				'verifier' => $verifier,
			),
			self::STATE_TTL
		);
		// The nonce ties the state to this user's login session on top of the stored record.
		$request = new ConnectRequest( array(), $redirect_uri, $state . '.' . wp_create_nonce( self::CALLBACK_ACTION . '_' . $platform ), $verifier );
		return array(
			'accounts' => array(),
			'redirect' => $strategy->authorize_url( $request ),
		);
	}

	/**
	 * Finishes an OAuth flow from the callback.
	 *
	 * @since 0.2.0
	 *
	 * @param string $platform Platform slug from the callback URL.
	 * @param int    $user_id  The logged-in user.
	 * @param string $state    The random part of the returned state.
	 * @param string $code     The authorisation code.
	 * @return list<int> The IDs of the accounts connected.
	 *
	 * @throws ConnectException With a message for the user.
	 */
	public function finish( string $platform, int $user_id, string $state, #[\SensitiveParameter] string $code ): array {
		$record = get_transient( self::state_key( $user_id ) );
		// Single use: gone before anything else happens, so a replayed callback finds nothing.
		delete_transient( self::state_key( $user_id ) );

		$hash     = is_array( $record ) && is_string( $record['hash'] ?? null ) ? $record['hash'] : '';
		$verifier = is_array( $record ) && is_string( $record['verifier'] ?? null ) ? $record['verifier'] : '';
		$started  = is_array( $record ) && is_string( $record['platform'] ?? null ) ? $record['platform'] : '';
		if ( '' === $hash || '' === $state || '' === $code || $started !== $platform || ! hash_equals( $hash, hash( 'sha256', $state ) ) ) {
			$this->audit->log( 'account.connect', 'denied', $user_id, null, null, null, array( 'platform' => $platform ) );
			throw new ConnectException( esc_html__( 'The connection attempt has expired or was not started here. Start again.', 'social-dispatch' ) );
		}

		$adapter = $this->adapter( $platform );
		$request = new ConnectRequest( array( 'code' => $code ), self::redirect_uri( $platform ), $state, $verifier );
		return $this->store( $adapter, $adapter->auth()->complete( $request ), $user_id, 0 );
	}

	/**
	 * Stores connected accounts.
	 *
	 * @since 0.2.0
	 *
	 * @param Adapter            $adapter    The platform.
	 * @param ConnectedAccount[] $connected  What the strategy returned.
	 * @param int                $user_id    The connecting user.
	 * @param int                $account_id An account to reconnect in place; 0 otherwise.
	 * @return list<int> Account IDs.
	 *
	 * @throws ConnectException With a message for the user.
	 */
	private function store( Adapter $adapter, array $connected, int $user_id, int $account_id ): array {
		if ( array() === $connected ) {
			throw new ConnectException( esc_html__( 'The platform did not give access to any account.', 'social-dispatch' ) );
		}
		$ids = array();
		try {
			foreach ( $connected as $account ) {
				$json   = wp_json_encode( $account->credentials );
				$secret = new Secret( false === $json ? '{}' : $json );
				foreach ( $account->credentials as $value ) {
					Scrubber::shared()->register( new Secret( $value ) );
				}
				$name = mb_substr( sanitize_text_field( $account->remote_name ), 0, 190 );
				if ( $account_id > 0 && 1 === count( $connected ) ) {
					if ( ! $this->accounts->reconnect( $account_id, $account->remote_id, $name, $secret, $account->expires_at, $account->settings ) ) {
						throw new ConnectException( esc_html__( 'Those credentials belong to another connected account.', 'social-dispatch' ) );
					}
					$id = $account_id;
				} else {
					$id = $this->accounts->connect( $adapter->slug(), $account->remote_id, $name, $name, $secret, $account->expires_at, $user_id, $account->settings );
				}
				$ids[] = $id;
				$this->audit->log( 'account.connect', 'ok', $user_id, $id, null, null, array( 'platform' => $adapter->slug() ) );
			}
		} catch ( CryptoException $e ) {
			throw new ConnectException( esc_html__( 'Social Dispatch has no usable encryption key, so accounts cannot be connected. See the notice at the top of the Social Dispatch screen.', 'social-dispatch' ) );
		}
		return $ids;
	}

	/**
	 * Finds a platform's adapter.
	 *
	 * @since 0.2.0
	 *
	 * @param string $platform Platform slug.
	 * @return Adapter The adapter.
	 *
	 * @throws ConnectException When the platform is not available.
	 */
	private function adapter( string $platform ): Adapter {
		$adapter = $this->registry->get( $platform );
		if ( null === $adapter ) {
			throw new ConnectException( esc_html__( 'That platform is not available on this site.', 'social-dispatch' ) );
		}
		return $adapter;
	}

	/**
	 * The transient that holds a user's pending OAuth flow.
	 *
	 * @since 0.2.0
	 *
	 * @param int $user_id The user.
	 * @return string The transient name.
	 */
	private static function state_key( int $user_id ): string {
		return 'socdis_oauth_' . $user_id;
	}
}
