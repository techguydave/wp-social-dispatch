/**
 * End-to-end checks for the screens: Settings, the Social Posts list (one
 * row per post since 1.2.0, replacing the Social Queue) and the composer
 * (since 2.2.0), the calendar, the audit log and what the plugin adds to the
 * block editor.
 *
 * Rules protected: an administrator can grant an action from the matrix, and
 * nothing is stored until Save changes; an account's health can be checked; a
 * social post is sent where the user holds Send and goes to approval where
 * they hold only Create, by one button that says which (Example 3); a bulk
 * action reports what it changed (Example 15); the list's account actions,
 * the calendar and the audit log show the same posts, the calendar once per
 * post with a card per account and the audit log with the platform's icon;
 * the WordPress Dashboard widget sums up the list; a post can be shared from
 * the block editor and is then listed once, as shared from a post; old
 * addresses of the Social Queue and WordPress's own list arrive at Social
 * Posts; and a general setting is stored only by the Settings screen's one
 * Save bar.
 *
 * Since 2.2.0 an account is chosen with a tick box. Rules protected: ticking
 * an account adds it as a draft and unticking takes the draft off again,
 * after asking when something was written for it (T20); a post written for
 * social accounts keeps its last account and is stored once it has one; the
 * time chosen in the "When" row goes with the post to its approver; what an
 * account posts follows the post until "Customise for this account" is
 * switched on; in the block editor the composer opens over the post, the
 * post's summary says where it stands, and sharing is offered again right
 * after publishing, because publishing shares nothing by itself.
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
const SECOND = `E2E second ${ Date.now() }`;
const AUTHOR = {
	username: `socdis-e2e-author-${ Date.now() }`,
	email: `socdis-e2e-author-${ Date.now() }@example.com`,
	password: 'socdis-e2e-author-password',
	roles: [ 'author' ],
};

/**
 * Finds an account's row in the account list.
 *
 * @param {import('@playwright/test').Page|import('@playwright/test').Locator} scope Where to look: the page, the sidebar or a dialog.
 * @param {string}                                                             name  The account's label.
 * @return {import('@playwright/test').Locator} The row: its tick box or sign, and the button that opens its details.
 */
