/**
 * Decides when to load the hierarchy and when to display a notice after a save.
 */

/**
 * Checks whether the hierarchy is needed: the panel is open, or the slug or
 * parent was edited.
 *
 * @param {boolean} supported Whether the post type is supported.
 * @param {Object}  edited    Editor data from useEditedPost().
 * @return {boolean} Whether to load the hierarchy.
 */
export function needsHierarchy( supported, edited ) {
	return (
		supported && !! edited.postId && ( edited.opened || edited.urlEdited )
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
