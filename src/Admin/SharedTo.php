<?php
/**
 * The "Shared to" column of WordPress's own lists of posts.
 *
 * Shows, for each post, the accounts it is shared to and the state on each,
 * so nobody has to open a post to see whether it went out. Social posts get
 * the same cell from SocialPostsScreen.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Admin;

use SocialDispatch\Access\MetaCapabilities;
use SocialDispatch\Access\TargetAuthorizer;
use SocialDispatch\Accounts\AccountRepository;
use SocialDispatch\Adapters\Registry;
use SocialDispatch\Settings;
use SocialDispatch\Permissions\TargetAbility;
use SocialDispatch\PostTypes\Records;
use SocialDispatch\Targets\TargetRepository;
use SocialDispatch\Workflow\State;

/**
 * Adds and prints the column.
 *
 * @since 0.2.0
 */
final class SharedTo {

	/**
	 * The column's key.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const COLUMN = 'socdis_shared_to';

	/**
	 * Builds the column.
	 *
	 * @since 0.2.0
	 *
	 * @param TargetRepository  $targets    Targets.
	 * @param AccountRepository $accounts   Accounts.
	 * @param Registry          $registry   The adapters, for platform names.
	 * @param TargetAuthorizer  $authorizer Decides who may see a target's content, of which the link to the live post is part.
	 */
	public function __construct(
		private readonly TargetRepository $targets,
		private readonly AccountRepository $accounts,
		private readonly Registry $registry,
		private readonly TargetAuthorizer $authorizer,
	) {
	}

	/**
	 * Hooks the column into the lists of the shareable post types.
	 *
	 * Runs on `admin_init`, when the current user and the settings are known.
	 * Section 4.4: users with no grants see nothing of the plugin, so they get
	 * no column.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function register(): void {
		if ( ! current_user_can( MetaCapabilities::USE_PLUGIN ) ) {
			return;
		}
		foreach ( Settings::post_types() as $type ) {
			add_filter( 'manage_' . $type . '_posts_columns', array( $this, 'columns' ) );
			add_action( 'manage_' . $type . '_posts_custom_column', array( $this, 'render_column' ), 10, 2 );
		}
	}

	/**
	 * Adds the column after the title.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $columns WordPress's columns.
	 * @return array<string, string> The columns.
	 */
	public function columns( mixed $columns ): array {
		$ordered = array();
		foreach ( is_array( $columns ) ? $columns : array() as $key => $label ) {
			if ( ! is_string( $label ) ) {
				continue;
			}
			$ordered[ (string) $key ] = $label;
			if ( 'title' === $key ) {
				$ordered[ self::COLUMN ] = __( 'Shared to', 'social-dispatch' );
			}
		}
		return $ordered;
	}

	/**
	 * Prints the cell for one post of a shareable type.
	 *
	 * Section 4.4: an item is shown to those who may edit it. Others may still
	 * see it in the Social Posts list when they can view one of its targets, but
	 * this list says nothing to them.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $column  The column.
	 * @param mixed $post_id The post.
	 * @return void
	 */
	public function render_column( mixed $column, mixed $post_id ): void {
		if ( self::COLUMN !== $column || ! is_numeric( $post_id ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', absint( $post_id ) ) ) {
			echo '<span aria-hidden="true">&#8212;</span>';
			return;
		}
		$this->render( absint( $post_id ) );
	}

	/**
	 * Prints each account an item is shared to, with its platform's icon and the state of its target.
	 *
	 * Account labels, platforms and states are what section 4.4 lets anyone
	 * who sees the item see. The link to the post on its platform is part of
	 * a target's content, so it is shown only to users who may view that.
	 *
	 * @since 0.2.0
	 * @since 1.2.0 A post's accounts are read from its attached record.
	 *
	 * @param int $item_id The WordPress item.
	 * @return void
	 */
	public function render( int $item_id ): void {
		$record  = Records::item_for( $item_id );
		$targets = $record > 0 ? $this->targets->for_item( $record ) : array();
		if ( array() === $targets ) {
			echo '<span aria-hidden="true">&#8212;</span><span class="screen-reader-text">' . esc_html__( 'Not shared to any account yet', 'social-dispatch' ) . '</span>';
			return;
		}
		foreach ( $targets as $index => $target ) {
			if ( $index > 0 ) {
				echo '<br />';
			}
			$account = $this->accounts->find( $target->account_id );
			if ( null !== $account ) {
				$adapter = $this->registry->get( $account->platform );
				PlatformIcons::render( $account->platform, null === $adapter ? $account->platform : $adapter->name() );
			}
			echo esc_html(
				sprintf(
					/* translators: 1: account label, 2: state of the post on that account, such as "Scheduled". */
					__( '%1$s: %2$s', 'social-dispatch' ),
					null === $account ? __( '(removed account)', 'social-dispatch' ) : $account->label,
					SocialPostsScreen::state_label( $target->state )
				)
			);
			// Only an https address is linked; anything else a platform might hand back is left out.
			$url = null === $target->remote_url || State::Deleted === $target->state ? '' : esc_url( $target->remote_url, array( 'https' ) );
			if ( '' !== $url && $this->authorizer->can( get_current_user_id(), TargetAbility::ViewContent, $target ) ) {
				echo ' <a href="' . esc_url( $url, array( 'https' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'View post', 'social-dispatch' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'social-dispatch' ) . '</span></a>';
			}
		}
	}
}
