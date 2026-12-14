<?php
/**
 * Maps the plugin's meta capabilities to yes or no.
 *
 * See docs/ARCHITECTURE.md, section 4.1: checks read
 * `current_user_can( 'socdis_send', $account_id )` or
 * `current_user_can( 'socdis_approve_target', $target_id )`, and map_meta_cap
 * resolves them to `exist` or `do_not_allow`. `user_has_cap` is never used to
 * add capabilities, so nothing can be granted by editing role data.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Access;

use SocialDispatch\Permissions\Action;
use SocialDispatch\Permissions\Resolver;
use SocialDispatch\Permissions\TargetAbility;
use SocialDispatch\Plugin;
use SocialDispatch\Targets\TargetRepository;

/**
 * The map_meta_cap filter.
 *
 * @since 0.2.0
 */
final class MetaCapabilities {

	/**
	 * Meta capability: may open the plugin's screens at all.
	 *
	 * Held by settings managers and by anyone with at least one grant; users
	 * with no grants see no menus (section 4.4).
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const USE_PLUGIN = 'socdis_use_plugin';

	/**
	 * Meta capability: may write a new social post.
	 *
	 * Rule: Create is tied to the item (section 4.2, addition 1). The user
	 * needs Create on at least one active account, and WordPress's own right
	 * to write posts. It is the social post type's `create_posts` capability,
	 * so WordPress's own "Add" screen and button obey it too.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const COMPOSE = 'socdis_compose';

	/**
	 * Meta capability: may read the audit log.
	 *
	 * Held only by users with the Administrator role (super admins on a
	 * network). Being given `socdis_manage_settings` is not enough: the log
	 * names every user and what they did or were refused (threat 19).
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const VIEW_AUDIT = 'socdis_view_audit';

	/**
	 * Builds the mapper.
	 *
	 * @since 0.2.0
	 *
	 * @param Resolver         $resolver   Effective grants.
	 * @param TargetAuthorizer $authorizer Target checks.
	 * @param TargetRepository $targets    Targets.
	 */
	public function __construct(
		private readonly Resolver $resolver,
		private readonly TargetAuthorizer $authorizer,
		private readonly TargetRepository $targets,
	) {
	}

	/**
	 * Hooks the filter.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'map_meta_cap', array( $this, 'map' ), 10, 4 );
	}

	/**
	 * Resolves a plugin meta capability.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string> $caps    Primitive capabilities WordPress would check.
	 * @param string        $cap     The capability asked for.
	 * @param int           $user_id The user.
	 * @param array<mixed>  $args    Extra arguments: the account or target ID.
	 * @return array<string> The primitive capabilities to check.
	 */
	public function map( $caps, $cap, $user_id, $args ): array {
		if ( ! is_string( $cap ) || ! str_starts_with( $cap, 'socdis_' ) || Plugin::CAP_MANAGE_SETTINGS === $cap ) {
			return is_array( $caps ) ? $caps : array();
		}
		$user_id   = absint( $user_id );
		$object_id = isset( $args[0] ) && is_numeric( $args[0] ) ? absint( $args[0] ) : 0;

		return $this->allowed( $cap, $user_id, $object_id ) ? array( 'exist' ) : array( 'do_not_allow' );
	}

	/**
	 * Decides one meta capability.
	 *
	 * @since 0.2.0
	 *
	 * @param string $cap     The capability.
	 * @param int    $user_id The user.
	 * @param int    $object_id The account or target ID.
	 * @return bool Whether allowed. Unknown socdis_ capabilities are refused.
	 */
	private function allowed( string $cap, int $user_id, int $object_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		if ( self::USE_PLUGIN === $cap ) {
			return user_can( $user_id, Plugin::CAP_MANAGE_SETTINGS ) || array() !== $this->resolver->granted_account_ids( $user_id );
		}

		if ( self::VIEW_AUDIT === $cap ) {
			$user = get_userdata( $user_id );
			return ( false !== $user && in_array( 'administrator', $user->roles, true ) ) || ( is_multisite() && is_super_admin( $user_id ) );
		}

		if ( self::COMPOSE === $cap ) {
			return user_can( $user_id, 'edit_posts' ) && $this->authorizer->holds_anywhere( $user_id, Action::Create );
		}

		foreach ( Action::cases() as $action ) {
			if ( $action->capability() === $cap ) {
				return $this->authorizer->holds( $user_id, $object_id, $action );
			}
		}

		$ability = TargetAbility::from_capability( $cap );
		if ( null !== $ability ) {
			$target = $this->targets->find( $object_id );
			return null !== $target && $this->authorizer->can( $user_id, $ability, $target );
		}

		return false;
	}
}
