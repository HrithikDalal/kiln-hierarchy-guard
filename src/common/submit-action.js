/**
 * Reads the bulk action of a list table's form.
 */
import contract from './contract.json';

/**
 * Returns the bulk action that a submit runs, like
 * WP_List_Table::current_action(). Empty for the Filter button and when no
 * action is selected.
 *
 * @param {Object}                form      Submitted form.
 * @param {Object|null|undefined} submitter Button that submitted the form, if any.
 * @return {string} Action, or an empty string.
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
