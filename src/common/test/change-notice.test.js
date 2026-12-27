/**
 * Tests for the notices about changed URLs.
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import config from '../config';
import {
	afterSave,
	failureNotice,
	loadSequence,
	newChange,
	noticeActions,
	requestCounter,
} from '../change-notice';

describe( 'the change a save made', () => {
	it( 'is the latest change when it is new to the editor', () => {
		expect( newChange( 'a', 'b' ) ).toBe( 'b' );
		expect( newChange( null, 'b' ) ).toBe( 'b' );
		expect( newChange( undefined, 'b' ) ).toBe( 'b' );
	} );

	it( 'is none when the save recorded nothing new', () => {
		expect( newChange( 'a', 'a' ) ).toBe( null );
		expect( newChange( 'a', null ) ).toBe( null );
		expect( newChange( undefined, null ) ).toBe( null );
	} );
} );

describe( 'what a save that edited the URL says once the page is reloaded', () => {
	const page = ( latest ) => ( { latest_change: latest } );

	it( 'announces a change new to the editor', () => {
		expect( afterSave( 'a', page( 'b' ) ) ).toEqual( {
			action: 'announce',
			change: 'b',
		} );
		expect( afterSave( undefined, page( 'b' ) ).change ).toBe( 'b' );
	} );

	it( 'keeps the notice on screen when the save recorded no new change', () => {
		expect( afterSave( 'a', page( 'a' ) ) ).toEqual( {
			action: 'keep',
			change: null,
		} );
		expect( afterSave( 'a', page( null ) ).action ).toBe( 'keep' );
	} );

	it( 'warns when the page could not be reloaded', () => {
		expect( afterSave( 'a', null ) ).toEqual( {
			action: 'failed',
			change: null,
		} );
	} );

	it( 'says nothing about a failed reload when old URLs aren’t recorded', () => {
		expect( afterSave( 'a', null, false ) ).toEqual( {
			action: 'ignore',
			change: null,
		} );
	} );

	it( 'leaves an answer a later request superseded to that request', () => {
		expect( afterSave( 'a', undefined ) ).toEqual( {
			action: 'ignore',
			change: null,
		} );
	} );
} );

describe( 'a request counter', () => {
	it( 'says whether a later request was made since', () => {
		const loads = requestCounter();
		const first = loads.next();
		expect( loads.isLatest( first ) ).toBe( true );
		const second = loads.next();
		expect( loads.isLatest( first ) ).toBe( false );
		expect( loads.isLatest( second ) ).toBe( true );
	} );

	it( 'counts each kind of request on its own', () => {
		const loads = requestCounter();
		const other = requestCounter();
		const ticket = loads.next();
		other.next();
		expect( loads.isLatest( ticket ) ).toBe( true );
	} );
} );

describe( 'the loads of a page’s hierarchy', () => {
	it( 'shows only the latest load’s answer', () => {
		const loads = loadSequence();
		const first = loads.start();
		const second = loads.start();
		expect( first.shows() ).toBe( false );
		expect( first.answers() ).toBe( false );
		expect( second.shows() ).toBe( true );
		expect( second.answers() ).toBe( true );
	} );

	it( 'keeps a load after a save current for that save when a plain load starts later', () => {
		const loads = loadSequence();
		const save = loads.start( true );
		const plain = loads.start();
		expect( save.answers() ).toBe( true );
		expect( save.shows() ).toBe( false );
		expect( plain.shows() ).toBe( true );
	} );

	it( 'lets a later save’s load supersede an earlier save’s', () => {
		const loads = loadSequence();
		const first = loads.start( true );
		loads.start();
		const second = loads.start( true );
		expect( first.answers() ).toBe( false );
		expect( second.answers() ).toBe( true );
		expect( second.shows() ).toBe( true );
	} );

	it( 'lets a load after a save supersede an earlier plain load', () => {
		const loads = loadSequence();
		const plain = loads.start();
		loads.start( true );
		expect( plain.shows() ).toBe( false );
		expect( plain.answers() ).toBe( false );
	} );
} );

describe( 'the notice when a save’s redirects can’t be loaded', () => {
	const setup =
		'http://localhost/wp-admin/options-general.php?page=kiln-hierarchy-guard';

	afterEach( () => {
		config.setupUrl = '';
	} );

	it( 'says so, offers the change, and links set-up where the server does', () => {
		config.setupUrl = setup;
		expect( failureNotice() ).toEqual( {
			status: 'warning',
			sentence:
				'This save may have changed URLs, but their redirects couldn’t be loaded.',
			view: 'View redirects',
			setup,
		} );
	} );

	it( 'gives the block editor the same actions as the list: set-up even when the change isn’t known', () => {
		config.setupUrl = setup;
		const view = vi.fn();
		expect( noticeActions( failureNotice(), view ) ).toEqual( [
			{ label: 'View redirects', onClick: view },
			{ label: 'Set up redirects', url: setup },
		] );
		expect( noticeActions( failureNotice(), null ) ).toEqual( [
			{ label: 'Set up redirects', url: setup },
		] );
		config.setupUrl = '';
		expect( noticeActions( failureNotice(), null ) ).toEqual( [] );
	} );
} );
