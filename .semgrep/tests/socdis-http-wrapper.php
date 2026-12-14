<?php
// Fixture for .semgrep/rules/socdis-http-wrapper.yml.

// ruleid: socdis-http-outside-wrapper
wp_remote_get( 'https://graph.facebook.com/v27.0/me' );

// ruleid: socdis-http-outside-wrapper
wp_safe_remote_post( $url, array() );

// ruleid: socdis-http-outside-wrapper
$ch = curl_init( $url );

// ruleid: socdis-http-outside-wrapper
$body = file_get_contents( 'https://bsky.social/xrpc/x' );

// ruleid: socdis-http-outside-wrapper
$http = new WP_Http();

// ok: socdis-http-outside-wrapper
$local = file_get_contents( __DIR__ . '/data.json' );
