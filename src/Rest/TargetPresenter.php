<?php
/**
 * Decides what a user is shown of a target.
 *
 * See docs/ARCHITECTURE.md, section 4.4: a user who may not view a target's
 * content gets only the account label, the platform and the state. Fields are
 * listed one by one so nothing added to a row later leaks by default (threat 15).
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Rest;

use SocialDispatch\Access\TargetAuthorizer;
use SocialDispatch\Accounts\AccountRepository;
use SocialDispatch\Permissions\TargetAbility;
use SocialDispatch\Targets\EffectiveContent;
use SocialDispatch\Targets\Target;

/**
 * Serialises targets for REST responses.
 *
 * @since 0.2.0
 */
final class TargetPresenter {

	/**
	 * Builds the presenter.
	 *
	 * @since 0.2.0
	 *
	 * @param TargetAuthorizer  $authorizer Target permission checks.
	 * @param AccountRepository $accounts   Accounts.
	 * @param EffectiveContent  $content    Content resolution.
	 */
	public function __construct(
		private readonly TargetAuthorizer $authorizer,
		private readonly AccountRepository $accounts,
		private readonly EffectiveContent $content,
	) {
	}

	/**
	 * Whether the user may see the target's content.
	 *
	 * @since 0.2.0
	 *
	 * @param Target $target  The target.
	 * @param int    $user_id The user.
	 * @return bool True when allowed.
	 */
	public function can_view( Target $target, int $user_id ): bool {
		return $this->authorizer->can( $user_id, TargetAbility::ViewContent, $target );
	}

	/**
	 * The target as the user may see it: in full, or label, platform and state only.
	 *
	 * @since 0.2.0
	 *
	 * @param Target $target  The target.
	 * @param int    $user_id The user.
	 * @return array<string, mixed> The response fields.
	 */
	public function present( Target $target, int $user_id ): array {
		$account = $this->accounts->find( $target->account_id );
		$partial = array(
			'partial'       => true,
			'account_label' => null === $account ? '' : $account->label,
			'platform'      => null === $account ? '' : $account->platform,
			'state'         => $target->state->value,
		);
		if ( ! $this->can_view( $target, $user_id ) ) {
			return $partial;
		}

		$actions = array();
		foreach ( TargetAbility::cases() as $ability ) {
			if ( TargetAbility::ViewContent !== $ability && $this->authorizer->can( $user_id, $ability, $target ) ) {
				$actions[] = $ability->value;
			}
		}

		return array(
			'partial'           => false,
			'id'                => $target->id,
			'item_id'           => $target->item_id,
			'item_title'        => self::item_title( $target->item_id ),
			'account_id'        => $target->account_id,
			'author_id'         => $target->author_id,
			'author_name'       => $target->author_name,
			'override'          => $target->override ?? array(),
			'content'           => $this->content->resolve( $target ),
			'scheduled_at'      => self::date( $target->scheduled_at ),
			'authorized_by'     => $target->authorized_by,
			'authorized_via'    => $target->authorized_via,
			'attempts'          => $target->attempts,
			'remote_url'        => $target->remote_url,
			'last_error'        => $target->last_error,
			'rejection_comment' => $target->rejection_comment,
			'actions'           => $actions,
		) + $partial;
	}

	/**
	 * Formats a Unix time as a UTC RFC 3339 date-time.
	 *
	 * @since 0.2.0
	 *
	 * @param int|null $timestamp Unix time.
	 * @return string|null The date-time, or null.
	 */
	public static function date( ?int $timestamp ): ?string {
		return null === $timestamp ? null : gmdate( 'Y-m-d\TH:i:s\Z', $timestamp );
	}

	/**
	 * A short name for an item: its title, or the start of a social post's text.
	 *
	 * @since 0.2.0
	 *
	 * @param int $item_id The WordPress item.
	 * @return string Plain text; '' when the item is gone.
	 */
	public static function item_title( int $item_id ): string {
		$post = get_post( $item_id );
		if ( ! $post instanceof \WP_Post ) {
			return '';
		}
		$title = '' !== $post->post_title ? $post->post_title : $post->post_content;
		return wp_html_excerpt( wp_strip_all_tags( $title ), 80, '…' );
	}
}
