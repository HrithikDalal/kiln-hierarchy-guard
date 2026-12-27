/**
 * Texts that depend on counts, trash policies or redirect settings.
 */
import { __, _n, _x, sprintf } from '@wordpress/i18n';
import config from './config';
import contract from './contract.json';
import { decodePath } from './url-parts';

const NUMBER_FORMAT = { useGrouping: true, numberingSystem: 'latn' };

/**
 * Formats a number for the user's locale, like number_format_i18n() in PHP.
 * WordPress locales that aren't valid language tags, such as pt-PT-ao90, are
 * shortened to language and region.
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
			return new Intl.NumberFormat( tag, NUMBER_FORMAT ).format( count );
		} catch {
			// Try the next tag.
		}
	}
	return new Intl.NumberFormat( undefined, NUMBER_FORMAT ).format( count );
}

/**
 * Formats a count, such as "1,000", or "1,000+" when capped.
 *
 * @param {number}  count  Count.
 * @param {boolean} capped Whether there are more than counted.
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
 * Returns a label such as "3 subpages".
 *
 * @param {number}  count  Count.
 * @param {boolean} capped Whether there are more than counted.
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
 * Returns the summary line, such as "4 direct · 12 in total".
 *
 * @param {Object} data Hierarchy from the REST route.
 * @return {string} Summary.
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
 * Returns a label such as "View all 12 subpages in the list".
 *
 * @param {number}  count  Number of subpages at all levels.
 * @param {boolean} capped Whether there are more than counted.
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
 * Returns the title of the trash dialog.
 *
 * @param {number} selected Number of selected pages.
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
 * Returns the entry of a trash policy and throws an error when it is missing.
 *
 * @param {Object} map    Entries keyed by policy.
 * @param {string} policy Trash policy.
 * @return {string|Object} Entry of the policy.
 */
function byPolicy( map, policy ) {
	if ( ! Object.prototype.hasOwnProperty.call( map, policy ) ) {
		throw new Error( `No words for the trash policy “${ policy }”.` );
	}
	return map[ policy ];
}

/**
 * Returns the label and description that the Settings tab uses for a policy.
 *
 * @param {string} policy Trash policy.
 * @return {{label: string, description: string}} Label and description.
 */
const printed = ( policy ) => byPolicy( config.policyCopy, policy );

/**
 * Returns what a policy does to subpages, without page details.
 *
 * @param {string}  policy     Trash policy.
 * @param {boolean} urlsChange Whether moving a page changes its URL.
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
		[ contract.POLICY_TRASH_CHILDREN ]:
			__( 'The subpages go to the Trash too.', 'kiln-hierarchy-guard' ) +
			' ' +
			printed( contract.POLICY_TRASH_CHILDREN ).description,
		[ contract.POLICY_KEEP ]: urlsChange
			? __(
					'The subpages stay where they are, and their URLs change until you move them.',
					'kiln-hierarchy-guard'
				)
			: __( 'The subpages stay where they are.', 'kiln-hierarchy-guard' ),
	};
	return byPolicy( tails, policy );
}

/**
 * Returns the sentence saying that there are too many subpages to trash, so
 * they move up instead.
 *
 * @param {number} cap Maximum number of subpages that can be trashed with a page.
 * @return {string} Sentence.
 */
function fallbackSentence( cap ) {
	return sprintf(
		/* translators: %s: the most subpages trashed together with a page, such as 1,000; "they" are the page's subpages. */
		__(
			'There are more than %s, so they’ll move up one level instead of going to the Trash.',
			'kiln-hierarchy-guard'
		),
		formatCount( cap )
	);
}

/**
 * Checks whether the direct subpages alone exceed the limit for trashing them.
 *
 * @param {string}  policy Trash policy.
 * @param {boolean} capped Whether the row has more direct subpages than the cap.
 * @return {boolean} Whether they move up instead.
 */
const fallsBack = ( policy, capped ) =>
	contract.POLICY_TRASH_CHILDREN === policy && capped;

