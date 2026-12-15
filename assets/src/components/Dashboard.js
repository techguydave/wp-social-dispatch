/**
 * The dashboard: the page the Social Dispatch menu opens on.
 *
 * It sums up what the other screens hold, using the same routes they do, so
 * it shows nobody more than those screens would (docs/ARCHITECTURE.md,
 * section 4.4): counts and posts from the queue, accounts needing attention
 * for settings managers, and the latest audit entries for administrators.
 */

/**
 * WordPress dependencies
 */
import { Card, CardBody, CardHeader, Spinner } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';

/**
 * Internal dependencies
 */
import { boot, get, itemUrl } from '../api';
import { formatTime, stateOptions } from '../labels';
import { Checklist } from './Checklist';
import { AccountName } from './PlatformIcon';

/**
 * How many posts each list shows.
 */
const LIST_SIZE = 5;

/**
 * How many posts each list of the WordPress Dashboard widget shows.
 */
const WIDGET_SIZE = 3;

/**
 * Picks the posts that go out first.
 *
 * The queue lists newest first; what matters on a dashboard is what goes out
 * soonest.
 *
 * @param {Object[]} rows Scheduled targets, as the queue returns them.
 * @param {number}   size How many to keep.
 * @return {Object[]} The earliest, soonest first.
 */
export function soonest( rows, size ) {
	return [ ...rows ]
		.filter( ( row ) => row.scheduled_at )
		.sort( ( a, b ) => a.scheduled_at.localeCompare( b.scheduled_at ) )
		.slice( 0, size );
}

/**
 * Reads everything the dashboard shows, leaving out what this user may not read.
 *
 * A part that fails to load is left empty; the screen it comes from reports
 * the error when opened.
 *
 * @return {Promise<Object>} `counts`, `total`, `pending`, `upcoming`, `failed`, `accounts` and `audit`.
 */
export async function loadDashboard() {
	const { manageSettings, viewAudit } = boot();
	const none = { targets: [], counts: {}, total: 0 };
	const [ all, pending, upcoming, failed, accounts, audit ] =
		await Promise.all( [
			get( '/queue', { per_page: 1 } ).catch( () => none ),
			get( '/queue', {
				state: 'pending_approval',
				per_page: LIST_SIZE,
			} ).catch( () => none ),
			// No lower time limit: a post whose time has just passed is still waiting to go out.
			get( '/queue', {
				state: 'scheduled',
				per_page: 100,
			} ).catch( () => none ),
			get( '/queue', { state: 'failed', per_page: LIST_SIZE } ).catch(
				() => none
			),
			manageSettings ? get( '/accounts' ).catch( () => [] ) : [],
			viewAudit
				? get( '/audit', { per_page: LIST_SIZE } ).catch( () => ( {
						entries: [],
					} ) )
				: { entries: [] },
		] );
	return {
		counts: all.counts || {},
		total: all.total || 0,
		pending: pending.targets,
		upcoming: soonest( upcoming.targets, LIST_SIZE ),
		failed: failed.targets,
		accounts: accounts.filter(
			( account ) => account.status === 'needs_reconnect'
		),
		audit: audit.entries,
	};
}

/**
 * Shows a short list of posts under a heading.
 *
 * @param {Object}   props       Component props.
 * @param {string}   props.title The heading.
 * @param {Object[]} props.rows  Targets, as the queue returns them.
 * @param {string}   props.empty What to say when there are none.
 * @param {string}   props.more  The address of the full list.
 * @param {boolean}  props.when  Whether to show each post's scheduled time.
 * @return {Element} The card.
 */
export function PostList( { title, rows, empty, more, when = false } ) {
	return (
		<Card className="socdis-dashboard__card" size="small">
			<CardHeader>
				<h2>{ title }</h2>
				<a href={ more }>{ __( 'See all', 'social-dispatch' ) }</a>
			</CardHeader>
			<CardBody>
				{ rows.length === 0 ? (
					<p className="socdis-muted">{ empty }</p>
				) : (
					<ul className="socdis-dashboard__list">
						{ rows.map( ( row ) => (
							<li key={ row.id }>
								<a href={ itemUrl( row.item_id ) }>
									{ row.item_title ||
										__( '(no title)', 'social-dispatch' ) }
								</a>
								<span className="socdis-muted">
									<AccountName
										platform={ row.platform }
										label={ row.account_label }
									/>
									{ when &&
										row.scheduled_at &&
										` · ${ formatTime(
											row.scheduled_at
										) }` }
								</span>
							</li>
						) ) }
					</ul>
				) }
			</CardBody>
		</Card>
	);
}

/**
 * Shows the dashboard.
 *
 * @return {Element} The screen.
 */
