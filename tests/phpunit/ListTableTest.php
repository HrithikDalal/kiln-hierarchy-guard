<?php
/**
 * Tests for the Hierarchy column and the subtree filter.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Admin\Contract;
use KilnHierarchyGuard\Admin\List_Table;
use KilnHierarchyGuard\Admin\Tree_View;
use KilnHierarchyGuard\Overview;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Settings;
use WP_HTML_Decoder;
use WP_Query;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Admin\List_Table
 */
final class ListTableTest extends WP_UnitTestCase {

	use Trash_Fixtures;

	/**
	 * Page IDs, keyed by slug.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	private List_Table $table;

	private Tree_View $tree;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/template.php';
		require_once ABSPATH . 'wp-admin/includes/post.php';
		delete_option( Settings::OPTION );
		Post_Types::reset();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->ids   = $this->make_tree();
		$this->table = new List_Table();
		set_current_screen( 'edit-page' );
		$GLOBALS['pagenow'] = 'edit.php';
		// Load the settings, so that the query counts below include only the rows.
		Settings::trash_policy();
	}

	public function tear_down(): void {
		$_GET = [];
		unset( $GLOBALS['pagenow'] );
		$GLOBALS['wp_query']     = new WP_Query();
		$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
		if ( isset( $GLOBALS['wp_locale'] ) ) {
			$GLOBALS['wp_locale']->text_direction = 'ltr';
		}
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Returns the content of the Hierarchy cell.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private function cell( int $post_id ): string {
		ob_start();
		$this->table->render_column( List_Table::COLUMN, $post_id );
		return (string) ob_get_clean();
	}

	/**
	 * Runs the plugin's request filter with $_GET, like core.
	 *
	 * @param string $type Post type of the list.
	 */
	private function read_list( string $type = 'page' ): void {
		$this->table->filter_request( [ 'post_type' => $type ] + Harness::list_vars() );
	}

	/**
	 * Returns the query vars after the plugin's request filter, without the
	 * filter's own variable.
	 *
	 * @param array<string,mixed> $vars Query vars.
	 * @return array<string,mixed> Query vars.
	 */
	private function filtered( array $vars ): array {
		$vars += array_intersect_key( Harness::list_vars(), [ List_Table::QUERY_VAR => 0 ] );
		return array_diff_key( $this->table->filter_request( $vars ), [ List_Table::QUERY_VAR => 0 ] );
	}

	/**
	 * Adds posts to the main query.
	 *
	 * @param int[]  $ids    Post IDs.
	 * @param string $fields Query fields, either empty or 'id=>parent'.
	 */
	private function screen_rows( array $ids, string $fields = '' ): void {
		$query               = new WP_Query();
		$query->query        = [ 'fields' => $fields ];
		$query->posts        = array_map(
			static function ( int $id ) use ( $fields ) {
				$post = get_post( $id );
				return 'id=>parent' === $fields ? (object) [
					'ID'          => $id,
					'post_parent' => (int) $post->post_parent,
				] : $post;
			},
			$ids
		);
		$GLOBALS['wp_query'] = $query;
	}

	public function test_the_trash_view_says_how_many_subpages_a_restore_brings_back(): void {
		wp_trash_post( $this->ids['about'] );
		$this->screen_rows( [ $this->ids['about'] ], 'id=>parent' );
		$GLOBALS['wp_query']->set( 'post_status', 'trash' );

		$cell = $this->cell( $this->ids['about'] );

		$this->assertStringContainsString( 'Restoring it brings back 2 subpages.', $cell );
		$this->assertStringNotContainsString( 'Top level, no subpages', $cell );
	}

	public function test_the_trash_view_reads_the_screen_s_markers_in_one_query(): void {
		wp_trash_post( $this->ids['about'] );
		$other = $this->page( 'other' );
		$this->page( 'other-child', $other );
		wp_trash_post( $other );
		$third = $this->page( 'third' );
		$this->page( 'third-child', $third );
		wp_trash_post( $third );
		$this->screen_rows( [ $this->ids['about'], $other, $third ], 'id=>parent' );
		$GLOBALS['wp_query']->set( 'post_status', 'trash' );
		$reads = 0;
		$count = static function ( string $query ) use ( &$reads ): string {
			if ( str_contains( $query, '_kiln_hierarchy_guard_moved_' ) && str_contains( $query, 'COUNT(*) AS markers' ) ) {
				++$reads;
			}
			return $query;
		};
		add_filter( 'query', $count );

		$this->cell( $this->ids['about'] );
		$this->assertStringContainsString( 'Restoring it brings back 1 subpage.', $this->cell( $other ) );
		$this->assertStringContainsString( 'Restoring it brings back 1 subpage.', $this->cell( $third ) );
		remove_filter( 'query', $count );

		$this->assertSame( 1, $reads, 'One query for the three trashed rows of the screen.' );
	}

	public function test_another_type_s_list_reads_its_own_labels(): void {
		register_post_type(
			'hg_book',
			[
				'public'       => true,
				'hierarchical' => true,
				'labels'       => [
					'all_items'         => 'All Books',
					'parent_item_colon' => 'Parent Book:',
				],
			]
		);
		Post_Types::reset();
		$shelf   = self::factory()->post->create(
			[
				'post_type'  => 'hg_book',
				'post_title' => 'Shelf',
			]
		);
		$chapter = self::factory()->post->create(
			[
				'post_type'   => 'hg_book',
				'post_title'  => 'Chapter',
				'post_parent' => $shelf,
			]
		);
		$this->screen_rows( [ $chapter ] );
		$_GET[ List_Table::QUERY_VAR ] = (string) $shelf;

		$cell = $this->cell( $chapter );
		$this->read_list( 'hg_book' );
		ob_start();
		$this->table->filter_controls( 'hg_book' );
		$controls = (string) ob_get_clean();
		unregister_post_type( 'hg_book' );
		Post_Types::reset();

		$this->assertStringContainsString( '<span class="screen-reader-text">Parent Book: </span>', $cell );
		$this->assertStringContainsString( '>All Books</a>', $controls );
	}

	public function test_a_type_that_names_itself_only_gets_core_s_default_labels(): void {
		register_post_type(
			'hg_doc',
			[
				'public'       => true,
				'hierarchical' => true,
				'labels'       => [
					'name'          => 'Docs',
					'singular_name' => 'Doc',
				],
			]
		);
		Post_Types::reset();
		$guide = self::factory()->post->create(
			[
				'post_type'  => 'hg_doc',
				'post_title' => 'Guide',
			]
		);
		$step  = self::factory()->post->create(
			[
				'post_type'   => 'hg_doc',
				'post_title'  => 'Step',
				'post_parent' => $guide,
			]
		);
		$this->screen_rows( [ $step ] );
		$_GET[ List_Table::QUERY_VAR ] = (string) $guide;

		$cell = $this->cell( $step );
		$this->read_list( 'hg_doc' );
		ob_start();
		$this->table->filter_controls( 'hg_doc' );
		$controls = (string) ob_get_clean();
		unregister_post_type( 'hg_doc' );
		Post_Types::reset();

		$this->assertStringContainsString( '<span class="screen-reader-text">Parent Page: </span>', $cell, 'Core fills parent_item_colon for every hierarchical type.' );
		$this->assertStringContainsString( '>Docs</a>', $controls, 'Core fills all_items from the menu name.' );
	}

