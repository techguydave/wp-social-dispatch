<?php
/**
 * The permission truth table, as data.
 *
 * Section 4.3 of docs/ARCHITECTURE.md prints this table. The unit suite reads
 * the printed table and checks every cell against rules(), so the document
 * and the code cannot drift apart.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Permissions;

use SocialDispatch\Workflow\State;

/**
 * Says which grants allow which ability in which state.
 *
 * Each grant contributes a fixed set of cells (an ability in a state). A cell
 * is allowed when any one path to it is satisfied: a path is a set of actions
 * that must all be held, and may also need WordPress's `edit_post` on the item
 * (section 4.2, addition 1). Further guards that depend on the target, such as
 * the different-approver rule, live in Policy.
 *
 * @since 0.2.0
 */
final class TruthTable {

	/**
	 * The table's columns, in the order the document numbers them.
	 *
	 * @since 0.2.0
	 * @since 2.2.0 Column 30, `remove` in `draft`.
	 *
	 * @return list<array{0: TargetAbility, 1: State}> Ability and state pairs.
	 */
	public static function columns(): array {
		$columns = array();
		foreach ( self::view_states() as $state ) {
			$columns[] = array( TargetAbility::ViewContent, $state );
		}
		$columns[] = array( TargetAbility::EditContent, State::Draft );
		$columns[] = array( TargetAbility::EditContent, State::PendingApproval );
		$columns[] = array( TargetAbility::EditContent, State::Sent );
		$columns[] = array( TargetAbility::Submit, State::Draft );
		$columns[] = array( TargetAbility::Withdraw, State::PendingApproval );
		$columns[] = array( TargetAbility::Withdraw, State::Approved );
		$columns[] = array( TargetAbility::Withdraw, State::Scheduled );
		$columns[] = array( TargetAbility::Withdraw, State::Failed );
		$columns[] = array( TargetAbility::Send, State::Draft );
		$columns[] = array( TargetAbility::Approve, State::PendingApproval );
		$columns[] = array( TargetAbility::Reject, State::PendingApproval );
		$columns[] = array( TargetAbility::Reschedule, State::Approved );
		$columns[] = array( TargetAbility::Reschedule, State::Scheduled );
		$columns[] = array( TargetAbility::Unschedule, State::Scheduled );
		$columns[] = array( TargetAbility::Retry, State::Failed );
		$columns[] = array( TargetAbility::Delete, State::Sent );
		$columns[] = array( TargetAbility::Delete, State::DeleteFailed );
		$columns[] = array( TargetAbility::DeleteAndRepost, State::Sent );
		// Since 2.2.0. Last, so the columns before it keep their numbers.
		$columns[] = array( TargetAbility::Remove, State::Draft );
		return $columns;
	}

	/**
	 * The rule list: every column with the paths that allow it.
	 *
	 * @since 0.2.0
	 *
	 * @return list<array{ability: TargetAbility, state: State, paths: list<array{actions: list<Action>, needs_item_edit: bool}>}> One entry per column.
	 */
	public static function rules(): array {
		$rules = array();
		foreach ( self::columns() as $column ) {
			$paths = array();
			foreach ( self::paths() as $path ) {
				if ( in_array( self::key( $column[0], $column[1] ), $path['cells'], true ) ) {
					$paths[] = array(
						'actions'         => $path['actions'],
						'needs_item_edit' => $path['needs_item_edit'],
					);
				}
			}
			$rules[] = array(
				'ability' => $column[0],
				'state'   => $column[1],
				'paths'   => $paths,
			);
		}
		return $rules;
	}

