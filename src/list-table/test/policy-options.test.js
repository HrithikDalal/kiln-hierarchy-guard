/**
 * Tests for the policies in the trash dialog.
 */
import { describe, expect, it } from 'vitest';
import { policyOptions } from '../trash-choice';

describe( 'the trash dialog’s policy options', () => {
	it( 'are the policies the setting accepts, in its order', () => {
		expect( policyOptions() ).toEqual( [
			'reparent',
			'trash_children',
			'keep',
		] );
	} );
} );
