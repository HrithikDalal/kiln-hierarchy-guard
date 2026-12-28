/**
 * Statuses in which WordPress keeps an empty slug.
 */
const WITHOUT_SLUG = [ 'draft', 'pending', 'auto-draft' ];

/**
 * Checks whether a save gives a slug to a page that has none, which changes the
 * URLs of its subpages.
 *
 * @param {string} slug   Saved slug.
 * @param {string} status Status that the save sets.
 * @return {boolean} Whether the page gets a slug.
 */
export function getsSlug( slug, status ) {
	return '' === slug && !! status && ! WITHOUT_SLUG.includes( status );
}
