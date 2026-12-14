/**
 * The schedule calendar: a month of the posts the user may view, each on the
 * day it is scheduled for, in the site's time zone.
 *
 * It reads the same route as the Social Queue, so it shows exactly the rows
 * the queue would (docs/ARCHITECTURE.md, section 4.4).
 */

/**
 * WordPress dependencies
 */
import { Button, Spinner } from '@wordpress/components';
import { date, dateI18n, getSettings } from '@wordpress/date';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { errorMessage, get, itemUrl } from '../api';
import { siteTimeZone, stateLabel, toUtc } from '../labels';
import { useFeedback } from './Feedback';
import { PlatformIcon } from './PlatformIcon';

/**
 * Writes a number with two digits.
 *
 * @param {number} value The number.
 * @return {string} Such as "07".
 */
function two( value ) {
	return String( value ).padStart( 2, '0' );
}

/**
 * Lays a month out in weeks.
 *
 * @param {number} year        The year.
 * @param {number} month       The month, from 0.
 * @param {number} startOfWeek The first day of the week, 0 for Sunday.
 * @return {Array<Array<?string>>} Weeks of seven cells: a "YYYY-MM-DD" day, or null outside the month.
 */
export function monthWeeks( year, month, startOfWeek ) {
	const days = new Date( Date.UTC( year, month + 1, 0 ) ).getUTCDate();
	const lead =
		( new Date( Date.UTC( year, month, 1 ) ).getUTCDay() -
			startOfWeek +
			7 ) %
		7;
	const cells = [
		...Array( lead ).fill( null ),
		...Array.from(
			{ length: days },
			( unused, index ) =>
				`${ year }-${ two( month + 1 ) }-${ two( index + 1 ) }`
		),
	];
	while ( cells.length % 7 ) {
		cells.push( null );
	}
	const weeks = [];
	for ( let index = 0; index < cells.length; index += 7 ) {
		weeks.push( cells.slice( index, index + 7 ) );
	}
	return weeks;
}

/**
 * Shows the calendar.
 *
 * @return {Element} The screen.
 */
