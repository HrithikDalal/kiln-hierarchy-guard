// @vitest-environment happy-dom
/**
 * The classic editor's confirmation before a save that changes subpage URLs.
 */
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import config from '../../common/config';

beforeAll( () => {
	// Numbers print the same under any machine locale.
	config.locale = 'en-US';
} );

/**
 * Prints the classic edit screen with the box, as core prints its Slug and
 * Parent fields (a top-level page's Parent is the empty "(no parent)"),
 * starts the script, and edits the fields.
 *
 * @param {Object<string,string>} box                The box's data attributes.
 * @param {Object}                fields             The fields.
 * @param {string}                fields.loaded      The slug in the field when the script starts, as the browser left it.
 * @param {string}                fields.parent      The Parent field's value when the script starts.
 * @param {string|null}           fields.typed       The slug typed afterwards, or null.
 * @param {string}                fields.preview     The hidden field core sets to dopreview for Preview Changes.
 * @param {boolean}               fields.invalidDate Whether the date core checks is invalid, so core's own handler cancels the save.
 * @return {Promise<(prevented?: boolean) => boolean>} Submits the form, already stopped by another handler when passed true, saying whether the submit was stopped.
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
	// jQuery as core's screen has it: ready callbacks queued in order and run
	// after DOM ready, and the form's submit handlers run in the order bound.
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
	// Core's post.js queues its ready callback when it runs, before DOM ready;
	// it binds the cancel of a save with an invalid date. The script queues its
	// own only at DOM ready, so after core's, whichever script loads first.
	window.jQuery( () =>
		window.jQuery( '#post' ).on( 'submit', ( event ) => {
			if ( invalidDate ) {
				event.preventDefault();
			}
		} )
	);
	vi.resetModules();
	await import( '../index' );
	// jQuery runs its ready callbacks after DOM ready, in the order queued.
	ready.splice( 0 ).forEach( ( callback ) => callback() );
	if ( null !== typed ) {
		window.document.getElementById( 'post_name' ).value = typed;
	}
	return ( prevented = false ) => {
		let stopped = prevented;
		// A jQuery event, which says whether an earlier handler stopped it.
		const event = {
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
			'data-served': '1',
		} );

		expect( submit() ).toBe( false );
		expect( confirm ).not.toHaveBeenCalled();
	} );

	it( 'says the old URLs will redirect where the server serves the type', async () => {
		const confirm = ( window.confirm = vi.fn( () => false ) );
		const submit = await screen( {
			'data-descendants': '3',
			'data-capped': '0',
			'data-urls-change': '1',
			'data-served': '1',
		} );

		expect( submit() ).toBe( true );
		expect( confirm ).toHaveBeenCalledWith(
			'Saving will change the URLs of this page and of its 3 subpages. The old URLs will redirect to the new ones. Continue?'
		);
	} );

	it( 'says the redirects to add will show where it isn’t served', async () => {
		const confirm = ( window.confirm = vi.fn( () => true ) );
		const submit = await screen( {
			'data-descendants': '3',
			'data-capped': '0',
			'data-urls-change': '1',
			'data-served': '0',
		} );

		expect( submit() ).toBe( false );
		expect( confirm ).toHaveBeenCalledWith(
			'Saving will change the URLs of this page and of its 3 subpages. After you save, you’ll see the redirects to add. Continue?'
		);
	} );

	it( 'asks nothing for Preview Changes, which saves nothing, though the slug is edited', async () => {
		const confirm = ( window.confirm = vi.fn( () => false ) );
		const submit = await screen(
			{
				'data-descendants': '3',
				'data-capped': '0',
				'data-urls-change': '1',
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
			'data-served': '1',
		} );

		// Stopped already, and left so: nothing asked.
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
			'data-served': '1',
		};
		const confirm = ( window.confirm = vi.fn( () => false ) );

		// A reload kept the edited slug in the field before the script ran.
		let submit = await screen( box, { loaded: 'about-us', typed: null } );
		expect( submit() ).toBe( true );
		expect( confirm ).toHaveBeenCalledTimes( 1 );

		// A reload kept a new parent.
		submit = await screen( box, { parent: '7', typed: null } );
		expect( submit() ).toBe( true );
		expect( confirm ).toHaveBeenCalledTimes( 2 );

		// The saved slug, and a top-level page's "(no parent)": nothing changes.
		submit = await screen( box, { typed: null } );
		expect( submit() ).toBe( false );
		expect( confirm ).toHaveBeenCalledTimes( 2 );
	} );
} );
