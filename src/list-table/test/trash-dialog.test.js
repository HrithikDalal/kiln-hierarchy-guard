// @vitest-environment happy-dom
/**
 * Tests for the "Move to Trash" button of the trash dialog.
 */
import { describe, expect, it, vi } from 'vitest';

vi.mock( '@wordpress/a11y', () => ( { speak: vi.fn() } ) );

const total = { count: 2, capped: false };
const about = {
	id: 7,
	title: 'About',
	children: 2,
	descendants: { count: 2, capped: false },
	policy: 'reparent',
	fallback: false,
	denied: true,
	denied_trash: true,
};
const answer = { policy: 'keep', more: 0, total, pages: [ about ] };
vi.mock( '../../common/api', () => ( {
	trashPreview: () => Promise.resolve( { ...answer } ),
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

describe( 'the trash dialog’s Move to Trash', () => {
	it( 'ignores a second press while busy and keeps focus on it', async () => {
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
			about.fallback = false;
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
		Object.assign( about, { policy: 'reparent', staying: 0 } );
	} );

	it( 'trashes without asking when every subpage is selected too, and says so', async () => {
		total.count = 0;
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
		total.count = 2;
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
		Object.assign( answer, { more: 0, pages: [ about ] } );
	} );

	it.each( [
		[
			'one page',
			[ 7 ],
			'“About” has 2 subpages. They stay where they are, and their URLs change until you move them.',
		],
		[
			'several pages',
			[ 7, 8 ],
			'1 of the selected pages has subpages. Apart from the selected pages, that’s 2 subpages. The subpages stay where they are, and their URLs will contain “__trashed” until you move them.',
		],
	] )(
		'says what happens but offers no options when there is none to choose: %s',
		async ( name, selectedIds, sentence ) => {
			config.recorded = false;
			about.policy = 'keep';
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

			expect(
				window.document.getElementById(
					'kiln-hierarchy-guard-trash-sentence'
				).textContent
			).toBe( sentence );
			expect( window.document.querySelector( 'input' ) ).toBeNull();
			expect(
				Array.from(
					window.document.querySelectorAll( 'button' ),
					( button ) => button.textContent
				).filter( Boolean )
			).toEqual( [ 'Cancel', 'Move to Trash' ] );
			root.unmount();
			config.recorded = true;
			about.policy = 'reparent';
		}
	);
} );
