<?php
/**
 * Tells people what happened to their social posts and accounts.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Notifications;

use SocialDispatch\Accounts\Account;
use SocialDispatch\Accounts\AccountRepository;
use SocialDispatch\Crypto\Scrubber;
use SocialDispatch\Permissions\Action;
use SocialDispatch\Plugin;
use SocialDispatch\Rest\TargetPresenter;
use SocialDispatch\Settings;
use SocialDispatch\Targets\Target;
use SocialDispatch\Workflow\Transition;

/**
 * Sends an email and leaves an admin notice (docs/ARCHITECTURE.md, section 11).
 *
 * It listens to the plugin's own actions, so it sees only changes that were
 * committed. Nobody is told about their own action. A message names the
 * account and the item and carries the plugin's own words, a rejection
 * comment or an already scrubbed error; never a token or a platform's raw
 * answer (threat 15).
 *
 * @since 0.2.0
 */
final class Notifier {

	/**
	 * Builds the notifier.
	 *
	 * @since 0.2.0
	 *
	 * @param NoticeStore       $notices    Admin notices.
	 * @param Recipients        $recipients Who to tell.
	 * @param AccountRepository $accounts   Account storage.
	 */
	public function __construct(
		private readonly NoticeStore $notices,
		private readonly Recipients $recipients,
		private readonly AccountRepository $accounts,
	) {
	}

	/**
	 * Hooks the notifier to the plugin's actions.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'socdis_target_transitioned', array( $this, 'transitioned' ), 10, 4 );
		add_action( 'socdis_target_content_edited', array( $this, 'content_edited' ), 10, 4 );
		add_action( 'socdis_account_needs_reconnect', array( $this, 'needs_reconnect' ), 10, 2 );
		add_action( 'socdis_account_token_expiring', array( $this, 'token_expiring' ), 10, 2 );
	}

	/**
	 * Notifies after a state change.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $after      The target after the change.
	 * @param mixed $before     The target before the change; unused.
	 * @param mixed $transition The transition's name.
	 * @param mixed $actor_id   The acting user; 0 for the system.
	 * @return void
	 */
	public function transitioned( mixed $after, mixed $before = null, mixed $transition = '', mixed $actor_id = 0 ): void {
		unset( $before );
		$transition = is_string( $transition ) ? Transition::tryFrom( $transition ) : null;
		$actor_id   = is_numeric( $actor_id ) ? (int) $actor_id : 0;
		if ( ! $after instanceof Target || null === $transition ) {
			return;
		}
		$label = $this->label( $after );
		$title = self::title( $after );

		switch ( $transition ) {
			case Transition::Submit:
				/* translators: 1: account label, 2: the item's title or the start of its text. */
				$this->tell( $this->recipients->approvers( $after->account_id ), $actor_id, 'pending', 'info', sprintf( __( 'A post for %1$s is waiting for approval: %2$s', 'social-dispatch' ), $label, $title ), $after );
				break;

			case Transition::Revoke:
				/* translators: 1: account label, 2: the item's title or the start of its text. */
				$this->tell( $this->recipients->approvers( $after->account_id ), $actor_id, 'pending', 'warning', sprintf( __( 'A scheduled post for %1$s needs approval again, because the person who authorised it no longer may or its content changed: %2$s', 'social-dispatch' ), $label, $title ), $after );
				break;

			case Transition::Approve:
				/* translators: 1: account label, 2: the item's title or the start of its text. */
				$this->tell( array( $after->author_id ), $actor_id, 'approved', 'success', sprintf( __( 'Your post for %1$s was approved and is scheduled: %2$s', 'social-dispatch' ), $label, $title ), $after );
				break;

			case Transition::Reject:
				/* translators: 1: account label, 2: the item's title or the start of its text, 3: the approver's comment. */
				$this->tell( array( $after->author_id ), $actor_id, 'rejected', 'warning', sprintf( __( 'Your post for %1$s was rejected: %2$s. Comment: %3$s', 'social-dispatch' ), $label, $title, $after->rejection_comment ?? '' ), $after );
				break;

			case Transition::Publish:
				// A success needs no email: the notice is enough, and a busy site would otherwise mail on every post.
				/* translators: 1: account label, 2: the item's title or the start of its text. */
				$this->tell( array( $after->author_id ), $actor_id, 'sent', 'success', sprintf( __( 'Your post for %1$s was published: %2$s', 'social-dispatch' ), $label, $title ), $after, false );
				break;

			case Transition::Fail:
				/* translators: 1: account label, 2: the item's title or the start of its text, 3: the reason. */
				$this->tell( array( $after->author_id, $after->authorized_by ?? 0 ), $actor_id, 'failed', 'error', sprintf( __( 'A post for %1$s could not be sent: %2$s. Reason: %3$s', 'social-dispatch' ), $label, $title, $after->last_error ?? '' ), $after );
				break;

			case Transition::DeleteFailed:
				/* translators: 1: account label, 2: the item's title or the start of its text, 3: the reason. */
				$this->tell( array( $actor_id ), 0, 'delete_failed', 'error', sprintf( __( 'The post for %1$s could not be deleted from the platform: %2$s. Reason: %3$s', 'social-dispatch' ), $label, $title, $after->last_error ?? '' ), $after );
				break;

			case Transition::EditSynced:
				if ( null !== $after->last_error ) {
					/* translators: 1: account label, 2: the item's title or the start of its text, 3: the reason. */
					$this->tell( array( $actor_id ), 0, 'edit_failed', 'error', sprintf( __( 'Your change to the live post for %1$s was not applied, and the earlier text was kept: %2$s. Reason: %3$s', 'social-dispatch' ), $label, $title, $after->last_error ), $after );
				}
				break;

			default:
				break;
		}
	}

