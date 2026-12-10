/**
 * The scripts' sentences that depend on counts, policies or redirect state,
 * kept here so they can be tested.
 */
import { __, _n, _x, sprintf } from '@wordpress/i18n';
import config from './config';
import contract from './contract.json';

/**
 * A number in the user's locale, as PHP's number_format_i18n() writes it:
 * thousands always grouped, even where the locale's own rule leaves 1000
 * alone. A WordPress locale that is not a valid language tag, such as
 * pt-PT-ao90, falls back to its language and region, then to the default.
 *
 * @param {number} count Number.
 * @return {string} Formatted number.
 */
function formatNumber( count ) {
	const locale = config.locale || undefined;
	const tags = locale
		? [ locale, locale.split( '-' ).slice( 0, 2 ).join( '-' ) ]
		: [];
	for ( const tag of tags ) {
		try {
			return new Intl.NumberFormat( tag, { useGrouping: true } ).format(
				count
			);
		} catch {
			// Not a tag Intl accepts: try the next one.
		}
	}
	return new Intl.NumberFormat( undefined, { useGrouping: true } ).format(
		count
	);
}

/**
 * A count for a sentence: 1,000 stays 1,000, a capped count becomes 1,000+.
 *
 * @param {number}  count  Count.
 * @param {boolean} capped Whether more exist.
 * @return {string} Formatted count.
 */
export function formatCount( count, capped = false ) {
	const number = formatNumber( Number( count ) );
	return capped
		? sprintf(
				/* translators: %s: a number that is a lower bound, such as 1,000. */
				__( '%s+', 'kiln-hierarchy-guard' ),
				number
			)
		: number;
}

/**
 * "3 subpages".
 *
 * @param {number}  count  Count.
 * @param {boolean} capped Whether more exist.
 * @return {string} Label.
 */
export function subpagesLabel( count, capped = false ) {
	return sprintf(
		/* translators: %s: number of subpages, such as 3 or 1,000+. */
		_n( '%s subpage', '%s subpages', count, 'kiln-hierarchy-guard' ),
		formatCount( count, capped )
	);
}

/**
 * "4 direct · 12 in total".
 *
 * @param {Object} data Hierarchy from the REST route.
 * @return {string} Line.
 */
export function countsLine( data ) {
	return sprintf(
		/* translators: 1: number of direct subpages, 2: number of subpages at every level. */
		__( '%1$s direct · %2$s in total', 'kiln-hierarchy-guard' ),
		formatCount( data.children_total, data.children_capped ),
		formatCount( data.descendants.count, data.descendants.capped )
	);
}

/**
 * "View all 12 subpages in the list".
 *
 * @param {number}  count  Subpages at every level.
 * @param {boolean} capped Whether more exist.
 * @return {string} Label.
 */
export function viewAllLabel( count, capped ) {
	return sprintf(
		/* translators: %s: number of subpages in all, such as 12 or 1,000+. */
		_n(
			'View all %s subpage in the list',
			'View all %s subpages in the list',
			count,
			'kiln-hierarchy-guard'
		),
		formatCount( count, capped )
	);
}

/**
 * The dialog's title, known when the Trash link is clicked.
 *
 * @param {number} selected Pages selected.
 * @return {string} Title.
 */
export function dialogTitle( selected ) {
	return 1 === selected
		? __( 'Move this page to the Trash?', 'kiln-hierarchy-guard' )
		: sprintf(
				/* translators: %s: number of selected pages. */
				_n(
					'Move %s page to the Trash?',
					'Move %s pages to the Trash?',
					selected,
					'kiln-hierarchy-guard'
				),
				formatCount( selected )
			);
}

/**
 * The entry for a trash policy in a map keyed by the contract's policies.
 * A policy with no entry is one the scripts have no words for: it fails
 * here, loudly, and a test passes every policy the contract lists through
 * each sentence.
 *
 * @param {Object} map    Entries, by policy.
 * @param {string} policy Policy.
 * @return {string|Object} The policy's entry: a sentence, a function that builds one, or copy.
 */
function byPolicy( map, policy ) {
	if ( ! Object.prototype.hasOwnProperty.call( map, policy ) ) {
		throw new Error( `No words for the trash policy “${ policy }”.` );
	}
	return map[ policy ];
}

