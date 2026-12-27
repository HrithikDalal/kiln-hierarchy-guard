<?php
/**
 * Tree view for the list screen.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Admin;

use KilnHierarchyGuard\Overview;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Subtree;
use WP_HTML_Tag_Processor;
use WP_Post;
use WP_Query;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds a "Tree" view to the list screen of supported post types. Core's list
 * table shows the top-level pages, and the script loads subpages on demand.
 * Without JavaScript, each toggle reloads the screen with that page opened.
 */
final class Tree_View {

	public const QUERY_VAR         = 'kiln_hierarchy_guard_view';
	public const VIEW              = 'tree';
	public const OPEN_VAR          = 'kiln_hierarchy_guard_open';
	public const CHILDREN_PAGE_VAR = 'kiln_hierarchy_guard_children_page';

	/**
	 * Number of subpages loaded at a time.
	 */
	public const PER_PAGE = Overview::MAX_CHILDREN_PER_PAGE;

	/**
	 * Value of orderby when the list isn't sorted by a column.
	 */
	private const UNSORTED = 'menu_order title';

	/**
	 * Modes of the list: the tree, a search in the Tree view, or another view.
	 */
	public const MODE_TREE   = 'tree';
	public const MODE_SEARCH = 'search';
	public const MODE_NONE   = 'none';

	/**
	 * Data of the tree's rows, keyed by post ID.
	 *
	 * @var array<int,array{level:int,parent:int,position:int|null,setsize:int|null,page:int,open:bool,shown:int,more:bool,capped:bool,hidden:bool}>
	 */
	private array $rows = [];

	/**
	 * Current mode, one of the MODE_ constants.
	 *
	 * @var string
	 */
	private string $mode = self::MODE_NONE;

	/**
	 * ID of the page opened through the URL, or 0.
	 *
	 * @var int
	 */
	private int $open = 0;

	/**
	 * Current page of the opened page's subpages, starting at 1.
	 *
	 * @var int
	 */
	private int $children_page = 1;

	/**
	 * Sort, date and paging arguments to keep in the view's links.
	 *
	 * @var array<string,int|string>
	 */
	private array $carried = [];

	/**
	 * Hooks into core.
	 */
	public function register(): void {
		add_filter( 'query_vars', [ $this, 'query_vars' ] );
		add_filter( 'request', [ $this, 'filter_request' ] );
		add_filter( 'the_posts', [ $this, 'open_levels' ], 10, 2 );
		add_action( 'load-edit.php', [ $this, 'load' ] );
	}

	/**
	 * Returns the URL of a post type's Tree view.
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
	 * Registers the view's query variables in wp-admin.
	 *
	 * @param mixed $names Query variable names.
	 * @return mixed
	 */
	public function query_vars( $names ) {
		return is_admin() && is_array( $names ) ? array_merge( $names, [ self::QUERY_VAR, self::OPEN_VAR, self::CHILDREN_PAGE_VAR ] ) : $names;
	}

	/**
	 * Returns the current mode, which is set by filter_request().
	 *
	 * @return string One of the MODE_ constants.
	 */
	public function mode(): string {
		return $this->mode;
	}

	/**
	 * Determines the mode from the query variables. The subtree filter and status
	 * views don't use the tree.
	 *
	 * @param array<string,mixed> $vars Query vars.
	 * @return string One of the MODE_ constants.
	 */
	private static function mode_of( array $vars ): string {
		if ( self::VIEW !== self::text( $vars, self::QUERY_VAR ) || ! Post_Types::is_supported( self::text( $vars, 'post_type' ) ) ) {
			return self::MODE_NONE;
		}
		if ( List_Table::under( $vars ) > 0 || '' !== self::text( $vars, 'post_status' ) ) {
			return self::MODE_NONE;
		}
		return '' !== trim( self::text( $vars, 's' ) ) ? self::MODE_SEARCH : self::MODE_TREE;
	}

	/**
	 * Returns a query variable if it is a string, or an empty string.
	 *
	 * @param array<string,mixed> $vars Query vars.
	 * @param string              $name Variable name.
	 * @return string
	 */
	private static function text( array $vars, string $name ): string {
		return isset( $vars[ $name ] ) && is_string( $vars[ $name ] ) ? $vars[ $name ] : '';
	}

