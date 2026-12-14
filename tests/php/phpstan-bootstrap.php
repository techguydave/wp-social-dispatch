<?php
/**
 * Constants PHPStan needs to know about but cannot see defined.
 *
 * The plugin file defines these at runtime with define(), which static analysis
 * does not execute. Values here are placeholders and are never used at runtime.
 *
 * @package SocialDispatch\Tests
 * @since   0.1.0
 */

declare( strict_types = 1 );

if ( ! defined( 'SOCDIS_VERSION' ) ) {
	define( 'SOCDIS_VERSION', '0.0.0' );
}
if ( ! defined( 'SOCDIS_PLUGIN_FILE' ) ) {
	define( 'SOCDIS_PLUGIN_FILE', dirname( __DIR__, 2 ) . '/social-dispatch.php' );
}
if ( ! defined( 'SOCDIS_PLUGIN_DIR' ) ) {
	define( 'SOCDIS_PLUGIN_DIR', dirname( __DIR__, 2 ) . '/' );
}
