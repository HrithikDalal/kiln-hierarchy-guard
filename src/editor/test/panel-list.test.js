// @vitest-environment happy-dom
/**
 * Tests for the list of subpages in the Hierarchy panel.
 */
import { describe, expect, it, vi } from 'vitest';

const hierarchy = vi.hoisted( () => ( {
	id: 5,
	ancestors: [ { id: 5, title: 'About', edit_link: null } ],
	children_total: 2,
	children_capped: false,
	descendants: { count: 5, capped: false },
	children: [
		{
			id: 7,
			title: 'Press',
			status: 'draft',
			status_label: 'Draft',
			children_count: 0,
			children_capped: false,
			edit_link:
				'https://example.org/wp-admin/post.php?post=7&action=edit',
		},
		{
			id: 6,
			title: 'Team',
			status: 'publish',
			status_label: 'Published',
			children_count: 3,
			children_capped: false,
			edit_link:
				'https://example.org/wp-admin/post.php?post=6&action=edit',
		},
	],
	show_all: false,
	list_url: '',
	trash_note: '',
	latest_change: null,
} ) );

vi.mock( '@wordpress/a11y', () => ( { speak: vi.fn() } ) );
vi.mock( '../../common/api', () => ( {
	fetchHierarchy: () => Promise.resolve( hierarchy ),
	fetchPairs: () => new Promise( () => {} ),
} ) );
vi.mock( '@wordpress/data', () => ( {
	// Published page with the panel open and no edits.
	useSelect: () => ( {
		postId: 5,
		postType: 'page',
		status: 'publish',
		urlEdited: false,
		saving: false,
		autosaving: false,
		saved: false,
		opened: true,
	} ),
	useDispatch: () => ( { createNotice: () => {}, removeNotice: () => {} } ),
} ) );
vi.mock( '@wordpress/editor', () => ( {
	PluginDocumentSettingPanel: ( { children } ) => children,
	PluginPrePublishPanel: ( { children } ) => children,
	PluginPostStatusInfo: ( { children } ) => children,
	store: {},
} ) );

const { createElement, createRoot, flushSync } =
	await import( '@wordpress/element' );
const { default: config } = await import( '../../common/config' );
const { default: HierarchyPlugin } = await import( '../panel' );

describe( 'the Hierarchy panel’s subpages', () => {
	it( 'keep their separators from screen readers, as the classic box does', async () => {
		config.postTypes = [ 'page' ];
		const box = window.document.createElement( 'div' );
		const root = createRoot( box );
		flushSync( () => root.render( createElement( HierarchyPlugin ) ) );
		await new Promise( ( resolve ) => window.setTimeout( resolve, 20 ) );

		const items = Array.from(
			box.querySelectorAll( '.kiln-hierarchy-guard-panel__list li' ),
			( item ) => item.innerHTML
		);
		root.unmount();

		expect( items ).toEqual( [
			'<a href="https://example.org/wp-admin/post.php?post=7&amp;action=edit">Press</a><span aria-hidden="true"> — </span>Draft',
			'<a href="https://example.org/wp-admin/post.php?post=6&amp;action=edit">Team</a><span aria-hidden="true"> · </span>3 subpages',
		] );
	} );
} );
