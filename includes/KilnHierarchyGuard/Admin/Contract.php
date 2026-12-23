<?php
/**
 * The names the server prints and the scripts read.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Admin;

use KilnHierarchyGuard\Export\Csv;
use KilnHierarchyGuard\Redirects\Pairs;
use KilnHierarchyGuard\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every name shared by the PHP that prints a screen and the script that
 * reads it: request arguments, keys, classes, data attributes and the keys
 * of the settings printed before each bundle. A name is born here, or taken
 * here from the class that owns it, and the PHP prints it through this
 * class. src/common/contract.json mirrors these constants, name for name
 * and in this order, and the scripts import it; ContractTest fails when the
 * two differ.
 */
final class Contract {

	/**
	 * Request arguments: the trash dialog's policy, the list's subtree
	 * filter, the Tree view's opened page and its page of subpages, and the
	 * Redirects tab's selected rows.
	 */
	public const PARAM_POLICY        = Trash_Choice::PARAM;
	public const PARAM_UNDER         = List_Table::QUERY_VAR;
	public const PARAM_OPEN          = Tree_View::OPEN_VAR;
	public const PARAM_CHILDREN_PAGE = Tree_View::CHILDREN_PAGE_VAR;
	public const PARAM_REDIRECT      = 'redirect';

	/**
	 * Keys and values: the Hierarchy column, the "View subpages" row action,
	 * the Redirects tab's bulk Delete, dismissing the nudge, the generic CSV
	 * layout, why an old URL has no new one, and how many subpages the Tree
	 * view loads at a time.
	 */
	public const COLUMN_HIERARCHY   = List_Table::COLUMN;
	public const ACTION_SUBPAGES    = 'kiln_hierarchy_guard_subpages';
	public const ACTION_DELETE      = Redirect_Edit::ACTION_BULK_DELETE;
	public const ACTION_NUDGE       = Notices::NUDGE_ACTION;
	public const CSV_GENERIC        = Csv::GENERIC;
	public const REASON_IN_USE      = Pairs::REASON_IN_USE;
	public const REASON_UNPUBLISHED = Pairs::REASON_UNPUBLISHED;
	public const REASON_TRASH       = Pairs::REASON_TRASH;
	public const REASON_NONE        = Pairs::REASON_NONE;
	public const TREE_PER_PAGE      = Tree_View::PER_PAGE;

	/**
	 * The trash policies, each, and all of them in the setting's order: the
	 * dialog offers them, sends one, and keeps words for each.
	 */
	public const POLICY_REPARENT       = Settings::POLICY_REPARENT;
	public const POLICY_TRASH_CHILDREN = Settings::POLICY_TRASH_CHILDREN;
	public const POLICY_KEEP           = Settings::POLICY_KEEP;
	public const POLICIES              = Settings::POLICIES;

	/**
	 * Classes: the Hierarchy cell and its parts in the Tree view, the Tree
	 * view's settings, Collapse all and Back to the tree, the classic
	 * editor's box, the filter's subtitle, the URLs notice, its View
	 * redirects link and the divider before its Set up redirects, and the
	 * nudge.
	 */
	public const CLASS_CELL           = 'kiln-hierarchy-guard-cell';
	public const CLASS_TOGGLE         = 'kiln-hierarchy-guard-toggle';
	public const CLASS_MORE           = 'kiln-hierarchy-guard-more';
	public const CLASS_HIDDEN         = 'kiln-hierarchy-guard-hidden';
	public const CLASS_CAPPED         = 'kiln-hierarchy-guard-capped';
	public const CLASS_TREE           = 'kiln-hierarchy-guard-tree';
	public const CLASS_COLLAPSE       = 'kiln-hierarchy-guard-collapse';
	public const CLASS_BACK           = 'kiln-hierarchy-guard-back';
	public const CLASS_BOX            = 'kiln-hierarchy-guard-box';
	public const CLASS_UNDER          = 'kiln-hierarchy-guard-under';
	public const CLASS_URLS           = 'kiln-hierarchy-guard-urls';
	public const CLASS_VIEW_REDIRECTS = 'kiln-hierarchy-guard-view-redirects';
	public const CLASS_DIVIDER        = 'kiln-hierarchy-guard-divider';
	public const CLASS_NUDGE          = 'kiln-hierarchy-guard-nudge';

