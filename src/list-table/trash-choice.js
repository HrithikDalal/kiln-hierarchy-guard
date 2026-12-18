/**
 * What the trash dialog sends and shows, kept out of the component so it can
 * be tested.
 */
import config from '../common/config';
import contract from '../common/contract.json';
import {
	bulkSentence,
	initialSentence,
	optionDescription,
	optionLabel,
	trashSentence,
} from '../common/copy';

/**
 * The policies the dialog offers, in order: the ones the setting accepts,
 * as the contract mirrors them from PHP.
 *
 * @return {string[]} Policies.
 */
export function policyOptions() {
	return contract.POLICIES;
}

/**
 * The only page with subpages, when one page was selected and previewed.
 *
 * @param {Object|null} preview  The trash preview, or null.
 * @param {number}      selected Pages selected in all.
 * @return {Object|null} The page, or null.
 */
export function singlePage( preview, selected ) {
	return preview && 1 === selected && 1 === preview.pages.length
		? preview.pages[ 0 ]
		: null;
}

/**
 * The policy the dialog opens with. One page opens at its own policy. A bulk
 * dialog opens at the policy every previewed page shares, when the server
 * previewed every selected page with subpages; otherwise at the site's
 * default.
 *
 * @param {Object} preview  The trash preview, with at least one page.
 * @param {number} selected Pages selected in all.
 * @return {string} Policy.
 */
export function openingPolicy( preview, selected ) {
	const single = singlePage( preview, selected );
	if ( single ) {
		return single.policy;
	}
	const first = preview.pages[ 0 ].policy;
	const shared = preview.pages.every( ( page ) => page.policy === first );
	return shared && 0 === preview.more ? first : preview.policy;
}

/**
 * The row's Trash link with the policy the dialog states. The dialog always
 * sends it, so the server applies what the editor saw, even when it is the
 * page's own.
 *
 * @param {string} href   The row's Trash link.
 * @param {string} policy The policy the dialog states.
 * @return {string} Link.
 */
export function linkWithChoice( href, policy ) {
	const url = new window.URL( href );
	url.searchParams.set( contract.PARAM_POLICY, policy );
	return url.toString();
}

/**
 * What the dialog reads from a row's Hierarchy cell: its direct subpages,
 * at most the cap, whether it has more, and the page's own trash policy,
 * which the server prints, filters included.
 *
 * @param {Document} doc The document.
 * @param {number}   id  Post ID.
 * @return {{children: number, capped: boolean, policy: string}|null} Facts, or null without the cell.
 */
export function rowFacts( doc, id ) {
	const cell = doc.querySelector(
		`#${ contract.CORE_ROW_ID }${ id } .${ contract.CLASS_CELL }`
	);
	if ( ! cell ) {
		return null;
	}
	return {
		children: Number( cell.dataset.children || 0 ),
		capped: '1' === cell.dataset.capped,
		policy: cell.dataset.policy,
	};
}

/**
 * The URLs an option's description shows for one page's first published
 * subpage: where it is now, and where the policy takes it, which the
 * server builds, core's trashed slug included for one that stays.
 *
 * @param {string} policy Policy: reparent or keep, whose descriptions show URLs.
 * @param {Object} page   A page from the trash preview, with its example.
 * @return {{from: string, to: string}} URLs.
 */
export function exampleOf( policy, page ) {
	return {
		from: page.example.from,
		to:
			contract.POLICY_KEEP === policy
				? page.example.kept
				: page.example.to,
	};
}

/**
 * One option of the dialog: its label, its description, which may be
 * empty, as under plain permalinks, and then points to nothing, and
 * whether it can't be chosen: trashing one page's subpages too, past the
 * cap, moves them up instead.
 *
 * @param {string}      value  Policy.
 * @param {Object|null} single The only page with subpages, or null.
 * @param {number}      cap    Count cap.
 * @return {{id: string, label: string, description: string, describedBy: (string|undefined), unavailable: boolean}} Option.
 */
export function optionView( value, single, cap ) {
	const id = `kiln-hierarchy-guard-policy-${ value }`;
	const description = optionDescription( value, single, cap );
	return {
		id,
		label: optionLabel( value, single ),
		description,
		describedBy: description ? `${ id }-description` : undefined,
		unavailable:
			contract.POLICY_TRASH_CHILDREN === value &&
			!! single &&
			true === single.fallback,
	};
}

/**
 * The dialog's sentence: what trashing does under the policy.
 *
 * @param {Object}      args              Arguments.
 * @param {Object|null} args.preview      The trash preview, or null before it arrives or when it failed.
 * @param {string}      args.policy       The policy shown.
 * @param {number}      args.selected     Pages selected in all.
 * @param {number}      args.withChildren Selected pages with subpages.
 * @param {string}      args.title        The row's title, for a single page.
 * @param {number}      args.children     The row's direct subpages, for a single page, at most the cap.
 * @param {boolean}     args.capped       Whether the row has more than the cap.
 * @return {string} Sentence, or '' for a bulk selection not previewed.
 */
export function dialogSentence( {
	preview,
	policy,
	selected,
	withChildren,
	title,
	children,
	capped = false,
} ) {
	const single = singlePage( preview, selected );
	if ( single ) {
		return trashSentence( single, policy, config.cap, config.urlsChange );
	}
	if ( preview ) {
		return bulkSentence(
			preview,
			policy,
			withChildren,
			config.cap,
			config.urlsChange
		);
	}
	if ( 1 === selected ) {
		return initialSentence(
			title,
			children,
			capped,
			policy,
			config.cap,
			config.urlsChange
		);
	}
	return '';
}

/**
 * Whether to say that some subpages can't be moved or trashed. Leaving the
 * subpages where they are needs no rights over them.
 *
 * @param {Object|null} preview The trash preview, or null.
 * @param {string}      policy  The policy chosen in the dialog.
 * @return {boolean} Whether the note applies.
 */
export function showsDenied( preview, policy ) {
	return (
		!! preview &&
		contract.POLICY_KEEP !== policy &&
		preview.pages.some( ( page ) =>
			contract.POLICY_TRASH_CHILDREN === policy
				? page.denied_trash
				: page.denied
		)
	);
}

/**
 * The Move to Trash button's state: it waits for the preview, or its
 * failure; once pressed it reads as busy and unavailable but stays
 * focusable, so the keyboard stays in the dialog while the trash runs, and
 * the dialog ignores another press.
 *
 * @param {Object|null} preview The preview, once it came.
 * @param {boolean}     failed  Whether the preview failed.
 * @param {boolean}     busy    Whether the trash is on its way.
 * @return {{disabled: boolean, 'aria-disabled': (true|undefined), isBusy: boolean}} The button's props.
 */
export function confirmButton( preview, failed, busy ) {
	return {
		disabled: ! preview && ! failed && ! busy,
		'aria-disabled': busy || undefined,
		isBusy: busy,
	};
}

/**
 * A row's title, as the server names the page (Overview::title(), the
 * preview's own): its Hierarchy cell carries it.
 *
 * @param {Document} doc The document.
 * @param {number}   id  Post ID.
 * @return {string} Title, or '' when the row is not on the screen.
 */
export function rowTitle( doc, id ) {
	const cell = doc.querySelector(
		`#${ contract.CORE_ROW_ID }${ id } .${ contract.CLASS_CELL }`
	);
	return cell ? cell.dataset.title : '';
}
