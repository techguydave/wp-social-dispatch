/**
 * What a post written for social accounts only gives every account: its
 * text, and a preview that can be switched between the accounts.
 *
 * A post or an event shared from its own edit screen has no text here: each
 * account takes its title, link and picture unless they are changed for it.
 *
 * @since 2.2.0
 */

/**
 * WordPress dependencies
 */
import { TabPanel, TextareaControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { platformFacts } from '../api';
import { AccountPreview } from './AccountFields';
import { Counter, strictestPlatform } from './Counter';
import { Stack } from './Layout';
import { PlatformIcon } from './PlatformIcon';

/**
 * The text every account posts unless it is changed for that account.
 *
 * @param {Object} props       Component props.
 * @param {Object} props.share The item and what the user chose (useShare).
 * @return {Element} The field, with a count against the shortest limit among the accounts.
 */
export function PostFields( { share } ) {
	const strictest = strictestPlatform(
		share.targets.map( ( target ) => target.platform )
	);
	return (
		<Stack className="socdis-detail__fields" gap={ 2 }>
			<TextareaControl
				__nextHasNoMarginBottom
				label={ __( 'Post text', 'social-dispatch' ) }
				help={ __(
					'Every account posts this text unless you change it for that account.',
					'social-dispatch'
				) }
				value={ share.text }
				onChange={ share.setText }
				rows={ 6 }
			/>
			{ strictest && (
				<p className="socdis-under">
					<span className="socdis-muted">
						{ sprintf(
							/* translators: %s: platform name. */
							__( 'Shortest limit: %s', 'social-dispatch' ),
							platformFacts( strictest ).name
						) }
					</span>
					<Counter platform={ strictest } text={ share.text } />
				</p>
			) }
		</Stack>
	);
}

/**
 * How the post will look, on one account at a time.
 *
 * @param {Object} props       Component props.
 * @param {Object} props.share The item and what the user chose (useShare).
 * @return {Element} A tab for each account the post is shared to, and the preview of the chosen one.
 */
export function PostPreview( { share } ) {
	const { targets } = share;
	if ( targets.length === 0 ) {
		return (
			<p className="socdis-note">
				{ __(
					'Tick an account to see how the post will look there.',
					'social-dispatch'
				) }
			</p>
		);
	}
	if ( targets.length === 1 ) {
		return <AccountPreview share={ share } target={ targets[ 0 ] } />;
	}
	return (
		<TabPanel
			className="socdis-preview-as"
			tabs={ targets.map( ( target ) => ( {
				name: String( target.id ),
				title: target.account_label,
				icon: (
					<PlatformIcon
						platform={ target.platform }
						size={ 20 }
						decorative
					/>
				),
			} ) ) }
		>
			{ ( tab ) => {
				const target = targets.find(
					( one ) => String( one.id ) === tab.name
				);
				return target ? (
					<AccountPreview share={ share } target={ target } />
				) : null;
			} }
		</TabPanel>
	);
}
