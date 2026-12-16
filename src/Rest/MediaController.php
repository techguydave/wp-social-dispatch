<?php
/**
 * REST routes for the Social Dispatch collection in the Media Library.
 *
 * @package SocialDispatch
 * @since   1.4.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Rest;

use SocialDispatch\Media\Collection;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Lists the collection for the media picker, and adds what was picked to it.
 *
 * Both routes need the plugin's use right and WordPress's `upload_files`,
 * which the Media Library itself needs. An attachment is added only when the
 * user may read it, so the route tells nothing about media they cannot see.
 *
 * @since 1.4.0
 */
final class MediaController extends Controller {

	/**
	 * Builds the controller.
	 *
	 * @since 1.4.0
	 *
	 * @param Collection $collection The collection.
	 */
	public function __construct( private readonly Collection $collection ) {
	}

	/**
	 * Registers the routes.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/media/collection',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_pick' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'add' ),
					'permission_callback' => array( $this, 'can_pick' ),
					'args'                => array(
						'ids' => array(
							'type'     => 'array',
							'required' => true,
							'maxItems' => 50,
							'items'    => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
						),
					),
				),
			)
		);
	}

	/**
	 * Permission callback: users of the plugin who may use the Media Library.
	 *
	 * @since 1.4.0
	 *
	 * @return true|WP_Error True, or the uniform denial.
	 */
	public function can_pick(): bool|WP_Error {
		$use = $this->can_use();
		if ( true !== $use ) {
			return $use;
		}
		return current_user_can( 'upload_files' ) ? true : self::denied();
	}

	/**
	 * Answers `GET /media/collection`: the attachments in the collection.
	 *
	 * @since 1.4.0
	 *
	 * @return WP_REST_Response `ids`, newest first.
	 */
	public function show(): WP_REST_Response {
		$ids = array_values( array_filter( $this->collection->ids(), static fn ( int $id ): bool => current_user_can( 'read_post', $id ) ) );
		return new WP_REST_Response( array( 'ids' => $ids ) );
	}

	/**
	 * Answers `POST /media/collection`: adds attachments to the collection.
	 *
	 * @since 1.4.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response `added`: the attachments now in the collection.
	 */
	public function add( WP_REST_Request $request ): WP_REST_Response {
		$ids = array();
		$raw = $request->get_param( 'ids' );
		foreach ( is_array( $raw ) ? $raw : array() as $id ) {
			$id = is_numeric( $id ) ? absint( $id ) : 0;
			if ( $id > 0 && 'attachment' === get_post_type( $id ) && current_user_can( 'read_post', $id ) ) {
				$ids[] = $id;
			}
		}
		return new WP_REST_Response( array( 'added' => $this->collection->add( array_values( array_unique( $ids ) ) ) ) );
	}
}