/**
 * A policy's label and description as the server prints them for the
 * Settings tab: config.policyCopy, from Settings::policy_copy().
 *
 * @param {string} policy Policy.
 * @return {{label: string, description: string}} Copy.
 */
const printed = ( policy ) => byPolicy( config.policyCopy, policy );

/**
 * What a policy does, without any page's details. Under plain permalinks no
 * URL changes, so the sentence names none.
 *
 * @param {string}  policy     Policy.
 * @param {boolean} urlsChange Whether a page's URL changes when it moves: config.urlsChange.
 * @return {string} Sentence.
 */
function genericTail( policy, urlsChange ) {
	const tails = {
		[ contract.POLICY_REPARENT ]: urlsChange
			? __(
					'The subpages move up one level and get new URLs.',
					'kiln-hierarchy-guard'
				)
			: __( 'The subpages move up one level.', 'kiln-hierarchy-guard' ),
		// What restoring brings back is the description the server prints for this policy.
		[ contract.POLICY_TRASH_CHILDREN ]:
			__( 'The subpages go to the Trash too.', 'kiln-hierarchy-guard' ) +
			' ' +
			printed( contract.POLICY_TRASH_CHILDREN ).description,
		[ contract.POLICY_KEEP ]: urlsChange
			? __(
					'The subpages stay where they are, and their URLs will contain “__trashed” until you move them.',
					'kiln-hierarchy-guard'
				)
			: __( 'The subpages stay where they are.', 'kiln-hierarchy-guard' ),
	};
	return byPolicy( tails, policy );
}

/**
 * That trashing the subpages too would trash more than the cap, so they
 * move up instead.
 *
 * @param {number} cap Count cap.
 * @return {string} Sentence.
 */
function fallbackSentence( cap ) {
	return sprintf(
		/* translators: %s: the most subpages trashed together with a page, such as 1,000; "they" are the page's subpages. */
		__(
			'That’s more than %s, so they’ll move up one level instead of going to the Trash.',
			'kiln-hierarchy-guard'
		),
		formatCount( cap )
	);
}

/**
 * Whether a row already shows that trashing its subpages too falls back:
 * its direct subpages alone pass the cap.
 *
 * @param {string}  policy Policy.
 * @param {boolean} capped Whether the row has more direct subpages than the cap.
 * @return {boolean} Whether they move up instead.
 */
const fallsBack = ( policy, capped ) =>
	contract.POLICY_TRASH_CHILDREN === policy && capped;

/**
 * The sentence shown while the dialog checks the subpages, from the row
 * alone. A row past the cap already shows that trashing its subpages too
 * moves them up instead.
 *
 * @param {string}  title      Page title.
 * @param {number}  children   Direct subpages, from the Hierarchy column, at most the cap.
 * @param {boolean} capped     Whether more than the cap exist.
 * @param {string}  policy     Policy.
 * @param {number}  cap        Count cap.
 * @param {boolean} urlsChange Whether a page's URL changes when it moves: config.urlsChange.
 * @return {string} Sentence.
 */
export function initialSentence(
	title,
	children,
	capped,
	policy,
	cap,
	urlsChange
) {
	return (
		sprintf(
			/* translators: 1: page title, 2: number of subpages. */
			_n(
				'“%1$s” has %2$s subpage.',
				'“%1$s” has %2$s subpages.',
				children,
				'kiln-hierarchy-guard'
			),
			title,
			formatCount( children, capped )
		) +
		' ' +
		( fallsBack( policy, capped )
			? fallbackSentence( cap )
			: genericTail( policy, urlsChange ) )
	);
}

/**
 * What trashing one page does to its subpages under a policy.
 *
 * @param {Object}  page       A page from the trash preview.
 * @param {string}  policy     Policy.
 * @param {number}  cap        Count cap.
 * @param {boolean} urlsChange Whether a page's URL changes when it moves: config.urlsChange.
 * @return {string} Sentence.
 */