export function Dashboard() {
	const { manageSettings, viewAudit, canCompose, urls } = boot();
	const [ data, setData ] = useState( null );

	useEffect( () => {
		let current = true;
		loadDashboard().then( ( loaded ) => {
			if ( current ) {
				setData( loaded );
			}
		} );
		return () => {
			current = false;
		};
	}, [] );

	if ( data === null ) {
		return <Spinner />;
	}

	/**
	 * Builds the address of the queue showing one state.
	 *
	 * @param {string} state The state.
	 * @return {string} The URL.
	 */
	const queueFor = ( state ) =>
		addQueryArgs( urls.queue, { socdis_state: state } );

	return (
		<div className="socdis-dashboard">
			<Checklist hasPosts={ data.total > 0 } />
			<p className="socdis-row">
				{ canCompose && (
					<a className="button button-primary" href={ urls.newPost }>
						{ __( 'Add Social Post', 'social-dispatch' ) }
					</a>
				) }
				<a className="button" href={ urls.queue }>
					{ __( 'Social Queue', 'social-dispatch' ) }
				</a>
				<a className="button" href={ urls.calendar }>
					{ __( 'Calendar', 'social-dispatch' ) }
				</a>
				{ manageSettings && (
					<a className="button" href={ urls.accounts }>
						{ __( 'Settings', 'social-dispatch' ) }
					</a>
				) }
			</p>
			<h2 className="screen-reader-text">
				{ __( 'Posts by state', 'social-dispatch' ) }
			</h2>
			{ data.total === 0 ? (
				<p>
					{ __(
						'No posts yet. Once something is shared, its progress is summed up here.',
						'social-dispatch'
					) }
				</p>
			) : (
				<ul className="socdis-dashboard__counts">
					{ stateOptions()
						.filter( ( option ) => data.counts[ option.value ] )
						.map( ( option ) => (
							<li key={ option.value }>
								<a href={ queueFor( option.value ) }>
									<strong>
										{ data.counts[ option.value ] }
									</strong>
									<span>{ option.label }</span>
								</a>
							</li>
						) ) }
				</ul>
			) }
			<div className="socdis-dashboard__grid">
				<PostList
					title={ __( 'Waiting for approval', 'social-dispatch' ) }
					rows={ data.pending }
					empty={ __(
						'Nothing is waiting for approval.',
						'social-dispatch'
					) }
					more={ queueFor( 'pending_approval' ) }
				/>
				<PostList
					title={ __( 'Scheduled next', 'social-dispatch' ) }
					rows={ data.upcoming }
					empty={ __( 'Nothing is scheduled.', 'social-dispatch' ) }
					more={ urls.calendar }
					when
				/>
				<PostList
					title={ __( 'Failed', 'social-dispatch' ) }
					rows={ data.failed }
					empty={ __( 'Nothing has failed.', 'social-dispatch' ) }
					more={ queueFor( 'failed' ) }
				/>
				{ manageSettings && (
					<Card className="socdis-dashboard__card" size="small">
						<CardHeader>
							<h2>
								{ __(
									'Accounts needing attention',
									'social-dispatch'
								) }
							</h2>
							<a href={ urls.accounts }>
								{ __( 'See all', 'social-dispatch' ) }
							</a>
						</CardHeader>
						<CardBody>
							{ data.accounts.length === 0 ? (
								<p className="socdis-muted">
									{ __(
										'Every connected account is working.',
										'social-dispatch'
									) }
								</p>
							) : (
								<>
									<p>
										{ sprintf(
											/* translators: %d: number of accounts. */
											_n(
												'%d account needs to be reconnected:',
												'%d accounts need to be reconnected:',
												data.accounts.length,
												'social-dispatch'
											),
											data.accounts.length
										) }
									</p>
									<ul className="socdis-dashboard__list">
										{ data.accounts.map( ( account ) => (
											<li key={ account.id }>
												<AccountName
													platform={
														account.platform
													}
													label={ account.label }
												/>
											</li>
										) ) }
									</ul>
								</>
							) }
						</CardBody>
					</Card>
				) }
				{ viewAudit && (
					<Card className="socdis-dashboard__card" size="small">
						<CardHeader>
							<h2>
								{ __( 'Latest activity', 'social-dispatch' ) }
							</h2>
							<a href={ urls.audit }>
								{ __( 'Audit log', 'social-dispatch' ) }
							</a>
						</CardHeader>
						<CardBody>
							{ data.audit.length === 0 ? (
								<p className="socdis-muted">
									{ __(
										'Nothing has been recorded yet.',
										'social-dispatch'
									) }
								</p>
							) : (
								<ul className="socdis-dashboard__list">
									{ data.audit.map( ( entry ) => (
										<li key={ entry.id }>
											<span>
												<code>{ entry.event }</code>{ ' ' }
												{ entry.user_login ||
													__(
														'(system)',
														'social-dispatch'
													) }
											</span>
											<span className="socdis-muted">
												{ formatTime(
													entry.created_at
												) }
											</span>
										</li>
									) ) }
								</ul>
							) }
						</CardBody>
					</Card>
				) }
			</div>
		</div>
	);
}

