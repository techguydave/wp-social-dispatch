/**
 * End-to-end checks for the Phase 4 screens: the permissions matrix, the
 * composer, the Social Queue and the block editor sidebar.
 *
 * Rules protected: an administrator can grant an action from the matrix; a
 * composed post is sent where the user holds Send (Example 3); a bulk action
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
const POST_TEXT = `Hello from the composer ${ Date.now() }`;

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

	test( 'a composed post is scheduled, then unscheduled in bulk from the queue', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=social-dispatch' );
		await page.getByRole( 'tab', { name: 'Compose' } ).click();
		await page.getByLabel( 'Post text' ).fill( POST_TEXT );
		await page.getByRole( 'button', { name: 'Save draft' } ).click();

		await page
			.getByLabel( 'Add an account' )
			.selectOption( { label: ACCOUNT } );
		await page.getByRole( 'button', { name: 'Add', exact: true } ).click();
		await expect( page.locator( '.socdis-target' ) ).toContainText(
			'Draft'
		);

		await page
			.getByRole( 'button', { name: 'Publish all drafts' } )
			.click();
		await expect(
			page.locator( '.components-notice__content' )
		).toContainText( '1 account scheduled to send.' );
		await expect( page.locator( '.socdis-target' ) ).toContainText(
			'Scheduled'
		);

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
