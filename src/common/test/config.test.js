/**
 * Tests for the default values of the script settings.
 */
import { afterEach, describe, expect, it, vi } from 'vitest';

/**
 * Loads the settings again.
 *
 * @param {Object|undefined} printed Settings printed by PHP.
 * @return {Promise<Object>} Settings that the scripts use.
 */
async function load( printed ) {
	globalThis.kilnHierarchyGuard = printed;
	vi.resetModules();
	return ( await import( '../config' ) ).default;
}

describe( 'the script settings', () => {
	afterEach( () => {
		delete globalThis.kilnHierarchyGuard;
	} );

	it( 'have a default for a value that PHP doesn’t print', async () => {
		for ( const printed of [ undefined, { served: true } ] ) {
			const config = await load( printed );
			expect( config.recorded ).toBe( true );
			expect( config.hasSubpages ).toBe( false );
		}
	} );

	it( 'use the values that PHP prints', async () => {
		const config = await load( { recorded: false, hasSubpages: true } );
		expect( config.recorded ).toBe( false );
		expect( config.hasSubpages ).toBe( true );
	} );
} );
