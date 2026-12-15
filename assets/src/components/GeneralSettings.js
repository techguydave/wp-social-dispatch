/**
 * The plugin's general settings and the encryption key tool
 * (docs/ARCHITECTURE.md, sections 7 and 9).
 *
 * Only users with `socdis_manage_settings` reach this, and the server checks
 * that again on every request. The Settings screen holds what is typed here
 * with the account changes below it, and nothing is stored until its one
 * "Save changes" button is pressed. Re-encrypting is an action, not an edit,
 * and happens at once.
 */

/**
 * WordPress dependencies
 */
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	CheckboxControl,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Says in a sentence where the encryption key comes from.
 *
 * @param {Object} encryption The `encryption` field of the settings response.
 * @return {string} The sentence.
 */
export function keySourceText( encryption ) {
	if ( ! encryption.ready ) {
		return __(
			'There is no usable encryption key. See the notice at the top of this screen.',
			'social-dispatch'
		);
	}
	return encryption.source === 'constant'
		? __(
				'Credentials are encrypted with the SOCDIS_ENCRYPTION_KEY from wp-config.php.',
				'social-dispatch'
			)
		: __(
				'Credentials are encrypted with a key derived from the WordPress security keys in wp-config.php. If those keys are ever changed, every account must be connected again.',
				'social-dispatch'
			);
}

/**
 * Lists the settings that differ between what is stored and what is on the screen.
 *
 * @param {Object} stored The settings as the server sent them.
 * @param {Object} draft  The settings as edited.
 * @return {Object} Only the changed settings, name to new value.
 */
export function changedSettings( stored, draft ) {
	const changed = {};
	Object.keys( stored ).forEach( ( name ) => {
		const before = JSON.stringify( stored[ name ] );
		if ( name in draft && JSON.stringify( draft[ name ] ) !== before ) {
			changed[ name ] = draft[ name ];
		}
	} );
	return changed;
}

/**
 * Works out what the general settings on the screen would store.
 *
 * @param {Object} data  The settings response: `settings` as stored and `limits`.
 * @param {Object} draft The settings as edited.
 * @return {{changed: Object, valid: boolean}} The changed settings, name to new value, and whether they may be saved.
 */
export function pendingSettings( data, draft ) {
	const { limits } = data;
	const days = Number( draft.audit_retention_days );
	// Since 2.0.0. A draft from before the server sent the setting keeps the stored value.
	const dates = Number( draft.event_window ?? data.settings.event_window );
	const valid =
		Number.isInteger( days ) &&
		days >= limits.audit_retention_min &&
		days <= limits.audit_retention_max &&
		Number.isInteger( dates ) &&
		dates >= limits.event_window_min &&
		dates <= limits.event_window_max;
	return {
		changed: changedSettings( data.settings, {
			...draft,
			audit_retention_days: days,
			event_window: dates,
		} ),
		valid,
	};
}

/**
 * Says what re-encrypting did.
 *
 * @param {Object} result The answer of the rotate-key route.
 * @return {string} The sentence.
 */
export function rotatedText( result ) {
	return result.failed
		? sprintf(
				/* translators: 1: number re-encrypted, 2: number that could not be. */
				__(
					'Re-encrypted %1$d; %2$d could not be read and were left as they are.',
					'social-dispatch'
				),
				result.rotated,
				result.failed
			)
		: sprintf(
				/* translators: %d: number of stored secrets. */
				_n(
					'%d stored secret re-encrypted with the current key.',
					'%d stored secrets re-encrypted with the current key.',
					result.rotated,
					'social-dispatch'
				),
				result.rotated
			);
}

/**
 * Shows the general settings and the key tool. The screen around it holds
 * the edits and saves them.
 *
 * @param {Object}                                                 props          Component props.
 * @param {Object}                                                 props.data     The settings response: stored settings, choices, limits and the key's state.
 * @param {Object}                                                 props.draft    The settings as edited.
 * @param {(name: string, value: boolean|string|string[]) => void} props.onChange Called when one setting changes on the screen.
 * @param {boolean}                                                props.busy     Whether a request is running.
 * @param {() => void}                                             props.onRotate Called when re-encrypting is asked for.
 * @return {Element} The panel.
 */