/**
 * Returns the sentence displayed while the trash dialog loads, based on the
 * data of the list row.
 *
 * @param {string}  title      Page title.
 * @param {number}  children   Number of direct subpages, up to the cap.
 * @param {boolean} capped     Whether there are more than the cap.
 * @param {string}  policy     Trash policy.
 * @param {number}  cap        Count cap.
 * @param {boolean} urlsChange Whether moving a page changes its URL.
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
 * Returns what trashing a page does to its subpages.
 *
 * @param {Object}  page       Page from the trash preview.
 * @param {string}  policy     Trash policy.
 * @param {number}  cap        Count cap.
 * @param {boolean} urlsChange Whether moving a page changes its URL.
 * @return {string} Sentence.
 */
export function trashSentence( page, policy, cap, urlsChange ) {
	const urls = urlsChange && givesNewUrl( page, policy );
	const direct = urls && page.example.direct;
	const special = direct ? page.front : urls && 1 === page.children;
	const tails = {
		[ contract.POLICY_REPARENT ]: () =>
			special
				? [ partlyMovedSentence( page ) ]
				: movedUpTail( page, direct ),
		[ contract.POLICY_TRASH_CHILDREN ]: () => trashedTail( page, cap ),
		[ contract.POLICY_KEEP ]: () =>
			special
				? [ partlyKeptSentence( page ) ]
				: keptTail( page.children, direct ),
	};
	return [ trashHead( page ), ...byPolicy( tails, policy )() ].join( ' ' );
}

/**
 * Returns the sentence with a page's number of subpages.
 *
 * @param {Object} page Page from the trash preview.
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
 * Returns the number of subpages that are trashed with their page.
 *
 * @param {Object} page Page from the trash preview.
 * @return {number} Number of subpages at every level, without those that stay.
 */
function trashedCount( page ) {
	return page.descendants.count - ( page.staying || 0 );
}

/**
 * Returns the sentences for subpages that are trashed with their page.
 *
 * @param {Object} page Page from the trash preview.
 * @param {number} cap  Count cap.
 * @return {string[]} Sentences.
 */
function trashedTail( page, cap ) {
	// Return the sentences without storing them in variables first, so that the
	// minifier keeps the translator comments.
	if ( true === page.fallback ) {
		return [ fallbackSentence( cap ) ];
	}
	const count = trashedCount( page );
	if ( 0 === count ) {
		return page.only ? [ onlySentence( page.only ) ] : [];
	}
	return [
		count < page.descendants.count
			? sprintf(
					/* translators: %s: number of subpages that are trashed; "them" are all subpages of the page being trashed. */
					_n(
						'%s of them goes to the Trash too.',
						'%s of them go to the Trash too.',
						count,
						'kiln-hierarchy-guard'
					),
					formatCount( count, page.descendants.capped )
				)
			: /* translators: "It" or "They" are the subpages of the page being trashed. */
				_n(
					'It goes to the Trash too.',
					'They go to the Trash too.',
					count,
					'kiln-hierarchy-guard'
				),
		restoreSentence( page, count ),
	];
}

/**
 * Returns the sentence saying why the only subpage stays out of the Trash.
 *
 * @param {string} only Which page it is: front, posts or privacy.
 * @return {string} Sentence.
 */
function onlySentence( only ) {
	if ( 'front' === only ) {
		return __(
			'That subpage is the front page, so it stays out of the Trash.',
			'kiln-hierarchy-guard'
		);
	}
	return 'posts' === only
		? __(
				'That subpage is the posts page, so it stays out of the Trash.',
				'kiln-hierarchy-guard'
			)
		: __(
				'That subpage is the privacy policy page, so it stays out of the Trash.',
				'kiln-hierarchy-guard'
			);
}

/**
 * Returns the note that some subpages stay out of the Trash for every user.
 *
 * @return {string} Sentence.
 */
export function specialSentence() {
	return __(
		'The front page, posts page and privacy policy page don’t go to the Trash with their parent.',
		'kiln-hierarchy-guard'
	);
}

/**
 * Returns the sentence saying that restoring a page restores the subpages that
 * were trashed with it.
 *
 * @param {Object} page  Page from the trash preview.
 * @param {number} count Number of subpages that the sentence is about.
 * @return {string} Sentence.
 */
function restoreSentence( page, count ) {
	return sprintf(
		/* translators: %s: page title; "it" or "them" are its subpages. */
		_n(
			'Restoring “%s” restores it with its original status.',
			'Restoring “%s” restores them with their original status.',
			count,
			'kiln-hierarchy-guard'
		),
		page.title
	);
}