	/**
	 * Data attributes: a row's facts on its Hierarchy cell, its own trash
	 * policy and its title among them, the Tree view's settings, the classic editor box's
	 * counts and the page's saved slug and parent, the URLs notice's
	 * change, the questions a Delete on the Redirects tab asks, and the
	 * nonce that dismisses the nudge.
	 */
	public const DATA_CHILDREN    = 'data-children';
	public const DATA_URLS_CHANGE = 'data-urls-change';
	public const DATA_POLICY      = 'data-policy';
	public const DATA_TITLE       = 'data-title';
	public const DATA_LEVEL       = 'data-level';
	public const DATA_PARENT      = 'data-parent';
	public const DATA_SLUG        = 'data-slug';
	public const DATA_PAGE        = 'data-page';
	public const DATA_POSITION    = 'data-position';
	public const DATA_SETSIZE     = 'data-setsize';
	public const DATA_OPEN        = 'data-open';
	public const DATA_TYPE        = 'data-type';
	public const DATA_PLACE       = 'data-place';
	public const DATA_DESCENDANTS = 'data-descendants';
	public const DATA_CAPPED      = 'data-capped';
	public const DATA_SERVED      = 'data-served';
	public const DATA_CHANGE      = 'data-change';
	public const DATA_LABEL       = 'data-label';
	public const DATA_CONFIRM     = 'data-kiln-hierarchy-guard-confirm';
	public const DATA_CONFIRM_ONE = 'data-kiln-hierarchy-guard-confirm-one';
	public const DATA_NONCE       = 'data-kiln-hierarchy-guard-nonce';

	/**
	 * The keys of the settings printed before each bundle, Assets::config().
	 */
	public const CONFIG_NAMESPACE   = 'namespace';
	public const CONFIG_SERVED      = 'served';
	public const CONFIG_URLS_CHANGE = 'urlsChange';
	public const CONFIG_PROVIDER    = 'provider';
	public const CONFIG_SETUP_URL   = 'setupUrl';
	public const CONFIG_POLICY_URL  = 'policyUrl';
	public const CONFIG_POLICY      = 'policy';
	public const CONFIG_POLICY_COPY = 'policyCopy';
	public const CONFIG_POST_TYPES  = 'postTypes';
	public const CONFIG_CAP         = 'cap';
	public const CONFIG_LOCALE      = 'locale';
	public const CONFIG_REST_NONCE  = 'restNonce';
	public const CONFIG_REST_URL    = 'restUrl';

	/**
	 * Core's own names the scripts read from the list screen: a row's id (a
	 * prefix before the post ID), its checkbox, its Title cell and title
	 * link, the column name each cell carries, the Bulk Edit form, the save
	 * bar and the Slug and Parent fields of Quick Edit and Bulk Edit, the
	 * row actions, the Trash action, and the separator core puts after each
	 * action but the last. Core prints them; ContractTest
	 * renders core's markup and finds each one.
	 */
	public const CORE_ROW_ID           = 'post-';
	public const CORE_ROW_BOX          = 'post[]';
	public const CORE_TITLE_COLUMN     = 'column-title';
	public const CORE_ROW_TITLE        = 'row-title';
	public const CORE_COLUMN_NAME      = 'data-colname';
	public const CORE_BULK_EDIT        = 'bulk-edit';
	public const CORE_SAVE_BAR         = 'inline-edit-save';
	public const CORE_SLUG_FIELD       = 'post_name';
	public const CORE_PARENT_FIELD     = 'post_parent';
	public const CORE_ROW_ACTIONS      = 'row-actions';
	public const CORE_TRASH_ACTION     = 'trash';
	public const CORE_ACTION_SEPARATOR = ' | ';

