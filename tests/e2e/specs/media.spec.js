/**
 * End-to-end check for media edits on the Social Posts edit page (1.4.0).
 *
 * Rules protected: an image outside the platform's shapes is flagged with a
 * crop offered as the fix; a crop is stored per account by Save changes and
 * shown in the preview; "Use the original" takes it away again.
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
		await page.getByRole( 'tab', { name: ACCOUNT } ).click();
		const card = page.locator( '.socdis-target' );
		const edits = card.locator( '.socdis-media-edits' );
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
		await page.getByRole( 'button', { name: 'Save changes' } ).click();
		await expect( page.locator( '.components-notice' ) ).toContainText(
			'Saved.'
		);

		// The crop is stored: it is still there after a reload.
		await page.reload();
		await page.getByRole( 'tab', { name: ACCOUNT } ).click();
		await expect( edits ).toContainText( 'Cropped for this account.' );

		await card.getByRole( 'button', { name: 'Use the original' } ).click();
		await expect( edits ).toContainText( 'crop it' );
	} );
} );
