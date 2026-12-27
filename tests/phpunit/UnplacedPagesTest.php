<?php
/**
 * Tests for live pages that the Tree doesn't show, because their parent is missing
 * or in the Trash.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Admin\Contract;
use KilnHierarchyGuard\Admin\List_Table;
use KilnHierarchyGuard\Admin\Tree_View;
use KilnHierarchyGuard\Admin\Unplaced_Pages;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Settings;
use WP_Query;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Admin\Unplaced_Pages
 */
final class UnplacedPagesTest extends WP_UnitTestCase {

	use Trash_Fixtures;

	/**
	 * Page IDs, keyed by slug.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	private Tree_View $tree;

	private Unplaced_Pages $unplaced;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/template.php';
		require_once ABSPATH . 'wp-admin/includes/post.php';
		delete_option( Settings::OPTION );
		Post_Types::reset();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->ids      = $this->make_tree();
		$this->tree     = new Tree_View();
		$this->unplaced = new Unplaced_Pages( $this->tree );
		set_current_screen( 'edit-page' );
		$GLOBALS['pagenow'] = 'edit.php';
		$this->open( Tree_View::VIEW );
	}

	public function tear_down(): void {
		$_GET = [];
		unset( $GLOBALS['pagenow'] );
		$GLOBALS['wp_query']     = new WP_Query();
		$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Selects a view of the list.
	 *
	 * @param string $view Value of the view's query variable.
	 */
	private function open( string $view ): void {
		$_GET = [
			'post_type'          => 'page',
			Tree_View::QUERY_VAR => $view,
		];
	}

	/**
	 * Returns the query vars of the list after the plugin's request filters.
	 *
	 * @return array<string,mixed>
	 */
	private function vars(): array {
		return $this->unplaced->filter_request( $this->tree->filter_request( Harness::list_vars() ) );
	}

	/**
	 * Runs the list's query and returns the line above the list, as text.
	 *
	 * @return string
	 */
	private function line(): string {
		// Core sets it for a user who can't edit the pages of others and has own pages.
		unset( $_GET['author'] );
		Harness::list_totals( 1 );
		$this->vars();
		ob_start();
		$this->unplaced->render();
		return trim( wp_strip_all_tags( (string) ob_get_clean() ) );
	}

	/**
	 * Deletes a page from the database without hooks, so that its subpages keep it as
	 * their parent.
	 *
	 * @param int $post_id Page ID.
	 */
	private function lose( int $post_id ): void {
		global $wpdb;
		$wpdb->delete( $wpdb->posts, [ 'ID' => $post_id ] );
		clean_post_cache( $post_id );
	}

	public function test_a_complete_tree_has_no_line(): void {
		$this->assertSame( '', $this->line() );
	}

	public function test_the_line_counts_live_pages_whose_parent_is_missing_or_in_the_trash(): void {
		$this->trash_raw( $this->ids['team'] );
		$this->assertSame( '1 page has a parent that is missing or in the Trash, so the Tree doesn’t show it. View this page', $this->line() );

		$this->lose( $this->ids['about'] );
		$this->assertSame( '2 pages have a parent that is missing or in the Trash, so the Tree doesn’t show them. View these pages', $this->line() );
	}

	public function test_the_line_leaves_out_pages_that_the_list_hides_from_the_user(): void {
		$this->page( 'secret', $this->ids['team'], 'private' );
		$this->trash_raw( $this->ids['team'] );
		$this->assertStringStartsWith( '2 pages', $this->line() );

		$user = self::factory()->user->create_and_get( [ 'role' => 'editor' ] );
		$user->add_cap( 'read_private_pages', false );
		wp_set_current_user( $user->ID );
		$this->assertStringStartsWith( '1 page ', $this->line() );
	}

	public function test_the_line_counts_only_the_own_pages_of_a_user_who_cannot_edit_others(): void {
		$author = self::factory()->user->create( [ 'role' => 'author' ] );
		foreach ( [ 'edit_pages', 'edit_published_pages' ] as $cap ) {
			get_userdata( $author )->add_cap( $cap );
		}
		$own = $this->page( 'own', $this->ids['team'], 'draft' );
		wp_update_post(
			[
				'ID'          => $own,
				'post_author' => $author,
			]
		);
		$this->page( 'other', $this->ids['team'], 'draft' );
		$this->trash_raw( $this->ids['team'] );
		$this->assertStringStartsWith( '3 pages', $this->line() );

		wp_set_current_user( $author );
		$this->assertStringStartsWith( '1 page ', $this->line() );
	}

	public function test_the_line_counts_all_pages_for_a_user_without_own_pages(): void {
		$this->trash_raw( $this->ids['team'] );
		$this->lose( $this->ids['about'] );
		$author = self::factory()->user->create_and_get( [ 'role' => 'author' ] );
		$author->add_cap( 'edit_pages' );
		wp_set_current_user( $author->ID );
		$this->open( Unplaced_Pages::VIEW );
		$this->assertSame( 2, Harness::list_totals( 1 )['items'], 'Precondition.' );

		$this->open( Tree_View::VIEW );
		$this->assertStringStartsWith( '2 pages', $this->line() );
	}

