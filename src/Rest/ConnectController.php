<?php
/**
 * REST routes for connecting accounts.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Rest;

use SocialDispatch\Accounts\AccountRepository;
use SocialDispatch\Accounts\ConnectService;
use SocialDispatch\Adapters\AppCredentials;
use SocialDispatch\Adapters\AuthStrategy;
use SocialDispatch\Adapters\ConnectException;
use SocialDispatch\Adapters\MovesWithin;
use SocialDispatch\Adapters\Registry;
use SocialDispatch\Audit\AuditLog;
use SocialDispatch\Crypto\CryptoException;
use SocialDispatch\Crypto\Secret;
use SocialDispatch\Permissions\Resolver;
use SocialDispatch\Support\RateLimiter;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Platforms, app credentials and the connect flow (docs/ARCHITECTURE.md, section 9).
 *
 * Every route needs `socdis_manage_settings`. No route returns a secret:
 * app secrets and account credentials go in and never come out (threat 15).
 *
 * @since 0.2.0
 */
final class ConnectController extends Controller {

	/**
	 * Builds the controller.
	 *
	 * @since 0.2.0
	 *
	 * @param Registry          $registry The adapters.
	 * @param ConnectService    $connect  Runs connect flows.
	 * @param AppCredentials    $apps     App credential storage.
	 * @param AccountRepository $accounts Account storage.
	 * @param Resolver          $resolver Effective grants, flushed when accounts change.
	 * @param AuditLog          $audit    The audit log.
	 * @param RateLimiter       $limiter  Per-user rate limits.
	 */
	public function __construct(
		private readonly Registry $registry,
		private readonly ConnectService $connect,
		private readonly AppCredentials $apps,
		private readonly AccountRepository $accounts,
		private readonly Resolver $resolver,
		private readonly AuditLog $audit,
		private readonly RateLimiter $limiter,
	) {
	}

	/**
	 * Registers the routes.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/platforms',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'platforms' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/platforms/app',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'save_app' ),
				'permission_callback' => array( $this, 'can_manage' ),
				// Not marked required: WordPress checks required arguments before the permission callback, and a logged-out caller must get 401, not a hint about the arguments.
				'args'                => array(
					'app'        => array( 'type' => 'string' ),
					'app_id'     => array( 'type' => 'string' ),
					'app_secret' => array( 'type' => 'string' ),
					'app_config' => array( 'type' => 'string' ),
				),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/accounts/connect',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'connect' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'platform'   => array( 'type' => 'string' ),
					'fields'     => array( 'type' => 'object' ),
					'account_id' => array( 'type' => 'integer' ),
				),
			)
		);
		// Since 2.4.0: a POST, because what it needs (a bot token) must stay out of addresses and logs.
		register_rest_route(
			self::REST_NAMESPACE,
			'/accounts/connect/choices',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'choices' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'platform' => array( 'type' => 'string' ),
					'field'    => array( 'type' => 'string' ),
					'fields'   => array( 'type' => 'object' ),
				),
			)
		);
		// Since 2.4.0: an account changes where it posts inside its fixed place (a Discord channel in the same server).
		register_rest_route(
			self::REST_NAMESPACE,
			'/accounts/(?P<id>\d+)/places',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'places' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/accounts/(?P<id>\d+)/move',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'move' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'remote_id' => array( 'type' => 'string' ),
				),
			)
		);
	}

	/**
	 * Lists the platforms that can be connected and what each needs.
	 *
	 * @since 0.2.0
	 *
	 * @return WP_REST_Response The platforms.
	 */
	public function platforms(): WP_REST_Response {
		$out = array();
		foreach ( $this->registry->all() as $slug => $adapter ) {
			$strategy = $adapter->auth();
			$app      = $strategy->app();
			$config   = '' === $app ? null : $strategy->app_config();
			$out[]    = array(
				'slug'         => $slug,
				'name'         => $adapter->name(),
				'auth'         => $strategy->type(),
				'fields'       => $strategy->fields(),
				'setup'        => $strategy->setup(),
				'app'          => '' === $app ? null : array(
					'key'        => $app,
					'app_id'     => $this->apps->id( $app ),
					// Not ready until the extra setting is there too, so the form keeps asking for it.
					'configured' => $this->apps->has( $app ) && ( null === $config || '' !== $this->apps->config( $app ) ),
					'config'     => null === $config ? null : $config + array( 'value' => $this->apps->config( $app ) ),
				),
				'redirect_uri' => AuthStrategy::OAUTH === $strategy->type() ? ConnectService::redirect_uri( $slug ) : '',
				'capabilities' => $adapter->capabilities()->to_array(),
				// Since 2.4.0: the field a reconnect keeps as it is, such as a Discord account's server.
				'fixed'        => $adapter instanceof MovesWithin ? $adapter->fixed_setting() : '',
			);
		}
		return new WP_REST_Response( $out );
	}

