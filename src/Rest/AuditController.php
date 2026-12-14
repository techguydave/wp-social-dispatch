<?php
/**
 * REST route for reading the audit log.
 *
 * See docs/ARCHITECTURE.md, section 9 and threat 19: only
 * `socdis_manage_settings` holders may read the log, and there is no route
 * that changes or removes an entry.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Rest;

use SocialDispatch\Accounts\AccountRepository;
use SocialDispatch\Audit\AuditLog;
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
	 * Builds the controller.
	 *
	 * @since 0.2.0
	 *
	 * @param AuditLog          $audit    The audit log.
	 * @param AccountRepository $accounts Accounts, for their labels.
	 */
	public function __construct(
		private readonly AuditLog $audit,
		private readonly AccountRepository $accounts,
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
			'/audit',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'index' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'event'    => array( 'type' => 'string' ),
					'result'   => array(
						'type' => 'string',
						'enum' => AuditLog::RESULTS,
					),
					'account'  => array( 'type' => 'integer' ),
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
	 * One page of the audit log, newest first.
	 *
	 * Entries were scrubbed of secrets when they were written (section 7), so
	 * the stored details are returned as they are.
	 *
	 * @since 0.2.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response `entries`, `total` and `pages`.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response {
		$per_page = min( self::PAGE_MAX, max( 1, self::int_param( $request, 'per_page' ) ) );
		// Event names are lower-case letters, digits, dots and underscores (AuditLog::log), so anything else cannot match.
		$event  = (string) preg_replace( '/[^a-z0-9_.]/', '', strtolower( self::string_param( $request, 'event' ) ) );
		$found  = $this->audit->search( $event, self::string_param( $request, 'result' ), self::int_param( $request, 'account' ), max( 1, self::int_param( $request, 'page' ) ), $per_page );
		$labels = array();
		foreach ( $this->accounts->all() as $account ) {
			$labels[ $account->id ] = $account->label;
		}

		$entries = array();
		foreach ( $found['entries'] as $entry ) {
			$account_id = is_int( $entry['account_id'] ?? null ) ? $entry['account_id'] : 0;
			$created_at = is_int( $entry['created_at'] ?? null ) ? $entry['created_at'] : null;
			$entries[]  = array(
				'created_at'    => TargetPresenter::date( $created_at ),
				'account_label' => $labels[ $account_id ] ?? '',
			) + $entry;
		}

		return new WP_REST_Response(
			array(
				'entries' => $entries,
				'total'   => $found['total'],
				'pages'   => (int) ceil( $found['total'] / $per_page ),
			)
		);
	}
}
