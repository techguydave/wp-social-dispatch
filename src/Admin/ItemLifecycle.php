<?php
/**
 * What happens to social posts when their WordPress post is trashed or deleted.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Admin;

use SocialDispatch\Audit\AuditLog;
use SocialDispatch\Notifications\NoticeStore;
use SocialDispatch\Plugin;
use SocialDispatch\PostTypes\Records;
use SocialDispatch\Rest\TargetPresenter;
use SocialDispatch\Targets\TargetRepository;
use SocialDispatch\Workflow\State;

/**
 * Warns, and records, when a post with social targets goes to the trash or is deleted
 * (docs/ARCHITECTURE.md, section 3 and threat 23).
 *
 * Nothing is removed from a platform because a WordPress post was removed:
 * that would let a slip in the Posts list wipe live social posts. The target
 * rows are kept, queued ones are not sent while the post is away
 * (Targets\ItemState), and whoever removed the post is told what is still live
 * and where to delete it on purpose.
 *
 * @since 0.2.0
 */
final class ItemLifecycle {

	/**
	 * States in which a post is, or may be, live on its platform.
	 *
	 * @since 0.2.0
	 * @var list<State>
	 */
	private const LIVE = array( State::Sent, State::SyncingEdit, State::Deleting, State::DeleteFailed );

	/**
	 * States in which a target is waiting to be sent.
	 *
	 * @since 0.2.0
	 * @var list<State>
	 */
	private const QUEUED = array( State::PendingApproval, State::Approved, State::Scheduled, State::Sending );

	/**
	 * Builds the handler.
	 *
	 * @since 0.2.0
	 *
	 * @param TargetRepository $targets Target storage.
	 * @param NoticeStore      $notices Admin notices.
	 * @param AuditLog         $audit   The audit log.
	 */
	public function __construct(
		private readonly TargetRepository $targets,
		private readonly NoticeStore $notices,
		private readonly AuditLog $audit,
	) {
	}

	/**
	 * Hooks into WordPress's trash and delete.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'wp_trash_post', array( $this, 'trashed' ) );
		add_action( 'before_delete_post', array( $this, 'deleted' ) );
	}

	/**
	 * Runs when a post is about to go to the trash.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $post_id The post ID.
	 * @return void
	 */
	public function trashed( mixed $post_id ): void {
		$this->report( is_numeric( $post_id ) ? (int) $post_id : 0, false );
	}

	/**
	 * Runs when a post is about to be deleted for good.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $post_id The post ID.
	 * @return void
	 */
	public function deleted( mixed $post_id ): void {
		$this->report( is_numeric( $post_id ) ? (int) $post_id : 0, true );
	}

	/**
	 * Audits the removal of an item that has targets, and warns the user who removed it.
	 *
	 * @since 0.2.0
	 * @since 1.2.0 A post with an attached record reports that record's targets.
	 *
	 * @param int  $post_id   The WordPress post ID: a record, or a post that may have one.
	 * @param bool $permanent True for a permanent delete, false for the trash.
	 * @return void
	 */
	private function report( int $post_id, bool $permanent ): void {
		$live    = 0;
		$queued  = 0;
		$item_id = Records::item_for( $post_id );
		$all     = $item_id > 0 ? $this->targets->for_item( $item_id ) : array();
		foreach ( $all as $target ) {
			$live   += in_array( $target->state, self::LIVE, true ) ? 1 : 0;
			$queued += in_array( $target->state, self::QUEUED, true ) ? 1 : 0;
		}
		if ( array() === $all ) {
			return;
		}

		$user_id = get_current_user_id();
		$this->audit->log(
			$permanent ? 'item.deleted' : 'item.trashed',
			'ok',
			$user_id,
			null,
			null,
			$item_id,
			array(
				'live'   => $live,
				'queued' => $queued,
			)
		);
		if ( 0 === $live && 0 === $queued ) {
			return;
		}

		$title = TargetPresenter::item_title( $item_id );
		// The post that was trashed may be the one an attached record announces: say whose title it is.
		$title = '' !== $title ? $title : TargetPresenter::item_title( $post_id );
		$parts = array(
			$permanent
				/* translators: %s: the post's title. */
				? sprintf( __( '"%s" was deleted.', 'social-dispatch' ), $title )
				/* translators: %s: the post's title. */
				: sprintf( __( '"%s" was moved to the trash.', 'social-dispatch' ), $title ),
		);
		if ( $live > 0 ) {
			/* translators: %d: number of social posts. */
			$parts[] = sprintf( _n( '%d social post made from it is still live on its platform and was not removed.', '%d social posts made from it are still live on their platforms and were not removed.', $live, 'social-dispatch' ), $live );
		}
		if ( $queued > 0 ) {
			$parts[] = $permanent
				/* translators: %d: number of social posts. */
				? sprintf( _n( '%d queued social post will not be sent.', '%d queued social posts will not be sent.', $queued, 'social-dispatch' ), $queued )
				/* translators: %d: number of social posts. */
				: sprintf( _n( '%d queued social post will not be sent while it is in the trash.', '%d queued social posts will not be sent while it is in the trash.', $queued, 'social-dispatch' ), $queued );
		}
		$this->notices->add(
			$user_id,
			'warning',
			implode( ' ', $parts ),
			admin_url( 'admin.php?page=' . Plugin::POSTS_SLUG . '&socdis_item=' . $item_id ),
			__( 'Review its social posts', 'social-dispatch' )
		);
	}
}
