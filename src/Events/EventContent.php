<?php
/**
 * The event part of a target's content.
 *
 * @package SocialDispatch
 * @since   1.6.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Events;

use SocialDispatch\Accounts\AccountRepository;
use SocialDispatch\Adapters\Capabilities;
use SocialDispatch\Adapters\Event;
use SocialDispatch\Adapters\Registry;
use SocialDispatch\Adapters\TextMeter;
use SocialDispatch\Database\Schema;
use SocialDispatch\PostTypes\Records;
use SocialDispatch\Targets\Target;

/**
 * Works out which event a target makes, and what of it is approved.
 *
 * A target has an event part only when both hold: its item is an event of an
 * events plugin, and its account is of a platform that makes events. A
 * Facebook post about the same event is an ordinary link post and is not
 * touched by any of this.
 *
 * @since 1.6.0
 */
final class EventContent {

	/**
	 * Most routes attached to one event.
	 *
	 * @since 1.6.0
	 * @var int
	 */
	public const MAX_ROUTES = 10;

	/**
	 * Builds the reader.
	 *
	 * @since 1.6.0
	 *
	 * @param Sources           $sources  The events plugins.
	 * @param AccountRepository $accounts Account storage.
	 * @param Registry          $registry The adapters.
	 */
	public function __construct(
		private readonly Sources $sources,
		private readonly AccountRepository $accounts,
		private readonly Registry $registry,
	) {
	}

	/**
	 * The events plugins.
	 *
	 * @since 1.6.0
	 *
	 * @return Sources The registry of sources.
	 */
	public function sources(): Sources {
		return $this->sources;
	}

	/**
	 * Tells whether an item is an event.
	 *
	 * @since 1.6.0
	 *
	 * @param int $item_id The WordPress item: an event post or its attached record.
	 * @return bool True when the post it shares belongs to an events plugin.
	 */
	public function is_event( int $item_id ): bool {
		return $this->sources->is_event( Records::content_post( $item_id ) );
	}

	/**
	 * The rules of an account's platform, when that platform makes events.
	 *
	 * @since 1.6.0
	 *
	 * @param int $account_id The account.
	 * @return Capabilities|null The rules; null for a platform that posts messages.
	 */
	public function event_rules( int $account_id ): ?Capabilities {
		$account = $this->accounts->find( $account_id );
		$adapter = null === $account ? null : $this->registry->get( $account->platform );
		$caps    = null === $adapter ? null : $adapter->capabilities();
		return null !== $caps && $caps->events ? $caps : null;
	}

	/**
	 * The event a target makes.
	 *
	 * @since 1.6.0
	 *
	 * @param Target   $target The target.
	 * @param int|null $now    The current Unix time; null for the system clock.
	 * @return EventDetails|null The event; null when the target posts a message, or its event has no date yet.
	 */
	public function details( Target $target, ?int $now = null ): ?EventDetails {
		if ( null === $this->event_rules( $target->account_id ) ) {
			return null;
		}
		return $this->sources->read( Records::content_post( $target->item_id ), $now );
	}

	/**
	 * The event part of a target's resolved content: what is approved with it.
	 *
	 * A single event's start and end are part of it, so moving the event
	 * asks for approval again. A series gives its pattern instead of its
	 * dates, so that new dates go out under the approval the series has.
	 *
	 * @since 1.6.0
	 *
	 * @param Target $target The target.
	 * @param string $link   The link the target posts, which shares the description's room.
	 * @return array<string, mixed>|null The event part; null when the target posts a message.
	 */
	public function resolve( Target $target, string $link ): ?array {
		$caps    = $this->event_rules( $target->account_id );
		$details = null === $caps ? null : $this->sources->read( Records::content_post( $target->item_id ) );
		if ( null === $caps || null === $details ) {
			return null;
		}
		$own   = self::settings( ( $target->override ?? array() )['event'] ?? null );
		$first = $details->occurrences[0] ?? null;
		return array(
			'description' => $own['description'] ?? self::fit( $details->description, $caps->event_description, $link ),
			'location'    => $details->location,
			'lat'         => null === $details->lat ? null : sprintf( '%.6F', $details->lat ),
			'lng'         => null === $details->lng ? null : sprintf( '%.6F', $details->lng ),
			'timezone'    => $details->timezone,
			'all_day'     => $details->all_day,
			'routes'      => $caps->event_routes ? $own['routes'] : array(),
			'series'      => $details->series,
			'when'        => $details->series ? $details->rule : array(
				'start' => null === $first ? 0 : $first->start,
				'end'   => null === $first ? 0 : $first->end,
			),
		);
	}

