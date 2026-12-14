<?php
/**
 * REST routes for accounts.
 *
 * See docs/ARCHITECTURE.md, section 9: any grant holder may list the accounts
 * visible to them, never with credentials; only settings managers may change
 * or disconnect one. Connecting real accounts arrives with the adapters.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Rest;

use SocialDispatch\Accounts\Account;
use SocialDispatch\Accounts\AccountRepository;
use SocialDispatch\Audit\AuditLog;
use SocialDispatch\Crypto\CryptoException;
use SocialDispatch\Crypto\Secret;
use SocialDispatch\Permissions\Resolver;
use SocialDispatch\Plugin;
use SocialDispatch\Support\MockPlatform;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The /accounts routes.
 *
 * @since 0.2.0
 */
final class AccountsController extends Controller {

	/**
	 * Builds the controller.
	 *
	 * @since 0.2.0
	 *
	 * @param AccountRepository $accounts Accounts.
	 * @param Resolver          $resolver Effective grants.
	 * @param AuditLog          $audit    Audit log.
	 */
	public function __construct(
		private readonly AccountRepository $accounts,
		private readonly Resolver $resolver,
		private readonly AuditLog $audit,
	) {
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/accounts',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'index' ),
				'permission_callback' => array( $this, 'can_use' ),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/accounts/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'update' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'label'                      => array( 'type' => 'string' ),
					'require_different_approver' => array( 'type' => 'boolean' ),
				),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/accounts/(?P<id>\d+)/disconnect',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'disconnect' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);

		// Section 6: the mock platform exists only where a developer turned it on, or in a CI development build.
		if ( MockPlatform::enabled() ) {
			register_rest_route(
				self::REST_NAMESPACE,
				'/accounts/mock',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'connect_mock' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'label' => array(
							'type'     => 'string',
							'required' => true,
						),
					),
				)
			);
		}
	}

	/**
	 * Lists the accounts the user may see, with the actions they hold on each.
	 *
	 * @since 0.2.0
	 *
	 * @return WP_REST_Response The accounts.
	 */
	public function index(): WP_REST_Response {
		$user_id = get_current_user_id();
		$manager = current_user_can( Plugin::CAP_MANAGE_SETTINGS );
		$visible = $this->resolver->granted_account_ids( $user_id );
		$out     = array();
		foreach ( $this->accounts->all() as $account ) {
			// Section 4.4: an account is visible to holders of a grant on it, and to those who administer accounts.
			if ( ! $manager && ! in_array( $account->id, $visible, true ) ) {
				continue;
			}
			$out[] = $this->present( $account, $user_id, $manager );
		}
		return new WP_REST_Response( $out );
	}

	/**
	 * Changes an account's label or its different-approver setting.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error The account, or the uniform denial.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id       = self::int_param( $request, 'id' );
		$label    = $request->has_param( 'label' ) ? sanitize_text_field( self::string_param( $request, 'label' ) ) : null;
		$settings = array();
		if ( is_bool( $request->get_param( 'require_different_approver' ) ) ) {
			$settings['require_different_approver'] = $request->get_param( 'require_different_approver' );
		}
		if ( '' === $label || ! $this->accounts->update( $id, $label, $settings ) ) {
			return self::denied();
		}
		$this->audit->log( 'account.update', 'ok', get_current_user_id(), $id, null, null, $settings + ( null === $label ? array() : array( 'label' => $label ) ) );
		return $this->one( $id );
	}

	/**
	 * Disconnects an account: its credentials are wiped and it becomes read-only.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error The account, or the uniform denial.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function disconnect( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id = self::int_param( $request, 'id' );
		if ( null === $this->accounts->find( $id ) ) {
			return self::denied();
		}
		$this->accounts->disconnect( $id );
		$this->resolver->flush();
		$this->audit->log( 'account.disconnect', 'ok', get_current_user_id(), $id, null, null );
		return $this->one( $id );
	}

	/**
	 * Adds an account on the mock platform, for development and tests.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error The new account; 409 without an encryption key.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function connect_mock( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$label = sanitize_text_field( self::string_param( $request, 'label' ) );
		if ( '' === $label ) {
			return new WP_Error( 'socdis_invalid', __( 'Give the account a label.', 'social-dispatch' ), array( 'status' => 400 ) );
		}
		try {
			$id = $this->accounts->connect( 'mock', 'mock-' . wp_generate_uuid4(), $label, $label, new Secret( '{}' ), null, get_current_user_id() );
		} catch ( CryptoException $e ) {
			return new WP_Error( 'socdis_no_key', __( 'Add the encryption key to wp-config.php before connecting accounts.', 'social-dispatch' ), array( 'status' => 409 ) );
		}
		$this->audit->log( 'account.connect', 'ok', get_current_user_id(), $id, null, null, array( 'platform' => 'mock' ) );
		return $this->one( $id );
	}

	/**
	 * Responds with one account, as a settings manager sees it.
	 *
	 * @since 0.2.0
	 *
	 * @param int $account_id The account.
	 * @return WP_REST_Response|WP_Error The account, or the uniform denial.
	 */
	private function one( int $account_id ): WP_REST_Response|WP_Error {
		$account = $this->accounts->find( $account_id );
		return null === $account ? self::denied() : new WP_REST_Response( $this->present( $account, get_current_user_id(), true ) );
	}

	/**
	 * The fields of an account a user may see. Never credentials (threat 15).
	 *
	 * @since 0.2.0
	 *
	 * @param Account $account The account.
	 * @param int     $user_id The user.
	 * @param bool    $manager Whether the user manages settings, and so sees the account's settings.
	 * @return array<string, mixed> The response fields.
	 */
	private function present( Account $account, int $user_id, bool $manager ): array {
		$fields = $account->to_public_array();
		// Grants on a disconnected account are kept but ignored (section 2).
		$fields['grants'] = $account->is_active() ? $this->resolver->effective( $user_id, $account->id )->names() : array();
		if ( $manager ) {
			$fields['require_different_approver'] = $account->requires_different_approver();
		}
		return $fields;
	}
}
