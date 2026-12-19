/**
 * End-to-end checks that the screens send and approve only what they showed (2.0.0).
 *
 * Rules protected (docs/ARCHITECTURE.md, section 10, threat 6): a screen
 * names the content it showed when it sends or approves, and the server
 * refuses when the content is no longer that. The post's edit page then says
 * so, shows the content as it is now, and sends it on the next press; the
 * Social Posts list does the same for a row action. What the plugin adds to
 * the block editor loads the post again after each save, so a post whose
 * title was just changed in the editor is sent on the first press.
 *
 * The test site turns on the mock platform (tests/e2e/mu-plugins), so an
 * account can be added without a real platform.
 *
 * @since 2.0.0
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

// Names no earlier run used, so the suite can run twice against one site.
const STAMP = Date.now();
const ACCOUNT = `E2E seen ${ STAMP }`;
const FIRST = `First wording ${ STAMP }`;
const SECOND = `Second wording ${ STAMP }`;
const LISTED = `Listed wording ${ STAMP }`;
const LISTED_AFTER = `Listed wording, changed ${ STAMP }`;
const CHANGED = 'changed after you opened it';

test.describe( 'Sending what the screen showed', () => {
	test.describe.configure( { mode: 'serial' } );

	/**
	 * The account the suite shares to.
	 *
	 * @type {number}
	 */
	let accountId = 0;

	/**
	 * Writes a social post with one draft target for the suite's account.
	 *
	 * @param {Object} requestUtils WordPress's request helpers.
	 * @param {string} text         The post text.
	 * @return {Promise<number>} The post's ID.
	 */
	const compose = async ( requestUtils, text ) => {
		const item = await requestUtils.rest( {
			method: 'POST',
			path: '/social-dispatch/v1/items',
			data: { text },
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/social-dispatch/v1/items/${ item.id }/targets`,
			data: { account_id: accountId },
		} );
		return item.id;
	};

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'social-dispatch' );
		const account = await requestUtils.rest( {
			method: 'POST',
			path: '/social-dispatch/v1/accounts/mock',
			data: { label: ACCOUNT },
		} );
		accountId = account.id;
	} );

	test( 'a post that changed after its page loaded is not sent until the page has shown the change', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const itemId = await compose( requestUtils, FIRST );
		await admin.visitAdminPage(
			'post.php',
			`post=${ itemId }&action=edit`
		);
		await expect( page.getByLabel( 'Post text' ) ).toHaveValue( FIRST );

		// Someone changes the text from another window.
		await requestUtils.rest( {
			method: 'POST',
			path: `/social-dispatch/v1/items/${ itemId }`,
			data: { text: SECOND },
		} );

		const share = page.getByRole( 'button', { name: 'Share now' } );
		const said = page.locator( '.socdis-said' );
		await share.click();
		await expect( said ).toContainText( CHANGED );
		// Nothing went out: the account is still a draft, ticked as before.
		await expect(
			page.getByLabel( `Share to ${ ACCOUNT }` )
		).toBeChecked();
		// The page now shows what would be sent.
		await expect( page.getByLabel( 'Post text' ) ).toHaveValue( SECOND );

		await share.click();
		await expect( said ).toContainText( '1 account scheduled to send.' );
		await expect(
			page.locator( '.socdis-dest' ).filter( { hasText: ACCOUNT } )
		).toContainText( 'Scheduled' );
	} );

	test( 'a row action in the list is refused for a post that changed after the list loaded', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const itemId = await compose( requestUtils, LISTED );
		await admin.visitAdminPage( 'admin.php', 'page=social-dispatch-posts' );
		const row = page.getByRole( 'row' ).filter( { hasText: LISTED } );
		await expect( row ).toHaveCount( 1 );

		await requestUtils.rest( {
			method: 'POST',
			path: `/social-dispatch/v1/items/${ itemId }`,
			data: { text: LISTED_AFTER },
		} );

		await row.getByRole( 'button', { name: /^Send:/ } ).click();
		await expect(
			page.locator( '.components-notice__content' )
		).toContainText( CHANGED );
		// The list loaded again and shows the post as it is, still a draft.
		const fresh = page
			.getByRole( 'row' )
			.filter( { hasText: LISTED_AFTER } );
		await expect( fresh ).toHaveCount( 1 );
		await expect( fresh ).toContainText( 'Draft' );

		await fresh.getByRole( 'button', { name: /^Send:/ } ).click();
		await expect(
			page.locator( '.components-notice__content' )
		).not.toContainText( CHANGED );
		await expect( fresh ).toContainText( 'Scheduled' );
	} );

	test( 'the editor loads the post again after a save, so a new title is sent on the first press', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const title = `Before the edit ${ STAMP }`;
		const retitled = `After the edit ${ STAMP }`;
		const post = await requestUtils.createPost( {
			title,
			status: 'draft',
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/social-dispatch/v1/items/${ post.id }/targets`,
			data: { account_id: accountId },
		} );
		await admin.editPost( post.id );
		await page
			.getByRole( 'region', { name: 'Editor top bar' } )
			.getByRole( 'button', { name: 'Social Dispatch' } )
			.click();
		const sidebar = page.locator( '.socdis-sidebar' );
		const account = sidebar
			.locator( '.socdis-dest' )
			.filter( { hasText: ACCOUNT } );
		// The composer over the post shows what the account would post: the title as it was when the editor opened.
		await account.getByRole( 'button', { name: ACCOUNT } ).click();
		const dialog = page.getByRole( 'dialog', {
			name: `Share “${ title }”`,
		} );
		await expect(
			dialog.locator( '.socdis-composer__preview' )
		).toContainText( title );
		await dialog
			.getByRole( 'button', { name: 'Close', exact: true } )
			.first()
			.click();

		await editor.canvas
			.getByRole( 'textbox', { name: 'Add title' } )
			.fill( retitled );
		await editor.saveDraft();

		// No reload: what the plugin shows follows the save by itself, so the composer now has the new title.
		await account.getByRole( 'button', { name: ACCOUNT } ).click();
		const after = page.getByRole( 'dialog', {
			name: `Share “${ retitled }”`,
		} );
		await expect(
			after.locator( '.socdis-composer__preview' )
		).toContainText( retitled );
		await after
			.getByRole( 'button', { name: 'Close', exact: true } )
			.first()
			.click();

		await sidebar.getByRole( 'button', { name: 'Share now' } ).click();
		await expect( sidebar.locator( '.socdis-said' ) ).toContainText(
			'1 account scheduled to send.'
		);
		await expect( account ).toContainText( 'Scheduled' );
	} );
} );
