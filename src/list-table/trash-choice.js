/**
 * Data and texts of the trash dialog.
 */
import config from '../common/config';
import contract from '../common/contract.json';
import {
	bulkSentence,
	initialSentence,
	someUrlChanges,
	optionDescription,
	optionLabel,
	trashSentence,
} from '../common/copy';

/**
 * Returns the trash policies in the order of the dialog.
 *
 * @return {string[]} Policies.
 */
export function policyOptions() {
	return contract.POLICIES;
}

/**
 * Checks whether the user can choose what happens to the subpages. When old
 * URLs aren't recorded, the subpages always stay where they are.
 *
 * @return {boolean} Whether to offer the policies.
 */
export function offersPolicies() {
	return config.recorded;
}

/**
 * Returns the page from the trash preview when only one page is selected.
 *
 * @param {Object|null} preview  Trash preview, or null.
 * @param {number}      selected Number of selected pages.
 * @return {Object|null} The page, or null.
 */
export function singlePage( preview, selected ) {
	return preview && 1 === selected && 1 === preview.pages.length
		? preview.pages[ 0 ]
		: null;
}

/**
 * Returns the policy that is selected when the dialog opens: the page's own
 * policy, the policy that all selected pages share, or the default policy.
 *
 * @param {Object} preview  Trash preview.
 * @param {number} selected Number of selected pages.
 * @return {string} Policy.
 */
export function openingPolicy( preview, selected ) {
	const single = singlePage( preview, selected );
	if ( single ) {
		return single.policy;
	}
	const [ first, ...others ] = preview.pages.map( ( page ) => page.policy );
	const shared = others.every( ( policy ) => policy === first );
	return first && shared && 0 === preview.more ? first : preview.policy;
}

/**
 * Adds the selected policy to a row's Trash link.
 *
 * @param {string} href   URL of the Trash link.
 * @param {string} policy Selected policy, or an empty string to add none.
 * @return {string} URL.
 */
export function linkWithChoice( href, policy ) {
	const url = new window.URL( href );
	if ( policy ) {
		url.searchParams.set( contract.PARAM_POLICY, policy );
	}
	return url.toString();
}

/**
 * Returns the data of a row's Hierarchy cell that the dialog needs.
 *
 * @param {Document} doc The document.
 * @param {number}   id  Post ID.
 * @return {{children: number, capped: boolean, front: boolean, policy: string}|null} Number of direct subpages up to the cap, whether there are more, whether the front page is below the page, and the page's trash policy. Null when the row has no Hierarchy cell.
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
		front: contract.FRONT_BELOW === cell.dataset.front,
		policy: cell.dataset.policy,
	};
}

/**
 * Returns the example URLs for a policy's description.
 *
 * @param {string} policy Trash policy, either reparent or keep.
 * @param {Object} page   Page from the trash preview, with its example.
 * @return {{from: string, to: string}} Current and new URL.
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
 * Returns whether a subpage of the selected pages gets a new URL, and whether the
 * front page is the only subpage, apart from the selected pages themselves.
 *
 * @param {Object|null} preview Trash preview, or null.
 * @param {string}      policy  Trash policy.
 * @return {string} `none` when no subpage gets a new URL, `alone`, `beside` when there are other subpages, or an empty string when it isn't directly below a selected page.
 */
export function frontPlace( preview, policy ) {
	if ( ! preview ) {
		return '';
	}
	if ( ! someUrlChanges( preview, policy ) ) {
		return 'none';
	}
	if ( ! preview.total.front ) {
		return '';
	}
	const [ first, ...others ] = preview.pages;
	const onlyChild =
		first && ! others.length && 0 === preview.more && 1 === first.children;
	return onlyChild || 1 === preview.total.count ? 'alone' : 'beside';
}

/**
 * Returns the props of an option in the dialog. Trashing the subpages is
 * unavailable when there are more than the cap.
 *
 * @param {string}      value  Trash policy.
 * @param {Object|null} single The only selected page, or null for several.
 * @param {number}      cap    Count cap.
 * @param {string}      front  Result of frontPlace().
 * @return {{id: string, label: string, description: string, describedBy: (string|undefined), unavailable: boolean}} Option.
 */
export function optionView( value, single, cap, front = '' ) {
	const id = `kiln-hierarchy-guard-policy-${ value }`;
	const description = optionDescription( value, single, cap, front );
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
 * Returns the sentence for what trashing the selected pages does to their
 * subpages.
 *
 * @param {Object}      args              Arguments.
 * @param {Object|null} args.preview      Trash preview, or null while it loads or when it failed.
 * @param {string}      args.policy       Selected policy.
 * @param {number}      args.selected     Number of selected pages.
 * @param {number}      args.withChildren Number of selected pages with subpages.
 * @param {string}      args.title        Page title, for a single page.
 * @param {number}      args.children     Number of direct subpages up to the cap, for a single page.
 * @param {boolean}     args.capped       Whether there are more direct subpages than the cap.
 * @param {boolean}     args.front        Whether the front page is below the page, for a single page.
 * @return {string} Sentence, or an empty string for several pages without a preview.
 */
export function dialogSentence( {
	preview,
	policy,
	selected,
	withChildren,
	title,
	children,
	capped = false,
	front = false,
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
			config.urlsChange,
			frontPlace( preview, policy )
		);
	}
	if ( 1 === selected ) {
		return initialSentence(
			title,
			children,
			capped,
			policy,
			config.cap,
			config.urlsChange && ! front
		);
	}
	return '';
}

/**
 * Checks whether to display the note about subpages that the user can't move or
 * trash.
 *
 * @param {Object|null} preview Trash preview, or null.
 * @param {string}      policy  Selected policy.
 * @return {boolean} Whether to display the note.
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
 * Checks whether to display the note about the front page, posts page and
 * privacy policy page, which stay out of the Trash. It isn't displayed when the
 * sentence already names the only subpage as one of them.
 *
 * @param {Object|null} preview  Trash preview, or null.
 * @param {string}      policy   Selected policy.
 * @param {number}      selected Number of selected pages.
 * @return {boolean} Whether to display the note.
 */
export function showsSpecial( preview, policy, selected ) {
	const single = singlePage( preview, selected );
	return (
		!! preview &&
		contract.POLICY_TRASH_CHILDREN === policy &&
		! ( single && single.only ) &&
		( preview.pages.some(
			( page ) => ! page.fallback && page.staying > 0
		) ||
			( preview.more > 0 && preview.total.staying > 0 ) )
	);
}

/**
 * Returns the state of the "Move to Trash" button. While busy it uses
 * aria-disabled instead of disabled, so that it keeps the focus.
 *
 * @param {Object|null} preview Trash preview, or null while it loads.
 * @param {boolean}     failed  Whether the preview failed.
 * @param {boolean}     busy    Whether the pages are being trashed.
 * @return {{disabled: boolean, 'aria-disabled': (true|undefined), isBusy: boolean}} Props of the button.
 */
export function confirmButton( preview, failed, busy ) {
	return {
		disabled: ! preview && ! failed && ! busy,
		'aria-disabled': busy || undefined,
		isBusy: busy,
	};
}

/**
 * Returns a page's title from the Hierarchy cell of its row.
 *
 * @param {Document} doc The document.
 * @param {number}   id  Post ID.
 * @return {string} Title, or an empty string when the page isn't in the list.
 */
export function rowTitle( doc, id ) {
	const cell = doc.querySelector(
		`#${ contract.CORE_ROW_ID }${ id } .${ contract.CLASS_CELL }`
	);
	return cell ? cell.dataset.title : '';
}