	public function test_the_column_comes_after_the_title(): void {
		$this->assertSame(
			[ 'cb', 'title', List_Table::COLUMN, 'author', 'date' ],
			array_keys(
				$this->table->columns(
					[
						'cb'     => '',
						'title'  => 'Title',
						'author' => 'Author',
						'date'   => 'Date',
					]
				)
			)
		);
	}

	public function test_the_column_is_added_to_supported_types_on_admin_init(): void {
		global $wp_filter;
		$hooked = false;
		foreach ( $wp_filter['admin_init']->callbacks[10] ?? [] as $callback ) {
			$hooked = $hooked || ( is_array( $callback['function'] ) && $callback['function'][0] instanceof List_Table && 'hook_types' === $callback['function'][1] );
		}
		$this->assertTrue( $hooked, 'admin_init also runs for the Quick Edit save over Ajax.' );

		$this->table->hook_types();

		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filters.
		$this->assertArrayHasKey( List_Table::COLUMN, apply_filters( 'manage_page_posts_columns', [ 'title' => 'Title' ] ) );
		$this->assertArrayNotHasKey( List_Table::COLUMN, apply_filters( 'manage_post_posts_columns', [ 'title' => 'Title' ] ) );
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
	}

	public function test_a_cell_holds_the_page_s_own_trash_policy_for_the_dialog(): void {
		$about = $this->ids['about'];
		add_filter( 'kiln_hierarchy_guard_trash_policy', static fn( string $policy, \WP_Post $post ): string => $about === (int) $post->ID ? Settings::POLICY_KEEP : $policy, 10, 2 );
		update_option( Settings::OPTION, [ Settings::KEY_TRASH_POLICY => Settings::POLICY_TRASH_CHILDREN ] );

		$this->assertStringContainsString( 'data-policy="keep"', $this->cell( $about ), 'A filter chose this page’s own.' );
		$this->assertStringContainsString( 'data-policy="trash_children"', $this->cell( $this->ids['team'] ), 'The setting, for the others.' );
	}

	public function test_a_cell_shows_the_parent_and_the_subpage_count(): void {
		$cell = $this->cell( $this->ids['about'] );

		$this->assertStringContainsString( 'class="kiln-hierarchy-guard-cell" data-children="2" data-capped="0" data-urls-change="0" data-subpages-only="0" data-policy="reparent" data-title="About" data-parent="' . $this->ids['company'] . '"', $cell, 'The parent the row has now, which Bulk Edit compares with the one chosen; the row is known by core\'s own id.' );
		$this->assertStringContainsString( '<span class="screen-reader-text">Parent Page: </span><a href="', $cell );
		$this->set_permalink_structure( '/%postname%/' );
		$this->assertStringContainsString( 'data-urls-change="1"', $this->cell( $this->ids['about'] ), 'A published page whose URL a save changes, with pretty permalinks only.' );
		$this->set_permalink_structure( '' );
		$this->assertStringContainsString( '>Company</a><span aria-hidden="true"> · </span><a href="' . esc_url( List_Table::filter_url( 'page', $this->ids['about'] ) ) . '" aria-label="2 subpages: view all pages under “About”"><span title="2 subpages: view all pages under “About”">2 subpages</span></a>', $cell, 'The tooltip says what the link opens.' );
	}