export function Calendar() {
	const today = date( 'Y-m-d' );
	const [ shown, setShown ] = useState( {
		year: Number( today.slice( 0, 4 ) ),
		month: Number( today.slice( 5, 7 ) ) - 1,
	} );
	const [ rows, setRows ] = useState( null );
	const { element: notice, notify } = useFeedback();
	const { year, month } = shown;
	const startOfWeek = Number( getSettings().l10n?.startOfWeek ?? 1 );

	useEffect( () => {
		let current = true;
		setRows( null );
		const next = month === 11 ? [ year + 1, 0 ] : [ year, month + 1 ];
		const query = {
			from: toUtc( `${ year }-${ two( month + 1 ) }-01T00:00:00` ),
			to: toUtc( `${ next[ 0 ] }-${ two( next[ 1 ] + 1 ) }-01T00:00:00` ),
			per_page: 100,
		};
		/**
		 * Reads every page of the month, up to a few hundred posts.
		 *
		 * @return {Promise<void>} Settles when the month has loaded.
		 */
		const load = async () => {
			try {
				let found = [];
				for ( let page = 1; page <= 5; page++ ) {
					const data = await get( '/queue', { ...query, page } );
					found = [ ...found, ...data.targets ];
					if ( page >= data.pages ) {
						break;
					}
				}
				if ( current ) {
					setRows( found );
				}
			} catch ( e ) {
				if ( current ) {
					setRows( [] );
					notify(
						'error',
						errorMessage(
							e,
							__(
								'The calendar could not be loaded.',
								'social-dispatch'
							)
						)
					);
				}
			}
		};
		load();
		return () => {
			current = false;
		};
	}, [ year, month, notify ] );

	const byDay = {};
	( rows || [] ).forEach( ( row ) => {
		const day = date( 'Y-m-d', row.scheduled_at );
		byDay[ day ] = [ ...( byDay[ day ] || [] ), row ];
	} );
	Object.values( byDay ).forEach( ( list ) =>
		list.sort( ( a, b ) => a.scheduled_at.localeCompare( b.scheduled_at ) )
	);

	/**
	 * Moves the calendar by a number of months.
	 *
	 * @param {number} step How many months; negative for earlier.
	 * @return {void}
	 */
	const move = ( step ) => {
		const target = new Date( Date.UTC( year, month + step, 1 ) );
		setShown( {
			year: target.getUTCFullYear(),
			month: target.getUTCMonth(),
		} );
	};

	const title = dateI18n(
		'F Y',
		new Date( Date.UTC( year, month, 15, 12 ) )
	);
	// 2023-01-01 was a Sunday, so these seven days name the weekdays in order.
	const weekdays = Array.from( { length: 7 }, ( unused, index ) =>
		dateI18n(
			'l',
			new Date(
				Date.UTC( 2023, 0, 1 + ( ( index + startOfWeek ) % 7 ), 12 )
			)
		)
	);

	return (
		<div className="socdis-calendar">
			{ notice }
			<div className="socdis-row socdis-calendar__nav">
				<Button
					variant="secondary"
					icon="arrow-left-alt2"
					label={ __( 'Previous month', 'social-dispatch' ) }
					onClick={ () => move( -1 ) }
				/>
				<h2 aria-live="polite">{ title }</h2>
				<Button
					variant="secondary"
					icon="arrow-right-alt2"
					label={ __( 'Next month', 'social-dispatch' ) }
					onClick={ () => move( 1 ) }
				/>
				<Button
					variant="tertiary"
					onClick={ () =>
						setShown( {
							year: Number( today.slice( 0, 4 ) ),
							month: Number( today.slice( 5, 7 ) ) - 1,
						} )
					}
				>
					{ __( 'Today', 'social-dispatch' ) }
				</Button>
				{ rows === null && <Spinner /> }
			</div>
			<p className="socdis-muted">
				{ sprintf(
					/* translators: %s: time zone, such as "Europe/Berlin". */
					__(
						'Posts are shown on the day they are scheduled for, in the site’s time zone: %s.',
						'social-dispatch'
					),
					siteTimeZone()
				) }
			</p>
			{ rows !== null && rows.length === 0 && (
				<p>
					{ __(
						'Nothing is scheduled in this month. Posts appear here once they are scheduled or sent at a chosen time.',
						'social-dispatch'
					) }
				</p>
			) }
			<table className="socdis-calendar__grid">
				<caption className="screen-reader-text">{ title }</caption>
				<thead>
					<tr>
						{ weekdays.map( ( name ) => (
							<th scope="col" key={ name }>
								{ name }
							</th>
						) ) }
					</tr>
				</thead>
				<tbody>
					{ monthWeeks( year, month, startOfWeek ).map(
						( week, index ) => (
							<tr key={ index }>
								{ week.map( ( day, cell ) => (
									<td
										key={ day || `empty-${ cell }` }
										className={ [
											day ? '' : 'socdis-day-empty',
											day === today
												? 'socdis-day-today'
												: '',
											day && ! byDay[ day ]
												? 'socdis-day-free'
												: '',
										]
											.join( ' ' )
											.trim() }
									>
										{ day && (
											<>
												<span className="socdis-day">
													<span aria-hidden="true">
														{ Number(
															day.slice( 8 )
														) }
													</span>
													<span className="screen-reader-text">
														{ dateI18n(
															getSettings()
																.formats.date,
															`${ day }T12:00:00`
														) }
													</span>
												</span>
												<ul>
													{ (
														byDay[ day ] || []
													).map( ( row ) => (
														<li key={ row.id }>
															<a
																href={ itemUrl(
																	row.item_id
																) }
																className={ `socdis-calendar__post socdis-state--${ row.state }` }
															>
																<PlatformIcon
																	platform={
																		row.platform
																	}
																	size={ 14 }
																/>
																<span>
																	{ dateI18n(
																		getSettings()
																			.formats
																			.time,
																		row.scheduled_at
																	) }{ ' ' }
																	{ row.item_title ||
																		__(
																			'(no title)',
																			'social-dispatch'
																		) }
																</span>
																<span className="screen-reader-text">
																	{ `, ${
																		row.account_label
																	}, ${ stateLabel(
																		row.state
																	) }` }
																</span>
															</a>
														</li>
													) ) }
												</ul>
											</>
										) }
									</td>
								) ) }
							</tr>
						)
					) }
				</tbody>
			</table>
		</div>
	);
}
