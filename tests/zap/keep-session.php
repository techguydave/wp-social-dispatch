<?php
/**
 * Must-use plugin loaded only in the nightly ZAP scan's WordPress.
 *
 * ZAP's spider follows every link, including "Log Out", which would end the
 * session the scan uses and leave the rest of the scan unauthenticated. This
 * sends logout requests back to the dashboard instead. It is mapped into the
 * test environment by .github/workflows/nightly.yml and never ships.
 *
 * @package SocialDispatch\Tests
 * @since   0.1.0
 */

declare( strict_types = 1 );

add_action(
	'login_form_logout',
	static function (): void {
		wp_safe_redirect( admin_url() );
		exit;
	}
);
