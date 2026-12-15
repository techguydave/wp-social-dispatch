/**
 * End-to-end check for embeds on the Social Posts edit page (1.5.0).
 *
 * Rules protected: "Send as an embed" fills the card from the post (title and
 * excerpt) until a field is changed for the account; the change and the
 * colour are stored per account by Save changes and drawn in the preview;
 * turning the switch off takes the embed away again.
 *
 * The test site turns on the mock platform (tests/e2e/mu-plugins), which
 * takes embeds like Discord.
 *
 * @since 1.5.0
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

// A label no earlier run used, so the suite can run twice against one site.
const ACCOUNT = `E2E embed ${ Date.now() }`;

test.describe( 'Embeds', () => {
	test.describe.configure( { mode: 'serial' } );

	/**
	 * The post being shared.
	 *
	 * @type {number}
	 */
	let postId = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'social-dispatch' );
		const account = await requestUtils.rest( {
			method: 'POST',
			path: '/social-dispatch/v1/accounts/mock',
			data: { label: ACCOUNT },
		} );
		const post = await requestUtils.createPost( {
			title: 'Spring sale',
			content: 'Everything is cheaper this week.',
			excerpt: 'Twenty percent off everything.',
			status: 'publish',
		} );
		postId = post.id;
		await requestUtils.rest( {
			method: 'POST',
			path: `/social-dispatch/v1/items/${ postId }/targets`,
			data: { account_id: account.id },
		} );
	} );

	test( 'an embed follows the post, is changed for one account, then turned off', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage(
			'admin.php',
			`page=social-dispatch-posts&socdis_item=${ postId }`
		);
		await page.getByRole( 'tab', { name: ACCOUNT } ).click();
		const card = page.locator( '.socdis-target' );
		const preview = card.locator( '.socdis-pv__embed' );
		await expect( preview ).toHaveCount( 0 );

		await card.getByLabel( 'Send as an embed' ).check();
		const title = card.getByLabel( 'Embed title' );
		await expect( title ).toHaveValue( 'Spring sale' );
		await expect( card.getByLabel( 'Embed description' ) ).toHaveValue(
			'Twenty percent off everything.'
		);
		await expect( preview ).toContainText(
			'Twenty percent off everything.'
		);

		await title.fill( 'Spring sale: 20% off' );
		await card.getByRole( 'option', { name: 'Red' } ).click();
		await expect( preview ).toContainText( 'Spring sale: 20% off' );
		await expect( preview ).toHaveCSS(
			'border-inline-start-color',
			'rgb(237, 66, 69)'
		);
		await page.getByRole( 'button', { name: 'Save changes' } ).click();
		await expect( page.locator( '.components-notice' ) ).toContainText(
			'Saved.'
		);

		// The embed is stored: it is still there after a reload.
		await page.reload();
		await page.getByRole( 'tab', { name: ACCOUNT } ).click();
		await expect( card.getByLabel( 'Embed title' ) ).toHaveValue(
			'Spring sale: 20% off'
		);
		await expect(
			card.getByText( 'Changed for this account.' )
		).toBeVisible();

		await card.getByLabel( 'Send as an embed' ).uncheck();
		await expect( preview ).toHaveCount( 0 );
		await page.getByRole( 'button', { name: 'Save changes' } ).click();
		await expect( page.locator( '.components-notice' ) ).toContainText(
			'Saved.'
		);
		await page.reload();
		await page.getByRole( 'tab', { name: ACCOUNT } ).click();
		await expect( card.getByLabel( 'Send as an embed' ) ).not.toBeChecked();
	} );
} );
