/**
 * Tests for the texts.
 */
import { resetLocaleData, setLocaleData } from '@wordpress/i18n';
import { beforeAll, describe, expect, it, vi } from 'vitest';
import config from '../config';
import contract from '../contract.json';
import {
	bulkEditWarning,
	bulkSentence,
	classicConfirm,
	copiedSentence,
	countsLine,
	csvLabel,
	deniedSentence,
	dialogTitle,
	formatCount,
	importNotes,
	initialSentence,
	optionDescription,
	optionLabel,
	pairsText,
	previewError,
	quickEditWarning,
	saveWarning,
	shownImportNotes,
	specialSentence,
	subpagesLabel,
	trashSentence,
	treeCappedSentence,
	treeRowLabels,
	treeShownLine,
	treeToggleLabel,
	unresolvedSentence,
	viewAllLabel,
	viewSubpagesLabel,
} from '../copy';

const team = {
	title: 'Team',
	path: '/studio/team/',
	policy: 'reparent',
	children: 2,
	descendants: { count: 3, capped: false },
	fallback: false,
	to: { id: 7, title: 'Studio' },
	example: {
		from: '/studio/team/ada/',
		to: '/studio/ada/',
		kept: '/studio/team__trashed/ada/',
		direct: true,
	},
	denied: false,
	denied_trash: false,
};

/**
 * Returns the policy labels and descriptions in the format of
 * Settings::policy_copy().
 *
 * @param {boolean} urls Whether the site uses pretty permalinks.
 * @return {Object} Labels and descriptions, keyed by policy.
 */
const printedCopy = ( urls ) => ( {
	reparent: {
		label: 'Move subpages up one level',
		description: urls ? 'Their URLs change.' : '',
	},
	trash_children: {
		label: 'Trash subpages too',
		description:
			'Restoring their parent restores them with their original status.',
	},
	keep: {
		label: 'Leave subpages where they are',
		description: urls ? 'Their URLs change until you move them.' : '',
	},
} );

beforeAll( () => {
	// Use the same number format on every machine.
	config.locale = 'en-US';
	// Default count cap.
	config.cap = 1000;
	config.policyCopy = printedCopy( true );
} );

describe( 'counts', () => {
	it( 'formats a capped count with a plus', () => {
		expect( formatCount( 1000, true ) ).toBe( '1,000+' );
		expect( formatCount( 3 ) ).toBe( '3' );
	} );

	it( 'labels subpages in the singular and the plural', () => {
		expect( subpagesLabel( 1 ) ).toBe( '1 subpage' );
		expect( subpagesLabel( 1000, true ) ).toBe( '1,000+ subpages' );
		expect( viewAllLabel( 12, false ) ).toBe(
			'View all 12 subpages in the list'
		);
		expect( viewAllLabel( 1, false ) ).toBe(
			'View all 1 subpage in the list'
		);
	} );

	it( 'groups thousands in every locale, as PHP does', () => {
		try {
			config.locale = 'es-ES';
			expect( formatCount( 1000 ) ).toBe( '1.000' );
			// Not a valid language tag, so the language and region are used.
			config.locale = 'es-ES-ao90';
			expect( formatCount( 1000 ) ).toBe( '1.000' );
			// PHP writes Western digits in every locale.
			for ( const locale of [ 'fa-IR', 'bn-BD', 'mr-IN' ] ) {
				config.locale = locale;
				expect( formatCount( 1234 ), `${ locale }` ).toBe( '1,234' );
			}
		} finally {
			config.locale = 'en-US';
		}
	} );

	it( 'says how many subpages sit directly below and at every level', () => {
		expect(
			countsLine( {
				children_total: 4,
				children_capped: false,
				descendants: { count: 12, capped: false },
			} )
		).toBe( '4 direct · 12 in total' );
	} );
} );

