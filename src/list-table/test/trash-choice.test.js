// @vitest-environment happy-dom
/**
 * Tests for the data and texts of the trash dialog.
 */
import { beforeAll, describe, expect, it } from 'vitest';
import config from '../../common/config';
import {
	confirmButton,
	dialogSentence,
	exampleOf,
	frontPlace,
	linkWithChoice,
	openingPolicy,
	optionView,
	rowFacts,
	rowTitle,
	showsDenied,
	showsSpecial,
} from '../trash-choice';

// Policy labels and descriptions with pretty permalinks.
const printed = {
	reparent: {
		label: 'Move subpages up one level',
		description: 'Their URLs change.',
	},
	trash_children: {
		label: 'Trash subpages too',
		description:
			'Restoring their parent restores them with their original status.',
	},
	keep: {
		label: 'Leave subpages where they are',
		description: 'Their URLs change until you move them.',
	},
};

beforeAll( () => {
	// Default count cap.
	config.cap = 1000;
	// Pretty permalinks.
	config.urlsChange = true;
	config.policyCopy = printed;
} );

const page = ( policy, denied = false, deniedTrash = false ) => ( {
	policy,
	denied,
	denied_trash: deniedTrash,
} );

describe( 'the policy the dialog sends', () => {
	it( 'is the one it states, on the row’s Trash link, whatever the page’s own', () => {
		const href =
			'https://example.org/wp-admin/post.php?post=7&action=trash&_wpnonce=abc';
		expect( linkWithChoice( href, 'keep' ) ).toBe(
			href + '&kiln_hierarchy_guard_policy=keep'
		);
		expect(
			linkWithChoice(
				href + '&kiln_hierarchy_guard_policy=keep',
				'reparent'
			)
		).toBe( href + '&kiln_hierarchy_guard_policy=reparent' );
	} );
} );

describe( 'what the dialog reads from a row', () => {
	/**
	 * Renders a list with one row.
	 *
	 * @param {string} attributes Data attributes of the Hierarchy cell.
	 * @return {Document} Document.
	 */
	const list = ( attributes ) => {
		document.body.innerHTML = `<table><tbody id="the-list"><tr id="post-7"><td><span class="kiln-hierarchy-guard-cell" ${ attributes }></span></td></tr></tbody></table>`;
		return document;
	};

	it( 'is the subpages its cell counts and the page’s own policy', () => {
		expect(
			rowFacts(
				list(
					'data-children="3" data-capped="0" data-urls-change="1" data-policy="keep"'
				),
				7
			)
		).toEqual( {
			children: 3,
			capped: false,
			front: false,
			policy: 'keep',
		} );
		expect(
			rowFacts(
				list(
					'data-children="1000" data-capped="1" data-urls-change="1" data-policy="trash_children"'
				),
				7
			)
		).toEqual( {
			children: 1000,
			capped: true,
			front: false,
			policy: 'trash_children',
		} );
	} );

	it( 'is nothing for a row without the cell', () => {
		expect( rowFacts( list( 'data-children="3"' ), 8 ) ).toBe( null );
	} );

	it.each( [
		[ 'reparent', 'The subpages move up one level.' ],
		[ 'keep', 'The subpages stay where they are.' ],
	] )(
		'names no new URL above the front page until the preview is loaded: %s',
		( policy, sentence ) => {
			const facts = rowFacts(
				list( 'data-children="2" data-front="below"' ),
				7
			);
			expect(
				dialogSentence( {
					...facts,
					preview: null,
					policy,
					selected: 1,
					withChildren: 1,
					title: 'Studio',
				} )
			).toBe( `“Studio” has 2 subpages. ${ sentence }` );
		}
	);

	it( 'opens the dialog with the row’s own policy, not the site’s', () => {
		const facts = rowFacts(
			list(
				'data-children="2" data-capped="0" data-urls-change="1" data-policy="keep"'
			),
			7
		);
		expect(
			dialogSentence( {
				preview: null,
				policy: facts.policy,
				selected: 1,
				withChildren: 1,
				title: 'Studio',
				children: facts.children,
			} )
		).toBe(
			'“Studio” has 2 subpages. The subpages stay where they are, and their URLs change until you move them.'
		);
	} );
} );

describe( 'the example URLs under an option', () => {
	const shown = {
		example: {
			from: '/studio/team/',
			to: '/team/',
			kept: '/studio__trashed/team/',
			direct: true,
		},
	};

	it( 'are where moving up takes a subpage, or where it stays under the trashed page, as the server builds them', () => {
		expect( exampleOf( 'reparent', shown ) ).toEqual( {
			from: '/studio/team/',
			to: '/team/',
		} );
		expect( exampleOf( 'keep', shown ) ).toEqual( {
			from: '/studio/team/',
			to: '/studio__trashed/team/',
		} );
	} );
} );

