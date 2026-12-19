<?php
/**
 * REST routes for targets and for the list behind the Social Posts screen and the calendar.
 *
 * See docs/ARCHITECTURE.md, sections 3, 4.4 and 9. Reading or changing one
 * target needs the right to view its content; the Workflow then checks the
 * ability for the transition, its guards and the state, and audits refusals.
 * Bulk actions check every target on its own (Example 15).
 *
 * Since 2.0.0 a full view of a target carries `content_hash`, and a request
 * that approves, sends, changes a live post or deletes and reposts may send
 * it back (`content_hash`, or `content_hashes` for many targets): the
 * Workflow then refuses when the content is no longer what the user was shown
 * (threat 6, section 10). A request without it behaves as before.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Rest;

use SocialDispatch\Access\TargetAuthorizer;
use SocialDispatch\Accounts\AccountRepository;
use SocialDispatch\Audit\AuditLog;
use SocialDispatch\Events\EventContent;
use SocialDispatch\Events\UpdateRequests;
use SocialDispatch\Notifications\Notifier;
use SocialDispatch\Permissions\Action;
use SocialDispatch\Permissions\Resolver;
use SocialDispatch\Permissions\TargetAbility;
use SocialDispatch\PostTypes\Records;
use SocialDispatch\Support\RateLimiter;
use SocialDispatch\Targets\ItemState;
use SocialDispatch\Targets\OverrideInput;
use SocialDispatch\Targets\TargetRepository;
use SocialDispatch\Workflow\Outcome;
use SocialDispatch\Workflow\State;
use SocialDispatch\Workflow\Transition;
use SocialDispatch\Workflow\Workflow;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The /targets and /queue routes.
 *
 * @since 0.2.0
 */
final class TargetsController extends Controller {

	/**
	 * The most targets one bulk request may name (threat 18).
	 *
	 * @since 0.2.0
	 * @var int
	 */
	public const BULK_MAX = 50;

	/**
	 * The most rows one queue page returns.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	public const PAGE_MAX = 100;

	/**
	 * The most rows one queue request reads before it stops counting.
	 *
	 * Every row is checked against section 4.4 one by one, so the newest rows
	 * are counted exactly and anything older is left out, and the response
	 * says so (`capped`).
	 *
	 * @since 0.2.0
	 * @var int
	 */
	public const SCAN_MAX = 2000;

	/**
	 * Builds the controller.
	 *
	 * @since 0.2.0
	 *
	 * @param Workflow          $workflow  The state machine.
	 * @param TargetRepository  $targets   Targets.
	 * @param AccountRepository $accounts  Accounts.
	 * @param Resolver          $resolver  Effective grants.
	 * @param TargetPresenter   $presenter Target serialisation.
	 * @param AuditLog          $audit     Audit log.
	 * @param RateLimiter       $limiter   Per-user limits.
	 * @param Notifier|null     $notifier  Tells the person whose event update was rejected; since 2.1.0.
	 * @param TargetAuthorizer  $authorizer Target checks; since 2.1.0.
	 */
	public function __construct(
		private readonly Workflow $workflow,
		private readonly TargetRepository $targets,
		private readonly AccountRepository $accounts,
		private readonly Resolver $resolver,
		private readonly TargetPresenter $presenter,
		private readonly AuditLog $audit,
		private readonly RateLimiter $limiter,
		private readonly ?Notifier $notifier = null,
		private readonly ?TargetAuthorizer $authorizer = null,
	) {
	}

