/**
 * Routes and requests.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock( '@wordpress/api-fetch', () => ( {
	default: vi.fn( () => Promise.resolve( {} ) ),
} ) );

const { default: apiFetch } = await import( '@wordpress/api-fetch' );
const { dismissNudge, fetchPairs, hierarchyPath, trashPreview } =
	await import( '../api' );
const { default: config } = await import( '../config' );

describe( 'routes', () => {
	beforeEach( () => {
		// As the server prints them.
		config.namespace = 'kiln-hierarchy-guard/v1';
	} );

	it( 'asks for a page of children, 50 at a time for the tree', () => {
		expect( hierarchyPath( 42 ) ).toBe(
			'/kiln-hierarchy-guard/v1/posts/42/hierarchy?children_page=1'
		);
		expect( hierarchyPath( 42, 2, 50 ) ).toBe(
			'/kiln-hierarchy-guard/v1/posts/42/hierarchy?children_page=2&children_per_page=50'
		);
		expect( hierarchyPath( 42, 2, 50, true ) ).toBe(
			'/kiln-hierarchy-guard/v1/posts/42/hierarchy?children_page=2&children_per_page=50&tree=1'
		);
	} );

	it( 'asks for a page of a change’s pairs', () => {
		fetchPairs( { change: 'x-1' }, 2 );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/kiln-hierarchy-guard/v1/changes/x-1/pairs?page=2&per_page=20',
		} );
	} );
} );

describe( 'the trash preview', () => {
	it( 'sends every page it asks about in the body of a POST, as many as a screen holds', () => {
		config.namespace = 'kiln-hierarchy-guard/v1';
		const ids = Array.from(
			{ length: 999 },
			( _, index ) => 100000 + index
		);

		trashPreview( ids );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/kiln-hierarchy-guard/v1/trash-preview',
			method: 'POST',
			data: { ids },
		} );
	} );
} );

describe( 'dismissing the nudge', () => {
	it( 'posts the plugin’s own action with the nonce the nudge carries', async () => {
		const fetch = vi.fn( () => Promise.resolve( {} ) );
		vi.stubGlobal( 'window', {
			fetch,
			ajaxurl: '/wp-admin/admin-ajax.php',
			URLSearchParams,
		} );
		try {
			await dismissNudge( 'n0nce' );
		} finally {
			vi.unstubAllGlobals();
		}

		const [ url, request ] = fetch.mock.calls[ 0 ];
		expect( url ).toBe( '/wp-admin/admin-ajax.php' );
		expect( request.method ).toBe( 'POST' );
		expect( String( request.body ) ).toBe(
			'action=kiln_hierarchy_guard_dismiss_nudge&_ajax_nonce=n0nce'
		);
	} );
} );
