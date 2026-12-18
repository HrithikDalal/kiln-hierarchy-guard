/**
 * The Tree view on core's list table: tree grid roles and arrow keys on
 * core's own rows, the toggles as core button-link buttons, subpages 50 at
 * a time with "Show more", and "Collapse all", which needs no request.
 */
import { speak } from '@wordpress/a11y';
import { __, isRTL } from '@wordpress/i18n';
import {
	subpagesLabel,
	treeCappedSentence,
	treeMoreLabel,
	treeRetryLabel,
	treeShownLine,
	treeToggleLabel,
	viewSubpagesLabel,
} from '../common/copy';
import contract from '../common/contract.json';
import { childRow, statusRow } from './rows';

const OPEN = 'dashicons-arrow-down-alt2';
const RIGHT = 'dashicons-arrow-right-alt2';
const LEFT = 'dashicons-arrow-left-alt2';

/**
 * The closed toggle's arrow, pointing along the line toward the title.
 *
 * @return {string} Dashicon class.
 */
const closed = () => ( isRTL() ? LEFT : RIGHT );

/**
 * A row's level, from 1: a page row's aria-level, or for a status row, which
 * assistive technology doesn't count among the pages, its data-level plus 1,
 * since it counts from 0 as the row's class does.
 *
 * @param {HTMLTableRowElement} row Row.
 * @return {number} Level.
 */
export function levelOf( row ) {
	if ( row.hasAttribute( 'aria-level' ) ) {
		return Number( row.getAttribute( 'aria-level' ) );
	}
	return undefined !== row.dataset.level
		? Number( row.dataset.level ) + 1
		: 1;
}

/**
 * The page a row shows, or 0 for a status row.
 *
 * @param {HTMLTableRowElement} row Row.
 * @return {number} Post ID.
 */
function idOf( row ) {
	return row.id.startsWith( contract.CORE_ROW_ID )
		? Number( row.id.slice( contract.CORE_ROW_ID.length ) )
		: 0;
}

/**
 * The rows under a row, down to the next row at its level or above.
 *
 * @param {HTMLTableRowElement} row Row.
 * @return {HTMLTableRowElement[]} Rows.
 */
export function descendantsOf( row ) {
	const level = levelOf( row );
	const out = [];
	for (
		let next = row.nextElementSibling;
		next && levelOf( next ) > level;
		next = next.nextElementSibling
	) {
		out.push( next );
	}
	return out;
}

/**
 * The row of a row's parent page, or null at the top level.
 *
 * @param {HTMLTableRowElement} row Row.
 * @return {HTMLTableRowElement|null} Row.
 */
export function parentOf( row ) {
	const level = levelOf( row );
	for (
		let prev = row.previousElementSibling;
		prev;
		prev = prev.previousElementSibling
	) {
		if ( levelOf( prev ) < level ) {
			return prev;
		}
	}
	return null;
}

/**
 * A row's title, as the server names the page (Overview::title()): its
 * Hierarchy cell carries it, a loaded row's from the route.
 *
 * @param {HTMLTableRowElement} row Row.
 * @return {string} Title.
 */
function titleOf( row ) {
	const cell = row.querySelector( `.${ contract.CLASS_CELL }` );
	return cell ? cell.dataset.title : '';
}

/**
 * The tree row a key was pressed on, when the tree handles it: on the row
 * itself, its toggle or its status row, without Alt, Control or Command,
 * which are the browser's (Alt+Left is Back).
 *
 * @param {KeyboardEvent}           event The key.
 * @param {HTMLTableSectionElement} body  The tree's body.
 * @return {HTMLTableRowElement|null} Row.
 */
function keyRow( event, body ) {
	if ( event.altKey || event.ctrlKey || event.metaKey ) {
		return null;
	}
	const row = event.target.closest( 'tr' );
	if ( ! row || row.parentNode !== body ) {
		return null;
	}
	const on =
		event.target === row ||
		event.target.classList.contains( contract.CLASS_TOGGLE ) ||
		!! event.target.closest( '.kiln-hierarchy-guard-status' );
	return on ? row : null;
}

