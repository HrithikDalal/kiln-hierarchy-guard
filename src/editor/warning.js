/**
 * Warning before a save changes the URLs of subpages.
 */
import { saveWarning, subpageUrlsChange } from '../common/copy';

/**
 * Returns the warning to display before a save, or an empty string.
 *
 * @param {Object|null} data      Hierarchy from the REST route, or null while it loads.
 * @param {boolean}     urlEdited Whether the slug or parent differs from the saved one.
 * @return {string} Warning, or an empty string.
 */
export function warningOf( data, urlEdited ) {
	if ( ! data || ! data.urls_change || ! urlEdited ) {
		return '';
	}
	const { count, capped } = data.descendants;
	return subpageUrlsChange( count, capped, data.front )
		? saveWarning( count, capped, data.redirects.served, data.front )
		: '';
}
