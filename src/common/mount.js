/**
 * Renders components outside the page's own markup.
 */
import { createRoot } from '@wordpress/element';

/**
 * Renders a component at the end of the page until close() is called.
 *
 * @param {(close: () => void) => Element} render Receives close() and returns the element.
 * @return {() => void} Removes the component.
 */
export function open( render ) {
	const node = document.createElement( 'div' );
	document.body.appendChild( node );
	const root = createRoot( node );
	const close = () => {
		root.unmount();
		node.remove();
	};
	root.render( render( close ) );
	return close;
}
