<?php
/**
 * The event part of a target's content.
 *
 * @package SocialDispatch
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Events;

use SocialDispatch\Accounts\AccountRepository;
use SocialDispatch\Adapters\Capabilities;
use SocialDispatch\Adapters\Embed;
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
 * @since 2.0.0
 */
final class EventContent {

	/**
	 * Most routes attached to one event.
	 *
	 * @since 2.0.0
	 * @var int
	 */
	public const MAX_ROUTES = 10;

	/**
	 * The choice to make an event of an event, which is what happens without one.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	public const AS_EVENT = 'event';

	/**
	 * The choice to post an event as a message instead, on an account that does both.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	public const AS_MESSAGE = 'message';

	/**
	 * The choice to make the event and post a message about it, on an account that does both.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	public const AS_BOTH = 'both';

	/**
	 * Builds the reader.
	 *
	 * @since 2.0.0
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
	 * @since 2.0.0
	 *
	 * @return Sources The registry of sources.
	 */
	public function sources(): Sources {
		return $this->sources;
	}

	/**
	 * Tells whether an item is an event.
	 *
	 * @since 2.0.0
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
	 * @since 2.0.0
	 *
	 * @param int $account_id The account.
	 * @return Capabilities|null The platform's row; null for a platform that only posts messages.
	 */
	private function platform( int $account_id ): ?Capabilities {
		$account = $this->accounts->find( $account_id );
		$adapter = null === $account ? null : $this->registry->get( $account->platform );
		$caps    = null === $adapter ? null : $adapter->capabilities();
		return null !== $caps && $caps->events ? $caps : null;
	}

	/**
	 * The rules an event follows on an account's platform.
	 *
	 * @since 2.0.0
	 *
	 * @param int $account_id The account.
	 * @return Capabilities|null The rules; null for an account that only posts messages.
	 */
	public function event_rules( int $account_id ): ?Capabilities {
		return $this->platform( $account_id )?->for_event();
	}

	/**
	 * Tells whether an account makes events and nothing else.
	 *
	 * @since 2.0.0
	 *
	 * @param int $account_id The account.
	 * @return bool True when a post that is not an event has nothing to become there.
	 */
	public function events_only( int $account_id ): bool {
		$caps = $this->platform( $account_id );
		return null !== $caps && ! $caps->posts_messages();
	}

	/**
	 * Tells whether a target's event could also go out as a message.
	 *
	 * @since 2.0.0
	 *
	 * @param Target $target The target.
	 * @return bool True for an event shared to an account that does both.
	 */
	public function has_choice( Target $target ): bool {
		$caps = $this->platform( $target->account_id );
		return null !== $caps && $caps->posts_messages() && $this->is_event( $target->item_id );
	}

	/**
	 * What an event shared to a target's account goes out as.
	 *
	 * @since 2.0.0
	 *
	 * @param Target $target The target.
	 * @return string AS_EVENT, AS_MESSAGE or AS_BOTH; empty when the account's platform makes no events.
	 */
	public function mode( Target $target ): string {
		$caps = $this->platform( $target->account_id );
		if ( null === $caps ) {
			return '';
		}
		// Only an account that also posts messages has the choice; elsewhere a stored choice means nothing.
		return $caps->posts_messages() ? self::settings( ( $target->override ?? array() )['event'] ?? null )['as'] ?? self::AS_EVENT : self::AS_EVENT;
	}

	/**
	 * Tells whether a target posts a message: anything but an event that goes out as an event alone.
	 *
	 * The calendar leaves out the targets for which this is false, because
	 * keeping an event in step on a platform is not a post (backlog B8).
	 *
	 * @since 2.4.0
	 *
	 * @param Target $target The target.
	 * @return bool False only for an event shared to an account that makes it as an event and posts no message beside it.
	 */
	public function posts_message( Target $target ): bool {
		return self::AS_EVENT !== $this->mode( $target ) || ! $this->is_event( $target->item_id );
	}

	/**
	 * The rules a target's event follows, when the target makes one.
	 *
	 * @since 2.0.0
	 *
	 * @param Target $target The target.
	 * @return Capabilities|null The rules; null when the target posts a message and nothing else, by its platform or by its author's choice.
	 */
	private function rules( Target $target ): ?Capabilities {
		$mode = $this->mode( $target );
		return '' === $mode || self::AS_MESSAGE === $mode ? null : $this->event_rules( $target->account_id );
	}

