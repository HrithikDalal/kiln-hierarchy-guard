<?php
/**
 * The Tree view of a supported list screen.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Admin;

use KilnHierarchyGuard\Overview;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Subtree;
use WP_Post;
use WP_Query;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds "Tree" to the views row of every supported list screen. The Tree view
 * is core's own list table: the top level comes from core's query with
 * post_parent 0 in menu order then title, by the screen's Number of items,
 * and a search lists the matches at any level, flat. The list-table script
 * loads subpages 50 at a time from the hierarchy route. Without JavaScript a
 * toggle reloads the view opened at one page: the path down to it and its
 * page of 50 subpages are put after their parents in core's results, so core
 * prints them. Nothing here reads every top-level post:
 * Subtree::ordered_children() is never asked for parent 0.
 */
final class Tree_View {

	public const QUERY_VAR         = 'kiln_hierarchy_guard_view';
	public const VIEW              = 'tree';
	public const OPEN_VAR          = 'kiln_hierarchy_guard_open';
	public const CHILDREN_PAGE_VAR = 'kiln_hierarchy_guard_children_page';
	public const SCRIPT            = 'kiln_hierarchy_guard_tree_script';

	/**
	 * Subpages shown under an opened page at a time, here and by the
	 * script: as many as the hierarchy route reads at once.
	 */
	public const PER_PAGE = Overview::MAX_CHILDREN_PER_PAGE;

	/**
	 * Which Tree view a list shows: the tree, a search in it, or none.
	 */
	public const MODE_TREE   = 'tree';
	public const MODE_SEARCH = 'search';
	public const MODE_NONE   = 'none';

	/**
	 * What the screen knows about each tree row, by post ID: its level, its
	 * parent, its place among its siblings, for an opened row the page of
	 * subpages shown, whether more follow, and whether that page holds
	 * none the user may read.
	 *
	 * @var array<int,array{level:int,parent:int,position:int|null,setsize:int|null,page:int,open:bool,shown:int,more:bool,capped:bool,hidden:bool}>
	 */
	private array $rows = [];

	/**
	 * Hooks into core.
	 */
	public function register(): void {
		add_filter( 'request', [ $this, 'filter_request' ] );
		add_filter( 'the_posts', [ $this, 'open_levels' ], 10, 2 );
		add_action( 'load-edit.php', [ $this, 'load' ] );
	}

	/**
	 * The Tree view's URL for a post type.
	 *
	 * @param string $post_type Post type name.
	 * @return string
	 */
	public static function url( string $post_type ): string {
		return add_query_arg(
			[
				'post_type'     => $post_type,
				self::QUERY_VAR => self::VIEW,
			],
			admin_url( 'edit.php' )
		);
	}

