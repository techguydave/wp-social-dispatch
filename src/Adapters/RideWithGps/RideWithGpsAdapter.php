<?php
/**
 * The Ride with GPS adapter.
 *
 * @package SocialDispatch
 * @since   2.0.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters\RideWithGps;

use SocialDispatch\Adapters\Adapter;
use SocialDispatch\Adapters\Api;
use SocialDispatch\Adapters\AuthStrategy;
use SocialDispatch\Adapters\Capabilities;
use SocialDispatch\Adapters\ConnectedAccount;
use SocialDispatch\Adapters\ConnectException;
use SocialDispatch\Adapters\Connection;
use SocialDispatch\Adapters\ConnectRequest;
use SocialDispatch\Adapters\Content;
use SocialDispatch\Adapters\Data;
use SocialDispatch\Adapters\Failure;
use SocialDispatch\Adapters\Multipart;
use SocialDispatch\Adapters\PublishResult;
use SocialDispatch\Adapters\Result;
use SocialDispatch\Adapters\Validator;
use SocialDispatch\Http\Requester;
use SocialDispatch\Http\Response;
use SocialDispatch\Targets\Target;

/**
 * Makes events on a Ride with GPS club account
 * (docs/PLATFORM-CAPABILITIES.md, "Ride with GPS").
 *
 * The account is a club's organization account. An administrator of the
 * club makes an API client and an authentication token on Ride with GPS and
 * pastes both here; they are stored encrypted and sent as the two headers
 * the API documents. An event can carry routes the club owns and one cover
 * image, sent as its banner.
 *
 * @since 2.0.0
 */
final class RideWithGpsAdapter implements Adapter, AuthStrategy {

	/**
	 * Platform slug.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	public const SLUG = 'ridewithgps';

	/**
	 * The only host requests are sent to.
	 *
	 * @since 2.0.0
	 * @var list<string>
	 */
	public const HOSTS = array( 'ridewithgps.com' );

	/**
	 * API base URL.
	 *
	 * @since 2.0.0
	 * @var string
	 */
	private const BASE = 'https://ridewithgps.com/api/v1/';

	/**
	 * Request helper.
	 *
	 * @since 2.0.0
	 * @var Api
	 */
	private readonly Api $api;

	/**
	 * Builds the adapter.
	 *
	 * @since 2.0.0
	 *
	 * @param Requester $http A client bound to HOSTS.
	 */
	public function __construct( Requester $http ) {
		$this->api = new Api( $http );
	}

	/**
	 * The platform's slug.
	 *
	 * @since 2.0.0
	 *
	 * @return string "ridewithgps".
	 */
	public function slug(): string {
		return self::SLUG;
	}

	/**
	 * The platform's name.
	 *
	 * @since 2.0.0
	 *
	 * @return string The name.
	 */
	public function name(): string {
		return __( 'Ride with GPS', 'social-dispatch' );
	}

	/**
	 * What Ride with GPS allows for an event.
	 *
	 * Its documentation states no length limits. The name is held to 255
	 * characters and the cover to 10 MiB so that a mistake is caught here
	 * with a clear message.
	 *
	 * @since 2.0.0
	 *
	 * @return Capabilities The limits; the text is the event's name.
	 */
	public function capabilities(): Capabilities {
		return new Capabilities(
			text_limit: 255,
			max_media: 1,
			image_types: array( 'image/jpeg', 'image/png' ),
			image_bytes: 10485760,
			can_edit: true,
			can_delete: true,
			events: true,
			event_routes: true,
		);
	}

	/**
	 * How these accounts connect: a form taking the API key and the authentication token.
	 *
	 * @since 2.0.0
	 *
	 * @return AuthStrategy This object.
	 */
	public function auth(): AuthStrategy {
		return $this;
	}

	/**
	 * The strategy type.
	 *
	 * @since 2.0.0
	 *
	 * @return string AuthStrategy::FORM.
	 */
	public function type(): string {
		return AuthStrategy::FORM;
	}

	/**
	 * The connect form's fields.
	 *
	 * @since 2.0.0
	 *
	 * @return list<array{name: string, label: string, type: string, help: string, required: bool}> The fields.
	 */
	public function fields(): array {
		return array(
			array(
				'name'     => 'api_key',
				'label'    => __( 'API key', 'social-dispatch' ),
				'type'     => 'password',
				'help'     => __( 'Shown on the page of your API client on Ride with GPS.', 'social-dispatch' ),
				'required' => true,
			),
			array(
				'name'     => 'auth_token',
				'label'    => __( 'Authentication token', 'social-dispatch' ),
				'type'     => 'password',
				'help'     => __( 'Made with "Create new Auth Token" on the same page. It gives full access to the club\'s account: treat it like a password.', 'social-dispatch' ),
				'required' => true,
			),
		);
	}

