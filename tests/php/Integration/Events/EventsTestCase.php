<?php
/**
 * Shared setup for tests of event sync.
 *
 * @package SocialDispatch\Tests
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Events;

use SocialDispatch\Adapters\Mock\MockAdapter;
use SocialDispatch\Crypto\Secret;
use SocialDispatch\Events\EventSync;
use SocialDispatch\Events\LastSave;
use SocialDispatch\Events\OccurrenceRepository;
use SocialDispatch\Events\OccurrenceRow;
use SocialDispatch\Events\Sources;
use SocialDispatch\Plugin;
use SocialDispatch\PostTypes\Records;
use SocialDispatch\Settings;
use SocialDispatch\Targets\Target;
use SocialDispatch\Tests\Integration\IntegrationTestCase;
use SocialDispatch\Workflow\State;
use SocialDispatch\Workflow\Transition;

/**
 * Gives each test a made-up events plugin, a made-up events platform, an account on it and a user who may do everything there.
 *
 * @since 2.0.0
 */
abstract class EventsTestCase extends IntegrationTestCase {

	/**
	 * A start far enough ahead that it never becomes the past: Friday 2100-01-01 10:00 UTC.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	protected const START = 4102480800;

	/**
	 * One week in seconds.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	protected const WEEK = 604800;

	/**
	 * The events account.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	protected int $account = 0;

	/**
	 * A user with every right on the account.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	protected int $user = 0;

	/**
	 * Registers the fakes and connects the account.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		register_post_type(
			FakeEventSource::TYPE,
			array(
				'public' => true,
				'label'  => 'Test events',
			)
		);
		add_filter( 'socdis_register_adapters', array( self::class, 'with_adapters' ) );
		add_filter( 'socdis_event_sources', array( self::class, 'with_source' ) );
		Plugin::instance()->registry()->flush();
		Sources::shared()->flush();
		FakeEventsAdapter::reset();
		FakeDualAdapter::reset();
		FakeEventSource::$dates  = array();
		FakeEventSource::$rules  = array();
		FakeEventSource::$places = array();
		delete_option( Settings::OPTION );
		// As an administrator would on the Settings screen: the events plugin's post type is ticked under "Content that can be shared".
		Settings::update( array( 'post_types' => array( 'post', FakeEventSource::TYPE ) ) );

		$this->account = Plugin::instance()->accounts()->connect( FakeEventsAdapter::SLUG, 'club-1', 'Fake club', 'Fake club', new Secret( '{}' ), null, 1 );
		$this->user    = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->grant( $this->account, 'user', (string) $this->user, 'create', 'send', 'manage', 'delete' );
	}

	/**
	 * Takes the fakes away again.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_filter( 'socdis_register_adapters', array( self::class, 'with_adapters' ) );
		remove_filter( 'socdis_event_sources', array( self::class, 'with_source' ) );
		Plugin::instance()->registry()->flush();
		Sources::shared()->flush();
		unregister_post_type( FakeEventSource::TYPE );
		delete_option( Settings::OPTION );
		parent::tear_down();
	}

	/**
	 * Adds the fake events platform and the mock platform.
	 *
	 * @since 2.0.0
	 *
	 * @param array<string, mixed> $adapters Adapter factories by slug.
	 * @return array<string, mixed> With the two test platforms.
	 */
	public static function with_adapters( array $adapters ): array {
		$adapters[ FakeEventsAdapter::SLUG ] = FakeEventsAdapter::class;
		$adapters[ FakeDualAdapter::SLUG ]   = FakeDualAdapter::class;
		$adapters[ MockAdapter::SLUG ]       = MockAdapter::class;
		return $adapters;
	}

	/**
	 * Adds the fake events plugin.
	 *
	 * @since 2.0.0
	 *
	 * @param array<int, mixed> $sources The sources.
	 * @return array<int, mixed> With the fake one.
	 */
	public static function with_source( array $sources ): array {
		$sources[] = new FakeEventSource();
		return $sources;
	}

	/**
	 * Creates a published event post.
	 *
	 * @since 2.0.0
	 *
	 * @param list<array{0: int, 1: int}> $dates   Start and end of each date.
	 * @param array<string, mixed>|null   $rule    The rule of a series; null for a single event.
	 * @param string                      $content The event's description.
	 * @return int The post ID.
	 */
	protected function event( array $dates, ?array $rule = null, string $content = 'Sixty easy kilometres.' ): int {
		$post                            = self::factory()->post->create(
			array(
				'post_type'    => FakeEventSource::TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Spring ride',
				'post_content' => $content,
				// The factory would write an excerpt of its own, which would stand in for the description.
				'post_excerpt' => '',
				'post_author'  => $this->user,
			)
		);
		FakeEventSource::$dates[ $post ] = $dates;
		if ( null !== $rule ) {
			FakeEventSource::$rules[ $post ] = $rule;
		}
		return $post;
	}

