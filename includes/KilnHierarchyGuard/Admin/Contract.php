<?php
/**
 * Names shared by the PHP and JavaScript code.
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
 * Defines the request arguments, classes, data attributes and setting keys used
 * in both PHP and JavaScript. src/common/contract.json must contain the same
 * names in the same order.
 */
final class Contract {

	/**
	 * Request arguments.
	 */
	public const PARAM_POLICY        = Trash_Choice::PARAM;
	public const PARAM_UNDER         = List_Table::QUERY_VAR;
	public const PARAM_OPEN          = Tree_View::OPEN_VAR;
	public const PARAM_CHILDREN_PAGE = Tree_View::CHILDREN_PAGE_VAR;
	public const PARAM_REDIRECT      = 'redirect';

	/**
	 * Column, action and format keys, redirect list reasons, and the Tree view's
	 * page size.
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
	 * Trash policies.
	 */
	public const POLICY_REPARENT       = Settings::POLICY_REPARENT;
	public const POLICY_TRASH_CHILDREN = Settings::POLICY_TRASH_CHILDREN;
	public const POLICY_KEEP           = Settings::POLICY_KEEP;
	public const POLICIES              = Settings::POLICIES;

	/**
	 * CSS classes.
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
	public const CLASS_NO_PARENT      = 'kiln-hierarchy-guard-no-parent';

	/**
	 * Data attributes.
	 */
	public const DATA_CHILDREN      = 'data-children';
	public const DATA_URLS_CHANGE   = 'data-urls-change';
	public const DATA_SUBPAGES_ONLY = 'data-subpages-only';
	public const DATA_FRONT         = 'data-front';
	public const DATA_FRONT_ONLY    = 'data-front-only';
	public const DATA_POLICY        = 'data-policy';
	public const DATA_TITLE         = 'data-title';
	public const DATA_LEVEL         = 'data-level';
	public const DATA_PARENT        = 'data-parent';
	public const DATA_SLUG          = 'data-slug';
	public const DATA_PAGE          = 'data-page';
	public const DATA_POSITION      = 'data-position';
	public const DATA_SETSIZE       = 'data-setsize';
	public const DATA_OPEN          = 'data-open';
	public const DATA_TYPE          = 'data-type';
	public const DATA_PLACE         = 'data-place';
	public const DATA_DESCENDANTS   = 'data-descendants';
	public const DATA_CAPPED        = 'data-capped';
	public const DATA_SERVED        = 'data-served';
	public const DATA_RECORDED      = 'data-recorded';
	public const DATA_CHANGE        = 'data-change';
	public const DATA_LABEL         = 'data-label';
	public const DATA_CONFIRM       = 'data-kiln-hierarchy-guard-confirm';
	public const DATA_CONFIRM_ONE   = 'data-kiln-hierarchy-guard-confirm-one';
	public const DATA_NONCE         = 'data-kiln-hierarchy-guard-nonce';

	/**
	 * Values of DATA_FRONT: the page is the front page, or the front page is at any
	 * level below it.
	 */
	public const FRONT_SELF  = 'self';
	public const FRONT_BELOW = 'below';

	/**
	 * Keys of the settings returned by Assets::config().
	 */
	public const CONFIG_NAMESPACE    = 'namespace';
	public const CONFIG_SERVED       = 'served';
	public const CONFIG_RECORDED     = 'recorded';
	public const CONFIG_URLS_CHANGE  = 'urlsChange';
	public const CONFIG_HAS_SUBPAGES = 'hasSubpages';
	public const CONFIG_PROVIDER     = 'provider';
	public const CONFIG_SETUP_URL    = 'setupUrl';
	public const CONFIG_POLICY_URL   = 'policyUrl';
	public const CONFIG_POLICY       = 'policy';
	public const CONFIG_POLICY_COPY  = 'policyCopy';
	public const CONFIG_POST_TYPES   = 'postTypes';
	public const CONFIG_CAP          = 'cap';
	public const CONFIG_LOCALE       = 'locale';

	/**
	 * Names in core's list table, Quick Edit and Bulk Edit markup.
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
	public const CORE_STATUS_FIELD     = '_status';
	public const CORE_PRIVATE_FIELD    = 'keep_private';
	public const CORE_ROW_ACTIONS      = 'row-actions';
	public const CORE_TRASH_ACTION     = 'trash';
	public const CORE_ACTION_SEPARATOR = ' | ';

	/**
	 * Names in core's list form. CORE_BULK_ACTION is the top bulk action selector,
	 * the only one that WP_List_Table::current_action() reads.
	 */
	public const CORE_LIST        = 'the-list';
	public const CORE_BULK_ACTION = 'action';
	public const CORE_BULK_TRASH  = 'trash';
	public const CORE_FILTER      = 'filter_action';

	/**
	 * Names used by core's Bulk Edit in inline-edit-post.js.
	 */
	public const CORE_CHECK_COLUMN = 'check-column';
	public const CORE_SELECT_ALL   = 'cb-select-all-';
	public const CORE_BULK_REMOVE  = 'ntdelbutton';
	public const CORE_SET_BULK     = 'setBulk';
	public const CORE_OPEN_EDITOR  = 'inline-editor';

	/**
	 * Names used by core's Quick Edit in inline-edit-post.js.
	 */
	public const CORE_QUICK_EDIT     = 'edit';
	public const CORE_GET_ID         = 'getId';
	public const CORE_QUICK_EDIT_ROW = 'edit-';
	public const CORE_QUICK_SAVE     = 'inline-save';
	public const CORE_POST_ID        = 'post_ID';

	/**
	 * IDs of the classic editor's Slug and Parent fields.
	 */
	public const CORE_SLUG_ID    = 'post_name';
	public const CORE_PARENT_ID  = 'parent_id';
	public const CORE_PUBLISH_ID = 'publish';

	/**
	 * Prefix of a column's class, and the class of columns hidden in Screen
	 * Options.
	 */
	public const CORE_COLUMN        = 'column-';
	public const CORE_HIDDEN_COLUMN = 'hidden';

	/**
	 * Names in the markup of edit.php and the classic editor.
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
	 * Returns escaped data attributes as HTML.
	 *
	 * @param array<string,int|string> $values Values keyed by attribute name.
	 * @return string The attributes, each preceded by a space.
	 */
	public static function attributes( array $values ): string {
		$html = '';
		foreach ( $values as $name => $value ) {
			$html .= sprintf( ' %1$s="%2$s"', esc_attr( $name ), esc_attr( (string) $value ) );
		}
		return $html;
	}

	/**
	 * Prints escaped data attributes.
	 *
	 * @param array<string,int|string> $values Values keyed by attribute name.
	 */
	public static function print_attributes( array $values ): void {
		foreach ( $values as $name => $value ) {
			printf( ' %1$s="%2$s"', esc_attr( $name ), esc_attr( (string) $value ) );
		}
	}
}
