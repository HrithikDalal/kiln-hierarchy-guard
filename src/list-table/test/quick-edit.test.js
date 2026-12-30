// @vitest-environment happy-dom
/**
 * Tests for the Quick Edit warning and notice.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock( '@wordpress/a11y', () => ( { speak: vi.fn() } ) );
vi.mock( '../../common/api', () => ( {
	fetchHierarchy: vi.fn(),
	fetchPairs: vi.fn(),
} ) );

const { speak } = await import( '@wordpress/a11y' );
const { fetchHierarchy, fetchPairs } = await import( '../../common/api' );
const { default: config } = await import( '../../common/config' );
const { speakAfterSave, warningText } = await import( '../quick-edit-words' );
const {
	default: bindQuickEdit,
	cellDescendants,
	quickEditFields,
	savedRow,
	warningShown,
} = await import( '../quick-edit' );

/**
 * Renders a list with row 5 and its Quick Edit form.
 *
 * @param {string} cell Data attributes of the Hierarchy cell.
 * @param {string} bar  Markup of the save bar.
 */
function render(
	cell = 'data-children="4" data-capped="0" data-urls-change="1"',
	bar = '<div class="submit inline-edit-save"><button type="button" class="button button-primary save">Update</button></div>'
) {
	window.document.body.innerHTML = `<div class="wrap"><h1>Pages</h1><hr class="wp-header-end"><table><tbody id="the-list"><tr id="post-5" class="hidden"><td class="title column-title has-row-actions column-primary page-title"><strong>About</strong></td><td><span class="kiln-hierarchy-guard-cell" ${ cell }></span></td></tr><tr id="edit-5" class="inline-edit-row"><td><input type="text" name="post_name" value="about"><select name="post_parent"><option value="0">Main Page (no parent)</option><option value="7" selected>Company</option></select>${ bar }</td></tr></tbody></table></div>`;
}

/**
 * Waits for the requests.
 *
 * @return {Promise<void>} Resolves after the pending promises.
 */
const settle = () =>
	new Promise( ( resolve ) => window.setTimeout( resolve, 0 ) );

describe( 'which rows the Quick Edit warning watches', () => {
	it( 'watches a row whose page has subpages whose URLs a save changes', () => {
		render();
		const fields = quickEditFields( window.document, 5 );
		expect( fields.slug.value ).toBe( 'about' );
		expect( fields.parent.value ).toBe( '7' );
		expect( fields.bar.className ).toBe( 'submit inline-edit-save' );
	} );

	it( 'watches a row without subpages whose URL a save changes, as the server shows its save in place', () => {
		render( 'data-children="0" data-capped="0" data-urls-change="1"' );
		expect( quickEditFields( window.document, 5 ).slug.value ).toBe(
			'about'
		);
	} );

	it( 'watches no row without URL changes or without core’s save bar', () => {
		render( 'data-children="4" data-capped="0" data-urls-change="0"' );
		expect( quickEditFields( window.document, 5 ) ).toBeNull();
		render( undefined, '' );
		expect( quickEditFields( window.document, 5 ) ).toBeNull();
		render();
		expect( quickEditFields( window.document, 6 ) ).toBeNull();
	} );

	it( 'watches a row whose save changes only the URLs of its subpages', () => {
		render(
			'data-children="4" data-capped="0" data-urls-change="0" data-subpages-only="1"'
		);
		expect( quickEditFields( window.document, 5 ) ).not.toBeNull();
	} );

	it( 'reads the direct subpages from the Hierarchy cell as a lower bound of those at every level', () => {
		render();
		expect(
			cellDescendants(
				window.document.querySelector( '.kiln-hierarchy-guard-cell' )
			)
		).toEqual( { count: 4, capped: true } );
		render( 'data-children="1000" data-capped="1" data-urls-change="1"' );
		expect(
			cellDescendants(
				window.document.querySelector( '.kiln-hierarchy-guard-cell' )
			)
		).toEqual( { count: 1000, capped: true } );
	} );

	it( 'shows the warning only for an edit on a page with subpages', () => {
		expect( warningShown( true, { count: 2, capped: false } ) ).toBe(
			true
		);
		expect( warningShown( false, { count: 2, capped: false } ) ).toBe(
			false
		);
		expect( warningShown( true, { count: 0, capped: false } ) ).toBe(
			false
		);
		expect( warningShown( true, null ) ).toBe( false );
		expect(
			warningShown( true, { count: 1, capped: false }, 'below' ),
			'The front page is the only subpage.'
		).toBe( false );
		expect(
			warningShown( true, { count: 1, capped: true }, 'below' ),
			'There may be other subpages.'
		).toBe( true );
		expect(
			warningShown( true, { count: 1, capped: false }, 'self', true )
		).toBe( true );
		expect(
			warningShown( true, { count: 1, capped: false }, 'self', false ),
			'The front page has no published subpages.'
		).toBe( false );
		expect(
			warningShown( true, { count: 0, capped: false }, 'self', true ),
			'The front page’s subpages are gone since the list was displayed.'
		).toBe( false );
	} );
} );

