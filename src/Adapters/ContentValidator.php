<?php
/**
 * Content checks for the state machine, including each platform's own rules.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters;

use SocialDispatch\Accounts\AccountRepository;
use SocialDispatch\Targets\EffectiveContent;
use SocialDispatch\Targets\ItemState;
use SocialDispatch\Targets\Target;
use SocialDispatch\Workflow\ContentInspector;

/**
 * The Workflow's "content validates" guard (T2 to T4, T14 and T19).
 *
 * Adds the target's platform rules to the basic "there is something to post"
 * check, so content a platform would refuse is stopped when it is submitted
 * or approved, not when the send job runs.
 *
 * @since 0.2.0
 */
final class ContentValidator implements ContentInspector {

	/**
	 * Builds the validator.
	 *
	 * @since 0.2.0
	 *
	 * @param EffectiveContent  $effective Base content merged with overrides; owns the hash.
	 * @param ContentBuilder    $builder   Resolves media.
	 * @param AccountRepository $accounts  Account storage.
	 * @param Registry          $registry  The adapters.
	 */
	public function __construct(
		private readonly EffectiveContent $effective,
		private readonly ContentBuilder $builder,
		private readonly AccountRepository $accounts,
		private readonly Registry $registry,
	) {
	}

	/**
	 * Hashes the target's resolved content.
	 *
	 * @since 0.2.0
	 *
	 * @param Target $target The target.
	 * @return string SHA-256, hex.
	 */
	public function hash( Target $target ): string {
		return $this->effective->hash( $target );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.0.1
	 *
	 * @param Target $target The target, with the content the edit gives it.
	 * @return array{hash: string, dates: array<int|string, array{0: int, 1: int}>} The content's hash and, for an event, its dates.
	 */
	public function snapshot( Target $target ): array {
		return $this->effective->snapshot( $target );
	}

	/**
	 * Says what is wrong with the target's content for its platform.
	 *
	 * @since 0.2.0
	 *
	 * @param Target $target The target.
	 * @return string|null Every problem in one translated message, or null when the content is valid.
	 */
	public function problem( Target $target ): ?string {
		// Threat 23: nothing is submitted, approved or sent from a post that is in the trash or gone.
		$problem = ItemState::problem( $target->item_id ) ?? $this->effective->problem( $target );
		if ( null !== $problem ) {
			return $problem;
		}
		$account = $this->accounts->find( $target->account_id );
		$adapter = null === $account ? null : $this->registry->get( $account->platform );
		// With no adapter there are no platform rules to apply; the send job reports the missing platform.
		if ( null === $adapter ) {
			return null;
		}
		$problems = $adapter->validate( $this->builder->build( $target, $adapter->capabilities() ) );
		// Since 2.0.0: where a message goes out beside an event, it has to pass as a message too.
		$message = $this->builder->announcement( $target, $adapter->capabilities() );
		if ( null !== $message ) {
			$problems = array_values( array_unique( array_merge( $problems, $adapter->validate( $message ) ) ) );
		}
		return array() === $problems ? null : implode( ' ', $problems );
	}
}
