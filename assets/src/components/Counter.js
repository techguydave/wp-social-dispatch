/**
 * How much of a platform's text limit a text uses.
 */

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { eventFacts, platformFacts } from '../api';
import { textLength } from '../labels';

/**
 * Shows how much of a platform's text limit is used.
 *
 * @param {Object}  props          Component props.
 * @param {string}  props.platform The platform slug.
 * @param {string}  props.text     The text.
 * @param {boolean} props.event    Whether the text is an event's name, which has a limit of its own where a platform also posts messages.
 * @return {?Element} The counter; nothing for a platform without a known limit.
 */
export function Counter( { platform, text, event = false } ) {
	const facts = event ? eventFacts( platform ) : platformFacts( platform );
	if ( ! facts.text_limit ) {
		return null;
	}
	const length = textLength( text, facts.text_unit );
	const over = length > facts.text_limit;
	return (
		<span
			className={ `socdis-counter${ over ? ' socdis-counter--over' : '' }` }
		>
			{ over
				? sprintf(
						/* translators: 1: length of the text, 2: longest text the platform allows, 3: platform name. */
						__(
							'%1$d of %2$d: too long for %3$s',
							'social-dispatch'
						),
						length,
						facts.text_limit,
						facts.name
					)
				: sprintf(
						/* translators: 1: length of the text, 2: longest text the platform allows. */
						__( '%1$d of %2$d', 'social-dispatch' ),
						length,
						facts.text_limit
					) }
		</span>
	);
}

/**
 * Tells whether a text is longer than a platform takes.
 *
 * @since 2.2.0
 *
 * @param {string}  platform The platform slug.
 * @param {string}  text     The text.
 * @param {boolean} event    Whether the text is an event's name.
 * @return {boolean} True when the platform has a known limit and the text is over it.
 */
export function tooLong( platform, text, event = false ) {
	const facts = event ? eventFacts( platform ) : platformFacts( platform );
	return (
		Boolean( facts.text_limit ) &&
		textLength( text, facts.text_unit ) > facts.text_limit
	);
}

/**
 * Finds the platform with the shortest text limit among some accounts.
 *
 * @param {string[]} platforms The accounts' platform slugs.
 * @return {string} The slug of the platform with the shortest limit; empty when none has a known limit.
 */
export function strictestPlatform( platforms ) {
	let best = '';
	platforms.forEach( ( slug ) => {
		const limit = platformFacts( slug ).text_limit;
		if ( limit && ( ! best || limit < platformFacts( best ).text_limit ) ) {
			best = slug;
		}
	} );
	return best;
}