	/**
	 * How to set this platform up, as docs/CONNECTING-ACCOUNTS.md has it, for the connect form.
	 *
	 * @since 2.0.0
	 *
	 * @return array{intro: string, steps: list<string>, notes: list<string>, link: array{url: string, label: string}|null} The steps, in words for the site's administrator.
	 */
	public function setup(): array {
		return array(
			'intro' => __( 'Ride with GPS events are made on your club\'s organization account. An administrator of the club creates an API client and a token for it on Ride with GPS; no approval is needed.', 'social-dispatch' ),
			'steps' => array(
				__( 'Sign in to Ride with GPS as an administrator of the club and switch to the club\'s organization account.', 'social-dispatch' ),
				__( 'Open the API clients page and create an API client (any name). Its page shows the API key.', 'social-dispatch' ),
				__( 'Edit the API client and choose "Create new Auth Token". Copy the token it shows.', 'social-dispatch' ),
				__( 'Paste the API key and the token below and connect.', 'social-dispatch' ),
			),
			'notes' => array(
				__( 'This account makes events only, from the events of an events plugin such as Events Manager or The Events Calendar. Events are made public on Ride with GPS.', 'social-dispatch' ),
				__( 'Routes: give the IDs or addresses of routes when sharing an event. Only routes the club owns are attached; Ride with GPS leaves out any other without saying so.', 'social-dispatch' ),
				__( 'To disconnect for good, also delete the token or the API client on Ride with GPS.', 'social-dispatch' ),
			),
			'link'  => array(
				'url'   => 'https://ridewithgps.com/api/api_clients',
				'label' => __( 'Ride with GPS API clients', 'social-dispatch' ),
			),
		);
	}

