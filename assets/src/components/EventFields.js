/**
 * What an account that makes events (a Discord server, a Ride with GPS club)
 * needs beyond a post's text, link and image: the event's description, the
 * routes of a ride, and the list of dates with what became of each. Since
 * 2.0.0.
 *
 * When and where the event happens comes from the events plugin and is never
 * edited here (docs/ARCHITECTURE.md, section 11).
 */

/**
 * WordPress dependencies
 */
import {
	Button,
	Notice,
	RadioControl,
	TextControl,
	TextareaControl,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { eventFacts, platformFacts } from '../api';
import { Confirm } from './Confirm';
import { Counter } from './Counter';

/**
 * The most routes one event takes; the server keeps to the same number.
 */
export const MAX_ROUTES = 10;

/**
 * Reads the event settings stored in a target's override.
 *
 * @param {Object|Array|null|undefined} stored The override's `event`.
 * @return {{description: ?string, routes: number[], as: string, announcement: ?string}} The account's own description, null where it follows the event; its routes; what the event goes out as on an account that also posts messages ("event", "message" or "both"); and the text of the message beside the event, null where it follows the event's name.
 */
export function storedEvent( stored ) {
	const event =
		stored && typeof stored === 'object' && ! Array.isArray( stored )
			? stored
			: {};
	return {
		description:
			typeof event.description === 'string' ? event.description : null,
		routes: Array.isArray( event.routes )
			? event.routes.filter( ( id ) => Number.isInteger( id ) && id > 0 )
			: [],
		as: event.as === 'message' || event.as === 'both' ? event.as : 'event',
		announcement:
			typeof event.announcement === 'string' ? event.announcement : null,
	};
}

/**
 * Builds the event settings to store: only what the author set.
 *
 * @param {Object} event The settings, as `storedEvent()` shapes them.
 * @return {?Object} The override's `event`; null when everything follows the event.
 */
export function eventOverride( event ) {
	const out = {};
	if ( event.description !== null && event.description !== undefined ) {
		out.description = event.description;
	}
	if ( event.routes && event.routes.length ) {
		out.routes = event.routes;
	}
	if ( event.as === 'message' || event.as === 'both' ) {
		out.as = event.as;
	}
	if ( event.announcement !== null && event.announcement !== undefined ) {
		out.announcement = event.announcement;
	}
	return Object.keys( out ).length ? out : null;
}

/**
 * Reads route numbers out of what the author typed or pasted.
 *
 * Takes plain numbers and links to a route (".../routes/123"), separated by
 * spaces, commas or new lines, and drops everything else.
 *
 * @param {string} typed The field's text.
 * @return {number[]} The route numbers, each once, in the order typed.
 */
export function parseRoutes( typed ) {
	const ids = [];
	String( typed || '' )
		.split( /[\s,;]+/ )
		.forEach( ( part ) => {
			const match =
				/\/routes\/(\d{1,15})(?:\D|$)/.exec( part ) ||
				/^(\d{1,15})$/.exec( part );
			const id = match ? Number( match[ 1 ] ) : 0;
			if ( id > 0 && ! ids.includes( id ) && ids.length < MAX_ROUTES ) {
				ids.push( id );
			}
		} );
	return ids;
}

/**
 * Writes one date of an event the way the event's own time zone reads it.
 *
 * @param {string}  start    Start, as ISO 8601 in UTC.
 * @param {string}  end      End, as ISO 8601 in UTC.
 * @param {string}  timeZone The event's time zone.
 * @param {boolean} allDay   Whether the event lasts the whole day.
 * @return {string} Such as "Sat, 9 Jan 2027, 09:00 to 12:00".
 */
export function formatDate( start, end, timeZone, allDay ) {
	/**
	 * Formats one moment.
	 *
	 * @param {Date}   date    The moment.
	 * @param {Object} options What to show.
	 * @return {string} The text.
	 */
	const write = ( date, options ) => {
		try {
			return new Intl.DateTimeFormat( undefined, {
				...options,
				timeZone,
			} ).format( date );
		} catch {
			// A time zone the browser does not know: the reader's own is better than nothing.
			return new Intl.DateTimeFormat( undefined, options ).format( date );
		}
	};
	const from = new Date( start );
	if ( Number.isNaN( from.getTime() ) ) {
		return '';
	}
	const to = new Date( end );
	const day = {
		weekday: 'short',
		day: 'numeric',
		month: 'short',
		year: 'numeric',
	};
	const firstDay = write( from, day );
	if ( allDay || Number.isNaN( to.getTime() ) ) {
		return firstDay;
	}
	const time = { hour: '2-digit', minute: '2-digit' };
	if ( to.getTime() <= from.getTime() ) {
		return sprintf(
			/* translators: 1: date, 2: time of day. */
			__( '%1$s, %2$s', 'social-dispatch' ),
			firstDay,
			write( from, time )
		);
	}
	const lastDay = write( to, day );
	return firstDay === lastDay
		? sprintf(
				/* translators: 1: date, 2: start time, 3: end time. */
				__( '%1$s, %2$s to %3$s', 'social-dispatch' ),
				firstDay,
				write( from, time ),
				write( to, time )
			)
		: sprintf(
				/* translators: 1: start date, 2: start time, 3: end date, 4: end time. */
				__( '%1$s, %2$s to %3$s, %4$s', 'social-dispatch' ),
				firstDay,
				write( from, time ),
				lastDay,
				write( to, time )
			);
}

/**
 * Names what became of one date of an event on the platform.
 *
 * @param {string} status "planned", "live", "orphaned" or "deleted".
 * @return {string} The label.
 */
export function dateStatus( status ) {
	switch ( status ) {
		case 'live':
			return __( 'On the platform', 'social-dispatch' );
		case 'orphaned':
			return __(
				'No longer in WordPress; left on the platform',
				'social-dispatch'
			);
		case 'deleted':
			return __( 'Deleted from the platform', 'social-dispatch' );
		default:
			return __( 'Not made yet', 'social-dispatch' );
	}
}

/**
 * Lists an event's dates and what became of each on the platform.
 *
 * @param {Object} props       Component props.
 * @param {Object} props.event The event, as the API describes it for a target.
 * @return {Element} The list.
 */
export function EventDates( { event } ) {
	const dates = event.dates || [];
	return (
		<div className="socdis-event-dates">
			<p className="socdis-label">
				{ event.series
					? __( 'Dates', 'social-dispatch' )
					: __( 'Date', 'social-dispatch' ) }
			</p>
			{ dates.length === 0 ? (
				<p className="socdis-muted">
					{ event.series
						? __(
								'This series has no dates to come.',
								'social-dispatch'
							)
						: __(
								'The events plugin gives this event no date.',
								'social-dispatch'
							) }
				</p>
			) : (
				<ul className="socdis-event-dates__list">
					{ dates.map( ( date ) => (
						<li key={ date.key }>
							<span>
								{ formatDate(
									date.start,
									date.end,
									event.timezone,
									event.all_day
								) }
							</span>{ ' ' }
							<span
								className={ `socdis-event-dates__status socdis-event-dates__status--${ date.status }` }
							>
								{ dateStatus( date.status ) }
							</span>
							{ date.url && date.status !== 'deleted' && (
								<>
									{ ' ' }
									<a
										href={ date.url }
										target="_blank"
										rel="noreferrer noopener"
									>
										{ __( 'Open', 'social-dispatch' ) }
										<span className="screen-reader-text">
											{ ' ' }
											{ __(
												'(opens in a new tab)',
												'social-dispatch'
											) }
										</span>
									</a>
								</>
							) }
						</li>
					) ) }
				</ul>
			) }
			<p className="socdis-muted">
				{ event.series
					? sprintf(
							/* translators: 1: number of dates, 2: name of a time zone, such as Europe/Dublin. */
							_n(
								'A repeating event: the next %1$d date is kept on the platform, and a new one is made as it passes. Approving it once covers them all. Times are in %2$s.',
								'A repeating event: the next %1$d dates are kept on the platform, and a new one is made as each passes. Approving it once covers them all. Times are in %2$s.',
								event.window,
								'social-dispatch'
							),
							event.window,
							event.timezone
						)
					: sprintf(
							/* translators: %s: name of a time zone, such as Europe/Dublin. */
							__(
								'When and where it happens comes from the event in WordPress. Times are in %s.',
								'social-dispatch'
							),
							event.timezone
						) }
			</p>
			{ event.location && (
				<p className="socdis-muted">
					{ sprintf(
						/* translators: %s: where the event happens. */
						__( 'Place: %s', 'social-dispatch' ),
						event.location
					) }
				</p>
			) }
		</div>
	);
}

/**
 * Shows the fields of an event: its description and, for a platform that
 * takes them, its routes.
 *
 * @param {Object}                  props          Component props.
 * @param {string}                  props.platform The platform slug.
 * @param {Object}                  props.event    The event, as the API describes it for a target.
 * @param {Object}                  props.value    The account's own settings, as `storedEvent()` shapes them.
 * @param {(value: Object) => void} props.onChange Called with the new settings.
 * @return {Element} The fields.
 */
export function EventFields( { platform, event, value, onChange } ) {
	const facts = eventFacts( platform );
	const description = value.description ?? event.description ?? '';
	const used = Array.from( description ).length;
	const limit = facts.event_limit || 0;
	// What is typed in the routes field is kept as typed until the field is left, so a half-pasted link is not rewritten under the cursor.
	const [ typedRoutes, setTypedRoutes ] = useState( null );
	return (
		<>
			<TextareaControl
				__nextHasNoMarginBottom
				label={ __( 'Event description', 'social-dispatch' ) }
				value={ description }
				onChange={ ( typed ) =>
					onChange( {
						...value,
						description:
							typed === ( event.description ?? '' )
								? null
								: typed,
					} )
				}
				rows={ 5 }
			/>
			<p className="socdis-under">
				<span className="socdis-muted">
					{ value.description === null
						? __(
								'Follows the event’s own description, shortened to fit.',
								'social-dispatch'
							)
						: __(
								'Changed for this account.',
								'social-dispatch'
							) }{ ' ' }
					{ value.description !== null && (
						<Button
							variant="link"
							onClick={ () =>
								onChange( { ...value, description: null } )
							}
						>
							{ __(
								'Use the event’s description again',
								'social-dispatch'
							) }
						</Button>
					) }
				</span>
				{ limit > 0 && (
					<span
						className={
							used > limit
								? 'socdis-counter socdis-counter--over'
								: 'socdis-counter'
						}
					>
						{ sprintf(
							/* translators: 1: characters used, 2: most characters allowed. */
							__( '%1$d of %2$d', 'social-dispatch' ),
							used,
							limit
						) }
					</span>
				) }
			</p>
			{ event.routes && (
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Routes', 'social-dispatch' ) }
					help={ sprintf(
						/* translators: %d: number of routes. */
						_n(
							'Paste the link or number of up to %d route, separated by spaces. The route must belong to the club’s account; others are left out by the platform.',
							'Paste the links or numbers of up to %d routes, separated by spaces. Each must belong to the club’s account; others are left out by the platform.',
							MAX_ROUTES,
							'social-dispatch'
						),
						MAX_ROUTES
					) }
					value={ typedRoutes ?? value.routes.join( ' ' ) }
					onChange={ ( typed ) => {
						setTypedRoutes( typed );
						onChange( { ...value, routes: parseRoutes( typed ) } );
					} }
					onBlur={ () => setTypedRoutes( null ) }
				/>
			) }
		</>
	);
}

/**
 * What each choice is called.
 *
 * @return {Array<{value: string, label: string}>} The choices, in the order shown.
 */
function choices() {
	return [
		{ value: 'event', label: __( 'An event', 'social-dispatch' ) },
		{ value: 'message', label: __( 'A message', 'social-dispatch' ) },
		{
			value: 'both',
			label: __( 'An event and a message', 'social-dispatch' ),
		},
	];
}

/**
 * Lets the author choose what an event becomes on an account that posts
 * messages and makes events: an event, a message, or both.
 *
 * What is live stays what it is, so once the target is sent the choice is
 * only shown.
 *
 * @param {Object}                  props          Component props.
 * @param {string}                  props.platform The platform slug.
 * @param {Object}                  props.value    The account's own settings, as `storedEvent()` shapes them.
 * @param {boolean}                 props.live     Whether the target is live.
 * @param {(value: Object) => void} props.onChange Called with the new settings.
 * @return {Element} The choice.
 */
export function EventChoice( { platform, value, live, onChange } ) {
	const name = platformFacts( platform ).name;
	if ( live ) {
		const chosen = choices().find( ( one ) => one.value === value.as );
		return (
			<p className="socdis-muted socdis-event-choice">
				{ sprintf(
					/* translators: 1: platform name, 2: what the event was shared as, such as "An event and a message". */
					__(
						'Shared on %1$s as: %2$s. This cannot change while it is live.',
						'social-dispatch'
					),
					name,
					chosen ? chosen.label : ''
				) }
			</p>
		);
	}
	return (
		<RadioControl
			className="socdis-event-choice"
			label={ sprintf(
				/* translators: %s: platform name. */
				__( 'Share this event on %s as', 'social-dispatch' ),
				name
			) }
			help={
				value.as === 'both'
					? __(
							'The event is made first, then one message is posted in the channel.',
							'social-dispatch'
						)
					: undefined
			}
			selected={ value.as }
			options={ choices() }
			onChange={ ( as ) => onChange( { ...value, as } ) }
		/>
	);
}

/**
 * The text of the message that goes out beside an event.
 *
 * @param {Object}                  props          Component props.
 * @param {string}                  props.platform The platform slug.
 * @param {string}                  props.name     The event's name, which the message says unless it has a text of its own.
 * @param {Object}                  props.value    The account's own settings, as `storedEvent()` shapes them.
 * @param {(value: Object) => void} props.onChange Called with the new settings.
 * @return {Element} The field.
 */
export function EventMessageFields( { platform, name, value, onChange } ) {
	const text = value.announcement ?? name;
	return (
		<>
			<TextareaControl
				__nextHasNoMarginBottom
				label={ __( 'Message text', 'social-dispatch' ) }
				value={ text }
				onChange={ ( typed ) =>
					onChange( {
						...value,
						announcement: typed === name ? null : typed,
					} )
				}
				rows={ 3 }
			/>
			<p className="socdis-under">
				<span className="socdis-muted">
					{ value.announcement === null
						? __(
								'Follows the event’s name. The link is added under it.',
								'social-dispatch'
							)
						: __(
								'Written for this message.',
								'social-dispatch'
							) }{ ' ' }
					{ value.announcement !== null && (
						<Button
							variant="link"
							onClick={ () =>
								onChange( { ...value, announcement: null } )
							}
						>
							{ __(
								'Use the event’s name again',
								'social-dispatch'
							) }
						</Button>
					) }
				</span>
				<Counter platform={ platform } text={ text } />
			</p>
		</>
	);
}

/**
 * Tells the author that the live event no longer matches WordPress.
 *
 * When the change was made by someone who may not update the platform, it
 * waits for approval (since 2.0.0): the notice says so, and for a person who
 * may update the platform the button is that approval. Since 2.1.0 that
 * person may also reject the change, with a reason the asker is told; the
 * notice then says who rejected it and why, and the platform keeps what it
 * shows until someone sends an update after all.
 *
 * A change saved by someone who may update the platform goes out by itself a
 * little later, from the queue. Until then the notice says that it is on its
 * way and asks for nothing; the button only brings it forward.
 *
 * @param {Object}                                    props           Component props.
 * @param {boolean}                                   props.series    Whether the event repeats.
 * @param {boolean}                                   props.sending   Whether the update is already on its way by itself.
 * @param {?{by: string, at: string}}                 props.requested The request that waits for approval, as the API gives it; null for none.
 * @param {?{by: string, at: string, reason: string}} props.rejected  The rejection of that request, as the API gives it; null for none.
 * @param {boolean}                                   props.canEdit   Whether the user may update it.
 * @param {boolean}                                   props.busy      Whether a request is running.
 * @param {() => void}                                props.onUpdate  Called to update the platform.
 * @param {?(reason: string) => void}                 props.onReject  Called with the reason to reject the waiting update; null where it cannot be rejected here.
 * @return {Element} The notice.
 */
export function EventOutOfDate( {
	series,
	sending = false,
	requested = null,
	rejected = null,
	canEdit,
	busy,
	onUpdate,
	onReject = null,
} ) {
	const [ asking, setAsking ] = useState( false );
	const [ reason, setReason ] = useState( '' );
	if ( sending ) {
		return (
			<Notice status="info" isDismissible={ false }>
				<p>
					{ __(
						'The event changed in WordPress. The new details are on their way to the platform and should be there within a minute; there is nothing you need to do.',
						'social-dispatch'
					) }
				</p>
				{ canEdit && (
					<Button
						variant="tertiary"
						disabled={ busy }
						onClick={ onUpdate }
					>
						{ __( 'Send them now', 'social-dispatch' ) }
					</Button>
				) }
			</Notice>
		);
	}
	const mayReject = Boolean( requested && canEdit && onReject );
	return (
		<Notice status="warning" isDismissible={ false }>
			<p>
				{ series
					? __(
							'The event changed in WordPress since these dates were made on the platform.',
							'social-dispatch'
						)
					: __(
							'The event changed in WordPress since it was made on the platform.',
							'social-dispatch'
						) }
			</p>
			{ requested && <p>{ waitingText( requested.by, canEdit ) }</p> }
			{ rejected && <p>{ rejectedText( rejected ) }</p> }
			{ canEdit && (
				<span className="socdis-row socdis-row--tight">
					<Button
						variant="secondary"
						disabled={ busy }
						onClick={ onUpdate }
					>
						{ requested
							? __( 'Approve the update', 'social-dispatch' )
							: __(
									'Update it on the platform',
									'social-dispatch'
								) }
					</Button>
					{ mayReject && (
						<Button
							variant="tertiary"
							isDestructive
							disabled={ busy }
							onClick={ () => {
								setReason( '' );
								setAsking( true );
							} }
						>
							{ __( 'Reject the update', 'social-dispatch' ) }
						</Button>
					) }
				</span>
			) }
			{ asking && (
				<Confirm
					title={ __( 'Reject this update?', 'social-dispatch' ) }
					confirmLabel={ __( 'Reject', 'social-dispatch' ) }
					isDestructive
					disabled={ reason.trim() === '' }
					onConfirm={ () => {
						setAsking( false );
						onReject( reason );
					} }
					onCancel={ () => setAsking( false ) }
				>
					<p>
						{ __(
							'The platform keeps the event as it is now. The change stays in WordPress.',
							'social-dispatch'
						) }
					</p>
					<TextareaControl
						__nextHasNoMarginBottom
						label={ __(
							'Why is it rejected? Whoever made the change sees this.',
							'social-dispatch'
						) }
						value={ reason }
						onChange={ setReason }
					/>
				</Confirm>
			) }
		</Notice>
	);
}

/**
 * Says who rejected a waiting update of the event, and why.
 *
 * @param {{by: string, reason: string}} rejected The rejection, as the API gives it.
 * @return {string} One sentence.
 */
export function rejectedText( rejected ) {
	return rejected.by
		? sprintf(
				/* translators: 1: a user's display name, 2: the reason they gave. */
				__(
					'%1$s rejected this change, so the platform still shows the event as it was. Reason: %2$s',
					'social-dispatch'
				),
				rejected.by,
				rejected.reason
			)
		: sprintf(
				/* translators: %s: the reason given. */
				__(
					'This change was rejected, so the platform still shows the event as it was. Reason: %s',
					'social-dispatch'
				),
				rejected.reason
			);
}

/**
 * Says that a change of the event waits for approval, to the person who can give it or to anyone else.
 *
 * @param {string}  by      The display name of whoever changed the event; empty when unknown.
 * @param {boolean} canEdit Whether the reader may update the live event.
 * @return {string} One sentence.
 */
export function waitingText( by, canEdit ) {
	if ( ! canEdit ) {
		return __(
			'The update is waiting for approval by someone who holds Manage on this account.',
			'social-dispatch'
		);
	}
	return by
		? sprintf(
				/* translators: %s: a user's display name. */
				__(
					'%s made the change and may not update the platform. The update is waiting for your approval.',
					'social-dispatch'
				),
				by
			)
		: __( 'The update is waiting for your approval.', 'social-dispatch' );
}

/**
 * A picture of the event as the platform lists it: cover, date, name, place
 * and description. An approximation drawn from the plugin's own markup.
 *
 * @param {Object}  props             Component props.
 * @param {string}  props.platform    The platform slug.
 * @param {string}  props.label       The account's label.
 * @param {string}  props.name        The event's name.
 * @param {string}  props.description Its description.
 * @param {string}  props.link        The link added under the description.
 * @param {Object}  props.event       The event, as the API describes it for a target.
 * @param {?Object} props.cover       The cover image, as the Media Library describes it; null for none.
 * @return {Element} The preview.
 */
export function EventPreview( {
	platform,
	label,
	name,
	description,
	link,
	event,
	cover,
} ) {
	const first = ( event.dates || [] ).find(
		( date ) => date.status !== 'deleted'
	);
	const facts = platformFacts( platform );
	return (
		<figure
			className="socdis-preview socdis-preview--event"
			aria-label={ sprintf(
				/* translators: 1: account label, 2: platform name. */
				__( 'Preview for %1$s on %2$s', 'social-dispatch' ),
				label,
				facts.name
			) }
		>
			<div className="socdis-event-card">
				{ cover && ( cover.url || cover.thumb ) && (
					<img
						className="socdis-event-card__cover"
						src={ cover.url || cover.thumb }
						alt=""
					/>
				) }
				<div className="socdis-event-card__body">
					{ first && (
						<p className="socdis-event-card__when">
							{ formatDate(
								first.start,
								first.end,
								event.timezone,
								event.all_day
							) }
						</p>
					) }
					<p className="socdis-event-card__name">{ name }</p>
					{ event.location && (
						<p className="socdis-event-card__where">
							{ event.location }
						</p>
					) }
					<p className="socdis-event-card__text">
						{ [ description, link ]
							.filter( Boolean )
							.join( '\n\n' ) }
					</p>
				</div>
			</div>
			<figcaption className="socdis-preview__note">
				<span>
					{ sprintf(
						/* translators: %s: platform name. */
						__(
							'An approximation: %s decides the final look of an event.',
							'social-dispatch'
						),
						facts.name
					) }
				</span>
			</figcaption>
		</figure>
	);
}
