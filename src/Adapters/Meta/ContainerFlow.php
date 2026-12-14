<?php
/**
 * The container publishing flow of Instagram and Threads.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters\Meta;

use SocialDispatch\Adapters\Data;
use SocialDispatch\Adapters\Failure;
use SocialDispatch\Adapters\PublishResult;

/**
 * Creates media containers, waits for Meta to fetch and process the media, then publishes.
 *
 * Instagram and Threads publish the same way: create a container (for a
 * carousel, one per item and then a parent), poll its status until it is
 * finished, publish it. Only the edge names and the status field differ.
 * Where the flow has got to is kept in the target's remote state, so each
 * poll job picks up where the last one stopped (ARCHITECTURE.md section 5).
 *
 * @since 0.2.0
 */
final class ContainerFlow {

	/**
	 * Seconds to wait before looking at a container again.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private const WAIT = 30;

	/**
	 * Sets up the flow.
	 *
	 * @since 0.2.0
	 *
	 * @param Graph  $graph        Graph API caller.
	 * @param string $create_edge  Edge that creates a container: `media` or `threads`.
	 * @param string $publish_edge Edge that publishes one: `media_publish` or `threads_publish`.
	 * @param string $status_field Field holding a container's status: `status_code` or `status`.
	 * @param string $detail_field Field explaining an error: `status` or `error_message`.
	 */
	public function __construct(
		private readonly Graph $graph,
		private readonly string $create_edge,
		private readonly string $publish_edge,
		private readonly string $status_field,
		private readonly string $detail_field,
	) {
	}

	/**
	 * Starts a post with one container.
	 *
	 * @since 0.2.0
	 *
	 * @param string                $user   The account's ID.
	 * @param string                $token  Access token.
	 * @param array<string, string> $params The container's parameters.
	 * @return PublishResult Done, pending with the state to continue from, or failed.
	 */
	public function single( string $user, #[\SensitiveParameter] string $token, array $params ): PublishResult {
		$container = $this->create( $user, $token, $params );
		if ( $container instanceof Failure ) {
			return PublishResult::failed( $container );
		}
		return $this->advance( $user, $token, array( 'container' => $container ) );
	}

	/**
	 * Starts a carousel: one container per item, joined by a parent once every item is ready.
	 *
	 * @since 0.2.0
	 *
	 * @param string                      $user   The account's ID.
	 * @param string                      $token  Access token.
	 * @param list<array<string, string>> $items  Each item's parameters.
	 * @param array<string, string>       $wrapper The parent's parameters, such as the caption.
	 * @return PublishResult Done, pending with the state to continue from, or failed.
	 */
	public function carousel( string $user, #[\SensitiveParameter] string $token, array $items, array $wrapper ): PublishResult {
		$children = array();
		foreach ( $items as $item ) {
			$child = $this->create( $user, $token, $item + array( 'is_carousel_item' => 'true' ) );
			if ( $child instanceof Failure ) {
				return PublishResult::failed( $child );
			}
			$children[] = $child;
		}
		return $this->advance(
			$user,
			$token,
			array(
				'children' => $children,
				'parent'   => $wrapper,
			)
		);
	}

