<?php
/**
 * Contract of an account that can move to another place on its platform without leaving the place it belongs to.
 *
 * @package SocialDispatch
 * @since   2.4.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters;

use SocialDispatch\Accounts\Account;

/**
 * What an adapter adds when its accounts can change where they post, inside a place that stays fixed (a Discord account changes channel, never server).
 *
 * The account keeps its ID, grants, targets and credentials: only its
 * platform-side ID, name and settings change. The fixed place is shown on
 * the Settings screen, read-only, and a reconnect may not change it either.
 *
 * @since 2.4.0
 */
interface MovesWithin {

	/**
	 * The setting that names the fixed place, which neither a move nor a reconnect may change.
	 *
	 * @since 2.4.0
	 *
	 * @return string The settings key, such as "guild_id".
	 */
	public function fixed_setting(): string;

	/**
	 * The fixed place of an account, to show it read-only.
	 *
	 * @since 2.4.0
	 *
	 * @param Account $account The account.
	 * @return array{label: string, id: string, name: string, moves: string}|null What the place is called ("Server"), its ID, its name (empty when not known yet) and what an account moves between inside it ("Channel"); null when the account has none.
	 */
	public function place( Account $account ): ?array;

	/**
	 * Lists where an account may move to inside its fixed place.
	 *
	 * @since 2.4.0
	 *
	 * @param Connection $connection The account, with its stored credentials.
	 * @return array{choices: list<array{value: string, label: string, group: string}>, more: bool, name: string} The choices, as `ListsChoices` gives them, and the fixed place's name as the platform gives it now (empty when unknown).
	 *
	 * @throws ConnectException With a message for the user.
	 */
	public function places( Connection $connection ): array;

	/**
	 * Checks that an account may move to a platform-side ID inside its fixed place, and describes it there.
	 *
	 * @since 2.4.0
	 *
	 * @param Connection $connection The account, with its stored credentials.
	 * @param string     $remote_id  Where to move to, as typed or picked.
	 * @return ConnectedAccount The account as it is after the move, with the same credentials.
	 *
	 * @throws ConnectException With a message for the user, when the place is outside the fixed one or cannot be posted in.
	 */
	public function move( Connection $connection, string $remote_id ): ConnectedAccount;
}
