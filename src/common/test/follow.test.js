// @vitest-environment happy-dom
/**
 * Tests for the link and form listeners.
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { onFollow, onSubmit } from '../follow';

describe( 'an event another handler already stopped', () => {
	const added = [];
	const watch = ( target ) => {
		const add = target.addEventListener.bind( target );
		vi.spyOn( target, 'addEventListener' ).mockImplementation(
			( ...args ) => {
				added.push( [ target, ...args ] );
				add( ...args );
			}
		);
	};

	afterEach( () => {
		vi.restoreAllMocks();
		added.forEach( ( [ target, ...args ] ) =>
			target.removeEventListener( ...args )
		);
		added.length = 0;
		window.document.body.innerHTML = '';
	} );

	it( 'reaches no submit handler; one nothing stopped does', () => {
		window.document.body.innerHTML = '<form><button>Go</button></form>';
		const form = window.document.querySelector( 'form' );
		const handler = vi.fn();
		watch( form );
		onSubmit( form, handler );
		const fire = ( stopped ) => {
			const event = new window.Event( 'submit', { cancelable: true } );
			if ( stopped ) {
				event.preventDefault();
			}
			form.dispatchEvent( event );
			return event;
		};

		fire( true );
		expect( handler ).not.toHaveBeenCalled();

		const event = fire( false );
		expect( handler ).toHaveBeenCalledTimes( 1 );
		expect( handler ).toHaveBeenCalledWith( event );
	} );

	it( 'reaches no click or middle-click handler; one nothing stopped does', () => {
		window.document.body.innerHTML = '<a href="#x">Trash</a>';
		const link = window.document.querySelector( 'a' );
		const handler = vi.fn();
		watch( window.document );
		onFollow( window.document, handler );
		const fire = ( type, button, stopped ) => {
			const event = new window.MouseEvent( type, {
				bubbles: true,
				cancelable: true,
				button,
			} );
			if ( stopped ) {
				link.addEventListener(
					type,
					( taken ) => taken.preventDefault(),
					{
						once: true,
					}
				);
			}
			link.dispatchEvent( event );
		};

		fire( 'click', 0, true );
		fire( 'auxclick', 1, true );
		expect( handler ).not.toHaveBeenCalled();

		fire( 'click', 0, false );
		fire( 'auxclick', 1, false );
		fire( 'auxclick', 2, false );
		expect( handler ).toHaveBeenCalledTimes( 2 );
	} );
} );