	public function test_a_cell_says_whether_its_page_is_the_front_page_or_above_it(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$this->assertStringNotContainsString( 'data-front', $this->cell( $this->ids['about'] ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->ids['team'] );
		$this->table = new List_Table();

		$this->assertStringContainsString( 'data-front="below"', $this->cell( $this->ids['company'] ) );
		$this->assertStringContainsString( 'data-front="self"', $this->cell( $this->ids['team'] ) );
		$this->assertStringNotContainsString( 'data-front', $this->cell( $this->ids['history'] ) );
		$this->assertStringNotContainsString( 'data-front-only', $this->cell( $this->ids['company'] ), 'Other pages are below its only subpage.' );
		$this->set_permalink_structure( '' );
	}

	public function test_the_front_page_s_cell_says_whether_a_subpage_is_published(): void {
		$this->set_permalink_structure( '/%postname%/' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->ids['leadership'] );
		$this->page( 'office', $this->ids['leadership'], 'draft' );
		$this->table = new List_Table();
		$this->assertStringContainsString( 'data-subpages-only="0"', $this->cell( $this->ids['leadership'] ) );

		$this->page( 'board', $this->ids['leadership'] );
		$this->table = new List_Table();
		$this->assertStringContainsString( 'data-subpages-only="1"', $this->cell( $this->ids['leadership'] ) );
		$this->set_permalink_structure( '' );
	}

	public function test_a_cell_says_when_the_front_page_is_the_only_page_below(): void {
		$this->set_permalink_structure( '/%postname%/' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->ids['leadership'] );
		$this->table = new List_Table();

		$this->assertStringContainsString( 'data-front-only="1"', $this->cell( $this->ids['team'] ) );
		$this->page( 'office', $this->ids['leadership'] );
		$this->table = new List_Table();
		$this->assertStringNotContainsString( 'data-front-only', $this->cell( $this->ids['team'] ) );
		$this->set_permalink_structure( '' );
	}

	/**
	 * @dataProvider missing_pages
	 *
	 * @param string $missing Slug of the page that is missing from the database.
	 */
	public function test_a_missing_front_page_or_parent_costs_no_query_per_row( string $missing ): void {
		global $wpdb;
		$this->set_permalink_structure( '/%postname%/' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->ids['leadership'] );
		$wpdb->delete( $wpdb->posts, [ 'ID' => $this->ids[ $missing ] ] );
		clean_post_cache( $this->ids[ $missing ] );
		$rows = [ $this->ids['company'], $this->ids['about'], $this->ids['history'] ];
		$this->screen_rows( $rows );
		$this->cell( $rows[0] );

		$queries = $wpdb->num_queries;
		$this->cell( $rows[1] );
		$this->cell( $rows[2] );

		$this->assertSame( $queries, $wpdb->num_queries );
		$this->set_permalink_structure( '' );
	}

	/**
	 * @return array<string,array{string}>
	 */
	public static function missing_pages(): array {
		return [
			'front page' => [ 'leadership' ],
			'its parent' => [ 'team' ],
		];
	}

	public function test_a_cell_carries_the_page_s_title_as_the_server_names_it(): void {
		$titles = [
			'apostrophe' => [ "Mom's Page", 'data-title="Mom’s Page"' ],
			'markup'     => [ '<b>Bold</b> &amp; Co', 'data-title="Bold &amp; Co"' ],
			'zero'       => [ '0', 'data-title="(no title)"' ],
			'empty'      => [ '', 'data-title="(no title)"' ],
			// The title contains the text of an entity.
			'reference'  => [ 'Price &amp;times; 2', 'data-title="Price &amp;times; 2"' ],
		];
		foreach ( $titles as $name => [ $raw, $attribute ] ) {
			$id = self::factory()->post->create(
				[
					'post_type'   => 'page',
					'post_title'  => $raw,
					'post_status' => 'publish',
				]
			);

			$cell = $this->cell( $id );

			$this->assertStringContainsString( $attribute, $cell, $name );
			$html = new \DOMDocument();
			$html->loadHTML( '<?xml encoding="utf-8"?>' . $cell );
			$this->assertSame( Overview::title( $id ), $html->getElementsByTagName( 'span' )->item( 0 )->getAttribute( 'data-title' ), $name . ': read back, the preview’s own title.' );
		}
	}

	public function test_a_cell_without_subpages_shows_only_the_parent(): void {
		$cell = $this->cell( $this->ids['leadership'] );

		$this->assertStringContainsString( 'data-children="0"', $cell );
		$this->assertStringContainsString( '>Team</a></span>', $cell );
	}

	public function test_a_top_level_page_without_subpages_shows_a_dash(): void {
		$cell = $this->cell( $this->page( 'lonely' ) );

		$this->assertStringContainsString( '<span aria-hidden="true">—</span>', $cell );
		$this->assertStringContainsString( 'Top level, no subpages', $cell );
	}

	public function test_a_parent_in_the_trash_is_marked(): void {
		$this->trash_raw( $this->ids['team'] );

		$cell = $this->cell( $this->ids['leadership'] );

		$this->assertStringContainsString( 'Parent Page: </span>Team (in the Trash)', $cell, 'Core refuses to edit a page in the Trash, so it is not linked.' );
		$this->assertStringNotContainsString( 'post=' . $this->ids['team'] . '&action=edit', WP_HTML_Decoder::decode_attribute( $cell ), 'However core escapes a link.' );
	}

	public function test_a_parent_the_user_may_not_read_reads_private_in_a_sorted_list_too(): void {
		$private = $this->ids['about'];
		add_filter(
			'map_meta_cap',
			static function ( array $caps, string $cap, int $user_id, array $args ) use ( $private ): array {
				return 'read_post' === $cap && isset( $args[0] ) && $private === (int) $args[0] ? [ 'do_not_allow' ] : $caps;
			},
			10,
			4
		);
		// Core doesn't print the parent when the list is sorted by date.
		$_GET['orderby'] = 'date';
		$this->screen_rows( [ $this->ids['team'] ] );

		$cell = $this->cell( $this->ids['team'] );
		unset( $_GET['orderby'] );

		$this->assertStringContainsString( '<span class="screen-reader-text">Parent Page: </span>(private)<span aria-hidden="true"> · </span>', $cell );
		$this->assertStringNotContainsString( 'About', $cell, 'Neither its title nor a link to it.' );
		$this->assertStringNotContainsString( 'post=' . $private . '&action=edit', WP_HTML_Decoder::decode_attribute( $cell ) );
	}

	public function test_the_filter_s_trail_hides_an_ancestor_the_user_may_not_read(): void {
		$private = $this->ids['about'];
		add_filter(
			'map_meta_cap',
			static function ( array $caps, string $cap, int $user_id, array $args ) use ( $private ): array {
				return 'read_post' === $cap && isset( $args[0] ) && $private === (int) $args[0] ? [ 'do_not_allow' ] : $caps;
			},
			10,
			4
		);
		$_GET[ List_Table::QUERY_VAR ] = (string) $this->ids['team'];

		$this->read_list();
		ob_start();
		$this->table->filter_controls( 'page', 'top' );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '>Company</a><span aria-hidden="true"> › </span>(private)<span aria-hidden="true"> › </span><strong>Team</strong>', $html );
		$this->assertStringNotContainsString( 'About', $html );
	}

	public function test_counts_above_the_cap_show_a_plus(): void {
		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 1 );

		$cell = $this->cell( $this->ids['about'] );

