/**
 * Confirmations for deleting redirects.
 */
import contract from '../common/contract.json';
import { onFollow, onSubmit } from '../common/follow';
import { submitAction } from '../common/submit-action';

/**
 * Returns the question for a clicked Delete link, or null.
 *
 * @param {Object|null} target Clicked element.
 * @return {string|null} Question, or null.
 */
export function linkQuestion( target ) {
	const link =
		target && target.closest
			? target.closest( `a[${ contract.DATA_CONFIRM }]` )
			: null;
	return link ? link.getAttribute( contract.DATA_CONFIRM ) : null;
}

/**
 * Returns the question for a bulk delete, or null when nothing is selected or
 * another action runs.
 *
 * @param {Object|null}           form      Submitted form.
 * @param {Object|null|undefined} submitter Button that submitted the form, if any.
 * @return {string|null} Question, or null.
 */
export function bulkQuestion( form, submitter ) {
	if (
		! form ||
		! form.hasAttribute ||
		! form.hasAttribute( contract.DATA_CONFIRM )
	) {
		return null;
	}
	const checked = form.querySelectorAll(
		`input[name="${ contract.PARAM_REDIRECT }[]"]:checked`
	);
	if (
		contract.ACTION_DELETE !== submitAction( form, submitter ) ||
		0 === checked.length
	) {
		return null;
	}
	return 1 === checked.length
		? checked[ 0 ].getAttribute( contract.DATA_CONFIRM_ONE )
		: form.getAttribute( contract.DATA_CONFIRM );
}

/**
 * Asks a question and cancels the event if the user declines.
 *
 * @param {Object}                        event    Click or submit event.
 * @param {string|null}                   question Question, or null to continue without asking.
 * @param {(question: string) => boolean} ask      Displays the question and returns the answer.
 * @return {boolean} Whether the event continues.
 */
export function guard( event, question, ask ) {
	if ( ! question || ask( question ) ) {
		return true;
	}
	event.preventDefault();
	return false;
}

/**
 * Asks for confirmation before links and forms delete redirects.
 *
 * @param {Object}                        doc The document.
 * @param {(question: string) => boolean} ask Displays the question and returns the answer.
 */
export function listen( doc, ask ) {
	onFollow( doc, ( event ) => {
		guard( event, linkQuestion( event.target ), ask );
	} );
	onSubmit( doc, ( event ) => {
		guard( event, bulkQuestion( event.target, event.submitter ), ask );
	} );
}
