/**
 * End-to-end checks for the screens: Settings, the Social Posts list (one
 * row per post since 1.2.0, replacing the Social Queue) and edit screen, the
 * calendar, the audit log and the block editor sidebar.
 *
 * Rules protected: an administrator can grant an action from the matrix, and
 * nothing is stored until Save changes; an account's health can be checked; a
 * social post is sent where the user holds Send (Example 3); a bulk action
 * reports what it changed (Example 15); the list's account actions, the calendar
 * and the audit log show the same posts, the calendar once per post with a
 * card per account and the audit log with the platform's icon; the WordPress
 * Dashboard widget sums up the list; a post can be shared from the block
 * editor and is then listed once, as shared from a post; old addresses of the
 * Social Queue and WordPress's own list arrive at Social Posts; and a general setting is stored only by the Settings screen's one
 * Save bar.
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

/**
 * Unfolds the card of the account this suite added, if it is folded.
 *
 * @param {import('@playwright/test').Page} page The page showing Settings.
 * @return {Promise<void>} Settles when the card is open.
 */
async function openCard( page ) {
	const toggle = page
		.locator( '.socdis-account' )
		.filter( { hasText: ACCOUNT } )
		.getByRole( 'button', { name: ACCOUNT } );
	if ( ( await toggle.getAttribute( 'aria-expanded' ) ) === 'false' ) {
		await toggle.click();
	}
}

