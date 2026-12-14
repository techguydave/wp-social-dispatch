/**
 * A platform's icon.
 *
 * The shapes ship with the plugin (assets/icons/platforms.json) and are never
 * loaded from another host. Each is the platform's own mark as one unaltered
 * shape in black, which every platform's brand rules allow on a light
 * background. Platforms without a mark of their own get a neutral shape.
 */

/**
 * Internal dependencies
 */
import paths from '../../icons/platforms.json';
import { platformFacts } from '../api';

/**
 * Shows the icon of a platform.
 *
 * @param {Object}  props            Component props.
 * @param {string}  props.platform   The platform slug.
 * @param {number}  props.size       Width and height in pixels.
 * @param {boolean} props.decorative Whether the platform is also named in text beside the icon, so a screen reader should skip it.
 * @return {Element} The icon.
 */
export function PlatformIcon( { platform, size = 20, decorative = false } ) {
	const label = decorative
		? { 'aria-hidden': true }
		: { role: 'img', 'aria-label': platformFacts( platform ).name };
	return (
		<svg
			className="socdis-icon"
			xmlns="http://www.w3.org/2000/svg"
			viewBox="0 0 24 24"
			width={ size }
			height={ size }
			fill="#000"
			focusable="false"
			{ ...label }
		>
			<path d={ paths[ platform ] || paths.generic } />
		</svg>
	);
}

/**
 * Shows an account by its platform's icon and its label.
 *
 * @param {Object} props          Component props.
 * @param {string} props.platform The platform slug.
 * @param {string} props.label    The account's label.
 * @return {Element} Icon and label.
 */
export function AccountName( { platform, label } ) {
	return (
		<span className="socdis-account-name">
			<PlatformIcon platform={ platform } size={ 16 } />
			<span>{ label }</span>
		</span>
	);
}
