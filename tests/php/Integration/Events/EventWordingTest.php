<?php
/**
 * Tests for an event that changes after it was shared with wording written for one account.
 *
 * @package SocialDispatch\Tests
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Events;

use SocialDispatch\Crypto\Secret;
use SocialDispatch\Events\RecentChange;
use SocialDispatch\Plugin;
use SocialDispatch\Workflow\State;

/**
 * Protects docs/ARCHITECTURE.md, section 13, "Wording written for one account": a saved event updates its date, time and place on every platform it is live on, wording of the account's own is sent again as it is, and the screens are told to warn about it.
 *
 * @since 2.0.0
 * @covers \SocialDispatch\Events\EventWatcher
 * @covers \SocialDispatch\Events\EventContent
 * @covers \SocialDispatch\Events\EventSync
 * @covers \SocialDispatch\Events\RecentChange
 * @covers \SocialDispatch\Rest\TargetPresenter
 */
final class EventWordingTest extends EventsTestCase {

	/**
	 * What the API says about a target's event.
	 *
	 * @since 2.0.0
	 *
	 * @param int $target_id The target.
	 * @return array<mixed> The summary.
	 */
	private function summary( int $target_id ): array {
		$event = self::body( $this->rest( $this->user, 'GET', '/targets/' . $target_id ) )['event'] ?? null;
		$this->assertIsArray( $event );
		return $event;
	}

	/**
	 * Saves what a target overrides.
	 *
	 * @since 2.0.0
	 *
	 * @param int                  $target_id The target.
	 * @param array<string, mixed> $override  The override.
	 * @return void
	 */
	private function save( int $target_id, array $override ): void {
		$this->assertSame( 200, $this->rest( $this->user, 'POST', '/targets/' . $target_id, array( 'override' => $override ) )->get_status() );
	}

	/**
	 * The last call the events platform received.
	 *
	 * @since 2.0.0
	 *
	 * @return array<string, mixed> The call, as the fake adapter recorded it.
	 */
	private static function last_call(): array {
		$calls = FakeEventsAdapter::$calls;
		$last  = end( $calls );
		return is_array( $last ) ? $last : array();
	}