test.describe( 'Social Dispatch screens', () => {
	test.describe.configure( { mode: 'serial' } );

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'social-dispatch' );
	} );

	test( 'an administrator adds an account, and a grant is stored only by Save changes', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage(
			'admin.php',
			'page=social-dispatch-accounts'
		);

		// The connect form is behind a button, so the screen opens on the settings and the accounts.
		await expect( page.locator( '.socdis-connect' ) ).toHaveCount( 0 );
		await page
			.getByRole( 'button', { name: 'Connect an account' } )
			.click();

		// The mock platform is one of the platforms in the connect form, where the server turned it on.
		await page
			.getByLabel( 'Platform', { exact: true } )
			.selectOption( 'mock' );
		await page
			.locator( '.socdis-connect' )
			.getByLabel( 'Label' )
			.fill( ACCOUNT );
		await page
			.getByRole( 'button', { name: 'Connect', exact: true } )
			.click();
		await expect(
			page.locator( '.socdis-connect .components-notice__content' )
		).toContainText( `Connected ${ ACCOUNT }.` );

		await openCard( page );

		const grant = page.getByLabel( `Create for Author on ${ ACCOUNT }` );
		await expect( grant ).not.toBeChecked();
		await grant.check();
		await expect( page.locator( '.socdis-savebar' ) ).toContainText(
			'1 unsaved change.'
		);

		// Rule: no autosave. A reload without saving drops the tick, after the browser asked.
		page.once( 'dialog', ( dialog ) => dialog.accept() );
		await page.reload();
		// Account cards start folded, and the whole header unfolds one.
		const header = page
			.locator( '.socdis-account' )
			.filter( { hasText: ACCOUNT } )
			.getByRole( 'button', { name: ACCOUNT } );
		await expect( header ).toHaveAttribute( 'aria-expanded', 'false' );
		await expect( header ).toContainText( 'Mock (for testing)' );
		await openCard( page );
		await expect(
			page.getByLabel( `Create for Author on ${ ACCOUNT }` )
		).not.toBeChecked();

		await page.getByLabel( `Create for Author on ${ ACCOUNT }` ).check();
		await page.getByRole( 'button', { name: 'Save changes' } ).click();
		await expect(
			page.locator( '.socdis-notice .components-notice__content' )
		).toContainText( 'Changes saved.' );

		// The grant is stored, not just drawn: it survives a reload.
		await page.reload();
		await openCard( page );
		await expect(
			page.getByLabel( `Create for Author on ${ ACCOUNT }` )
		).toBeChecked();
	} );

	test( 'an administrator checks an account and sees its health and posting limits', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage(
			'admin.php',
			'page=social-dispatch-accounts'
		);
		await openCard( page );

		const health = page
			.locator( '.socdis-account' )
			.filter( { hasText: ACCOUNT } )
			.locator( '.socdis-health' );
		await expect( health ).toContainText( 'Not checked yet.' );
		await health.getByRole( 'button', { name: 'Check now' } ).click();
		await expect( health ).toContainText( 'Working when last checked' );
		await expect( health ).toContainText(
			'Posts in the last 24 hours: 0 of 50'
		);
	} );

	test( 'the connect form shows each platform its own fields', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage(
			'admin.php',
			'page=social-dispatch-accounts'
		);

		await page
			.getByRole( 'button', { name: 'Connect an account' } )
			.click();
		const platform = page.getByLabel( 'Platform', { exact: true } );
		await expect( platform.getByRole( 'option' ) ).toContainText( [
			'Discord',
			'Bluesky',
			'Facebook Pages',
			'Instagram',
			'Threads',
		] );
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
		await page.getByLabel( 'Bot token' ).fill( 'not-a-bot-token' );
		await page.getByLabel( 'Channel ID' ).fill( '123456789012345678' );
		await page
			.getByRole( 'button', { name: 'Connect', exact: true } )
			.click();
		await expect(
			page
				.locator( '.socdis-connect' )
				.getByText( 'not a Discord bot token' )
		).toBeVisible();
	} );

	test( 'a social post is written on the Social Posts screen, scheduled, then unscheduled in bulk from the list', async ( {
		admin,
		page,
	} ) => {
		// WordPress's own list address arrives at the plugin's list.
		await admin.visitAdminPage(
			'edit.php',
			'post_type=socdis_social_post'
		);
		await expect( page ).toHaveURL( /page=social-dispatch-posts/ );
		await expect(
			page.getByRole( 'heading', { level: 1, name: 'Social Posts' } )
		).toBeVisible();
		// The menu offers "Add Social Post" once the user may create somewhere: this suite's account gives that.
		await expect(
			page
				.locator( '#adminmenu' )
				.getByRole( 'link', { name: 'Add Social Post', exact: true } )
		).toBeVisible();
		await page
			.locator( '.page-title-action' )
			.filter( { hasText: 'Add Social Post' } )
			.click();

		// Adding an account stores the text typed so far, and the post begun on the "Add" screen becomes one that can be reopened.
		await page.getByLabel( 'Post text' ).fill( POST_TEXT );
		await page
			.getByLabel( 'Add an account' )
			.selectOption( { label: `${ ACCOUNT } (Mock (for testing))` } );
		await page.getByRole( 'button', { name: 'Add', exact: true } ).click();
		await expect( page.locator( '.socdis-account-row' ) ).toContainText(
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
		await expect( page.locator( '.socdis-account-row' ) ).toContainText(
			'Scheduled'
		);

		// The list shows the post once, by its text, with the state on each account.
		await admin.visitAdminPage( 'admin.php', 'page=social-dispatch-posts' );
		await expect(
			page.getByRole( 'heading', { level: 1, name: 'Social Posts' } )
		).toBeVisible();
		const listed = page.getByRole( 'row' ).filter( { hasText: POST_TEXT } );
		await expect( listed ).toHaveCount( 1 );
		await expect( listed ).toContainText( 'Standalone' );
		await expect( listed.locator( '.socdis-accounts-list' ) ).toContainText(
			ACCOUNT
		);
		await listed.getByRole( 'link', { name: POST_TEXT } ).first().click();
		await expect( page.getByLabel( 'Post text' ) ).toHaveValue( POST_TEXT );

		// The old Social Queue address arrives here too.
		await admin.visitAdminPage( 'admin.php', 'page=social-dispatch-queue' );
		await expect( page ).toHaveURL( /page=social-dispatch-posts/ );
		// The state views count what the list holds.
		await expect(
			page.locator( '.subsubsub' ).getByRole( 'button', {
				name: /^Scheduled \(\d+\)$/,
			} )
		).toBeVisible();
		await page.getByLabel( 'Search posts' ).first().fill( POST_TEXT );
		await page.getByRole( 'button', { name: 'Search posts' } ).click();
		const row = page.getByRole( 'row' ).filter( { hasText: POST_TEXT } );
		await expect( row ).toHaveCount( 1 );
		await expect( row ).toContainText( 'Scheduled' );

		await page.getByLabel( `Select ${ POST_TEXT }` ).check();
		await page
			.getByLabel( 'Select bulk action' )
			.selectOption( 'unschedule' );
		await page
			.getByRole( 'button', { name: 'Apply', exact: true } )
			.click();
		await expect(
			page.locator( '.components-notice__content' )
		).toContainText( '1 changed.' );
		await expect( row ).toContainText( 'Approved, not scheduled' );
	} );

	test( 'a row action withdraws a post, and the calendar and the audit log show what happened', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=social-dispatch-posts' );
		const row = page.getByRole( 'row' ).filter( { hasText: POST_TEXT } );
		await row
			.getByRole( 'button', { name: /^Withdraw to draft:/ } )
			.click();
		await expect(
			page.locator( '.components-notice__content' )
		).toContainText( 'Withdrawn to draft.' );
		await expect( row ).toContainText( 'Draft' );

		// Opening a row shows the item in place of the list, at an address of its own.
		await row.getByRole( 'link', { name: POST_TEXT } ).first().click();
		await expect( page ).toHaveURL( /socdis_item=\d+/ );
		const account = page.locator( '.socdis-account-row' );
		await expect( account ).toContainText( 'Mock (for testing)' );
		// Layout A: "Preview and change" opens the account's version beside its preview.
		await account
			.getByRole( 'button', { name: 'Preview and change' } )
			.click();
		const card = page.locator( '.socdis-target' );
		await expect(
			card.getByRole( 'figure', {
				name: `Preview for ${ ACCOUNT } on Mock (for testing)`,
			} )
		).toContainText( POST_TEXT );
		// Rule: the counter measures the text against the platform's limit.
		await expect(
			card.locator( '.socdis-under .socdis-counter' )
		).toContainText( `${ POST_TEXT.length } of 500` );

		// Text changed for one account is marked, stored by the one Save button, and can follow the post again.
		await card.getByLabel( 'Text for this account' ).fill( 'Only here' );
		await expect( card ).toContainText( 'Changed for this account.' );
		await expect( account ).toContainText( 'Changed for this account.' );
		// Each account's tab carries its platform's icon.
		await expect(
			page.getByRole( 'tab', { name: ACCOUNT } ).locator( 'svg' )
		).toHaveCount( 1 );
		// Rule: going back to the list with unsaved changes asks first; staying keeps them.
		page.once( 'dialog', ( dialog ) => dialog.dismiss() );
		await page
			.getByRole( 'link', { name: '← Back to Social Posts' } )
			.click();
		await expect( page ).toHaveURL( /socdis_item=\d+/ );
		await expect( card.getByLabel( 'Text for this account' ) ).toHaveValue(
			'Only here'
		);
		await page.getByRole( 'button', { name: 'Save changes' } ).click();
		await expect(
			page.locator( '.components-notice__content' )
		).toContainText( 'Saved.' );
		await card
			.getByRole( 'button', { name: 'Use the post’s text again' } )
			.click();
		await expect( card.getByLabel( 'Text for this account' ) ).toHaveValue(
			POST_TEXT
		);
		await page.getByRole( 'button', { name: 'Save changes' } ).click();
		await expect( card ).toContainText( 'Follows the post’s own text.' );

		await account
			.getByRole( 'button', { name: 'Send', exact: true } )
			.click();
		await expect( account ).toContainText( 'Scheduled' );

		await admin.visitAdminPage(
			'admin.php',
			'page=social-dispatch-calendar'
		);
		const entryOnDay = page
			.locator( '.socdis-calendar__post' )
			.filter( { hasText: POST_TEXT } );
		await expect( entryOnDay ).toBeVisible();
		// Rule: one entry per post per day, with an icon for each account it goes to.
		await expect( entryOnDay ).toHaveCount( 1 );
		await expect(
			entryOnDay.locator( '.socdis-calendar__icons svg' )
		).toHaveCount( 1 );

		// Selecting a post shows it in a dialog and leaves the calendar where it is.
		await page
			.locator( '.socdis-calendar__post' )
			.filter( { hasText: POST_TEXT } )
			.click();
		const popup = page.getByRole( 'dialog' );
		await expect( popup ).toContainText( 'Scheduled' );
		// The dialog repeats the card for each account; this post goes to one.
		await expect( popup.locator( '.socdis-popup__account' ) ).toHaveCount(
			1
		);
		await expect(
			popup.locator( '.socdis-popup__account' ).first()
		).toContainText( ACCOUNT );
		await expect(
			popup.getByRole( 'link', { name: /Edit|Open/ } )
		).toHaveAttribute( 'target', '_blank' );
		await popup
			.getByRole( 'button', { name: 'Close', exact: true } )
			.click();
		await expect( page ).toHaveURL( /page=social-dispatch-calendar/ );

		await admin.visitAdminPage( 'admin.php', 'page=social-dispatch-audit' );
		await page
			.getByLabel( 'Event name starts with' )
			.fill( 'target.withdraw' );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		await expect(
			page.locator( '.socdis-audit-table tbody tr' ).first()
		).toContainText( 'target.withdraw' );

		const entry = page.locator( '.socdis-audit-table tbody tr' ).first();
		await expect(
			entry.getByRole( 'link', { name: 'admin', exact: true } )
		).toHaveAttribute( 'href', /users\.php\?s=admin/ );
		await expect(
			entry.getByRole( 'link', { name: 'Open the post' } )
		).toBeVisible();
		// The account carries its platform's icon.
		await expect(
			entry.locator( '.socdis-account-name svg.socdis-icon' )
		).toBeVisible();
		await page.getByLabel( 'Filter by platform' ).selectOption( 'mock' );
		await expect( entry ).toContainText( 'target.withdraw' );
		await page
			.locator( '.socdis-audit-table thead' )
			.getByRole( 'link', { name: /Event/ } )
			.click();
		await expect( page ).toHaveURL( /orderby=event&order=asc/ );
		await expect( entry ).toContainText( 'target.withdraw' );
	} );

	test( 'the WordPress Dashboard widget sums up the list', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage( 'index.php' );
		const widget = page.locator( '#socdis_dashboard_widget' );
		await expect( widget ).toContainText( 'Social Dispatch' );
		await expect( widget ).toContainText( 'Scheduled next' );
		await expect( widget ).toContainText( POST_TEXT );
		await expect( widget ).toContainText( 'Failed' );
		await expect(
			widget.getByRole( 'link', { name: 'Social Posts', exact: true } )
		).toHaveAttribute( 'href', /page=social-dispatch-posts/ );
	} );

	test( 'a post is shared from the block editor sidebar', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		// A title of its own, so the list check finds this run's post only.
		const title = `Shared from the editor ${ Date.now() }`;
		const post = await requestUtils.createPost( {
			title,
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
			.selectOption( { label: `${ ACCOUNT } (Mock (for testing))` } );
		await sidebar
			.getByRole( 'button', { name: 'Add', exact: true } )
			.click();

		const row = sidebar.locator( '.socdis-account-row' );
		await expect( row ).toContainText( ACCOUNT );
		await expect( row ).toContainText( 'Draft' );
		const target = sidebar.locator( '.socdis-target' );
		await expect(
			target.getByLabel( 'Text for this account' )
		).toHaveValue( title );

		// The post's settings carry a summary of where it is shared.
		await page
			.getByRole( 'region', { name: 'Editor top bar' } )
			.getByRole( 'button', { name: 'Settings', exact: true } )
			.click();
		const summary = page.locator( '.socdis-summary' );
		if (
			( await summary.locator( '.socdis-summary__list' ).count() ) === 0
		) {
			await summary
				.getByRole( 'button', { name: 'Social Dispatch' } )
				.click();
		}
		await expect(
			summary.locator( '.socdis-summary__list' )
		).toContainText( ACCOUNT );
		await expect(
			summary.locator( '.socdis-summary__list' )
		).toContainText( 'Draft' );

		// Phase 10: the share has its own record, listed once as shared from a post.
		await admin.visitAdminPage( 'admin.php', 'page=social-dispatch-posts' );
		const listed = page.getByRole( 'row' ).filter( { hasText: title } );
		await expect( listed ).toHaveCount( 1 );
		await expect( listed ).toContainText( 'Post' );
		await page.getByLabel( 'Filter by type' ).selectOption( 'standalone' );
		await expect(
			page.getByRole( 'row' ).filter( { hasText: title } )
		).toHaveCount( 0 );
	} );

	test( 'a general setting is stored only by the Save bar, and the key tool reports nothing to do', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage(
			'admin.php',
			'page=social-dispatch-accounts'
		);
		const settings = page.locator( '.socdis-settings' );
		const bar = page.locator( '.socdis-savebar' );
		const days = settings.getByLabel( 'Days to keep audit log entries' );
		const save = bar.getByRole( 'button', { name: 'Save changes' } );
		await expect( days ).toBeVisible();
		await expect( save ).toBeDisabled();
		// The general settings have no Save button of their own any more, and an idle bar says nothing.
		await expect(
			settings.getByRole( 'button', { name: 'Save settings' } )
		).toHaveCount( 0 );
		await expect( bar ).not.toContainText( 'No unsaved changes.' );

		// The accounts have their own section, with Connect an account in it, above the bar.
		await expect(
			page.getByRole( 'heading', { name: 'Accounts', exact: true } )
		).toBeVisible();
		await expect(
			page
				.locator( '.socdis-accounts' )
				.getByRole( 'button', { name: 'Connect an account' } )
		).toBeVisible();
		await expect(
			page.locator( '.socdis-accounts ~ .socdis-savebar' )
		).toHaveCount( 1 );

		// A value the server would refuse cannot be saved.
		await days.fill( '5' );
		await expect( save ).toBeDisabled();

		const chosen = String( 100 + ( Date.now() % 200 ) );
		await days.fill( chosen );
		await expect( bar ).toContainText( '1 unsaved change.' );

		// Not stored yet: a reload shows the old value, after the browser asked.
		page.once( 'dialog', ( dialog ) => dialog.accept() );
		await page.reload();
		await expect( days ).not.toHaveValue( chosen );

		await days.fill( chosen );
		await save.click();
		await expect(
			page.locator( '.socdis-notice .components-notice__content' )
		).toContainText( 'Changes saved.' );
		await page.reload();
		await expect( days ).toHaveValue( chosen );

		// Every secret is under the current key, so there is nothing to re-encrypt.
		await expect( settings ).toContainText(
			'Everything is encrypted with the current key.'
		);
		await expect(
			settings.getByRole( 'button', {
				name: 'Re-encrypt with the current key',
			} )
		).toBeDisabled();
	} );
} );
