/**
 * What needs the reader's attention on a post, as WordPress notices: the
 * outcome of what they just did, a post that is in the trash or not published
 * yet, accounts that failed or were rejected, and accounts that wait for this
 * reader's approval.
 *
 * Where everything is fine, nothing is drawn.
 *
 * @since 2.2.0
 */

/**
 * WordPress dependencies
 */
import { Notice } from '@wordpress/components';
import { useEffect, useRef } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { allows, asksOf, behindText, isBehind } from '../share';
import { Stack } from './Layout';

/**
 * Shows the outcome of what the user just did, and brings it into view.
 *
 * Several places can draw the same post (the sidebar and the composer over
 * it); each has its own copy of the notice and scrolls only itself.
 *
 * @param {Object} props       Component props.
 * @param {Object} props.share The item and what the user chose (useShare).
 * @return {Element} The place of the notice, empty while there is nothing to say.
 */
export function ShareNotice( { share } ) {
	const place = useRef( null );
	const { said } = share;
	useEffect( () => {
		if ( said > 0 ) {
			place.current?.scrollIntoView( { block: 'nearest' } );
		}
	}, [ said ] );
	return (
		<div className="socdis-said" ref={ place }>
			{ share.notice }
		</div>
	);
}

/**
 * Groups rows by a sentence each of them gives, so that one notice can stand for several accounts.
 *
 * @param {Object[]}                rows The accounts' rows.
 * @param {(row: Object) => string} say  Gives a row's sentence.
 * @return {Array<{text: string, rows: Object[]}>} One entry per sentence, in the order of the rows.
 */
function grouped( rows, say ) {
	const groups = [];
	rows.forEach( ( row ) => {
		const text = say( row );
		const group = groups.find( ( one ) => one.text === text );
		if ( group ) {
			group.rows.push( row );
		} else {
			groups.push( { text, rows: [ row ] } );
		}
	} );
	return groups;
}

/**
 * Says what is wrong with the post itself: it is in the trash or was deleted, or its link does not open yet.
 *
 * @param {Object} props       Component props.
 * @param {Object} props.share The item and what the user chose (useShare).
 * @return {?Element} The notices; nothing when there is nothing to say.
 */
export function ItemNotices( { share } ) {
	const { item, rows } = share;
	const notices = [];
	if ( item.status && item.status !== 'present' ) {
		notices.push(
			<Notice key="status" status="warning" isDismissible={ false }>
				{ item.status === 'trash'
					? __(
							'The WordPress post these belong to is in the trash. Nothing more is sent from it until it is restored. Posts that are already live stay on their platforms unless you delete them here.',
							'social-dispatch'
						)
					: __(
							'The WordPress post these belonged to was deleted. Posts that are already live stay on their platforms unless you delete them here.',
							'social-dispatch'
						) }
			</Notice>
		);
	} else if (
		item.source_public === false &&
		rows.some( ( row ) => !! row.target )
	) {
		notices.push(
			<Notice key="unpublished" status="warning" isDismissible={ false }>
				{ item.is_event
					? __(
							'This event is not published yet. Until it is, its link does not open for visitors.',
							'social-dispatch'
						)
					: __(
							'This post is not published yet. Until it is, its link does not open for visitors.',
							'social-dispatch'
						) }
			</Notice>
		);
	}
	if ( notices.length === 0 ) {
		return null;
	}
	return (
		<Stack className="socdis-attention" gap={ 2 }>
			{ notices }
		</Stack>
	);
}

/**
 * Says, in a line each, which accounts need the reader: those that failed,
 * those that were rejected, those that wait for the reader's approval, and
 * live events their platform does not show the latest changes of.
 *
 * Each notice leads to the account's details, where the whole story is.
 *
 * @param {Object}                props        Component props.
 * @param {Object}                props.share  The item and what the user chose (useShare).
 * @param {(row: Object) => void} props.onOpen Called to open an account's details.
 * @return {?Element} The notices; nothing when no account needs the reader.
 */
