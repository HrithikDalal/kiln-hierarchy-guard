/**
 * The rows the Tree view adds to core's table: a subpage the hierarchy route
 * loaded, with the list's columns, and the status rows under an opened page.
 */
import { addQueryArgs } from '@wordpress/url';
import {
	childOfLabel,
	lockedLabel,
	subpagesLabel,
	treeRowLabels,
	viewSubpagesLabel,
} from '../common/copy';
import contract from '../common/contract.json';

/**
 * An element with a class and text.
 *
 * @param {Document} doc       The document.
 * @param {string}   tag       Tag name.
 * @param {string}   className Class, or ''.
 * @param {string}   text      Text, or ''.
 * @return {HTMLElement} Element.
 */
function el( doc, tag, className = '', text = '' ) {
	const node = doc.createElement( tag );
	if ( className ) {
		node.className = className;
	}
	if ( text ) {
		node.textContent = text;
	}
	return node;
}

/**
 * A link's address when it is an http(s) address or a path, or '' for any
 * other scheme, javascript: included. That is on purpose stricter than core's
 * own rows, which print the View link unescaped, and than esc_url(), which
 * keeps mailto:, tel: and the other protocols WordPress allows.
 *
 * @param {string} href URL.
 * @return {string} The URL, or ''.
 */
export function safeHref( href ) {
	const value = String( href || '' );
	// Browsers drop spaces and control characters from a scheme, as in "java\tscript:".
	const bare = Array.from( value )
		.filter( ( char ) => char.charCodeAt( 0 ) > 32 )
		.join( '' );
	const scheme = bare.match( /^([a-z][a-z0-9+.-]*):/i );
	return ! scheme || /^https?$/i.test( scheme[ 1 ] ) ? value : '';
}

/**
 * A link.
 *
 * @param {Document} doc   The document.
 * @param {string}   href  URL.
 * @param {string}   text  Text.
 * @param {string}   label Accessible name, or ''.
 * @return {HTMLAnchorElement} Link.
 */
function link( doc, href, text, label = '' ) {
	const node = el( doc, 'a', '', text );
	node.setAttribute( 'href', safeHref( href ) );
	if ( label ) {
		node.setAttribute( 'aria-label', label );
	}
	return node;
}

/**
 * The tree's place to come back to after a trash: the view at its page and
 * sort, opened at a page, at the page of its subpages a row was on.
 *
 * @param {string} place  The view's URL at its page and sort.
 * @param {number} parent Page to open, or 0.
 * @param {number} page   Page of its subpages, from 1.
 * @return {string} URL.
 */
export function placeUrl( place, parent, page = 1 ) {
	if ( ! parent ) {
		return place;
	}
	return addQueryArgs( place, {
		[ contract.PARAM_OPEN ]: parent,
		...( page > 1 ? { [ contract.PARAM_CHILDREN_PAGE ]: page } : {} ),
	} );
}

/**
 * The list filtered to a page's subtree, as "View subpages" links it: on the
 * admin screen of the tree's place, as the server's absolute links are.
 *
 * @param {string} place The view's URL at its page and sort.
 * @param {string} type  Post type.
 * @param {number} id    Page ID.
 * @return {string} URL.
 */
function subtreeUrl( place, type, id ) {
	return addQueryArgs( place.split( '?' )[ 0 ] || 'edit.php', {
		post_type: type,
		[ contract.PARAM_UNDER ]: id,
	} );
}

/**
 * Core's row actions, "Edit | Trash | View | View subpages".
 *
 * @param {Document}                doc     The document.
 * @param {Array<[string,Element]>} actions Action class and link.
 * @return {HTMLElement} The row actions.
 */
function rowActions( doc, actions ) {
	const box = el( doc, 'div', contract.CORE_ROW_ACTIONS );
	actions.forEach( ( [ name, node ], index ) => {
		const item = el( doc, 'span', name );
		item.appendChild( node );
		if ( index < actions.length - 1 ) {
			item.appendChild(
				doc.createTextNode( contract.CORE_ACTION_SEPARATOR )
			);
		}
		box.appendChild( item );
	} );
	return box;
}

