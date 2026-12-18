/**
 * The Quick Edit warning when the slug or parent of a published page with
 * subpages changes, and, after a save of any page whose URL it changes, the
 * redirects of the change the save recorded. The modal that shows them is
 * the caller's.
 */
import { speak } from '@wordpress/a11y';
import { fetchHierarchy, fetchPairs } from '../common/api';
import { failureNotice, newChange } from '../common/change-notice';
import config from '../common/config';
import contract from '../common/contract.json';
import { speakAfterSave, warningText } from './quick-edit-words';
import { retireUrlsNotices, urlsNotice } from './urls-notices';

/**
 * What handles redirects for the list's type, used when the page's own
 * answer could not be loaded.
 *
 * @return {{served: boolean, provider: Object|null}} Redirects.
 */
function siteRedirects() {
	return {
		served: config.served,
		provider: config.provider,
	};
}

/**
 * A row's Quick Edit fields, watched for a save that changes the page's URL,
 * or null when a save changes none, as its Hierarchy cell says, or core's
 * form lacks the Slug field or the save bar. The server shows such a save's
 * notice only in place (Change_Listener), whether or not the page has
 * subpages; the warning before it waits for the subpages counted.
 *
 * @param {Document} doc    The list screen.
 * @param {number}   postId The row.
 * @return {{cell: HTMLElement, slug: HTMLInputElement, parent: HTMLSelectElement|null, bar: Element}|null} Fields.
 */
export function quickEditFields( doc, postId ) {
	const cell = doc.querySelector(
		`#${ contract.CORE_ROW_ID }${ postId } .${ contract.CLASS_CELL }`
	);
	const form = doc.getElementById(
		`${ contract.CORE_QUICK_EDIT_ROW }${ postId }`
	);
	if ( ! cell || ! form || '1' !== cell.dataset.urlsChange ) {
		return null;
	}
	const slug = form.querySelector(
		`input[name="${ contract.CORE_SLUG_FIELD }"]`
	);
	const bar = form.querySelector( `.${ contract.CORE_SAVE_BAR }` );
	if ( ! slug || ! bar ) {
		return null;
	}
	const parent = form.querySelector(
		`select[name="${ contract.CORE_PARENT_FIELD }"]`
	);
	return { cell, slug, parent, bar };
}

/**
 * The subpages the warning counts when the page's own count can't be
 * loaded: the row's Hierarchy cell holds its direct subpages, at most the
 * cap, which the server printed. The sentence counts subpages at every
 * level, so the direct count is given as a lower bound, "4+".
 *
 * @param {HTMLElement} cell The row's Hierarchy cell.
 * @return {{count: number, capped: boolean}} Subpages, at least this many.
 */
export function cellDescendants( cell ) {
	return {
		count: Number( cell.dataset.children || 0 ),
		capped: true,
	};
}

/**
 * Whether the warning shows: the slug or parent is edited and the page has
 * subpages, by the count loaded.
 *
 * @param {boolean}     edited      Whether the slug or parent differs from what it was when Quick Edit opened.
 * @param {Object|null} descendants The page's subpages, once known.
 * @return {boolean} Whether it shows.
 */
export function warningShown( edited, descendants ) {
	return edited && !! descendants && descendants.count > 0;
}

/**
 * The row a jQuery Ajax request saved through core's Quick Edit, if its
 * Quick Edit is watched, and whether the save changed its slug or parent;
 * null for any other request.
 *
 * @param {string|Object|undefined}                                                    data    The request's body.
 * @param {Map<number, {slug: string, parent: string, latest: string|null|undefined}>} watched Rows whose Quick Edit is open, with what they had.
 * @return {{id: number, changed: boolean, latest: string|null|undefined}|null} The row, and the page's latest change before the save.
 */
export function savedRow( data, watched ) {
	if ( 'string' !== typeof data ) {
		return null;
	}
	const params = new window.URLSearchParams( data );
	const id = Number( params.get( contract.CORE_POST_ID ) );
	const before = watched.get( id );
	if ( contract.CORE_QUICK_SAVE !== params.get( 'action' ) || ! before ) {
		return null;
	}
	const changed =
		params.get( contract.CORE_SLUG_FIELD ) !== before.slug ||
		( params.get( contract.CORE_PARENT_FIELD ) || '' ) !== before.parent;
	return { id, changed, latest: before.latest };
}

/**
 * Hooks into core's Quick Edit.
 *
 * @param {Window}                                      win  The window.
 * @param {(source: Object, redirects: Object) => void} view Opens a change's redirects.
 */
