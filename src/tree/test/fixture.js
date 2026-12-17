/**
 * Core's list table as the Tree view prints it, for the tree script's tests.
 */

/**
 * A row's fields when a test leaves them out.
 */
const ROW = {
	level: 0,
	parent: 0,
	children: 0,
	capped: false,
	position: 1,
	setsize: 3,
	open: 0,
	extra: '',
	excerpt: '',
	wp66: false,
};

/**
 * The toggle the server prints in the cell of a row the user may open.
 *
 * @param {Object} row Row.
 * @return {string} Markup, with the separator after it.
 */
function toggleLink( row ) {
	return `<a class="kiln-hierarchy-guard-toggle" href="edit.php?post_type=page&kiln_hierarchy_guard_view=tree&kiln_hierarchy_guard_open=${ row.id }"><span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span><span class="screen-reader-text">Show the subpages of “${ row.title }”</span></a><span aria-hidden="true"> · </span>`;
}

/**
 * Core's title cell: WordPress 7.1 makes it the row's header, named by the
 * title; 6.6 prints a plain cell.
 *
 * @param {Object} row Row.
 * @return {string} Markup.
 */
function titleCell( row ) {
	const cell = row.wp66 ? 'td' : 'th';
	const name = row.wp66 ? '' : ` scope="row" aria-label="${ row.title }"`;
	const trimmed = row.excerpt
		? ` <span class="trimmed-post-excerpt">${ row.excerpt }</span>`
		: '';
	return `<${ cell } class="title column-title has-row-actions column-primary page-title" data-colname="Title"${ name }><div class="locked-info"><span class="locked-avatar"></span> <span class="locked-text"></span></div><strong><a class="row-title" href="post.php?post=${ row.id }&action=edit">${ row.title }${ trimmed }</a></strong><div class="row-actions"><span class="trash"><a href="post.php?post=${ row.id }&action=trash" class="submitdelete">Trash</a></span></div></${ cell }>`;
}

/**
 * The Hierarchy cell the plugin prints: the row's facts, its toggle, its
 * count and anything more.
 *
 * @param {Object} row Row.
 * @return {string} Markup.
 */
function hierarchyCell( row ) {
	const toggle = undefined === row.toggle ? row.children > 0 : row.toggle;
	const count = row.children
		? `<a href="edit.php?post_type=page&kiln_hierarchy_guard_under=${ row.id }">${ row.children } subpages</a>`
		: '<span aria-hidden="true">—</span>';
	const open = row.open ? ` data-open="${ row.open }"` : '';
	// The title the server names the page by, Overview::title(), escaped for the attribute: the link's own unless a test gives it.
	const name = undefined === row.name ? row.title : row.name;
	return `<td class="kiln_hierarchy_guard column-kiln_hierarchy_guard" data-colname="Hierarchy"><span class="kiln-hierarchy-guard-cell" data-children="${ row.children }" data-capped="${ row.capped ? 1 : 0 }" data-urls-change="1" data-title="${ name }" data-level="${ row.level }" data-parent="${ row.parent }" data-page="1" data-position="${ row.position }" data-setsize="${ row.setsize }"${ open }>${ toggle ? toggleLink( row ) : '' }${ count }${ row.extra }</span></td>`;
}

/**
 * One row as core prints it, with the Hierarchy cell the plugin prints.
 *
 * @param {Object}  fields          Row.
 * @param {number}  fields.id       Post ID.
 * @param {string}  fields.title    Title.
 * @param {string}  fields.name     The cell's data-title, when it isn't the title.
 * @param {number}  fields.level    Level, from 0.
 * @param {number}  fields.parent   Parent ID.
 * @param {number}  fields.children Live subpages, at most the cap.
 * @param {boolean} fields.capped   Whether more than the cap exist.
 * @param {number}  fields.position Place among its siblings.
 * @param {number}  fields.setsize  Number of its siblings.
 * @param {boolean} fields.toggle   Whether the user may open it; by default when it has subpages.
 * @param {number}  fields.open     The children page the server opened, or 0.
 * @param {string}  fields.extra    More cell markup.
 * @param {string}  fields.excerpt  The excerpt WordPress 7.1 adds to an untitled page's title, or ''.
 * @param {boolean} fields.wp66     Whether the title cell is WordPress 6.6's: a td with no name.
 * @return {string} Markup.
 */
