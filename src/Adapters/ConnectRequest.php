<?php
/**
 * Input to a connect step.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters;

/**
 * What an AuthStrategy is given.
 *
 * @since 0.2.0
 */
final class ConnectRequest {

	/**
	 * Builds a request.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, string> $input        Form fields, or `code` from an OAuth callback. Secrets: never logged.
	 * @param string                $redirect_uri The fixed callback URL of this site for the platform.
	 * @param string                $state        The single-use state value.
	 * @param string                $verifier     The PKCE code verifier.
	 */
	public function __construct(
		#[\SensitiveParameter] private readonly array $input = array(),
		public readonly string $redirect_uri = '',
		public readonly string $state = '',
		#[\SensitiveParameter] public readonly string $verifier = '',
	) {
	}

	/**
	 * Reads one input field.
	 *
	 * @since 0.2.0
	 *
	 * @param string $name Field name.
	 * @return string Its trimmed value; empty when absent.
	 */
	public function input( string $name ): string {
		return trim( $this->input[ $name ] ?? '' );
	}

	/**
	 * The PKCE S256 challenge for the verifier.
	 *
	 * @since 0.2.0
	 *
	 * @return string Base64url, unpadded.
	 */
	public function challenge(): string {
		return rtrim( strtr( base64_encode( hash( 'sha256', $this->verifier, true ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE (RFC 7636) defines the challenge as base64url.
	}

	/**
	 * Hides the input from debug output.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, string> Only what is safe to print.
	 */
	public function __debugInfo(): array {
		return array( 'redirect_uri' => $this->redirect_uri );
	}
}
