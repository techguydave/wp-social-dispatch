<?php
/**
 * REST routes for the global settings and the key rotation tool.
 *
 * See docs/ARCHITECTURE.md, sections 7 and 9: only `socdis_manage_settings`
 * holders may read or change the settings or re-encrypt stored credentials,
 * every change is audited, and no response ever holds a key or a credential
 * (threat 15).
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Rest;

use SocialDispatch\Audit\AuditLog;
use SocialDispatch\Crypto\Rotator;
use SocialDispatch\Events\Sources;
use SocialDispatch\Settings;
use SocialDispatch\Support\RateLimiter;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The /settings and /tools/rotate-key routes.
 *
 * @since 0.2.0
 */
final class SettingsController extends Controller {

	/**
	 * Builds the controller.
	 *
	 * @since 0.2.0
	 *
	 * @param Rotator     $rotator  Re-encrypts stored credentials.
	 * @param AuditLog    $audit    Audit log.
	 * @param RateLimiter $limiter  Per-user limits.
	 */
	public function __construct(
		private readonly Rotator $rotator,
		private readonly AuditLog $audit,
		private readonly RateLimiter $limiter,
	) {
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/settings',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'admins_get_all'           => array( 'type' => 'boolean' ),
						'audit_retention_days'     => array(
							'type'    => 'integer',
							'minimum' => Settings::RETENTION_MIN,
							'maximum' => Settings::RETENTION_MAX,
						),
						'remove_data_on_uninstall' => array( 'type' => 'boolean' ),
						'email_notifications'      => array( 'type' => 'boolean' ),
						'post_types'               => array(
							'type'     => 'array',
							'maxItems' => 50,
							'items'    => array( 'type' => 'string' ),
						),
						'event_window'             => array(
							'type'    => 'integer',
							'minimum' => Settings::WINDOW_MIN,
							'maximum' => Settings::WINDOW_MAX,
						),
					),
				),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/tools/rotate-key',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rotate_key' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
	}

	/**
	 * Shows the settings, the post types that can be chosen, and where the encryption keys stand.
	 *
	 * @since 0.2.0
	 *
	 * @return WP_REST_Response The settings.
	 */
	public function show(): WP_REST_Response {
		$types = array();
		foreach ( Settings::shareable_post_types() as $name => $label ) {
			$types[] = array(
				'name'  => $name,
				'label' => $label,
			);
		}
		return new WP_REST_Response(
			array(
				'settings'    => Settings::to_array(),
				'post_types'  => $types,
				// Since 1.6.0: which of the post types above belong to an events plugin, and to which, by post type.
				'event_types' => (object) Sources::shared()->post_types(),
				'limits'      => array(
					'audit_retention_min' => Settings::RETENTION_MIN,
					'audit_retention_max' => Settings::RETENTION_MAX,
					'event_window_min'    => Settings::WINDOW_MIN,
					'event_window_max'    => Settings::WINDOW_MAX,
				),
				// Counts and the kind of key in use; never a key, a key ID or a credential.
				'encryption'  => $this->rotator->status(),
			)
		);
	}

	/**
	 * Changes the settings that the request names.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error The settings after the change; 429 over the rate limit.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = get_current_user_id();
		if ( ! $this->limiter->allow( RateLimiter::SETTINGS, $user_id ) ) {
			$this->audit->log( 'rate_limited', 'denied', $user_id, null, null, null, array( 'bucket' => RateLimiter::SETTINGS ) );
			return self::too_many();
		}
		$input = array();
		foreach ( array_keys( Settings::to_array() ) as $name ) {
			if ( $request->has_param( $name ) ) {
				$input[ $name ] = $request->get_param( $name );
			}
		}
		$changed = Settings::update( $input );
		if ( array() !== $changed ) {
			// Nothing to flush: the resolver reads "managers hold every right" when it is built, once per request.
			$this->audit->log( 'settings.update', 'ok', $user_id, null, null, null, $changed );
		}
		return $this->show();
	}

	/**
	 * Re-encrypts every stored credential and app secret with the current key.
	 *
	 * @since 0.2.0
	 *
	 * @return WP_REST_Response|WP_Error The settings with `rotated` and `failed` counts; 409 without a usable key; 429 over the rate limit.
	 */
	public function rotate_key(): WP_REST_Response|WP_Error {
		$user_id = get_current_user_id();
		if ( ! $this->limiter->allow( RateLimiter::SETTINGS, $user_id ) ) {
			$this->audit->log( 'rate_limited', 'denied', $user_id, null, null, null, array( 'bucket' => RateLimiter::SETTINGS ) );
			return self::too_many();
		}
		if ( ! $this->rotator->status()['ready'] ) {
			return new WP_Error( 'socdis_no_key', __( 'Social Dispatch has no usable encryption key, so nothing can be re-encrypted. See the notice at the top of this screen.', 'social-dispatch' ), array( 'status' => 409 ) );
		}
		$result = $this->rotator->rotate();
		$this->audit->log( 'key.rotate', $result['failed'] > 0 ? 'error' : 'ok', $user_id, null, null, null, $result );

		$response = $this->show();
		$data     = $response->get_data();
		$response->set_data( ( is_array( $data ) ? $data : array() ) + $result );
		return $response;
	}
}
