/**
 * Checks that the scripts take shared names from contract.json instead of
 * repeating them.
 */
import { readdirSync, readFileSync } from 'fs';
import { join, relative } from 'path';
import { fileURLToPath } from 'url';
import { describe, expect, it } from 'vitest';
import contract from '../contract.json';
import config from '../config';

const SRC = fileURLToPath( new URL( '../..', import.meta.url ) );

/**
 * Returns the paths of all scripts except tests.
 *
 * @param {string} dir Directory.
 * @return {string[]} Paths.
 */
function scripts( dir = SRC ) {
	return readdirSync( dir, { withFileTypes: true } ).flatMap( ( entry ) => {
		const path = join( dir, entry.name );
		if ( entry.isDirectory() ) {
			return 'test' === entry.name ? [] : scripts( path );
		}
		return entry.name.endsWith( '.js' ) ? [ path ] : [];
	} );
}

/**
 * Returns the code of a script without comments.
 *
 * @param {string} path Path.
 * @return {string} Code.
 */
function code( path ) {
	return readFileSync( path, 'utf8' )
		.replace( /\/\*[\s\S]*?\*\//g, '' )
		.replace( /^\s*\/\/.*$/gm, '' );
}

/**
 * Counts the matches of a pattern in every script, keyed by file and match.
 *
 * @param {RegExp}                     pattern Global pattern whose first group is counted.
 * @param {(match: string) => boolean} counted Whether a match counts.
 * @return {Object<string,number>} Counts.
 */
function count( pattern, counted ) {
	const found = {};
	scripts().forEach( ( path ) => {
		for ( const match of code( path ).matchAll( pattern ) ) {
			if ( counted( match[ 1 ] ) ) {
				const at = `${ relative( SRC, path ) } ${ match[ 1 ] }`;
				found[ at ] = ( found[ at ] || 0 ) + 1;
			}
		}
	} );
	return found;
}

/**
 * Returns the contract's values whose names start with a prefix.
 *
 * @param {string} prefix Prefix, such as DATA_.
 * @return {string[]} Values.
 */
const named = ( prefix ) =>
	Object.entries( contract )
		.filter( ( [ name ] ) => name.startsWith( prefix ) )
		.map( ( [ , value ] ) => value );

describe( 'the contract', () => {
	it( 'is read for every name the server or core prints: no script spells one', () => {
		const names = Object.values( contract ).filter(
			( value ) => 'string' === typeof value && /[-_]/.test( value )
		);
		expect( names ).toContain( 'kiln_hierarchy_guard_policy' );
		expect( names ).toContain( 'data-kiln-hierarchy-guard-confirm' );
		const escaped = names.map( ( name ) =>
			name.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' )
		);
		expect(
			count(
				new RegExp(
					`(?<![\\w-])(${ escaped.join( '|' ) })(?![\\w-])`,
					'g'
				),
				() => true
			)
		).toEqual( {
			// Name of the imported module.
			'list-table/index.js bulk-edit': 1,
		} );
	} );

	it( 'names every data attribute the scripts read or write', () => {
		const attributes = named( 'DATA_' );
		expect(
			count(
				/\.dataset\.([A-Za-z]+)/g,
				( key ) =>
					! attributes.includes(
						'data-' +
							key.replace(
								/[A-Z]/g,
								( letter ) => '-' + letter.toLowerCase()
							)
					)
			)
		).toEqual( {} );
	} );

	it( 'reads each data attribute by its name: no script takes a whole dataset', () => {
		expect( count( /(\.dataset)\b(?!\.[A-Za-z])/g, () => true ) ).toEqual(
			{}
		);
	} );

	it( 'has every key the scripts read: none reads a name it lacks', () => {
		// Skip "contract.json" in import paths.
		const keys = /(?<![\w$./-])contract\.([A-Za-z_$][\w$]*)/g;
		expect( count( keys, () => true ) ).toHaveProperty(
			[ 'classic/index.js CORE_PREVIEW_FIELD' ],
			1
		);
		expect(
			count( keys, ( key ) => ! Object.hasOwn( contract, key ) )
		).toEqual( {} );
		// Computed keys can't be checked.
		expect( count( /(?<![\w$])(contract)\s*\[/g, () => true ) ).toEqual(
			{}
		);
	} );

	it( 'names every setting the scripts read', () => {
		const keys = named( 'CONFIG_' );
		expect(
			count( /\bconfig\.([A-Za-z]+)/g, ( key ) => ! keys.includes( key ) )
		).toEqual( {} );
		expect(
			Object.keys( config ).filter( ( key ) => ! keys.includes( key ) )
		).toEqual( [] );
	} );
} );
