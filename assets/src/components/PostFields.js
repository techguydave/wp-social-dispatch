/**
 * What a post gives every account: the text of a post written for social
 * accounts only, the media (since 2.3.0), and a preview that can be switched
 * between the accounts.
 *
 * A post or an event shared from its own edit screen has no text here: each
 * account takes its title and link unless they are changed for it.
 *
 * @since 2.2.0
 */

/**
 * WordPress dependencies
 */
import { Button, TabPanel, TextareaControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { platformFacts } from '../api';
import { AccountPreview } from './AccountFields';
import { Counter, strictestPlatform } from './Counter';
import { Stack } from './Layout';
import { SharedMediaField } from './MediaStrip';
import { PlatformIcon } from './PlatformIcon';

/**
 * The text and the media every account posts unless they are changed for
 * that account. A post shared from its own edit screen has no text here:
 * each account takes its title and link, and the media chosen here, which
 * starts as its featured image (since 2.3.0).
 *
 * @param {Object} props       Component props.
 * @param {Object} props.share The item and what the user chose (useShare).
 * @return {Element} The fields, with a count against the shortest limit among the accounts.
 */
export function PostFields( { share } ) {
	const strictest = strictestPlatform(
		share.targets.map( ( target ) => target.platform )
	);
	const attached = ! share.editsText;
	return (
		<Stack className="socdis-detail__fields" gap={ 4 }>
			{ share.editsText && (
				<Stack gap={ 2 }>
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
									__(
										'Shortest limit: %s',
										'social-dispatch'
									),
									platformFacts( strictest ).name
								) }
							</span>
							<Counter
								platform={ strictest }
								text={ share.text }
							/>
						</p>
					) }
				</Stack>
			) }
			{ attached && (
				<p className="socdis-note">
					{ share.item.is_event
						? __(
								'Every account takes the event’s name, details and link. Choose here the images they all get.',
								'social-dispatch'
							)
						: __(
								'Every account takes the post’s title and link. Choose here the images they all get.',
								'social-dispatch'
							) }
				</p>
			) }
			{ share.editsMedia && <SharedMediaField share={ share } /> }
			{ attached && ! share.mediaSavable && (
				<p className="socdis-muted">
					{ __(
						'Tick an account first: the images are kept with the post’s shares.',
						'social-dispatch'
					) }
				</p>
			) }
			{ attached && share.mediaSavable && (
				<p className="socdis-muted">
					{ share.item.media_own
						? __( 'Chosen for social accounts.', 'social-dispatch' )
						: __(
								'Follows the post’s featured image until you change it here.',
								'social-dispatch'
							) }{ ' ' }
					{ share.item.media_own && (
						<Button
							variant="link"
							disabled={ share.busy }
							accessibleWhenDisabled
							onClick={ share.followFeatured }
						>
							{ __(
								'Use the featured image again',
								'social-dispatch'
							) }
						</Button>
					) }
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