export function trashSentence( page, policy, cap, urlsChange ) {
	const tails = {
		[ contract.POLICY_REPARENT ]: () => movedUpTail( page, urlsChange ),
		[ contract.POLICY_TRASH_CHILDREN ]: () => trashedTail( page, cap ),
		[ contract.POLICY_KEEP ]: () => keptTail( page.children, urlsChange ),
	};
	return [ trashHead( page ), ...byPolicy( tails, policy )() ].join( ' ' );
}

/**
 * How many subpages a previewed page has, naming what each number counts.
 *
 * @param {Object} page A page from the trash preview.
 * @return {string} Sentence.
 */
function trashHead( page ) {
	const children = page.children;
	const all = page.descendants.count;
	if ( all > children ) {
		return sprintf(
			/* translators: 1: page title, 2: number of direct subpages, 3: number of subpages at every level. */
			_n(
				'“%1$s” has %2$s subpage directly under it, %3$s in all.',
				'“%1$s” has %2$s subpages directly under it, %3$s in all.',
				children,
				'kiln-hierarchy-guard'
			),
			page.title,
			formatCount( children ),
			formatCount( all, page.descendants.capped )
		);
	}
	return sprintf(
		/* translators: 1: page title, 2: number of subpages. */
		_n(
			'“%1$s” has %2$s subpage.',
			'“%1$s” has %2$s subpages.',
			children,
			'kiln-hierarchy-guard'
		),
		page.title,
		formatCount( children, page.descendants.capped )
	);
}

/**
 * Where the subpages go when trashing them too, or why they move up instead.
 *
 * @param {Object} page A page from the trash preview.
 * @param {number} cap  Count cap.
 * @return {string[]} Sentences.
 */
function trashedTail( page, cap ) {
	const all = page.descendants.count;
	// Each sentence is passed as an argument, so the minifier keeps its translator comment beside it.
	if ( true === page.fallback ) {
		return [ fallbackSentence( cap ) ];
	}
	return [
		/* translators: "It" or "They" are the subpages of the page being trashed. */
		_n(
			'It goes to the Trash too.',
			'They go to the Trash too.',
			all,
			'kiln-hierarchy-guard'
		),
		sprintf(
			/* translators: %s: page title; "it" or "them" are its subpages. */
			_n(
				'Restoring “%s” restores it with its original status.',
				'Restoring “%s” restores them with their original status.',
				all,
				'kiln-hierarchy-guard'
			),
			page.title
		),
	];
}

/**
 * That the subpages stay where they are, and, where URLs change, that
 * theirs do.
 *
 * @param {number}  children   Direct subpages.
 * @param {boolean} urlsChange Whether a page's URL changes when it moves.
 * @return {string[]} Sentences.
 */
function keptTail( children, urlsChange ) {
	return [
		urlsChange
			? /* translators: "It" or "They" are the subpages of the page being trashed. */
				_n(
					'It stays where it is, and its URL changes until you move it.',
					'They stay where they are, and their URLs change until you move them.',
					children,
					'kiln-hierarchy-guard'
				)
			: /* translators: "It" or "They" are the subpages of the page being trashed. */
				_n(
					'It stays where it is.',
					'They stay where they are.',
					children,
					'kiln-hierarchy-guard'
				),
	];
}

/**
 * Where the subpages move up to, and, where URLs change, that theirs do.
 *
 * @param {Object}  page       A page from the trash preview.
 * @param {boolean} urlsChange Whether a page's URL changes when it moves.
 * @return {string[]} Sentences.
 */
function movedUpTail( page, urlsChange ) {
	const children = page.children;
	if ( page.to && urlsChange ) {
		return [
			sprintf(
				/* translators: %s: title of the page the subpages move under; "It" or "They" are the subpages. */
				_n(
					'It’ll move up under “%s” and get a new URL.',
					'They’ll move up under “%s” and get new URLs.',
					children,
					'kiln-hierarchy-guard'
				),
				page.to.title
			),
		];
	}
	if ( page.to ) {
		return [
			sprintf(
				/* translators: %s: title of the page the subpages move under; "It" or "They" are the subpages. */
				_n(
					'It’ll move up under “%s”.',
					'They’ll move up under “%s”.',
					children,
					'kiln-hierarchy-guard'
				),
				page.to.title
			),
		];
	}
	return [
		urlsChange
			? /* translators: "It" or "They" are the subpages of the page being trashed. */
				_n(
					'It’ll become a top-level page and get a new URL.',
					'They’ll become top-level pages and get new URLs.',
					children,
					'kiln-hierarchy-guard'
				)
			: /* translators: "It" or "They" are the subpages of the page being trashed. */
				_n(
					'It’ll become a top-level page.',
					'They’ll become top-level pages.',
					children,
					'kiln-hierarchy-guard'
				),
	];
}

