<?php
/**
 * A made-up events plugin and a made-up events platform for the end-to-end environment.
 *
 * Mapped into wp-content/mu-plugins by .wp-env.test.json. Real events come
 * from Events Manager or The Events Calendar and go to a Discord server or a
 * Ride with GPS club; neither an events plugin nor a platform is available to
 * the browser tests, so this file stands in for both: two post types whose
 * posts are events at fixed dates (one edited in the block editor, one on the
 * classic edit screen, as most events plugins' are), and the scripted
 * platform the PHP tests use (docs/ARCHITECTURE.md, section 13). It also
 * lets an administrator run the due jobs on request, so a browser test can
 * have an event live without waiting for the site's own queue runner. It is
 * not part of the release ZIP.
 *
 * @package SocialDispatch\Tests
 * @since   2.0.0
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
		// Events plugins mostly keep the classic edit screen; this type does too, so the box and its dialog can be tested.
		register_post_type(
			'socdis_e2e_classic',
			array(
				'public'       => true,
				'label'        => 'E2E classic events',
				'show_in_rest' => true,
				'supports'     => array( 'title', 'editor', 'excerpt', 'author' ),
			)
		);
	}
);

add_filter(
	'use_block_editor_for_post_type',
	static function ( $block_editor, $type ) {
		return 'socdis_e2e_classic' === $type ? false : $block_editor;
	},
	10,
	2
);

add_filter(
	'socdis_register_adapters',
	static function ( $adapters ) {
		// The plugin is installed without its development autoloader here, so the test platforms are loaded by path, from wherever the plugin's folder is: one that makes events only, and one that also posts messages (since 2.0.0).
		foreach ( array( 'FakeEventsAdapter', 'FakeDualAdapter' ) as $name ) {
			$file  = defined( 'SOCDIS_PLUGIN_DIR' ) ? SOCDIS_PLUGIN_DIR . 'tests/php/Integration/Events/' . $name . '.php' : '';
			$class = '\\SocialDispatch\\Tests\\Integration\\Events\\' . $name;
			if ( '' === $file || ! is_readable( $file ) || ! is_array( $adapters ) ) {
				continue;
			}
			require_once $file;
			if ( class_exists( $class ) && defined( $class . '::SLUG' ) ) {
				$adapters[ constant( $class . '::SLUG' ) ] = $class;
			}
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
			 * @since 2.0.0
			 * @var int
			 */
			private const START = 4102480800;

			/**
			 * {@inheritDoc}
			 *
			 * @since 2.0.0
			 */
			public function slug(): string {
				return 'e2e_events';
			}

			/**
			 * {@inheritDoc}
			 *
			 * @since 2.0.0
			 */
			public function name(): string {
				return 'E2E Events Plugin';
			}

			/**
			 * {@inheritDoc}
			 *
			 * @since 2.0.0
			 */
			public function post_types(): array {
				return array( 'socdis_e2e_event', 'socdis_e2e_classic' );
			}

			/**
			 * Reads an event: one date of two hours, or six weekly dates when the title says "weekly".
			 *
			 * @since 2.0.0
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

add_action(
	'rest_api_init',
	static function (): void {
		register_rest_route(
			'socdis-e2e/v1',
			'/queue',
			array(
				'methods'             => 'POST',
				'permission_callback' => static function (): bool {
					return current_user_can( 'manage_options' );
				},
				'callback'            => static function (): array {
					// The same run the site's own queue runner makes, only now.
					return array( 'ran' => class_exists( '\ActionScheduler' ) ? \ActionScheduler::runner()->run() : 0 );
				},
			)
		);
		register_rest_route(
			'socdis-e2e/v1',
			'/editor-saves',
			array(
				'methods'             => 'POST',
				'permission_callback' => static function (): bool {
					return current_user_can( 'manage_options' );
				},
				'args'                => array(
					'post'  => array(
						'type'     => 'integer',
						'required' => true,
					),
					'title' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
				'callback'            => static function ( \WP_REST_Request $request ): array {
					// An editor holds no right on any account, so their change to a live event has to wait for approval.
					$editor = username_exists( 'socdis_e2e_editor' );
					if ( ! $editor ) {
						$editor = wp_insert_user(
							array(
								'user_login'   => 'socdis_e2e_editor',
								'user_pass'    => wp_generate_password( 32 ),
								'role'         => 'editor',
								'display_name' => 'Erin Editor',
							)
						);
					}
					$post  = absint( $request['post'] );
					$admin = get_current_user_id();
					wp_set_current_user( absint( $editor ) );
					wp_update_post(
						array(
							'ID'         => $post,
							'post_title' => sanitize_text_field( $request['title'] ),
						)
					);
					// The job the save queued, run now and for that editor, as the queue would 20 seconds later.
					do_action( 'socdis_job_events', $post, absint( $editor ) );
					wp_set_current_user( $admin );
					return array( 'editor' => absint( $editor ) );
				},
			)
		);
	}
);