	/**
	 * Rule: when a live event is moved in WordPress, an account with a description of its own gets the new date and time, keeps that description, and is reported for a warning.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_wording_of_its_own_is_kept_while_the_event_is_updated(): void {
		$post = $this->event( array( array( self::START, self::START + 7200 ) ) );
		$id   = $this->share( $post );
		$this->save( $id, array( 'event' => array( 'description' => 'Bring lights.' ) ) );
		$this->assertSame( State::Sent, $this->send( $id )->state );

		$before = $this->summary( $id );
		$this->assertSame( array( 'description' ), $before['wording'] );
		$this->assertSame( 0, $before['review'], 'Nothing changed yet, so there is nothing to warn about.' );

		wp_set_current_user( $this->user );
		FakeEventSource::$dates[ $post ] = array( array( self::START + 3600, self::START + 9000 ) );
		wp_update_post( array( 'ID' => $post ) );

		$this->assertGreaterThan( 1, RecentChange::at( $post ), 'The save moved the event, so it is marked as changed.' );
		$this->assertSame( RecentChange::at( $post ), $this->summary( $id )['review'] );

		do_action( 'socdis_job_events', $post, $this->user );
		$this->assertSame( State::SyncingEdit, $this->target( $id )->state, 'Wording of its own does not hold the update back.' );
		do_action( 'socdis_job_edit', $id, $this->user );

		$call = self::last_call();
		$this->assertSame( 'edit', $call['call'] ?? '' );
		$this->assertSame( self::START + 3600, $call['start'] ?? 0, 'The platform got the new time.' );
		$this->assertSame( "Bring lights.\n\n" . get_permalink( $post ), $call['description'] ?? '', 'The description written for the account went out again unchanged, with the link under it.' );
		$this->assertSame( 'Spring ride', $call['name'] ?? '' );

		$after = $this->summary( $id );
		$this->assertFalse( $after['out_of_date'] );
		$this->assertSame( RecentChange::at( $post ), $after['review'], 'The warning is still due after the platform caught up: the wording was not looked at.' );
	}

	/**
	 * Rule: an account whose event follows the post in everything is updated without a warning, and a save that changes nothing about the event marks nothing.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_an_event_that_follows_the_post_needs_no_warning(): void {
		$post = $this->event( array( array( self::START, self::START + 7200 ) ) );
		$id   = $this->sent( $post );

		wp_set_current_user( $this->user );
		wp_update_post( array( 'ID' => $post ) );
		$this->assertSame( 0, RecentChange::at( $post ), 'A save that changed nothing leaves no mark.' );

		wp_update_post(
			array(
				'ID'         => $post,
				'post_title' => 'Spring ride, new start',
			)
		);
		$this->assertGreaterThan( 1, RecentChange::at( $post ) );
		$summary = $this->summary( $id );
		$this->assertSame( array(), $summary['wording'] );
		$this->assertTrue( $summary['out_of_date'] );
		$this->assertSame( 0, $summary['review'] );

		do_action( 'socdis_job_events', $post, $this->user );
		do_action( 'socdis_job_edit', $id, $this->user );
		$this->assertSame( 'Spring ride, new start', self::last_call()['name'] ?? '', 'The event took the new title by itself.' );
	}

	/**
	 * Rule: a change of the post's own words is told to an account that words all of it itself, although nothing on the platform has to change; the warning ends with the mark, and an event nobody sent yet gets none.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_a_change_the_platform_cannot_show_is_still_told(): void {
		$post  = $this->event( array( array( self::START, self::START + 7200 ) ) );
		$id    = $this->share( $post );
		$draft = $this->share( $this->event( array( array( self::START, self::START + 7200 ) ) ) );
		$own   = array(
			'text'  => 'Club ride',
			'event' => array( 'description' => 'Bring lights.' ),
		);
		$this->save( $id, $own );
		$this->save( $draft, $own );
		$this->assertSame( State::Sent, $this->send( $id )->state );

		wp_set_current_user( $this->user );
		wp_update_post(
			array(
				'ID'           => $post,
				'post_title'   => 'Spring ride, now with a café stop',
				'post_content' => 'Seventy easy kilometres.',
			)
		);

		$summary = $this->summary( $id );
		$this->assertSame( array( 'name', 'description' ), $summary['wording'] );
		$this->assertFalse( $summary['out_of_date'], 'The platform shows the account\'s own words, which did not change.' );
		$this->assertSame( RecentChange::at( $post ), $summary['review'] );
		$this->assertGreaterThan( 1, $summary['review'] );

		do_action( 'socdis_job_events', $post, $this->user );
		$this->assertSame( State::Sent, $this->target( $id )->state, 'Nothing is sent where nothing changed.' );

		delete_transient( 'socdis_event_changed_' . $post );
		$this->assertSame( 0, $this->summary( $id )['review'], 'The warning belongs to the save and ends with its mark.' );

		$this->assertSame( array( 'name', 'description' ), $this->summary( $draft )['wording'] );
		$this->assertSame( 0, $this->summary( $draft )['review'], 'A draft is not on the platform, so nothing there can be stale.' );
	}

	/**
	 * Rule: someone who may not manage the account still saves the event; the platform stays behind, and the account's own wording is reported for a warning by that alone.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_a_platform_left_behind_keeps_the_warning_due(): void {
		$post = $this->event( array( array( self::START, self::START + 7200 ) ) );
		$id   = $this->share( $post );
		$this->save( $id, array( 'text' => 'Club ride' ) );
		$this->assertSame( State::Sent, $this->send( $id )->state );

		FakeEventSource::$dates[ $post ] = array( array( self::START + 3600, self::START + 9000 ) );
		$other                           = self::factory()->user->create( array( 'role' => 'editor' ) );
		do_action( 'socdis_job_events', $post, $other );

		$summary = $this->summary( $id );
		$this->assertTrue( $summary['out_of_date'] );
		$this->assertSame( array( 'name' ), $summary['wording'] );
		$this->assertSame( 1, $summary['review'], 'No save was marked, so the platform\'s state alone asks for the warning.' );
	}

	/**
	 * Rule: on an account that also posts messages, the wording that counts is that of what goes out: the message's own text when only a message does, and the text beside the event when both do.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_wording_is_told_by_what_the_account_makes(): void {
		$account = Plugin::instance()->accounts()->connect( FakeDualAdapter::SLUG, 'channel-1', 'Fake channel', 'Fake channel', new Secret( '{}' ), null, 1 );
		$this->grant( $account, 'user', (string) $this->user, 'create', 'send', 'manage', 'delete' );
		$post = $this->event( array( array( self::START, self::START + 7200 ) ) );
		$id   = $this->share( $post, $account );

		$this->assertSame( array(), $this->summary( $id )['wording'] );

		$this->save( $id, array( 'text' => 'Club ride' ) );
		$this->assertSame( array( 'name' ), $this->summary( $id )['wording'], 'The text is the event\'s name.' );

		$this->save(
			$id,
			array(
				'text'  => 'Club ride',
				'event' => array( 'as' => 'message' ),
			)
		);
		$this->assertSame( array( 'message' ), $this->summary( $id )['wording'], 'Posted as a message, the text is the message.' );

		$this->save(
			$id,
			array(
				'event' => array(
					'as'           => 'both',
					'description'  => 'Bring lights.',
					'announcement' => 'Join us on Saturday!',
				),
			)
		);
		$this->assertSame( array( 'description', 'message' ), $this->summary( $id )['wording'] );

		$this->save(
			$id,
			array(
				'embed' => array( 'title' => 'Saturday ride' ),
				'event' => array( 'as' => 'both' ),
			)
		);
		$this->assertSame( array( 'message' ), $this->summary( $id )['wording'], 'An embed with a title of its own is wording of the message.' );

		$this->save( $id, array( 'event' => array( 'as' => 'both' ) ) );
		$this->assertSame( array(), $this->summary( $id )['wording'] );
	}
}
