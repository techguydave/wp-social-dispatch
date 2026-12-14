/**
 * The health of one connected account: when it was last checked, what the
 * platform said, when its token expires and how much of the platform's daily
 * allowance is used (docs/ARCHITECTURE.md, section 11).
 */

/**
 * WordPress dependencies
 */
import { Button } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { send } from '../api';
import { formatTime } from '../labels';

/**
 * Describes a platform's daily allowance in words.
 *
 * @param {?Object} quota The account's quota figures, as the API returned them.
 * @return {string[]} One sentence per allowance the platform reports; empty when it reports none.
 */
export function quotaLines( quota ) {
	const lines = [];
	if ( ! quota ) {
		return lines;
	}
	if (
		Number.isInteger( quota.posts_total ) &&
		Number.isInteger( quota.posts_used )
	) {
		lines.push(
			sprintf(
				/* translators: 1: posts used, 2: posts allowed. */
				__(
					'Posts in the last 24 hours: %1$d of %2$d',
					'social-dispatch'
				),
				quota.posts_used,
				quota.posts_total
			)
		);
	}
	if (
		Number.isInteger( quota.deletes_total ) &&
		Number.isInteger( quota.deletes_used )
	) {
		lines.push(
			sprintf(
				/* translators: 1: deletes used, 2: deletes allowed. */
				__(
					'Deletes in the last 24 hours: %1$d of %2$d',
					'social-dispatch'
				),
				quota.deletes_used,
				quota.deletes_total
			)
		);
	}
	return lines;
}

/**
 * Shows an account's health and lets a settings manager check it now.
 *
 * @param {Object}                                                            props         Component props.
 * @param {Object}                                                            props.account The account, as the API returned it to a settings manager.
 * @param {(change: () => Promise<Object>, success: string) => Promise<void>} props.request Runs a request, reloads, and shows the sentence when it worked.
 * @param {boolean}                                                           props.busy    Whether a request is running.
 * @return {Element} The health block.
 */
export function AccountHealth( { account, request, busy } ) {
	const health = account.health || {};
	let status = __( 'Not checked yet.', 'social-dispatch' );
	if ( health.checked_at && health.ok ) {
		status = sprintf(
			/* translators: %s: date and time. */
			__( 'Working when last checked, %s.', 'social-dispatch' ),
			formatTime( health.checked_at )
		);
	} else if ( health.checked_at ) {
		status = sprintf(
			/* translators: %s: date and time. */
			__( 'The last check, %s, found a problem.', 'social-dispatch' ),
			formatTime( health.checked_at )
		);
	}

	return (
		<div className="socdis-health">
			<p className="socdis-row">
				<span>{ status }</span>
				<Button
					variant="tertiary"
					disabled={ busy }
					onClick={ () =>
						request(
							() => send( `/accounts/${ account.id }/check` ),
							__( 'Checked.', 'social-dispatch' )
						)
					}
				>
					{ __( 'Check now', 'social-dispatch' ) }
				</Button>
			</p>
			{ health.checked_at && ! health.ok && health.error && (
				<p className="socdis-health-error">{ health.error }</p>
			) }
			<ul className="socdis-facts">
				{ account.token_expires_at && (
					<li>
						{ sprintf(
							/* translators: %s: date and time. */
							__(
								'The connection expires on %s. Reconnect before then.',
								'social-dispatch'
							),
							formatTime( account.token_expires_at )
						) }
					</li>
				) }
				{ quotaLines( account.quota ).map( ( line ) => (
					<li key={ line }>{ line }</li>
				) ) }
			</ul>
		</div>
	);
}
