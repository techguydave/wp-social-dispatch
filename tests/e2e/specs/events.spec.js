/**
 * End-to-end check for sharing an event (1.6.0).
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
 * @since 1.6.0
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
} );
