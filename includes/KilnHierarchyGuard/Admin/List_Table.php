<?php
/**
 * Hierarchy column and subtree filter for the list screen.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Admin;

use KilnHierarchyGuard\Overview;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Read_Failed;
use KilnHierarchyGuard\Subpage_Urls;
use KilnHierarchyGuard\Subtree;
use KilnHierarchyGuard\Trash\Markers;
use KilnHierarchyGuard\Trash\Special_Pages;
use KilnHierarchyGuard\Trash\Trash_Handler;
use WP_Post;
use WP_Query;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds the Hierarchy column, the "View subpages" row action and a filter for
 * one page's subpages to the list screens of supported post types.
 */
final class List_Table {

	public const QUERY_VAR = 'kiln_hierarchy_guard_under';
	public const COLUMN    = 'kiln_hierarchy_guard';

	/**
	 * Most published pages for which limit_parent_field() keeps the Parent field.
	 */
	private const PARENT_FIELD_LIMIT = 2000;

	/**
	 * Argument of wp_dropdown_pages() that marks a Parent field to leave out.
	 */
	private const NO_PARENT_FIELD = 'kiln_hierarchy_guard_no_parent';

	/**
	 * Number of live children, keyed by post ID.
	 *
	 * @var array<int,int>
	 */
	private array $counts = [];

	/**
	 * Whether a new slug or parent changes only the URLs of pages below a row, keyed
	 * by post ID.
	 *
	 * @var array<int,bool>
	 */
	private array $only_below = [];

	/**
	 * Whether the children of the screen's rows have been counted.
	 *
	 * @var bool
	 */
	private bool $counted = false;

	/**
	 * Number of subpages that restoring a trashed row brings back, keyed by post
	 * ID.
	 *
	 * @var array<int,int>
	 */
	private array $restorable = [];

	/**
	 * Result of Special_Pages::front_path(), once loaded.
	 *
	 * @var int[]|null
	 */
	private ?array $front_path = null;

	/**
	 * Whether the list-table script has been requested.
	 *
	 * @var bool
	 */
	private bool $signalled = false;

	/**
	 * Subpages of the filtered page, once loaded.
	 *
	 * @var array{ids:int[],capped:bool}|null
	 */
	private ?array $walk = null;

	/**
	 * Tree view.
	 *
	 * @var Tree_View|null
	 */
	private ?Tree_View $tree;

	/**
	 * ID of the page the list is filtered by, or 0.
	 *
	 * @var int
	 */
	private int $root = 0;

	/**
	 * Constructor.
	 *
	 * @param Tree_View|null $tree Tree view.
	 */
	public function __construct( ?Tree_View $tree = null ) {
		$this->tree = $tree;
	}

	/**
	 * Hooks into core.
	 */
	public function register(): void {
		add_action( 'admin_init', [ $this, 'hook_types' ] );
		add_filter( 'page_row_actions', [ $this, 'row_actions' ], 10, 2 );
		add_filter( 'query_vars', [ $this, 'query_vars' ] );
		add_filter( 'request', [ $this, 'filter_request' ] );
		add_filter( 'the_posts', [ $this, 'correct_totals' ], 10, 2 );
		add_action( 'restrict_manage_posts', [ $this, 'filter_controls' ], 10, 2 );
	}

	/**
	 * Adds the column to supported post types. Uses admin_init so that rows
	 * rendered by Quick Edit over Ajax include it.
	 */
	public function hook_types(): void {
		foreach ( Post_Types::supported() as $type ) {
			add_filter( "manage_{$type}_posts_columns", [ $this, 'columns' ] );
			add_action( "manage_{$type}_posts_custom_column", [ $this, 'render_column' ], 10, 2 );
		}
	}

	/**
	 * Returns the URL of the list filtered by a page's subpages.
	 *
	 * @param string $post_type Post type name.
	 * @param int    $post_id   ID of the parent page.
	 * @return string
	 */
	public static function filter_url( string $post_type, int $post_id ): string {
		return add_query_arg(
			[
				'post_type'     => $post_type,
				self::QUERY_VAR => $post_id,
			],
			admin_url( 'edit.php' )
		);
	}

	/**
	 * Registers the filter's query variable in wp-admin.
	 *
	 * @param mixed $names Query variable names.
	 * @return mixed
	 */
	public function query_vars( $names ) {
		return is_admin() && is_array( $names ) ? array_merge( $names, [ self::QUERY_VAR ] ) : $names;
	}

	/**
	 * Returns the ID of the page the query is filtered by, or 0.
	 *
	 * @param array<string,mixed> $vars Query vars.
	 * @return int
	 */
	public static function under( array $vars ): int {
		return isset( $vars[ self::QUERY_VAR ] ) && is_string( $vars[ self::QUERY_VAR ] ) ? absint( $vars[ self::QUERY_VAR ] ) : 0;
	}

