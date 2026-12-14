<?php
/**
 * Works out who a notification goes to.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Notifications;

use SocialDispatch\Grants\GrantRepository;
use SocialDispatch\Permissions\Action;
use SocialDispatch\Permissions\Resolver;
use SocialDispatch\Plugin;
use SocialDispatch\Settings;

/**
 * Finds the users behind a role in the plugin: an account's approvers, and the settings managers.
 *
 * @since 0.2.0
 */
final class Recipients {

	/**
	 * Most users one event is sent to, so a role with thousands of members cannot turn a submit into a mail run.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	public const LIMIT = 50;

	/**
	 * Builds the finder.
	 *
	 * @since 0.2.0
	 *
	 * @param GrantRepository $grants   Stored grants.
	 * @param Resolver        $resolver Effective grants.
	 */
	public function __construct(
		private readonly GrantRepository $grants,
		private readonly Resolver $resolver,
	) {
	}

	/**
	 * The users who may approve on an account.
	 *
	 * Candidates come from the stored grants (users, and the members of
	 * granted roles) and, with "administrators get all grants" on, the
	 * settings managers. Each is then checked with the resolver, so the list
	 * follows exactly the rule the approve button follows.
	 *
	 * @since 0.2.0
	 *
	 * @param int $account_id The account.
	 * @return list<int> User IDs, at most LIMIT.
	 */
	public function approvers( int $account_id ): array {
		$candidates = array();
		$roles      = array();
		foreach ( $this->grants->grants_for_account( $account_id ) as $grant ) {
			if ( Action::Approve->value !== $grant['action'] ) {
				continue;
			}
			if ( 'user' === $grant['principal_type'] ) {
				$candidates[] = absint( $grant['principal'] );
			} else {
				$roles[] = $grant['principal'];
			}
		}
		if ( array() !== $roles ) {
			$candidates = array_merge(
				$candidates,
				self::ids(
					get_users(
						array(
							'role__in' => $roles,
							'fields'   => 'ID',
							'number'   => self::LIMIT,
							'orderby'  => 'ID',
						)
					)
				)
			);
		}
		if ( Settings::admins_get_all() ) {
			$candidates = array_merge( $candidates, $this->managers() );
		}

		$approvers = array();
		foreach ( array_unique( $candidates ) as $user_id ) {
			if ( count( $approvers ) < self::LIMIT && $this->resolver->holds( $user_id, $account_id, Action::Approve ) ) {
				$approvers[] = $user_id;
			}
		}
		return $approvers;
	}

	/**
	 * The users who manage the plugin's settings and accounts.
	 *
	 * @since 0.2.0
	 *
	 * @return list<int> User IDs, at most LIMIT.
	 */
	public function managers(): array {
		$managers = array();
		$found    = get_users(
			array(
				'capability' => Plugin::CAP_MANAGE_SETTINGS,
				'fields'     => 'ID',
				'number'     => self::LIMIT,
				'orderby'    => 'ID',
			)
		);
		foreach ( self::ids( $found ) as $user_id ) {
			// The query matches roles; this also honours a capability denied to one user.
			if ( user_can( $user_id, Plugin::CAP_MANAGE_SETTINGS ) ) {
				$managers[] = $user_id;
			}
		}
		return $managers;
	}

	/**
	 * Reads user IDs from a user query's result.
	 *
	 * @since 0.2.0
	 *
	 * @param array<mixed> $found What get_users() returned for `fields => ID`.
	 * @return list<int> User IDs.
	 */
	private static function ids( array $found ): array {
		$ids = array();
		foreach ( $found as $id ) {
			if ( is_numeric( $id ) ) {
				$ids[] = (int) $id;
			}
		}
		return $ids;
	}
}
