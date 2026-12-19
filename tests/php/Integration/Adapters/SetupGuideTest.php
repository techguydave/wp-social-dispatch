<?php
/**
 * Integration tests for the setup steps shown on the connect form.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Integration\Adapters;

use SocialDispatch\Plugin;
use SocialDispatch\Tests\Integration\IntegrationTestCase;

/**
 * Protects the rule that nobody has to leave the connect form to find out how to set a platform up.
 *
 * @since 0.2.0
 * @covers \SocialDispatch\Adapters\Discord\DiscordAdapter::setup
 * @covers \SocialDispatch\Adapters\Bluesky\BlueskyAdapter::setup
 * @covers \SocialDispatch\Adapters\Meta\FacebookAdapter::setup
 * @covers \SocialDispatch\Adapters\Meta\InstagramAdapter::setup
 * @covers \SocialDispatch\Adapters\Meta\ThreadsAdapter::setup
 * @covers \SocialDispatch\Rest\ConnectController::platforms
 */
final class SetupGuideTest extends IntegrationTestCase {

	/**
	 * Rule: every platform explains its setup in plain text, and every platform that needs a developer app links straight to the page where one is created.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_every_platform_has_steps_and_app_platforms_link_to_app_creation(): void {
		$adapters = Plugin::instance()->registry()->all();
		foreach ( array( 'discord', 'bluesky', 'facebook', 'instagram', 'threads', 'ridewithgps' ) as $slug ) {
			$this->assertArrayHasKey( $slug, $adapters );
			$strategy = $adapters[ $slug ]->auth();
			$setup    = $strategy->setup();

			$this->assertNotSame( '', $setup['intro'], $slug );
			$this->assertGreaterThanOrEqual( 2, count( $setup['steps'] ), $slug );
			foreach ( array_merge( array( $setup['intro'] ), $setup['steps'], $setup['notes'] ) as $text ) {
				$this->assertSame( wp_strip_all_tags( $text ), $text, "$slug: the form shows these as text, so markup would be printed." );
				$this->assertStringNotContainsString( '**', $text, "$slug: Markdown from docs/CONNECTING-ACCOUNTS.md must not be copied over." );
			}

			if ( '' !== $strategy->app() ) {
				$this->assertNotNull( $setup['link'], "$slug needs an app, so it links to where one is created." );
				$this->assertSame( 'https://developers.facebook.com/apps/creation/', $setup['link']['url'] );
				$this->assertNotSame( '', $setup['link']['label'] );
			}
		}
		// Since 2.0.0: the two platforms that make events link to the page where their credentials are made, on the platform's own site.
		$this->assertSame( 'https://discord.com/developers/applications', $adapters['discord']->auth()->setup()['link']['url'] ?? null );
		$this->assertSame( 'https://ridewithgps.com/api/api_clients', $adapters['ridewithgps']->auth()->setup()['link']['url'] ?? null );
		foreach ( array( 'discord', 'ridewithgps' ) as $slug ) {
			$this->assertTrue( $adapters[ $slug ]->capabilities()->events, $slug );
			foreach ( $adapters[ $slug ]->auth()->fields() as $field ) {
				$this->assertSame( 'password', in_array( $field['name'], array( 'channel_id', 'guild_id' ), true ) ? 'password' : $field['type'], "$slug: a credential is typed into a password field." );
			}
		}
		$this->assertArrayNotHasKey( 'discord_events', $adapters, 'Since 2.0.0 one Discord account posts messages and makes events.' );
	}

	/**
	 * Rule: Facebook's steps name this site's own domain for the Meta app's App domains, and its notes list exactly the permissions the login asks for.
	 *
	 * Meta refuses the login with "Can't load URL" when the redirect address's host is not among the app's domains.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_facebook_steps_name_the_site_domain_and_the_scopes_asked_for(): void {
		$setup  = Plugin::instance()->registry()->all()['facebook']->auth()->setup();
		$domain = (string) wp_parse_url( \SocialDispatch\Accounts\ConnectService::redirect_uri( 'facebook' ), PHP_URL_HOST );

		$this->assertNotSame( '', $domain );
		$this->assertStringContainsString( $domain . ' to App domains', implode( ' ', $setup['steps'] ) );
		foreach ( \SocialDispatch\Adapters\Meta\FacebookAdapter::SCOPES as $scope ) {
			$this->assertStringContainsString( $scope, $setup['notes'][0] );
		}
		$this->assertNotContains( 'publish_video', \SocialDispatch\Adapters\Meta\FacebookAdapter::SCOPES, 'publish_video is for live video; Facebook Login rejects it as an invalid scope.' );
		$this->assertStringNotContainsString( 'publish_video', $setup['notes'][0] );
	}

	/**
	 * Rule: the platforms route hands the steps to the form, and only to users who manage the plugin.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_the_platforms_route_includes_the_steps(): void {
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );

		$this->assertSame( 403, $this->rest( $editor, 'GET', '/platforms' )->get_status() );
		$threads = null;
		foreach ( self::rows( $this->rest( $admin, 'GET', '/platforms' )->get_data() ) as $platform ) {
			if ( 'threads' === ( $platform['slug'] ?? '' ) ) {
				$threads = $platform;
			}
		}
		$this->assertIsArray( $threads );
		$this->assertSame( Plugin::instance()->registry()->all()['threads']->auth()->setup(), $threads['setup'] );
	}
}