	/**
	 * Tells an author that an approver changed their pending content.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $after    The target after the edit.
	 * @param mixed $before   The target before the edit; unused.
	 * @param mixed $actor_id The editing user.
	 * @param mixed $review   Whether an Approve holder edited a pending target.
	 * @return void
	 */
	public function content_edited( mixed $after, mixed $before = null, mixed $actor_id = 0, mixed $review = false ): void {
		unset( $before );
		$actor_id = is_numeric( $actor_id ) ? (int) $actor_id : 0;
		if ( ! $after instanceof Target || true !== $review ) {
			return;
		}
		/* translators: 1: account label, 2: the item's title or the start of its text. */
		$this->tell( array( $after->author_id ), $actor_id, 'review_edit', 'info', sprintf( __( 'An approver changed your post for %1$s while reviewing it: %2$s', 'social-dispatch' ), $this->label( $after ), self::title( $after ) ), $after );
	}

	/**
	 * Tells the people who may change a live post that an event's update waits for them.
	 *
	 * Someone who may not manage the account changed an event that is live
	 * there. The update is theirs to approve: they send it from the event's
	 * page on Social Posts, which the notice links to.
	 *
	 * @since 2.0.0
	 *
	 * @param Target $target   The live target whose event changed.
	 * @param int    $actor_id The user who changed the event; 0 for none.
	 * @return void
	 */
	public function update_requested( Target $target, int $actor_id ): void {
		/* translators: 1: account label, 2: the event's title. */
		$message = sprintf( __( 'An event that is live on %1$s was changed in WordPress, and the update is waiting for your approval: %2$s', 'social-dispatch' ), $this->label( $target ), self::title( $target ) );
		$this->tell( $this->recipients->holders( $target->account_id, Action::Manage ), $actor_id, 'update_requested', 'info', $message, $target );
	}

	/**
	 * Tells the person whose change was waiting that it went out.
	 *
	 * @since 2.0.0
	 *
	 * @param Target $target    The target that was brought up to date.
	 * @param int    $asked_by  The user whose change was waiting.
	 * @param int    $actor_id  The user who approved it.
	 * @return void
	 */
	public function update_approved( Target $target, int $asked_by, int $actor_id ): void {
		/* translators: 1: account label, 2: the event's title. */
		$message = sprintf( __( 'Your change to an event was approved and is now on %1$s: %2$s', 'social-dispatch' ), $this->label( $target ), self::title( $target ) );
		$this->tell( array( $asked_by ), $actor_id, 'update_approved', 'success', $message, $target );
	}

	/**
	 * Tells the person whose change was waiting that it was rejected, and why.
	 *
	 * @since 2.1.0
	 *
	 * @param Target $target   The target whose update was rejected.
	 * @param int    $asked_by The user whose change was waiting.
	 * @param int    $actor_id The user who rejected it.
	 * @param string $reason   Why, in their words.
	 * @return void
	 */
	public function update_rejected( Target $target, int $asked_by, int $actor_id, string $reason ): void {
		/* translators: 1: account label, 2: the event's title, 3: the reason given. */
		$message = sprintf( __( 'Your change to an event was not sent to %1$s, so the platform still shows the event as it was: %2$s. Reason: %3$s', 'social-dispatch' ), $this->label( $target ), self::title( $target ), $reason );
		$this->tell( array( $asked_by ), $actor_id, 'update_rejected', 'warning', $message, $target );
	}

