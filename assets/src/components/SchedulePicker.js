/**
 * Chooses when to send: now, or a date and time in the site's time zone.
 */

/**
 * WordPress dependencies
 */
import {
	BaseControl,
	Button,
	DateTimePicker,
	Dropdown,
} from '@wordpress/components';
import { getSettings } from '@wordpress/date';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { formatLocal, siteTimeZone } from '../labels';

/**
 * Shows the chosen time as a button that opens a calendar and clock.
 *
 * @param {Object}                  props          Component props.
 * @param {string}                  props.id       A unique ID for the control.
 * @param {string}                  props.value    The chosen time as "YYYY-MM-DDTHH:MM:SS" in the site's time zone; empty for now.
 * @param {(value: string) => void} props.onChange Called with the new value.
 * @return {Element} The control.
 */
export function SchedulePicker( { id, value, onChange } ) {
	// A time format with "a" or "A" outside an escape is a 12-hour clock.
	const is12Hour = /a/i.test(
		( getSettings().formats.time || '' ).replace( /\\./g, '' )
	);

	const shown = value ? formatLocal( value ) : __( 'Now', 'social-dispatch' );

	return (
		<BaseControl
			__nextHasNoMarginBottom
			help={ sprintf(
				/* translators: %s: time zone, such as "Europe/Berlin". */
				__(
					'Times are in the site’s time zone: %s.',
					'social-dispatch'
				),
				siteTimeZone()
			) }
			className="socdis-schedule"
		>
			<BaseControl.VisualLabel>
				{ __( 'When to send', 'social-dispatch' ) }
			</BaseControl.VisualLabel>
			<div className="socdis-row socdis-row--tight">
				<Dropdown
					popoverProps={ { placement: 'bottom-start' } }
					renderToggle={ ( { isOpen, onToggle } ) => (
						<Button
							__next40pxDefaultSize
							id={ id }
							variant="secondary"
							icon="calendar-alt"
							aria-expanded={ isOpen }
							aria-label={ sprintf(
								/* translators: %s: the chosen time, or "Now". */
								__(
									'When to send: %s. Change',
									'social-dispatch'
								),
								shown
							) }
							onClick={ onToggle }
						>
							{ shown }
						</Button>
					) }
					renderContent={ () => (
						<div className="socdis-schedule__picker">
							<DateTimePicker
								currentDate={ value || null }
								onChange={ ( next ) => onChange( next || '' ) }
								is12Hour={ is12Hour }
							/>
						</div>
					) }
				/>
				{ value && (
					<Button
						__next40pxDefaultSize
						variant="tertiary"
						onClick={ () => onChange( '' ) }
					>
						{ __( 'Send now instead', 'social-dispatch' ) }
					</Button>
				) }
			</div>
		</BaseControl>
	);
}
