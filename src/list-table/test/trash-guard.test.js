// @vitest-environment happy-dom
/**
 * When the list asks before a trash, and what Confirm and the page's return
 * from the back/forward cache do.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import config from '../../common/config';
import bindTrashGuard, { bulkTrash, rowTrash } from '../trash-guard';

const LIST = '/wp-admin/edit.php?post_type=page';

/**
 * Core's Pages list as edit.php prints it: the search box first, then the
 * bulk selectors and their Apply buttons, Filter, the rows with their Trash
 * links and Hierarchy cells, and the bottom selector.
 *
 * @param {Object}   options         The screen's state.
 * @param {string}   options.action  The top selector's value.
 * @param {string}   options.action2 The bottom selector's value.
 * @param {number[]} options.ticked  The rows ticked.
 */
function render( {
	action = 'trash',
	action2 = 'trash',
	ticked = [ 5 ],
} = {} ) {
	const rows = [
		{ id: 5, title: 'About', children: 4 },
		{ id: 6, title: 'Contact', children: 0 },
		// More than 1,000 subpages: the cell says 1,000 and that more exist, as the list prints a row past the cap.
		{ id: 7, title: 'Archive', children: 1000, capped: true },
	];
	const options = ( value ) =>
		[ '-1', 'edit', 'trash' ]
			.map(
				( option ) =>
					`<option value="${ option }"${
						option === value ? ' selected' : ''
					}>${ option }</option>`
			)
			.join( '' );
	window.document.body.innerHTML = `
		<form id="posts-filter" method="get">
			<p class="search-box"><input type="search" id="post-search-input" name="s" value=""><input type="submit" id="search-submit" class="button" value="Search Pages"></p>
			<input type="hidden" name="post_status" value="all">
			<input type="hidden" name="post_type" value="page">
			<div class="tablenav top">
				<select name="action" id="bulk-action-selector-top">${ options( action ) }</select>
				<input type="submit" id="doaction" class="button action" value="Apply">
				<input type="submit" name="filter_action" id="post-query-submit" class="button" value="Filter">
			</div>
			<table><tbody id="the-list">${ rows
				.map(
					( row ) =>
						`<tr id="post-${ row.id }"><th class="check-column"><input type="checkbox" name="post[]" value="${ row.id }"${
							ticked.includes( row.id ) ? ' checked' : ''
						}></th><td class="column-title"><strong><a class="row-title" href="#">${ row.title }</a></strong><div class="row-actions"><span class="edit"><a href="post.php?post=${ row.id }&amp;action=edit">Edit</a> | </span><span class="trash"><a href="http://localhost/wp-admin/post.php?post=${ row.id }&amp;action=trash&amp;_wpnonce=abc" class="submitdelete">Trash</a></span></div></td><td><span class="kiln-hierarchy-guard-cell" data-children="${ row.children }" data-capped="${
							row.capped ? 1 : 0
						}" data-policy="keep" data-title="${ row.title }"></span></td></tr>`
				)
				.join( '' ) }</tbody></table>
			<div class="tablenav bottom">
				<select name="action2" id="bulk-action-selector-bottom">${ options( action2 ) }</select>
				<input type="submit" id="doaction2" class="button action" value="Apply">
			</div>
		</form>`;
	// In a browser, form.action is the form's field named action, the top selector: happy-dom doesn't do that.
	const top = window.document.getElementById( 'bulk-action-selector-top' );
	Object.defineProperty(
		window.document.getElementById( 'posts-filter' ),
		'action',
		{ get: () => top }
	);
	// Set as the browser keeps them: happy-dom misreads a selected option among several selects.
	window.document.getElementById( 'bulk-action-selector-top' ).value = action;
	window.document.getElementById( 'bulk-action-selector-bottom' ).value =
		action2;
}

const form = () => window.document.getElementById( 'posts-filter' );
const byId = ( id ) => window.document.getElementById( id );

/**
 * Submits the list's form as the browser does, through a button or with
 * none, and says whether the submit was stopped.
 *
 * @param {Element|null} submitter The button, or null.
 * @return {boolean} Whether it was stopped.
 */
function submit( submitter ) {
	const event = new window.SubmitEvent( 'submit', {
		bubbles: true,
		cancelable: true,
		submitter,
	} );
	form().dispatchEvent( event );
	return event.defaultPrevented;
}

/**
 * Clicks the row's Trash link with a mouse button, as the browser fires it:
 * the main button's click, or another button's auxclick.
 *
 * @param {number} id     The row.
 * @param {number} button The button: 0 main, 1 middle, 2 secondary.
 * @return {boolean} Whether the click was stopped.
 */
function clickTrash( id, button = 0 ) {
	const link = window.document.querySelector( `#post-${ id } .trash a` );
	const event = new window.MouseEvent( 0 === button ? 'click' : 'auxclick', {
		bubbles: true,
		cancelable: true,
		button,
	} );
	link.dispatchEvent( event );
	return event.defaultPrevented;
}

