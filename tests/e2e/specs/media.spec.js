/**
 * End-to-end check for media edits in the composer (1.4.0).
 *
 * Rules protected: an image outside the platform's shapes is flagged with a
 * crop offered as the fix, also while the account follows the post in
 * everything else ("Customise for this account" is off, 2.2.0); a crop is
 * stored per account by Save and shown in the preview; "Use the original"
 * takes it away again.
 *
 * The test site turns on the mock platform (tests/e2e/mu-plugins), whose
 * shape rule matches Instagram's (4:5 to 1.91:1).
 *
 * @since 1.4.0
 */

const path = require( 'path' );
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

// A label no earlier run used, so the suite can run twice against one site.
const ACCOUNT = `E2E media ${ Date.now() }`;

test.describe( 'Media edits', () => {
	test.describe.configure( { mode: 'serial' } );

	/**
	 * The post being shared, with a 3:1 banner as its featured image.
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
		const media = await requestUtils.uploadMedia(
			path.join( __dirname, '..', 'fixtures', 'wide-banner.png' )
		);
		const post = await requestUtils.createPost( {
			title: `Media edits ${ Date.now() }`,
			content: 'A wide banner',
			status: 'publish',
			featured_media: media.id,
		} );
		postId = post.id;
		await requestUtils.rest( {
			method: 'POST',
			path: `/social-dispatch/v1/items/${ postId }/targets`,
			data: { account_id: account.id },
		} );
	} );

	test( 'a wide image is flagged, cropped for one account, then put back', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage(
			'admin.php',
			`page=social-dispatch-posts&socdis_item=${ postId }`
		);
		// A shared post opens on its first account. Nothing is customised for it, and the image that cannot go out as it is shows all the same.
		const card = page.locator( '.socdis-composer__main' );
		const edits = card.locator( '.socdis-media-edits' );
		await expect(
			card.getByLabel( 'Customise for this account' )
		).not.toBeChecked();
		await expect( edits ).toContainText( 'crop it' );

		await card.getByRole( 'button', { name: 'Crop', exact: true } ).click();
		const dialog = page.getByRole( 'dialog' );
		await dialog
			.getByRole( 'button', { name: '1:1', exact: true } )
			.click();
		await expect( dialog ).toContainText( '200 × 200 pixels' );
		await dialog.getByRole( 'button', { name: 'Use this crop' } ).click();

		await expect( edits ).toContainText( 'Cropped for this account.' );
		await expect( edits ).not.toContainText( 'crop it' );
		await page
			.locator( '.socdis-bar' )
			.getByRole( 'button', { name: 'Save', exact: true } )
			.click();
		await expect( page.locator( '.socdis-said' ) ).toContainText(
			'Saved.'
		);

		// The crop is stored: it is still there after a reload, and it is not what "Customise" stands for.
		await page.reload();
		await expect( edits ).toContainText( 'Cropped for this account.' );
		await expect(
			card.getByLabel( 'Customise for this account' )
		).not.toBeChecked();

		await card.getByRole( 'button', { name: 'Use the original' } ).click();
		await expect( edits ).toContainText( 'crop it' );
	} );
} );
