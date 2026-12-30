// @vitest-environment happy-dom
/**
 * Tests for the rows that the Tree view adds.
 */
import { beforeEach, describe, expect, it } from 'vitest';
import { childRow, placeUrl, safeHref, statusRow } from '../rows';
import { child, coreRow, mountScreen, TEXTS } from './fixture';

const PLACE =
	'https://example.org/wp-admin/edit.php?post_type=page&kiln_hierarchy_guard_view=tree&paged=2';
const context = ( overrides = {} ) => ( {
	level: 1,
	parent: 4,
	page: 1,
	position: 2,
	setsize: 3,
	place: PLACE,
	type: 'page',
	texts: TEXTS,
	...overrides,
} );

describe( 'a loaded subpage’s row', () => {
	let template;

	beforeEach( () => {
		mountScreen( coreRow( { id: 4, title: 'Company', children: 3 } ) );
		template = document.getElementById( 'post-4' );
	} );

	it( 'carries core’s row classes, with its level', () => {
		const row = childRow(
			template,
			child( 5, 'About', {
				status: 'private',
				locked_by: 'Priya',
				classes: [
					'iedit',
					'author-self',
					'post-5',
					'type-page',
					'status-private',
					'post-password-protected',
					'hentry',
				],
			} ),
			context()
		);

		expect( row.className ).toBe(
			'iedit author-self post-5 type-page status-private post-password-protected hentry level-1 kiln-hierarchy-guard-loaded wp-locked'
		);
	} );

	it( 'has the list’s columns, in core’s cells, hidden ones hidden', () => {
		const row = childRow( template, child( 5, 'About' ), context() );

		expect( row.id ).toBe( 'post-5' );
		expect(
			Array.from( row.children ).map( ( cell ) => [
				cell.tagName,
				cell.className,
				cell.dataset.colname,
			] )
		).toEqual( [
			[
				'TH',
				'title column-title has-row-actions column-primary page-title',
				'Title',
			],
			[
				'TD',
				'kiln_hierarchy_guard column-kiln_hierarchy_guard',
				'Hierarchy',
			],
			[ 'TD', 'author column-author', 'Author' ],
			[ 'TD', 'comments column-comments hidden', 'Comments' ],
			[ 'TD', 'date column-date', 'Date' ],
		] );
		expect( row.children[ 0 ].getAttribute( 'scope' ) ).toBe( 'row' );
		expect( row.children[ 2 ].textContent ).toBe( 'Priya' );
		expect( row.children[ 4 ].innerHTML ).toBe(
			'Published<br>2026/07/19 at 9:00 am'
		);
	} );

	it( 'carries Edit, Trash, View and View subpages, and the title links to Edit', () => {
		const row = childRow(
			template,
			child( 5, 'About', { children_count: 4 } ),
			context()
		);

		const title = row.querySelector( 'strong .row-title' );
		expect( title.getAttribute( 'href' ) ).toBe(
			'https://example.org/wp-admin/post.php?post=5&action=edit'
		);
		expect(
			Array.from( row.querySelectorAll( '.row-actions > span' ) ).map(
				( item ) => [
					item.className,
					item.textContent,
					item.firstChild.getAttribute( 'aria-label' ),
				]
			)
		).toEqual( [
			[ 'edit', 'Edit | ', 'Edit “About”' ],
			[ 'trash', 'Trash | ', 'Move “About” to the Trash' ],
			[ 'view', 'View | ', 'View “About”' ],
			[
				'kiln_hierarchy_guard_subpages',
				'View subpages',
				'View subpages of “About”',
			],
		] );
		expect(
			row
				.querySelector( '.kiln_hierarchy_guard_subpages a' )
				.getAttribute( 'href' )
		).toBe(
			'https://example.org/wp-admin/edit.php?post_type=page&kiln_hierarchy_guard_under=5'
		);
		expect( row.querySelector( '.trash a' ).className ).toBe(
			'submitdelete'
		);
		expect( row.querySelector( 'button.toggle-row' ).textContent ).toBe(
			'Show more details'
		);
	} );

	it( 'links the subpage count, as View subpages, to the list on the same admin screen', () => {
		const row = childRow(
			template,
			child( 5, 'About', { children_count: 2 } ),
			context()
		);

		expect(
			row
				.querySelector( '.kiln-hierarchy-guard-cell a' )
				.getAttribute( 'href' )
		).toBe(
			'https://example.org/wp-admin/edit.php?post_type=page&kiln_hierarchy_guard_under=5'
		);
	} );

	it( 'links only to http(s) addresses and paths, stricter than core’s View link, which core prints unescaped', () => {
		const row = childRow(
			template,
			child( 5, 'About', {
				edit_link: 'javascript:alert(1)',
				view_link: ' JaVa\tScRiPt:alert(1)',
				trash_link: 'data:text/html,<b>x</b>',
			} ),
			context()
		);

		expect(
			Array.from( row.querySelectorAll( '.column-title a' ) ).map(
				( link ) => link.getAttribute( 'href' )
			)
		).toEqual( [ '', '', '', '' ] );
		expect( safeHref( '/about/team/' ) ).toBe( '/about/team/' );
		expect( safeHref( 'edit.php?post_type=page&x=a:b' ) ).toBe(
			'edit.php?post_type=page&x=a:b'
		);
		expect( safeHref( 'HTTPS://example.org/' ) ).toBe(
			'HTTPS://example.org/'
		);
		expect( safeHref( 'mailto:a@example.org' ) ).toBe( '' );
	} );

	it( 'names an untitled row “no title”, and says it is “Child of” no one under an untitled page, as WordPress 7.1 does', () => {
		const row = childRow(
			template,
			child( 5, '(no title)', { untitled: true } ),
			context( { parentTitle: '' } )
		);

		expect( row.children[ 0 ].getAttribute( 'aria-label' ) ).toBe(
			'no title'
		);
		expect( row.querySelector( '.row-title' ).textContent ).toBe(
			'(no title)'
		);
		expect(
			row.querySelector( '.row-title' ).getAttribute( 'aria-describedby' )
		).toBe( 'post-hierarchy-5' );
		expect( row.querySelector( '#post-hierarchy-5' ).textContent ).toBe(
			'Child of '
		);
	} );

	it( 'says a page the user may not edit is “Child of” no one under an untitled page', () => {
		const row = childRow(
			template,
			child( 7, 'Press', { edit_link: null } ),
			context( { parentTitle: '' } )
		);

		expect( row.querySelector( '#post-hierarchy-7' ).textContent ).toBe(
			' (Child of )'
		);
		expect( row.querySelector( '#post-hierarchy-7' ).className ).toBe(
			'screen-reader-text'
		);
	} );

	it( 'names the page in its count link as the server names it, and in its row actions as core’s list does', () => {
		const row = childRow(
			template,
			child( 5, '<em>About</em> & Co', {
				plain_title: 'About & Co',
				children_count: 2,
			} ),
			context()
		);

		expect(
			row
				.querySelector( '.kiln-hierarchy-guard-cell a' )
				.getAttribute( 'aria-label' )
		).toBe( '2 subpages: view all pages under “About & Co”' );
		expect(
			row.querySelector( '.edit a' ).getAttribute( 'aria-label' )
		).toBe( 'Edit “<em>About</em> & Co”' );
	} );

	it( 'copies WordPress 6.6’s title cell, a plain cell with no name', () => {
		mountScreen(
			coreRow( { id: 4, title: 'Company', children: 3, wp66: true } )
		);

		const cell = childRow(
			document.getElementById( 'post-4' ),
			child( 5, 'About' ),
			context( { parentTitle: 'Company' } )
		).children[ 0 ];

		expect( cell.tagName ).toBe( 'TD' );
		expect( cell.hasAttribute( 'scope' ) ).toBe( false );
		expect( cell.hasAttribute( 'aria-label' ) ).toBe( false );
		expect( cell.querySelector( '.row-title' ).textContent ).toBe(
			'About'
		);
	} );

	it( 'sends the trash back to the tree, opened at the parent, at the subpage’s page', () => {
		const row = childRow(
			template,
			child( 60, 'Late' ),
			context( { page: 2 } )
		);

		const href = new window.URL(
			row.querySelector( '.trash a' ).getAttribute( 'href' )
		);
		expect( href.searchParams.get( '_wpnonce' ) ).toBe( 'abc' );
		expect( href.searchParams.get( '_wp_http_referer' ) ).toBe(
			PLACE +
				'&kiln_hierarchy_guard_open=4&kiln_hierarchy_guard_children_page=2'
		);
	} );

	it( 'puts the subpage count in the Hierarchy column, with the row’s place', () => {
		const row = childRow(
			template,
			child( 5, 'About', {
				children_count: 1000,
				children_capped: true,
				policy: 'keep',
			} ),
			context( { position: null, setsize: null } )
		);

		const cell = row.querySelector( '.kiln-hierarchy-guard-cell' );
		expect( cell.textContent ).toBe( '1,000+ subpages' );
		expect( cell.querySelector( 'a' ).getAttribute( 'aria-label' ) ).toBe(
			'1,000+ subpages: view all pages under “About”'
		);
		expect( cell.querySelector( 'a span' ).title, 'The tooltip.' ).toBe(
			'1,000+ subpages: view all pages under “About”'
		);
		expect( { ...cell.dataset } ).toEqual( {
			children: '1000',
			capped: '1',
			subpagesOnly: '0',
			urlsChange: '1',
			policy: 'keep',
			title: 'About',
			level: '1',
			parent: '4',
			page: '1',
		} );
	} );

	it( 'marks the front page and the pages above it, as the server does', () => {
		const front = ( fields ) =>
			childRow( template, child( 5, 'About', fields ), context() )
				.querySelector( '.kiln-hierarchy-guard-cell' )
				.getAttribute( 'data-front' );
		expect( front( { front: 'below' } ) ).toBe( 'below' );
		expect( front( { front: '' } ) ).toBeNull();
	} );

	it( 'shows a draft’s status as text and a page the user may not edit as plain text', () => {
		const row = childRow(
			template,
			child( 7, 'Press', {
				status: 'draft',
				status_label: 'Draft',
				states: [ 'Draft' ],
				edit_link: null,
				view_link: null,
				trash_link: null,
				author: '',
			} ),
			context()
		);

		expect( row.querySelector( 'strong' ).textContent ).toBe(
			'Press — Draft'
		);
		expect( row.querySelector( '.row-title' ) ).toBe( null );
		expect( row.querySelector( '.row-actions' ) ).toBe( null );
		expect( row.children[ 1 ].textContent ).toBe( '—No subpages' );
		expect( row.children[ 2 ].textContent ).toBe( '—(no author)' );
	} );

	it( 'links the author to their pages, as core’s rows do', () => {
		const row = childRow( template, child( 5, 'About' ), context() );

		const author = row.querySelector( '.column-author a' );
		expect( author.textContent ).toBe( 'Priya' );
		expect( author.getAttribute( 'href' ) ).toBe(
			'edit.php?post_type=page&author=9'
		);
	} );

	it.each( [
		[ null, '' ],
		[
			{
				approved: 0,
				pending: 0,
				approved_text: 'No comments',
				pending_text: 'No comments',
			},
			'<span aria-hidden="true">—</span><span class="screen-reader-text">No comments</span><span class="post-com-count post-com-count-pending post-com-count-no-pending"><span class="comment-count comment-count-no-pending" aria-hidden="true">0</span><span class="screen-reader-text">No comments</span></span>',
		],
		[
			{
				approved: 1,
				pending: 0,
				approved_text: '1 comment',
				pending_text: 'No pending comments',
			},
			'<a href="edit-comments.php?p=5&amp;comment_status=approved" class="post-com-count post-com-count-approved"><span class="comment-count-approved" aria-hidden="true">1</span><span class="screen-reader-text">1 comment</span></a><span class="post-com-count post-com-count-pending post-com-count-no-pending"><span class="comment-count comment-count-no-pending" aria-hidden="true">0</span><span class="screen-reader-text">No pending comments</span></span>',
		],
		[
			{
				approved: 2,
				pending: 3,
				approved_text: '2 approved comments',
				pending_text: '3 pending comments',
			},
			'<a href="edit-comments.php?p=5&amp;comment_status=approved" class="post-com-count post-com-count-approved"><span class="comment-count-approved" aria-hidden="true">2</span><span class="screen-reader-text">2 approved comments</span></a><a href="edit-comments.php?p=5&amp;comment_status=moderated" class="post-com-count post-com-count-pending"><span class="comment-count-pending" aria-hidden="true">3</span><span class="screen-reader-text">3 pending comments</span></a>',
		],
		[
			{
				approved: 0,
				pending: 1,
				approved_text: 'No approved comments',
				pending_text: '1 pending comment',
			},
			'<span class="post-com-count post-com-count-no-comments"><span class="comment-count comment-count-no-comments" aria-hidden="true">0</span><span class="screen-reader-text">No approved comments</span></span><a href="edit-comments.php?p=5&amp;comment_status=moderated" class="post-com-count post-com-count-pending"><span class="comment-count-pending" aria-hidden="true">1</span><span class="screen-reader-text">1 pending comment</span></a>',
		],
	] )( 'prints core’s Comments cell for %o', ( comments, html ) => {
		const row = childRow(
			template,
			child( 5, 'About', { comments } ),
			context()
		);

		expect( row.querySelector( '.column-comments' ).innerHTML ).toBe(
			`<div class="post-com-count-wrapper">${ html }</div>`
		);
	} );

	it( 'shows a title with markup or entities as text', () => {
		const title = '<img src=x onerror=alert(1)> Tom & “Jerry”';
		const row = childRow(
			template,
			child( 8, title, { children_count: 2 } ),
			context()
		);

		expect( row.querySelector( '.row-title' ).textContent ).toBe( title );
		expect( row.querySelector( 'img' ) ).toBe( null );
		expect(
			row.querySelector( '.edit a' ).getAttribute( 'aria-label' )
		).toBe( `Edit “${ title }”` );
	} );

	it( 'names the row by its title as WordPress 7.1 does, and says whose child it is', () => {
		const row = childRow(
			template,
			child( 5, 'About' ),
			context( { parentTitle: 'Company' } )
		);

		expect( row.children[ 0 ].getAttribute( 'aria-label' ) ).toBe(
			'About'
		);
		const title = row.querySelector( '.row-title' );
		expect( title.getAttribute( 'aria-describedby' ) ).toBe(
			'post-hierarchy-5'
		);
		const description = row.querySelector( '#post-hierarchy-5' );
		expect( description.className ).toBe( 'hidden' );
		expect( description.textContent ).toBe( 'Child of Company' );

		template.children[ 0 ].removeAttribute( 'aria-label' );
		expect(
			childRow(
				template,
				child( 6, 'History' ),
				context()
			).children[ 0 ].hasAttribute( 'aria-label' )
		).toBe( false );
	} );

	it( 'carries core’s lock notice, and who holds the lock', () => {
		const free = childRow( template, child( 5, 'About' ), context() );
		expect( free.querySelector( '.locked-info' ).innerHTML ).toBe(
			'<span class="locked-avatar"></span> <span class="locked-text"></span>'
		);
		expect( free.classList.contains( 'wp-locked' ) ).toBe( false );

		const held = childRow(
			template,
			child( 6, 'History', { locked_by: 'Priya' } ),
			context()
		);
		expect( held.classList.contains( 'wp-locked' ) ).toBe( true );
		expect( held.querySelector( '.locked-text' ).textContent ).toBe(
			'Priya is currently editing'
		);
	} );

	it( 'lists core’s post states after the title', () => {
		const row = childRow(
			template,
			child( 3, 'Privacy', {
				status: 'draft',
				states: [ 'Draft', 'Privacy Policy Page' ],
			} ),
			context()
		);

		expect(
			Array.from( row.querySelectorAll( 'strong .post-state' ) ).map(
				( state ) => state.textContent
			)
		).toEqual( [ 'Draft, ', 'Privacy Policy Page' ] );
		expect( row.querySelector( 'strong' ).textContent ).toBe(
			'Privacy — Draft, Privacy Policy Page'
		);
	} );

	it( 'lists the route’s states for a published page too', () => {
		const row = childRow(
			template,
			child( 3, 'Members', { states: [ 'Password protected' ] } ),
			context()
		);

		expect( row.querySelector( 'strong' ).textContent ).toBe(
			'Members — Password protected'
		);
	} );

	it( 'shows a missed schedule in core’s error style', () => {
		const row = childRow(
			template,
			child( 9, 'Launch', {
				status: 'future',
				date: {
					label: 'Missed schedule',
					date: '2026/01/01 at 9:00 am',
					missed: true,
				},
			} ),
			context()
		);

		expect( row.children[ 4 ].innerHTML ).toBe(
			'<strong class="error-message">Missed schedule</strong><br>2026/01/01 at 9:00 am'
		);
	} );

	it( 'has no “Show more details” without row actions, as core prints none', () => {
		const row = childRow(
			template,
			child( 7, 'Press', {
				edit_link: null,
				view_link: null,
				trash_link: null,
			} ),
			context()
		);

		expect( row.querySelector( '.row-actions' ) ).toBe( null );
		expect( row.querySelector( '.toggle-row' ) ).toBe( null );
	} );

	it( 'says whose child it is on a page the user may not edit', () => {
		const row = childRow(
			template,
			child( 7, 'Press', {
				edit_link: null,
				view_link: null,
				trash_link: null,
			} ),
			context( { parentTitle: 'Company' } )
		);

		const description = row.querySelector( '#post-hierarchy-7' );
		expect( description.className ).toBe( 'screen-reader-text' );
		expect( description.textContent ).toBe( ' (Child of Company)' );
		expect( description.parentElement.parentElement.tagName ).toBe(
			'STRONG'
		);
		expect( row.querySelector( '[aria-describedby]' ) ).toBe( null );
		expect( row.querySelector( 'strong' ).textContent ).toBe(
			'Press (Child of Company)'
		);
	} );

	it( 'prints no place among siblings that the caller left out', () => {
		const place = context();
		delete place.position;
		delete place.setsize;
		const row = childRow( template, child( 5, 'About' ), place );

		const cell = row.querySelector( '.kiln-hierarchy-guard-cell' );
		expect( cell.hasAttribute( 'data-position' ) ).toBe( false );
		expect( cell.hasAttribute( 'data-setsize' ) ).toBe( false );
		expect(
			childRow(
				template,
				child( 6, 'History' ),
				context()
			).querySelector( '.kiln-hierarchy-guard-cell' ).dataset
		).toMatchObject( { position: '2', setsize: '3' } );
	} );

	it( 'leaves another plugin’s column in its place, empty', () => {
		const seo = document.createElement( 'td' );
		seo.className = 'seo column-seo';
		seo.dataset.colname = 'SEO';
		seo.textContent = 'Good';
		const plain = document.createElement( 'td' );
		plain.className = 'plain';
		plain.textContent = 'Note';
		template.append( seo, plain );
		const row = childRow( template, child( 5, 'About' ), context() );

		expect(
			Array.from( row.children )
				.slice( 5 )
				.map( ( cell ) => [
					cell.className,
					cell.dataset.colname,
					cell.innerHTML,
				] )
		).toEqual( [
			[ 'seo column-seo', 'SEO', '' ],
			[ 'plain', undefined, '' ],
		] );
	} );

	it( 'keeps the tree’s place when nothing is opened', () => {
		expect( placeUrl( PLACE, 0 ) ).toBe( PLACE );
		expect( placeUrl( PLACE, 9 ) ).toBe(
			PLACE + '&kiln_hierarchy_guard_open=9'
		);
	} );
} );

describe( 'a status row under an opened page', () => {
	it( 'is one cell across the visible columns, at its subpages’ level', () => {
		mountScreen( coreRow( { id: 4, title: 'Company', children: 3 } ) );
		const { row, cell } = statusRow(
			document.getElementById( 'post-4' ),
			4,
			1
		);

		expect( row.className ).toBe( 'level-1 kiln-hierarchy-guard-status' );
		expect( row.dataset.parent ).toBe( '4' );
		expect( Array.from( row.children ) ).toEqual( [ cell ] );
		expect( cell.tagName ).toBe( 'TD' );
		expect( cell.className ).toBe( 'colspanchange' );
		// Five columns, one of them hidden.
		expect( cell.colSpan ).toBe( 4 );
	} );
} );
