<?php
/**
 * The channels a Discord bot can post in, for the connect form.
 *
 * @package SocialDispatch
 * @since   2.4.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters\Discord;

use SocialDispatch\Adapters\Api;
use SocialDispatch\Adapters\ConnectException;
use SocialDispatch\Adapters\Data;
use SocialDispatch\Adapters\Failure;
use SocialDispatch\Http\Response;

/**
 * Lists the servers a bot is in, and in one of them the channels and active threads it may post in (backlog B1).
 *
 * Discord has no call that answers "where may this bot post", so the list is
 * worked out as Discord's documentation describes ("Permissions", "Permission
 * Overwrites"): the server's roles give the bot its base rights, and each
 * channel's overwrites for everyone, for the bot's roles and for the bot
 * itself are applied in that order. A channel is listed when the bot may view
 * it and send messages there; a thread when it may view its channel and send
 * messages in threads. Only reads are made, with the token as typed; nothing
 * is stored. Connecting still asks Discord for the chosen channel, so a
 * mistake here can hide a channel but never connect a wrong one.
 *
 * @since 2.4.0
 */
final class ChannelList {

	/**
	 * API base URL.
	 *
	 * @since 2.4.0
	 * @var string
	 */
	private const API = 'https://discord.com/api/v10/';

	/**
	 * The most servers Discord lists in one answer, which is all that is read.
	 *
	 * @since 2.4.0
	 * @var int
	 */
	public const MAX_SERVERS = 200;

	/**
	 * Permission bit: everything.
	 *
	 * @since 2.4.0
	 * @var int
	 */
	private const ADMINISTRATOR = 8;

	/**
	 * Permission bit: see a channel.
	 *
	 * @since 2.4.0
	 * @var int
	 */
	private const VIEW_CHANNEL = 1024;

	/**
	 * Permission bit: send messages in a channel.
	 *
	 * @since 2.4.0
	 * @var int
	 */
	private const SEND_MESSAGES = 2048;

	/**
	 * Permission bit: send messages in a channel's threads (1 << 38).
	 *
	 * @since 2.4.0
	 * @var int
	 */
	private const SEND_IN_THREADS = 274877906944;

	/**
	 * Channel types listed: text and announcement.
	 *
	 * @since 2.4.0
	 * @var list<int>
	 */
	private const CHANNELS = array( 0, 5 );

	/**
	 * Thread types listed: announcement thread and public thread. A private thread needs the bot as a member, which this cannot tell.
	 *
	 * @since 2.4.0
	 * @var list<int>
	 */
	private const THREADS = array( 10, 11 );

	/**
	 * The shape of every Discord ID.
	 *
	 * @since 2.4.0
	 * @var string
	 */
	private const ID = '/\A\d{5,25}\z/';

	/**
	 * Builds the list reader.
	 *
	 * @since 2.4.0
	 *
	 * @param Api $api Request helper bound to discord.com.
	 */
	public function __construct( private readonly Api $api ) {
	}

	/**
	 * Lists the servers the bot is in, to choose one before its channels.
	 *
	 * @since 2.4.0
	 *
	 * @param string $token The bot token, already checked for its shape.
	 * @return array{choices: list<array{value: string, label: string, group: string}>, more: bool} Server IDs with their names; `more` when Discord has more than one answer holds.
	 *
	 * @throws ConnectException When the token is refused or Discord cannot be reached.
	 */
	public function servers( #[\SensitiveParameter] string $token ): array {
		$servers = $this->read( 'users/@me/guilds?limit=' . self::MAX_SERVERS, ServerEvents::headers( $token ) );
		if ( null === $servers ) {
			throw new ConnectException( esc_html__( 'Discord did not say which servers the bot is in. Try again in a moment.', 'social-dispatch' ) );
		}
		$choices = array();
		$servers = Data::rows( $servers );
		foreach ( $servers as $server ) {
			$id   = Data::str( $server, 'id' );
			$name = Data::str( $server, 'name' );
			if ( 1 === preg_match( self::ID, $id ) ) {
				$choices[] = self::choice( $id, '' === $name ? $id : $name, '' );
			}
		}
		return array(
			'choices' => $choices,
			'more'    => count( $servers ) >= self::MAX_SERVERS,
		);
	}

