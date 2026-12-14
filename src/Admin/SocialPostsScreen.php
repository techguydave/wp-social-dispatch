<?php
/**
 * The "Social Posts" screens: WordPress's own list and edit screens for social posts.
 *
 * See docs/ARCHITECTURE.md, sections 4.4 and 9. The post type registers the
 * screens; this class fits them to the plugin's rules. Users with no grants
 * get neither the menu entry nor the screens, a user who may not edit other
 * people's posts lists only their own, and the edit screen is the plugin's
 * item panel instead of WordPress's editor and Publish box.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Admin;

use SocialDispatch\Access\MetaCapabilities;
use SocialDispatch\Accounts\AccountRepository;
use SocialDispatch\Plugin;
use SocialDispatch\PostTypes\SocialPost;
use SocialDispatch\Rest\TargetPresenter;
use SocialDispatch\Targets\TargetRepository;
use SocialDispatch\Workflow\State;
use WP_Post;
use WP_Query;
use WP_Screen;

/**
 * Hooks for edit.php, post-new.php and post.php when they show social posts.
 *
 * @since 0.2.0
 */
final class SocialPostsScreen {

	/**
	 * The list table column that shows where a post is shared.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const COLUMN_ACCOUNTS = 'socdis_accounts';

	/**
	 * The ID of the element the item panel mounts into.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const PANEL_ID = 'social-dispatch-item';

	/**
	 * Builds the screen.
	 *
	 * @since 0.2.0
	 *
	 * @param TargetRepository  $targets  Targets.
	 * @param AccountRepository $accounts Accounts.
	 */
	public function __construct(
		private readonly TargetRepository $targets,
		private readonly AccountRepository $accounts,
	) {
	}

	/**
	 * Hooks the screens.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function register(): void {
		$type = SocialPost::TYPE;
		// After WordPress has added the post type's menu entry (priority 10).
		add_action( 'admin_menu', array( $this, 'hide_menu_without_access' ), 99 );
		add_action( 'current_screen', array( $this, 'refuse_without_access' ) );
		add_action( 'pre_get_posts', array( $this, 'list_own_posts_only' ) );
		add_filter( 'views_edit-' . $type, array( $this, 'views' ) );
		add_filter( 'manage_' . $type . '_posts_columns', array( $this, 'columns' ) );
		add_action( 'manage_' . $type . '_posts_custom_column', array( $this, 'render_column' ), 10, 2 );
		add_filter( 'post_row_actions', array( $this, 'row_actions' ), 10, 2 );
		add_filter( 'bulk_actions-edit-' . $type, array( $this, 'bulk_actions' ) );
		add_filter( 'display_post_states', array( $this, 'post_states' ), 10, 2 );
		add_filter( 'the_title', array( $this, 'title_from_text' ), 10, 2 );
		add_action( 'add_meta_boxes_' . $type, array( $this, 'meta_boxes' ) );
		add_filter( 'get_user_option_screen_layout_' . $type, array( $this, 'one_column' ) );
	}

	/**
	 * Whether a screen shows social posts.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $screen The screen; the current one when null.
	 * @return bool True for the social post list, "add" and edit screens.
	 */
	public static function is_screen( mixed $screen = null ): bool {
		$screen ??= function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen instanceof WP_Screen && SocialPost::TYPE === $screen->post_type;
	}

