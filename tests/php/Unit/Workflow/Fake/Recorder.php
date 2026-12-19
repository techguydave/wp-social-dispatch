<?php
/**
 * Records audit entries, jobs, transitions and removals for Workflow unit tests.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Unit\Workflow\Fake;

use SocialDispatch\Targets\Target;
use SocialDispatch\Workflow\AuditSink;
use SocialDispatch\Workflow\Clock;
use SocialDispatch\Workflow\ContentInspector;
use SocialDispatch\Workflow\JobQueue;
use SocialDispatch\Workflow\PlatformRecord;
use SocialDispatch\Workflow\Transition;
use SocialDispatch\Workflow\TransitionListener;

/**
 * One fake for the Workflow's side-effect ports, so tests can read what happened in order.
 *
 * @since 0.2.0
 */
final class Recorder implements AuditSink, JobQueue, TransitionListener, ContentInspector, Clock, PlatformRecord {

	/**
	 * Targets that still have something on their platform, by ID.
	 *
	 * @since 2.2.0
	 * @var array<int, true>
	 */
	public array $on_platform = array();

	/**
	 * Targets whose record was dropped, in order.
	 *
	 * @since 2.2.0
	 * @var list<int>
	 */
	public array $forgotten = array();

	/**
	 * Removals seen by the listener, as "target:actor".
	 *
	 * @since 2.2.0
	 * @var list<string>
	 */
	public array $removals = array();

	/**
	 * When set, dropping a target's record throws, to test rollback.
	 *
	 * @since 2.2.0
	 * @var bool
	 */
	public bool $forget_throws = false;

	/**
	 * Audit entries as [event, result, user, target id, context].
	 *
	 * @since 0.2.0
	 * @var list<array{0: string, 1: string, 2: int, 3: int|null, 4: array<string, mixed>}>
	 */
	public array $audit = array();

	/**
	 * Job calls as strings, such as "send:5:7:1000".
	 *
	 * @since 0.2.0
	 * @var list<string>
	 */
	public array $jobs = array();

	/**
	 * Transitions seen by the listener, as "transition:from>to:actor".
	 *
	 * @since 0.2.0
	 * @var list<string>
	 */
	public array $transitions = array();

	/**
	 * Current time.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	public int $now = 1000000;

	/**
	 * Content problem to report, or null for valid content.
	 *
	 * @since 0.2.0
	 * @var string|null
	 */
	public ?string $problem = null;

	/**
	 * When set, the job queue throws, to test rollback.
	 *
	 * @since 0.2.0
	 * @var bool
	 */
	public bool $queue_throws = false;

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param string               $event   Event.
	 * @param string               $result  Result.
	 * @param int                  $user_id User.
	 * @param Target|null          $target  Target.
	 * @param array<string, mixed> $context Context.
	 * @return void
	 */
	public function record( string $event, string $result, int $user_id, ?Target $target, array $context = array() ): void {
		$this->audit[] = array( $event, $result, $user_id, $target?->id, $context );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param int $target_id Target.
	 * @param int $actor_id  Actor.
	 * @param int $timestamp Time.
	 * @return void
	 */
	public function queue_send( int $target_id, int $actor_id, int $timestamp ): void {
		$this->job( 'send:' . $target_id . ':' . $actor_id . ':' . $timestamp );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param int $target_id Target.
	 * @return void
	 */
	public function cancel_send( int $target_id ): void {
		$this->job( 'cancel:' . $target_id );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param int $target_id Target.
	 * @param int $actor_id  Actor.
	 * @return void
	 */
	public function queue_edit( int $target_id, int $actor_id ): void {
		$this->job( 'edit:' . $target_id . ':' . $actor_id );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param int  $target_id Target.
	 * @param int  $actor_id  Actor.
	 * @param bool $repost    Repost.
	 * @return void
	 */
	public function queue_delete( int $target_id, int $actor_id, bool $repost ): void {
		$this->job( 'delete:' . $target_id . ':' . $actor_id . ':' . ( $repost ? 'repost' : 'only' ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param Target     $before     Before.
	 * @param Target     $after      After.
	 * @param Transition $transition Transition.
	 * @param int        $actor_id   Actor.
	 * @return void
	 */
	public function transitioned( Target $before, Target $after, Transition $transition, int $actor_id ): void {
		$this->transitions[] = $transition->value . ':' . $before->state->value . '>' . $after->state->value . ':' . $actor_id;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.2.0
	 *
	 * @param Target $target   The target as it was.
	 * @param int    $actor_id Actor.
	 * @return void
	 */
	public function removed( Target $target, int $actor_id ): void {
		$this->removals[] = $target->id . ':' . $actor_id;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.2.0
	 *
	 * @param int $target_id Target.
	 * @return bool Whether a test said so.
	 */
	public function holds( int $target_id ): bool {
		return isset( $this->on_platform[ $target_id ] );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.2.0
	 *
	 * @param int $target_id Target.
	 * @return void
	 * @throws \RuntimeException When forget_throws is set.
	 */
	public function forget( int $target_id ): void {
		if ( $this->forget_throws ) {
			throw new \RuntimeException( 'record unavailable' );
		}
		$this->forgotten[] = $target_id;
	}

	/**
	 * {@inheritDoc}
	 *
	 * The fake hash covers the override, so changing it changes the hash.
	 *
	 * @since 0.2.0
	 *
	 * @param Target $target Target.
	 * @return string Hash.
	 */
	public function hash( Target $target ): string {
		// wp_json_encode() is not available without WordPress; this is only a test fingerprint.
		$encoded = json_encode( $target->override ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		return hash( 'sha256', false === $encoded ? '' : $encoded );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.0.1
	 *
	 * @param Target $target Target.
	 * @return array{hash: string, dates: array<int|string, array{0: int, 1: int}>} The hash, and one date so the tests can see it kept.
	 */
	public function snapshot( Target $target ): array {
		return array(
			'hash'  => $this->hash( $target ),
			'dates' => array( 'single' => array( 10, 20 ) ),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param Target $target Target.
	 * @return string|null Problem.
	 */
	public function problem( Target $target ): ?string {
		return $this->problem;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @return int Time.
	 */
	public function now(): int {
		return $this->now;
	}

	/**
	 * Records a job call, or throws when told to.
	 *
	 * @since 0.2.0
	 *
	 * @param string $call The call.
	 * @return void
	 * @throws \RuntimeException When queue_throws is set.
	 */
	private function job( string $call ): void {
		if ( $this->queue_throws ) {
			throw new \RuntimeException( 'queue down' );
		}
		$this->jobs[] = $call;
	}
}