	/**
	 * Saves a platform app's ID and secret, and its extra setting where the platform has one.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error Confirmation, without the secret.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function save_app( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = get_current_user_id();
		if ( ! $this->limiter->allow( RateLimiter::CONNECT, $user_id ) ) {
			$this->audit->log( 'app.save', 'denied', $user_id, null, null, null, array( 'reason' => 'rate_limited' ) );
			return self::too_many();
		}
		$key    = sanitize_key( self::string_param( $request, 'app' ) );
		$id     = trim( self::string_param( $request, 'app_id' ) );
		$secret = trim( self::string_param( $request, 'app_secret' ) );
		$config = trim( self::string_param( $request, 'app_config' ) );
		$known  = false;
		$extra  = false;
		foreach ( $this->registry->all() as $adapter ) {
			$mine  = '' !== $key && $adapter->auth()->app() === $key;
			$known = $known || $mine;
			$extra = $extra || ( $mine && null !== $adapter->auth()->app_config() );
		}
		// App IDs and secrets are plain tokens on every platform; anything else is a typing mistake or an attack.
		if ( ! $known || 1 !== preg_match( '/^[A-Za-z0-9_.\-]{1,128}$/', $id ) || 1 !== preg_match( '/^[A-Za-z0-9_.\-]{8,256}$/', $secret ) ) {
			return new WP_Error( 'socdis_invalid', __( 'Enter the app ID and the app secret exactly as the platform shows them.', 'social-dispatch' ), array( 'status' => 400 ) );
		}
		// The extra setting is an ID on the one platform that has one; an app without one stores none, whatever was sent.
		if ( $extra && 1 !== preg_match( '/^[0-9]{5,32}$/', $config ) ) {
			return new WP_Error( 'socdis_invalid', __( 'Enter the configuration ID as a number, exactly as the platform shows it.', 'social-dispatch' ), array( 'status' => 400 ) );
		}
		$config = $extra ? $config : '';
		try {
			$this->apps->save( $key, $id, new Secret( $secret ), $config );
		} catch ( CryptoException $e ) {
			return self::no_key();
		}
		$this->audit->log( 'app.save', 'ok', $user_id, null, null, null, array( 'app' => $key ) );
		return new WP_REST_Response(
			array(
				'key'        => $key,
				'app_id'     => $id,
				'configured' => true,
				'app_config' => $config,
			)
		);
	}

	/**
	 * Lists what a connect form's field may be set to, such as the Discord channels a bot can post in.
	 *
	 * Counts against the same limit as connecting, because each call makes
	 * requests to the platform with what was typed. Nothing is stored and no
	 * credential is returned.
	 *
	 * @since 2.4.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error `choices` (each a `value`, `label` and `group`) and `more` when some were left out.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function choices( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id  = get_current_user_id();
		$platform = sanitize_key( self::string_param( $request, 'platform' ) );
		if ( ! $this->limiter->allow( RateLimiter::CONNECT, $user_id ) ) {
			$this->audit->log( 'account.choices', 'denied', $user_id, null, null, null, array( 'reason' => 'rate_limited' ) );
			return self::too_many();
		}
		try {
			$found = $this->connect->choices( $platform, sanitize_key( self::string_param( $request, 'field' ) ), self::fields( $request ) );
		} catch ( ConnectException $e ) {
			return new WP_Error( 'socdis_choices_failed', $e->getMessage(), array( 'status' => 422 ) );
		}
		return new WP_REST_Response( $found );
	}

	/**
	 * Lists where an account may move to inside its fixed place, such as the channels of a Discord account's server.
	 *
	 * Counts against the same limit as connecting, because each call makes
	 * requests to the platform with the account's credentials, which are never
	 * returned.
	 *
	 * @since 2.4.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error `choices` and `more`, as the connect form's lists have them, and the fixed place's `name`; 422 with the reason when the account cannot move.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function places( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = get_current_user_id();
		$id      = self::int_param( $request, 'id' );
		if ( null === $this->accounts->find( $id ) ) {
			return self::denied();
		}
		if ( ! $this->limiter->allow( RateLimiter::CONNECT, $user_id ) ) {
			$this->audit->log( 'account.places', 'denied', $user_id, $id, null, null, array( 'reason' => 'rate_limited' ) );
			return self::too_many();
		}
		try {
			$found = $this->connect->places( $id );
		} catch ( ConnectException $e ) {
			return new WP_Error( 'socdis_places_failed', $e->getMessage(), array( 'status' => 422 ) );
		}
		return new WP_REST_Response( $found );
	}

	/**
	 * Moves an account inside its fixed place, such as a Discord account to another channel of its server.
	 *
	 * @since 2.4.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error The account as it is now; 422 with the reason when it cannot move there.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function move( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = get_current_user_id();
		$id      = self::int_param( $request, 'id' );
		if ( null === $this->accounts->find( $id ) ) {
			return self::denied();
		}
		if ( ! $this->limiter->allow( RateLimiter::CONNECT, $user_id ) ) {
			$this->audit->log( 'account.move', 'denied', $user_id, $id, null, null, array( 'reason' => 'rate_limited' ) );
			return self::too_many();
		}
		try {
			$this->connect->move( $id, $user_id, trim( self::string_param( $request, 'remote_id' ) ) );
		} catch ( ConnectException $e ) {
			$this->audit->log( 'account.move', 'error', $user_id, $id, null, null );
			return new WP_Error( 'socdis_move_failed', $e->getMessage(), array( 'status' => 422 ) );
		}
		$this->resolver->flush();
		return $this->moved( $id );
	}

	/**
	 * Responds with an account as it is after a move, read again from storage.
	 *
	 * @since 2.4.0
	 *
	 * @param int $account_id The account.
	 * @return WP_REST_Response|WP_Error The account and its fixed place; the uniform denial when it is gone.
	 */
	private function moved( int $account_id ): WP_REST_Response|WP_Error {
		$account = $this->accounts->find( $account_id );
		return null === $account ? self::denied() : new WP_REST_Response( $account->to_public_array() + AccountsController::place( $account, $this->registry ) );
	}

