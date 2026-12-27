/**
 * Asks for confirmation in the classic editor before a save changes the URLs of
 * subpages.
 */
import domReady from '@wordpress/dom-ready';
import contract from '../common/contract.json';
import { classicConfirm, subpageUrlsChange } from '../common/copy';
import { getsSlug } from '../common/slug';

/**
 * Checks whether the slug or parent differs from the saved one.
 *
 * @param {HTMLElement}            box    Meta box with the saved slug and parent.
 * @param {HTMLInputElement|null}  slug   Slug field.
 * @param {HTMLSelectElement|null} parent Parent field.
 * @return {boolean} Whether the slug or parent was changed.
 */
export function edited( box, slug, parent ) {
	return (
		( !! slug && slug.value !== box.dataset.slug ) ||
		( !! parent &&
			Number( parent.value || 0 ) !== Number( box.dataset.parent ) )
	);
}

/**
 * Checks whether the Publish button was used for a page without a slug, which
 * then gets one.
 *
 * @param {HTMLElement} box   Meta box with the saved slug.
 * @param {Object}      event jQuery submit event.
 * @return {boolean} Whether the page gets a slug.
 */
export function publishesWithoutSlug( box, event ) {
	const button = event.originalEvent?.submitter;
	return (
		contract.CORE_PUBLISH_ID === button?.id &&
		getsSlug( box.dataset.slug, 'publish' )
	);
}

domReady( () => {
	const box = window.document.querySelector( `.${ contract.CLASS_BOX }` );
	const $ = window.jQuery;
	if ( ! box || ! $ ) {
		return;
	}
	const count = Number( box.dataset.descendants || 0 );
	const capped = '1' === box.dataset.capped;
	const front = box.dataset.front;
	const subpagesOnly = '1' === box.dataset.subpagesOnly;
	if (
		( '1' !== box.dataset.urlsChange && ! subpagesOnly ) ||
		! subpageUrlsChange( count, capped, front )
	) {
		return;
	}

	const slug = window.document.getElementById( contract.CORE_SLUG_ID );
	const parent = window.document.getElementById( contract.CORE_PARENT_ID );

	// Bind inside a jQuery ready callback so this handler runs after core's
	// date validation, which may cancel the submit.
	$( () =>
		$( `#${ contract.CORE_EDIT_FORM }` ).on(
			'submit.kiln-hierarchy-guard',
			( event ) => {
				if ( event.isDefaultPrevented() ) {
					return;
				}
				// Preview Changes also submits the form.
				if (
					contract.CORE_PREVIEW_VALUE ===
					$( `#${ contract.CORE_PREVIEW_FIELD }` ).val()
				) {
					return;
				}
				if (
					! edited( box, slug, parent ) &&
					! publishesWithoutSlug( box, event )
				) {
					return;
				}
				const message = classicConfirm(
					count,
					capped,
					{
						served: '1' === box.dataset.served,
						recorded: '0' !== box.dataset.recorded,
					},
					front,
					subpagesOnly
				);
				// eslint-disable-next-line no-alert
				if ( ! window.confirm( message ) ) {
					event.preventDefault();
				}
			}
		)
	);
} );
