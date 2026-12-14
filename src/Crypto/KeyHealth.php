<?php
/**
 * Reports the encryption key's state on the Site Health screen.
 *
 * See docs/ARCHITECTURE.md, section 7. A key derived from WordPress's salts
 * needs no setup, but changes when the salts do, and that makes every stored
 * credential unreadable. Site Health is where WordPress tells administrators
 * about risks like this, so the plugin's own screens stay free of a standing
 * notice.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Crypto;

/**
 * The "Social Dispatch encryption key" Site Health test.
 *
 * @since 0.2.0
 */
final class KeyHealth {

	/**
	 * The test's ID in Site Health.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const TEST_ID = 'socdis_encryption_key';

	/**
	 * Builds the test.
	 *
	 * @since 0.2.0
	 *
	 * @param KeyRing $keys The keys in use.
	 */
	public function __construct( private readonly KeyRing $keys ) {
	}

	/**
	 * Adds the test to Site Health's direct tests.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $tests Site Health's tests, from the `site_status_tests` filter.
	 * @return mixed The tests with this one added.
	 */
	public function add_test( mixed $tests ): mixed {
		if ( ! is_array( $tests ) ) {
			return $tests;
		}
		$direct = $tests['direct'] ?? array();
		if ( ! is_array( $direct ) ) {
			return $tests;
		}
		$direct[ self::TEST_ID ] = array(
			'label' => __( 'Social Dispatch encryption key', 'social-dispatch' ),
			'test'  => array( $this, 'result' ),
		);
		$tests['direct']         = $direct;
		return $tests;
	}

	/**
	 * Runs the test. Never includes a key, or anything derived from one.
	 *
	 * @since 0.2.0
	 *
	 * @return array{label: string, status: string, badge: array{label: string, color: string}, description: string, actions: string, test: string} The Site Health result.
	 */
	public function result(): array {
		$pin = __( 'To give Social Dispatch a key of its own, add a SOCDIS_ENCRYPTION_KEY line to wp-config.php holding 32 random bytes in base64. Credentials saved before that stay readable for as long as the security keys stay the same.', 'social-dispatch' );

		switch ( $this->keys->source() ) {
			case KeyRing::SOURCE_CONSTANT:
				$status      = 'good';
				$label       = __( 'Social Dispatch has its own encryption key', 'social-dispatch' );
				$description = __( 'Account credentials are encrypted with the SOCDIS_ENCRYPTION_KEY set in wp-config.php. Keep that line when you move or restore the site.', 'social-dispatch' );
				break;
			case KeyRing::SOURCE_SALTS:
				$status      = 'recommended';
				$label       = __( 'Social Dispatch derives its encryption key from the WordPress security keys', 'social-dispatch' );
				$description = __( 'Account credentials are encrypted with a key derived from LOGGED_IN_KEY and LOGGED_IN_SALT in wp-config.php. This needs no setup, but if those values are ever changed (some hosts and security plugins do this, as does "wp config shuffle-salts"), the stored credentials can no longer be read and every account has to be connected again.', 'social-dispatch' ) . ' ' . $pin;
				break;
			default:
				$status      = 'critical';
				$label       = __( 'Social Dispatch has no usable encryption key', 'social-dispatch' );
				$description = __( 'Accounts cannot be connected. Either SOCDIS_ENCRYPTION_KEY in wp-config.php is not a valid key, or it is not set and LOGGED_IN_KEY and LOGGED_IN_SALT are missing, too short, still the placeholder or copies of another security key.', 'social-dispatch' ) . ' ' . $pin;
		}

		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Security', 'social-dispatch' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'actions'     => '',
			'test'        => self::TEST_ID,
		);
	}
}
