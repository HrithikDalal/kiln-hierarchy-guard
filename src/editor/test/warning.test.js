/**
 * Tests for the block editor's warning.
 */
import { beforeAll, describe, expect, it } from 'vitest';
import config from '../../common/config';
import { warningOf } from '../warning';

const page = ( fields = {} ) => ( {
	urls_change: true,
	descendants: { count: 3, capped: false },
	redirects: { served: false, recorded: true, provider: null },
	...fields,
} );

beforeAll( () => {
	// Use the same number format on every machine.
	config.locale = 'en-US';
} );

describe( 'the warning before a save', () => {
	it( 'says the URLs change and what happens to the old ones, by whether the type is served', () => {
		expect( warningOf( page(), true ) ).toBe(
			'Saving will change the URLs of this page and of its 3 subpages. After you save, you’ll get a list of the redirects to add.'
		);
		expect(
			warningOf(
				page( {
					redirects: {
						served: true,
						recorded: true,
						provider: null,
					},
				} ),
				true
			)
		).toBe(
			'Saving will change the URLs of this page and of its 3 subpages. The old URLs will redirect to the new ones.'
		);
	} );

	it( 'says that links may stop working when old URLs aren’t recorded', () => {
		expect(
			warningOf(
				page( {
					redirects: {
						served: false,
						recorded: false,
						provider: null,
					},
				} ),
				true
			)
		).toBe(
			'Saving will change the URLs of this page and of its 3 subpages. Links to the old URLs may stop working.'
		);
	} );

	it( 'says that the front page keeps its URL', () => {
		expect( warningOf( page( { front: 'below' } ), true ) ).toBe(
			'Saving will change the URLs of this page and of its 3 subpages. After you save, you’ll get a list of the redirects to add. The front page’s URL stays the same.'
		);
		expect( warningOf( page( { front: 'self' } ), true ) ).toBe(
			'Saving will change the URLs of its 3 subpages. After you save, you’ll get a list of the redirects to add.'
		);
		expect(
			warningOf(
				page( {
					front: 'self',
					descendants: { count: 0, capped: false },
				} ),
				true
			),
			'The front page without subpages.'
		).toBe( '' );
	} );

	it( 'says nothing where the front page is the only subpage', () => {
		const one = { count: 1, capped: false };
		expect(
			warningOf( page( { front: 'below', descendants: one } ), true )
		).toBe( '' );
		expect(
			warningOf( page( { front: '', descendants: one } ), true )
		).not.toBe( '' );
	} );

	it( 'says nothing where the server says no URL changes, as under plain permalinks', () => {
		expect( warningOf( page( { urls_change: false } ), true ) ).toBe( '' );
	} );

	it( 'names only the subpages of a page without a public URL', () => {
		const hidden = { urls_change: false, subpages_only: true };
		expect( warningOf( page( hidden ), true ) ).toBe(
			'Saving will change the URLs of its published subpages. After you save, you’ll get a list of the redirects to add.'
		);
		expect( warningOf( page( { ...hidden, front: 'below' } ), true ) ).toBe(
			'Saving will change the URLs of its published subpages. After you save, you’ll get a list of the redirects to add. The front page’s URL stays the same.'
		);
	} );

	it( 'says nothing before the slug or parent is edited, before the page loads, or without subpages', () => {
		expect( warningOf( page(), false ) ).toBe( '' );
		expect( warningOf( null, true ) ).toBe( '' );
		expect(
			warningOf(
				page( { descendants: { count: 0, capped: false } } ),
				true
			)
		).toBe( '' );
	} );
} );
