<?php
/**
 * REST route for reading the audit log.
 *
 * See docs/ARCHITECTURE.md, section 9 and threat 19: only users with the
 * Administrator role may read the log (`socdis_view_audit`), and there is no
 * route that changes or removes an entry.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Rest;

use SocialDispatch\Access\MetaCapabilities;
use SocialDispatch\Audit\AuditLog;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The /audit route.
 *
 * @since 0.2.0
 */
final class AuditController extends Controller {

	/**
	 * The most entries one page returns.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	public const PAGE_MAX = 100;

	/**
	 * The most users the screen's user filter lists.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	public const USERS_MAX = 200;

	/**
	 * Builds the controller.
	 *
	 * @since 0.2.0
	 *
	 * @param AuditLog $audit The audit log.
	 */
	public function __construct(
		private readonly AuditLog $audit,
	) {
	}

	/**
	 * Permission callback: users with the Administrator role only.
	 *
	 * @since 0.2.0
	 *
	 * @return true|WP_Error True, or the uniform denial.
	 */
	public function can_view_audit(): bool|WP_Error {
		return current_user_can( MetaCapabilities::VIEW_AUDIT ) ? true : self::denied();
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
			'/audit',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'index' ),
				'permission_callback' => array( $this, 'can_view_audit' ),
				'args'                => array(
					'event'    => array( 'type' => 'string' ),
					'result'   => array(
						'type' => 'string',
						'enum' => AuditLog::RESULTS,
					),
					'account'  => array( 'type' => 'integer' ),
					'user'     => array( 'type' => 'integer' ),
					'platform' => array( 'type' => 'string' ),
					'orderby'  => array(
						'type'    => 'string',
						'enum'    => array_keys( AuditLog::SORTS ),
						'default' => 'time',
					),
					'order'    => array(
						'type'    => 'string',
						'enum'    => array( 'asc', 'desc' ),
						'default' => 'desc',
					),
					'page'     => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
					'per_page' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => self::PAGE_MAX,
						'default' => 50,
					),
				),
			)
		);
	}

	/**
	 * One page of the audit log, newest first unless another order is asked for.
	 *
	 * Entries were scrubbed of secrets when they were written (section 7), so
	 * the stored details are returned as they are.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response `entries`, `total`, `pages`, and `users`: who appears in the log, for the user filter.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response {
		$per_page = min( self::PAGE_MAX, max( 1, self::int_param( $request, 'per_page' ) ) );
		$found    = $this->audit->search(
			array(
				// Event names are lower-case letters, digits, dots and underscores (AuditLog::log), so anything else cannot match.
				'event'    => (string) preg_replace( '/[^a-z0-9_.]/', '', strtolower( self::string_param( $request, 'event' ) ) ),
				'result'   => self::string_param( $request, 'result' ),
				'account'  => self::int_param( $request, 'account' ),
				'user'     => self::int_param( $request, 'user' ),
				'platform' => sanitize_key( self::string_param( $request, 'platform' ) ),
			),
			self::string_param( $request, 'orderby' ),
			self::string_param( $request, 'order' ),
			max( 1, self::int_param( $request, 'page' ) ),
			$per_page
		);

		$entries = array();
		foreach ( $found['entries'] as $entry ) {
			$created_at = is_int( $entry['created_at'] ?? null ) ? $entry['created_at'] : null;
			$entries[]  = array( 'created_at' => TargetPresenter::date( $created_at ) ) + $entry;
		}

		return new WP_REST_Response(
			array(
				'entries' => $entries,
				'total'   => $found['total'],
				'pages'   => (int) ceil( $found['total'] / $per_page ),
				'users'   => $this->audit->users( self::USERS_MAX ),
			)
		);
	}
}
