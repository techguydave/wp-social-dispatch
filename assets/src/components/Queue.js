/**
 * The Social Queue: every target the user may view, with filters and bulk
 * actions.
 *
 * Bulk actions are checked per target on the server, and the response lists
 * what was done and what was skipped, with the reason (docs/ARCHITECTURE.md,
 * Example 15).
 */

/**
 * WordPress dependencies
 */
import {
	Button,
	CheckboxControl,
	Notice,
	SelectControl,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { errorMessage, get, send } from '../api';
import { actionLabel, formatTime, stateLabel, stateOptions } from '../labels';

/**
 * The transitions offered as bulk actions.
 *
 * @return {string[]} Transition names.
 */
export function bulkActions() {
	return [ 'approve', 'reject', 'submit', 'withdraw', 'unschedule', 'retry' ];
}

/**
 * Describes a bulk result, for a notice.
 *
 * @param {Object} result The API response, with `done` and `skipped` lists.
 * @return {string} One or more sentences.
 */
export function bulkSummary( result ) {
	const parts = [
		sprintf(
			/* translators: %d: number of posts changed. */
			_n(
				'%d changed.',
				'%d changed.',
				result.done.length,
				'social-dispatch'
			),
			result.done.length
		),
	];
	if ( result.skipped.length ) {
		parts.push(
			sprintf(
				/* translators: 1: number of posts skipped, 2: the reasons. */
				_n(
					'%1$d skipped: %2$s',
					'%1$d skipped: %2$s',
					result.skipped.length,
					'social-dispatch'
				),
				result.skipped.length,
				[
					...new Set( result.skipped.map( ( row ) => row.message ) ),
				].join( ' ' )
			)
		);
	}
	return parts.join( ' ' );
}

/**
 * Shows the queue.
 *
 * @param {Object}                   props        Component props.
 * @param {(itemId: number) => void} props.onOpen Called with an item ID when the user opens a row.
 * @return {Element} The screen.
 */
export function Queue( { onOpen } ) {
	const [ rows, setRows ] = useState( null );
	const [ next, setNext ] = useState( null );
	const [ accounts, setAccounts ] = useState( [] );
	const [ state, setState ] = useState( '' );
	const [ account, setAccount ] = useState( '' );
	const [ selected, setSelected ] = useState( [] );
	const [ action, setAction ] = useState( 'approve' );
	const [ comment, setComment ] = useState( '' );
	const [ notice, setNotice ] = useState( null );
	const [ busy, setBusy ] = useState( false );

	const load = useCallback(
		async ( before = null, earlier = [] ) => {
			try {
				const page = await get( '/queue', { state, account, before } );
				setRows( [ ...earlier, ...page.targets ] );
				setNext( page.next_before );
			} catch ( e ) {
				setRows( earlier );
				setNotice( {
					status: 'error',
					text: errorMessage(
						e,
						__(
							'The queue could not be loaded.',
							'social-dispatch'
						)
					),
				} );
			}
		},
		[ state, account ]
	);

	useEffect( () => {
		setSelected( [] );
		load();
	}, [ load ] );

	useEffect( () => {
		get( '/accounts' )
			.then( setAccounts )
			.catch( () => setAccounts( [] ) );
	}, [] );

	/**
	 * Applies the chosen bulk action to the selected rows.
	 *
	 * @return {Promise<void>} Settles when the request has finished.
	 */
	const apply = async () => {
		setBusy( true );
		setNotice( null );
		try {
			const result = await send( '/targets/bulk', {
				ids: selected,
				transition: action,
				...( action === 'reject' ? { comment } : {} ),
			} );
			setNotice( {
				status: result.skipped.length ? 'warning' : 'success',
				text: bulkSummary( result ),
			} );
			setSelected( [] );
			await load();
		} catch ( e ) {
			setNotice( {
				status: 'error',
				text: errorMessage(
					e,
					__( 'That did not work. Try again.', 'social-dispatch' )
				),
			} );
		}
		setBusy( false );
	};

	/**
	 * Selects or clears one row.
	 *
	 * @param {number}  id The target ID.
	 * @param {boolean} on Whether it is now selected.
	 * @return {void}
	 */
	const toggle = ( id, on ) =>
		setSelected( ( current ) =>
			on ? [ ...current, id ] : current.filter( ( one ) => one !== id )
		);

	return (
		<div className="socdis-queue">
			{ notice && (
				<Notice
					status={ notice.status }
					onRemove={ () => setNotice( null ) }
				>
					{ notice.text }
				</Notice>
			) }
			<div className="socdis-row">
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'State', 'social-dispatch' ) }
					value={ state }
					onChange={ setState }
					options={ [
						{
							value: '',
							label: __( 'All states', 'social-dispatch' ),
						},
						...stateOptions(),
					] }
				/>
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Account', 'social-dispatch' ) }
					value={ account }
					onChange={ setAccount }
					options={ [
						{
							value: '',
							label: __( 'All accounts', 'social-dispatch' ),
						},
						...accounts.map( ( one ) => ( {
							value: String( one.id ),
							label: one.label,
						} ) ),
					] }
				/>
			</div>
			{ selected.length > 0 && (
				<div className="socdis-row socdis-bulk">
					<SelectControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __( 'Bulk action', 'social-dispatch' ) }
						value={ action }
						onChange={ setAction }
						options={ bulkActions().map( ( value ) => ( {
							value,
							label: actionLabel( value ),
						} ) ) }
					/>
					{ action === 'reject' && (
						<TextControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							label={ __(
								'Comment for the authors',
								'social-dispatch'
							) }
							value={ comment }
							onChange={ setComment }
						/>
					) }
					<Button
						variant="primary"
						disabled={ busy }
						onClick={ apply }
					>
						{ sprintf(
							/* translators: %d: number of selected posts. */
							_n(
								'Apply to %d selected',
								'Apply to %d selected',
								selected.length,
								'social-dispatch'
							),
							selected.length
						) }
					</Button>
				</div>
			) }
			{ rows === null && <Spinner /> }
			{ rows !== null && rows.length === 0 && (
				<p className="socdis-muted">
					{ __( 'Nothing in the queue.', 'social-dispatch' ) }
				</p>
			) }
			{ rows !== null && rows.length > 0 && (
				<table className="wp-list-table widefat striped socdis-table">
					<thead>
						<tr>
							<td className="check-column" />
							<th scope="col">
								{ __( 'Post', 'social-dispatch' ) }
							</th>
							<th scope="col">
								{ __( 'Account', 'social-dispatch' ) }
							</th>
							<th scope="col">
								{ __( 'State', 'social-dispatch' ) }
							</th>
							<th scope="col">
								{ __( 'Scheduled', 'social-dispatch' ) }
							</th>
							<th scope="col">
								{ __( 'Author', 'social-dispatch' ) }
							</th>
						</tr>
					</thead>
					<tbody>
						{ rows.map( ( row ) => (
							<tr key={ row.id }>
								<th scope="row" className="check-column">
									<CheckboxControl
										__nextHasNoMarginBottom
										aria-label={ sprintf(
											/* translators: %s: post title. */
											__(
												'Select %s',
												'social-dispatch'
											),
											row.item_title
										) }
										checked={ selected.includes( row.id ) }
										onChange={ ( on ) =>
											toggle( row.id, on )
										}
									/>
								</th>
								<td>
									<Button
										variant="link"
										onClick={ () => onOpen( row.item_id ) }
									>
										{ row.item_title ||
											__(
												'(no title)',
												'social-dispatch'
											) }
									</Button>
								</td>
								<td>{ row.account_label }</td>
								<td>
									<span
										className={ `socdis-state socdis-state--${ row.state }` }
									>
										{ stateLabel( row.state ) }
									</span>
								</td>
								<td>{ formatTime( row.scheduled_at ) }</td>
								<td>{ row.author_name }</td>
							</tr>
						) ) }
					</tbody>
				</table>
			) }
			{ next && (
				<Button
					variant="secondary"
					onClick={ () => load( next, rows || [] ) }
				>
					{ __( 'Load more', 'social-dispatch' ) }
				</Button>
			) }
		</div>
	);
}
