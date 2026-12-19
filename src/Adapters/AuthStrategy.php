<?php
/**
 * How accounts on a platform are connected.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters;

/**
 * A way to connect accounts (docs/ARCHITECTURE.md, section 6).
 *
 * Kept apart from Adapter so a platform can gain a second way to connect
 * (Bluesky OAuth beside app passwords) without touching its publishing code.
 *
 * @since 0.2.0
 */
interface AuthStrategy {

	/**
	 * The user is sent to the platform and comes back with a code.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const OAUTH = 'oauth2';

	/**
	 * The user types credentials into a form on this site.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const FORM = 'form';

	/**
	 * Which kind of strategy this is.
	 *
	 * @since 0.2.0
	 *
	 * @return string OAUTH or FORM.
	 */
	public function type(): string;

	/**
	 * The form fields a FORM strategy needs.
	 *
	 * @since 0.2.0
	 *
	 * @return list<array{name: string, label: string, type: string, help: string, required: bool, choices?: array{needs: list<string>, button: string}}> Fields; `type` is "text", "password" or "url". Empty for OAUTH. Since 2.4.0 a field that can be picked from a list has `choices`: the fields the list needs and the button that asks for it; the strategy then implements ListsChoices.
	 */
	public function fields(): array;

	/**
	 * How to set this platform up, for the connect form.
	 *
	 * The same steps as the platform's section of
	 * docs/CONNECTING-ACCOUNTS.md, so nobody has to
	 * leave the screen to find them. Plain text only: the form escapes it.
	 *
	 * @since 0.2.0
	 *
	 * @return array{intro: string, steps: list<string>, notes: list<string>, link: array{url: string, label: string}|null} An introduction, numbered steps, closing notes, and a link to the page where the platform's developer app (or credential) is created, if there is one.
	 */
	public function setup(): array;

	/**
	 * Which stored app credentials an OAUTH strategy needs.
	 *
	 * @since 0.2.0
	 *
	 * @return string The AppCredentials key, such as "meta"; empty when none are needed.
	 */
	public function app(): string;

	/**
	 * One more setting an OAUTH strategy's app needs besides its ID and secret.
	 *
	 * It is not a secret: the connect form shows it again once saved.
	 *
	 * @since 0.2.0
	 *
	 * @return array{label: string, help: string}|null The field's label and help text, as plain text; null when the app needs only its ID and secret.
	 */
	public function app_config(): ?array;

	/**
	 * Where to send the user to approve access.
	 *
	 * @since 0.2.0
	 *
	 * @param ConnectRequest $request The redirect URI, state and PKCE challenge.
	 * @return string The platform's authorisation URL; empty for FORM.
	 *
	 * @throws ConnectException When the flow cannot start, with a message for the user.
	 */
	public function authorize_url( ConnectRequest $request ): string;

	/**
	 * Finishes connecting: checks the credentials or exchanges the code.
	 *
	 * @since 0.2.0
	 *
	 * @param ConnectRequest $request The form input, or the code with the redirect URI and verifier.
	 * @return list<ConnectedAccount> The accounts this gave access to.
	 *
	 * @throws ConnectException When it fails, with a message for the user.
	 */
	public function complete( ConnectRequest $request ): array;
}
