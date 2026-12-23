/**
 * Entry point of the Tree view's script.
 */
import domReady from '@wordpress/dom-ready';
import bindTree from '.';

domReady( () => {
	bindTree();
} );
