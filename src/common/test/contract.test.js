/**
 * The scripts read every name the server prints from the contract it
 * mirrors, src/common/contract.json, and spell none of their own.
 */
import { readdirSync, readFileSync } from 'fs';
import { join, relative } from 'path';
import { fileURLToPath } from 'url';
import { describe, expect, it } from 'vitest';
import contract from '../contract.json';
import config from '../config';

const SRC = fileURLToPath( new URL( '../..', import.meta.url ) );

/**
 * Every script under src/, its tests left out.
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
 * A script's code without its comments: block comments, and lines that are
 * only a comment.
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
 * Counts each match of a pattern in every script, by "file match".
 *
 * @param {RegExp}                     pattern Global pattern; its first group is the match counted.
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
 * The contract's names of a kind, by prefix.
 *
 * @param {string} prefix Prefix of the names, such as DATA_.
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
			// The module of the Bulk Edit warning, named for core's form.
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
		// A key read through the contract, not the contract.json in an import's path.
		const keys = /(?<![\w$./-])contract\.([A-Za-z_$][\w$]*)/g;
		expect( count( keys, () => true ) ).toHaveProperty(
			[ 'classic/index.js CORE_PREVIEW_FIELD' ],
			1
		);
		expect(
			count( keys, ( key ) => ! Object.hasOwn( contract, key ) )
		).toEqual( {} );
		// A key worked out at run time can't be checked.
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
