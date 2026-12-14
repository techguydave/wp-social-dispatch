/**
 * Calls to the plugin's REST API (docs/ARCHITECTURE.md, section 9).
 *
 * Every call goes through `@wordpress/api-fetch`, which sends the REST nonce
 * with the user's login cookie. The server decides what the user may see and
 * do; nothing here is a permission check.
 */

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';

/**
 * Returns the data the server printed for the screens: the REST namespace and
 * what kind of user this is.
 *
 * @return {Object} The boot data, or defaults when the page did not print any.
 */
export function boot() {
	return {
		restNamespace: 'social-dispatch/v1',
		manageSettings: false,
		mockEnabled: false,
		adminUrl: '',
		version: '',
		...( window.socdisBoot || {} ),
	};
}

/**
 * Sends a GET request to the plugin's API.
 *
 * @param {string} path  Path below the namespace, such as "/queue".
 * @param {Object} query Query parameters; empty values are left out.
 * @return {Promise<Object>} The decoded response.
 */
export function get( path, query = {} ) {
	const clean = Object.fromEntries(
		Object.entries( query ).filter(
			( [ , value ] ) =>
				value !== '' && value !== null && value !== undefined
		)
	);
	return apiFetch( {
		path: addQueryArgs( `/${ boot().restNamespace }${ path }`, clean ),
	} );
}

/**
 * Sends a request with a JSON body to the plugin's API.
 *
 * @param {string} path   Path below the namespace.
 * @param {Object} data   The body.
 * @param {string} method HTTP method.
 * @return {Promise<Object>} The decoded response.
 */
export function send( path, data = {}, method = 'POST' ) {
	return apiFetch( {
		path: `/${ boot().restNamespace }${ path }`,
		method,
		data,
	} );
}

/**
 * Turns a failed request into a sentence for a notice.
 *
 * The server's messages are already translated and safe to show as text.
 *
 * @param {unknown} error    What `apiFetch` rejected with.
 * @param {string}  fallback Message to use when the error carries none.
 * @return {string} The message.
 */
export function errorMessage( error, fallback ) {
	return error && typeof error.message === 'string' && error.message
		? error.message
		: fallback;
}