	public function test_a_page_with_a_parent_of_another_type_counts(): void {
		global $wpdb;
		$wpdb->update( $wpdb->posts, [ 'post_parent' => self::factory()->post->create() ], [ 'ID' => $this->ids['team'] ] );
		clean_post_cache( $this->ids['team'] );

		$this->assertStringStartsWith( '1 page ', $this->line() );
	}

	public function test_these_pages_are_read_once_until_a_page_changes(): void {
		$this->trash_raw( $this->ids['team'] );
		$reads = 0;
		add_filter(
			'query',
			static function ( $query ) use ( &$reads ) {
				$reads += (int) str_contains( $query, 'SELECT DISTINCT post_parent AS ID' );
				return $query;
			}
		);

		$this->line();
		$this->line();
		$this->assertSame( 1, $reads );
		$this->trash_raw( $this->ids['about'] );
		$this->assertStringStartsWith( '2 pages', $this->line() );
		$this->assertSame( 2, $reads );
	}

	public function test_only_the_tree_shows_the_line(): void {
		$this->trash_raw( $this->ids['team'] );
		foreach ( [ [], [ Tree_View::QUERY_VAR => Unplaced_Pages::VIEW ], [ Tree_View::QUERY_VAR => Tree_View::VIEW ] + [ 's' => 'team' ] ] as $view ) {
			$_GET = [ 'post_type' => 'page' ] + $view;
			$this->assertSame( '', $this->line() );
		}
	}

	public function test_the_linked_list_shows_these_pages(): void {
		$this->trash_raw( $this->ids['team'] );
		$this->lose( $this->ids['about'] );
		$this->open( Unplaced_Pages::VIEW );
		$vars = $this->vars();

		$this->assertSame( Tree_View::MODE_NONE, $this->tree->mode() );
		$this->assertEqualsCanonicalizing( [ $this->ids['leadership'], $this->ids['history'] ], $vars['post__in'] );
		$this->assertSame( 20, $vars['posts_per_page'] );
		$this->assertArrayNotHasKey( 'fields', $vars );
	}

	public function test_the_linked_list_is_empty_when_the_tree_is_complete(): void {
		$this->open( Unplaced_Pages::VIEW );
		$this->assertSame( [ 0 ], $this->vars()['post__in'] );
	}

	public function test_the_linked_list_keeps_its_view_when_filtering(): void {
		$this->open( Unplaced_Pages::VIEW );
		$this->vars();
		ob_start();
		$this->unplaced->controls( 'page' );

		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '<input type="hidden" name="' . Tree_View::QUERY_VAR . '" value="' . Unplaced_Pages::VIEW . '">', $html );
	}

	public function test_the_linked_list_says_what_it_shows(): void {
		$_SERVER['REQUEST_URI'] = '/wp-admin/edit.php?post_type=page&' . Tree_View::QUERY_VAR . '=' . Unplaced_Pages::VIEW . '&paged=2';
		$this->open( Unplaced_Pages::VIEW );
		$this->vars();
		ob_start();
		$this->unplaced->controls( 'page' );

		$this->assertStringContainsString( '<span class="' . Contract::CLASS_UNDER . '">Pages whose parent is missing or in the Trash<span aria-hidden="true"> · </span><a href="/wp-admin/edit.php?post_type=page">All Pages</a></span>', (string) ob_get_clean() );
	}

	public function test_the_linked_list_has_its_own_totals_after_the_last_page(): void {
		$this->trash_raw( $this->ids['team'] );
		$this->open( Unplaced_Pages::VIEW );
		$vars = $this->vars();
		add_filter( 'the_posts', [ $this->unplaced, 'correct_totals' ], 10, 2 );
		$query                   = new WP_Query();
		$GLOBALS['wp_the_query'] = $query;
		$query->query( [ 'paged' => 2 ] + $vars );

		$this->assertSame( [], $query->posts );
		$this->assertSame( 1, $query->found_posts );
		$this->assertSame( 1, $query->max_num_pages );
	}

	public function test_a_later_page_of_the_empty_list_has_the_totals_of_the_first(): void {
		$this->open( Unplaced_Pages::VIEW );

		$first = Harness::list_totals( 1 );

		$this->assertSame( 0, $first['items'], 'Precondition.' );
		$this->assertSame( $first, Harness::list_totals( 2 ) );
	}

	public function test_a_cell_says_that_the_parent_is_missing(): void {
		$this->lose( $this->ids['about'] );
		$table = new List_Table();
		$text  = static function ( int $id ) use ( $table ): string {
			ob_start();
			$table->render_column( List_Table::COLUMN, $id );
			return trim( wp_strip_all_tags( (string) ob_get_clean() ) );
		};

		$this->assertSame( 'Parent page missing', $text( $this->ids['history'] ) );
		$this->assertSame( 'Parent page missing · 1 subpage', $text( $this->ids['team'] ) );

		$_GET['s'] = 'leadership';
		$this->vars();
		$table = new List_Table( $this->tree );
		ob_start();
		$table->render_column( List_Table::COLUMN, $this->ids['leadership'] );
		$this->assertSame( 'Parent pages: Parent page missing › Team', trim( wp_strip_all_tags( (string) ob_get_clean() ) ) );
	}
}