	/**
	 * Connects accounts from a form, or starts an OAuth flow.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error The connected accounts, or `redirect`: the platform URL to send the user to.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function connect( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id  = get_current_user_id();
		$platform = sanitize_key( self::string_param( $request, 'platform' ) );
		if ( ! $this->limiter->allow( RateLimiter::CONNECT, $user_id ) ) {
			$this->audit->log( 'account.connect', 'denied', $user_id, null, null, null, array( 'reason' => 'rate_limited' ) );
			return self::too_many();
		}

		try {
			$result = $this->connect->start( $platform, $user_id, self::fields( $request ), self::int_param( $request, 'account_id' ) );
		} catch ( ConnectException $e ) {
			$this->audit->log( 'account.connect', 'error', $user_id, null, null, null, array( 'platform' => $platform ) );
			return new WP_Error( 'socdis_connect_failed', $e->getMessage(), array( 'status' => 422 ) );
		}
		$this->resolver->flush();

		$accounts = array();
		foreach ( $result['accounts'] as $id ) {
			$account = $this->accounts->find( $id );
			if ( null !== $account ) {
				$accounts[] = $account->to_public_array();
			}
		}
		return new WP_REST_Response(
			array(
				'accounts' => $accounts,
				'redirect' => $result['redirect'],
			)
		);
	}

	/**
	 * The form fields of a request, as typed.
	 *
	 * @since 2.4.0 Was part of `connect()`.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array<string, string> At most 10 fields of at most 2,048 bytes each.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private static function fields( WP_REST_Request $request ): array {
		$fields = array();
		$raw    = $request->get_param( 'fields' );
		foreach ( is_array( $raw ) ? $raw : array() as $name => $value ) {
			// Credentials are passed on as typed; only their size is limited here. Each strategy validates its own.
			if ( is_string( $value ) && strlen( $value ) <= 2048 && count( $fields ) < 10 ) {
				$fields[ sanitize_key( (string) $name ) ] = $value;
			}
		}
		return $fields;
	}

	/**
	 * The error for a site with no usable encryption key.
	 *
	 * @since 0.2.0
	 *
	 * @return WP_Error A 409.
	 */
	private static function no_key(): WP_Error {
		return new WP_Error( 'socdis_no_key', __( 'Social Dispatch has no usable encryption key, so secrets cannot be stored. See the notice at the top of the Social Dispatch screen.', 'social-dispatch' ), array( 'status' => 409 ) );
	}
}