describe( 'an option in the dialog', () => {
	const studio = {
		title: 'Studio',
		children: 2,
		descendants: { count: 5, capped: false },
		fallback: false,
		to: null,
		example: null,
	};

	it( 'is described only when it has words, and points to them only then', () => {
		expect( optionView( 'trash_children', studio, 1000 ) ).toEqual( {
			id: 'kiln-hierarchy-guard-policy-trash_children',
			label: 'Trash all 5 subpages too',
			description:
				'Restoring “Studio” restores them with their original status.',
			describedBy:
				'kiln-hierarchy-guard-policy-trash_children-description',
			unavailable: false,
		} );
		try {
			config.policyCopy = {
				...config.policyCopy,
				keep: {
					label: 'Leave subpages where they are',
					description: '',
				},
			};
			expect( optionView( 'keep', studio, 1000 ) ).toEqual( {
				id: 'kiln-hierarchy-guard-policy-keep',
				label: 'Leave subpages where they are',
				description: '',
				describedBy: undefined,
				unavailable: false,
			} );
		} finally {
			config.policyCopy = printed;
		}
	} );

	it( 'names no URL for several pages with only drafts below them', () => {
		const none = frontPlace( {
			pages: [ studio, studio ],
			more: 0,
			total: { front: false, count: 1 },
		} );
		expect( optionView( 'keep', null, 1000, none ).description ).toBe( '' );
		expect( optionView( 'reparent', null, 1000, none ).description ).toBe(
			''
		);
		expect(
			optionView( 'trash_children', null, 1000, none ).description
		).not.toBe( '' );
	} );

	it( 'knows whether the front page is among the subpages', () => {
		const live = { ...studio, example: { from: '/a/b/' } };
		const preview = ( fields = {}, total = { front: true } ) => ( {
			pages: [ { ...live, children: 1 } ],
			more: 0,
			total,
			...fields,
		} );
		expect( frontPlace( null ) ).toBe( '' );
		expect( frontPlace( preview( {}, { front: false } ) ) ).toBe( '' );
		expect( frontPlace( preview() ) ).toBe( 'alone' );
		expect(
			frontPlace( preview( { pages: [ { ...live, children: 2 } ] } ) )
		).toBe( 'beside' );
		expect(
			frontPlace( preview( { pages: [ live, live ] } ) ),
			'Several pages with subpages.'
		).toBe( 'beside' );
		expect(
			frontPlace( preview( { more: 2 } ) ),
			'Pages past the preview’s limit.'
		).toBe( 'beside' );
		expect(
			frontPlace(
				preview(
					{ pages: [ { ...live, children: 2 }, studio ] },
					{ front: true, count: 1 }
				)
			),
			'The other subpages are selected too.'
		).toBe( 'alone' );
		expect(
			optionView( 'reparent', null, 1000, 'beside' ).description
		).toBe( 'Their URLs change. The front page’s URL stays the same.' );
		expect(
			optionView( 'reparent', null, 1000, 'alone' ).describedBy
		).toBeUndefined();
	} );

	it( 'can’t be chosen when trashing the subpages too would move them up instead', () => {
		expect(
			optionView( 'trash_children', { ...studio, fallback: true }, 1000 )
				.unavailable
		).toBe( true );
		expect(
			optionView( 'trash_children', null, 1000 ).unavailable,
			'For several pages, each page falls back on its own.'
		).toBe( false );
		expect(
			optionView( 'reparent', { ...studio, fallback: true }, 1000 )
				.unavailable
		).toBe( false );
	} );
} );

describe( 'the policy the dialog opens with', () => {
	const result = ( pages, more = 0 ) => ( {
		policy: 'reparent',
		more,
		pages,
	} );

	it( 'is the page’s own for one page', () => {
		expect( openingPolicy( result( [ page( 'keep' ) ] ), 1 ) ).toBe(
			'keep'
		);
	} );

	it( 'is the policy every previewed page shares', () => {
		const pages = [ page( 'keep' ), page( 'keep' ) ];
		expect( openingPolicy( result( pages ), 2 ) ).toBe( 'keep' );
		expect(
			openingPolicy( result( [ page( 'keep' ) ] ), 3 ),
			'One parent among pages without subpages.'
		).toBe( 'keep' );
	} );

	it( 'is the site default when only pages past the preview’s limit have subpages', () => {
		expect( openingPolicy( result( [], 2 ), 52 ) ).toBe( 'reparent' );
	} );

	it( 'is the site default for mixed policies, or when the server previewed only some parents', () => {
		expect(
			openingPolicy(
				result( [ page( 'keep' ), page( 'trash_children' ) ] ),
				2
			)
		).toBe( 'reparent' );
		expect(
			openingPolicy(
				result( [ page( 'keep' ), page( 'keep' ) ], 10 ),
				60
			)
		).toBe( 'reparent' );
	} );
} );

