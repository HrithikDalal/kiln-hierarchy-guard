// @vitest-environment happy-dom
/**
 * Tests for the spinner's text and announcement.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock( '@wordpress/a11y', () => ( { speak: vi.fn() } ) );

const { speak } = await import( '@wordpress/a11y' );
const { createElement, createRoot, flushSync } =
	await import( '@wordpress/element' );
const { loadingText, speakLoading, useSpokenLoading, waiting } =
	await import( '../loading' );

describe( 'loading', () => {
	beforeEach( () => {
		speak.mockClear();
	} );

	it( 'names what a spinner means', () => {
		expect( loadingText() ).toBe( 'Loading…' );
	} );

	it( 'says it politely, so a screen reader hears it without moving to it', () => {
		speakLoading();

		expect( speak ).toHaveBeenCalledTimes( 1 );
		expect( speak ).toHaveBeenCalledWith( 'Loading…', 'polite' );
	} );

	it( 'shows the spinner while its view is open and neither the data nor an error has come', () => {
		expect( waiting( true, null, '' ) ).toBe( true );
		expect( waiting( false, null, '' ) ).toBe( false );
		expect( waiting( true, { total: 0 }, '' ) ).toBe( false );
		expect(
			waiting( true, null, 'The redirects couldn’t be loaded.' )
		).toBe( false );
	} );
} );

describe( 'a spinner that says it is loading', () => {
	/**
	 * Component that uses the hook.
	 *
	 * @param {Object}  props          Props.
	 * @param {boolean} props.spinning Whether the spinner is displayed.
	 * @param {string}  props.done     Text to announce when it disappears.
	 * @return {null} Renders nothing.
	 */
	const View = ( { spinning, done } ) => {
		useSpokenLoading( spinning, done );
		return null;
	};

	it( 'says it once as it appears, from the view that shows it, and nothing while it is gone', () => {
		speak.mockClear();
		const root = createRoot( window.document.createElement( 'div' ) );

		const render = ( spinning ) =>
			flushSync( () =>
				root.render( createElement( View, { spinning } ) )
			);

		render( false );
		expect( speak ).not.toHaveBeenCalled();

		render( true );
		render( true );
		expect( speak ).toHaveBeenCalledTimes( 1 );
		expect( speak ).toHaveBeenCalledWith( 'Loading…', 'polite' );

		root.unmount();
	} );

	it( 'says that the view has loaded only after a spinner was shown', () => {
		speak.mockClear();
		const root = createRoot( window.document.createElement( 'div' ) );
		const done = 'Hierarchy loaded.';
		const render = ( spinning, text = done ) =>
			flushSync( () =>
				root.render( createElement( View, { spinning, done: text } ) )
			);

		render( false, '' );
		render( false );
		expect( speak ).not.toHaveBeenCalled();

		render( true );
		render( false );
		expect( speak.mock.calls ).toEqual( [
			[ 'Loading…', 'polite' ],
			[ done, 'polite' ],
		] );

		root.unmount();
	} );
} );
