/**
 * End-to-end checks for the Phase 4 screens: the permissions matrix, the
 * Social Posts list and edit screens, the Social Queue and the block editor
 * sidebar.
 *
 * Rules protected: an administrator can grant an action from the matrix and
 * check an account's health; a
 * social post is sent where the user holds Send (Example 3); a bulk action
 * reports what it changed (Example 15); and a post can be shared from the
 * block editor.
 *
 * The test site turns on the mock platform (tests/e2e/mu-plugins), so an
 * account can be added without a real platform.
 *
 * @since 0.2.0
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

// A label no earlier run used, so the suite can run twice against one site.
const ACCOUNT = `E2E page ${ Date.now() }`;
const POST_TEXT = `Hello from Social Posts ${ Date.now() }`;

test.describe( 'Social Dispatch screens', () => {
	test.describe.configure( { mode: 'serial' } );

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'social-dispatch' );
	} );

	test( 'an administrator adds an account and grants an action in the matrix', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=social-dispatch' );
		await page
			.getByRole( 'tab', { name: 'Accounts and permissions' } )
			.click();

		await page
			.getByLabel( 'New mock account (for testing)' )
			.fill( ACCOUNT );
		await page.getByRole( 'button', { name: 'Add mock account' } ).click();

		const grant = page.getByLabel( `Create for Author on ${ ACCOUNT }` );
		await expect( grant ).not.toBeChecked();
		await grant.click();
		await expect( grant ).toBeChecked();

		// The grant is stored, not just drawn: it survives a reload.
		await page.reload();
		await page
			.getByRole( 'tab', { name: 'Accounts and permissions' } )
			.click();
		await expect(
			page.getByLabel( `Create for Author on ${ ACCOUNT }` )
		).toBeChecked();
	} );

	test( 'an administrator checks an account and sees its health and posting limits', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=social-dispatch' );
		await page
			.getByRole( 'tab', { name: 'Accounts and permissions' } )
			.click();

		// One health block per account; the newest account is the one this suite added.
		const health = page.locator( '.socdis-health' ).last();
		await expect( health ).toContainText( 'Not checked yet.' );
		await health.getByRole( 'button', { name: 'Check now' } ).click();
		await expect( health ).toContainText( 'Working when last checked' );
		await expect( health ).toContainText(
			'Posts in the last 24 hours: 0 of 50'
		);
	} );

	test( 'the connect form shows each platform its own fields and never the mock platform', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=social-dispatch' );
		await page
			.getByRole( 'tab', { name: 'Accounts and permissions' } )
			.click();

		const platform = page.getByLabel( 'Platform' );
		await expect( platform.getByRole( 'option' ) ).toContainText( [
			'Discord',
			'Bluesky',
			'Facebook Pages',
			'Instagram',
			'Threads',
		] );
		await expect(
			platform.getByRole( 'option', { name: 'Mock' } )
		).toHaveCount( 0 );

		await platform.selectOption( { label: 'Bluesky' } );
		await expect( page.getByLabel( 'Handle' ) ).toBeVisible();
		await expect( page.getByLabel( 'App password' ) ).toHaveAttribute(
			'type',
			'password'
		);

		// An OAuth platform asks for its app first, and shows the exact address to register with it.
		await platform.selectOption( { label: 'Threads' } );
		await expect( page.getByLabel( 'App ID' ) ).toBeVisible();
		await expect( page.locator( '.socdis-connect-uri' ) ).toContainText(
			'admin-post.php?action=socdis_oauth_callback&platform=threads'
		);

		// The setup steps are on the form, with a direct link to where the app is created.
		await expect(
			page.getByText( 'add the Access the Threads API use case' )
		).toBeVisible();
		await expect(
			page.getByRole( 'link', {
				name: 'Create the app at Meta for Developers',
			} )
		).toHaveAttribute(
			'href',
			'https://developers.facebook.com/apps/creation/'
		);

		// A refusal comes back as a message, not as a broken screen.
		await platform.selectOption( { label: 'Discord' } );
		await page
			.getByLabel( 'Webhook URL' )
			.fill( 'https://example.org/not-a-webhook' );
		await page
			.getByRole( 'button', { name: 'Connect', exact: true } )
			.click();
		await expect(
			page
				.getByRole( 'tabpanel' )
				.getByText( 'not a Discord webhook URL' )
		).toBeVisible();
	} );

	test( 'a social post is written on the Social Posts screen, scheduled, then unscheduled in bulk from the queue', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage(
			'edit.php',
			'post_type=socdis_social_post'
		);
		await expect(
			page.getByRole( 'heading', { level: 1, name: 'Social Posts' } )
		).toBeVisible();
		await page
			.locator( '.page-title-action' )
			.filter( { hasText: 'Add Social Post' } )
			.click();

		// Adding an account stores the text typed so far, and the post begun on the "Add" screen becomes one that can be reopened.
		await page.getByLabel( 'Post text' ).fill( POST_TEXT );
		await page
			.getByLabel( 'Add an account' )
			.selectOption( { label: ACCOUNT } );
		await page.getByRole( 'button', { name: 'Add', exact: true } ).click();
		await expect( page.locator( '.socdis-target' ) ).toContainText(
			'Draft'
		);
		await expect( page ).toHaveURL( /post\.php\?post=\d+&action=edit/ );
		await expect( page.getByLabel( 'Post text' ) ).toHaveValue( POST_TEXT );

		await page
			.getByRole( 'button', { name: 'Publish all drafts' } )
			.click();
		await expect(
			page.locator( '.components-notice__content' )
		).toContainText( '1 account scheduled to send.' );
		await expect( page.locator( '.socdis-target' ) ).toContainText(
			'Scheduled'
		);

		// WordPress's own list shows the post by its text, with the state on each account.
		await admin.visitAdminPage(
			'edit.php',
			'post_type=socdis_social_post'
		);
		const listed = page
			.locator( '#the-list tr' )
			.filter( { hasText: POST_TEXT } );
		await expect( listed ).toContainText( `${ ACCOUNT }: Scheduled` );
		await listed.getByRole( 'link', { name: POST_TEXT } ).first().click();
		await expect( page.getByLabel( 'Post text' ) ).toHaveValue( POST_TEXT );

		await admin.visitAdminPage( 'admin.php', 'page=social-dispatch' );
		await page.getByRole( 'tab', { name: 'Social Queue' } ).click();
		const row = page.getByRole( 'row' ).filter( { hasText: POST_TEXT } );
		await expect( row ).toContainText( 'Scheduled' );

		await page.getByLabel( `Select ${ POST_TEXT }` ).check();
		await page.getByLabel( 'Bulk action' ).selectOption( 'unschedule' );
		await page
			.getByRole( 'button', { name: 'Apply to 1 selected' } )
			.click();
		await expect(
			page.locator( '.components-notice__content' )
		).toContainText( '1 changed.' );
		await expect( row ).toContainText( 'Approved, not scheduled' );
	} );

	test( 'a post is shared from the block editor sidebar', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const post = await requestUtils.createPost( {
			title: 'Shared from the editor',
			status: 'draft',
		} );
		await admin.editPost( post.id );

		await page
			.getByRole( 'region', { name: 'Editor top bar' } )
			.getByRole( 'button', { name: 'Social Dispatch' } )
			.click();
		const sidebar = page.locator( '.socdis-sidebar' );
		await sidebar
			.getByLabel( 'Add an account' )
			.selectOption( { label: ACCOUNT } );
		await sidebar
			.getByRole( 'button', { name: 'Add', exact: true } )
			.click();

		const target = sidebar.locator( '.socdis-target' );
		await expect( target ).toContainText( ACCOUNT );
		await expect( target ).toContainText( 'Draft' );
		await expect(
			target.getByLabel( 'Text for this account' )
		).toHaveValue( 'Shared from the editor' );
	} );
} );
