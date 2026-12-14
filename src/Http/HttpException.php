<?php
/**
 * Raised when an outbound request is refused or fails.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Http;

/**
 * A policy refusal (host not allowed, private address, too many redirects,
 * response too large or of the wrong type) or a transport error.
 *
 * Messages are scrubbed and safe to show to administrators.
 *
 * @since 0.2.0
 */
final class HttpException extends \RuntimeException {

	/**
	 * The request was refused by the plugin's own rules; nothing was sent.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const POLICY = 'policy';

	/**
	 * The request could not be completed (DNS, TLS, timeout, connection).
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const TRANSPORT = 'transport';

	/**
	 * Builds the exception.
	 *
	 * @since 0.2.0
	 *
	 * @param string $kind    POLICY or TRANSPORT.
	 * @param string $message A safe message.
	 */
	public function __construct( public readonly string $kind, string $message ) {
		parent::__construct( $message );
	}
}
