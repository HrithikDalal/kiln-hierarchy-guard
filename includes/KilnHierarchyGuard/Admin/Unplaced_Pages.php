<?php
/**
 * Pages that the Tree view doesn't show.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Admin;

use KilnHierarchyGuard\Database_Read;
use KilnHierarchyGuard\Ledger;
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
		add_filter( 'the_posts', [ $this, 'correct_totals' ], 10, 2 );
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
	 * Corrects the list's totals for a page number that is too high. Core counts
	 * every page of the post type in that case.
	 *
	 * @param mixed $posts Posts of the query, unchanged.
	 * @param mixed $query The query.
	 * @return mixed
	 */
	public function correct_totals( $posts, $query ) {
		if ( $this->listed && [] === $posts && $query instanceof WP_Query && $query->is_main_query() && (int) $query->get( 'paged' ) > 1 ) {
			Tree_View::count_past_the_last_page( $query );
		}
		return $posts;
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
	 * Prints the hidden field that keeps the view when filtering, and a sentence that
	 * says which pages are listed. The script moves the sentence next to the heading.
	 *
	 * @param mixed $post_type Post type of the list.
	 * @param mixed $which     Position of the table navigation: top or bottom.
	 */
	public function controls( $post_type, $which = 'top' ): void {
		if ( 'top' === $which && $this->listed ) {
			/** This action is documented in includes/KilnHierarchyGuard/Admin/List_Table.php */
			do_action( 'kiln_hierarchy_guard_list_script' );
			printf( '<input type="hidden" name="%1$s" value="%2$s">', esc_attr( Tree_View::QUERY_VAR ), esc_attr( self::VIEW ) );
			printf( '<span class="%1$s">%2$s', esc_attr( Contract::CLASS_UNDER ), esc_html__( 'Pages whose parent is missing or in the Trash', 'kiln-hierarchy-guard' ) );
			List_Table::print_show_all( (string) $post_type, remove_query_arg( [ Tree_View::QUERY_VAR, 'paged' ] ) );
			echo '</span>';
		}
	}

	/**
	 * Counts the pages that the list shows to the current user. Core lists only the
	 * own pages of a user who can't edit those of others.
	 *
	 * @param string $post_type Post type name.
	 * @return int Number of pages, up to the cap plus one.
	 */
	private static function count( string $post_type ): int {
		$ids = self::ids( $post_type );
		if ( [] === $ids ) {
			return 0;
		}
		$object = get_post_type_object( $post_type );
		$own    = null !== $object && ! current_user_can( $object->cap->edit_others_posts );
		$query  = new WP_Query(
			[
				'post_type'      => $post_type,
				'post__in'       => $ids,
				'posts_per_page' => count( $ids ),
				'fields'         => 'ids',
				'no_found_rows'  => true,
			] + ( $own ? [ 'author' => get_current_user_id() ] : [] )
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
		$cap = Subtree::count_cap();
		$key = "unplaced:{$post_type}:{$cap}:" . wp_cache_get_last_changed( 'posts' );
		$ids = wp_cache_get( $key, Ledger::CACHE_GROUP );
		if ( is_array( $ids ) ) {
			return $ids;
		}
		$ids = Database_Read::twice( static fn(): ?array => Subtree::without_live_parent( $post_type, $cap + 1 ), null );
		if ( null === $ids ) {
			return [];
		}
		wp_cache_set( $key, $ids, Ledger::CACHE_GROUP, HOUR_IN_SECONDS );
		return $ids;
	}
}
