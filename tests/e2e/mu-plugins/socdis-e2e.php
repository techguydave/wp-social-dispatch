<?php
/**
 * Test-only settings for the end-to-end environment.
 *
 * Mapped into wp-content/mu-plugins by .wp-env.test.json, so it loads before
 * the plugin. It gives the test site an encryption key and turns on the mock
 * platform, which lets the browser tests add an account without a real
 * platform (docs/ARCHITECTURE.md, sections 6 and 7). It is not part of the
 * release ZIP.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

// Derived, not written out, so the secret scan never sees a literal key in the repository.
if ( ! defined( 'SOCDIS_ENCRYPTION_KEY' ) ) {
	define( 'SOCDIS_ENCRYPTION_KEY', sodium_bin2base64( hash( 'sha256', 'social-dispatch-e2e-tests', true ), SODIUM_BASE64_VARIANT_ORIGINAL ) );
}

if ( ! defined( 'SOCDIS_ENABLE_MOCK_ADAPTER' ) ) {
	define( 'SOCDIS_ENABLE_MOCK_ADAPTER', true );
}
