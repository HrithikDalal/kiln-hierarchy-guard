/**
 * Warning before a save changes the URLs of subpages.
 */
import { saveWarning } from '../common/copy';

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
	if ( ! data.descendants.count ) {
		return '';
	}
	return saveWarning(
		data.descendants.count,
		data.descendants.capped,
		data.redirects.served,
		data.front
	);
}
