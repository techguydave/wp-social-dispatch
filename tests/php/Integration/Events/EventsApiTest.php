<?php
/**
 * Tests for what the REST API, the watcher and the edit-screen box do with events.
 *
 * @package SocialDispatch\Tests
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Events;

use SocialDispatch\Admin\ShareBox;
use SocialDispatch\Adapters\Data;
use SocialDispatch\Adapters\Mock\MockAdapter;
use SocialDispatch\Crypto\Secret;
use SocialDispatch\Plugin;
use SocialDispatch\PostTypes\Records;
use SocialDispatch\Queue\ActionSchedulerQueue;
use SocialDispatch\Settings;
use SocialDispatch\Workflow\State;
use SocialDispatch\Workflow\Transition;

/**
 * Protects where an event part is added to a share, what a target may store about it, and how a saved event reaches the platform.
 *
 * @since 2.0.0
 * @covers \SocialDispatch\Rest\ItemsController
 * @covers \SocialDispatch\Rest\TargetPresenter
 * @covers \SocialDispatch\Rest\TargetsController
 * @covers \SocialDispatch\Rest\SettingsController
 * @covers \SocialDispatch\Targets\OverrideInput
 * @covers \SocialDispatch\Targets\EffectiveContent
 * @covers \SocialDispatch\Events\EventWatcher
 * @covers \SocialDispatch\Events\Sources
 * @covers \SocialDispatch\Admin\ShareBox
 * @covers \SocialDispatch\Settings
 */
final class EventsApiTest extends EventsTestCase {

	/**
	 * Connects a mock account (a platform that posts messages) the user may use.
	 *
	 * @since 2.0.0
	 *
	 * @return int The account ID.
	 */
	private function message_account(): int {
		$account = Plugin::instance()->accounts()->connect( MockAdapter::SLUG, 'mock-1', 'Mock page', 'Mock', new Secret( '{}' ), null, 1 );
		$this->grant( $account, 'user', (string) $this->user, 'create', 'send', 'manage', 'delete' );
		return $account;
	}

	/**
	 * The meta boxes WordPress holds for a post type.
	 *
	 * @since 2.0.0
	 *
	 * @param string $type The post type.
	 * @return array<mixed> The boxes, by place and priority; empty when there are none.
	 */
	private static function boxes( string $type ): array {
		global $wp_meta_boxes;
		return Data::arr( is_array( $wp_meta_boxes ) ? $wp_meta_boxes : array(), $type );
	}

