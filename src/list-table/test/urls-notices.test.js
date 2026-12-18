/**
 * The URLs notices on the list screen once a later change replaces theirs.
 */
// @vitest-environment happy-dom
import { describe, expect, it, vi } from 'vitest';
import { retireUrlsNotices, urlsNotice } from '../urls-notices';

/**
 * The setup link the notices below offer.
 */
const settings =
	'/wp-admin/options-general.php?page=kiln-hierarchy-guard#kiln-hierarchy-guard-redirects';

describe( 'the URLs notices a later change replaced', () => {
	it( 'lose the links to their redirects and keep the rest, so each reads as the server’s notice with no such link', () => {
		// The server's notice, its CSV link not yet a button, and one built here.
		window.document.body.innerHTML = `<div class="notice kiln-hierarchy-guard-urls"><p>3 old URLs may now show “Page not found”. <a href="/csv" class="kiln-hierarchy-guard-view-redirects" download>Download redirects (CSV)</a><span class="kiln-hierarchy-guard-divider" aria-hidden="true"> ·</span> <a href="${ settings }">Set up redirects</a></p></div>
			<div class="notice kiln-hierarchy-guard-urls"><p>1 old URL may now show “Page not found”. <button type="button" class="button-link kiln-hierarchy-guard-view-redirects">View redirects</button><span class="kiln-hierarchy-guard-divider" aria-hidden="true"> ·</span> <a href="${ settings }">Set up redirects</a></p></div>`;

		retireUrlsNotices( window.document );

		expect(
			Array.from(
				window.document.querySelectorAll(
					'.kiln-hierarchy-guard-urls p'
				),
				( text ) => text.innerHTML
			)
		).toEqual( [
			`3 old URLs may now show “Page not found”. <span class="kiln-hierarchy-guard-divider" aria-hidden="true"> ·</span> <a href="${ settings }">Set up redirects</a>`,
			`1 old URL may now show “Page not found”. <span class="kiln-hierarchy-guard-divider" aria-hidden="true"> ·</span> <a href="${ settings }">Set up redirects</a>`,
		] );
	} );

	it( 'keep the divider of a notice that offers no redirects, and touch nothing outside the notices', () => {
		window.document.body.innerHTML = `<div class="notice kiln-hierarchy-guard-urls"><p>This save changed URLs, but their redirects couldn’t be loaded.<span class="kiln-hierarchy-guard-divider" aria-hidden="true"> ·</span> <a href="${ settings }">Set up redirects</a></p></div>
			<p><button type="button" class="kiln-hierarchy-guard-view-redirects">View redirects</button><span class="kiln-hierarchy-guard-divider" aria-hidden="true"> ·</span></p>`;
		const before = window.document.body.innerHTML;

		retireUrlsNotices( window.document );

		expect( window.document.body.innerHTML ).toBe( before );
	} );
} );

describe( 'a URLs notice built from the server’s model', () => {
	const setup =
		'/wp-admin/options-general.php?page=kiln-hierarchy-guard#kiln-hierarchy-guard-redirects';

	it( 'says the server’s sentence and offers what it offers, in its order', () => {
		const onView = vi.fn();
		const box = urlsNotice(
			window.document,
			{
				status: 'warning',
				sentence: '3 old URLs may now show “Page not found”.',
				view: 'View redirects (3)',
				setup,
			},
			onView
		);

		expect( box.className ).toBe(
			'notice notice-warning is-dismissible kiln-hierarchy-guard-urls'
		);
		expect( box.innerHTML ).toBe(
			'<p>3 old URLs may now show “Page not found”. <button type="button" class="button-link kiln-hierarchy-guard-view-redirects" aria-haspopup="dialog">View redirects (3)</button><span class="kiln-hierarchy-guard-divider" aria-hidden="true"> ·</span> <a href="' +
				setup +
				'">Set up redirects</a></p>'
		);
		box.querySelector( 'button' ).click();
		expect( onView ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'offers nothing the server leaves out', () => {
		const served = urlsNotice(
			window.document,
			{
				status: 'success',
				sentence: '3 old URLs now redirect to their new pages.',
				view: '',
				setup: '',
			},
			vi.fn()
		);
		expect( served.innerHTML ).toBe(
			'<p>3 old URLs now redirect to their new pages.</p>'
		);

		const plugin = urlsNotice(
			window.document,
			{
				status: 'info',
				sentence: '3 URLs changed. Add their redirects in Redirection.',
				view: 'View redirects (3)',
				setup: '',
			},
			vi.fn()
		);
		expect( plugin.querySelector( 'a' ) ).toBe( null );
		expect( plugin.querySelector( 'button' ).textContent ).toBe(
			'View redirects (3)'
		);
	} );

	it( 'has no button when the change isn’t known, and still links set-up, as the server does', () => {
		const box = urlsNotice(
			window.document,
			{
				status: 'warning',
				sentence:
					'This save changed URLs, but their redirects couldn’t be loaded.',
				view: 'View redirects',
				setup,
			},
			null
		);
		expect( box.innerHTML ).toBe(
			'<p>This save changed URLs, but their redirects couldn’t be loaded.<span class="kiln-hierarchy-guard-divider" aria-hidden="true"> ·</span> <a href="' +
				setup +
				'">Set up redirects</a></p>'
		);
	} );
} );
