<?php
/**
 * Tests for the former paths of moved subpages.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Batch\Processor;
use KilnHierarchyGuard\Batch\Queue;
use KilnHierarchyGuard\Former_Paths;
use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Meta_Guard;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Redirects\All_Pairs;
use KilnHierarchyGuard\Root_List;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Trash\Change_Log;
use KilnHierarchyGuard\Trash\Markers;
use KilnHierarchyGuard\Trash\Mover;
use KilnHierarchyGuard\Trash\Operations;
use WP_UnitTestCase;

/**
 * Checks which paths are kept on the subpages of trashed and deleted pages, and
 * which lines the CSV file gets from them.
 *
 * @covers \KilnHierarchyGuard\Former_Paths
 * @covers \KilnHierarchyGuard\Redirects\All_Pairs
 */
final class FormerPathsTest extends WP_UnitTestCase {

	use Error_Reports;
	use Trash_Fixtures;

	/**
	 * Page IDs, keyed by slug.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	public function set_up(): void {
		parent::set_up();
		update_option( Settings::OPTION, [ 'mode' => Settings::MODE_REDIRECT ] );
		delete_option( Root_List::OPTION );
		Post_Types::reset();
		Harness::new_request();
		$this->set_permalink_structure( '/%postname%/' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
		$this->ids = $this->make_tree();
		// Never below a trashed page.
		$this->page( 'other', $this->ids['company'] );
		$this->page( 'top' );
	}

	public function tear_down(): void {
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	/**
	 * Runs one step of a history in a new request.
	 *
	 * @param callable $step The step.
	 */
	private function step( callable $step ): void {
		Harness::new_request();
		Harness::fresh_budget( Harness::handler() );
		$step();
		Harness::new_request();
	}

	private function trash( string $slug ): void {
		$this->step( fn() => wp_trash_post( $this->ids[ $slug ] ) );
	}

	private function restore( string $slug ): void {
		$this->step( fn() => wp_untrash_post( $this->ids[ $slug ] ) );
	}

	/**
	 * Saves a page with new values.
	 *
	 * @param string              $slug   Key in $ids.
	 * @param array<string,mixed> $values Post fields.
	 */
	private function save( string $slug, array $values ): void {
		$this->step( fn() => wp_update_post( [ 'ID' => $this->ids[ $slug ] ] + $values ) );
	}

