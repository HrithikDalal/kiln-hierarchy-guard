/**
 * Warning before a save changes the URLs of subpages.
 */
import { saveWarning, subpageUrlsChange } from '../common/copy';

/**
 * Returns the warning to display before a save, or an empty string.
 *
 * @param {Object|null} data      Hierarchy from the REST route, or null while it loads.
 * @param {boolean}     urlEdited Whether the save changes the slug or parent.
 * @return {string} Warning, or an empty string.
 */
export function warningOf( data, urlEdited ) {
	if ( ! data || ! urlEdited ) {
		return '';
	}
	if ( ! data.urls_change && ! data.subpages_only ) {
		return '';
	}
	const { count, capped } = data.descendants;
	return subpageUrlsChange( count, capped, data.front, data.subpages_only )
		? saveWarning(
				count,
				capped,
				data.redirects,
				data.front,
				data.subpages_only
			)
		: '';
}
