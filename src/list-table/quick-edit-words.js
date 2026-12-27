/**
 * Quick Edit warning, and the announcement after a save.
 */
import { speak } from '@wordpress/a11y';
import { __ } from '@wordpress/i18n';
import config from '../common/config';
import contract from '../common/contract.json';
import { saveWarning } from '../common/copy';

/**
 * Returns the warning for a Quick Edit save that changes the URLs of subpages.
 *
 * @param {{count: number, capped: boolean}} descendants  Number of subpages at all levels.
 * @param {string|undefined}                 front        Whether the page is the front page or above it; see saveWarning().
 * @param {boolean}                          subpagesOnly Whether only the URLs of its published subpages change.
 * @return {string} Warning.
 */
export function warningText( descendants, front, subpagesOnly = false ) {
	return saveWarning(
		descendants.count,
		descendants.capped,
		config,
		front,
		subpagesOnly
	);
}

/**
 * Announces a sentence after a Quick Edit save. Core announces "Changes saved."
 * once the row has faded in, which would replace an earlier announcement, so
 * the sentence is announced together with that text.
 *
 * @param {number} postId   ID of the saved post.
 * @param {string} sentence Sentence to announce.
 */
export function speakAfterSave( postId, sentence ) {
	const row = window.jQuery( `#${ contract.CORE_ROW_ID }${ postId }` );
	if ( row.length && row.is( ':animated' ) ) {
		row.promise().done( () =>
			speak(
				`${ __( 'Changes saved.', 'kiln-hierarchy-guard' ) } ${ sentence }`,
				'polite'
			)
		);
	} else {
		speak( sentence, 'polite' );
	}
}
