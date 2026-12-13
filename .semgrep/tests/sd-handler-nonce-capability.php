<?php
// Fixture for .semgrep/rules/sd-handler-nonce-capability.yml.

function sd_handle_ok() {
	if ( ! check_admin_referer( 'sd_save' ) || ! current_user_can( 'sd_manage_settings' ) ) {
		wp_die();
	}
	// ok: sd-handler-missing-nonce, sd-handler-missing-capability
	$value = sanitize_text_field( wp_unslash( $_POST['value'] ?? '' ) );
}

function sd_handle_ajax_ok() {
	check_ajax_referer( 'sd_ajax' );
	if ( ! current_user_can( 'sd_manage_settings' ) ) {
		wp_send_json_error();
	}
	// ok: sd-handler-missing-nonce, sd-handler-missing-capability
	$value = absint( $_POST['id'] ?? 0 );
}

function sd_handle_no_nonce() {
	if ( ! current_user_can( 'sd_manage_settings' ) ) {
		wp_die();
	}
	// ruleid: sd-handler-missing-nonce
	$value = absint( $_GET['id'] ?? 0 );
}

function sd_handle_no_cap() {
	check_admin_referer( 'sd_save' );
	// ruleid: sd-handler-missing-capability
	$value = absint( $_REQUEST['id'] ?? 0 );
}

class SD_Handler {
	public function handle() {
		// ruleid: sd-handler-missing-nonce, sd-handler-missing-capability
		$file = $_FILES['upload'];
	}
}
