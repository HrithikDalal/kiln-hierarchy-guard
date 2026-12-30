/**
 * Markup and REST responses for the Tree view tests.
 */

/**
 * Texts of core's rows, as the REST route sends them.
 */
export const TEXTS = {
	edit_text: 'Edit',
	edit_label: 'Edit “%s”',
	trash_text: 'Trash',
	trash_label: 'Move “%s” to the Trash',
	view_text: 'View',
	view_label: 'View “%s”',
	details: 'Show more details',
	no_author: '(no author)',
	no_title: 'no title',
	child_of: 'Child of %s',
	locked: '%s is currently editing',
};

/**
 * Default values of a row.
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
 * Returns the toggle link that the server prints in the Hierarchy cell.
 *
 * @param {Object} row Row.
 * @return {string} Markup of the link.
 */
function toggleLink( row ) {
	return `<a class="kiln-hierarchy-guard-toggle" href="edit.php?post_type=page&kiln_hierarchy_guard_view=tree&kiln_hierarchy_guard_open=${ row.id }"><span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span><span class="screen-reader-text">Show the subpages of “${ row.title }”</span></a>`;
}

/**
 * Returns the title cell. In WordPress 7.1 it is a row header with an
 * aria-label; in 6.6 it is a plain cell.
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
 * Returns the Hierarchy cell.
 *
 * @param {Object} row Row.
 * @return {string} Markup.
 */
function hierarchyCell( row ) {
	const toggle = undefined === row.toggle ? row.children > 0 : row.toggle;
	const count = row.children
		? `<a href="edit.php?post_type=page&kiln_hierarchy_guard_under=${ row.id }"><span>${ row.children } subpages</span></a>`
		: '<span aria-hidden="true">—</span>';
	const open = row.open ? ` data-open="${ row.open }"` : '';
	// The title without markup, unless the test sets another name.
	const name = undefined === row.name ? row.title : row.name;
	return `<td class="kiln_hierarchy_guard column-kiln_hierarchy_guard" data-colname="Hierarchy"><span class="kiln-hierarchy-guard-cell" data-children="${ row.children }" data-capped="${ row.capped ? 1 : 0 }" data-urls-change="1" data-title="${ name }" data-level="${ row.level }" data-parent="${ row.parent }" data-page="1" data-position="${ row.position }" data-setsize="${ row.setsize }"${ open }>${ toggle ? toggleLink( row ) : '' }${ count }${ row.extra }</span></td>`;
}

/**
 * Returns the markup of a row.
 *
 * @param {Object}  fields          Row.
 * @param {number}  fields.id       Post ID.
 * @param {string}  fields.title    Title.
 * @param {string}  fields.name     Value of the cell's data-title attribute. Defaults to the title.
 * @param {number}  fields.level    Level, from 0.
 * @param {number}  fields.parent   Parent ID.
 * @param {number}  fields.children Number of subpages up to the cap.
 * @param {boolean} fields.capped   Whether there are more subpages than the cap.
 * @param {number}  fields.position Position among the siblings.
 * @param {number}  fields.setsize  Number of siblings, including the page.
 * @param {boolean} fields.toggle   Whether the row has a toggle. Defaults to whether it has subpages.
 * @param {number}  fields.open     Page number of the opened subpages, or 0.
 * @param {string}  fields.extra    Additional markup for the Hierarchy cell.
 * @param {string}  fields.excerpt  Excerpt that WordPress 7.1 adds to an untitled page, or an empty string.
 * @param {boolean} fields.wp66     Whether to use the title cell of WordPress 6.6.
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
 * Renders the Tree view with the given rows.
 *
 * @param {string} rows Markup of the rows.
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
 * Returns a subpage in the format of the REST route.
 *
 * @param {number} id        Post ID.
 * @param {string} title     Title.
 * @param {Object} overrides Fields to override.
 * @return {Object} Subpage.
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
		author_id: 9,
		comments: {
			approved: 0,
			pending: 0,
			approved_text: 'No comments',
			pending_text: 'No comments',
		},
		// A published page has no states.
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
 * Returns a page of subpages in the format of the REST route.
 *
 * @param {Object[]}                       children Subpages.
 * @param {number}                         total    Total number of subpages.
 * @param {boolean}                        hasMore  Whether there is a next page.
 * @param {boolean}                        capped   Whether there are more subpages than the cap.
 * @param {number}                         start    Number of siblings before the first subpage.
 * @param {{id: number, child_of: string}} parent   ID of the parent and its name in "Child of".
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
		texts: TEXTS,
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
