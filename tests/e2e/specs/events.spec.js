/**
 * End-to-end check for sharing an event (2.0.0).
 *
 * Rules protected: an account that makes events shows the event's name,
 * description, dates and place instead of a post's fields; the description
 * follows the event until it is changed for the account; a repeating event
 * lists the dates kept on the platform. Sending and updating run through the
 * queue and are covered by tests/php/Integration/Events.
 *
 * Since 2.2.0 the wording of an account is behind "Customise for this
 * account": while it is off the account takes everything from the event, and
 * the dates, the place and what the event goes out as are shown all the
 * same.
 *
 * The test site has a made-up events plugin and a made-up events platform
 * (tests/e2e/mu-plugins/socdis-e2e-events.php): every "E2E events" post is an
 * event at Town Hall on 1 January 2100, weekly when its title says so.
 *
 * Since 2.0.0 the test site also has a made-up platform whose accounts post
 * messages and make events, as Discord's do. Rule protected: an event shared
 * to such an account can be an event, a message, or both, and the card shows
 * the fields of what was chosen.
 *
 * Events plugins mostly keep the classic edit screen, so the test site has a
 * second events type that is edited there. Rule protected: its "Social
 * Dispatch" box holds the same short list as the block editor's sidebar (the
 * accounts with a tick box each, when, and one button, since 2.2.0), opens
 * the composer in a dialog over the event being edited, never leads away
 * from it, and shows afterwards what was shared.
 *
 * @since 2.0.0
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

test.describe( 'Events', () => {
	test.describe.configure( { mode: 'serial' } );

	/**
	 * The events account's label.
	 *
	 * @type {string}
	 */
	let label = '';

	/**
	 * The repeating event being shared.
	 *
	 * @type {number}
	 */
	let seriesId = 0;

	/**
	 * The label of the account that posts messages and makes events.
	 *
	 * @type {string}
	 */
	let dualLabel = '';

	/**
	 * The single event shared to that account.
	 *
	 * @type {number}
	 */
	let singleId = 0;

	/**
	 * The ID of the events account.
	 *
	 * @type {number}
	 */
	let accountId = 0;

	/**
	 * The event edited on the classic edit screen.
	 *
	 * @type {number}
	 */
	let classicId = 0;

	/**
	 * Finds an account's row in the account list.
	 *
	 * @param {import('@playwright/test').Page|import('@playwright/test').Locator} scope Where to look: the page, the box or a dialog.
	 * @param {string}                                                             name  The account's label.
	 * @return {import('@playwright/test').Locator} The row: its tick box or sign, and the button that opens its details.
	 */
	const rowOf = ( scope, name ) =>
		scope.locator( '.socdis-dest' ).filter( { hasText: name } );

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'social-dispatch' );
		const settings = await requestUtils.rest( {
			path: '/social-dispatch/v1/settings',
		} );
		// As an administrator would on the Settings screen: the events plugin's post type is ticked as shareable.
		await requestUtils.rest( {
			method: 'POST',
			path: '/social-dispatch/v1/settings',
			data: {
				post_types: Array.from(
					new Set( [
						...settings.settings.post_types,
						'socdis_e2e_event',
						'socdis_e2e_classic',
					] )
				),
			},
		} );
		const connected = await requestUtils.rest( {
			method: 'POST',
			path: '/social-dispatch/v1/accounts/connect',
			data: { platform: 'fake_events', fields: {} },
		} );
		label = connected.accounts[ 0 ].label;
		accountId = connected.accounts[ 0 ].id;
		const classic = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/socdis_e2e_classic',
			data: {
				title: `Night ride ${ Date.now() }`,
				content: 'Lights on, back by ten.',
				status: 'publish',
			},
		} );
		classicId = classic.id;
		const series = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/socdis_e2e_event',
			data: {
				title: `Weekly spin ${ Date.now() }`,
				content: 'Sixty easy kilometres with a coffee stop.',
				status: 'publish',
			},
		} );
		seriesId = series.id;
		// Any earlier share of this account is on another event, so the series starts clean.
		await requestUtils.rest( {
			method: 'POST',
			path: `/social-dispatch/v1/items/${ seriesId }/targets`,
			data: { account_id: connected.accounts[ 0 ].id },
		} );

		const dual = await requestUtils.rest( {
			method: 'POST',
			path: '/social-dispatch/v1/accounts/connect',
			data: { platform: 'fake_dual', fields: {} },
		} );
		dualLabel = dual.accounts[ 0 ].label;
		const single = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/socdis_e2e_event',
			data: {
				title: `Club night ${ Date.now() }`,
				content: 'Slides and soup.',
				status: 'publish',
			},
		} );
		singleId = single.id;
		await requestUtils.rest( {
			method: 'POST',
			path: `/social-dispatch/v1/items/${ singleId }/targets`,
			data: { account_id: dual.accounts[ 0 ].id },
		} );
	} );

	test( 'the settings name the events plugin and the dates to keep', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage(
			'admin.php',
			'page=social-dispatch-accounts'
		);
		await expect(
			page.getByLabel( 'E2E events (events of E2E Events Plugin)' )
		).toBeChecked();
		await expect(
			page.getByLabel(
				'Dates of a repeating event to keep on a platform'
			)
		).toHaveValue( '4' );
	} );

	test( 'a repeating event shows its dates and keeps a description of its own', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage(
			'admin.php',
			`page=social-dispatch-posts&socdis_item=${ seriesId }`
		);
		// The composer opens on the account the event is shared to: its fields in the middle, the event as the platform will show it beside them.
		const card = page.locator( '.socdis-composer__main' );
		const shown = page.locator(
			'.socdis-composer__preview .socdis-event-card'
		);
		await expect(
			card.getByRole( 'heading', { name: label } )
		).toBeVisible();

		// Rule: the account takes everything from the event until "Customise for this account" is switched on. When and where show all the same.
		const custom = card.getByLabel( 'Customise for this account' );
		await expect( custom ).not.toBeChecked();
		await expect( card ).toContainText(
			'gets the name, description, link and picture of the event.'
		);
		await expect( card.getByLabel( 'Event name' ) ).toHaveCount( 0 );
		const dates = card.locator( '.socdis-event-dates__list li' );
		await expect( dates ).toHaveCount( 4 );
		await expect( dates.first() ).toContainText( 'Not made yet' );
		await expect( card.locator( '.socdis-event-dates' ) ).toContainText(
			'Place: Town Hall, Main Street'
		);
		await expect( shown ).toContainText( 'Town Hall, Main Street' );

		// Switched on, the event's own name and description are filled in.
		await custom.check();
		await expect( card.getByLabel( 'Event name' ) ).toHaveValue(
			/^Weekly spin/
		);
		const description = card.getByLabel( 'Event description' );
		await expect( description ).toHaveValue(
			'Sixty easy kilometres with a coffee stop.'
		);
		await expect( card.getByLabel( 'Routes' ) ).toBeVisible();

		// A description and routes of the account's own are stored by Save.
		await description.fill( 'Bring lights and a spare tube.' );
		await card
			.getByLabel( 'Routes' )
			.fill( 'https://ridewithgps.com/routes/123 456' );
		await expect( shown ).toContainText( 'Bring lights and a spare tube.' );
		await page
			.locator( '.socdis-bar' )
			.getByRole( 'button', { name: 'Save', exact: true } )
			.click();
		await expect( page.locator( '.socdis-said' ) ).toContainText(
			'Saved.'
		);
		// What is the account's own is never hidden: after a reload the switch is on and the fields are open.
		await page.reload();
		await expect( custom ).toBeChecked();
		await expect( rowOf( page, label ) ).toContainText( 'Customised' );
		await expect( card.getByLabel( 'Event description' ) ).toHaveValue(
			'Bring lights and a spare tube.'
		);
		await expect( card.getByLabel( 'Routes' ) ).toHaveValue( '123 456' );
		await expect(
			card.getByRole( 'button', {
				name: 'Use the event’s description again',
			} )
		).toBeVisible();
	} );

	test( 'an event shared to an account that also posts messages can be an event, a message, or both', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage(
			'admin.php',
			`page=social-dispatch-posts&socdis_item=${ singleId }`
		);
		const card = page.locator( '.socdis-composer__main' );
		const preview = page.locator( '.socdis-composer__preview' );
		await expect(
			card.getByRole( 'heading', { name: dualLabel } )
		).toBeVisible();
		// What the event goes out as is a setting of the account, offered whether or not anything is customised for it.
		const choice = card.getByRole( 'radiogroup', {
			name: 'Share this event on Fake dual as',
		} );

		// An event unless the author says otherwise: the event's fields, and no embed switch.
		await expect(
			choice.getByRole( 'radio', { name: 'An event', exact: true } )
		).toBeChecked();
		await card.getByLabel( 'Customise for this account' ).check();
		await expect( card.getByLabel( 'Event name' ) ).toHaveValue(
			/^Club night/
		);
		await expect( card.getByLabel( 'Event description' ) ).toBeVisible();
		await expect( card.getByLabel( 'Send as an embed' ) ).toHaveCount( 0 );
		await expect( preview.locator( '.socdis-event-card' ) ).toBeVisible();

		// A message: the fields of an ordinary post, and no event.
		await choice
			.getByRole( 'radio', { name: 'A message', exact: true } )
			.check();
		await expect( card.getByLabel( 'Text for this account' ) ).toHaveValue(
			/^Club night/
		);
		await expect( card.getByLabel( 'Event description' ) ).toHaveCount( 0 );
		await expect( card.getByLabel( 'Send as an embed' ) ).toBeVisible();
		await expect( preview.locator( '.socdis-event-card' ) ).toHaveCount(
			0
		);

		// Both: the event's fields, and a text for the message beside it.
		await choice
			.getByRole( 'radio', { name: 'An event and a message' } )
			.check();
		await expect( card.getByLabel( 'Event description' ) ).toBeVisible();
		await expect( card.getByLabel( 'Message text' ) ).toHaveValue(
			/^Club night/
		);
		await card
			.getByLabel( 'Message text' )
			.fill( 'Join us on Thursday. Details below.' );
		await expect( preview.locator( '.socdis-event-card' ) ).toBeVisible();
		await expect( preview ).toContainText(
			'Join us on Thursday. Details below.'
		);

		await page
			.locator( '.socdis-bar' )
			.getByRole( 'button', { name: 'Save', exact: true } )
			.click();
		await expect( page.locator( '.socdis-said' ) ).toContainText(
			'Saved.'
		);
		await page.reload();
		await expect(
			choice.getByRole( 'radio', { name: 'An event and a message' } )
		).toBeChecked();
		await expect( card.getByLabel( 'Message text' ) ).toHaveValue(
			'Join us on Thursday. Details below.'
		);
	} );

	test( 'on the classic edit screen sharing opens over the event and never leads away', async ( {
		admin,
		page,
	} ) => {
		await admin.visitAdminPage(
			'post.php',
			`post=${ classicId }&action=edit`
		);
		const editing = page.url();
		const box = page.locator( '#socdis-share' );
		// The box holds the short list: every account with a tick box, when, and the one button, which waits for a tick.
		const tick = box.getByLabel( `Share to ${ label }` );
		await expect( tick ).not.toBeChecked();
		await expect( box ).toContainText( 'Tick the accounts to share to.' );
		await expect(
			box.getByRole( 'button', { name: 'Share now' } )
		).toBeDisabled();
		await expect( box ).toContainText(
			'What is shared is the event as last saved.'
		);

		// Ticking the account adds it as a draft, and a click on it opens the composer over the event.
		await tick.check();
		await expect(
			box.getByRole( 'button', { name: 'Share now' } )
		).toBeEnabled();
		await rowOf( box, label )
			.getByRole( 'button', { name: label } )
			.click();
		const dialog = page.getByRole( 'dialog', {
			name: /^Share “Night ride/,
		} );
		await expect( dialog ).toBeVisible();

		// The account's fields are in the dialog, with the event.
		await dialog.getByLabel( 'Customise for this account' ).check();
		await expect( dialog.getByLabel( 'Event name' ) ).toHaveValue(
			/^Night ride/
		);
		await dialog
			.getByLabel( 'Event description' )
			.fill( 'Bring a rain jacket.' );
		await dialog
			.locator( '.socdis-bar' )
			.getByRole( 'button', { name: 'Save', exact: true } )
			.click();
		await expect( dialog.locator( '.socdis-said' ) ).toContainText(
			'Saved.'
		);

		// Closing leaves the person where they were, and the box shows what was written for the account.
		await dialog
			.getByRole( 'button', { name: 'Close', exact: true } )
			.first()
			.click();
		await expect( dialog ).toHaveCount( 0 );
		expect( page.url() ).toBe( editing );
		await expect( page.locator( '#title' ) ).toHaveValue( /^Night ride/ );
		await expect( tick ).toBeChecked();
		await expect( rowOf( box, label ) ).toContainText( 'Customised' );
	} );

	test( 'saving a live event warns once about wording written for one account', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		// The event of the test before has a description of its own on the events account; now it goes live.
		await requestUtils.rest( {
			method: 'POST',
			path: `/social-dispatch/v1/items/${ classicId }/publish`,
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: '/socdis-e2e/v1/queue',
		} );

		await admin.visitAdminPage(
			'post.php',
			`post=${ classicId }&action=edit`
		);
		const box = page.locator( '#socdis-share' );
		// Live, the account has a sign instead of a tick box, and its row says where it stands.
		await expect( rowOf( box, label ) ).toContainText( 'Sent' );
		await expect( rowOf( box, label ).getByRole( 'checkbox' ) ).toHaveCount(
			0
		);
		const toast = page.locator( '.socdis-toast' );
		await expect( toast ).toHaveCount( 0 );

		// Changing the event is never held back: it saves as usual, and the toast says what was left as it is.
		await page
			.locator( '#title' )
			.fill( `Night ride, new start ${ Date.now() }` );
		await page.locator( '#publish' ).click();
		await expect( page.locator( '#message' ) ).toContainText( 'updated' );
		await expect( toast ).toContainText(
			`The wording written for ${ label } was kept as it is: update it with the new details.`
		);
		// What follows the event goes out by itself all the same, and the box says so instead of asking for anything.
		await expect( box ).toContainText(
			'Your latest changes are on their way to the platform.'
		);

		// The toast leads to the wording: the composer opens over the event on that account, with the fields of the live event open.
		await toast
			.getByRole( 'button', { name: 'Review the wording' } )
			.click();
		const dialog = page.getByRole( 'dialog', {
			name: /^Share “Night ride, new start/,
		} );
		await expect(
			dialog.getByRole( 'heading', { name: label } )
		).toBeVisible();
		await expect(
			dialog.locator( '.socdis-composer__main' )
		).toContainText( 'The new details are on their way to the platform' );
		await expect( dialog.getByLabel( 'Event description' ) ).toHaveValue(
			'Bring a rain jacket.'
		);
		await expect(
			dialog.getByRole( 'button', {
				name: 'Save and update the live event',
			} )
		).toBeVisible();
		await expect( toast ).toHaveCount( 0 );

		// It belongs to that save: looking at the event again does not bring it back.
		await page.reload();
		await expect( box ).toContainText( label );
		await expect( toast ).toHaveCount( 0 );
	} );

	test( 'the block editor gives the same warning after a save, without a reload', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		// The repeating event has a description of its own on the events account; now it goes live.
		await requestUtils.rest( {
			method: 'POST',
			path: `/social-dispatch/v1/items/${ seriesId }/publish`,
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: '/socdis-e2e/v1/queue',
		} );

		await admin.visitAdminPage(
			'post.php',
			`post=${ seriesId }&action=edit`
		);
		await editor.setPreferences( 'core/edit-post', {
			welcomeGuide: false,
		} );
		const toast = page
			.locator( '.components-snackbar' )
			.filter( { hasText: 'The wording written for' } );
		await editor.canvas
			.getByRole( 'textbox', { name: 'Add title' } )
			.fill( `Weekly spin, new route ${ Date.now() }` );
		await expect( toast ).toHaveCount( 0 );
		await page
			.getByRole( 'region', { name: 'Editor top bar' } )
			.getByRole( 'button', { name: 'Save', exact: true } )
			.click();
		await expect( toast ).toContainText(
			`The wording written for ${ label } was kept as it is: update it with the new details.`
		);

		// It leads to that wording: the composer opens over the editor on the account, with the fields of the live event open.
		await toast
			.getByRole( 'button', { name: 'Review the wording' } )
			.click();
		const dialog = page.getByRole( 'dialog', {
			name: /^Share “Weekly spin, new route/,
		} );
		await expect(
			dialog.getByRole( 'heading', { name: label } )
		).toBeVisible();
		await expect( dialog.getByLabel( 'Event description' ) ).toHaveValue(
			'Bring lights and a spare tube.'
		);
	} );

	test( 'a change by someone who may not manage the account waits for approval', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		// An event of its own, live on the events account, that follows the event in everything.
		const ride = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/socdis_e2e_classic',
			data: {
				title: `Sunday social ride ${ Date.now() }`,
				content: 'Easy pace, cafe stop.',
				status: 'publish',
			},
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/social-dispatch/v1/items/${ ride.id }/targets`,
			data: { account_id: accountId },
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/social-dispatch/v1/items/${ ride.id }/publish`,
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: '/socdis-e2e/v1/queue',
		} );

		// An editor, who holds no right on the account, changes the event.
		await requestUtils.rest( {
			method: 'POST',
			path: '/socdis-e2e/v1/editor-saves',
			data: { post: ride.id, title: 'Sunday social ride, now at ten' },
		} );

		// The platform is not touched: the box says the change waits, and the account's details say who made it.
		await admin.visitAdminPage(
			'post.php',
			`post=${ ride.id }&action=edit`
		);
		const box = page.locator( '#socdis-share' );
		await expect( box ).toContainText(
			'The latest changes are waiting for approval before they go to the platform.'
		);
		await expect( rowOf( box, label ) ).toContainText(
			'Sent, an update is waiting'
		);
		// The notice leads to the account, in the composer over the event.
		await box
			.locator( '.socdis-attention' )
			.getByRole( 'button', { name: 'Open' } )
			.click();
		const dialog = page.getByRole( 'dialog', {
			name: 'Share “Sunday social ride, now at ten”',
		} );
		const card = dialog.locator( '.socdis-composer__main' );
		await expect( card ).toContainText(
			'Erin Editor made the change and may not update the platform. The update is waiting for your approval.'
		);

		// Someone who holds Manage approves by sending the update.
		await card
			.getByRole( 'button', { name: 'Approve the update' } )
			.click();
		await expect( dialog.locator( '.socdis-said' ) ).toContainText(
			'The live post is being updated.'
		);
		await requestUtils.rest( {
			method: 'POST',
			path: '/socdis-e2e/v1/queue',
		} );
		await page.reload();
		await expect( rowOf( box, label ) ).toContainText( 'Sent' );
		await expect( box ).not.toContainText( 'waiting for approval' );
		await expect( box ).not.toContainText( 'an update is waiting' );
	} );
} );
