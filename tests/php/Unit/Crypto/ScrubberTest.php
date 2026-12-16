<?php
/**
 * Unit tests for Scrubber.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Unit\Crypto;

use PHPUnit\Framework\TestCase;
use SocialDispatch\Crypto\Scrubber;
use SocialDispatch\Crypto\Secret;

/**
 * Protects threat 15: tokens never reach logs, errors or notices.
 *
 * @since 0.2.0
 * @covers \SocialDispatch\Crypto\Scrubber
 */
final class ScrubberTest extends TestCase {

	/**
	 * Threat 15: known token shapes are removed.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_token_shapes(): void {
		$scrubber = new Scrubber();
		$cases    = array(
			'GET /me?access_token=EAAB1234&fields=id'      => 'GET /me?access_token=[redacted]&fields=id',
			'{"refresh_token":"abc123","ok":1}'            => '{"refresh_token":"[redacted]","ok":1}',
			'Authorization: Bearer abc.def-123'            => 'Authorization: Bearer [redacted]',
			'jwt eyJhbGciOi.eyJzdWIiOi.sig_part here'      => 'jwt [redacted] here',
			'token EAAGabcdefghijklmnopqrstuvwxyz0123 end' => 'token [redacted] end',
			'TH' . str_repeat( 'a', 45 ) . ' ok'           => '[redacted] ok',
			'app password abcd-efgh-ijkl-mnop used'        => 'app password [redacted] used',
			'https://discord.com/api/webhooks/123456/AbC_def-9?wait=true' => 'https://discord.com/api/webhooks/123456/[redacted]?wait=true',
			'https://discordapp.com/api/v10/webhooks/1/x'  => 'https://discordapp.com/api/v10/webhooks/1/[redacted]',
			'password: hunter2'                            => 'password: [redacted]',
			// Since 2.0.0: a Discord bot token, wherever it turns up.
			'Authorization: Bot ' . str_repeat( 'a', 24 ) . '.' . str_repeat( 'b', 6 ) . '.' . str_repeat( 'c', 30 ) . ' sent' => 'Authorization: Bot [redacted] sent',
			// Since 2.0.0: the names Ride with GPS and the bot account give their credentials.
			'{"auth_token":"hunter2","ok":1}'              => '{"auth_token":"[redacted]","ok":1}',
			'x-rwgps-api-key: hunter2'                     => 'x-rwgps-api-key: [redacted]',
			'GET /events?api_key=hunter2&page=2'           => 'GET /events?api_key=[redacted]&page=2',
			'bot_token = hunter2, channel 5'               => 'bot_token = [redacted], channel 5',
			'The bot may not post in this channel.'        => 'The bot may not post in this channel.',
			'https://example.org/uploads/a-photo-of-the-spring-ride.final.jpg' => 'https://example.org/uploads/a-photo-of-the-spring-ride.final.jpg',
			'Nothing secret about a 2026-12-14 post'       => 'Nothing secret about a 2026-12-14 post',
		);
		foreach ( $cases as $input => $expected ) {
			$this->assertSame( $expected, $scrubber->scrub( $input ), $input );
		}
	}

	/**
	 * Rule: every registered secret value is removed, longest first; short ones are ignored.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_registered_values(): void {
		$scrubber = new Scrubber();
		$scrubber->register( new Secret( 'plainvalue' ) );
		$scrubber->register( new Secret( 'plainvalue-longer' ) );
		$scrubber->register( new Secret( 'abc' ) );
		$this->assertSame( 'a [redacted] b [redacted] abc', $scrubber->scrub( 'a plainvalue-longer b plainvalue abc' ) );
		$this->assertSame( Scrubber::shared(), Scrubber::shared() );
	}

	/**
	 * Rule: arrays are scrubbed recursively; secret-named keys lose their values; objects are not dumped.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_arrays(): void {
		$scrubber = new Scrubber();
		$clean    = $scrubber->scrub_array(
			array(
				'access_token' => 'x',
				'appPassword'  => 'y',
				'nested'       => array(
					'message' => 'Bearer zzz',
					'count'   => 3,
				),
				'secret'       => new Secret( 's' ),
				'object'       => new \ArrayObject(),
				0              => 'access_token=q',
			)
		);
		$this->assertSame(
			array(
				'access_token' => '[redacted]',
				'appPassword'  => '[redacted]',
				'nested'       => array(
					'message' => 'Bearer [redacted]',
					'count'   => 3,
				),
				'secret'       => '[redacted]',
				'object'       => '[object ArrayObject]',
				0              => 'access_token=[redacted]',
			),
			$clean
		);
		$this->assertTrue( Scrubber::is_secret_key( 'client_secret' ) );
		$this->assertTrue( Scrubber::is_secret_key( 'apiKey' ) );
		$this->assertTrue( Scrubber::is_secret_key( 'x-rwgps-api-key' ), 'A header name spells it with a hyphen.' );
		$this->assertTrue( Scrubber::is_secret_key( 'api_key' ) );
		$this->assertFalse( Scrubber::is_secret_key( 'message' ) );
		$this->assertFalse( Scrubber::is_secret_key( 'happiness' ) );
	}
}
