/**
 * Quick Edit warning about changed subpage URLs, and the notice about changed
 * URLs after a save.
 */
import { speak } from '@wordpress/a11y';
import { fetchHierarchy, fetchPairs } from '../common/api';
import { failureNotice, newChange } from '../common/change-notice';
import config from '../common/config';
import contract from '../common/contract.json';
import { subpageUrlsChange } from '../common/copy';
import { getsSlug } from '../common/slug';
import { speakAfterSave, warningText } from './quick-edit-words';
import { retireUrlsNotices, urlsNotice } from './urls-notices';
import showText from './warning-box';

/**
 * Returns the redirect settings of the list's post type.
 *
 * @return {{served: boolean, provider: Object|null}} Whether old URLs are redirected, and the detected redirect plugin.
 */
function siteRedirects() {
	return {
		served: config.served,
		provider: config.provider,
	};
}

/**
 * Returns the Quick Edit fields of a row, or null when a save doesn't change
 * URLs or a field is missing.
 *
 * @param {Document} doc    The list screen.
 * @param {number}   postId Post ID of the row.
 * @return {{cell: HTMLElement, slug: HTMLInputElement, parent: HTMLSelectElement|null, bar: Element}|null} Fields.
 */
export function quickEditFields( doc, postId ) {
	const cell = doc.querySelector(
		`#${ contract.CORE_ROW_ID }${ postId } .${ contract.CLASS_CELL }`
	);
	const form = doc.getElementById(
		`${ contract.CORE_QUICK_EDIT_ROW }${ postId }`
	);
	if (
		! cell ||
		! form ||
		! [ cell.dataset.urlsChange, cell.dataset.subpagesOnly ].includes( '1' )
	) {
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
 * Returns the number of subpages from the row's Hierarchy cell, used when the
 * page's hierarchy can't be loaded. The cell has only the direct subpages, so
 * the number counts as capped.
 *
 * @param {HTMLElement} cell The row's Hierarchy cell.
 * @return {{count: number, capped: boolean}} Number of subpages.
 */
export function cellDescendants( cell ) {
	return {
		count: Number( cell.dataset.children || 0 ),
		capped: true,
	};
}

/**
 * Checks whether to display the warning.
 *
 * @param {boolean}          edited       Whether the slug or parent was changed.
 * @param {Object|null}      descendants  Number of subpages, or null while it loads.
 * @param {string|undefined} front        Whether the page is the front page or above it; see saveWarning().
 * @param {boolean}          subpagesOnly Whether only the URLs of its published subpages change.
 * @return {boolean} Whether to display the warning.
 */
export function warningShown( edited, descendants, front, subpagesOnly ) {
	return (
		edited &&
		!! descendants &&
		subpageUrlsChange(
			descendants.count,
			descendants.capped,
			front,
			subpagesOnly
		)
	);
}

/**
 * Returns the row that an Ajax request saved through Quick Edit, or null for
 * other requests.
 *
 * @param {string|Object|undefined}                                                    data    Body of the request.
 * @param {Map<number, {slug: string, parent: string, latest: string|null|undefined}>} watched Rows with an open Quick Edit form, and their values from before the save.
 * @return {{id: number, changed: boolean, latest: string|null|undefined}|null} Post ID, whether the save changed the slug or parent, and the ID of the latest change before it.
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
	const status = params.has( contract.CORE_PRIVATE_FIELD )
		? 'private'
		: params.get( contract.CORE_STATUS_FIELD );
	const changed =
		params.get( contract.CORE_SLUG_FIELD ) !== before.slug ||
		( params.get( contract.CORE_PARENT_FIELD ) || '' ) !== before.parent ||
		getsSlug( before.slug, status );
	return { id, changed, latest: before.latest };
}

/**
 * Adds the warning and the notice to core's Quick Edit.
 *
 * @param {Window}                                      win  Browser window.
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
	 * Rows with an open Quick Edit form: their slug and parent from when it
	 * opened, and the ID of the latest change.
	 *
	 * @type {Map<number, {slug: string, parent: string, latest: string|null|undefined}>}
	 */
	const watched = new Map();

	/** Latest notice of each saved row, keyed by post ID. */
	const printed = new Map();

	/**
	 * Adds a notice to the title cell of a row, or below the heading when the row
	 * has none. In WordPress 6.6, only the first event adds the dismiss button.
	 *
	 * @param {HTMLElement} box    Notice element.
	 * @param {number}      postId Post ID of the row.
	 */
	const place = ( box, postId ) => {
		const cell = doc.querySelector(
			`#${ contract.CORE_ROW_ID }${ postId } .${ contract.CORE_TITLE_COLUMN }`
		);
		if ( cell ) {
			cell.append( box );
		} else {
			doc.querySelector( `.${ contract.CORE_HEADER_END }` )?.after( box );
		}
		$( doc )
			.trigger( 'wp-updates-notice-added' )
			.trigger( 'wp-notice-added' );
	};

	/**
	 * Moves a notice that core removed with its row to the new row, with a new
	 * dismiss button. A dismissed notice has no parent and stays removed.
	 *
	 * @param {number} postId ID of the saved post.
	 */
	const keepNotice = ( postId ) => {
		const box = printed.get( postId );
		if ( box?.parentNode && ! box.isConnected ) {
			box.querySelector( '.notice-dismiss' )?.remove();
			place( box, postId );
		}
	};

	/**
	 * Displays and announces a notice, and removes the links from earlier notices.
	 *
	 * @param {Object}      notice    Notice.
	 * @param {Object|null} source    Object with the change ID, or null.
	 * @param {Object}      redirects Whether old URLs are redirected, and the detected redirect plugin.
	 * @param {number}      postId    ID of the saved post.
	 */
	const printNotice = ( notice, source, redirects, postId ) => {
		const box = urlsNotice(
			doc,
			notice,
			source ? () => view( source, redirects ) : null
		);
		retireUrlsNotices( doc );
		place( box, postId );
		printed.set( postId, box );
		speakAfterSave( postId, notice.sentence );
	};

	/**
	 * Displays a warning that the redirects couldn't be loaded.
	 *
	 * @param {number}      postId    ID of the saved post.
	 * @param {Object|null} source    Object with the change ID, or null when the change is unknown.
	 * @param {Object}      redirects Whether old URLs are redirected, and the detected redirect plugin.
	 */
	const printFailure = ( postId, source, redirects = siteRedirects() ) =>
		printNotice( failureNotice(), source, redirects, postId );

	/**
	 * Loads and displays the notice of a change.
	 *
	 * @param {number} postId    ID of the saved post.
	 * @param {string} change    Change ID.
	 * @param {Object} redirects Whether old URLs are redirected, and the detected redirect plugin.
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
	 * @param {number} postId Post ID.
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
		bar.insertBefore( box, bar.firstChild );

		let descendants = null;
		let front = '';
		let requested = false;
		let spoken = false;
		const watchedFields = [ slug, parent ].filter( Boolean );

		const update = () => {
			const edited =
				slug.value !== before.slug ||
				( parent ? parent.value : '' ) !== before.parent;
			if ( edited && ! requested ) {
				// Load the number of subpages on the first change.
				requested = true;
				fetchHierarchy( postId )
					.then( ( data ) => {
						descendants = data.descendants;
						front = data.front;
						const row = watched.get( postId );
						if ( row ) {
							row.latest = data.latest_change || null;
						}
						update();
					} )
					.catch( () => {
						descendants = cellDescendants( cell );
						front = cell.dataset.front;
						update();
					} );
			}
			const subpagesOnly = '1' === cell.dataset.subpagesOnly;
			const show = warningShown(
				edited,
				descendants,
				front,
				subpagesOnly
			);
			box.hidden = ! show;
			watchedFields.forEach( ( field ) =>
				show
					? field.setAttribute( 'aria-describedby', box.id )
					: field.removeAttribute( 'aria-describedby' )
			);
			if ( show ) {
				showText(
					box,
					warningText( descendants, front, subpagesOnly )
				);
				if ( ! spoken ) {
					spoken = true;
					speak( box.textContent, 'polite' );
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
			[ ...printed.keys() ].forEach( keepNotice );
			return;
		}
		watched.delete( row.id );
		if ( ! row.changed || ! config.recorded ) {
			keepNotice( row.id );
			return;
		}
		fetchHierarchy( row.id )
			.then( ( data ) => {
				const change = newChange( row.latest, data.latest_change );
				if ( change ) {
					announce( row.id, change, data.redirects );
				} else {
					keepNotice( row.id );
				}
			} )
			.catch( () => printFailure( row.id, null ) );
	} );
}
