/**
 * The action a submit of a list table's form runs, read from the form as
 * its server reads the request. Whatever submits the form runs it: Apply,
 * Enter in the search box or the page number, which submits through the
 * form's first button, or a script's submit with no button. Only Filter
 * runs none.
 */
import contract from './contract.json';

/**
 * The action the submit runs, read as core's
 * WP_List_Table::current_action() reads it, from the top selector only, or
 * '' for none.
 *
 * @param {Object}                form      The form submitted.
 * @param {Object|null|undefined} submitter The button that submitted it, if any.
 * @return {string} Action, or ''.
 */
export function submitAction( form, submitter ) {
	if ( submitter && contract.CORE_FILTER === submitter.name ) {
		return '';
	}
	const select = form.querySelector(
		`select[name="${ contract.CORE_BULK_ACTION }"]`
	);
	const value = select ? String( select.value ) : '';
	return '-1' === value ? '' : value;
}
