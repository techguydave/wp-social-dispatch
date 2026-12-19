<?php
/**
 * Test-only mail capture for the end-to-end environment.
 *
 * Copied into wp-content/mu-plugins by .github/scripts/start-e2e-site.sh and
 * mapped there by .wp-env.test.json. Nothing is really sent: each email is
 * kept as one line of JSON in wp-content/socdis-e2e-mail.jsonl, and an
 * administrator reads them back through GET /socdis-e2e/v1/mail, so a browser
 * test can check who was told what. It is not part of the release ZIP.
 *
 * @package SocialDispatch\Tests
 * @since   2.1.1
 */

declare( strict_types = 1 );

add_filter(
	'pre_wp_mail',
	/**
	 * Writes one line of JSON per email and tells WordPress it was sent.
	 *
	 * @since 2.1.1
	 *
	 * @param mixed $sent  What an earlier filter decided (unused).
	 * @param mixed $email The email: to, subject, message, headers and attachments.
	 * @return bool Always true, so WordPress sends nothing itself.
	 */
	static function ( mixed $sent, mixed $email ): bool {
		unset( $sent );
		$email = is_array( $email ) ? $email : array();
		$line  = wp_json_encode(
			array(
				'to'      => $email['to'] ?? '',
				'subject' => $email['subject'] ?? '',
				'message' => $email['message'] ?? '',
			)
		);

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A test site's log; WP_Filesystem cannot append under a lock.
		file_put_contents( WP_CONTENT_DIR . '/socdis-e2e-mail.jsonl', $line . "\n", FILE_APPEND | LOCK_EX );

		return true;
	},
	10,
	2
);

add_action(
	'rest_api_init',
	/**
	 * Registers the route the browser tests read the kept emails from.
	 *
	 * @since 2.1.1
	 */
	static function (): void {
		register_rest_route(
			'socdis-e2e/v1',
			'/mail',
			array(
				'methods'             => 'GET',
				'permission_callback' => static fn (): bool => current_user_can( 'manage_options' ),
				'callback'            =>
					/**
					 * Answers with every email kept so far, oldest first.
					 *
					 * @since 2.1.1
					 *
					 * @return list<mixed> The emails.
					 */
					static function (): array {
						$file  = WP_CONTENT_DIR . '/socdis-e2e-mail.jsonl';
						$lines = is_readable( $file ) ? file( $file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) : array();

						return array_values( array_map( static fn ( string $line ): mixed => json_decode( $line, true ), false === $lines ? array() : $lines ) );
					},
			)
		);
	}
);