describe( 'which Ajax request is a Quick Edit save', () => {
	const watched = new Map( [
		[ 5, { slug: 'about', parent: '7', latest: 'c1' } ],
	] );

	it( 'is core’s inline-save of a watched row, changed or not', () => {
		expect(
			savedRow(
				'post_name=about-us&post_parent=7&action=inline-save&post_ID=5',
				watched
			)
		).toEqual( { id: 5, changed: true, latest: 'c1' } );
		expect(
			savedRow(
				'post_name=about&post_parent=0&action=inline-save&post_ID=5',
				watched
			)
		).toEqual( { id: 5, changed: true, latest: 'c1' } );
		expect(
			savedRow(
				'post_name=about&post_parent=7&action=inline-save&post_ID=5',
				watched
			)
		).toEqual( { id: 5, changed: false, latest: 'c1' } );
	} );

	it( 'counts as changed when a draft without a slug gets one', () => {
		const drafts = new Map( [
			[ 5, { slug: '', parent: '0', latest: null } ],
		] );
		const saved = ( rest ) =>
			savedRow(
				`post_name=&post_parent=0&action=inline-save&post_ID=5&${ rest }`,
				drafts
			).changed;

		expect( saved( '_status=draft' ) ).toBe( false );
		expect( saved( '_status=publish' ) ).toBe( true );
		expect( saved( 'keep_private=private&_status=draft' ) ).toBe( true );
	} );

	it( 'is no other request', () => {
		expect( savedRow( 'action=heartbeat&post_ID=5', watched ) ).toBeNull();
		expect(
			savedRow( 'post_name=x&action=inline-save&post_ID=6', watched )
		).toBeNull();
		expect( savedRow( { action: 'inline-save' }, watched ) ).toBeNull();
		expect( savedRow( undefined, watched ) ).toBeNull();
	} );
} );

