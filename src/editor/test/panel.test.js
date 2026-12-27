// @vitest-environment happy-dom
/**
 * Tests for the loading state of the Hierarchy panel.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock( '@wordpress/a11y', () => ( { speak: vi.fn() } ) );
vi.mock( '../../common/api', () => ( {
	// Never resolves by default, so the spinner stays.
	fetchHierarchy: vi.fn( () => new Promise( () => {} ) ),
	fetchPairs: () => new Promise( () => {} ),
} ) );
vi.mock( '@wordpress/data', () => ( {
	// Published page with an edited slug and the panel stored as open.
	useSelect: () => ( {
		postId: 5,
		postType: 'page',
		status: 'publish',
		urlEdited: true,
		saving: false,
		autosaving: false,
		saved: false,
		opened: true,
	} ),
	useDispatch: () => ( { createNotice: () => {}, removeNotice: () => {} } ),
} ) );
vi.mock( '@wordpress/editor', () => ( {
	// Core renders the panel's content only while the sidebar displays it.
	PluginDocumentSettingPanel: ( { children } ) =>
		globalThis.panelShown ? children : null,
	PluginPrePublishPanel: ( { children } ) => children,
	PluginPostStatusInfo: ( { children } ) => children,
	store: {},
} ) );

const { speak } = await import( '@wordpress/a11y' );
const { createElement, createRoot, flushSync } =
	await import( '@wordpress/element' );
const { fetchHierarchy } = await import( '../../common/api' );
const { default: config } = await import( '../../common/config' );
const { default: HierarchyPlugin } = await import( '../panel' );

/**
 * Waits for React and the requests.
 *
 * @return {Promise<void>} Resolves after a short delay.
 */
const settle = () =>
	new Promise( ( resolve ) => window.setTimeout( resolve, 20 ) );

describe( 'the Hierarchy panel while it loads', () => {
	beforeEach( () => {
		config.postTypes = [ 'page' ];
		speak.mockClear();
	} );

	/**
	 * Renders the plugin and returns what is announced.
	 *
	 * @param {boolean} shown Whether core displays the panel.
	 * @return {Promise<string[]>} Announced texts.
	 */
	const said = async ( shown ) => {
		speak.mockClear();
		globalThis.panelShown = shown;
		const root = createRoot( window.document.createElement( 'div' ) );
		flushSync( () => root.render( createElement( HierarchyPlugin ) ) );
		await settle();
		root.unmount();
		return speak.mock.calls.map( ( [ text ] ) => text );
	};

	it( 'says “Loading…” only while the panel is on screen, though stored as open', async () => {
		expect( await said( false ) ).toEqual( [] );
		expect( await said( true ) ).toEqual( [ 'Loading…' ] );
		expect( speak ).toHaveBeenCalledWith( 'Loading…', 'polite' );
	} );

	it( 'says “Hierarchy loaded.” when the spinner is replaced by the hierarchy, but not by an error', async () => {
		fetchHierarchy.mockResolvedValueOnce( {
			ancestors: [],
			children: [],
			children_total: 0,
			children_capped: false,
			descendants: { count: 0, capped: false },
			redirects: { served: false, provider: null },
			latest_change: null,
		} );
		expect( await said( true ) ).toEqual( [
			'Loading…',
			'Hierarchy loaded.',
		] );

		fetchHierarchy.mockRejectedValueOnce( new Error( 'No.' ) );
		expect( await said( true ) ).not.toContain( 'Hierarchy loaded.' );
	} );
} );
