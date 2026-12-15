<?php
/**
 * Contract of a platform that posts messages and makes events from one account.
 *
 * @package SocialDispatch
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters;

use SocialDispatch\Targets\Target;

/**
 * What an adapter adds when its accounts do both (Discord).
 *
 * A platform that makes events only needs none of this: everything it
 * publishes, edits or deletes is an event. Where an account does both, the
 * content says which of the two to publish or edit, but a delete carries no
 * content, so it cannot tell whether a target points at an event or at a
 * message. Hence a call of its own.
 *
 * @since 2.0.0
 */
interface AlsoMakesEvents {

	/**
	 * Deletes an event, as against a message.
	 *
	 * @since 2.0.0
	 *
	 * @param Target     $target     The target, pointing at the event.
	 * @param Connection $connection The account.
	 * @return Result Success, also when the event was already gone.
	 */
	public function delete_event( Target $target, Connection $connection ): Result;
}
