/**
 * End-to-end checks that a theme's styles stay out of the plugin's screens (2.1.1).
 *
 * Rule protected (docs/ARCHITECTURE.md, section 9, "Screens"): the sharing
 * screens are drawn with WordPress's own components and styles, so whatever
 * theme a site runs, the composer page looks the same, and in the block
 * editor the sidebar and the composer over a post look like WordPress's own
 * panels around them. A post's own editor canvas still gets the theme's
 * styles, which shows the theme was really in force.
 *
 * The loud theme (tests/e2e/loud-theme) styles the editor in every way a
 * theme can: theme.json, an editor style sheet and a style sheet for blocks,
 * all in a fantasy font with wide letter spacing. The suite turns it on and
 * puts the site's theme back at the end. WordPress itself loads a theme's
 * style sheet for blocks into the block editor's whole page, not only its
 * canvas, so there the loud body font reaches WordPress's own panels too:
 * the plugin cannot stop that, and the test asks only that its screens
 * follow WordPress's panels and nothing more of the theme.
 *
 * @since 2.1.1
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

// Names no earlier run used, so the suite can run twice against one site.
const STAMP = Date.now();
const ACCOUNT = `E2E theme ${ STAMP }`;
const TITLE = `Loud theme ${ STAMP }`;
const WORDS = `Loud words ${ STAMP }`;

/**
 * Reads how an element is drawn.
 *
 * @param {import('@playwright/test').Locator} locator The element.
 * @return {Promise<{fontFamily: string, letterSpacing: string, fontSize: string}>} Its computed font.
 */
const fontOf = ( locator ) =>
	locator.evaluate( ( element ) => {
		const style = window.getComputedStyle( element );
		return {
			fontFamily: style.fontFamily,
			letterSpacing: style.letterSpacing,
			fontSize: style.fontSize,
		};
	} );

/**
 * Checks that an element shows none of the loud theme's typography.
 *
 * @param {import('@playwright/test').Locator} locator The element.
 * @return {Promise<void>}
 */
const expectQuiet = async ( locator ) => {
	const font = await fontOf( locator );
	expect( font.fontFamily ).not.toContain( 'fantasy' );
	expect( font.letterSpacing ).not.toBe( '4px' );
	expect( [ '30px', '40px' ] ).not.toContain( font.fontSize );
};

/**
 * Checks that an element is drawn in the same font as a part of WordPress's
 * own screen, and in none of the theme's sizes.
 *
 * @param {import('@playwright/test').Locator}          locator The element.
 * @param {{fontFamily: string, letterSpacing: string}} theirs  The font of WordPress's own element.
 * @return {Promise<void>}
 */
const expectLikeWordPress = async ( locator, theirs ) => {
	const font = await fontOf( locator );
	const what = locator.toString();
	expect( font.fontFamily, what ).toBe( theirs.fontFamily );
	expect( font.letterSpacing, what ).toBe( theirs.letterSpacing );
	expect( [ '30px', '40px', '64px' ], what ).not.toContain( font.fontSize );
};

test.describe( 'A theme’s styles', () => {
	test.describe.configure( { mode: 'serial' } );

	/**
	 * The theme the site ran before the suite, put back afterwards.
	 *
	 * @type {string}
	 */
	let before = '';

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'social-dispatch' );
		await requestUtils.rest( {
			method: 'POST',
			path: '/social-dispatch/v1/accounts/mock',
			data: { label: ACCOUNT },
		} );
		const [ active ] = await requestUtils.rest( {
			path: '/wp/v2/themes',
			params: { status: 'active' },
		} );
		before = active.stylesheet;
		await requestUtils.activateTheme( 'socdis-loud' );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		if ( before ) {
			await requestUtils.activateTheme( before );
		}
	} );

	test( 'reach a post’s canvas, and the sidebar and the composer over it follow WordPress’s panels', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const post = await requestUtils.createPost( {
			title: TITLE,
			content: `<!-- wp:paragraph --><p>${ WORDS }</p><!-- /wp:paragraph -->`,
			status: 'draft',
		} );
		await admin.editPost( post.id );

		// The theme is in force: the post's own words are drawn in its font.
		const words = editor.canvas.getByText( WORDS );
		await expect( words ).toBeVisible();
		const loud = await fontOf( words );
		expect( loud.fontFamily ).toContain( 'fantasy' );
		expect( loud.fontSize ).toBe( '40px' );

		// The plugin's sidebar follows WordPress's own panels, not the theme.
		// WordPress's own text and controls, read before the composer opens,
		// because a dialog hides the page behind it. Browsers give form controls
		// their own letter spacing, so controls are compared with a control.
		const wordpress = await fontOf(
			page.getByRole( 'region', { name: 'Editor settings' } )
		);
		const control = await fontOf(
			page
				.getByRole( 'region', { name: 'Editor top bar' } )
				.getByRole( 'button', { name: 'Publish', exact: true } )
		);
		await editor.openDocumentSettingsSidebar();
		await page
			.locator( '.socdis-summary-row' )
			.getByRole( 'button', {
				name: /^Social: .+\. Open Social Dispatch$/,
			} )
			.click();
		const sidebar = page.locator( '.socdis-sidebar' );
		const tick = sidebar.getByLabel( `Share to ${ ACCOUNT }` );
		await expect( tick ).toBeVisible();
		await expectLikeWordPress( sidebar, wordpress );
		await expectLikeWordPress(
			sidebar.getByRole( 'button', { name: ACCOUNT } ).first(),
			control
		);
		await expectLikeWordPress(
			sidebar.getByRole( 'button', { name: 'Share now' } ),
			control
		);

		// So does the composer over the post.
		await tick.check();
		await sidebar.getByRole( 'button', { name: ACCOUNT } ).first().click();
		const dialog = page.getByRole( 'dialog', {
			name: `Share “${ TITLE }”`,
		} );
		await expect( dialog ).toBeVisible();
		await expectLikeWordPress(
			dialog.getByRole( 'heading' ).first(),
			wordpress
		);
		await dialog.getByLabel( 'Customise for this account' ).check();
		// WordPress's text fields set their own font, so the theme's is not in one at all.
		await expectQuiet( dialog.getByLabel( 'Text for this account' ) );
	} );

	test( 'do not reach the composer page of a social post', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage(
			'post-new.php',
			'post_type=socdis_social_post'
		);
		const text = page.getByLabel( 'Post text' );
		await expect( text ).toBeVisible();
		await expectQuiet( text );
		await expectQuiet( page.getByLabel( `Share to ${ ACCOUNT }` ) );
		await expectQuiet( page.locator( '.socdis-bar' ) );
	} );
} );
