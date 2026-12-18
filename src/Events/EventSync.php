<?php
/**
 * Keeps a target's events on its platform in step with WordPress.
 *
 * @package SocialDispatch
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Events;

use SocialDispatch\Accounts\AccountRepository;
use SocialDispatch\Adapters\Adapter;
use SocialDispatch\Adapters\AlsoMakesEvents;
use SocialDispatch\Adapters\Connection;
use SocialDispatch\Adapters\Content;
use SocialDispatch\Adapters\ContentBuilder;
use SocialDispatch\Adapters\Failure;
use SocialDispatch\Adapters\PublishResult;
use SocialDispatch\Adapters\Registry;
use SocialDispatch\Adapters\Result;
use SocialDispatch\Audit\AuditLog;
use SocialDispatch\Crypto\Scrubber;
use SocialDispatch\Permissions\Action;
use SocialDispatch\PostTypes\Records;
use SocialDispatch\Queue\ActionSchedulerQueue;
use SocialDispatch\Settings;
use SocialDispatch\Targets\EffectiveContent;
use SocialDispatch\Targets\ItemState;
use SocialDispatch\Targets\Target;
use SocialDispatch\Targets\TargetRepository;
use SocialDispatch\Workflow\Authorizer;
use SocialDispatch\Workflow\Clock;
use SocialDispatch\Workflow\State;

/**
 * Makes, changes and removes one platform event per date of a WordPress event
 * (docs/ARCHITECTURE.md, section 13).
 *
 * An adapter only ever handles one event. This class decides which dates
 * need a call: a single event has one date; a repeating event keeps its next
 * few dates live (the "event window" setting) and gets new ones as old ones
 * pass. The send, edit and delete jobs hand their adapter call to it, so the
 * state machine and its permission checks are exactly those of a post.
 *
 * It never deletes an event from a platform unless the acting user holds the
 * Delete right; a date that is gone from WordPress is otherwise only marked
 * (threat 23).
 *
 * @since 2.0.0
 */
final class EventSync {

	/**
	 * Builds the service.
	 *
	 * @since 2.0.0
	 *
	 * @param OccurrenceRepository $rows      The dates made on platforms.
	 * @param EventContent         $events    Reads the event behind a target.
	 * @param EffectiveContent     $effective Hashes a target's content.
	 * @param ContentBuilder       $builder   Resolves a target's content.
	 * @param TargetRepository     $targets   Target storage.
	 * @param AccountRepository    $accounts  Account storage.
	 * @param Registry             $registry  The adapters.
	 * @param Authorizer           $auth      Permission checks.
	 * @param AuditLog             $audit     The audit log.
	 * @param Clock                $clock     Time source.
	 */
	public function __construct(
		private readonly OccurrenceRepository $rows,
		private readonly EventContent $events,
		private readonly EffectiveContent $effective,
		private readonly ContentBuilder $builder,
		private readonly TargetRepository $targets,
		private readonly AccountRepository $accounts,
		private readonly Registry $registry,
		private readonly Authorizer $auth,
		private readonly AuditLog $audit,
		private readonly Clock $clock,
	) {
	}

	/**
	 * Tells whether a target has ever made an event.
	 *
	 * @since 2.0.0
	 *
	 * @param int $target_id The target.
	 * @return bool True when dates are recorded for it.
	 */
	public function tracks( int $target_id ): bool {
		return array() !== $this->rows->for_target( $target_id ) || null !== $this->rows->message( $target_id );
	}

