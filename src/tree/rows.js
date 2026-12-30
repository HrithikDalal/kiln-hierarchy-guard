/**
 * Table rows that the Tree view adds: loaded subpages, and status rows below an
 * opened page.
 */
import { addQueryArgs } from '@wordpress/url';
import {
	formatCount,
	subpagesLabel,
	treeRowLabels,
	viewSubpagesLabel,
	withName,
} from '../common/copy';
import contract from '../common/contract.json';

/**
 * Creates an element with a class and text.
 *
 * @param {Document} doc       The document.
 * @param {string}   tag       Tag name.
 * @param {string}   className Class, or an empty string.
 * @param {string}   text      Text, or an empty string.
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
 * Returns a URL if it is relative or uses http or https. URLs with other
 * schemes, such as javascript:, return an empty string.
 *
 * @param {string} href URL.
 * @return {string} URL, or an empty string.
 */
export function safeHref( href ) {
	const value = String( href || '' );
	// Browsers ignore spaces and control characters in a scheme, such as
	// "java\tscript:".
	const bare = Array.from( value )
		.filter( ( char ) => char.charCodeAt( 0 ) > 32 )
		.join( '' );
	const scheme = bare.match( /^([a-z][a-z0-9+.-]*):/i );
	return ! scheme || /^https?$/i.test( scheme[ 1 ] ) ? value : '';
}

/**
 * Creates a link.
 *
 * @param {Document} doc   The document.
 * @param {string}   href  URL.
 * @param {string}   text  Text.
 * @param {string}   label Accessible name, or an empty string.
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
 * Returns the URL of the Tree view with a page opened, for the redirect after a
 * trash.
 *
 * @param {string} place  URL of the view with its page and sort order.
 * @param {number} parent ID of the page to open, or 0.
 * @param {number} page   Page number of its subpages.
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
 * Returns the URL of the list filtered to the subpages of a page.
 *
 * @param {string} place URL of the view with its page and sort order.
 * @param {string} type  Post type.
 * @param {number} id    Post ID.
 * @return {string} URL.
 */
function subtreeUrl( place, type, id ) {
	return addQueryArgs( place.split( '?' )[ 0 ] || 'edit.php', {
		post_type: type,
		[ contract.PARAM_UNDER ]: id,
	} );
}

/**
 * Creates core's row actions markup.
 *
 * @param {Document}                doc     The document.
 * @param {Array<[string,Element]>} actions Class and link of each action.
 * @return {HTMLElement} Row actions.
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
 * Creates core's edit lock notice.
 *
 * @param {Document} doc    The document.
 * @param {Object}   child  Subpage from the REST route.
 * @param {string}   locked Text of the notice, with "%s" for the user's name.
 * @return {HTMLElement} Notice.
 */
function lockNotice( doc, child, locked ) {
	const lock = el( doc, 'div', 'locked-info' );
	lock.appendChild( el( doc, 'span', 'locked-avatar' ) );
	lock.appendChild( doc.createTextNode( ' ' ) );
	lock.appendChild(
		el(
			doc,
			'span',
			'locked-text',
			child.locked_by ? withName( locked, child.locked_by ) : ''
		)
	);
	return lock;
}

/**
 * Creates the title with a hidden "Child of" description. The title is linked
 * to the editor if the user can edit the page.
 *
 * @param {Document} doc     The document.
 * @param {Object}   child   Subpage from the REST route.
 * @param {Object}   context Position of the row; see childRow().
 * @return {DocumentFragment} Title.
 */
