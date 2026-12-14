<?php
/**
 * Deliberately vulnerable code. Never loaded by the plugin.
 *
 * CI runs Psalm on this file with psalm-canary.xml and fails if Psalm does NOT
 * report these flows. That proves taint analysis is working, so a clean run on
 * the real code means something.
 *
 * @package SocialDispatch\Tests
 * @since   0.1.0
 */

declare( strict_types = 1 );

// phpcs:ignoreFile -- Intentionally insecure fixture.

echo $_GET['socdis_canary_html'];

global $wpdb;
$wpdb->query( 'SELECT * FROM wp_posts WHERE ID = ' . $_POST['socdis_canary_sql'] );

header( 'Location: ' . $_GET['socdis_canary_redirect'] );

wp_remote_get( $_GET['socdis_canary_ssrf'] );