/**
 * Returns the sentences for subpages that stay where they are.
 *
 * @param {number}  children   Number of direct subpages.
 * @param {boolean} urlsChange Whether moving a page changes its URL.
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
 * Returns the sentences for subpages that move up.
 *
 * @param {Object}  page       Page from the trash preview.
 * @param {boolean} urlsChange Whether moving a page changes its URL.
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
 * Returns the sentence for subpages that stay where they are when the front page
 * or an unpublished page is the only one, or the front page is one of them.
 *
 * @param {Object} page Page from the trash preview.
 * @return {string} Sentence.
 */
function partlyKeptSentence( page ) {
	return 1 === page.children
		? /* translators: "It" is the only subpage of the page being trashed. */
			__(
				'It stays where it is, but the URLs of its subpages change until you move it.',
				'kiln-hierarchy-guard'
			)
		: /* translators: "They" are the subpages of the page being trashed. */
			__(
				'They stay where they are. Their URLs change until you move them, except the front page’s.',
				'kiln-hierarchy-guard'
			);
}

/**
 * Returns the sentence for subpages that move up when the front page or an
 * unpublished page is the only one, or the front page is one of them.
 *
 * @param {Object} page Page from the trash preview.
 * @return {string} Sentence.
 */
function partlyMovedSentence( page ) {
	if ( ! page.to ) {
		return 1 === page.children
			? /* translators: "It" is the only subpage of the page being trashed. */
				__(
					'It’ll become a top-level page, and its subpages get new URLs.',
					'kiln-hierarchy-guard'
				)
			: /* translators: "They" are the subpages of the page being trashed. */
				__(
					'They’ll become top-level pages. Their URLs change, except the front page’s.',
					'kiln-hierarchy-guard'
				);
	}
	if ( 1 === page.children ) {
		return sprintf(
			/* translators: %s: title of the page that the only subpage moves under. */
			__(
				'It’ll move up under “%s”, and its subpages get new URLs.',
				'kiln-hierarchy-guard'
			),
			page.to.title
		);
	}
	return sprintf(
		/* translators: %s: title of the page the subpages move under; "They" are the subpages. */
		__(
			'They’ll move up under “%s”. Their URLs change, except the front page’s.',
			'kiln-hierarchy-guard'
		),
		page.to.title
	);
}

/**
 * Returns what trashing several pages does to their subpages.
 *
 * @param {Object}  preview      Trash preview.
 * @param {string}  policy       Trash policy.
 * @param {number}  withChildren Number of selected pages with subpages.
 * @param {number}  cap          Count cap.
 * @param {boolean} urlsChange   Whether moving a page changes its URL.
 * @param {string}  front        Result of frontPlace().
 * @return {string} Sentences.
 */
export function bulkSentence(
	preview,
	policy,
	withChildren,
	cap,
	urlsChange,
	front = ''
) {
	const parents = Math.max( withChildren, preview.pages.length );
	const head = sprintf(
		/* translators: %s: number of selected pages with subpages. */
		_n(
			'%s of the selected pages has subpages.',
			'%s of the selected pages have subpages.',
			parents,
			'kiln-hierarchy-guard'
		),
		formatCount( parents )
	);
	const { count, capped } = preview.total;
	if ( 0 === count ) {
		return (
			head +
			' ' +
			/* translators: "their" are the selected pages with subpages. */
			__(
				'All of their subpages are selected too.',
				'kiln-hierarchy-guard'
			)
		);
	}
	return [
		head,
		othersSentence( count, capped ),
		! allStay( preview, policy ) &&
			bulkTail( preview, policy, urlsChange, front ),
		bulkFallbackSentence( preview, policy, cap ),
	]
		.filter( Boolean )
		.join( ' ' );
}

/**
 * Returns what a policy does to the subpages of several pages.
 *
 * @param {Object}  preview    Trash preview.
 * @param {string}  policy     Trash policy.
 * @param {boolean} urlsChange Whether moving a page changes its URL.
 * @param {string}  front      Result of frontPlace().
 * @return {string} Sentences.
 */
