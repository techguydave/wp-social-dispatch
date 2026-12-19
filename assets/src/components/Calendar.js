/**
 * The schedule calendar: a month of the posts the user may view, each on the
 * day it is scheduled for, in the site's time zone. A post takes one entry on
 * a day however many accounts it goes to; two posts on a day are two entries.
 *
 * It reads the same route as the Social Posts list, so it shows the rows the
 * list would (docs/ARCHITECTURE.md, section 4.4), less one kind: an event
 * kept in step on a platform with no message beside it is not a post, so it
 * is left out (`messages`). An event that also posts a message is shown.
 */

/**
 * WordPress dependencies
 */
import { Button, Modal, Spinner } from '@wordpress/components';
import { date, dateI18n, getSettings } from '@wordpress/date';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { errorMessage, get, itemUrl, platformFacts } from '../api';
import { formatTime, siteTimeZone, stateLabel, toUtc } from '../labels';
import { useFeedback } from './Feedback';
import { AccountName, PlatformIcon } from './PlatformIcon';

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
 * Groups one day's targets by the post they belong to, so a post that goes to
 * several accounts takes one place on the day.
 *
 * @param {Object[]} rows The day's targets, as the queue returns them.
 * @return {Object[][]} One list of targets per post, each list and the lists in order of their earliest time.
 */
export function groupByPost( rows ) {
	const posts = new Map();
	[ ...rows ]
		.sort( ( a, b ) => a.scheduled_at.localeCompare( b.scheduled_at ) )
		.forEach( ( row ) => {
			posts.set( row.item_id, [
				...( posts.get( row.item_id ) || [] ),
				row,
			] );
		} );
	return [ ...posts.values() ];
}

/**
 * Names the link to a post on its platform: "View on Bluesky".
 *
 * @param {string} platform The platform slug.
 * @return {string} The link text.
 */
export function viewOnLabel( platform ) {
	return sprintf(
		/* translators: %s: platform name, such as "Bluesky". */
		__( 'View on %s', 'social-dispatch' ),
		platformFacts( platform ).name
	);
}

/**
 * Shows what one account of a post will send or has sent.
 *
 * @param {Object} props     Component props.
 * @param {Object} props.row The target, as the queue returns it.
 * @return {Element} The card.
 */
function AccountCard( { row } ) {
	const content = row.content || {};
	const media = row.media_preview || [];
	return (
		<section className="socdis-popup__account">
			<h3>
				<AccountName
					platform={ row.platform }
					label={ row.account_label }
				/>
			</h3>
			<dl className="socdis-popup">
				<dt>{ __( 'State', 'social-dispatch' ) }</dt>
				<dd>
					<span
						className={ `socdis-state socdis-state--${ row.state }` }
					>
						{ stateLabel( row.state ) }
					</span>
				</dd>
				<dt>{ __( 'Scheduled', 'social-dispatch' ) }</dt>
				<dd>{ formatTime( row.scheduled_at ) }</dd>
				{ row.author_name && (
					<>
						<dt>{ __( 'Author', 'social-dispatch' ) }</dt>
						<dd>{ row.author_name }</dd>
					</>
				) }
				<dt>{ __( 'Text', 'social-dispatch' ) }</dt>
				<dd className="socdis-popup__text">
					{ content.text || __( '(no text)', 'social-dispatch' ) }
				</dd>
				{ content.link && (
					<>
						<dt>{ __( 'Link', 'social-dispatch' ) }</dt>
						<dd className="socdis-popup__text">{ content.link }</dd>
					</>
				) }
				{ media.length > 0 && (
					<>
						<dt>{ __( 'Media', 'social-dispatch' ) }</dt>
						<dd className="socdis-popup__media">
							{ media.map( ( item ) => (
								<img
									key={ item.id }
									src={ item.thumb }
									alt={ item.title || '' }
								/>
							) ) }
						</dd>
					</>
				) }
				{ row.last_error && (
					<>
						<dt>{ __( 'Error', 'social-dispatch' ) }</dt>
						<dd>{ row.last_error }</dd>
					</>
				) }
			</dl>
			{ row.remote_url && (
				<p className="socdis-popup__remote">
					<a href={ row.remote_url } target="_blank" rel="noreferrer">
						{ viewOnLabel( row.platform ) }
						<span className="screen-reader-text">
							{ __( '(opens in a new tab)', 'social-dispatch' ) }
						</span>
					</a>
				</p>
			) }
		</section>
	);
}

