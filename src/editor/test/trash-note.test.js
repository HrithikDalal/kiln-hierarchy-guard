// @vitest-environment happy-dom
/**
 * Tests for the line above the "Move to trash" button and for saves in the
 * block editor.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const NOTE =
	'Trashing this page leaves its 2 subpages where they are, but changes their URLs.';

// Editor data that the plugin reads, and whether the user can trash the page.
const editor = vi.hoisted( () => ( { state: {}, canTrash: true } ) );
const createNotice = vi.hoisted( () => vi.fn() );

vi.mock( '@wordpress/a11y', () => ( { speak: vi.fn() } ) );
vi.mock( '../../common/api', () => ( {
	fetchHierarchy: vi.fn(),
	fetchPairs: vi.fn(),
} ) );
vi.mock( '../../common/redirects-modal', () => ( {
	default: () => 'The redirects.',
} ) );
vi.mock( '@wordpress/data', () => ( {
	useSelect: () => editor.state,
	useDispatch: () => ( { createNotice, removeNotice: () => {} } ),
} ) );
vi.mock( '@wordpress/editor', () => ( {
	PluginDocumentSettingPanel: () => null,
	PluginPrePublishPanel: ( { children } ) => children,
	PluginPostStatusInfo: ( { className, children } ) => (
		<div className={ className }>{ children }</div>
	),
	PostTrashCheck: ( { children } ) => ( editor.canTrash ? children : null ),
	store: {},
} ) );

const { createElement, createRoot, flushSync } =
	await import( '@wordpress/element' );
const { fetchHierarchy, fetchPairs } = await import( '../../common/api' );
const { default: config } = await import( '../../common/config' );
const { default: HierarchyPlugin } = await import( '../panel' );

const closed = {
	postId: 5,
	postType: 'page',
	status: 'publish',
	urlEdited: false,
	saving: false,
	autosaving: false,
	saved: false,
	opened: false,
};
const hierarchy = ( fields = {} ) => ( {
	urls_change: true,
	front: '',
	descendants: { count: 2, capped: false },
	redirects: { served: false, recorded: true, provider: null },
	latest_change: null,
	trash_note: NOTE,
	...fields,
} );

/**
 * Waits for React and the requests.
 *
 * @return {Promise<void>} Resolves after a short delay.
 */
const settle = () =>
	new Promise( ( resolve ) => window.setTimeout( resolve, 20 ) );

let box;
let root;

/**
 * Renders the plugin with the given editor data.
 *
 * @param {Object} state Values that differ from a page with the panel closed.
 */
async function show( state = {} ) {
	editor.state = { ...closed, ...state };
	flushSync( () => root.render( createElement( HierarchyPlugin ) ) );
	await settle();
}

beforeEach( () => {
	config.locale = 'en-US';
	config.postTypes = [ 'page' ];
	config.hasSubpages = true;
	editor.canTrash = true;
	createNotice.mockClear();
	fetchHierarchy.mockReset();
	fetchPairs.mockReset();
	box = window.document.createElement( 'div' );
	root = createRoot( box );
} );

afterEach( () => {
	root.unmount();
	config.hasSubpages = false;
} );