export default function bindQuickEdit( win, view ) {
	const doc = win.document;
	const inline = win.inlineEditPost;
	const $ = win.jQuery;
	if ( ! inline || ! inline[ contract.CORE_QUICK_EDIT ] || ! $ ) {
		return;
	}

	/**
	 * Rows whose Quick Edit is open, with what they had when it opened and
	 * the page's latest change before the save, once loaded.
	 *
	 * @type {Map<number, {slug: string, parent: string, latest: string|null|undefined}>}
	 */
	const watched = new Map();

	/**
	 * Prints and speaks a notice under the heading. The change it is about
	 * replaced the one any earlier URLs notice offers, so those lose their
	 * links. Core's notice script then adds a dismiss button: WordPress 6.6
	 * listens for the first event, 6.7 and later for both.
	 *
	 * @param {Object}      notice    The server's notice, or the failure notice.
	 * @param {Object|null} source    The change the button opens, or null.
	 * @param {Object}      redirects The page's redirects, for the modal.
	 * @param {number}      postId    The row Quick Edit saved.
	 */
	const printNotice = ( notice, source, redirects, postId ) => {
		const end = doc.querySelector( `.${ contract.CORE_HEADER_END }` );
		if ( ! end ) {
			return;
		}
		retireUrlsNotices( doc );
		end.parentNode.insertBefore(
			urlsNotice(
				doc,
				notice,
				source ? () => view( source, redirects ) : null
			),
			end.nextSibling
		);
		$( doc )
			.trigger( 'wp-updates-notice-added' )
			.trigger( 'wp-notice-added' );
		speakAfterSave( postId, notice.sentence );
	};

	/**
	 * Says the save changed URLs but their redirects could not be loaded.
	 *
	 * @param {number}      postId    The row Quick Edit saved.
	 * @param {Object|null} source    The change, or null when it is not known.
	 * @param {Object}      redirects The page's redirects, or the type's when the page's failed to load.
	 */
	const printFailure = ( postId, source, redirects = siteRedirects() ) =>
		printNotice( failureNotice(), source, redirects, postId );

	/**
	 * Prints and speaks the server's notice for the change a save recorded,
	 * which comes with the first page of its pairs.
	 *
	 * @param {number} postId    The row Quick Edit saved.
	 * @param {string} change    The change.
	 * @param {Object} redirects The page's redirects, from its hierarchy.
	 */
	const announce = ( postId, change, redirects ) => {
		const source = { change };
		fetchPairs( source, 1, 1 )
			.then( ( pairs ) => {
				if ( pairs.notice ) {
					printNotice( pairs.notice, source, redirects, postId );
				}
			} )
			.catch( () => printFailure( postId, source, redirects ) );
	};

	/**
	 * Adds the warning to a row's Quick Edit form.
	 *
	 * @param {number} postId Post being edited.
	 */
	const attach = ( postId ) => {
		const fields = quickEditFields( doc, postId );
		if ( ! fields ) {
			return;
		}
		const { cell, slug, parent, bar } = fields;
		const before = { slug: slug.value, parent: parent ? parent.value : '' };
		watched.set( postId, { ...before, latest: undefined } );

		const box = doc.createElement( 'div' );
		box.id = `kiln-hierarchy-guard-quick-edit-${ postId }`;
		box.className =
			'notice notice-warning notice-alt inline kiln-hierarchy-guard-quick-edit';
		box.hidden = true;
		box.appendChild( doc.createElement( 'p' ) );
		bar.insertBefore( box, bar.firstChild );

		let descendants = null;
		let requested = false;
		let spoken = false;
		const watchedFields = [ slug, parent ].filter( Boolean );

		const update = () => {
			const edited =
				slug.value !== before.slug ||
				( parent ? parent.value : '' ) !== before.parent;
			if ( edited && ! requested ) {
				// Ask for the count the first time it is needed, not on every open.
				requested = true;
				fetchHierarchy( postId )
					.then( ( data ) => {
						descendants = data.descendants;
						const row = watched.get( postId );
						if ( row ) {
							row.latest = data.latest_change || null;
						}
						update();
					} )
					.catch( () => {
						// The cell's count, which the server printed: the direct subpages, at most the cap.
						descendants = cellDescendants( cell );
						update();
					} );
			}
			const show = warningShown( edited, descendants );
			box.hidden = ! show;
			watchedFields.forEach( ( field ) =>
				show
					? field.setAttribute( 'aria-describedby', box.id )
					: field.removeAttribute( 'aria-describedby' )
			);
			if ( show ) {
				box.firstChild.textContent = warningText( descendants );
				if ( ! spoken ) {
					spoken = true;
					speak( box.firstChild.textContent, 'polite' );
				}
			}
		};
		slug.addEventListener( 'input', update );
		if ( parent ) {
			parent.addEventListener( 'change', update );
		}
	};

	const edit = inline[ contract.CORE_QUICK_EDIT ];
	inline[ contract.CORE_QUICK_EDIT ] = function ( id, ...rest ) {
		const result = edit.call( this, id, ...rest );
		const postId = Number(
			'object' === typeof id ? inline[ contract.CORE_GET_ID ]( id ) : id
		);
		if ( postId ) {
			attach( postId );
		}
		return result;
	};

	$( doc ).on( 'ajaxSuccess', ( event, xhr, settings ) => {
		const row = savedRow( settings.data, watched );
		if ( ! row ) {
			return;
		}
		watched.delete( row.id );
		if ( ! row.changed ) {
			return;
		}
		fetchHierarchy( row.id )
			.then( ( data ) => {
				const change = newChange( row.latest, data.latest_change );
				if ( change ) {
					announce( row.id, change, data.redirects );
				}
			} )
			.catch( () => printFailure( row.id, null ) );
	} );
}
