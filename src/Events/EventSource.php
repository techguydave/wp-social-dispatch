<?php
/**
 * The contract for reading events from an events plugin.
 *
 * @package SocialDispatch
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Events;

/**
 * Reads the events of one WordPress events plugin.
 *
 * Social Dispatch has no event editor: an event is a post of an events
 * plugin, and a source tells the rest of the plugin when and where it is.
 * Add a source for another plugin with the `socdis_event_sources` filter.
 *
 * @since 2.0.0
 */
interface EventSource {

	/**
	 * The source's slug.
	 *
	 * @since 2.0.0
	 *
	 * @return string Lowercase letters, digits and underscores.
	 */
	public function slug(): string;

	/**
	 * The events plugin's name, for the screens.
	 *
	 * @since 2.0.0
	 *
	 * @return string The name.
	 */
	public function name(): string;

	/**
	 * The post types whose posts are this plugin's events.
	 *
	 * @since 2.0.0
	 *
	 * @return list<string> Post type names; only those registered on this site matter.
	 */
	public function post_types(): array;

	/**
	 * Reads one event.
	 *
	 * @since 2.0.0
	 *
	 * @param \WP_Post $post A post of one of the source's post types.
	 * @param int      $now  The current Unix time; dates of a series that started before it are left out.
	 * @return EventDetails|null The event; null when the post holds no usable event (no date yet, for example).
	 */
	public function read( \WP_Post $post, int $now ): ?EventDetails;
}