function bulkTail( preview, policy, urlsChange, front ) {
	const urls = urlsChange && someUrlChanges( preview, policy );
	if ( ! urls || ! front || contract.POLICY_TRASH_CHILDREN === policy ) {
		return genericTail( policy, urls );
	}
	if ( 'beside' === front ) {
		return besideFrontTail( policy );
	}
	const below =
		preview.total.count > 1 &&
		preview.pages.some( ( page ) => givesNewUrl( page, policy ) );
	return below ? aboveFrontTail( policy ) : genericTail( policy, false );
}

/**
 * Returns what a policy does to the subpages of several pages when the front
 * page is one of them.
 *
 * @param {string} policy Trash policy, either reparent or keep.
 * @return {string} Sentences.
 */
function besideFrontTail( policy ) {
	return contract.POLICY_REPARENT === policy
		? __(
				'The subpages move up one level. Their URLs change, except the front page’s.',
				'kiln-hierarchy-guard'
			)
		: __(
				'The subpages stay where they are. Their URLs change until you move them, except the front page’s.',
				'kiln-hierarchy-guard'
			);
}

/**
 * Returns what a policy does when the front page is the only subpage of several
 * pages and has subpages itself.
 *
 * @param {string} policy Trash policy, either reparent or keep.
 * @return {string} Sentence.
 */
function aboveFrontTail( policy ) {
	return contract.POLICY_REPARENT === policy
		? __(
				'The front page moves up one level, and its subpages get new URLs.',
				'kiln-hierarchy-guard'
			)
		: /* translators: "it" is the front page. */
			__(
				'The front page stays where it is, but the URLs of its subpages change until you move it.',
				'kiln-hierarchy-guard'
			);
}

/**
 * Checks whether a policy that keeps the subpages out of the Trash gives any of
 * them a new URL. A page without an example has no published subpage apart from
 * the front page. Moving up changes no URL below a page without a slug.
 *
 * @param {Object} page   Page from the trash preview.
 * @param {string} policy Trash policy.
 * @return {boolean} Whether a URL changes.
 */
function givesNewUrl( page, policy ) {
	const { example } = page;
	return (
		!! example &&
		( contract.POLICY_REPARENT !== policy || example.from !== example.to )
	);
}

/**
 * Checks whether a subpage of the selected pages can get a new URL. Pages past
 * the preview's limit aren't described, so any of them can have one.
 *
 * @param {Object} preview Trash preview.
 * @param {string} policy  Trash policy.
 * @return {boolean} Whether a URL can change.
 */
export function someUrlChanges( preview, policy ) {
	return (
		preview.more > 0 ||
		preview.pages.some( ( page ) => givesNewUrl( page, policy ) )
	);
}

/**
 * Checks whether every counted subpage stays out of the Trash although the
 * policy trashes subpages.
 *
 * @param {Object} preview Trash preview.
 * @param {string} policy  Trash policy.
 * @return {boolean} Whether none is trashed or moved.
 */
function allStay( preview, policy ) {
	return (
		contract.POLICY_TRASH_CHILDREN === policy &&
		! preview.total.capped &&
		preview.total.staying === preview.total.count &&
		preview.pages.every( ( page ) => false === page.fallback )
	);
}

/**
 * Returns the sentence with the number of subpages that aren't selected
 * themselves.
 *
 * @param {number}  count  Number of subpages at every level.
 * @param {boolean} capped Whether there are more than counted.
 * @return {string} Sentence.
 */
function othersSentence( count, capped ) {
	return sprintf(
		/* translators: %s: number of subpages of the selected pages, without the selected ones, such as 19 or 1,000+. */
		_n(
			'Apart from the selected pages, that’s %s subpage.',
			'Apart from the selected pages, that’s %s subpages.',
			count,
			'kiln-hierarchy-guard'
		),
		formatCount( count, capped )
	);
}

/**
 * Returns the sentence about selected pages with too many subpages to trash.
 *
 * @param {Object} preview Trash preview.
 * @param {string} policy  Trash policy.
 * @param {number} cap     Count cap.
 * @return {string} Sentence, or an empty string when it doesn't apply.
 */