	/**
	 * The send job's call: makes the events that are not on the platform yet.
	 *
	 * Safe to repeat. A date already live is left alone, so a retry after a
	 * failure half-way carries on with the dates still missing.
	 *
	 * @since 2.0.0
	 *
	 * @param Adapter    $adapter    The adapter.
	 * @param Target     $target     The target, in `sending`.
	 * @param Content    $content    Its content, with the event.
	 * @param Connection $connection The account.
	 * @return PublishResult Done, pointing at the first event to come; or the first failure.
	 */
	public function publish( Adapter $adapter, Target $target, Content $content, Connection $connection ): PublishResult {
		$now     = $this->clock->now();
		$details = $this->events->details( $target, $now );
		if ( null === $details || null === $content->event ) {
			return PublishResult::failed( Failure::permanent( __( 'This post is no longer an event of an events plugin.', 'social-dispatch' ) ) );
		}
		$failure = $this->bring_up_to_date( $adapter, $target, $content, $connection, $details, false, $now );
		if ( null !== $failure ) {
			return PublishResult::failed( $failure );
		}
		$first = self::first( $this->rows->for_target( $target->id ), $now );
		if ( null === $first ) {
			return PublishResult::failed( Failure::permanent( __( 'This repeating event has no dates to come.', 'social-dispatch' ) ) );
		}
		// The events come first, so a message is never left announcing an event that could not be made.
		$failure = $this->announce( $adapter, $target, $connection, $now );
		if ( null !== $failure ) {
			return PublishResult::failed( $failure );
		}
		return PublishResult::done( (string) $first->remote_id, (string) $first->remote_url );
	}

	/**
	 * The edit job's call: brings every live event in line with WordPress.
	 *
	 * Changed dates are updated, new dates in the window are made, and a date
	 * that is gone from WordPress is deleted when the acting user may delete
	 * on the account, and otherwise marked as no longer in WordPress.
	 *
	 * @since 2.0.0
	 *
	 * @param Adapter    $adapter    The adapter.
	 * @param Target     $target     The target, in `syncing_edit`.
	 * @param Content    $content    Its content, with the event.
	 * @param Connection $connection The account.
	 * @param int        $actor_id   The user who asked for the change.
	 * @return Result Success, or the first failure.
	 */
	public function edit( Adapter $adapter, Target $target, Content $content, Connection $connection, int $actor_id ): Result {
		$now     = $this->clock->now();
		$details = $this->events->details( $target, $now );
		if ( null === $details || null === $content->event ) {
			return Result::failed( Failure::permanent( __( 'This post is no longer an event of an events plugin.', 'social-dispatch' ) ) );
		}
		$failure = $this->bring_up_to_date( $adapter, $target, $content, $connection, $details, $this->auth->holds( $actor_id, $target->account_id, Action::Delete ), $now );
		if ( null !== $failure ) {
			return Result::failed( $failure );
		}
		$failure = $this->announce( $adapter, $target, $connection, $now );
		if ( null !== $failure ) {
			return Result::failed( $failure );
		}
		$this->point_at_first( $target, $now );
		return Result::ok();
	}

	/**
	 * The delete job's call: removes the target's events from the platform.
	 *
	 * Dates of a series that are already over are left as they are: they are
	 * the platform's record of what took place.
	 *
	 * @since 2.0.0
	 *
	 * @param Adapter    $adapter    The adapter.
	 * @param Target     $target     The target, in `deleting`.
	 * @param Connection $connection The account.
	 * @return Result Success, or the first failure; safe to repeat.
	 */
	public function delete( Adapter $adapter, Target $target, Connection $connection ): Result {
		$now = $this->clock->now();
		foreach ( $this->rows->for_target( $target->id ) as $row ) {
			if ( ! self::exists( $row ) || ( Occurrence::SINGLE !== $row->key && $row->end <= $now ) ) {
				continue;
			}
			$result = self::remove( $adapter, $target->with_remote( $row->remote_id, $row->remote_url ), $connection );
			if ( null !== $result->failure ) {
				return $result;
			}
			$this->rows->set_status( $row->id, OccurrenceRow::DELETED );
		}
		// The message that went out beside the event goes with it.
		$message = $this->rows->message( $target->id );
		if ( null !== $message && self::exists( $message ) ) {
			$result = $adapter->delete( $target->with_remote( $message->remote_id, $message->remote_url ), $connection );
			if ( null !== $result->failure ) {
				return $result;
			}
			$this->rows->set_status( $message->id, OccurrenceRow::DELETED );
		}
		return Result::ok();
	}