	/**
	 * Lists the channels and threads the bot may post in on one server.
	 *
	 * @since 2.4.0
	 *
	 * @param string $token  The bot token, already checked for its shape.
	 * @param string $server The server's ID, already checked for its shape.
	 * @return array{choices: list<array{value: string, label: string, group: string}>, more: bool} Channel IDs with their names, under their category's name, in Discord's order; `more` is always false.
	 *
	 * @throws ConnectException When the token is refused, Discord cannot be reached, or the server's rights cannot be read.
	 */
	public function channels( #[\SensitiveParameter] string $token, string $server ): array {
		$headers = ServerEvents::headers( $token );
		$bot     = Data::str( $this->read( 'users/@me', $headers ), 'id' );
		$found   = 1 === preg_match( self::ID, $bot ) ? $this->in_server( $server, $bot, $headers ) : null;
		if ( null === $found ) {
			throw new ConnectException( esc_html__( 'The bot\'s rights on that server could not be read. Check that the bot is still in the server, then list the channels again.', 'social-dispatch' ) );
		}
		return array(
			'choices' => $found,
			'more'    => false,
		);
	}

	/**
	 * Lists what the bot may post in on one server.
	 *
	 * @since 2.4.0
	 *
	 * @param string                $server  The server's ID.
	 * @param string                $bot     The bot's user ID.
	 * @param array<string, string> $headers The bot's headers.
	 * @return list<array{value: string, label: string, group: string}>|null The channels, in Discord's order, each followed by its threads and under its category's name; null when the server's rights cannot be read.
	 */
	private function in_server( string $server, string $bot, #[\SensitiveParameter] array $headers ): ?array {
		$roles    = $this->read( 'guilds/' . $server . '/roles', $headers );
		$member   = $this->read( 'guilds/' . $server . '/members/' . $bot, $headers );
		$channels = $this->read( 'guilds/' . $server . '/channels', $headers );
		// Rights that cannot be read are not guessed at.
		if ( null === $roles || null === $member || null === $channels ) {
			return null;
		}
		$mine = array();
		foreach ( Data::arr( $member, 'roles' ) as $role ) {
			if ( is_string( $role ) ) {
				$mine[] = $role;
			}
		}
		$base = self::base( Data::rows( $roles ), $server, $mine );

		$threads = array();
		foreach ( Data::rows( $this->read( 'guilds/' . $server . '/threads/active', $headers ), 'threads' ) as $thread ) {
			if ( in_array( Data::int( $thread, 'type' ), self::THREADS, true ) ) {
				$threads[ Data::str( $thread, 'parent_id' ) ][] = $thread;
			}
		}

		$all = Data::rows( $channels );
		// Categories first by their place, then channels by theirs inside them, as Discord shows them.
		$place = array();
		$names = array();
		foreach ( $all as $channel ) {
			$place[ Data::str( $channel, 'id' ) ] = Data::int( $channel, 'position' );
			$names[ Data::str( $channel, 'id' ) ] = Data::str( $channel, 'name' );
		}
		usort(
			$all,
			static fn ( array $a, array $b ): int => array( $place[ Data::str( $a, 'parent_id' ) ] ?? -1, Data::int( $a, 'position' ) ) <=> array( $place[ Data::str( $b, 'parent_id' ) ] ?? -1, Data::int( $b, 'position' ) )
		);

		$out = array();
		foreach ( $all as $channel ) {
			$id     = Data::str( $channel, 'id' );
			$rights = self::in_channel( $base, Data::rows( $channel, 'permission_overwrites' ), $server, $mine, $bot );
			if ( 1 !== preg_match( self::ID, $id ) || 0 === ( $rights & self::VIEW_CHANNEL ) ) {
				continue;
			}
			$title = Data::str( $channel, 'name' );
			// Channels go under their category's name, as Discord shows them; one without a category goes under none.
			$group = $names[ Data::str( $channel, 'parent_id' ) ] ?? '';
			if ( in_array( Data::int( $channel, 'type' ), self::CHANNELS, true ) && 0 !== ( $rights & self::SEND_MESSAGES ) ) {
				$out[] = self::choice( $id, '#' . $title, $group );
			}
			if ( 0 === ( $rights & self::SEND_IN_THREADS ) ) {
				continue;
			}
			foreach ( $threads[ $id ] ?? array() as $thread ) {
				$thread_id = Data::str( $thread, 'id' );
				if ( 1 === preg_match( self::ID, $thread_id ) ) {
					/* translators: 1: channel name, 2: thread name. */
					$out[] = self::choice( $thread_id, sprintf( __( '#%1$s, thread "%2$s"', 'social-dispatch' ), $title, Data::str( $thread, 'name' ) ), $group );
				}
			}
		}
		return $out;
	}