export function bulkFallbackSentence( preview, policy, cap ) {
	// Pages past the preview's limit aren't described, so any of them can have too many.
	const possible =
		preview.more > 0 ||
		preview.pages.some( ( page ) => false !== page.fallback );
	if ( contract.POLICY_TRASH_CHILDREN !== policy || ! possible ) {
		return '';
	}
	return sprintf(
		/* translators: %s: the most subpages trashed together with a page, such as 1,000; "they" are the page's subpages. */
		_n(
			'If a page has more than %s subpage, they move up one level instead.',
			'If a page has more than %s subpages, they move up one level instead.',
			cap,
			'kiln-hierarchy-guard'
		),
		formatCount( cap )
	);
}

/**
 * Returns the label of a policy in the trash dialog.
 *
 * @param {string}      policy Trash policy.
 * @param {Object|null} page   The page, or null for several pages.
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
			0 === trashedCount( page )
				? printed( contract.POLICY_TRASH_CHILDREN ).label
				: sprintf(
						/* translators: %s: number of subpages at every level. */
						_n(
							'Trash its %s subpage too',
							'Trash all %s subpages too',
							trashedCount( page ),
							'kiln-hierarchy-guard'
						),
						formatCount(
							trashedCount( page ),
							page.descendants.capped
						)
					),
		[ contract.POLICY_KEEP ]: () => printed( contract.POLICY_KEEP ).label,
	};
	return byPolicy( labels, policy )();
}

/**
 * Returns the description of a policy in the trash dialog. It may contain the
 * placeholders <from /> and <to /> for URLs.
 *
 * @param {string}      policy Trash policy.
 * @param {Object|null} page   The page, or null for several pages.
 * @param {number}      cap    Count cap.
 * @param {string}      front  Result of frontPlace().
 * @return {string} Description, or an empty string.
 */
export function optionDescription( policy, page, cap, front = '' ) {
	const urls = contract.POLICY_TRASH_CHILDREN !== policy;
	if ( urls && [ 'alone', 'none' ].includes( front ) ) {
		return '';
	}
	const description = page
		? byPolicy( pageDescriptions( page, cap ), policy )()
		: printed( policy ).description;
	return urls && description && 'beside' === front
		? description + ' ' + frontUrlSentence()
		: description;
}

/**
 * Returns the sentence saying that the front page keeps its URL.
 *
 * @return {string} Sentence.
 */
function frontUrlSentence() {
	return __( 'The front page’s URL stays the same.', 'kiln-hierarchy-guard' );
}

/**
 * Returns the descriptions of the policies for one page. Those about URLs are
 * empty when no URL changes. The one for trashing the subpages is empty when none
 * of them is trashed.
 *
 * @param {Object} page Page from the trash preview.
 * @param {number} cap  Count cap.
 * @return {Object<string, () => string>} Functions that return a description, keyed by policy.
 */
function pageDescriptions( page, cap ) {
	// Return the sentences without storing them in variables first, so that the
	// minifier keeps the translator comments.
	return {
		[ contract.POLICY_REPARENT ]: () =>
			givesNewUrl( page, contract.POLICY_REPARENT )
				? /* translators: "Their" are the subpages; <from /> and <to /> are replaced by URLs. */
					__(
						'Their URLs change, for example <from /> becomes <to />.',
						'kiln-hierarchy-guard'
					)
				: '',
		[ contract.POLICY_TRASH_CHILDREN ]: () => {
			if ( true === page.fallback ) {
				return sprintf(
					/* translators: %s: the most subpages trashed together with a page, such as 1,000. */
					__(
						'Not available: there are more than %s.',
						'kiln-hierarchy-guard'
					),
					formatCount( cap )
				);
			}
			const count = trashedCount( page );
			return 0 === count ? '' : restoreSentence( page, count );
		},
		[ contract.POLICY_KEEP ]: () =>
			givesNewUrl( page, contract.POLICY_KEEP )
				? /* translators: "Their" and "them" are the subpages; <from /> and <to /> are replaced by URLs. */
					__(
						'Their URLs change until you move them, for example <from /> becomes <to />.',
						'kiln-hierarchy-guard'
					)
				: '',
	};
}

