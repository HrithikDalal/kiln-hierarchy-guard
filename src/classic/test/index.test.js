// @vitest-environment happy-dom
/**
 * Tests for the classic editor's confirmation.
 */
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import config from '../../common/config';

beforeAll( () => {
	// Use the same number format on every machine.
	config.locale = 'en-US';
} );

/**
 * Renders the classic edit screen, runs the script and changes the slug.
 *
 * @param {Object<string,string>} box                Data attributes of the meta box.
 * @param {Object}                fields             Values of the form fields.
 * @param {string}                fields.loaded      Slug when the script starts.
 * @param {string}                fields.parent      Parent when the script starts.
 * @param {string|null}           fields.typed       Slug entered afterwards, or null.
 * @param {string}                fields.preview     Value of core's preview field.
 * @param {boolean}               fields.invalidDate Whether the date is invalid, so that core cancels the save.
 * @return {Promise<(prevented?: boolean) => boolean>} Submits the form, optionally as already canceled, and returns whether the submit was canceled.
 */
async function screen(
	box,
	{
		loaded = 'about',
		parent = '',
		typed = 'about-us',
		preview = '',
		invalidDate = false,
	} = {}
) {
	const attributes = Object.entries( {
		'data-slug': 'about',
		'data-parent': '0',
		...box,
	} )
		.map( ( [ name, value ] ) => `${ name }="${ value }"` )
		.join( ' ' );
	window.document.body.innerHTML = `<form id="post"><input name="post_name" type="text" id="post_name" value="about"><select name="parent_id" id="parent_id"><option value="">(no parent)</option><option class="level-0" value="7">Company</option></select><input type="hidden" name="wp-preview" id="wp-preview" value=""><div class="kiln-hierarchy-guard-box" ${ attributes }></div></form>`;
	window.document.getElementById( 'post_name' ).value = loaded;
	window.document.getElementById( 'parent_id' ).value = parent;
	window.document.getElementById( 'wp-preview' ).value = preview;
	// Minimal jQuery with ready callbacks and submit handlers that run in
	// order.
	const ready = [];
	const bound = [];
	window.jQuery = ( selector ) => {
		if ( 'function' === typeof selector ) {
			ready.push( selector );
			return undefined;
		}
		return {
			on: ( event, handler ) => {
				if ( '#post' === selector ) {
					bound.push( handler );
				}
			},
			val: () => window.document.querySelector( selector )?.value || '',
		};
	};
	// Like core's post.js, which cancels a save with an invalid date.
	window.jQuery( () =>
		window.jQuery( '#post' ).on( 'submit', ( event ) => {
			if ( invalidDate ) {
				event.preventDefault();
			}
		} )
	);
	vi.resetModules();
	await import( '../index' );
	// Run the ready callbacks in order.
	ready.splice( 0 ).forEach( ( callback ) => callback() );
	if ( null !== typed ) {
		window.document.getElementById( 'post_name' ).value = typed;
	}
	return ( prevented = false, submitter = undefined ) => {
		let stopped = prevented;
		const event = {
			originalEvent: { submitter },
			isDefaultPrevented: () => stopped,
			preventDefault: () => {
				stopped = true;
			},
		};
		bound.forEach( ( handler ) => handler( event ) );
		return stopped;
	};
}

