<?php
/**
 * Per-user admin notices waiting to be read.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Notifications;

/**
 * Keeps each user's unread notices in user meta (docs/ARCHITECTURE.md, section 11).
 *
 * A notice stays until its reader dismisses it, so someone who was away
 * still learns that a post was rejected or failed. Messages are plain text
 * and are escaped where they are shown.
 *
 * @since 0.2.0
 */
final class NoticeStore {

	/**
	 * The user meta key.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const META_KEY = 'socdis_notices';

	/**
	 * Most notices kept for one user; the oldest make way.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	public const LIMIT = 20;

	/**
	 * Notice types, which are also WordPress's notice classes.
	 *
	 * @since 0.2.0
	 * @var list<string>
	 */
	public const TYPES = array( 'info', 'success', 'warning', 'error' );

	/**
	 * Adds a notice for a user.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $user_id   The reader.
	 * @param string $type      One of TYPES.
	 * @param string $message   Plain text.
	 * @param string $url       Where the notice's link leads; '' for no link.
	 * @param string $link_text The link's words.
	 * @return void
	 */
	public function add( int $user_id, string $type, string $message, string $url = '', string $link_text = '' ): void {
		if ( $user_id <= 0 || '' === $message ) {
			return;
		}
		$notices   = $this->all( $user_id );
		$notices[] = array(
			'id'        => wp_generate_password( 12, false ),
			'type'      => in_array( $type, self::TYPES, true ) ? $type : 'info',
			'message'   => $message,
			'url'       => $url,
			'link_text' => $link_text,
			'time'      => time(),
		);
		update_user_meta( $user_id, self::META_KEY, array_slice( $notices, -self::LIMIT ) );
	}

	/**
	 * Lists a user's notices, oldest first.
	 *
	 * @since 0.2.0
	 *
	 * @param int $user_id The reader.
	 * @return list<array{id: string, type: string, message: string, url: string, link_text: string, time: int}> The notices.
	 */
	public function all( int $user_id ): array {
		$stored  = $user_id > 0 ? get_user_meta( $user_id, self::META_KEY, true ) : array();
		$notices = array();
		foreach ( is_array( $stored ) ? $stored : array() as $notice ) {
			if ( ! is_array( $notice ) || ! is_string( $notice['id'] ?? null ) || ! is_string( $notice['message'] ?? null ) ) {
				continue;
			}
			$notices[] = array(
				'id'        => $notice['id'],
				'type'      => is_string( $notice['type'] ?? null ) && in_array( $notice['type'], self::TYPES, true ) ? $notice['type'] : 'info',
				'message'   => $notice['message'],
				'url'       => is_string( $notice['url'] ?? null ) ? $notice['url'] : '',
				'link_text' => is_string( $notice['link_text'] ?? null ) ? $notice['link_text'] : '',
				'time'      => is_int( $notice['time'] ?? null ) ? $notice['time'] : 0,
			);
		}
		return $notices;
	}

	/**
	 * Removes one of a user's notices, or all of them.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $user_id The reader.
	 * @param string $id      The notice's ID; '' for every notice.
	 * @return void
	 */
	public function dismiss( int $user_id, string $id = '' ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		$left = array();
		foreach ( '' === $id ? array() : $this->all( $user_id ) as $notice ) {
			if ( ! hash_equals( $notice['id'], $id ) ) {
				$left[] = $notice;
			}
		}
		if ( array() === $left ) {
			delete_user_meta( $user_id, self::META_KEY );
			return;
		}
		update_user_meta( $user_id, self::META_KEY, $left );
	}
}
