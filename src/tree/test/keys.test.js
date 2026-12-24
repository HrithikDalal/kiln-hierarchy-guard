/**
 * Tests for the keyboard actions of the Tree view.
 */
import { describe, expect, it } from 'vitest';
import { keyAction } from '../tree';

describe( 'a key on a tree row', () => {
	it( 'moves between rows with Down, Up, Home and End, whatever the row', () => {
		expect( keyAction( 'ArrowDown', false, null, false ) ).toBe( 'next' );
		expect( keyAction( 'ArrowUp', false, 'true', true ) ).toBe(
			'previous'
		);
		expect( keyAction( 'Home', true, 'false', false ) ).toBe( 'first' );
		expect( keyAction( 'End', false, null, false ) ).toBe( 'last' );
	} );

	it( 'opens a closed row with Right, moves into an open one, and stays on one without subpages', () => {
		expect( keyAction( 'ArrowRight', false, 'false', false ) ).toBe(
			'expand'
		);
		expect( keyAction( 'ArrowRight', false, 'true', true ) ).toBe(
			'child'
		);
		expect( keyAction( 'ArrowRight', false, 'true', false ) ).toBe(
			'stay'
		);
		expect( keyAction( 'ArrowRight', false, null, false ) ).toBe( 'stay' );
	} );

	it( 'closes an open row with Left, or moves to its parent', () => {
		expect( keyAction( 'ArrowLeft', false, 'true', true ) ).toBe(
			'collapse'
		);
		expect( keyAction( 'ArrowLeft', false, 'false', false ) ).toBe(
			'parent'
		);
		expect( keyAction( 'ArrowLeft', false, null, false ) ).toBe( 'parent' );
	} );

	it( 'swaps Left and Right right to left', () => {
		expect( keyAction( 'ArrowLeft', true, 'false', false ) ).toBe(
			'expand'
		);
		expect( keyAction( 'ArrowRight', true, 'true', true ) ).toBe(
			'collapse'
		);
	} );

	it( 'leaves every other key alone', () => {
		expect( keyAction( 'Enter', false, 'false', false ) ).toBe( '' );
		expect( keyAction( 'a', true, 'true', true ) ).toBe( '' );
	} );
} );