/**
 * Core's lock notice, which its heartbeat fills when another user starts
 * editing.
 *
 * @param {Document} doc   The document.
 * @param {Object}   child The subpage from the route.
 * @return {HTMLElement} Notice.
 */
function lockNotice( doc, child ) {
	const lock = el( doc, 'div', 'locked-info' );
	lock.appendChild( el( doc, 'span', 'locked-avatar' ) );
	lock.appendChild( doc.createTextNode( ' ' ) );
	lock.appendChild(
		el(
			doc,
			'span',
			'locked-text',
			child.locked_by ? lockedLabel( child.locked_by ) : ''
		)
	);
	return lock;
}

/**
 * The title, linked to the editor when the user may edit the page, with
 * the "Child of" description core gives it: hidden and pointed to from a
 * link, read in brackets after plain text.
 *
 * @param {Document} doc     The document.
 * @param {Object}   child   The subpage from the route.
 * @param {Object}   context Where it goes.
 * @return {DocumentFragment} Title.
 */
function titleWithDescription( doc, child, context ) {
	const out = doc.createDocumentFragment();
	const described = `post-hierarchy-${ child.id }`;
	const childOf = 'string' === typeof context.parentTitle;
	if ( ! child.edit_link ) {
		const title = el( doc, 'span', '', child.title );
		if ( childOf ) {
			const description = el(
				doc,
				'span',
				'screen-reader-text',
				` (${ childOfLabel( context.parentTitle ) })`
			);
			description.id = described;
			title.appendChild( description );
		}
		out.appendChild( title );
		return out;
	}
	const title = link( doc, child.edit_link, child.title );
	title.className = contract.CORE_ROW_TITLE;
	out.appendChild( title );
	if ( childOf ) {
		title.setAttribute( 'aria-describedby', described );
		const description = el(
			doc,
			'span',
			'hidden',
			childOfLabel( context.parentTitle )
		);
		description.id = described;
		out.appendChild( description );
	}
	return out;
}

/**
 * The post states after the title, as core prints them: " — " then each
 * state, comma-separated, as the route reads them from get_post_states().
 *
 * @param {Document}    doc    The document.
 * @param {HTMLElement} strong The title's strong.
 * @param {Object}      child  The subpage from the route.
 */
function appendStates( doc, strong, child ) {
	const states = child.states;
	if ( ! states.length ) {
		return;
	}
	strong.appendChild( doc.createTextNode( ' — ' ) );
	states.forEach( ( state, index ) =>
		strong.appendChild(
			el(
				doc,
				'span',
				'post-state',
				state + ( index < states.length - 1 ? ', ' : '' )
			)
		)
	);
}

/**
 * The row's actions the user may take, each with its key: Edit, Trash
 * (back to this place in the Tree view), View, and View subpages.
 *
 * @param {Document}              doc     The document.
 * @param {Object}                child   The subpage from the route.
 * @param {Object}                context Where it goes.
 * @param {Object<string,string>} labels  The row's labels, from treeRowLabels().
 * @return {Array<Array>} Actions, each [ key, link ].
 */
function actionsOf( doc, child, context, labels ) {
	const actions = [];
	if ( child.edit_link ) {
		actions.push( [
			'edit',
			link( doc, child.edit_link, labels.edit, labels.editLabel ),
		] );
	}
	if ( child.trash_link ) {
		const trash = link(
			doc,
			addQueryArgs( child.trash_link, {
				_wp_http_referer: placeUrl(
					context.place,
					context.parent,
					context.page
				),
			} ),
			labels.trash,
			labels.trashLabel
		);
		trash.className = 'submitdelete';
		actions.push( [ contract.CORE_TRASH_ACTION, trash ] );
	}
	if ( child.view_link ) {
		const view = link(
			doc,
			child.view_link,
			labels.view,
			labels.viewLabel
		);
		view.rel = 'bookmark';
		actions.push( [ 'view', view ] );
	}
	if ( child.children_count > 0 ) {
		actions.push( [
			contract.ACTION_SUBPAGES,
			link(
				doc,
				subtreeUrl( context.place, context.type, child.id ),
				labels.subpages,
				labels.subpagesLabel
			),
		] );
	}
	return actions;
}

