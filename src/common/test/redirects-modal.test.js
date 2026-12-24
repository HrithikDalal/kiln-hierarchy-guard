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

/**
 * Opens the modal with a number of redirects and returns what is announced.
 *
 * @param {number} total Number of redirects.
 * @return {Promise<string[]>} Announced texts.
 */
async function announced( total ) {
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
	} );
	const host = window.document.createElement( 'div' );
	window.document.body.appendChild( host );
	const root = createRoot( host );
	flushSync( () =>
		root.render(
			createElement( RedirectsModal, {
				source: { change: 'a' },
				redirects: { served: true, provider: null },
				onClose: () => {},
			} )
		)
	);
	await new Promise( ( resolve ) => window.setTimeout( resolve, 20 ) );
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
} );