export function GeneralSettings( { data, draft, onChange, busy, onRotate } ) {
	const { limits, encryption } = data;
	const set = onChange;
	// Since 2.0.0: post types that belong to an events plugin, post type to the plugin's name.
	const eventTypes = data.event_types || {};

	return (
		<Card className="socdis-settings">
			<CardHeader>
				<h2 className="socdis-account__title">
					{ __( 'General settings', 'social-dispatch' ) }
				</h2>
			</CardHeader>
			<CardBody>
				<fieldset className="socdis-settings__group">
					<legend>
						{ __(
							'Content that can be shared',
							'social-dispatch'
						) }
					</legend>
					<p className="socdis-muted">
						{ __(
							'The editor of these content types gets the Social Dispatch panel. Social posts can always be shared.',
							'social-dispatch'
						) }
					</p>
					{ data.post_types.map( ( type ) => (
						<CheckboxControl
							key={ type.name }
							__nextHasNoMarginBottom
							label={
								eventTypes[ type.name ]
									? sprintf(
											/* translators: 1: name of a content type, such as Events, 2: name of an events plugin. */
											__(
												'%1$s (events of %2$s)',
												'social-dispatch'
											),
											type.label,
											eventTypes[ type.name ]
										)
									: type.label
							}
							checked={ draft.post_types.includes( type.name ) }
							disabled={ busy }
							onChange={ ( on ) =>
								set(
									'post_types',
									data.post_types
										.map( ( each ) => each.name )
										.filter( ( name ) =>
											name === type.name
												? on
												: draft.post_types.includes(
														name
													)
										)
								)
							}
						/>
					) ) }
				</fieldset>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Admins have full rights on all accounts',
						'social-dispatch'
					) }
					help={ __(
						'“Admins” here means everyone who can manage these settings: the Administrator role, and super admins on a multisite network. When off, they need rights from the permissions below like everyone else, and can still give those rights to themselves.',
						'social-dispatch'
					) }
					checked={ !! draft.admins_get_all }
					disabled={ busy }
					onChange={ ( on ) => set( 'admins_get_all', on ) }
				/>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Also send notifications by email',
						'social-dispatch'
					) }
					help={ __(
						'Notices inside WordPress are always left.',
						'social-dispatch'
					) }
					checked={ !! draft.email_notifications }
					disabled={ busy }
					onChange={ ( on ) => set( 'email_notifications', on ) }
				/>
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					className="socdis-settings__days"
					type="number"
					min={ limits.audit_retention_min }
					max={ limits.audit_retention_max }
					label={ __(
						'Days to keep audit log entries',
						'social-dispatch'
					) }
					help={ sprintf(
						/* translators: 1: fewest days, 2: most days. */
						__(
							'Between %1$d and %2$d. Older entries are removed once a day.',
							'social-dispatch'
						),
						limits.audit_retention_min,
						limits.audit_retention_max
					) }
					value={ String( draft.audit_retention_days ) }
					disabled={ busy }
					onChange={ ( value ) =>
						set( 'audit_retention_days', value )
					}
				/>
				{ Object.keys( eventTypes ).length > 0 && (
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						className="socdis-settings__days"
						type="number"
						min={ limits.event_window_min }
						max={ limits.event_window_max }
						label={ __(
							'Dates of a repeating event to keep on a platform',
							'social-dispatch'
						) }
						help={ sprintf(
							/* translators: 1: fewest dates, 2: most dates. */
							__(
								'Between %1$d and %2$d. A repeating event shared to a Discord server or a Ride with GPS club is made there one date at a time: this many dates ahead, with a new one added as each passes.',
								'social-dispatch'
							),
							limits.event_window_min,
							limits.event_window_max
						) }
						value={ String( draft.event_window ?? '' ) }
						disabled={ busy }
						onChange={ ( value ) => set( 'event_window', value ) }
					/>
				) }
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Remove all Social Dispatch data when the plugin is deleted',
						'social-dispatch'
					) }
					help={ __(
						'Accounts, permissions, social posts, the queue and the audit log are erased when the plugin is deleted from the Plugins screen. Posts already published on the platforms stay there. When off, deleting the plugin keeps everything.',
						'social-dispatch'
					) }
					checked={ !! draft.remove_data_on_uninstall }
					disabled={ busy }
					onChange={ ( on ) => set( 'remove_data_on_uninstall', on ) }
				/>
				<h3>{ __( 'Encryption key', 'social-dispatch' ) }</h3>
				<p>{ keySourceText( encryption ) }</p>
				{ encryption.pending > 0 && (
					<p>
						{ sprintf(
							/* translators: %d: number of stored secrets. */
							_n(
								'%d stored secret is still encrypted with an earlier key.',
								'%d stored secrets are still encrypted with an earlier key.',
								encryption.pending,
								'social-dispatch'
							),
							encryption.pending
						) }
					</p>
				) }
				{ encryption.unreadable > 0 && (
					<p>
						{ sprintf(
							/* translators: %d: number of stored secrets. */
							_n(
								'%d stored secret cannot be read with the keys in wp-config.php. Put the earlier key back as SOCDIS_ENCRYPTION_KEY_PREVIOUS, or connect that account again.',
								'%d stored secrets cannot be read with the keys in wp-config.php. Put the earlier key back as SOCDIS_ENCRYPTION_KEY_PREVIOUS, or connect those accounts again.',
								encryption.unreadable,
								'social-dispatch'
							),
							encryption.unreadable
						) }
					</p>
				) }
				{ encryption.ready &&
					encryption.pending === 0 &&
					encryption.unreadable === 0 && (
						<p className="socdis-muted">
							{ encryption.previous_set
								? __(
										'Everything is encrypted with the current key. SOCDIS_ENCRYPTION_KEY_PREVIOUS can be removed from wp-config.php.',
										'social-dispatch'
									)
								: __(
										'Everything is encrypted with the current key.',
										'social-dispatch'
									) }
						</p>
					) }
				<Button
					variant="secondary"
					disabled={
						busy || ! encryption.ready || encryption.pending === 0
					}
					onClick={ onRotate }
				>
					{ __(
						'Re-encrypt with the current key',
						'social-dispatch'
					) }
				</Button>
			</CardBody>
		</Card>
	);
}
