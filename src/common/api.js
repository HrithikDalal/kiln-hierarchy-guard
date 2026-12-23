/**
 * Requests to the plugin's REST API.
 */
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import config from './config';
import contract from './contract.json';

const base = () => '/' + config.namespace;

/**
 * Returns the REST path of a post's hierarchy.
 *
 * @param {number}  id      Post ID.
 * @param {number}  page    Page of subpages.
 * @param {number}  perPage Subpages per page. Defaults to the route's default.
 * @param {boolean} tree    Whether to request only the subpages, for the Tree view.
 * @return {string} REST path.
 */
export function hierarchyPath( id, page = 1, perPage = 0, tree = false ) {
	return addQueryArgs( `${ base() }/posts/${ id }/hierarchy`, {
		children_page: page,
		...( perPage ? { children_per_page: perPage } : {} ),
		...( tree ? { tree: 1 } : {} ),
	} );
}

/**
 * Loads the hierarchy of a post.
 *
 * @param {number}  id      Post ID.
 * @param {number}  page    Page of subpages.
 * @param {number}  perPage Subpages per page. Defaults to the route's default.
 * @param {boolean} tree    Whether to request only the subpages, for the Tree view.
 * @return {Promise<Object>} Hierarchy.
 */
export function fetchHierarchy( id, page = 1, perPage = 0, tree = false ) {
	return apiFetch( { path: hierarchyPath( id, page, perPage, tree ) } );
}

/**
 * Loads one page of a change's redirects.
 *
 * @param {{change: string}} source  Object with the change ID.
 * @param {number}           page    Page number.
 * @param {number}           perPage Redirects per page.
 * @return {Promise<Object>} Redirects.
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
 * Loads what trashing the given pages would do to their subpages. Uses POST
 * because the list of IDs can be too long for a URL.
 *
 * @param {number[]} ids      IDs of the pages with subpages.
 * @param {number[]} selected IDs of all pages that are trashed together. They aren't counted as subpages.
 * @return {Promise<Object>} Preview.
 */
export function trashPreview( ids, selected ) {
	return apiFetch( {
		path: `${ base() }/trash-preview`,
		method: 'POST',
		data: { ids, selected },
	} );
}

/**
 * Dismisses the setup notice for the current user.
 *
 * @param {string} nonce Nonce from the notice.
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