	/**
	 * Rule: an events account is offered for an event only, and adding it to anything else is refused with a reason to someone who could have added it.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_an_events_account_takes_events_only(): void {
		$mock  = $this->message_account();
		$plain = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_author' => $this->user,
			)
		);
		$event = $this->event( array( array( self::START, self::START + 7200 ) ) );

		$item = self::body( $this->rest( $this->user, 'GET', '/items/' . $plain ) );
		$this->assertFalse( $item['is_event'] ?? null );
		$this->assertSame( array( $mock ), array_column( self::rows( $item['available_accounts'] ?? null ), 'id' ) );
		$refused = $this->rest( $this->user, 'POST', '/items/' . $plain . '/targets', array( 'account_id' => $this->account ) );
		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( 'socdis_events_only', self::body( $refused )['code'] ?? null );
		$this->assertSame( 0, Records::record_for( $plain ), 'Nothing was made for the refused share.' );

		// Someone without the right to add the account learns nothing about it: the uniform denial.
		$other = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->assertSame( 403, $this->rest( $other, 'POST', '/items/' . $plain . '/targets', array( 'account_id' => $this->account ) )->get_status() );

		$item = self::body( $this->rest( $this->user, 'GET', '/items/' . $event ) );
		$this->assertTrue( $item['is_event'] ?? null );
		$offered = array_column( self::rows( $item['available_accounts'] ?? null ), 'id' );
		sort( $offered );
		$this->assertSame( array( $this->account, $mock ), $offered, 'An event can also be announced as an ordinary post.' );
	}

	/**
	 * Rule: only a share to an events account gets an event part, so the same event announced as a post elsewhere keeps the content and hash it always had.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_only_events_accounts_get_an_event_part(): void {
		$event   = $this->event( array( array( self::START, self::START + 7200 ) ) );
		$as_post = $this->share( $event, $this->message_account() );
		$as_date = $this->share( $event );
		$content = Plugin::instance()->effective();

		$this->assertArrayNotHasKey( 'event', $content->resolve( $this->target( $as_post ) ) );
		$resolved = $content->resolve( $this->target( $as_date ) );
		$this->assertSame(
			array(
				'description' => 'Sixty easy kilometres.',
				'location'    => 'Town Hall',
				'lat'         => '53.350000',
				'lng'         => '-6.260000',
				'timezone'    => 'Europe/Dublin',
				'all_day'     => false,
				'routes'      => array(),
				'series'      => false,
				'when'        => array(
					'start' => self::START,
					'end'   => self::START + 7200,
				),
			),
			$resolved['event'] ?? null
		);

		$shown = self::body( $this->rest( $this->user, 'GET', '/items/' . $event ) );
		$by_id = array_column( self::rows( $shown['targets'] ?? null ), null, 'id' );
		$this->assertNull( $by_id[ $as_post ]['event'] ?? null );
		$summary = $by_id[ $as_date ]['event'] ?? null;
		$this->assertIsArray( $summary );
		$this->assertSame( 'Sixty easy kilometres.', $summary['description'] );
		$this->assertTrue( $summary['routes'] );
		$this->assertFalse( $summary['out_of_date'] );
		$this->assertSame( 'planned', Data::str( $summary, 'dates', '0', 'status' ), 'Nothing is on the platform before it is sent.' );
		$this->assertSame( '', Data::str( $summary, 'dates', '0', 'url' ) );
	}

	/**
	 * Rule: a target stores only a description and route numbers for its event; the description is sanitised as text, and an own description that is too long is refused rather than cut.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_a_target_stores_only_a_description_and_routes(): void {
		$event = $this->event( array( array( self::START, self::START + 7200 ) ), null, trim( str_repeat( 'A long sentence about the ride. ', 20 ) ) );
		$id    = $this->share( $event );

		$default = Plugin::instance()->effective()->resolve( $this->target( $id ) )['event']['description'] ?? '';
		$this->assertIsString( $default );
		$this->assertStringEndsWith( '…', $default, 'The event\'s own description is shortened to fit.' );
		$this->assertLessThanOrEqual( 200, mb_strlen( $default . "\n\n" . get_permalink( $event ) ) );

		$saved = $this->rest(
			$this->user,
			'POST',
			'/targets/' . $id,
			array(
				'override' => array(
					'event' => array(
						'description' => "Bring <b>lights</b>.\n<script>x()</script>",
						'routes'      => array( 'https://ridewithgps.com/routes/123', 456, 'x', 456 ),
						'start'       => 1,
						'location'    => 'Elsewhere',
					),
				),
			)
		);
		$this->assertSame( 200, $saved->get_status() );
		$this->assertSame(
			array(
				'routes'      => array( 123, 456 ),
				'description' => 'Bring lights.',
			),
			$this->target( $id )->override['event'] ?? null
		);
		$this->assertSame( 'Town Hall', Plugin::instance()->effective()->resolve( $this->target( $id ) )['event']['location'] ?? null, 'Where it happens always comes from the event.' );

		$this->rest( $this->user, 'POST', '/targets/' . $id, array( 'override' => array( 'event' => array( 'description' => str_repeat( 'd', 400 ) ) ) ) );
		$refused = Plugin::instance()->workflow()->apply( $id, Transition::Send, $this->user );
		$this->assertFalse( $refused->is_ok() );
		$this->assertStringContainsString( 'description, with its link, is too long', (string) $refused->detail );

		$this->rest( $this->user, 'POST', '/targets/' . $id, array( 'override' => array( 'event' => array() ) ) );
		$this->assertArrayNotHasKey( 'event', $this->target( $id )->override ?? array(), 'An empty event setting is not stored.' );
	}

	/**
	 * Rule: saving a shared event queues one check, which updates the platform when the person who saved may manage the account, and otherwise leaves the events as they are and out of date.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_saving_a_shared_event_brings_the_platform_up_to_date(): void {
		$unshared = $this->event( array( array( self::START, self::START + 7200 ) ) );
		$post     = $this->event( array( array( self::START, self::START + 7200 ) ) );
		$id       = $this->sent( $post );
		$args     = array( $post, $this->user );

		wp_set_current_user( $this->user );
		wp_update_post( array( 'ID' => $unshared ) );
		$this->assertFalse( as_has_scheduled_action( ActionSchedulerQueue::EVENTS, array( $unshared, $this->user ), ActionSchedulerQueue::GROUP ), 'An event nobody shared is not watched.' );

		FakeEventSource::$dates[ $post ] = array( array( self::START + 3600, self::START + 9000 ) );
		wp_update_post( array( 'ID' => $post ) );
		wp_update_post( array( 'ID' => $post ) );
		$this->assertCount(
			1,
			as_get_scheduled_actions(
				array(
					'hook'   => ActionSchedulerQueue::EVENTS,
					'args'   => $args,
					'status' => \ActionScheduler_Store::STATUS_PENDING,
				),
				'ids'
			),
			'Two saves in a row queue one check.'
		);

		// Someone who may not manage the account: the events stay as they are, marked out of date.
		$other = self::factory()->user->create( array( 'role' => 'editor' ) );
		do_action( 'socdis_job_events', $post, $other );
		$this->assertSame( State::Sent, $this->target( $id )->state );
		$this->assertTrue( Plugin::instance()->event_sync()->needs_update( $this->target( $id ) ) );
		$summary = self::body( $this->rest( $this->user, 'GET', '/targets/' . $id ) )['event'] ?? null;
		$this->assertIsArray( $summary );
		$this->assertTrue( $summary['out_of_date'] );

		do_action( 'socdis_job_events', $post, $this->user );
		$this->assertSame( State::SyncingEdit, $this->target( $id )->state );
		do_action( 'socdis_job_edit', $id, $this->user );
		$this->assertSame( array( 'ev-1@' . ( self::START + 3600 ) ), FakeEventsAdapter::seen( 'edit' ) );
		$this->assertFalse( Plugin::instance()->event_sync()->needs_update( $this->target( $id ) ) );
	}

	/**
	 * Rule: saving a series whose content did not change makes the dates that are new at once, without waiting for the daily run.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_saving_a_series_makes_its_new_dates(): void {
		$post = $this->event( self::weekly( 2 ), array( 'freq' => 'weekly' ) );
		$id   = $this->sent( $post );
		$this->assertCount( 2, FakeEventsAdapter::seen( 'publish' ) );

		FakeEventSource::$dates[ $post ] = self::weekly( 3 );
		do_action( 'socdis_job_events', $post, 0 );

		$this->assertSame( State::Sent, $this->target( $id )->state );
		$this->assertCount( 3, FakeEventsAdapter::seen( 'publish' ) );
		$this->assertSame( array(), FakeEventsAdapter::seen( 'edit' ) );
	}

	/**
	 * Rule: the post types of an events plugin can be ticked as shareable even when they are not public, the settings say which they are, and the number of dates kept is held between its limits.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_settings_offer_event_post_types_and_the_window(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		unregister_post_type( FakeEventSource::TYPE );
		register_post_type(
			FakeEventSource::TYPE,
			array(
				'public' => false,
				'label'  => 'Test events',
			)
		);

		$shown = self::body( $this->rest( $admin, 'GET', '/settings' ) );
		$this->assertContains( FakeEventSource::TYPE, array_column( self::rows( $shown['post_types'] ?? null ), 'name' ) );
		$this->assertEquals( (object) array( FakeEventSource::TYPE => 'Fake Events Plugin' ), $shown['event_types'] ?? null );
		$this->assertSame( 4, Data::int( $shown, 'settings', 'event_window' ) );
		$this->assertSame( array( 1, 12 ), array( Data::int( $shown, 'limits', 'event_window_min' ), Data::int( $shown, 'limits', 'event_window_max' ) ) );

		$saved = $this->rest( $admin, 'POST', '/settings', array( 'event_window' => 6 ) );
		$this->assertSame( 200, $saved->get_status() );
		$this->assertSame( 6, Settings::event_window() );
		$this->assertSame( 400, $this->rest( $admin, 'POST', '/settings', array( 'event_window' => 13 ) )->get_status() );
		$this->assertSame( 400, $this->rest( $admin, 'POST', '/settings', array( 'event_window' => 0 ) )->get_status() );
		$this->assertSame( 6, Settings::event_window() );
		update_option( Settings::OPTION, array( 'event_window' => 99 ) );
		$this->assertSame( 12, Settings::event_window(), 'A stored value out of range is held to the limit.' );
	}

	/**
	 * Rule: the classic edit screen of a shareable post type gets a box that links to the share screen, for people who may use the plugin and edit the post only.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_the_classic_edit_screen_gets_a_share_box(): void {
		$post = get_post( $this->event( array( array( self::START, self::START + 7200 ) ) ) );
		$this->assertInstanceOf( \WP_Post::class, $post );
		$box = new ShareBox( Plugin::instance()->shared_to() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$box->add( FakeEventSource::TYPE );
		$this->assertSame( array(), self::boxes( FakeEventSource::TYPE ), 'No box for someone who may not use the plugin.' );
		ob_start();
		$box->render( $post );
		$this->assertSame( '', ob_get_clean() );

		wp_set_current_user( $this->user );
		$box->add( 'attachment' );
		$this->assertSame( array(), self::boxes( 'attachment' ), 'No box on a post type that is not shareable.' );
		$box->add( FakeEventSource::TYPE );
		$this->assertNotSame( array(), Data::arr( self::boxes( FakeEventSource::TYPE ), 'side', 'default', 'socdis-share' ) );

		ob_start();
		$box->render( $post );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Share this event', $html );
		$this->assertStringContainsString( 'socdis_item=' . $post->ID, $html );
		$this->assertStringContainsString( 'id="' . ShareBox::ROOT_ID . '" data-item-id="' . $post->ID . '" data-event="1"', $html, 'The script finds the post and opens the share screen over the edit screen; the link is what is left without it.' );
	}

	/**
	 * Rule: the script that opens the share screen in a dialog is loaded on the classic edit screen of a saved, shareable post for someone who may use the plugin, and nowhere else.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_the_dialog_script_is_wanted_on_the_classic_edit_screen_only(): void {
		wp_set_current_user( $this->user );
		set_current_screen( FakeEventSource::TYPE );
		$this->assertTrue( ShareBox::wanted( 'post.php' ) );
		$this->assertFalse( ShareBox::wanted( 'post-new.php' ), 'A post that was never saved cannot be shared yet.' );
		$this->assertFalse( ShareBox::wanted( 'edit.php' ) );

		$screen = get_current_screen();
		$this->assertInstanceOf( \WP_Screen::class, $screen );
		$screen->is_block_editor( true );
		$this->assertFalse( ShareBox::wanted( 'post.php' ), 'The block editor has the sidebar.' );
		$screen->is_block_editor( false );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertFalse( ShareBox::wanted( 'post.php' ), 'Not for someone who may not use the plugin.' );

		wp_set_current_user( $this->user );
		set_current_screen( 'attachment' );
		$this->assertFalse( ShareBox::wanted( 'post.php' ), 'Not on a post type that is not shareable.' );
		set_current_screen( 'front' );
	}
}