/**
 * What a bulk trash does to the subpages of the selected pages.
 *
 * @param {Object}  preview      Trash preview.
 * @param {string}  policy       Policy.
 * @param {number}  withChildren Selected pages with subpages, counted on the screen.
 * @param {number}  cap          Count cap.
 * @param {boolean} urlsChange   Whether a page's URL changes when it moves: config.urlsChange.
 * @return {string} Sentence.
 */
export function bulkSentence( preview, policy, withChildren, cap, urlsChange ) {
	const parents = Math.max( withChildren, preview.pages.length );
	let out =
		sprintf(
			/* translators: 1: number of selected pages with subpages, 2: number of subpages at every level, such as 19 or 1,000+. */
			_n(
				'%1$s of the selected pages has subpages, %2$s in all.',
				'%1$s of the selected pages have subpages, %2$s in all.',
				parents,
				'kiln-hierarchy-guard'
			),
			formatCount( parents ),
			formatCount(
				preview.total.count,
				preview.total.capped || preview.more > 0
			)
		) +
		' ' +
		genericTail( policy, urlsChange );
	if (
		contract.POLICY_TRASH_CHILDREN === policy &&
		preview.pages.some( ( page ) => false !== page.fallback )
	) {
		out +=
			' ' +
			sprintf(
				/* translators: %s: the most subpages trashed together with a page, such as 1,000. */
				_n(
					'A page with more than %s subpage has them moved up instead.',
					'A page with more than %s subpages has them moved up instead.',
					cap,
					'kiln-hierarchy-guard'
				),
				formatCount( cap )
			);
	}
	return out;
}

/**
 * The label of a policy option in the trash dialog: for one page, what it
 * does to that page's subpages; for several, the label the Settings tab
 * shows.
 *
 * @param {string}      policy Policy.
 * @param {Object|null} page   The only page with subpages, or null for several.
 * @return {string} Label.
 */
export function optionLabel( policy, page ) {
	if ( ! page ) {
		return printed( policy ).label;
	}
	const labels = {
		[ contract.POLICY_REPARENT ]: () =>
			page.to
				? sprintf(
						/* translators: %s: title of the page the subpages move under. */
						__(
							'Move the subpages up under “%s”',
							'kiln-hierarchy-guard'
						),
						page.to.title
					)
				: __(
						'Make the subpages top-level pages',
						'kiln-hierarchy-guard'
					),
		[ contract.POLICY_TRASH_CHILDREN ]: () =>
			sprintf(
				/* translators: %s: number of subpages at every level. */
				_n(
					'Trash its %s subpage too',
					'Trash all %s subpages too',
					page.descendants.count,
					'kiln-hierarchy-guard'
				),
				formatCount( page.descendants.count, page.descendants.capped )
			),
		[ contract.POLICY_KEEP ]: () => printed( contract.POLICY_KEEP ).label,
	};
	return byPolicy( labels, policy )();
}

/**
 * The description under a policy option: for one page, what it does to
 * that page's subpages where the preview tells more than the Settings tab;
 * otherwise the description the Settings tab shows, which under plain
 * permalinks says nothing about URLs, and may be empty. A sentence with
 * URLs in it is a template: <from /> and <to /> mark where the dialog puts
 * the URLs. The server sends an example only where URLs change.
 *
 * @param {string}      policy Policy.
 * @param {Object|null} page   The only page with subpages, or null for several.
 * @param {number}      cap    Count cap.
 * @return {string} Description or template, or ''.
 */
export function optionDescription( policy, page, cap ) {
	const own = page ? byPolicy( pageDescriptions( page, cap ), policy )() : '';
	return own || printed( policy ).description;
}

