// @vitest-environment happy-dom
/**
 * Tests for the "Move to Trash" button of the trash dialog.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock( '@wordpress/a11y', () => ( { speak: vi.fn() } ) );

const about = {};
const total = {};
const answer = {};
vi.mock( '../../common/api', () => ( {
	trashPreview: () =>
		answer.failed
			? Promise.reject( new Error( 'offline' ) )
			: Promise.resolve( { ...answer } ),
} ) );

const { createElement, createRoot, flushSync } =
	await import( '@wordpress/element' );
const { speak } = await import( '@wordpress/a11y' );
const { default: config } = await import( '../../common/config' );
const { default: TrashDialog } = await import( '../trash-dialog' );

/**
 * Waits for React and the preview.
 *
 * @return {Promise<void>} Resolves after a short delay.
 */
const settle = () =>
	new Promise( ( resolve ) => window.setTimeout( resolve, 20 ) );

beforeEach( () => {
	config.cap = 1000;
	config.urlsChange = true;
	config.policyCopy = {
		reparent: {
			label: 'Move subpages up one level',
			description: 'Their URLs change.',
		},
		trash_children: { label: 'Trash subpages too', description: '' },
		keep: { label: 'Leave subpages where they are', description: '' },
	};
	Object.assign( about, {
		id: 7,
		title: 'About',
		children: 2,
		descendants: { count: 2, capped: false },
		policy: 'reparent',
		fallback: false,
		denied: true,
		denied_trash: true,
		staying: 0,
		only: null,
		front: false,
		to: null,
		example: {
			from: '/about/team/',
			to: '/team/',
			kept: '/about__trashed/team/',
			direct: true,
		},
	} );
	Object.assign( total, {
		count: 2,
		capped: false,
		staying: 0,
		front: false,
	} );
	Object.assign( answer, {
		policy: 'keep',
		more: 0,
		total,
		pages: [ about ],
		failed: false,
	} );
	speak.mockClear();
} );

afterEach( () => {
	config.recorded = true;
	config.urlsChange = false;
	window.document.body.innerHTML = '';
} );

