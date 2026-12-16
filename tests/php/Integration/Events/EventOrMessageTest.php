<?php
/**
 * Tests for an event shared to an account that posts messages and makes events.
 *
 * @package SocialDispatch\Tests
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Events;

use SocialDispatch\Adapters\Data;
use SocialDispatch\Crypto\Secret;
use SocialDispatch\Plugin;
use SocialDispatch\Workflow\State;
use SocialDispatch\Workflow\Transition;

/**
 * Protects docs/ARCHITECTURE.md, section 13, "One account that does both": on a platform such as Discord an event becomes a server event unless its author chooses a message, or both, and what is live stays what it is.
 *
 * @since 2.0.0
 * @covers \SocialDispatch\Events\EventContent
 * @covers \SocialDispatch\Events\EventSync
 * @covers \SocialDispatch\Adapters\Capabilities
 * @covers \SocialDispatch\Adapters\ContentBuilder
 * @covers \SocialDispatch\Rest\ItemsController
 * @covers \SocialDispatch\Rest\TargetsController
 * @covers \SocialDispatch\Rest\TargetPresenter
 * @covers \SocialDispatch\Targets\OverrideInput
 * @covers \SocialDispatch\Queue\SendJob
 * @covers \SocialDispatch\Queue\SyncJob
 */
final class EventOrMessageTest extends EventsTestCase {

	/**
	 * Connects an account of the platform that does both, which the user may use.
	 *
	 * @since 2.0.0
	 *
	 * @return int The account ID.
	 */
	private function dual(): int {
		$account = Plugin::instance()->accounts()->connect( FakeDualAdapter::SLUG, 'channel-1', 'Fake channel', 'Fake channel', new Secret( '{}' ), null, 1 );
		$this->grant( $account, 'user', (string) $this->user, 'create', 'send', 'manage', 'delete' );
		return $account;
	}

	/**
	 * The calls the platform received so far.
	 *
	 * @since 2.0.0
	 *
	 * @return list<string> Each as the call, then "event" or "message", then the platform's ID.
	 */
	private static function calls(): array {
		return array_values( FakeDualAdapter::$calls );
	}