	/**
	 * Adds the Tree view link and the Undo handling on the list screen.
	 */
	public function load(): void {
		$this->keep_page_on_undo();
		$type = self::screen_type();
		if ( Post_Types::is_supported( $type ) ) {
			add_filter( "views_edit-{$type}", [ $this, 'views' ] );
		}
	}

	/**
	 * Registers the filters and actions that change core's list table.
	 *
	 * @param string $type Post type name.
	 */
	private function hook_view( string $type ): void {
		add_filter( "manage_{$type}_posts_columns", [ $this, 'columns' ], 20 );
		add_filter( "bulk_actions-edit-{$type}", [ $this, 'bulk_actions' ] );
		add_filter( 'quick_edit_enabled_for_post_type', '__return_false' );
		// Core prints the hidden Quick Edit and Bulk Edit forms even though they are disabled.
		add_filter( 'quick_edit_dropdown_pages_args', [ self::class, 'no_parent_pages' ] );
		add_action( 'restrict_manage_posts', [ $this, 'controls' ], 10, 2 );
		add_action( 'manage_posts_extra_tablenav', [ $this, 'collapse_all' ] );
		if ( self::MODE_TREE === $this->mode ) {
			add_filter( 'admin_body_class', [ $this, 'body_class' ] );
			// Search results keep core's row actions.
			add_filter( 'page_row_actions', [ $this, 'row_actions' ], 20, 2 );
		}
	}

	/**
	 * Prevents the hidden edit forms from loading every page for their Parent
	 * dropdown.
	 *
	 * @param mixed $args wp_dropdown_pages() arguments.
	 * @return mixed
	 */
	public static function no_parent_pages( $args ) {
		if ( is_array( $args ) ) {
			$args['include'] = [ 0 ];
		}
		return $args;
	}

	/**
	 * Adds the "Tree" link to the list of views.
	 *
	 * @param mixed $views View links keyed by name.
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
			self::MODE_NONE !== $this->mode ? ' class="current" aria-current="page"' : '',
			esc_html_x( 'Tree', 'list view', 'kiln-hierarchy-guard' )
		);
		return $views;
	}

	/**
	 * Limits the list to top-level pages in the Tree view. An array orderby makes
	 * core paginate the query instead of loading every page.
	 *
	 * @param mixed $vars Query vars.
	 * @return mixed
	 */
	public function filter_request( $vars ) {
		if ( ! is_array( $vars ) || ! self::on_list() ) {
			return $vars;
		}
		$this->mode = self::mode_of( $vars );
		if ( self::MODE_NONE === $this->mode ) {
			return $vars;
		}
		$type = self::text( $vars, 'post_type' );
		// A negative ID becomes 0.
		$this->open          = max( 0, (int) self::text( $vars, self::OPEN_VAR ) );
		$this->children_page = max( 1, (int) self::text( $vars, self::CHILDREN_PAGE_VAR ) );
		$this->carried       = self::carried( $vars );
		$this->hook_view( $type );

		if ( self::MODE_TREE === $this->mode ) {
			$vars['post_parent'] = 0;
		}
		return self::paginated( $vars, $type );
	}