	/**
	 * The bot's rights on a server before any channel's overwrites.
	 *
	 * @since 2.4.0
	 *
	 * @param list<array<mixed>> $roles  The server's roles.
	 * @param string             $server The server's ID, which is also its @everyone role's.
	 * @param string[]           $mine   The bot's roles.
	 * @return int The rights; every bit for an administrator.
	 */
	private static function base( array $roles, string $server, array $mine ): int {
		$rights = 0;
		foreach ( $roles as $role ) {
			$id = Data::str( $role, 'id' );
			if ( $id === $server || in_array( $id, $mine, true ) ) {
				$rights |= self::bits( Data::str( $role, 'permissions' ) );
			}
		}
		return 0 !== ( $rights & self::ADMINISTRATOR ) ? -1 : $rights;
	}

	/**
	 * The bot's rights in one channel: the base, then the overwrites for everyone, for its roles together, and for itself.
	 *
	 * @since 2.4.0
	 *
	 * @param int                $base       The rights on the server; -1 for an administrator, whom overwrites do not limit.
	 * @param list<array<mixed>> $overwrites The channel's overwrites.
	 * @param string             $server     The server's ID, which is also its @everyone role's.
	 * @param string[]           $mine       The bot's roles.
	 * @param string             $bot        The bot's user ID.
	 * @return int The rights.
	 */
	private static function in_channel( int $base, array $overwrites, string $server, array $mine, string $bot ): int {
		if ( -1 === $base ) {
			return $base;
		}
		$everyone = array( 0, 0 );
		$roles    = array( 0, 0 );
		$member   = array( 0, 0 );
		foreach ( $overwrites as $overwrite ) {
			$id    = Data::str( $overwrite, 'id' );
			$pair  = array( self::bits( Data::str( $overwrite, 'allow' ) ), self::bits( Data::str( $overwrite, 'deny' ) ) );
			$type  = Data::int( $overwrite, 'type' );
			$found = match ( true ) {
				0 === $type && $id === $server => 'everyone',
				0 === $type && in_array( $id, $mine, true ) => 'role',
				1 === $type && $id === $bot => 'member',
				default => '',
			};
			if ( 'everyone' === $found ) {
				$everyone = $pair;
			} elseif ( 'role' === $found ) {
				$roles = array( $roles[0] | $pair[0], $roles[1] | $pair[1] );
			} elseif ( 'member' === $found ) {
				$member = $pair;
			}
		}
		$rights = $base;
		foreach ( array( $everyone, $roles, $member ) as $pair ) {
			$rights = ( $rights & ~$pair[1] ) | $pair[0];
		}
		return $rights;
	}

	/**
	 * Reads a permission set, which Discord writes as a number in a string.
	 *
	 * @since 2.4.0
	 *
	 * @param string $value The string.
	 * @return int The bits; none for anything but digits short enough to fit.
	 */
	private static function bits( string $value ): int {
		// Eighteen digits stay below PHP's largest integer; Discord's bits end far below that.
		return 1 === preg_match( '/\A\d{1,18}\z/', $value ) ? intval( $value ) : 0;
	}

	/**
	 * One entry of the list.
	 *
	 * @since 2.4.0
	 *
	 * @param string $id    The channel's ID.
	 * @param string $label What to show.
	 * @param string $group The heading it goes under; empty for none.
	 * @return array{value: string, label: string, group: string} The entry.
	 */
	private static function choice( string $id, string $label, string $group ): array {
		return array(
			'value' => $id,
			'label' => $label,
			'group' => $group,
		);
	}

	/**
	 * Reads one address as the bot.
	 *
	 * @since 2.4.0
	 *
	 * @param string                $path    The address below the API's base.
	 * @param array<string, string> $headers The bot's headers.
	 * @return array<mixed>|null The answer; null when Discord did not give one.
	 *
	 * @throws ConnectException When Discord refuses the token.
	 */
	private function read( string $path, #[\SensitiveParameter] array $headers ): ?array {
		$response = $this->api->send( 'GET', self::API . $path, array( 'headers' => $headers ) );
		if ( $response instanceof Failure ) {
			// The message is escaped where it is shown.
			$error = ConnectException::from( $response );
			throw $error;
		}
		if ( 401 === $response->status ) {
			throw new ConnectException( esc_html__( 'Discord does not accept that bot token. Reset the token in the Developer Portal and paste the new one.', 'social-dispatch' ) );
		}
		return self::answer( $response );
	}

	/**
	 * The decoded answer of a successful response.
	 *
	 * @since 2.4.0
	 *
	 * @param Response $response The response.
	 * @return array<mixed>|null The answer; null for an unsuccessful one.
	 */
	private static function answer( Response $response ): ?array {
		return $response->ok() ? $response->json() : null;
	}
}
