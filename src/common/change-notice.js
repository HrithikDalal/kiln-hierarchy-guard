/**
 * What the block editor and Quick Edit need after a save that changed URLs:
 * which change it was, and the notice's model. The notice for that change's
 * redirects is the server's, from the pairs route (Notices::change_notice());
 * when it can't be loaded, failureNotice() stands in for it, with the same
 * fields.
 */
import { __ } from '@wordpress/i18n';
import config from './config';

/**
 * The notice after a save that changed URLs whose redirects could not be
 * loaded: the server's sentence is missing, so this one says so, and the
 * set-up link is the one the server gives every screen.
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
 * A notice's actions, as the block editor's notices take them: "View
 * redirects" when the change is known, then "Set up redirects" whenever
 * the notice has it, as the server's notice offers them.
 *
 * @param {{view: string, setup: string}} notice The notice.
 * @param {(() => void)|null}             view   Opens the change's redirects, or null when the change isn't known.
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
 * The change a save made, when the page's latest change is new to the editor.
 *
 * @param {string|null|undefined} before The page's latest change before the save, undefined when it was not loaded.
 * @param {string|null}           after  The page's latest change after the save.
 * @return {string|null} Change ID, or null when the save recorded no change.
 */
export function newChange( before, after ) {
	return after && after !== before ? after : null;
}

/**
 * What a save that edited the page's URL says once the page's hierarchy is
 * reloaded after it.
 *
 * @param {string|null|undefined} before The page's latest change before the save, undefined when it was not loaded.
 * @param {Object|null|undefined} result The reloaded hierarchy; null when the request failed, undefined when a later request answers instead.
 * @return {{action: string, change: string|null}} `announce` the change; `keep` the notice on screen, as the save recorded no new change; raise the `failed` warning; or `ignore` the answer.
 */
export function afterSave( before, result ) {
	if ( undefined === result ) {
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
 * Numbers the requests of one kind, so an answer can tell whether a later
 * request was made since: only the latest one's answer is current.
 *
 * @return {{next: function(): number, isLatest: function(number): boolean}} The counter.
 */
export function requestCounter() {
	let last = 0;
	return {
		next: () => ++last,
		isLatest: ( ticket ) => ticket === last,
	};
}

/**
 * Numbers the loads of a page's hierarchy. Only the latest load started
 * shows its answer, as an earlier one may be from before a later save. A
 * load after a save is also numbered among the loads after saves: its
 * answer stays the one that save waits for until a later save's load
 * starts, whatever plain loads start in between, so opening the panel
 * cannot take away a save's notice.
 *
 * @return {{start: function(boolean=): {shows: function(): boolean, answers: function(): boolean}}} The sequence. start() numbers a load, after a save when passed true; its shows() says whether its answer may replace what is on screen, and answers() whether its caller still waits for it.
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
