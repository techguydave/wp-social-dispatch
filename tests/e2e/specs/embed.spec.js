/**
 * End-to-end check for embeds in the composer (1.5.0).
 *
 * Rules protected: "Send as an embed" fills the card from the post (title and
 * excerpt) until a field is changed for the account; the change and the
 * colour are stored per account by Save and drawn in the preview; turning
 * the switch off takes the embed away again. The switch is a setting of the
 * account, beside "Customise for this account" and not behind it (2.2.0).
 * Where the post gives
 * the card nothing (a social post written in the plugin), turning the switch
 * on fills the card from the text already typed (2.0.0); a card the post
 * fills is never overwritten that way.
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

	/**
	 * A social post written in the plugin, which has no title or excerpt to give a card.
	 *
	 * @type {number}
	 */
	let ownId = 0;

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
		const own = await requestUtils.rest( {
			method: 'POST',
			path: '/social-dispatch/v1/items',
			data: {
				text: 'Saturday club ride\nMeet at nine at the clock tower.\nCoffee after.',
			},
		} );
		ownId = own.id;
		await requestUtils.rest( {
			method: 'POST',
			path: `/social-dispatch/v1/items/${ ownId }/targets`,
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
		// A shared post opens on its first account: the fields in the middle, the preview beside them.
		const card = page.locator( '.socdis-composer__main' );
		const preview = page.locator(
			'.socdis-composer__preview .socdis-pv__embed'
		);
		const save = page
			.locator( '.socdis-bar' )
			.getByRole( 'button', { name: 'Save', exact: true } );
		await expect(
			card.getByRole( 'heading', { name: ACCOUNT } )
		).toBeVisible();
		await expect( preview ).toHaveCount( 0 );
		// The account follows the post in its wording, and can still be sent as an embed.
		await expect(
			card.getByLabel( 'Customise for this account' )
		).not.toBeChecked();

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
		await save.click();
		await expect( page.locator( '.socdis-said' ) ).toContainText(
			'Saved.'
		);

		// The embed is stored: it is still there after a reload.
		await page.reload();
		await expect( card.getByLabel( 'Embed title' ) ).toHaveValue(
			'Spring sale: 20% off'
		);
		await expect(
			card.getByText( 'Changed for this account.' )
		).toBeVisible();

		await card.getByLabel( 'Send as an embed' ).uncheck();
		await expect( preview ).toHaveCount( 0 );
		await save.click();
		await expect( page.locator( '.socdis-said' ) ).toContainText(
			'Saved.'
		);
		await page.reload();
		await expect( card.getByLabel( 'Send as an embed' ) ).not.toBeChecked();
	} );

	test( 'a card that would start out blank is filled from the text already typed', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage(
			'admin.php',
			`page=social-dispatch-posts&socdis_item=${ ownId }`
		);
		// A post written for social accounts opens on its own text; a click on the account shows what that account posts.
		const account = page
			.locator( '.socdis-dest' )
			.filter( { hasText: ACCOUNT } )
			.getByRole( 'button', { name: ACCOUNT } );
		await account.click();
		const card = page.locator( '.socdis-composer__main' );
		const title = card.getByLabel( 'Embed title' );
		const description = card.getByLabel( 'Embed description' );

		// The first line is the title, which opens the link; the rest is the description.
		await card.getByLabel( 'Send as an embed' ).check();
		await expect( title ).toHaveValue( 'Saturday club ride' );
		await expect( description ).toHaveValue(
			'Meet at nine at the clock tower.\nCoffee after.'
		);
		await expect(
			page.locator( '.socdis-composer__preview .socdis-pv__embed' )
		).toContainText( 'Meet at nine at the clock tower.' );

		// What was filled in is the account's own from then on: it is stored, and it stays when the switch is left on.
		await title.fill( 'Saturday ride' );
		await page
			.locator( '.socdis-bar' )
			.getByRole( 'button', { name: 'Save', exact: true } )
			.click();
		await expect( page.locator( '.socdis-said' ) ).toContainText(
			'Saved.'
		);
		await page.reload();
		await account.click();
		await expect( title ).toHaveValue( 'Saturday ride' );
		await expect( description ).toHaveValue(
			'Meet at nine at the clock tower.\nCoffee after.'
		);
	} );
} );
