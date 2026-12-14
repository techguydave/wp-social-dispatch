<?php
/**
 * The contract every platform adapter fulfils.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters;

use SocialDispatch\Targets\Target;

/**
 * One platform (docs/ARCHITECTURE.md, section 6).
 *
 * Core never names a platform: it finds adapters through the Registry and
 * talks to them only through this interface. An adapter makes its HTTP calls
 * through Http\Requester and never throws for a platform error; it returns a
 * classified Failure instead.
 *
 * @since 0.2.0
 */
interface Adapter {

	/**
	 * The platform's slug, as stored in an account's `platform` column.
	 *
	 * @since 0.2.0
	 *
	 * @return string Lower-case letters, digits and underscores.
	 */
	public function slug(): string;

	/**
	 * The platform's name for people.
	 *
	 * @since 0.2.0
	 *
	 * @return string The translated name.
	 */
	public function name(): string;

	/**
	 * What the platform allows.
	 *
	 * @since 0.2.0
	 *
	 * @return Capabilities Its row of the matrix.
	 */
	public function capabilities(): Capabilities;

	/**
	 * How accounts on this platform are connected.
	 *
	 * @since 0.2.0
	 *
	 * @return AuthStrategy The strategy.
	 */
	public function auth(): AuthStrategy;

	/**
	 * Lists what stops content from being posted, without calling the platform.
	 *
	 * @since 0.2.0
	 *
	 * @param Content $content The content.
	 * @return list<string> Problems, translated; empty when there are none.
	 */
	public function validate( Content $content ): array;

	/**
	 * Publishes content.
	 *
	 * @since 0.2.0
	 *
	 * @param Content    $content    The content; already validated.
	 * @param Connection $connection The account and its credentials.
	 * @return PublishResult Done, pending or failed.
	 */
	public function publish( Content $content, Connection $connection ): PublishResult;

	/**
	 * Continues a publish that came back pending.
	 *
	 * @since 0.2.0
	 *
	 * @param Target     $target     The target; its remote_state holds what publish() returned.
	 * @param Connection $connection The account and its credentials.
	 * @return PublishResult Done, still pending or failed.
	 */
	public function poll_status( Target $target, Connection $connection ): PublishResult;

	/**
	 * Changes a live post to match new content.
	 *
	 * @since 0.2.0
	 *
	 * @param Target     $target     The target; remote_id names the live post.
	 * @param Content    $content    The new content.
	 * @param Connection $connection The account and its credentials.
	 * @return Result Success or failure.
	 */
	public function edit( Target $target, Content $content, Connection $connection ): Result;

	/**
	 * Deletes a live post. A post that is already gone counts as success.
	 *
	 * @since 0.2.0
	 *
	 * @param Target     $target     The target; remote_id names the live post.
	 * @param Connection $connection The account and its credentials.
	 * @return Result Success or failure.
	 */
	public function delete( Target $target, Connection $connection ): Result;

	/**
	 * Checks that the account's credentials still work.
	 *
	 * @since 0.2.0
	 *
	 * @param Connection $connection The account and its credentials.
	 * @return Result Success, with any quota facts as data, or failure.
	 */
	public function check_health( Connection $connection ): Result;
}
