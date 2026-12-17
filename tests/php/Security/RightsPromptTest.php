<?php
/**
 * Tests for the first-run prompt that asks for rights to be given.
 *
 * @package SocialDispatch\Tests
 * @since   2.1.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Security;

use SocialDispatch\Admin\RightsPrompt;
use SocialDispatch\Plugin;
use SocialDispatch\Tests\Integration\IntegrationTestCase;
use WPDieException;

/**
 * Protects the first-run prompt (docs/ARCHITECTURE.md, section 4.2, addition 5): shown to settings managers on the plugin's screens while an account is connected and nobody holds a right, and dismissed only through its form.
 *
 * @since 2.1.0
 * @covers \SocialDispatch\Admin\RightsPrompt
 * @covers \SocialDispatch\Grants\GrantRepository
 */
final class RightsPromptTest extends IntegrationTestCase {

	/**
	 * Forgets the screen a test chose.
	 *
	 * @since 2.1.0
	 *
	 * @return void
	 */
	public function tear_down(): void {
		unset( $GLOBALS['current_screen'] );
		parent::tear_down();
	}

	/**
	 * The prompt, built from the plugin's own storage.
	 *
	 * @since 2.1.0
	 *
	 * @return RightsPrompt The prompt.
	 */
	private static function prompt(): RightsPrompt {
		return new RightsPrompt( Plugin::instance()->accounts(), Plugin::instance()->grants() );
	}

	/**
	 * What the prompt prints for a user on a screen.
	 *
	 * @since 2.1.0
	 *
	 * @param int    $user_id The user.
	 * @param string $screen  The screen's ID.
	 * @return string The markup.
	 */
	private static function rendered( int $user_id, string $screen ): string {
		wp_set_current_user( $user_id );
		set_current_screen( $screen );
		ob_start();
		self::prompt()->render();
		return (string) ob_get_clean();
	}

	/**
	 * Makes the current request a press of the prompt's Dismiss button.
	 *
	 * @since 2.1.0
	 *
	 * @param int         $user_id The logged-in user.
	 * @param string|null $nonce   The nonce the form sends; null for none.
	 * @return bool Whether WordPress accepts the nonce for this user and the user manages settings, so a test can tell which refusal it expects.
	 */
	private function press_dismiss( int $user_id, ?string $nonce ): bool {
		wp_set_current_user( $user_id );
		$_REQUEST = null === $nonce ? array() : array( '_wpnonce' => $nonce );
		return null !== $nonce && false !== wp_verify_nonce( $nonce, RightsPrompt::ACTION ) && current_user_can( Plugin::CAP_MANAGE_SETTINGS );
	}

	/**
	 * Rule: the prompt is for settings managers, on the plugin's own screens, once an account is connected and until anyone is given a right.
	 *
	 * @since 2.1.0
	 *
	 * @return void
	 */
	public function test_shown_until_a_right_is_given(): void {
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->assertFalse( self::prompt()->wanted( $admin ), 'With no account there is nothing to give rights on yet.' );

		$account = $this->account();
		$this->assertTrue( self::prompt()->wanted( $admin ) );
		$this->assertFalse( self::prompt()->wanted( $editor ), 'Only someone who may give rights is asked to.' );
		$this->assertFalse( self::prompt()->wanted( 0 ) );

		$html = self::rendered( $admin, 'toplevel_page_' . Plugin::MENU_SLUG );
		$this->assertStringContainsString( 'Only administrators can see Social Dispatch so far.', $html );
		$this->assertStringContainsString( 'page=' . Plugin::ACCOUNTS_SLUG, $html );
		$this->assertStringContainsString( 'name="_wpnonce"', $html );
		$this->assertSame( '', self::rendered( $admin, 'options-general' ), 'Not on screens of WordPress or of other plugins.' );
		$this->assertSame( '', self::rendered( $editor, 'toplevel_page_' . Plugin::MENU_SLUG ) );

		$this->grant( $account, 'role', 'editor', 'view' );
		$this->assertFalse( self::prompt()->wanted( $admin ), 'Gone once anyone holds a right.' );
		$this->assertSame( '', self::rendered( $admin, 'toplevel_page_' . Plugin::MENU_SLUG ) );
	}

	/**
	 * Threat 9: dismissing needs the form's nonce and the right to manage settings; it hides the prompt for that user alone.
	 *
	 * @since 2.1.0
	 *
	 * @return void
	 */
	public function test_dismissing_needs_the_nonce_and_is_per_user(): void {
		$this->account();
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$other  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );

		foreach ( array( null, 'wrong', wp_create_nonce( 'some-other-action' ) ) as $nonce ) {
			$this->assertFalse( $this->press_dismiss( $admin, $nonce ) );
			try {
				self::prompt()->dismiss_requested();
				$this->fail( 'A request without a valid nonce was accepted.' );
			} catch ( WPDieException $refused ) {
				$this->assertTrue( self::prompt()->wanted( $admin ) );
			}
		}

		wp_set_current_user( $editor );
		$this->assertFalse( $this->press_dismiss( $editor, wp_create_nonce( RightsPrompt::ACTION ) ) );
		try {
			self::prompt()->dismiss_requested();
			$this->fail( 'Someone who does not manage settings dismissed the prompt.' );
		} catch ( WPDieException $refused ) {
			$this->assertFalse( get_user_option( RightsPrompt::OPTION, $editor ) );
		}

		wp_set_current_user( $admin );
		$this->assertTrue( $this->press_dismiss( $admin, wp_create_nonce( RightsPrompt::ACTION ) ) );
		self::prompt()->dismiss_requested();
		$this->assertFalse( self::prompt()->wanted( $admin ) );
		$this->assertTrue( self::prompt()->wanted( $other ), 'Another administrator still sees it.' );
		$this->assertNotFalse( has_action( 'admin_post_' . RightsPrompt::ACTION ), 'The form is handled for signed-in users.' );
		$this->assertFalse( has_action( 'admin_post_nopriv_' . RightsPrompt::ACTION ) );
	}
}
