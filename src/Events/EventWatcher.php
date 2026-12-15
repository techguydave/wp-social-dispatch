<?php
/**
 * Notices when an event that has live targets is saved.
 *
 * @package SocialDispatch
 * @since   1.6.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Events;

use SocialDispatch\Permissions\Action;
use SocialDispatch\PostTypes\Records;
use SocialDispatch\Queue\ActionSchedulerQueue;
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
 * (transition T14, checked by the Workflow like any other); otherwise the
 * target is left alone and its screens say the platform is behind. Where
 * nothing changed it makes the new dates of a series.
 *
 * @since 1.6.0
 */
final class EventWatcher {

	/**
	 * Builds the watcher.
	 *
	 * @since 1.6.0
	 *
	 * @param EventContent         $events   Reads the event behind an item.
	 * @param EventSync            $sync     Tells what is behind and makes new dates.
	 * @param TargetRepository     $targets  Target storage.
	 * @param Authorizer           $auth     Permission checks.
	 * @param Workflow             $workflow The state machine.
	 * @param ActionSchedulerQueue $queue    Schedules the job.
	 */
	public function __construct(
		private readonly EventContent $events,
		private readonly EventSync $sync,
		private readonly TargetRepository $targets,
		private readonly Authorizer $auth,
		private readonly Workflow $workflow,
		private readonly ActionSchedulerQueue $queue,
	) {
	}

	/**
	 * Hooks the watcher into WordPress.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function register(): void {
		// Late, so an events plugin that stores its dates on the same hook has run.
		add_action( 'save_post', array( $this, 'saved' ), 99, 1 );
		add_action( ActionSchedulerQueue::EVENTS, array( $this, 'run' ), 10, 2 );
	}

	/**
	 * Queues the job when a shared event is saved.
	 *
	 * @since 1.6.0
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
		if ( Records::record_for( $post_id ) > 0 ) {
			$this->queue->queue_event_check( $post_id, get_current_user_id() );
		}
	}

	/**
	 * Runs the job.
	 *
	 * @since 1.6.0
	 *
	 * @param mixed $post_id  The event post, as Action Scheduler stored it.
	 * @param mixed $actor_id The user who saved it.
	 * @return void
	 */
	public function run( $post_id, $actor_id = 0 ): void {
		$record   = Records::record_for( is_numeric( $post_id ) ? absint( $post_id ) : 0 );
		$actor_id = is_numeric( $actor_id ) ? absint( $actor_id ) : 0;
		foreach ( $record > 0 ? $this->targets->for_item( $record ) : array() as $target ) {
			if ( State::Sent !== $target->state ) {
				continue;
			}
			if ( ! $this->sync->needs_update( $target ) ) {
				$this->sync->top_up( $target );
				continue;
			}
			// The Workflow checks the right again; asking first keeps a refusal that is expected out of the audit log.
			if ( $actor_id > 0 && $this->auth->holds( $actor_id, $target->account_id, Action::Manage ) ) {
				$this->workflow->apply( $target->id, Transition::Edit, $actor_id, array( 'override' => $target->override ?? array() ) );
			}
		}
	}
}
