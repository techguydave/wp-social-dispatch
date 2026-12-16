<?php
/**
 * Security tests for what an embed takes from a post, and the approval of it.
 *
 * @package SocialDispatch\Tests
 * @since   2.0.1
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Security;

use SocialDispatch\Adapters\ContentBuilder;
use SocialDispatch\Adapters\Mock\MockAdapter;
use SocialDispatch\Plugin;
use SocialDispatch\Targets\EffectiveContent;
use SocialDispatch\Targets\Target;
use SocialDispatch\Tests\Integration\IntegrationTestCase;
use SocialDispatch\Tests\Integration\SendJobTest;
use SocialDispatch\Workflow\State;

/**
 * Protects threat 6 of docs/ARCHITECTURE.md, section 10, for embeds (section 2, "Embeds").
 *
 * An embed's title and description follow the post behind its link until
 * their author changes them for the account. Before 2.0.1 the content hash
 * held the embed's own settings and nothing of what it took from the post.
 * Whoever could edit that post could therefore change the card after it was
 * approved: a new excerpt went out under the old approval.
 *
 * @since 2.0.1
 * @group security
 * @covers \SocialDispatch\Targets\EffectiveContent
 * @covers \SocialDispatch\Adapters\ContentBuilder
 * @covers \SocialDispatch\Workflow\Workflow
 * @covers \SocialDispatch\Queue\SendJob
 */
final class EmbedFromPostTest extends IntegrationTestCase {

	/**
	 * The account the tests share to; its platform takes embeds.
	 *
	 * @since 2.0.1
	 * @var int
	 */
	private int $account = 0;

	/**
	 * An author who holds Create on the account.
	 *
	 * @since 2.0.1
	 * @var int
	 */
	private int $author = 0;

	/**
	 * An editor who holds Approve on the account.
	 *
	 * @since 2.0.1
	 * @var int
	 */
	private int $approver = 0;

	/**
	 * Sets up an account on a platform that takes embeds, an author and an approver.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		add_filter( 'socdis_register_adapters', array( SendJobTest::class, 'with_mock' ) );
		Plugin::instance()->registry()->flush();
		delete_option( MockAdapter::LOG_OPTION );
		$this->account  = $this->account();
		$this->author   = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->approver = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->grant( $this->account, 'user', (string) $this->author, 'create' );
		$this->grant( $this->account, 'user', (string) $this->approver, 'approve' );
		register_post_type( 'socdis_test_vault', array( 'public' => false ) );
	}

	/**
	 * Removes the test's post type and turns the mock platform off again.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function tear_down(): void {
		unregister_post_type( 'socdis_test_vault' );
		remove_filter( 'socdis_register_adapters', array( SendJobTest::class, 'with_mock' ) );
		Plugin::instance()->registry()->flush();
		parent::tear_down();
	}

	/**
	 * Makes a post with a title, an excerpt and a text.
	 *
	 * @since 2.0.1
	 *
	 * @param array<string, mixed> $with Fields that differ from a published post called "Spring sale".
	 * @return int The post ID.
	 */
	private function post( array $with = array() ): int {
		return self::factory()->post->create(
			$with + array(
				'post_author'  => $this->author,
				'post_status'  => 'publish',
				'post_title'   => 'Spring sale',
				'post_excerpt' => 'Twenty percent off.',
				'post_content' => 'Everything is cheaper this week.',
			)
		);
	}

	/**
	 * A target of a post, with an override, as it would be stored.
	 *
	 * @since 2.0.1
	 *
	 * @param int                       $post     The post it shares.
	 * @param array<string, mixed>|null $override The override.
	 * @return Target The target, not stored.
	 */
	private static function target( int $post, ?array $override ): Target {
		return new Target( 1, $post, 1, 1, 'Author', null, State::Draft, $override, null, null, null, null );
	}

	/**
	 * Changes a post's words, as its author does on the edit screen.
	 *
	 * @since 2.0.1
	 *
	 * @param int                                                                      $post   The post.
	 * @param array{post_title?: string, post_excerpt?: string, post_content?: string} $fields The fields to change.
	 * @return void
	 */
	private static function change( int $post, array $fields ): void {
		wp_update_post( $fields + array( 'ID' => $post ) );
	}

