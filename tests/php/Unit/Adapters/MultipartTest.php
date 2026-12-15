<?php
/**
 * Unit tests for multipart bodies.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Unit\Adapters;

use PHPUnit\Framework\TestCase;
use SocialDispatch\Adapters\Multipart;

/**
 * Protects uploads: a file name must not be able to inject a header or a part.
 *
 * @since 0.2.0
 * @covers \SocialDispatch\Adapters\Multipart
 */
final class MultipartTest extends TestCase {

	/**
	 * Rule: fields and files are encoded as parts between the boundary.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_fields_and_files_become_parts(): void {
		$built = Multipart::build(
			array( 'payload_json' => '{"content":"Hi"}' ),
			array(
				'files[0]' => array(
					'filename' => 'cat.png',
					'mime'     => 'image/png',
					'bytes'    => 'PNGDATA',
				),
			),
			'BOUNDARY'
		);
		$this->assertSame( 'multipart/form-data; boundary=BOUNDARY', $built['content_type'] );
		$this->assertSame(
			"--BOUNDARY\r\nContent-Disposition: form-data; name=\"payload_json\"\r\nContent-Type: application/json\r\n\r\n{\"content\":\"Hi\"}\r\n"
			. "--BOUNDARY\r\nContent-Disposition: form-data; name=\"files[0]\"; filename=\"cat.png\"\r\nContent-Type: image/png\r\n\r\nPNGDATA\r\n"
			. "--BOUNDARY--\r\n",
			$built['body']
		);
	}

	/**
	 * Rule: a list is sent as one part per value under `name[]`, and a form that takes plain values gets parts without a content type. Since 2.0.0.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function test_lists_repeat_and_plain_fields_have_no_type(): void {
		$built = Multipart::build(
			array(
				'event[name]'      => 'Ride',
				'event[route_ids]' => array( '11', '22' ),
			),
			array(),
			'B',
			''
		);
		$this->assertSame(
			"--B\r\nContent-Disposition: form-data; name=\"event[name]\"\r\n\r\nRide\r\n"
			. "--B\r\nContent-Disposition: form-data; name=\"event[route_ids][]\"\r\n\r\n11\r\n"
			. "--B\r\nContent-Disposition: form-data; name=\"event[route_ids][]\"\r\n\r\n22\r\n"
			. "--B--\r\n",
			$built['body']
		);
	}

	/**
	 * Rule: quotes, backslashes and line breaks in a file name cannot end the parameter or add a header.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_file_names_cannot_inject_headers(): void {
		$built = Multipart::build(
			array(),
			array(
				'files[0]' => array(
					'filename' => "a\"\r\nX-Evil: 1\\.png",
					'mime'     => "image/png\r\nX-Evil: 2",
					'bytes'    => '',
				),
			),
			'B'
		);
		$this->assertStringContainsString( 'filename="a___X-Evil: 1_.png"', $built['body'] );
		$this->assertStringContainsString( 'Content-Type: image/png__X-Evil: 2', $built['body'] );
		$this->assertStringNotContainsString( "\r\nX-Evil", $built['body'] );
	}

	/**
	 * Rule: without a given boundary a random one is used, so content cannot predict it.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_the_default_boundary_is_random(): void {
		$one = Multipart::build( array( 'a' => 'b' ), array() );
		$two = Multipart::build( array( 'a' => 'b' ), array() );
		$this->assertNotSame( $one['content_type'], $two['content_type'] );
		$this->assertMatchesRegularExpression( '/boundary=socdis-[0-9a-f]{32}$/', $one['content_type'] );
	}
}