/**
 * The title cell's content as core prints it: the edit lock, the title with
 * its "Child of" description and its post states, and the row actions.
 *
 * @param {Document}              doc     The document.
 * @param {Object}                child   The subpage from the route.
 * @param {Object}                context Where it goes.
 * @param {Object<string,string>} labels  The row's labels, from treeRowLabels().
 * @return {DocumentFragment} Content.
 */
function titleContent( doc, child, context, labels ) {
	const out = doc.createDocumentFragment();
	if ( child.edit_link ) {
		out.appendChild( lockNotice( doc, child ) );
	}
	const strong = el( doc, 'strong' );
	strong.appendChild( titleWithDescription( doc, child, context ) );
	appendStates( doc, strong, child );
	out.appendChild( strong );

	const actions = actionsOf( doc, child, context, labels );
	if ( actions.length ) {
		out.appendChild( rowActions( doc, actions ) );
		// Core prints "Show more details" with the row actions, and neither without them.
		const details = el( doc, 'button', 'toggle-row' );
		details.type = 'button';
		details.appendChild(
			el( doc, 'span', 'screen-reader-text', labels.details )
		);
		out.appendChild( details );
	}
	return out;
}

/**
 * The Hierarchy cell: the subpage count as a link to the subtree, with the
 * row's place in the tree for the script, as the server prints it.
 *
 * @param {Document}              doc     The document.
 * @param {Object}                child   The subpage from the route.
 * @param {Object}                context Where it goes.
 * @param {Object<string,string>} labels  The row's labels, from treeRowLabels().
 * @return {HTMLElement} Cell content.
 */
function hierarchyContent( doc, child, context, labels ) {
	const cell = el( doc, 'span', contract.CLASS_CELL );
	const count = child.children_count;
	const data = {
		[ contract.DATA_CHILDREN ]: count,
		[ contract.DATA_CAPPED ]: child.children_capped ? 1 : 0,
		[ contract.DATA_URLS_CHANGE ]: child.urls_change ? 1 : 0,
		[ contract.DATA_POLICY ]: child.policy,
		[ contract.DATA_TITLE ]: child.plain_title,
		[ contract.DATA_LEVEL ]: context.level,
		[ contract.DATA_PARENT ]: context.parent,
		[ contract.DATA_PAGE ]: context.page,
	};
	// A place left out or null is not printed, as the server leaves it off.
	if ( undefined !== context.position && null !== context.position ) {
		data[ contract.DATA_POSITION ] = context.position;
	}
	if ( undefined !== context.setsize && null !== context.setsize ) {
		data[ contract.DATA_SETSIZE ] = context.setsize;
	}
	Object.entries( data ).forEach( ( [ name, value ] ) => {
		cell.setAttribute( name, String( value ) );
	} );
	if ( count > 0 ) {
		cell.appendChild(
			link(
				doc,
				subtreeUrl( context.place, context.type, child.id ),
				subpagesLabel( count, child.children_capped ),
				viewSubpagesLabel(
					count,
					child.children_capped,
					child.plain_title
				)
			)
		);
	} else {
		const dash = el( doc, 'span', '', '—' );
		dash.setAttribute( 'aria-hidden', 'true' );
		cell.appendChild( dash );
		cell.appendChild(
			el( doc, 'span', 'screen-reader-text', labels.noSubpages )
		);
	}
	return cell;
}

/**
 * Fills one cell of a loaded row.
 *
 * @param {Document}              doc     The document.
 * @param {HTMLElement}           cell    The new cell.
 * @param {string}                column  Column name.
 * @param {Object}                child   The subpage from the route.
 * @param {Object}                context Where it goes.
 * @param {Object<string,string>} labels  The row's labels, from treeRowLabels().
 */