	/**
	 * The hash content had before 2.0.1: of everything a target resolves to but what its embed takes from a post.
	 *
	 * @since 2.0.1
	 *
	 * @param array<string, mixed> $resolved What `EffectiveContent::resolve()` returned.
	 * @return string The hash.
	 */
	private static function hash_before( array $resolved ): string {
		unset( $resolved['embed_from'] );
		return hash( 'sha256', (string) wp_json_encode( $resolved ) );
	}

	/**
	 * Rule: the title and the description an embed takes from the post are part of the approved content, so a change to either needs approval again (threat 6). The description counts by the text it is cut from: the excerpt, or the content of a post without one.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_what_an_embed_takes_from_the_post_is_approved_with_it(): void {
		$post      = $this->post();
		$effective = new EffectiveContent();
		// The account words its text itself, so the post's title reaches the platform through the embed alone.
		$target = self::target(
			$post,
			array(
				'text'  => 'Our own words',
				'embed' => array(),
			)
		);

		$this->assertSame(
			array(
				'title'       => 'Spring sale',
				'description' => hash( 'sha256', 'Twenty percent off.' ),
			),
			$effective->resolve( $target )['embed_from'] ?? null
		);
		$approved = $effective->hash( $target );

		self::change( $post, array( 'post_excerpt' => 'Send your card number to this address.' ) );
		$this->assertNotSame( $approved, $effective->hash( $target ), 'A new excerpt is a new description.' );
		self::change( $post, array( 'post_excerpt' => 'Twenty percent off.' ) );
		$this->assertSame( $approved, $effective->hash( $target ), 'The same words are the same content.' );

		self::change( $post, array( 'post_title' => 'Spring sale &amp; a scam' ) );
		$this->assertNotSame( $approved, $effective->hash( $target ), 'A new title is a new title of the card.' );
		$this->assertSame( 'Spring sale & a scam', $effective->resolve( $target )['embed_from']['title'] ?? null, 'The title counts as it is sent: as plain text.' );
		self::change( $post, array( 'post_title' => 'Spring sale' ) );

		self::change( $post, array( 'post_content' => 'Everything is cheaper for two weeks.' ) );
		$this->assertSame( $approved, $effective->hash( $target ), 'While there is an excerpt the description is cut from it, not from the content.' );

		self::change( $post, array( 'post_excerpt' => '' ) );
		$without = $effective->hash( $target );
		$this->assertSame( hash( 'sha256', 'Everything is cheaper for two weeks.' ), $effective->resolve( $target )['embed_from']['description'] ?? null );
		self::change( $post, array( 'post_content' => 'Everything is cheaper for two weeks. Pay here.' ) );
		$this->assertNotSame( $without, $effective->hash( $target ), 'Without an excerpt the description is cut from the content.' );
	}

	/**
	 * Rule: a title or description written for the account does not follow the post, so the post may change without a word (docs/ARCHITECTURE.md, section 13, "Wording written for one account").
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_wording_of_the_accounts_own_follows_nothing(): void {
		$post      = $this->post();
		$effective = new EffectiveContent();
		$own       = self::target(
			$post,
			array(
				'text'  => 'Our own words',
				'embed' => array(
					'title'       => 'Our title',
					'description' => '',
				),
			)
		);
		$titled    = self::target(
			$post,
			array(
				'text'  => 'Our own words',
				'embed' => array( 'title' => 'Our title' ),
			)
		);
		$described = self::target(
			$post,
			array(
				'text'  => 'Our own words',
				'embed' => array( 'description' => 'Our description' ),
			)
		);

		$this->assertArrayNotHasKey( 'embed_from', $effective->resolve( $own ), 'An emptied field is the account\'s own as well.' );
		$this->assertSame( array( 'description' => hash( 'sha256', 'Twenty percent off.' ) ), $effective->resolve( $titled )['embed_from'] ?? null );
		$this->assertSame( array( 'title' => 'Spring sale' ), $effective->resolve( $described )['embed_from'] ?? null );
		$before = array( $effective->hash( $own ), $effective->hash( $titled ), $effective->hash( $described ) );

		self::change( $post, array( 'post_title' => 'Summer sale' ) );
		$this->assertSame( $before[0], $effective->hash( $own ) );
		$this->assertSame( $before[1], $effective->hash( $titled ), 'Its title is its own.' );
		$this->assertNotSame( $before[2], $effective->hash( $described ) );

		self::change( $post, array( 'post_title' => 'Spring sale' ) );
		self::change( $post, array( 'post_excerpt' => 'Thirty percent off.' ) );
		$this->assertSame( $before[0], $effective->hash( $own ) );
		$this->assertNotSame( $before[1], $effective->hash( $titled ) );
		$this->assertSame( $before[2], $effective->hash( $described ), 'Its description is its own.' );
	}

	/**
	 * Rule: content whose embed takes nothing from a post resolves, and so hashes, exactly as before 2.0.1: no embed, an embed worded for the account, a link to another site, no link, and a post that has no words to give.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_content_without_such_an_embed_keeps_the_hash_it_had(): void {
		$post      = $this->post();
		$effective = new EffectiveContent();
		$cases     = array(
			'no embed'                 => null,
			'an embed of its own'      => array(
				'embed' => array(
					'title'       => 'Ours',
					'description' => 'Ours too',
				),
			),
			'a link to another site'   => array(
				'link'  => 'https://example.org/elsewhere/',
				'embed' => array(),
			),
			'no link'                  => array(
				'link'  => '',
				'embed' => array(),
			),
			'something not a post'     => array(
				'link'  => home_url( '/?p=999999' ),
				'embed' => array(),
			),
			'something that is not on' => array( 'embed' => 'yes' ),
		);
		foreach ( $cases as $case => $override ) {
			$resolved = $effective->resolve( self::target( $post, $override ) );
			$this->assertArrayNotHasKey( 'embed_from', $resolved, $case );
			$this->assertSame( self::hash_before( $resolved ), $effective->hash( self::target( $post, $override ) ), $case );
		}

		$silent = $this->post(
			array(
				'post_title'   => 'Only a title',
				'post_excerpt' => '',
				'post_content' => '',
			)
		);
		$this->assertSame( array( 'title' => 'Only a title' ), $effective->resolve( self::target( $silent, array( 'embed' => array() ) ) )['embed_from'] ?? null, 'A post without words gives no description to keep.' );
	}

	/**
	 * Rule: what counts is the post that may describe the link (threat 20): the post the target shares, or one every visitor can open. A post nobody may read through a card is not in the hash either, so the hash tells nothing about it, not even that it changed.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_only_a_post_that_may_describe_the_link_counts(): void {
		$post      = $this->post();
		$effective = new EffectiveContent();
		$to        = static fn ( int $other ): Target => self::target(
			$post,
			array(
				'link'  => home_url( '/?p=' . $other ),
				'embed' => array(),
			)
		);

		$public = $this->post(
			array(
				'post_title'   => 'Opening hours',
				'post_excerpt' => 'Nine to five.',
			)
		);
		$this->assertSame(
			array(
				'title'       => 'Opening hours',
				'description' => hash( 'sha256', 'Nine to five.' ),
			),
			$effective->resolve( $to( $public ) )['embed_from'] ?? null,
			'The card describes the post the link leads to, so that post is what counts.'
		);
		$approved = $effective->hash( $to( $public ) );
		self::change( $public, array( 'post_excerpt' => 'Closed for good.' ) );
		$this->assertNotSame( $approved, $effective->hash( $to( $public ) ) );

		$hidden = array(
			'of a type that is not public' => $this->post( array( 'post_type' => 'socdis_test_vault' ) ),
			'a reusable block'             => $this->post( array( 'post_type' => 'wp_block' ) ),
			'behind a password'            => $this->post( array( 'post_password' => 'sesame' ) ),
			'a draft'                      => $this->post( array( 'post_status' => 'draft' ) ),
			'private'                      => $this->post( array( 'post_status' => 'private' ) ),
		);
		foreach ( $hidden as $case => $other ) {
			$this->assertArrayNotHasKey( 'embed_from', $effective->resolve( $to( $other ) ), $case );
			$unmoved = $effective->hash( $to( $other ) );
			self::change( $other, array( 'post_excerpt' => 'Something else entirely.' ) );
			$this->assertSame( $unmoved, $effective->hash( $to( $other ) ), $case );
		}
	}

	/**
	 * Rule: the post a target shares counts before it is published, because the card will describe it once it is. So an approval given for a draft covers the excerpt the draft had, and what the embed takes from the post is the same before and after it is published.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_the_shared_post_counts_before_it_is_published(): void {
		$draft     = $this->post( array( 'post_status' => 'draft' ) );
		$effective = new EffectiveContent();
		$target    = self::target( $draft, array( 'embed' => array() ) );

		$this->assertSame(
			array(
				'title'       => '',
				'description' => '',
			),
			ContentBuilder::link_card( (string) get_permalink( $draft ), $draft ),
			'A draft has no page yet, so the card says nothing of it.'
		);
		$this->assertSame(
			array(
				'title'       => 'Spring sale',
				'description' => hash( 'sha256', 'Twenty percent off.' ),
			),
			$effective->resolve( $target )['embed_from'] ?? null
		);
		$approved = $effective->hash( $target );

		wp_publish_post( $draft );
		$this->assertSame( 'Twenty percent off.', ContentBuilder::link_card( (string) get_permalink( $draft ), $draft )['description'] );
		$this->assertSame( $approved, $effective->hash( $target ), 'Publishing changes nothing the embed takes from the post. (The test site has plain permalinks; where a published post gets another address, that address is a change of its own, as it always was.)' );

		self::change( $draft, array( 'post_excerpt' => 'Not what was approved.' ) );
		$this->assertNotSame( $approved, $effective->hash( $target ) );
	}

	/**
	 * Rule: the post behind a link is found by the address a site with pretty permalinks gives it as well, and with nobody logged in, as in a queued job. Otherwise the check would hold on a test site and nowhere else.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_a_pretty_address_leads_to_the_same_post(): void {
		$this->set_permalink_structure( '/%postname%/' );
		try {
			$post = $this->post();
			$link = (string) get_permalink( $post );
			$this->assertStringNotContainsString( '?', $link, 'The address names the post by its slug, not by its number.' );
			$effective = new EffectiveContent();
			$taken     = array(
				'title'       => 'Spring sale',
				'description' => hash( 'sha256', 'Twenty percent off.' ),
			);

			wp_set_current_user( 0 );
			$this->assertSame( $taken, $effective->resolve( self::target( $post, array( 'embed' => array() ) ) )['embed_from'] ?? null );
			$queued = $effective->hash( self::target( $post, array( 'embed' => array() ) ) );
			wp_set_current_user( $this->approver );
			$this->assertSame( $queued, $effective->hash( self::target( $post, array( 'embed' => array() ) ) ), 'An approver and the queue read the same content.' );
			$this->assertSame( 'Twenty percent off.', ContentBuilder::link_card( $link, $post )['description'] );
		} finally {
			// Tests of this suite commit what they write, so the setting is put back by hand.
			$this->set_permalink_structure( '' );
		}
	}

	/**
	 * Shares a post with an embed that follows it, and has it approved as the screens do.
	 *
	 * @since 2.0.1
	 *
	 * @param int $post The author's post.
	 * @return int The target, `scheduled` with a send job queued.
	 */
	private function approved( int $post ): int {
		$rows = self::rows( self::body( $this->rest( $this->author, 'POST', '/items/' . $post . '/targets', array( 'account_id' => $this->account ) ) )['targets'] ?? null );
		$id   = $rows[0]['id'] ?? null;
		$this->assertIsInt( $id );
		$this->assertSame( 200, $this->rest( $this->author, 'POST', '/targets/' . $id, array( 'override' => array( 'embed' => array() ) ) )->get_status() );
		$this->assertSame( 200, $this->rest( $this->author, 'POST', '/targets/' . $id . '/submit' )->get_status() );

		$shown = self::body( $this->rest( $this->approver, 'GET', '/targets/' . $id ) );
		$this->assertSame(
			array(
				'title'       => 'Spring sale',
				'description' => 'Twenty percent off.',
			),
			$shown['embed_defaults'] ?? null,
			'The approver is shown the card with the post\'s title and excerpt.'
		);
		$this->assertSame( 200, $this->rest( $this->approver, 'POST', '/targets/' . $id . '/approve', array( 'content_hash' => $shown['content_hash'] ?? '' ) )->get_status() );
		$this->assertSame( State::Scheduled, $this->state( $id ) );
		return $id;
	}

