/**
 * Dismisses Social Dispatch's admin notices without loading the page again.
 *
 * The notices are plain forms that work without JavaScript
 * (SocialDispatch\Admin\Notices). With it, the same form is sent in the
 * background and the notice is removed from the page; if that fails, the form
 * is submitted the ordinary way.
 */
( function () {
	'use strict';

	const settings = window.socdisNotices;
	if ( ! settings || ! settings.ajaxUrl ) {
		return;
	}

	document.addEventListener( 'submit', function ( event ) {
		const form = event.target;
		const notice =
			form instanceof window.HTMLFormElement
				? form.closest( '.socdis-notice' )
				: null;
		if ( ! notice || form.dataset.socdisPlain ) {
			return;
		}
		event.preventDefault();

		const data = new window.FormData( form );
		// "Dismiss all" is a second submit button that sends an empty notice ID.
		const all =
			!! event.submitter &&
			event.submitter.name === 'notice' &&
			event.submitter.value === '';
		if ( all ) {
			data.set( 'notice', '' );
		}

		/**
		 * Falls back to the form's own submit, which reloads the page.
		 *
		 * @return {void}
		 */
		const plain = function () {
			form.dataset.socdisPlain = '1';
			if ( all ) {
				form.elements.notice.value = '';
			}
			form.submit();
		};

		window
			.fetch( settings.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				body: data,
			} )
			.then( function ( response ) {
				return response.ok ? response.json() : null;
			} )
			.then( function ( answer ) {
				if ( ! answer || ! answer.success ) {
					plain();
					return;
				}
				const gone = all
					? document.querySelectorAll( '.socdis-notice' )
					: [ notice ];
				gone.forEach( function ( element ) {
					element.remove();
				} );
				// The count on "Dismiss all" is now out of date, and with one notice left the button has no use.
				document
					.querySelectorAll( '.socdis-notice__all' )
					.forEach( function ( element ) {
						element.remove();
					} );
			} )
			.catch( plain );
	} );
} )();