function fill( doc, cell, column, child, context, labels ) {
	if ( 'title' === column ) {
		cell.appendChild( titleContent( doc, child, context, labels ) );
	} else if ( contract.COLUMN_HIERARCHY === column ) {
		cell.appendChild( hierarchyContent( doc, child, context, labels ) );
	} else if ( 'author' === column ) {
		if ( child.author ) {
			cell.textContent = child.author;
		} else {
			const dash = el( doc, 'span', '', '—' );
			dash.setAttribute( 'aria-hidden', 'true' );
			cell.appendChild( dash );
			cell.appendChild(
				el( doc, 'span', 'screen-reader-text', labels.noAuthor )
			);
		}
	} else if ( 'date' === column && child.date ) {
		cell.appendChild(
			child.date.missed
				? el( doc, 'strong', 'error-message', child.date.label )
				: doc.createTextNode( child.date.label )
		);
		cell.appendChild( el( doc, 'br' ) );
		cell.appendChild( doc.createTextNode( child.date.date ) );
	}
}

/**
 * A row for a subpage the route loaded. Its cells copy the columns of a row
 * core printed, so hidden columns stay hidden and another plugin's column
 * keeps its place, empty.
 *
 * @param {HTMLTableRowElement} template A row core printed.
 * @param {Object}              child    The subpage from the route.
 * @param {Object}              context  Where it goes: level (from 0), parent, parentTitle ('' for an untitled parent, left out for none), page, position and setsize (or null, or left out), place, type.
 * @return {HTMLTableRowElement} Row.
 */
export function childRow( template, child, context ) {
	const doc = template.ownerDocument;
	const labels = treeRowLabels( child.title );
	// Core's classes for the row, from the route, then the level and the lock, as core adds them.
	const row = el(
		doc,
		'tr',
		[
			...child.classes,
			`level-${ context.level }`,
			'kiln-hierarchy-guard-loaded',
			...( child.locked_by ? [ 'wp-locked' ] : [] ),
		].join( ' ' )
	);
	row.id = `${ contract.CORE_ROW_ID }${ child.id }`;
	Array.from( template.children ).forEach( ( source ) => {
		const cell = doc.createElement( source.tagName.toLowerCase() );
		cell.className = source.className;
		if ( source.hasAttribute( 'scope' ) ) {
			cell.setAttribute( 'scope', source.getAttribute( 'scope' ) );
		}
		if ( source.hasAttribute( contract.CORE_COLUMN_NAME ) ) {
			cell.setAttribute(
				contract.CORE_COLUMN_NAME,
				source.getAttribute( contract.CORE_COLUMN_NAME )
			);
		}
		const column = Array.from( source.classList )
			.find( ( name ) => name.startsWith( contract.CORE_COLUMN ) )
			?.slice( contract.CORE_COLUMN.length );
		if ( 'title' === column && source.hasAttribute( 'aria-label' ) ) {
			// WordPress 7.1 names the row by its title alone, or "no title".
			cell.setAttribute(
				'aria-label',
				child.untitled ? labels.noTitle : child.title
			);
		}
		fill( doc, cell, column || '', child, context, labels );
		row.appendChild( cell );
	} );
	return row;
}

/**
 * A row under an opened page that is not a page: "Show more", the cap, a
 * load in progress or a failure. It spans the table and sits at the level
 * of the subpages it is about.
 *
 * @param {HTMLTableRowElement} template A row core printed.
 * @param {number}              parent   The opened page.
 * @param {number}              level    Level of its subpages, from 0.
 * @return {{row: HTMLTableRowElement, cell: HTMLTableCellElement}} The row and its one cell.
 */
export function statusRow( template, parent, level ) {
	const doc = template.ownerDocument;
	const row = el( doc, 'tr', `level-${ level } kiln-hierarchy-guard-status` );
	row.dataset.parent = String( parent );
	// Its level for the keys, from 0 as the row's class and the cells count it.
	row.dataset.level = String( level );
	const cell = el( doc, 'td', 'colspanchange' );
	cell.colSpan = Array.from( template.children ).filter(
		( source ) => ! source.classList.contains( contract.CORE_HIDDEN_COLUMN )
	).length;
	row.appendChild( cell );
	return { row, cell };
}
