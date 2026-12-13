<?php
/**
 * An immutable set of granted actions on one account.
 *
 * Part of the permissions model (docs/ARCHITECTURE.md, section 4.1). The
 * resolver will build one GrantSet per user and account from the union of the
 * user's own grants and the grants of their roles, then apply implications.
 * Each set belongs to exactly one account, which is how grants are kept from
 * carrying over between accounts.
 *
 * @package SocialDispatch
 * @since   0.1.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Permissions;

/**
 * Value object holding the effective actions a user has on one account.
 *
 * @since 0.1.0
 */
final class GrantSet {

	/**
	 * Granted actions, keyed by their string value to keep them unique.
	 *
	 * @since 0.1.0
	 * @var array<string, Action>
	 */
	private array $actions = array();

	/**
	 * Builds a set from explicit grants, adding every implied action.
	 *
	 * @since 0.1.0
	 *
	 * @param Action ...$granted The actions granted directly.
	 */
	public function __construct( Action ...$granted ) {
		foreach ( $granted as $action ) {
			$this->actions[ $action->value ] = $action;
			foreach ( $action->implies() as $implied ) {
				$this->actions[ $implied->value ] = $implied;
			}
		}
	}

	/**
	 * Builds a set from stored action names, ignoring unknown names.
	 *
	 * Unknown names are dropped rather than rejected so that a grant row left
	 * behind by a removed future action can never grant anything.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed> $names Action names such as 'create' or 'send'.
	 * @return GrantSet The resulting set.
	 */
	public static function from_names( array $names ): GrantSet {
		$actions = array();
		foreach ( $names as $name ) {
			$action = is_string( $name ) ? Action::tryFrom( $name ) : null;
			if ( null !== $action ) {
				$actions[] = $action;
			}
		}
		return new self( ...$actions );
	}

	/**
	 * Returns a new set holding the actions of both sets.
	 *
	 * Effective grants are the union of role grants and user grants.
	 *
	 * @since 0.1.0
	 *
	 * @param GrantSet $other The set to merge with.
	 * @return GrantSet The union.
	 */
	public function union( GrantSet $other ): GrantSet {
		// Both sets already hold their implied actions, so merging the maps is enough.
		$union          = new self();
		$union->actions = array_merge( $this->actions, $other->actions );
		return $union;
	}

	/**
	 * Whether the set includes an action.
	 *
	 * @since 0.1.0
	 *
	 * @param Action $action The action to test.
	 * @return bool True when granted directly or by implication.
	 */
	public function has( Action $action ): bool {
		return isset( $this->actions[ $action->value ] );
	}

	/**
	 * Whether the set includes at least one of the given actions.
	 *
	 * @since 0.1.0
	 *
	 * @param Action ...$actions The actions to test.
	 * @return bool True when any of them is granted.
	 */
	public function has_any( Action ...$actions ): bool {
		foreach ( $actions as $action ) {
			if ( $this->has( $action ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the set is empty.
	 *
	 * A user with an empty set on an account must not see that account at all.
	 *
	 * @since 0.1.0
	 *
	 * @return bool True when nothing is granted.
	 */
	public function is_empty(): bool {
		return array() === $this->actions;
	}

	/**
	 * Returns the granted action names in a stable order.
	 *
	 * @since 0.1.0
	 *
	 * @return list<string> Names in the order the Action enum declares them.
	 */
	public function names(): array {
		$names = array();
		foreach ( Action::cases() as $action ) {
			if ( $this->has( $action ) ) {
				$names[] = $action->value;
			}
		}
		return $names;
	}
}
