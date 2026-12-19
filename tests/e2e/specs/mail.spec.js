/**
 * End-to-end checks of the email a submission sends (2.1.1).
 *
 * Rule protected (docs/ARCHITECTURE.md, section 11, "Notifications and health"): when an
 * author submits a post for approval, everyone who holds Approve on the
 * account is told by email, and the author, who did it, is not.
 *
 * The test site keeps outgoing mail instead of sending it
 * (tests/e2e/mu-plugins/socdis-e2e-mail.php), and an administrator reads it
 * back through GET /socdis-e2e/v1/mail.
 *
 * @since 2.1.1
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

// Names no earlier run used, so the suite can run twice against one site.
const STAMP = Date.now();
const ACCOUNT = `E2E mail ${ STAMP }`;
const WRITTEN = `Waiting for approval ${ STAMP }`;
const AUTHOR = {
	username: `socdis-e2e-mail-author-${ STAMP }`,
	email: `socdis-e2e-mail-author-${ STAMP }@example.com`,
	password: 'socdis-e2e-author-password',
	roles: [ 'author' ],
};
const APPROVER = {
	username: `socdis-e2e-mail-approver-${ STAMP }`,
	email: `socdis-e2e-mail-approver-${ STAMP }@example.com`,
	password: 'socdis-e2e-approver-password',
	roles: [ 'editor' ],
};

test.describe( 'Email', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'social-dispatch' );
		const account = await requestUtils.rest( {
			method: 'POST',
			path: '/social-dispatch/v1/accounts/mock',
			data: { label: ACCOUNT },
		} );
		const author = await requestUtils.createUser( AUTHOR );
		const approver = await requestUtils.createUser( APPROVER );
		for ( const [ user, action ] of [
			[ author, 'create' ],
			[ approver, 'approve' ],
		] ) {
			await requestUtils.rest( {
				method: 'POST',
				path: '/social-dispatch/v1/grants',
				data: {
					account_id: account.id,
					principal_type: 'user',
					principal: String( user.id ),
					action,
				},
			} );
		}
	} );

	test( 'a submission for approval emails the account’s approvers and not its author', async ( {
		browser,
		baseURL,
		requestUtils,
	} ) => {
		// A fresh context with no stored admin login, so the test signs in as the author.
		const context = await browser.newContext( {
			baseURL,
			storageState: { cookies: [], origins: [] },
		} );
		const theirs = await context.newPage();
		await theirs.goto( '/wp-login.php' );
		await theirs
			.getByLabel( 'Username or Email Address' )
			.fill( AUTHOR.username );
		await theirs
			.getByLabel( 'Password', { exact: true } )
			.fill( AUTHOR.password );
		await theirs.getByRole( 'button', { name: 'Log In' } ).click();
		await theirs.waitForURL( /wp-admin/ );
		await theirs.goto(
			'/wp-admin/post-new.php?post_type=socdis_social_post'
		);
		await theirs.getByLabel( 'Post text' ).fill( WRITTEN );
		await theirs.getByLabel( `Share to ${ ACCOUNT }` ).check();
		await theirs
			.locator( '.socdis-bar' )
			.getByRole( 'button', { name: 'Submit for approval' } )
			.click();
		await expect( theirs.locator( '.socdis-said' ) ).toContainText(
			'1 account submitted for approval.'
		);
		await context.close();

		const mail = await requestUtils.rest( { path: '/socdis-e2e/v1/mail' } );
		const about = mail.filter(
			( email ) =>
				typeof email?.message === 'string' &&
				email.message.includes( ACCOUNT )
		);
		const to = ( person ) =>
			about.filter( ( email ) =>
				[].concat( email.to ).includes( person.email )
			);

		const told = to( APPROVER );
		expect( told ).toHaveLength( 1 );
		expect( told[ 0 ].message ).toContain(
			`A post for ${ ACCOUNT } is waiting for approval`
		);
		expect( told[ 0 ].subject ).toContain( 'Social Dispatch' );
		expect( to( AUTHOR ) ).toHaveLength( 0 );
	} );
} );