export function coreRow( fields ) {
	const row = { ...ROW, ...fields };
	return `<tr id="post-${ row.id }" class="iedit level-${ row.level }">
		${ titleCell( row ) }
		${ hierarchyCell( row ) }
		<td class="author column-author" data-colname="Author">Sam</td>
		<td class="comments column-comments hidden" data-colname="Comments"></td>
		<td class="date column-date" data-colname="Date">Published<br>2026/09/02 at 3:04 pm</td>
	</tr>`;
}

/**
 * The screen: the tree's data, Collapse all and the table.
 *
 * @param {string} rows Row markup.
 * @return {void}
 */
export function mountScreen( rows ) {
	document.body.innerHTML = `<div class="wrap">
		<span class="kiln-hierarchy-guard-tree" hidden data-type="page" data-place="https://example.org/wp-admin/edit.php?post_type=page&kiln_hierarchy_guard_view=tree&paged=2"></span>
		<div class="alignleft actions"><a class="kiln-hierarchy-guard-collapse" href="edit.php?post_type=page&kiln_hierarchy_guard_view=tree">Collapse all</a></div>
		<table class="wp-list-table widefat fixed striped pages"><thead><tr><th id="title">Title</th><th id="kiln_hierarchy_guard">Hierarchy</th><th id="author">Author</th><th id="comments" class="hidden">Comments</th><th id="date">Date</th></tr></thead>
		<tbody id="the-list">${ rows }</tbody></table></div>`;
}

/**
 * One subpage as the hierarchy route sends it.
 *
 * @param {number} id        Post ID.
 * @param {string} title     Title.
 * @param {Object} overrides Fields to change.
 * @return {Object} Child.
 */
export function child( id, title, overrides = {} ) {
	const status = overrides.status || 'publish';
	return {
		id,
		title,
		plain_title: title,
		untitled: false,
		status,
		status_label: 'Published',
		urls_change: 'publish' === status,
		policy: 'reparent',
		classes: [
			'iedit',
			'author-other',
			`post-${ id }`,
			'type-page',
			`status-${ status }`,
			'hentry',
		],
		children_count: 0,
		children_capped: false,
		author: 'Priya',
		// get_post_states(): none for a published page.
		states: [],
		locked_by: null,
		date: { label: 'Published', date: '2026/07/19 at 9:00 am' },
		edit_link: `https://example.org/wp-admin/post.php?post=${ id }&action=edit`,
		view_link: `https://example.org/page-${ id }/`,
		trash_link: `https://example.org/wp-admin/post.php?post=${ id }&action=trash&_wpnonce=abc`,
		...overrides,
	};
}

/**
 * A page of subpages as the hierarchy route sends it for the tree, with its
 * parent's ID and the name core's "Child of" gives it ('' for an untitled
 * parent), each child with its place among all its siblings unless it names
 * its own.
 *
 * @param {Object[]}                       children Children.
 * @param {number}                         total    Children in all.
 * @param {boolean}                        hasMore  Whether a next page exists.
 * @param {boolean}                        capped   Whether more than the cap exist.
 * @param {number}                         start    How many siblings come before the first.
 * @param {{id: number, child_of: string}} parent   The parent, as the route names it: Company, the row most tests open, unless given.
 * @return {Object} Hierarchy.
 */
export function page(
	children,
	total,
	hasMore = false,
	capped = false,
	start = 0,
	parent = { id: 4, child_of: 'Company' }
) {
	return {
		id: parent.id,
		child_of: parent.child_of,
		children: children.map( ( item, index ) => ( {
			position: capped ? null : start + index + 1,
			setsize: capped ? null : total,
			...item,
		} ) ),
		children_total: total,
		children_capped: capped,
		has_more: hasMore,
	};
}
