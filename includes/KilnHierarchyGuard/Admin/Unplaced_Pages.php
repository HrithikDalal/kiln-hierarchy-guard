<?php
/**
 * Pages that the Tree view doesn't show.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Admin;

use KilnHierarchyGuard\Database_Read;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Subtree;
use WP_Query;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Prints a line above the Tree when live pages have a parent that is missing or in
 * the Trash, and lists these pages.
 */
final class Unplaced_Pages {

	/**
	 * Value of Tree_View::QUERY_VAR that lists these pages.
	 */
	public const VIEW = 'unplaced';

	/**
	 * Tree view.
	 *
	 * @var Tree_View
	 */
	private Tree_View $tree;

	/**
	 * Whether the current list shows these pages.
	 *
	 * @var bool
	 */
	private bool $listed = false;

	/**
	 * Constructor.
	 *
	 * @param Tree_View $tree Tree view.
	 */
	public function __construct( Tree_View $tree ) {
		$this->tree = $tree;
	}

	/**
	 * Hooks into core.
	 */
	public function register(): void {
		add_filter( 'request', [ $this, 'filter_request' ] );
		add_action( 'admin_notices', [ $this, 'render' ] );
		add_action( 'restrict_manage_posts', [ $this, 'controls' ], 10, 2 );
	}

	/**
	 * Limits the list to these pages in their view. An array orderby makes core
	 * paginate the query instead of loading every page.
	 *
	 * @param mixed $vars Query vars.
	 * @return mixed
	 */
	public function filter_request( $vars ) {
		$this->listed = false;
		if ( ! is_array( $vars ) || ! is_admin() || 'edit.php' !== ( $GLOBALS['pagenow'] ?? '' ) || self::VIEW !== ( $vars[ Tree_View::QUERY_VAR ] ?? '' ) ) {
			return $vars;
		}
		$type = $vars['post_type'] ?? '';
		if ( ! is_string( $type ) || ! Post_Types::is_supported( $type ) ) {
			return $vars;
		}
		List_Table::limit_parent_field( $type );
		$this->listed     = true;
		$ids              = self::ids( $type );
		$vars['post__in'] = [] !== $ids ? $ids : [ 0 ];
		return Tree_View::paginated( $vars, $type );
	}

	/**
	 * Prints the line above the Tree.
	 */
	public function render(): void {
		if ( Tree_View::MODE_TREE !== $this->tree->mode() ) {
			return;
		}
		$type  = (string) get_current_screen()->post_type;
		$count = self::count( $type );
		if ( 0 === $count ) {
			return;
		}
		$cap = Subtree::count_cap();
		$n   = min( $count, $cap );
		printf(
			'<div class="notice notice-info"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: %s: number of pages, such as 3 or 1,000+. */
					_n( '%s page has a parent that is missing or in the Trash, so the Tree doesn’t show it.', '%s pages have a parent that is missing or in the Trash, so the Tree doesn’t show them.', $n, 'kiln-hierarchy-guard' ),
					Subtree::format_count( $n, $count > $cap )
				)
			),
			esc_url( add_query_arg( Tree_View::QUERY_VAR, self::VIEW, Tree_View::url( $type ) ) ),
			esc_html( _n( 'View this page', 'View these pages', $n, 'kiln-hierarchy-guard' ) )
		);
	}

	/**
	 * Prints the hidden field that keeps the view when filtering.
	 *
	 * @param mixed $post_type Post type of the list. Not used.
	 * @param mixed $which     Position of the table navigation: top or bottom.
	 */
	public function controls( $post_type, $which = 'top' ): void {
		if ( 'top' === $which && $this->listed ) {
			/** This action is documented in includes/KilnHierarchyGuard/Admin/List_Table.php */
			do_action( 'kiln_hierarchy_guard_list_script' );
			printf( '<input type="hidden" name="%1$s" value="%2$s">', esc_attr( Tree_View::QUERY_VAR ), esc_attr( self::VIEW ) );
		}
	}

	/**
	 * Counts the pages that the list shows to the current user.
	 *
	 * @param string $post_type Post type name.
	 * @return int Number of pages, up to the cap plus one.
	 */
	private static function count( string $post_type ): int {
		$ids = self::ids( $post_type );
		if ( [] === $ids ) {
			return 0;
		}
		$query = new WP_Query(
			[
				'post_type'      => $post_type,
				'post__in'       => $ids,
				'posts_per_page' => count( $ids ),
				'fields'         => 'ids',
				'no_found_rows'  => true,
			]
		);
		return count( $query->posts );
	}

	/**
	 * Returns the IDs of these pages.
	 *
	 * @param string $post_type Post type name.
	 * @return int[] IDs, up to the cap plus one.
	 */
	private static function ids( string $post_type ): array {
		return Database_Read::twice( static fn(): array => Subtree::without_live_parent( $post_type, Subtree::count_cap() + 1 ), [] );
	}
}
