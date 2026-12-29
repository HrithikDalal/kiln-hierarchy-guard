/**
 * Replaces the content of a warning with a paragraph, unless it already has the
 * text.
 *
 * @param {HTMLElement} box  Warning element.
 * @param {string}      text Text to display.
 */
export default function showText( box, text ) {
	if ( box.textContent === text ) {
		return;
	}
	const paragraph = box.ownerDocument.createElement( 'p' );
	paragraph.textContent = text;
	box.replaceChildren( paragraph );
}