	/**
	 * What the API says about a target's event.
	 *
	 * @since 2.0.0
	 *
	 * @param int $target_id The target.
	 * @return array<mixed>|null The summary; null when the target could not make an event.
	 */
	private function summary( int $target_id ): ?array {
		$event = self::body( $this->rest( $this->user, 'GET', '/targets/' . $target_id ) )['event'] ?? null;
		return is_array( $event ) ? $event : null;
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
	 * Rule: an event shared to an account that does both is made as an event, changed as an event, and removed through the call for events, never the one for messages.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_an_event_is_made_changed_and_removed_as_an_event(): void {
		$id = $this->share( $this->event( array( array( self::START, self::START + 7200 ) ) ), $this->dual() );

		$summary = $this->summary( $id );
		$this->assertNotNull( $summary );
		$this->assertTrue( $summary['choice'], 'The account also posts messages, so the screen offers the choice.' );
		$this->assertSame( 'event', $summary['as'] );
		$this->assertSame( '', $summary['message_url'] );
		$this->assertArrayHasKey( 'event', Plugin::instance()->effective()->resolve( $this->target( $id ) ) );

		$this->assertSame( State::Sent, $this->send( $id )->state );
		$this->assertSame( array( 'publish event ev-1' ), self::calls() );
		$this->assertSame( array( 'single: live ev-1' ), self::dates( $id ) );

		$this->save( $id, array( 'text' => 'Sunday ride' ) );
		do_action( 'socdis_job_edit', $id, $this->user );
		$this->assertSame( 200, $this->rest( $this->user, 'POST', '/targets/' . $id . '/delete' )->get_status() );
		do_action( 'socdis_job_delete', $id, $this->user );
		$this->assertSame( array( 'publish event ev-1', 'edit event ev-1', 'delete event ev-1' ), self::calls() );
	}

	/**
	 * Rule: when its author chooses a message, the same event goes out as an ordinary post: no event part in what is approved (so the hash changes with the choice), no dates kept, and it is changed and deleted as a message. The screen is still told what the event would be, so the choice can be undone before sending.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_an_author_can_post_the_event_as_a_message_instead(): void {
		$id      = $this->share( $this->event( array( array( self::START, self::START + 7200 ) ) ), $this->dual() );
		$content = Plugin::instance()->effective();
		$before  = $content->hash( $this->target( $id ) );

		$this->save(
			$id,
			array(
				'event' => array(
					'as'          => 'message',
					'description' => 'Bring lights.',
				),
			)
		);
		$this->assertSame(
			array(
				'as'          => 'message',
				'description' => 'Bring lights.',
			),
			$this->target( $id )->override['event'] ?? null
		);
		$this->assertArrayNotHasKey( 'event', $content->resolve( $this->target( $id ) ) );
		$this->assertNotSame( $before, $content->hash( $this->target( $id ) ), 'An event and a message are not the same thing to approve.' );
		$summary = $this->summary( $id );
		$this->assertNotNull( $summary );
		$this->assertTrue( $summary['choice'] );
		$this->assertSame( 'message', $summary['as'] );
		$this->assertSame( 'planned', Data::str( $summary, 'dates', '0', 'status' ) );

		$this->assertSame( State::Sent, $this->send( $id )->state );
		$this->assertSame( array( 'publish message msg-1' ), self::calls() );
		$this->assertSame( array(), self::dates( $id ), 'A message has no dates on the platform.' );

		$this->save( $id, array( 'text' => 'Spring ride this Sunday' ) );
		do_action( 'socdis_job_edit', $id, $this->user );
		$this->assertSame( 200, $this->rest( $this->user, 'POST', '/targets/' . $id . '/delete' )->get_status() );
		do_action( 'socdis_job_delete', $id, $this->user );
		$this->assertSame( array( 'publish message msg-1', 'edit message msg-1', 'delete message msg-1' ), self::calls() );
	}

	/**
	 * Rule: only the two known choices are stored. Anything else typed into `as` is dropped, and the event stays an event.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_only_a_known_choice_is_stored(): void {
		$id = $this->share( $this->event( array( array( self::START, self::START + 7200 ) ) ), $this->dual() );
		foreach ( array( 'event', 'neither', 1, true, array( 'both' ) ) as $index => $typed ) {
			$this->save(
				$id,
				array(
					// A save that changes nothing is refused, so each one changes the name.
					'text'  => 'Ride ' . $index,
					'event' => array( 'as' => $typed ),
				)
			);
			$this->assertArrayNotHasKey( 'event', $this->target( $id )->override ?? array() );
		}
		$this->assertArrayHasKey( 'event', Plugin::instance()->effective()->resolve( $this->target( $id ) ) );
	}

	/**
	 * Rule: what is live stays what it is. A live edit can turn neither an event into a message, nor a message into an event, nor add or drop the message beside an event, whatever the request carries.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_the_choice_is_fixed_once_live(): void {
		$dual  = $this->dual();
		$event = $this->share( $this->event( array( array( self::START, self::START + 7200 ) ) ), $dual );
		$this->send( $event );
		$this->save(
			$event,
			array(
				'event' => array(
					'as'          => 'both',
					'description' => 'New words.',
				),
			)
		);
		$this->assertSame( array( 'description' => 'New words.' ), $this->target( $event )->override['event'] ?? null );
		do_action( 'socdis_job_edit', $event, $this->user );

		$message = $this->share( $this->event( array( array( self::START, self::START + 7200 ) ) ), $dual );
		$this->save( $message, array( 'event' => array( 'as' => 'message' ) ) );
		$this->send( $message );
		$this->save( $message, array( 'text' => 'Changed' ) );
		$this->assertSame( array( 'as' => 'message' ), $this->target( $message )->override['event'] ?? null, 'A request that leaves the choice out keeps it.' );
		do_action( 'socdis_job_edit', $message, $this->user );

		$both = $this->share( $this->event( array( array( self::START, self::START + 7200 ) ) ), $dual );
		$this->save( $both, array( 'event' => array( 'as' => 'both' ) ) );
		$this->send( $both );
		$this->save(
			$both,
			array(
				'text'  => 'Changed too',
				'event' => array( 'as' => 'message' ),
			)
		);
		$this->assertSame( array( 'as' => 'both' ), $this->target( $both )->override['event'] ?? null );

		$this->assertSame(
			array( 'publish event ev-1', 'edit event ev-1', 'publish message msg-2', 'edit message msg-2', 'publish event ev-3', 'publish message msg-4' ),
			self::calls()
		);
	}

	/**
	 * Rule: when its author chooses both, the event is made first and then one message is posted beside it, with the event's name as its text unless it has a text of its own. Both are part of what is approved; both are changed by an edit and removed by a delete, each through its own call. A retry posts no second message.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_an_author_can_have_an_event_and_a_message(): void {
		$id      = $this->share( $this->event( array( array( self::START, self::START + 7200 ) ) ), $this->dual() );
		$content = Plugin::instance()->effective();
		$alone   = $content->hash( $this->target( $id ) );

		$this->save( $id, array( 'event' => array( 'as' => 'both' ) ) );
		$plain = $content->hash( $this->target( $id ) );
		$this->assertNotSame( $alone, $plain, 'A message beside the event is part of what is approved.' );
		$this->assertSame( array(), $content->resolve( $this->target( $id ) )['event']['message'] ?? null );
		$this->save(
			$id,
			array(
				'embed' => array( 'title' => 'A card' ),
				'event' => array(
					'as'           => 'both',
					'announcement' => "Join us on <b>Sunday</b>!\n<script>x()</script>",
				),
			)
		);
		$this->assertSame( array( 'text' => 'Join us on Sunday!' ), $content->resolve( $this->target( $id ) )['event']['message'] ?? null );
		$this->assertNotSame( $plain, $content->hash( $this->target( $id ) ) );
		$summary = $this->summary( $id );
		$this->assertNotNull( $summary );
		$this->assertSame( 'both', $summary['as'] );
		$this->assertSame( '', $summary['message_url'] );

		$this->assertSame( State::Sent, $this->send( $id )->state );
		$this->assertSame( array( 'publish event ev-1', 'publish message msg-2' ), self::calls() );
		$this->assertSame( array( 'Join us on Sunday!' ), FakeDualAdapter::$texts );
		$this->assertSame( array( 'A card' ), FakeDualAdapter::$embeds, 'The message carries the embed; the event has none.' );
		$this->assertSame( array( 'single: live ev-1' ), self::dates( $id ), 'The message is not one of the event\'s dates.' );
		$this->assertSame( 'ev-1', $this->target( $id )->remote_id, 'The target points at the event.' );
		$summary = $this->summary( $id );
		$this->assertNotNull( $summary );
		$this->assertSame( 'https://dual.example/msg-2', $summary['message_url'] );

		$adapter    = Plugin::instance()->registry()->get( FakeDualAdapter::SLUG );
		$connection = Plugin::instance()->accounts()->connection( $this->target( $id )->account_id );
		$this->assertNotNull( $adapter );
		$this->assertNotNull( $connection );
		$built = Plugin::instance()->content_builder()->build( $this->target( $id ), $adapter->capabilities() );
		$this->assertTrue( Plugin::instance()->event_sync()->publish( $adapter, $this->target( $id ), $built, $connection )->is_done() );
		$this->assertCount( 2, self::calls(), 'Sending again makes nothing twice.' );

		$this->save(
			$id,
			array(
				'embed' => array( 'title' => 'A card' ),
				'event' => array( 'announcement' => 'Join us on Sunday at ten!' ),
			)
		);
		do_action( 'socdis_job_edit', $id, $this->user );
		$this->assertSame( array( 'edit event ev-1', 'edit message msg-2' ), array_slice( self::calls(), 2 ) );
		$this->assertSame( array( 'Join us on Sunday!', 'Join us on Sunday at ten!' ), FakeDualAdapter::$texts );

		$this->assertSame( 200, $this->rest( $this->user, 'POST', '/targets/' . $id . '/delete' )->get_status() );
		do_action( 'socdis_job_delete', $id, $this->user );
		$this->assertSame( array( 'delete event ev-1', 'delete message msg-2' ), array_slice( self::calls(), 4 ) );
		$this->assertSame( State::Deleted, $this->target( $id )->state );
	}

	/**
	 * Rule (since 2.0.1, threat 6): an embed goes out with a message, so what it takes from the event's post is approved where a message goes out, alone or beside the event. An event that goes out alone carries no embed, and keeps the hash it had.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_what_an_embed_takes_from_the_event_counts_where_a_message_goes_out(): void {
		$post    = $this->event( array( array( self::START, self::START + 7200 ) ) );
		$id      = $this->share( $post, $this->dual() );
		$content = Plugin::instance()->effective();
		// The address WordPress gives a post of this type by its name leads nowhere without pretty permalinks, as on the test site; the one by its number always does.
		$link  = home_url( '/?p=' . $post );
		$taken = array(
			'title'       => 'Spring ride',
			'description' => hash( 'sha256', 'Sixty easy kilometres.' ),
		);

		$this->save(
			$id,
			array(
				'link'  => $link,
				'embed' => array(),
			)
		);
		$alone = $content->resolve( $this->target( $id ) );
		$this->assertArrayHasKey( 'event', $alone );
		$this->assertArrayNotHasKey( 'embed_from', $alone, 'An event alone carries no embed.' );

		$this->save(
			$id,
			array(
				'link'  => $link,
				'embed' => array(),
				'event' => array( 'as' => 'both' ),
			)
		);
		$this->assertSame( $taken, $content->resolve( $this->target( $id ) )['embed_from'] ?? null, 'The message beside the event carries the embed.' );

		$this->save(
			$id,
			array(
				'link'  => $link,
				'embed' => array(),
				'event' => array( 'as' => 'message' ),
			)
		);
		$message = $content->resolve( $this->target( $id ) );
		$this->assertArrayNotHasKey( 'event', $message );
		$this->assertSame( $taken, $message['embed_from'] ?? null );
	}

	/**
	 * Rule: a repeating event with a message gets one message for the whole series: a date made later posts no other. And a message that goes out beside an event must pass as a message as well as the event passes as an event.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_a_series_gets_one_message_and_both_must_be_valid(): void {
		$post = $this->event( self::weekly( 2 ), array( 'freq' => 'weekly' ) );
		$id   = $this->share( $post, $this->dual() );
		$this->save(
			$id,
			array(
				'event' => array(
					'as'           => 'both',
					'announcement' => str_repeat( 'a', 501 ),
				),
			)
		);
		$refused = Plugin::instance()->workflow()->apply( $id, Transition::Send, $this->user );
		$this->assertFalse( $refused->is_ok() );
		$this->assertStringContainsString( 'The text is too long', (string) $refused->detail, 'The message is over the platform\'s limit for a message, though the event\'s name is fine.' );

		$this->save( $id, array( 'event' => array( 'as' => 'both' ) ) );
		$this->assertSame( State::Sent, $this->send( $id )->state );
		$this->assertSame( array( 'publish event ev-1', 'publish event ev-2', 'publish message msg-3' ), self::calls() );
		$this->assertSame( array( 'Spring ride' ), FakeDualAdapter::$texts, 'Without a text of its own the message says the event\'s name.' );

		FakeEventSource::$dates[ $post ] = self::weekly( 3 );
		$this->assertSame( 1, Plugin::instance()->event_sync()->top_up( $this->target( $id ) ) );
		$this->assertSame( array( 'publish event ev-4' ), array_slice( self::calls(), 3 ) );
	}

	/**
	 * Rule: the choice exists only where an account does both. On an account that makes events only, a stored choice means nothing; and an account that does both takes ordinary posts too, which an events-only account refuses.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_the_choice_exists_only_where_an_account_does_both(): void {
		$only = $this->share( $this->event( array( array( self::START, self::START + 7200 ) ) ) );
		$this->save( $only, array( 'event' => array( 'as' => 'message' ) ) );
		$this->assertArrayHasKey( 'event', Plugin::instance()->effective()->resolve( $this->target( $only ) ) );
		$summary = $this->summary( $only );
		$this->assertNotNull( $summary );
		$this->assertFalse( $summary['choice'] );
		$this->assertSame( 'event', $summary['as'] );
		$this->save( $only, array( 'event' => array( 'as' => 'both' ) ) );
		$this->assertArrayNotHasKey( 'message', Data::arr( Plugin::instance()->effective()->resolve( $this->target( $only ) )['event'] ?? null ), 'An account that makes events only posts no message beside one.' );

		$dual  = $this->dual();
		$plain = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_author' => $this->user,
			)
		);
		$this->assertContains( $dual, array_column( self::rows( self::body( $this->rest( $this->user, 'GET', '/items/' . $plain ) )['available_accounts'] ?? null ), 'id' ) );
		$this->assertSame( 400, $this->rest( $this->user, 'POST', '/items/' . $plain . '/targets', array( 'account_id' => $this->account ) )->get_status() );
		$post = $this->share( $plain, $dual );
		$this->assertNull( $this->summary( $post ), 'A post that is not an event has no event to choose.' );
		$this->assertSame( State::Sent, $this->send( $post )->state );
		$this->assertSame( array( 'publish message msg-1' ), self::calls() );
	}

	/**
	 * Rule: an event follows an event's limits and a message a message's, on the same account; and an event carries no embed, even where one was set before the choice.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_each_kind_follows_its_own_rules(): void {
		$id   = $this->share( $this->event( array( array( self::START, self::START + 7200 ) ) ), $this->dual() );
		$long = 'A name of more than forty characters, which an event cannot have';
		$this->save(
			$id,
			array(
				'text'  => $long,
				'embed' => array( 'title' => 'A card' ),
			)
		);

		$refused = Plugin::instance()->workflow()->apply( $id, Transition::Send, $this->user );
		$this->assertFalse( $refused->is_ok() );
		$this->assertStringContainsString( 'event name is too long', (string) $refused->detail );
		$adapter = Plugin::instance()->registry()->get( FakeDualAdapter::SLUG );
		$this->assertNotNull( $adapter );
		$built = Plugin::instance()->content_builder()->build( $this->target( $id ), $adapter->capabilities() );
		$this->assertNotNull( $built->event );
		$this->assertNull( $built->embed );

		$this->save(
			$id,
			array(
				'text'  => $long,
				'embed' => array( 'title' => 'A card' ),
				'event' => array( 'as' => 'message' ),
			)
		);
		$this->assertSame( State::Sent, $this->send( $id )->state );
		$this->assertSame( array( 'publish message msg-1' ), self::calls() );
		$this->assertSame( array( 'A card' ), FakeDualAdapter::$embeds );
	}
}