describe( 'the trash dialog', () => {
	it( 'knows its title when the link is clicked', () => {
		expect( dialogTitle( 1 ) ).toBe( 'Move this page to the Trash?' );
		expect( dialogTitle( 3 ) ).toBe( 'Move 3 pages to the Trash?' );
	} );

	it( 'says something useful before the subpages are checked', () => {
		expect(
			initialSentence( 'Team', 2, false, 'reparent', 1000, true )
		).toBe(
			'“Team” has 2 subpages. The subpages move up one level and get new URLs.'
		);
	} );

	it( 'names what each number counts', () => {
		expect( trashSentence( team, 'reparent', 1000, true ) ).toBe(
			'“Team” has 2 subpages directly under it, 3 in all. They’ll move up under “Studio” and get new URLs.'
		);
		expect( optionLabel( 'trash_children', team ) ).toBe(
			'Trash all 3 subpages too'
		);
	} );

	it( 'names no new URL when moving up changes none', () => {
		const same = {
			...team,
			example: {
				from: '/studio/ada/',
				to: '/studio/ada/',
				kept: '/studio/__trashed/ada/',
				direct: true,
			},
		};
		const sentence = ( policy, page ) =>
			trashSentence( page, policy, 1000, true );
		expect( sentence( 'reparent', same ) ).toBe(
			'“Team” has 2 subpages directly under it, 3 in all. They’ll move up under “Studio”.'
		);
		expect( sentence( 'reparent', { ...same, to: null } ) ).toBe(
			'“Team” has 2 subpages directly under it, 3 in all. They’ll become top-level pages.'
		);
		expect( sentence( 'reparent', { ...same, front: true } ) ).toBe(
			'“Team” has 2 subpages directly under it, 3 in all. They’ll move up under “Studio”.'
		);
		expect( sentence( 'keep', same ) ).toBe( sentence( 'keep', team ) );
		expect( optionDescription( 'reparent', same, 1000 ) ).toBe( '' );
		expect( optionDescription( 'keep', same, 1000 ) ).toBe(
			optionDescription( 'keep', team, 1000 )
		);
	} );

	it( 'leaves out the total when every subpage sits directly below', () => {
		expect(
			trashSentence(
				{
					...team,
					children: 1,
					descendants: { count: 1, capped: false },
				},
				'reparent',
				1000,
				true
			)
		).toBe(
			'“Team” has 1 subpage. It’ll move up under “Studio” and get a new URL.'
		);
	} );

	it( 'says when the subpages become top-level pages', () => {
		expect(
			trashSentence( { ...team, to: null }, 'reparent', 1000, true )
		).toBe(
			'“Team” has 2 subpages directly under it, 3 in all. They’ll become top-level pages and get new URLs.'
		);
	} );

	it( 'describes trashing the subpages too, and the fallback past the cap', () => {
		expect( trashSentence( team, 'trash_children', 1000, true ) ).toBe(
			'“Team” has 2 subpages directly under it, 3 in all. They go to the Trash too. Restoring “Team” restores them with their original status.'
		);
		expect(
			trashSentence(
				{ ...team, fallback: true },
				'trash_children',
				1000,
				true
			)
		).toBe(
			'“Team” has 2 subpages directly under it, 3 in all. There are more than 1,000, so they’ll move up one level instead of going to the Trash.'
		);
	} );

	it( 'leaves the front page and posts page out of what goes to the Trash', () => {
		expect( optionLabel( 'trash_children', { ...team, staying: 1 } ) ).toBe(
			'Trash all 2 subpages too'
		);
		const none = { ...team, staying: 3 };
		expect( optionLabel( 'trash_children', none ) ).toBe(
			'Trash subpages too'
		);
		expect( trashSentence( none, 'trash_children', 1000, true ) ).toBe(
			'“Team” has 2 subpages directly under it, 3 in all.'
		);
		expect( optionDescription( 'trash_children', none, 1000 ) ).toBe( '' );
	} );

	it( 'says how many of the subpages go to the Trash when some stay', () => {
		const one = { ...team, staying: 2 };
		expect( trashSentence( one, 'trash_children', 1000, true ) ).toBe(
			'“Team” has 2 subpages directly under it, 3 in all. 1 of them goes to the Trash too. Restoring “Team” restores it with its original status.'
		);
		expect(
			trashSentence(
				{ ...team, staying: 1 },
				'trash_children',
				1000,
				true
			)
		).toBe(
			'“Team” has 2 subpages directly under it, 3 in all. 2 of them go to the Trash too. Restoring “Team” restores them with their original status.'
		);
		expect( optionDescription( 'trash_children', one, 1000 ) ).toBe(
			'Restoring “Team” restores it with its original status.'
		);
	} );

	it.each( [
		[ 'front', 'the front page' ],
		[ 'posts', 'the posts page' ],
		[ 'privacy', 'the privacy policy page' ],
	] )(
		'says why the only subpage stays out of the Trash: %s',
		( only, name ) => {
			const page = {
				...team,
				children: 1,
				descendants: { count: 1, capped: false },
				staying: 1,
				only,
			};
			expect( trashSentence( page, 'trash_children', 1000, true ) ).toBe(
				`“Team” has 1 subpage. That subpage is ${ name }, so it stays out of the Trash.`
			);
			expect( trashSentence( page, 'keep', 1000, false ) ).toBe(
				'“Team” has 1 subpage. It stays where it is.'
			);
		}
	);

	it( 'names the pages that never go to the Trash with their parent', () => {
		expect( specialSentence() ).toBe(
			'The front page, posts page and privacy policy page don’t go to the Trash with their parent.'
		);
	} );

	it( 'shows a capped direct count with a plus', () => {
		expect(
			initialSentence(
				'Team',
				1000,
				true,
				'reparent',
				1000,
				true
			).startsWith( '“Team” has 1,000+ subpages.' )
		).toBe( true );
		expect(
			trashSentence(
				{
					...team,
					children: 1000,
					descendants: { count: 1000, capped: true },
				},
				'reparent',
				1000,
				true
			)
		).toContain( '“Team” has 1,000+ subpages.' );
	} );

	it( 'shows the URL a kept subpage gets', () => {
		expect( optionDescription( 'keep', team, 1000 ) ).toBe(
			'Their URLs change until you move them, for example <from /> becomes <to />.'
		);
	} );

	it( 'sums a bulk selection, counting pages it did not preview', () => {
		expect(
			bulkSentence(
				{
					pages: [ team, team ],
					total: { count: 19, capped: false },
					more: 0,
				},
				'reparent',
				3,
				1000,
				true
			)
		).toBe(
			'3 of the selected pages have subpages. Apart from the selected pages, that’s 19 subpages. The subpages move up one level and get new URLs.'
		);
		expect(
			bulkSentence(
				{
					pages: [ team, { ...team, fallback: null } ],
					total: { count: 1000, capped: true },
					more: 0,
				},
				'trash_children',
				2,
				1000,
				true
			)
		).toBe(
			'2 of the selected pages have subpages. Apart from the selected pages, that’s 1,000+ subpages. The subpages go to the Trash too. Restoring their parent restores them with their original status. If a page has more than 1,000 subpages, they move up one level instead.'
		);
		// The noun agrees with the cap, which can be filtered.
		expect(
			bulkSentence(
				{
					pages: [ team, { ...team, fallback: null } ],
					total: { count: 1, capped: true },
					more: 0,
				},
				'trash_children',
				2,
				1,
				true
			)
		).toContain(
			'If a page has more than 1 subpage, they move up one level instead.'
		);
	} );

	it( 'counts the subpages of a bulk selection that aren’t selected themselves', () => {
		const sentence = ( count ) =>
			bulkSentence(
				{
					pages: [ team, { ...team, fallback: null } ],
					total: { count, capped: false },
					more: 0,
				},
				'trash_children',
				2,
				1000,
				true
			);
		expect( sentence( 1 ) ).toContain(
			'2 of the selected pages have subpages. Apart from the selected pages, that’s 1 subpage. The subpages go to the Trash too.'
		);
		expect( sentence( 0 ) ).toBe(
			'2 of the selected pages have subpages. All of their subpages are selected too.'
		);
	} );

	it( 'counts the subpages of pages past the preview’s limit', () => {
		const sentence = ( total, pages = [ team ] ) =>
			bulkSentence(
				{ pages, total, more: 10 },
				'trash_children',
				60,
				1000,
				true
			);
		const moved =
			'If a page has more than 1,000 subpages, they move up one level instead.';
		expect( sentence( { count: 5, capped: false } ) ).toBe(
			'60 of the selected pages have subpages. Apart from the selected pages, that’s 5 subpages. The subpages go to the Trash too. Restoring their parent restores them with their original status. ' +
				moved,
			'The total doesn’t count selected subpages, but the limit does.'
		);
		expect( sentence( { count: 0, capped: false }, [] ) ).toBe(
			'60 of the selected pages have subpages. All of their subpages are selected too.'
		);
		const many = sentence( { count: 1000, capped: true } );
		expect( many ).toContain( 'that’s 1,000+ subpages.' );
		expect(
			many,
			'One of the pages past the limit can have too many.'
		).toContain( moved );
	} );

	it( 'doesn’t say that a bulk selection’s subpages go to the Trash when all of them stay', () => {
		const sentence = ( total, fields = {}, policy = 'trash_children' ) =>
			bulkSentence(
				{
					pages: [ team, { ...team, ...fields } ],
					total: { count: 2, capped: false, ...total },
					more: 0,
				},
				policy,
				2,
				1000,
				true
			);
		const head =
			'2 of the selected pages have subpages. Apart from the selected pages, that’s 2 subpages.';
		const trashed = head + ' The subpages go to the Trash too.';
		expect( sentence( { staying: 2 } ) ).toBe( head );
		expect( sentence( { staying: 1 } ) ).toContain( trashed );
		expect( sentence( { staying: 2, capped: true } ) ).toContain(
			'The subpages go to the Trash too.'
		);
		expect(
			sentence( { staying: 2 }, { fallback: true } ),
			'Too many to trash, so they move up.'
		).toContain( trashed );
		expect( sentence( { staying: 2 }, {}, 'keep' ) ).toContain(
			'The subpages stay where they are'
		);
	} );

	it( 'doesn’t say that the front page’s URL changes', () => {
		const front = {
			...team,
			children: 1,
			descendants: { count: 1, capped: false },
			example: null,
			only: 'front',
			front: true,
		};
		expect( trashSentence( front, 'keep', 1000, true ) ).toBe(
			'“Team” has 1 subpage. It stays where it is.'
		);
		expect( trashSentence( front, 'reparent', 1000, true ) ).toBe(
			'“Team” has 1 subpage. It’ll move up under “Studio”.'
		);
		expect(
			trashSentence( { ...front, to: null }, 'reparent', 1000, true )
		).toBe( '“Team” has 1 subpage. It’ll become a top-level page.' );
		expect( optionDescription( 'keep', front, 1000 ) ).toBe( '' );
		expect( optionDescription( 'reparent', front, 1000 ) ).toBe( '' );

		const posts = {
			...front,
			only: 'posts',
			front: false,
			example: team.example,
		};
		expect( trashSentence( posts, 'keep', 1000, true ) ).toBe(
			'“Team” has 1 subpage. It stays where it is, and its URL changes until you move it.'
		);
	} );

	it( 'names no URL when none of the subpages is published, apart from the front page', () => {
		const draft = {
			...team,
			children: 1,
			descendants: { count: 1, capped: false },
			example: null,
			only: null,
			front: false,
		};
		expect( trashSentence( draft, 'keep', 1000, true ) ).toBe(
			'“Team” has 1 subpage. It stays where it is.'
		);
		expect( trashSentence( draft, 'reparent', 1000, true ) ).toBe(
			'“Team” has 1 subpage. It’ll move up under “Studio”.'
		);
		expect(
			trashSentence(
				{
					...draft,
					children: 2,
					descendants: { count: 2, capped: false },
					front: true,
				},
				'keep',
				1000,
				true
			),
			'The front page and a draft.'
		).toBe( '“Team” has 2 subpages. They stay where they are.' );
		expect( optionDescription( 'keep', draft, 1000 ) ).toBe( '' );
		expect( optionDescription( 'reparent', draft, 1000 ) ).toBe( '' );
	} );

	it( 'names no URL for several pages when none of their subpages is published', () => {
		const draft = { ...team, example: null };
		const sentence = ( pages, more, policy = 'keep' ) =>
			bulkSentence(
				{ pages, total: { count: 4, capped: false }, more },
				policy,
				2,
				1000,
				true
			);
		expect( sentence( [ draft, draft ], 0 ) ).toMatch(
			/ The subpages stay where they are\.$/
		);
		expect( sentence( [ draft, draft ], 0, 'reparent' ) ).toMatch(
			/ The subpages move up one level\.$/
		);
		expect( sentence( [ draft, team ], 0 ) ).toContain(
			'their URLs change until you move them'
		);
		expect(
			sentence( [ draft, draft ], 1 ),
			'Pages past the preview’s limit.'
		).toContain( 'their URLs change until you move them' );
	} );

	it( 'adds to the options’ descriptions that the front page keeps its URL', () => {
		const kept = ' The front page’s URL stays the same.';
		const beside = ( policy, page ) =>
			optionDescription( policy, page, 1000, 'beside' );
		expect( beside( 'reparent', team ) ).toBe(
			'Their URLs change, for example <from /> becomes <to />.' + kept
		);
		expect( beside( 'keep', team ) ).toBe(
			'Their URLs change until you move them, for example <from /> becomes <to />.' +
				kept
		);
		expect(
			beside( 'reparent', { ...team, example: null } ),
			'Only drafts next to it.'
		).toBe( '' );
		expect( beside( 'keep', null ), 'Several pages.' ).toBe(
			'Their URLs change until you move them.' + kept
		);
		expect( beside( 'trash_children', team ), 'Not about URLs.' ).toBe(
			optionDescription( 'trash_children', team, 1000 )
		);
	} );

	it( 'has no description about URLs when the front page is the only subpage', () => {
		const alone = ( policy, page ) =>
			optionDescription( policy, page, 1000, 'alone' );
		const above = { ...team, children: 1, only: 'front', example: null };
		expect( alone( 'reparent', above ) ).toBe( '' );
		expect( alone( 'keep', above ) ).toBe( '' );
		expect( alone( 'reparent', null ), 'Several pages.' ).toBe( '' );
		expect( alone( 'trash_children', team ) ).toBe(
			optionDescription( 'trash_children', team, 1000 )
		);
		expect(
			optionDescription( 'reparent', above, 1000 ),
			'The front page is a draft with subpages.'
		).toBe( '' );
	} );

	it( 'says that the front page keeps its URL next to other subpages', () => {
		const page = { ...team, front: true, only: null };
		const head = '“Team” has 2 subpages directly under it, 3 in all. ';
		expect( trashSentence( page, 'keep', 1000, true ) ).toBe(
			head +
				'They stay where they are. Their URLs change until you move them, except the front page’s.'
		);
		expect( trashSentence( page, 'reparent', 1000, true ) ).toBe(
			head +
				'They’ll move up under “Studio”. Their URLs change, except the front page’s.'
		);
		expect(
			trashSentence( { ...page, to: null }, 'reparent', 1000, true )
		).toBe(
			head +
				'They’ll become top-level pages. Their URLs change, except the front page’s.'
		);
		expect(
			trashSentence( page, 'keep', 1000, false ),
			'With Plain permalinks.'
		).toBe( head + 'They stay where they are.' );
		expect( trashSentence( page, 'reparent', 1000, false ) ).toBe(
			head + 'They’ll move up under “Studio”.'
		);
	} );

	it( 'says that the URLs below the front page change when it is the only subpage', () => {
		const page = {
			...team,
			children: 1,
			front: true,
			only: 'front',
			example: { ...team.example, direct: false },
		};
		const head = '“Team” has 1 subpage directly under it, 3 in all. ';
		expect( trashSentence( page, 'keep', 1000, true ) ).toBe(
			head +
				'It stays where it is, but the URLs of its subpages change until you move it.'
		);
		expect( trashSentence( page, 'reparent', 1000, true ) ).toBe(
			head +
				'It’ll move up under “Studio”, and its subpages get new URLs.'
		);
		expect(
			trashSentence( { ...page, to: null }, 'reparent', 1000, true )
		).toBe(
			head +
				'It’ll become a top-level page, and its subpages get new URLs.'
		);
		expect( trashSentence( page, 'keep', 1000, false ) ).toBe(
			head + 'It stays where it is.'
		);
		expect( trashSentence( page, 'reparent', 1000, false ) ).toBe(
			head + 'It’ll move up under “Studio”.'
		);
		expect(
			trashSentence(
				{ ...page, front: false, example: team.example },
				'keep',
				1000,
				true
			),
			'The front page is a draft.'
		).toBe(
			head +
				'It stays where it is, and its URL changes until you move it.'
		);
		expect(
			trashSentence( { ...page, example: null }, 'keep', 1000, true ),
			'Only drafts below the front page.'
		).toBe( head + 'It stays where it is.' );
		expect(
			trashSentence( { ...page, example: null }, 'reparent', 1000, true )
		).toBe( head + 'It’ll move up under “Studio”.' );
	} );

	it( 'names the URLs of the pages below when no direct subpage is published', () => {
		const example = { ...team.example, direct: false };
		const said = ( page, policy ) =>
			trashSentence(
				{ ...team, ...page, example },
				policy,
				1000,
				true
			).replace( /^.*? in all\. /, '' );
		expect( said( { children: 1 }, 'keep' ) ).toBe(
			'It stays where it is, but the URLs of its subpages change until you move it.'
		);
		expect( said( { children: 1 }, 'reparent' ) ).toBe(
			'It’ll move up under “Studio”, and its subpages get new URLs.'
		);
		expect( said( { children: 1, to: null }, 'reparent' ) ).toBe(
			'It’ll become a top-level page, and its subpages get new URLs.'
		);
		[ false, true ].forEach( ( front ) => {
			expect( said( { front }, 'keep' ) ).toBe(
				'They stay where they are.'
			);
			expect( said( { front }, 'reparent' ) ).toBe(
				'They’ll move up under “Studio”.'
			);
		} );
	} );

	it( 'has words for every policy the contract lists, in every sentence', () => {
		expect( contract.POLICIES ).toEqual( [
			'reparent',
			'trash_children',
			'keep',
		] );
		contract.POLICIES.forEach( ( policy ) => {
			const words = [
				optionLabel( policy, team ),
				optionLabel( policy, null ),
				optionDescription( policy, team, 1000 ),
				optionDescription( policy, null, 1000 ),
				initialSentence( 'Team', 2, false, policy, 1000, true ),
				initialSentence( 'Team', 2, false, policy, 1000, false ),
				trashSentence( team, policy, 1000, true ),
				trashSentence( team, policy, 1000, false ),
				bulkSentence(
					{ pages: [ team ], total: team.descendants, more: 0 },
					policy,
					1,
					1000,
					true
				),
				previewError( policy, false, 1000 ),
			];
			expect( {
				policy,
				empty: words.filter( ( text ) => ! text ),
			} ).toEqual( { policy, empty: [] } );
		} );
	} );

	it( 'fails loudly for a policy it has no words for', () => {
		expect( () => optionLabel( 'delete', team ) ).toThrow();
		expect( () => optionLabel( 'delete', null ) ).toThrow();
		expect( () => optionDescription( 'delete', team, 1000 ) ).toThrow();
		expect( () => optionDescription( 'delete', null, 1000 ) ).toThrow();
		expect( () =>
			initialSentence( 'Team', 2, false, 'delete', 1000, true )
		).toThrow();
		expect( () => trashSentence( team, 'delete', 1000, true ) ).toThrow();
		expect( () => previewError( 'delete', false, 1000 ) ).toThrow();
	} );

	it( 'says what restoring brings back in the words the server prints', () => {
		try {
			config.policyCopy = {
				...printedCopy( true ),
				trash_children: {
					label: 'Trash subpages too',
					description: 'Printed restore words.',
				},
			};
			expect(
				initialSentence(
					'Team',
					2,
					false,
					'trash_children',
					1000,
					true
				)
			).toBe(
				'“Team” has 2 subpages. The subpages go to the Trash too. Printed restore words.'
			);
			expect(
				bulkSentence(
					{
						pages: [ team ],
						total: { count: 3, capped: false },
						more: 0,
					},
					'trash_children',
					1,
					1000,
					true
				)
			).toBe(
				'1 of the selected pages has subpages. Apart from the selected pages, that’s 3 subpages. The subpages go to the Trash too. Printed restore words.'
			);
		} finally {
			config.policyCopy = printedCopy( true );
		}
	} );

	it( 'reads the label and description of a policy for several pages from the server', () => {
		try {
			config.policyCopy = {
				...printedCopy( true ),
				keep: { label: 'Printed label', description: 'Printed words.' },
			};
			expect( optionLabel( 'keep', null ) ).toBe( 'Printed label' );
			expect( optionDescription( 'keep', null, 1000 ) ).toBe(
				'Printed words.'
			);
			expect( optionLabel( 'keep', team ) ).toBe( 'Printed label' );
		} finally {
			config.policyCopy = printedCopy( true );
		}
	} );

	it( 'labels and describes each option like the settings', () => {
		expect( optionLabel( 'reparent', team ) ).toBe(
			'Move the subpages up under “Studio”'
		);
		expect( optionLabel( 'reparent', null ) ).toBe(
			'Move subpages up one level'
		);
		expect( optionLabel( 'keep', null ) ).toBe(
			'Leave subpages where they are'
		);
		expect( optionDescription( 'reparent', team, 1000 ) ).toBe(
			'Their URLs change, for example <from /> becomes <to />.'
		);
		expect(
			optionDescription(
				'trash_children',
				{ ...team, fallback: true },
				1000
			)
		).toBe( 'Not available: there are more than 1,000.' );
	} );

	it( 'says “it” or “them” for the subpages a restore brings back, as many as there are', () => {
		expect(
			optionDescription(
				'trash_children',
				{
					...team,
					title: 'Solo',
					descendants: { count: 1, capped: false },
				},
				1000
			)
		).toBe( 'Restoring “Solo” restores it with its original status.' );
		expect(
			optionDescription(
				'trash_children',
				{ ...team, descendants: { count: 3, capped: false } },
				1000
			)
		).toBe( 'Restoring “Team” restores them with their original status.' );
		expect( optionDescription( 'trash_children', null, 1000 ) ).toBe(
			'Restoring their parent restores them with their original status.'
		);
	} );

	it( 'names no URL under plain permalinks, where none changes', () => {
		expect(
			initialSentence( 'Team', 2, false, 'reparent', 1000, false )
		).toBe( '“Team” has 2 subpages. The subpages move up one level.' );
		expect( initialSentence( 'Team', 2, false, 'keep', 1000, false ) ).toBe(
			'“Team” has 2 subpages. The subpages stay where they are.'
		);
		expect(
			initialSentence( 'Team', 2, false, 'trash_children', 1000, false )
		).toBe(
			'“Team” has 2 subpages. The subpages go to the Trash too. Restoring their parent restores them with their original status.'
		);
		expect( trashSentence( team, 'reparent', 1000, false ) ).toBe(
			'“Team” has 2 subpages directly under it, 3 in all. They’ll move up under “Studio”.'
		);
		expect(
			trashSentence( { ...team, to: null }, 'reparent', 1000, false )
		).toBe(
			'“Team” has 2 subpages directly under it, 3 in all. They’ll become top-level pages.'
		);
		expect( trashSentence( team, 'keep', 1000, false ) ).toBe(
			'“Team” has 2 subpages directly under it, 3 in all. They stay where they are.'
		);
		expect(
			trashSentence(
				{
					...team,
					children: 1,
					descendants: { count: 1, capped: false },
				},
				'keep',
				1000,
				false
			)
		).toBe( '“Team” has 1 subpage. It stays where it is.' );
		expect(
			bulkSentence(
				{
					pages: [ team, team ],
					total: { count: 19, capped: false },
					more: 0,
				},
				'keep',
				3,
				1000,
				false
			)
		).toBe(
			'3 of the selected pages have subpages. Apart from the selected pages, that’s 19 subpages. The subpages stay where they are.'
		);
		try {
			config.policyCopy = printedCopy( false );
			// With plain permalinks the preview has no example.
			const plain = { ...team, example: null };
			expect( optionDescription( 'reparent', plain, 1000 ) ).toBe( '' );
			expect( optionDescription( 'keep', plain, 1000 ) ).toBe( '' );
			expect( optionDescription( 'keep', null, 1000 ) ).toBe( '' );
			expect( optionDescription( 'trash_children', null, 1000 ) ).toBe(
				'Restoring their parent restores them with their original status.'
			);
		} finally {
			config.policyCopy = printedCopy( true );
		}
		expect( optionDescription( 'keep', null, 1000 ) ).toBe(
			'Their URLs change until you move them.'
		);
		expect(
			optionDescription( 'reparent', { ...team, example: null }, 1000 )
		).toBe( '' );
	} );

	it( 'says a row past the cap moves its subpages up instead, before the preview and after it fails', () => {
		expect(
			initialSentence( 'Team', 1000, true, 'trash_children', 1000, true )
		).toBe(
			'“Team” has 1,000+ subpages. There are more than 1,000, so they’ll move up one level instead of going to the Trash.'
		);
		expect( previewError( 'trash_children', true, 1000 ) ).toBe(
			'The subpages couldn’t be checked. There are more than 1,000, so they’ll move up one level instead of going to the Trash.'
		);
		expect(
			previewError( 'trash_children', false, 1000 ),
			'A row within the cap can’t tell.'
		).toBe(
			'The subpages couldn’t be checked. If you continue, they’ll go to the Trash too.'
		);
		expect( previewError( 'keep', true, 1000 ) ).toBe(
			'The subpages couldn’t be checked. If you continue, they’ll stay where they are.'
		);
	} );

	it( 'names the right that is missing, and what an error leads to', () => {
		expect( deniedSentence( 'reparent' ) ).toBe(
			'You can’t edit some of the subpages. They’ll stay where they are.'
		);
		expect( deniedSentence( 'trash_children' ) ).toBe(
			'You can’t move some of the subpages to the Trash. They’ll stay where they are.'
		);
		expect( previewError( 'keep', false, 1000 ) ).toBe(
			'The subpages couldn’t be checked. If you continue, they’ll stay where they are.'
		);
	} );
} );