	/**
	 * Adds the Hierarchy column after the title column.
	 *
	 * @param mixed $columns Columns.
	 * @return mixed
	 */
	public function columns( $columns ) {
		if ( ! is_array( $columns ) ) {
			return $columns;
		}
		$out = [];
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'title' === $key ) {
				$out[ self::COLUMN ] = __( 'Hierarchy', 'kiln-hierarchy-guard' );
			}
		}
		if ( ! isset( $out[ self::COLUMN ] ) ) {
			$out[ self::COLUMN ] = __( 'Hierarchy', 'kiln-hierarchy-guard' );
		}
		return $out;
	}

	/**
	 * Prints the Hierarchy cell. The content depends on the view: the parent and
	 * subpage count, the tree's toggle, or the parent path in a search.
	 *
	 * @param mixed $column  Column name.
	 * @param mixed $post_id Post ID.
	 */
	public function render_column( $column, $post_id ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}
		$post = get_post( (int) $post_id );
		if ( ! $post instanceof WP_Post ) {
			return;
		}

		$type  = (string) $post->post_type;
		$count = $this->child_count( (int) $post->ID, $type );
		$mode  = null !== $this->tree ? $this->tree->mode() : Tree_View::MODE_NONE;
		$parts = array_merge( $this->parent_parts( $post, $mode ), $this->count_parts( $post, $count ) );
		$data  = $this->cell_data( $post, $count );
		if ( 1 === $data[ Contract::DATA_URLS_CHANGE ] || 1 === $data[ Contract::DATA_SUBPAGES_ONLY ] ) {
			// Quick Edit shows a notice when saving this row changes URLs.
			$this->request_list_script();
		}

		if ( Tree_View::MODE_TREE === $mode ) {
			$this->render_tree_cell( $post, $count, $data, $parts );
			return;
		}
		self::print_cell( $data + [ Contract::DATA_PARENT => (int) $post->post_parent ], $parts, __( 'Top level, no subpages', 'kiln-hierarchy-guard' ) );
	}

	/**
	 * Returns callbacks that print the row's parent.
	 *
	 * @param WP_Post $post The row's post.
	 * @param string  $mode One of the Tree_View::MODE_ constants.
	 * @return callable[] Callbacks that print one part each.
	 */
	private function parent_parts( WP_Post $post, string $mode ): array {
		if ( (int) $post->post_parent <= 0 ) {
			return [];
		}
		$above = get_post( (int) $post->post_parent );
		if ( ! $above instanceof WP_Post ) {
			return [ [ self::class, 'missing_parent' ] ];
		}
		return match ( $mode ) {
			Tree_View::MODE_SEARCH => [ fn() => $this->parent_trail( $post ) ],
			Tree_View::MODE_NONE   => [ static fn() => self::parent_cell( (string) $post->post_type, $above ) ],
			// The indentation shows the parent.
			Tree_View::MODE_TREE   => [],
		};
	}

	/**
	 * Returns callbacks that print the subpage count, and for a trashed row the
	 * number of subpages that restoring brings back.
	 *
	 * @param WP_Post $post  The row's post.
	 * @param int     $count Number of live children, up to the cap plus one.
	 * @return callable[] Callbacks that print one part each.
	 */
	private function count_parts( WP_Post $post, int $count ): array {
		$cap   = Subtree::count_cap();
		$parts = [];
		if ( $count > 0 ) {
			$this->request_list_script();
			$shown = Subtree::format_count( min( $count, $cap ), $count > $cap );
			/* translators: %s: number of subpages, such as 3 or 1,000+. */
			$label = sprintf( _n( '%s subpage', '%s subpages', min( $count, $cap ), 'kiln-hierarchy-guard' ), $shown );
			/* translators: 1: number of subpages, such as 3 or 1,000+, 2: page title. */
			$aria    = sprintf( _n( '%1$s subpage: view all pages under “%2$s”', '%1$s subpages: view all pages under “%2$s”', min( $count, $cap ), 'kiln-hierarchy-guard' ), $shown, Overview::title_html( (int) $post->ID ) );
			$url     = self::filter_url( (string) $post->post_type, (int) $post->ID );
			$parts[] = static function () use ( $url, $aria, $label ): void {
				// On the link itself, screen readers would read the tooltip after the label.
				printf( '<a href="%1$s" aria-label="%2$s"><span title="%2$s">%3$s</span></a>', esc_url( $url ), esc_attr( $aria ), esc_html( $label ) );
			};
		}
		$back = 'trash' === $post->post_status ? ( $this->restorable[ (int) $post->ID ] ?? 0 ) : 0;
		if ( $back > 0 ) {
			/* translators: %s: number of subpages, such as 3 or 1,000+; "it" is the trashed page of this row. */
			$restoring = sprintf( _n( 'Restoring it brings back %s subpage.', 'Restoring it brings back %s subpages.', min( $back, $cap ), 'kiln-hierarchy-guard' ), Subtree::format_count( min( $back, $cap ), $back > $cap ) );
			$parts[]   = static function () use ( $restoring ): void {
				echo esc_html( $restoring );
			};
		}
		return $parts;
	}

	/**
	 * Returns the cell's data attributes for the scripts.
	 *
	 * @param WP_Post $post  The row's post.
	 * @param int     $count Number of live children, up to the cap plus one.
	 * @return array<string,int|string> Values keyed by attribute name.
	 */
	private function cell_data( WP_Post $post, int $count ): array {
		$this->front_path ??= Special_Pages::front_path();

		$cap   = Subtree::count_cap();
		$front = Special_Pages::front_from( (int) $post->ID, $this->front_path );
		return [
			Contract::DATA_CHILDREN      => min( $count, $cap ),
			Contract::DATA_CAPPED        => $count > $cap ? 1 : 0,
			Contract::DATA_URLS_CHANGE   => Paths::is_recordable( $post ) ? 1 : 0,
			Contract::DATA_SUBPAGES_ONLY => $count > 0 && $this->only_subpage_urls_change( $post ) ? 1 : 0,
			Contract::DATA_POLICY        => Trash_Handler::policy_for( $post ),
			Contract::DATA_TITLE         => Overview::title_html( (int) $post->ID ),
		] + ( '' !== $front ? [ Contract::DATA_FRONT => $front ] : [] ) + ( self::only_front_below( $post, $front, $count ) ? [ Contract::DATA_FRONT_ONLY => 1 ] : [] );
	}

	/**
	 * Returns the result of Subpage_Urls::only_these_change() for a row with
	 * subpages. The first call checks all such rows on the screen.
	 *
	 * @param WP_Post $post The row's post.
	 * @return bool
	 */
	private function only_subpage_urls_change( WP_Post $post ): bool {
		if ( ! isset( $this->only_below[ (int) $post->ID ] ) ) {
			$ids = array_keys( array_filter( $this->counts ) );
			_prime_post_caches( $ids, false, false );
			$this->only_below = Subpage_Urls::of( array_filter( array_map( 'get_post', $ids ) ) );
		}
		return $this->only_below[ (int) $post->ID ] ?? false;
	}

	/**
	 * Checks whether the front page is the only page below a page.
	 *
	 * @param WP_Post $post  The row's post.
	 * @param string  $front Result of Special_Pages::front_from().
	 * @param int     $count Number of live children, up to the cap plus one.
	 * @return bool
	 */
	private static function only_front_below( WP_Post $post, string $front, int $count ): bool {
		return Contract::FRONT_BELOW === $front && 1 === $count && 1 === Subtree::count_live_descendants( (int) $post->ID, (string) $post->post_type, 2 );
	}

	/**
	 * Prints the cell with its parts separated by dots, or a dash when it is empty.
	 *
	 * @param array<string,int|string> $data  Data attributes.
	 * @param callable[]               $parts Callbacks that print and escape one part each.
	 * @param string                   $none  Screen reader text for an empty cell.
	 */
	private static function print_cell( array $data, array $parts, string $none ): void {
		printf( '<span class="%s"', esc_attr( Contract::CLASS_CELL ) );
		Contract::print_attributes( $data );
		echo '>';
		if ( [] === $parts ) {
			echo '<span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html( $none ) . '</span>';
		}
		foreach ( array_values( $parts ) as $i => $part ) {
			echo 0 < $i ? '<span aria-hidden="true"> · </span>' : '';
			$part();
		}
		echo '</span>';
	}

	/**
	 * Prints a search result's parent path.
	 *
	 * @param WP_Post $post The row's post.
	 */
	private function parent_trail( WP_Post $post ): void {
		$type      = (string) $post->post_type;
		$ancestors = get_post_ancestors( $post );
		// Core has no plural form of the parent_item_colon label.
		$label = count( $ancestors ) > 1 ? _n( 'Parent page:', 'Parent pages:', count( $ancestors ), 'kiln-hierarchy-guard' ) : Post_Types::label( $type, 'parent_item_colon', __( 'Parent page:', 'kiln-hierarchy-guard' ) );
		echo '<span class="screen-reader-text">' . esc_html( $label ) . ' </span>';
		$this->trail( $type, $ancestors );
	}

	/**
	 * Prints the row's parent, linked to its edit screen.
	 *
	 * @param string  $type  Post type.
	 * @param WP_Post $above The parent post.
	 */
	private static function parent_cell( string $type, WP_Post $above ): void {
		echo '<span class="screen-reader-text">' . esc_html( Post_Types::label( $type, 'parent_item_colon', __( 'Parent page:', 'kiln-hierarchy-guard' ) ) ) . ' </span>';
		self::parent_name( $above );
	}

	/**
	 * Prints the text shown instead of a parent that isn't in the database.
	 */
	public static function missing_parent(): void {
		esc_html_e( 'Parent page missing', 'kiln-hierarchy-guard' );
	}

	/**
	 * Prints a parent's title, or a generic label when the user can't read it.
	 *
	 * @param WP_Post $above The parent post.
	 */
	private static function parent_name( WP_Post $above ): void {
		if ( ! Overview::readable( (int) $above->ID ) ) {
			echo esc_html( Overview::private_label() );
			return;
		}
		$title = _draft_or_post_title( $above->ID );
		// Posts in the Trash can't be edited, so there is no link.
		if ( 'trash' === $above->post_status ) {
			/* translators: %s: title of a parent page that is in the trash. */
			printf( esc_html__( '%s (in the Trash)', 'kiln-hierarchy-guard' ), esc_html( $title ) );
			return;
		}
		$link = get_edit_post_link( $above->ID );
		if ( is_string( $link ) && '' !== $link ) {
			printf( '<a href="%1$s">%2$s</a>', esc_url( $link ), esc_html( $title ) );
			return;
		}
		echo esc_html( $title );
	}

	/**
	 * Prints the Hierarchy cell in the Tree view.
	 *
	 * @param WP_Post                  $post  The row's post.
	 * @param int                      $count Number of live children, up to the cap plus one.
	 * @param array<string,int|string> $data  Data attributes from cell_data().
	 * @param callable[]               $parts Callback that prints the count, if any.
	 */
	private function render_tree_cell( WP_Post $post, int $count, array $data, array $parts ): void {
		$row = null !== $this->tree ? $this->tree->row( (int) $post->ID ) : null;
		if ( $count > 0 && current_user_can( 'edit_post', (int) $post->ID ) ) {
			$this->request_list_script();
			// The toggle and the count are one part, without a separator.
			$toggle = $this->toggle_part( $post, $row );
			$number = array_shift( $parts );
			array_unshift(
				$parts,
				static function () use ( $toggle, $number ): void {
					$toggle();
					if ( null !== $number ) {
						$number();
					}
				}
			);
		}
		self::print_cell( $data + self::tree_data( $post, $row ), array_merge( $parts, $this->opened_parts( $post, $row ) ), __( 'No subpages', 'kiln-hierarchy-guard' ) );
	}

	/**
	 * Returns a callback that prints the row's toggle link.
	 *
	 * @param WP_Post                  $post The row's post.
	 * @param array<string,mixed>|null $row  Row data from Tree_View::row().
	 * @return callable Prints the link.
	 */
	private function toggle_part( WP_Post $post, ?array $row ): callable {
		$type  = (string) $post->post_type;
		$open  = null !== $row && $row['open'];
		$title = Overview::title_html( (int) $post->ID );
		$url   = $open ? $this->tree->place_url( $type, $row['parent'], $row['page'] ) : $this->tree->place_url( $type, (int) $post->ID );
		return static function () use ( $open, $title, $url ): void {
			printf(
				'<a class="%1$s" href="%2$s"><span class="dashicons dashicons-arrow-%3$s-alt2" aria-hidden="true"></span><span class="screen-reader-text">%4$s</span></a>',
				esc_attr( Contract::CLASS_TOGGLE ),
				esc_url( $url ),
				// Points toward the title.
				$open ? 'down' : ( is_rtl() ? 'left' : 'right' ),
				// title_html() has escaped the title; esc_html() doesn't encode it twice.
				$open
					/* translators: %s: page title. */
					? sprintf( esc_html__( 'Hide the subpages of “%s”', 'kiln-hierarchy-guard' ), esc_html( $title ) )
					/* translators: %s: page title. */
					: sprintf( esc_html__( 'Show the subpages of “%s”', 'kiln-hierarchy-guard' ), esc_html( $title ) )
			);
		};
	}

	/**
	 * Returns callbacks that print the messages and the "Show more" link of an
	 * opened row.
	 *
	 * @param WP_Post                  $post The row's post.
	 * @param array<string,mixed>|null $row  Row data from Tree_View::row().
	 * @return callable[] Callbacks that print one part each.
	 */
	private function opened_parts( WP_Post $post, ?array $row ): array {
		if ( null === $row ) {
			return [];
		}
		$parts = [];
		if ( $row['hidden'] ) {
			$parts[] = static function (): void {
				echo '<span class="' . esc_attr( Contract::CLASS_HIDDEN ) . '">' . esc_html__( 'You can’t view these subpages.', 'kiln-hierarchy-guard' ) . '</span>';
			};
		}
		if ( $row['more'] ) {
			$parts[] = $this->more_part( $post, $row['shown'] + 1 );
		} elseif ( $row['capped'] ) {
			$cap     = Subtree::count_cap();
			$parts[] = static function () use ( $cap ): void {
				echo '<span class="' . esc_attr( Contract::CLASS_CAPPED ) . '">' . esc_html(
					sprintf(
						/* translators: %s: the most subpages the tree shows, such as 1,000. */
						_n( 'Only the %s oldest subpage is shown.', 'Only the %s oldest subpages are shown.', $cap, 'kiln-hierarchy-guard' ),
						Subtree::format_count( $cap )
					)
				) . '</span>';
			};
		}
		return $parts;
	}

	/**
	 * Returns a callback that prints the "Show more" link.
	 *
	 * @param WP_Post $post The row's post.
	 * @param int     $next Next page of subpages.
	 * @return callable Prints the link.
	 */
	private function more_part( WP_Post $post, int $next ): callable {
		$url = $this->tree->place_url( (string) $post->post_type, (int) $post->ID, $next );
		/* translators: %s: page title. */
		$label = sprintf( __( 'Show more subpages of “%s”', 'kiln-hierarchy-guard' ), Overview::title_html( (int) $post->ID ) );
		return static function () use ( $url, $next, $label ): void {
			printf( '<a class="%1$s" href="%2$s"', esc_attr( Contract::CLASS_MORE ), esc_url( $url ) );
			Contract::print_attributes( [ Contract::DATA_PAGE => $next ] );
			printf( ' aria-label="%1$s">%2$s</a>', esc_attr( $label ), esc_html__( 'Show more', 'kiln-hierarchy-guard' ) );
		};
	}

	/**
	 * Returns the data attributes that describe the row's place in the tree.
	 *
	 * @param WP_Post                  $post The row's post.
	 * @param array<string,mixed>|null $row  Row data from Tree_View::row().
	 * @return array<string,int> Values keyed by attribute name.
	 */
	private static function tree_data( WP_Post $post, ?array $row ): array {
		if ( null === $row ) {
			return [
				Contract::DATA_LEVEL  => 0,
				Contract::DATA_PARENT => (int) $post->post_parent,
				Contract::DATA_PAGE   => 1,
			];
		}
		$place = [
			Contract::DATA_POSITION => $row['position'],
			Contract::DATA_SETSIZE  => $row['setsize'],
			Contract::DATA_OPEN     => $row['open'] ? $row['shown'] : null,
		];
		return [
			Contract::DATA_LEVEL  => $row['level'],
			Contract::DATA_PARENT => $row['parent'],
			Contract::DATA_PAGE   => $row['page'],
		] + array_filter( $place, static fn( $value ): bool => null !== $value );
	}

	/**
	 * Prints a page's ancestors, top level first, each linked to its subpages.
	 *
	 * @param string $type      Post type name.
	 * @param int[]  $ancestors Ancestor IDs in the order of get_post_ancestors().
	 */
	private function trail( string $type, array $ancestors ): void {
		foreach ( array_values( array_reverse( $ancestors ) ) as $i => $ancestor_id ) {
			echo 0 < $i ? '<span aria-hidden="true"> › </span>' : '';
			$ancestor_id = (int) $ancestor_id;
			if ( null === get_post( $ancestor_id ) ) {
				self::missing_parent();
				continue;
			}
			if ( ! Overview::readable( $ancestor_id ) ) {
				echo esc_html( Overview::private_label() );
				continue;
			}
			// _draft_or_post_title() returns an escaped title.
			$title = _draft_or_post_title( $ancestor_id );
			if ( 'trash' === get_post_status( $ancestor_id ) ) {
				/* translators: %s: title of a parent page that is in the trash. */
				printf( esc_html__( '%s (in the Trash)', 'kiln-hierarchy-guard' ), esc_html( $title ) );
				continue;
			}
			printf( '<a href="%1$s">%2$s</a>', esc_url( self::filter_url( $type, $ancestor_id ) ), esc_html( $title ) );
		}
	}

	/**
	 * Adds "View subpages" to rows that have subpages.
	 *
	 * @param mixed $actions Row actions.
	 * @param mixed $post    Post.
	 * @return mixed
	 */
	public function row_actions( $actions, $post ) {
		if ( ! is_array( $actions ) || ! $post instanceof WP_Post || ! Post_Types::is_supported( (string) $post->post_type ) ) {
			return $actions;
		}
		if ( 0 === $this->child_count( (int) $post->ID, (string) $post->post_type ) ) {
			return $actions;
		}

		$actions[ Contract::ACTION_SUBPAGES ] = sprintf(
			'<a href="%1$s" aria-label="%2$s">%3$s</a>',
			esc_url( self::filter_url( (string) $post->post_type, (int) $post->ID ) ),
			/* translators: %s: page title. */
			esc_attr( sprintf( __( 'View subpages of “%s”', 'kiln-hierarchy-guard' ), _draft_or_post_title( $post ) ) ),
			esc_html__( 'View subpages', 'kiln-hierarchy-guard' )
		);
		return $actions;
	}

	/**
	 * Limits the list to the subpages of the filtered page, in tree order unless a
	 * column is sorted. Sorting by post__in also makes core paginate the query
	 * instead of loading every page.
	 *
	 * @param mixed $vars Query vars.
	 * @return mixed
	 */
	public function filter_request( $vars ) {
		if ( ! is_array( $vars ) || ! is_admin() || 'edit.php' !== ( $GLOBALS['pagenow'] ?? '' ) ) {
			return $vars;
		}
		$root       = self::under( $vars );
		$type       = isset( $vars['post_type'] ) && is_string( $vars['post_type'] ) ? $vars['post_type'] : '';
		$this->root = self::is_root( $root, $type ) ? $root : 0;
		if ( 0 === $this->root ) {
			return $vars;
		}

		self::limit_parent_field( $type );
		$walk             = $this->walk( $root, $type );
		$vars['post__in'] = [] !== $walk['ids'] ? $walk['ids'] : [ 0 ];

		if ( 'menu_order title' === ( $vars['orderby'] ?? '' ) ) {
			$vars['orderby'] = 'post__in';
			unset( $vars['order'], $vars['fields'], $vars['posts_per_archive_page'] );
			$vars['posts_per_page'] = self::per_page( $type );
		}

		return $vars;
	}

	/**
	 * Corrects the filtered list's totals for a page number that is too high.
	 *
	 * @param mixed $posts Posts of the query, unchanged.
	 * @param mixed $query The query.
	 * @return mixed
	 */
	public function correct_totals( $posts, $query ) {
		if ( 0 !== $this->root ) {
			Tree_View::correct_totals( $posts, $query );
		}
		return $posts;
	}

	/**
	 * Leaves out the Parent field of Quick Edit and Bulk Edit when there are more
	 * than PARENT_FIELD_LIMIT published pages. Core keeps the parent of a page that
	 * is saved without the field.
	 *
	 * @param string $type Post type name.
	 */
	public static function limit_parent_field( string $type ): void {
		if ( (int) ( wp_count_posts( $type, 'readable' )->publish ?? 0 ) <= self::PARENT_FIELD_LIMIT ) {
			return;
		}
		add_filter( 'quick_edit_dropdown_pages_args', static fn( $args ) => is_array( $args ) ? [ self::NO_PARENT_FIELD => true ] + Tree_View::no_parent_pages( $args ) : $args );
		// The stylesheet hides the label around this element.
		add_filter(
			'wp_dropdown_pages',
			static fn( $html, $args ) => ! empty( $args[ self::NO_PARENT_FIELD ] ) ? '<span class="' . esc_attr( Contract::CLASS_NO_PARENT ) . '"></span>' : $html,
			10,
			2
		);
	}

	/**
	 * Prints the hidden field that keeps the filter and a sentence naming the
	 * filtered page. The script moves the sentence next to the heading.
	 *
	 * @param mixed $post_type Post type of the list.
	 * @param mixed $which     Position of the table navigation: top or bottom.
	 */
	public function filter_controls( $post_type, $which = 'top' ): void {
		$root = $this->root;
		$type = (string) $post_type;
		if ( 'top' !== $which || 0 === $root ) {
			return;
		}
		$this->request_list_script();

		$walk  = $this->walk( $root, $type );
		$clear = remove_query_arg( [ self::QUERY_VAR, 'paged' ] );

		printf( '<input type="hidden" name="%1$s" value="%2$d">', esc_attr( self::QUERY_VAR ), (int) $root );
		echo '<span class="' . esc_attr( Contract::CLASS_UNDER ) . '">';
		$trail = self::filter_trail( $type, $root );
		if ( $walk['capped'] ) {
			$sentence = sprintf(
				/* translators: 1: the filtered page, after its ancestors, such as "Company › About", 2: the most subpages the filter lists, such as 1,000. */
				esc_html__( 'Subpages of %1$s (the first %2$s, closest levels first)', 'kiln-hierarchy-guard' ),
				$trail,
				esc_html( Subtree::format_count( count( $walk['ids'] ) ) )
			);
		} else {
			/* translators: %s: the filtered page, after its ancestors, such as "Company › About". */
			$sentence = sprintf( esc_html__( 'Subpages of %s', 'kiln-hierarchy-guard' ), $trail );
		}
		echo wp_kses(
			$sentence,
			[
				'a'      => [ 'href' => [] ],
				'span'   => [ 'aria-hidden' => [] ],
				'strong' => [],
			]
		);
		self::print_show_all( $type, $clear );
		echo '</span>';
	}

	/**
	 * Prints the link from a filtered list to all pages.
	 *
	 * @param string $type Post type name.
	 * @param string $url  URL of the list without the filter.
	 */
	public static function print_show_all( string $type, string $url ): void {
		printf( '<span aria-hidden="true"> · </span><a href="%1$s">%2$s</a>', esc_url( $url ), esc_html( Post_Types::label( $type, 'all_items', __( 'Show all pages', 'kiln-hierarchy-guard' ) ) ) );
	}

	/**
	 * Returns the filtered page's title after its linked ancestors.
	 *
	 * @param string $type Post type name.
	 * @param int    $root ID of the filtered page.
	 * @return string Escaped HTML.
	 */
	private static function filter_trail( string $type, int $root ): string {
		$trail = '';
		foreach ( array_reverse( get_post_ancestors( $root ) ) as $ancestor_id ) {
			if ( Overview::readable( (int) $ancestor_id ) ) {
				$trail .= sprintf( '<a href="%1$s">%2$s</a>', esc_url( self::filter_url( $type, (int) $ancestor_id ) ), esc_html( _draft_or_post_title( (int) $ancestor_id ) ) );
			} else {
				$trail .= esc_html( Overview::private_label() );
			}
			$trail .= '<span aria-hidden="true"> › </span>';
		}
		return $trail . '<strong>' . esc_html( _draft_or_post_title( $root ) ) . '</strong>';
	}

	/**
	 * Returns a row's live child count. The first call counts the children of all
	 * rows on the screen.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $post_type Post type name.
	 * @return int Number of children, up to the cap plus one.
	 */
	private function child_count( int $post_id, string $post_type ): int {
		if ( ! $this->counted ) {
			$this->counted = true;
			$this->counts  = $this->screen_counts( $post_type );
		}
		if ( ! array_key_exists( $post_id, $this->counts ) ) {
			// The post isn't in the main query, for example in a Quick Edit Ajax request.
			$this->counts += Subtree::child_counts( [ $post_id ], $post_type, Subtree::count_cap() + 1 );
		}
		return $this->counts[ $post_id ] ?? 0;
	}

	/**
	 * Counts the live children of the screen's rows and primes their parents.
	 *
	 * @param string $post_type Post type name.
	 * @return array<int,int>
	 */
	private function screen_counts( string $post_type ): array {
		global $wp_query;

		if ( ! $wp_query instanceof WP_Query || empty( $wp_query->posts ) ) {
			return [];
		}

		$rows = array_values( (array) $wp_query->posts );
		$ids  = self::screen_ids( $wp_query, $rows, $post_type );
		$this->prime_parents( $rows, $ids );

		if ( 'trash' === (string) $wp_query->get( 'post_status' ) ) {
			try {
				$this->restorable = Markers::counts( $ids, Subtree::count_cap() + 1 );
			} catch ( Read_Failed ) {
				$this->restorable = [];
			}
		}

		return Subtree::child_counts( $ids, $post_type, Subtree::count_cap() + 1 );
	}

	/**
	 * Returns the IDs of the rows displayed on the screen. In core's hierarchical
	 * mode the query returns every page, so the current page's rows are calculated.
	 *
	 * @param WP_Query          $query     The list's query.
	 * @param array<int,object> $rows      Rows returned by the query.
	 * @param string            $post_type Post type name.
	 * @return int[]
	 */
	private static function screen_ids( WP_Query $query, array $rows, string $post_type ): array {
		$tree_query = 'id=>parent' === ( $query->query['fields'] ?? '' );
		$per_page   = self::per_page( $post_type );
		$pagenum    = max( 1, (int) $query->get( 'paged' ) );
		if ( $tree_query && empty( $query->query['s'] ) ) {
			return self::tree_slice( $rows, $pagenum, $per_page );
		}
		// The query is already limited to one page.
		return array_keys( self::parents_of( $tree_query ? array_slice( $rows, ( $pagenum - 1 ) * $per_page, $per_page ) : $rows ) );
	}

	/**
	 * Returns the parent IDs of the rows, keyed by row ID.
	 *
	 * @param array<int,mixed> $rows Rows with an ID and a post_parent.
	 * @return array<int,int>
	 */
	private static function parents_of( array $rows ): array {
		$parent_of = [];
		foreach ( $rows as $row ) {
			if ( is_object( $row ) && isset( $row->ID ) ) {
				$parent_of[ (int) $row->ID ] = isset( $row->post_parent ) ? (int) $row->post_parent : 0;
			}
		}
		return $parent_of;
	}

	/**
	 * Primes the parents of the screen's rows, and all ancestors in a Tree view
	 * search.
	 *
	 * @param array<int,object> $rows Rows returned by the query.
	 * @param int[]             $ids  IDs of the displayed rows.
	 */
	private function prime_parents( array $rows, array $ids ): void {
		$parents = array_values( array_unique( array_filter( array_intersect_key( self::parents_of( $rows ), array_flip( $ids ) ) ) ) );
		_prime_post_caches( $parents, false, false );
		if ( null === $this->tree || Tree_View::MODE_SEARCH !== $this->tree->mode() ) {
			return;
		}
		for ( $depth = 0; [] !== $parents && $depth < Subtree::WALK_DEPTH; ++$depth ) {
			$above = [];
			foreach ( $parents as $parent_id ) {
				$above[] = (int) get_post_field( 'post_parent', $parent_id );
			}
			$parents = array_values( array_unique( array_filter( $above ) ) );
			_prime_post_caches( $parents, false, false );
		}
	}

	/**
	 * Calculates which rows core displays on one page of its hierarchical list, in
	 * the same way as WP_Posts_List_Table.
	 *
	 * @param array<int,object> $rows     Rows with an ID and a post_parent.
	 * @param int               $pagenum  Page number, starting at 1.
	 * @param int               $per_page Rows per page.
	 * @return int[]
	 */
	private static function tree_slice( array $rows, int $pagenum, int $per_page ): array {
		$top      = [];
		$children = [];
		foreach ( self::parents_of( $rows ) as $id => $parent ) {
			if ( $parent > 0 && $parent !== $id ) {
				$children[ $parent ][] = $id;
			} else {
				$top[] = $id;
			}
		}

		$window = [
			'start' => ( $pagenum - 1 ) * $per_page,
			'end'   => $pagenum * $per_page,
			'count' => 0,
			'shown' => [],
		];
		foreach ( $top as $id ) {
			if ( ! self::take( $id, false, $window ) ) {
				break;
			}
			self::descend( $id, $children, $window );
		}
		foreach ( $children as $orphans ) {
			foreach ( $orphans as $id ) {
				if ( ! self::take( $id, false, $window ) ) {
					break 2;
				}
			}
		}

		return array_values( array_unique( $window['shown'] ) );
	}

	/**
	 * Adds a page's subpages to the current page of rows, recursively.
	 *
	 * @param int                     $parent_id ID of the parent.
	 * @param array<int,int[]>        $children  IDs of the remaining subpages, keyed by parent ID.
	 * @param array<string,int|int[]> $window    State shared with take().
	 */
	private static function descend( int $parent_id, array &$children, array &$window ): void {
		foreach ( $children[ $parent_id ] ?? [] as $id ) {
			if ( ! self::take( $id, true, $window ) ) {
				break;
			}
			self::descend( $id, $children, $window );
		}
		unset( $children[ $parent_id ] );
	}

	/**
	 * Counts one row and adds it when it belongs to the current page.
	 *
	 * @param int                     $id     Post ID.
	 * @param bool                    $nested Whether the row is displayed under its parent.
	 * @param array<string,int|int[]> $window Start and end of the page, number of rows counted and IDs to display.
	 * @return bool False when the page is full.
	 */
	private static function take( int $id, bool $nested, array &$window ): bool {
		if ( $window['count'] >= $window['end'] ) {
			return false;
		}
		if ( $nested && $window['count'] === $window['start'] ) {
			// Core repeats the ancestors when a page starts with a subpage.
			foreach ( get_post_ancestors( $id ) as $ancestor ) {
				$window['shown'][] = (int) $ancestor;
			}
		}
		if ( $window['count'] >= $window['start'] ) {
			$window['shown'][] = $id;
		}
		++$window['count'];
		return true;
	}

	/**
	 * Checks whether the list can be filtered by a page.
	 *
	 * @param int    $root_id   Requested page ID.
	 * @param string $post_type Post type of the list.
	 * @return bool
	 */
	private static function is_root( int $root_id, string $post_type ): bool {
		return $root_id > 0 && Post_Types::is_supported( $post_type ) && get_post_type( $root_id ) === $post_type && Overview::readable( $root_id );
	}

	/**
	 * Requests the list-table script, once per request.
	 */
	private function request_list_script(): void {
		if ( ! $this->signalled ) {
			$this->signalled = true;
			/**
			 * Fires when the list screen needs the plugin's list-table script.
			 *
			 * @internal
			 */
			do_action( 'kiln_hierarchy_guard_list_script' );
		}
	}

	/**
	 * Returns the subpages of the filtered page, loading them once per request.
	 *
	 * @param int    $root_id   ID of the filtered page.
	 * @param string $post_type Post type name.
	 * @return array{ids:int[],capped:bool}
	 */
	private function walk( int $root_id, string $post_type ): array {
		if ( null === $this->walk ) {
			$this->walk = Subtree::descendant_ids( $root_id, $post_type, Subtree::count_cap() );
		}
		return $this->walk;
	}

	/**
	 * Returns the number of rows per page, like core's list table.
	 *
	 * @param string $post_type Post type name.
	 * @return int
	 */
	public static function per_page( string $post_type ): int {
		$per_page = (int) get_user_option( "edit_{$post_type}_per_page" );
		if ( $per_page < 1 ) {
			$per_page = 20;
		}
		/** This filter is documented in wp-admin/includes/post.php */
		$per_page = (int) apply_filters( "edit_{$post_type}_per_page", $per_page ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's own filter.
		/** This filter is documented in wp-admin/includes/post.php */
		return max( 1, (int) apply_filters( 'edit_posts_per_page', $per_page, $post_type ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's own filter.
	}
}
