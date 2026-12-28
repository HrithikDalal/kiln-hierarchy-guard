/**
 * Tests for loading the hierarchy and announcing saves.
 */
import { describe, expect, it } from 'vitest';
import { needsHierarchy, savesFirstSlug, saveStep } from '../state';

describe( 'when the hierarchy loads', () => {
	const page = { postId: 5, opened: false, urlEdited: false };

	it( 'loads once the panel is open or the slug or parent is edited', () => {
		expect( needsHierarchy( true, { ...page, opened: true } ) ).toBe(
			true
		);
		expect( needsHierarchy( true, { ...page, urlEdited: true } ) ).toBe(
			true
		);
	} );

	it( 'loads at once for a page with subpages', () => {
		expect( needsHierarchy( true, page, true ) ).toBe( true );
		expect( needsHierarchy( false, page, true ) ).toBe( false );
	} );

	it( 'loads nothing while nothing shows it, for an unsaved page, or an unsupported type', () => {
		expect( needsHierarchy( true, page ) ).toBe( false );
		expect(
			needsHierarchy( true, { ...page, postId: 0, opened: true } )
		).toBe( false );
		expect( needsHierarchy( false, { ...page, opened: true } ) ).toBe(
			false
		);
	} );
} );

describe( 'which save is announced', () => {
	const idle = {
		saving: false,
		autosaving: false,
		saved: false,
		urlEdited: false,
	};

	it( 'announces a save that started with the slug or parent edited, once it succeeds', () => {
		let step = saveStep( false, {
			...idle,
			saving: true,
			urlEdited: true,
		} );
		expect( step ).toEqual( { marked: true, announce: false } );
		// The editor clears the edits before the save ends.
		step = saveStep( step.marked, { ...idle, saving: true } );
		expect( step ).toEqual( { marked: true, announce: false } );
		step = saveStep( step.marked, { ...idle, saved: true } );
		expect( step ).toEqual( { marked: false, announce: true } );
		step = saveStep( step.marked, { ...idle, saved: true } );
		expect( step ).toEqual( { marked: false, announce: false } );
	} );

	it( 'announces nothing for a failed save, an autosave, or a save without the edit', () => {
		expect( saveStep( true, idle ) ).toEqual( {
			marked: false,
			announce: false,
		} );
		expect(
			saveStep( false, {
				...idle,
				saving: true,
				autosaving: true,
				urlEdited: true,
			} )
		).toEqual( { marked: false, announce: false } );
		expect(
			saveStep( true, { ...idle, saving: true, autosaving: true } )
		).toEqual( { marked: true, announce: false } );
		expect( saveStep( false, { ...idle, saving: true } ) ).toEqual( {
			marked: false,
			announce: false,
		} );
		expect( saveStep( false, { ...idle, saved: true } ) ).toEqual( {
			marked: false,
			announce: false,
		} );
	} );
} );

describe( 'a draft that gets its first slug', () => {
	const editor = ( { slug, status, edited = status } ) => ( {
		getCurrentPostAttribute: ( name ) => ( { slug, status } )[ name ],
		getEditedPostAttribute: () => edited,
	} );

	it.each( [
		[ 'published', { edited: 'publish' }, true ],
		[ 'saved as private', { edited: 'private' }, true ],
		[ 'saved as a draft', {}, false ],
		[ 'with a slug', { slug: 'team', edited: 'publish' }, false ],
		[ 'never saved', { status: 'auto-draft', edited: 'publish' }, false ],
		[ 'published already', { status: 'publish' }, false ],
	] )( 'is told by its status: %s', ( name, fields, gets ) => {
		expect(
			savesFirstSlug( editor( { slug: '', status: 'draft', ...fields } ) )
		).toBe( gets );
	} );

	it( 'marks the save, so that the notice is shown', () => {
		expect(
			saveStep( false, {
				saving: true,
				autosaving: false,
				saved: false,
				urlEdited: false,
				getsSlug: true,
			} ).marked
		).toBe( true );
	} );
} );
