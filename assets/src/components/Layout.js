/**
 * Two ways to lay things out, both drawn with WordPress's own `Flex`: one
 * under the other, or side by side.
 *
 * `Flex` is the stable component behind WordPress's stacks. Its defaults suit
 * a toolbar (spread out, as tall as its parent), so these set the ones a form
 * needs once, in one place.
 *
 * @since 2.2.0
 */

/**
 * WordPress dependencies
 */
import { Flex } from '@wordpress/components';

/**
 * Puts its children one under the other, with even space between them.
 *
 * @param {Object}  props           Component props.
 * @param {number}  props.gap       The space between the children, in steps of 4 pixels.
 * @param {string}  props.className Class names for the element.
 * @param {Element} props.children  What to stack.
 * @return {Element} The stack.
 */
export function Stack( { gap = 4, className = '', children } ) {
	return (
		<Flex
			className={ className }
			direction="column"
			justify="flex-start"
			expanded={ false }
			gap={ gap }
		>
			{ children }
		</Flex>
	);
}

/**
 * Puts its children side by side, wrapping where there is no room.
 *
 * @param {Object}  props           Component props.
 * @param {number}  props.gap       The space between the children, in steps of 4 pixels.
 * @param {string}  props.align     How the children line up across the row, as CSS `align-items` takes it.
 * @param {string}  props.className Class names for the element.
 * @param {Element} props.children  What to line up.
 * @return {Element} The row.
 */
export function Row( { gap = 2, align = 'center', className = '', children } ) {
	return (
		<Flex
			className={ className }
			align={ align }
			justify="flex-start"
			expanded={ false }
			gap={ gap }
			wrap
		>
			{ children }
		</Flex>
	);
}
