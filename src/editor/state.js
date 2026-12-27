/**
 * Decides when to load the hierarchy and when to display a notice after a save.
 */
import { getsSlug } from '../common/slug';

/**
 * Checks whether the hierarchy is needed: the page has subpages, the panel is
 * open, or the slug or parent was edited.
 *
 * @param {boolean} supported   Whether the post type is supported.
 * @param {Object}  edited      Editor data from useEditedPost().
 * @param {boolean} hasSubpages Whether the page had subpages when the editor was opened.
 * @return {boolean} Whether to load the hierarchy.
 */
export function needsHierarchy( supported, edited, hasSubpages = false ) {
	return (
		supported &&
		!! edited.postId &&
		( hasSubpages || edited.opened || edited.urlEdited )
	);
}

/**
 * Tracks whether a save includes an edited slug or parent. Autosaves are
 * ignored.
 *
 * @param {boolean} marked Whether such a save is running.
 * @param {Object}  editor Editor data from useEditedPost().
 * @return {{marked: boolean, announce: boolean}} The new value of `marked`, and whether to announce the change.
 */
export function saveStep( marked, editor ) {
	if ( editor.saving && ! editor.autosaving ) {
		return { marked: marked || editor.urlEdited, announce: false };
	}
	if ( editor.saving || ! marked ) {
		return { marked, announce: false };
	}
	return { marked: false, announce: editor.saved };
}

/**
 * Checks whether the draft in the editor gets its first slug, because the
 * publish panel is open or another status is selected.
 *
 * @param {Object} editor Selectors of the editor store.
 * @return {boolean} Whether it gets a slug.
 */
export function publishesWithoutSlug( editor ) {
	return (
		[ 'draft', 'pending' ].includes(
			editor.getCurrentPostAttribute( 'status' )
		) &&
		getsSlug(
			editor.getCurrentPostAttribute( 'slug' ),
			editor.isPublishSidebarOpened?.()
				? 'publish'
				: editor.getEditedPostAttribute( 'status' )
		)
	);
}
