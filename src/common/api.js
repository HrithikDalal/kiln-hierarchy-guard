/**
 * Requests to the plugin's REST routes.
 */
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import config from './config';
import contract from './contract.json';

const base = () => '/' + config.namespace;

/**
 * The route of one post's hierarchy.
 *
 * @param {number}  id      Post ID.
 * @param {number}  page    Page of children.
 * @param {number}  perPage Children per page; the route's own 10 when omitted.
 * @param {boolean} tree    Whether to read the subpages alone, for the Tree view, without the whole summary.
 * @return {string} Path.
 */
export function hierarchyPath( id, page = 1, perPage = 0, tree = false ) {
	return addQueryArgs( `${ base() }/posts/${ id }/hierarchy`, {
		children_page: page,
		...( perPage ? { children_per_page: perPage } : {} ),
		...( tree ? { tree: 1 } : {} ),
	} );
}

/**
 * The hierarchy of one post.
 *
 * @param {number}  id      Post ID.
 * @param {number}  page    Page of children.
 * @param {number}  perPage Children per page; the route's own 10 when omitted.
 * @param {boolean} tree    Whether to read the subpages alone, for the Tree view, without the whole summary.
 * @return {Promise<Object>} Hierarchy.
 */
export function fetchHierarchy( id, page = 1, perPage = 0, tree = false ) {
	return apiFetch( { path: hierarchyPath( id, page, perPage, tree ) } );
}

/**
 * One page of a change's pairs.
 *
 * @param {{change: string}} source  The change.
 * @param {number}           page    Page number.
 * @param {number}           perPage Pairs per page.
 * @return {Promise<Object>} Page of pairs.
 */
export function fetchPairs( source, page = 1, perPage = 20 ) {
	return apiFetch( {
		path: addQueryArgs( `${ base() }/changes/${ source.change }/pairs`, {
			page,
			per_page: perPage,
		} ),
	} );
}

/**
 * What trashing the given pages would do to their subpages. The IDs go in
 * the body of a POST: a whole screen of them is too long for a URL.
 *
 * @param {number[]} ids Page IDs, every selected page with subpages.
 * @return {Promise<Object>} Preview.
 */
export function trashPreview( ids ) {
	return apiFetch( {
		path: `${ base() }/trash-preview`,
		method: 'POST',
		data: { ids },
	} );
}

/**
 * Hides the redirects nudge for the current user (Notices::dismiss_nudge()).
 *
 * @param {string} nonce The nonce the nudge carries.
 * @return {Promise<Response>} The Ajax response.
 */
export function dismissNudge( nonce ) {
	return window.fetch( window.ajaxurl, {
		method: 'POST',
		credentials: 'same-origin',
		body: new window.URLSearchParams( {
			action: contract.ACTION_NUDGE,
			_ajax_nonce: nonce,
		} ),
	} );
}