describe( 'the dialog’s sentence', () => {
	const preview = {
		policy: 'reparent',
		more: 0,
		total: { count: 5, capped: false },
		pages: [
			{
				id: 4,
				title: 'Studio',
				children: 2,
				descendants: { count: 5, capped: false },
				policy: 'reparent',
				example: {
					from: '/studio/team/',
					to: '/team/',
					kept: '/studio__trashed/team/',
					direct: true,
				},
			},
		],
	};

	it( 'describes the previewed page', () => {
		expect(
			dialogSentence( {
				preview,
				policy: 'reparent',
				selected: 1,
				withChildren: 1,
				title: 'Studio',
				children: 2,
			} )
		).toBe(
			'“Studio” has 2 subpages directly under it, 5 in all. They’ll become top-level pages and get new URLs.'
		);
	} );

	it( 'names no URL when the server says none changes', () => {
		config.urlsChange = false;
		const args = {
			preview,
			policy: 'reparent',
			selected: 1,
			withChildren: 1,
			title: 'Studio',
			children: 2,
		};
		expect( dialogSentence( args ) ).toBe(
			'“Studio” has 2 subpages directly under it, 5 in all. They’ll become top-level pages.'
		);
		expect(
			dialogSentence( {
				...args,
				preview: { ...preview, more: 2 },
				selected: 3,
				withChildren: 3,
			} )
		).toBe(
			'3 of the selected pages have subpages. Apart from the selected pages, that’s 5 subpages. The subpages move up one level.'
		);
		expect( dialogSentence( { ...args, preview: null } ) ).toBe(
			'“Studio” has 2 subpages. The subpages move up one level.'
		);
		config.urlsChange = true;
	} );

	it( 'counts the parents the server left out of the preview', () => {
		expect(
			dialogSentence( {
				preview: { ...preview, more: 2 },
				policy: 'reparent',
				selected: 3,
				withChildren: 3,
				title: '',
				children: 0,
			} ),
			'Two parents were past the preview’s limit, but their subpages are counted.'
		).toBe(
			'3 of the selected pages have subpages. Apart from the selected pages, that’s 5 subpages. The subpages move up one level and get new URLs.'
		);
		expect(
			dialogSentence( {
				preview,
				policy: 'reparent',
				selected: 3,
				withChildren: 3,
				title: '',
				children: 0,
			} ),
			'The server previewed every parent: what it counted is all.'
		).toBe(
			'3 of the selected pages have subpages. Apart from the selected pages, that’s 5 subpages. The subpages move up one level and get new URLs.'
		);
	} );

	it( 'falls back to the row before the preview, and to nothing for a bulk selection', () => {
		const before = {
			preview: null,
			policy: 'reparent',
			withChildren: 1,
			title: 'Studio',
			children: 2,
		};
		expect( dialogSentence( { ...before, selected: 1 } ) ).toContain(
			'Studio'
		);
		expect( dialogSentence( { ...before, selected: 2 } ) ).toBe( '' );
	} );
} );

describe( 'the note about subpages the user can’t edit', () => {
	it( 'follows the rights the policy needs', () => {
		const preview = { pages: [ page( 'reparent', true, false ) ] };
		expect( showsDenied( preview, 'reparent' ) ).toBe( true );
		expect( showsDenied( preview, 'trash_children' ) ).toBe( false );
	} );

	it( 'is not shown when the subpages stay where they are', () => {
		const preview = { pages: [ page( 'keep', true, true ) ] };
		expect( showsDenied( preview, 'keep' ) ).toBe( false );
		expect( showsDenied( null, 'reparent' ) ).toBe( false );
	} );
} );