	/**
	 * Whether a set of grants allows an ability in a state.
	 *
	 * @since 0.2.0
	 *
	 * @param GrantSet      $grants        The user's effective grants on the target's account.
	 * @param TargetAbility $ability       The ability asked for.
	 * @param State         $state         The target's current state.
	 * @param bool          $can_edit_item Whether the user has `edit_post` on the target's item.
	 * @return bool True when at least one path is satisfied.
	 */
	public static function allows( GrantSet $grants, TargetAbility $ability, State $state, bool $can_edit_item ): bool {
		$key = self::key( $ability, $state );
		foreach ( self::paths() as $path ) {
			if ( ! in_array( $key, $path['cells'], true ) ) {
				continue;
			}
			if ( $path['needs_item_edit'] && ! $can_edit_item ) {
				continue;
			}
			if ( self::holds_all( $grants, $path['actions'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The paths: what each grant, or pair of grants, unlocks.
	 *
	 * @since 0.2.0
	 * @since 2.1.0 The View path, which holds the view cells Approve, Manage and Delete had of their own.
	 * @since 2.2.0 Create also takes a draft off its item again.
	 *
	 * @return list<array{actions: list<Action>, needs_item_edit: bool, cells: list<string>}> The paths.
	 */
	private static function paths(): array {
		// What View opens: a post from the moment it is submitted, not a draft, which is still its author's own (since 2.1.0).
		$submitted = array();
		foreach ( self::view_states() as $state ) {
			if ( State::Draft !== $state ) {
				$submitted[] = self::key( TargetAbility::ViewContent, $state );
			}
		}

		$timing = array(
			self::key( TargetAbility::Reschedule, State::Approved ),
			self::key( TargetAbility::Reschedule, State::Scheduled ),
			self::key( TargetAbility::Unschedule, State::Scheduled ),
			self::key( TargetAbility::Retry, State::Failed ),
		);

		return array(
			// View looks and changes nothing. Every other right includes it (Action::implies()), so this is how Approve, Manage and Delete see the posts they act on (since 2.1.0; until then each listed its own view cells).
			array(
				'actions'         => array( Action::View ),
				'needs_item_edit' => false,
				'cells'           => $submitted,
			),
			// Create works on the user's own items only, so it needs edit_post.
			array(
				'actions'         => array( Action::Create ),
				'needs_item_edit' => true,
				// A submitted post it sees through View; a draft, its own, only here.
				'cells'           => array(
					self::key( TargetAbility::ViewContent, State::Draft ),
					self::key( TargetAbility::EditContent, State::Draft ),
					self::key( TargetAbility::EditContent, State::PendingApproval ),
					self::key( TargetAbility::Submit, State::Draft ),
					self::key( TargetAbility::Withdraw, State::PendingApproval ),
					self::key( TargetAbility::Withdraw, State::Approved ),
					self::key( TargetAbility::Withdraw, State::Scheduled ),
					self::key( TargetAbility::Withdraw, State::Failed ),
					// Since 2.2.0: whoever may add an account to their post may take it off again while it is still a draft (T20).
					self::key( TargetAbility::Remove, State::Draft ),
				),
			),
			// Sending a draft is a Create-style action on the item (T3 guard).
			array(
				'actions'         => array( Action::Send ),
				'needs_item_edit' => true,
				'cells'           => array( self::key( TargetAbility::Send, State::Draft ) ),
			),
			// Send holders may also move, cancel and retry (section 4.2, addition 2).
			array(
				'actions'         => array( Action::Send ),
				'needs_item_edit' => false,
				'cells'           => $timing,
			),
			array(
				'actions'         => array( Action::Approve ),
				'needs_item_edit' => false,
				'cells'           => array(
					self::key( TargetAbility::EditContent, State::PendingApproval ),
					self::key( TargetAbility::Approve, State::PendingApproval ),
					self::key( TargetAbility::Reject, State::PendingApproval ),
				),
			),
			array(
				'actions'         => array( Action::Manage ),
				'needs_item_edit' => false,
				'cells'           => array_merge(
					array( self::key( TargetAbility::EditContent, State::Sent ) ),
					$timing
				),
			),
			array(
				'actions'         => array( Action::Delete ),
				'needs_item_edit' => false,
				'cells'           => array(
					self::key( TargetAbility::Delete, State::Sent ),
					self::key( TargetAbility::Delete, State::DeleteFailed ),
				),
			),
			// Delete and repost needs Delete plus one way to publish.
			array(
				'actions'         => array( Action::Delete, Action::Send ),
				'needs_item_edit' => false,
				'cells'           => array( self::key( TargetAbility::DeleteAndRepost, State::Sent ) ),
			),
			array(
				'actions'         => array( Action::Delete, Action::Approve ),
				'needs_item_edit' => false,
				'cells'           => array( self::key( TargetAbility::DeleteAndRepost, State::Sent ) ),
			),
		);
	}

	/**
	 * The states in the order the document's view columns use.
	 *
	 * @since 0.2.0
	 *
	 * @return list<State> The states.
	 */
	private static function view_states(): array {
		return array(
			State::Draft,
			State::PendingApproval,
			State::Approved,
			State::Scheduled,
			State::Sending,
			State::Failed,
			State::Sent,
			State::SyncingEdit,
			State::Deleting,
			State::DeleteFailed,
			State::Deleted,
		);
	}

	/**
	 * Whether the grants include every listed action.
	 *
	 * @since 0.2.0
	 *
	 * @param GrantSet $grants  The grants.
	 * @param Action[] $actions The actions that must all be held.
	 * @return bool True when all are held.
	 */
	private static function holds_all( GrantSet $grants, array $actions ): bool {
		foreach ( $actions as $action ) {
			if ( ! $grants->has( $action ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Builds the lookup key for a cell.
	 *
	 * @since 0.2.0
	 *
	 * @param TargetAbility $ability The ability.
	 * @param State         $state   The state.
	 * @return string The key, such as 'approve@pending_approval'.
	 */
	private static function key( TargetAbility $ability, State $state ): string {
		return $ability->value . '@' . $state->value;
	}
}
