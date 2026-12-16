<?php
/**
 * Keeps the whole REST namespace away from logged-out visitors.
 *
 * See docs/ARCHITECTURE.md, section 9 and threat 1: no route is public. Every
 * route has its own permission callback, but WordPress validates a request's
 * arguments before it asks that callback, and lists every route with its
 * arguments in the public index. This gate answers first, so a visitor who is
 * not logged in gets the same 401 from every address under the namespace,
 * whatever they send, however they spell it and whichever way they ask
 * (WordPress's batch route included), and does not see the routes in the
 * index.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Rest;

use WP_REST_Request;
use WP_REST_Response;

/**
 * The namespace-wide check that runs before WordPress matches a route.
 *
 * @since 0.2.0
 */
final class Gate {

	/**
	 * Hooks the gate.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'rest_pre_dispatch', array( $this, 'refuse_logged_out' ), 10, 3 );
		add_filter( 'rest_index', array( $this, 'hide_from_index' ) );
	}

	/**
	 * Answers 401 to a logged-out request for anything under the plugin's namespace.
	 *
	 * The answer is a response, not an error object. WordPress turns an
	 * error into a response for an ordinary request, but its batch route
	 * (`/batch/v1`) hands this filter's answer on as it is to
	 * `rest_post_dispatch`, where code may take nothing but a response:
	 * WordPress 7's own does, so an error here ended a logged-out batch
	 * request that named one of these addresses with a PHP error.
	 *
	 * @since 0.2.0
	 * @since 2.0.0 Answers with a response instead of an error object.
	 *
	 * @param mixed $result  An earlier filter's answer, or null.
	 * @param mixed $server  The REST server.
	 * @param mixed $request The request.
	 * @return mixed The uniform denial for a logged-out request to the namespace; otherwise `$result` unchanged.
	 */
	public function refuse_logged_out( mixed $result, mixed $server, mixed $request ): mixed {
		if ( null !== $result || ! $request instanceof WP_REST_Request || is_user_logged_in() ) {
			return $result;
		}
		return self::in_namespace( $request->get_route() ) ? rest_convert_error_to_response( Controller::denied() ) : $result;
	}

	/**
	 * Removes the plugin's namespace and routes from the REST index for logged-out visitors.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $response The index response.
	 * @return mixed The response, without the plugin's entries when nobody is logged in.
	 */
	public function hide_from_index( mixed $response ): mixed {
		if ( ! $response instanceof WP_REST_Response || is_user_logged_in() ) {
			return $response;
		}
		$data = $response->get_data();
		if ( ! is_array( $data ) ) {
			return $response;
		}
		if ( is_array( $data['namespaces'] ?? null ) ) {
			$data['namespaces'] = array_values( array_filter( $data['namespaces'], static fn ( mixed $name ): bool => Controller::REST_NAMESPACE !== $name ) );
		}
		if ( is_array( $data['routes'] ?? null ) ) {
			foreach ( array_keys( $data['routes'] ) as $route ) {
				if ( self::in_namespace( (string) $route ) ) {
					unset( $data['routes'][ $route ] );
				}
			}
		}
		$response->set_data( $data );
		return $response;
	}

	/**
	 * Whether a route is the plugin's namespace or lies under it.
	 *
	 * Read the way WordPress matches a request to a route: without regard to
	 * case, and with a line break allowed at the very end (its pattern is
	 * `@^<route>$@i`). A stricter comparison here would let
	 * `/SOCIAL-DISPATCH/v1/queue` past the gate and on to the route.
	 *
	 * @since 0.2.0
	 * @since 2.0.0 Matches as WordPress does, whatever the case of the address.
	 *
	 * @param string $route The route, such as "/social-dispatch/v1/queue".
	 * @return bool True for the plugin's own routes.
	 */
	private static function in_namespace( string $route ): bool {
		return 1 === preg_match( '@^/' . preg_quote( Controller::REST_NAMESPACE, '@' ) . '(?:/|$)@i', $route );
	}
}
