/**
 * The "When" row: says when a post goes out, and opens WordPress's own date
 * and time picker to change it, like the Publish row of a post.
 *
 * One time serves every account that is shared together. Times are typed and
 * shown in the site's time zone.
 *
 * @since 2.2.0
 */

/**
 * WordPress dependencies
 */
import { Button, DateTimePicker, Dropdown, Flex } from '@wordpress/components';
import { getSettings } from '@wordpress/date';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { formatLocal, siteTimeZone } from '../labels';
import { Row, Stack } from './Layout';

/**
 * Tells whether the site shows times on a 12-hour clock.
 *
 * @return {boolean} True when the site's time format has "a" or "A" outside an escape.
 */
export function is12Hour() {
	return /a/i.test(
		( getSettings().formats.time || '' ).replace( /\\./g, '' )
	);
}

/**
 * The date and time picker with its heading, as the content of a popover or a dialog.
 *
 * @param {Object}                  props          Component props.
 * @param {string}                  props.title    What is being timed.
 * @param {string}                  props.value    The chosen time as "YYYY-MM-DDTHH:MM:SS" in the site's time zone; empty for none.
 * @param {(value: string) => void} props.onChange Called with the new value.
 * @param {?() => void}             props.onNow    Called to go back to "immediately"; null where a time is required.
 * @param {?() => void}             props.onClose  Called to close the popover; null inside a dialog, which has its own buttons.
 * @return {Element} The picker.
 */
export function TimePicker( {
	title,
	value,
	onChange,
	onNow = null,
	onClose = null,
} ) {
	return (
		<Stack className="socdis-when__picker" gap={ 3 }>
			<Flex>
				<h2 className="socdis-when__title">{ title }</h2>
				<Row gap={ 1 }>
					{ onNow && (
						<Button
							size="small"
							variant="tertiary"
							disabled={ ! value }
							accessibleWhenDisabled
							onClick={ onNow }
						>
							{ __( 'Now', 'social-dispatch' ) }
						</Button>
					) }
					{ onClose && (
						<Button
							size="small"
							icon="no-alt"
							label={ __( 'Close', 'social-dispatch' ) }
							onClick={ onClose }
						/>
					) }
				</Row>
			</Flex>
			<p className="socdis-note socdis-note--small">
				{ sprintf(
					/* translators: %s: time zone, such as "Europe/Berlin". */
					__(
						'Times are in the site’s time zone: %s.',
						'social-dispatch'
					),
					siteTimeZone()
				) }
			</p>
			<DateTimePicker
				currentDate={ value || null }
				onChange={ ( next ) => onChange( next || '' ) }
				is12Hour={ is12Hour() }
			/>
		</Stack>
	);
}

/**
 * Shows the chosen time as a button that opens the picker.
 *
 * @param {Object}                  props           Component props.
 * @param {string}                  props.value     The chosen time as "YYYY-MM-DDTHH:MM:SS" in the site's time zone; empty for at once.
 * @param {(value: string) => void} props.onChange  Called with the new value.
 * @param {boolean}                 props.disabled  Whether a request is running.
 * @param {boolean}                 props.inline    Whether the row sits in a bar beside buttons, instead of filling the width of a narrow column.
 * @param {string}                  props.placement Where the picker opens.
 * @return {Element} The row.
 */
export function WhenRow( {
	value,
	onChange,
	disabled = false,
	inline = false,
	placement = 'left-start',
} ) {
	const [ anchor, setAnchor ] = useState( null );
	const shown = value
		? formatLocal( value )
		: __( 'Immediately', 'social-dispatch' );
	return (
		<div
			ref={ setAnchor }
			className={ `socdis-when${ inline ? ' is-inline' : '' }` }
		>
			<span className="socdis-when__label" aria-hidden="true">
				{ __( 'When', 'social-dispatch' ) }
			</span>
			<Dropdown
				className="socdis-when__control"
				popoverProps={ {
					// In a narrow column the picker opens beside the whole row, as the editor's own does.
					anchor: inline ? undefined : anchor,
					placement,
					offset: inline ? 12 : 36,
					shift: true,
				} }
				focusOnMount
				renderToggle={ ( { onToggle, isOpen } ) => (
					<Button
						size="compact"
						variant="tertiary"
						disabled={ disabled }
						accessibleWhenDisabled
						onClick={ onToggle }
						aria-expanded={ isOpen }
						aria-label={ sprintf(
							/* translators: %s: the chosen time, or "Immediately". */
							__( 'When: %s. Change', 'social-dispatch' ),
							shown
						) }
					>
						{ shown }
					</Button>
				) }
				renderContent={ ( { onClose } ) => (
					<TimePicker
						title={ __( 'When to share', 'social-dispatch' ) }
						value={ value }
						onChange={ onChange }
						onNow={ () => onChange( '' ) }
						onClose={ onClose }
					/>
				) }
			/>
		</div>
	);
}
