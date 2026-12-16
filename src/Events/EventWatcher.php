<?php
/**
 * Notices when an event that has live targets is saved.
 *
 * @package SocialDispatch
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Events;

use SocialDispatch\Audit\AuditLog;
use SocialDispatch\Notifications\Notifier;
use SocialDispatch\Permissions\Action;
use SocialDispatch\PostTypes\Records;
use SocialDispatch\Queue\ActionSchedulerQueue;
use SocialDispatch\Targets\Target;
use SocialDispatch\Targets\TargetRepository;
use SocialDispatch\Workflow\Authorizer;
use SocialDispatch\Workflow\State;
use SocialDispatch\Workflow\Transition;
use SocialDispatch\Workflow\Workflow;

/**
 * Carries a change of a WordPress event to the platforms it is live on.
 *
 * Saving an event queues one job. For each of the event's sent targets the
 * job does what the saving user could do by hand: when that user holds
 * Manage on the account, it starts the same edit the "Update" button starts
 * (transition T14, checked by the Workflow like any other). Otherwise the
 * change waits for approval: the target is left alone, a request is opened
 * (`UpdateRequests`), and the people who hold Manage on the account are
 * told once that the update is theirs to send. When one of them does, the
 * request ends and the person whose change waited is told. Where nothing
 * changed it makes the new dates of a series.
 *
 * A job speaks for the event as its user saved it. Between a save and its
 * job somebody else may save too, so every save is written down
 * (`LastSave`), and a job whose user is no longer the one who saved last
 * leaves what is behind to that later save's job. Otherwise the change of
 * someone without Manage would go out in the name of someone who holds it
 * (since 2.0.1, threat 7).
 *
 * Wording written for one account (an event name, description or message
 * of its own) is part of the target and does not follow the event: the edit
 * carries the new date, time and place and sends that wording again as it
 * is. So that the person who changed the event hears of it, a save that
 * changed the event leaves a mark (`RecentChange`) for the screen that
 * opens next, which warns about the accounts that have such wording.
 *
 * @since 2.0.0
 */
final class EventWatcher {

	/**
	 * The events whose title, text or excerpt changed in this request, by post ID.
	 *
	 * @since 2.0.0
	 * @var array<int, true>
	 */
	private array $reworded = array();

	/**
	 * Builds the watcher.
	 *
	 * @since 2.0.0
	 *
	 * @param EventContent         $events   Reads the event behind an item.
	 * @param EventSync            $sync     Tells what is behind and makes new dates.
	 * @param TargetRepository     $targets  Target storage.
	 * @param Authorizer           $auth     Permission checks.
	 * @param Workflow             $workflow The state machine.
	 * @param ActionSchedulerQueue $queue    Schedules the job.
	 * @param Notifier             $notifier Tells people about an update that waits, and about one that went out.
	 * @param AuditLog             $audit    The audit log.
	 */
	public function __construct(
		private readonly EventContent $events,
		private readonly EventSync $sync,
		private readonly TargetRepository $targets,
		private readonly Authorizer $auth,
		private readonly Workflow $workflow,
		private readonly ActionSchedulerQueue $queue,
		private readonly Notifier $notifier,
		private readonly AuditLog $audit,
	) {
	}

	/**
	 * Hooks the watcher into WordPress.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function register(): void {
		// Late, so an events plugin that stores its dates on the same hook has run.
		add_action( 'post_updated', array( $this, 'updated' ), 10, 3 );
		add_action( 'save_post', array( $this, 'saved' ), 99, 1 );
		add_action( ActionSchedulerQueue::EVENTS, array( $this, 'run' ), 10, 2 );
		add_action( 'socdis_target_transitioned', array( $this, 'transitioned' ), 10, 4 );
	}

	/**
	 * Notes that a save changed what a post says, which only this moment can tell: afterwards the earlier wording is gone.
	 *
	 * @since 2.0.0
	 *
	 * @param mixed $post_id The saved post, as WordPress passes it.
	 * @param mixed $after   The post as saved.
	 * @param mixed $before  The post as it was.
	 * @return void
	 */
	public function updated( $post_id, $after = null, $before = null ): void {
		if ( ! $after instanceof \WP_Post || ! $before instanceof \WP_Post ) {
			return;
		}
		if ( $after->post_title !== $before->post_title || $after->post_content !== $before->post_content || $after->post_excerpt !== $before->post_excerpt ) {
			$this->reworded[ $after->ID ] = true;
		}
	}

	/**
	 * Queues the job when a shared event is saved, writes down who saved it, and marks the event as changed when it was.
	 *
	 * @since 2.0.0
	 * @since 2.0.1 Writes down who saved.
	 *
	 * @param mixed $post_id The saved post, as WordPress passes it.
	 * @return void
	 */
	public function saved( $post_id ): void {
		$post_id = is_numeric( $post_id ) ? absint( $post_id ) : 0;
		if ( $post_id <= 0 || false !== wp_is_post_revision( $post_id ) || false !== wp_is_post_autosave( $post_id ) || ! $this->events->sources()->is_event( $post_id ) ) {
			return;
		}
		// An event nobody shared has nothing to bring up to date.
		$record = Records::record_for( $post_id );
		if ( $record <= 0 ) {
			return;
		}
		// Written down before the job is queued: the job acts only for the person who saved last (since 2.0.1).
		LastSave::note( $record, get_current_user_id(), time() );
		$this->queue->queue_event_check( $post_id, get_current_user_id() );
		// A save that changed nothing, such as one of another tab's settings, is no reason to warn anyone.
		if ( isset( $this->reworded[ $post_id ] ) || $this->behind( $record ) ) {
			RecentChange::note( $post_id, time() );
		}
	}

