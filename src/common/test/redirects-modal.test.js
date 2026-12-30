// @vitest-environment happy-dom
/**
 * Tests for the announcements of the redirects modal.
 */
import { describe, expect, it, vi } from 'vitest';

vi.mock( '@wordpress/a11y', () => ( { speak: vi.fn() } ) );
vi.mock( '../api', () => ( { fetchPairs: vi.fn() } ) );

const { createElement, createRoot, flushSync } =
	await import( '@wordpress/element' );
const { speak } = await import( '@wordpress/a11y' );
const { fetchPairs } = await import( '../api' );
const { default: config } = await import( '../config' );
const { default: RedirectsModal } = await import( '../redirects-modal' );

// Text of the document while the modal was open.
let displayed = '';

/**
 * Opens the modal with a number of redirects and returns what is announced.
 *
 * @param {number}  total  Number of redirects.
 * @param {boolean} moving Whether a background job still moves subpages.
 * @param {boolean} served Whether old URLs are redirected.
 * @param {Object}  notice Notice of the change.
 * @return {Promise<string[]>} Announced texts.
 */
async function announced(
	total,
	moving = false,
	served = true,
	notice = null
) {
	config.locale = 'en-US';
	speak.mockClear();
	fetchPairs.mockResolvedValue( {
		page: 1,
		pages: Math.ceil( total / 20 ),
		total,
		capped: false,
		pairs: Array.from( { length: Math.min( total, 20 ) }, ( _, i ) => ( {
			old: `/old-${ i }/`,
			new: `/new-${ i }/`,
		} ) ),
		unresolved: [],
		csv: '#',
		moving,
		notice,
	} );
	const host = window.document.createElement( 'div' );
	window.document.body.appendChild( host );
	const root = createRoot( host );
	flushSync( () =>
		root.render(
			createElement( RedirectsModal, {
				source: { change: 'a' },
				redirects: { served, provider: null },
				onClose: () => {},
			} )
		)
	);
	await new Promise( ( resolve ) => window.setTimeout( resolve, 20 ) );
	displayed = window.document.body.textContent;
	root.unmount();
	return speak.mock.calls.map( ( [ text ] ) => text );
}

describe( 'the redirects modal', () => {
	it( 'announces the displayed range, or that there are no redirects', async () => {
		expect( await announced( 2 ) ).toEqual( [
			'Loading…',
			'Showing 1–2 of 2',
		] );
		expect( await announced( 45 ) ).toEqual( [
			'Loading…',
			'Showing 1–20 of 45',
		] );
		expect( await announced( 0 ) ).toEqual( [
			'Loading…',
			'No old URL needs a redirect.',
		] );
	} );

	it( 'says that subpages are still being moved while a background job runs', async () => {
		const sentence =
			'Subpages are still being moved. Open this list again when that is done.';

		expect( await announced( 2, true ) ).toEqual( [
			'Loading…',
			sentence + ' Showing 1–2 of 2',
		] );
		expect( displayed ).toContain( sentence );

		await announced( 2 );
		expect( displayed ).not.toContain( sentence );
	} );

	it( 'says that old URLs may not redirect without a redirect plugin', async () => {
		await announced( 2, false, false );
		expect( displayed ).toContain(
			'No redirect plugin was found, so these old URLs may not redirect yet.'
		);
	} );

	it( 'says that pages are back at an earlier URL', async () => {
		const back = 'Some pages are back at an earlier URL.';

		await announced( 2, false, false, { sentence: '', back } );
		expect( displayed ).toContain( back );

		await announced( 2, false, false, { sentence: '' } );
		expect( displayed ).not.toContain( back );
	} );

	it( 'keeps the count, the notes about the import and the buttons in a footer, and displays the next page from the top and the text field above the footer', async () => {
		config.locale = 'en-US';
		fetchPairs.mockImplementation( ( source, page ) =>
			Promise.resolve( {
				page,
				pages: 2,
				total: 21,
				capped: false,
				pairs: [ { old: `/old-${ page }/`, new: `/new-${ page }/` } ],
				unresolved: [],
				csv: '#',
				moving: false,
			} )
		);
		const host = window.document.createElement( 'div' );
		window.document.body.appendChild( host );
		const root = createRoot( host );
		const wait = () =>
			new Promise( ( resolve ) => window.setTimeout( resolve, 20 ) );
		flushSync( () =>
			root.render(
				createElement( RedirectsModal, {
					source: { change: 'a' },
					redirects: {
						served: false,
						provider: {
							name: 'Rank Math',
							url: '#',
							notes: [ 'A note.' ],
						},
					},
					onClose: () => {},
				} )
			)
		);
		await wait();

		const footer = window.document.querySelector(
			'.kiln-hierarchy-guard-modal__footer'
		);
		expect( footer.textContent ).toContain( 'of 21' );
		expect( footer.textContent ).toContain( 'Copy as text' );
		expect( footer.querySelector( 'table' ) ).toBe( null );
		expect(
			footer.querySelector( '.description' )?.nextElementSibling.className
		).toBe( 'kiln-hierarchy-guard-modal__actions' );

		const content = window.document.querySelector( '[role="document"]' );
		content.scrollTop = 300;
		Array.from( footer.querySelectorAll( 'button' ) )
			.find( ( button ) => 'Next' === button.textContent )
			.click();
		await wait();
		expect( content.textContent ).toContain( '/old-2/' );
		expect( content.scrollTop ).toBe( 0 );

		window.Element.prototype.scrollIntoView = vi.fn();
		Array.from( footer.querySelectorAll( 'button' ) )
			.find( ( button ) => 'Copy as text' === button.textContent )
			.click();
		await wait();
		const field = content.querySelector( 'textarea' );
		expect( window.document.activeElement ).toBe( field );
		expect( field.nextElementSibling, 'Leaves room for the list.' ).toBe(
			footer
		);
		expect( field.scrollIntoView ).toHaveBeenCalledTimes( 1 );
		delete window.Element.prototype.scrollIntoView;
		root.unmount();
	} );
} );
