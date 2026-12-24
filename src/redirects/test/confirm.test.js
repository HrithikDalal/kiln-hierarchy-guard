/**
 * Tests for the confirmations on the Redirects tab.
 */
import { describe, expect, it, vi } from 'vitest';
import { bulkQuestion, guard, linkQuestion, listen } from '../confirm';

const ONE = 'Delete the redirect from /about/team/? This can’t be undone.';
const MANY = 'Delete the selected redirects? This can’t be undone.';

/**
 * Creates a stub element with attributes.
 *
 * @param {Object} attrs Attributes.
 * @return {Object} Element.
 */
const element = ( attrs ) => ( {
	hasAttribute: ( key ) => key in attrs,
	getAttribute: ( key ) => ( key in attrs ? attrs[ key ] : null ),
} );

/**
 * Creates a stub of the table's form.
 *
 * @param {Object} options          State of the form.
 * @param {string} options.action   Value of the top bulk action selector.
 * @param {string} options.action2  Value of the bottom bulk action selector.
 * @param {number} options.ticked   Number of selected rows.
 * @param {string} options.question Question of the form.
 * @return {Object} Form.
 */
const form = ( {
	action = '-1',
	action2 = '-1',
	ticked = 0,
	question = MANY,
} ) => {
	const boxes = Array.from( { length: ticked }, ( _, i ) =>
		element( {
			'data-kiln-hierarchy-guard-confirm-one': `Delete the redirect from /row-${ i }/? This can’t be undone.`,
		} )
	);
	return {
		...element( { 'data-kiln-hierarchy-guard-confirm': question } ),
		querySelector: ( selector ) =>
			( {
				'select[name="action"]': { value: action },
				'select[name="action2"]': { value: action2 },
			} )[ selector ] || null,
		querySelectorAll: () => boxes,
	};
};

describe( 'a Delete link', () => {
	it( 'asks the question it carries', () => {
		const link = element( { 'data-kiln-hierarchy-guard-confirm': ONE } );
		const target = { closest: () => link };
		expect( linkQuestion( target ) ).toBe( ONE );
	} );

	it( 'asks nothing for any other click', () => {
		expect( linkQuestion( { closest: () => null } ) ).toBe( null );
		expect( linkQuestion( null ) ).toBe( null );
		expect( linkQuestion( {} ) ).toBe( null );
	} );
} );

describe( 'a bulk Delete', () => {
	it( 'asks once for the selection', () => {
		expect(
			bulkQuestion( form( { action: 'bulk_delete', ticked: 3 } ), {
				id: 'doaction',
			} )
		).toBe( MANY );
	} );

	it( 'asks about the row when one is ticked', () => {
		expect(
			bulkQuestion( form( { action: 'bulk_delete', ticked: 1 } ), {
				id: 'doaction',
			} )
		).toBe( 'Delete the redirect from /row-0/? This can’t be undone.' );
	} );

	it( 'asks whatever submits the form: Enter in the search or the page number too', () => {
		const ticked = form( { action: 'bulk_delete', ticked: 2 } );
		expect( bulkQuestion( ticked, { id: 'search-submit' } ) ).toBe( MANY );
		expect( bulkQuestion( ticked, null ) ).toBe( MANY );
		expect( bulkQuestion( ticked, undefined ) ).toBe( MANY );
	} );

	it( 'reads the action as the server does: the top selector only', () => {
		expect(
			bulkQuestion( form( { action2: 'bulk_delete', ticked: 2 } ), {
				id: 'doaction2',
			} )
		).toBe( null );
		expect(
			bulkQuestion( form( { action: 'delete', ticked: 2 } ), {
				id: 'doaction',
			} )
		).toBe( null );
	} );

	it( 'asks nothing for Filter, another action or no rows', () => {
		const ticked = form( { action: 'bulk_delete', ticked: 2 } );
		expect(
			bulkQuestion( ticked, {
				id: 'kiln-hierarchy-guard-filter',
				name: 'filter_action',
			} )
		).toBe( null );
		expect(
			bulkQuestion( form( { action: 'bulk_delete' } ), {
				id: 'doaction',
			} )
		).toBe( null );
		expect(
			bulkQuestion( form( { action: 'other', ticked: 2 } ), {
				id: 'doaction',
			} )
		).toBe( null );
		expect( bulkQuestion( element( {} ), { id: 'doaction' } ) ).toBe(
			null
		);
		expect( bulkQuestion( null, { id: 'doaction' } ) ).toBe( null );
	} );
} );

