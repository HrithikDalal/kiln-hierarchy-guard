/**
 * Tree grid on core's list table, with toggles, keyboard navigation, and
 * subpages that are loaded in pages.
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
 * Returns the icon of a closed toggle for the text direction.
 *
 * @return {string} Dashicon class.
 */
const closed = () => ( isRTL() ? LEFT : RIGHT );

/**
 * Returns the level of a row, from 1. Status rows have no aria-level, so that
 * they aren't announced as pages; their data-level starts at 0.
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
 * Returns the post ID of a row, or 0 for a status row.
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
 * Returns all rows below a row that belong to it.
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
 * Returns the row of the parent page, or null at the top level.
 *
 * @param {HTMLTableRowElement} row Row.
 * @return {HTMLTableRowElement|null} Row, or null.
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
 * Returns the page title from a row's Hierarchy cell.
 *
 * @param {HTMLTableRowElement} row Row.
 * @return {string} Title.
 */
function titleOf( row ) {
	const cell = row.querySelector( `.${ contract.CLASS_CELL }` );
	return cell ? cell.dataset.title : '';
}

/**
 * Returns the row for a key press on a row, its toggle or its status row. Null
 * for other elements, and for keys pressed with Alt, Control or Command, which
 * browsers use.
 *
 * @param {KeyboardEvent}           event Keyboard event.
 * @param {HTMLTableSectionElement} body  Table body.
 * @return {HTMLTableRowElement|null} Row, or null.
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
 * Returns the action of a key in the tree grid. The left and right arrows are
 * swapped in right-to-left languages.
 *
 * @param {string}      key        Key.
 * @param {boolean}     rtl        Whether the text direction is right to left.
 * @param {string|null} expanded   Value of the row's aria-expanded attribute, or null without subpages.
 * @param {boolean}     childBelow Whether the next row is a subpage of the row.
 * @return {string} next, previous, first, last, expand, child, collapse, parent or stay. An empty string for other keys.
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
 * Returns the action of the left and right arrow keys, for left-to-right text.
 *
 * @param {string}      key        Key.
 * @param {string|null} expanded   Value of the row's aria-expanded attribute, or null without subpages.
 * @param {boolean}     childBelow Whether the next row is a subpage of the row.
 * @return {string} Action, or an empty string for other keys.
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
 * Creates the tree grid on a list table.
 *
 * @param {Object}                                        args               Arguments.
 * @param {HTMLTableSectionElement}                       args.body          Table body.
 * @param {HTMLElement}                                   args.data          Element with the view's post type and URL in data attributes.
 * @param {number}                                        args.cap           Count cap.
 * @param {(id: number, page: number) => Promise<Object>} args.fetchChildren Loads one page of a page's subpages.
 * @return {Object|null} Functions of the tree, or null when the table has no pages.
 */
