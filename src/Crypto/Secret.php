<?php
/**
 * A wrapper that keeps a secret out of logs, output and JSON.
 *
 * Threat model, threat 15 (docs/ARCHITECTURE.md, section 7).
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Crypto;

/**
 * Holds a token, password or key; every accidental way of printing it shows "[redacted]".
 *
 * @since 0.2.0
 */
final class Secret implements \JsonSerializable, \Stringable {

	/**
	 * What every printing path shows instead of the value.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const REDACTED = '[redacted]';

	/**
	 * Wraps a value.
	 *
	 * @since 0.2.0
	 *
	 * @param string $value The secret.
	 */
	public function __construct( #[\SensitiveParameter] private readonly string $value ) {
	}

	/**
	 * Returns the secret itself. Call only where it is sent to its platform.
	 *
	 * @since 0.2.0
	 *
	 * @return string The secret.
	 */
	public function reveal(): string {
		return $this->value;
	}

	/**
	 * Whether the secret is empty.
	 *
	 * @since 0.2.0
	 *
	 * @return bool True for an empty string.
	 */
	public function is_empty(): bool {
		return '' === $this->value;
	}

	/**
	 * String casts show the placeholder.
	 *
	 * @since 0.2.0
	 *
	 * @return string "[redacted]".
	 */
	public function __toString(): string {
		return self::REDACTED;
	}

	/**
	 * JSON encoding shows the placeholder.
	 *
	 * @since 0.2.0
	 *
	 * @return string "[redacted]".
	 */
	public function jsonSerialize(): string {
		return self::REDACTED;
	}

	/**
	 * Makes var_dump() and print_r() show the placeholder.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, string> The debug view.
	 */
	public function __debugInfo(): array {
		return array( 'value' => self::REDACTED );
	}

	/**
	 * Refuses serialisation, so the value cannot reach a cache or option in clear.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, mixed> Never returns.
	 * @throws \LogicException Always.
	 */
	public function __serialize(): array {
		return self::refuse();
	}

	/**
	 * Throws the serialisation refusal.
	 *
	 * @since 0.2.0
	 *
	 * @return never
	 * @throws \LogicException Always.
	 */
	private static function refuse(): never {
		throw new \LogicException( 'Secrets cannot be serialised.' );
	}
}