	/**
	 * Which Tree view the request asks for on a post type's list: the tree,
	 * a search in it, or none. The subtree filter and the Trash are views of
	 * their own.
	 *
	 * @param string $post_type Post type of the list.
	 * @return string One of the MODE_ constants.
	 */
	public function mode( string $post_type ): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list views, like core's own.
		if ( ! self::on_list() || ! Post_Types::is_supported( $post_type ) ) {
			return self::MODE_NONE;
		}
		$view   = isset( $_GET[ self::QUERY_VAR ] ) ? sanitize_key( wp_unslash( $_GET[ self::QUERY_VAR ] ) ) : '';
		$status = isset( $_GET['post_status'] ) ? sanitize_key( wp_unslash( $_GET['post_status'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( self::VIEW !== $view || List_Table::under() > 0 || ! in_array( $status, [ '', 'all' ], true ) ) {
			return self::MODE_NONE;
		}
		return self::searching() ? self::MODE_SEARCH : self::MODE_TREE;
	}

	/**
	 * Whether the list searches: the box holds more than spaces. A search
	 * of tags only is still a search, which finds nothing.
	 *
	 * @return bool
	 */
	private static function searching(): bool {
		return self::read_search()[0];
	}

	/**
	 * Whether the search is markup alone, which leaves nothing to search
	 * for: both sanitize_text_field() and wp_strip_all_tags() empty it.
	 * sanitize_text_field() alone also empties "%20", which the list
	 * searches as text; wp_strip_all_tags() alone also empties "<5".
	 *
	 * @return bool
	 */
	private static function markup_alone(): bool {
		return self::read_search()[1];
	}

	/**
	 * The search box, read once: whether it holds more than spaces, and
	 * whether it is markup alone (markup_alone()).
	 *
	 * @return array{0:bool,1:bool}
	 */
	private static function read_search(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A read-only list argument.
		return isset( $_GET['s'] ) && is_string( $_GET['s'] ) ? (array) filter_var( wp_unslash( $_GET['s'] ), FILTER_CALLBACK, [ 'options' => [ self::class, 'search_facts' ] ] ) : [ false, true ];
	}

	/**
	 * What read_search() gives for the box's text.
	 *
	 * @param string $raw The box, unslashed.
	 * @return array{0:bool,1:bool}
	 */
	private static function search_facts( string $raw ): array {
		return [ 1 === preg_match( Redirects_Table::TYPED, $raw ), '' === sanitize_text_field( $raw ) && '' === wp_strip_all_tags( $raw ) ];
	}

	/**
	 * Hooks the Tree view's pieces into the list screen being loaded.
	 */
	public function load(): void {
		$this->keep_page_on_undo();
		$type = self::screen_type();
		if ( ! Post_Types::is_supported( $type ) ) {
			return;
		}
		add_filter( "views_edit-{$type}", [ $this, 'views' ] );
		$mode = $this->mode( $type );
		if ( self::MODE_NONE === $mode ) {
			return;
		}
		add_filter( "manage_{$type}_posts_columns", [ $this, 'columns' ], 20 );
		add_filter( "bulk_actions-edit-{$type}", [ $this, 'bulk_actions' ] );
		add_filter( 'quick_edit_enabled_for_post_type', '__return_false' );
		// Core still prints its hidden Quick Edit and Bulk Edit forms, each with a Parent dropdown of every page.
		add_filter( 'quick_edit_dropdown_pages_args', [ $this, 'no_parent_pages' ] );
		add_action( 'restrict_manage_posts', [ $this, 'controls' ], 10, 2 );
		add_action( 'manage_posts_extra_tablenav', [ $this, 'collapse_all' ] );
		if ( self::MODE_TREE === $mode ) {
			add_filter( 'admin_body_class', [ $this, 'body_class' ] );
			// A search's rows are core's, and the browser's referrer already returns to the results.
			add_filter( 'page_row_actions', [ $this, 'row_actions' ], 20, 2 );
		}
	}

	/**
	 * Core's hidden Quick Edit and Bulk Edit forms can't be reached from the
	 * tree, so their Parent dropdowns read no pages: one ID that matches
	 * nothing, and core prints no dropdown.
	 *
	 * @param mixed $args wp_dropdown_pages() arguments.
	 * @return mixed
	 */
	public function no_parent_pages( $args ) {
		if ( is_array( $args ) ) {
			$args['include'] = [ 0 ];
		}
		return $args;
	}

	/**
	 * Adds "Tree" to the views row.
	 *
	 * @param mixed $views Views, by key.
	 * @return mixed
	 */
	public function views( $views ) {
		$type = self::screen_type();
		if ( ! is_array( $views ) || ! Post_Types::is_supported( $type ) ) {
			return $views;
		}
		$views['kiln_hierarchy_guard_tree'] = sprintf(
			'<a href="%1$s"%2$s>%3$s</a>',
			esc_url( self::url( $type ) ),
			self::MODE_NONE !== $this->mode( $type ) ? ' class="current" aria-current="page"' : '',
			esc_html_x( 'Tree', 'list view', 'kiln-hierarchy-guard' )
		);
		return $views;
	}

	/**
	 * Limits core's list query to the top level, or for a search to the
	 * matches at any level, in menu order then title as an array, so core
	 * pages it by the screen's Number of items instead of loading every page
	 * for its indented tree mode. A column's own sort is left to core.
	 *
	 * @param mixed $vars Query vars.
	 * @return mixed
	 */
	public function filter_request( $vars ) {
		if ( ! is_array( $vars ) || ! self::on_list() ) {
			return $vars;
		}
		$type = isset( $vars['post_type'] ) && is_string( $vars['post_type'] ) ? $vars['post_type'] : '';
		$mode = $this->mode( $type );
		if ( self::MODE_NONE === $mode ) {
			return $vars;
		}
		$vars = match ( $mode ) {
			self::MODE_TREE   => [ 'post_parent' => 0 ] + $vars,
			self::MODE_SEARCH => self::search_vars( $vars ),
		};
		if ( 'menu_order title' === ( $vars['orderby'] ?? '' ) ) {
			$vars['orderby'] = [
				'menu_order' => 'ASC',
				'title'      => 'ASC',
			];
			unset( $vars['fields'], $vars['posts_per_archive_page'] );
			$vars['posts_per_page'] = List_Table::per_page( $type );
		}
		return $vars;
	}

	/**
	 * A search's query vars. Markup alone leaves nothing to search for: no
	 * page matches it, as on the Redirects tab. Text such as "%20" is
	 * searched as the list searches it.
	 *
	 * @param array<string,mixed> $vars Query vars.
	 * @return array<string,mixed>
	 */
	private static function search_vars( array $vars ): array {
		if ( self::markup_alone() ) {
			$vars['post__in'] = [ 0 ];
		}
		return $vars;
	}

	/**
	 * Notes each top-level row's place and, with kiln_hierarchy_guard_open, puts
	 * the opened page's rows after their parent in core's results, so core
	 * prints them as its own rows with its level-N class. Each level above
	 * the opened page shows only the page that leads down to it; the opened
	 * page shows its page of 50 subpages, kiln_hierarchy_guard_children_page. A
	 * page past the view's last one gets the view's own count, so core sends
	 * the user to its last page.
	 *
	 * @param mixed $posts Posts.
	 * @param mixed $query Query.
	 * @return mixed
	 */
	public function open_levels( $posts, $query ) {
		if ( ! is_array( $posts ) || ! $query instanceof WP_Query || ! self::on_list() || ! $query->is_main_query() ) {
			return $posts;
		}
		$type = $query->get( 'post_type' );
		$mode = is_string( $type ) ? $this->mode( $type ) : self::MODE_NONE;
		if ( self::MODE_NONE === $mode ) {
			return $posts;
		}
		if ( [] === $posts && (int) $query->get( 'paged' ) > 1 ) {
			self::count_past_the_last_page( $query );
			return $posts;
		}
		return self::MODE_TREE === $mode ? $this->place_top_level( $posts, $query, $type ) : $posts;
	}

	/**
	 * Past the last page core finds nothing and counts every page of the
	 * type instead; one row of the view's own query gives its count, so core
	 * sends the user to its last page.
	 *
	 * @param WP_Query $query The list's query.
	 */
	private static function count_past_the_last_page( WP_Query $query ): void {
		$count                = new WP_Query(
			array_merge(
				$query->query_vars,
				[
					'paged'                  => 1,
					'posts_per_page'         => 1,
					'fields'                 => 'ids',
					'no_found_rows'          => false,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				]
			)
		);
		$per_page             = (int) $query->get( 'posts_per_page' );
		$query->found_posts   = (int) $count->found_posts;
		$query->max_num_pages = $per_page > 0 ? (int) ceil( $query->found_posts / $per_page ) : 1;
	}

	/**
	 * Notes each top-level row's place, and puts the opened page's rows after
	 * their parent.
	 *
	 * @param array<int,mixed> $posts Core's top-level rows.
	 * @param WP_Query         $query The list's query.
	 * @param string           $type  Post type name.
	 * @return array<int,mixed> The rows core prints.
	 */
	private function place_top_level( array $posts, WP_Query $query, string $type ): array {
		$start      = ( max( 1, (int) $query->get( 'paged' ) ) - 1 ) * List_Table::per_page( $type );
		$total      = (int) $query->found_posts;
		$chain      = $this->chain( self::opened(), $type );
		$this->rows = [];
		$out        = [];
		foreach ( array_values( $posts ) as $index => $post ) {
			$out[] = $post;
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			$this->rows[ (int) $post->ID ] = self::fact( 0, 0, $start + $index + 1, $total, 1 );
			if ( [] !== $chain && (int) $post->ID === $chain[0] ) {
				$this->open( $chain, 0, $type, $out );
			}
		}
		return $out;
	}

	/**
	 * What the screen knows about a tree row, or null when it is not one.
	 *
	 * @param int $post_id Post ID.
	 * @return array{level:int,parent:int,position:int|null,setsize:int|null,page:int,open:bool,shown:int,more:bool,capped:bool,hidden:bool}|null
	 */
	public function row( int $post_id ): ?array {
		return $this->rows[ $post_id ] ?? null;
	}

	/**
	 * The Tree view at its current page and sort, opened at a page, and at a
	 * page of that page's subpages. Only the view's own arguments are kept.
	 *
	 * @param string $post_type     Post type name.
	 * @param int    $open          Page to open, or 0 for none.
	 * @param int    $children_page Page of its subpages, from 1.
	 * @return string
	 */
	public static function place_url( string $post_type, int $open = 0, int $children_page = 1 ): string {
		$args = self::carried() + [
			self::OPEN_VAR          => $open > 0 ? $open : null,
			self::CHILDREN_PAGE_VAR => $open > 0 && $children_page > 1 ? $children_page : null,
		];
		return add_query_arg( array_filter( $args, static fn( $value ): bool => null !== $value ), self::url( $post_type ) );
	}

	/**
	 * The view's own arguments the request carries, as core carries them: a
	 * sort, its order, a month and a page past the first. One left out is
	 * null.
	 *
	 * @return array<string,int|string|null>
	 */
	private static function carried(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list arguments.
		$orderby = isset( $_GET['orderby'] ) ? sanitize_text_field( wp_unslash( $_GET['orderby'] ) ) : '';
		$order   = isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$month = self::number( 'm' );
		$paged = self::number( 'paged' );
		return [
			// add_query_arg() doesn't encode: a sort with & or # would add arguments or a fragment.
			'orderby' => '' !== $orderby ? rawurlencode( $orderby ) : null,
			'order'   => in_array( $order, [ 'asc', 'desc' ], true ) ? $order : null,
			'm'       => $month > 0 ? $month : null,
			'paged'   => $paged > 1 ? $paged : null,
		];
	}

	/**
	 * A list argument of the request as a number, through absint(): 0 when
	 * it is missing or not a string.
	 *
	 * @param string $key Argument.
	 * @return int
	 */
	private static function number( string $key ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A read-only list argument.
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? absint( wp_unslash( $_GET[ $key ] ) ) : 0;
	}

	/**
	 * The tree has no checkbox column: its loaded subpages are not core's rows.
	 *
	 * @param mixed $columns Columns.
	 * @return mixed
	 */
	public function columns( $columns ) {
		if ( is_array( $columns ) ) {
			unset( $columns['cb'] );
		}
		return $columns;
	}

	/**
	 * The tree has no bulk actions.
	 *
	 * @return array<string,string>
	 */
	public function bulk_actions(): array {
		return [];
	}

	/**
	 * The trash link carries the tree's place as core's _wp_http_referer, so
	 * core's redirect after the trash lands on the same page of top-level
	 * pages, opened at the trashed page's parent.
	 *
	 * @param mixed $actions Row actions.
	 * @param mixed $post    Post.
	 * @return mixed
	 */
	public function row_actions( $actions, $post ) {
		if ( ! is_array( $actions ) || ! isset( $actions['trash'] ) || ! $post instanceof WP_Post ) {
			return $actions;
		}
		$row   = $this->row( (int) $post->ID );
		$place = self::place_url( (string) $post->post_type, null !== $row ? $row['parent'] : 0, null !== $row ? $row['page'] : 1 );

		$actions['trash'] = (string) preg_replace_callback(
			'/href="([^"]*)"/',
			static fn( array $href ): string => 'href="' . esc_url( add_query_arg( '_wp_http_referer', rawurlencode( $place ), html_entity_decode( $href[1], ENT_QUOTES, 'UTF-8' ) ) ) . '"',
			(string) $actions['trash'],
			1
		);
		return $actions;
	}

	/**
	 * Keeps the view across Search and the date filter, says where "Back to
	 * the tree" leads in a search, and leaves what the script needs.
	 *
	 * @param mixed $post_type Post type of the list.
	 * @param mixed $which     Which table navigation, top or bottom.
	 */
	public function controls( $post_type, $which = 'top' ): void {
		$type = (string) $post_type;
		$mode = $this->mode( $type );
		if ( 'top' !== $which || self::MODE_NONE === $mode ) {
			return;
		}
		/** This action is documented in includes/KilnHierarchyGuard/Admin/List_Table.php */
		do_action( List_Table::SCRIPT ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The plugin's own hook, by its constant: kiln_hierarchy_guard_list_script.
		/**
		 * Fires when the Tree view, or a search in it, needs the tree's script.
		 *
		 * @internal
		 */
		do_action( self::SCRIPT ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The plugin's own hook, by its constant: kiln_hierarchy_guard_tree_script.

		printf( '<input type="hidden" name="%1$s" value="%2$s">', esc_attr( self::QUERY_VAR ), esc_attr( self::VIEW ) );
		if ( self::MODE_SEARCH === $mode ) {
			printf( '<span class="%1$s"><a href="%2$s">%3$s</a></span>', esc_attr( Contract::CLASS_BACK ), esc_url( self::url( $type ) ), esc_html__( 'Back to the tree', 'kiln-hierarchy-guard' ) );
			return;
		}
		printf( '<span class="%s" hidden', esc_attr( Contract::CLASS_TREE ) );
		Contract::print_attributes( self::tree_data( $type ) );
		echo '></span>';
	}

	/**
	 * What the tree's script reads from the screen: the post type, and the
	 * view at its current page and sort.
	 *
	 * @param string $type Post type name.
	 * @return array<string,string> By data attribute.
	 */
	private static function tree_data( string $type ): array {
		return [
			Contract::DATA_TYPE  => $type,
			Contract::DATA_PLACE => esc_url( self::place_url( $type ) ),
		];
	}

	/**
	 * "Collapse all" above the tree: a link that reloads the view with nothing
	 * opened, which the script turns into a button that needs no request.
	 *
	 * @param mixed $which Which table navigation, top or bottom.
	 */
	public function collapse_all( $which ): void {
		$type = self::screen_type();
		if ( 'top' !== $which || self::MODE_TREE !== $this->mode( $type ) ) {
			return;
		}
		printf(
			'<div class="alignleft actions"><a class="%1$s" href="%2$s">%3$s</a></div>',
			esc_attr( Contract::CLASS_COLLAPSE ),
			esc_url( self::place_url( $type ) ),
			esc_html__( 'Collapse all', 'kiln-hierarchy-guard' )
		);
	}

	/**
	 * Marks the screen as the tree, for the stylesheet's indents.
	 *
	 * @param mixed $classes Body classes.
	 * @return mixed
	 */
	public function body_class( $classes ) {
		return is_string( $classes ) ? $classes . ' kiln-hierarchy-guard-tree-view ' : $classes;
	}

	/**
	 * Undo on core's trash notice redirects to the page it was clicked on,
	 * but core sets the page number from the Undo request, which has none.
	 * For the tree, the page number comes back from that referring page.
	 */
	public function keep_page_on_undo(): void {
		// Exactly undo, as core's edit.php compares it: UNDO is no Undo there.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Core checks the bulk-posts nonce before it redirects.
		$undo = isset( $_GET['doaction'] ) && is_string( $_GET['doaction'] ) && false !== filter_var( wp_unslash( $_GET['doaction'] ), FILTER_VALIDATE_REGEXP, [ 'options' => [ 'regexp' => '/\Aundo\z/' ] ] );
		if ( ! $undo ) {
			return;
		}
		$referer = wp_get_referer();
		$query   = is_string( $referer ) ? (string) wp_parse_url( $referer, PHP_URL_QUERY ) : '';
		parse_str( $query, $args );
		if ( self::VIEW !== ( $args[ self::QUERY_VAR ] ?? '' ) ) {
			return;
		}
		$paged = absint( $args['paged'] ?? 0 );
		add_filter(
			'wp_redirect',
			static function ( $location ) use ( $paged ) {
				if ( ! is_string( $location ) ) {
					return $location;
				}
				return $paged > 1 ? add_query_arg( 'paged', $paged, $location ) : remove_query_arg( 'paged', $location );
			}
		);
	}

	/**
	 * The page kiln_hierarchy_guard_open names, or 0. A negative number names
	 * nothing: its sign is not stripped.
	 *
	 * @return int
	 */
	public static function opened(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A read-only list argument.
		$open = isset( $_GET[ self::OPEN_VAR ] ) && is_string( $_GET[ self::OPEN_VAR ] ) ? intval( wp_unslash( $_GET[ self::OPEN_VAR ] ) ) : 0;
		return max( 0, $open );
	}

	/**
	 * The page of the opened page's subpages, from 1; a number below 1 is
	 * the first page.
	 *
	 * @return int
	 */
	public static function children_page(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A read-only list argument.
		return isset( $_GET[ self::CHILDREN_PAGE_VAR ] ) && is_string( $_GET[ self::CHILDREN_PAGE_VAR ] ) ? max( 1, intval( wp_unslash( $_GET[ self::CHILDREN_PAGE_VAR ] ) ) ) : 1;
	}

	/**
	 * The pages to open, top level first, ending at the requested page. A
	 * level opens only for a user who may edit it, as the route requires.
	 *
	 * @param int    $open      Requested page.
	 * @param string $post_type List's post type.
	 * @return int[]
	 */
	private function chain( int $open, string $post_type ): array {
		$post = $open > 0 ? get_post( $open ) : null;
		if ( ! $post instanceof WP_Post || $post_type !== $post->post_type || 'trash' === $post->post_status ) {
			return [];
		}
		$chain   = array_reverse( array_map( 'intval', get_post_ancestors( $post ) ) );
		$chain[] = $open;
		foreach ( $chain as $index => $id ) {
			if ( ! current_user_can( 'edit_post', $id ) ) {
				return array_slice( $chain, 0, $index );
			}
		}
		return $chain;
	}

	/**
	 * Puts one opened level into the output. A level above the opened page
	 * shows only the page that leads down, then opens the next level inside
	 * it; the opened page shows one page of 50 subpages. So the rows grow
	 * with the opened page's depth plus 50, never with a subtree.
	 *
	 * @param int[]             $chain Pages to open, top level first.
	 * @param int               $level Index of the page opened here.
	 * @param string            $type  Post type name.
	 * @param array<int,mixed> $out   Rows so far.
	 */
	private function open( array $chain, int $level, string $type, array &$out ): void {
		$node    = $chain[ $level ];
		$next    = $chain[ $level + 1 ] ?? 0;
		$cap     = Subtree::count_cap();
		$ordered = array_map( 'intval', array_column( Subtree::ordered_children( [ $node ], $type, $cap ), 'ID' ) );
		$found   = $next > 0 ? array_search( $next, $ordered, true ) : false;
		// Fewer than the cap read in order are all of them; only a full read needs a count to know if more follow.
		$total = count( $ordered ) < $cap ? count( $ordered ) : Subtree::count_live_children( $node, $type, $cap + 1 );

		if ( false !== $found ) {
			$this->open_path( $chain, $level, $type, (int) $found, $total, $out );
			return;
		}
		// The opened page, or a level whose next page lies past the cap: one page of 50.
		$this->open_page( $chain, $level, $ordered, $total, $out );
	}

	/**
	 * A level above the opened page: only the page that leads down, at its
	 * place among its siblings, then the next level opened inside it.
	 *
	 * @param int[]             $chain Pages to open, top level first.
	 * @param int               $level Index of the page opened here.
	 * @param string            $type  Post type name.
	 * @param int               $found Index of the page that leads down, among the subpages in order.
	 * @param int               $total Live subpages, up to the cap plus one.
	 * @param array<int,mixed> $out   Rows so far.
	 */
	private function open_path( array $chain, int $level, string $type, int $found, int $total, array &$out ): void {
		$node   = $chain[ $level ];
		$next   = $chain[ $level + 1 ];
		$capped = $total > Subtree::count_cap();
		$page   = intdiv( $found, self::PER_PAGE ) + 1;
		// Every node already has its row: the top level's from open_levels(), a deeper one's from the level above.
		$this->rows[ $node ] = array_merge(
			$this->rows[ $node ],
			[
				'open'  => true,
				'shown' => $page,
			]
		);
		$child               = get_post( $next );
		if ( $child instanceof WP_Post ) {
			$this->rows[ $next ] = self::fact( $level + 1, $node, $capped ? null : $found + 1, $capped ? null : $total, $page );
			$out[]               = $child;
			$this->open( $chain, $level + 1, $type, $out );
		}
	}

	/**
	 * The opened page: one page of 50 of its subpages, the page the request
	 * names clamped to the last, and what the row says under them.
	 *
	 * @param int[]             $chain   Pages to open, top level first.
	 * @param int               $level   Index of the page opened here.
	 * @param int[]             $ordered Its subpages in order, up to the cap.
	 * @param int               $total   Live subpages, up to the cap plus one.
	 * @param array<int,mixed> $out     Rows so far.
	 */
	private function open_page( array $chain, int $level, array $ordered, int $total, array &$out ): void {
		$node = $chain[ $level ];
		$cap  = Subtree::count_cap();
		$page = min( isset( $chain[ $level + 1 ] ) ? 1 : self::children_page(), max( 1, (int) ceil( count( $ordered ) / self::PER_PAGE ) ) );
		$ids  = array_slice( $ordered, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE );
		// Every row put in core's results, the path down included, with its meta and terms in one go, as core's own query reads its rows.
		_prime_post_caches( array_merge( array_slice( $chain, 1, $level ), $ids ), true, true );
		$shown = $this->place_page( $ids, $level + 1, $node, $page, $total > $cap ? null : $total, $out );
		if ( 0 === $total ) {
			// A stale link to a page whose subpages have gone: it has none, and stays closed.
			return;
		}
		$this->rows[ $node ] = array_merge(
			$this->rows[ $node ],
			[
				'open'   => true,
				'shown'  => $page,
				'more'   => $page * self::PER_PAGE < min( $total, $cap ),
				'capped' => $total > $cap && $page * self::PER_PAGE >= $cap,
				// Subpages exist on this page, but none the user may read: the row says so, and keeps its toggle and count. The page is clamped to the last one, so it always holds some, as the script checks after deletions.
				'hidden' => 0 === $shown && $total > ( $page - 1 ) * self::PER_PAGE,
			]
		);
	}

	/**
	 * Puts one page of subpages the user may read into the output, each at
	 * its place among all its siblings when that is known.
	 *
	 * @param int[]            $ids       The page's subpages, in order.
	 * @param int              $level     Their level.
	 * @param int              $parent_id Their parent.
	 * @param int              $page      Which page of the parent's subpages they are.
	 * @param int|null         $setsize   The parent's subpages, null past the cap, where no place is known.
	 * @param array<int,mixed> $out       Rows so far.
	 * @return int How many were put in.
	 */
	private function place_page( array $ids, int $level, int $parent_id, int $page, ?int $setsize, array &$out ): int {
		$shown = 0;
		foreach ( $ids as $index => $id ) {
			$child = get_post( $id );
			if ( ! $child instanceof WP_Post || ! Overview::readable( (int) $id ) ) {
				continue;
			}
			$position          = ( $page - 1 ) * self::PER_PAGE + $index + 1;
			$this->rows[ $id ] = self::fact( $level, $parent_id, null !== $setsize ? $position : null, $setsize, $page );
			$out[]             = $child;
			++$shown;
		}
		return $shown;
	}

	/**
	 * One row's facts.
	 *
	 * @param int      $level     Depth, 0 for the top level.
	 * @param int      $parent_id Parent post ID, 0 for the top level.
	 * @param int|null $position  Place among its siblings, from 1, when known.
	 * @param int|null $setsize   Number of its siblings, when known.
	 * @param int      $page      The page of its parent's subpages it is on.
	 * @return array{level:int,parent:int,position:int|null,setsize:int|null,page:int,open:bool,shown:int,more:bool,capped:bool,hidden:bool}
	 */
	private static function fact( int $level, int $parent_id, ?int $position, ?int $setsize, int $page ): array {
		return [
			'level'    => $level,
			'parent'   => $parent_id,
			'position' => $position,
			'setsize'  => $setsize,
			'page'     => $page,
			'open'     => false,
			'shown'    => 0,
			'more'     => false,
			'capped'   => false,
			'hidden'   => false,
		];
	}

	/**
	 * Whether the request is a list screen in wp-admin, the only place the
	 * view acts; front-end queries are left alone before anything is read.
	 *
	 * @return bool
	 */
	private static function on_list(): bool {
		return is_admin() && 'edit.php' === ( $GLOBALS['pagenow'] ?? '' );
	}

	/**
	 * The post type of the current screen, or ''.
	 *
	 * @return string
	 */
	private static function screen_type(): string {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return null !== $screen ? (string) $screen->post_type : '';
	}
}