export function createTree( { body, data, cap, fetchChildren } ) {
	const doc = body.ownerDocument;
	// Running request of each opened row.
	const pending = new Map();
	// Number of times each row was closed.
	const opens = new WeakMap();
	let template = null;

	const rows = () =>
		Array.from( body.children ).filter( ( node ) => 'TR' === node.tagName );
	const isTreeRow = ( row ) => idOf( row ) > 0;

	/**
	 * Makes a row the only one that the Tab key reaches.
	 *
	 * @param {HTMLTableRowElement} row Row.
	 */
	const setTabStop = ( row ) =>
		rows().forEach( ( other ) =>
			other.setAttribute( 'tabindex', other === row ? '0' : '-1' )
		);

	/**
	 * Moves the focus to a row.
	 *
	 * @param {HTMLTableRowElement|null} row Row, or null.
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
	 * Adds a toggle button before a row's title.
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
		const heading = cell.querySelector( 'strong' ) || cell;
		heading.insertBefore( button, heading.firstChild );
		setOpen( row, open );
	};

	/**
	 * Counts the displayed direct subpages of a row.
	 *
	 * @param {HTMLTableRowElement} row Row.
	 * @return {number} Number of subpages.
	 */
	const shownUnder = ( row ) =>
		descendantsOf( row ).filter(
			( other ) =>
				isTreeRow( other ) && levelOf( other ) === levelOf( row ) + 1
		).length;

	/**
	 * Returns the last row that belongs to a row, or the row itself.
	 *
	 * @param {HTMLTableRowElement} row Row.
	 * @return {HTMLTableRowElement} Row.
	 */
	const lastOf = ( row ) => {
		const under = descendantsOf( row );
		return under.length ? under[ under.length - 1 ] : row;
	};

	/**
	 * Adds a status row below an opened row.
	 *
	 * @param {HTMLTableRowElement} row Opened row.
	 * @return {{row: HTMLTableRowElement, cell: HTMLTableCellElement}} The status row and its cell.
	 */
	const addStatus = ( row ) => {
		const status = statusRow( template, idOf( row ), levelOf( row ) );
		status.row.setAttribute( 'tabindex', '-1' );
		lastOf( row ).after( status.row );
		return status;
	};

	/**
	 * Returns the "You can't view these subpages" notice of an opened row.
	 *
	 * @param {HTMLTableRowElement} row Opened row.
	 * @return {HTMLTableRowElement|undefined} Row of the notice, if any.
	 */
	const noticeOf = ( row ) =>
		descendantsOf( row ).find(
			( other ) =>
				other.classList.contains( contract.CLASS_HIDDEN ) &&
				other.dataset.parent === String( idOf( row ) )
		);

	/**
	 * Adds the "You can't view these subpages" notice below an opened row,
	 * unless it exists.
	 *
	 * @param {HTMLTableRowElement} row Opened row.
	 * @return {HTMLTableRowElement} Row of the notice.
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
	 * Adds a "Show more" row below an opened row, or a sentence about the cap
	 * when there are no more pages.
	 *
	 * @param {HTMLTableRowElement} row     Opened row.
	 * @param {number}              next    Next page number.
	 * @param {number}              total   Number of subpages up to the cap.
	 * @param {boolean}             capped  Whether there are more subpages than the cap.
	 * @param {boolean}             hasMore Whether there is a next page.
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
	 * Displays an error with a "Try again" button in a status row. The focus
	 * moves only if it is still where the request started.
	 *
	 * @param {HTMLTableRowElement}                                    row     Opened row.
	 * @param {number}                                                 page    Page number of the request.
	 * @param {{row: HTMLTableRowElement, cell: HTMLTableCellElement}} status  The status row and its cell.
	 * @param {Element|null}                                           started Element that had the focus when the request started.
	 */
	const failed = ( row, page, status, started = null ) => {
		// Clicking a button doesn't focus it in every browser, so the focus can
		// be on the body.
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
	 * Sets the ARIA attributes for a row's position in the tree grid.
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
	 * Displays and announces "Loading subpages…".
	 *
	 * @param {Node} node Node whose text is replaced.
	 */
	const sayLoading = ( node ) => {
		const text = __( 'Loading subpages…', 'kiln-hierarchy-guard' );
		node.textContent = text;
		speak( text, 'polite' );
	};

	/**
	 * Adds a "Loading subpages…" row below an opened row.
	 *
	 * @param {HTMLTableRowElement} row Opened row.
	 * @return {{row: HTMLTableRowElement, cell: HTMLTableCellElement}} The status row and its cell.
	 */
	const addLoading = ( row ) => {
		const status = addStatus( row );
		status.row.setAttribute( 'aria-busy', 'true' );
		sayLoading( status.cell );
		return status;
	};

	/**
	 * Updates the number of subpages in a row's Hierarchy cell.
	 *
	 * @param {HTMLTableRowElement} row    The row.
	 * @param {number}              total  Number of subpages up to the cap.
	 * @param {boolean}             capped Whether there are more subpages than the cap.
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
			const text = count.querySelector( 'span' );
			const label = viewSubpagesLabel( total, capped, titleOf( row ) );
			text.textContent = subpagesLabel( total, capped );
			text.title = label;
			count.setAttribute( 'aria-label', label );
		}
	};

	/**
	 * Removes the toggle of a row.
	 *
	 * @param {HTMLTableRowElement} row The row.
	 * @return {boolean} Whether the toggle had the focus.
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
	 * Removes the "View subpages" row action, and the separator before it when
	 * it is the last action.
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

	const noSubpages = () => __( 'No subpages', 'kiln-hierarchy-guard' );

	/**
	 * Changes a Hierarchy cell to "No subpages".
	 *
	 * @param {HTMLElement|null} cell Cell, or null.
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
		text.textContent = noSubpages();
		cell.replaceChildren( dash, text );
	};

	/**
	 * Moves the focus or the tab stop to a row, after the element that had it
	 * was removed.
	 *
	 * @param {HTMLTableRowElement} row      The row.
	 * @param {boolean}             hadFocus Whether the removed element had the focus.
	 * @param {boolean}             hadStop  Whether the removed element was the tab stop.
	 */
	const restoreFocus = ( row, hadFocus, hadStop ) => {
		if ( hadFocus ) {
			focus( row );
		} else if ( hadStop ) {
			setTabStop( row );
		}
	};

	/**
	 * Changes a row to a page without subpages.
	 *
	 * @param {HTMLTableRowElement} row      The row.
	 * @param {boolean}             hadFocus Whether a removed row had the focus.
	 * @param {boolean}             hadStop  Whether a removed row was the tab stop.
	 */
	const showEmpty = ( row, hadFocus, hadStop ) => {
		const lost = dropToggle( row ) || hadFocus;
		dropSubpagesAction( row );
		emptyCell( row.querySelector( `.${ contract.CLASS_CELL }` ) );
		restoreFocus( row, lost, hadStop );
		speak( noSubpages(), 'polite' );
	};

	/**
	 * Replaces a status row with a loaded page of subpages, and updates the
	 * number of subpages.
	 *
	 * @param {HTMLTableRowElement}                                    row       Opened row.
	 * @param {number}                                                 page      Page number.
	 * @param {Object}                                                 result    Response of the REST route.
	 * @param {{row: HTMLTableRowElement, cell: HTMLTableCellElement}} status    The status row and its cell.
	 * @param {boolean}                                                moveFocus Whether to move the focus to the first new row.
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
		speak(
			treeShownLine(
				shownUnder( row ),
				result.children_total,
				result.children_capped
			),
			'polite'
		);
		restoreFocus( first || notice || row, moveFocus || hadFocus, hadStop );
	};

	/**
	 * Adds loaded subpages below a row. Subpages that are already displayed are
	 * skipped.
	 *
	 * @param {HTMLTableRowElement} row    Opened row.
	 * @param {number}              page   Page number.
	 * @param {Object}              result Response of the REST route.
	 * @return {HTMLTableRowElement|null} The first new row, or null.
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
				return;
			}
			const node = childRow( template, child, {
				level: levelOf( row ),
				parent: id,
				parentTitle: result.child_of,
				page,
				position: child.position,
				setsize: child.setsize,
				place: data.dataset.place,
				type: data.dataset.type,
				texts: result.texts,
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
	 * Adds or removes the "You can't view these subpages" notice. No notice is
	 * added when the page is past the last subpage.
	 *
	 * @param {HTMLTableRowElement}      row    Opened row.
	 * @param {number}                   page   Page number.
	 * @param {Object}                   result Response of the REST route.
	 * @param {HTMLTableRowElement|null} first  The first new row, or null.
	 * @return {HTMLTableRowElement|null} Row of the notice, or null.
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
	 * Loads one page of a row's subpages. While a request is running, its
	 * promise is returned instead.
	 *
	 * @param {HTMLTableRowElement}                                         row       Opened row.
	 * @param {number}                                                      page      Page number.
	 * @param {boolean}                                                     moveFocus Whether to move the focus to the first new row.
	 * @param {{row: HTMLTableRowElement, cell: HTMLTableCellElement}|null} reuse     Status row to reuse while loading, or null.
	 * @return {Promise<void>} Resolves when the subpages are displayed.
	 */
	const load = ( row, page, moveFocus = false, reuse = null ) => {
		if ( pending.has( row ) ) {
			return pending.get( row ).promise;
		}
		let status = reuse;
		if ( status ) {
			status.row.setAttribute( 'aria-busy', 'true' );
			// The text beside the button: after "Show more", before "Try again".
			sayLoading(
				status.cell.querySelector( 'span:last-child' ) ||
					status.cell.firstChild
			);
		} else {
			status = addLoading( row );
		}
		const entry = {
			status,
			page,
			open: opens.get( row ) || 0,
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
	 * Displays the result of a request, unless the row was closed in the
	 * meantime.
	 *
	 * @param {HTMLTableRowElement} row       Opened row.
	 * @param {Object}              entry     The request: its status row, page number, the row's close count, and the element that had the focus.
	 * @param {Object|null}         result    Response of the REST route, or null when the request failed.
	 * @param {boolean}             moveFocus Whether to move the focus to the first new row.
	 * @return {Promise<void>|undefined} Promise of a new request, if one was started.
	 */
	const settle = ( row, entry, result, moveFocus ) => {
		pending.delete( row );
		const { status, page } = entry;
		if (
			! row.isConnected ||
			'true' !== row.getAttribute( 'aria-expanded' )
		) {
			// The row was closed or removed.
			status.row.remove();
			return;
		}
		if ( entry.open !== ( opens.get( row ) || 0 ) && page > 1 ) {
			// The row was closed and opened while a later page was loading, so
			// start with the first page.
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
			// Wait for the request that is already running.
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
		speak(
			__( 'All subpages are hidden.', 'kiln-hierarchy-guard' ),
			'polite'
		);
	};

	// Rows printed by the server.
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
			toggleLink.remove();
			addToggle( row, !! cell.dataset.open );
		}
	} );
	/**
	 * Removes an element from a Hierarchy cell, and the separator before it.
	 *
	 * @param {Element} part Element.
	 */
	const takeOut = ( part ) => {
		const separator = part.previousElementSibling;
		if ( separator && separator.matches( '[aria-hidden="true"]' ) ) {
			separator.remove();
		}
		part.remove();
	};

	// Move the notice, "Show more" and the sentence about the cap from the
	// cells of opened rows into rows of their own.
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

	// Function for each keyboard action.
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
