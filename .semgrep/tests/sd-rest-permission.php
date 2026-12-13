<?php
// Fixture for .semgrep/rules/sd-rest-permission.yml.

// ruleid: sd-rest-route-permission-callback
register_rest_route( 'sd/v1', '/a', array( 'methods' => 'GET', 'callback' => 'sd_a' ) );

// ruleid: sd-rest-route-permission-callback
register_rest_route( 'sd/v1', '/b', array( 'methods' => 'GET', 'callback' => 'sd_b', 'permission_callback' => '__return_true' ) );

// ruleid: sd-rest-route-permission-callback
register_rest_route( 'sd/v1', '/c', array( 'methods' => 'GET', 'callback' => 'sd_c', 'permission_callback' => fn() => true ) );

register_rest_route(
	'sd/v1',
	'/d',
	array(
		array( 'methods' => 'GET', 'callback' => 'sd_d', 'permission_callback' => 'sd_can_read' ),
		// ruleid: sd-rest-route-permission-callback
		array( 'methods' => 'POST', 'callback' => 'sd_d_post' ),
	)
);

// ok: sd-rest-route-permission-callback
register_rest_route( 'sd/v1', '/e', array( 'methods' => 'GET', 'callback' => 'sd_e', 'permission_callback' => array( $this, 'can_read' ) ) );

// ruleid: sd-rest-route-permission-callback
register_rest_route( 'sd/v1', '/f', array( 'methods' => 'GET', 'callback' => 'sd_f', 'permission_callback' => static function (): bool { return true; } ) );

// ok: sd-rest-route-permission-callback
register_rest_route( 'sd/v1', '/g', array( 'methods' => 'GET', 'callback' => 'sd_g', 'permission_callback' => static fn(): bool => current_user_can( 'sd_manage_settings' ) ) );
