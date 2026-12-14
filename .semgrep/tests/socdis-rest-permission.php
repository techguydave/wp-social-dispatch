<?php
// Fixture for .semgrep/rules/socdis-rest-permission.yml.

// ruleid: socdis-rest-route-permission-callback
register_rest_route( 'socdis/v1', '/a', array( 'methods' => 'GET', 'callback' => 'socdis_a' ) );

// ruleid: socdis-rest-route-permission-callback
register_rest_route( 'socdis/v1', '/b', array( 'methods' => 'GET', 'callback' => 'socdis_b', 'permission_callback' => '__return_true' ) );

// ruleid: socdis-rest-route-permission-callback
register_rest_route( 'socdis/v1', '/c', array( 'methods' => 'GET', 'callback' => 'socdis_c', 'permission_callback' => fn() => true ) );

register_rest_route(
	'socdis/v1',
	'/d',
	array(
		array( 'methods' => 'GET', 'callback' => 'socdis_d', 'permission_callback' => 'socdis_can_read' ),
		// ruleid: socdis-rest-route-permission-callback
		array( 'methods' => 'POST', 'callback' => 'socdis_d_post' ),
	)
);

// ok: socdis-rest-route-permission-callback
register_rest_route( 'socdis/v1', '/e', array( 'methods' => 'GET', 'callback' => 'socdis_e', 'permission_callback' => array( $this, 'can_read' ) ) );

// ruleid: socdis-rest-route-permission-callback
register_rest_route( 'socdis/v1', '/f', array( 'methods' => 'GET', 'callback' => 'socdis_f', 'permission_callback' => static function (): bool { return true; } ) );

// ok: socdis-rest-route-permission-callback
register_rest_route( 'socdis/v1', '/g', array( 'methods' => 'GET', 'callback' => 'socdis_g', 'permission_callback' => static fn(): bool => current_user_can( 'socdis_manage_settings' ) ) );