describe( 'the note about the front page, posts page and privacy policy page', () => {
	const shows = ( fields, policy = 'trash_children', selected = 1 ) =>
		showsSpecial(
			{ pages: [ { ...page( policy ), ...fields } ] },
			policy,
			selected
		);

	it( 'is shown when one of them stays while the other subpages are trashed', () => {
		expect( shows( { staying: 1, fallback: false } ) ).toBe( true );
		expect( shows( { staying: 0, fallback: false } ) ).toBe( false );
		expect( shows( { staying: 1, fallback: false }, 'keep' ) ).toBe(
			false
		);
		expect( shows( { staying: 1, fallback: false }, 'reparent' ) ).toBe(
			false
		);
		expect( shows( { staying: 1, fallback: true } ) ).toBe( false );
		expect( showsSpecial( null, 'trash_children', 1 ) ).toBe( false );
	} );

	it( 'is shown when one of them stays below a page past the preview’s limit', () => {
		const preview = {
			more: 1,
			total: { count: 5, staying: 1 },
			pages: [ { ...page( 'reparent' ), staying: 0, fallback: false } ],
		};
		expect( showsSpecial( preview, 'trash_children', 60 ) ).toBe( true );
		expect( showsSpecial( preview, 'keep', 60 ) ).toBe( false );
		expect(
			showsSpecial(
				{ ...preview, total: { count: 5, staying: 0 } },
				'trash_children',
				60
			)
		).toBe( false );
	} );

	it( 'is not shown when the sentence names the only subpage', () => {
		const only = { staying: 1, fallback: false, only: 'front' };
		expect( shows( only ) ).toBe( false );
		expect( shows( only, 'trash_children', 2 ) ).toBe( true );
	} );
} );

describe( 'a row title', () => {
	/**
	 * Renders row 7 with a title link and a Hierarchy cell.
	 *
	 * @param {string} title Value of the data-title attribute.
	 * @return {Document} The document.
	 */
	const screen = ( title ) => {
		window.document.body.innerHTML = `<table><tbody id="the-list"><tr id="post-7"><td class="column-title"><strong><a class="row-title" href="#">— Mom's Page</a></strong></td><td><span class="kiln-hierarchy-guard-cell" data-children="2" data-capped="0" data-urls-change="1" data-policy="reparent" data-title="${ title }"></span></td></tr></tbody></table>`;
		return window.document;
	};

	it( 'is the one the server names the page by, on its Hierarchy cell', () => {
		expect( rowTitle( screen( 'Mom’s Page' ), 7 ) ).toBe( 'Mom’s Page' );
		expect(
			rowTitle( screen( 'Price &amp;times; 2' ), 7 ),
			'The text the server wrote, an entity’s spelling included.'
		).toBe( 'Price &times; 2' );
		expect( rowTitle( screen( '(no title)' ), 7 ) ).toBe( '(no title)' );
		expect( rowTitle( screen( 'Mom’s Page' ), 8 ) ).toBe( '' );
	} );

	it( 'reads the same before and after the preview arrives', () => {
		const title = rowTitle( screen( 'Mom’s Page' ), 7 );
		const sentence = ( preview ) =>
			dialogSentence( {
				preview,
				policy: 'reparent',
				selected: 1,
				withChildren: 1,
				title,
				children: 2,
			} );

		const before = sentence( null );
		const after = sentence( {
			more: 0,
			total: { count: 2, capped: false },
			pages: [
				{
					id: 7,
					// Same title as in the cell.
					title: 'Mom’s Page',
					children: 2,
					descendants: { count: 2, capped: false },
					policy: 'reparent',
				},
			],
		} );
		expect( before ).toBe(
			'“Mom’s Page” has 2 subpages. The subpages move up one level and get new URLs.'
		);
		expect( after ).toMatch( /^“Mom’s Page” has 2 subpages/ );
	} );

	it( 'counts the row’s subpages before the preview arrives, with a plus past the cap', () => {
		expect(
			dialogSentence( {
				preview: null,
				policy: 'reparent',
				selected: 1,
				withChildren: 1,
				title: 'Team',
				children: 1000,
				capped: true,
			} )
		).toBe(
			'“Team” has 1,000+ subpages. The subpages move up one level and get new URLs.'
		);
	} );

	it( 'says a row past the cap moves its subpages up instead, before the preview arrives', () => {
		expect(
			dialogSentence( {
				preview: null,
				policy: 'trash_children',
				selected: 1,
				withChildren: 1,
				title: 'Team',
				children: 1000,
				capped: true,
			} )
		).toBe(
			'“Team” has 1,000+ subpages. There are more than 1,000, so they’ll move up one level instead of going to the Trash.'
		);
	} );
} );