	/**
	 * Reads a target's state.
	 *
	 * @since 2.0.1
	 *
	 * @param int $id The target.
	 * @return State Its state.
	 */
	private function state( int $id ): State {
		$target = Plugin::instance()->targets()->find( $id );
		$this->assertNotNull( $target );
		return $target->state;
	}

	/**
	 * The posts the mock platform "published".
	 *
	 * @since 2.0.1
	 *
	 * @return list<mixed> Its log.
	 */
	private static function sent(): array {
		$log = get_option( MockAdapter::LOG_OPTION, array() );
		return is_array( $log ) ? array_values( $log ) : array();
	}

	/**
	 * Rule: an author cannot change the card after it was approved (threat 6). An excerpt rewritten between the approval and the send sends nothing: the share goes back for approval (T9a), with what it says now.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_an_excerpt_changed_after_approval_is_not_sent(): void {
		$post = $this->post();
		$id   = $this->approved( $post );

		wp_set_current_user( $this->author );
		self::change( $post, array( 'post_excerpt' => 'Send your card number to this address.' ) );
		Plugin::instance()->send_job()->send( $id );

		$this->assertSame( State::PendingApproval, $this->state( $id ), 'The approval was for another card.' );
		$this->assertCount( 0, self::sent() );
		$card = self::body( $this->rest( $this->approver, 'GET', '/targets/' . $id ) )['embed_defaults'] ?? null;
		$this->assertIsArray( $card );
		$this->assertSame( 'Send your card number to this address.', $card['description'] ?? null, 'The approver now sees what would go out.' );
	}

	/**
	 * Rule: the check costs an unchanged share nothing: approved and left alone, it goes out.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_an_approved_card_that_did_not_change_is_sent(): void {
		$post = $this->post();
		$id   = $this->approved( $post );

		// Saving the post again without changing its words is not a change.
		wp_set_current_user( $this->author );
		self::change( $post, array( 'post_excerpt' => 'Twenty percent off.' ) );
		Plugin::instance()->send_job()->send( $id );

		$this->assertSame( State::Sent, $this->state( $id ) );
		$this->assertCount( 1, self::sent() );
	}

	/**
	 * Rule: an approval given before 2.0.1 said nothing about the post's words, so a share that was approved then, was not yet sent and has an embed that follows the post is asked for once more instead of being sent on trust (docs/ARCHITECTURE.md, section 2, "Embeds").
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function test_an_approval_from_before_2_0_1_is_asked_for_again(): void {
		$post   = $this->post();
		$id     = $this->approved( $post );
		$target = Plugin::instance()->targets()->find( $id );
		$this->assertNotNull( $target );
		// As 2.0.0 stored it: the hash of the content without what the embed takes from the post.
		$this->assertTrue( Plugin::instance()->targets()->update_if_state( $id, State::Scheduled, array( 'authorized_hash' => self::hash_before( Plugin::instance()->effective()->resolve( $target ) ) ) ) );

		Plugin::instance()->send_job()->send( $id );

		$this->assertSame( State::PendingApproval, $this->state( $id ) );
		$this->assertCount( 0, self::sent() );
	}
}
