<?php
/**
 * A made-up events plugin and a made-up events platform for the end-to-end environment.
 *
 * Mapped into wp-content/mu-plugins by .wp-env.test.json. Real events come
 * from Events Manager or The Events Calendar and go to a Discord server or a
 * Ride with GPS club; neither an events plugin nor a platform is available to
 * the browser tests, so this file stands in for both: a post type whose posts
 * are events at fixed dates, and the scripted platform the PHP tests use
 * (docs/ARCHITECTURE.md, section 13). It is not part of the release ZIP.
 *
 * @package SocialDispatch\Tests
 * @since   1.6.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\E2E;

use SocialDispatch\Events\EventDetails;
use SocialDispatch\Events\EventSource;
use SocialDispatch\Events\Occurrence;

add_action(
	'init',
	static function (): void {
		register_post_type(
			'socdis_e2e_event',
			array(
				'public'       => true,
				'label'        => 'E2E events',
				'show_in_rest' => true,
				'supports'     => array( 'title', 'editor', 'excerpt', 'author' ),
			)
		);
	}
);

add_filter(
	'socdis_register_adapters',
	static function ( $adapters ) {
		// The plugin is installed without its development autoloader here, so the test platform is loaded by path, from wherever the plugin's folder is.
		$file = defined( 'SOCDIS_PLUGIN_DIR' ) ? SOCDIS_PLUGIN_DIR . 'tests/php/Integration/Events/FakeEventsAdapter.php' : '';
		if ( '' === $file || ! is_readable( $file ) ) {
			return $adapters;
		}
		require_once $file;
		if ( is_array( $adapters ) ) {
			$adapters[ \SocialDispatch\Tests\Integration\Events\FakeEventsAdapter::SLUG ] = \SocialDispatch\Tests\Integration\Events\FakeEventsAdapter::class;
		}
		return $adapters;
	}
);

add_filter(
	'socdis_event_sources',
	static function ( $sources ) {
		if ( ! is_array( $sources ) || ! interface_exists( EventSource::class ) ) {
			return $sources;
		}
		$sources[] = new class() implements EventSource {

			/**
			 * The first date of every event: Friday 2100-01-01 10:00 UTC, far enough ahead never to be the past.
			 *
			 * @since 1.6.0
			 * @var int
			 */
			private const START = 4102480800;

			/**
			 * {@inheritDoc}
			 *
			 * @since 1.6.0
			 */
			public function slug(): string {
				return 'e2e_events';
			}

			/**
			 * {@inheritDoc}
			 *
			 * @since 1.6.0
			 */
			public function name(): string {
				return 'E2E Events Plugin';
			}

			/**
			 * {@inheritDoc}
			 *
			 * @since 1.6.0
			 */
			public function post_types(): array {
				return array( 'socdis_e2e_event' );
			}

			/**
			 * Reads an event: one date of two hours, or six weekly dates when the title says "weekly".
			 *
			 * @since 1.6.0
			 *
			 * @param \WP_Post $post The event post.
			 * @param int      $now  The current Unix time.
			 * @return EventDetails The event.
			 */
			public function read( \WP_Post $post, int $now ): ?EventDetails {
				unset( $now );
				$zone   = new \DateTimeZone( 'Europe/Dublin' );
				$series = false !== stripos( $post->post_title, 'weekly' );
				$times  = array();
				for ( $week = 0; $week < ( $series ? 6 : 1 ); $week++ ) {
					$times[] = array( self::START + $week * WEEK_IN_SECONDS, self::START + $week * WEEK_IN_SECONDS + 2 * HOUR_IN_SECONDS );
				}
				return new EventDetails(
					'e2e_events',
					EventDetails::describe( $post ),
					$zone->getName(),
					false,
					'Town Hall, Main Street',
					53.3498,
					-6.2603,
					$series,
					$series ? array( 'freq' => 'weekly' ) : array(),
					$series ? Occurrence::series( $times, $zone ) : array( new Occurrence( Occurrence::SINGLE, $times[0][0], $times[0][1] ) )
				);
			}
		};
		return $sources;
	}
);
