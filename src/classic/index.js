/**
 * The classic editor: a plain confirmation when the form is submitted with
 * a slug or parent other than the saved ones, on a page with subpages whose
 * URLs that changes.
 */
import domReady from '@wordpress/dom-ready';
import contract from '../common/contract.json';
import { classicConfirm } from '../common/copy';

/**
 * Whether the fields differ from the saved slug and parent the box prints.
 * The fields are read at the submit, not when the page loads, as a browser
 * may restore edited values into them on a reload. A field core doesn't
 * print can't change; a top-level page's Parent reads empty.
 *
 * @param {HTMLElement}            box    The box, with the saved slug and parent.
 * @param {HTMLInputElement|null}  slug   Core's Slug field.
 * @param {HTMLSelectElement|null} parent Core's Parent field.
 * @return {boolean} Whether a save changes the slug or parent.
 */
export function edited( box, slug, parent ) {
	return (
		( !! slug && slug.value !== box.dataset.slug ) ||
		( !! parent &&
			Number( parent.value || 0 ) !== Number( box.dataset.parent ) )
	);
}

domReady( () => {
	const box = window.document.querySelector( `.${ contract.CLASS_BOX }` );
	const $ = window.jQuery;
	if ( ! box || ! $ ) {
		return;
	}
	const count = Number( box.dataset.descendants || 0 );
	if ( ! count || '1' !== box.dataset.urlsChange ) {
		return;
	}

	const slug = window.document.getElementById( contract.CORE_SLUG_ID );
	const parent = window.document.getElementById( contract.CORE_PARENT_ID );

	// A jQuery handler, bound from a jQuery ready callback: core binds its
	// cancel of a save with an invalid date in its own, which jQuery runs
	// after DOM ready and before one queued from here, so that cancel runs
	// first and is seen. Core's save handler is re-bound on every click of a
	// submit button, so it still runs after this one and sees its cancel.
	$( () =>
		$( `#${ contract.CORE_EDIT_FORM }` ).on(
			'submit.kiln-hierarchy-guard',
			( event ) => {
				if ( event.isDefaultPrevented() ) {
					return;
				}
				// Preview Changes submits the form too, and saves nothing.
				if (
					contract.CORE_PREVIEW_VALUE ===
					$( `#${ contract.CORE_PREVIEW_FIELD }` ).val()
				) {
					return;
				}
				if ( ! edited( box, slug, parent ) ) {
					return;
				}
				// Whether the server serves the type's old URLs.
				const message = classicConfirm(
					count,
					'1' === box.dataset.capped,
					'1' === box.dataset.served
				);
				// eslint-disable-next-line no-alert
				if ( ! window.confirm( message ) ) {
					event.preventDefault();
				}
			}
		)
	);
} );