describe( 'the trash dialog’s Move to Trash', () => {
	it( 'ignores a second press while busy and keeps focus on it', async () => {
		const onConfirm = vi.fn();
		const host = window.document.createElement( 'div' );
		window.document.body.appendChild( host );
		const root = createRoot( host );
		flushSync( () =>
			root.render(
				createElement( TrashDialog, {
					ids: [ 7 ],
					selectedIds: [ 7 ],
					selected: 1,
					withChildren: 1,
					title: 'About',
					children: 2,
					capped: false,
					policy: 'reparent',
					onCancel: () => {},
					onConfirm,
				} )
			)
		);
		await settle();
		const button = () =>
			Array.from( window.document.querySelectorAll( 'button' ) ).find(
				( item ) => 'Move to Trash' === item.textContent
			);
		button().focus();

		button().click();
		await settle();

		expect( onConfirm ).toHaveBeenCalledTimes( 1 );
		expect( onConfirm ).toHaveBeenCalledWith( 'reparent' );
		expect( button().disabled ).toBe( false );
		expect( button().getAttribute( 'aria-disabled' ) ).toBe( 'true' );
		expect( window.document.activeElement ).toBe( button() );

		button().click();
		await settle();

		expect( onConfirm ).toHaveBeenCalledTimes( 1 );
		root.unmount();
	} );

	it( 'announces for a chosen option only the note about subpages the user can’t change', async () => {
		const host = window.document.createElement( 'div' );
		window.document.body.appendChild( host );
		const root = createRoot( host );
		flushSync( () =>
			root.render(
				createElement( TrashDialog, {
					ids: [ 7 ],
					selectedIds: [ 7 ],
					selected: 1,
					withChildren: 1,
					title: 'About',
					children: 2,
					capped: false,
					policy: 'reparent',
					onCancel: () => {},
					onConfirm: () => {},
				} )
			)
		);
		await settle();
		speak.mockClear();

		window.document
			.querySelector( 'input[value="trash_children"]' )
			.click();
		await settle();

		const shown = Array.from(
			window.document.querySelectorAll(
				'#kiln-hierarchy-guard-trash-sentence p'
			)
		).map( ( line ) => line.textContent );
		expect( shown ).toHaveLength( 2 );
		expect( shown[ 1 ] ).toBe(
			'You can’t move some of the subpages to the Trash. They’ll stay where they are.'
		);
		expect( speak ).toHaveBeenCalledTimes( 1 );
		expect( speak ).toHaveBeenCalledWith( shown[ 1 ], 'polite' );

		speak.mockClear();
		window.document.querySelector( 'input[value="keep"]' ).click();
		await settle();

		expect( speak ).not.toHaveBeenCalled();
		root.unmount();
	} );

	it.each( [ true, null ] )(
		'announces for several pages that too many subpages move up instead (fallback: %s)',
		async ( fallback ) => {
			about.fallback = fallback;
			const host = window.document.createElement( 'div' );
			window.document.body.appendChild( host );
			const root = createRoot( host );
			flushSync( () =>
				root.render(
					createElement( TrashDialog, {
						ids: [ 7 ],
						selectedIds: [ 7, 8 ],
						selected: 2,
						withChildren: 1,
						title: '',
						children: 0,
						capped: false,
						policy: 'reparent',
						onCancel: () => {},
						onConfirm: () => {},
					} )
				)
			);
			await settle();
			speak.mockClear();

			window.document
				.querySelector( 'input[value="trash_children"]' )
				.click();
			await settle();

			expect( speak.mock.calls ).toEqual( [
				[
					'A page with more than 1,000 subpages has them moved up instead. You can’t move some of the subpages to the Trash. They’ll stay where they are.',
					'polite',
				],
			] );
			root.unmount();
		}
	);

	it( 'displays and announces why some subpages stay out of the Trash', async () => {
		Object.assign( about, {
			policy: 'trash_children',
			staying: 1,
			denied: false,
			denied_trash: false,
		} );
		const host = window.document.createElement( 'div' );
		window.document.body.appendChild( host );
		const root = createRoot( host );
		speak.mockClear();
		flushSync( () =>
			root.render(
				createElement( TrashDialog, {
					ids: [ 7 ],
					selectedIds: [ 7 ],
					selected: 1,
					withChildren: 1,
					title: 'About',
					children: 2,
					capped: false,
					policy: 'trash_children',
					onCancel: () => {},
					onConfirm: () => {},
				} )
			)
		);
		await settle();

		const shown = Array.from(
			window.document.querySelectorAll(
				'#kiln-hierarchy-guard-trash-sentence p'
			)
		).map( ( line ) => line.textContent );
		expect( shown ).toEqual( [
			'“About” has 2 subpages. 1 of them goes to the Trash too. Restoring “About” restores it with its original status.',
			'The front page, posts page and privacy policy page don’t go to the Trash with their parent.',
		] );
		expect( speak ).toHaveBeenLastCalledWith( shown.join( ' ' ), 'polite' );
		root.unmount();
	} );

	it( 'trashes without asking when every subpage is selected too, and says so', async () => {
		total.count = 0;
		about.denied = false;
		const onConfirm = vi.fn();
		const root = createRoot( window.document.createElement( 'div' ) );
		flushSync( () =>
			root.render(
				createElement( TrashDialog, {
					ids: [ 7 ],
					selectedIds: [ 7, 8, 9 ],
					selected: 3,
					withChildren: 1,
					title: '',
					children: 0,
					capped: false,
					policy: 'keep',
					onCancel: () => {},
					onConfirm,
				} )
			)
		);
		await settle();

		expect( onConfirm ).toHaveBeenCalledTimes( 1 );
		expect( onConfirm ).toHaveBeenCalledWith( 'keep' );
		expect(
			window.document.getElementById(
				'kiln-hierarchy-guard-trash-sentence'
			).textContent
		).toBe(
			'1 of the selected pages has subpages. All of their subpages are selected too.'
		);
		expect( window.document.querySelector( 'input' ) ).toBeNull();
		root.unmount();
	} );

	it( 'asks when only pages past the preview’s limit have subpages that aren’t selected', async () => {
		Object.assign( answer, { more: 1, pages: [] } );
		const onConfirm = vi.fn();
		const host = window.document.createElement( 'div' );
		window.document.body.appendChild( host );
		const root = createRoot( host );
		flushSync( () =>
			root.render(
				createElement( TrashDialog, {
					ids: [ 7, 8 ],
					selectedIds: [ 7, 8 ],
					selected: 2,
					withChildren: 2,
					title: '',
					children: 0,
					capped: false,
					policy: 'reparent',
					onCancel: () => {},
					onConfirm,
				} )
			)
		);
		await settle();

		expect( onConfirm ).not.toHaveBeenCalled();
		expect(
			window.document.getElementById(
				'kiln-hierarchy-guard-trash-sentence'
			).textContent
		).toBe(
			'2 of the selected pages have subpages. Apart from the selected pages, that’s 2 subpages. The subpages stay where they are, and their URLs will contain “__trashed” until you move them.'
		);
		expect(
			window.document.querySelector( 'input[value="keep"]' ).checked
		).toBe( true );
		root.unmount();
	} );
} );