		$this->assertStringContainsString( 'aria-label="1+ subpage: view all pages under “About”"><span title="1+ subpage: view all pages under “About”">1+ subpage</span></a>', $cell );
		$this->assertStringContainsString( 'data-children="1" data-capped="1"', $cell, 'The count shown, up to the cap, and whether more exist.' );
	}

	public function test_a_screen_of_rows_is_counted_in_one_query(): void {
		$this->screen_rows( [ $this->ids['company'], $this->ids['about'], $this->ids['team'], $this->ids['history'] ] );

		$queries = get_num_queries();
		foreach ( [ 'company', 'about', 'team', 'history' ] as $slug ) {
			$this->cell( $this->ids[ $slug ] );
		}

		$this->assertSame( 1, get_num_queries() - $queries );
	}

	public function test_drafts_with_subpages_add_no_queries_per_row(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$queries = function ( int $drafts ): int {
			$rows = [];
			foreach ( range( 1, $drafts ) as $n ) {
				$rows[] = $this->page( "draft-{$drafts}-{$n}", 0, 'draft' );
				$this->page( 'below', $this->page( 'inner', end( $rows ), 'draft' ), 'draft' );
			}
			$GLOBALS['wp_query'] = new WP_Query(
				[
					'post_type'   => 'page',
					'post__in'    => $rows,
					'post_status' => 'any',
				]
			);
			$this->table         = new List_Table();
			$before              = get_num_queries();
			foreach ( $rows as $id ) {
				$this->assertStringContainsString( 'data-subpages-only="0"', $this->cell( $id ) );
			}
			return get_num_queries() - $before;
		};

		$this->assertSame( $queries( 1 ), $queries( 10 ) );
		$this->set_permalink_structure( '' );
	}

	public function test_core_s_tree_mode_counts_the_shown_rows_in_one_query(): void {
		$this->screen_rows( array_values( $this->ids ), 'id=>parent' );
		// Remove the parents from the cache.
		clean_post_cache( $this->ids['company'] );
		clean_post_cache( $this->ids['team'] );

		$queries = get_num_queries();
		$cells   = array_map( [ $this, 'cell' ], [ $this->ids['about'], $this->ids['team'] ] );

		// One query for the parents and one for the subpage counts.
		$this->assertSame( 2, get_num_queries() - $queries );
		$this->assertStringContainsString( 'data-children="2"', $cells[0] );
		$this->assertStringContainsString( 'data-children="1"', $cells[1] );
	}

	public function test_a_narrowed_tree_view_counts_the_children_outside_it(): void {
		// The page's only subpage is a draft, which this view doesn't list.
		self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_parent' => $this->ids['history'],
			]
		);
		$this->screen_rows( [ $this->ids['company'], $this->ids['about'], $this->ids['history'], $this->ids['team'], $this->ids['leadership'] ], 'id=>parent' );
		$asked = 0;
		add_action(
			'kiln_hierarchy_guard_list_script',
			static function () use ( &$asked ): void {
				++$asked;
			}
		);

		$cell = $this->cell( $this->ids['history'] );

		$this->assertStringContainsString( 'data-children="1"', $cell );
		$this->assertStringContainsString( '1 subpage</span></a>', $cell );
		$this->assertSame( 1, $asked, 'The script is asked, so the Trash link opens the dialog.' );
	}

	public function test_page_two_of_a_tree_counts_only_the_shown_rows_and_their_ancestors(): void {
		update_user_option( get_current_user_id(), 'edit_page_per_page', 2 );
		// Page 2 displays About as an ancestor, and then History and Team.
		$this->screen_rows( [ $this->ids['company'], $this->ids['about'], $this->ids['history'], $this->ids['team'], $this->ids['leadership'] ], 'id=>parent' );
		$query = $GLOBALS['wp_query'];
		$query->set( 'paged', 2 );

		$sql = [];
		$log = static function ( string $statement ) use ( &$sql ): string {
			$sql[] = $statement;
			return $statement;
		};
		add_filter( 'query', $log );
		$cells = [ $this->cell( $this->ids['about'] ), $this->cell( $this->ids['team'] ), $this->cell( $this->ids['history'] ) ];
		remove_filter( 'query', $log );

		$this->assertStringContainsString( 'data-children="2"', $cells[0] );
		$this->assertStringContainsString( 'data-children="1"', $cells[1] );
		$this->assertStringContainsString( 'data-children="0"', $cells[2] );

		$counting = implode( "\n", array_filter( $sql, static fn( string $s ): bool => false !== strpos( $s, 'post_status NOT IN' ) ) );
		$this->assertCount( 1, array_filter( $sql, static fn( string $s ): bool => false !== strpos( $s, 'post_status NOT IN' ) ), 'One statement counts the screen.' );
		$this->assertMatchesRegularExpression( '/post_parent = ' . $this->ids['team'] . '\b/', $counting );
		$this->assertDoesNotMatchRegularExpression( '/post_parent = ' . $this->ids['leadership'] . '\b/', $counting, 'Leadership is past the page.' );
	}

	public function test_a_tree_page_counts_a_page_whose_parent_the_view_leaves_out_after_the_tree(): void {
		update_user_option( get_current_user_id(), 'edit_page_per_page', 6 );
		// The parent is a draft that isn't in the list, so core prints the page after the tree.
		$orphan = $this->page( 'orphan', $this->page( 'hidden-parent', 0, 'draft' ) );
		$this->page( 'orphan-child', $orphan );
		$this->screen_rows( [ $this->ids['company'], $this->ids['about'], $this->ids['history'], $this->ids['team'], $this->ids['leadership'], $orphan ], 'id=>parent' );

		$counts = 0;
		$log    = static function ( string $statement ) use ( &$counts ): string {
			$counts += false !== strpos( $statement, 'post_status NOT IN' ) ? 1 : 0;
			return $statement;
		};
		add_filter( 'query', $log );
		$cells = [ $this->cell( $this->ids['company'] ), $this->cell( $orphan ) ];
		remove_filter( 'query', $log );

		$this->assertStringContainsString( 'data-children="1"', $cells[1] );
		$this->assertSame( 1, $counts, 'The page after the tree is on the screen, counted with the others.' );
	}

	public function test_a_trashed_page_whose_subpages_were_trashed_counts_zero(): void {
		foreach ( [ 'about', 'history', 'team', 'leadership' ] as $slug ) {
			$this->trash_raw( $this->ids[ $slug ] );
		}
		$this->screen_rows( [ $this->ids['about'], $this->ids['history'], $this->ids['team'], $this->ids['leadership'] ], 'id=>parent' );

		$cell = $this->cell( $this->ids['about'] );

		$this->assertStringContainsString( 'data-children="0"', $cell );
		$this->assertStringNotContainsString( 'view all pages', $cell );
	}

	public function test_rows_with_subpages_get_view_subpages(): void {
		$actions = $this->table->row_actions( [ 'edit' => 'Edit' ], get_post( $this->ids['about'] ) );

		$this->assertArrayHasKey( 'kiln_hierarchy_guard_subpages', $actions );
		$this->assertStringContainsString( 'kiln_hierarchy_guard_under=' . $this->ids['about'], $actions['kiln_hierarchy_guard_subpages'] );
		$this->assertSame( [ 'edit' => 'Edit' ], $this->table->row_actions( [ 'edit' => 'Edit' ], get_post( $this->ids['leadership'] ) ) );
	}

	public function test_the_filter_lists_the_subtree_in_paginated_rows(): void {
		$_GET[ List_Table::QUERY_VAR ] = (string) $this->ids['about'];

		$vars = $this->filtered(
			[
				'post_type'              => 'page',
				'orderby'                => 'menu_order title',
				'order'                  => 'asc',
				'posts_per_page'         => -1,
				'posts_per_archive_page' => -1,
				'fields'                 => 'id=>parent',
			]
		);

		$this->assertSame( [ $this->ids['history'], $this->ids['team'], $this->ids['leadership'] ], $vars['post__in'] );
		$this->assertSame( 'post__in', $vars['orderby'], 'The walk’s tree order, and not core’s tree mode, which loads every page.' );
		$this->assertSame( 20, $vars['posts_per_page'] );
		$this->assertArrayNotHasKey( 'fields', $vars );
	}

	public function test_the_filter_lists_each_page_followed_by_its_own_subpages(): void {
		$early                         = $this->page( 'aa-early', $this->ids['history'] );
		$_GET[ List_Table::QUERY_VAR ] = (string) $this->ids['about'];

		$vars = $this->filtered(
			[
				'post_type' => 'page',
				'orderby'   => 'menu_order title',
			]
		);

		$this->assertSame( [ $this->ids['history'], $early, $this->ids['team'], $this->ids['leadership'] ], $vars['post__in'], 'Not level by level, where branches interleave.' );
	}

	/**
	 * Custom sort orders and the expected orderby of the list query.
	 *
	 * @return array<string,array{0:mixed,1:mixed}> Value of the orderby query var and the expected value.
	 */
	public static function crafted_orderby(): array {
		return [
			'post__in itself' => [ 'post__in', 'post__in' ],
			'wrong case'      => [ 'Menu_Order Title', 'Menu_Order Title' ],
			'an array'        => [ [ 'title' ], [ 'title' ] ],
			'empty'           => [ '', '' ],
			'slashed'         => [ 'menu_order\\ title', 'menu_order\\ title' ],
			'none'            => [ null, null ],
		];
	}

	/**
	 * @dataProvider crafted_orderby
	 *
	 * @param mixed $orderby  Value of the orderby query var, or null.
	 * @param mixed $expected Expected value, or null.
	 */
	public function test_a_crafted_orderby_is_left_as_sent_and_the_subtree_still_filters( $orderby, $expected ): void {
		$_GET[ List_Table::QUERY_VAR ] = (string) $this->ids['about'];
		$vars                          = [ 'post_type' => 'page' ];
		if ( null !== $orderby ) {
			$vars['orderby'] = $orderby;
		}

		$vars = $this->filtered( $vars );

		$this->assertSame( $expected, $vars['orderby'] ?? null );
		$this->assertSame( [ $this->ids['history'], $this->ids['team'], $this->ids['leadership'] ], $vars['post__in'] );
	}

	public function test_a_sorted_list_keeps_its_sort(): void {
		$_GET[ List_Table::QUERY_VAR ] = (string) $this->ids['about'];

		$vars = $this->filtered(
			[
				'post_type'      => 'page',
				'orderby'        => 'date',
				'posts_per_page' => 20,
			]
		);

		$this->assertSame( 'date', $vars['orderby'] );
		$this->assertCount( 3, $vars['post__in'] );
	}

	public function test_a_page_without_subpages_filters_to_nothing(): void {
		$_GET[ List_Table::QUERY_VAR ] = (string) $this->ids['leadership'];

		$this->assertSame( [ 0 ], $this->filtered( [ 'post_type' => 'page' ] )['post__in'] );
	}

	/**
	 * @testWith [{}]
	 *           [{"orderby":"title","order":"desc"}]
	 *           [{"s":"sub"}]
	 *           [{"s":"sub","orderby":"date"}]
	 *
	 * @param array<string,string> $args Other arguments of the list.
	 */
	public function test_the_filter_has_its_own_totals_after_the_last_page( array $args ): void {
		update_user_option( get_current_user_id(), 'edit_page_per_page', 2 );
		foreach ( [ 'sub-one', 'sub-two', 'sub-three' ] as $slug ) {
			$this->page( $slug, $this->ids['leadership'] );
		}
		$_GET = $args + [
			'post_type'           => 'page',
			List_Table::QUERY_VAR => (string) $this->ids['leadership'],
		];
		// The hooked table keeps the subpages that it loaded in another test.
		remove_all_filters( 'request' );
		remove_all_filters( 'the_posts' );
		$this->table->register();

		$expected = [
			'items' => 3,
			'pages' => 2,
		];
		$this->assertSame( [ 'rows' => 1 ] + $expected, Harness::list_totals( 2 ), 'The last page.' );
		$this->assertSame( [ 'rows' => 0 ] + $expected, Harness::list_totals( 3 ) );
		$this->assertSame( [ 'rows' => 0 ] + $expected, Harness::list_totals( 9 ) );
	}

	public function test_a_later_page_of_an_empty_filter_has_the_totals_of_the_first(): void {
		$_GET = [
			'post_type'           => 'page',
			List_Table::QUERY_VAR => (string) $this->ids['leadership'],
		];
		remove_all_filters( 'request' );
		remove_all_filters( 'the_posts' );
		$this->table->register();

		$first = Harness::list_totals( 1 );

		$this->assertSame( 0, $first['items'], 'Precondition.' );
		$this->assertSame( $first, Harness::list_totals( 2 ) );
	}

	public function test_the_filter_ignores_other_screens_and_types(): void {
		$_GET[ List_Table::QUERY_VAR ] = (string) $this->ids['about'];
		$vars                          = [ 'post_type' => 'page' ];

		$GLOBALS['pagenow'] = 'upload.php';
		$this->assertSame( $vars, $this->filtered( $vars ) );

		$GLOBALS['pagenow'] = 'edit.php';
		$this->assertSame( [ 'post_type' => 'post' ], $this->filtered( [ 'post_type' => 'post' ] ) );

		$_GET[ List_Table::QUERY_VAR ] = (string) self::factory()->post->create();
		$this->assertSame( $vars, $this->filtered( $vars ), 'The filtered ID is not a page.' );
	}

	public function test_an_array_post_type_is_left_alone_without_a_warning(): void {
		$_GET[ List_Table::QUERY_VAR ] = (string) $this->ids['about'];
		$vars                          = [ 'post_type' => [ 'post', 'page' ] ];

		$this->assertSame( $vars, $this->filtered( $vars ) );
	}

	public function test_the_filter_stops_at_the_cap_and_says_so(): void {
		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 2 );
		$_GET[ List_Table::QUERY_VAR ] = (string) $this->ids['about'];

		$this->assertCount( 2, $this->filtered( [ 'post_type' => 'page' ] )['post__in'] );

		$this->read_list();
		ob_start();
		$this->table->filter_controls( 'page', 'top' );
		$this->assertStringContainsString( '(the first 2, closest levels first)', (string) ob_get_clean() );
	}

	public function test_a_translated_filter_sentence_takes_its_parts_where_it_puts_them_and_is_escaped(): void {
		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 2 );
		$_GET[ List_Table::QUERY_VAR ] = (string) $this->ids['about'];
		$translate                     = static fn( $translation, $text ) => 'Subpages of %1$s (the first %2$s, closest levels first)' === $text ? '%2$s & 100%% <b> of %1$s' : $translation;
		add_filter( 'gettext_kiln-hierarchy-guard', $translate, 10, 2 );

		$this->read_list();
		ob_start();
		$this->table->filter_controls( 'page', 'top' );
		$html = (string) ob_get_clean();
		remove_filter( 'gettext_kiln-hierarchy-guard', $translate, 10 );

		$trail = '<a href="' . esc_url( List_Table::filter_url( 'page', $this->ids['company'] ) ) . '">Company</a><span aria-hidden="true"> › </span><strong>About</strong>';
		$this->assertStringContainsString( '">2 &amp; 100% &lt;b&gt; of ' . wp_kses_post( $trail ) . '<span aria-hidden="true"> · </span>', $html, 'The count goes first, as the translation puts it; the translation is escaped, the trail is markup.' );
	}

	public function test_the_filter_controls_keep_the_filter_and_show_the_ancestors(): void {
		$_GET[ List_Table::QUERY_VAR ] = (string) $this->ids['team'];

		$this->read_list();
		ob_start();
		$this->table->filter_controls( 'page', 'top' );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '<input type="hidden" name="kiln_hierarchy_guard_under" value="' . $this->ids['team'] . '">', $html );
		$trail = '<a href="' . esc_url( List_Table::filter_url( 'page', $this->ids['company'] ) ) . '">Company</a><span aria-hidden="true"> › </span><a href="' . esc_url( List_Table::filter_url( 'page', $this->ids['about'] ) ) . '">About</a><span aria-hidden="true"> › </span><strong>Team</strong>';
		$this->assertStringContainsString( 'Subpages of ' . wp_kses_post( $trail ), $html );
		$this->assertStringContainsString( '>All Pages</a>', $html );

		ob_start();
		$this->table->filter_controls( 'page', 'bottom' );
		$this->assertSame( '', (string) ob_get_clean(), 'Printed once, above the table.' );
	}

	public function test_core_s_list_query_returns_the_subtree_in_flat_rows(): void {
		require_once ABSPATH . 'wp-admin/includes/post.php';
		$_GET = [
			'post_type'           => 'page',
			List_Table::QUERY_VAR => (string) $this->ids['about'],
		];

		wp_edit_posts_query();

		$this->assertEqualSets( [ $this->ids['history'], $this->ids['team'], $this->ids['leadership'] ], wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );
		$this->assertNotSame( 'menu_order title', $GLOBALS['wp_query']->query['orderby'] );
		$_GET = [];
	}

	public function test_a_flat_screen_loads_the_rows_parents_in_one_query(): void {
		$this->screen_rows( [ $this->ids['history'], $this->ids['leadership'] ] );
		// Remove the parents, which aren't rows on this screen, from the cache.
		clean_post_cache( $this->ids['about'] );
		clean_post_cache( $this->ids['team'] );

		$queries = get_num_queries();
		$this->cell( $this->ids['history'] );
		$this->cell( $this->ids['leadership'] );

		$this->assertSame( 2, get_num_queries() - $queries, 'The counts, then every parent the column prints, not one query per parent.' );
	}

	public function test_page_two_of_a_search_counts_the_rows_it_shows(): void {
		update_user_option( get_current_user_id(), 'edit_page_per_page', 2 );
		$query        = new WP_Query();
		$query->query = [
			'fields' => 'id=>parent',
			's'      => 'a',
		];
		$query->set( 'paged', 2 );
		$query->posts        = array_map(
			fn( string $slug ) => (object) [
				'ID'          => $this->ids[ $slug ],
				'post_parent' => (int) get_post_field( 'post_parent', $this->ids[ $slug ] ),
			],
			[ 'company', 'history', 'about', 'team' ]
		);
		$GLOBALS['wp_query'] = $query;

		$queries = get_num_queries();
		$cells   = [ $this->cell( $this->ids['about'] ), $this->cell( $this->ids['team'] ) ];

		$this->assertLessThanOrEqual( 2, get_num_queries() - $queries );
		$this->assertStringContainsString( 'data-children="2"', $cells[0] );
		$this->assertStringContainsString( 'data-children="1"', $cells[1] );
	}

	/**
	 * Returns the Parent field that core prints in Quick Edit or Bulk Edit.
	 *
	 * @param bool $bulk Whether the form is Bulk Edit.
	 * @return string HTML.
	 */
	private function parent_field( bool $bulk ): string {
		$args = [
			'post_type' => 'page',
			'name'      => 'post_parent',
			'echo'      => 0,
		];
		$args = apply_filters( 'quick_edit_dropdown_pages_args', $args, $bulk ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter.
		return wp_dropdown_pages( $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Returned, not printed.
	}

	/**
	 * @dataProvider site_sizes
	 *
	 * @param int  $published Number of published pages.
	 * @param bool $kept      Whether the filtered list keeps the Parent field.
	 */
	public function test_the_filter_leaves_out_the_parent_field_on_very_large_sites( int $published, bool $kept ): void {
		add_filter( 'wp_count_posts', static fn(): object => (object) [ 'publish' => $published ] );
		$this->filtered( Harness::list_vars() );
		$this->assertStringContainsString( '<select', $this->parent_field( false ), 'The normal list keeps it.' );

		$_GET[ List_Table::QUERY_VAR ] = (string) $this->ids['company'];
		$this->filtered( Harness::list_vars() );
		foreach ( [ false, true ] as $bulk ) {
			$html = $this->parent_field( $bulk );
			$this->assertSame( $kept, str_contains( $html, '<select' ) );
			$this->assertSame( ! $kept, str_contains( $html, Contract::CLASS_NO_PARENT ) );
		}
		$other = wp_dropdown_pages(
			[
				'name' => 'post_parent',
				'echo' => 0,
			]
		);
		$this->assertStringContainsString( '<select', $other, 'A dropdown of another plugin.' );
	}

	/**
	 * @return array<string,array{int,bool}>
	 */
	public static function site_sizes(): array {
		return [
			'at the limit'    => [ 2000, true ],
			'above the limit' => [ 2001, false ],
		];
	}

	public function test_a_save_without_the_parent_field_keeps_the_parent(): void {
		bulk_edit_posts(
			[
				'post_type' => 'page',
				'post'      => [ $this->ids['team'], $this->ids['history'] ],
				'_status'   => 'draft',
			]
		);
		edit_post(
			[
				'post_ID'     => $this->ids['about'],
				'post_type'   => 'page',
				'post_name'   => 'about-us',
				'_status'     => 'publish',
				'post_status' => 'publish',
			]
		);

		clean_post_cache( $this->ids['team'] );
		$this->assertSame( 'draft', get_post_status( $this->ids['team'] ) );
		$this->assertSame( $this->ids['about'], wp_get_post_parent_id( $this->ids['team'] ) );
		$this->assertSame( $this->ids['about'], wp_get_post_parent_id( $this->ids['history'] ) );
		$this->assertSame( 'about-us', get_post( $this->ids['about'] )->post_name );
		$this->assertSame( $this->ids['company'], wp_get_post_parent_id( $this->ids['about'] ) );
	}

	public function test_a_page_the_user_cannot_read_is_not_a_filter(): void {
		$private = $this->ids['team'];
		add_filter(
			'map_meta_cap',
			static function ( array $caps, string $cap, int $user_id, array $args ) use ( $private ): array {
				return 'read_post' === $cap && isset( $args[0] ) && $private === (int) $args[0] ? [ 'do_not_allow' ] : $caps;
			},
			10,
			4
		);
		$_GET[ List_Table::QUERY_VAR ] = (string) $private;

		$this->assertSame( [ 'post_type' => 'page' ], $this->filtered( [ 'post_type' => 'page' ] ) );
		$this->read_list();
		ob_start();
		$this->table->filter_controls( 'page', 'top' );
		$this->assertSame( '', (string) ob_get_clean() );
	}

	public function test_the_list_script_is_asked_for_once_when_a_row_has_subpages(): void {
		$asked = 0;
		add_action(
			'kiln_hierarchy_guard_list_script',
			static function () use ( &$asked ): void {
				++$asked;
			}
		);

		$this->cell( $this->ids['leadership'] );
		$this->assertSame( 0, $asked, 'No subpages, nothing for the script to do.' );

		$this->cell( $this->ids['about'] );
		$this->cell( $this->ids['team'] );
		$this->assertSame( 1, $asked );
	}

	public function test_the_list_script_is_asked_for_a_page_without_subpages_whose_url_a_save_changes(): void {
		$asked = 0;
		add_action(
			'kiln_hierarchy_guard_list_script',
			static function () use ( &$asked ): void {
				++$asked;
			}
		);
		$draft = $this->page( 'draft', 0, 'draft' );
		$this->set_permalink_structure( '/%postname%/' );

		$this->cell( $draft );
		$this->assertSame( 0, $asked, 'A draft without subpages: no save changes a URL.' );

		$this->cell( $this->ids['leadership'] );
		$this->assertSame( 1, $asked, 'Quick Edit tells what a save of it changed.' );
	}

	/**
	 * Returns a list table in the Tree view.
	 *
	 * @param int[] $top  IDs of the top-level pages.
	 * @param int   $open ID of the opened page, or 0.
	 * @return List_Table
	 */
	private function tree_table( array $top, int $open = 0 ): List_Table {
		$_GET[ Tree_View::QUERY_VAR ] = Tree_View::VIEW;
		if ( $open > 0 ) {
			$_GET[ Tree_View::OPEN_VAR ] = (string) $open;
		}
		$this->tree = new Tree_View();
		$this->tree->filter_request( Harness::list_vars() );
		$query = new WP_Query();
		$query->set( 'post_type', 'page' );
		$query->found_posts      = count( $top );
		$GLOBALS['wp_the_query'] = $query;
		$query->posts            = (array) $this->tree->open_levels( array_map( 'get_post', $top ), $query );
		$GLOBALS['wp_query']     = $query;
		$this->table             = new List_Table( $this->tree );
		return $this->table;
	}

	/**
	 * Creates a list table for a search in the Tree view.
	 */
	private function tree_search(): void {
		$this->tree = new Tree_View();
		$this->tree->filter_request( Harness::list_vars() );
		$this->table = new List_Table( $this->tree );
	}

	public function test_a_tree_cell_holds_the_toggle_and_the_count_but_not_the_parent(): void {
		$this->tree_table( [ $this->ids['company'] ], $this->ids['about'] );

		$cell = $this->cell( $this->ids['team'] );

		$this->assertStringNotContainsString( 'Parent:', $cell, 'The indent shows the parent.' );
		$this->assertStringContainsString( '<a class="kiln-hierarchy-guard-toggle" href="' . esc_url( $this->tree->place_url( 'page', $this->ids['team'] ) ) . '"><span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span><span class="screen-reader-text">Show the subpages of “Team”</span></a><a', $cell, 'Without JavaScript the toggle reloads the view opened at the page.' );
		$this->assertStringContainsString( 'aria-label="1 subpage: view all pages under “Team”"><span title="1 subpage: view all pages under “Team”">1 subpage</span></a>', $cell );
		$this->assertStringContainsString( 'class="kiln-hierarchy-guard-cell" data-children="1" data-capped="0" data-urls-change="0" data-subpages-only="0" data-policy="reparent" data-title="Team" data-level="2" data-parent="' . $this->ids['about'] . '" data-page="1" data-position="2" data-setsize="2"', $cell );
	}

	public function test_an_opened_tree_row_closes_to_its_parent_and_says_what_it_shows(): void {
		$this->tree_table( [ $this->ids['company'] ], $this->ids['about'] );

		$cell = $this->cell( $this->ids['about'] );

		$this->assertStringContainsString( 'href="' . esc_url( $this->tree->place_url( 'page', $this->ids['company'] ) ) . '"><span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span><span class="screen-reader-text">Hide the subpages of “About”</span>', $cell );
		$this->assertStringContainsString( 'data-open="1"', $cell );
		$this->assertStringContainsString( '<span aria-hidden="true">—</span><span class="screen-reader-text">No subpages</span>', $this->cell( $this->ids['history'] ) );
	}

	public function test_an_opened_tree_row_with_more_links_to_its_next_50(): void {
		for ( $i = 1; $i <= 50; $i++ ) {
			$this->page( sprintf( 'more-%02d', $i ), $this->ids['about'] );
		}
		$this->tree_table( [ $this->ids['company'] ], $this->ids['about'] );

		$this->assertStringContainsString( '<a class="kiln-hierarchy-guard-more" href="' . esc_url( $this->tree->place_url( 'page', $this->ids['about'], 2 ) ) . '" data-page="2" aria-label="Show more subpages of “About”">Show more</a>', $this->cell( $this->ids['about'] ), 'Named for its page, as the script’s button is.' );
	}

	public function test_the_tree_s_own_labels_name_a_page_as_the_server_names_it(): void {
		global $wpdb;
		for ( $i = 1; $i <= 50; $i++ ) {
			$this->page( sprintf( 'more-%02d', $i ), $this->ids['about'] );
		}
		$titles = [
			'about' => '<b>About</b> &amp; Co',
			'team'  => '<em>Team</em>',
		];
		foreach ( $titles as $page => $title ) {
			$wpdb->update( $wpdb->posts, [ 'post_title' => $title ], [ 'ID' => $this->ids[ $page ] ] );
			clean_post_cache( $this->ids[ $page ] );
		}
		$this->tree_table( [ $this->ids['company'] ], $this->ids['about'] );

		$about = $this->cell( $this->ids['about'] );
		$team  = $this->cell( $this->ids['team'] );

		// Overview::title() removes the markup, and the ampersand is escaped once.
		$this->assertStringContainsString( '<span class="screen-reader-text">Hide the subpages of “About &amp; Co”</span>', $about );
		$this->assertStringContainsString( 'aria-label="Show more subpages of “About &amp; Co”">Show more</a>', $about );
		$this->assertStringContainsString( 'data-title="About &amp; Co"', $about );
		$this->assertStringContainsString( '<span class="screen-reader-text">Show the subpages of “Team”</span>', $team );
		$this->assertStringContainsString( 'aria-label="1 subpage: view all pages under “Team”"><span title="1 subpage: view all pages under “Team”">1 subpage</span></a>', $team );
	}

	public function test_past_the_cap_an_opened_tree_row_says_only_the_oldest_are_shown(): void {
		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 1 );
		$this->tree_table( [ $this->ids['company'] ], $this->ids['about'] );

		$cell = $this->cell( $this->ids['about'] );

		$this->assertStringContainsString( '<span class="kiln-hierarchy-guard-capped">Only the 1 oldest subpage is shown.</span>', $cell );
		$this->assertStringContainsString( 'data-children="1" data-capped="1"', $cell, 'The script reads past the cap from its own attribute.' );
	}

	public function test_a_tree_row_the_user_may_not_edit_has_no_toggle_but_keeps_its_count(): void {
		$locked = $this->ids['about'];
		add_filter(
			'map_meta_cap',
			static function ( array $caps, string $cap, int $user_id, array $args ) use ( $locked ): array {
				return 'edit_post' === $cap && isset( $args[0] ) && $locked === (int) $args[0] ? [ 'do_not_allow' ] : $caps;
			},
			10,
			4
		);
		$this->tree_table( [ $this->ids['company'] ], $this->ids['company'] );

		$cell = $this->cell( $this->ids['about'] );

		$this->assertStringNotContainsString( 'kiln-hierarchy-guard-toggle', $cell, 'The route needs edit rights on the page it opens.' );
		$this->assertStringContainsString( '2 subpages</span></a>', $cell, 'Its count still links to what sits under it.' );
	}

	public function test_a_page_opened_whose_subpages_the_user_may_not_read_keeps_its_toggle_and_count_and_says_so(): void {
		$hidden = [ $this->ids['leadership'] ];
		for ( $i = 1; $i <= 50; $i++ ) {
			$hidden[] = $this->page( sprintf( 'kept-%02d', $i ), $this->ids['team'] );
		}
		$readable = $this->page( 'zz-open', $this->ids['team'] );
		add_filter(
			'map_meta_cap',
			static function ( array $caps, string $cap, int $user_id, array $args ) use ( $hidden ): array {
				return 'read_post' === $cap && isset( $args[0] ) && in_array( (int) $args[0], $hidden, true ) ? [ 'do_not_allow' ] : $caps;
			},
			10,
			4
		);
		$this->tree_table( [ $this->ids['company'] ], $this->ids['team'] );

		$cell = $this->cell( $this->ids['team'] );

		$this->assertStringContainsString( '<span class="screen-reader-text">Hide the subpages of “Team”</span>', $cell, 'Open, with its toggle.' );
		$this->assertStringContainsString( 'data-children="52"', $cell, 'The live count, so Trash still asks what happens to them.' );
		$this->assertStringContainsString( '52 subpages</span></a>', $cell );
		$this->assertStringContainsString( '<span class="kiln-hierarchy-guard-hidden">You can’t view these subpages.</span>', $cell );
		$this->assertStringContainsString( 'kiln_hierarchy_guard_children_page=2', $cell, 'Show more leads to the readable one.' );
		$this->assertArrayHasKey( 'kiln_hierarchy_guard_subpages', $this->table->row_actions( [], get_post( $this->ids['team'] ) ) );
		$this->assertNotContains( $readable, wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );
	}

	public function test_a_tree_screen_counts_its_opened_levels_in_the_same_one_query(): void {
		for ( $i = 1; $i <= 30; $i++ ) {
			$this->page( sprintf( 'wide-%02d', $i ), $this->ids['about'] );
		}
		$this->tree_table( [ $this->ids['company'] ], $this->ids['about'] );
		$rows = wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' );

		$queries = get_num_queries();
		foreach ( $rows as $id ) {
			$this->cell( (int) $id );
		}

		$this->assertCount( 34, $rows );
		$this->assertSame( 1, get_num_queries() - $queries, 'The 34 rows, opened levels included, are counted in one statement.' );
	}

	public function test_a_tree_search_shows_each_parent_path_with_ancestor_links(): void {
		$_GET[ Tree_View::QUERY_VAR ] = Tree_View::VIEW;
		$_GET['s']                    = 'lead';
		$this->tree_search();
		$this->screen_rows( [ $this->ids['leadership'], $this->ids['company'] ] );

		$cell = $this->cell( $this->ids['leadership'] );

		$this->assertStringContainsString( '<span class="screen-reader-text">Parent pages: </span><a href="' . esc_url( List_Table::filter_url( 'page', $this->ids['company'] ) ) . '">Company</a><span aria-hidden="true"> › </span><a href="' . esc_url( List_Table::filter_url( 'page', $this->ids['about'] ) ) . '">About</a><span aria-hidden="true"> › </span><a href="' . esc_url( List_Table::filter_url( 'page', $this->ids['team'] ) ) . '">Team</a>', $cell, 'Every ancestor links to its own subtree.' );
		$this->assertStringContainsString( 'Top level, no subpages', $this->cell( $this->page( 'lonely-lead' ) ) );
		$this->assertStringContainsString( '1 subpage</span></a>', $this->cell( $this->ids['company'] ) );
	}

	public function test_a_tree_search_names_one_parent_page_in_the_singular(): void {
		$_GET[ Tree_View::QUERY_VAR ] = Tree_View::VIEW;
		$_GET['s']                    = 'about';
		$this->tree_search();
		$this->screen_rows( [ $this->ids['about'] ] );

		$this->assertStringContainsString( '<span class="screen-reader-text">Parent Page: </span><a href="', $this->cell( $this->ids['about'] ) );
	}

	public function test_a_closed_toggle_points_toward_the_title_right_to_left(): void {
		$GLOBALS['wp_locale']->text_direction = 'rtl';
		$this->tree_table( [ $this->ids['company'] ] );

		$this->assertStringContainsString( 'dashicons-arrow-left-alt2', $this->cell( $this->ids['company'] ), 'tear_down() sets the direction back.' );
	}

	public function test_an_opened_top_level_row_closes_to_the_tree_with_nothing_opened(): void {
		$this->tree_table( [ $this->ids['company'] ], $this->ids['company'] );

		$this->assertStringContainsString( '<a class="kiln-hierarchy-guard-toggle" href="' . esc_url( $this->tree->place_url( 'page' ) ) . '"><span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>', $this->cell( $this->ids['company'] ), 'No kiln_hierarchy_guard_open and no children page.' );
	}

	public function test_a_tree_search_names_a_parent_in_the_trash_without_a_link(): void {
		$this->trash_raw( $this->ids['about'] );
		$_GET[ Tree_View::QUERY_VAR ] = Tree_View::VIEW;
		$_GET['s']                    = 'team';
		$this->tree_search();
		$this->screen_rows( [ $this->ids['team'] ] );

		$cell = $this->cell( $this->ids['team'] );

		$this->assertStringContainsString( '>Company</a><span aria-hidden="true"> › </span>About (in the Trash)<span aria-hidden="true"> · </span>', $cell );
		$this->assertStringNotContainsString( 'href="' . esc_url( List_Table::filter_url( 'page', $this->ids['about'] ) ) . '"', $cell, 'A page in the Trash is no filter.' );
	}

	public function test_a_tree_search_hides_a_parent_the_user_may_not_read(): void {
		$private = $this->ids['about'];
		add_filter(
			'map_meta_cap',
			static function ( array $caps, string $cap, int $user_id, array $args ) use ( $private ): array {
				return 'read_post' === $cap && isset( $args[0] ) && $private === (int) $args[0] ? [ 'do_not_allow' ] : $caps;
			},
			10,
			4
		);
		$_GET[ Tree_View::QUERY_VAR ] = Tree_View::VIEW;
		$_GET['s']                    = 'team';
		$this->tree_search();
		$this->screen_rows( [ $this->ids['team'] ] );

		$cell = $this->cell( $this->ids['team'] );

		$this->assertStringContainsString( '>Company</a><span aria-hidden="true"> › </span>(private)<span aria-hidden="true"> · </span>', $cell );
		$this->assertStringNotContainsString( 'About', $cell, 'Neither its title nor a link to it.' );
	}

	public function test_a_tree_search_loads_the_screen_s_ancestors_one_level_at_a_time(): void {
		$_GET[ Tree_View::QUERY_VAR ] = Tree_View::VIEW;
		$_GET['s']                    = 'e';
		$this->tree_search();
		$deep = $this->page( 'deep', $this->ids['leadership'] );
		$this->screen_rows( [ $deep, $this->ids['history'] ] );
		foreach ( [ 'company', 'about', 'team', 'leadership' ] as $slug ) {
			clean_post_cache( $this->ids[ $slug ] );
		}

		$queries = get_num_queries();
		$this->cell( $deep );
		$this->cell( $this->ids['history'] );

		// One query for the counts and one for each level of ancestors.
		$this->assertSame( 3, get_num_queries() - $queries );
		$this->assertStringContainsString( '>Leadership</a>', $this->cell( $deep ) );
	}
}
