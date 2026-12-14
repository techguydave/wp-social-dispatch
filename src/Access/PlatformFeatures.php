<?php
/**
 * What a platform supports, as permission checks need to know it.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Access;

/**
 * Answers whether a platform can edit or delete a published post.
 *
 * AdapterFeatures answers from each adapter's Capabilities (section 6). The
 * interface keeps the permission checks free of the adapters themselves.
 *
 * @since 0.2.0
 */
interface PlatformFeatures {

	/**
	 * Whether published posts can be edited.
	 *
	 * @since 0.2.0
	 *
	 * @param string $platform Adapter slug.
	 * @return bool True when supported.
	 */
	public function can_edit( string $platform ): bool;

	/**
	 * Whether published posts can be deleted.
	 *
	 * @since 0.2.0
	 *
	 * @param string $platform Adapter slug.
	 * @return bool True when supported.
	 */
	public function can_delete( string $platform ): bool;
}
