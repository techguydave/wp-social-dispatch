/**
 * End-to-end check for sharing an event (2.0.0).
 *
 * Rules protected: an account that makes events shows the event's name,
 * description, dates and place instead of a post's fields; the description
 * follows the event until it is changed for the account; a repeating event
 * lists the dates kept on the platform. Sending and updating run through the
 * queue and are covered by tests/php/Integration/Events.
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
		await page.getByRole( 'tab', { name: label } ).click();
		const card = page.locator( '.socdis-target' );

		// The event's own name and description are filled in; when and where come from the event.
		await expect( card.getByLabel( 'Event name' ) ).toHaveValue(
			/^Weekly spin/
		);
		const description = card.getByLabel( 'Event description' );
		await expect( description ).toHaveValue(
			'Sixty easy kilometres with a coffee stop.'
		);
		await expect( card.getByLabel( 'Routes' ) ).toBeVisible();
		const dates = card.locator( '.socdis-event-dates__list li' );
		await expect( dates ).toHaveCount( 4 );
		await expect( dates.first() ).toContainText( 'Not made yet' );
		await expect( card.locator( '.socdis-event-dates' ) ).toContainText(
			'Place: Town Hall, Main Street'
		);
		await expect( card.locator( '.socdis-event-card' ) ).toContainText(
			'Town Hall, Main Street'
		);

		// A description and routes of the account's own are stored by Save changes.
		await description.fill( 'Bring lights and a spare tube.' );
		await card
			.getByLabel( 'Routes' )
			.fill( 'https://ridewithgps.com/routes/123 456' );
		await expect( card.locator( '.socdis-event-card' ) ).toContainText(
			'Bring lights and a spare tube.'
		);
		await page.getByRole( 'button', { name: 'Save changes' } ).click();
		await expect( page.locator( '.components-notice' ) ).toContainText(
			'Saved.'
		);
		await page.reload();
		await page.getByRole( 'tab', { name: label } ).click();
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
		await page.getByRole( 'tab', { name: dualLabel } ).click();
		const card = page.locator( '.socdis-target' );
		const choice = card.getByRole( 'radiogroup', {
			name: 'Share this event on Fake dual as',
		} );

		// An event unless the author says otherwise: the event's fields, and no embed switch.
		await expect(
			choice.getByRole( 'radio', { name: 'An event', exact: true } )
		).toBeChecked();
		await expect( card.getByLabel( 'Event name' ) ).toHaveValue(
			/^Club night/
		);
		await expect( card.getByLabel( 'Event description' ) ).toBeVisible();
		await expect( card.getByLabel( 'Send as an embed' ) ).toHaveCount( 0 );
		await expect( card.locator( '.socdis-event-card' ) ).toBeVisible();

		// A message: the fields of an ordinary post, and no event.
		await choice
			.getByRole( 'radio', { name: 'A message', exact: true } )
			.check();
		await expect( card.getByLabel( 'Text for this account' ) ).toHaveValue(
			/^Club night/
		);
		await expect( card.getByLabel( 'Event description' ) ).toHaveCount( 0 );
		await expect( card.getByLabel( 'Send as an embed' ) ).toBeVisible();
		await expect( card.locator( '.socdis-event-card' ) ).toHaveCount( 0 );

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
		await expect( card.locator( '.socdis-event-card' ) ).toBeVisible();
		await expect( card.locator( '.socdis-target__preview' ) ).toContainText(
			'Join us on Thursday. Details below.'
		);

		await page.getByRole( 'button', { name: 'Save changes' } ).click();
		await expect( page.locator( '.components-notice' ) ).toContainText(
			'Saved.'
		);
		await page.reload();
		await page.getByRole( 'tab', { name: dualLabel } ).click();
		await expect(
			choice.getByRole( 'radio', { name: 'An event and a message' } )
		).toBeChecked();
		await expect( card.getByLabel( 'Message text' ) ).toHaveValue(
			'Join us on Thursday. Details below.'
		);
	} );
} );