/**
 * Returns the note that the user can't move or trash some of the subpages.
 *
 * @param {string} policy Trash policy.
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
 * Returns the error displayed when the subpages couldn't be loaded, with what
 * happens on continuing.
 *
 * @param {string}  policy Trash policy.
 * @param {boolean} capped Whether the row has more direct subpages than the cap.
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
 * Returns whether a new slug or parent of a page changes the URL of a subpage.
 *
 * @param {number}           count  Number of subpages at all levels.
 * @param {boolean}          capped Whether there are more than counted.
 * @param {string|undefined} front  Whether the page is the front page or above it; see saveWarning().
 * @return {boolean} False without subpages, or when the front page is the only one.
 */
export function subpageUrlsChange( count, capped, front ) {
	return count > ( contract.FRONT_BELOW === front && ! capped ? 1 : 0 );
}

/**
 * Returns the warning before a save changes subpage URLs.
 *
 * @param {number}  count              Number of subpages at all levels.
 * @param {boolean} capped             Whether there are more than counted.
 * @param {Object}  redirects          Redirect settings.
 * @param {boolean} redirects.served   Whether old URLs are redirected.
 * @param {boolean} redirects.recorded Whether old URLs are recorded.
 * @param {string}  front              Whether the page is the front page or above it: a FRONT_ value of the contract, or an empty string.
 * @param {boolean} subpagesOnly       Whether the page itself has no public URL.
 * @return {string} Sentences.
 */
export function saveWarning(
	count,
	capped,
	redirects,
	front = '',
	subpagesOnly = false
) {
	const below = subpagesOnly || contract.FRONT_SELF === front;
	const one = below && ! subpagesOnly && ! capped && 1 === count;
	return [
		below
			? subpagesWarning( count, capped, subpagesOnly )
			: quickEditWarning( count, capped ),
		afterSaveSentence( redirects, one ),
		contract.FRONT_BELOW === front && frontUrlSentence(),
	]
		.filter( Boolean )
		.join( ' ' );
}

/**
 * Returns the warning that a save changes only the URLs of a page's subpages,
 * because the page is the front page or has no public URL.
 *
 * @param {number}  count        Number of subpages at all levels.
 * @param {boolean} capped       Whether there are more than counted.
 * @param {boolean} subpagesOnly Whether the page itself has no public URL.
 * @return {string} Sentence.
 */
function subpagesWarning( count, capped, subpagesOnly ) {
	if ( subpagesOnly ) {
		/* translators: "Its" is the page's. */
		return __(
			'Saving will change the URLs of its published subpages.',
			'kiln-hierarchy-guard'
		);
	}
	return sprintf(
		/* translators: %s: number of subpages, such as 12 or 1,000+. "Its" is the page's. */
		_n(
			'Saving will change the URL of its %s subpage.',
			'Saving will change the URLs of its %s subpages.',
			count,
			'kiln-hierarchy-guard'
		),
		formatCount( count, capped )
	);
}

/**
 * Returns what happens to the old URLs after a save.
 *
 * @param {Object}  redirects          Redirect settings.
 * @param {boolean} redirects.served   Whether old URLs are redirected.
 * @param {boolean} redirects.recorded Whether old URLs are recorded.
 * @param {boolean} one                Whether only one URL changes.
 * @return {string} Sentence.
 */
function afterSaveSentence( { served, recorded = true }, one ) {
	if ( ! recorded ) {
		return one
			? __(
					'Links to the old URL may stop working.',
					'kiln-hierarchy-guard'
				)
			: __(
					'Links to the old URLs may stop working.',
					'kiln-hierarchy-guard'
				);
	}
	if ( ! served ) {
		return __(
			'After you save, you’ll get a list of the redirects to add.',
			'kiln-hierarchy-guard'
		);
	}
	return one
		? __(
				'The old URL will redirect to the new one.',
				'kiln-hierarchy-guard'
			)
		: __(
				'The old URLs will redirect to the new ones.',
				'kiln-hierarchy-guard'
			);
}

/**
 * Returns the classic editor's confirmation before a save changes subpage URLs.
 *
 * @param {number}                               count        Number of subpages at all levels.
 * @param {boolean}                              capped       Whether there are more than counted.
 * @param {{served: boolean, recorded: boolean}} redirects    Whether old URLs are redirected and recorded.
 * @param {string}                               front        Whether the page is the front page or above it; see saveWarning().
 * @param {boolean}                              subpagesOnly Whether the page itself has no public URL.
 * @return {string} Question.
 */