	/**
	 * Removes the menu entry for users who may not use the plugin.
	 *
	 * WordPress adds the entry for anyone who may edit posts, and a top-level
	 * menu with one reachable sub-item is shown even to users who lack the
	 * top-level capability. Section 4.4: users with no grants see no menus.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function hide_menu_without_access(): void {
		if ( ! current_user_can( MetaCapabilities::USE_PLUGIN ) ) {
			remove_submenu_page( Plugin::MENU_SLUG, 'edit.php?post_type=' . SocialPost::TYPE );
		}
	}

	/**
	 * Refuses the screens to users who may not use the plugin.
	 *
	 * Runs before the list, the editor or any of their actions (trash,
	 * restore, delete), so a direct request never relies on the menu being
	 * hidden. Section 4.4 and Example 11.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $screen The screen being set up.
	 * @return void
	 */
	public function refuse_without_access( mixed $screen ): void {
		if ( self::is_screen( $screen ) && ! current_user_can( MetaCapabilities::USE_PLUGIN ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'social-dispatch' ), 403 );
		}
	}

	/**
	 * Limits the list to the user's own posts unless they may edit everyone's.
	 *
	 * Rule: the text of someone else's social post is content (section 4.4).
	 * WordPress would list every post's title to anyone who may edit posts;
	 * here the title is the text, so the list holds only what the user may
	 * edit. Posts they may review are in the Social Queue.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $query The query about to run.
	 * @return void
	 */
	public function list_own_posts_only( mixed $query ): void {
		if ( ! $query instanceof WP_Query || ! is_admin() || ! $query->is_main_query() || SocialPost::TYPE !== $query->get( 'post_type' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			$query->set( 'author', get_current_user_id() );
		}
	}

	/**
	 * Drops the status links for users who list only their own posts.
	 *
	 * Their counts include everyone's posts, which the list then would not show.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $views The links above the list.
	 * @return array<string, string> The links to show.
	 */
	public function views( mixed $views ): array {
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			return array();
		}
		return self::strings( $views );
	}

	/**
	 * Sets the list's columns: the text, where it is shared, the author and the date.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $columns WordPress's columns.
	 * @return array<string, string> The columns.
	 */
	public function columns( mixed $columns ): array {
		$ordered = array();
		foreach ( self::strings( $columns ) as $key => $label ) {
			$ordered[ $key ] = 'title' === $key ? __( 'Post text', 'social-dispatch' ) : $label;
			if ( 'title' === $key ) {
				$ordered[ self::COLUMN_ACCOUNTS ] = __( 'Shared to', 'social-dispatch' );
			}
		}
		return $ordered;
	}

	/**
	 * Prints the "Shared to" cell: each account with the state of its target.
	 *
	 * Account labels and states are what section 4.4 lets anyone who sees the
	 * item see, so nothing here depends on the right to view a target's content.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $column  The column.
	 * @param mixed $post_id The post.
	 * @return void
	 */
	public function render_column( mixed $column, mixed $post_id ): void {
		if ( self::COLUMN_ACCOUNTS !== $column || ! is_numeric( $post_id ) ) {
			return;
		}
		$lines = array();
		foreach ( $this->targets->for_item( absint( $post_id ) ) as $target ) {
			$account = $this->accounts->find( $target->account_id );
			$lines[] = sprintf(
				/* translators: 1: account label, 2: state of the post on that account, such as "Scheduled". */
				__( '%1$s: %2$s', 'social-dispatch' ),
				null === $account ? __( '(removed account)', 'social-dispatch' ) : $account->label,
				self::state_label( $target->state )
			);
		}
		if ( array() === $lines ) {
			echo '<span aria-hidden="true">&#8212;</span><span class="screen-reader-text">' . esc_html__( 'Not shared to any account yet', 'social-dispatch' ) . '</span>';
			return;
		}
		echo implode( '<br />', array_map( 'esc_html', $lines ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every line is escaped by esc_html() just here; only the line breaks are markup.
	}

	/**
	 * Returns the label of a target state (docs/ARCHITECTURE.md, section 3).
	 *
	 * The same words as the Social Queue uses (assets/src/labels.js).
	 *
	 * @since 0.2.0
	 *
	 * @param State $state The state.
	 * @return string The translated label.
	 */
	public static function state_label( State $state ): string {
		return match ( $state ) {
			State::Draft           => __( 'Draft', 'social-dispatch' ),
			State::PendingApproval => __( 'Waiting for approval', 'social-dispatch' ),
			State::Approved        => __( 'Approved, not scheduled', 'social-dispatch' ),
			State::Scheduled       => __( 'Scheduled', 'social-dispatch' ),
			State::Sending         => __( 'Sending', 'social-dispatch' ),
			State::Sent            => __( 'Sent', 'social-dispatch' ),
			State::Failed          => __( 'Failed', 'social-dispatch' ),
			State::SyncingEdit     => __( 'Updating the live post', 'social-dispatch' ),
			State::Deleting        => __( 'Deleting', 'social-dispatch' ),
			State::Deleted         => __( 'Deleted', 'social-dispatch' ),
			State::DeleteFailed    => __( 'Delete failed', 'social-dispatch' ),
		};
	}

	/**
	 * Keeps only the row actions that fit a social post.
	 *
	 * Quick Edit changes the title, slug, status and password, none of which
	 * a social post has; there is nothing to view or preview on the site.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $actions WordPress's row actions.
	 * @param mixed $post    The row's post.
	 * @return array<string, string> The actions to show.
	 */
	public function row_actions( mixed $actions, mixed $post ): array {
		$actions = self::strings( $actions );
		if ( ! $post instanceof WP_Post || SocialPost::TYPE !== $post->post_type ) {
			return $actions;
		}
		return array_intersect_key( $actions, array_flip( array( 'edit', 'trash', 'untrash', 'delete' ) ) );
	}

	/**
	 * Removes bulk "Edit", which is Quick Edit for many rows.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $actions WordPress's bulk actions.
	 * @return array<string, string> The actions to offer.
	 */
	public function bulk_actions( mixed $actions ): array {
		$actions = self::strings( $actions );
		unset( $actions['edit'] );
		return $actions;
	}

	/**
	 * Removes the "Draft" marker WordPress adds beside the title.
	 *
	 * A social post is always a WordPress draft; what matters is the state on
	 * each account, which has its own column.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $states The markers.
	 * @param mixed $post   The row's post.
	 * @return array<string, string> The markers to show.
	 */
	public function post_states( mixed $states, mixed $post ): array {
		$states = self::strings( $states );
		return $post instanceof WP_Post && SocialPost::TYPE === $post->post_type ? array() : $states;
	}

	/**
	 * Shows the start of a social post's text where WordPress shows a title.
	 *
	 * A social post has no title. Only in the admin, and only for users who
	 * may edit the post: the text of someone else's post is content.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $title   The stored title.
	 * @param mixed $post_id The post.
	 * @return mixed The title to show.
	 */
	public function title_from_text( mixed $title, mixed $post_id = 0 ): mixed {
		if ( '' !== $title || ! is_admin() || ! is_numeric( $post_id ) || SocialPost::TYPE !== get_post_type( absint( $post_id ) ) ) {
			return $title;
		}
		return current_user_can( 'edit_post', absint( $post_id ) ) ? TargetPresenter::item_title( absint( $post_id ) ) : $title;
	}

	/**
	 * Puts the item panel on the edit screen in place of WordPress's boxes.
	 *
	 * The panel saves through the plugin's REST routes, which decide what the
	 * user may do. WordPress's Publish box would offer statuses, visibility
	 * and dates a social post does not have, so it goes, along with the slug,
	 * author and featured image boxes.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function meta_boxes(): void {
		foreach ( array( 'submitdiv', 'slugdiv', 'authordiv', 'postimagediv' ) as $box ) {
			foreach ( array( 'normal', 'side', 'advanced' ) as $context ) {
				remove_meta_box( $box, SocialPost::TYPE, $context );
			}
		}
		add_meta_box( 'socdis_social_post', __( 'Social post', 'social-dispatch' ), array( $this, 'render_panel' ), SocialPost::TYPE, 'normal', 'high' );
	}

	/**
	 * Prints the element the item panel mounts into.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $post The post being edited.
	 * @return void
	 */
	public function render_panel( mixed $post ): void {
		if ( ! $post instanceof WP_Post ) {
			return;
		}
		printf(
			'<div id="%1$s" data-item-id="%2$d"></div><noscript><p>%3$s</p></noscript>',
			esc_attr( self::PANEL_ID ),
			absint( $post->ID ),
			esc_html__( 'Writing a social post needs JavaScript.', 'social-dispatch' )
		);
	}

	/**
	 * Keeps the string entries with string keys of a value a filter passed in.
	 *
	 * Other plugins filter the same lists, so nothing about their shape is taken on trust.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $value The filtered value.
	 * @return array<string, string> Its usable entries, in order.
	 */
	private static function strings( mixed $value ): array {
		$strings = array();
		foreach ( is_array( $value ) ? $value : array() as $key => $entry ) {
			if ( is_string( $key ) && is_string( $entry ) ) {
				$strings[ $key ] = $entry;
			}
		}
		return $strings;
	}

	/**
	 * Lays the edit screen out in one column: no box is left for the side column.
	 *
	 * @since 0.2.0
	 *
	 * @return int The number of columns.
	 */
	public function one_column(): int {
		return 1;
	}
}
