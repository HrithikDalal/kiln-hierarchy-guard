// @vitest-environment happy-dom
/**
 * Tests for the loading state of the Hierarchy panel.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock( '@wordpress/a11y', () => ( { speak: vi.fn() } ) );
vi.mock( '../../common/api', () => ( {
	// Never resolves, so the spinner stays.
	fetchHierarchy: () => new Promise( () => {} ),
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
	PluginPostStatusInfo: ( { children } ) => children,
	store: {},
} ) );

const { speak } = await import( '@wordpress/a11y' );
const { createElement, createRoot, flushSync } =
	await import( '@wordpress/element' );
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
	 * Renders the plugin and counts the "Loading…" announcements.
	 *
	 * @param {boolean} shown Whether core displays the panel.
	 * @return {Promise<number>} Number of announcements.
	 */
	const loadingSaid = async ( shown ) => {
		globalThis.panelShown = shown;
		const root = createRoot( window.document.createElement( 'div' ) );
		flushSync( () => root.render( createElement( HierarchyPlugin ) ) );
		await settle();
		const said = speak.mock.calls.filter(
			( [ text ] ) => 'Loading…' === text
		).length;
		root.unmount();
		return said;
	};

	it( 'says “Loading…” only while the panel is on screen, though stored as open', async () => {
		expect( await loadingSaid( false ) ).toBe( 0 );
		expect( await loadingSaid( true ) ).toBe( 1 );
		expect( speak ).toHaveBeenCalledWith( 'Loading…', 'polite' );
	} );
} );