	/**
	 * Tells the settings managers that an account stopped working.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $account The account.
	 * @param mixed $reason  Why, in user-safe words.
	 * @return void
	 */
	public function needs_reconnect( mixed $account, mixed $reason = '' ): void {
		if ( ! $account instanceof Account ) {
			return;
		}
		/* translators: 1: account label, 2: the reason. */
		$message = sprintf( __( 'The account %1$s must be reconnected before it can post again. Reason: %2$s', 'social-dispatch' ), $account->label, is_string( $reason ) ? $reason : '' );
		$this->tell( $this->recipients->managers(), 0, 'needs_reconnect', 'error', $message, null );
	}

	/**
	 * Tells the settings managers that an account's token will expire.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $account The account.
	 * @param mixed $days    Whole days left.
	 * @return void
	 */
	public function token_expiring( mixed $account, mixed $days = 0 ): void {
		if ( ! $account instanceof Account ) {
			return;
		}
		$days = is_numeric( $days ) ? max( 0, (int) $days ) : 0;
		/* translators: 1: account label, 2: number of days. */
		$message = sprintf( _n( 'The connection to %1$s expires in %2$d day. Reconnect the account before then to keep posting.', 'The connection to %1$s expires in %2$d days. Reconnect the account before then to keep posting.', $days, 'social-dispatch' ), $account->label, $days );
		$this->tell( $this->recipients->managers(), 0, 'token_expiring', 'warning', $message, null );
	}

	/**
	 * Leaves a notice for each recipient and, unless turned off, emails them.
	 *
	 * @since 0.2.0
	 *
	 * @param array<int>  $user_ids Who to tell; zeros and repeats are dropped.
	 * @param int         $skip     The acting user, who is not told about their own action; 0 for none.
	 * @param string      $event    Short event name, for the email filter.
	 * @param string      $type     Notice type.
	 * @param string      $message  Plain text.
	 * @param Target|null $target   The target concerned, which the link leads to; null to link to the accounts screen.
	 * @param bool        $email    Whether this event is worth an email at all.
	 * @return void
	 */
	private function tell( array $user_ids, int $skip, string $event, string $type, string $message, ?Target $target, bool $email = true ): void {
		$message = Scrubber::shared()->scrub( $message );
		$url     = null === $target
			? Plugin::screen_url( Plugin::ACCOUNTS_SLUG )
			: admin_url( 'admin.php?page=' . Plugin::POSTS_SLUG . '&socdis_item=' . $target->item_id );
		$link    = null === $target ? __( 'Open accounts', 'social-dispatch' ) : __( 'Open in Social Posts', 'social-dispatch' );

		foreach ( array_unique( $user_ids ) as $user_id ) {
			$user = $user_id > 0 && $user_id !== $skip ? get_userdata( $user_id ) : false;
			if ( false === $user ) {
				continue;
			}
			$this->notices->add( $user_id, $type, $message, $url, $link );

			/**
			 * Filters whether a notification is also sent by email.
			 *
			 * @since 0.2.0
			 *
			 * @param bool   $send    Whether to send. Starts as the "email notifications" setting (on by default), and false for events that only leave a notice.
			 * @param string $event   The event: `pending`, `approved`, `rejected`, `sent`, `failed`, `delete_failed`, `edit_failed`, `review_edit`, `needs_reconnect`, `token_expiring`, since 2.0.0 `update_requested` or `update_approved`, or since 2.1.0 `update_rejected`.
			 * @param int    $user_id The recipient.
			 */
			$send = apply_filters( 'socdis_notification_email', $email && Settings::email_notifications(), $event, $user_id );
			if ( true !== $send || ! is_email( $user->user_email ) ) {
				continue;
			}
			wp_mail(
				$user->user_email,
				/* translators: 1: site name, 2: the start of the message. */
				sprintf( __( '[%1$s] Social Dispatch: %2$s', 'social-dispatch' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), wp_html_excerpt( $message, 70, '…' ) ),
				$message . "\n\n" . $link . ': ' . $url . "\n"
			);
		}
	}

	/**
	 * The label of a target's account.
	 *
	 * @since 0.2.0
	 *
	 * @param Target $target The target.
	 * @return string The label.
	 */
	private function label( Target $target ): string {
		$account = $this->accounts->find( $target->account_id );
		return null === $account ? __( 'a removed account', 'social-dispatch' ) : $account->label;
	}

	/**
	 * A short name for a target's item.
	 *
	 * @since 0.2.0
	 *
	 * @param Target $target The target.
	 * @return string The item's title or the start of its text.
	 */
	private static function title( Target $target ): string {
		$title = TargetPresenter::item_title( $target->item_id );
		return '' === $title ? __( '(an item that no longer exists)', 'social-dispatch' ) : $title;
	}
}