	/**
	 * The event as an adapter takes it, on the first date an account would make.
	 *
	 * @since 1.6.0
	 *
	 * @param Target                    $target   The target.
	 * @param array<string, mixed>|null $resolved The event part of its resolved content.
	 * @param int|null                  $now      The current Unix time; null for the system clock.
	 * @return Event|null The event; null when the target posts a message.
	 */
	public function event( Target $target, ?array $resolved, ?int $now = null ): ?Event {
		$details = null === $resolved ? null : $this->details( $target, $now );
		if ( null === $resolved || null === $details ) {
			return null;
		}
		$first  = $details->occurrences[0] ?? null;
		$routes = array();
		foreach ( is_array( $resolved['routes'] ?? null ) ? $resolved['routes'] : array() as $route ) {
			$routes[] = Schema::int( $route );
		}
		return new Event(
			is_string( $resolved['description'] ?? null ) ? $resolved['description'] : '',
			null === $first ? 0 : $first->start,
			null === $first ? 0 : $first->end,
			$details->all_day,
			$details->timezone,
			$details->location,
			$details->lat,
			$details->lng,
			$routes,
			null === $first ? Occurrence::SINGLE : $first->key,
			$details->series
		);
	}

	/**
	 * Reads what a target changes about its event.
	 *
	 * @since 1.6.0
	 *
	 * @param mixed $stored The override's `event`.
	 * @return array{description?: string, routes: list<int>} The account's own description, when it has one, and the routes to attach.
	 */
	public static function settings( mixed $stored ): array {
		$clean = array( 'routes' => array() );
		if ( ! is_array( $stored ) ) {
			return $clean;
		}
		if ( is_string( $stored['description'] ?? null ) ) {
			$clean['description'] = $stored['description'];
		}
		foreach ( is_array( $stored['routes'] ?? null ) ? $stored['routes'] : array() as $route ) {
			// A route may be pasted as its address, such as https://ridewithgps.com/routes/123.
			if ( is_string( $route ) && 1 === preg_match( '#/routes/(\d{1,18})(?:\D|\z)#', $route, $match ) ) {
				$route = $match[1];
			}
			$id = is_int( $route ) || ( is_string( $route ) && ctype_digit( $route ) && strlen( $route ) <= 18 ) ? (int) $route : 0;
			if ( $id > 0 && ! in_array( $id, $clean['routes'], true ) && count( $clean['routes'] ) < self::MAX_ROUTES ) {
				$clean['routes'][] = $id;
			}
		}
		return $clean;
	}

	/**
	 * Shortens an event's own description to what a platform takes.
	 *
	 * Only the description taken from the event is shortened: it is the
	 * event's page that holds the full text, and the link leads there. A
	 * description written for one account is never cut; it is refused when
	 * too long, like any text.
	 *
	 * @since 1.6.0
	 *
	 * @param string $text  The description.
	 * @param int    $limit The platform's limit, in characters; 0 for none.
	 * @param string $link  The link that follows the description on its own line.
	 * @return string The description, cut at a word and ended with "…" when it was too long.
	 */
	public static function fit( string $text, int $limit, string $link ): string {
		$text = trim( $text );
		// The link takes its own length and the two line breaks before it.
		$room = $limit - ( '' === $link ? 0 : TextMeter::characters( $link ) + 2 );
		// Counted in UTF-16 units, as the platforms do, so an emoji cannot push the text past the limit.
		if ( $limit <= 0 || TextMeter::characters( $text ) <= $room ) {
			return $text;
		}
		if ( $room < 20 ) {
			return '';
		}
		$cut = '';
		foreach ( mb_str_split( $text ) as $char ) {
			if ( TextMeter::characters( $cut . $char ) > $room - 1 ) {
				break;
			}
			$cut .= $char;
		}
		// Back to the end of the last whole word, unless that throws away most of the text.
		$space = max( (int) mb_strrpos( $cut, ' ' ), (int) mb_strrpos( $cut, "\n" ) );
		if ( $space > mb_strlen( $cut ) / 2 ) {
			$cut = mb_substr( $cut, 0, $space );
		}
		return rtrim( $cut, " \n,.;:" ) . '…';
	}
}