	/**
	 * Weekly dates of two hours each, from START.
	 *
	 * @since 2.0.0
	 *
	 * @param int $count How many.
	 * @return list<array{0: int, 1: int}> Start and end of each.
	 */
	protected static function weekly( int $count ): array {
		$dates = array();
		for ( $week = 0; $week < $count; $week++ ) {
			$dates[] = array( self::START + $week * self::WEEK, self::START + $week * self::WEEK + 7200 );
		}
		return $dates;
	}

	/**
	 * Shares an event to an account through the REST API, as the edit screen does.
	 *
	 * @since 2.0.0
	 *
	 * @param int      $post    The event post.
	 * @param int|null $account The account; null for the events account.
	 * @return int The target ID.
	 */
	protected function share( int $post, ?int $account = null ): int {
		$account  = $account ?? $this->account;
		$response = $this->rest( $this->user, 'POST', '/items/' . $post . '/targets', array( 'account_id' => $account ) );
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		foreach ( Plugin::instance()->targets()->for_item( Records::record_for( $post ) ) as $target ) {
			if ( $target->account_id === $account ) {
				return $target->id;
			}
		}
		$this->fail( 'The target was not created.' );
	}

	/**
	 * Sends a target now and runs its job.
	 *
	 * @since 2.0.0
	 *
	 * @param int $target_id The target.
	 * @return Target The target after the job.
	 */
	protected function send( int $target_id ): Target {
		$this->assertTrue( Plugin::instance()->workflow()->apply( $target_id, Transition::Send, $this->user )->is_ok() );
		Plugin::instance()->send_job()->send( $target_id );
		return $this->target( $target_id );
	}

	/**
	 * Shares an event and sends it.
	 *
	 * @since 2.0.0
	 *
	 * @param int $post The event post.
	 * @return int The target ID, sent.
	 */
	protected function sent( int $post ): int {
		$id     = $this->share( $post );
		$target = $this->send( $id );
		$this->assertSame( State::Sent, $target->state, (string) $target->last_error );
		return $id;
	}

	/**
	 * Runs the check of a saved event as the queue does a moment after a user saved it.
	 *
	 * A check acts only for whoever saved the event last (since 2.0.1), so
	 * the save is written down first, as `EventWatcher::saved()` does. A test
	 * that is about two people saving in turn saves the post itself and runs
	 * the jobs by their hook.
	 *
	 * @since 2.0.1
	 *
	 * @param int $post The event post.
	 * @param int $user The user who saved it; 0 for nobody in particular.
	 * @return void
	 */
	protected function check( int $post, int $user ): void {
		LastSave::note( Records::record_for( $post ), $user, time() );
		do_action( 'socdis_job_events', $post, $user );
	}

	/**
	 * Reads a target.
	 *
	 * @since 2.0.0
	 *
	 * @param int $id The target ID.
	 * @return Target The target.
	 */
	protected function target( int $id ): Target {
		$target = Plugin::instance()->targets()->find( $id );
		$this->assertNotNull( $target );
		return $target;
	}

	/**
	 * Reads a target's dates as "key: status remote_id".
	 *
	 * @since 2.0.0
	 *
	 * @param int $target_id The target.
	 * @return list<string> One line per date, earliest first.
	 */
	protected static function dates( int $target_id ): array {
		return array_values(
			array_map(
				static fn ( OccurrenceRow $row ): string => $row->key . ': ' . $row->status . ' ' . $row->remote_id,
				( new OccurrenceRepository() )->for_target( $target_id )
			)
		);
	}

	/**
	 * Builds the sync with a clock the test sets; everything else is the plugin's own.
	 *
	 * @since 2.0.0
	 *
	 * @param FixedClock $clock The clock.
	 * @return EventSync The sync.
	 */
	protected static function sync( FixedClock $clock ): EventSync {
		$plugin = Plugin::instance();
		return new EventSync( new OccurrenceRepository(), $plugin->event_content(), $plugin->effective(), $plugin->content_builder(), $plugin->targets(), $plugin->accounts(), $plugin->registry(), $plugin->authorizer(), $plugin->audit(), $clock );
	}

	/**
	 * Takes a right away from the user.
	 *
	 * @since 2.0.0
	 *
	 * @param string $action The action's name.
	 * @return void
	 */
	protected function revoke( string $action ): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertTrue( Plugin::instance()->grant_service()->revoke( $admin, $this->account, 'user', (string) $this->user, $action ) );
	}
}