describe( 'warnings and outcomes', () => {
	const redirected = { served: true, recorded: true };
	const listed = { served: false, recorded: true };
	const unrecorded = { served: false, recorded: false };

	it( 'warns before a save changes subpage URLs', () => {
		expect( saveWarning( 12, false, listed ) ).toBe(
			'Saving will change the URLs of this page and of its 12 subpages. After you save, you’ll get a list of the redirects to add.'
		);
		expect( saveWarning( 1, false, redirected ) ).toBe(
			'Saving will change the URL of this page and of its 1 subpage. The old URLs will redirect to the new ones.'
		);
		expect( quickEditWarning( 5, false ) ).toBe(
			'Saving will change the URLs of this page and of its 5 subpages.'
		);
	} );

	it( 'warns in Bulk Edit with the same next step', () => {
		expect( bulkEditWarning( 2, listed ) ).toBe(
			'Saving will change the URLs of the pages you’re moving, and of the subpages under 2 of them. After you save, you’ll get a list of the redirects to add.'
		);
		expect( bulkEditWarning( 1, redirected ) ).toBe(
			'Saving will change the URLs of the pages you’re moving, and of the subpages under 1 of them. The old URLs will redirect to the new ones.'
		);
	} );

	it( 'composes the classic confirmation from the save warning', () => {
		expect( classicConfirm( 12, false, listed ) ).toBe(
			'Saving will change the URLs of this page and of its 12 subpages. After you save, you’ll get a list of the redirects to add. Continue?'
		);
		expect( classicConfirm( 1, false, redirected ) ).toBe(
			'Saving will change the URL of this page and of its 1 subpage. The old URLs will redirect to the new ones. Continue?'
		);
	} );

	it( 'says that the front page below the page keeps its URL', () => {
		expect( saveWarning( 12, false, redirected, 'below' ) ).toBe(
			'Saving will change the URLs of this page and of its 12 subpages. The old URLs will redirect to the new ones. The front page’s URL stays the same.'
		);
		expect( classicConfirm( 12, false, listed, 'below' ) ).toBe(
			'Saving will change the URLs of this page and of its 12 subpages. After you save, you’ll get a list of the redirects to add. The front page’s URL stays the same. Continue?'
		);
		expect( bulkEditWarning( 2, redirected, true ) ).toBe(
			bulkEditWarning( 2, redirected ) +
				' The front page’s URL stays the same.'
		);
	} );

	it( 'says for the front page itself that only the URLs of its subpages change', () => {
		expect( saveWarning( 1200, true, listed, 'self' ) ).toBe(
			'Saving will change the URLs of its 1,200+ subpages. After you save, you’ll get a list of the redirects to add.'
		);
		expect( saveWarning( 1, false, redirected, 'self' ) ).toBe(
			'Saving will change the URL of its 1 subpage. The old URL will redirect to the new one.'
		);
		expect( classicConfirm( 3, false, redirected, 'self' ) ).toBe(
			'Saving will change the URLs of its 3 subpages. The old URLs will redirect to the new ones. Continue?'
		);
	} );

	it( 'names only the subpages when the pages have no public URL', () => {
		expect( classicConfirm( 3, false, redirected, '', true ) ).toBe(
			'Saving will change the URLs of its published subpages. The old URLs will redirect to the new ones. Continue?'
		);
		expect( saveWarning( 1, false, unrecorded, 'below', true ) ).toBe(
			'Saving will change the URLs of its published subpages. Links to the old URLs may stop working. The front page’s URL stays the same.'
		);
		expect( bulkEditWarning( 2, listed, false, true ) ).toBe(
			'Saving will change the URLs of the subpages under 2 of the pages you’re moving. After you save, you’ll get a list of the redirects to add.'
		);
	} );

	it( 'says that links may stop working when old URLs aren’t recorded', () => {
		expect( saveWarning( 1, false, unrecorded ) ).toBe(
			'Saving will change the URL of this page and of its 1 subpage. Links to the old URLs may stop working.'
		);
		expect( classicConfirm( 12, false, unrecorded, 'below' ) ).toBe(
			'Saving will change the URLs of this page and of its 12 subpages. Links to the old URLs may stop working. The front page’s URL stays the same. Continue?'
		);
		expect( saveWarning( 1, true, unrecorded, 'self' ) ).toBe(
			'Saving will change the URL of its 1+ subpage. Links to the old URLs may stop working.'
		);
		expect( bulkEditWarning( 1, unrecorded ) ).toBe(
			'Saving will change the URLs of the pages you’re moving, and of the subpages under 1 of them. Links to the old URLs may stop working.'
		);
	} );

	it( 'treats a missing value as recorded', () => {
		expect( saveWarning( 2, false, { served: true } ) ).toBe(
			saveWarning( 2, false, redirected )
		);
		expect( bulkEditWarning( 2, { served: false } ) ).toBe(
			bulkEditWarning( 2, listed )
		);
	} );

	it( 'uses the singular only for one URL, in every language', () => {
		// Russian uses the first form for 21 too.
		setLocaleData(
			{
				'': {
					plural_forms:
						'nplurals=3; plural=(n%10==1 && n%100!=11 ? 0 : n%10>=2 && n%10<=4 && (n%100<10 || n%100>=20) ? 1 : 2);',
				},
				'Links to the old URL may stop working.': [
					'(one)',
					'(many)',
					'(many)',
				],
				'Links to the old URLs may stop working.': [ '(many)' ],
				'The old URL will redirect to the new one.': [
					'(served, one)',
				],
				'The old URLs will redirect to the new ones.': [
					'(served, many)',
				],
			},
			'kiln-hierarchy-guard'
		);
		try {
			expect( saveWarning( 20, false, unrecorded ) ).toMatch(
				/\(many\)$/
			);
			expect( saveWarning( 1, false, unrecorded, 'self' ) ).toMatch(
				/\(one\)$/
			);
			expect( saveWarning( 21, false, redirected, 'self' ) ).toMatch(
				/\(served, many\)$/
			);
			expect( saveWarning( 1, false, redirected, 'self' ) ).toMatch(
				/\(served, one\)$/
			);
		} finally {
			resetLocaleData( {}, 'kiln-hierarchy-guard' );
		}
	} );

	it( 'says it for one URL when only the front page’s one subpage gets a new URL', () => {
		expect( saveWarning( 1, false, unrecorded, 'self' ) ).toBe(
			'Saving will change the URL of its 1 subpage. Links to the old URL may stop working.'
		);
	} );

	it( 'explains an old URL without a new one', () => {
		expect(
			unresolvedSentence( { old: '/about/', reason: 'trash' } )
		).toBe( '/about/ is in the Trash, so it has no new URL.' );
		expect(
			unresolvedSentence( { old: '/about/', reason: 'trash' }, true )
		).toBe( '/about/ is in the trash, so it has no new URL.' );
		expect(
			unresolvedSentence( { old: '/about/', reason: 'in_use' } )
		).toBe( '/about/ shows other content now, so it needs no redirect.' );
		expect(
			unresolvedSentence( { old: '/about/', reason: 'unpublished' } )
		).toBe( '/about/ leads to a page that isn’t published.' );
		expect( unresolvedSentence( { old: '/about/', reason: 'none' } ) ).toBe(
			'/about/ has no new URL.'
		);
	} );

	it( 'shows an encoded old URL decoded, as in the table', () => {
		for ( const reason of [ 'trash', 'in_use', 'unpublished', 'none' ] ) {
			expect(
				unresolvedSentence( { old: '/caf%C3%A9/%d9%85/', reason } ),
				`${ reason }`
			).toMatch( /^\/café\/م\/ / );
		}
		expect(
			unresolvedSentence( { old: '/100%/a%2Fb/', reason: 'none' } )
		).toBe( '/100%/a%2Fb/ has no new URL.' );
	} );

	it( 'warns in development of a reason it has no words for', () => {
		const warn = vi.spyOn( console, 'warn' ).mockImplementation( () => {} );
		globalThis.SCRIPT_DEBUG = true;
		try {
			expect(
				unresolvedSentence( { old: '/about/', reason: 'none' } )
			).toBe( '/about/ has no new URL.' );
			expect( warn ).not.toHaveBeenCalled();
			expect(
				unresolvedSentence( { old: '/about/', reason: 'cap' } )
			).toBe( '/about/ has no new URL.' );
			expect( warn ).toHaveBeenCalledWith(
				'Hierarchy Guard has no sentence for the reason "cap".'
			);
		} finally {
			delete globalThis.SCRIPT_DEBUG;
			warn.mockRestore();
		}
	} );

	it( 'says what it copied', () => {
		expect( copiedSentence( 3, false ) ).toBe( 'Copied.' );
		expect( copiedSentence( 1000, true ) ).toBe(
			'Copied the first 1,000.'
		);
		expect(
			pairsText( [
				{ old: '/a/', new: '/b/' },
				{ old: '/a/c/', new: '/b/c/' },
			] )
		).toBe( '/a/ /b/\n/a/c/ /b/c/' );
	} );
} );