	/**
	 * Moves a post as far as it will go now.
	 *
	 * @since 0.2.0
	 *
	 * @param string               $user  The account's ID.
	 * @param string               $token Access token.
	 * @param array<string, mixed> $state Where the flow had got to.
	 * @return PublishResult Done with the post's ID, pending with the new state, or failed.
	 */
	public function advance( string $user, #[\SensitiveParameter] string $token, array $state ): PublishResult {
		$container = Data::str( $state, 'container' );

		if ( '' === $container ) {
			$children = array();
			foreach ( Data::arr( $state, 'children' ) as $child ) {
				if ( ! is_string( $child ) || 1 !== preg_match( '/\A\d{1,32}\z/', $child ) ) {
					continue;
				}
				$status = $this->status( $child, $token );
				if ( $status instanceof Failure ) {
					return PublishResult::failed( $status );
				}
				if ( 'FINISHED' !== $status ) {
					return PublishResult::pending( $state, self::WAIT );
				}
				$children[] = $child;
			}
			if ( count( $children ) < 2 ) {
				return PublishResult::failed( Failure::permanent( __( 'The post\'s media could not be found on the platform. Send it again.', 'social-dispatch' ) ) );
			}
			$wrapper = array();
			foreach ( Data::arr( $state, 'parent' ) as $name => $value ) {
				if ( is_string( $name ) && is_string( $value ) ) {
					$wrapper[ $name ] = $value;
				}
			}
			$container = $this->create(
				$user,
				$token,
				$wrapper + array(
					'media_type' => 'CAROUSEL',
					'children'   => implode( ',', $children ),
				)
			);
			if ( $container instanceof Failure ) {
				return PublishResult::failed( $container );
			}
			$state = array( 'container' => $container );
		}

		$status = $this->status( $container, $token );
		if ( $status instanceof Failure ) {
			return PublishResult::failed( $status );
		}
		if ( 'PUBLISHED' === $status ) {
			// The container went out in an earlier attempt whose answer was lost. Publishing again could post twice, and the container does not say which post it became.
			return PublishResult::failed( Failure::permanent( __( 'The platform says this was already published, but did not say which post it became. Check the account before sending again.', 'social-dispatch' ) ) );
		}
		if ( 'FINISHED' !== $status ) {
			return PublishResult::pending( $state, self::WAIT );
		}

		$published = $this->graph->data( 'POST', $user . '/' . $this->publish_edge, array( 'creation_id' => $container ), $token );
		if ( $published instanceof Failure ) {
			return PublishResult::failed( $published );
		}
		$id = Data::str( $published, 'id' );
		// A success without a usable ID is not trusted (threat 22).
		if ( 1 !== preg_match( '/\A\d{1,32}\z/', $id ) ) {
			return PublishResult::failed( Failure::permanent( __( 'The platform accepted the post but did not return its ID. Check the account before sending again.', 'social-dispatch' ) ) );
		}
		return PublishResult::done( $id );
	}

	/**
	 * Creates a container.
	 *
	 * @since 0.2.0
	 *
	 * @param string                $user   The account's ID.
	 * @param string                $token  Access token.
	 * @param array<string, string> $params The container's parameters.
	 * @return string|Failure The container's ID, or why there is none.
	 */
	private function create( string $user, #[\SensitiveParameter] string $token, array $params ): string|Failure {
		$created = $this->graph->data( 'POST', $user . '/' . $this->create_edge, $params, $token );
		if ( $created instanceof Failure ) {
			return $created;
		}
		$id = Data::str( $created, 'id' );
		if ( 1 !== preg_match( '/\A\d{1,32}\z/', $id ) ) {
			return Failure::retryable( __( 'The platform did not return a media container. This will be tried again.', 'social-dispatch' ) );
		}
		return $id;
	}

	/**
	 * Reads a container's status.
	 *
	 * @since 0.2.0
	 *
	 * @param string $container The container's ID.
	 * @param string $token     Access token.
	 * @return string|Failure `FINISHED`, `IN_PROGRESS` or `PUBLISHED`; a failure for `ERROR`, `EXPIRED` and anything that went wrong asking.
	 */
	private function status( string $container, #[\SensitiveParameter] string $token ): string|Failure {
		$answer = $this->graph->data( 'GET', $container, array( 'fields' => $this->status_field . ',' . $this->detail_field ), $token );
		if ( $answer instanceof Failure ) {
			return $answer;
		}
		$status = Data::str( $answer, $this->status_field );
		if ( 'EXPIRED' === $status ) {
			return Failure::permanent( __( 'The platform took too long and gave up on the media. Send the post again.', 'social-dispatch' ) );
		}
		if ( 'ERROR' === $status ) {
			$detail = trim( wp_strip_all_tags( Data::str( $answer, $this->detail_field ), true ) );
			/* translators: %s: the platform's explanation. */
			return Failure::permanent( '' === $detail || 'ERROR' === $detail ? __( 'The platform could not process the media. Check that it is in a supported format and publicly reachable.', 'social-dispatch' ) : sprintf( __( 'The platform could not process the media: %s', 'social-dispatch' ), wp_html_excerpt( $detail, 300, '…' ) ) );
		}
		return in_array( $status, array( 'FINISHED', 'PUBLISHED' ), true ) ? $status : 'IN_PROGRESS';
	}
}
