<?php
/**
 * REST routes for items: the WordPress posts that are shared.
 *
 * See docs/ARCHITECTURE.md, sections 4.4 and 9. An item is a social post or a
 * post of a shareable type. A user sees an item when they can edit it or can
 * view the content of at least one of its targets; anything else gets the
 * uniform denial.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Rest;

use SocialDispatch\Access\MetaCapabilities;
use SocialDispatch\Access\TargetAuthorizer;
use SocialDispatch\Accounts\AccountRepository;
use SocialDispatch\Permissions\Action;
use SocialDispatch\Permissions\TargetAbility;
use SocialDispatch\PostTypes\SocialPost;
use SocialDispatch\Settings;
use SocialDispatch\Targets\ItemState;
use SocialDispatch\Targets\TargetRepository;
use SocialDispatch\Workflow\State;
use SocialDispatch\Workflow\Transition;
use SocialDispatch\Workflow\Workflow;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The /items routes.
 *
 * @since 0.2.0
 */
final class ItemsController extends Controller {

	/**
	 * Builds the controller.
	 *
	 * @since 0.2.0
	 *
	 * @param Workflow          $workflow   The state machine.
	 * @param TargetRepository  $targets    Targets.
	 * @param AccountRepository $accounts   Accounts.
	 * @param TargetAuthorizer  $authorizer Permission checks.
	 * @param TargetPresenter   $presenter  Target serialisation.
	 */
	public function __construct(
		private readonly Workflow $workflow,
		private readonly TargetRepository $targets,
		private readonly AccountRepository $accounts,
		private readonly TargetAuthorizer $authorizer,
		private readonly TargetPresenter $presenter,
	) {
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/items',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create' ),
				'permission_callback' => array( $this, 'can_compose' ),
				'args'                => array( 'text' => array( 'type' => 'string' ) ),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/items/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_use' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_use' ),
					'args'                => array(
						'text' => array(
							'type'     => 'string',
							'required' => true,
						),
					),
				),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/items/(?P<id>\d+)/targets',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'add_target' ),
				'permission_callback' => array( $this, 'can_use' ),
				'args'                => array(
					'account_id' => array(
						'type'     => 'integer',
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/items/(?P<id>\d+)/publish',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'publish' ),
				'permission_callback' => array( $this, 'can_use' ),
				'args'                => array(
					'scheduled_at' => array(
						'type'   => 'string',
						'format' => 'date-time',
					),
				),
			)
		);
	}

	/**
	 * Permission callback for writing a new social post.
	 *
	 * Rule: Create is tied to the item (section 4.2, addition 1). The user
	 * needs Create on at least one active account, and WordPress's own right
	 * to write posts; MetaCapabilities decides.
	 *
	 * @since 0.2.0
	 *
	 * @return true|WP_Error True, or the uniform denial.
	 */
	public function can_compose(): bool|WP_Error {
		return current_user_can( MetaCapabilities::COMPOSE ) ? true : self::denied();
	}

	/**
	 * Creates a social post: an item that exists only to be shared.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error The new item.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function create( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id = wp_insert_post(
			array(
				'post_type'    => SocialPost::TYPE,
				// Always a WordPress draft: the post type is never public, and a draft is what authors without publish rights may edit.
				'post_status'  => 'draft',
				'post_author'  => get_current_user_id(),
				'post_content' => wp_slash( sanitize_textarea_field( self::string_param( $request, 'text' ) ) ),
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return new WP_Error( 'socdis_not_saved', __( 'The post could not be saved.', 'social-dispatch' ), array( 'status' => 500 ) );
		}
		return $this->respond( $id, true );
	}

	/**
	 * Shows an item with its targets, each as far as the user may see it.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error The item, or the uniform denial.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function show( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->respond( self::int_param( $request, 'id' ) );
	}

	/**
	 * Changes a social post's text. Posts of other types are edited in their own editor.
	 *
	 * Changing the text of an item with authorised targets is allowed: each
	 * send job compares the content with what was authorised and sends the
	 * target back for approval when they differ (T9a).
	 *
	 * @since 0.2.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error The item, or the uniform denial.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post = self::item( self::int_param( $request, 'id' ) );
		if ( null === $post || SocialPost::TYPE !== $post->post_type || ! current_user_can( 'edit_post', $post->ID ) ) {
			return self::denied();
		}
		// Saving the text of a post begun on the "Add Social Post" screen is what creates it, so it needs the same right as POST /items.
		if ( 'auto-draft' === $post->post_status && ! current_user_can( MetaCapabilities::COMPOSE ) ) {
			return self::denied();
		}
		wp_update_post(
			array(
				'ID'           => $post->ID,
				'post_status'  => self::kept_status( $post ),
				'post_content' => wp_slash( sanitize_textarea_field( self::string_param( $request, 'text' ) ) ),
			)
		);
		return $this->respond( $post->ID );
	}

	/**
	 * T1: adds an account to an item, creating a draft target.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error The item, or the uniform denial.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function add_target( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post = self::item( self::int_param( $request, 'id' ) );
		$user = wp_get_current_user();
		if ( null === $post ) {
			return self::denied();
		}
		$outcome = $this->workflow->create( $post->ID, self::int_param( $request, 'account_id' ), $user->ID, $user->display_name );
		if ( ! $outcome->is_ok() ) {
			return self::refusal( $outcome );
		}
		if ( SocialPost::TYPE === $post->post_type && 'auto-draft' === $post->post_status ) {
			wp_update_post(
				array(
					'ID'          => $post->ID,
					'post_status' => self::kept_status( $post ),
				)
			);
		}
		return $this->respond( $post->ID, true );
	}

	/**
	 * "Publish item": moves each draft target as far as the user's rights allow.
	 *
	 * Rule: Example 3. With Send on an account the target is sent or scheduled
	 * (T3); with only Create it is submitted for approval (T2). Every target is
	 * decided on its own, so one refusal does not stop the others.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error The item with `done` and `skipped` lists, or the uniform denial.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function publish( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post    = self::item( self::int_param( $request, 'id' ) );
		$user_id = get_current_user_id();
		if ( null === $post || ! $this->visible( $post, $user_id ) ) {
			return self::denied();
		}
		$when    = self::time_param( $request, 'scheduled_at' );
		$done    = array();
		$skipped = array();
		foreach ( $this->targets->for_item( $post->ID ) as $target ) {
			if ( State::Draft !== $target->state || ! $this->presenter->can_view( $target, $user_id ) ) {
				continue;
			}
			$transition = $this->authorizer->can( $user_id, TargetAbility::Send, $target ) ? Transition::Send : Transition::Submit;
			$outcome    = $this->workflow->apply( $target->id, $transition, $user_id, null === $when ? array() : array( 'scheduled_at' => $when ) );
			if ( $outcome->is_ok() ) {
				$done[] = array(
					'id'         => $target->id,
					'transition' => $transition->value,
				);
			} else {
				$skipped[] = array(
					'id'      => $target->id,
					'reason'  => $outcome->reason ?? $outcome->status,
					'message' => self::refusal( $outcome )->get_error_message(),
				);
			}
		}

		$response = $this->respond( $post->ID );
		if ( $response instanceof WP_REST_Response ) {
			$data = $response->get_data();
			$response->set_data(
				( is_array( $data ) ? $data : array() ) + array(
					'done'    => $done,
					'skipped' => $skipped,
				)
			);
		}
		return $response;
	}

	/**
	 * The WordPress status a social post has once it holds something worth keeping.
	 *
	 * The "Add Social Post" screen starts every post as an auto-draft, which
	 * WordPress hides from lists and deletes after a week. The first saved
	 * text or account turns it into a draft.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_Post $post The social post.
	 * @return string `draft` for an auto-draft, otherwise the status it has.
	 */
	private static function kept_status( WP_Post $post ): string {
		return 'auto-draft' === $post->post_status ? 'draft' : $post->post_status;
	}

	/**
	 * Loads a post that can be an item.
	 *
	 * @since 0.2.0
	 *
	 * @param int $item_id The post ID.
	 * @return WP_Post|null The post, or null when it is missing or not of a shareable type.
	 */
	public static function item( int $item_id ): ?WP_Post {
		$post = $item_id > 0 ? get_post( $item_id ) : null;
		if ( ! $post instanceof WP_Post || 'trash' === $post->post_status ) {
			return null;
		}
		return SocialPost::TYPE === $post->post_type || in_array( $post->post_type, Settings::post_types(), true ) ? $post : null;
	}

	/**
	 * Section 4.4: whether the user sees the item at all.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_Post $post    The item.
	 * @param int     $user_id The user.
	 * @return bool True when they can edit it or view at least one of its targets.
	 */
	private function visible( WP_Post $post, int $user_id ): bool {
		if ( user_can( $user_id, 'edit_post', $post->ID ) ) {
			return true;
		}
		foreach ( $this->targets->for_item( $post->ID ) as $target ) {
			if ( $this->presenter->can_view( $target, $user_id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Responds with an item, or the uniform denial.
	 *
	 * @since 0.2.0
	 *
	 * @param int  $item_id The item.
	 * @param bool $created Whether to answer 201 Created instead of 200.
	 * @return WP_REST_Response|WP_Error The response.
	 */
	private function respond( int $item_id, bool $created = false ): WP_REST_Response|WP_Error {
		$post    = self::item( $item_id );
		$user_id = get_current_user_id();
		if ( null === $post ) {
			return $this->respond_removed( $item_id, $user_id );
		}
		if ( ! $this->visible( $post, $user_id ) ) {
			return self::denied();
		}

		$can_edit = user_can( $user_id, 'edit_post', $post->ID );
		$social   = SocialPost::TYPE === $post->post_type;
		$targets  = array();
		$used     = array();
		foreach ( $this->targets->for_item( $post->ID ) as $target ) {
			$targets[] = $this->presenter->present( $target, $user_id );
			$used[]    = $target->account_id;
		}

		$available = array();
		foreach ( $this->accounts->all() as $account ) {
			if ( ! in_array( $account->id, $used, true ) && $this->authorizer->can_create( $user_id, $account->id, $post->ID ) ) {
				$available[] = $account->to_public_array();
			}
		}

		return new WP_REST_Response(
			array(
				'id'                 => $post->ID,
				'is_social_post'     => $social,
				'title'              => TargetPresenter::item_title( $post->ID ),
				// The text of someone else's draft is content: only its editors and those who may view a target's content get it, and the latter read it from the target.
				'text'               => $social && $can_edit ? $post->post_content : null,
				'can_edit'           => $can_edit,
				'status'             => ItemState::PRESENT,
				'targets'            => $targets,
				'available_accounts' => $available,
			),
			$created ? 201 : 200
		);
	}

	/**
	 * Responds with what is left of an item whose post is in the trash or was deleted.
	 *
	 * Its targets are kept (threat 23), and a live post must stay reachable so
	 * that someone with the Delete right can still remove it from its
	 * platform. Only the targets are shown, each as far as the user may see
	 * it; a user who may view none of them gets the uniform denial, exactly as
	 * for an item that never existed.
	 *
	 * @since 0.2.0
	 *
	 * @param int $item_id The item.
	 * @param int $user_id The user.
	 * @return WP_REST_Response|WP_Error The response.
	 */
	private function respond_removed( int $item_id, int $user_id ): WP_REST_Response|WP_Error {
		$targets = array();
		$visible = false;
		foreach ( $item_id > 0 ? $this->targets->for_item( $item_id ) : array() as $target ) {
			$visible   = $visible || $this->presenter->can_view( $target, $user_id );
			$targets[] = $this->presenter->present( $target, $user_id );
		}
		if ( ! $visible ) {
			return self::denied();
		}
		return new WP_REST_Response(
			array(
				'id'                 => $item_id,
				'is_social_post'     => false,
				'title'              => TargetPresenter::item_title( $item_id ),
				'text'               => null,
				'can_edit'           => false,
				'status'             => ItemState::of( $item_id ),
				'targets'            => $targets,
				'available_accounts' => array(),
			)
		);
	}
}