describe( 'Quick Edit on the screen', () => {
	let handlers;
	let inline;
	let view;

	beforeEach( () => {
		speak.mockClear();
		fetchHierarchy.mockReset();
		fetchPairs.mockReset();
		render();
		handlers = {};
		view = vi.fn();
		inline = { edit: vi.fn(), getId: () => 5 };
		const $ = () => ( {
			on: ( name, handler ) => {
				handlers[ name ] = handler;
			},
			trigger() {
				return this;
			},
		} );
		window.jQuery = () => ( { length: 0 } );
		bindQuickEdit(
			{ document: window.document, inlineEditPost: inline, jQuery: $ },
			view
		);
	} );

	afterEach( () => {
		delete window.jQuery;
	} );

	const box = () =>
		window.document.getElementById( 'kiln-hierarchy-guard-quick-edit-5' );
	const typeSlug = ( value ) => {
		const slug = window.document.querySelector( 'input[name="post_name"]' );
		slug.value = value;
		slug.dispatchEvent( new window.Event( 'input' ) );
	};

	it.each( [
		[
			'below',
			'Saving will change the URLs of this page and of its 4+ subpages. After you save, you’ll get a list of the redirects to add. The front page’s URL stays the same.',
		],
		[
			'self',
			'Saving will change the URLs of its published subpages. After you save, you’ll get a list of the redirects to add.',
		],
	] )(
		'says that the front page keeps its URL: %s',
		async ( front, warning ) => {
			const cell = window.document.querySelector(
				'.kiln-hierarchy-guard-cell'
			);
			cell.dataset.front = front;
			cell.dataset.subpagesOnly = 'self' === front ? '1' : '0';
			fetchHierarchy.mockRejectedValue( new Error( 'offline' ) );
			inline.edit( 5 );
			typeSlug( 'about-us' );
			await settle();

			expect( box().textContent ).toBe( warning );
		}
	);

	it( 'shows nothing on the front page without published subpages', async () => {
		const cell = window.document.querySelector(
			'.kiln-hierarchy-guard-cell'
		);
		cell.dataset.front = 'self';
		cell.dataset.subpagesOnly = '0';
		fetchHierarchy.mockResolvedValue( {
			descendants: { count: 2, capped: false },
			front: 'self',
			latest_change: null,
		} );
		inline.edit( 5 );
		typeSlug( 'home-2' );
		await settle();

		expect( box().hidden ).toBe( true );
		expect( speak ).not.toHaveBeenCalled();
	} );

	it( 'reads from the route where the front page is, before the row is reloaded', async () => {
		fetchHierarchy.mockResolvedValue( {
			descendants: { count: 2, capped: false },
			front: 'below',
			latest_change: null,
		} );
		inline.edit( 5 );
		typeSlug( 'about-us' );
		await settle();

		expect( box().textContent ).toBe(
			'Saving will change the URLs of this page and of its 2 subpages. After you save, you’ll get a list of the redirects to add. The front page’s URL stays the same.'
		);
	} );

	it( 'warns with the count the route gives once the slug is edited', async () => {
		fetchHierarchy.mockResolvedValue( {
			descendants: { count: 12, capped: false },
			latest_change: null,
		} );
		inline.edit( 5 );
		expect( box().hidden ).toBe( true );

		typeSlug( 'about-us' );
		await settle();

		expect( box().hidden ).toBe( false );
		expect( box().textContent ).toBe(
			'Saving will change the URLs of this page and of its 12 subpages. After you save, you’ll get a list of the redirects to add.'
		);
		expect( speak ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'adds an element with each text, for scripts that watch the list', async () => {
		fetchHierarchy.mockResolvedValue( {
			descendants: { count: 12, capped: false },
			latest_change: null,
		} );
		inline.edit( 5 );
		const added = [];
		const observer = new window.MutationObserver( ( records ) =>
			added.push(
				...records.flatMap( ( record ) => [ ...record.addedNodes ] )
			)
		);
		observer.observe( window.document.getElementById( 'the-list' ), {
			childList: true,
			subtree: true,
		} );
		typeSlug( 'about-us' );
		await settle();
		observer.disconnect();

		expect( added.map( ( node ) => node.nodeName ) ).toEqual( [ 'P' ] );
		expect( box().children.length ).toBe( 1 );
	} );

	it( 'warns from the row’s Hierarchy cell when the count can’t be loaded', async () => {
		fetchHierarchy.mockRejectedValue(
			new Error( 'rest_cookie_invalid_nonce' )
		);
		inline.edit( 5 );

		typeSlug( 'about-us' );
		await settle();

		expect( box().hidden ).toBe( false );
		expect( box().textContent ).toBe(
			'Saving will change the URLs of this page and of its 4+ subpages. After you save, you’ll get a list of the redirects to add.'
		);
		expect(
			window.document
				.querySelector( 'input[name="post_name"]' )
				.getAttribute( 'aria-describedby' )
		).toBe( 'kiln-hierarchy-guard-quick-edit-5' );
	} );

	it( 'prints the server’s notice after a save that recorded a change, and opens its redirects', async () => {
		fetchHierarchy
			.mockResolvedValueOnce( {
				descendants: { count: 12, capped: false },
				latest_change: 'c1',
			} )
			.mockResolvedValueOnce( {
				latest_change: 'c2',
				redirects: { served: true, provider: null },
			} );
		fetchPairs.mockResolvedValue( {
			notice: {
				status: 'success',
				sentence: '13 old URLs now redirect to their new pages.',
				view: 'View redirects',
				setup: '',
			},
		} );
		inline.edit( 5 );
		typeSlug( 'about-us' );
		await settle();

		handlers.ajaxSuccess(
			{},
			{},
			{
				data: 'post_name=about-us&post_parent=7&action=inline-save&post_ID=5',
			}
		);
		await settle();

		const notice = window.document.querySelector(
			'.kiln-hierarchy-guard-urls'
		);
		expect( notice.textContent ).toBe(
			'13 old URLs now redirect to their new pages. View redirects'
		);
		notice.querySelector( 'button' ).click();
		expect( view ).toHaveBeenCalledWith(
			{ change: 'c2' },
			{ served: true, provider: null }
		);
	} );

	it( 'loads and says nothing after a save when old URLs aren’t recorded', async () => {
		config.recorded = false;
		fetchHierarchy
			.mockResolvedValueOnce( {
				descendants: { count: 12, capped: false },
				latest_change: null,
			} )
			.mockRejectedValue( new Error( 'offline' ) );
		inline.edit( 5 );
		typeSlug( 'about-us' );
		await settle();

		handlers.ajaxSuccess(
			{},
			{},
			{
				data: 'post_name=about-us&post_parent=7&action=inline-save&post_ID=5',
			}
		);
		await settle();
		config.recorded = true;

		expect( fetchHierarchy ).toHaveBeenCalledTimes( 1 );
		expect(
			window.document.querySelector( '.kiln-hierarchy-guard-urls' )
		).toBe( null );
	} );

	/**
	 * Saves a new slug for a page without subpages.
	 *
	 * @param {string}     after ID of the latest change after the save.
	 * @param {() => void} alter Changes the list before the save.
	 */
	const saveLeaf = async ( after, alter = () => {} ) => {
		render( 'data-children="0" data-capped="0" data-urls-change="1"' );
		fetchHierarchy
			.mockResolvedValueOnce( {
				descendants: { count: 0, capped: false },
				latest_change: 'c1',
			} )
			.mockResolvedValueOnce( {
				latest_change: after,
				redirects: { served: false, provider: null },
			} );
		fetchPairs.mockResolvedValue( {
			notice: {
				status: 'warning',
				sentence: '1 old URL may now show “Page not found”.',
				view: 'View redirects',
				setup: '',
			},
		} );
		inline.edit( 5 );
		typeSlug( 'contact-us' );
		await settle();
		expect( box().hidden ).toBe( true );
		alter();

		handlers.ajaxSuccess(
			{},
			{},
			{
				data: 'post_name=contact-us&post_parent=7&action=inline-save&post_ID=5',
			}
		);
		await settle();
	};

	it( 'prints the server’s notice after a save of a page without subpages, with no warning before it', async () => {
		await saveLeaf( 'c2' );

		expect( fetchPairs ).toHaveBeenCalledWith( { change: 'c2' }, 1, 1 );
		expect(
			window.document.querySelector( '.kiln-hierarchy-guard-urls' )
				.textContent
		).toBe( '1 old URL may now show “Page not found”. View redirects' );
	} );

	it( 'prints the notice in the title cell of the saved row, without moving the focus', async () => {
		await saveLeaf( 'c2' );

		const notice = window.document.querySelector(
			'.kiln-hierarchy-guard-urls'
		);
		expect( notice.parentNode ).toBe(
			window.document.querySelector( '#post-5 .column-title' )
		);
		expect( notice.contains( window.document.activeElement ) ).toBe(
			false
		);
		expect( speak ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'prints the notice below the heading when the saved row has no title cell', async () => {
		await saveLeaf( 'c2', () =>
			window.document.querySelector( '#post-5 .column-title' ).remove()
		);

		expect(
			window.document.querySelector( '.wp-header-end' ).nextSibling
				.className
		).toContain( 'kiln-hierarchy-guard-urls' );
	} );

	/**
	 * Saves row 5 again without a changed URL. Core replaces the row.
	 *
	 * @param {boolean} watch Whether the plugin watches the row.
	 */
	const saveAgain = async ( watch = true ) => {
		if ( watch ) {
			inline.edit( 5 );
		}
		const row = window.document.getElementById( 'post-5' );
		const saved = row.cloneNode( true );
		saved.querySelector( '.kiln-hierarchy-guard-urls' )?.remove();
		row.replaceWith( saved );
		handlers.ajaxSuccess(
			{},
			{},
			{
				data: 'post_name=contact-us&post_parent=7&action=inline-save&post_ID=5',
			}
		);
		await settle();
	};

	it( 'keeps the notice in the row after another save without a changed URL, and does not announce it again', async () => {
		await saveLeaf( 'c2' );
		const cell = '#post-5 .column-title .kiln-hierarchy-guard-urls';
		const notice = window.document.querySelector( cell );
		notice.insertAdjacentHTML(
			'beforeend',
			'<button class="notice-dismiss"></button>'
		);

		await saveAgain();

		expect( window.document.querySelector( cell ) ).toBe( notice );
		expect(
			notice.querySelector( '.notice-dismiss' ),
			'Core adds a new button, as the old one has lost its handler.'
		).toBe( null );
		notice.querySelector( '.kiln-hierarchy-guard-view-redirects' ).click();
		expect( view ).toHaveBeenCalledTimes( 1 );
		expect( speak ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'keeps the notice in the row after a save of a row that is not watched', async () => {
		await saveLeaf( 'c2' );
		const cell = '#post-5 .column-title .kiln-hierarchy-guard-urls';
		const notice = window.document.querySelector( cell );

		await saveAgain( false );

		expect( window.document.querySelector( cell ) ).toBe( notice );
	} );

	it( 'does not bring a dismissed notice back', async () => {
		await saveLeaf( 'c2' );
		window.document.querySelector( '.kiln-hierarchy-guard-urls' ).remove();

		await saveAgain();

		expect(
			window.document.querySelector( '.kiln-hierarchy-guard-urls' )
		).toBe( null );
	} );

	it( 'prints nothing after a save of a page without subpages that recorded no change', async () => {
		await saveLeaf( 'c1' );

		expect( fetchPairs ).not.toHaveBeenCalled();
		expect(
			window.document.querySelector( '.kiln-hierarchy-guard-urls' )
		).toBe( null );
	} );
} );

describe( 'the Quick Edit warning', () => {
	afterEach( () => {
		config.served = false;
		config.recorded = true;
	} );

	it( 'says what happens to the old URLs, as the editors do', () => {
		config.served = false;
		expect( warningText( { count: 3, capped: false } ) ).toBe(
			'Saving will change the URLs of this page and of its 3 subpages. After you save, you’ll get a list of the redirects to add.'
		);

		config.served = true;
		expect( warningText( { count: 1, capped: false } ) ).toBe(
			'Saving will change the URL of this page and of its 1 subpage. The old URLs will redirect to the new ones.'
		);

		config.served = false;
		config.recorded = false;
		expect( warningText( { count: 3, capped: false } ) ).toBe(
			'Saving will change the URLs of this page and of its 3 subpages. Links to the old URLs may stop working.'
		);
	} );
} );

describe( 'the announcement after a Quick Edit save', () => {
	let finish;

	beforeEach( () => {
		speak.mockClear();
		finish = null;
		// Row 7 is fading in, row 9 has faded in, and other rows don't exist.
		const rows = {
			'#post-7': true,
			'#post-9': false,
		};
		window.jQuery = ( selector ) =>
			selector in rows
				? {
						length: 1,
						is: ( state ) =>
							':animated' === state && rows[ selector ],
						promise: () => ( {
							done: ( callback ) => {
								finish = callback;
							},
						} ),
					}
				: { length: 0 };
	} );

	afterEach( () => {
		delete window.jQuery;
	} );

	it( 'waits for core’s row to fade in, then says core’s words and the sentence once', () => {
		speakAfterSave( 7, '4 old URLs now redirect to their new pages.' );
		expect( speak ).not.toHaveBeenCalled();

		finish();

		expect( speak ).toHaveBeenCalledTimes( 1 );
		expect( speak ).toHaveBeenCalledWith(
			'Changes saved. 4 old URLs now redirect to their new pages.',
			'polite'
		);
	} );

	it( 'says only the sentence, at once, once core’s row has faded in', () => {
		speakAfterSave( 9, 'Sentence.' );

		expect( finish ).toBeNull();
		expect( speak ).toHaveBeenCalledTimes( 1 );
		expect( speak ).toHaveBeenCalledWith( 'Sentence.', 'polite' );
	} );

	it( 'says only the sentence, at once, when the row is gone', () => {
		speakAfterSave( 8, 'Sentence.' );

		expect( speak ).toHaveBeenCalledTimes( 1 );
		expect( speak ).toHaveBeenCalledWith( 'Sentence.', 'polite' );
	} );
} );