/**
 * What a key does on a tree row, as a tree grid's keys do: Down and Up move
 * to the next and previous rows, Home and End to the first and last; Right
 * opens a closed row or moves into an open one's first subpage; Left
 * closes an open row or moves to its parent. Right to left, the arrows
 * swap, as the toggle's arrow does.
 *
 * @param {string}      key        The key.
 * @param {boolean}     rtl        Whether the page reads right to left.
 * @param {string|null} expanded   The row's aria-expanded: 'true', 'false', or null without subpages.
 * @param {boolean}     childBelow Whether the next row is one of its subpages.
 * @return {string} The action: next, previous, first, last, expand, child, collapse, parent or stay; '' for a key the tree leaves alone.
 */
export function keyAction( key, rtl, expanded, childBelow ) {
	const mirrored = { ArrowLeft: 'ArrowRight', ArrowRight: 'ArrowLeft' };
	const pressed = rtl && mirrored[ key ] ? mirrored[ key ] : key;
	const plain = {
		ArrowDown: 'next',
		ArrowUp: 'previous',
		Home: 'first',
		End: 'last',
	};
	return plain[ pressed ] || sideways( pressed, expanded, childBelow );
}

/**
 * What Right and Left do on a tree row, as read left to right.
 *
 * @param {string}      key        The key, the arrows already swapped right to left.
 * @param {string|null} expanded   The row's aria-expanded.
 * @param {boolean}     childBelow Whether the next row is one of its subpages.
 * @return {string} The action, or '' for another key.
 */
function sideways( key, expanded, childBelow ) {
	if ( 'ArrowRight' === key ) {
		if ( 'false' === expanded ) {
			return 'expand';
		}
		return 'true' === expanded && childBelow ? 'child' : 'stay';
	}
	if ( 'ArrowLeft' === key ) {
		return 'true' === expanded ? 'collapse' : 'parent';
	}
	return '';
}

/**
 * Sets up the Tree view on a list table.
 *
 * @param {Object}                                        args               Arguments.
 * @param {HTMLTableSectionElement}                       args.body          Core's #the-list.
 * @param {HTMLElement}                                   args.data          The view's element, with its type and place.
 * @param {number}                                        args.cap           The count cap.
 * @param {(id: number, page: number) => Promise<Object>} args.fetchChildren Loads one page of a page's subpages.
 * @return {Object} The tree's actions, for the toggles, keys and tests.
 */
