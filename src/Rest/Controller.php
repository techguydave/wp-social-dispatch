<?php
/**
 * Shared behaviour of the plugin's REST controllers.
 *
 * See docs/ARCHITECTURE.md, section 9: every route lives under
 * `social-dispatch/v1`, has a real permission callback, and answers a missing
 * object and a forbidden one with the same 403 (section 4.4, uniform denial).
 * It also holds the schema and the reader of the content hashes that
 * requests send back since 2.0.0 (threat 6).
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Rest;

use SocialDispatch\Access\MetaCapabilities;
use SocialDispatch\Plugin;
use SocialDispatch\Workflow\Outcome;
use WP_Error;
use WP_REST_Request;

/**
 * Base class: the namespace, permission callbacks, and the error shapes.
 *
 * @since 0.2.0
 */
abstract class Controller {

	/**
	 * The REST namespace.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const REST_NAMESPACE = 'social-dispatch/v1';

	/**
	 * Registers this controller's routes. Called on `rest_api_init`.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	abstract public function register_routes(): void;

	/**
	 * Permission callback: any user who may use the plugin at all.
	 *
	 * Users with no grants get 403 from every route (section 4.4). Routes that
	 * take an object ID check that object again in their handler.
	 *
	 * @since 0.2.0
	 *
	 * @return true|WP_Error True, or the uniform denial.
	 */
	public function can_use(): bool|WP_Error {
		return current_user_can( MetaCapabilities::USE_PLUGIN ) ? true : self::denied();
	}

	/**
	 * Permission callback: settings managers only.
	 *
	 * @since 0.2.0
	 *
	 * @return true|WP_Error True, or the uniform denial.
	 */
	public function can_manage(): bool|WP_Error {
		return current_user_can( Plugin::CAP_MANAGE_SETTINGS ) ? true : self::denied();
	}

	/**
	 * The one answer for "does not exist" and "not allowed".
	 *
	 * @since 0.2.0
	 *
	 * @return WP_Error A 403, or a 401 for a logged-out request.
	 */
	public static function denied(): WP_Error {
		return new WP_Error( 'socdis_forbidden', __( 'Sorry, you are not allowed to do that.', 'social-dispatch' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * The answer when a per-user rate limit is exceeded.
	 *
	 * @since 0.2.0
	 *
	 * @return WP_Error A 429.
	 */
	public static function too_many(): WP_Error {
		return new WP_Error( 'socdis_rate_limited', __( 'Too many requests. Wait a minute and try again.', 'social-dispatch' ), array( 'status' => 429 ) );
	}

	/**
	 * Turns a refused Workflow outcome into a REST error.
	 *
	 * @since 0.2.0
	 *
	 * @param Outcome $outcome A refusal.
	 * @return WP_Error 403 for denied, 409 for a wrong state or a lost race, 422 for a failed guard.
	 */
	public static function refusal( Outcome $outcome ): WP_Error {
		switch ( $outcome->status ) {
			case Outcome::INVALID_STATE:
				return new WP_Error( 'socdis_invalid_state', __( 'That is not possible in the current state. Reload and try again.', 'social-dispatch' ), array( 'status' => 409 ) );
			case Outcome::CONFLICT:
				return new WP_Error( 'socdis_conflict', __( 'Someone else changed this first. Reload and try again.', 'social-dispatch' ), array( 'status' => 409 ) );
			case Outcome::GUARD_FAILED:
				return new WP_Error(
					'socdis_guard_failed',
					self::reason_message( $outcome->reason ?? '', $outcome->detail ),
					array(
						'status' => 422,
						'reason' => $outcome->reason,
					)
				);
			default:
				return self::denied();
		}
	}

	/**
	 * A sentence for a Workflow refusal reason.
	 *
	 * @since 0.2.0
	 *
	 * @param string      $reason The machine-readable reason.
	 * @param string|null $detail The validator's own message, for invalid content.
	 * @return string The translated message.
	 */
	public static function reason_message( string $reason, ?string $detail = null ): string {
		switch ( $reason ) {
			case 'content_invalid':
				return $detail ?? __( 'The content is not valid.', 'social-dispatch' );
			case 'comment_required':
				return __( 'A comment is required when rejecting.', 'social-dispatch' );
			case 'time_in_past':
				return __( 'Choose a time in the future.', 'social-dispatch' );
			case 'content_changed':
				return __( 'The content changed after it was authorised. Withdraw it and send it for approval again.', 'social-dispatch' );
			case 'content_not_as_seen':
				return __( 'The content changed after you opened it. Check it as it is now, then try again.', 'social-dispatch' );
			case 'confirmation_required':
				return __( 'Confirm that the live post should be deleted and posted again.', 'social-dispatch' );
			case 'attempts_exhausted':
				return __( 'No retries are left.', 'social-dispatch' );
			case 'still_on_platform':
				return __( 'Part of this is already on the platform. Share it again, then delete it from the platform, before you take the account off.', 'social-dispatch' );
			default:
				return __( 'That is not possible right now.', 'social-dispatch' );
		}
	}

	/**
	 * The schema of a content hash, as a target's `content_hash` gives it.
	 *
	 * @since 2.0.0
	 *
	 * @return array{type: string, pattern: string} The argument's schema.
	 */
	protected static function hash_schema(): array {
		return array(
			'type'    => 'string',
			'pattern' => '^[a-f0-9]{64}$',
		);
	}

	/**
	 * The schema of content hashes for several targets: an object of target ID to hash.
	 *
	 * @since 2.0.0
	 *
	 * @return array{type: string, additionalProperties: array{type: string, pattern: string}} The argument's schema.
	 */
	protected static function hashes_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => self::hash_schema(),
		);
	}

	/**
	 * Reads the content hashes a request names for several targets.
	 *
	 * @since 2.0.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @param string          $name    The parameter.
	 * @return array<int, string> Hash by target ID; empty when none were named.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	protected static function hashes_param( WP_REST_Request $request, string $name ): array {
		$value  = $request->get_param( $name );
		$hashes = array();
		foreach ( is_array( $value ) ? $value : array() as $id => $hash ) {
			if ( is_numeric( $id ) && is_string( $hash ) && '' !== $hash ) {
				$hashes[ absint( $id ) ] = $hash;
			}
		}
		return $hashes;
	}

	/**
	 * Reads a positive integer parameter.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @param string          $name    The parameter.
	 * @return int The value, or 0 when missing or not a positive integer.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	protected static function int_param( WP_REST_Request $request, string $name ): int {
		$value = $request->get_param( $name );
		return is_numeric( $value ) ? absint( $value ) : 0;
	}

	/**
	 * Reads a string parameter.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @param string          $name    The parameter.
	 * @return string The value, or '' when missing or not a string.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	protected static function string_param( WP_REST_Request $request, string $name ): string {
		$value = $request->get_param( $name );
		return is_string( $value ) ? $value : '';
	}

	/**
	 * Reads a time parameter given as an RFC 3339 date-time.
	 *
	 * Times travel as UTC date-times and are shown in the site timezone by the
	 * screens (section 5, scheduling).
	 *
	 * @since 0.2.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @param string          $name    The parameter.
	 * @return int|null Unix time, or null when missing or not a date-time.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	protected static function time_param( WP_REST_Request $request, string $name ): ?int {
		$value = $request->get_param( $name );
		if ( ! is_string( $value ) || '' === $value ) {
			return null;
		}
		$time = rest_parse_date( $value );
		return false === $time ? null : $time;
	}
}
