<?php
// Fixture for .semgrep/rules/sd-prefix.yml.

// ruleid: sd-prefix-global-function
function social_dispatch_helper() {}

// ok: sd-prefix-global-function
function sd_helper() {}

class SD_Thing {
	// ok: sd-prefix-global-function
	public function helper() {}
}

// ruleid: sd-prefix-constant
define( 'DISPATCH_KEY', 'x' );

// ok: sd-prefix-constant
define( 'SD_KEY', 'x' );

// ruleid: sd-prefix-hook
do_action( 'dispatch_sent', 1 );

// ok: sd-prefix-hook
$value = apply_filters( 'sd_allowed_hosts', array() );

// ruleid: sd-prefix-option
update_option( 'dispatch_settings', array() );

// ok: sd-prefix-option
get_option( 'sd_settings' );

// ruleid: sd-prefix-option
as_schedule_single_action( time(), 'send_target', array() );

// ruleid: sd-prefix-meta-key
update_post_meta( 1, 'dispatch_state', 'x' );

// ok: sd-prefix-meta-key
get_post_meta( 1, '_sd_state', true );

// ruleid: sd-prefix-option
wp_schedule_event( time(), 'hourly', 'health_check' );

// ok: sd-prefix-option
as_schedule_recurring_action( time(), 3600, 'sd_health_check' );
