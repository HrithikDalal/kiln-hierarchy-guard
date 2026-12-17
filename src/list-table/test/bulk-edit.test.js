// @vitest-environment happy-dom
/**
 * The Bulk Edit warning before a new parent changes subpage URLs.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock( '@wordpress/a11y', () => ( { speak: vi.fn() } ) );

const { speak } = await import( '@wordpress/a11y' );
const { default: bindBulkEdit, updateBulkWarning } =
	await import( '../bulk-edit' );

/**
 * Core's list rows, each with its Hierarchy cell, which holds the row's
 * current parent, and its Bulk Edit form, open as core's setBulk() leaves
 * it.
 *
 * @param {Array<{id: number, children: number, status: string, checked: boolean, parent: number}>} rows Rows.
 */
function render( rows ) {
	window.document.body.innerHTML = `
		<table><thead><tr><td class="check-column"><input id="cb-select-all-1" type="checkbox"></td></tr></thead><tbody id="the-list">
			<tr id="bulk-edit" class="inline-editor"><td>
				<ul id="bulk-titles">${ rows
					.filter( ( row ) => row.checked )
					.map(
						( row ) =>
							`<li class="ntdelitem"><button type="button" id="_${ row.id }" class="button-link ntdelbutton">×</button></li>`
					)
					.join( '' ) }</ul>
				<select name="post_parent"><option value="-1">— No Change —</option><option value="0">Main Page (no parent)</option><option value="7">Company</option></select>
				<div class="submit inline-edit-save"><input type="submit" id="bulk_edit" value="Update"></div>
			</td></tr>
			${ rows
				.map(
					( row ) =>
						`<tr id="post-${ row.id }"><th><input type="checkbox" name="post[]" value="${ row.id }"${ row.checked ? ' checked' : '' }></th><td><span class="kiln-hierarchy-guard-cell" data-children="${ row.children }" data-capped="0" data-urls-change="${ 'publish' === row.status ? 1 : 0 }" data-parent="${ row.parent }"></span></td></tr>`
				)
				.join( '' ) }
		</tbody></table>`;
}

/**
 * Chooses a parent in the Bulk Edit form.
 *
 * @param {string} value Option value.
 */
function choose( value ) {
	window.document.querySelector( 'select[name="post_parent"]' ).value = value;
	updateBulkWarning( window.document );
}

const box = () =>
	window.document.getElementById( 'kiln-hierarchy-guard-bulk-edit' );

/**
 * Closes Bulk Edit, as core's revert() or a reload leaves it.
 */
const closeBulkEdit = () =>
	window.document
		.getElementById( 'bulk-edit' )
		.classList.remove( 'inline-editor' );

/**
 * The listeners a test's bindBulkEdit() added, removed after it, as the
 * screen binds once.
 *
 * @type {Array<Array>}
 */
let bound = [];

/**
 * Binds the warning as the screen does once the DOM is ready, on a window
 * with core's Quick Edit object, whose setBulk() opens Bulk Edit.
 *
 * @return {{setBulk: () => void}} Core's object, as bindBulkEdit() left it.
 */
function bind() {
	// Core's setBulk() marks the form it opens.
	const inline = {
		setBulk: vi.fn( () =>
			window.document
				.getElementById( 'bulk-edit' )
				.classList.add( 'inline-editor' )
		),
	};
	const win = {
		document: window.document,
		inlineEditPost: inline,
		addEventListener: ( ...args ) => {
			bound.push( [ window, ...args ] );
			window.addEventListener( ...args );
		},
	};
	const add = window.document.addEventListener.bind( window.document );
	vi.spyOn( window.document, 'addEventListener' ).mockImplementation(
		( ...args ) => {
			bound.push( [ window.document, ...args ] );
			add( ...args );
		}
	);
	bindBulkEdit( win );
	return inline;
}

afterEach( () => {
	vi.restoreAllMocks();
	bound.forEach( ( [ target, ...args ] ) =>
		target.removeEventListener( ...args )
	);
	bound = [];
} );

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