/**
 * Shows one post of the calendar in a dialog, read-only, so a look at it does
 * not leave the calendar: one card per account it goes to on that day. The
 * full post opens in a new tab.
 *
 * @param {Object}     props         Component props.
 * @param {Object[]}   props.rows    The post's targets on that day, as the queue returns them.
 * @param {() => void} props.onClose Called when the dialog is closed.
 * @return {Element} The dialog.
 */
export function PostPopup( { rows, onClose } ) {
	const first = rows[ 0 ];
	const canEdit = rows.some( ( row ) =>
		( row.actions || [] ).includes( 'edit_content' )
	);
	return (
		<Modal
			className="socdis-popup-modal"
			title={ first.item_title || __( '(no title)', 'social-dispatch' ) }
			onRequestClose={ onClose }
			size="medium"
		>
			<div className="socdis-app">
				{ rows.map( ( row ) => (
					<AccountCard key={ row.id } row={ row } />
				) ) }
				<div className="socdis-row socdis-confirm__buttons">
					<Button
						variant="primary"
						href={ itemUrl( first.item_id ) }
						target="_blank"
						rel="noreferrer"
					>
						{ canEdit
							? __( 'Edit', 'social-dispatch' )
							: __( 'Open', 'social-dispatch' ) }
						<span className="screen-reader-text">
							{ __( '(opens in a new tab)', 'social-dispatch' ) }
						</span>
					</Button>
				</div>
			</div>
		</Modal>
	);
}

/**
 * Shows one post on a day of the calendar: its earliest time, its title and
 * the icon of each account it goes to.
 *
 * @param {Object}     props        Component props.
 * @param {Object[]}   props.post   The post's targets on that day, earliest first.
 * @param {() => void} props.onOpen Called when the entry is selected without a modifier key.
 * @return {Element} The entry.
 */
function CalendarEntry( { post, onOpen } ) {
	const first = post[ 0 ];
	const states = new Set( post.map( ( row ) => row.state ) );
	// One shared state colours the entry; a mix stays neutral, and the states are spelled out for screen readers.
	const tone = states.size === 1 ? ` socdis-state--${ first.state }` : '';
	return (
		<a
			href={ itemUrl( first.item_id ) }
			className={ `socdis-calendar__post${ tone }` }
			onClick={ ( click ) => {
				// A plain click looks at the post here; with a modifier key the browser opens the link itself.
				if ( click.metaKey || click.ctrlKey || click.shiftKey ) {
					return;
				}
				click.preventDefault();
				onOpen();
			} }
		>
			<span className="socdis-calendar__icons">
				{ post.map( ( row ) => (
					<PlatformIcon
						key={ row.id }
						platform={ row.platform }
						size={ 14 }
						decorative
					/>
				) ) }
			</span>
			<span>
				{ dateI18n( getSettings().formats.time, first.scheduled_at ) }{ ' ' }
				{ first.item_title || __( '(no title)', 'social-dispatch' ) }
			</span>
			<span className="screen-reader-text">
				{ post
					.map(
						( row ) =>
							`, ${ row.account_label } (${
								platformFacts( row.platform ).name
							}), ${ stateLabel( row.state ) }`
					)
					.join( '' ) }
			</span>
		</a>
	);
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
	const [ opened, setOpened ] = useState( null );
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
			messages: true,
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
	Object.keys( byDay ).forEach( ( day ) => {
		byDay[ day ] = groupByPost( byDay[ day ] );
	} );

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
													).map( ( post ) => (
														<li
															key={ `${ post[ 0 ].item_id }` }
														>
															<CalendarEntry
																post={ post }
																onOpen={ () =>
																	setOpened(
																		post
																	)
																}
															/>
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
			{ opened && (
				<PostPopup
					rows={ opened }
					onClose={ () => setOpened( null ) }
				/>
			) }
		</div>
	);
}