export function Attention( { share, onOpen } ) {
	const { rows, busy } = share;
	const notices = [];

	/**
	 * The link that opens an account's details.
	 *
	 * @param {Object} row   The account's row.
	 * @param {string} label The link's words.
	 * @return {Object} An action for a notice.
	 */
	const opens = ( row, label ) => ( {
		label,
		variant: 'link',
		onClick: () => onOpen( row ),
	} );

	const failed = rows.filter( ( row ) => row.state === 'failed' );
	if ( failed.length > 0 ) {
		const retry =
			failed.length === 1 && allows( failed[ 0 ], 'retry' )
				? [
						{
							label: __( 'Retry', 'social-dispatch' ),
							variant: 'secondary',
							disabled: busy,
							onClick: () =>
								share.act( failed[ 0 ].target, 'retry' ),
						},
					]
				: [];
		notices.push(
			<Notice
				key="failed"
				status="error"
				isDismissible={ false }
				actions={ [
					...retry,
					opens( failed[ 0 ], __( 'Details', 'social-dispatch' ) ),
				] }
			>
				{ failed.length === 1
					? sprintf(
							/* translators: %s: account label. */
							__( '%s could not be sent.', 'social-dispatch' ),
							failed[ 0 ].name
						)
					: sprintf(
							/* translators: %d: number of accounts. */
							_n(
								'%d account could not be sent.',
								'%d accounts could not be sent.',
								failed.length,
								'social-dispatch'
							),
							failed.length
						) }
			</Notice>
		);
	}

	const undeleted = rows.filter( ( row ) => row.state === 'delete_failed' );
	if ( undeleted.length > 0 ) {
		notices.push(
			<Notice
				key="delete-failed"
				status="error"
				isDismissible={ false }
				actions={ [
					opens( undeleted[ 0 ], __( 'Details', 'social-dispatch' ) ),
				] }
			>
				{ undeleted.length === 1
					? sprintf(
							/* translators: %s: account label. */
							__(
								'The live post could not be deleted on %s.',
								'social-dispatch'
							),
							undeleted[ 0 ].name
						)
					: sprintf(
							/* translators: %d: number of accounts. */
							_n(
								'The live post could not be deleted on %d account.',
								'The live post could not be deleted on %d accounts.',
								undeleted.length,
								'social-dispatch'
							),
							undeleted.length
						) }
			</Notice>
		);
	}

	grouped(
		rows.filter(
			( row ) =>
				row.state === 'draft' &&
				!! row.target &&
				! row.target.partial &&
				!! row.target.rejection_comment
		),
		( row ) => row.target.rejection_comment
	).forEach( ( group ) =>
		notices.push(
			<Notice
				key={ `rejected-${ group.rows[ 0 ].key }` }
				status="warning"
				isDismissible={ false }
				actions={ [
					opens( group.rows[ 0 ], __( 'Open', 'social-dispatch' ) ),
				] }
			>
				{ group.rows.length === 1
					? sprintf(
							/* translators: 1: account label, 2: the approver's comment. */
							__(
								'Rejected for %1$s: “%2$s”',
								'social-dispatch'
							),
							group.rows[ 0 ].name,
							group.text
						)
					: sprintf(
							/* translators: 1: number of accounts, 2: the approver's comment. */
							_n(
								'Rejected for %1$d account: “%2$s”',
								'Rejected for %1$d accounts: “%2$s”',
								group.rows.length,
								'social-dispatch'
							),
							group.rows.length,
							group.text
						) }
			</Notice>
		)
	);

	const asks = asksOf( rows ).all;
	if ( asks.length > 0 ) {
		notices.push(
			<Notice
				key="asks"
				status="info"
				isDismissible={ false }
				actions={ [
					{
						label: __( 'Review', 'social-dispatch' ),
						variant: 'primary',
						onClick: () => onOpen( asks[ 0 ] ),
					},
				] }
			>
				{ sprintf(
					/* translators: %d: number of accounts. */
					_n(
						'%d account is waiting for your approval.',
						'%d accounts are waiting for your approval.',
						asks.length,
						'social-dispatch'
					),
					asks.length
				) }
			</Notice>
		);
	}

	grouped(
		rows.filter(
			( row ) =>
				!! row.target && ! row.target.partial && isBehind( row.target )
		),
		( row ) => behindText( row.target.event )
	).forEach( ( group ) =>
		notices.push(
			<Notice
				key={ `behind-${ group.rows[ 0 ].key }` }
				status={
					group.rows[ 0 ].target.event.sending ? 'info' : 'warning'
				}
				isDismissible={ false }
				actions={ [
					opens( group.rows[ 0 ], __( 'Open', 'social-dispatch' ) ),
				] }
			>
				{ group.rows.length === 1
					? sprintf(
							/* translators: 1: account label, 2: a sentence on why its platform is behind. */
							__( '%1$s: %2$s', 'social-dispatch' ),
							group.rows[ 0 ].name,
							group.text
						)
					: sprintf(
							/* translators: 1: number of accounts, 2: a sentence on why their platforms are behind. */
							_n(
								'%1$d account: %2$s',
								'%1$d accounts: %2$s',
								group.rows.length,
								'social-dispatch'
							),
							group.rows.length,
							group.text
						) }
			</Notice>
		)
	);

	if ( notices.length === 0 ) {
		return null;
	}
	return (
		<Stack className="socdis-attention" gap={ 2 }>
			{ notices }
		</Stack>
	);
}