function rowOf( scope, name ) {
	return scope.locator( '.socdis-dest' ).filter( { hasText: name } );
}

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

	/**
	 * The ID of the second account, which the tests on ticking add.
	 *
	 * @type {number}
	 */
	let secondId = 0;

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
		// Since 2.4.0 the server, then the channel, can be picked from lists: the servers need the token, the channels a server too.
		const servers = page.getByRole( 'button', { name: 'List servers' } );
		const channels = page.getByRole( 'button', { name: 'List channels' } );
		await expect( servers ).toBeDisabled();
		await page.getByLabel( 'Bot token' ).fill( 'not-a-bot-token' );
		await expect( servers ).toBeEnabled();
		await expect( channels ).toBeDisabled();
		await page
			.getByLabel( 'Channel', { exact: true } )
			.fill( '123456789012345678' );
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

		// Rule: a post written for social accounts is stored once it has an account, because the list finds a post through its accounts.
		await page.getByLabel( 'Post text' ).fill( POST_TEXT );
		const bar = page.locator( '.socdis-bar' );
		await expect( bar ).toContainText(
			'Tick an account to save this post.'
		);
		await expect(
			bar.getByRole( 'button', { name: 'Save', exact: true } )
		).toBeDisabled();

		// Ticking an account stores the text typed so far, and the post begun on the "Add" screen becomes one that can be reopened.
		await page.getByLabel( `Share to ${ ACCOUNT }` ).check();
		await expect( page ).toHaveURL( /post\.php\?post=\d+&action=edit/ );
		await expect( page.getByLabel( 'Post text' ) ).toHaveValue( POST_TEXT );
		await expect(
			page.getByLabel( `Share to ${ ACCOUNT }` )
		).toBeChecked();
		await expect( bar ).toContainText( '1 account ready to share.' );

		// One button shares every ticked account, and says what pressing it does.
		await bar.getByRole( 'button', { name: 'Share now' } ).click();
		await expect( page.locator( '.socdis-said' ) ).toContainText(
			'1 account scheduled to send.'
		);
		// On its way, the account has a sign instead of a tick box.
		const account = rowOf( page, ACCOUNT );
		await expect( account ).toContainText( 'Scheduled' );
		await expect( account.getByRole( 'checkbox' ) ).toHaveCount( 0 );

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
		const account = rowOf( page, ACCOUNT );
		// Each account in the list carries its platform's icon and name.
		await expect( account ).toContainText( 'Mock (for testing)' );
		await expect( account.locator( 'svg.socdis-icon' ) ).toHaveCount( 1 );
		// The composer opens on the post's own text, with how it will look and a count against the shortest limit among its accounts.
		const preview = page.locator( '.socdis-composer__preview' );
		await expect(
			preview.getByRole( 'figure', {
				name: `Preview for ${ ACCOUNT } on Mock (for testing)`,
			} )
		).toContainText( POST_TEXT );
		const fields = page.locator( '.socdis-composer__main' );
		await expect(
			fields.locator( '.socdis-under .socdis-counter' )
		).toContainText( `${ POST_TEXT.length } of 500` );

		// A click on an account shows what it posts. Rule: it follows the post until "Customise for this account" is switched on.
		await account.getByRole( 'button', { name: ACCOUNT } ).click();
		await expect(
			fields.getByRole( 'heading', { name: ACCOUNT } )
		).toBeVisible();
		const text = fields.getByLabel( 'Text for this account' );
		await expect( text ).toHaveCount( 0 );
		await expect( fields ).toContainText(
			'Off: Mock (for testing) gets the text of the post.'
		);
		await fields.getByLabel( 'Customise for this account' ).check();
		await expect( text ).toHaveValue( POST_TEXT );
		// Rule: the counter measures the text against the platform's limit.
		await expect(
			fields.locator( '.socdis-under .socdis-counter' )
		).toContainText( `${ POST_TEXT.length } of 500` );

		// Text changed for one account is marked in the fields and in the list, stored by the one Save button, and can follow the post again.
		await text.fill( 'Only here' );
		await expect( fields ).toContainText( 'Changed for this account.' );
		await expect( account ).toContainText( 'Customised' );
		await expect( preview ).toContainText( 'Only here' );
		// Rule: going back to the list with unsaved changes asks first; staying keeps them.
		page.once( 'dialog', ( dialog ) => dialog.dismiss() );
		await page
			.getByRole( 'link', { name: '← Back to Social Posts' } )
			.click();
		await expect( page ).toHaveURL( /socdis_item=\d+/ );
		await expect( text ).toHaveValue( 'Only here' );
		const bar = page.locator( '.socdis-bar' );
		const save = bar.getByRole( 'button', { name: 'Save', exact: true } );
		await expect( bar ).toContainText( 'You have unsaved changes.' );
		await save.click();
		await expect( page.locator( '.socdis-said' ) ).toContainText(
			'Saved.'
		);
		await fields
			.getByRole( 'button', { name: 'Use the post’s text again' } )
			.click();
		await expect( text ).toHaveValue( POST_TEXT );
		await save.click();
		await expect( fields ).toContainText( 'Follows the post’s own text.' );
		await expect( account ).not.toContainText( 'Customised' );

		// One account can be shared by itself, from its own menu.
		await fields
			.getByRole( 'button', { name: `More actions for ${ ACCOUNT }` } )
			.click();
		await page
			.getByRole( 'menuitem', { name: 'Share this account only' } )
			.click();
		await expect( page.locator( '.socdis-said' ) ).toContainText(
			'Scheduled to send.'
		);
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

	test( 'a post is shared from the block editor: the sidebar, the composer over the post, and the step after publishing', async ( {
		admin,
		editor,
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
		const topBar = page.getByRole( 'region', { name: 'Editor top bar' } );

		// Before anything is shared, the post's summary says so.
		await editor.openDocumentSettingsSidebar();
		const social = page.locator( '.socdis-summary-row' );
		await expect( social ).toContainText( 'Not shared' );
		// The row leads to the plugin's sidebar.
		await social
			.getByRole( 'button', {
				name: 'Social: Not shared. Open Social Dispatch',
			} )
			.click();
		const sidebar = page.locator( '.socdis-sidebar' );
		const tick = sidebar.getByLabel( `Share to ${ ACCOUNT }` );
		const go = sidebar.getByRole( 'button', { name: 'Share now' } );
		await expect( tick ).not.toBeChecked();
		await expect( go ).toBeDisabled();
		await expect( sidebar ).toContainText(
			'Tick the accounts to share to.'
		);

		// Ticking an account adds it to the post as a draft; the post is not public yet, so its link would lead nowhere.
		await tick.check();
		await expect( go ).toBeEnabled();
		await expect( sidebar ).toContainText(
			'This post is not published yet. Until it is, its link does not open for visitors.'
		);

		// A click on the account opens the composer over the post, on that account.
		await rowOf( sidebar, ACCOUNT )
			.getByRole( 'button', { name: ACCOUNT } )
			.click();
		const dialog = page.getByRole( 'dialog', {
			name: `Share “${ title }”`,
		} );
		await expect(
			dialog.getByRole( 'figure', {
				name: `Preview for ${ ACCOUNT } on Mock (for testing)`,
			} )
		).toContainText( title );
		await dialog.getByLabel( 'Customise for this account' ).check();
		const text = dialog.getByLabel( 'Text for this account' );
		await expect( text ).toHaveValue( title );

		// Rule: closing the composer with something unsaved asks first, and then drops it.
		await text.fill( 'Never saved' );
		const close = dialog
			.getByRole( 'button', { name: 'Close', exact: true } )
			.first();
		await close.click();
		const asking = page.getByRole( 'dialog', {
			name: 'Close without saving?',
		} );
		await asking.getByRole( 'button', { name: 'Cancel' } ).click();
		await expect( text ).toHaveValue( 'Never saved' );
		await close.click();
		await asking
			.getByRole( 'button', { name: 'Close without saving' } )
			.click();
		await expect( dialog ).toHaveCount( 0 );
		await expect( rowOf( sidebar, ACCOUNT ) ).not.toContainText(
			'Customised'
		);

		// The post's summary counts the accounts and says what is still to do.
		await editor.openDocumentSettingsSidebar();
		await expect( social ).toContainText( '1 account, 1 not shared yet' );

		// Rule: publishing shares nothing by itself. The check before publishing says so, and sharing is the step right after.
		await topBar
			.getByRole( 'button', { name: 'Publish', exact: true } )
			.click();
		const publishing = page.getByRole( 'region', {
			name: 'Editor publish',
		} );
		await expect( publishing ).toContainText(
			'1 account is ticked and not shared yet. Publishing does not share it: you can share it right after, in the next step.'
		);
		await publishing
			.getByRole( 'button', { name: 'Publish', exact: true } )
			.click();
		await expect( publishing ).toContainText( 'is now live' );
		const step = publishing.locator( '.socdis-quick' );
		await expect(
			step.getByLabel( `Share to ${ ACCOUNT }` )
		).toBeChecked();
		// The post is public now, so nothing warns about its link any more.
		await expect( step ).not.toContainText( 'not published yet' );
		await step.getByRole( 'button', { name: 'Share now' } ).click();
		await expect( step.locator( '.socdis-said' ) ).toContainText(
			'1 account scheduled to send.'
		);
		await expect( rowOf( step, ACCOUNT ) ).toContainText( 'Scheduled' );

		// Phase 10: the share has its own record, listed once as shared from a post.
		await admin.visitAdminPage( 'admin.php', 'page=social-dispatch-posts' );
		const listed = page.getByRole( 'row' ).filter( { hasText: title } );
		await expect( listed ).toHaveCount( 1 );
		await expect( listed ).toContainText( 'Post' );
		await expect( listed ).toContainText( 'Scheduled' );
		await page.getByLabel( 'Filter by type' ).selectOption( 'standalone' );
		await expect(
			page.getByRole( 'row' ).filter( { hasText: title } )
		).toHaveCount( 0 );
	} );

	test( 'unticking an account takes its draft off the post, and a social post keeps its last account', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const second = await requestUtils.rest( {
			method: 'POST',
			path: '/social-dispatch/v1/accounts/mock',
			data: { label: SECOND },
		} );
		secondId = second.id;
		const item = await requestUtils.rest( {
			method: 'POST',
			path: '/social-dispatch/v1/items',
			data: { text: `Ticks ${ POST_TEXT }` },
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/social-dispatch/v1/items/${ item.id }/targets`,
			data: { account_id: second.id },
		} );
		await admin.visitAdminPage(
			'post.php',
			`post=${ item.id }&action=edit`
		);
		const said = page.locator( '.socdis-said' );
		const first = page.getByLabel( `Share to ${ ACCOUNT }` );
		const other = page.getByLabel( `Share to ${ SECOND }` );
		await expect( other ).toBeChecked();
		await expect( first ).not.toBeChecked();

		// Rule: a post written for social accounts keeps its last account, or the Social Posts list would lose it. The box stays ticked.
		await other.click();
		await expect( said ).toContainText(
			'A social post is shared to at least one account.'
		);
		await expect( other ).toBeChecked();

		// With a second account ticked, the first can go. Rule (T20): a plain draft is taken off without a question.
		await first.check();
		await expect( page.locator( '.socdis-bar' ) ).toContainText(
			'2 accounts ready to share.'
		);
		await other.uncheck();
		await expect( other ).not.toBeChecked();
		await expect( page.locator( '.socdis-bar' ) ).toContainText(
			'1 account ready to share.'
		);
		let stored = await requestUtils.rest( {
			path: `/social-dispatch/v1/items/${ item.id }`,
		} );
		expect(
			stored.targets.map( ( target ) => target.account_label )
		).toEqual( [ ACCOUNT ] );

		// Something written for an account goes with its draft, so unticking it asks first.
		await other.check();
		await rowOf( page, SECOND )
			.getByRole( 'button', { name: SECOND } )
			.click();
		const fields = page.locator( '.socdis-composer__main' );
		await fields.getByLabel( 'Customise for this account' ).check();
		await fields
			.getByLabel( 'Text for this account' )
			.fill( 'Written for the second account' );
		await page
			.locator( '.socdis-bar' )
			.getByRole( 'button', { name: 'Save', exact: true } )
			.click();
		await expect( said ).toContainText( 'Saved.' );
		// The box stays ticked while the question is open.
		await other.click();
		const asking = page.getByRole( 'dialog', {
			name: `Remove ${ SECOND } from this post?`,
		} );
		await expect( asking ).toContainText(
			'What you changed for this account is lost. Nothing was sent to it yet.'
		);
		await asking.getByRole( 'button', { name: 'Cancel' } ).click();
		await expect( other ).toBeChecked();
		await other.click();
		await asking
			.getByRole( 'button', { name: 'Remove', exact: true } )
			.click();
		await expect( other ).not.toBeChecked();
		await expect( rowOf( page, SECOND ) ).not.toContainText( 'Customised' );
		stored = await requestUtils.rest( {
			path: `/social-dispatch/v1/items/${ item.id }`,
		} );
		expect(
			stored.targets.map( ( target ) => target.account_label )
		).toEqual( [ ACCOUNT ] );
	} );

	test( 'a text that is too long is named while the account follows the post, and the one button schedules for the chosen time', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		// 520 characters, where the mock platform takes 500.
		const long = `Too long ${ Date.now() } `.padEnd( 520, 'x' );
		const item = await requestUtils.rest( {
			method: 'POST',
			path: '/social-dispatch/v1/items',
			data: { text: long },
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/social-dispatch/v1/items/${ item.id }/targets`,
			data: { account_id: secondId },
		} );
		await admin.visitAdminPage(
			'post.php',
			`post=${ item.id }&action=edit`
		);
		await rowOf( page, SECOND )
			.getByRole( 'button', { name: SECOND } )
			.click();
		const fields = page.locator( '.socdis-composer__main' );

		// Rule: with the account's fields closed, a text its platform refuses is still named, with the way to shorten it for that account.
		await expect(
			fields.getByLabel( 'Customise for this account' )
		).not.toBeChecked();
		const warning = fields.locator( 'p.socdis-counter--over' );
		await expect( warning ).toContainText(
			'520 of 500: too long for Mock (for testing)'
		);
		await warning
			.getByRole( 'button', { name: 'Customise for this account' } )
			.click();
		const text = fields.getByLabel( 'Text for this account' );
		await expect( text ).toHaveValue( long );
		await expect( warning ).toHaveCount( 0 );
		await text.fill( 'Short enough for this account' );
		await expect(
			fields.locator( '.socdis-under .socdis-counter' )
		).toContainText( '29 of 500' );

		// Rule: one time serves every account that is shared together, and the button says what pressing it does.
		const bar = page.locator( '.socdis-bar' );
		await expect(
			bar.getByRole( 'button', { name: 'Share now' } )
		).toBeEnabled();
		await bar
			.getByRole( 'button', { name: 'When: Immediately. Change' } )
			.click();
		const picker = page.locator( '.socdis-when__picker' );
		await picker.getByRole( 'button', { name: 'View next month' } ).click();
		await picker.getByRole( 'button', { name: /\b15, \d{4}/ } ).click();
		await picker.getByRole( 'button', { name: 'Close' } ).click();
		const chosen = await bar
			.getByRole( 'button', { name: /^When: .+\. Change$/ } )
			.innerText();
		expect( chosen ).not.toBe( 'Immediately' );
		await expect(
			bar.getByRole( 'button', { name: 'Share now' } )
		).toHaveCount( 0 );

		// What was typed is stored by the same press, so nothing unsaved is sent.
		await bar.getByRole( 'button', { name: 'Schedule' } ).click();
		await expect( page.locator( '.socdis-said' ) ).toContainText(
			`1 account scheduled for ${ chosen }.`
		);
		await expect( fields.locator( '.socdis-detail__head' ) ).toContainText(
			`Scheduled for ${ chosen }`
		);
		const stored = await requestUtils.rest( {
			path: `/social-dispatch/v1/items/${ item.id }`,
		} );
		expect( stored.targets[ 0 ].state ).toBe( 'scheduled' );
		expect( stored.targets[ 0 ].content.text ).toBe(
			'Short enough for this account'
		);
	} );

	test( 'an author picks a time and submits for approval, and the approver approves for that time from the same bar', async ( {
		admin,
		browser,
		baseURL,
		page,
		requestUtils,
	} ) => {
		// The first test gave the Author role Create on the account, so an author's share goes to approval (Example 3).
		await requestUtils.createUser( AUTHOR );
		const written = `From an author ${ Date.now() }`;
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
		await theirs.getByLabel( 'Post text' ).fill( written );
		await theirs.getByLabel( `Share to ${ ACCOUNT }` ).check();
		const bar = theirs.locator( '.socdis-bar' );
		// Rule: the one button says what pressing it does. Without Send, that is asking for approval.
		const submit = bar.getByRole( 'button', {
			name: 'Submit for approval',
		} );
		await expect( submit ).toBeEnabled();
		await expect(
			bar.getByRole( 'button', { name: 'Share now' } )
		).toHaveCount( 0 );

		// The "When" row opens WordPress's own date and time picker; the time is in the site's time zone.
		await bar
			.getByRole( 'button', { name: 'When: Immediately. Change' } )
			.click();
		const picker = theirs.locator( '.socdis-when__picker' );
		await expect( picker ).toContainText(
			'Times are in the site’s time zone'
		);
		await picker.getByRole( 'button', { name: 'View next month' } ).click();
		await picker.getByRole( 'button', { name: /\b15, \d{4}/ } ).click();
		await picker.getByRole( 'button', { name: 'Close' } ).click();
		const when = bar.getByRole( 'button', { name: /^When: .+\. Change$/ } );
		await expect( when ).not.toHaveText( 'Immediately' );
		const chosen = await when.innerText();

		await submit.click();
		await expect( theirs.locator( '.socdis-said' ) ).toContainText(
			'1 account submitted for approval.'
		);
		await expect( rowOf( theirs, ACCOUNT ) ).toContainText(
			'Waiting for approval'
		);
		await context.close();

		// The approver finds it in the list, and the bar of its composer is about what waits for them.
		await admin.visitAdminPage( 'admin.php', 'page=social-dispatch-posts' );
		await page
			.getByRole( 'row' )
			.filter( { hasText: written } )
			.getByRole( 'link', { name: written } )
			.first()
			.click();
		const approving = page.locator( '.socdis-bar' );
		await expect( approving ).toContainText(
			'1 account is waiting for your approval.'
		);
		await expect( rowOf( page, ACCOUNT ) ).toContainText(
			'Waiting for your approval'
		);
		await expect(
			approving.getByRole( 'button', { name: 'Reject…' } )
		).toBeVisible();
		await approving
			.getByRole( 'button', { name: 'Approve', exact: true } )
			.click();
		await expect( page.locator( '.socdis-said' ) ).toContainText(
			'Approved on 1 account and scheduled to send.'
		);
		// Rule (T2): the time the author chose went with the post, so approving schedules it for then, not for now.
		await rowOf( page, ACCOUNT )
			.getByRole( 'button', { name: ACCOUNT } )
			.click();
		await expect(
			page.locator( '.socdis-composer__main .socdis-detail__head' )
		).toContainText( `Scheduled for ${ chosen }` );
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
