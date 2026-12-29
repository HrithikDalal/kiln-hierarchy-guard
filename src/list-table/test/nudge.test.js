// @vitest-environment happy-dom
/**
 * Tests that only one of the two notices about old URLs is displayed.
 */
import { resolve } from 'node:path';
import { beforeAll, expect, it } from 'vitest';
import { compile } from 'sass';

const NUDGE =
	'<div class="notice notice-info is-dismissible kiln-hierarchy-guard-nudge"><p>Hierarchy Guard has recorded old page URLs.</p></div>';
const URLS =
	'<div class="notice notice-warning is-dismissible kiln-hierarchy-guard-urls"><p>4 old URLs may now show “Page not found”.</p></div>';

/**
 * Returns how the general notice is displayed on a list screen.
 *
 * @param {string} cell Content of a row's title cell.
 * @return {string} Value of display.
 */
const nudge = ( cell ) => {
	document.body.innerHTML = `<div class="wrap">${ NUDGE }<table><tbody id="the-list"><tr id="post-5"><td class="column-title">${ cell }</td></tr></tbody></table></div>`;
	return window
		.getComputedStyle(
			document.querySelector( '.kiln-hierarchy-guard-nudge' )
		)
		.getPropertyValue( 'display' );
};

beforeAll( () => {
	const style = document.createElement( 'style' );
	style.textContent = compile(
		resolve( __dirname, '../list-table.scss' )
	).css;
	document.head.appendChild( style );
} );

it( 'hides the general notice about old URLs while the notice about a change is displayed', () => {
	expect( nudge( '' ) ).toBe( 'block' );
	expect( nudge( URLS ) ).toBe( 'none' );
} );