	/**
	 * Makes core paginate a list that isn't sorted by a column. Core sorts such a list
	 * by menu_order title and loads every page.
	 *
	 * @param array<string,mixed> $vars Query vars.
	 * @param string              $type Post type name.
	 * @return array<string,mixed>
	 */
	public static function paginated( array $vars, string $type ): array {
		if ( self::UNSORTED === ( $vars['orderby'] ?? '' ) ) {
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
	 * Adds the opened pages' subpages to the top-level results. For a page number
	 * that is too high, corrects the total so that core redirects to the last page.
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
		if ( self::MODE_NONE === $this->mode || ! is_string( $type ) ) {
			return $posts;
		}
		self::correct_totals( $posts, $query );
		return self::MODE_TREE === $this->mode ? $this->place_top_level( $posts, $query, $type ) : $posts;
	}

	/**
	 * Corrects the totals of the list's main query when its page number is too high.
	 *
	 * @param mixed $posts Posts of the query.
	 * @param mixed $query The query.
	 */
	public static function correct_totals( $posts, $query ): void {
		if ( [] === $posts && $query instanceof WP_Query && $query->is_main_query() && (int) $query->get( 'paged' ) > 1 ) {
			self::count_past_the_last_page( $query );
		}
	}

	/**
	 * Sets the correct totals on a query whose page number is too high. Core counts
	 * every page of the post type in that case.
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
		if ( 0 === $query->found_posts ) {
			// Only on page 1 does core's list table display a total of 0.
			unset( $_REQUEST['paged'] );
		}
	}

	/**
	 * Stores the data of the top-level rows and inserts the opened page's rows
	 * after their parent.
	 *
	 * @param array<int,mixed> $posts Top-level rows.
	 * @param WP_Query         $query The list's query.
	 * @param string           $type  Post type name.
	 * @return array<int,mixed> The rows to display.
	 */
	private function place_top_level( array $posts, WP_Query $query, string $type ): array {
		$start      = ( max( 1, (int) $query->get( 'paged' ) ) - 1 ) * List_Table::per_page( $type );
		$total      = (int) $query->found_posts;
		$chain      = $this->chain( $this->open, $type );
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
	 * Returns the data of a tree row, or null when the post isn't in the tree.
	 *
	 * @param int $post_id Post ID.
	 * @return array{level:int,parent:int,position:int|null,setsize:int|null,page:int,open:bool,shown:int,more:bool,capped:bool,hidden:bool}|null
	 */
	public function row( int $post_id ): ?array {
		return $this->rows[ $post_id ] ?? null;
	}

	/**
	 * Returns the Tree view's URL with the current page and sort, optionally with a
	 * page opened.
	 *
	 * @param string $post_type     Post type name.
	 * @param int    $open          ID of the page to open, or 0.
	 * @param int    $children_page Page of its subpages, starting at 1.
	 * @return string
	 */
	public function place_url( string $post_type, int $open = 0, int $children_page = 1 ): string {
		$args = $this->carried;
		if ( $open > 0 ) {
			$args[ self::OPEN_VAR ] = $open;
			if ( $children_page > 1 ) {
				$args[ self::CHILDREN_PAGE_VAR ] = $children_page;
			}
		}
		return add_query_arg( $args, self::url( $post_type ) );
	}

	/**
	 * Returns the sort, date and paging arguments from the query variables.
	 *
	 * @param array<string,mixed> $vars Query vars.
	 * @return array<string,int|string>
	 */
	private static function carried( array $vars ): array {
		$orderby = sanitize_text_field( wp_unslash( self::text( $vars, 'orderby' ) ) );
		$order   = sanitize_key( self::text( $vars, 'order' ) );
		$month   = absint( self::text( $vars, 'm' ) );
		$paged   = absint( self::text( $vars, 'paged' ) );
		$args    = [];
		if ( '' !== $orderby && self::UNSORTED !== $orderby ) {
			// add_query_arg() doesn't encode values.
			$args['orderby'] = rawurlencode( $orderby );
			if ( in_array( $order, [ 'asc', 'desc' ], true ) ) {
				$args['order'] = $order;
			}
		}
		if ( $month > 0 ) {
			$args['m'] = $month;
		}
		if ( $paged > 1 ) {
			$args['paged'] = $paged;
		}
		return $args;
	}

	/**
	 * Removes the checkbox column, because the tree has no bulk actions.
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
	 * Removes the bulk actions.
	 *
	 * @return array<string,string>
	 */
	public function bulk_actions(): array {
		return [];
	}

	/**
	 * Adds the current tree URL to the trash link as _wp_http_referer, so that core
	 * returns to it after trashing.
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
		$place = $this->place_url( (string) $post->post_type, null !== $row ? $row['parent'] : 0, null !== $row ? $row['page'] : 1 );

		$link = new WP_HTML_Tag_Processor( (string) $actions['trash'] );
		if ( $link->next_tag( 'a' ) ) {
			// set_attribute() escapes the URL with esc_url().
			$link->set_attribute( 'href', add_query_arg( '_wp_http_referer', rawurlencode( $place ), (string) $link->get_attribute( 'href' ) ) );
			$actions['trash'] = $link->get_updated_html();
		}
		return $actions;
	}

	/**
	 * Prints the hidden fields that keep the view when filtering, the "Back to the
	 * tree" link and the script's data.
	 *
	 * @param mixed $post_type Post type of the list.
	 * @param mixed $which     Position of the table navigation: top or bottom.
	 */
	public function controls( $post_type, $which = 'top' ): void {
		$type = (string) $post_type;
		if ( 'top' !== $which || self::MODE_NONE === $this->mode ) {
			return;
		}
		/** This action is documented in includes/KilnHierarchyGuard/Admin/List_Table.php */
		do_action( 'kiln_hierarchy_guard_list_script' );
		/**
		 * Fires when the Tree view needs the tree script.
		 *
		 * @internal
		 */
		do_action( 'kiln_hierarchy_guard_tree_script' );

		printf( '<input type="hidden" name="%1$s" value="%2$s">', esc_attr( self::QUERY_VAR ), esc_attr( self::VIEW ) );
		if ( self::MODE_SEARCH === $this->mode ) {
			printf( '<span class="%1$s"><a href="%2$s">%3$s</a></span>', esc_attr( Contract::CLASS_BACK ), esc_url( self::url( $type ) ), esc_html__( 'Back to the tree', 'kiln-hierarchy-guard' ) );
			return;
		}
		printf( '<span class="%s" hidden', esc_attr( Contract::CLASS_TREE ) );
		Contract::print_attributes( $this->tree_data( $type ) );
		echo '></span>';
	}

	/**
	 * Returns the data attributes for the tree script.
	 *
	 * @param string $type Post type name.
	 * @return array<string,string> Values keyed by attribute name.
	 */
	private function tree_data( string $type ): array {
		return [
			Contract::DATA_TYPE  => $type,
			Contract::DATA_PLACE => esc_url( $this->place_url( $type ) ),
		];
	}

	/**
	 * Prints the "Collapse all" link, which reloads the view with nothing opened.
	 *
	 * @param mixed $which Position of the table navigation: top or bottom.
	 */
	public function collapse_all( $which ): void {
		if ( 'top' !== $which || self::MODE_TREE !== $this->mode ) {
			return;
		}
		printf(
			'<div class="alignleft actions"><a class="%1$s" href="%2$s">%3$s</a></div>',
			esc_attr( Contract::CLASS_COLLAPSE ),
			esc_url( $this->place_url( self::screen_type() ) ),
			esc_html__( 'Collapse all', 'kiln-hierarchy-guard' )
		);
	}

	/**
	 * Adds the Tree view's body class.
	 *
	 * @param mixed $classes Body classes.
	 * @return mixed
	 */
	public function body_class( $classes ) {
		return is_string( $classes ) ? $classes . ' kiln-hierarchy-guard-tree-view ' : $classes;
	}

	/**
	 * Restores the page number when a trash is undone from the Tree view. Core
	 * redirects to the referring URL but takes the page number from the Undo
	 * request, which has none.
	 */
	public function keep_page_on_undo(): void {
		if ( ! isset( $_GET['_wpnonce'], $_GET['doaction'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'bulk-posts' ) ) {
			return;
		}
		if ( 'undo' !== sanitize_key( wp_unslash( $_GET['doaction'] ) ) ) {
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
	 * Returns the IDs of the pages to open, from the top level down to the
	 * requested page. Stops at a page the user can't edit.
	 *
	 * @param int    $open      ID of the requested page.
	 * @param string $post_type Post type of the list.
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
	 * Adds the rows of an opened page to the output.
	 *
	 * @param int[]             $chain IDs of the pages to open, top level first.
	 * @param int               $level Index in $chain of the page to open.
	 * @param string            $type  Post type name.
	 * @param array<int,mixed> $out   Rows collected so far.
	 */
	private function open( array $chain, int $level, string $type, array &$out ): void {
		$node    = $chain[ $level ];
		$next    = $chain[ $level + 1 ] ?? 0;
		$cap     = Subtree::count_cap();
		$ordered = array_map( 'intval', array_column( Subtree::ordered_children( [ $node ], $type, $cap ), 'ID' ) );
		$found   = $next > 0 ? array_search( $next, $ordered, true ) : false;
		// Count only when the read reached the cap.
		$total = count( $ordered ) < $cap ? count( $ordered ) : Subtree::count_live_children( $node, $type, $cap + 1 );

		if ( false !== $found ) {
			$this->open_path( $chain, $level, $type, (int) $found, $total, $out );
			return;
		}
		$this->open_page( $chain, $level, $ordered, $total, $out );
	}

	/**
	 * Adds only the subpage that leads to the requested page, and then opens it.
	 *
	 * @param int[]             $chain IDs of the pages to open, top level first.
	 * @param int               $level Index in $chain of the page to open.
	 * @param string            $type  Post type name.
	 * @param int               $found Index of the next page among the ordered subpages.
	 * @param int               $total Number of live subpages, up to the cap plus one.
	 * @param array<int,mixed> $out   Rows collected so far.
	 */
	private function open_path( array $chain, int $level, string $type, int $found, int $total, array &$out ): void {
		$node   = $chain[ $level ];
		$next   = $chain[ $level + 1 ];
		$capped = $total > Subtree::count_cap();
		$page   = intdiv( $found, self::PER_PAGE ) + 1;
		// The row of $node was added by the level above.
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
	 * Adds one page of the opened page's subpages.
	 *
	 * @param int[]             $chain   IDs of the pages to open, top level first.
	 * @param int               $level   Index in $chain of the page to open.
	 * @param int[]             $ordered Subpage IDs in order, up to the cap.
	 * @param int               $total   Number of live subpages, up to the cap plus one.
	 * @param array<int,mixed> $out     Rows collected so far.
	 */
	private function open_page( array $chain, int $level, array $ordered, int $total, array &$out ): void {
		$node = $chain[ $level ];
		$cap  = Subtree::count_cap();
		$page = min( isset( $chain[ $level + 1 ] ) ? 1 : $this->children_page, max( 1, (int) ceil( count( $ordered ) / self::PER_PAGE ) ) );
		$ids  = array_slice( $ordered, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE );
		// Prime the posts, meta and terms of all added rows.
		_prime_post_caches( array_merge( array_slice( $chain, 1, $level ), $ids ), true, true );
		$shown = $this->place_page( $ids, $level + 1, $node, $page, $total > $cap ? null : $total, $out );
		if ( 0 === $total ) {
			// The page has no subpages, so its row stays closed.
			return;
		}
		$this->rows[ $node ] = array_merge(
			$this->rows[ $node ],
			[
				'open'   => true,
				'shown'  => $page,
				'more'   => $page * self::PER_PAGE < min( $total, $cap ),
				'capped' => $total > $cap && $page * self::PER_PAGE >= $cap,
				// The user can't read any subpage on this page.
				'hidden' => 0 === $shown && $total > ( $page - 1 ) * self::PER_PAGE,
			]
		);
	}

	/**
	 * Adds the subpages that the user can read to the output.
	 *
	 * @param int[]            $ids       Subpage IDs in order.
	 * @param int              $level     Level of the subpages.
	 * @param int              $parent_id Parent post ID.
	 * @param int              $page      Page number of these subpages.
	 * @param int|null         $setsize   Number of siblings, or null above the cap.
	 * @param array<int,mixed> $out       Rows collected so far.
	 * @return int Number of rows added.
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
	 * Returns the data of one row.
	 *
	 * @param int      $level     Level, starting at 0.
	 * @param int      $parent_id Parent post ID, 0 for the top level.
	 * @param int|null $position  Position among its siblings, starting at 1, or null.
	 * @param int|null $setsize   Number of siblings, or null.
	 * @param int      $page      Page of the parent's subpages that contains the row.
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
	 * Checks whether the current request is a list screen in wp-admin.
	 *
	 * @return bool
	 */
	private static function on_list(): bool {
		return is_admin() && 'edit.php' === ( $GLOBALS['pagenow'] ?? '' );
	}

	/**
	 * Returns the current screen's post type, or an empty string.
	 *
	 * @return string
	 */
	private static function screen_type(): string {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return null !== $screen ? (string) $screen->post_type : '';
	}
}