/**
 * The page coming back: from the back/forward cache when persisted.
 *
 * @param {boolean} persisted Whether it came from the cache.
 */
function pageshow( persisted ) {
	const event = new window.Event( 'pageshow' );
	Object.defineProperty( event, 'persisted', { value: persisted } );
	window.dispatchEvent( event );
}

describe( 'the bulk Trash', () => {
	afterEach( () => {
		config.policy = undefined;
	} );

	it( 'asks for a selection with a page that has subpages, from either Apply button', () => {
		render();
		const dialog = bulkTrash( window.document, form(), byId( 'doaction' ) );
		expect( dialog ).toEqual( {
			ids: [ 5 ],
			selected: 1,
			withChildren: 1,
			title: 'About',
			children: 4,
			capped: false,
			policy: 'keep',
		} );
		expect(
			bulkTrash( window.document, form(), byId( 'doaction2' ) )
		).not.toBeNull();
	} );

	it( 'states one selected page past the cap as its row says', () => {
		render( { ticked: [ 7 ] } );
		expect(
			bulkTrash( window.document, form(), byId( 'doaction' ) )
		).toEqual( {
			ids: [ 7 ],
			selected: 1,
			withChildren: 1,
			title: 'Archive',
			children: 1000,
			capped: true,
			policy: 'keep',
		} );
	} );

	it( 'asks whatever submits the form: Enter in the search box or the page number, or no button', () => {
		render();
		expect(
			bulkTrash( window.document, form(), byId( 'search-submit' ) )
		).not.toBeNull();
		expect( bulkTrash( window.document, form(), null ) ).not.toBeNull();
	} );

	it( 'reads the action as core does: the top selector only', () => {
		render( { action: '-1', action2: 'trash' } );
		expect(
			bulkTrash( window.document, form(), byId( 'doaction2' ) )
		).toBeNull();
	} );

	it( 'asks nothing for Filter, another action, or a selection without subpages', () => {
		render();
		expect(
			bulkTrash( window.document, form(), byId( 'post-query-submit' ) )
		).toBeNull();
		render( { action: 'edit', action2: 'edit' } );
		expect(
			bulkTrash( window.document, form(), byId( 'doaction' ) )
		).toBeNull();
		render( { ticked: [ 6 ] } );
		expect(
			bulkTrash( window.document, form(), byId( 'doaction' ) )
		).toBeNull();
	} );
} );

describe( 'the row’s Trash link', () => {
	it( 'asks for a page with subpages, with the row’s facts', () => {
		render();
		const trash = rowTrash(
			window.document,
			window.document.querySelector( '#post-5 .trash a' )
		);
		expect( trash.dialog ).toEqual( {
			ids: [ 5 ],
			selected: 1,
			withChildren: 1,
			title: 'About',
			children: 4,
			capped: false,
			policy: 'keep',
		} );
		expect(
			rowTrash(
				window.document,
				window.document.querySelector( '#post-7 .trash a' )
			).dialog
		).toEqual( {
			ids: [ 7 ],
			selected: 1,
			withChildren: 1,
			title: 'Archive',
			children: 1000,
			capped: true,
			policy: 'keep',
		} );
		expect(
			rowTrash(
				window.document,
				window.document.querySelector( '#post-6 .trash a' )
			)
		).toBeNull();
		expect(
			rowTrash(
				window.document,
				window.document.querySelector( '#post-5 .edit a' )
			)
		).toBeNull();
	} );
} );

