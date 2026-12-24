/**
 * Notices about changed URLs on the list screen.
 */
import contract from '../common/contract.json';
import { noticeActions } from '../common/change-notice';

/**
 * Creates a notice about changed URLs, like the one that
 * Notices::urls_notice() prints.
 *
 * @param {Document}                                                        doc    The document.
 * @param {{status: string, sentence: string, view: string, setup: string}} notice Notice.
 * @param {(() => void)|null}                                               onView Opens the change's redirects, or null when the change is unknown.
 * @return {HTMLElement} Notice element.
 */
export function urlsNotice( doc, notice, onView ) {
	const box = doc.createElement( 'div' );
	box.className = `notice notice-${ notice.status } is-dismissible ${ contract.CLASS_URLS }`;
	const text = doc.createElement( 'p' );
	text.textContent = notice.sentence;
	box.appendChild( text );
	noticeActions( notice, onView ).forEach( ( action ) =>
		text.append(
			...( action.onClick
				? viewButton( doc, action )
				: setupLink( doc, action ) )
		)
	);
	return box;
}

/**
 * Creates the "View redirects" button of a notice.
 *
 * @param {Document}                             doc    The document.
 * @param {{label: string, onClick: () => void}} action The action.
 * @return {Array<string|HTMLElement>} Nodes to add after the sentence.
 */
function viewButton( doc, action ) {
	const button = doc.createElement( 'button' );
	button.type = 'button';
	button.className = `button-link ${ contract.CLASS_VIEW_REDIRECTS }`;
	button.setAttribute( 'aria-haspopup', 'dialog' );
	button.textContent = action.label;
	button.addEventListener( 'click', action.onClick );
	return [ ' ', button ];
}

/**
 * Creates the "Set up redirects" link of a notice, with a dot before it.
 *
 * @param {Document}                     doc    The document.
 * @param {{label: string, url: string}} action The action.
 * @return {Array<string|HTMLElement>} Nodes to add after the sentence.
 */
function setupLink( doc, action ) {
	const divider = doc.createElement( 'span' );
	divider.className = contract.CLASS_DIVIDER;
	divider.setAttribute( 'aria-hidden', 'true' );
	divider.textContent = ' ·';
	const link = doc.createElement( 'a' );
	link.href = action.url;
	link.textContent = action.label;
	return [ divider, ' ', link ];
}

/**
 * Removes the "View redirects" button or CSV link from all notices about
 * changed URLs, with the dot after it.
 *
 * @param {Document} doc The document.
 */
export function retireUrlsNotices( doc ) {
	doc.querySelectorAll(
		`.${ contract.CLASS_URLS } .${ contract.CLASS_VIEW_REDIRECTS }`
	).forEach( ( link ) => {
		const divider = link.nextElementSibling;
		if ( divider?.classList.contains( contract.CLASS_DIVIDER ) ) {
			divider.remove();
		}
		link.remove();
	} );
}