describe( 'the classic confirmation', () => {
	afterEach( () => {
		delete window.confirm;
		delete window.jQuery;
	} );

	it( 'asks nothing where the server says no URL changes, as under plain permalinks', async () => {
		const confirm = ( window.confirm = vi.fn( () => false ) );
		const submit = await screen( {
			'data-descendants': '3',
			'data-capped': '0',
			'data-urls-change': '0',
			'data-recorded': '1',
			'data-served': '1',
		} );

		expect( submit() ).toBe( false );
		expect( confirm ).not.toHaveBeenCalled();
	} );

	it( 'names only the subpages of a page without a public URL', async () => {
		const confirm = ( window.confirm = vi.fn( () => false ) );
		const submit = await screen( {
			'data-descendants': '3',
			'data-capped': '0',
			'data-urls-change': '0',
			'data-subpages-only': '1',
			'data-served': '1',
		} );

		expect( submit() ).toBe( true );
		expect( confirm ).toHaveBeenCalledWith(
			'Saving will change the URLs of its 3 subpages. The old URLs will redirect to the new ones. Continue?'
		);
	} );

	it( 'asks when a draft without a slug is published, not when it is saved', async () => {
		const confirm = ( window.confirm = vi.fn( () => false ) );
		const submit = await screen(
			{
				'data-descendants': '3',
				'data-capped': '0',
				'data-urls-change': '0',
				'data-subpages-only': '1',
				'data-slug': '',
				'data-served': '1',
			},
			{ loaded: '', typed: null }
		);

		expect( submit( false, { id: 'save-post' } ) ).toBe( false );
		expect( submit( false, { id: 'publish' } ) ).toBe( true );
		expect( confirm ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'says the old URLs will redirect where the server serves the type', async () => {
		const confirm = ( window.confirm = vi.fn( () => false ) );
		const submit = await screen( {
			'data-descendants': '3',
			'data-capped': '0',
			'data-urls-change': '1',
			'data-recorded': '1',
			'data-served': '1',
		} );

		expect( submit() ).toBe( true );
		expect( confirm ).toHaveBeenCalledWith(
			'Saving will change the URLs of this page and of its 3 subpages. The old URLs will redirect to the new ones. Continue?'
		);
	} );

	it( 'asks nothing where the front page is the only subpage', async () => {
		const confirm = ( window.confirm = vi.fn( () => false ) );
		const submit = await screen( {
			'data-descendants': '1',
			'data-capped': '0',
			'data-urls-change': '1',
			'data-recorded': '1',
			'data-served': '1',
			'data-front': 'below',
		} );

		expect( submit() ).toBe( false );
		expect( confirm ).not.toHaveBeenCalled();
	} );

	it( 'says that the front page keeps its URL', async () => {
		const confirm = ( window.confirm = vi.fn( () => false ) );
		const box = {
			'data-descendants': '3',
			'data-capped': '0',
			'data-urls-change': '1',
			'data-recorded': '1',
			'data-served': '1',
		};

		( await screen( { ...box, 'data-front': 'below' } ) )();
		expect( confirm ).toHaveBeenLastCalledWith(
			'Saving will change the URLs of this page and of its 3 subpages. The old URLs will redirect to the new ones. The front page’s URL stays the same. Continue?'
		);

		( await screen( { ...box, 'data-front': 'self' } ) )();
		expect( confirm ).toHaveBeenLastCalledWith(
			'Saving will change the URLs of its 3 subpages. The old URLs will redirect to the new ones. Continue?'
		);
	} );

	it( 'says the redirects to add will show where it isn’t served', async () => {
		const confirm = ( window.confirm = vi.fn( () => true ) );
		const submit = await screen( {
			'data-descendants': '3',
			'data-capped': '0',
			'data-urls-change': '1',
			'data-recorded': '1',
			'data-served': '0',
		} );

		expect( submit() ).toBe( false );
		expect( confirm ).toHaveBeenCalledWith(
			'Saving will change the URLs of this page and of its 3 subpages. After you save, you’ll see the redirects to add. Continue?'
		);
	} );

	it( 'says that links may stop working where old URLs aren’t recorded', async () => {
		const confirm = ( window.confirm = vi.fn( () => true ) );
		const submit = await screen( {
			'data-descendants': '3',
			'data-capped': '0',
			'data-urls-change': '1',
			'data-recorded': '0',
			'data-served': '0',
		} );

		expect( submit() ).toBe( false );
		expect( confirm ).toHaveBeenCalledWith(
			'Saving will change the URLs of this page and of its 3 subpages. Links to the old URLs may stop working. Continue?'
		);
	} );

	it( 'treats a missing value as recorded', async () => {
		const confirm = ( window.confirm = vi.fn( () => true ) );
		const submit = await screen( {
			'data-descendants': '3',
			'data-capped': '0',
			'data-urls-change': '1',
			'data-served': '1',
		} );

		submit();
		expect( confirm ).toHaveBeenCalledWith(
			'Saving will change the URLs of this page and of its 3 subpages. The old URLs will redirect to the new ones. Continue?'
		);
	} );

	it( 'asks nothing for Preview Changes, which saves nothing, though the slug is edited', async () => {
		const confirm = ( window.confirm = vi.fn( () => false ) );
		const submit = await screen(
			{
				'data-descendants': '3',
				'data-capped': '0',
				'data-urls-change': '1',
				'data-recorded': '1',
				'data-served': '1',
			},
			{ preview: 'dopreview' }
		);

		expect( submit() ).toBe( false );
		expect( confirm ).not.toHaveBeenCalled();
	} );

	it( 'asks nothing for a submit another handler already stopped', async () => {
		const confirm = ( window.confirm = vi.fn( () => false ) );
		const submit = await screen( {
			'data-descendants': '3',
			'data-capped': '0',
			'data-urls-change': '1',
			'data-recorded': '1',
			'data-served': '1',
		} );

		expect( submit( true ) ).toBe( true );
		expect( confirm ).not.toHaveBeenCalled();
	} );

	it( 'asks nothing for a save core cancels for an invalid date', async () => {
		const confirm = ( window.confirm = vi.fn( () => true ) );
		const submit = await screen(
			{
				'data-descendants': '3',
				'data-capped': '0',
				'data-urls-change': '1',
				'data-recorded': '1',
				'data-served': '1',
			},
			{ invalidDate: true }
		);

		expect( submit() ).toBe( true );
		expect( confirm ).not.toHaveBeenCalled();
	} );

	it( 'compares with the saved slug and parent the box prints, not with fields the browser restored', async () => {
		const box = {
			'data-descendants': '3',
			'data-capped': '0',
			'data-urls-change': '1',
			'data-recorded': '1',
			'data-served': '1',
		};
		const confirm = ( window.confirm = vi.fn( () => false ) );

		// The browser kept the edited slug on reload.
		let submit = await screen( box, { loaded: 'about-us', typed: null } );
		expect( submit() ).toBe( true );
		expect( confirm ).toHaveBeenCalledTimes( 1 );

		// The browser kept the new parent on reload.
		submit = await screen( box, { parent: '7', typed: null } );
		expect( submit() ).toBe( true );
		expect( confirm ).toHaveBeenCalledTimes( 2 );

		// Unchanged fields.
		submit = await screen( box, { typed: null } );
		expect( submit() ).toBe( false );
		expect( confirm ).toHaveBeenCalledTimes( 2 );
	} );
} );
