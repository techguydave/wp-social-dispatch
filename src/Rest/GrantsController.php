<?php
/**
 * REST routes for the permissions matrix.
 *
 * See docs/ARCHITECTURE.md, sections 4.2 and 9 and threats 4 and 18: only
 * `socdis_manage_settings` holders may read or change grants, refused attempts
 * are audited (in short, and only so many a minute for one user: threat 19),
 * and changes are rate limited per user.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Rest;

use SocialDispatch\Accounts\AccountRepository;
use SocialDispatch\Adapters\Registry;
use SocialDispatch\Audit\AuditLog;
use SocialDispatch\Grants\GrantRepository;
use SocialDispatch\Grants\GrantService;
use SocialDispatch\Permissions\Action;
use SocialDispatch\Permissions\Resolver;
use SocialDispatch\Plugin;
use SocialDispatch\Support\RateLimiter;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The /grants and /users/{id}/grants routes.
 *
 * @since 0.2.0
 */
final class GrantsController extends Controller {

	/**
	 * The most grant changes one save of the permissions screen may hold (threat 18).
	 *
	 * @since 0.2.0
	 * @var int
	 */
	public const BATCH_MAX = 500;

	/**
	 * Builds the controller.
	 *
	 * @since 0.2.0
	 *
	 * @param GrantService      $service  Grant changes.
	 * @param GrantRepository   $grants   Stored grants.
	 * @param AccountRepository $accounts Accounts.
	 * @param Resolver          $resolver Effective grants.
	 * @param AuditLog          $audit    Audit log.
	 * @param RateLimiter       $limiter  Per-user limits.
	 * @param Registry          $registry The adapters, for where an account posts (since 2.4.0).
	 */
	public function __construct(
		private readonly GrantService $service,
		private readonly GrantRepository $grants,
		private readonly AccountRepository $accounts,
		private readonly Resolver $resolver,
		private readonly AuditLog $audit,
		private readonly RateLimiter $limiter,
		private readonly Registry $registry,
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
		$change_args = array(
			'account_id'     => array(
				'type'     => 'integer',
				'required' => true,
			),
			'principal_type' => array(
				'type'     => 'string',
				'enum'     => array( 'role', 'user' ),
				'required' => true,
			),
			'principal'      => array(
				'type'     => 'string',
				'required' => true,
			),
			'action'         => array(
				'type'     => 'string',
				'enum'     => array_map( static fn ( Action $action ): string => $action->value, Action::cases() ),
				'required' => true,
			),
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/grants',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'add' ),
					'permission_callback' => array( $this, 'can_change' ),
					'args'                => $change_args,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'remove' ),
					'permission_callback' => array( $this, 'can_change' ),
					'args'                => $change_args,
				),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/grants/batch',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'batch' ),
				'permission_callback' => array( $this, 'can_change' ),
				'args'                => array(
					'grants'   => array(
						'type'     => 'array',
						'maxItems' => self::BATCH_MAX,
						'default'  => array(),
						'items'    => array(
							'type'       => 'object',
							'properties' => $change_args + array(
								'granted' => array(
									'type'     => 'boolean',
									'required' => true,
								),
							),
						),
					),
					'accounts' => array(
						'type'     => 'array',
						'maxItems' => self::BATCH_MAX,
						'default'  => array(),
						'items'    => array(
							'type'       => 'object',
							'properties' => array(
								'id'    => array(
									'type'     => 'integer',
									'required' => true,
								),
								'label' => array( 'type' => 'string' ),
								'require_different_approver' => array( 'type' => 'boolean' ),
							),
						),
					),
				),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/users/(?P<id>\d+)/grants',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'for_user' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
	}

	/**
	 * Permission callback for grant changes: settings managers only, and a refusal is audited.
	 *
	 * Rule: Example 16, self-escalation. A user without `socdis_manage_settings`
	 * who tries to change a grant is refused and the attempt is recorded.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return true|WP_Error True, or the uniform denial.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function can_change( WP_REST_Request $request ): bool|WP_Error {
		if ( current_user_can( Plugin::CAP_MANAGE_SETTINGS ) ) {
			return true;
		}
		// Threat 19: the caller has no rights, so what they sent is recorded in short, and only so many refusals a minute are written down. One user cannot fill the log by asking again and again.
		if ( $this->limiter->allow( RateLimiter::REFUSALS, get_current_user_id() ) ) {
			$this->audit->log(
				'grant.change',
				'denied',
				get_current_user_id(),
				self::int_param( $request, 'account_id' ),
				null,
				null,
				array(
					'principal_type' => self::short( self::string_param( $request, 'principal_type' ) ),
					'principal'      => self::short( self::string_param( $request, 'principal' ) ),
					'action'         => self::short( self::string_param( $request, 'action' ) ),
				)
			);
		}
		return self::denied();
	}

	/**
	 * Cuts a text a refused request sent down to what an audit entry needs.
	 *
	 * @since 2.0.0
	 *
	 * @param string $text The text, as sent.
	 * @return string Its first 64 characters, on one line and without tags.
	 */
	private static function short( string $text ): string {
		return mb_substr( sanitize_text_field( $text ), 0, 64 );
	}

	/**
	 * Everything the matrix screen needs: accounts, roles and the stored grants.
	 *
	 * @since 0.2.0
	 *
	 * @return WP_REST_Response The matrix data.
	 */
	public function index(): WP_REST_Response {
		$accounts = array();
		$grants   = array();
		foreach ( $this->accounts->all() as $account ) {
			// This route is for settings managers only, so it carries what they see of each account's health.
			$accounts[] = $account->to_public_array() + array( 'require_different_approver' => $account->requires_different_approver() ) + AccountsController::quota( $account ) + AccountsController::health( $account ) + AccountsController::place( $account, $this->registry );
			foreach ( $this->grants->grants_for_account( $account->id ) as $row ) {
				$grants[] = array(
					'account_id'     => $account->id,
					'principal_type' => $row['principal_type'],
					'principal'      => $row['principal'],
					'name'           => self::principal_name( $row['principal_type'], $row['principal'] ),
					'action'         => $row['action'],
				);
			}
		}

		$roles = array();
		foreach ( wp_roles()->get_names() as $slug => $name ) {
			$roles[] = array(
				'slug' => (string) $slug,
				'name' => translate_user_role( $name ),
			);
		}

		return new WP_REST_Response(
			array(
				'accounts' => $accounts,
				'roles'    => $roles,
				'actions'  => array_map( static fn ( Action $action ): string => $action->value, Action::cases() ),
				'grants'   => $grants,
			)
		);
	}

	/**
	 * Grants an action to a role or user on an account.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error The matrix data after the change.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function add( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->change( $request, true );
	}

	/**
	 * Revokes an action from a role or user on an account.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error The matrix data after the change.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function remove( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->change( $request, false );
	}

	/**
	 * Saves the permissions screen in one request: grant changes, labels and the different-approver setting.
	 *
	 * Each change is applied and audited exactly as its own route would
	 * (`grant.add`, `grant.remove`, `account.update`); one that names an
	 * unknown account, role or user is skipped and counted in `failed`, and
	 * the others still apply. The whole save counts once against the rate limit.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error The matrix data after the save, with `failed`; 429 over the limit.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function batch( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$actor_id = get_current_user_id();
		if ( ! $this->limiter->allow( RateLimiter::GRANTS, $actor_id ) ) {
			$this->audit->log( 'rate_limited', 'denied', $actor_id, null, null, null, array( 'bucket' => RateLimiter::GRANTS ) );
			return self::too_many();
		}

		$failed   = 0;
		$accounts = $request->get_param( 'accounts' );
		foreach ( is_array( $accounts ) ? $accounts : array() as $change ) {
			$failed += is_array( $change ) && $this->save_account( $actor_id, $change ) ? 0 : 1;
		}

		$actions = array_map( static fn ( Action $action ): string => $action->value, Action::cases() );
		$grants  = $request->get_param( 'grants' );
		foreach ( array_slice( is_array( $grants ) ? $grants : array(), 0, self::BATCH_MAX ) as $change ) {
			$account_id = is_array( $change ) && is_numeric( $change['account_id'] ?? null ) ? absint( $change['account_id'] ) : 0;
			$type       = is_array( $change ) && is_string( $change['principal_type'] ?? null ) ? $change['principal_type'] : '';
			$principal  = is_array( $change ) && is_string( $change['principal'] ?? null ) ? sanitize_text_field( $change['principal'] ) : '';
			$action     = is_array( $change ) && is_string( $change['action'] ?? null ) ? $change['action'] : '';
			$granted    = is_array( $change ) ? ( $change['granted'] ?? null ) : null;
			if ( ! is_bool( $granted ) || ! in_array( $type, array( 'role', 'user' ), true ) || ! in_array( $action, $actions, true ) ) {
				++$failed;
				continue;
			}
			$done    = $granted
				? $this->service->grant( $actor_id, $account_id, $type, $principal, $action )
				: $this->service->revoke( $actor_id, $account_id, $type, $principal, $action );
			$failed += $done ? 0 : 1;
		}

		$response = $this->index();
		$data     = $response->get_data();
		$response->set_data( ( is_array( $data ) ? $data : array() ) + array( 'failed' => $failed ) );
		return $response;
	}

	/**
	 * Stores one account's label and different-approver setting from a save of the permissions screen.
	 *
	 * @since 0.2.0
	 *
	 * @param int                 $actor_id The settings manager.
	 * @param array<mixed, mixed> $change   `id`, and `label` or `require_different_approver` or both.
	 * @return bool Whether the account was updated.
	 */
	private function save_account( int $actor_id, array $change ): bool {
		$id       = is_numeric( $change['id'] ?? null ) ? absint( $change['id'] ) : 0;
		$label    = is_string( $change['label'] ?? null ) ? sanitize_text_field( $change['label'] ) : null;
		$settings = array();
		if ( is_bool( $change['require_different_approver'] ?? null ) ) {
			$settings['require_different_approver'] = $change['require_different_approver'];
		}
		if ( '' === $label || ( null === $label && array() === $settings ) || ! $this->accounts->update( $id, $label, $settings ) ) {
			return false;
		}
		$this->audit->log( 'account.update', 'ok', $actor_id, $id, null, null, $settings + ( null === $label ? array() : array( 'label' => $label ) ) );
		return true;
	}

	/**
	 * One user's grants on every account: those given to them directly, and those in effect.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error The grants, or the uniform denial for an unknown user.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function for_user( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = self::int_param( $request, 'id' );
		if ( false === get_userdata( $user_id ) ) {
			return self::denied();
		}
		$out = array();
		foreach ( $this->accounts->all() as $account ) {
			$direct = array();
			foreach ( $this->grants->grants_for_account( $account->id ) as $row ) {
				if ( 'user' === $row['principal_type'] && (string) $user_id === $row['principal'] ) {
					$direct[] = $row['action'];
				}
			}
			$out[] = array(
				'account_id' => $account->id,
				'direct'     => $direct,
				'effective'  => $account->is_active() ? $this->resolver->effective( $user_id, $account->id )->names() : array(),
			);
		}
		return new WP_REST_Response(
			array(
				'user_id'  => $user_id,
				'accounts' => $out,
			)
		);
	}

	/**
	 * Applies one grant change, within the rate limit.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @param bool            $grant   True to grant, false to revoke.
	 * @return WP_REST_Response|WP_Error The matrix data after the change; 429 over the limit; 400 for an unknown account, role or user.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private function change( WP_REST_Request $request, bool $grant ): WP_REST_Response|WP_Error {
		$actor_id   = get_current_user_id();
		$account_id = self::int_param( $request, 'account_id' );
		if ( ! $this->limiter->allow( RateLimiter::GRANTS, $actor_id ) ) {
			$this->audit->log( 'rate_limited', 'denied', $actor_id, $account_id, null, null, array( 'bucket' => RateLimiter::GRANTS ) );
			return self::too_many();
		}

		$type      = self::string_param( $request, 'principal_type' );
		$principal = sanitize_text_field( self::string_param( $request, 'principal' ) );
		$action    = self::string_param( $request, 'action' );
		$done      = $grant
			? $this->service->grant( $actor_id, $account_id, $type, $principal, $action )
			: $this->service->revoke( $actor_id, $account_id, $type, $principal, $action );
		if ( ! $done ) {
			return new WP_Error( 'socdis_invalid', __( 'That account, role or user does not exist.', 'social-dispatch' ), array( 'status' => 400 ) );
		}
		return $this->index();
	}

	/**
	 * The display name of a role or user.
	 *
	 * @since 0.2.0
	 *
	 * @param string $type      'role' or 'user'.
	 * @param string $principal Role slug or user ID.
	 * @return string The name; the stored value when the role or user is gone.
	 */
	private static function principal_name( string $type, string $principal ): string {
		if ( 'role' === $type ) {
			$names = wp_roles()->get_names();
			return isset( $names[ $principal ] ) ? translate_user_role( $names[ $principal ] ) : $principal;
		}
		$user = get_userdata( absint( $principal ) );
		return false === $user ? $principal : $user->display_name;
	}
}
