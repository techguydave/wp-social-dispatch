<?php
/**
 * The mock platform.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters\Mock;

use SocialDispatch\Adapters\Adapter;
use SocialDispatch\Adapters\AuthStrategy;
use SocialDispatch\Adapters\Capabilities;
use SocialDispatch\Adapters\ConnectedAccount;
use SocialDispatch\Adapters\Connection;
use SocialDispatch\Adapters\ConnectRequest;
use SocialDispatch\Adapters\Content;
use SocialDispatch\Adapters\Failure;
use SocialDispatch\Adapters\PublishResult;
use SocialDispatch\Adapters\Result;
use SocialDispatch\Adapters\Validator;
use SocialDispatch\Targets\Target;

/**
 * A platform that posts nowhere (docs/ARCHITECTURE.md, section 6).
 *
 * Registered only when Support\MockPlatform says the mock platform is on. It
 * makes no HTTP calls: a "post" is a line in a small log kept in an option.
 * Markers in the post text make it misbehave on purpose, so every path of the
 * send job can be tried by hand:
 *
 * - `[fail]`: a permanent failure.
 * - `[retry]`: a retryable failure, every time.
 * - `[auth]`: rejected credentials, which marks the account "needs reconnect".
 * - `[async]`: pending first, then done on the first poll.
 * - `[fail-edit]`, `[retry-edit]`: in the new text of an edit, make the edit fail for good or for now.
 * - `[fail-delete]`, `[retry-delete]`, `[auth-delete]`: in the text of a live post, make its delete fail likewise.
 *
 * A health check reports a made-up daily allowance (50 posts, 10 deletes)
 * so the quota readouts have something to show.
 *
 * @since 0.2.0
 */
final class MockAdapter implements Adapter, AuthStrategy {

	/**
	 * Platform slug.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const SLUG = 'mock';

	/**
	 * Option holding the most recent mock posts.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const LOG_OPTION = 'socdis_mock_log';

	/**
	 * Option counting the mock deletes of each account, for the made-up delete allowance.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const DELETES_OPTION = 'socdis_mock_deletes';

	/**
	 * How many mock posts the log keeps.
	 *
	 * @since 0.2.0
	 * @var int
	 */
	private const LOG_SIZE = 50;

	/**
	 * The platform's slug.
	 *
	 * @since 0.2.0
	 *
	 * @return string "mock".
	 */
	public function slug(): string {
		return self::SLUG;
	}

	/**
	 * The platform's name.
	 *
	 * @since 0.2.0
	 *
	 * @return string The translated name.
	 */
	public function name(): string {
		return __( 'Mock (for testing)', 'social-dispatch' );
	}