	/**
	 * Core's names around the rows that the trash guard and the Redirects
	 * tab read, and their servers too: the rows' table body, the
	 * bulk action selector, the bulk Trash among its options, and the Filter
	 * button, which runs no action. The selector is the top one, the only
	 * one WP_List_Table::current_action() reads; core's script copies the
	 * bottom one's choice to it.
	 */
	public const CORE_LIST        = 'the-list';
	public const CORE_BULK_ACTION = 'action';
	public const CORE_BULK_TRASH  = 'trash';
	public const CORE_FILTER      = 'filter_action';

	/**
	 * Core's names the Bulk Edit warning reads: the rows' checkbox column
	 * and its select-all boxes (an id prefix before 1 or 2), and, from
	 * core's inline-edit-post.js, the × button that takes a page out of the
	 * selection, the setBulk() that opens the form, and the class core's
	 * script gives the inline editor it opens.
	 */
	public const CORE_CHECK_COLUMN = 'check-column';
	public const CORE_SELECT_ALL   = 'cb-select-all-';
	public const CORE_BULK_REMOVE  = 'ntdelbutton';
	public const CORE_SET_BULK     = 'setBulk';
	public const CORE_OPEN_EDITOR  = 'inline-editor';

	/**
	 * Core's names in inline-edit-post.js the Quick Edit warning reads: the
	 * method that opens a row's form and the one that reads its post ID,
	 * the form's id (a prefix before the post ID), and the Ajax request's
	 * action and post ID that save it.
	 */
	public const CORE_QUICK_EDIT     = 'edit';
	public const CORE_GET_ID         = 'getId';
	public const CORE_QUICK_EDIT_ROW = 'edit-';
	public const CORE_QUICK_SAVE     = 'inline-save';
	public const CORE_POST_ID        = 'post_ID';

	/**
	 * Core's classic editor fields the confirmation compares with the saved
	 * values the box prints: the Slug field's id, and the Parent field's,
	 * whose "(no parent)" is empty.
	 */
	public const CORE_SLUG_ID   = 'post_name';
	public const CORE_PARENT_ID = 'parent_id';

	/**
	 * Core's names in a row the Tree view copies for a loaded subpage: the
	 * prefix before each cell's column name, and the class of a column
	 * hidden in Screen Options.
	 */
	public const CORE_COLUMN        = 'column-';
	public const CORE_HIDDEN_COLUMN = 'hidden';

	/**
	 * Core's names its admin templates and post.js print, which the scripts
	 * read: the Pages list's form, the line that ends its heading, its
	 * updated notice, the page's wrapper and the search's subtitle in
	 * edit.php; the classic editor's form in edit-form-advanced.php, and its
	 * preview field, printed by post_submit_meta_box(), with the value
	 * post.js writes into it for Preview Changes.
	 */
	public const CORE_LIST_FORM     = 'posts-filter';
	public const CORE_HEADER_END    = 'wp-header-end';
	public const CORE_MESSAGE       = 'message';
	public const CORE_WRAP          = 'wrap';
	public const CORE_SUBTITLE      = 'subtitle';
	public const CORE_EDIT_FORM     = 'post';
	public const CORE_PREVIEW_FIELD = 'wp-preview';
	public const CORE_PREVIEW_VALUE = 'dopreview';

	/**
	 * Data attributes, each named by a DATA_ constant, escaped.
	 *
	 * @param array<string,int|string> $values Values, by attribute name.
	 * @return string HTML: each attribute after a space.
	 */
	public static function attributes( array $values ): string {
		$html = '';
		foreach ( $values as $name => $value ) {
			$html .= sprintf( ' %1$s="%2$s"', esc_attr( $name ), esc_attr( (string) $value ) );
		}
		return $html;
	}

	/**
	 * Prints data attributes as attributes() writes them, each escaped as it
	 * is printed.
	 *
	 * @param array<string,int|string> $values Values, by attribute name.
	 */
	public static function print_attributes( array $values ): void {
		foreach ( $values as $name => $value ) {
			printf( ' %1$s="%2$s"', esc_attr( $name ), esc_attr( (string) $value ) );
		}
	}
}
