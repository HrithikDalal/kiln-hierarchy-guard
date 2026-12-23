/**
 * Tree view of the list screen.
 */
import { fetchHierarchy } from '../common/api';
import config from '../common/config';
import contract from '../common/contract.json';
import { createTree } from './tree';

/**
 * Loads one page of a page's subpages.
 *
 * @param {number} id   Post ID.
 * @param {number} page Page number.
 * @return {Promise<Object>} Subpages.
 */
const fetchChildren = ( id, page ) =>
	fetchHierarchy( id, page, contract.TREE_PER_PAGE, true );

/**
 * Sets up the Tree view if the screen displays it.
 *
 * @param {Document}                                      doc     The document.
 * @param {(id: number, page: number) => Promise<Object>} loadKin Loads one page of a page's subpages.
 * @return {Object|null} Functions of the tree, or null when there is none.
 */
export default function bindTree(
	doc = window.document,
	loadKin = fetchChildren
) {
	// In search results, move "Back to the tree" next to the heading.
	const back = doc.querySelector( `.${ contract.CLASS_BACK }` );
	const subtitle = doc.querySelector(
		`.${ contract.CORE_WRAP } .${ contract.CORE_SUBTITLE }`
	);
	if ( back && subtitle ) {
		const separator = doc.createElement( 'span' );
		separator.setAttribute( 'aria-hidden', 'true' );
		separator.textContent = ' · ';
		subtitle.append( separator, ...back.childNodes );
		back.remove();
	}

	const data = doc.querySelector( `.${ contract.CLASS_TREE }` );
	const body = doc.getElementById( contract.CORE_LIST );
	if ( ! data || ! body ) {
		return null;
	}
	const tree = createTree( {
		body,
		data,
		cap: config.cap,
		fetchChildren: loadKin,
	} );
	if ( ! tree ) {
		return null;
	}

	const collapse = doc.querySelector( `a.${ contract.CLASS_COLLAPSE }` );
	if ( collapse ) {
		const button = doc.createElement( 'button' );
		button.type = 'button';
		button.className = `button-link ${ contract.CLASS_COLLAPSE }`;
		button.textContent = collapse.textContent;
		button.addEventListener( 'click', () => tree.collapseAll() );
		collapse.replaceWith( button );
	}
	return tree;
}
