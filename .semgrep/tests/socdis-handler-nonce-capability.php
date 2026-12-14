<?php
// Fixture for .semgrep/rules/socdis-handler-nonce-capability.yml.

function socdis_handle_ok() {
	if ( ! check_admin_referer( 'socdis_save' ) || ! current_user_can( 'socdis_manage_settings' ) ) {
		wp_die();
	}
	// ok: socdis-handler-missing-nonce, socdis-handler-missing-capability
	$value = sanitize_text_field( wp_unslash( $_POST['value'] ?? '' ) );
}

function socdis_handle_ajax_ok() {
	check_ajax_referer( 'socdis_ajax' );
	if ( ! current_user_can( 'socdis_manage_settings' ) ) {
		wp_send_json_error();
	}
	// ok: socdis-handler-missing-nonce, socdis-handler-missing-capability
	$value = absint( $_POST['id'] ?? 0 );
}

function socdis_handle_no_nonce() {
	if ( ! current_user_can( 'socdis_manage_settings' ) ) {
		wp_die();
	}
	// ruleid: socdis-handler-missing-nonce
	$value = absint( $_GET['id'] ?? 0 );
}

function socdis_handle_no_cap() {
	check_admin_referer( 'socdis_save' );
	// ruleid: socdis-handler-missing-capability
	$value = absint( $_REQUEST['id'] ?? 0 );
}

class SOCDIS_Handler {
	public function handle() {
		// ruleid: socdis-handler-missing-nonce, socdis-handler-missing-capability
		$file = $_FILES['upload'];
	}
}
