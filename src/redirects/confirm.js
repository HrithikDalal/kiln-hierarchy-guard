/**
 * What a Delete on the Redirects tab asks first. The questions come from the
 * page: a link's question, and for a bulk Delete the form's, or the one
 * ticked row's, each in the data attribute the contract names.
 */
import contract from '../common/contract.json';
import { onFollow, onSubmit } from '../common/follow';
import { submitAction } from '../common/submit-action';

/**
 * The question a click asks, or null: a Delete link carries it.
 *
 * @param {Object|null} target What was clicked.
 * @return {string|null} Question.
 */
export function linkQuestion( target ) {
	const link =
		target && target.closest
			? target.closest( `a[${ contract.DATA_CONFIRM }]` )
			: null;
	return link ? link.getAttribute( contract.DATA_CONFIRM ) : null;
}

/**
 * The question a bulk Delete asks, once for the selection, or null: any
 * submit that runs the Delete asks (submitAction()), except one with
 * nothing ticked.
 *
 * @param {Object|null}           form      The form submitted.
 * @param {Object|null|undefined} submitter The button that submitted it, if any.
 * @return {string|null} Question.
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
 * Asks a question, and cancels the event when the answer is no.
 *
 * @param {Object}                        event    The click or submit.
 * @param {string|null}                   question What to ask; nothing is asked without one.
 * @param {(question: string) => boolean} ask      Asks and answers true or false.
 * @return {boolean} Whether the event goes on.
 */
export function guard( event, question, ask ) {
	if ( ! question || ask( question ) ) {
		return true;
	}
	event.preventDefault();
	return false;
}

/**
 * Asks before every Delete on the page: whatever follows a Delete link
 * (onFollow()), a middle-click included, and a submit of the table's form
 * (onSubmit()), unless another handler already stopped it.
 *
 * @param {Object}                        doc The document.
 * @param {(question: string) => boolean} ask Asks and answers true or false.
 */
export function listen( doc, ask ) {
	onFollow( doc, ( event ) => {
		guard( event, linkQuestion( event.target ), ask );
	} );
	onSubmit( doc, ( event ) => {
		guard( event, bulkQuestion( event.target, event.submitter ), ask );
	} );
}
