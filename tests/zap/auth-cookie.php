<?php
/**
 * Prints a Cookie header value for the admin user, for the nightly ZAP scan.
 *
 * Run with `wp eval-file` inside the throwaway test environment. The session it
 * creates expires after two hours and the environment is destroyed after the scan.
 *
 * @package SocialDispatch\Tests
 * @since   0.1.0
 */

// No strict_types declaration: wp eval-file runs this through eval(), where it is not allowed.

$socdis_user = get_user_by( 'login', 'admin' );
if ( ! $socdis_user instanceof WP_User ) {
	exit( 1 );
}

// The cookie-name constants are defined at runtime from the site URL hash.
$socdis_auth_name      = defined( 'AUTH_COOKIE' ) ? constant( 'AUTH_COOKIE' ) : null;
$socdis_logged_in_name = defined( 'LOGGED_IN_COOKIE' ) ? constant( 'LOGGED_IN_COOKIE' ) : null;
if ( ! is_string( $socdis_auth_name ) || ! is_string( $socdis_logged_in_name ) ) {
	exit( 1 );
}

$socdis_expires = time() + 2 * HOUR_IN_SECONDS;
$socdis_token   = WP_Session_Tokens::get_instance( $socdis_user->ID )->create( $socdis_expires );

// WordPress URL-encodes these values when it sets the cookies; match that here.
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output for the scanner, not HTML.
echo 'SOCDIS_ZAP_COOKIE=' . $socdis_auth_name . '=' . rawurlencode( wp_generate_auth_cookie( $socdis_user->ID, $socdis_expires, 'auth', $socdis_token ) ) . '; ' . $socdis_logged_in_name . '=' . rawurlencode( wp_generate_auth_cookie( $socdis_user->ID, $socdis_expires, 'logged_in', $socdis_token ) ) . PHP_EOL;
