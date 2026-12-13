<?php
// Fixture for .semgrep/rules/sd-http-wrapper.yml.

// ruleid: sd-http-outside-wrapper
wp_remote_get( 'https://graph.facebook.com/v27.0/me' );

// ruleid: sd-http-outside-wrapper
wp_safe_remote_post( $url, array() );

// ruleid: sd-http-outside-wrapper
$ch = curl_init( $url );

// ruleid: sd-http-outside-wrapper
$body = file_get_contents( 'https://bsky.social/xrpc/x' );

// ruleid: sd-http-outside-wrapper
$http = new WP_Http();

// ok: sd-http-outside-wrapper
$local = file_get_contents( __DIR__ . '/data.json' );
