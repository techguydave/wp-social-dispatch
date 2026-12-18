/**
 * End-to-end check for shared media (2.3.0, backlog B4).
 *
 * Rules protected: the media of the post goes to every account in one order,
 * up to what the strictest ticked platform takes; one account adds images of
 * its own, leaves a shared one out and orders all of them in a dialog, and
 * the other accounts keep the shared order; a shared blog post starts from
 * its featured image and can follow it again.
 *
 * The test site turns on the mock platform (tests/e2e/mu-plugins), which
 * takes four images in a post.
 *
 * @since 2.3.0
 */

const path = require( 'path' );
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

// Labels no earlier run used, so the suite can run twice against one site.
const STAMP = Date.now();
const FIRST = `E2E shared A ${ STAMP }`;
const SECOND = `E2E shared B ${ STAMP }`;
const POST_TEXT = `Fresh bread ${ STAMP }`;

/**
 * Uploads one of the square test images.
 *
 * @param {Object} requestUtils The REST helpers.
 * @param {string} colour       Which image: red, blue, green or gold.
 * @return {Promise<Object>} The attachment, as the REST API returns it.
 */
function upload( requestUtils, colour ) {
	return requestUtils.uploadMedia(
		path.join( __dirname, '..', 'fixtures', `square-${ colour }.png` )
	);
}

/**
 * Finds an account's row in the composer's list.
 *
 * @param {Object} page  The page.
 * @param {string} label The account's label.
 * @return {Object} The row.
 */
function rowOf( page, label ) {
	return page.locator( '.socdis-dest' ).filter( { hasText: label } );
}

