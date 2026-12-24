/**
 * Listeners for followed links and submitted forms.
 */

/**
 * Calls the handler when a link may be opened by a click or middle-click,
 * unless another handler has canceled the event.
 *
 * @param {Document}               doc     The document.
 * @param {(event: Event) => void} handler Receives the event.
 */
export function onFollow( doc, handler ) {
	doc.addEventListener( 'click', ( event ) => {
		if ( ! event.defaultPrevented ) {
			handler( event );
		}
	} );
	doc.addEventListener( 'auxclick', ( event ) => {
		if ( 1 === event.button && ! event.defaultPrevented ) {
			handler( event );
		}
	} );
}

/**
 * Calls the handler when a form is submitted, unless another handler has
 * canceled the event.
 *
 * @param {EventTarget}            target  Form or document.
 * @param {(event: Event) => void} handler Receives the event.
 */
export function onSubmit( target, handler ) {
	target.addEventListener( 'submit', ( event ) => {
		if ( ! event.defaultPrevented ) {
			handler( event );
		}
	} );
}
