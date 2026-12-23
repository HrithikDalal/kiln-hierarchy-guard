<?php
/**
 * Hierarchy column, subtree filter and "View subpages" on the list screen.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Admin;

use KilnHierarchyGuard\Overview;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Subtree;
use KilnHierarchyGuard\Trash\Markers;
use KilnHierarchyGuard\Trash\Trash_Handler;
use WP_Post;
use WP_Query;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds a one-line Hierarchy column to every supported list screen, a
 * "View subpages" row action, and a filter that narrows the list to one
 * page's subtree. Child counts for a screen cost one query; the filter is one
 * capped walk. Runs on list screens, where core's list-table helpers such as
 * _draft_or_post_title() are loaded.
 */
final class List_Table {

	public const QUERY_VAR = 'kiln_hierarchy_guard_under';
	public const COLUMN    = 'kiln_hierarchy_guard';
	public const SCRIPT    = 'kiln_hierarchy_guard_list_script';

	/**
	 * Live child counts by post ID for the rows on this screen.
	 *
	 * @var array<int,int>
	 */
	private array $counts = [];

	/**
	 * Whether the screen's rows were counted.
	 *
	 * @var bool
	 */
	private bool $counted = false;

	/**
	 * In the Trash view, how many subpages a restore of each row brings back,
	 * from the trash's markers, read with the screen's counts.
	 *
	 * @var array<int,int>
	 */
	private array $restorable = [];

	/**
	 * Whether the list-table script was asked for.
	 *
	 * @var bool
	 */
	private bool $signalled = false;

	/**
	 * The subtree filter's walk, once run.
	 *
	 * @var array{ids:int[],capped:bool}|null
	 */
	private ?array $walk = null;

	/**
	 * The Tree view, which changes what the column shows.
	 *
	 * @var Tree_View|null
	 */
	private ?Tree_View $tree;

	/**
	 * The page the list is filtered to, or 0.
	 *
	 * @var int
	 */
	private int $root = 0;

	/**
	 * Constructor.
	 *
	 * @param Tree_View|null $tree The Tree view, if the plugin has one.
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
		add_action( 'restrict_manage_posts', [ $this, 'filter_controls' ], 10, 2 );
	}

	/**
	 * Adds the column to every supported type. Hooked on admin_init rather
	 * than load-edit.php so the row Quick Edit re-renders over Ajax has it too.
	 */
	public function hook_types(): void {
		foreach ( Post_Types::supported() as $type ) {
			add_filter( "manage_{$type}_posts_columns", [ $this, 'columns' ] );
			add_action( "manage_{$type}_posts_custom_column", [ $this, 'render_column' ], 10, 2 );
		}
	}

	/**
	 * The list URL filtered to a page's subtree.
	 *
	 * @param string $post_type Post type name.
	 * @param int    $post_id   Page whose subpages to list.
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
	 * Has core read the filter with its own list arguments, in wp-admin only.
	 *
	 * @param mixed $names Names of the query vars core reads.
	 * @return mixed
	 */
	public function query_vars( $names ) {
		return is_admin() && is_array( $names ) ? array_merge( $names, [ self::QUERY_VAR ] ) : $names;
	}

	/**
	 * The page a list's query is filtered to, or 0.
	 *
	 * @param array<string,mixed> $vars Query vars.
	 * @return int
	 */
	public static function under( array $vars ): int {
		return isset( $vars[ self::QUERY_VAR ] ) && is_string( $vars[ self::QUERY_VAR ] ) ? absint( $vars[ self::QUERY_VAR ] ) : 0;
	}

