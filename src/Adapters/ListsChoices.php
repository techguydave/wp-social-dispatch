<?php
/**
 * Contract of a connect form whose field can be picked from a list.
 *
 * @package SocialDispatch
 * @since   2.4.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters;

/**
 * What an AuthStrategy adds when one of its fields can be chosen from what the platform knows (Discord's channel).
 *
 * The field says so in `fields()` with `choices`: the fields the list needs
 * (such as a token) and the button that asks for it. The list is read with
 * what was typed, never stored, and the field can still be typed by hand.
 *
 * @since 2.4.0
 */
interface ListsChoices {

	/**
	 * Lists what a field may be set to, using what was typed in the others.
	 *
	 * @since 2.4.0
	 *
	 * @param string         $field   The field's name, as `fields()` gives it.
	 * @param ConnectRequest $request What was typed.
	 * @return array{choices: list<array{value: string, label: string, group: string}>, more: bool} The choices, each with the label to show and the heading it goes under; `more` when some were left out to keep the list short.
	 *
	 * @throws ConnectException With a message for the user, when the list cannot be read.
	 */
	public function choices( string $field, ConnectRequest $request ): array;
}
