<?php
/**
 * The event sources known to the plugin.
 *
 * @package SocialDispatch
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Events;

/**
 * Finds the events plugin a post belongs to and reads its event.
 *
 * @since 2.0.0
 */
final class Sources {

	/**
	 * The sources, once resolved.
	 *
	 * @since 2.0.0
	 * @var array<string, EventSource>|null
	 */
	private ?array $sources = null;

	/**
	 * The registry every part of the plugin shares.
	 *
	 * @since 2.0.0
	 * @var Sources|null
	 */
	private static ?Sources $shared = null;

	/**
	 * The shared registry, with the sources that ship with the plugin.
	 *
	 * @since 2.0.0
	 *
	 * @return Sources The registry.
	 */
	public static function shared(): Sources {
		if ( null === self::$shared ) {
			self::$shared = new self( array( new EventsManagerSource(), new EventsCalendarSource(), new DiviEventsSource() ) );
		}
		return self::$shared;
	}

	/**
	 * Forgets the list of sources, so the next read asks the `socdis_event_sources` filter again.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function flush(): void {
		$this->sources = null;
	}

	/**
	 * Builds the registry.
	 *
	 * @since 2.0.0
	 *
	 * @param array<int, EventSource> $core The sources that ship with the plugin.
	 */
	public function __construct( private readonly array $core ) {
	}

	/**
	 * Every source, by slug.
	 *
	 * @since 2.0.0
	 *
	 * @return array<string, EventSource> The sources.
	 */
	public function all(): array {
		if ( null !== $this->sources ) {
			return $this->sources;
		}
		/**
		 * Filters the events plugins Social Dispatch reads events from.
		 *
		 * Add an object implementing `SocialDispatch\Events\EventSource` to
		 * share the events of another events plugin. Anything else in the
		 * list is ignored.
		 *
		 * @since 2.0.0
		 *
		 * @param array<int, EventSource> $sources The sources: Events Manager, The Events Calendar and Divi Events Extended.
		 */
		$listed        = apply_filters( 'socdis_event_sources', $this->core );
		$this->sources = array();
		foreach ( is_array( $listed ) ? $listed : $this->core as $source ) {
			if ( $source instanceof EventSource && 1 === preg_match( '/\A[a-z][a-z0-9_]{0,31}\z/', $source->slug() ) ) {
				$this->sources[ $source->slug() ] = $source;
			}
		}
		return $this->sources;
	}

	/**
	 * The event post types registered on this site, with the name of the plugin each belongs to.
	 *
	 * @since 2.0.0
	 *
	 * @return array<string, string> Plugin names, by post type.
	 */
	public function post_types(): array {
		$types = array();
		foreach ( $this->all() as $source ) {
			foreach ( $source->post_types() as $type ) {
				if ( is_string( $type ) && post_type_exists( $type ) && ! isset( $types[ $type ] ) ) {
					$types[ $type ] = $source->name();
				}
			}
		}
		return $types;
	}

	/**
	 * Tells whether a post is an event of a known events plugin.
	 *
	 * @since 2.0.0
	 *
	 * @param int $post_id The post.
	 * @return bool True when one of the sources reads its post type.
	 */
	public function is_event( int $post_id ): bool {
		return null !== $this->source_of( $post_id );
	}

	/**
	 * Reads the event a post holds.
	 *
	 * @since 2.0.0
	 *
	 * @param int      $post_id The post.
	 * @param int|null $now     The current Unix time; null for the system clock.
	 * @return EventDetails|null The event; null when the post is not an event or has no date yet.
	 */
	public function read( int $post_id, ?int $now = null ): ?EventDetails {
		$source = $this->source_of( $post_id );
		$post   = null === $source ? null : get_post( $post_id );
		if ( null === $source || ! $post instanceof \WP_Post ) {
			return null;
		}
		return $source->read( $post, $now ?? time() );
	}

	/**
	 * Finds the source that reads a post.
	 *
	 * @since 2.0.0
	 *
	 * @param int $post_id The post.
	 * @return EventSource|null The source, or null when the post is not an event.
	 */
	private function source_of( int $post_id ): ?EventSource {
		$type = $post_id > 0 ? get_post_type( $post_id ) : false;
		if ( ! is_string( $type ) ) {
			return null;
		}
		foreach ( $this->all() as $source ) {
			if ( in_array( $type, $source->post_types(), true ) ) {
				return $source;
			}
		}
		return null;
	}
}