/**
 * What each policy does to one previewed page's subpages, where the
 * preview tells more than the Settings tab: '' where it doesn't.
 *
 * @param {Object} page A page from the trash preview.
 * @param {number} cap  Count cap.
 * @return {Object<string, () => string>} Descriptions, by policy.
 */
function pageDescriptions( page, cap ) {
	// Each sentence is passed as an argument, as in trashSentence(), so the
	// minifier keeps its translator comment beside it.
	return {
		[ contract.POLICY_REPARENT ]: () =>
			page.example
				? /* translators: "Their" are the subpages; <from /> and <to /> are replaced by URLs. */
					__(
						'Their URLs change, for example <from /> becomes <to />.',
						'kiln-hierarchy-guard'
					)
				: '',
		[ contract.POLICY_TRASH_CHILDREN ]: () =>
			true === page.fallback
				? sprintf(
						/* translators: %s: the most subpages trashed together with a page, such as 1,000. */
						__(
							'Not available: there are more than %s.',
							'kiln-hierarchy-guard'
						),
						formatCount( cap )
					)
				: sprintf(
						/* translators: %s: page title; "it" or "them" are its subpages. */
						_n(
							'Restoring “%s” restores it with its original status.',
							'Restoring “%s” restores them with their original status.',
							page.descendants.count,
							'kiln-hierarchy-guard'
						),
						page.title
					),
		[ contract.POLICY_KEEP ]: () =>
			page.example
				? /* translators: "Their" and "them" are the subpages; <from /> and <to /> are replaced by URLs. */
					__(
						'Their URLs change until you move them, for example <from /> becomes <to />.',
						'kiln-hierarchy-guard'
					)
				: '',
	};
}

/**
 * The trash dialog's note when some subpages can't be moved or trashed.
 *
 * @param {string} policy Policy.
 * @return {string} Sentence.
 */
export function deniedSentence( policy ) {
	const first =
		contract.POLICY_TRASH_CHILDREN === policy
			? __(
					'You can’t move some of the subpages to the Trash.',
					'kiln-hierarchy-guard'
				)
			: __(
					'You can’t edit some of the subpages.',
					'kiln-hierarchy-guard'
				);
	return (
		first +
		' ' +
		/* translators: "They" are the subpages the user can't change. */
		__( 'They’ll stay where they are.', 'kiln-hierarchy-guard' )
	);
}

/**
 * What continuing does when the subpages couldn't be checked; for a row
 * past the cap under Trash subpages too, that they move up instead.
 *
 * @param {string}  policy Policy that will apply.
 * @param {boolean} capped Whether the row has more direct subpages than the cap; false for several pages.
 * @param {number}  cap    Count cap.
 * @return {string} Sentence.
 */
export function previewError( policy, capped, cap ) {
	const outcomes = {
		/* translators: "they" are the subpages of the page being trashed. */
		[ contract.POLICY_REPARENT ]: __(
			'If you continue, they’ll move up one level.',
			'kiln-hierarchy-guard'
		),
		/* translators: "they" are the subpages of the page being trashed. */
		[ contract.POLICY_TRASH_CHILDREN ]: __(
			'If you continue, they’ll go to the Trash too.',
			'kiln-hierarchy-guard'
		),
		/* translators: "they" are the subpages of the page being trashed. */
		[ contract.POLICY_KEEP ]: __(
			'If you continue, they’ll stay where they are.',
			'kiln-hierarchy-guard'
		),
	};
	return (
		__( 'The subpages couldn’t be checked.', 'kiln-hierarchy-guard' ) +
		' ' +
		( fallsBack( policy, capped )
			? fallbackSentence( cap )
			: byPolicy( outcomes, policy ) )
	);
}

/**
 * The editor's warning before a save changes the URLs of a page with subpages.
 *
 * @param {number}  count  Subpages at every level.
 * @param {boolean} capped Whether more exist.
 * @param {boolean} served Whether the server serves the page's type.
 * @return {string} Sentence.
 */
export function saveWarning( count, capped, served ) {
	return (
		quickEditWarning( count, capped ) + ' ' + afterSaveSentence( served )
	);
}

/**
 * What happens to the old URLs once a save that changes them is made.
 *
 * @param {boolean} served Whether the server serves the page's type.
 * @return {string} Sentence.
 */