describe( 'the answer', () => {
	it( 'cancels the Delete on Cancel', () => {
		const event = { preventDefault: vi.fn() };
		const ask = vi.fn( () => false );
		expect( guard( event, ONE, ask ) ).toBe( false );
		expect( ask ).toHaveBeenCalledWith( ONE );
		expect( event.preventDefault ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'lets the Delete go on on OK', () => {
		const event = { preventDefault: vi.fn() };
		expect( guard( event, ONE, () => true ) ).toBe( true );
		expect( event.preventDefault ).not.toHaveBeenCalled();
	} );

	it( 'asks nothing and stops nothing without a question', () => {
		const event = { preventDefault: vi.fn() };
		const ask = vi.fn();
		expect( guard( event, null, ask ) ).toBe( true );
		expect( ask ).not.toHaveBeenCalled();
		expect( event.preventDefault ).not.toHaveBeenCalled();
	} );
} );

describe( 'the page', () => {
	/**
	 * Creates a stub document that records its listeners.
	 *
	 * @return {Object} Document with fire( type, event ).
	 */
	const page = () => {
		const listeners = {};
		return {
			addEventListener: ( type, listener ) => {
				listeners[ type ] = listener;
			},
			fire: ( type, event ) => listeners[ type ]( event ),
		};
	};
	const link = {
		closest: () => element( { 'data-kiln-hierarchy-guard-confirm': ONE } ),
	};

	it( 'asks before a middle-click opens a Delete link in a new tab, and stops it on Cancel', () => {
		const doc = page();
		const ask = vi.fn( () => false );
		listen( doc, ask );
		const event = { button: 1, target: link, preventDefault: vi.fn() };

		doc.fire( 'auxclick', event );

		expect( ask ).toHaveBeenCalledWith( ONE );
		expect( event.preventDefault ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'lets a middle-click go on on OK, and asks nothing for another button', () => {
		const doc = page();
		const ask = vi.fn( () => true );
		listen( doc, ask );
		const middle = { button: 1, target: link, preventDefault: vi.fn() };
		const right = { button: 2, target: link, preventDefault: vi.fn() };

		doc.fire( 'auxclick', middle );
		doc.fire( 'auxclick', right );

		expect( ask ).toHaveBeenCalledTimes( 1 );
		expect( middle.preventDefault ).not.toHaveBeenCalled();
		expect( right.preventDefault ).not.toHaveBeenCalled();
	} );

	it( 'asks nothing for a click or a submit another handler already stopped', () => {
		const doc = page();
		const ask = vi.fn( () => false );
		listen( doc, ask );
		const click = {
			target: link,
			defaultPrevented: true,
			preventDefault: vi.fn(),
		};
		const submit = {
			target: form( { action: 'bulk_delete', ticked: 2 } ),
			submitter: { id: 'doaction' },
			defaultPrevented: true,
			preventDefault: vi.fn(),
		};

		doc.fire( 'click', click );
		doc.fire( 'submit', submit );

		expect( ask ).not.toHaveBeenCalled();
	} );

	it( 'still asks on a click and on a bulk submit', () => {
		const doc = page();
		const ask = vi.fn( () => false );
		listen( doc, ask );
		const click = { target: link, preventDefault: vi.fn() };
		const submit = {
			target: form( { action: 'bulk_delete', ticked: 2 } ),
			submitter: { id: 'doaction' },
			preventDefault: vi.fn(),
		};

		doc.fire( 'click', click );
		doc.fire( 'submit', submit );

		expect( ask ).toHaveBeenNthCalledWith( 1, ONE );
		expect( ask ).toHaveBeenNthCalledWith( 2, MANY );
		expect( click.preventDefault ).toHaveBeenCalledTimes( 1 );
		expect( submit.preventDefault ).toHaveBeenCalledTimes( 1 );
	} );
} );
