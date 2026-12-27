/**
 * Notices about changed URLs in the block editor and Quick Edit.
 */
import { __ } from '@wordpress/i18n';
import config from './config';

/**
 * Returns the notice to display when a change's redirects couldn't be loaded.
 *
 * @return {{status: string, sentence: string, view: string, setup: string}} Notice.
 */
export function failureNotice() {
	return {
		status: 'warning',
		sentence: __(
			'This save changed URLs, but their redirects couldn’t be loaded.',
			'kiln-hierarchy-guard'
		),
		view: __( 'View redirects', 'kiln-hierarchy-guard' ),
		setup: config.setupUrl,
	};
}

/**
 * Returns a notice's actions in the format of the block editor's notices.
 *
 * @param {{view: string, setup: string}} notice The notice.
 * @param {(() => void)|null}             view   Opens the change's redirects, or null when the change is unknown.
 * @return {Object[]} Actions.
 */
export function noticeActions( notice, view ) {
	const actions = [];
	if ( notice.view && view ) {
		actions.push( { label: notice.view, onClick: view } );
	}
	if ( notice.setup ) {
		actions.push( {
			label: __( 'Set up redirects', 'kiln-hierarchy-guard' ),
			url: notice.setup,
		} );
	}
	return actions;
}

/**
 * Returns the change that a save created, or null when there is none.
 *
 * @param {string|null|undefined} before ID of the latest change before the save, or undefined when unknown.
 * @param {string|null}           after  ID of the latest change after the save.
 * @return {string|null} Change ID, or null.
 */
export function newChange( before, after ) {
	return after && after !== before ? after : null;
}

/**
 * Decides what to do after a save that edited the slug or parent.
 *
 * @param {string|null|undefined} before   ID of the latest change before the save, or undefined when unknown.
 * @param {Object|null|undefined} result   Reloaded hierarchy, null when the request failed, or undefined when a newer request replaced it.
 * @param {boolean}               recorded Whether old URLs are recorded. If not, there is no change to miss when the request failed.
 * @return {{action: string, change: string|null}} `announce` displays a notice for the change, `keep` leaves the current notice, `failed` displays a warning, and `ignore` does nothing.
 */
export function afterSave( before, result, recorded = true ) {
	if ( undefined === result || ( null === result && ! recorded ) ) {
		return { action: 'ignore', change: null };
	}
	if ( null === result ) {
		return { action: 'failed', change: null };
	}
	const change = newChange( before, result.latest_change );
	return change
		? { action: 'announce', change }
		: { action: 'keep', change: null };
}

/**
 * Numbers requests, so that outdated responses can be ignored.
 *
 * @return {{next: function(): number, isLatest: function(number): boolean}} Request counter.
 */
export function requestCounter() {
	let last = 0;
	return {
		next: () => ++last,
		isLatest: ( ticket ) => ticket === last,
	};
}

/**
 * Tracks requests for a page's hierarchy. Only the newest response is
 * displayed, but a request made after a save still reports its result when
 * another request without a save has started since.
 *
 * @return {{start: function(boolean=): {shows: function(): boolean, answers: function(): boolean}}} `start()` registers a request; pass true after a save. `shows()` tells whether to display the response, and `answers()` whether to use it for the save's notice.
 */
export function loadSequence() {
	const loads = requestCounter();
	const saves = requestCounter();
	return {
		start: ( afterSaving = false ) => {
			const ticket = loads.next();
			const save = afterSaving ? saves.next() : 0;
			const shows = () => loads.isLatest( ticket );
			return {
				shows,
				answers: afterSaving ? () => saves.isLatest( save ) : shows,
			};
		},
	};
}