export function classicConfirm(
	count,
	capped,
	redirects,
	front = '',
	subpagesOnly = false
) {
	return (
		saveWarning( count, capped, redirects, front, subpagesOnly ) +
		' ' +
		__( 'Continue?', 'kiln-hierarchy-guard' )
	);
}

/**
 * Returns the warning that a save changes the URLs of a page and its subpages.
 *
 * @param {number}  count  Number of subpages at all levels.
 * @param {boolean} capped Whether there are more than counted.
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
 * Returns the Bulk Edit warning for a new parent.
 *
 * @param {number}                               pages        Number of moved pages with subpages whose URLs change.
 * @param {{served: boolean, recorded: boolean}} redirects    Whether old URLs are redirected and recorded.
 * @param {boolean}                              front        Whether the front page is one of the moved pages or below one.
 * @param {boolean}                              subpagesOnly Whether none of the moved pages gets a new public URL itself.
 * @return {string} Warning.
 */
export function bulkEditWarning(
	pages,
	redirects,
	front = false,
	subpagesOnly = false
) {
	return [
		subpagesOnly
			? sprintf(
					/* translators: %s: number of the moved pages that have subpages. */
					_n(
						'Saving will change the URLs of the subpages under %s of the pages you’re moving.',
						'Saving will change the URLs of the subpages under %s of the pages you’re moving.',
						pages,
						'kiln-hierarchy-guard'
					),
					formatCount( pages )
				)
			: sprintf(
					/* translators: %s: number of the moved pages that have subpages. */
					_n(
						'Saving will change the URLs of the pages you’re moving, and of the subpages under %s of them.',
						'Saving will change the URLs of the pages you’re moving, and of the subpages under %s of them.',
						pages,
						'kiln-hierarchy-guard'
					),
					formatCount( pages )
				),
		afterSaveSentence( redirects, false ),
		front && frontUrlSentence(),
	]
		.filter( Boolean )
		.join( ' ' );
}

/**
 * Returns the label of the CSV button. It contains the redirect plugin's name
 * when the file is in that plugin's format.
 *
 * @param {(Object|null)} provider Detected redirect plugin.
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
 * Returns the notes about importing the CSV into the detected redirect plugin.
 *
 * @param {(Object|null)} provider Detected redirect plugin.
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
 * Returns the import notes to display. Empty when there are no redirects.
 *
 * @param {Object}        data     Page of redirects.
 * @param {(Object|null)} provider Detected redirect plugin.
 * @return {string[]} Sentences.
 */
export function shownImportNotes( data, provider ) {
	return data.total > 0 ? importNotes( provider ) : [];
}

/**
 * Returns the reason why an old URL has no new one. An unknown reason is logged
 * in development builds.
 *
 * @param {Object}  row   Unresolved URL from the REST route.
 * @param {boolean} lower Whether to write "trash" in lower case, as the block editor does.
 * @return {string} Sentence.
 */
export function unresolvedSentence( row, lower = false ) {
	const old = decodePath( row.old );
	switch ( row.reason ) {
		case contract.REASON_TRASH:
			return lower
				? sprintf(
						/* translators: %s: an old URL. */
						__(
							'%s is in the trash, so it has no new URL.',
							'kiln-hierarchy-guard'
						),
						old
					)
				: sprintf(
						/* translators: %s: an old URL. */
						__(
							'%s is in the Trash, so it has no new URL.',
							'kiln-hierarchy-guard'
						),
						old
					);
		case contract.REASON_IN_USE:
			return sprintf(
				/* translators: %s: an old URL. */
				__(
					'%s shows other content now, so it needs no redirect.',
					'kiln-hierarchy-guard'
				),
				old
			);
		case contract.REASON_UNPUBLISHED:
			return sprintf(
				/* translators: %s: an old URL. */
				__(
					'%s leads to a page that isn’t published.',
					'kiln-hierarchy-guard'
				),
				old
			);
		case contract.REASON_NONE:
			return noNewUrl( old );
	}
	// Removed from the production build.
	if ( globalThis.SCRIPT_DEBUG ) {
		// eslint-disable-next-line no-console
		console.warn(
			`Hierarchy Guard has no sentence for the reason "${ row.reason }".`
		);
	}
	return noNewUrl( old );
}