export function createTree( { body, data, cap, fetchChildren } ) {
	const doc = body.ownerDocument;
	// The load in progress under each opened row: its promise, status row, page and open.
	const pending = new Map();
	// How many times each row has closed, so a load knows the open it was for.
	const opens = new WeakMap();
	let template = null;

	// Children rather than rows and cells, which not every DOM keeps live.
	const rows = () =>
		Array.from( body.children ).filter( ( node ) => 'TR' === node.tagName );
	const isTreeRow = ( row ) => idOf( row ) > 0;

	/**
	 * Makes a row the one Tab reaches.
	 *
	 * @param {HTMLTableRowElement} row Row.
	 */
	const setTabStop = ( row ) =>
		rows().forEach( ( other ) =>
			other.setAttribute( 'tabindex', other === row ? '0' : '-1' )
		);

	/**
	 * Moves the keyboard to a row, which becomes the one Tab reaches.
	 *
	 * @param {HTMLTableRowElement|null} row Row.
	 */
	const focus = ( row ) => {
		if ( ! row ) {
			return;
		}
		setTabStop( row );
		row.focus();
	};

	const setOpen = ( row, open ) => {
		row.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		const button = row.querySelector( `button.${ contract.CLASS_TOGGLE }` );
		if ( button ) {
			button.setAttribute(
				'aria-label',
				treeToggleLabel( open, titleOf( row ) )
			);
			const icon = button.querySelector( '.dashicons' );
			icon.classList.remove( OPEN, RIGHT, LEFT );
			icon.classList.add( open ? OPEN : closed() );
		}
	};

	/**
	 * Puts a toggle button before a row's title.
	 *
	 * @param {HTMLTableRowElement} row  Row.
	 * @param {boolean}             open Whether the row is open.
	 */
	const addToggle = ( row, open ) => {
		const cell = row.querySelector( `.${ contract.CORE_TITLE_COLUMN }` );
		if ( ! cell ) {
			return;
		}
		const button = doc.createElement( 'button' );
		button.type = 'button';
		button.className = `button-link ${ contract.CLASS_TOGGLE }`;
		const icon = doc.createElement( 'span' );
		icon.className = 'dashicons';
		icon.setAttribute( 'aria-hidden', 'true' );
		button.appendChild( icon );
		button.addEventListener( 'click', () => toggle( row ) );
		// Inside core's title line, a block, so the toggle sits on it.
		const heading = cell.querySelector( 'strong' ) || cell;
		heading.insertBefore( button, heading.firstChild );
		setOpen( row, open );
	};

	/**
	 * The direct subpages of a row on the screen.
	 *
	 * @param {HTMLTableRowElement} row Row.
	 * @return {number} Count.
	 */
	const shownUnder = ( row ) =>
		descendantsOf( row ).filter(
			( other ) =>
				isTreeRow( other ) && levelOf( other ) === levelOf( row ) + 1
		).length;

	/**
	 * The row after which a row's next subpages go.
	 *
	 * @param {HTMLTableRowElement} row Row.
	 * @return {HTMLTableRowElement} Row.
	 */
	const lastOf = ( row ) => {
		const under = descendantsOf( row );
		return under.length ? under[ under.length - 1 ] : row;
	};

	/**
	 * Adds a row under an opened row that is not a page.
	 *
	 * @param {HTMLTableRowElement} row The opened row.
	 * @return {{row: HTMLTableRowElement, cell: HTMLTableCellElement}} The status row.
	 */
	const addStatus = ( row ) => {
		// At its subpages' level, from 0, but with no aria-level, so it isn't read as one of them.
		const status = statusRow( template, idOf( row ), levelOf( row ) );
		status.row.setAttribute( 'tabindex', '-1' );
		lastOf( row ).after( status.row );
		return status;
	};

	/**
	 * An opened row's own notice that the user can't view its subpages, not
	 * one an opened subpage of it has.
	 *
	 * @param {HTMLTableRowElement} row The opened row.
	 * @return {HTMLTableRowElement|undefined} The notice, if any.
	 */
	const noticeOf = ( row ) =>
		descendantsOf( row ).find(
			( other ) =>
				other.classList.contains( contract.CLASS_HIDDEN ) &&
				other.dataset.parent === String( idOf( row ) )
		);

	/**
	 * Says under an opened row that the user can't view its subpages: those
	 * on the page loaded, when none of them is readable. One such row is
	 * enough, however many pages bring none.
	 *
	 * @param {HTMLTableRowElement} row The opened row.
	 * @return {HTMLTableRowElement} The row that says so.
	 */
	const addHidden = ( row ) => {
		const said = noticeOf( row );
		if ( said ) {
			return said;
		}
		const status = addStatus( row );
		status.row.classList.add( contract.CLASS_HIDDEN );
		status.cell.textContent = __(
			'You can’t view these subpages.',
			'kiln-hierarchy-guard'
		);
		return status.row;
	};

	/**
	 * "Show more" under an opened row, or the cap's sentence past it. While
	 * the next page loads the row stays, busy, so the keyboard stays on it.
	 *
	 * @param {HTMLTableRowElement} row     The opened row.
	 * @param {number}              next    The next page of its subpages.
	 * @param {number}              total   Its subpages, at most the cap.
	 * @param {boolean}             capped  Whether more than the cap exist.
	 * @param {boolean}             hasMore Whether a next page exists.
	 */
	const addMore = ( row, next, total, capped, hasMore ) => {
		if ( hasMore ) {
			const status = addStatus( row );
			status.row.classList.add( contract.CLASS_MORE );
			const button = doc.createElement( 'button' );
			button.type = 'button';
			button.className = 'button-link';
			button.textContent = __( 'Show more', 'kiln-hierarchy-guard' );
			button.setAttribute(
				'aria-label',
				treeMoreLabel( titleOf( row ) )
			);
			button.addEventListener( 'click', () => {
				if ( pending.has( row ) ) {
					return;
				}
				button.setAttribute( 'aria-disabled', 'true' );
				load( row, next, true, status );
			} );
			status.cell.appendChild( button );
			const divider = doc.createElement( 'span' );
			divider.setAttribute( 'aria-hidden', 'true' );
			divider.textContent = ' · ';
			const line = doc.createElement( 'span' );
			line.textContent = treeShownLine(
				shownUnder( row ),
				total,
				capped
			);
			status.cell.append( divider, line );
		} else if ( capped ) {
			const { row: end, cell } = addStatus( row );
			end.classList.add( contract.CLASS_CAPPED );
			cell.textContent = treeCappedSentence( cap );
		}
	};

	/**
	 * Says a load failed, in its status row, with a button to try again
	 * without closing the row. A failed first page gives the keyboard back
	 * to the toggle, just above. A failed "Show more" makes "Try again" the
	 * row Tab reaches, and moves the keyboard there only if it was still on
	 * the "Show more" row, or had been nowhere since the load started, as
	 * after a click in a browser that doesn't focus buttons.
	 *
	 * @param {HTMLTableRowElement}                                    row     The opened row.
	 * @param {number}                                                 page    The page that failed.
	 * @param {{row: HTMLTableRowElement, cell: HTMLTableCellElement}} status  Its status row.
	 * @param {Element|null}                                           started The element that had the keyboard when the load started.
	 */
	const failed = ( row, page, status, started = null ) => {
		// Still where the load started: on its status row, or with the keyboard nowhere then and now.
		const atStatus =
			status.row.contains( doc.activeElement ) ||
			( doc.activeElement === doc.body && started === doc.body );
		const here = atStatus || row.contains( doc.activeElement );
		status.row.removeAttribute( 'aria-busy' );
		status.row.classList.remove( contract.CLASS_MORE );
		status.row.classList.add( 'kiln-hierarchy-guard-failed' );
		status.cell.textContent = __(
			'The subpages couldn’t be loaded.',
			'kiln-hierarchy-guard'
		);
		status.cell.appendChild( doc.createTextNode( ' ' ) );
		const retry = doc.createElement( 'button' );
		retry.type = 'button';
		retry.className = 'button-link';
		retry.textContent = __( 'Try again', 'kiln-hierarchy-guard' );
		retry.setAttribute( 'aria-label', treeRetryLabel( titleOf( row ) ) );
		retry.addEventListener( 'click', () => {
			if ( ! pending.has( row ) ) {
				retry.setAttribute( 'aria-disabled', 'true' );
				load( row, page, true, status );
			}
		} );
		status.cell.appendChild( retry );
		speak(
			__( 'The subpages couldn’t be loaded.', 'kiln-hierarchy-guard' ),
			'assertive'
		);
		if ( page > 1 ) {
			// Tab reaches Try again; the keyboard moves there only if it hadn't left the Show more row.
			setTabStop( status.row );
			if ( atStatus ) {
				retry.focus();
			}
		} else if ( here ) {
			setTabStop( row );
			(
				row.querySelector( `button.${ contract.CLASS_TOGGLE }` ) || row
			).focus();
		}
	};

	/**
	 * Gives a row its place in the tree grid.
	 *
	 * @param {HTMLTableRowElement} row Row.
	 */
	const place = ( row ) => {
		const cell = row.querySelector( `.${ contract.CLASS_CELL }` );
		if ( ! cell ) {
			return;
		}
		row.setAttribute(
			'aria-level',
			String( Number( cell.dataset.level || 0 ) + 1 )
		);
		if ( cell.dataset.setsize && cell.dataset.position ) {
			row.setAttribute( 'aria-setsize', cell.dataset.setsize );
			row.setAttribute( 'aria-posinset', cell.dataset.position );
		}
		row.setAttribute( 'tabindex', '-1' );
	};

	/**
	 * Says under an opened row that its subpages are loading.
	 *
	 * @param {HTMLTableRowElement} row The opened row.
	 * @return {{row: HTMLTableRowElement, cell: HTMLTableCellElement}} The status row.
	 */
	const addLoading = ( row ) => {
		const status = addStatus( row );
		status.row.setAttribute( 'aria-busy', 'true' );
		status.cell.textContent = __(
			'Loading subpages…',
			'kiln-hierarchy-guard'
		);
		return status;
	};

	/**
	 * Puts a row's live count of subpages, from a load, in its Hierarchy
	 * cell: its data, the count's text and the count link's name.
	 *
	 * @param {HTMLTableRowElement} row    The row.
	 * @param {number}              total  Its subpages, at most the cap.
	 * @param {boolean}             capped Whether more than the cap exist.
	 */
	const recount = ( row, total, capped ) => {
		const cell = row.querySelector( `.${ contract.CLASS_CELL }` );
		if ( ! cell ) {
			return;
		}
		cell.dataset.children = String( total );
		cell.dataset.capped = capped ? '1' : '0';
		const count = cell.querySelector(
			`a[href*="${ contract.PARAM_UNDER }"]`
		);
		if ( count ) {
			count.textContent = subpagesLabel( total, capped );
			count.setAttribute(
				'aria-label',
				viewSubpagesLabel( total, capped, titleOf( row ) )
			);
		}
	};

	/**
	 * Takes the toggle off a row.
	 *
	 * @param {HTMLTableRowElement} row The row.
	 * @return {boolean} Whether the toggle had the keyboard.
	 */
	const dropToggle = ( row ) => {
		const button = row.querySelector( `button.${ contract.CLASS_TOGGLE }` );
		const had = !! button && button === doc.activeElement;
		if ( button ) {
			button.remove();
		}
		row.removeAttribute( 'aria-expanded' );
		return had;
	};

	/**
	 * Takes "View subpages" out of a row's actions, as it would lead to an
	 * empty subtree, with the separator before it when it was the last
	 * action, as core leaves none after the last.
	 *
	 * @param {HTMLTableRowElement} row The row.
	 */
	const dropSubpagesAction = ( row ) => {
		const subpages = row.querySelector(
			`.${ contract.CORE_ROW_ACTIONS } .${ contract.ACTION_SUBPAGES }`
		);
		if ( ! subpages ) {
			return;
		}
		const before = subpages.previousElementSibling;
		const separator = before && before.lastChild;
		if (
			! subpages.nextElementSibling &&
			separator &&
			separator.nodeType === separator.TEXT_NODE &&
			contract.CORE_ACTION_SEPARATOR.trim() ===
				separator.textContent.trim()
		) {
			separator.remove();
		}
		subpages.remove();
	};

	/**
	 * Writes a Hierarchy cell as the server prints it for a page without
	 * subpages: its data, and "No subpages".
	 *
	 * @param {HTMLElement|null} cell The cell, if the row has one.
	 */
	const emptyCell = ( cell ) => {
		if ( ! cell ) {
			return;
		}
		cell.dataset.children = '0';
		cell.dataset.capped = '0';
		delete cell.dataset.open;
		const dash = doc.createElement( 'span' );
		dash.setAttribute( 'aria-hidden', 'true' );
		dash.textContent = '—';
		const text = doc.createElement( 'span' );
		text.className = 'screen-reader-text';
		text.textContent = __( 'No subpages', 'kiln-hierarchy-guard' );
		cell.replaceChildren( dash, text );
	};

	/**
	 * Gives a row the keyboard, or the tab stop, that a row removed under it
	 * or its own toggle held.
	 *
	 * @param {HTMLTableRowElement} row      The row.
	 * @param {boolean}             hadFocus Whether the keyboard was lost.
	 * @param {boolean}             hadStop  Whether the tab stop was lost.
	 */
	const restoreFocus = ( row, hadFocus, hadStop ) => {
		if ( hadFocus ) {
			focus( row );
		} else if ( hadStop ) {
			setTabStop( row );
		}
	};

	/**
	 * Shows a row whose subpages have all gone since the screen loaded as a
	 * page without any: no toggle, no "View subpages", and the cell's "No
	 * subpages" as the server prints it.
	 *
	 * @param {HTMLTableRowElement} row      The row.
	 * @param {boolean}             hadFocus Whether a row removed under it had the keyboard.
	 * @param {boolean}             hadStop  Whether a row removed under it was the one Tab reached.
	 */
	const showEmpty = ( row, hadFocus, hadStop ) => {
		const lost = dropToggle( row ) || hadFocus;
		dropSubpagesAction( row );
		emptyCell( row.querySelector( `.${ contract.CLASS_CELL }` ) );
		restoreFocus( row, lost, hadStop );
	};

	/**
	 * Puts one loaded page of a row's subpages under it, in place of its
	 * status row, which hands them the keyboard or the tab stop it held. The
	 * pages are the route's, by offset, as core's list pages: a subpage
	 * already listed under the row is not listed again, and the cell takes
	 * the route's count, so a page past every subpage left just ends the
	 * list. Collapsing and reopening the row shows its subpages as they are.
	 *
	 * @param {HTMLTableRowElement}                                    row       The opened row.
	 * @param {number}                                                 page      Page of its subpages, from 1.
	 * @param {Object}                                                 result    The route's answer.
	 * @param {{row: HTMLTableRowElement, cell: HTMLTableCellElement}} status    Its status row.
	 * @param {boolean}                                                moveFocus Whether the first new row takes the keyboard.
	 */
	const show = ( row, page, result, status, moveFocus ) => {
		const hadFocus = status.row.contains( doc.activeElement );
		const hadStop = '0' === status.row.getAttribute( 'tabindex' );
		status.row.remove();
		const total = result.children_total;
		if ( 1 === page && ! total ) {
			showEmpty( row, hadFocus, hadStop );
			return;
		}
		recount( row, total, result.children_capped );
		const first = insertRows( row, page, result );
		const notice = noteHidden( row, page, result, first );
		addMore(
			row,
			page + 1,
			result.children_total,
			result.children_capped,
			result.has_more
		);
		if ( result.has_more || result.children_capped ) {
			// Said only when some are held back; a row opened in full needs no count.
			speak(
				treeShownLine(
					shownUnder( row ),
					result.children_total,
					result.children_capped
				),
				'polite'
			);
		}
		restoreFocus( first || notice || row, moveFocus || hadFocus, hadStop );
	};

	/**
	 * Puts a loaded page's subpages under a row, after those already shown;
	 * a subpage already listed under the row is not listed again.
	 *
	 * @param {HTMLTableRowElement} row    The opened row.
	 * @param {number}              page   Page of its subpages, from 1.
	 * @param {Object}              result The route's answer.
	 * @return {HTMLTableRowElement|null} The first row put, or null.
	 */
	const insertRows = ( row, page, result ) => {
		const listed = new Set(
			descendantsOf( row ).map( ( other ) => other.id )
		);
		const id = idOf( row );
		let anchor = lastOf( row );
		let first = null;
		result.children.forEach( ( child ) => {
			if ( listed.has( `${ contract.CORE_ROW_ID }${ child.id }` ) ) {
				// Already shown: a page added since moved it onto this page too.
				return;
			}
			const node = childRow( template, child, {
				level: levelOf( row ),
				parent: id,
				// The name core's "Child of" gives the row, from the route: none for an untitled page, "0" for one titled 0.
				parentTitle: result.child_of,
				page,
				// The server's place, so a page reads the same opened either way; none past the cap.
				position: child.position,
				setsize: child.setsize,
				place: data.dataset.place,
				type: data.dataset.type,
			} );
			place( node );
			if ( child.children_count > 0 && child.edit_link ) {
				addToggle( node, false );
			}
			anchor.after( node );
			anchor = node;
			first = first || node;
		} );
		return first;
	};

	/**
	 * Says, once, under a row whose subpages exist but none on this page the
	 * user may read, that some can't be shown, until a page brings some.
	 * None left past the rows shown means subpages were deleted since, and
	 * the list just ends.
	 *
	 * @param {HTMLTableRowElement}      row    The opened row.
	 * @param {number}                   page   Page of its subpages, from 1.
	 * @param {Object}                   result The route's answer.
	 * @param {HTMLTableRowElement|null} first  The first row the page put.
	 * @return {HTMLTableRowElement|null} The notice row, when one was added.
	 */
	const noteHidden = ( row, page, result, first ) => {
		if ( first ) {
			if ( noticeOf( row ) ) {
				noticeOf( row ).remove();
			}
			return null;
		}
		const noneLeft =
			! result.children.length &&
			result.children_total <= ( page - 1 ) * contract.TREE_PER_PAGE;
		return noneLeft ? null : addHidden( row );
	};

	/**
	 * Loads one page of a row's subpages under it. While it loads the row has
	 * no second load; the promise settles once what it loaded is shown.
	 *
	 * @param {HTMLTableRowElement}                                         row       The opened row.
	 * @param {number}                                                      page      Page of its subpages, from 1.
	 * @param {boolean}                                                     moveFocus Whether the first new row takes the keyboard.
	 * @param {{row: HTMLTableRowElement, cell: HTMLTableCellElement}|null} reuse     The Show more or failure row to keep while it loads.
	 * @return {Promise<void>} Done.
	 */
	const load = ( row, page, moveFocus = false, reuse = null ) => {
		if ( pending.has( row ) ) {
			return pending.get( row ).promise;
		}
		let status = reuse;
		if ( status ) {
			status.row.setAttribute( 'aria-busy', 'true' );
		} else {
			status = addLoading( row );
		}
		const entry = {
			status,
			page,
			open: opens.get( row ) || 0,
			// Where the keyboard was, so a failure can tell whether the user has moved on.
			started: doc.activeElement,
		};
		let request;
		try {
			request = Promise.resolve( fetchChildren( idOf( row ), page ) );
		} catch ( error ) {
			request = Promise.reject( error );
		}
		entry.promise = request.then(
			( result ) => settle( row, entry, result, moveFocus ),
			() => settle( row, entry, null, moveFocus )
		);
		pending.set( row, entry );
		return entry.promise;
	};

	/**
	 * Shows what a load brought, if the row still wants it.
	 *
	 * @param {HTMLTableRowElement} row       The opened row.
	 * @param {Object}              entry     The load: its status row, page, open and where the keyboard was.
	 * @param {Object|null}         result    The route's answer, or null when it failed.
	 * @param {boolean}             moveFocus Whether the first new row takes the keyboard.
	 * @return {Promise<void>|undefined} A fresh load, when one was needed.
	 */
	const settle = ( row, entry, result, moveFocus ) => {
		pending.delete( row );
		const { status, page } = entry;
		if (
			! row.isConnected ||
			'true' !== row.getAttribute( 'aria-expanded' )
		) {
			// Closed while it loaded, or gone with a closed parent.
			status.row.remove();
			return;
		}
		if ( entry.open !== ( opens.get( row ) || 0 ) && page > 1 ) {
			// Closed and opened again while a later page loaded: the new open starts at the first.
			return load(
				row,
				1,
				false,
				status.row.isConnected ? status : null
			);
		}
		if ( ! result ) {
			failed( row, page, status, entry.started );
			return;
		}
		show( row, page, result, status, moveFocus );
	};

	const expand = ( row ) => {
		const entry = pending.get( row );
		if ( 'false' !== row.getAttribute( 'aria-expanded' ) ) {
			return entry ? entry.promise : Promise.resolve();
		}
		setOpen( row, true );
		if ( entry ) {
			// Opened again before the last open's load came back: it waits for that one.
			entry.status = addLoading( row );
			return entry.promise;
		}
		return load( row, 1 );
	};

	const collapse = ( row ) => {
		if ( 'true' !== row.getAttribute( 'aria-expanded' ) ) {
			return;
		}
		const under = descendantsOf( row );
		const lost = under.some( ( other ) =>
			other.contains( doc.activeElement )
		);
		const held = under.some(
			( other ) => '0' === other.getAttribute( 'tabindex' )
		);
		under.forEach( ( other ) => other.remove() );
		opens.set( row, ( opens.get( row ) || 0 ) + 1 );
		setOpen( row, false );
		if ( lost ) {
			focus( row );
		} else if ( held ) {
			// The row that Tab reached is gone: the closed row takes it.
			setTabStop( row );
		}
	};

	const toggle = ( row ) =>
		'true' === row.getAttribute( 'aria-expanded' )
			? collapse( row )
			: expand( row );

	const collapseAll = () => {
		rows()
			.filter( ( row ) => 'true' === row.getAttribute( 'aria-expanded' ) )
			.forEach( ( row ) => {
				if ( row.isConnected ) {
					collapse( row );
				}
			} );
		if (
			! rows().some( ( row ) => '0' === row.getAttribute( 'tabindex' ) )
		) {
			setTabStop( rows()[ 0 ] );
		}
	};

	// The rows core printed, with the levels the server opened.
	rows().forEach( ( row ) => {
		place( row );
		template = template || ( isTreeRow( row ) ? row : null );
	} );
	if ( ! template ) {
		return null;
	}
	body.closest( 'table' ).setAttribute( 'role', 'treegrid' );

	rows().forEach( ( row ) => {
		const cell = row.querySelector( `.${ contract.CLASS_CELL }` );
		const toggleLink =
			cell && cell.querySelector( `a.${ contract.CLASS_TOGGLE }` );
		if ( toggleLink ) {
			const separator = toggleLink.nextElementSibling;
			if ( separator && separator.matches( '[aria-hidden="true"]' ) ) {
				separator.remove();
			}
			toggleLink.remove();
			addToggle( row, !! cell.dataset.open );
		}
	} );
	/**
	 * Takes a part the server printed in an opened row's cell out of it,
	 * with the separator before it.
	 *
	 * @param {Element} part The part.
	 */
	const takeOut = ( part ) => {
		const separator = part.previousElementSibling;
		if ( separator && separator.matches( '[aria-hidden="true"]' ) ) {
			separator.remove();
		}
		part.remove();
	};

	// The sentence on subpages the user can't view, "Show more" and the cap's sentence, printed in an opened row's cell, become rows under it.
	rows()
		.filter( ( row ) => 'true' === row.getAttribute( 'aria-expanded' ) )
		.forEach( ( row ) => {
			const cell = row.querySelector( `.${ contract.CLASS_CELL }` );
			const hidden = cell.querySelector( `.${ contract.CLASS_HIDDEN }` );
			if ( hidden ) {
				takeOut( hidden );
				addHidden( row );
			}
			const more = cell.querySelector(
				`a.${ contract.CLASS_MORE }, .${ contract.CLASS_CAPPED }`
			);
			if ( ! more ) {
				return;
			}
			takeOut( more );
			addMore(
				row,
				Number( more.dataset.page || 0 ),
				Number( cell.dataset.children || 0 ),
				'1' === cell.dataset.capped,
				more.matches( 'a' )
			);
		} );

	const first = rows()[ 0 ];
	if ( first ) {
		first.setAttribute( 'tabindex', '0' );
	}

	body.addEventListener( 'focusin', ( event ) => {
		const row = event.target.closest( 'tr' );
		if (
			row &&
			row.parentNode === body &&
			'0' !== row.getAttribute( 'tabindex' )
		) {
			setTabStop( row );
		}
	} );

	// What each key's action does to the row it was pressed on.
	const moves = {
		next: ( row ) => focus( row.nextElementSibling ),
		previous: ( row ) => focus( row.previousElementSibling ),
		first: () => focus( rows()[ 0 ] ),
		last: () => focus( rows()[ rows().length - 1 ] ),
		expand,
		child: ( row ) => focus( row.nextElementSibling ),
		collapse,
		parent: ( row ) => focus( parentOf( row ) ),
		stay: () => {},
	};

	body.addEventListener( 'keydown', ( event ) => {
		const row = keyRow( event, body );
		if ( ! row ) {
			return;
		}
		const next = row.nextElementSibling;
		const action = keyAction(
			event.key,
			isRTL(),
			row.getAttribute( 'aria-expanded' ),
			!! next && levelOf( next ) > levelOf( row )
		);
		if ( ! action ) {
			return;
		}
		moves[ action ]( row );
		event.preventDefault();
	} );

	return { expand, collapse, toggle, collapseAll, load };
}