describe( 'the guard on the screen', () => {
	let ask;
	let close;
	let win;
	let bound;

	beforeEach( () => {
		window.history.replaceState( null, '', LIST );
		render();
		close = vi.fn();
		ask = vi.fn( () => close );
		win = {
			document: window.document,
			location: { assign: vi.fn() },
			addEventListener: ( ...args ) => window.addEventListener( ...args ),
		};
		// Each test binds once, as the screen does: the listeners it adds go after it.
		bound = [];
		for ( const target of [ window, window.document ] ) {
			const add = target.addEventListener.bind( target );
			vi.spyOn( target, 'addEventListener' ).mockImplementation(
				( ...args ) => {
					bound.push( [ target, ...args ] );
					add( ...args );
				}
			);
		}
		bindTrashGuard( win, ask );
	} );

	afterEach( () => {
		vi.restoreAllMocks();
		bound.forEach( ( [ target, ...args ] ) =>
			target.removeEventListener( ...args )
		);
		window.document.body.innerHTML = '';
	} );

	it( 'opens the dialog for Enter in the search box, and the submit waits for it', () => {
		expect( submit( byId( 'search-submit' ) ) ).toBe( true );
		expect( ask ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'opens the dialog before a middle-click opens the Trash link in a new tab', () => {
		expect( clickTrash( 5, 1 ) ).toBe( true );
		expect( ask ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'asks nothing for a click another handler already took', () => {
		window.document
			.querySelector( '#post-5 .trash a' )
			.addEventListener( 'click', ( event ) => event.preventDefault() );

		clickTrash( 5 );

		expect( ask ).not.toHaveBeenCalled();
	} );

	it( 'asks nothing for a submit another handler already stopped', () => {
		// A capturing listener on the document runs before the form's own.
		const stop = ( event ) => event.preventDefault();
		window.document.addEventListener( 'submit', stop, true );

		submit( byId( 'doaction' ) );
		window.document.removeEventListener( 'submit', stop, true );

		expect( ask ).not.toHaveBeenCalled();
	} );

	it( 'asks nothing for the secondary button, which opens a menu', () => {
		expect( clickTrash( 5, 2 ) ).toBe( false );
		expect( ask ).not.toHaveBeenCalled();
	} );

	it( 'trashes from the row with the policy stated', () => {
		clickTrash( 5 );
		ask.mock.calls[ 0 ][ 0 ].onConfirm( 'reparent' );
		expect( win.location.assign ).toHaveBeenCalledWith(
			'http://localhost/wp-admin/post.php?post=5&action=trash&_wpnonce=abc&kiln_hierarchy_guard_policy=reparent'
		);
	} );

	it( 'trashes the selection with the form’s fields and the policy stated, and leaves the form as it was', () => {
		submit( byId( 'doaction' ) );
		ask.mock.calls[ 0 ][ 0 ].onConfirm( 'trash_children' );
		expect( win.location.assign ).toHaveBeenCalledWith(
			'http://localhost:3000/wp-admin/edit.php?s=&post_status=all&post_type=page&action=trash&post%5B%5D=5&action2=trash&kiln_hierarchy_guard_policy=trash_children'
		);
		expect(
			form().querySelectorAll( '[name="kiln_hierarchy_guard_policy"]' )
		).toHaveLength( 0 );
	} );

	it( 'closes the dialog when the page comes back from the back/forward cache', () => {
		submit( byId( 'doaction' ) );
		pageshow( false );
		expect( close ).not.toHaveBeenCalled();
		pageshow( true );
		expect( close ).toHaveBeenCalledTimes( 1 );
		pageshow( true );
		expect( close ).toHaveBeenCalledTimes( 1 );
	} );
} );