/**
 * Returns the sentence for an old URL without a new one.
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
 * Returns the confirmation of "Copy as text".
 *
 * @param {number}  count  Number of redirects copied.
 * @param {boolean} capped Whether there are more than copied.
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
 * Returns redirects as plain text, one "old new" pair per line.
 *
 * @param {Array<{old: string, new: string}>} pairs Redirects.
 * @return {string} Text.
 */
export function pairsText( pairs ) {
	return pairs.map( ( pair ) => pair.old + ' ' + pair.new ).join( '\n' );
}

/**
 * Returns the label of a Tree view toggle, such as "Show the subpages of
 * “About”".
 *
 * @param {boolean} open  Whether the subpages are displayed.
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
 * Returns the label of a "Show more" button, such as "Show more subpages of
 * “About”".
 *
 * @param {string} title Title of the parent page.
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
 * Returns the label of a "Try again" button, such as "Try again loading
 * subpages of “About”".
 *
 * @param {string} title Title of the parent page.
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
 * Returns the text of a "Show more" row, such as "50 of 128 subpages shown".
 *
 * @param {number}  shown  Number of subpages displayed.
 * @param {number}  total  Total number of subpages, up to the cap.
 * @param {boolean} capped Whether there are more than the cap.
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
 * Returns the text of the row that is displayed when a page has more subpages
 * than the cap.
 *
 * @param {number} cap Maximum number of subpages displayed.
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
 * Returns the row actions and labels of a loaded subpage, worded like core's
 * rows.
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
		// Same text as in WordPress 7.1.
		noTitle: __( 'no title', 'kiln-hierarchy-guard' ),
	};
}

/**
 * Returns the screen reader text of a loaded subpage's Comments cell, worded
 * like core's.
 *
 * @param {number} approved Number of approved comments.
 * @param {number} pending  Number of pending comments.
 * @return {{approved: string, pending: string}} Text for each count.
 */
export function commentLabels( approved, pending ) {
	const none = __( 'No comments', 'kiln-hierarchy-guard' );
	if ( ! approved && ! pending ) {
		return { approved: none, pending: none };
	}
	if ( ! pending ) {
		return {
			approved: sprintf(
				/* translators: %s: number of comments. */
				_n(
					'%s comment',
					'%s comments',
					approved,
					'kiln-hierarchy-guard'
				),
				formatCount( approved )
			),
			pending: __( 'No pending comments', 'kiln-hierarchy-guard' ),
		};
	}
	return {
		approved: approved
			? sprintf(
					/* translators: %s: number of comments. */
					_n(
						'%s approved comment',
						'%s approved comments',
						approved,
						'kiln-hierarchy-guard'
					),
					formatCount( approved )
				)
			: __( 'No approved comments', 'kiln-hierarchy-guard' ),
		pending: sprintf(
			/* translators: %s: number of comments. */
			_n(
				'%s pending comment',
				'%s pending comments',
				pending,
				'kiln-hierarchy-guard'
			),
			formatCount( pending )
		),
	};
}

/**
 * Returns the label of a count link, such as "3 subpages: view all pages under
 * “About”". It starts with the link's text.
 *
 * @param {number}  count  Number of subpages.
 * @param {boolean} capped Whether there are more than counted.
 * @param {string}  title  Page title.
 * @return {string} Label.
 */
export function viewSubpagesLabel( count, capped, title ) {
	return sprintf(
		/* translators: 1: number of subpages, such as 3 or 1,000+, 2: page title. */
		_n(
			'%1$s subpage: view all pages under “%2$s”',
			'%1$s subpages: view all pages under “%2$s”',
			count,
			'kiln-hierarchy-guard'
		),
		formatCount( count, capped ),
		title
	);
}

/**
 * Returns the description of a loaded subpage, such as "Child of About".
 *
 * @param {string} title Title of the parent page.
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
 * Returns the edit lock notice, such as "Priya is currently editing".
 *
 * @param {string} name Name of the user who is editing.
 * @return {string} Notice.
 */
export function lockedLabel( name ) {
	return sprintf(
		/* translators: %s: user's display name. */
		__( '%s is currently editing', 'kiln-hierarchy-guard' ),
		name
	);
}