test.describe( 'Shared media', () => {
	test.describe.configure( { mode: 'serial' } );

	/**
	 * The social post, the two accounts and the images.
	 *
	 * @type {Object}
	 */
	const made = {};

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'social-dispatch' );
		for ( const [ key, label ] of [
			[ 'first', FIRST ],
			[ 'second', SECOND ],
		] ) {
			made[ key ] = await requestUtils.rest( {
				method: 'POST',
				path: '/social-dispatch/v1/accounts/mock',
				data: { label },
			} );
		}
		for ( const colour of [ 'red', 'blue', 'green', 'gold' ] ) {
			made[ colour ] = await upload( requestUtils, colour );
		}
		const item = await requestUtils.rest( {
			method: 'POST',
			path: '/social-dispatch/v1/items',
			data: { text: POST_TEXT },
		} );
		made.item = item.id;
		for ( const account of [ made.first, made.second ] ) {
			await requestUtils.rest( {
				method: 'POST',
				path: `/social-dispatch/v1/items/${ item.id }/targets`,
				data: { account_id: account.id },
			} );
		}
		await requestUtils.rest( {
			method: 'POST',
			path: `/social-dispatch/v1/items/${ item.id }`,
			data: { media: [ made.red.id, made.blue.id ] },
		} );
	} );

	test( 'the post’s media goes to every account in one order', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await admin.visitAdminPage(
			'admin.php',
			`page=social-dispatch-posts&socdis_item=${ made.item }`
		);
		const fields = page.locator( '.socdis-composer__main' );
		const strip = fields.getByRole( 'list', {
			name: 'Media for every account',
		} );
		await expect( strip.getByRole( 'img' ) ).toHaveCount( 2 );
		await expect( fields ).toContainText( '2 of 4' );
		await expect( fields ).toContainText(
			'Every account gets these, in this order. Mock (for testing) takes the fewest: 4.'
		);

		// The arrows move an image; the order is part of what is saved.
		await strip
			.getByRole( 'button', { name: 'Move square-blue earlier' } )
			.click();
		await expect( strip.getByRole( 'img' ).first() ).toHaveAttribute(
			'alt',
			'square-blue'
		);
		await page
			.locator( '.socdis-bar' )
			.getByRole( 'button', { name: 'Save', exact: true } )
			.click();
		await expect( page.locator( '.socdis-said' ) ).toContainText(
			'Saved.'
		);
		const item = await requestUtils.rest( {
			path: `/social-dispatch/v1/items/${ made.item }`,
		} );
		expect( item.media ).toEqual( [ made.blue.id, made.red.id ] );
		for ( const target of item.targets ) {
			expect( target.content.media ).toEqual( [
				made.blue.id,
				made.red.id,
			] );
		}
	} );

	test( 'one account adds, leaves out and orders its images; the other keeps the shared order', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		// An image added for the first account only.
		const before = await requestUtils.rest( {
			path: `/social-dispatch/v1/items/${ made.item }`,
		} );
		const first = before.targets.find(
			( target ) => target.account_id === made.first.id
		);
		await requestUtils.rest( {
			method: 'POST',
			path: `/social-dispatch/v1/targets/${ first.id }`,
			data: { override: { extra_media: [ made.green.id ] } },
		} );

		await admin.visitAdminPage(
			'admin.php',
			`page=social-dispatch-posts&socdis_item=${ made.item }`
		);
		await rowOf( page, FIRST )
			.getByRole( 'button', { name: FIRST } )
			.click();
		const fields = page.locator( '.socdis-composer__main' );
		await expect( fields ).toContainText(
			'2 shared and 1 only for this account.'
		);
		await expect( fields ).toContainText( 'Only here' );

		await fields
			.getByRole( 'button', { name: 'Arrange for this account' } )
			.click();
		const dialog = page.getByRole( 'dialog', {
			name: `Media for ${ FIRST }`,
		} );
		await expect( dialog ).toContainText( '3 of 4' );
		// The account's own image goes first, and a shared one is left out for this account only.
		await dialog
			.getByRole( 'button', { name: 'Move square-green earlier' } )
			.click();
		await dialog
			.getByRole( 'button', { name: 'Move square-green earlier' } )
			.click();
		await dialog
			.getByRole( 'button', {
				name: `Leave square-red out for ${ FIRST }`,
			} )
			.click();
		await expect( dialog ).toContainText( 'Shared, but left out here' );
		await expect( dialog ).toContainText( '2 of 4' );
		await dialog.getByRole( 'button', { name: 'Done' } ).click();
		await expect( fields ).toContainText(
			'1 shared, 1 only for this account and 1 shared left out.'
		);
		await expect( rowOf( page, FIRST ) ).toContainText( 'Customised' );

		await page
			.locator( '.socdis-bar' )
			.getByRole( 'button', { name: 'Save', exact: true } )
			.click();
		await expect( page.locator( '.socdis-said' ) ).toContainText(
			'Saved.'
		);
		const item = await requestUtils.rest( {
			path: `/social-dispatch/v1/items/${ made.item }`,
		} );
		const media = Object.fromEntries(
			item.targets.map( ( target ) => [
				target.account_id,
				target.content.media,
			] )
		);
		expect( media[ made.first.id ] ).toEqual( [
			made.green.id,
			made.blue.id,
		] );
		expect( media[ made.second.id ] ).toEqual( [
			made.blue.id,
			made.red.id,
		] );

		// The image left out can be put back.
		await fields
			.getByRole( 'button', { name: 'Arrange for this account' } )
			.click();
		await dialog
			.getByRole( 'button', { name: 'Put back square-red' } )
			.click();
		await expect( dialog ).toContainText( '3 of 4' );
		await dialog.getByRole( 'button', { name: 'Cancel' } ).click();
		await expect( fields ).toContainText(
			'1 shared, 1 only for this account and 1 shared left out.'
		);
	} );

	test( 'a blog post starts from its featured image and can follow it again', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const post = await requestUtils.createPost( {
			title: `Shared media blog ${ STAMP }`,
			content: 'A blog post',
			status: 'publish',
			featured_media: made.gold.id,
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/social-dispatch/v1/items/${ post.id }/targets`,
			data: { account_id: made.first.id },
		} );
		await admin.visitAdminPage(
			'admin.php',
			`page=social-dispatch-posts&socdis_item=${ post.id }`
		);
		await page
			.locator( '.socdis-composer__post' )
			.getByRole( 'button', { name: /The post/ } )
			.click();
		const fields = page.locator( '.socdis-composer__main' );
		await expect( fields ).toContainText(
			'Follows the post’s featured image until you change it here.'
		);
		const strip = fields.getByRole( 'list', {
			name: 'Media for every account',
		} );
		await expect( strip.getByRole( 'img' ) ).toHaveCount( 1 );

		await strip
			.getByRole( 'button', { name: 'Remove square-gold' } )
			.click();
		await page
			.locator( '.socdis-bar' )
			.getByRole( 'button', { name: 'Save', exact: true } )
			.click();
		await expect( fields ).toContainText( 'Chosen for social accounts.' );
		await expect( strip.getByRole( 'img' ) ).toHaveCount( 0 );

		await fields
			.getByRole( 'button', { name: 'Use the featured image again' } )
			.click();
		await expect( page.locator( '.socdis-said' ) ).toContainText(
			'Every account gets the featured image again.'
		);
		await expect( strip.getByRole( 'img' ) ).toHaveCount( 1 );
	} );
} );
