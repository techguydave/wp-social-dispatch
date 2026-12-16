<?php
/**
 * A REST request that remembers which parameters were read from it.
 *
 * @package SocialDispatch\Tests
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration;

use WP_REST_Request;

/**
 * Lets a test learn which parameters a route reads, declared or not, so it can send each of them in a shape the route does not expect.
 *
 * @since 2.0.0
 *
 * @extends WP_REST_Request<array<string, mixed>>
 */
final class RecordingRequest extends WP_REST_Request {

	/**
	 * The names read so far.
	 *
	 * @since 2.0.0
	 * @var array<string, true>
	 */
	private array $read = array();

	/**
	 * Reads a parameter and notes its name.
	 *
	 * @since 2.0.0
	 *
	 * @param string $key The parameter.
	 * @return mixed Its value; null when it was not sent.
	 */
	public function get_param( $key ) {
		$this->read[ $key ] = true;
		return parent::get_param( $key );
	}

	/**
	 * The names of the parameters read so far.
	 *
	 * @since 2.0.0
	 *
	 * @return list<string> The names.
	 */
	public function read(): array {
		return array_map( 'strval', array_keys( $this->read ) );
	}
}
