<?php
// Fixture for .semgrep/rules/socdis-prefix.yml.

// ruleid: socdis-prefix-global-function
function social_dispatch_helper() {}

// ok: socdis-prefix-global-function
function socdis_helper() {}

class SOCDIS_Thing {
	// ok: socdis-prefix-global-function
	public function helper() {}
}

// ruleid: socdis-prefix-constant
define( 'DISPATCH_KEY', 'x' );

// ok: socdis-prefix-constant
define( 'SOCDIS_KEY', 'x' );

// ruleid: socdis-prefix-hook
do_action( 'dispatch_sent', 1 );

// ok: socdis-prefix-hook
$value = apply_filters( 'socdis_allowed_hosts', array() );

// ruleid: socdis-prefix-option
update_option( 'dispatch_settings', array() );

// ok: socdis-prefix-option
get_option( 'socdis_settings' );

// ruleid: socdis-prefix-option
as_schedule_single_action( time(), 'send_target', array() );

// ruleid: socdis-prefix-meta-key
update_post_meta( 1, 'dispatch_state', 'x' );

// ruleid: socdis-prefix-meta-key
delete_user_meta( 1, 'dispatch_notices' );

// ok: socdis-prefix-meta-key
update_post_meta( 1, '_socdis_state', 'x' );

// ruleid: socdis-prefix-meta-key-read
get_post_meta( 1, '_event_start', true );

// ok: socdis-prefix-meta-key-read
get_post_meta( 1, '_socdis_state', true );

// ruleid: socdis-prefix-option
wp_schedule_event( time(), 'hourly', 'health_check' );

// ok: socdis-prefix-option
as_schedule_recurring_action( time(), 3600, 'socdis_health_check' );