	/**
	 * What the mock platform allows: roughly what the strictest real ones do.
	 *
	 * @since 0.2.0
	 *
	 * @return Capabilities Its limits.
	 */
	public function capabilities(): Capabilities {
		return new Capabilities(
			text_limit: 500,
			max_media: 4,
			max_videos: 1,
			image_types: array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ),
			video_types: array( 'video/mp4' ),
			alt_limit: 1000,
			// Instagram's shape rule, so the crop prompt can be tested without a real platform.
			image_ratio_min: 0.8,
			image_ratio_max: 1.91,
			// Like Discord, so the embed fields can be tested without a real platform.
			embeds: true,
			can_edit: true,
			can_delete: true,
			async: true,
		);
	}

	/**
	 * How mock accounts connect: a form with only a label.
	 *
	 * @since 0.2.0
	 *
	 * @return AuthStrategy This object.
	 */
	public function auth(): AuthStrategy {
		return $this;
	}

	/**
	 * The strategy type.
	 *
	 * @since 0.2.0
	 *
	 * @return string AuthStrategy::FORM.
	 */
	public function type(): string {
		return AuthStrategy::FORM;
	}

	/**
	 * The connect form's fields.
	 *
	 * @since 0.2.0
	 *
	 * @return list<array{name: string, label: string, type: string, help: string, required: bool}> One field: the label.
	 */
	public function fields(): array {
		return array(
			array(
				'name'     => 'label',
				'label'    => __( 'Label', 'social-dispatch' ),
				'type'     => 'text',
				'help'     => __( 'Any name you like, such as "Test account". A mock account imitates no real network and posts nowhere.', 'social-dispatch' ),
				'required' => true,
			),
		);
	}

	/**
	 * How to set this platform up.
	 *
	 * @since 0.2.0
	 *
	 * @return array{intro: string, steps: list<string>, notes: list<string>, link: array{url: string, label: string}|null} Nothing: the mock platform has its own form.
	 */
	public function setup(): array {
		return array(
			'intro' => '',
			'steps' => array(),
			'notes' => array(),
			'link'  => null,
		);
	}

	/**
	 * The app credentials needed: none.
	 *
	 * @since 0.2.0
	 *
	 * @return string Empty.
	 */
	public function app(): string {
		return '';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.2.0
	 */
	public function app_config(): ?array {
		return null;
	}

	/**
	 * Not an OAuth platform.
	 *
	 * @since 0.2.0
	 *
	 * @param ConnectRequest $request Unused.
	 * @return string Empty.
	 */
	public function authorize_url( ConnectRequest $request ): string {
		unset( $request );
		return '';
	}

	/**
	 * Makes a mock account.
	 *
	 * @since 0.2.0
	 *
	 * @param ConnectRequest $request The form input.
	 * @return list<ConnectedAccount> One account.
	 */
	public function complete( ConnectRequest $request ): array {
		$label = '' === $request->input( 'label' ) ? __( 'Mock account', 'social-dispatch' ) : $request->input( 'label' );
		return array( new ConnectedAccount( 'mock-' . wp_generate_uuid4(), $label, array() ) );
	}

	/**
	 * Checks content against the mock limits.
	 *
	 * @since 0.2.0
	 *
	 * @param Content $content The content.
	 * @return list<string> Problems.
	 */
	public function validate( Content $content ): array {
		return Validator::problems( $content, $this->capabilities(), $content->message_text() );
	}

	/**
	 * "Publishes" by writing a log line, or misbehaves as the text asks.
	 *
	 * @since 0.2.0
	 *
	 * @param Content    $content    The content.
	 * @param Connection $connection The account.
	 * @return PublishResult The outcome.
	 */
	public function publish( Content $content, Connection $connection ): PublishResult {
		$text = $content->message_text();
		if ( str_contains( $text, '[fail]' ) ) {
			return PublishResult::failed( Failure::permanent( __( 'The mock platform was told to fail.', 'social-dispatch' ) ) );
		}
		if ( str_contains( $text, '[retry]' ) ) {
			return PublishResult::failed( Failure::retryable( __( 'The mock platform was told to fail for now.', 'social-dispatch' ) ) );
		}
		if ( str_contains( $text, '[auth]' ) ) {
			return PublishResult::failed( Failure::auth( __( 'The mock platform was told to reject the account.', 'social-dispatch' ) ) );
		}
		$id = self::log( $connection->account->id, $text, count( $content->media ) );
		if ( str_contains( $text, '[async]' ) ) {
			return PublishResult::pending( array( 'mock_id' => $id ), 30 );
		}
		return PublishResult::done( $id );
	}

	/**
	 * Finishes an "[async]" post.
	 *
	 * @since 0.2.0
	 *
	 * @param Target     $target     The target.
	 * @param Connection $connection The account.
	 * @return PublishResult Done, or failed when there is nothing to finish.
	 */
	public function poll_status( Target $target, Connection $connection ): PublishResult {
		unset( $connection );
		$id = $target->remote_state['mock_id'] ?? null;
		if ( ! is_string( $id ) || '' === $id ) {
			return PublishResult::failed( Failure::permanent( __( 'The mock platform has no pending post for this target.', 'social-dispatch' ) ) );
		}
		return PublishResult::done( $id );
	}

	/**
	 * "Edits" a mock post: rewrites its log line, or misbehaves as the new text asks.
	 *
	 * @since 0.2.0
	 *
	 * @param Target     $target     The target.
	 * @param Content    $content    The new content.
	 * @param Connection $connection The account.
	 * @return Result The outcome.
	 */
	public function edit( Target $target, Content $content, Connection $connection ): Result {
		unset( $connection );
		$text = $content->message_text();
		if ( str_contains( $text, '[fail-edit]' ) ) {
			return Result::failed( Failure::permanent( __( 'The mock platform was told to refuse the edit.', 'social-dispatch' ) ) );
		}
		if ( str_contains( $text, '[retry-edit]' ) ) {
			return Result::failed( Failure::retryable( __( 'The mock platform was told to refuse the edit for now.', 'social-dispatch' ) ) );
		}
		$log = self::entries();
		foreach ( $log as $index => $entry ) {
			if ( ( $entry['id'] ?? '' ) === $target->remote_id ) {
				$log[ $index ]['text'] = $text;
			}
		}
		update_option( self::LOG_OPTION, $log, false );
		return Result::ok();
	}

	/**
	 * "Deletes" a mock post: drops its log line, or misbehaves as its text asks. A post that is not in the log is already gone.
	 *
	 * @since 0.2.0
	 *
	 * @param Target     $target     The target.
	 * @param Connection $connection The account.
	 * @return Result The outcome.
	 */
	public function delete( Target $target, Connection $connection ): Result {
		$kept = array();
		foreach ( self::entries() as $entry ) {
			if ( ( $entry['id'] ?? '' ) !== $target->remote_id ) {
				$kept[] = $entry;
				continue;
			}
			$text = is_string( $entry['text'] ?? null ) ? $entry['text'] : '';
			if ( str_contains( $text, '[fail-delete]' ) ) {
				return Result::failed( Failure::permanent( __( 'The mock platform was told to refuse the delete.', 'social-dispatch' ) ) );
			}
			if ( str_contains( $text, '[retry-delete]' ) ) {
				return Result::failed( Failure::retryable( __( 'The mock platform was told to refuse the delete for now.', 'social-dispatch' ) ) );
			}
			if ( str_contains( $text, '[auth-delete]' ) ) {
				return Result::failed( Failure::auth( __( 'The mock platform was told to reject the account.', 'social-dispatch' ) ) );
			}
		}
		update_option( self::LOG_OPTION, $kept, false );

		$deletes                             = get_option( self::DELETES_OPTION, array() );
		$deletes                             = is_array( $deletes ) ? $deletes : array();
		$used                                = $deletes[ $connection->account->id ] ?? 0;
		$deletes[ $connection->account->id ] = ( is_int( $used ) ? $used : 0 ) + 1;
		update_option( self::DELETES_OPTION, $deletes, false );
		return Result::ok();
	}

	/**
	 * A mock account is always healthy, and reports a made-up daily allowance.
	 *
	 * @since 0.2.0
	 *
	 * @param Connection $connection The account.
	 * @return Result Success, with the quota.
	 */
	public function check_health( Connection $connection ): Result {
		$posts = 0;
		foreach ( self::entries() as $entry ) {
			$posts += ( $entry['account_id'] ?? 0 ) === $connection->account->id ? 1 : 0;
		}
		$deletes = get_option( self::DELETES_OPTION, array() );
		$used    = is_array( $deletes ) ? ( $deletes[ $connection->account->id ] ?? 0 ) : 0;
		return Result::ok(
			array(
				'quota' => array(
					'posts_used'    => $posts,
					'posts_total'   => 50,
					'deletes_used'  => min( 10, is_int( $used ) ? $used : 0 ),
					'deletes_total' => 10,
				),
			)
		);
	}

	/**
	 * Reads the log.
	 *
	 * @since 0.2.0
	 *
	 * @return list<array<mixed>> The logged posts, oldest first.
	 */
	private static function entries(): array {
		$stored  = get_option( self::LOG_OPTION, array() );
		$entries = array();
		foreach ( is_array( $stored ) ? $stored : array() as $entry ) {
			if ( is_array( $entry ) ) {
				$entries[] = $entry;
			}
		}
		return $entries;
	}

	/**
	 * Appends a post to the log.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $account_id The account.
	 * @param string $text       The text posted.
	 * @param int    $media      How many media items it carried.
	 * @return string The mock post's ID.
	 */
	private static function log( int $account_id, string $text, int $media ): string {
		$id    = 'mock-post-' . wp_generate_uuid4();
		$log   = self::entries();
		$log[] = array(
			'id'         => $id,
			'account_id' => $account_id,
			'text'       => $text,
			'media'      => $media,
			'time'       => time(),
		);
		update_option( self::LOG_OPTION, array_slice( $log, -self::LOG_SIZE ), false );
		return $id;
	}
}
