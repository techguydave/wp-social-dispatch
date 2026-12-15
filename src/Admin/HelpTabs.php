<?php
/**
 * The Help tabs of the plugin's own screens.
 *
 * WordPress shows them behind the "Help" button at the top of a screen. They
 * explain what the screen is for and what its words mean, in the same terms
 * as docs/ARCHITECTURE.md, sections 3 and 4.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Admin;

use WP_Screen;

/**
 * Adds Help tabs to a screen.
 *
 * @since 0.2.0
 */
final class HelpTabs {

	/**
	 * Adds the tabs of one of the plugin's screens to the current screen.
	 *
	 * @since 0.2.0
	 *
	 * @param string $screen Which screen: "dashboard", "queue", "calendar", "accounts" or "audit".
	 * @return void
	 */
	public static function add( string $screen ): void {
		$current = get_current_screen();
		if ( ! $current instanceof WP_Screen ) {
			return;
		}
		foreach ( self::tabs( $screen ) as $id => $tab ) {
			$current->add_help_tab(
				array(
					'id'      => 'socdis-help-' . $id,
					'title'   => $tab['title'],
					'content' => self::paragraphs( $tab['paragraphs'] ),
				)
			);
		}
	}

	/**
	 * The tabs of a screen.
	 *
	 * @since 0.2.0
	 *
	 * @param string $screen Which screen.
	 * @return array<string, array{title: string, paragraphs: list<string>}> Tab ID to its title and text.
	 */
	public static function tabs( string $screen ): array {
		$rights = array(
			'title'      => __( 'What the rights mean', 'social-dispatch' ),
			'paragraphs' => array(
				__( 'Create: write a post for the account and submit it for approval. It also needs the right to edit the WordPress post it belongs to.', 'social-dispatch' ),
				__( 'Approve: approve or reject posts that others submitted, and edit them while they wait.', 'social-dispatch' ),
				__( 'Send: send or schedule a post without anyone else approving it.', 'social-dispatch' ),
				__( 'Manage: reschedule, unschedule and retry posts, and edit a post that is already live where the platform allows it.', 'social-dispatch' ),
				__( 'Delete: remove a live post from the platform.', 'social-dispatch' ),
				__( 'A person\'s rights on an account are those given to their role plus those given to them by name.', 'social-dispatch' ),
			),
		);
		$states = array(
			'title'      => __( 'What the states mean', 'social-dispatch' ),
			'paragraphs' => array(
				__( 'Draft: still being written. Nothing happens until it is submitted or sent.', 'social-dispatch' ),
				__( 'Waiting for approval: submitted by someone who may not send it themselves.', 'social-dispatch' ),
				__( 'Approved, not scheduled: approved, then taken off the schedule. Reschedule it to send it.', 'social-dispatch' ),
				__( 'Scheduled: it will be sent at the time shown, or within a minute or so if no time was chosen.', 'social-dispatch' ),
				__( 'Failed: the platform refused it or could not be reached. The post shows the reason; fix it and retry.', 'social-dispatch' ),
				__( 'Sent: it is live. Open the post for a link to it on the platform.', 'social-dispatch' ),
			),
		);

		return match ( $screen ) {
			'dashboard' => array(
				'overview' => array(
					'title'      => __( 'Overview', 'social-dispatch' ),
					'paragraphs' => array(
						__( 'The dashboard sums up what you may see: how many posts are in each state, what is waiting for your approval, what is scheduled next and what failed. Select a number or a post to open it.', 'social-dispatch' ),
						__( 'Settings managers also see accounts that need attention, and administrators the latest entries of the audit log.', 'social-dispatch' ),
					),
				),
				'states'   => $states,
			),
			'queue'    => array(
				'overview' => array(
					'title'      => __( 'Overview', 'social-dispatch' ),
					'paragraphs' => array(
						__( 'Social Posts lists every post you may see, once, with the accounts it is shared to inside its row. Standalone posts are written here; posts shared from content, such as a blog post, announce that content. Use the links above the list to show one state, the Type and Account menus to narrow it, and the search box to find a post by its title or text.', 'social-dispatch' ),
						__( 'The actions you may take on each account are under its name. Or tick several posts and choose a bulk action: it applies to each of their accounts, each is checked on its own, and a notice tells you what changed and what was skipped.', 'social-dispatch' ),
						__( 'Select a post\'s title to open it: there you can read and change its content for each account. Moving a post to the trash removes nothing from any platform, and nothing is sent from it while it is there.', 'social-dispatch' ),
					),
				),
				'states'   => $states,
				'rights'   => $rights,
			),
			'calendar' => array(
				'overview' => array(
					'title'      => __( 'Overview', 'social-dispatch' ),
					'paragraphs' => array(
						__( 'The calendar shows the posts you may see on the day they are scheduled for, in the site\'s time zone. A post sent to several accounts on one day is one entry, with an icon for each account. Select it to see every account\'s part.', 'social-dispatch' ),
						__( 'Posts without a time, such as drafts, are not on the calendar. Find them in Social Posts.', 'social-dispatch' ),
					),
				),
				'states'   => $states,
			),
			'accounts' => array(
				'overview' => array(
					'title'      => __( 'Overview', 'social-dispatch' ),
					'paragraphs' => array(
						__( 'Each connected account has a card. Open a card to rename the account, to decide who may do what on it, and to check that its connection still works.', 'social-dispatch' ),
						__( 'Changes to the general settings, names, rights and the different-approver setting are kept on this screen until you select Save changes at the bottom. Connecting, reconnecting, checking and disconnecting an account, and re-encrypting, happen at once.', 'social-dispatch' ),
					),
				),
				'rights'   => $rights,
				'approver' => array(
					'title'      => __( 'Require a different approver', 'social-dispatch' ),
					'paragraphs' => array(
						__( 'When this is on for an account, nobody can approve a post they wrote, or last edited as its author. An approver may still correct a post that is waiting and then approve it.', 'social-dispatch' ),
					),
				),
			),
			'audit'    => array(
				'overview' => array(
					'title'      => __( 'Overview', 'social-dispatch' ),
					'paragraphs' => array(
						__( 'The audit log records who did what and when: every change to accounts and rights, every step a post takes, and every refused attempt. Entries cannot be changed or removed here; old entries are removed automatically after the retention period.', 'social-dispatch' ),
						__( 'Passwords, tokens and other secrets are removed from an entry before it is stored.', 'social-dispatch' ),
					),
				),
			),
			default    => array(),
		};
	}

	/**
	 * Wraps plain sentences in paragraphs.
	 *
	 * @since 0.2.0
	 *
	 * @param array<int, string> $paragraphs Plain text.
	 * @return string HTML.
	 */
	private static function paragraphs( array $paragraphs ): string {
		$html = '';
		foreach ( $paragraphs as $paragraph ) {
			$html .= '<p>' . esc_html( $paragraph ) . '</p>';
		}
		return $html;
	}
}