describe( 'the Bulk Edit warning', () => {
	beforeEach( () => {
		speak.mockClear();
		render( [
			{
				id: 1,
				children: 3,
				status: 'publish',
				checked: true,
				parent: 12,
			},
			{
				id: 2,
				children: 0,
				status: 'publish',
				checked: true,
				parent: 12,
			},
			{ id: 3, children: 5, status: 'draft', checked: true, parent: 12 },
			{
				id: 4,
				children: 2,
				status: 'publish',
				checked: false,
				parent: 12,
			},
			{
				id: 5,
				children: 1,
				status: 'publish',
				checked: true,
				parent: 12,
			},
		] );
	} );

	it( 'counts the selected published pages with subpages once a parent is chosen', () => {
		choose( '7' );

		expect( box().hidden ).toBe( false );
		expect( box().textContent ).toBe(
			'Saving will change the URLs of the pages it moves, and of the subpages under 2 of them. After you save, you’ll see the redirects to add.'
		);
		expect(
			window.document
				.querySelector( 'select[name="post_parent"]' )
				.getAttribute( 'aria-describedby' )
		).toBe( 'kiln-hierarchy-guard-bulk-edit' );
		expect( speak ).toHaveBeenCalledTimes( 1 );
		expect(
			box().parentNode.classList.contains( 'inline-edit-save' )
		).toBe( true );
		expect( box().className ).toBe(
			'notice notice-warning notice-alt inline kiln-hierarchy-guard-bulk-edit'
		);
	} );

	it( 'says nothing while the parent is left unchanged, or no selected page has subpages', () => {
		choose( '-1' );
		expect( box() ).toBeNull();

		choose( '7' );
		choose( '-1' );
		expect( box().hidden ).toBe( true );

		window.document
			.querySelectorAll( 'input[name="post[]"]' )
			.forEach( ( input ) => {
				input.checked = '2' === input.value;
			} );
		choose( '0' );
		expect( box().hidden ).toBe( true );
	} );

	it( 'says nothing when every selected page already has the chosen parent', () => {
		render( [
			{ id: 1, children: 3, status: 'publish', checked: true, parent: 7 },
			{ id: 5, children: 1, status: 'publish', checked: true, parent: 7 },
		] );

		choose( '7' );

		expect( box() ).toBeNull();
		expect( speak ).not.toHaveBeenCalled();
	} );

	it( 'counts only the selected pages whose parent changes', () => {
		render( [
			{ id: 1, children: 3, status: 'publish', checked: true, parent: 0 },
			{ id: 5, children: 1, status: 'publish', checked: true, parent: 7 },
			{ id: 6, children: 4, status: 'publish', checked: true, parent: 7 },
		] );

		choose( '0' );
		expect( box().textContent ).toContain( 'under 2 of them' );

		choose( '7' );
		expect( box().textContent ).toContain( 'under 1 of them' );
	} );

	it( 'leaves out a selected page chosen as its own parent, which core skips', () => {
		render( [
			{ id: 7, children: 3, status: 'publish', checked: true, parent: 0 },
			{ id: 5, children: 1, status: 'publish', checked: true, parent: 0 },
		] );

		choose( '7' );

		expect( box().textContent ).toContain( 'under 1 of them' );
	} );

	it( 'counts again when core removes a page from the selection with its × button', () => {
		bind();
		choose( '7' );
		const button = window.document.getElementById( '_5' );
		// What core's own handler on the button does before the click reaches the document.
		button.addEventListener( 'click', () => {
			window.document.querySelector( 'input[value="5"]' ).checked = false;
			button.parentNode.remove();
		} );

		button.dispatchEvent(
			new window.MouseEvent( 'click', { bubbles: true } )
		);

		expect( box().textContent ).toContain( 'under 1 of them' );
	} );

	it( 'counts again when a row is ticked while Bulk Edit is open', () => {
		bind();
		choose( '7' );
		const row = window.document.querySelector( 'input[value="4"]' );
		row.checked = true;

		row.dispatchEvent( new window.Event( 'change', { bubbles: true } ) );

		expect( box().textContent ).toContain( 'under 3 of them' );
	} );

	it( 'counts again when every row is ticked with the select-all box', () => {
		bind();
		choose( '7' );
		const all = window.document.getElementById( 'cb-select-all-1' );
		// What core's own handler on the box does before its change event.
		all.checked = true;
		window.document
			.querySelectorAll( 'input[name="post[]"]' )
			.forEach( ( input ) => {
				input.checked = true;
			} );

		all.dispatchEvent( new window.Event( 'change', { bubbles: true } ) );

		expect( box().textContent ).toContain( 'under 3 of them' );
	} );

	it( 'speaks again only when the sentence changes', () => {
		choose( '7' );
		choose( '0' );
		expect( speak ).toHaveBeenCalledTimes( 1 );

		window.document.querySelector( 'input[value="5"]' ).checked = false;
		choose( '0' );
		expect( speak ).toHaveBeenCalledTimes( 2 );
		expect( box().textContent ).toContain( 'under 1 of them' );
	} );

	it( 'shows the warning when Bulk Edit opens on a parent and ticks the browser kept, and says it', () => {
		const field = window.document.querySelector(
			'select[name="post_parent"]'
		);
		closeBulkEdit();
		const inline = bind();
		// A reload in a browser that restores fields: Company is still chosen, the pages still ticked.
		field.value = '7';
		speak.mockClear();

		inline.setBulk();

		expect( box().hidden ).toBe( false );
		expect( box().textContent ).toContain( 'under 2 of them' );
		expect( field.getAttribute( 'aria-describedby' ) ).toBe(
			'kiln-hierarchy-guard-bulk-edit'
		);
		expect( speak ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'reads the form once the page loads, saying nothing while Bulk Edit is closed', () => {
		closeBulkEdit();
		window.document.querySelector( 'select[name="post_parent"]' ).value =
			'7';

		const inline = bind();

		expect( box().textContent ).toContain( 'under 2 of them' );
		expect( speak ).not.toHaveBeenCalled();

		inline.setBulk();
		expect( speak ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'reads the form again when the page is shown again, from the back/forward cache or not', () => {
		closeBulkEdit();
		bind();
		const field = window.document.querySelector(
			'select[name="post_parent"]'
		);

		field.value = '7';
		pageshow( true );
		expect( box().textContent ).toContain( 'under 2 of them' );

		field.value = '-1';
		pageshow( false );
		expect( box().hidden ).toBe( true );
		expect( speak ).not.toHaveBeenCalled();
	} );

	it( 'says nothing while Bulk Edit is closed, whatever is ticked', () => {
		closeBulkEdit();
		bind();
		// Company kept from a reload, or chosen before Bulk Edit was cancelled.
		window.document.querySelector( 'select[name="post_parent"]' ).value =
			'7';
		const row = window.document.querySelector( 'input[value="4"]' );
		row.checked = true;

		row.dispatchEvent( new window.Event( 'change', { bubbles: true } ) );

		expect( box().textContent ).toContain( 'under 3 of them' );
		expect( speak ).not.toHaveBeenCalled();
	} );
} );
