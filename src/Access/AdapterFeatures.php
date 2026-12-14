<?php
/**
 * What each platform supports, read from its adapter.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Access;

use SocialDispatch\Adapters\Registry;

/**
 * Answers from each adapter's Capabilities (docs/ARCHITECTURE.md, section 6).
 *
 * A platform with no adapter on this site can neither edit nor delete, so its
 * targets never offer an action the jobs could not carry out.
 *
 * @since 0.2.0
 */
final class AdapterFeatures implements PlatformFeatures {

	/**
	 * Builds the lookup.
	 *
	 * @since 0.2.0
	 *
	 * @param Registry $registry The adapters.
	 */
	public function __construct( private readonly Registry $registry ) {
	}

	/**
	 * Whether the platform can change the text of a live post.
	 *
	 * @since 0.2.0
	 *
	 * @param string $platform Adapter slug.
	 * @return bool True when its adapter says so.
	 */
	public function can_edit( string $platform ): bool {
		$adapter = $this->registry->get( $platform );
		return null !== $adapter && $adapter->capabilities()->can_edit;
	}

	/**
	 * Whether the platform can delete a live post.
	 *
	 * @since 0.2.0
	 *
	 * @param string $platform Adapter slug.
	 * @return bool True when its adapter says so.
	 */
	public function can_delete( string $platform ): bool {
		$adapter = $this->registry->get( $platform );
		return null !== $adapter && $adapter->capabilities()->can_delete;
	}
}