export function afterSaveSentence( served ) {
	return served
		? __(
				'The old URLs will redirect to the new ones.',
				'kiln-hierarchy-guard'
			)
		: __(
				'After you save, you’ll see the redirects to add.',
				'kiln-hierarchy-guard'
			);
}

/**
 * The classic editor's confirmation before a save changes subpage URLs.
 *
 * @param {number}  count  Subpages at every level.
 * @param {boolean} capped Whether more exist.
 * @param {boolean} served Whether the server serves the page's type.
 * @return {string} Sentence ending in a question.
 */
export function classicConfirm( count, capped, served ) {
	return (
		saveWarning( count, capped, served ) +
		' ' +
		__( 'Continue?', 'kiln-hierarchy-guard' )
	);
}

/**
 * The warning when the slug or parent of a page with subpages changes.
 *
 * @param {number}  count  Subpages at every level.
 * @param {boolean} capped Whether more exist.
 * @return {string} Sentence.
 */
export function quickEditWarning( count, capped ) {
	return sprintf(
		/* translators: %s: number of subpages, such as 12 or 1,000+. */
		_n(
			'Saving will change the URL of this page and of its %s subpage.',
			'Saving will change the URLs of this page and of its %s subpages.',
			count,
			'kiln-hierarchy-guard'
		),
		formatCount( count, capped )
	);
}

/**
 * The Bulk Edit warning, when a new parent is chosen for selected pages of
 * which some have subpages.
 *
 * @param {number}  pages  Number of the published pages it moves that have subpages.
 * @param {boolean} served Whether the server serves the list's type.
 * @return {string} Two sentences.
 */
export function bulkEditWarning( pages, served ) {
	const change = sprintf(
		/* translators: %s: number of the pages it moves that have subpages. */
		_n(
			'Saving will change the URLs of the pages it moves, and of the subpages under %s of them.',
			'Saving will change the URLs of the pages it moves, and of the subpages under %s of them.',
			pages,
			'kiln-hierarchy-guard'
		),
		formatCount( pages )
	);
	return change + ' ' + afterSaveSentence( served );
}

/**
 * The CSV button's label: it names the redirect plugin only when the file is
 * in that plugin's own import layout.
 *
 * @param {(Object|null)} provider The detected redirect plugin: `name` and `csv`, its layout.
 * @return {string} Label.
 */
export function csvLabel( provider ) {
	if ( provider && provider.name && contract.CSV_GENERIC !== provider.csv ) {
		return sprintf(
			/* translators: %s: name of the redirect plugin. */
			__( 'Download CSV for %s', 'kiln-hierarchy-guard' ),
			provider.name
		);
	}
	return __( 'Download CSV', 'kiln-hierarchy-guard' );
}

/**
 * What to know before importing the CSV into the detected redirect plugin:
 * its own note, then that a plugin which adds a redirect for a changed page
 * on its own already has that row.
 *
 * @param {(Object|null)} provider The detected redirect plugin: `name` and `note`.
 * @return {string[]} Sentences.
 */
export function importNotes( provider ) {
	if ( ! provider ) {
		return [];
	}
	const own = provider.name
		? sprintf(
				/* translators: %s: name of the redirect plugin. */
				__(
					'If %s already added any of these redirects itself, skip those rows.',
					'kiln-hierarchy-guard'
				),
				provider.name
			)
		: __(
				'If your redirect plugin already added any of these redirects itself, skip those rows.',
				'kiln-hierarchy-guard'
			);
	return provider.note ? [ provider.note, own ] : [ own ];
}

/**
 * The import notes the modal shows under its buttons: whenever the CSV
 * button shows, so whenever the change has redirects, whether or not
 * built-in redirects are on.
 *
 * @param {Object}        data     A page of pairs: `total`.
 * @param {(Object|null)} provider The detected redirect plugin: `name` and `note`.
 * @return {string[]} Sentences.
 */
export function shownImportNotes( data, provider ) {
	return data.total > 0 ? importNotes( provider ) : [];
}