	/**
	 * Tells whether the platform shows something else than WordPress now holds.
	 *
	 * @since 2.0.0
	 *
	 * @param Target $target The target.
	 * @return bool True when a live event differs from its date in WordPress, or its date is gone.
	 */
	public function needs_update( Target $target ): bool {
		$now     = $this->clock->now();
		$details = State::Sent === $target->state ? $this->events->details( $target, $now ) : null;
		if ( null === $details ) {
			return false;
		}
		$hash = $this->effective->hash( $target );
		foreach ( $this->rows->for_target( $target->id ) as $row ) {
			if ( ! $row->is_live() || ( $details->series && $row->start <= $now ) ) {
				continue;
			}
			$occurrence = $details->occurrence( $row->key );
			if ( null === $occurrence || $row->hash !== $hash || $row->start !== $occurrence->start || $row->end !== $occurrence->end ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Tells whether a date has come back that the giver of an edit saw gone.
	 *
	 * An edit of a live event is for the event as it was when the edit was
	 * agreed (`EffectiveContent::stands()` holds its dates to that). One case
	 * only the platform's side can tell: a date that was taken away while its
	 * event is still on the platform. The giver of the edit saw the event
	 * without that date. When the date is listed again by the time the job
	 * runs, whatever its hours, somebody put it back since, and the job would
	 * write those hours to the event that is live (threat 6).
	 *
	 * @since 2.0.1
	 *
	 * @param Target $target The target, with the edit it is syncing.
	 * @param int    $now    The current Unix time.
	 * @return bool True when the event lists a date again that the edit was agreed without, and that date still has an event on the platform.
	 */
	public function date_returned( Target $target, int $now ): bool {
		$agreed  = ( $target->remote_state ?? array() )['edit'] ?? null;
		$seen    = is_array( $agreed ) && is_array( $agreed['dates'] ?? null ) ? $agreed['dates'] : null;
		$details = null === $seen ? null : $this->events->details( $target, $now );
		if ( null === $seen || null === $details ) {
			return false;
		}
		foreach ( $this->rows->for_target( $target->id ) as $row ) {
			if ( self::exists( $row ) && $row->start > $now && ! isset( $seen[ $row->key ] ) && null !== $details->occurrence( $row->key ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The daily job: gives every live repeating event its next dates.
	 *
	 * @since 2.0.0
	 *
	 * @return int How many events were made.
	 */
	public function top_up_all(): int {
		$made = 0;
		foreach ( $this->rows->live_target_ids() as $target_id ) {
			$target = $this->targets->find( $target_id );
			if ( null !== $target ) {
				$made += $this->top_up( $target );
			}
		}
		return $made;
	}

	/**
	 * Makes the dates of a live repeating event that have entered its window.
	 *
	 * New dates go out under the approval the series already has, and only
	 * while that approval still stands: the content is what was last sent,
	 * and whoever authorised it still holds the right (as the send job checks
	 * for a post, threat 7). Nothing is changed or deleted here.
	 *
	 * @since 2.0.0
	 *
	 * @param Target $target The target.
	 * @return int How many events were made.
	 */
	public function top_up( Target $target ): int {
		$now     = $this->clock->now();
		$details = State::Sent === $target->state ? $this->events->details( $target, $now ) : null;
		if ( null === $details || ! $details->series || null !== ItemState::problem( $target->item_id ) ) {
			return 0;
		}
		$rows    = $this->rows->for_target( $target->id );
		$missing = array();
		foreach ( $details->window( Settings::event_window() ) as $occurrence ) {
			if ( ! isset( $rows[ $occurrence->key ] ) || ! self::exists( $rows[ $occurrence->key ] ) ) {
				$missing[] = $occurrence;
			}
		}
		// A date to come that WordPress no longer has stays on the platform, marked, until someone who may delete there updates the event.
		foreach ( $rows as $row ) {
			if ( $row->is_live() && $row->start > $now && null === $details->occurrence( $row->key ) ) {
				$this->rows->set_status( $row->id, OccurrenceRow::ORPHANED );
			}
		}
		if ( array() === $missing ) {
			$this->point_at_first( $target, $now );
			return 0;
		}

		$hash   = $this->effective->hash( $target );
		$latest = null;
		foreach ( $rows as $row ) {
			$latest = OccurrenceRow::DELETED === $row->status ? $latest : $row;
		}
		// Rows come earliest first, and every sync rewrites the dates to come, so the last one holds what was last sent.
		if ( null === $latest || $latest->hash !== $hash ) {
			return 0;
		}
		$authoriser = $target->authorized_by ?? 0;
		if ( $authoriser <= 0 || ! $this->auth->holds( $authoriser, $target->account_id, 'send' === $target->authorized_via ? Action::Send : Action::Approve ) ) {
			$this->audit->record( 'event.top_up', 'denied', 0, $target, array( 'reason' => 'authorization_revoked' ) );
			return 0;
		}
		$account    = $this->accounts->find( $target->account_id );
		$adapter    = null === $account || ! $account->is_active() ? null : $this->registry->get( $account->platform );
		$connection = null === $adapter ? null : $this->accounts->connection( $target->account_id );
		if ( null === $adapter || null === $connection ) {
			return 0;
		}
		$content  = $this->builder->build( $target, $adapter->capabilities() );
		$event    = $content->event;
		$problems = null === $event ? array( 'not_an_event' ) : $adapter->validate( $content );
		if ( null === $event || array() !== $problems ) {
			$this->audit->record( 'event.top_up', 'error', 0, $target, array( 'reason' => implode( ' ', $problems ) ) );
			return 0;
		}

		$made = 0;
		foreach ( $missing as $occurrence ) {
			$failure = $this->create( $adapter, $target, $content, $connection, $occurrence, $hash );
			if ( null !== $failure ) {
				// Tried again with tomorrow's run; the dates already live are not touched.
				$this->audit->record( 'event.top_up', 'error', 0, $target, array( 'reason' => Scrubber::shared()->scrub( $failure->message ) ) );
				break;
			}
			++$made;
		}
		if ( $made > 0 ) {
			$this->audit->record( 'event.top_up', 'ok', 0, $target, array( 'made' => $made ) );
		}
		$this->point_at_first( $target, $now );
		return $made;
	}

	/**
	 * Tells whether a target posts a message, and so is more than an event kept in step.
	 *
	 * @since 2.4.0
	 *
	 * @param Target $target The target.
	 * @return bool False only for an event that goes out as an event alone (`EventContent::posts_message()`).
	 */
	public function posts_message( Target $target ): bool {
		return $this->events->posts_message( $target );
	}

	/**
	 * What a screen shows about a target's event: its dates, and whether the platform is behind.
	 *
	 * @since 2.0.0
	 * @since 2.1.0 `rejected`.
	 *
	 * @param Target $target    The target.
	 * @param int    $viewer_id The user the summary is for; 0 for nobody in particular.
	 * @return array{series: bool, all_day: bool, timezone: string, location: string, description: string, routes: bool, window: int, out_of_date: bool, sending: bool, requested: array{by: string, at: string}|null, rejected: array{by: string, at: string, reason: string}|null, wording: list<string>, review: int, choice: bool, as: string, message_url: string, dates: list<array{key: string, start: string, end: string, status: string, url: string}>}|null The summary; null when the target could not make an event. `sending` says that the platform is behind a change the viewer saved a moment ago and that its update is still in the queue: it goes out by itself, because the viewer holds Manage. `requested` is set while the platform is behind and the change waits for someone who holds Manage to approve it: who changed the event (a display name, or empty) and when. `rejected` (since 2.1.0) is set instead while the platform is behind because someone who holds Manage rejected that change: who (a display name, or empty), when and why. `wording` lists what was written for this account and so does not follow the event ("name", "description", "message"); `review` is set when the event changed a moment ago, or the platform is behind, while the target is live with such wording: the time of the change, or 1 when only the platform's state tells. `choice` says the account also posts messages; `as` is what the author chose there ("event", "message" or "both"); `message_url` is the address of the message live beside the event, or empty.
	 */
	public function summary( Target $target, int $viewer_id = 0 ): ?array {
		$now  = $this->clock->now();
		$caps = $this->events->event_rules( $target->account_id );
		// Read whatever the author chose, so the screen can show what an event would be before the choice is saved.
		$details = null === $caps ? null : $this->events->details( $target, $now, true );
		if ( null === $caps || null === $details ) {
			return null;
		}
		$choice  = $this->events->has_choice( $target );
		$message = $this->rows->message( $target->id );
		$rows    = $this->rows->for_target( $target->id );
		$dates   = array();
		foreach ( $details->window( Settings::event_window() ) as $occurrence ) {
			$row                       = $rows[ $occurrence->key ] ?? null;
			$dates[ $occurrence->key ] = self::date( $occurrence->key, $occurrence->start, $occurrence->end, null !== $row && self::exists( $row ) ? $row : null );
		}
		foreach ( $rows as $row ) {
			// Beyond the window, or gone from WordPress, but still on the platform and still to come.
			if ( ! isset( $dates[ $row->key ] ) && self::exists( $row ) && $row->end > $now ) {
				$gone               = $details->series && null === $details->occurrence( $row->key );
				$dates[ $row->key ] = self::date( $row->key, $row->start, $row->end, $row, $gone );
			}
		}
		usort( $dates, static fn ( array $a, array $b ): int => strcmp( $a['start'], $b['start'] ) );
		$link    = $this->effective->resolve( $target->with_override( null ) )['link'];
		$behind  = $this->needs_update( $target );
		$wording = $this->events->own_wording( $target );
		$request = $behind ? UpdateRequests::find( $target ) : null;
		// A rejected request no longer waits; the screens say who rejected it and why instead (since 2.1.0).
		$refusal = $request['rejected'] ?? null;
		$request = null === $refusal ? $request : null;
		$asker   = null === $request || $request['by'] <= 0 ? false : get_userdata( $request['by'] );
		$refuser = null === $refusal || $refusal['by'] <= 0 ? false : get_userdata( $refusal['by'] );
		// The job a save queues sends the update for someone who holds Manage; until it has run, the screen says so instead of asking for anything. Since 2.0.1 that job acts only for whoever saved last, so only they are told it is on its way.
		$saved   = $behind && $viewer_id > 0 ? LastSave::of( $target->item_id ) : null;
		$sending = null !== $saved && $saved['by'] === $viewer_id && $this->auth->holds( $viewer_id, $target->account_id, Action::Manage ) && ActionSchedulerQueue::event_check_queued( Records::content_post( $target->item_id ), $viewer_id );
		// Wording of the account's own stays as written when the event changes, so its author is asked to look at it.
		$review = State::Sent === $target->state && array() !== $wording ? max( RecentChange::at( Records::content_post( $target->item_id ) ), $behind ? 1 : 0 ) : 0;
		return array(
			'series'      => $details->series,
			'all_day'     => $details->all_day,
			'timezone'    => $details->timezone,
			'location'    => $details->location,
			// What the description is when the account has none of its own.
			'description' => EventContent::fit( $details->description, $caps->event_description, $link ),
			'routes'      => $caps->event_routes,
			'window'      => Settings::event_window(),
			'out_of_date' => $behind,
			'sending'     => $sending,
			'requested'   => null === $request ? null : array(
				'by' => false === $asker ? '' : $asker->display_name,
				'at' => gmdate( 'Y-m-d\TH:i:s\Z', $request['at'] ),
			),
			'rejected'    => null === $refusal ? null : array(
				'by'     => false === $refuser ? '' : $refuser->display_name,
				'at'     => gmdate( 'Y-m-d\TH:i:s\Z', $refusal['at'] ),
				'reason' => $refusal['reason'],
			),
			'wording'     => $wording,
			'review'      => $review,
			'choice'      => $choice,
			'as'          => $this->events->mode( $target ),
			'message_url' => null !== $message && $message->is_live() ? (string) $message->remote_url : '',
			'dates'       => $dates,
		);
	}

	/**
	 * Posts the message that goes out beside a target's event, or brings the one already posted in line.
	 *
	 * Only where the author chose both an event and a message. One message
	 * stands for the whole event, also when it repeats: it is posted with the
	 * first dates and not again when later dates are made. Safe to repeat: a
	 * message that is live with the content last sent is left alone.
	 *
	 * @since 2.0.0
	 *
	 * @param Adapter    $adapter    The adapter.
	 * @param Target     $target     The target.
	 * @param Connection $connection The account.
	 * @param int        $now        The current Unix time.
	 * @return Failure|null Why it failed; null when there is nothing to post or it is in step.
	 */
	private function announce( Adapter $adapter, Target $target, Connection $connection, int $now ): ?Failure {
		$content = $this->builder->announcement( $target, $adapter->capabilities() );
		if ( null === $content ) {
			return null;
		}
		$hash   = $this->effective->hash( $target );
		$row    = $this->rows->message( $target->id );
		$posted = new Occurrence( OccurrenceRow::MESSAGE, $now, $now );
		if ( null === $row || ! self::exists( $row ) ) {
			// A message deleted on purpose is not posted again by a later edit of the event.
			if ( null !== $row ) {
				return null;
			}
			$result = $adapter->publish( $content, $connection );
			if ( ! $result->is_done() ) {
				return $result->failure ?? Failure::permanent( __( 'The platform did not confirm the message.', 'social-dispatch' ) );
			}
			$this->rows->save_live( $target->id, $posted, $result->remote_id, $result->remote_url, $hash );
			return null;
		}
		if ( $row->hash === $hash ) {
			return null;
		}
		$failure = $adapter->edit( $target->with_remote( $row->remote_id, $row->remote_url ), $content, $connection )->failure;
		if ( null !== $failure ) {
			return $failure;
		}
		$this->rows->save_live( $target->id, new Occurrence( OccurrenceRow::MESSAGE, $row->start, $row->end ), $row->remote_id, $row->remote_url, $hash );
		return null;
	}

	/**
	 * Deletes one event from its platform.
	 *
	 * @since 2.0.0
	 *
	 * @param Adapter    $adapter    The adapter.
	 * @param Target     $target     The target, pointing at the event.
	 * @param Connection $connection The account.
	 * @return Result Success or failure.
	 */
	private static function remove( Adapter $adapter, Target $target, Connection $connection ): Result {
		// An adapter that also posts messages has a call of its own for events; elsewhere everything it deletes is one.
		return $adapter instanceof AlsoMakesEvents ? $adapter->delete_event( $target, $connection ) : $adapter->delete( $target, $connection );
	}

	/**
	 * Updates the live events that differ from WordPress and makes the missing ones.
	 *
	 * @since 2.0.0
	 *
	 * @param Adapter      $adapter    The adapter.
	 * @param Target       $target     The target.
	 * @param Content      $content    Its content, with the event.
	 * @param Connection   $connection The account.
	 * @param EventDetails $details    The event as WordPress holds it.
	 * @param bool         $may_delete Whether a date gone from WordPress may be deleted from the platform.
	 * @param int          $now        The current Unix time.
	 * @return Failure|null The first failure; null when everything is in step.
	 */
	private function bring_up_to_date( Adapter $adapter, Target $target, Content $content, Connection $connection, EventDetails $details, bool $may_delete, int $now ): ?Failure {
		$event = $content->event;
		if ( null === $event ) {
			return Failure::permanent( __( 'This post is no longer an event of an events plugin.', 'social-dispatch' ) );
		}
		$hash = $this->effective->hash( $target );
		$rows = $this->rows->for_target( $target->id );
		foreach ( $rows as $row ) {
			// A series lists only its dates to come, so one that has started is history and is left alone.
			if ( ! self::exists( $row ) || ( $details->series && $row->start <= $now ) ) {
				continue;
			}
			$occurrence = $details->occurrence( $row->key );
			$remote     = $target->with_remote( $row->remote_id, $row->remote_url );
			if ( null === $occurrence ) {
				if ( ! $may_delete ) {
					$this->rows->set_status( $row->id, OccurrenceRow::ORPHANED );
					continue;
				}
				$failure = self::remove( $adapter, $remote, $connection )->failure;
				if ( null !== $failure ) {
					return $failure;
				}
				$this->rows->set_status( $row->id, OccurrenceRow::DELETED );
				continue;
			}
			if ( $row->is_live() && $row->hash === $hash && $row->start === $occurrence->start && $row->end === $occurrence->end ) {
				continue;
			}
			$failure = $adapter->edit( $remote, $content->with_event( $event->at( $occurrence->key, $occurrence->start, $occurrence->end ) ), $connection )->failure;
			if ( null !== $failure ) {
				return $failure;
			}
			$this->rows->save_live( $target->id, $occurrence, $row->remote_id, $row->remote_url, $hash );
		}
		foreach ( $details->window( Settings::event_window() ) as $occurrence ) {
			if ( isset( $rows[ $occurrence->key ] ) && self::exists( $rows[ $occurrence->key ] ) ) {
				continue;
			}
			$failure = $this->create( $adapter, $target, $content, $connection, $occurrence, $hash );
			if ( null !== $failure ) {
				return $failure;
			}
		}
		return null;
	}

	/**
	 * Makes one date's event on the platform and records it.
	 *
	 * @since 2.0.0
	 *
	 * @param Adapter    $adapter    The adapter.
	 * @param Target     $target     The target.
	 * @param Content    $content    Its content, with the event.
	 * @param Connection $connection The account.
	 * @param Occurrence $occurrence The date.
	 * @param string     $hash       The hash of the target's content.
	 * @return Failure|null Why it failed; null when the event was made.
	 */
	private function create( Adapter $adapter, Target $target, Content $content, Connection $connection, Occurrence $occurrence, string $hash ): ?Failure {
		$event = $content->event;
		if ( null === $event ) {
			return Failure::permanent( __( 'This post is no longer an event of an events plugin.', 'social-dispatch' ) );
		}
		$result = $adapter->publish( $content->with_event( $event->at( $occurrence->key, $occurrence->start, $occurrence->end ) ), $connection );
		if ( ! $result->is_done() ) {
			return $result->failure ?? Failure::permanent( __( 'The platform did not confirm the event.', 'social-dispatch' ) );
		}
		$this->rows->save_live( $target->id, $occurrence, $result->remote_id, $result->remote_url, $hash );
		return null;
	}

	/**
	 * Points a sent target at its first event to come, which is where its "View" link leads.
	 *
	 * @since 2.0.0
	 *
	 * @param Target $target The target.
	 * @param int    $now    The current Unix time.
	 * @return void
	 */
	private function point_at_first( Target $target, int $now ): void {
		$first = self::first( $this->rows->for_target( $target->id ), $now );
		if ( null === $first || ( $first->remote_id === $target->remote_id && $first->remote_url === $target->remote_url ) ) {
			return;
		}
		$this->targets->update_if_state(
			$target->id,
			$target->state,
			array(
				'remote_id'  => $first->remote_id,
				'remote_url' => $first->remote_url,
			)
		);
	}

	/**
	 * The live event that comes first: the next one to start, or failing that the latest one.
	 *
	 * @since 2.0.0
	 *
	 * @param array<string, OccurrenceRow> $rows The target's rows, earliest first.
	 * @param int                          $now  The current Unix time.
	 * @return OccurrenceRow|null The row; null when nothing is live.
	 */
	private static function first( array $rows, int $now ): ?OccurrenceRow {
		$latest = null;
		foreach ( $rows as $row ) {
			if ( ! $row->is_live() ) {
				continue;
			}
			if ( $row->start > $now ) {
				return $row;
			}
			$latest = $row;
		}
		return $latest;
	}

	/**
	 * Tells whether a row's event is on the platform, live or left there after its date went from WordPress.
	 *
	 * @since 2.0.0
	 *
	 * @param OccurrenceRow $row The row.
	 * @return bool True when the platform still has the event.
	 */
	private static function exists( OccurrenceRow $row ): bool {
		return OccurrenceRow::DELETED !== $row->status && null !== $row->remote_id && '' !== $row->remote_id;
	}

	/**
	 * One date as a screen lists it.
	 *
	 * @since 2.0.0
	 *
	 * @param string             $key   The date's key.
	 * @param int                $start Start, as Unix time.
	 * @param int                $end   End.
	 * @param OccurrenceRow|null $row   Its event on the platform, when there is one.
	 * @param bool               $gone  Whether WordPress no longer has the date.
	 * @return array{key: string, start: string, end: string, status: string, url: string} The date; its status is "planned" until its event is made.
	 */
	private static function date( string $key, int $start, int $end, ?OccurrenceRow $row, bool $gone = false ): array {
		return array(
			'key'    => $key,
			'start'  => gmdate( 'Y-m-d\TH:i:s\Z', $start ),
			'end'    => gmdate( 'Y-m-d\TH:i:s\Z', $end ),
			'status' => null === $row ? 'planned' : ( $gone ? OccurrenceRow::ORPHANED : $row->status ),
			'url'    => null === $row ? '' : (string) $row->remote_url,
		);
	}
}