	/**
	 * The transitions a user can start through `/targets/{id}/{transition}`.
	 *
	 * Editing a sent post goes through the target's own route with the new
	 * content, so it is not in this list.
	 *
	 * @since 0.2.0
	 *
	 * @return list<string> Transition names.
	 */
	public static function user_transitions(): array {
		$names = array();
		foreach ( Transition::cases() as $transition ) {
			if ( null !== $transition->ability() && Transition::Edit !== $transition ) {
				$names[] = $transition->value;
			}
		}
		return $names;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$transition_args = array(
			'scheduled_at' => array(
				'type'   => 'string',
				'format' => 'date-time',
			),
			'comment'      => array( 'type' => 'string' ),
			'confirm'      => array( 'type' => 'boolean' ),
			// Since 2.0.0: the `content_hash` the user was shown; an approval, send or repost of other content is refused (threat 6).
			'content_hash' => self::hash_schema(),
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/queue',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'queue' ),
				'permission_callback' => array( $this, 'can_use' ),
				'args'                => array(
					'state'    => array(
						'type' => 'string',
						'enum' => array_map( static fn ( State $state ): string => $state->value, State::cases() ),
					),
					'account'  => array( 'type' => 'integer' ),
					'item'     => array( 'type' => 'integer' ),
					'search'   => array( 'type' => 'string' ),
					'kind'     => array(
						'type' => 'string',
						'enum' => array( Records::STANDALONE, Records::ATTACHED ),
					),
					'group'    => array(
						'type'    => 'string',
						'enum'    => array( 'target', 'post' ),
						'default' => 'target',
					),
					// Since 2.4.0: leave out events that go out as events alone, as the calendar does (backlog B8).
					'messages' => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'from'     => array(
						'type'   => 'string',
						'format' => 'date-time',
					),
					'to'       => array(
						'type'   => 'string',
						'format' => 'date-time',
					),
					'page'     => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
					'per_page' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => self::PAGE_MAX,
						'default' => 20,
					),
				),
			)
		);
		// Registered before the single-target routes so that "bulk" is never read as a transition.
		register_rest_route(
			self::REST_NAMESPACE,
			'/targets/bulk',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'bulk' ),
				'permission_callback' => array( $this, 'can_use' ),
				'args'                => array(
					'ids'            => array(
						'type'     => 'array',
						'items'    => array( 'type' => 'integer' ),
						'required' => true,
						'maxItems' => self::BULK_MAX,
						'minItems' => 1,
					),
					'transition'     => array(
						'type'     => 'string',
						'enum'     => self::user_transitions(),
						'required' => true,
					),
					// Since 2.0.0: each target's own `content_hash`, by target ID. One hash cannot stand for many targets.
					'content_hashes' => self::hashes_schema() + array( 'maxProperties' => self::BULK_MAX ),
				) + array_diff_key( $transition_args, array( 'content_hash' => true ) ),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/targets/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_view' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'edit' ),
					'permission_callback' => array( $this, 'can_view' ),
					'args'                => array(
						'override'     => array(
							'type'     => 'object',
							'required' => true,
						),
						// Since 2.0.0, for a live post: the `content_hash` the user was shown before changing it.
						'content_hash' => self::hash_schema(),
					),
				),
			)
		);
		// Since 2.1.0: rejects the update of a live event that waits for approval. Its path cannot be read as a transition.
		register_rest_route(
			self::REST_NAMESPACE,
			'/targets/(?P<id>\d+)/update-request/reject',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'reject_update' ),
				'permission_callback' => array( $this, 'can_view' ),
				'args'                => array(
					'comment' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/targets/(?P<id>\d+)/(?P<transition>[a-z_]+)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'transition' ),
				'permission_callback' => array( $this, 'can_view' ),
				'args'                => array(
					'transition' => array(
						'type' => 'string',
						'enum' => self::user_transitions(),
					),
				) + $transition_args,
			)
		);
	}

	/**
	 * Permission callback for one target: the right to view its content.
	 *
	 * Every ability the truth table grants in a state comes with the right to
	 * view the content in that state, so this never refuses a user the
	 * Workflow would allow. A missing target is refused the same way as a
	 * forbidden one.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return true|WP_Error True, or the uniform denial.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function can_view( WP_REST_Request $request ): bool|WP_Error {
		return current_user_can( TargetAbility::ViewContent->capability(), self::int_param( $request, 'id' ) ) ? true : self::denied();
	}

	/**
	 * Rejects the update of a live event that waits for approval, with a reason.
	 *
	 * Someone without Manage changed an event that is live on the account,
	 * and the update waits for a person who holds Manage (`UpdateRequests`).
	 * Whoever could send it may reject it instead: the platform keeps what it
	 * shows, the person whose change waited is told why, and the screens say
	 * so until a new change replaces the request. It is no transition: the
	 * target stays `sent`, and `Workflow` is not involved. So the right is
	 * asked here, with the same ability the update itself needs
	 * (`edit_content` on a sent target, which takes Manage).
	 *
	 * @since 2.1.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error The target, or why not.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function reject_update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = get_current_user_id();
		$target  = $this->targets->find( self::int_param( $request, 'id' ) );
		if ( null === $target || null === $this->authorizer || ! $this->authorizer->can( $user_id, TargetAbility::EditContent, $target ) || State::Sent !== $target->state ) {
			if ( null !== $target ) {
				$this->audit->record( 'event.update_rejected', 'denied', $user_id, $target );
			}
			return self::denied();
		}
		$reason = trim( sanitize_textarea_field( self::string_param( $request, 'comment' ) ) );
		if ( '' === $reason ) {
			return new WP_Error(
				'socdis_guard_failed',
				self::reason_message( 'comment_required' ),
				array(
					'status' => 422,
					'reason' => 'comment_required',
				)
			);
		}
		$rejected = UpdateRequests::reject( $target, $user_id, $reason, time() );
		if ( null === $rejected ) {
			return new WP_Error( 'socdis_invalid_state', __( 'No update of this event is waiting for approval. Reload and try again.', 'social-dispatch' ), array( 'status' => 409 ) );
		}
		$this->audit->record( 'event.update_rejected', 'ok', $user_id, $target );
		if ( null !== $this->notifier && $rejected['by'] > 0 ) {
			$this->notifier->update_rejected( $target, $rejected['by'], $user_id, $reason );
		}
		return new WP_REST_Response( $this->presenter->present( $target, $user_id ) );
	}

	/**
	 * Shows one target.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error The target, or the uniform denial.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function show( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$target = $this->targets->find( self::int_param( $request, 'id' ) );
		return null === $target ? self::denied() : new WP_REST_Response( $this->presenter->present( $target, get_current_user_id() ) );
	}

	/**
	 * Changes a target's content: an edit of a draft or pending target, or T14 for a sent one.
	 *
	 * No platform can swap the media of a live post, so an edit of a sent
	 * target takes the new text and link and keeps the media it was sent with.
	 * Media is taken only when the user could see the file anyway
	 * (`OverrideInput::usable_media()`).
	 *
	 * @since 0.2.0
	 * @since 2.0.0 Checks the media, answers with `previous_content_hash`, and for a live post takes `content_hash`.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error The target, or why not.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function edit( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id       = self::int_param( $request, 'id' );
		$target   = $this->targets->find( $id );
		$input    = $request->get_param( 'override' );
		$override = OverrideInput::sanitize( is_array( $input ) ? $input : array() );
		if ( null === $target ) {
			return self::denied();
		}
		$user_id = get_current_user_id();
		// What the content was just before this change. A screen that saves and then approves or sends in one go compares it with what it showed (threat 6).
		$before = array( 'previous_content_hash' => $this->presenter->content_hash( $target ) );
		// Media the user could not see otherwise is not taken on their word (threat 2); a live post keeps the media it was sent with in any case.
		$override = OverrideInput::usable_media( $override, $this->presenter->known_media( $target ), $user_id, Records::content_post( $target->item_id ) );
		if ( State::Sent === $target->state ) {
			// A live post's files cannot be swapped, so its media (since 2.3.0 also how it arranges the shared media) and how each image was prepared stay as sent; its text, link, embed (since 1.5.0) and event details (since 2.0.0) can change.
			$override = array_intersect_key( $override, array_flip( array( 'text', 'link', 'embed', 'event' ) ) ) + array_intersect_key( $target->override ?? array(), array_flip( array( 'media', 'extra_media', 'hidden_media', 'media_order', 'alt', 'edits' ) ) );
			// What an event went out as (an event, a message or both) stays as sent too: it is what is live on the platform.
			$event = is_array( $override['event'] ?? null ) ? $override['event'] : array();
			$sent  = EventContent::settings( ( $target->override ?? array() )['event'] ?? null )['as'] ?? null;
			unset( $event['as'], $override['event'] );
			if ( null !== $sent ) {
				$event['as'] = $sent;
			}
			if ( array() !== $event ) {
				$override['event'] = $event;
			}
			return $this->respond( $this->workflow->apply( $id, Transition::Edit, $user_id, array( 'override' => $override ) + self::seen( $request ) ), $before );
		}

		// Read before the edit, which the Workflow may refuse: an Approve holder's edit of a pending target is a review edit (section 4.2).
		$review  = State::PendingApproval === $target->state && $this->resolver->holds( $user_id, $target->account_id, Action::Approve );
		$outcome = $this->workflow->edit_content( $id, $user_id, $override );
		if ( $outcome->is_ok() && null !== $outcome->target ) {
			/**
			 * Fires after the content of a draft or pending target was changed.
			 *
			 * The author is told about a review edit through this hook. It does not
			 * fire for an edit of a sent post, which is a transition
			 * (`socdis_target_transitioned` with `edit`).
			 *
			 * @since 0.2.0
			 *
			 * @param \SocialDispatch\Targets\Target $after    The target after the edit.
			 * @param \SocialDispatch\Targets\Target $before   The target before the edit.
			 * @param int                            $actor_id The editing user.
			 * @param bool                           $review   True when an Approve holder edited a pending target.
			 */
			do_action( 'socdis_target_content_edited', $outcome->target, $target, $user_id, $review );
		}
		return $this->respond( $outcome, $before );
	}

	/**
	 * Applies a user transition to one target.
	 *
	 * @since 0.2.0
	 * @since 2.0.0 Takes `content_hash`: the content the user was shown.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error The target, or why not.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function transition( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$transition = self::transition_param( $request );
		if ( null === $transition ) {
			return self::denied();
		}
		return $this->respond( $this->workflow->apply( self::int_param( $request, 'id' ), $transition, get_current_user_id(), self::transition_args( $request ) + self::seen( $request ) ) );
	}

	/**
	 * Applies one transition to many targets, each checked alone.
	 *
	 * Rule: Example 15. The response lists the targets that changed and those
	 * that were skipped, with the reason. A target the user may not act on is
	 * skipped as "denied" whether or not it exists.
	 *
	 * @since 0.2.0
	 * @since 2.0.0 Takes `content_hashes`: for each target, the content the user was shown.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error `done` and `skipped`; 429 over the rate limit.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function bulk( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id    = get_current_user_id();
		$transition = self::transition_param( $request );
		$ids        = $request->get_param( 'ids' );
		if ( null === $transition || ! is_array( $ids ) || count( $ids ) > self::BULK_MAX ) {
			return self::denied();
		}
		if ( ! $this->limiter->allow( RateLimiter::BULK, $user_id ) ) {
			$this->audit->log( 'rate_limited', 'denied', $user_id, null, null, null, array( 'bucket' => RateLimiter::BULK ) );
			return self::too_many();
		}

		$args    = self::transition_args( $request );
		$seen    = self::hashes_param( $request, 'content_hashes' );
		$done    = array();
		$skipped = array();
		$unique  = array();
		foreach ( $ids as $id ) {
			if ( is_numeric( $id ) ) {
				$unique[ absint( $id ) ] = true;
			}
		}
		foreach ( array_keys( $unique ) as $id ) {
			$outcome = $this->workflow->apply( $id, $transition, $user_id, $args + ( isset( $seen[ $id ] ) ? array( 'seen_hash' => $seen[ $id ] ) : array() ) );
			if ( $outcome->is_ok() && null !== $outcome->target ) {
				$done[] = array(
					'id'    => $id,
					'state' => $outcome->target->state->value,
				);
			} else {
				$skipped[] = array(
					'id'      => $id,
					'reason'  => $outcome->reason ?? $outcome->status,
					'message' => self::refusal( $outcome )->get_error_message(),
				);
			}
		}
		return new WP_REST_Response(
			array(
				'done'    => $done,
				'skipped' => $skipped,
			)
		);
	}

	/**
	 * The list behind the Social Posts screen and the calendar: targets the user may view, newest first, one page at a time.
	 *
	 * Section 4.4: only targets whose content the user may view are listed or
	 * counted, so neither the rows nor the numbers reveal that someone else's
	 * item exists. `counts` holds the number in each state for the same
	 * account, item, search and time range, whatever state was asked for.
	 *
	 * With `group=post` (the Social Posts list) a row is a post with the
	 * targets the user may view inside it, and the numbers count posts.
	 *
	 * @since 0.2.0
	 * @since 1.2.0 `kind` and `group`; `item` also takes the post an attached record announces.
	 * @since 2.0.0 A page past the last one is empty, however large its number.
	 * @since 2.4.0 `messages`: only targets that post a message, leaving out events kept in step on a platform with no message beside them.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response `targets` (or `posts`), `total`, `pages`, `counts` by state, `all`, and `capped` when older rows were left out.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function queue( WP_REST_Request $request ): WP_REST_Response {
		$user_id  = get_current_user_id();
		$per_page = min( self::PAGE_MAX, max( 1, self::int_param( $request, 'per_page' ) ) );
		$page     = max( 1, self::int_param( $request, 'page' ) );
		$state    = State::tryFrom( self::string_param( $request, 'state' ) );
		$accounts = $this->account_ids( $user_id, self::int_param( $request, 'account' ) );
		$search   = sanitize_text_field( self::string_param( $request, 'search' ) );
		$by_post  = 'post' === self::string_param( $request, 'group' );
		$messages = true === $request->get_param( 'messages' );
		$item     = self::int_param( $request, 'item' );
		$item     = $item > 0 ? Records::item_for( $item ) : 0;
		if ( self::int_param( $request, 'item' ) > 0 && 0 === $item ) {
			// A post that was never shared has nothing to list.
			$accounts = array();
		}
		$posts = array();

		$counts  = array();
		$matches = array();
		$before  = 0;
		$scanned = 0;
		$more    = true;
		while ( $more && $scanned < self::SCAN_MAX ) {
			$batch    = $this->targets->search( $accounts, $item, $search, self::string_param( $request, 'kind' ), self::time_param( $request, 'from' ), self::time_param( $request, 'to' ), $before, self::PAGE_MAX );
			$more     = self::PAGE_MAX === count( $batch );
			$scanned += count( $batch );
			foreach ( $batch as $target ) {
				$before = $target->id;
				if ( ! $this->presenter->can_view( $target, $user_id ) || ( $messages && ! $this->presenter->posts_message( $target ) ) ) {
					continue;
				}
				if ( $by_post ) {
					$posts[ $target->item_id ][] = $target;
					continue;
				}
				$counts[ $target->state->value ] = ( $counts[ $target->state->value ] ?? 0 ) + 1;
				if ( null === $state || $state === $target->state ) {
					$matches[] = $target;
				}
			}
		}

		if ( $by_post ) {
			return $this->queue_by_post( $posts, $state, $page, $per_page, $user_id, $more );
		}

		$rows = array();
		foreach ( self::page_of( $matches, $page, $per_page ) as $target ) {
			$rows[] = $this->presenter->present( $target, $user_id );
		}

		return new WP_REST_Response(
			array(
				'targets' => $rows,
				'total'   => count( $matches ),
				'pages'   => (int) ceil( count( $matches ) / $per_page ),
				'counts'  => (object) $counts,
				'all'     => array_sum( $counts ),
				'capped'  => $more,
			)
		);
	}

	/**
	 * One page of a list.
	 *
	 * @since 2.0.0
	 *
	 * @template T
	 *
	 * @param array<int, T> $rows     The whole list.
	 * @param int           $page     The page, from 1.
	 * @param int           $per_page Rows a page, at least 1.
	 * @return array<int, T> The rows of that page, under their keys; none past the last page.
	 */
	private static function page_of( array $rows, int $page, int $per_page ): array {
		// No list has more pages than rows. Asked first, because a page number near the largest integer times the page size is a float, and array_slice() ends the request in an error when handed one.
		return $page > count( $rows ) ? array() : array_slice( $rows, ( $page - 1 ) * $per_page, $per_page, true );
	}

	/**
	 * The Social Posts list: one row per post, with its targets inside.
	 *
	 * A post is listed when at least one of its targets the user may view
	 * is in the state asked for, and is counted once in each state its
	 * visible targets are in.
	 *
	 * @since 1.2.0
	 *
	 * @param array<int, list<\SocialDispatch\Targets\Target>> $posts    Visible targets by item, newest share first.
	 * @param State|null                                       $state    Only posts with a target in this state, or null.
	 * @param int                                              $page     The page.
	 * @param int                                              $per_page Posts per page.
	 * @param int                                              $user_id  The user.
	 * @param bool                                             $capped   Whether older targets were left out.
	 * @return WP_REST_Response `posts`, `total`, `pages`, `counts`, `all` and `capped`.
	 */
	private function queue_by_post( array $posts, ?State $state, int $page, int $per_page, int $user_id, bool $capped ): WP_REST_Response {
		$counts  = array();
		$matches = array();
		foreach ( $posts as $item_id => $targets ) {
			$states = array_values( array_unique( array_map( static fn ( $target ): string => $target->state->value, $targets ) ) );
			foreach ( $states as $value ) {
				$counts[ $value ] = ( $counts[ $value ] ?? 0 ) + 1;
			}
			if ( null === $state || in_array( $state->value, $states, true ) ) {
				$matches[ $item_id ] = $targets;
			}
		}

		$rows = array();
		foreach ( self::page_of( $matches, $page, $per_page ) as $item_id => $targets ) {
			// Accounts in the order they were added, as the post's own screen lists them.
			usort( $targets, static fn ( $a, $b ): int => $a->id <=> $b->id );
			$rows[] = array(
				'item_id'     => $item_id,
				'title'       => TargetPresenter::item_title( $item_id ),
				'kind'        => Records::kind( $item_id ),
				'source_type' => self::source_type( Records::source( $item_id ) ),
				'item_status' => ItemState::of( $item_id ),
				'trash_url'   => self::trash_url( $item_id ),
				'targets'     => array_map( fn ( $target ): array => $this->presenter->present( $target, $user_id ), $targets ),
			);
		}

		return new WP_REST_Response(
			array(
				'posts'  => $rows,
				'total'  => count( $matches ),
				'pages'  => (int) ceil( count( $matches ) / $per_page ),
				'counts' => (object) $counts,
				'all'    => count( $posts ),
				'capped' => $capped,
			)
		);
	}

	/**
	 * The name of the kind of post an attached record announces.
	 *
	 * @since 1.2.0
	 *
	 * @param int $source_id The announced post, or 0.
	 * @return string Such as "Post" or "Page"; '' for a standalone record or a deleted source.
	 */
	private static function source_type( int $source_id ): string {
		$type = $source_id > 0 ? get_post_type_object( (string) get_post_type( $source_id ) ) : null;
		$name = null === $type ? null : $type->labels->singular_name;
		return is_string( $name ) ? $name : '';
	}

	/**
	 * The link that moves a record to the trash, for users who may.
	 *
	 * Trashing a record deletes nothing on a platform (threat 23): its
	 * targets are kept, and nothing is sent while it is in the trash.
	 *
	 * @since 1.2.0
	 *
	 * @param int $item_id The record.
	 * @return string The nonce-protected link; '' when the user may not trash it or it is already there.
	 */
	private static function trash_url( int $item_id ): string {
		$post = get_post( $item_id );
		if ( ! $post instanceof \WP_Post || 'trash' === $post->post_status || ! current_user_can( 'delete_post', $item_id ) ) {
			return '';
		}
		return add_query_arg(
			array(
				'post'     => $item_id,
				'action'   => 'trash',
				'_wpnonce' => wp_create_nonce( 'trash-post_' . $item_id ),
			),
			admin_url( 'post.php' )
		);
	}

	/**
	 * The accounts whose targets the user might see.
	 *
	 * @since 0.2.0
	 *
	 * @param int $user_id The user.
	 * @param int $only    Narrow to this account, or 0 for all.
	 * @return list<int> Account IDs.
	 */
	private function account_ids( int $user_id, int $only ): array {
		$ids = $this->resolver->granted_account_ids( $user_id );
		if ( $this->resolver->manages_all( $user_id ) ) {
			foreach ( $this->accounts->all() as $account ) {
				$ids[] = $account->id;
			}
		}
		$ids = array_values( array_unique( $ids ) );
		if ( $only > 0 ) {
			return in_array( $only, $ids, true ) ? array( $only ) : array();
		}
		return $ids;
	}

	/**
	 * Responds with the target after a Workflow call, or the matching error.
	 *
	 * @since 0.2.0
	 *
	 * @param Outcome              $outcome What the Workflow did.
	 * @param array<string, mixed> $extra   Further fields for a user who sees the target in full; since 2.0.0.
	 * @return WP_REST_Response|WP_Error The response.
	 */
	private function respond( Outcome $outcome, array $extra = array() ): WP_REST_Response|WP_Error {
		if ( ! $outcome->is_ok() || null === $outcome->target ) {
			return self::refusal( $outcome );
		}
		$shown = $this->presenter->present( $outcome->target, get_current_user_id() );
		// A change can end the user's right to see the content; the extra fields say something about it, so they go with it.
		return new WP_REST_Response( true === $shown['partial'] ? $shown : $shown + $extra );
	}

	/**
	 * Reads the hash of the content the user was shown, as the Workflow takes it.
	 *
	 * @since 2.0.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array{seen_hash?: string} The Workflow argument; empty when the request names no `content_hash`.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private static function seen( WP_REST_Request $request ): array {
		$hash = self::string_param( $request, 'content_hash' );
		return '' === $hash ? array() : array( 'seen_hash' => $hash );
	}

	/**
	 * Reads the transition named in the request.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return Transition|null The transition, or null when it is not one a user can start here.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private static function transition_param( WP_REST_Request $request ): ?Transition {
		$name = self::string_param( $request, 'transition' );
		return in_array( $name, self::user_transitions(), true ) ? Transition::from( $name ) : null;
	}

	/**
	 * Reads the arguments a transition may take.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array<string, mixed> `scheduled_at` (Unix time), `comment` and `confirm`, when given.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private static function transition_args( WP_REST_Request $request ): array {
		$args = array();
		$when = self::time_param( $request, 'scheduled_at' );
		if ( null !== $when ) {
			$args['scheduled_at'] = $when;
		}
		if ( $request->has_param( 'comment' ) ) {
			$args['comment'] = sanitize_textarea_field( self::string_param( $request, 'comment' ) );
		}
		if ( true === $request->get_param( 'confirm' ) ) {
			$args['confirm'] = true;
		}
		return $args;
	}
}
