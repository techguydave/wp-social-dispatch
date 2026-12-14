/**
 * A rough picture of a post as it will go to one account: the account, the
 * text, the link and the media, in that order.
 *
 * It does not imitate any platform's own design. It shows what will be sent,
 * and how much of the platform's limits it uses.
 */

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { platformFacts } from '../api';
import { PlatformIcon } from './PlatformIcon';

/**
 * Shows the preview.
 *
 * @param {Object}   props          Component props.
 * @param {string}   props.platform The platform slug.
 * @param {string}   props.label    The account's label.
 * @param {string}   props.text     The text that will be posted.
 * @param {string}   props.link     The link that will be posted; empty for none.
 * @param {Object[]} props.media    The media that will be posted, each with `id`, `thumb`, `title` and `mime`.
 * @return {Element} The preview.
 */
export function Preview( { platform, label, text, link, media } ) {
	const facts = platformFacts( platform );
	return (
		<div className="socdis-preview">
			<p className="socdis-preview__account">
				<PlatformIcon platform={ platform } decorative />
				<strong>{ label }</strong>
				<span className="socdis-muted">{ facts.name }</span>
			</p>
			{ text.trim() !== '' && (
				<p className="socdis-preview__text">{ text }</p>
			) }
			{ link && <p className="socdis-preview__link">{ link }</p> }
			{ media.length > 0 && (
				<ul className="socdis-media">
					{ media.map( ( item ) => (
						<li key={ item.id }>
							{ item.thumb ? (
								<img
									src={ item.thumb }
									alt={ item.alt || item.title || '' }
								/>
							) : (
								<span>{ item.title }</span>
							) }
						</li>
					) ) }
				</ul>
			) }
			{ text.trim() === '' && ! link && media.length === 0 && (
				<p className="socdis-muted">
					{ __( 'There is nothing to post yet.', 'social-dispatch' ) }
				</p>
			) }
			<p className="socdis-muted socdis-preview__note">
				{ sprintf(
					/* translators: %s: platform name. */
					__(
						'This shows what is sent. %s decides how it finally looks, including any link card.',
						'social-dispatch'
					),
					facts.name
				) }
			</p>
		</div>
	);
}
