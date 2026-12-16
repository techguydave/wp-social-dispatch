<?php
/**
 * Changes grants, with the permission check and audit trail.
 *
 * See docs/ARCHITECTURE.md, section 4.2 and threat 4: only `socdis_manage_settings`
 * holders may change grants, and `socdis_manage_settings` itself can never be
 * granted through the plugin.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Grants;

use SocialDispatch\Access\WpUserDirectory;
use SocialDispatch\Accounts\AccountRepository;
use SocialDispatch\Audit\AuditLog;
use SocialDispatch\Permissions\Action;
use SocialDispatch\Permissions\Resolver;
use SocialDispatch\Plugin;

/**
 * Grants and revokes per-account actions.
 *
 * @since 0.2.0
 */
final class GrantService {

	/**
	 * Builds the service.
	 *
	 * @since 0.2.0
	 *
	 * @param GrantRepository   $grants   Grant storage.
	 * @param AccountRepository $accounts Accounts.
	 * @param Resolver          $resolver Resolver whose cache is flushed on change.
	 * @param AuditLog          $audit    Audit log.
	 */
	public function __construct(
		private readonly GrantRepository $grants,
		private readonly AccountRepository $accounts,
		private readonly Resolver $resolver,
		private readonly AuditLog $audit,
	) {
	}

	/**
	 * Grants an action to a role or user on an account.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $actor_id       The user making the change.
	 * @param int    $account_id     The account.
	 * @param string $principal_type 'role' or 'user'.
	 * @param string $principal      Role slug or user ID.
	 * @param string $action         Action name.
	 * @return bool True when the grant now exists; false when refused or invalid.
	 */
	public function grant( int $actor_id, int $account_id, string $principal_type, string $principal, string $action ): bool {
		return $this->change( 'grant.add', $actor_id, $account_id, $principal_type, $principal, $action );
	}

	/**
	 * Revokes an action from a role or user on an account.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $actor_id       The user making the change.
	 * @param int    $account_id     The account.
	 * @param string $principal_type 'role' or 'user'.
	 * @param string $principal      Role slug or user ID.
	 * @param string $action         Action name.
	 * @return bool True when the grant no longer exists; false when refused or invalid.
	 */
	public function revoke( int $actor_id, int $account_id, string $principal_type, string $principal, string $action ): bool {
		return $this->change( 'grant.remove', $actor_id, $account_id, $principal_type, $principal, $action );
	}

	/**
	 * Checks, applies and audits one change.
	 *
	 * @since 0.2.0
	 *
	 * @param string $event          "grant.add" or "grant.remove".
	 * @param int    $actor_id       The user making the change.
	 * @param int    $account_id     The account.
	 * @param string $principal_type 'role' or 'user'.
	 * @param string $principal      Role slug or user ID.
	 * @param string $action         Action name.
	 * @return bool Whether it was applied.
	 */
	private function change( string $event, int $actor_id, int $account_id, string $principal_type, string $principal, string $action ): bool {
		$context = array(
			'principal_type' => $principal_type,
			'principal'      => $principal,
			'action'         => $action,
		);

		if ( ! user_can( $actor_id, Plugin::CAP_MANAGE_SETTINGS ) ) {
			// Threat 4: attempted self-escalation is recorded.
			$this->audit->log( $event, 'denied', $actor_id, $account_id, null, null, $context );
			return false;
		}

		if ( null === Action::tryFrom( $action ) || null === $this->accounts->find( $account_id ) || ! self::valid_principal( $principal_type, $principal ) ) {
			$this->audit->log( $event, 'error', $actor_id, $account_id, null, null, $context + array( 'reason' => 'invalid' ) );
			return false;
		}

		// Since 2.0.1, on a network: a grant is given only to a member of this site, because one given to anybody else would lie in wait until they join. Taking a grant away stays possible for anyone.
		if ( 'grant.add' === $event && 'user' === $principal_type && ! WpUserDirectory::is_member( absint( $principal ) ) ) {
			$this->audit->log( $event, 'error', $actor_id, $account_id, null, null, $context + array( 'reason' => 'not_a_member' ) );
			return false;
		}

		if ( 'grant.add' === $event ) {
			$this->grants->add( $account_id, $principal_type, $principal, $action, $actor_id );
		} else {
			$this->grants->remove( $account_id, $principal_type, $principal, $action );
		}
		$this->resolver->flush();
		$this->audit->log( $event, 'ok', $actor_id, $account_id, null, null, $context );
		return true;
	}

	/**
	 * Whether a principal exists: a registered role, or an existing user.
	 *
	 * @since 0.2.0
	 *
	 * @param string $type      'role' or 'user'.
	 * @param string $principal Role slug or user ID.
	 * @return bool True when valid.
	 */
	private static function valid_principal( string $type, string $principal ): bool {
		if ( 'role' === $type ) {
			return null !== get_role( $principal );
		}
		if ( 'user' === $type ) {
			return 1 === preg_match( '/^[1-9]\d*$/', $principal ) && false !== get_userdata( absint( $principal ) );
		}
		return false;
	}
}
