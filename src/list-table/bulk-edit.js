/**
 * The Bulk Edit warning: a new parent for selected pages that have subpages
 * changes the URLs of those subpages too.
 */
import { speak } from '@wordpress/a11y';
import config from '../common/config';
import contract from '../common/contract.json';
import { bulkEditWarning } from '../common/copy';

const BOX = 'kiln-hierarchy-guard-bulk-edit';

/**
 * How many selected rows are pages with subpages whose URLs a move changes
 * (their cell's data-urls-change) that the chosen
 * parent moves, from their Hierarchy cells, which hold each row's current
 * parent. Core skips a page chosen as its own
 * parent, so it isn't counted. A page chosen under one of its own subpages
 * is skipped by core too, but the screen doesn't hold the subtree to tell.
 *
 * @param {Document} doc    The list screen.
 * @param {string}   chosen The parent chosen in the form.
 * @return {number} Count.
 */
function parentsSelected( doc, chosen ) {
	let count = 0;
	doc.querySelectorAll(
		`#${ contract.CORE_LIST } input[name="${ contract.CORE_ROW_BOX }"]:checked`
	).forEach( ( box ) => {
		const cell = doc.querySelector(
			`#${ contract.CORE_ROW_ID }${ box.value } .${ contract.CLASS_CELL }`
		);
		if (
			cell &&
			Number( cell.dataset.children || 0 ) > 0 &&
			'1' === cell.dataset.urlsChange &&
			box.value !== chosen &&
			cell.dataset.parent !== chosen
		) {
			count++;
		}
	} );
	return count;
}

/**
 * The Bulk Edit form's Parent field and save bar, and whether the form is
 * open: core's setBulk() marks the form it opens, and its revert() unmarks
 * it. Null without the fields.
 *
 * @param {Document} doc The list screen.
 * @return {{parent: HTMLSelectElement, bar: Element, open: boolean}|null} Fields.
 */
function bulkForm( doc ) {
	const form = doc.getElementById( contract.CORE_BULK_EDIT );
	const parent =
		form &&
		form.querySelector( `select[name="${ contract.CORE_PARENT_FIELD }"]` );
	const bar = form && form.querySelector( `.${ contract.CORE_SAVE_BAR }` );
	return parent && bar
		? {
				parent,
				bar,
				open: form.classList.contains( contract.CORE_OPEN_EDITOR ),
			}
		: null;
}

/**
 * The warning's box above the save bar's buttons, made hidden the first
 * time it is needed.
 *
 * @param {Document} doc The list screen.
 * @param {Element}  bar The save bar.
 * @return {HTMLElement} Box.
 */
function warningBox( doc, bar ) {
	let box = doc.getElementById( BOX );
	if ( ! box ) {
		box = doc.createElement( 'div' );
		box.id = BOX;
		box.className = `notice notice-warning notice-alt inline ${ BOX }`;
		box.hidden = true;
		box.appendChild( doc.createElement( 'p' ) );
		bar.insertBefore( box, bar.firstChild );
	}
	return box;
}

/**
 * Hides the warning, if it was ever shown, and unlinks the Parent field
 * from it.
 *
 * @param {Document}          doc    The list screen.
 * @param {HTMLSelectElement} parent The Parent field.
 */
function hideWarning( doc, parent ) {
	const box = doc.getElementById( BOX );
	if ( box ) {
		box.hidden = true;
		parent.removeAttribute( 'aria-describedby' );
	}
}

/**
 * Whether a sync says the warning it shows. Only an open form's warning is
 * said: on a change, when its sentence is new; when Bulk Edit opens,
 * always; when the page loads or is shown again, never.
 *
 * @param {string}  say     When: changed, opened or never.
 * @param {boolean} changed Whether the sentence is new on the screen.
 * @param {boolean} open    Whether Bulk Edit is open.
 * @return {boolean} Whether to speak.
 */
export function speaks( say, changed, open ) {
	return open && ( 'opened' === say || ( 'changed' === say && changed ) );
}

/**
 * Shows, updates or hides the warning above the Bulk Edit form's Update
 * button, as the Parent field and the selection stand: the form's one
 * sync, run on a change, when Bulk Edit opens, and when the page loads or
 * is shown again.
 *
 * @param {Document} doc The list screen.
 * @param {string}   say When the warning is said: changed, opened or never (speaks()).
 */
export function updateBulkWarning( doc = window.document, say = 'changed' ) {
	const fields = bulkForm( doc );
	if ( ! fields ) {
		return;
	}
	const { parent, bar, open } = fields;
	// "— No Change —" moves no page.
	const pages =
		'-1' !== parent.value ? parentsSelected( doc, parent.value ) : 0;
	if ( ! pages ) {
		hideWarning( doc, parent );
		return;
	}
	const box = warningBox( doc, bar );
	const text = bulkEditWarning( pages, config.served );
	const changed = box.hidden || box.firstChild.textContent !== text;
	box.firstChild.textContent = text;
	box.hidden = false;
	parent.setAttribute( 'aria-describedby', BOX );
	if ( speaks( say, changed, open ) ) {
		speak( text, 'polite' );
	}
}

/**
 * Keeps the warning in step with the Bulk Edit form: its Parent field and
 * the selection it edits change, core's × button takes a page out (core's
 * own handler on the button has already run when the click reaches the
 * document), core's setBulk() opens the form, which keeps its Parent and
 * the ticks the browser restored, and the page loads or is shown again.
 *
 * @param {Window} win The window.
 */
export default function bindBulkEdit( win = window ) {
	const doc = win.document;
	doc.addEventListener( 'change', ( event ) => {
		if (
			event.target.matches(
				`#${ contract.CORE_BULK_EDIT } select[name="${ contract.CORE_PARENT_FIELD }"], #${ contract.CORE_LIST } input[name="${ contract.CORE_ROW_BOX }"], .${ contract.CORE_CHECK_COLUMN } input[id^="${ contract.CORE_SELECT_ALL }"]`
			)
		) {
			updateBulkWarning( doc );
		}
	} );
	doc.addEventListener( 'click', ( event ) => {
		if ( event.target.closest( `.${ contract.CORE_BULK_REMOVE }` ) ) {
			updateBulkWarning( doc );
		}
	} );
	const inline = win.inlineEditPost;
	if ( inline && inline[ contract.CORE_SET_BULK ] ) {
		const setBulk = inline[ contract.CORE_SET_BULK ];
		inline[ contract.CORE_SET_BULK ] = function ( ...args ) {
			const result = setBulk.apply( this, args );
			updateBulkWarning( doc, 'opened' );
			return result;
		};
	}
	win.addEventListener( 'pageshow', () => updateBulkWarning( doc, 'never' ) );
	updateBulkWarning( doc, 'never' );
}
