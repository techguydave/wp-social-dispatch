/**
 * A dialog that asks before something that cannot be undone, or that needs a
 * word of explanation first.
 */

/**
 * WordPress dependencies
 */
import { Button, Modal } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Shows the dialog.
 *
 * @param {Object}     props               Component props.
 * @param {string}     props.title         The question, as the dialog's title.
 * @param {string}     props.confirmLabel  The label of the button that goes ahead.
 * @param {boolean}    props.isDestructive Whether going ahead removes something.
 * @param {boolean}    props.disabled      Whether the confirm button is off, for example while a required comment is empty.
 * @param {() => void} props.onConfirm     Called when the user goes ahead.
 * @param {() => void} props.onCancel      Called when the user backs out.
 * @param {Element}    props.children      What the dialog explains, and any fields it needs.
 * @return {Element} The dialog.
 */
export function Confirm( {
	title,
	confirmLabel,
	isDestructive = false,
	disabled = false,
	onConfirm,
	onCancel,
	children,
} ) {
	return (
		<Modal
			className="socdis-confirm"
			title={ title }
			onRequestClose={ onCancel }
			size="medium"
		>
			<div className="socdis-app">
				{ children }
				<div className="socdis-row socdis-confirm__buttons">
					<Button variant="tertiary" onClick={ onCancel }>
						{ __( 'Cancel', 'social-dispatch' ) }
					</Button>
					<Button
						variant="primary"
						isDestructive={ isDestructive }
						disabled={ disabled }
						onClick={ onConfirm }
					>
						{ confirmLabel }
					</Button>
				</div>
			</div>
		</Modal>
	);
}