	/**
	 * Returns the old and new URLs in the file, sorted.
	 *
	 * @return array<string,string> New URLs by old URL.
	 */
	private function file(): array {
		$out = [];
		foreach ( ( new All_Pairs() )->batches() as $pairs ) {
			$out += array_column( $pairs, 'new', 'old' );
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Returns the former paths kept on a page.
	 *
	 * @param string $slug Key in $ids.
	 * @return string[]
	 */
	private function kept( string $slug ): array {
		return $this->values( $this->ids[ $slug ], Former_Paths::PREFIX );
	}

	/**
	 * Returns the values of a page's meta keys with a prefix.
	 *
	 * @param int    $id     Page ID.
	 * @param string $prefix Prefix.
	 * @return string[] Sorted.
	 */
	private function values( int $id, string $prefix ): array {
		$out = [];
		foreach ( (array) get_post_meta( $id ) as $key => $values ) {
			if ( str_starts_with( (string) $key, $prefix ) ) {
				$out = array_merge( $out, $values );
			}
		}
		sort( $out );
		return $out;
	}

	public function test_a_subpage_trashed_in_the_same_bulk_action_keeps_its_former_paths(): void {
		$this->save( 'about', [ 'post_name' => 'firm' ] );
		$this->step(
			function (): void {
				$ids = [ $this->ids['about'], $this->ids['team'] ];
				$this->start_core_bulk( 'trash', $ids );
				array_map( 'wp_trash_post', $ids );
				$this->end_core_bulk();
			}
		);

		$this->assertSame( $this->ids['about'], wp_get_post_parent_id( $this->ids['team'] ), 'Precondition: it is not moved.' );
		$this->assertSame( [ 'company/about/team', 'company/firm/team' ], $this->kept( 'team' ) );
	}

	public function test_a_trashed_page_adds_only_the_urls_that_its_subpages_had(): void {
		$this->trash( 'about' );

		$this->assertSame( [ 'company/about/team' ], $this->kept( 'team' ) );
		$this->assertSame( [ 'company/about/history' ], $this->kept( 'history' ) );
		$this->assertSame( [], $this->kept( 'leadership' ), 'Only the subpages that move have one.' );
		$this->assertSame(
			[
				'/company/about/history/'         => '/company/history/',
				'/company/about/team/'            => '/company/team/',
				'/company/about/team/leadership/' => '/company/team/leadership/',
			],
			$this->file()
		);
	}

	public function test_a_trashed_top_level_page_adds_only_the_urls_that_its_subpages_had(): void {
		$this->trash( 'company' );

		$this->assertSame(
			[
				'/company/about/'                 => '/about/',
				'/company/about/history/'         => '/about/history/',
				'/company/about/team/'            => '/about/team/',
				'/company/about/team/leadership/' => '/about/team/leadership/',
				'/company/other/'                 => '/other/',
			],
			$this->file()
		);
	}

	public function test_the_earlier_paths_of_the_trashed_page_count_too(): void {
		$this->save( 'about', [ 'post_name' => 'info' ] );
		$this->save( 'company', [ 'post_name' => 'firm' ] );
		$this->trash( 'about' );

		$this->assertSame( [ 'company/about/team', 'firm/info/team' ], $this->kept( 'team' ) );
		$file = $this->file();
		foreach ( [ '/company/about/team/', '/company/info/team/', '/firm/info/team/' ] as $old ) {
			$this->assertSame( '/firm/team/', $file[ $old ] ?? '', $old );
			$this->assertSame( '/firm/team/leadership/', $file[ $old . 'leadership/' ] ?? '', $old );
		}
		$this->assertSame( [], preg_grep( '#(about|info)/other#', array_keys( $file ) ) );
	}

	public function test_two_nested_pages_trashed_one_after_the_other(): void {
		$this->trash( 'about' );
		$this->trash( 'team' );

		$this->assertSame( [ 'company/about/team/leadership', 'company/team/leadership' ], $this->kept( 'leadership' ) );
		$this->assertSame(
			[
				'/company/about/history/'         => '/company/history/',
				'/company/about/team/leadership/' => '/company/leadership/',
				'/company/team/leadership/'       => '/company/leadership/',
			],
			$this->file()
		);
	}

	public function test_the_page_above_is_trashed_afterwards(): void {
		$this->trash( 'about' );
		$this->trash( 'company' );

		$this->assertSame( [ 'company/about/team', 'company/team' ], $this->kept( 'team' ) );
		$file = $this->file();
		$this->assertSame( '/team/leadership/', $file['/company/about/team/leadership/'] ?? '' );
		$this->assertSame( '/team/leadership/', $file['/company/team/leadership/'] ?? '' );
		$this->assertArrayNotHasKey( '/company/about/other/', $file );
		$this->assertArrayNotHasKey( '/company/top/', $file );
	}

	public function test_a_restore_leaves_no_line(): void {
		$this->trash( 'about' );
		$this->restore( 'about' );
		$this->assertSame( [], $this->file() );

		$this->trash( 'about' );
		$this->assertSame( [ 'company/about/team' ], $this->kept( 'team' ), 'The same path is kept once.' );
		$this->assertCount( 3, $this->file() );
	}

	public function test_a_restore_after_a_rename_lists_the_urls_from_before(): void {
		$this->save( 'about', [ 'post_name' => 'info' ] );
		$this->trash( 'about' );
		$this->restore( 'about' );

		$this->assertSame(
			[
				'/company/about/'                 => '/company/info/',
				'/company/about/history/'         => '/company/info/history/',
				'/company/about/team/'            => '/company/info/team/',
				'/company/about/team/leadership/' => '/company/info/team/leadership/',
			],
			$this->file()
		);
	}

	public function test_a_partial_restore_keeps_the_lines_of_the_subpage_that_stays(): void {
		$this->trash( 'about' );
		$this->save( 'team', [ 'post_parent' => 0 ] );
		$this->restore( 'about' );

		$file = $this->file();
		$this->assertSame( '/team/', $file['/company/about/team/'] ?? '' );
		$this->assertSame( '/team/leadership/', $file['/company/about/team/leadership/'] ?? '' );
		$this->assertSame( '/team/leadership/', $file['/company/team/leadership/'] ?? '' );
		$this->assertArrayNotHasKey( '/company/about/history/', $file );
		$this->assertArrayNotHasKey( '/company/about/', $file );
	}

	public function test_a_moved_subpage_is_renamed_and_moved_again(): void {
		$this->trash( 'about' );
		$this->save( 'team', [ 'post_name' => 'crew' ] );
		$this->save(
			'team',
			[
				'post_name'   => 'staff',
				'post_parent' => 0,
			]
		);

		$file = $this->file();
		foreach ( [ '/company/about/team/', '/company/team/', '/company/crew/' ] as $old ) {
			$this->assertSame( '/staff/', $file[ $old ] ?? '', $old );
			$this->assertSame( '/staff/leadership/', $file[ $old . 'leadership/' ] ?? '', $old );
		}
		$this->assertCount( 7, $file );
	}

	public function test_a_subpage_leaves_the_moved_page(): void {
		$this->trash( 'about' );
		$this->save( 'leadership', [ 'post_parent' => 0 ] );
		$this->save( 'team', [ 'post_parent' => 0 ] );

		$file = $this->file();
		$this->assertSame( '/leadership/', $file['/company/about/team/leadership/'] ?? '' );
		$this->assertSame( '/leadership/', $file['/company/team/leadership/'] ?? '' );
	}

	public function test_a_subpage_leaves_the_moved_page_before_that_is_trashed_too(): void {
		$this->trash( 'about' );
		$this->save( 'leadership', [ 'post_parent' => 0 ] );
		$this->trash( 'team' );

		$file = $this->file();
		$this->assertSame( '/leadership/', $file['/company/about/team/leadership/'] ?? '' );
		$this->assertSame( '/leadership/', $file['/company/team/leadership/'] ?? '' );
	}

	public function test_deleted_subpages_and_a_deleted_page_add_no_other_lines(): void {
		$this->trash( 'about' );
		foreach ( [ 'about', 'leadership', 'team', 'history' ] as $slug ) {
			$this->step( fn() => wp_delete_post( $this->ids[ $slug ], true ) );
		}
		$this->assertSame( [ '/company/about/' => '/company/' ], $this->file() );

		$this->trash( 'company' );
		$this->step( fn() => wp_delete_post( $this->ids['company'], true ) );
		$this->assertSame( [ '/company/other/' => '/other/' ], $this->file() );
	}

	public function test_the_paths_stay_after_the_trashed_page_is_deleted(): void {
		$this->trash( 'company' );
		$before = $this->file();
		$this->step( fn() => wp_delete_post( $this->ids['company'], true ) );

		$this->assertSame( [ 'company/about' ], $this->kept( 'about' ) );
		$this->assertSame( $before, $this->file() );
	}

	public function test_a_page_deleted_without_the_trash(): void {
		$this->save( 'about', [ 'post_name' => 'info' ] );
		$this->step( fn() => wp_delete_post( $this->ids['about'], true ) );

		$this->assertSame( [ 'company/about/team', 'company/info/team' ], $this->kept( 'team' ) );
		$file = $this->file();
		$this->assertCount( 8, $file );
		$this->assertSame( '/company/team/leadership/', $file['/company/about/team/leadership/'] );
		$this->assertArrayNotHasKey( '/company/about/other/', $file );
	}

	public function test_nothing_is_kept_when_only_warning_or_with_plain_permalinks(): void {
		update_option( Settings::OPTION, [ 'mode' => Settings::MODE_WARN ] );
		$this->trash( 'about' );
		$this->assertSame( [], $this->kept( 'team' ) );
		$this->step( fn() => wp_delete_post( $this->ids['company'], true ) );
		$this->assertSame( [], $this->kept( 'about' ) );

		update_option( Settings::OPTION, [ 'mode' => Settings::MODE_REDIRECT ] );
		$this->set_permalink_structure( '' );
		$section = $this->page( 'section' );
		$page    = $this->page( 'page', $section );
		$this->step( fn() => wp_trash_post( $section ) );
		$this->assertSame( 0, (int) get_post( $page )->post_parent );
		$this->assertSame( [], $this->values( $page, Former_Paths::PREFIX ) );
	}

	public function test_the_paths_change_nothing_else(): void {
		$this->trash( 'about' );
		$keys   = [ Former_Paths::key( Former_Paths::PREFIX, 'page', 'company/about/team' ), Former_Paths::key( Former_Paths::BELOW, 'page', 'company/about' ) ];
		$marker = new Markers();
		$this->assertTrue( metadata_exists( 'post', $this->ids['team'], $keys[0] ) );
		$this->assertTrue( metadata_exists( 'post', $this->ids['company'], $keys[1] ) );
		foreach ( $keys as $key ) {
			$this->assertTrue( $marker->skip_on_export( false, $key ), $key );
			$this->assertFalse( Meta_Guard::allowed( $key, true, true ), $key );
			$this->assertFalse( add_post_meta( $this->ids['history'], $key, 'x' ), 'Another plugin copies the meta.' );
		}
		$this->assertSame( [], ( new Ledger() )->paths_for( $this->ids['team'] ) );
	}

	/**
	 * Failing queries: the reads and the writes of the former paths.
	 *
	 * @return array<string,array{string}>
	 */
	public function failing_queries(): array {
		return [
			'paths of the subpages'  => [ '/INSERT INTO .*_former_/s' ],
			'mark on the page above' => [ '/INSERT INTO .*_below_/s' ],
			'every write'            => [ '/INSERT INTO .*_(?:former|below)_/s' ],
			'read'                   => [ '/^SELECT pm\.post_id, pm\.meta_key.*JOIN .*ORDER BY pm\.meta_id DESC/s' ],
		];
	}

	/**
	 * Runs a step while the queries that match a pattern fail.
	 *
	 * @param string   $pattern Pattern.
	 * @param callable $step    The step.
	 * @return int Number of failed queries.
	 */
	private function step_with_failures( string $pattern, callable $step ): int {
		$failed = 0;
		$fails  = static function ( string $query ) use ( $pattern, &$failed ): bool {
			$matches = 1 === preg_match( $pattern, $query );
			$failed += (int) $matches;
			return $matches;
		};
		$this->reports( fn() => Harness::while_failing( $fails, fn() => $this->step( $step ) ) );
		return $failed;
	}

	/**
	 * Returns the parent and the recorded paths of all pages, and the root list.
	 *
	 * @return array<string,mixed>
	 */
	private function moves_and_records(): array {
		$out = [ 'root list' => Root_List::paths( 'page' ) ];
		foreach ( $this->ids as $slug => $id ) {
			wp_cache_delete( $id, 'post_meta' );
			clean_post_cache( $id );
			$out[ $slug ] = [ get_post( $id )->post_parent ?? null, ( new Ledger() )->paths_for( $id ) ];
		}
		return $out;
	}

	/**
	 * @dataProvider failing_queries
	 *
	 * @param string $pattern Pattern of the failing queries.
	 */
	public function test_a_failure_changes_no_move_and_no_record_of_a_trash_and_a_restore( string $pattern ): void {
		$this->save( 'about', [ 'post_name' => 'info' ] );
		$about = $this->ids['about'];

		$this->assertGreaterThan( 0, $this->step_with_failures( $pattern, static fn() => wp_trash_post( $about ) ), 'Precondition: a query failed.' );
		$this->assertSame( [], ( new Queue() )->roots(), 'Nothing is left for the background.' );
		$with = $this->moves_and_records();
		$this->assertSame( [ $this->ids['company'], [] ], $with['team'] );
		$this->assertSameSets( [ 'company/about', 'company/info' ], $with['company'][1] );

		$this->step_with_failures( $pattern, static fn() => wp_untrash_post( $about ) );
		$after = $this->moves_and_records();
		$this->assertSame( $about, $after['team'][0] );
		$this->assertSame( [], $after['company'][1] );

		$this->trash( 'about' );
		$this->assertSame( $with, $this->moves_and_records(), 'The same without a failure.' );
		$this->assertContains( 'company/about/team', $this->kept( 'team' ), 'The next trash keeps the paths.' );
	}

	/**
	 * @dataProvider failing_queries
	 *
	 * @param string $pattern Pattern of the failing queries.
	 */
	public function test_a_failure_changes_no_record_of_a_permanent_delete( string $pattern ): void {
		$this->save( 'about', [ 'post_name' => 'info' ] );
		$about = $this->ids['about'];

		$this->assertGreaterThan( 0, $this->step_with_failures( $pattern, static fn() => wp_delete_post( $about, true ) ), 'Precondition: a query failed.' );
		$after = $this->moves_and_records();
		$this->assertNull( get_post( $about ) );
		$this->assertSame( [ $this->ids['company'], [] ], $after['team'] );
		$this->assertSameSets( [ 'company/about', 'company/info' ], $after['company'][1] );
	}

	public function test_a_failed_read_keeps_the_path_that_the_page_has_now(): void {
		$about = $this->ids['about'];

		$this->assertGreaterThan( 0, $this->step_with_failures( $this->failing_queries()['read'][0], static fn() => wp_trash_post( $about ) ), 'Precondition: a query failed.' );
		$this->assertSame( [ 'company/about/team' ], $this->kept( 'team' ) );
	}

	public function test_a_job_that_runs_again_keeps_the_paths_of_the_other_subpages(): void {
		add_filter( 'kiln_hierarchy_guard_batch_threshold', static fn(): int => 1 );
		$about = $this->ids['about'];
		$this->step_with_failures( '/INSERT INTO .*_former_/s', static fn() => wp_trash_post( $about ) );
		$this->assertSame( [ $about ], ( new Queue() )->roots(), 'Precondition: one subpage is left.' );

		( new Processor( new Queue(), new Operations( new Ledger(), new Mover() ), new Change_Log() ) )->run( $about );
		$this->assertSame( [], ( new Queue() )->roots() );
		wp_cache_flush();
		$kept = [ $this->kept( 'team' ), $this->kept( 'history' ) ];
		sort( $kept );
		$this->assertSame( [ [], [ 'company/about/history' ] ], $kept );
	}

	public function test_a_record_that_a_filter_refuses_leaves_no_mark(): void {
		add_filter( 'kiln_hierarchy_guard_should_record', '__return_false' );
		$this->trash( 'about' );
		$this->assertSame( [], $this->values( $this->ids['company'], Meta_Guard::PREFIX ) );
	}

	public function test_a_page_that_takes_the_path_of_a_restored_page_lists_its_subpages(): void {
		$this->trash( 'about' );
		$this->restore( 'about' );
		$this->assertSame( [], $this->values( $this->ids['company'], Former_Paths::BELOW ), 'The restore removes the mark.' );

		$this->save( 'about', [ 'post_parent' => 0 ] );
		$shell = $this->page( 'company', 0 );
		$this->save(
			'company',
			[
				'post_name'   => 'about',
				'post_parent' => $shell,
			]
		);
		$at = get_page_uri( $this->ids['company'] );
		$this->save( 'company', [ 'post_name' => 'later' ] );
		$file = $this->file();
		$this->assertArrayHasKey( "/{$at}/", $file );
		$this->assertArrayHasKey( "/{$at}/other/", $file );
	}

	public function test_only_the_ten_newest_paths_of_the_trashed_page_are_kept(): void {
		for ( $i = 1; $i <= 12; $i++ ) {
			$this->save( 'about', [ 'post_name' => "about-{$i}" ] );
		}
		$this->trash( 'about' );

		$kept = $this->kept( 'team' );
		$this->assertCount( 10, $kept );
		$this->assertContains( 'company/about-12/team', $kept );
		$this->assertContains( 'company/about-3/team', $kept );
		$this->assertNotContains( 'company/about-2/team', $kept );
		$this->assertCount( 13, ( new Ledger() )->paths_for( $this->ids['company'] ), 'All of them are recorded.' );
	}

	public function test_the_number_of_queries_does_not_depend_on_the_number_of_paths(): void {
		$counts = [];
		foreach ( [ 1, 9 ] as $paths ) {
			$section = $this->page( 'section-0' );
			for ( $i = 0; $i < 5; $i++ ) {
				$this->page( "{$paths}-{$i}", $section );
			}
			for ( $i = 1; $i <= $paths; $i++ ) {
				$this->step(
					fn() => wp_update_post(
						[
							'ID'        => $section,
							'post_name' => "section-{$i}",
						]
					)
				);
			}
			$writes = 0;
			$count  = static function ( string $query ) use ( &$writes ): string {
				$writes += (int) ( str_contains( $query, '_former_' ) && str_starts_with( $query, 'INSERT' ) );
				return $query;
			};
			add_filter( 'query', $count );
			$this->step( fn() => wp_trash_post( $section ) );
			remove_filter( 'query', $count );
			$counts[] = $writes;
		}
		$this->assertSame( [ 5, 5 ], $counts, 'One for each subpage.' );
	}

	public function test_a_permanent_delete_keeps_the_paths_of_many_subpages_in_few_queries(): void {
		$section = $this->page( 'section' );
		for ( $i = 0; $i < 60; $i++ ) {
			$this->page( "many-{$i}", $section );
		}
		$queries = 0;
		$count   = static function ( string $query ) use ( &$queries ): string {
			$queries += (int) str_contains( $query, '_former_' );
			return $query;
		};
		add_filter( 'query', $count );
		$this->step( fn() => wp_delete_post( $section, true ) );
		remove_filter( 'query', $count );
		$this->assertSame( 1, $queries );
		$this->assertCount( 60, $this->file() );
	}

	public function test_a_site_of_a_network_keeps_its_own_paths(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs a network.' );
		}
		// Subpages move only when the user may edit them on that site.
		grant_super_admin( get_current_user_id() );
		$this->trash( 'about' );
		switch_to_blog( self::factory()->blog->create() );
		$this->set_permalink_structure( '/%postname%/' );
		$section = $this->page( 'section' );
		$page    = $this->page( 'page', $section );
		$this->step( fn() => wp_trash_post( $section ) );
		$there = $this->file();
		$kept  = $this->values( $page, Former_Paths::PREFIX );
		restore_current_blog();
		$this->set_permalink_structure( '/%postname%/' );

		$this->assertSame( [ 'section/page' ], $kept );
		$this->assertSame( [ '/section/page/' => '/page/' ], $there );
		$this->assertCount( 3, $this->file() );
	}
}