describe( 'the CSV download', () => {
	it( 'names the redirect plugin only for a file in its own layout', () => {
		expect( csvLabel( { name: 'Redirection', csv: 'redirection' } ) ).toBe(
			'Download CSV for Redirection'
		);
		expect( csvLabel( { name: 'SEOPress PRO', csv: 'generic' } ) ).toBe(
			'Download CSV'
		);
		expect( csvLabel( { name: '', csv: 'yoast' } ) ).toBe( 'Download CSV' );
		expect( csvLabel( null ) ).toBe( 'Download CSV' );
	} );

	it( 'says what to know before importing, the plugin’s own note first', () => {
		expect(
			importNotes( {
				name: 'Rank Math',
				note: 'Rank Math imports a CSV only in its PRO version.',
			} )
		).toEqual( [
			'Rank Math imports a CSV only in its PRO version.',
			'If Rank Math already added any of these redirects itself, skip those rows.',
		] );
		expect( importNotes( { name: '', note: '' } ) ).toEqual( [
			'If your redirect plugin already added any of these redirects itself, skip those rows.',
		] );
		expect( importNotes( null ) ).toEqual( [] );
	} );

	it( 'shows the import notes whenever the CSV button shows, built-in redirects on or off', () => {
		const provider = { name: 'Redirection', note: '' };
		const served = config.served;
		config.served = true;
		expect( shownImportNotes( { total: 3 }, provider ) ).toEqual( [
			'If Redirection already added any of these redirects itself, skip those rows.',
		] );
		config.served = served;
		expect( shownImportNotes( { total: 0 }, provider ) ).toEqual( [] );
	} );
} );