	/**
	 * Tells whether a platform shows something else than the event now holds.
	 *
	 * @since 2.0.0
	 *
	 * @param int $record The event's record.
	 * @return bool True when a live event of one of its targets differs from WordPress.
	 */
	private function behind( int $record ): bool {
		foreach ( $this->targets->for_item( $record ) as $target ) {
			if ( State::Sent === $target->state && $this->sync->needs_update( $target ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Runs the job.
	 *
	 * @since 2.0.0
	 * @since 2.0.1 Sends, or asks for, a change only in the name of whoever saved the event last.
	 *
	 * @param mixed $post_id  The event post, as Action Scheduler stored it.
	 * @param mixed $actor_id The user who saved it.
	 * @return void
	 */
	public function run( $post_id, $actor_id = 0 ): void {
		$record   = Records::record_for( is_numeric( $post_id ) ? absint( $post_id ) : 0 );
		$actor_id = is_numeric( $actor_id ) ? absint( $actor_id ) : 0;
		$last     = LastSave::of( $record );
		// When somebody saved after this job's user, the event is no longer what that user saved, and the later save has a job of its own.
		$speaks = null !== $last && $last['by'] === $actor_id;
		foreach ( $record > 0 ? $this->targets->for_item( $record ) : array() as $target ) {
			if ( State::Sent !== $target->state ) {
				continue;
			}
			if ( ! $this->sync->needs_update( $target ) ) {
				// Nothing is left to approve, for instance when the event was put back as it was.
				UpdateRequests::close( $target );
				$this->sync->top_up( $target );
				continue;
			}
			if ( ! $speaks ) {
				continue;
			}
			// The Workflow checks the right again; asking first keeps a refusal that is expected out of the audit log.
			if ( $actor_id > 0 && $this->auth->holds( $actor_id, $target->account_id, Action::Manage ) ) {
				$this->workflow->apply( $target->id, Transition::Edit, $actor_id, array( 'override' => $target->override ?? array() ) );
				continue;
			}
			// Told once: a second save while the first still waits changes what will be sent, not who has to look.
			if ( UpdateRequests::open( $target, $actor_id, time() ) ) {
				$this->audit->record( 'event.update_requested', 'ok', $actor_id, $target );
				$this->notifier->update_requested( $target, $actor_id );
			}
		}
	}

	/**
	 * Ends a waiting request when its update reached the platform.
	 *
	 * The update is an ordinary edit of the live target, made by someone the
	 * Workflow allowed to. When it has gone through, the request is over and
	 * the person whose change was waiting hears that it is live.
	 *
	 * A save made while the edit was on its way found the target busy, and
	 * its check left it alone; that check is queued again here.
	 *
	 * @since 2.0.0
	 * @since 2.0.1 Queues the check of a save made while the edit was on its way.
	 *
	 * @param mixed $after      The target after the change.
	 * @param mixed $before     The target before the change, which holds when its edit was agreed.
	 * @param mixed $transition The transition's name.
	 * @param mixed $actor_id   The acting user; 0 for the system.
	 * @return void
	 */
	public function transitioned( mixed $after, mixed $before = null, mixed $transition = '', mixed $actor_id = 0 ): void {
		if ( ! $after instanceof Target || Transition::EditSynced->value !== $transition ) {
			return;
		}
		$this->check_again( $after, $before );
		// A failed edit leaves the platform behind, so the request goes on waiting.
		if ( null !== $after->last_error ) {
			return;
		}
		$request  = UpdateRequests::close( $after );
		$actor_id = is_numeric( $actor_id ) ? absint( $actor_id ) : 0;
		if ( null !== $request && $request['by'] > 0 && $request['by'] !== $actor_id ) {
			$this->notifier->update_approved( $after, $request['by'], $actor_id );
		}
	}

	/**
	 * Queues the check of a save that was made while an edit of the live event was on its way.
	 *
	 * An edit is for the event as it was when the edit was agreed
	 * (`EffectiveContent::stands()`), so a save that came later is neither
	 * sent with it nor looked at while it runs. Once the edit has ended, well
	 * or not, that save is checked in the name of whoever made it: sent when
	 * they hold Manage, sent for approval otherwise. A change that came
	 * without a save of the event, such as a venue that was renamed, is left
	 * for someone who holds Manage to look at: nobody stands behind it.
	 *
	 * @since 2.0.1
	 *
	 * @param Target $after  The target after its edit ended.
	 * @param mixed  $before The target while the edit ran.
	 * @return void
	 */
	private function check_again( Target $after, mixed $before ): void {
		$agreed = $before instanceof Target ? ( $before->remote_state ?? array() )['edit'] ?? null : null;
		$began  = is_array( $agreed ) ? ( $agreed['at'] ?? null ) : null;
		$last   = LastSave::of( $after->item_id );
		if ( ! is_int( $began ) || null === $last || $last['at'] < $began ) {
			return;
		}
		$post = Records::content_post( $after->item_id );
		if ( $this->events->sources()->is_event( $post ) ) {
			$this->queue->queue_event_check( $post, $last['by'] );
		}
	}
}
