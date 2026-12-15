<?php
/**
 * Keeps a target's events on its platform in step with WordPress.
 *
 * @package SocialDispatch
 * @since   1.6.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Events;

use SocialDispatch\Accounts\AccountRepository;
use SocialDispatch\Adapters\Adapter;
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
 * @since 1.6.0
 */
final class EventSync {

	/**
	 * Builds the service.
	 *
	 * @since 1.6.0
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
	 * @since 1.6.0
	 *
	 * @param int $target_id The target.
	 * @return bool True when dates are recorded for it.
	 */
	public function tracks( int $target_id ): bool {
		return array() !== $this->rows->for_target( $target_id );
	}

	/**
	 * The send job's call: makes the events that are not on the platform yet.
	 *
	 * Safe to repeat. A date already live is left alone, so a retry after a
	 * failure half-way carries on with the dates still missing.
	 *
	 * @since 1.6.0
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
		return PublishResult::done( (string) $first->remote_id, (string) $first->remote_url );
	}

	/**
	 * The edit job's call: brings every live event in line with WordPress.
	 *
	 * Changed dates are updated, new dates in the window are made, and a date
	 * that is gone from WordPress is deleted when the acting user may delete
	 * on the account, and otherwise marked as no longer in WordPress.
	 *
	 * @since 1.6.0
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
		$this->point_at_first( $target, $now );
		return Result::ok();
	}

	/**
	 * The delete job's call: removes the target's events from the platform.
	 *
	 * Dates of a series that are already over are left as they are: they are
	 * the platform's record of what took place.
	 *
	 * @since 1.6.0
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
			$result = $adapter->delete( $target->with_remote( $row->remote_id, $row->remote_url ), $connection );
			if ( null !== $result->failure ) {
				return $result;
			}
			$this->rows->set_status( $row->id, OccurrenceRow::DELETED );
		}
		return Result::ok();
	}

	/**
	 * Tells whether the platform shows something else than WordPress now holds.
	 *
	 * @since 1.6.0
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
	 * The daily job: gives every live repeating event its next dates.
	 *
	 * @since 1.6.0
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
	 * @since 1.6.0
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
	 * What a screen shows about a target's event: its dates, and whether the platform is behind.
	 *
	 * @since 1.6.0
	 *
	 * @param Target $target The target.
	 * @return array{series: bool, all_day: bool, timezone: string, location: string, description: string, routes: bool, window: int, out_of_date: bool, dates: list<array{key: string, start: string, end: string, status: string, url: string}>}|null The summary; null when the target posts a message.
	 */
	public function summary( Target $target ): ?array {
		$now     = $this->clock->now();
		$caps    = $this->events->event_rules( $target->account_id );
		$details = null === $caps ? null : $this->events->details( $target, $now );
		if ( null === $caps || null === $details ) {
			return null;
		}
		$rows  = $this->rows->for_target( $target->id );
		$dates = array();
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
		$link = $this->effective->resolve( $target->with_override( null ) )['link'];
		return array(
			'series'      => $details->series,
			'all_day'     => $details->all_day,
			'timezone'    => $details->timezone,
			'location'    => $details->location,
			// What the description is when the account has none of its own.
			'description' => EventContent::fit( $details->description, $caps->event_description, $link ),
			'routes'      => $caps->event_routes,
			'window'      => Settings::event_window(),
			'out_of_date' => $this->needs_update( $target ),
			'dates'       => $dates,
		);
	}

	/**
	 * Updates the live events that differ from WordPress and makes the missing ones.
	 *
	 * @since 1.6.0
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
				$failure = $adapter->delete( $remote, $connection )->failure;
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
	 * @since 1.6.0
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
	 * @since 1.6.0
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
	 * @since 1.6.0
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
	 * @since 1.6.0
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
	 * @since 1.6.0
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