	/**
	 * The app credentials needed: none are stored apart from the account's own.
	 *
	 * @since 2.0.0
	 *
	 * @return string Empty.
	 */
	public function app(): string {
		return '';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.0.0
	 */
	public function app_config(): ?array {
		return null;
	}

	/**
	 * Not an OAuth platform.
	 *
	 * @since 2.0.0
	 *
	 * @param ConnectRequest $request Unused.
	 * @return string Empty.
	 */
	public function authorize_url( ConnectRequest $request ): string {
		unset( $request );
		return '';
	}

	/**
	 * Checks the shape of the key and the token, then asks Ride with GPS whose they are.
	 *
	 * @since 2.0.0
	 *
	 * @param ConnectRequest $request The form input.
	 * @return list<ConnectedAccount> One account.
	 *
	 * @throws ConnectException With a message for the user.
	 */
	public function complete( ConnectRequest $request ): array {
		$key   = $request->input( 'api_key' );
		$token = $request->input( 'auth_token' );
		// Section 8: both are checked before anything is requested or stored, and neither can break out of a header.
		if ( 1 !== preg_match( '/\A[A-Za-z0-9_\-]{4,64}\z/', $key ) || 1 !== preg_match( '/\A[A-Za-z0-9_\-]{8,128}\z/', $token ) ) {
			throw new ConnectException( esc_html__( 'That does not look like a Ride with GPS API key and token. Copy both again from the page of your API client: each is one run of letters and digits.', 'social-dispatch' ) );
		}

		$response = $this->api->send( 'GET', self::BASE . 'users/current.json', array( 'headers' => self::headers( $key, $token ) ) );
		if ( $response instanceof Failure ) {
			// The message is escaped where it is shown.
			$error = ConnectException::from( $response );
			throw $error;
		}
		$user = Data::arr( $response->json(), 'user' );
		$id   = Data::str( $user, 'id' );
		if ( ! $response->ok() || 1 !== preg_match( '/\A\d{1,18}\z/', $id ) ) {
			throw new ConnectException( esc_html__( 'Ride with GPS does not accept that API key and token. Create a new token on the page of your API client and paste both again.', 'social-dispatch' ) );
		}

		$name = Data::str( $user, 'name' );
		return array(
			new ConnectedAccount(
				$id,
				'' === $name ? __( 'Ride with GPS account', 'social-dispatch' ) : $name,
				array(
					'api_key'    => $key,
					'auth_token' => $token,
				)
			),
		);
	}

	/**
	 * Checks an event against what Ride with GPS takes.
	 *
	 * @since 2.0.0
	 *
	 * @param Content $content The content.
	 * @return list<string> Problems.
	 */
	public function validate( Content $content ): array {
		return Validator::event_problems( $content, $this->capabilities() );
	}

	/**
	 * Makes one event.
	 *
	 * @since 2.0.0
	 *
	 * @param Content    $content    The content, with the event on one of its dates.
	 * @param Connection $connection The account.
	 * @return PublishResult Done or failed; Ride with GPS never leaves an event pending.
	 */
	public function publish( Content $content, Connection $connection ): PublishResult {
		$response = $this->save( 'POST', self::BASE . 'events.json', $content, $connection, true );
		if ( $response instanceof Failure ) {
			return PublishResult::failed( $response );
		}
		$event = Data::arr( $response->json(), 'event' );
		$id    = Data::str( $event, 'id' );
		if ( ! $response->ok() || 1 !== preg_match( '/\A\d{1,18}\z/', $id ) ) {
			return PublishResult::failed( self::failure( $response ) );
		}
		$url = Data::str( $event, 'html_url' );
		// Only the platform's own address is kept as the link to the event.
		return PublishResult::done( $id, str_starts_with( $url, 'https://ridewithgps.com/' ) ? $url : 'https://ridewithgps.com/events/' . $id );
	}

	/**
	 * Nothing to poll: Ride with GPS makes an event in one call.
	 *
	 * @since 2.0.0
	 *
	 * @param Target     $target     The target.
	 * @param Connection $connection The account.
	 * @return PublishResult A permanent failure.
	 */
	public function poll_status( Target $target, Connection $connection ): PublishResult {
		unset( $target, $connection );
		return PublishResult::failed( Failure::permanent( __( 'Ride with GPS has no pending events to check.', 'social-dispatch' ) ) );
	}

	/**
	 * Changes one event: its name, description, place, times, cover and, when any are given, routes.
	 *
	 * Its visibility is left as it is on Ride with GPS, and so are its
	 * routes when the target names none, so a change made there by hand
	 * survives an update from WordPress.
	 *
	 * @since 2.0.0
	 *
	 * @param Target     $target     The target, pointing at the event.
	 * @param Content    $content    The new content.
	 * @param Connection $connection The account.
	 * @return Result Success or failure.
	 */
	public function edit( Target $target, Content $content, Connection $connection ): Result {
		$response = $this->save( 'PUT', $this->event_url( $target ), $content, $connection, false );
		if ( $response instanceof Failure ) {
			return Result::failed( $response );
		}
		return $response->ok() ? Result::ok() : Result::failed( self::failure( $response ) );
	}

	/**
	 * Deletes one event.
	 *
	 * @since 2.0.0
	 *
	 * @param Target     $target     The target, pointing at the event.
	 * @param Connection $connection The account.
	 * @return Result Success, also when the event was already gone.
	 */
	public function delete( Target $target, Connection $connection ): Result {
		$response = $this->api->send( 'DELETE', $this->event_url( $target ), array( 'headers' => self::headers( $connection->credential( 'api_key' ), $connection->credential( 'auth_token' ) ) ) );
		if ( $response instanceof Failure ) {
			return Result::failed( $response );
		}
		return $response->ok() || 404 === $response->status ? Result::ok() : Result::failed( self::failure( $response ) );
	}

	/**
	 * Checks that the key and the token still work.
	 *
	 * @since 2.0.0
	 *
	 * @param Connection $connection The account.
	 * @return Result Success or failure.
	 */
	public function check_health( Connection $connection ): Result {
		$response = $this->api->send( 'GET', self::BASE . 'users/current.json', array( 'headers' => self::headers( $connection->credential( 'api_key' ), $connection->credential( 'auth_token' ) ) ) );
		if ( $response instanceof Failure ) {
			return Result::failed( $response );
		}
		return $response->ok() ? Result::ok() : Result::failed( self::failure( $response ) );
	}

	/**
	 * Sends an event, as JSON, or as a form upload when it has a cover image.
	 *
	 * @since 2.0.0
	 *
	 * @param string     $method     "POST" to make the event, "PUT" to change it.
	 * @param string     $url        The endpoint.
	 * @param Content    $content    The content.
	 * @param Connection $connection The account.
	 * @param bool       $create     Whether the event is being made, which sets what an update leaves alone.
	 * @return Response|Failure The response, or why none came.
	 */
	private function save( string $method, string $url, Content $content, Connection $connection, bool $create ): Response|Failure {
		$fields = self::fields_of( $content, $create );
		if ( null === $fields ) {
			return Failure::permanent( __( 'This account makes events only.', 'social-dispatch' ) );
		}
		$headers = self::headers( $connection->credential( 'api_key' ), $connection->credential( 'auth_token' ) );
		$cover   = $content->images()[0] ?? null;
		if ( null === $cover ) {
			return $this->api->json( $method, $url, array( 'event' => $fields ), $headers );
		}
		$bytes = file_get_contents( $cover->path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local Media Library file, not a URL.
		if ( false === $bytes ) {
			/* translators: %s: file name. */
			return Failure::permanent( sprintf( __( '%s could not be read from the Media Library.', 'social-dispatch' ), $cover->filename() ) );
		}
		// A file travels in a form, where every value is text and a list is repeated under `name[]`.
		$form = array();
		foreach ( $fields as $name => $value ) {
			$form[ 'event[' . $name . ']' ] = is_array( $value ) ? array_map( 'strval', $value ) : ( is_bool( $value ) ? ( $value ? 'true' : 'false' ) : (string) $value );
		}
		$encoded = Multipart::build(
			$form,
			array(
				'event[banner]' => array(
					'filename' => $cover->filename(),
					'mime'     => $cover->mime,
					'bytes'    => $bytes,
				),
			),
			'',
			''
		);
		return $this->api->send(
			$method,
			$url,
			array(
				'headers' => array( 'Content-Type' => $encoded['content_type'] ) + $headers,
				'body'    => $encoded['body'],
				'upload'  => true,
			)
		);
	}

	/**
	 * The event's fields as Ride with GPS names them.
	 *
	 * @since 2.0.0
	 *
	 * @param Content $content The content.
	 * @param bool    $create  Whether the event is being made.
	 * @return array<string, string|float|list<int>>|null The fields; null when the content is not an event.
	 */
	private static function fields_of( Content $content, bool $create ): ?array {
		$event = $content->event;
		if ( null === $event ) {
			return null;
		}
		$start  = $event->local( $event->start );
		$end    = $event->local( max( $event->start, $event->end ) );
		$fields = array(
			'name'        => trim( $content->text ),
			'description' => $content->event_description(),
			'location'    => $event->location,
			'start_date'  => $start->format( 'Y-m-d' ),
			'start_time'  => $start->format( 'H:i' ),
			'end_date'    => $end->format( 'Y-m-d' ),
			'end_time'    => $end->format( 'H:i' ),
		);
		// Ride with GPS knows zones by name; an event stored with a bare offset keeps the account's own zone.
		if ( 'UTC' === $event->timezone || str_contains( $event->timezone, '/' ) ) {
			$fields['time_zone'] = $event->timezone;
		}
		if ( null !== $event->lat && null !== $event->lng ) {
			$fields['lat'] = $event->lat;
			$fields['lng'] = $event->lng;
		}
		if ( $create ) {
			$fields['visibility'] = 'public';
		}
		// Sent only when the target names routes: an empty list would detach the routes someone attached on Ride with GPS.
		if ( array() !== $event->routes ) {
			$fields['route_ids'] = array_values( array_map( 'absint', $event->routes ) );
		}
		return $fields;
	}

	/**
	 * The address of a target's event.
	 *
	 * @since 2.0.0
	 *
	 * @param Target $target The target.
	 * @return string The URL.
	 */
	private function event_url( Target $target ): string {
		return self::BASE . 'events/' . rawurlencode( $target->remote_id ?? '' ) . '.json';
	}

	/**
	 * The headers that authenticate a request.
	 *
	 * @since 2.0.0
	 *
	 * @param string $key   The API key.
	 * @param string $token The authentication token.
	 * @return array<string, string> Headers.
	 */
	private static function headers( #[\SensitiveParameter] string $key, #[\SensitiveParameter] string $token ): array {
		return array(
			'x-rwgps-api-key'    => $key,
			'x-rwgps-auth-token' => $token,
		);
	}

	/**
	 * Classifies an unsuccessful Ride with GPS response.
	 *
	 * @since 2.0.0
	 *
	 * @param Response $response The response.
	 * @return Failure The failure.
	 */
	private static function failure( Response $response ): Failure {
		if ( 401 === $response->status ) {
			return Failure::auth( __( 'Ride with GPS no longer accepts this API key and token. Create a new token on Ride with GPS and reconnect the account.', 'social-dispatch' ) );
		}
		$errors = array();
		foreach ( Data::arr( $response->json(), 'errors' ) as $error ) {
			if ( is_string( $error ) ) {
				$errors[] = $error;
			}
		}
		return Api::failure( $response, implode( '; ', $errors ) );
	}
}
