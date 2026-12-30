// @vitest-environment happy-dom
/**
 * Tests for the Bulk Edit warning.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock( '@wordpress/a11y', () => ( { speak: vi.fn() } ) );

const { speak } = await import( '@wordpress/a11y' );
const { default: config } = await import( '../../common/config' );
const { default: bindBulkEdit, updateBulkWarning } =
	await import( '../bulk-edit' );

/**
 * Renders a list table with an open Bulk Edit form.
 *
 * @param {Array<{id: number, children: number, status: string, checked: boolean, parent: number, front?: string, frontOnly?: boolean, subpagesOnly?: boolean}>} rows Rows.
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
						`<tr id="post-${ row.id }"><th><input type="checkbox" name="post[]" value="${ row.id }"${ row.checked ? ' checked' : '' }></th><td><span class="kiln-hierarchy-guard-cell" data-children="${ row.children }" data-capped="0" data-urls-change="${ 'publish' === row.status ? 1 : 0 }" data-subpages-only="${ 'private' === row.status || row.subpagesOnly ? 1 : 0 }" data-parent="${ row.parent }"${ row.front ? ` data-front="${ row.front }"` : '' }${ row.frontOnly ? ' data-front-only="1"' : '' }></span></td></tr>`
				)
				.join( '' ) }
		</tbody></table>`;
}

/**
 * Selects a parent in the Bulk Edit form.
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
 * Closes the Bulk Edit form.
 */
const closeBulkEdit = () =>
	window.document
		.getElementById( 'bulk-edit' )
		.classList.remove( 'inline-editor' );

/**
 * Listeners added by bindBulkEdit(), removed after each test.
 *
 * @type {Array<Array>}
 */
let bound = [];

/**
 * Binds the warning to a window with a stub of core's inlineEditPost.
 *
 * @return {{setBulk: () => void}} The stub, with setBulk() replaced by bindBulkEdit().
 */
function bind() {
	// Opens the form like core's setBulk().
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
 * Dispatches a pageshow event.
 *
 * @param {boolean} persisted Whether the page comes from the back/forward cache.
 */
function pageshow( persisted ) {
	const event = new window.Event( 'pageshow' );
	Object.defineProperty( event, 'persisted', { value: persisted } );
	window.dispatchEvent( event );
}

describe( 'the Bulk Edit warning when old URLs aren’t recorded', () => {
	afterEach( () => {
		config.recorded = true;
	} );

	it( 'says that links may stop working', () => {
		config.recorded = false;
		render( [
			{ id: 1, children: 3, status: 'publish', checked: true, parent: 0 },
		] );
		choose( '7' );

		expect( box().textContent ).toBe(
			'Saving will change the URLs of the pages you’re moving, and of the subpages under 1 of them. Links to the old URLs may stop working.'
		);
	} );
} );

describe( 'the Bulk Edit warning about private pages', () => {
	const row = ( id, status, children ) => ( {
		id,
		children,
		status,
		checked: true,
		parent: 0,
	} );

	it( 'names only their subpages', () => {
		render( [ row( 1, 'private', 3 ), row( 2, 'draft', 0 ) ] );
		choose( '7' );
		expect( box().textContent ).toBe(
			'Saving will change the URLs of the subpages under 1 of the pages you’re moving. After you save, you’ll get a list of the redirects to add.'
		);
	} );

	it( 'adds an element with each text, for scripts that watch the list', async () => {
		render( [ row( 1, 'private', 3 ), row( 2, 'draft', 0 ) ] );
		choose( '7' );
		choose( '-1' );
		const added = [];
		const observer = new window.MutationObserver( ( records ) =>
			added.push(
				...records.flatMap( ( record ) => [ ...record.addedNodes ] )
			)
		);
		observer.observe( box(), { childList: true, subtree: true } );
		window.document.querySelector(
			'#post-2 .kiln-hierarchy-guard-cell'
		).dataset.urlsChange = '1';
		choose( '7' );
		choose( '7' );
		await new Promise( ( resolve ) => window.setTimeout( resolve, 0 ) );
		observer.disconnect();

		expect( added.map( ( node ) => node.nodeName ) ).toEqual( [ 'P' ] );
	} );

	it( 'names the pages too when a published page is among them', () => {
		render( [ row( 1, 'private', 3 ), row( 2, 'publish', 0 ) ] );
		choose( '7' );
		expect( box().textContent ).toContain(
			'the URLs of the pages you’re moving, and of the subpages under 1 of them.'
		);
	} );
} );

describe( 'the Bulk Edit warning about the front page', () => {
	const row = ( id, fields = {} ) => ( {
		id,
		children: 0,
		status: 'publish',
		checked: true,
		parent: 12,
		...fields,
	} );
	const kept = 'The front page’s URL stays the same.';

	it.each( [
		[ 'is below a moved page', { children: 2, front: 'below' }, true ],
		[ 'is a moved page', { front: 'self' }, true ],
		[ 'isn’t selected', { front: 'self', checked: false }, false ],
		[ 'is there already', { front: 'self', parent: 7 }, false ],
		[ 'is the chosen parent', { id: 7, front: 'self' }, false ],
	] )( 'says that it keeps its URL when it %s', ( name, fields, says ) => {
		render( [ row( 1, { children: 3 } ), row( 2, fields ) ] );
		choose( '7' );

		expect( box().hidden ).toBe( false );
		expect( box().textContent.endsWith( kept ) ).toBe( says );
	} );

	it( 'names only the subpages when the front page is the only moved page', () => {
		render( [
			row( 1, { children: 3, front: 'self', subpagesOnly: true } ),
		] );
		choose( '7' );

		expect( box().textContent ).toMatch(
			/^Saving will change the URLs of the subpages under 1 of the pages you’re moving\. .* The front page’s URL stays the same\.$/
		);
	} );

	it( 'leaves out the front page without published subpages', () => {
		const front = { children: 3, front: 'self' };
		render( [ row( 1, front ) ] );
		choose( '7' );
		expect( box() ).toBe( null );

		render( [ row( 1, front ), row( 2, { children: 3 } ) ] );
		choose( '7' );
		expect( box().textContent ).toContain(
			'the URLs of the pages you’re moving, and of the subpages under 1 of them.'
		);
	} );

	it( 'leaves out a page whose only subpage is the front page', () => {
		const above = { children: 1, front: 'below', frontOnly: true };
		render( [ row( 1, above ) ] );
		choose( '7' );
		expect( box() ).toBe( null );

		render( [ row( 1, above ), row( 2, { children: 3 } ) ] );
		choose( '7' );
		expect( box().textContent ).toContain(
			'the URLs of the pages you’re moving, and of the subpages under 1 of them.'
		);
	} );
} );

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
			'Saving will change the URLs of the pages you’re moving, and of the subpages under 2 of them. After you save, you’ll get a list of the redirects to add.'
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
		// Like core's handler on the button.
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
		// Like core's handler on the checkbox.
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
		// The browser restored the parent and the selection on reload.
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
		// Parent selected while the form is closed.
		window.document.querySelector( 'select[name="post_parent"]' ).value =
			'7';
		const row = window.document.querySelector( 'input[value="4"]' );
		row.checked = true;

		row.dispatchEvent( new window.Event( 'change', { bubbles: true } ) );

		expect( box().textContent ).toContain( 'under 3 of them' );
		expect( speak ).not.toHaveBeenCalled();
	} );
} );