describe( 'the trash dialog without options', () => {
	/**
	 * Opens the dialog and returns its sentences, error and buttons.
	 *
	 * @param {number[]} selectedIds IDs of the selected pages. Only 7 has subpages.
	 * @return {Promise<{text: string, error: string|undefined, buttons: string[], options: number}>} What the dialog shows.
	 */
	async function opened( selectedIds ) {
		const host = window.document.createElement( 'div' );
		window.document.body.appendChild( host );
		const root = createRoot( host );
		flushSync( () =>
			root.render(
				createElement( TrashDialog, {
					ids: [ 7 ],
					selectedIds,
					selected: selectedIds.length,
					withChildren: 1,
					title: 'About',
					children: 2,
					capped: false,
					policy: 'keep',
					onCancel: () => {},
					onConfirm: () => {},
				} )
			)
		);
		await settle();
		const doc = window.document;
		const shown = {
			text: doc.getElementById( 'kiln-hierarchy-guard-trash-sentence' )
				.textContent,
			error: doc.querySelector( '.components-notice__content' )
				?.textContent,
			buttons: Array.from(
				doc.querySelectorAll( 'button' ),
				( button ) => button.textContent
			).filter( Boolean ),
			options: doc.querySelectorAll( 'input' ).length,
		};
		root.unmount();
		return shown;
	}

	const several =
		'1 of the selected pages has subpages. Apart from the selected pages, that’s 2 subpages.';

	beforeEach( () => {
		config.recorded = false;
		about.policy = 'keep';
	} );

	it.each( [
		[
			'one page',
			[ 7 ],
			() => {},
			'“About” has 2 subpages. They stay where they are, and their URLs change until you move them.',
		],
		[
			'several pages',
			[ 7, 8 ],
			() => {},
			several +
				' The subpages stay where they are, and their URLs will contain “__trashed” until you move them.',
		],
		[
			'one page, Plain permalinks',
			[ 7 ],
			() => {
				config.urlsChange = false;
				about.example = null;
			},
			'“About” has 2 subpages. They stay where they are.',
		],
		[
			'several pages, Plain permalinks',
			[ 7, 8 ],
			() => {
				config.urlsChange = false;
				about.example = null;
			},
			several + ' The subpages stay where they are.',
		],
		[
			'one page, the front page is a subpage',
			[ 7 ],
			() => {
				about.front = true;
				total.front = true;
			},
			'“About” has 2 subpages. They stay where they are. Their URLs change until you move them, except the front page’s.',
		],
		[
			'several pages, the front page is a subpage',
			[ 7, 8 ],
			() => {
				about.front = true;
				total.front = true;
			},
			several +
				' The subpages stay where they are, and their URLs will contain “__trashed” until you move them. The front page’s URL stays the same.',
		],
		[
			'more pages than the preview describes',
			[ 7, 8 ],
			() => {
				answer.more = 1;
				about.example = null;
			},
			several +
				' The subpages stay where they are, and their URLs will contain “__trashed” until you move them.',
		],
	] )(
		'says what happens: %s',
		async ( name, selectedIds, prepare, sentence ) => {
			prepare();
			const shown = await opened( selectedIds );

			expect( shown.text ).toBe( sentence );
			expect( shown.options ).toBe( 0 );
			expect( shown.buttons ).toEqual( [ 'Cancel', 'Move to Trash' ] );
			expect( speak ).toHaveBeenCalledWith( sentence, 'polite' );
		}
	);

	it.each( [
		[ 'one page', [ 7 ] ],
		[ 'several pages', [ 7, 8 ] ],
	] )(
		'says that the subpages stay when they couldn’t be checked: %s',
		async ( name, selectedIds ) => {
			answer.failed = true;
			const shown = await opened( selectedIds );

			expect( shown.error ).toBe(
				'The subpages couldn’t be checked. If you continue, they’ll stay where they are.'
			);
			expect( shown.options ).toBe( 0 );
			expect( shown.buttons ).toEqual( [ 'Cancel', 'Move to Trash' ] );
		}
	);
} );
