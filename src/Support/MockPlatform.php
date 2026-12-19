<?php
/**
 * Decides whether the mock platform is switched on.
 *
 * See docs/ARCHITECTURE.md, section 6. The mock platform is a testing aid, so
 * it is off in every release. It is on in two cases only: a developer defined
 * `SOCDIS_ENABLE_MOCK_ADAPTER` as `true`, or the plugin is a CI development
 * build, which bin/build-zip.sh stamps `X.Y.Z-dev.<run>.g<sha>` (or
 * `X.Y.Z-dev.<run>.pr<number>.<build>.g<sha>` for a pull request's build). The second
 * case exists for sites whose wp-config.php cannot be edited.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Support;

/**
 * The one place that answers "is the mock platform on?".
 *
 * @since 0.2.0
 */
final class MockPlatform {

	/**
	 * The constant a developer defines to turn the mock platform on or off.
	 *
	 * @since 0.2.0
	 */
	public const CONSTANT = 'SOCDIS_ENABLE_MOCK_ADAPTER';

	/**
	 * The version of a CI development build, and nothing else.
	 *
	 * Anchored and strict on purpose: bin/version.php refuses to bump to or
	 * tag a `-dev.` version, so no stable, beta or release-candidate build can
	 * ever match.
	 *
	 * @since 0.2.0
	 */
	private const DEV_VERSION = '/\A\d+\.\d+\.\d+(?:-(?:beta|rc)\.\d+)?-dev\.\d+(?:\.pr\d+\.\d+)?\.g[0-9a-f]{7}\z/';

	/**
	 * Whether the mock platform is on for this request.
	 *
	 * @since 0.2.0
	 *
	 * @return bool True when it is on.
	 */
	public static function enabled(): bool {
		return self::decide(
			SOCDIS_VERSION,
			defined( self::CONSTANT ) ? constant( self::CONSTANT ) : null
		);
	}

	/**
	 * Applies the rule to a version and the constant's value.
	 *
	 * A defined constant always wins, so `false` turns the mock platform off
	 * even in a development build. Only a strict `true` turns it on.
	 *
	 * @since 0.2.0
	 *
	 * @param string $version  The running plugin version.
	 * @param mixed  $constant The constant's value, or null when it is not defined.
	 * @return bool True when the mock platform is on.
	 */
	public static function decide( string $version, mixed $constant ): bool {
		if ( null !== $constant ) {
			return true === $constant;
		}

		return self::is_dev_build( $version );
	}

	/**
	 * Whether a version is the stamp of a CI development build.
	 *
	 * @since 0.2.0
	 *
	 * @param string $version A plugin version.
	 * @return bool True for `X.Y.Z-dev.<run>.g<sha>` and `X.Y.Z-dev.<run>.pr<number>.<build>.g<sha>`, with or without a beta or rc part before `-dev`.
	 */
	public static function is_dev_build( string $version ): bool {
		return 1 === preg_match( self::DEV_VERSION, $version );
	}
}
