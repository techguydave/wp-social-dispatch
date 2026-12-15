/**
 * End-to-end checks for the Social Dispatch admin page.
 *
 * Rule protected: only users with socdis_manage_settings can reach the admin page,
 * and for them it renders the React app. The same goes for the Social Posts
 * screens in its menu.
 *
 * @since 0.1.0
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const SUBSCRIBER = {
	username: 'socdis-e2e-subscriber',
	email: 'socdis-e2e-subscriber@example.com',
	password: 'socdis-e2e-subscriber-password',
	roles: [ 'subscriber' ],
};

test.describe( 'Social Dispatch admin page', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'social-dispatch' );
		await requestUtils.deleteAllUsers();
		await requestUtils.createUser( SUBSCRIBER );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.deleteAllUsers();
	} );

	test( 'administrators see the menu entry and the app', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=social-dispatch' );

		await expect(
			page.getByRole( 'link', { name: 'Social Dispatch', exact: true } )
		).toBeVisible();
		await expect(
			page.getByRole( 'heading', { level: 1, name: 'Social Dispatch' } )
		).toBeVisible();
		await expect(
			page.getByRole( 'heading', { name: 'Waiting for approval' } )
		).toBeVisible();

		await admin.visitAdminPage( 'admin.php', 'page=social-dispatch-posts' );
		await expect(
			page.getByRole( 'heading', { level: 1, name: 'Social Posts' } )
		).toBeVisible();
		await expect(
			page
				.locator( '#adminmenu' )
				.getByRole( 'link', { name: 'Social Posts', exact: true } )
		).toHaveAttribute( 'href', 'admin.php?page=social-dispatch-posts' );
		await expect(
			page
				.locator( '#adminmenu' )
				.getByRole( 'link', { name: 'Add Social Post', exact: true } )
		).toBeVisible();
		await expect(
			page.locator( '#social-dispatch-root .socdis-app' )
		).toBeVisible();
	} );

	test( 'subscribers have no menu entry and cannot open the page', async ( {
		browser,
		baseURL,
	} ) => {
		// A fresh context with no stored admin login, so the test signs in as the subscriber.
		const context = await browser.newContext( {
			baseURL,
			storageState: { cookies: [], origins: [] },
		} );
		const page = await context.newPage();

		await page.goto( '/wp-login.php' );
		await page
			.getByLabel( 'Username or Email Address' )
			.fill( SUBSCRIBER.username );
		await page
			.getByLabel( 'Password', { exact: true } )
			.fill( SUBSCRIBER.password );
		await page.getByRole( 'button', { name: 'Log In' } ).click();
		await page.waitForURL( /wp-admin/ );

		await expect(
			page.getByRole( 'link', { name: 'Social Dispatch', exact: true } )
		).toHaveCount( 0 );

		const response = await page.goto(
			'/wp-admin/admin.php?page=social-dispatch'
		);
		expect( response?.status() ).toBe( 403 );
		await expect( page.locator( '#social-dispatch-root' ) ).toHaveCount(
			0
		);

		const list = await page.goto(
			'/wp-admin/edit.php?post_type=socdis_social_post'
		);
		expect( list?.status() ).toBe( 403 );

		// The screens added beside the queue are closed to them in the same way.
		for ( const slug of [
			'social-dispatch-calendar',
			'social-dispatch-accounts',
			'social-dispatch-audit',
		] ) {
			const screen = await page.goto(
				`/wp-admin/admin.php?page=${ slug }`
			);
			expect( screen?.status() ).toBe( 403 );
		}

		await context.close();
	} );
} );