	/**
	 * Adds the Hierarchy column after the title.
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
	 * Prints the parent, then the subpage count as a link to the subtree. In
	 * the Tree view the indent shows the parent, so the cell holds the count
	 * and the toggle; in a search there it holds the whole parent path, each
	 * ancestor a link to its own subtree.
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
		$data  = self::cell_data( $post, $count );
		if ( 1 === $data[ Contract::DATA_URLS_CHANGE ] ) {
			// Quick Edit shows what a save of the row changed, subpages or not.
			$this->request_list_script();
		}

		if ( Tree_View::MODE_TREE === $mode ) {
			$this->render_tree_cell( $post, $count, $data, $parts );
			return;
		}
		self::print_cell( $data + [ Contract::DATA_PARENT => (int) $post->post_parent ], $parts, __( 'Top level, no subpages', 'kiln-hierarchy-guard' ) );
	}

	/**
	 * The row's parent, as the view shows it: a link to its edit screen, in
	 * a search in the Tree view the whole path, and in the tree nothing, as
	 * the indent shows it.
	 *
	 * @param WP_Post $post Row's post.
	 * @param string  $mode One of the Tree_View::MODE_ constants.
	 * @return callable[] Each prints one part.
	 */
	private function parent_parts( WP_Post $post, string $mode ): array {
		$above = (int) $post->post_parent > 0 ? get_post( (int) $post->post_parent ) : null;
		if ( ! $above instanceof WP_Post ) {
			return [];
		}
		return match ( $mode ) {
			Tree_View::MODE_SEARCH => [ fn() => $this->parent_trail( $post ) ],
			Tree_View::MODE_NONE   => [ static fn() => self::parent_cell( (string) $post->post_type, $above ) ],
			// The tree's indent shows the parent.
			Tree_View::MODE_TREE   => [],
		};
	}

	/**
	 * The row's subpage count as a link to its subtree, and in the Trash how
	 * many subpages a restore brings back.
	 *
	 * @param WP_Post $post  Row's post.
	 * @param int     $count Live children, up to the cap plus one.
	 * @return callable[] Each prints one part.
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
			$aria    = sprintf( _n( 'View the %1$s subpage of “%2$s”', 'View the %1$s subpages of “%2$s”', min( $count, $cap ), 'kiln-hierarchy-guard' ), $shown, Overview::title_html( (int) $post->ID ) );
			$url     = self::filter_url( (string) $post->post_type, (int) $post->ID );
			$parts[] = static function () use ( $url, $aria, $label ): void {
				printf( '<a href="%1$s" aria-label="%2$s">%3$s</a>', esc_url( $url ), esc_attr( $aria ), esc_html( $label ) );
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
	 * What every Hierarchy cell tells the scripts about its row, which they
	 * know by core's own row id: its subpages up to the cap, whether more
	 * exist, whether a save that moves or renames it changes its URL
	 * (Paths::is_recordable()), its trash policy, and its title as the
	 * server names it (Overview::title()), which the trash dialog states
	 * before its preview, whose title it is.
	 *
	 * @param WP_Post $post  Row's post.
	 * @param int     $count Live children, up to the cap plus one.
	 * @return array<string,int|string> By data attribute.
	 */
	private static function cell_data( WP_Post $post, int $count ): array {
		$cap = Subtree::count_cap();
		return [
			Contract::DATA_CHILDREN    => min( $count, $cap ),
			Contract::DATA_CAPPED      => $count > $cap ? 1 : 0,
			Contract::DATA_URLS_CHANGE => Paths::is_recordable( $post ) ? 1 : 0,
			// The policy the trash dialog states first, the page's own, filters included.
			Contract::DATA_POLICY      => Trash_Handler::policy_for( $post ),
			Contract::DATA_TITLE       => Overview::title_html( (int) $post->ID ),
		];
	}

	/**
	 * Prints a Hierarchy cell: its parts between dots, or a dash and what an
	 * empty cell means for screen readers.
	 *
	 * @param array<string,int|string> $data  By data attribute.
	 * @param callable[]               $parts Each prints one part, escaped as it prints.
	 * @param string                   $none  What an empty cell means.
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
	 * In a search in the Tree view, a row's whole parent path, each ancestor
	 * a link to its own subtree.
	 *
	 * @param WP_Post $post Row's post, which has a parent.
	 */
	private function parent_trail( WP_Post $post ): void {
		$type      = (string) $post->post_type;
		$ancestors = get_post_ancestors( $post );
		// The type's own label names one parent; core has no plural label, so a trail of several takes the plugin's plural.
		$label = count( $ancestors ) > 1 ? _n( 'Parent page:', 'Parent pages:', count( $ancestors ), 'kiln-hierarchy-guard' ) : Post_Types::label( $type, 'parent_item_colon', __( 'Parent page:', 'kiln-hierarchy-guard' ) );
		echo '<span class="screen-reader-text">' . esc_html( $label ) . ' </span>';
		$this->trail( $type, $ancestors );
	}

	/**
	 * Outside the Tree view, a row's parent, linked to its edit screen.
	 *
	 * @param string  $type  Post type.
	 * @param WP_Post $above The parent.
	 */
	private static function parent_cell( string $type, WP_Post $above ): void {
		echo '<span class="screen-reader-text">' . esc_html( Post_Types::label( $type, 'parent_item_colon', __( 'Parent page:', 'kiln-hierarchy-guard' ) ) ) . ' </span>';
		self::parent_name( $above );
	}