	/**
	 * The text of the message that goes out beside a target's event, when its author chose both.
	 *
	 * @since 2.0.0
	 *
	 * @param Target $target The target.
	 * @param string $name   The event's name, which the message says unless it has a text of its own.
	 * @return string|null The text; null when the target makes no message beside its event.
	 */
	public function announcement( Target $target, string $name ): ?string {
		if ( self::AS_BOTH !== $this->mode( $target ) ) {
			return null;
		}
		return self::settings( ( $target->override ?? array() )['event'] ?? null )['announcement'] ?? $name;
	}

	/**
	 * The parts of an event's wording that were written for a target's account.
	 *
	 * Such wording does not follow the event in WordPress: when the event
	 * changes, its date, time and place are updated on the platform and the
	 * wording stays as its author wrote it. The screens use this to say so.
	 *
	 * @since 2.0.0
	 *
	 * @param Target $target The target.
	 * @return list<'name'|'description'|'message'> The parts, in that order; empty when everything follows the event, or the account's platform makes no events.
	 */
	public function own_wording( Target $target ): array {
		$mode = $this->mode( $target );
		if ( '' === $mode ) {
			return array();
		}
		$override = $target->override ?? array();
		$own      = self::settings( $override['event'] ?? null );
		$embed    = Embed::settings( $override['embed'] ?? null );
		$event    = self::AS_MESSAGE !== $mode;
		$message  = self::AS_EVENT !== $mode;
		$text     = is_string( $override['text'] ?? null );
		$parts    = array();
		// The text is the event's name, and where only a message goes out it is the message.
		if ( $event && $text ) {
			$parts[] = 'name';
		}
		if ( $event && isset( $own['description'] ) ) {
			$parts[] = 'description';
		}
		if ( $message && ( ( ! $event && $text ) || ( $event && isset( $own['announcement'] ) ) || isset( $embed['title'] ) || isset( $embed['description'] ) ) ) {
			$parts[] = 'message';
		}
		return $parts;
	}

	/**
	 * The event a target makes.
	 *
	 * @since 2.0.0
	 *
	 * @param Target   $target   The target.
	 * @param int|null $now      The current Unix time; null for the system clock.
	 * @param bool     $possible Whether to read the event even when the author chose to post it as a message, for a screen that offers the choice.
	 * @return EventDetails|null The event; null when the target posts a message, or its event has no date yet.
	 */
	public function details( Target $target, ?int $now = null, bool $possible = false ): ?EventDetails {
		if ( null === ( $possible ? $this->event_rules( $target->account_id ) : $this->rules( $target ) ) ) {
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
	 * @since 2.0.0
	 *
	 * @param Target $target The target.
	 * @param string $link   The link the target posts, which shares the description's room.
	 * @return array<string, mixed>|null The event part; null when the target posts a message.
	 */
	public function resolve( Target $target, string $link ): ?array {
		$caps    = $this->rules( $target );
		$details = null === $caps ? null : $this->sources->read( Records::content_post( $target->item_id ) );
		if ( null === $caps || null === $details ) {
			return null;
		}
		$own   = self::settings( ( $target->override ?? array() )['event'] ?? null );
		$first = $details->occurrences[0] ?? null;
		$event = array(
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
		// Since 2.0.0, only when a message goes out beside the event: it is part of what is approved, and an event alone keeps the hash it had.
		if ( self::AS_BOTH === $this->mode( $target ) ) {
			$event['message'] = isset( $own['announcement'] ) ? array( 'text' => $own['announcement'] ) : array();
		}
		return $event;
	}

	/**
	 * The event as an adapter takes it, on the first date an account would make.
	 *
	 * @since 2.0.0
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
	 * @since 2.0.0
	 *
	 * @param mixed $stored The override's `event`.
	 * @return array{description?: string, routes: list<int>, as?: 'message'|'both', announcement?: string} The account's own description, when it has one; the routes to attach; `as` when the event is to go out as a message instead, or as both (since 2.0.0); and the text of that message beside the event, when it has one of its own.
	 */
	public static function settings( mixed $stored ): array {
		$clean = array( 'routes' => array() );
		if ( ! is_array( $stored ) ) {
			return $clean;
		}
		$as = $stored['as'] ?? null;
		if ( self::AS_MESSAGE === $as || self::AS_BOTH === $as ) {
			$clean['as'] = $as;
		}
		if ( is_string( $stored['announcement'] ?? null ) ) {
			$clean['announcement'] = $stored['announcement'];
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
	 * @since 2.0.0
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
