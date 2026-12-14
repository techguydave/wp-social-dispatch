<?php
/**
 * The safe answer while no adapters are registered.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Access;

/**
 * Reports that no platform can edit or delete.
 *
 * @since 0.2.0
 */
final class NoPlatformFeatures implements PlatformFeatures {

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param string $platform Adapter slug.
	 * @return bool Always false.
	 */
	#[\Override]
	public function can_edit( string $platform ): bool {
		return false;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @param string $platform Adapter slug.
	 * @return bool Always false.
	 */
	#[\Override]
	public function can_delete( string $platform ): bool {
		return false;
	}
}