/**
 * Reads what the WordPress Dashboard widget shows: counts by state, what goes
 * out next and what failed. Nothing from the settings or the audit log.
 *
 * @return {Promise<Object>} `counts`, `total`, `upcoming` and `failed`; empty where a part could not be read.
 */
export async function loadWidget() {
	const none = { targets: [], counts: {}, total: 0 };
	const [ all, upcoming, failed ] = await Promise.all( [
		get( '/queue', { per_page: 1 } ).catch( () => none ),
		// No lower time limit: a post whose time has just passed is still waiting to go out.
		get( '/queue', { state: 'scheduled', per_page: 100 } ).catch(
			() => none
		),
		get( '/queue', { state: 'failed', per_page: WIDGET_SIZE } ).catch(
			() => none
		),
	] );
	return {
		counts: all.counts || {},
		total: all.total || 0,
		upcoming: soonest( upcoming.targets, WIDGET_SIZE ),
		failed: failed.targets,
	};
}

/**
 * Lists a few posts under a heading, in the widget.
 *
 * @param {Object}   props       Component props.
 * @param {string}   props.title The heading.
 * @param {Object[]} props.rows  Targets, as the queue returns them.
 * @param {string}   props.empty What to say when there are none.
 * @param {boolean}  props.when  Whether to show each post's scheduled time.
 * @return {Element} The list.
 */
function WidgetList( { title, rows, empty, when = false } ) {
	return (
		<>
			<h3>{ title }</h3>
			{ rows.length === 0 ? (
				<p className="socdis-muted">{ empty }</p>
			) : (
				<ul className="socdis-dashboard__list">
					{ rows.map( ( row ) => (
						<li key={ row.id }>
							<a href={ itemUrl( row.item_id ) }>
								{ row.item_title ||
									__( '(no title)', 'social-dispatch' ) }
							</a>
							<span className="socdis-muted">
								<AccountName
									platform={ row.platform }
									label={ row.account_label }
								/>
								{ when &&
									` · ${ formatTime( row.scheduled_at ) }` }
							</span>
						</li>
					) ) }
				</ul>
			) }
		</>
	);
}

/**
 * The Social Dispatch widget on WordPress's own Dashboard: posts by state, the
 * next few to go out, the latest failures and links to the plugin's screens.
 *
 * @return {Element} The widget's content.
 */
export function DashboardWidget() {
	const { canCompose, urls } = boot();
	const [ data, setData ] = useState( null );

	useEffect( () => {
		let current = true;
		loadWidget().then( ( loaded ) => {
			if ( current ) {
				setData( loaded );
			}
		} );
		return () => {
			current = false;
		};
	}, [] );

	if ( data === null ) {
		return <Spinner />;
	}

	return (
		<div className="socdis-widget">
			{ data.total === 0 ? (
				<p>
					{ __(
						'No posts yet. Once something is shared, its progress is summed up here.',
						'social-dispatch'
					) }
				</p>
			) : (
				<ul className="socdis-dashboard__counts socdis-widget__counts">
					{ stateOptions()
						.filter( ( option ) => data.counts[ option.value ] )
						.map( ( option ) => (
							<li key={ option.value }>
								<a
									href={ addQueryArgs( urls.queue, {
										socdis_state: option.value,
									} ) }
								>
									<strong>
										{ data.counts[ option.value ] }
									</strong>
									<span>{ option.label }</span>
								</a>
							</li>
						) ) }
				</ul>
			) }
			<WidgetList
				title={ __( 'Scheduled next', 'social-dispatch' ) }
				rows={ data.upcoming }
				empty={ __( 'Nothing is scheduled.', 'social-dispatch' ) }
				when
			/>
			<WidgetList
				title={ __( 'Failed', 'social-dispatch' ) }
				rows={ data.failed }
				empty={ __( 'Nothing has failed.', 'social-dispatch' ) }
			/>
			<p className="socdis-row socdis-widget__links">
				{ canCompose && (
					<a className="button button-primary" href={ urls.newPost }>
						{ __( 'Add Social Post', 'social-dispatch' ) }
					</a>
				) }
				<a className="button" href={ urls.queue }>
					{ __( 'Social Queue', 'social-dispatch' ) }
				</a>
				<a className="button" href={ urls.calendar }>
					{ __( 'Calendar', 'social-dispatch' ) }
				</a>
				<a href={ urls.dashboard }>
					{ __( 'Open Social Dispatch', 'social-dispatch' ) }
				</a>
			</p>
		</div>
	);
}
