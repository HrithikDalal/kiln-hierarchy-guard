// @vitest-environment happy-dom
/**
 * Tests for opening the trash dialog and continuing the trash.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import config from '../../common/config';
import bindTrashGuard, { bulkTrash, rowTrash } from '../trash-guard';

const LIST = '/wp-admin/edit.php?post_type=page';

/**
 * Renders the Pages list with its search box, bulk actions, Filter button and
 * rows.
 *
 * @param {Object}   options         State of the screen.
 * @param {string}   options.action  Value of the top bulk action selector.
 * @param {string}   options.action2 Value of the bottom bulk action selector.
 * @param {number[]} options.ticked  IDs of the selected rows.
 */
function render( {
	action = 'trash',
	action2 = 'trash',
	ticked = [ 5 ],
} = {} ) {
	const rows = [
		{ id: 5, title: 'About', children: 4 },
		{ id: 6, title: 'Contact', children: 0 },
		// Page with more subpages than the cap.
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
	// In browsers, form.action returns the field named "action". happy-dom
	// doesn't support this.
	const top = window.document.getElementById( 'bulk-action-selector-top' );
	Object.defineProperty(
		window.document.getElementById( 'posts-filter' ),
		'action',
		{ get: () => top }
	);
	// happy-dom ignores the selected attribute when there are several
	// selectors.
	window.document.getElementById( 'bulk-action-selector-top' ).value = action;
	window.document.getElementById( 'bulk-action-selector-bottom' ).value =
		action2;
}

const form = () => window.document.getElementById( 'posts-filter' );
const byId = ( id ) => window.document.getElementById( id );

/**
 * Submits the list's form.
 *
 * @param {Element|null} submitter Button that submits the form, or null.
 * @return {boolean} Whether the submit was canceled.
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
 * Clicks a row's Trash link.
 *
 * @param {number} id     Post ID of the row.
 * @param {number} button Mouse button: 0 for main, 1 for middle, 2 for secondary.
 * @return {boolean} Whether the click was canceled.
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
 * Dispatches a pageshow event.
 *
 * @param {boolean} persisted Whether the page comes from the back/forward cache.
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
			selectedIds: [ 5 ],
			selected: 1,
			withChildren: 1,
			title: 'About',
			children: 4,
			capped: false,
			front: false,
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
			selectedIds: [ 7 ],
			selected: 1,
			withChildren: 1,
			title: 'Archive',
			children: 1000,
			capped: true,
			front: false,
			policy: 'keep',
		} );
	} );

	it( 'names every selected page, also one without subpages', () => {
		render( { ticked: [ 5, 6 ] } );
		const dialog = bulkTrash( window.document, form(), byId( 'doaction' ) );
		expect( dialog.ids ).toEqual( [ 5 ] );
		expect( dialog.selectedIds ).toEqual( [ 5, 6 ] );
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
			selectedIds: [ 5 ],
			selected: 1,
			withChildren: 1,
			title: 'About',
			children: 4,
			capped: false,
			front: false,
			policy: 'keep',
		} );
		expect(
			rowTrash(
				window.document,
				window.document.querySelector( '#post-7 .trash a' )
			).dialog
		).toEqual( {
			ids: [ 7 ],
			selectedIds: [ 7 ],
			selected: 1,
			withChildren: 1,
			title: 'Archive',
			children: 1000,
			capped: true,
			front: false,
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
		// Record the listeners, so that they can be removed after each test.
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
		// A capturing listener runs before the form's own listener.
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

	it( 'trashes without a policy when there is none to choose', () => {
		config.recorded = false;
		clickTrash( 5 );
		ask.mock.calls[ 0 ][ 0 ].onConfirm( 'keep' );
		expect( win.location.assign ).toHaveBeenLastCalledWith(
			'http://localhost/wp-admin/post.php?post=5&action=trash&_wpnonce=abc'
		);

		submit( byId( 'doaction' ) );
		ask.mock.calls[ 1 ][ 0 ].onConfirm( 'keep' );
		expect( win.location.assign ).toHaveBeenLastCalledWith(
			'http://localhost:3000/wp-admin/edit.php?s=&post_status=all&post_type=page&action=trash&post%5B%5D=5&action2=trash'
		);
		config.recorded = true;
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