describe( 'the Tree view', () => {
	it( 'labels a toggle by what it does next', () => {
		expect( treeToggleLabel( false, 'About' ) ).toBe(
			'Show the subpages of “About”'
		);
		expect( treeToggleLabel( true, 'About' ) ).toBe(
			'Hide the subpages of “About”'
		);
	} );

	it( 'says how many subpages Show more has shown', () => {
		expect( treeShownLine( 50, 128 ) ).toBe( '50 of 128 subpages shown' );
		expect( treeShownLine( 1, 1 ) ).toBe( '1 of 1 subpage shown' );
		expect( treeShownLine( 950, 1000, true ) ).toBe(
			'950 of 1,000+ subpages shown'
		);
	} );

	it( 'says past the cap that only the oldest are shown', () => {
		expect( treeCappedSentence( 1000 ) ).toBe(
			'Only the 1,000 oldest subpages are shown.'
		);
	} );

	it( 'words a loaded row’s actions as core does', () => {
		const labels = treeRowLabels( 'About' );
		expect( [
			labels.edit,
			labels.editLabel,
			labels.trash,
			labels.trashLabel,
			labels.view,
			labels.viewLabel,
			labels.subpages,
			labels.subpagesLabel,
		] ).toEqual( [
			'Edit',
			'Edit “About”',
			'Trash',
			'Move “About” to the Trash',
			'View',
			'View “About”',
			'View subpages',
			'View subpages of “About”',
		] );
		expect( viewSubpagesLabel( 1, false, 'About' ) ).toBe(
			'1 subpage: view all pages under “About”'
		);
		expect( viewSubpagesLabel( 1000, true, 'About' ) ).toBe(
			'1,000+ subpages: view all pages under “About”'
		);
	} );
} );
