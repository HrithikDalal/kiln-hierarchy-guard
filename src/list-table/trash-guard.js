/**
 * Opens the trash dialog for the Trash row action and the bulk action.
 */
import config from '../common/config';
import contract from '../common/contract.json';
import { onFollow, onSubmit } from '../common/follow';
import { submitAction } from '../common/submit-action';
import {
	linkWithChoice,
	offersPolicies,
	rowFacts,
	rowTitle,
} from './trash-choice';

/**
 * Returns the Trash link that was clicked and the props of its dialog, or null
 * when the page has no subpages.
 *
 * @param {Document}    doc    The list screen.
 * @param {Object|null} target Clicked element.
 * @return {{link: HTMLAnchorElement, dialog: Object}|null} Link and dialog props.
 */
export function rowTrash( doc, target ) {
	const link =
		target && target.closest
			? target.closest(
					`#${ contract.CORE_LIST } .${ contract.CORE_ROW_ACTIONS } .${ contract.CORE_TRASH_ACTION } a`
				)
			: null;
	const row = link ? link.closest( 'tr' ) : null;
	const id = row ? Number( row.id.replace( contract.CORE_ROW_ID, '' ) ) : 0;
	const facts = id ? rowFacts( doc, id ) : null;
	if ( ! facts || ! facts.children ) {
		return null;
	}
	return {
		link,
		dialog: {
			ids: [ id ],
			selectedIds: [ id ],
			selected: 1,
			withChildren: 1,
			title: rowTitle( doc, id ),
			children: facts.children,
			capped: facts.capped,
			front: facts.front,
			policy: facts.policy,
		},
	};
}

/**
 * Returns the dialog props for a bulk trash, or null when another action runs
 * or no selected page has subpages.
 *
 * @param {Document}        doc       The list screen.
 * @param {HTMLFormElement} form      The list's form.
 * @param {Element|null}    submitter Button that submitted the form, if any.
 * @return {Object|null} Dialog props.
 */
export function bulkTrash( doc, form, submitter ) {
	if ( contract.CORE_BULK_TRASH !== submitAction( form, submitter ) ) {
		return null;
	}
	const selected = Array.from(
		form.querySelectorAll(
			`input[name="${ contract.CORE_ROW_BOX }"]:checked`
		)
	).map( ( box ) => Number( box.value ) );
	const parents = selected.filter( ( id ) => {
		const facts = rowFacts( doc, id );
		return !! facts && facts.children > 0;
	} );
	if ( ! parents.length ) {
		return null;
	}
	const one = 1 === selected.length ? rowFacts( doc, selected[ 0 ] ) : null;
	return {
		ids: parents,
		selectedIds: selected,
		selected: selected.length,
		withChildren: parents.length,
		title: one ? rowTitle( doc, selected[ 0 ] ) : '',
		children: one ? one.children : 0,
		capped: !! one && one.capped,
		front: !! one && one.front,
		policy: one ? one.policy : config.policy,
	};
}

/**
 * Returns the URL of a bulk trash with the selected policy. The form itself
 * isn't changed, because the browser can restore it with the back button.
 *
 * @param {HTMLFormElement} form   The list's form.
 * @param {string}          policy Selected policy, or an empty string to add none.
 * @return {string} URL.
 */
export function bulkTrashUrl( form, policy ) {
	// form.action would return the field named "action".
	const doc = form.ownerDocument;
	const url = new window.URL(
		form.getAttribute( 'action' ) || doc.URL,
		doc.baseURI
	);
	const fields = new window.URLSearchParams( new window.FormData( form ) );
	if ( policy ) {
		fields.append( contract.PARAM_POLICY, policy );
	}
	url.search = fields.toString();
	return url.toString();
}

/**
 * Opens the trash dialog before pages with subpages are trashed. The dialog is
 * closed when the browser restores the page from its back/forward cache.
 *
 * @param {Window}                           win Browser window.
 * @param {(dialog: Object) => (() => void)} ask Opens the dialog with the given props and returns a function that closes it.
 */
export default function bindTrashGuard( win, ask ) {
	const doc = win.document;
	let close = null;
	const open = ( event, dialog, address ) => {
		event.preventDefault();
		close = ask( {
			...dialog,
			onConfirm: ( policy ) =>
				win.location.assign(
					address( offersPolicies() ? policy : '' )
				),
		} );
	};
	onFollow( doc, ( event ) => {
		const trash = rowTrash( doc, event.target );
		if ( trash ) {
			open( event, trash.dialog, ( policy ) =>
				linkWithChoice( trash.link.href, policy )
			);
		}
	} );
	const form = doc.getElementById( contract.CORE_LIST_FORM );
	if ( form ) {
		onSubmit( form, ( event ) => {
			const dialog = bulkTrash( doc, form, event.submitter );
			if ( dialog ) {
				open( event, dialog, ( policy ) =>
					bulkTrashUrl( form, policy )
				);
			}
		} );
	}
	win.addEventListener( 'pageshow', ( event ) => {
		if ( event.persisted && close ) {
			close();
			close = null;
		}
	} );
}
