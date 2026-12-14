<?php
/**
 * REST routes for targets and the Social Queue.
 *
 * See docs/ARCHITECTURE.md, sections 3, 4.4 and 9. Reading or changing one
 * target needs the right to view its content; the Workflow then checks the
 * ability for the transition, its guards and the state, and audits refusals.
 * Bulk actions check every target on its own (Example 15).
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Rest;

use SocialDispatch\Accounts\AccountRepository;
use SocialDispatch\Audit\AuditLog;
use SocialDispatch\Permissions\Action;
use SocialDispatch\Permissions\Resolver;
use SocialDispatch\Permissions\TargetAbility;
use SocialDispatch\Support\RateLimiter;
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
	 */
	public function __construct(
		private readonly Workflow $workflow,
		private readonly TargetRepository $targets,
		private readonly AccountRepository $accounts,
		private readonly Resolver $resolver,
		private readonly TargetPresenter $presenter,
		private readonly AuditLog $audit,
		private readonly RateLimiter $limiter,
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
					'ids'        => array(
						'type'     => 'array',
						'items'    => array( 'type' => 'integer' ),
						'required' => true,
						'maxItems' => self::BULK_MAX,
						'minItems' => 1,
					),
					'transition' => array(
						'type'     => 'string',
						'enum'     => self::user_transitions(),
						'required' => true,
					),
				) + $transition_args,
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
						'override' => array(
							'type'     => 'object',
							'required' => true,
						),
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
	 *
	 * @since 0.2.0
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
		if ( State::Sent === $target->state ) {
			$override = array_intersect_key( $override, array_flip( array( 'text', 'link' ) ) ) + array_intersect_key( $target->override ?? array(), array_flip( array( 'media', 'alt' ) ) );
			return $this->respond( $this->workflow->apply( $id, Transition::Edit, $user_id, array( 'override' => $override ) ) );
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
		return $this->respond( $outcome );
	}

	/**
	 * Applies a user transition to one target.
	 *
	 * @since 0.2.0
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
		return $this->respond( $this->workflow->apply( self::int_param( $request, 'id' ), $transition, get_current_user_id(), self::transition_args( $request ) ) );
	}

	/**
	 * Applies one transition to many targets, each checked alone.
	 *
	 * Rule: Example 15. The response lists the targets that changed and those
	 * that were skipped, with the reason. A target the user may not act on is
	 * skipped as "denied" whether or not it exists.
	 *
	 * @since 0.2.0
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
		$done    = array();
		$skipped = array();
		$unique  = array();
		foreach ( $ids as $id ) {
			if ( is_numeric( $id ) ) {
				$unique[ absint( $id ) ] = true;
			}
		}
		foreach ( array_keys( $unique ) as $id ) {
			$outcome = $this->workflow->apply( $id, $transition, $user_id, $args );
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
	 * The Social Queue: targets the user may view, newest first, one page at a time.
	 *
	 * Section 4.4: only targets whose content the user may view are listed or
	 * counted, so neither the rows nor the numbers reveal that someone else's
	 * item exists. `counts` holds the number in each state for the same
	 * account, item, search and time range, whatever state was asked for.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response `targets`, `total`, `pages`, `counts` by state, and `capped` when older rows were left out.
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

		$counts  = array();
		$matches = array();
		$before  = 0;
		$scanned = 0;
		$more    = true;
		while ( $more && $scanned < self::SCAN_MAX ) {
			$batch    = $this->targets->search( $accounts, self::int_param( $request, 'item' ), $search, self::time_param( $request, 'from' ), self::time_param( $request, 'to' ), $before, self::PAGE_MAX );
			$more     = self::PAGE_MAX === count( $batch );
			$scanned += count( $batch );
			foreach ( $batch as $target ) {
				$before = $target->id;
				if ( ! $this->presenter->can_view( $target, $user_id ) ) {
					continue;
				}
				$counts[ $target->state->value ] = ( $counts[ $target->state->value ] ?? 0 ) + 1;
				if ( null === $state || $state === $target->state ) {
					$matches[] = $target;
				}
			}
		}

		$rows = array();
		foreach ( array_slice( $matches, ( $page - 1 ) * $per_page, $per_page ) as $target ) {
			$rows[] = $this->presenter->present( $target, $user_id );
		}

		return new WP_REST_Response(
			array(
				'targets' => $rows,
				'total'   => count( $matches ),
				'pages'   => (int) ceil( count( $matches ) / $per_page ),
				'counts'  => (object) $counts,
				'capped'  => $more,
			)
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
	 * @param Outcome $outcome What the Workflow did.
	 * @return WP_REST_Response|WP_Error The response.
	 */
	private function respond( Outcome $outcome ): WP_REST_Response|WP_Error {
		if ( ! $outcome->is_ok() || null === $outcome->target ) {
			return self::refusal( $outcome );
		}
		return new WP_REST_Response( $this->presenter->present( $outcome->target, get_current_user_id() ) );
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