describe( 'the dialog’s Move to Trash button', () => {
	const preview = { pages: [ page( 'reparent' ) ] };

	it( 'waits for the preview, or its failure', () => {
		expect( confirmButton( null, false, false ) ).toEqual( {
			disabled: true,
			'aria-disabled': undefined,
			isBusy: false,
		} );
		expect( confirmButton( preview, false, false ) ).toEqual( {
			disabled: false,
			'aria-disabled': undefined,
			isBusy: false,
		} );
		expect( confirmButton( null, true, false ).disabled ).toBe( false );
	} );

	it( 'keeps the keyboard while it trashes: unavailable, not disabled', () => {
		expect( confirmButton( preview, false, true ) ).toEqual( {
			disabled: false,
			'aria-disabled': true,
			isBusy: true,
		} );
		expect(
			confirmButton( null, false, true ),
			'Sent at once when the subpages had gone.'
		).toEqual( {
			disabled: false,
			'aria-disabled': true,
			isBusy: true,
		} );
	} );
} );

describe( 'the sentence for several pages above the front page', () => {
	const above = {
		title: 'Studio',
		policy: 'keep',
		children: 1,
		descendants: { count: 1, capped: false },
		fallback: false,
		to: null,
		example: null,
	};
	const example = {
		from: '/a/b/',
		to: '/b/',
		kept: '/a__trashed/b/',
		direct: true,
	};
	const sentence = ( policy, count, pages ) =>
		dialogSentence( {
			preview: {
				pages,
				more: 0,
				total: { count, capped: false, staying: 1, front: true },
			},
			policy,
			selected: 2,
			withChildren: pages.length,
			title: '',
			children: 0,
		} );

	it( 'names no URL when the front page is the only subpage', () => {
		const pages = [ above, { ...above, example } ];
		expect( sentence( 'keep', 1, pages ) ).toMatch(
			/ that’s 1 subpage\. The subpages stay where they are\.$/
		);
		expect( sentence( 'reparent', 1, pages ) ).toMatch(
			/ that’s 1 subpage\. The subpages move up one level\.$/
		);
	} );

	it( 'says that the front page keeps its URL next to other subpages', () => {
		const pages = [ above, { ...above, example } ];
		expect( sentence( 'keep', 2, pages ) ).toMatch(
			/ The subpages stay where they are\. Their URLs change until you move them, except the front page’s\.$/
		);
		expect( sentence( 'reparent', 2, pages ) ).toMatch(
			/ The subpages move up one level\. Their URLs change, except the front page’s\.$/
		);
		expect( sentence( 'trash_children', 2, pages ) ).not.toContain(
			'front page’s'
		);
	} );

	it( 'says that only the URLs below the front page change when it is the only subpage and has subpages', () => {
		const pages = [ { ...above, example } ];
		expect( sentence( 'keep', 3, pages ) ).toMatch(
			/ that’s 3 subpages\. The front page stays where it is, but the URLs of its subpages change until you move it\.$/
		);
		expect( sentence( 'reparent', 3, pages ) ).toMatch(
			/ that’s 3 subpages\. The front page moves up one level, and its subpages get new URLs\.$/
		);
		expect( sentence( 'trash_children', 3, pages ) ).toMatch(
			/ The subpages go to the Trash too\. /
		);
		expect(
			sentence( 'keep', 1, pages ),
			'Its subpages are selected.'
		).toMatch( / The subpages stay where they are\.$/ );
		expect(
			sentence( 'reparent', 3, [
				{ ...above, example: { ...example, to: '/a/b/' } },
			] ),
			'Moving up changes no URL.'
		).toMatch( / The subpages move up one level\.$/ );
		expect(
			sentence( 'keep', 3, [ above ] ),
			'None of its subpages is published.'
		).toMatch( / The subpages stay where they are\.$/ );
	} );

	it( 'names no new URL when moving up changes none', () => {
		const same = { ...above, example: { ...example, to: '/a/b/' } };
		expect( sentence( 'reparent', 2, [ above, same ] ) ).toMatch(
			/ The subpages move up one level\.$/
		);
		expect( sentence( 'keep', 2, [ above, same ] ) ).toBe(
			sentence( 'keep', 2, [ above, { ...above, example } ] )
		);
		const place = ( policy, pages ) =>
			frontPlace(
				{ pages, more: 0, total: { count: 2, front: false } },
				policy
			);
		expect( place( 'reparent', [ same, same ] ) ).toBe( 'none' );
		expect( place( 'reparent', [ same, { ...above, example } ] ) ).toBe(
			''
		);
		expect( place( 'keep', [ same, same ] ) ).toBe( '' );
	} );

	it( 'names no URL when the other subpages aren’t published', () => {
		expect( sentence( 'keep', 2, [ above, above ] ) ).toMatch(
			/ The subpages stay where they are\.$/
		);
	} );
} );
