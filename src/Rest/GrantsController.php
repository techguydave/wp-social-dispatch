<?php
/**
 * REST routes for the permissions matrix.
 *
 * See docs/ARCHITECTURE.md, sections 4.2 and 9 and threats 4 and 18: only
 * `socdis_manage_settings` holders may read or change grants, refused attempts
 * are audited, and changes are rate limited per user.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Rest;

use SocialDispatch\Accounts\AccountRepository;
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
	 */
	public function __construct(
		private readonly GrantService $service,
		private readonly GrantRepository $grants,
		private readonly AccountRepository $accounts,
		private readonly Resolver $resolver,
		private readonly AuditLog $audit,
		private readonly RateLimiter $limiter,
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
		$this->audit->log(
			'grant.change',
			'denied',
			get_current_user_id(),
			self::int_param( $request, 'account_id' ),
			null,
			null,
			array(
				'principal_type' => self::string_param( $request, 'principal_type' ),
				'principal'      => self::string_param( $request, 'principal' ),
				'action'         => self::string_param( $request, 'action' ),
			)
		);
		return self::denied();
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
			$accounts[] = $account->to_public_array() + array( 'require_different_approver' => $account->requires_different_approver() ) + AccountsController::quota( $account ) + AccountsController::health( $account );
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