	/**
	 * A parent's name in a row's cell: its title linked to its edit screen,
	 * marked when it is in the Trash, or private_label() when the user may
	 * not read it, in every view and sort. _draft_or_post_title() escapes
	 * the title, and esc_html() leaves its entities as they are.
	 *
	 * @param WP_Post $above The parent.
	 */
	private static function parent_name( WP_Post $above ): void {
		if ( ! Overview::readable( (int) $above->ID ) ) {
			echo esc_html( Overview::private_label() );
			return;
		}
		$title = _draft_or_post_title( $above->ID );
		// Core refuses to edit a page in the Trash.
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
	 * The Tree view's cell: the toggle for a page the user may edit, the
	 * count, for an opened page whose page of subpages holds none the user
	 * may read a sentence saying so, and under an opened page with more
	 * subpages a link to the next 50, with the row's place in the tree for
	 * the script.
	 *
	 * @param WP_Post                  $post  Row's post.
	 * @param int                      $count Live children, up to the cap plus one.
	 * @param array<string,int|string> $data  The cell's data, cell_data().
	 * @param callable[]               $parts The count's link, if any.
	 */
	private function render_tree_cell( WP_Post $post, int $count, array $data, array $parts ): void {
		$row = null !== $this->tree ? $this->tree->row( (int) $post->ID ) : null;
		if ( $count > 0 && current_user_can( 'edit_post', (int) $post->ID ) ) {
			$this->request_list_script();
			array_unshift( $parts, $this->toggle_part( $post, $row ) );
		}
		self::print_cell( $data + self::tree_data( $post, $row ), array_merge( $parts, $this->opened_parts( $post, $row ) ), __( 'No subpages', 'kiln-hierarchy-guard' ) );
	}

	/**
	 * The toggle of a tree row with subpages: an opened row closes to its
	 * parent, at the page of subpages it is on; a closed one opens itself.
	 *
	 * @param WP_Post                  $post Row's post.
	 * @param array<string,mixed>|null $row  The row's facts in the tree, if any.
	 * @return callable Prints it.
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
				// A closed toggle points along the line toward the title.
				$open ? 'down' : ( is_rtl() ? 'left' : 'right' ),
				// The title is encoded as name_html() encodes it, and esc_html() leaves its entities as they are.
				$open
					/* translators: %s: page title. */
					? sprintf( esc_html__( 'Hide the subpages of “%s”', 'kiln-hierarchy-guard' ), esc_html( $title ) )
					/* translators: %s: page title. */
					: sprintf( esc_html__( 'Show the subpages of “%s”', 'kiln-hierarchy-guard' ), esc_html( $title ) )
			);
		};
	}

	/**
	 * What an opened tree row says after its count: that its page of
	 * subpages holds none the user may read, then "Show more" when more
	 * follow, or past the cap that only the oldest are shown.
	 *
	 * @param WP_Post                  $post Row's post.
	 * @param array<string,mixed>|null $row  The row's facts in the tree, if any.
	 * @return callable[] Each prints one part.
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
	 * "Show more" under an opened tree row: a link to its next page of
	 * subpages, which the script turns into a button.
	 *
	 * @param WP_Post $post Row's post.
	 * @param int     $next The next page of its subpages.
	 * @return callable Prints it.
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
	 * What a tree cell adds for the script: the row's level, the parent the
	 * tree shows it under, the page of that parent's subpages it is on, its
	 * place among its siblings when known, and for an opened row the page of
	 * its own subpages shown.
	 *
	 * @param WP_Post                  $post Row's post.
	 * @param array<string,mixed>|null $row  The row's facts in the tree, if any.
	 * @return array<string,int> By data attribute.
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
	 * A search row's parent path, top level first, each ancestor a link to its
	 * own subtree. The screen's ancestors were loaded together with its counts.
	 *
	 * @param string $type      Post type name.
	 * @param int[]  $ancestors The row's ancestor IDs, nearest first, as get_post_ancestors() returns them.
	 */
	private function trail( string $type, array $ancestors ): void {
		foreach ( array_values( array_reverse( $ancestors ) ) as $i => $ancestor_id ) {
			echo 0 < $i ? '<span aria-hidden="true"> › </span>' : '';
			$ancestor_id = (int) $ancestor_id;
			if ( ! Overview::readable( $ancestor_id ) ) {
				echo esc_html( Overview::private_label() );
				continue;
			}
			// _draft_or_post_title() escapes the title, and esc_html() leaves its entities as they are.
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
	 * Adds "View subpages" to rows with subpages.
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
	 * Narrows the list query to the filtered page's subtree. Unless a column
	 * is sorted, the rows come in the walk's tree order, each page followed by
	 * its own subpages; that sort also makes core render normal paginated
	 * rows rather than loading every page for its indented tree.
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
	 * Keeps the filter across the list's own filters, and says what is filtered.
	 * The list-table script moves the sentence beside the heading, the way core
	 * shows search results.
	 *
	 * @param mixed $post_type Post type of the list.
	 * @param mixed $which     Which table navigation, top or bottom.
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
		$trail = static fn() => self::filter_trail( $type, $root );
		if ( $walk['capped'] ) {
			$count = Subtree::format_count( count( $walk['ids'] ) );
			self::print_sentence(
				/* translators: 1: the filtered page, after its ancestors, such as "Company › About", 2: the most subpages the filter lists, such as 1,000. */
				__( 'Subpages of %1$s (%2$s of them, the levels nearest the top first)', 'kiln-hierarchy-guard' ),
				$trail,
				static function () use ( $count ): void {
					echo esc_html( $count );
				}
			);
		} else {
			/* translators: %s: the filtered page, after its ancestors, such as "Company › About". */
			self::print_sentence( __( 'Subpages of %s', 'kiln-hierarchy-guard' ), $trail );
		}
		printf( '<span aria-hidden="true"> · </span><a href="%1$s">%2$s</a>', esc_url( $clear ), esc_html( Post_Types::label( $type, 'all_items', __( 'Show all pages', 'kiln-hierarchy-guard' ) ) ) );
		echo '</span>';
	}

	/**
	 * Prints the filtered page after its ancestors, top level first, each
	 * ancestor a link to its own subpages. _draft_or_post_title() escapes a
	 * title, and esc_html() leaves its entities as they are.
	 *
	 * @param string $type Post type name.
	 * @param int    $root The filtered page.
	 */
	private static function filter_trail( string $type, int $root ): void {
		foreach ( array_reverse( get_post_ancestors( $root ) ) as $ancestor_id ) {
			if ( Overview::readable( (int) $ancestor_id ) ) {
				printf( '<a href="%1$s">%2$s</a>', esc_url( self::filter_url( $type, (int) $ancestor_id ) ), esc_html( _draft_or_post_title( (int) $ancestor_id ) ) );
			} else {
				echo esc_html( Overview::private_label() );
			}
			echo '<span aria-hidden="true"> › </span>';
		}
		echo '<strong>' . esc_html( _draft_or_post_title( $root ) ) . '</strong>';
	}

	/**
	 * Prints a translated sentence, escaped, each placeholder printed in its
	 * place by the matching callable, so the markup inside the sentence is
	 * escaped where it prints.
	 *
	 * @param string   $format The sentence, translated, with sprintf() placeholders.
	 * @param callable ...$parts Each prints one placeholder's part, in order.
	 */
	private static function print_sentence( string $format, callable ...$parts ): void {
		$marks = [];
		foreach ( array_keys( $parts ) as $i ) {
			$marks[] = "\u{E000}{$i}\u{E001}";
		}
		foreach ( (array) preg_split( '/\x{E000}(\d+)\x{E001}/u', vsprintf( $format, $marks ), -1, PREG_SPLIT_DELIM_CAPTURE ) as $j => $piece ) {
			if ( 1 === $j % 2 ) {
				$parts[ (int) $piece ]();
				continue;
			}
			echo esc_html( (string) $piece );
		}
	}

	/**
	 * A row's live child count, counting the whole screen the first time.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $post_type Post type name.
	 * @return int Count, up to the cap plus one.
	 */
	private function child_count( int $post_id, string $post_type ): int {
		if ( ! $this->counted ) {
			$this->counted = true;
			$this->counts  = $this->screen_counts( $post_type );
		}
		if ( ! array_key_exists( $post_id, $this->counts ) ) {
			// A row the screen query did not return, such as a Quick Edit save over Ajax.
			$this->counts += Subtree::child_counts( [ $post_id ], $post_type, Subtree::count_cap() + 1 );
		}
		return $this->counts[ $post_id ] ?? 0;
	}

	/**
	 * Live child counts for the screen's rows, and their parents primed.
	 *
	 * In core's indented tree mode the rows core shows on this page are worked
	 * out from the query's ID and parent rows, without a query, and counted in
	 * one statement like any other screen. A search keeps core's tree query but
	 * shows one flat page of it, which is the slice counted here.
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
			$this->restorable = Markers::counts( $ids, Subtree::count_cap() + 1 );
		}

		return Subtree::child_counts( $ids, $post_type, Subtree::count_cap() + 1 );
	}

	/**
	 * The IDs of the rows core shows on this screen: in its indented tree
	 * mode one page of the tree, in a search with that query one flat page
	 * of it, and otherwise the rows the query returned.
	 *
	 * @param WP_Query          $query     The list's query.
	 * @param array<int,object> $rows      Its rows.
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
		// A flat screen is one page already; the Tree view's opened levels add theirs to it.
		return array_keys( self::parents_of( $tree_query ? array_slice( $rows, ( $pagenum - 1 ) * $per_page, $per_page ) : $rows ) );
	}

	/**
	 * Each row's parent, by row ID, in the rows' order.
	 *
	 * @param array<int,mixed> $rows Rows with ID and post_parent.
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
	 * Loads the parents of the screen's rows in one query, and in a search
	 * in the Tree view, which shows each row's whole parent path, every
	 * ancestor, one query per level whatever the rows.
	 *
	 * @param array<int,object> $rows The query's rows.
	 * @param int[]             $ids  The rows on this screen.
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
	 * The IDs core shows on one page of its indented tree, worked out from the
	 * query's ID and parent rows the way WP_Posts_List_Table pages them: each
	 * top-level page followed by its subtree, the ancestors of a page that
	 * starts the screen mid-subtree, then pages whose parent the view leaves out.
	 *
	 * @param array<int,object> $rows     The tree query's rows, with ID and post_parent.
	 * @param int               $pagenum  Page number, from 1.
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
	 * Takes a parent's subpages into the tree's window, each followed by its
	 * own, then drops them from those left to place.
	 *
	 * @param int                     $parent_id Parent.
	 * @param array<int,int[]>        $children  Subpages by parent, those not placed yet.
	 * @param array<string,int|int[]> $window    The window, from take().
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
	 * Counts one row of the tree into the window of the screen's page, and
	 * shows it when it falls inside: with its ancestors, as core prints
	 * them, when a subpage starts the screen.
	 *
	 * @param int                     $id     Row.
	 * @param bool                    $nested Whether it is a subpage placed under its parent.
	 * @param array<string,int|int[]> $window Start and end of the page, rows counted, IDs shown.
	 * @return bool Whether the page had room for it.
	 */
	private static function take( int $id, bool $nested, array &$window ): bool {
		if ( $window['count'] >= $window['end'] ) {
			return false;
		}
		if ( $nested && $window['count'] === $window['start'] ) {
			// Core prints the ancestors of a page that starts the screen mid-subtree.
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
	 * Whether an ID is a page of this list's type the user may read, so the list can be filtered to it.
	 *
	 * @param int    $root_id   Requested page.
	 * @param string $post_type List's post type.
	 * @return bool
	 */
	private static function is_root( int $root_id, string $post_type ): bool {
		return $root_id > 0 && Post_Types::is_supported( $post_type ) && get_post_type( $root_id ) === $post_type && Overview::readable( $root_id );
	}

	/**
	 * Asks once for the list-table script: this screen prints something it acts on.
	 */
	private function request_list_script(): void {
		if ( ! $this->signalled ) {
			$this->signalled = true;
			/**
			 * Fires when the list screen needs the plugin's list-table script.
			 *
			 * @internal
			 */
			do_action( self::SCRIPT ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The plugin's own hook, by its constant: kiln_hierarchy_guard_list_script.
		}
	}

	/**
	 * The filter's capped walk, run once per request.
	 *
	 * @param int    $root_id   Filtered page.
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
	 * Rows per page on the list screen, as core works it out.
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
		$per_page = (int) apply_filters( "edit_{$post_type}_per_page", $per_page ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound,WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Core's own filter.
		/** This filter is documented in wp-admin/includes/post.php */
		return max( 1, (int) apply_filters( 'edit_posts_per_page', $per_page, $post_type ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's own filter.
	}
}
