<?php
/**
 * Unit tests for the mock platform switch.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use SocialDispatch\Support\MockPlatform;

/**
 * Protects the rule that the mock platform is on only for a developer's
 * constant or a CI development build, and never in a release.
 *
 * @since 0.2.0
 * @covers \SocialDispatch\Support\MockPlatform
 */
final class MockPlatformTest extends TestCase {

	/**
	 * Rule: only the `<next version>-dev.<run>.g<sha>` stamp of bin/build-zip.sh is a development build.
	 *
	 * @since 0.2.0
	 *
	 * @dataProvider versions
	 *
	 * @param string $version  A plugin version.
	 * @param bool   $expected Whether it is a development build.
	 * @return void
	 */
	public function test_only_the_ci_stamp_is_a_development_build( string $version, bool $expected ): void {
		$this->assertSame( $expected, MockPlatform::is_dev_build( $version ) );
	}

	/**
	 * Versions and whether each is a development build.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array{string, bool}>
	 */
	public static function versions(): array {
		return array(
			'dev build after a stable'       => array( '0.2.1-dev.41.g2cd3aea', true ),
			'dev build after a beta'         => array( '0.2.0-beta.2-dev.41.g2cd3aea', true ),
			'dev build after a release cand' => array( '1.0.0-rc.3-dev.7.g0123456', true ),
			'pull request build'             => array( '0.2.0-beta.2-dev.41.pr23.1.g2cd3aea', true ),
			'pull request build count 12'    => array( '0.2.0-dev.41.pr23.12.g2cd3aea', true ),
			'pull request without a number'  => array( '0.2.0-dev.41.pr.1.g2cd3aea', false ),
			'pull request without a count'   => array( '0.2.0-dev.41.pr23.g2cd3aea', false ),
			'pull request count after hash'  => array( '0.2.0-dev.41.pr23.g2cd3aea.1', false ),
			'pull request before the run'    => array( '0.2.0-dev.pr23.1.41.g2cd3aea', false ),
			'stable release'                 => array( '0.2.0', false ),
			'beta release'                   => array( '0.2.0-beta.1', false ),
			'release candidate'              => array( '1.0.0-rc.2', false ),
			'empty'                          => array( '', false ),
			'dev without run and hash'       => array( '0.2.0-dev', false ),
			'dev without a hash'             => array( '0.2.0-dev.41', false ),
			'hash too short'                 => array( '0.2.0-dev.41.g2cd3ae', false ),
			'hash too long'                  => array( '0.2.0-dev.41.g2cd3aea1', false ),
			'hash not hex'                   => array( '0.2.0-dev.41.gzzzzzzz', false ),
			'unknown pre-release before dev' => array( '0.2.0-alpha.1-dev.41.g2cd3aea', false ),
			'text before the version'        => array( 'v0.2.0-dev.41.g2cd3aea', false ),
			'text after the stamp'           => array( '0.2.0-dev.41.g2cd3aea-beta.1', false ),
			'trailing newline'               => array( "0.2.0-dev.41.g2cd3aea\n", false ),
		);
	}

	/**
	 * Rule: a pull request's build ranks above the development build it is numbered after and below the next one.
	 *
	 * WordPress compares versions with version_compare() when a ZIP is uploaded
	 * over an installed plugin, and warns when the upload is the older one.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_pull_request_build_sorts_between_two_development_builds(): void {
		$pull_request = '0.2.0-beta.2-dev.11.pr27.3.g0123456';

		$this->assertTrue( MockPlatform::is_dev_build( $pull_request ) );
		$this->assertTrue( version_compare( $pull_request, '0.2.0-beta.2-dev.11.gfedcba9', '>' ) );
		$this->assertTrue( version_compare( $pull_request, '0.2.0-beta.2-dev.12.g0000001', '<' ) );
		$this->assertTrue( version_compare( $pull_request, '0.2.0-beta.1', '>' ) );
		$this->assertTrue( version_compare( $pull_request, '0.2.0-beta.2', '<' ) );
	}

	/**
	 * Rule: a pull request's later build ranks above its earlier ones, whatever their commit hashes.
	 *
	 * Backlog B3: without the build count, version_compare() ordered two builds
	 * of one pull request by their hashes, so a newer build could be called the
	 * older and WordPress would warn on the upload.
	 *
	 * @since 2.0.2
	 *
	 * @return void
	 */
	public function test_a_later_build_of_a_pull_request_ranks_above_an_earlier_one(): void {
		$pairs = array(
			array( '2.0.2-dev.28.pr46.1.gfffffff', '2.0.2-dev.28.pr46.2.g0000000' ),
			array( '2.0.2-dev.28.pr46.1.g3a1c2d4', '2.0.2-dev.28.pr46.2.gb37e410' ),
			array( '2.0.2-dev.28.pr46.2.gb37e410', '2.0.2-dev.28.pr46.3.g3a1c2d4' ),
			array( '2.0.2-dev.28.pr46.9.gabcdef0', '2.0.2-dev.28.pr46.10.g0123456' ),
			array( '2.0.2-dev.28.pr46.10.gfffffff', '2.0.2-dev.29.pr46.11.g0000000' ),
			array( '2.0.2-dev.28.pr46.40.gfffffff', '2.0.2-dev.29.g0000000' ),
		);

		foreach ( $pairs as list( $earlier, $later ) ) {
			$this->assertTrue( MockPlatform::is_dev_build( $earlier ) );
			$this->assertTrue( MockPlatform::is_dev_build( $later ) );
			$this->assertTrue( version_compare( $later, $earlier, '>' ), "{$later} should rank above {$earlier}" );
		}
	}

	/**
	 * Rule: with no constant, the mock platform follows the build: on in a development build, off in a release.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_without_the_constant_only_a_development_build_turns_it_on(): void {
		$this->assertTrue( MockPlatform::decide( '0.2.0-beta.1-dev.41.g2cd3aea', null ) );
		$this->assertFalse( MockPlatform::decide( '0.2.0-beta.1', null ) );
		$this->assertFalse( MockPlatform::decide( '0.2.0', null ) );
	}

	/**
	 * Rule: a defined constant wins over the build, and only a strict `true` turns the mock platform on.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_a_defined_constant_wins_over_the_build(): void {
		$this->assertTrue( MockPlatform::decide( '0.2.0', true ) );
		$this->assertFalse( MockPlatform::decide( '0.2.0-dev.41.g2cd3aea', false ) );
		$this->assertFalse( MockPlatform::decide( '0.2.0-dev.41.g2cd3aea', 1 ) );
		$this->assertFalse( MockPlatform::decide( '0.2.0', 'true' ) );
	}

	/**
	 * Rule: the repository's own version is never a development build, so tests and releases start with the mock platform off.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_the_plugin_header_version_is_not_a_development_build(): void {
		$header = (string) file_get_contents( dirname( __DIR__, 4 ) . '/social-dispatch.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file, no WordPress in the unit suite.

		preg_match( '/^ \* Version:\s+(\S+)\s*$/m', $header, $found );
		$version = $found[1] ?? '';

		$this->assertNotSame( '', $version, 'The plugin header has a Version line.' );
		$this->assertFalse( MockPlatform::is_dev_build( $version ) );
	}
}
