<?php
/**
 * REST routes for items: the WordPress posts that are shared.
 *
 * See docs/ARCHITECTURE.md, sections 4.4 and 9. An item is a social post or a
 * post of a shareable type. A user sees an item when they can edit it or can
 * view the content of at least one of its targets; anything else gets the
 * uniform denial.
 *
 * Since 2.0.0 "publish" takes the `content_hash` of each draft the user was
 * shown (`content_hashes`) and sends only those, and a save of the item's
 * text says what each target's content was just before it
 * (`previous_content_hashes`); see threat 6 and section 10. Since 2.2.0 an
 * account can be taken off an item again while its target is a draft (T20).
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Rest;

use SocialDispatch\Access\MetaCapabilities;
use SocialDispatch\Access\TargetAuthorizer;
use SocialDispatch\Accounts\AccountRepository;
use SocialDispatch\Events\EventContent;
use SocialDispatch\Media\SharedMedia;
use SocialDispatch\Permissions\Action;
use SocialDispatch\Permissions\TargetAbility;
use SocialDispatch\PostTypes\Records;
use SocialDispatch\PostTypes\SocialPost;
use SocialDispatch\Settings;
use SocialDispatch\Targets\EffectiveContent;
use SocialDispatch\Targets\ItemState;
use SocialDispatch\Targets\OverrideInput;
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
	 * @param EventContent|null $events     Tells events and the accounts that make them from the rest; since 2.0.0.
	 */
	public function __construct(
		private readonly Workflow $workflow,
		private readonly TargetRepository $targets,
		private readonly AccountRepository $accounts,
		private readonly TargetAuthorizer $authorizer,
		private readonly TargetPresenter $presenter,
		private readonly ?EventContent $events = null,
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
						'text'        => array( 'type' => 'string' ),
						// Since 2.3.0: the media every account posts, in order; or, with `media_reset`, back to the featured image. At least one of the three is needed.
						'media'       => array(
							'type'  => 'array',
							'items' => array( 'type' => 'integer' ),
						),
						'media_reset' => array( 'type' => 'boolean' ),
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
		// Since 2.2.0: takes an account off the item again while its target is still a draft (T20).
		register_rest_route(
			self::REST_NAMESPACE,
			'/items/(?P<id>\d+)/targets/(?P<target>\d+)/remove',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'remove_target' ),
				'permission_callback' => array( $this, 'can_use' ),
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
					'scheduled_at'   => array(
						'type'   => 'string',
						'format' => 'date-time',
					),
					// Since 2.0.0: the `content_hash` the user was shown for each target, by target ID. A draft whose content is no longer that is not sent (threat 6).
					'content_hashes' => self::hashes_schema(),
				),
			)
		);
		// Since 2.1.0: rejects the post on every account where it waits for the user's approval, with one reason.
		register_rest_route(
			self::REST_NAMESPACE,
			'/items/(?P<id>\d+)/reject',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'reject' ),
				'permission_callback' => array( $this, 'can_use' ),
				'args'                => array(
					'comment' => array(
						'type'     => 'string',
						'required' => true,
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
				'meta_input'   => array( Records::KIND_META => Records::STANDALONE ),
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
	 * Changes an item's shared media, and a social post's text. A shared post's own content is edited in its own editor.
	 *
	 * Changing the content of an item with authorised targets is allowed: each
	 * send job compares the content with what was authorised and sends the
	 * target back for approval when they differ (T9a).
	 *
	 * The shared media is kept with the item's record, which a shared post
	 * has once it is shared to an account: whoever may edit the post may set
	 * it (since 2.3.0). Media is taken only where the user could see the file
	 * anyway, by the rule for an account's own media (`OverrideInput::usable()`,
	 * threat 2).
	 *
	 * @since 0.2.0
	 * @since 2.0.0 The response also holds `previous_content_hashes`.
	 * @since 2.3.0 Takes `media` and `media_reset`, also for a shared post, and `text` may be left out.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error The item, or the uniform denial.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post   = self::item( self::int_param( $request, 'id' ) );
		$record = null === $post ? 0 : Records::item_for( $post->ID );
		// The record's rights are its source's for a shared post (Records::map_meta_cap()).
		if ( null === $post || $record <= 0 || ! current_user_can( 'edit_post', $record ) ) {
			return self::denied();
		}
		$text  = $request->get_param( 'text' );
		$media = $request->get_param( 'media' );
		$reset = true === $request->get_param( 'media_reset' );
		// An attached record takes its text from the post it announces, so only a standalone record has text of its own.
		$standalone = SocialPost::TYPE === $post->post_type && Records::STANDALONE === Records::kind( $post->ID );
		if ( is_string( $text ) && ! $standalone ) {
			return self::denied();
		}
		// Saving a post begun on the "Add Social Post" screen is what creates it, so it needs the same right as POST /items.
		if ( 'auto-draft' === $post->post_status && ! current_user_can( MetaCapabilities::COMPOSE ) ) {
			return self::denied();
		}
		if ( ! is_string( $text ) && ! is_array( $media ) && ! $reset ) {
			return new WP_Error( 'socdis_nothing_to_save', __( 'Send the text, the media or both.', 'social-dispatch' ), array( 'status' => 400 ) );
		}
		// What each target's content was just before this change, for those who see it. A screen that saves and then sends in one go compares it with what it showed (threat 6).
		$before  = array();
		$user_id = get_current_user_id();
		foreach ( $this->targets->for_item( $record ) as $target ) {
			if ( $this->presenter->can_view( $target, $user_id ) ) {
				$before[ $target->id ] = $this->presenter->content_hash( $target );
			}
		}
		if ( $standalone ) {
			$changes = array(
				'ID'          => $post->ID,
				'post_status' => self::kept_status( $post ),
			);
			if ( is_string( $text ) ) {
				$changes['post_content'] = wp_slash( sanitize_textarea_field( $text ) );
			}
			wp_update_post( $changes );
		}
		if ( $reset ) {
			SharedMedia::forget( $record );
		} elseif ( is_array( $media ) ) {
			$shared = ( new EffectiveContent() )->inherited( $record )['media'];
			$chosen = array_values( array_filter( SharedMedia::ids( $media, SharedMedia::MAX ), static fn( int $id ): bool => 'attachment' === get_post_type( $id ) ) );
			SharedMedia::store( $record, OverrideInput::usable( $chosen, $shared, $user_id, Records::content_post( $record ) ) );
		}
		$response = $this->respond( $post->ID );
		if ( $response instanceof WP_REST_Response ) {
			$data = $response->get_data();
			$response->set_data( ( is_array( $data ) ? $data : array() ) + array( 'previous_content_hashes' => (object) $before ) );
		}
		return $response;
	}

	/**
	 * T1: adds an account to an item, creating a draft target.
	 *
	 * A share of a post that is not itself a social post is stored under the
	 * post's attached record, which is made here when the first account is
	 * added by someone allowed to add it.
	 *
	 * @since 0.2.0
	 * @since 1.2.0 Creates the attached record of a post shared for the first time.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error The item, or the uniform denial.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function add_target( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post    = self::item( self::int_param( $request, 'id' ) );
		$user    = wp_get_current_user();
		$account = self::int_param( $request, 'account_id' );
		if ( null === $post ) {
			return self::denied();
		}
		$item = Records::item_for( $post->ID );
		// An account that makes events has nothing to make of a post that is not an event. Said only to someone who could add the account; anyone else gets the Workflow's refusal below.
		if ( null !== $this->events && $this->events->events_only( $account ) && ! $this->events->is_event( $post->ID ) && $this->authorizer->can_create( $user->ID, $account, $item > 0 ? $item : $post->ID ) ) {
			return new WP_Error( 'socdis_events_only', __( 'This account makes events only. Share an event from an events plugin with it.', 'social-dispatch' ), array( 'status' => 400 ) );
		}
		if ( 0 === $item ) {
			// Nobody gets an empty record: without the right to add this account, the Workflow refuses on the post itself and audits it.
			$item = $this->authorizer->can_create( $user->ID, $account, $post->ID ) ? Records::ensure( $post->ID, $user->ID ) : $post->ID;
			if ( 0 === $item ) {
				return new WP_Error( 'socdis_not_saved', __( 'The post could not be saved.', 'social-dispatch' ), array( 'status' => 500 ) );
			}
		} elseif ( null === self::item( $item ) ) {
			// The attached record is in the trash: nothing is added to it until it is restored (threat 23).
			return self::denied();
		}
		$outcome = $this->workflow->create( $item, $account, $user->ID, $user->display_name );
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
	 * T20: takes an account off an item again, removing its draft target.
	 *
	 * The opposite of add_target(), for the tick boxes of the account list:
	 * clearing a box removes the draft with what was written for the account.
	 * The Workflow decides: only a draft goes, only for someone who could
	 * have added it, and never while something it made is on its platform.
	 * The target has to be one of this item's, so the answer never tells
	 * about a target of another item.
	 *
	 * @since 2.2.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error The item without the target, or why not.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function remove_target( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post   = self::item( self::int_param( $request, 'id' ) );
		$target = $this->targets->find( self::int_param( $request, 'target' ) );
		// Like adding an account, nothing is taken off a record that is in the trash until it is restored (threat 23).
		if ( null === $post || null === $target || Records::item_for( $post->ID ) !== $target->item_id || null === self::item( $target->item_id ) ) {
			return self::denied();
		}
		$outcome = $this->workflow->remove( $target->id, get_current_user_id() );
		if ( ! $outcome->is_ok() ) {
			return self::refusal( $outcome );
		}
		return $this->respond( $post->ID );
	}

	/**
	 * "Publish item": moves each draft target as far as the user's rights allow.
	 *
	 * Rule: Example 3. With Send on an account the target is sent or scheduled
	 * (T3); with only Create it is submitted for approval (T2). Every target is
	 * decided on its own, so one refusal does not stop the others.
	 *
	 * @since 0.2.0
	 * @since 2.0.0 `content_hashes`: a draft is sent only when its content is what the user was shown.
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
		$seen    = self::hashes_param( $request, 'content_hashes' );
		$named   = null !== $request->get_param( 'content_hashes' );
		$done    = array();
		$skipped = array();
		foreach ( $this->targets_of( $post->ID ) as $target ) {
			if ( State::Draft !== $target->state || ! $this->presenter->can_view( $target, $user_id ) ) {
				continue;
			}
			if ( $named && ! isset( $seen[ $target->id ] ) ) {
				// A caller that says what it showed did not show a draft it leaves out, such as an account someone else added meanwhile (threat 6).
				$skipped[] = array(
					'id'      => $target->id,
					'reason'  => 'content_not_as_seen',
					'message' => self::reason_message( 'content_not_as_seen' ),
				);
				continue;
			}
			$transition = $this->authorizer->can( $user_id, TargetAbility::Send, $target ) ? Transition::Send : Transition::Submit;
			$args       = null === $when ? array() : array( 'scheduled_at' => $when );
			if ( isset( $seen[ $target->id ] ) ) {
				$args['seen_hash'] = $seen[ $target->id ];
			}
			$outcome = $this->workflow->apply( $target->id, $transition, $user_id, $args );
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
	 * Rejects a post on every account where it waits for approval, all with the same reason.
	 *
	 * Each target goes through the Workflow alone (T5), so every check of a
	 * single rejection holds, the required reason included. Only targets that
	 * wait for approval and that the user may reject are tried: a target the
	 * user may only look at is listed as skipped, without a refusal in the
	 * audit log, and one they may not see is left out, as it is everywhere.
	 * The reason is required here as well, so a missing one rejects nothing
	 * rather than some of the accounts.
	 *
	 * @since 2.1.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error The item with `done` and `skipped` lists, or only those lists and `item_hidden` when the user can no longer see the item; or why not.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function reject( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post    = self::item( self::int_param( $request, 'id' ) );
		$user_id = get_current_user_id();
		if ( null === $post || ! $this->visible( $post, $user_id ) ) {
			return self::denied();
		}
		$comment = trim( sanitize_textarea_field( self::string_param( $request, 'comment' ) ) );
		if ( '' === $comment ) {
			return new WP_Error(
				'socdis_guard_failed',
				self::reason_message( 'comment_required' ),
				array(
					'status' => 422,
					'reason' => 'comment_required',
				)
			);
		}
		$done    = array();
		$skipped = array();
		foreach ( $this->targets_of( $post->ID ) as $target ) {
			if ( State::PendingApproval !== $target->state || ! $this->presenter->can_view( $target, $user_id ) ) {
				continue;
			}
			if ( ! $this->authorizer->can( $user_id, TargetAbility::Reject, $target ) ) {
				$skipped[] = array(
					'id'      => $target->id,
					'reason'  => 'not_allowed',
					'message' => __( 'You may not reject posts for this account.', 'social-dispatch' ),
				);
				continue;
			}
			$outcome = $this->workflow->apply( $target->id, Transition::Reject, $user_id, array( 'comment' => $comment ) );
			if ( $outcome->is_ok() ) {
				$done[] = array(
					'id'         => $target->id,
					'transition' => Transition::Reject->value,
				);
			} else {
				$skipped[] = array(
					'id'      => $target->id,
					'reason'  => $outcome->reason ?? $outcome->status,
					'message' => self::refusal( $outcome )->get_error_message(),
				);
			}
		}

		$outcome  = array(
			'done'    => $done,
			'skipped' => $skipped,
		);
		$response = $this->respond( $post->ID );
		if ( ! $response instanceof WP_REST_Response ) {
			// A rejected post is a draft again, which an approver may no longer see; what was done is still theirs to know.
			return new WP_REST_Response( $outcome + array( 'item_hidden' => true ) );
		}
		$data = $response->get_data();
		$response->set_data( ( is_array( $data ) ? $data : array() ) + $outcome );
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
		foreach ( $this->targets_of( $post->ID ) as $target ) {
			if ( $this->presenter->can_view( $target, $user_id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The targets of a post, wherever they are stored.
	 *
	 * @since 1.2.0
	 *
	 * @param int $post_id A record, or a post that may have an attached record.
	 * @return list<\SocialDispatch\Targets\Target> The targets; none when the post was never shared.
	 */
	private function targets_of( int $post_id ): array {
		$item = Records::item_for( $post_id );
		return $item > 0 ? $this->targets->for_item( $item ) : array();
	}

	/**
	 * Responds with an item, or the uniform denial.
	 *
	 * @since 0.2.0
	 * @since 2.2.0 The item also holds `source_public`.
	 * @since 2.3.0 The item also holds `media`, `media_preview` and `media_own`.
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

		$record = Records::item_for( $post->ID );
		if ( $record > 0 && $record !== $post->ID && null === self::item( $record ) ) {
			// The post is fine but its attached record is in the trash: answer as for any removed item.
			return $this->respond_removed( $post->ID, $user_id );
		}
		$can_edit = user_can( $user_id, 'edit_post', $post->ID );
		$kind     = SocialPost::TYPE === $post->post_type ? Records::kind( $post->ID ) : Records::ATTACHED;
		$social   = Records::STANDALONE === $kind;
		$source   = SocialPost::TYPE === $post->post_type ? Records::source( $post->ID ) : $post->ID;
		$shared   = $can_edit ? ( new EffectiveContent() )->inherited( $record > 0 ? $record : $post->ID )['media'] : array();
		$targets  = array();
		$used     = array();
		foreach ( $this->targets_of( $post->ID ) as $target ) {
			$targets[] = $this->presenter->present( $target, $user_id );
			$used[]    = $target->account_id;
		}

		$available = array();
		$is_event  = null !== $this->events && $this->events->is_event( $post->ID );
		foreach ( $this->accounts->all() as $account ) {
			// Accounts that make nothing but events are offered for events only.
			if ( ! $is_event && null !== $this->events && $this->events->events_only( $account->id ) ) {
				continue;
			}
			if ( ! in_array( $account->id, $used, true ) && $this->authorizer->can_create( $user_id, $account->id, $record > 0 ? $record : $post->ID ) ) {
				$available[] = $account->to_public_array();
			}
		}

		return new WP_REST_Response(
			array(
				// The ID asked for, so the block editor's sidebar keeps matching its own post.
				'id'                 => $post->ID,
				'record_id'          => $record,
				'kind'               => $kind,
				'source_id'          => $source,
				'source_edit_url'    => $source > 0 && $can_edit ? (string) get_edit_post_link( $source, 'raw' ) : '',
				// Since 2.2.0: whether the shared post opens for visitors, so the screens can say that its link leads nowhere yet. A social post has no page of its own to open.
				'source_public'      => $social || $source <= 0 || is_post_publicly_viewable( $source ),
				'is_social_post'     => $social,
				// Since 2.0.0: whether the shared post is an event of an events plugin.
				'is_event'           => $is_event,
				'title'              => TargetPresenter::item_title( $record > 0 ? $record : $post->ID ),
				// The text of someone else's draft is content: only its editors and those who may view a target's content get it, and the latter read it from the target.
				'text'               => $social && $can_edit ? $post->post_content : null,
				// Since 2.3.0, for the post's editors: the media every account posts, in order, what the screens need to show it, and whether it is the post's own choice or its featured image.
				'media'              => $can_edit ? $shared : null,
				'media_preview'      => $can_edit ? TargetPresenter::media_preview( $shared ) : array(),
				'media_own'          => $can_edit && $record > 0 && null !== SharedMedia::of( $record ),
				'can_edit'           => $can_edit,
				'status'             => $record > 0 ? ItemState::of( $record ) : ItemState::PRESENT,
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
		$record  = Records::item_for( $item_id );
		// A deleted record has no post type left to tell it by: its own ID still finds its targets.
		$record = $record > 0 ? $record : $item_id;
		foreach ( $record > 0 ? $this->targets->for_item( $record ) : array() as $target ) {
			$visible   = $visible || $this->presenter->can_view( $target, $user_id );
			$targets[] = $this->presenter->present( $target, $user_id );
		}
		if ( ! $visible ) {
			return self::denied();
		}
		return new WP_REST_Response(
			array(
				'id'                 => $item_id,
				'record_id'          => $record,
				'kind'               => Records::kind( $record ),
				'source_id'          => Records::source( $record ),
				'source_edit_url'    => '',
				// Whatever was shared is in the trash or gone; `status` says which.
				'source_public'      => false,
				'is_social_post'     => false,
				'is_event'           => false,
				'title'              => TargetPresenter::item_title( $record ),
				'text'               => null,
				'media'              => null,
				'media_preview'      => array(),
				'media_own'          => false,
				'can_edit'           => false,
				'status'             => ItemState::of( $record ),
				'targets'            => $targets,
				'available_accounts' => array(),
			)
		);
	}
}
