<?php
/**
 * Removes secrets from text bound for logs, errors and notices.
 *
 * See docs/ARCHITECTURE.md, section 7 and threat 15: everything written to the
 * audit log, `last_error`, admin notices or the debug log passes through here.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Crypto;

/**
 * Replaces known token shapes and every registered secret value with "[redacted]".
 *
 * @since 0.2.0
 */
final class Scrubber {

	/**
	 * Secret values seen in this request, longest first when used.
	 *
	 * @since 0.2.0
	 * @var array<string, true>
	 */
	private array $known = array();

	/**
	 * The request-wide instance, which decrypted credentials register with.
	 *
	 * @since 0.2.0
	 * @var Scrubber|null
	 */
	private static ?Scrubber $shared = null;

	/**
	 * Returns the request-wide instance.
	 *
	 * @since 0.2.0
	 *
	 * @return Scrubber The instance.
	 */
	public static function shared(): Scrubber {
		if ( null === self::$shared ) {
			self::$shared = new self();
		}
		return self::$shared;
	}

	/**
	 * Remembers a secret value so it is removed wherever it appears.
	 *
	 * Values shorter than 6 characters are ignored: removing them would mangle
	 * ordinary text without protecting anything real.
	 *
	 * @since 0.2.0
	 *
	 * @param Secret $secret The secret.
	 * @return void
	 */
	public function register( Secret $secret ): void {
		$value = $secret->reveal();
		if ( strlen( $value ) >= 6 ) {
			$this->known[ $value ] = true;
		}
	}

	/**
	 * Scrubs a string.
	 *
	 * @since 0.2.0
	 *
	 * @param string $text The text.
	 * @return string The text without secrets.
	 */
	public function scrub( string $text ): string {
		$values = array_map( 'strval', array_keys( $this->known ) );
		usort(
			$values,
			static function ( string $a, string $b ): int {
				return strlen( $b ) <=> strlen( $a );
			}
		);
		foreach ( $values as $value ) {
			$text = str_replace( $value, Secret::REDACTED, $text );
		}

		foreach ( self::patterns() as $pattern => $replacement ) {
			$scrubbed = preg_replace( $pattern, $replacement, $text );
			if ( null !== $scrubbed ) {
				$text = $scrubbed;
			}
		}
		return $text;
	}

	/**
	 * Scrubs every string in a nested array; keys that name secrets lose their values.
	 *
	 * @since 0.2.0
	 *
	 * @param array<array-key, mixed> $data The data.
	 * @return array<array-key, mixed> The scrubbed data.
	 */
	public function scrub_array( array $data ): array {
		$clean = array();
		foreach ( $data as $key => $value ) {
			if ( is_string( $key ) && self::is_secret_key( $key ) ) {
				$clean[ $key ] = Secret::REDACTED;
			} elseif ( is_array( $value ) ) {
				$clean[ $key ] = $this->scrub_array( $value );
			} elseif ( is_string( $value ) ) {
				$clean[ $key ] = $this->scrub( $value );
			} elseif ( is_object( $value ) ) {
				// Objects could hide secrets in properties a scrubber cannot see; keep only their class.
				$clean[ $key ] = $value instanceof Secret ? Secret::REDACTED : '[object ' . get_class( $value ) . ']';
			} else {
				$clean[ $key ] = $value;
			}
		}
		return $clean;
	}

	/**
	 * Whether an array key names a secret.
	 *
	 * @since 0.2.0
	 *
	 * @param string $key The key.
	 * @return bool True for keys such as "access_token", "appPassword" or the header name "x-rwgps-api-key".
	 */
	public static function is_secret_key( string $key ): bool {
		return 1 === preg_match( '/(?:token|secret|password|jwt|authorization|cookie|credential|api[_-]?key|signature)/i', $key );
	}

	/**
	 * Token shapes and their replacements.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, string> Regular expressions mapped to replacements.
	 */
	private static function patterns(): array {
		$r = Secret::REDACTED;
		return array(
			// Discord webhook URLs: keep the ID, drop the token.
			'#(discord(?:app)?\.com/api(?:/v\d+)?/webhooks/\d+/)[A-Za-z0-9_\-]+#i' => '$1' . $r,
			// Query parameters and JSON or form fields that carry secrets.
			'/((?:access_token|refresh_token|auth_token|bot_token|api[_-]key|client_secret|app_secret|appsecret_proof|fb_exchange_token|code_verifier|password|accessJwt|refreshJwt)["\']?\s*[=:]\s*["\']?)[^"\'&\s,}]+/i' => '$1' . $r,
			'/(Bearer\s+)[A-Za-z0-9._~+\/=\-]+/i'   => '$1' . $r,
			// Discord bot tokens: three runs of URL-safe characters joined by dots (since 2.0.0).
			'/\b[A-Za-z0-9_\-]{20,40}\.[A-Za-z0-9_\-]{4,12}\.[A-Za-z0-9_\-]{20,80}/' => $r,
			// JSON Web Tokens (Bluesky sessions).
			'/\beyJ[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]*/' => $r,
			// Meta user, Page and system-user tokens; Threads tokens.
			'/\b(?:EAA|EAAB|EAAG)[A-Za-z0-9]{20,}/' => $r,
			'/\bTH[A-Za-z0-9_\-]{40,}/'             => $r,
			// Bluesky app passwords.
			'/\b[a-z0-9]{4}-[a-z0-9]{4}-[a-z0-9]{4}-[a-z0-9]{4}\b/' => $r,
		);
	}
}