function titleWithDescription( doc, child, context ) {
	const out = doc.createDocumentFragment();
	const described = `post-hierarchy-${ child.id }`;
	const childOf =
		'string' === typeof context.parentTitle &&
		withName( context.texts.child_of, context.parentTitle );
	if ( ! child.edit_link ) {
		const title = el( doc, 'span', '', child.title );
		if ( childOf ) {
			const description = el(
				doc,
				'span',
				'screen-reader-text',
				` (${ childOf })`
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
		const description = el( doc, 'span', 'hidden', childOf );
		description.id = described;
		out.appendChild( description );
	}
	return out;
}

/**
 * Adds the post states after the title, with core's markup.
 *
 * @param {Document}    doc    The document.
 * @param {HTMLElement} strong The title's strong element.
 * @param {Object}      child  Subpage from the REST route.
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
 * Returns the row actions that the user can use.
 *
 * @param {Document}              doc     The document.
 * @param {Object}                child   Subpage from the REST route.
 * @param {Object}                context Position of the row; see childRow().
 * @param {Object<string,string>} labels  Labels from treeRowLabels().
 * @return {Array<Array>} Name and link of each action.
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
 * Creates the content of the title cell, with core's markup.
 *
 * @param {Document}              doc     The document.
 * @param {Object}                child   Subpage from the REST route.
 * @param {Object}                context Position of the row; see childRow().
 * @param {Object<string,string>} labels  Labels from treeRowLabels().
 * @return {DocumentFragment} Content.
 */
function titleContent( doc, child, context, labels ) {
	const out = doc.createDocumentFragment();
	if ( child.edit_link ) {
		out.appendChild( lockNotice( doc, child, context.texts.locked ) );
	}
	const strong = el( doc, 'strong' );
	strong.appendChild( titleWithDescription( doc, child, context ) );
	appendStates( doc, strong, child );
	out.appendChild( strong );

	const actions = actionsOf( doc, child, context, labels );
	if ( actions.length ) {
		out.appendChild( rowActions( doc, actions ) );
		// Core displays this button only for rows with row actions.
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
 * Creates the content of the Hierarchy cell, with the same markup and data
 * attributes as the server.
 *
 * @param {Document}              doc     The document.
 * @param {Object}                child   Subpage from the REST route.
 * @param {Object}                context Position of the row; see childRow().
 * @param {Object<string,string>} labels  Labels from treeRowLabels().
 * @return {HTMLElement} Cell content.
 */
function hierarchyContent( doc, child, context, labels ) {
	const cell = el( doc, 'span', contract.CLASS_CELL );
	const count = child.children_count;
	const data = {
		[ contract.DATA_CHILDREN ]: count,
		[ contract.DATA_CAPPED ]: child.children_capped ? 1 : 0,
		[ contract.DATA_URLS_CHANGE ]: child.urls_change ? 1 : 0,
		[ contract.DATA_SUBPAGES_ONLY ]: Number( !! child.subpages_only ),
		[ contract.DATA_POLICY ]: child.policy,
		[ contract.DATA_TITLE ]: child.plain_title,
		[ contract.DATA_LEVEL ]: context.level,
		[ contract.DATA_PARENT ]: context.parent,
		[ contract.DATA_PAGE ]: context.page,
	};
	if ( undefined !== context.position && null !== context.position ) {
		data[ contract.DATA_POSITION ] = context.position;
	}
	if ( undefined !== context.setsize && null !== context.setsize ) {
		data[ contract.DATA_SETSIZE ] = context.setsize;
	}
	if ( child.front ) {
		data[ contract.DATA_FRONT ] = child.front;
	}
	Object.entries( data ).forEach( ( [ name, value ] ) => {
		cell.setAttribute( name, String( value ) );
	} );
	if ( count > 0 ) {
		const label = viewSubpagesLabel(
			count,
			child.children_capped,
			child.plain_title
		);
		const all = link(
			doc,
			subtreeUrl( context.place, context.type, child.id ),
			'',
			label
		);
		const text = subpagesLabel( count, child.children_capped );
		all.appendChild( el( doc, 'span', '', text ) ).title = label;
		cell.appendChild( all );
	} else {
		cell.appendChild( dashWithText( doc, labels.noSubpages ) );
	}
	return cell;
}

/**
 * Creates a dash with a text for screen readers.
 *
 * @param {Document} doc  The document.
 * @param {string}   text Text for screen readers.
 * @return {DocumentFragment} Content.
 */
function dashWithText( doc, text ) {
	const out = doc.createDocumentFragment();
	const dash = el( doc, 'span', '', '—' );
	dash.setAttribute( 'aria-hidden', 'true' );
	out.append( dash, el( doc, 'span', 'screen-reader-text', text ) );
	return out;
}

/**
 * Creates the content of the Author cell, with core's markup.
 *
 * @param {Document}              doc     The document.
 * @param {Object}                child   Subpage from the REST route.
 * @param {Object}                context Position of the row; see childRow().
 * @param {Object<string,string>} labels  Labels from treeRowLabels().
 * @return {Node} Content.
 */
function authorContent( doc, child, context, labels ) {
	return child.author
		? link(
				doc,
				addQueryArgs( 'edit.php', {
					post_type: context.type,
					author: child.author_id,
				} ),
				child.author
			)
		: dashWithText( doc, labels.noAuthor );
}

/**
 * Creates one of the two bubbles in the Comments cell. It is a link to the
 * comments when there are any.
 *
 * @param {Document} doc    The document.
 * @param {number}   id     Post ID.
 * @param {string}   kind   "approved" or "pending".
 * @param {string}   status Comment status in the link.
 * @param {number}   count  Number of comments.
 * @param {string}   text   Text for screen readers.
 * @return {HTMLElement} Bubble.
 */
function commentBubble( doc, id, kind, status, count, text ) {
	const none = 'approved' === kind ? 'no-comments' : 'no-pending';
	const bubble = count
		? link(
				doc,
				addQueryArgs( 'edit-comments.php', {
					p: id,
					comment_status: status,
				} ),
				''
			)
		: el( doc, 'span' );
	const name = count || 'pending' === kind ? ` post-com-count-${ kind }` : '';
	bubble.className = `post-com-count${ name }${
		count ? '' : ` post-com-count-${ none }`
	}`;
	const number = el(
		doc,
		'span',
		count
			? `comment-count-${ kind }`
			: `comment-count comment-count-${ none }`,
		formatCount( count )
	);
	number.setAttribute( 'aria-hidden', 'true' );
	bubble.append( number, el( doc, 'span', 'screen-reader-text', text ) );
	return bubble;
}

/**
 * Creates the content of the Comments cell, with core's markup.
 *
 * @param {Document} doc   The document.
 * @param {Object}   child Subpage from the REST route.
 * @return {HTMLElement} Content.
 */
function commentsContent( doc, child ) {
	const box = el( doc, 'div', 'post-com-count-wrapper' );
	if ( ! child.comments ) {
		return box;
	}
	const { approved, pending } = child.comments;
	box.append(
		approved || pending
			? commentBubble(
					doc,
					child.id,
					'approved',
					'approved',
					approved,
					child.comments.approved_text
				)
			: dashWithText( doc, child.comments.approved_text ),
		commentBubble(
			doc,
			child.id,
			'pending',
			'moderated',
			pending,
			child.comments.pending_text
		)
	);
	return box;
}

/**
 * Adds the content of a cell.
 *
 * @param {Document}              doc     The document.
 * @param {HTMLElement}           cell    Cell.
 * @param {string}                column  Column name.
 * @param {Object}                child   Subpage from the REST route.
 * @param {Object}                context Position of the row; see childRow().
 * @param {Object<string,string>} labels  Labels from treeRowLabels().
 */
function fill( doc, cell, column, child, context, labels ) {
	if ( 'title' === column ) {
		cell.appendChild( titleContent( doc, child, context, labels ) );
	} else if ( contract.COLUMN_HIERARCHY === column ) {
		cell.appendChild( hierarchyContent( doc, child, context, labels ) );
	} else if ( 'author' === column ) {
		cell.appendChild( authorContent( doc, child, context, labels ) );
	} else if ( 'comments' === column ) {
		cell.appendChild( commentsContent( doc, child ) );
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
 * Creates the row of a loaded subpage. Its cells copy the columns of an
 * existing row, including hidden columns; columns of other plugins stay empty.
 *
 * @param {HTMLTableRowElement} template Row printed by core.
 * @param {Object}              child    Subpage from the REST route.
 * @param {Object}              context  Position of the row: level (from 0), parent, parentTitle, page, position, setsize, place, type and texts. Without parentTitle there is no "Child of" description.
 * @return {HTMLTableRowElement} Row.
 */
export function childRow( template, child, context ) {
	const doc = template.ownerDocument;
	const labels = treeRowLabels( child.title, context.texts );
	// Classes that core adds to a row, and one for loaded rows.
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
			// WordPress 7.1 adds an aria-label with the title.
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
 * Creates a status row below an opened page, such as "Show more" or an error.
 * It spans all visible columns.
 *
 * @param {HTMLTableRowElement} template Row printed by core.
 * @param {number}              parent   ID of the opened page.
 * @param {number}              level    Level of its subpages, from 0.
 * @return {{row: HTMLTableRowElement, cell: HTMLTableCellElement}} The row and its cell.
 */
export function statusRow( template, parent, level ) {
	const doc = template.ownerDocument;
	const row = el( doc, 'tr', `level-${ level } kiln-hierarchy-guard-status` );
	row.dataset.parent = String( parent );
	row.dataset.level = String( level );
	const cell = el( doc, 'td', 'colspanchange' );
	cell.colSpan = Array.from( template.children ).filter(
		( source ) => ! source.classList.contains( contract.CORE_HIDDEN_COLUMN )
	).length;
	row.appendChild( cell );
	return { row, cell };
}
