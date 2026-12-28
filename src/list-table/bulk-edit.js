/**
 * Bulk Edit warning about changed subpage URLs.
 */
import { speak } from '@wordpress/a11y';
import config from '../common/config';
import contract from '../common/contract.json';
import { bulkEditWarning } from '../common/copy';

const BOX = 'kiln-hierarchy-guard-bulk-edit';

/**
 * Returns the Hierarchy cells of the selected pages that move under the chosen
 * parent. A page chosen as its own parent is left out, because core doesn't
 * move it.
 *
 * @param {Document} doc    The list screen.
 * @param {string}   chosen ID of the chosen parent.
 * @return {HTMLElement[]} Cells.
 */
function movedPages( doc, chosen ) {
	return Array.from(
		doc.querySelectorAll(
			`#${ contract.CORE_LIST } input[name="${ contract.CORE_ROW_BOX }"]:checked`
		)
	)
		.filter( ( box ) => box.value !== chosen )
		.map( ( box ) =>
			doc.querySelector(
				`#${ contract.CORE_ROW_ID }${ box.value } .${ contract.CLASS_CELL }`
			)
		)
		.filter( ( cell ) => cell && cell.dataset.parent !== chosen );
}

/**
 * Checks whether a page gets a new public URL when it moves.
 *
 * @param {HTMLElement} cell The row's Hierarchy cell.
 * @return {boolean} False for the front page and for pages without a public URL.
 */
function getsNewUrl( cell ) {
	return (
		'1' === cell.dataset.urlsChange &&
		contract.FRONT_SELF !== cell.dataset.front
	);
}

/**
 * Counts the pages with subpages whose URLs change.
 *
 * @param {HTMLElement[]} moved Result of movedPages().
 * @return {number} Number of pages.
 */
function countParents( moved ) {
	return moved.filter(
		( cell ) =>
			Number( cell.dataset.children || 0 ) > 0 &&
			'1' !== cell.dataset.frontOnly &&
			( getsNewUrl( cell ) || '1' === cell.dataset.subpagesOnly )
	).length;
}

/**
 * Returns the Parent field and save bar of the Bulk Edit form, and whether the
 * form is open.
 *
 * @param {Document} doc The list screen.
 * @return {{parent: HTMLSelectElement, bar: Element, open: boolean}|null} Fields, or null when there are none.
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
 * Returns the warning element, and adds it to the save bar if it doesn't exist.
 *
 * @param {Document} doc The list screen.
 * @param {Element}  bar The save bar.
 * @return {HTMLElement} Warning element.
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
 * Hides the warning.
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
 * Checks whether to announce the warning to screen readers.
 *
 * @param {string}  say     When to announce it: `changed` for a new text, `opened` always, or `never`.
 * @param {boolean} changed Whether the text is new.
 * @param {boolean} open    Whether Bulk Edit is open.
 * @return {boolean} Whether to announce it.
 */
export function speaks( say, changed, open ) {
	return open && ( 'opened' === say || ( 'changed' === say && changed ) );
}

/**
 * Displays, updates or hides the warning for the current parent and selection.
 *
 * @param {Document} doc The list screen.
 * @param {string}   say When to announce the warning; see speaks().
 */
export function updateBulkWarning( doc = window.document, say = 'changed' ) {
	const fields = bulkForm( doc );
	if ( ! fields ) {
		return;
	}
	const { parent, bar, open } = fields;
	// -1 is "— No Change —".
	const moved = '-1' !== parent.value ? movedPages( doc, parent.value ) : [];
	const pages = countParents( moved );
	if ( ! pages ) {
		hideWarning( doc, parent );
		return;
	}
	const box = warningBox( doc, bar );
	const text = bulkEditWarning(
		pages,
		config,
		moved.some( ( cell ) => !! cell.dataset.front ),
		! moved.some( getsNewUrl )
	);
	const changed = box.hidden || box.firstChild.textContent !== text;
	box.firstChild.textContent = text;
	box.hidden = false;
	parent.setAttribute( 'aria-describedby', BOX );
	if ( speaks( say, changed, open ) ) {
		speak( text, 'polite' );
	}
}

/**
 * Updates the warning when the form or the selection changes, when Bulk Edit
 * opens, and when the page is displayed.
 *
 * @param {Window} win Browser window.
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