/**
 * Why an old URL has no new one, by the reason the pairs route gives:
 * Pairs::REASONS. A reason this has no words for falls back to the plainest
 * sentence, with a warning in development.
 *
 * @param {Object}  row   Unresolved row from the pairs route.
 * @param {boolean} lower Whether to say "trash" in lower case, as the block editor does.
 * @return {string} Sentence.
 */
export function unresolvedSentence( row, lower = false ) {
	switch ( row.reason ) {
		case contract.REASON_TRASH:
			return lower
				? sprintf(
						/* translators: %s: an old URL. */
						__(
							'%s is in the trash, so it has no new URL.',
							'kiln-hierarchy-guard'
						),
						row.old
					)
				: sprintf(
						/* translators: %s: an old URL. */
						__(
							'%s is in the Trash, so it has no new URL.',
							'kiln-hierarchy-guard'
						),
						row.old
					);
		case contract.REASON_IN_USE:
			return sprintf(
				/* translators: %s: an old URL. */
				__(
					'%s shows other content now, so it needs no redirect.',
					'kiln-hierarchy-guard'
				),
				row.old
			);
		case contract.REASON_UNPUBLISHED:
			return sprintf(
				/* translators: %s: an old URL. */
				__(
					'%s leads to a page that isn’t published.',
					'kiln-hierarchy-guard'
				),
				row.old
			);
		case contract.REASON_NONE:
			return noNewUrl( row.old );
	}
	// A development build only: the production build drops this.
	if ( globalThis.SCRIPT_DEBUG ) {
		// eslint-disable-next-line no-console
		console.warn(
			`Hierarchy Guard has no sentence for the reason "${ row.reason }".`
		);
	}
	return noNewUrl( row.old );
}

/**
 * An old URL that leads nowhere.
 *
 * @param {string} old The old URL.
 * @return {string} Sentence.
 */
function noNewUrl( old ) {
	return sprintf(
		/* translators: %s: an old URL. */
		__( '%s has no new URL.', 'kiln-hierarchy-guard' ),
		old
	);
}

/**
 * What "Copy as text" says it copied.
 *
 * @param {number}  count  Pairs copied.
 * @param {boolean} capped Whether more exist.
 * @return {string} Sentence.
 */
export function copiedSentence( count, capped ) {
	return capped
		? sprintf(
				/* translators: %s: number of redirects copied, such as 1,000. */
				__( 'Copied the first %s.', 'kiln-hierarchy-guard' ),
				formatCount( count )
			)
		: __( 'Copied.', 'kiln-hierarchy-guard' );
}

/**
 * Pairs as plain text, one "old new" line each.
 *
 * @param {Array<{old: string, new: string}>} pairs Pairs.
 * @return {string} Text.
 */
export function pairsText( pairs ) {
	return pairs.map( ( pair ) => pair.old + ' ' + pair.new ).join( '\n' );
}

/**
 * The Tree view's toggle: "Show the subpages of “About”", or "Hide …" once open.
 *
 * @param {boolean} open  Whether the row is open.
 * @param {string}  title Page title.
 * @return {string} Label.
 */
export function treeToggleLabel( open, title ) {
	return open
		? sprintf(
				/* translators: %s: page title. */
				__( 'Hide the subpages of “%s”', 'kiln-hierarchy-guard' ),
				title
			)
		: sprintf(
				/* translators: %s: page title. */
				__( 'Show the subpages of “%s”', 'kiln-hierarchy-guard' ),
				title
			);
}

/**
 * The name of the Tree view's "Show more" button: "Show more subpages of “About”".
 *
 * @param {string} title The opened page's title.
 * @return {string} Label.
 */
export function treeMoreLabel( title ) {
	return sprintf(
		/* translators: %s: page title. */
		__( 'Show more subpages of “%s”', 'kiln-hierarchy-guard' ),
		title
	);
}

/**
 * The name of the Tree view's "Try again" button: "Try again loading subpages of “About”".
 *
 * @param {string} title The opened page's title.
 * @return {string} Label.
 */
export function treeRetryLabel( title ) {
	return sprintf(
		/* translators: %s: page title. */
		__( 'Try again loading subpages of “%s”', 'kiln-hierarchy-guard' ),
		title
	);
}

