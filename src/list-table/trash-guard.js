/**
 * When the list asks before a trash: the row's Trash link and the bulk
 * action, for a page with subpages. What the dialog shows is the caller's;
 * this module decides when it opens, with what, and what Confirm does.
 */
import config from '../common/config';
import contract from '../common/contract.json';
import { onFollow, onSubmit } from '../common/follow';
import { submitAction } from '../common/submit-action';
import { linkWithChoice, rowFacts, rowTitle } from './trash-choice';

/**
 * The dialog a click on a row's Trash link opens, or null: the link is
 * the row's, and the row's page has subpages.
 *
 * @param {Document}    doc    The list screen.
 * @param {Object|null} target What was clicked.
 * @return {{link: HTMLAnchorElement, dialog: Object}|null} The link and the dialog's props.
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
			selected: 1,
			withChildren: 1,
			title: rowTitle( doc, id ),
			children: facts.children,
			capped: facts.capped,
			policy: facts.policy,
		},
	};
}

/**
 * The dialog a submit of the list's form opens, or null: whatever submits
 * it runs the bulk Trash (submitAction()), on a selection with pages that
 * have subpages.
 *
 * @param {Document}        doc       The list screen.
 * @param {HTMLFormElement} form      The list's form.
 * @param {Element|null}    submitter The button that submitted it, if any.
 * @return {Object|null} The dialog's props.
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
	// One selected page is stated as its row says; several, by the site's policy until the preview arrives.
	const one = 1 === selected.length ? rowFacts( doc, selected[ 0 ] ) : null;
	return {
		ids: parents,
		selected: selected.length,
		withChildren: parents.length,
		title: one ? rowTitle( doc, selected[ 0 ] ) : '',
		children: one ? one.children : 0,
		capped: !! one && one.capped,
		policy: one ? one.policy : config.policy,
	};
}

/**
 * The list's form submitted as the browser submits a GET form with no
 * button, with the policy the dialog states added: the address it goes to.
 * The form itself is left as it is, so a page the browser brings back
 * holds no added field.
 *
 * @param {HTMLFormElement} form   The list's form.
 * @param {string}          policy The policy the dialog states.
 * @return {string} URL.
 */
export function bulkTrashUrl( form, policy ) {
	// The attribute, as form.action is the field named action; without one the form goes to the page's own URL.
	const doc = form.ownerDocument;
	const url = new window.URL(
		form.getAttribute( 'action' ) || doc.URL,
		doc.baseURI
	);
	const fields = new window.URLSearchParams( new window.FormData( form ) );
	fields.append( contract.PARAM_POLICY, policy );
	url.search = fields.toString();
	return url.toString();
}

/**
 * Asks before whatever follows the row's Trash link (onFollow()), a
 * middle-click included, or submits the bulk Trash (onSubmit()), for a page
 * with subpages, unless another handler already stopped it. Confirm goes to the trash's address in this tab. A page the
 * browser brings back from its back/forward cache had the dialog open and
 * busy: it closes, so the list can be used again.
 *
 * @param {Window}                           win The window.
 * @param {(dialog: Object) => (() => void)} ask Opens the dialog with its props, onConfirm among them, and returns what closes it.
 */
export default function bindTrashGuard( win, ask ) {
	const doc = win.document;
	let close = null;
	const open = ( event, dialog, address ) => {
		event.preventDefault();
		close = ask( {
			...dialog,
			onConfirm: ( policy ) => win.location.assign( address( policy ) ),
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