describe( 'the line above “Move to trash”', () => {
	it( 'says what happens to the subpages, without opening the panel', async () => {
		fetchHierarchy.mockResolvedValue( hierarchy() );
		await show();

		expect( fetchHierarchy ).toHaveBeenCalledTimes( 1 );
		expect( box.textContent ).toBe( NOTE );
	} );

	it( 'loads nothing for a page without subpages', async () => {
		config.hasSubpages = false;
		await show();

		expect( fetchHierarchy ).not.toHaveBeenCalled();
		expect( box.innerHTML ).toBe( '' );
	} );

	it( 'comes after the warning before a save', async () => {
		fetchHierarchy.mockResolvedValue( hierarchy() );
		await show();
		await show( { urlEdited: true } );

		expect( box.querySelector( '.components-notice' ) ).not.toBeNull();
		expect( box.firstChild.lastChild.textContent ).toBe( NOTE );
	} );

	it( 'is left out when the user can’t trash the page', async () => {
		editor.canTrash = false;
		fetchHierarchy.mockResolvedValue( hierarchy() );
		await show();

		expect( box.textContent ).toBe( '' );
	} );

	it( 'follows a saved parent', async () => {
		fetchHierarchy
			.mockResolvedValueOnce( hierarchy() )
			.mockResolvedValue( hierarchy( { trash_note: 'After.' } ) );
		await show();
		await show( { urlEdited: true, saving: true } );
		await show( { saved: true } );

		expect( box.textContent ).toBe( 'After.' );
	} );

	it( 'is about the page that is open when another page is opened', async () => {
		fetchHierarchy.mockImplementation( ( id ) =>
			Promise.resolve(
				hierarchy( {
					trash_note: `Page ${ id }.`,
					descendants: { count: id, capped: false },
				} )
			)
		);
		await show( { opened: true } );
		expect( box.textContent ).toBe( 'Page 5.' );

		editor.state = { ...editor.state, postId: 9 };
		flushSync( () => root.render( createElement( HierarchyPlugin ) ) );
		expect( box.textContent, 'Nothing while it loads.' ).toBe( '' );
		await settle();

		expect( fetchHierarchy.mock.calls ).toEqual( [ [ 5 ], [ 9 ] ] );
		expect( box.textContent ).toBe( 'Page 9.' );

		await show( { postId: 9, opened: true, urlEdited: true } );
		expect( box.textContent ).toContain( 'of its 9 subpages.' );
	} );

	it( 'shows when the panel is opened later on a page that had no subpages', async () => {
		config.hasSubpages = false;
		fetchHierarchy.mockResolvedValue( hierarchy() );
		await show();
		expect( box.textContent ).toBe( '' );

		await show( { opened: true } );

		expect( box.textContent ).toBe( NOTE );
	} );

	it( 'is left out after a save when the page can’t be loaded again', async () => {
		fetchHierarchy
			.mockResolvedValueOnce( hierarchy() )
			.mockRejectedValueOnce( new Error( 'offline' ) )
			.mockResolvedValue( hierarchy( { trash_note: 'After.' } ) );
		await show();
		await show( { urlEdited: true, saving: true } );
		await show( { saved: true } );
		expect( box.textContent ).toBe( '' );

		await show( { saved: true, urlEdited: true } );

		expect( box.querySelector( '.components-notice' ) ).not.toBeNull();
		expect( box.firstChild.lastChild.textContent ).toBe( 'After.' );
	} );

	it( 'isn’t loaded again when the page is moved to the Trash', async () => {
		fetchHierarchy.mockResolvedValue( hierarchy() );
		await show();
		await show( { status: 'draft' } );
		expect( fetchHierarchy, 'Another status.' ).toHaveBeenCalledTimes( 2 );

		await show( { status: 'trash' } );

		expect( fetchHierarchy ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'is loaded again when the panel opens after a failed request', async () => {
		fetchHierarchy
			.mockRejectedValueOnce( new Error( 'offline' ) )
			.mockResolvedValue( hierarchy() );
		await show();
		expect( box.textContent ).toBe( '' );

		await show( { opened: true } );

		expect( fetchHierarchy ).toHaveBeenCalledTimes( 2 );
		expect( box.textContent ).toBe( NOTE );
	} );
} );

describe( 'the notice after a save', () => {
	it( 'still opens the redirects when another page is open', async () => {
		fetchHierarchy
			.mockResolvedValueOnce( hierarchy() )
			.mockResolvedValue( hierarchy( { latest_change: 'a' } ) );
		fetchPairs.mockResolvedValue( {
			notice: {
				status: 'warning',
				sentence: '3 old URLs.',
				view: 'View redirects (3)',
				setup_url: '',
			},
		} );
		await show();
		await show( { urlEdited: true, saving: true } );
		await show( { saved: true } );
		expect( createNotice ).toHaveBeenCalledTimes( 1 );

		await show( { postId: 9 } );
		flushSync( () =>
			createNotice.mock.calls[ 0 ][ 2 ].actions[ 0 ].onClick()
		);

		expect( box.textContent ).toContain( 'The redirects.' );
	} );
} );

describe( 'a save that changes URLs, when the page can’t be reloaded', () => {
	it.each( [
		[ 'warns when old URLs are recorded', true, 1 ],
		[ 'says nothing when they aren’t', false, 0 ],
	] )( '%s', async ( name, recorded, notices ) => {
		fetchHierarchy
			.mockResolvedValueOnce(
				hierarchy( {
					redirects: { served: false, recorded, provider: null },
				} )
			)
			.mockRejectedValue( new Error( 'offline' ) );
		await show();
		await show( { urlEdited: true, saving: true } );
		await show( { saved: true } );

		expect( createNotice ).toHaveBeenCalledTimes( notices );
	} );
} );