/**
 * The Tree view's "Show more" row: "50 of 128 subpages shown".
 *
 * @param {number}  shown  Subpages on the screen.
 * @param {number}  total  Subpages in all, at most the cap.
 * @param {boolean} capped Whether more than the cap exist.
 * @return {string} Line.
 */
export function treeShownLine( shown, total, capped = false ) {
	return sprintf(
		/* translators: 1: subpages on the screen, such as 50, 2: subpages in all, such as 128 or 1,000+. */
		_n(
			'%1$s of %2$s subpage shown',
			'%1$s of %2$s subpages shown',
			total,
			'kiln-hierarchy-guard'
		),
		formatCount( shown ),
		formatCount( total, capped )
	);
}

/**
 * The Tree view's last row past the cap: "Only the 1,000 oldest subpages are shown.",
 * in menu order, as the route reads a large parent's subpages without sorting every one.
 *
 * @param {number} cap The most subpages the tree shows.
 * @return {string} Sentence.
 */
export function treeCappedSentence( cap ) {
	return sprintf(
		/* translators: %s: the most subpages the tree shows, such as 1,000. */
		_n(
			'Only the %s oldest subpage is shown.',
			'Only the %s oldest subpages are shown.',
			cap,
			'kiln-hierarchy-guard'
		),
		formatCount( cap )
	);
}

/**
 * The row actions and labels of a subpage the Tree view loaded, as core
 * words them for the rows it prints.
 *
 * @param {string} title Page title.
 * @return {Object<string,string>} Labels.
 */
export function treeRowLabels( title ) {
	return {
		edit: __( 'Edit', 'kiln-hierarchy-guard' ),
		editLabel: sprintf(
			/* translators: %s: page title. */
			__( 'Edit “%s”', 'kiln-hierarchy-guard' ),
			title
		),
		trash: _x( 'Trash', 'verb', 'kiln-hierarchy-guard' ),
		trashLabel: sprintf(
			/* translators: %s: page title. */
			__( 'Move “%s” to the Trash', 'kiln-hierarchy-guard' ),
			title
		),
		view: _x( 'View', 'verb', 'kiln-hierarchy-guard' ),
		viewLabel: sprintf(
			/* translators: %s: page title. */
			__( 'View “%s”', 'kiln-hierarchy-guard' ),
			title
		),
		subpages: __( 'View subpages', 'kiln-hierarchy-guard' ),
		subpagesLabel: sprintf(
			/* translators: %s: page title. */
			__( 'View subpages of “%s”', 'kiln-hierarchy-guard' ),
			title
		),
		details: __( 'Show more details', 'kiln-hierarchy-guard' ),
		noSubpages: __( 'No subpages', 'kiln-hierarchy-guard' ),
		noAuthor: __( '(no author)', 'kiln-hierarchy-guard' ),
		// The name WordPress 7.1 gives an untitled row's title cell.
		noTitle: __( 'no title', 'kiln-hierarchy-guard' ),
	};
}

/**
 * "View the 3 subpages of “About”", the label of a row's count link.
 *
 * @param {number}  count  Subpages.
 * @param {boolean} capped Whether more exist.
 * @param {string}  title  Page title.
 * @return {string} Label.
 */
export function viewSubpagesLabel( count, capped, title ) {
	return sprintf(
		/* translators: 1: number of subpages, such as 3 or 1,000+, 2: page title. */
		_n(
			'View the %1$s subpage of “%2$s”',
			'View the %1$s subpages of “%2$s”',
			count,
			'kiln-hierarchy-guard'
		),
		formatCount( count, capped ),
		title
	);
}

/**
 * A loaded row's description, as core gives its own rows: "Child of About".
 *
 * @param {string} title The parent page's title.
 * @return {string} Description.
 */
export function childOfLabel( title ) {
	return sprintf(
		/* translators: %s: parent page title. */
		__( 'Child of %s', 'kiln-hierarchy-guard' ),
		title
	);
}

/**
 * Core's lock notice on a row: "Priya is currently editing".
 *
 * @param {string} name The display name of the user holding the lock.
 * @return {string} Notice.
 */
export function lockedLabel( name ) {
	return sprintf(
		/* translators: %s: user's display name. */
		__( '%s is currently editing', 'kiln-hierarchy-guard' ),
		name
	);
}
