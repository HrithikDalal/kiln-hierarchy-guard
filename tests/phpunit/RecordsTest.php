<?php
/**
 * Tests for the recorded redirects.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Meta_Guard;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Recent_Records;
use KilnHierarchyGuard\Redirects\Overrides;
use KilnHierarchyGuard\Redirects\Records;
use KilnHierarchyGuard\Redirects\Resolver;
use KilnHierarchyGuard\Redirects\Server;
use KilnHierarchyGuard\Root_List;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Trash\Markers;
use WP_Error;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Redirects\Records
 */
final class RecordsTest extends WP_UnitTestCase {

	use Trash_Fixtures;

	private Ledger $ledger;

	private Records $records;

	/**
	 * Page IDs, keyed by slug.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings::OPTION );
		delete_option( Root_List::OPTION );
		delete_option( Root_List::TARGETS );
		delete_option( Recent_Records::OPTION );
		Post_Types::reset();
		$this->set_permalink_structure( '/%postname%/' );
		// Keep the subpages in place when a page is trashed.
		add_filter( 'kiln_hierarchy_guard_trash_policy', static fn(): string => Settings::POLICY_KEEP );
		$this->ledger  = new Ledger();
		$this->records = new Records( $this->ledger );
		$this->ids     = $this->make_tree();
	}

	public function tear_down(): void {
		unregister_post_type( 'hg_docs' );
		Post_Types::reset();
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	/**
	 * Returns the old URLs, keyed by record ID.
	 *
	 * @param array<string,mixed> $page Page of records.
	 * @return array<string,string> Old URL by record ID.
	 */
	private static function olds( array $page ): array {
		return array_column( $page['rows'], 'old', 'id' );
	}

	/**
	 * Registers a hierarchical post type with a rewrite prefix.
	 */
	private function register_docs(): void {
		register_post_type(
			'hg_docs',
			[
				'public'       => true,
				'hierarchical' => true,
				'rewrite'      => [ 'slug' => 'docs' ],
			]
		);
		Post_Types::reset();
	}

	/**
	 * Returns the statuses on the first page, keyed by old URL. The post ID is part
	 * of the key when two records have the same old URL.
	 *
	 * @return array<string,string>
	 */
	private function statuses_by_old(): array {
		$rows = $this->records->page( '', '', 1 )['rows'];
		$all  = $this->records->statuses( $rows );
		$olds = array_count_values( array_column( $rows, 'old' ) );
		$out  = [];
		foreach ( $rows as $row ) {
			$key         = $olds[ $row['old'] ] > 1 ? $row['old'] . ' ' . $row['holder'] : $row['old'];
			$out[ $key ] = $all[ $row['id'] ] ?? '';
		}
		return $out;
	}

	/**
	 * Returns the redirect for a URL.
	 *
	 * @param string $old URL relative to the home URL, such as /about/.
	 * @return array{url:string,status:int}|null
	 */
	private function served_at( string $old ): ?array {
		// Percent-encode the path, like a browser.
		$this->go_to( home_url( implode( '/', array_map( 'rawurlencode', explode( '/', $old ) ) ) ) );
		return ( new Server( new Resolver( $this->ledger ) ) )->target_for_current_request();
	}


	public function test_each_entry_and_each_root_entry_is_one_row_and_nothing_else_is(): void {
		$this->ledger->record( $this->ids['about'], 'old-about' );
		$this->ledger->record( $this->ids['about'], 'company/info' );
		$this->ledger->record( $this->ids['team'], 'crew' );
		$this->ledger->record_root( 'page', 'archive' );
		$this->ledger->set_target( 'page', 'crew', $this->ids['team'], 'https://example.org/crew/', 302 );
		// Add other post meta of the plugin.
		Markers::add( $this->ids['team'], Markers::moved_key( $this->ids['about'] ), 'x' );
		Meta_Guard::writing( fn() => add_post_meta( $this->ids['team'], Markers::ALIASES, 'x' ) );

		$page = $this->records->page( '', '', 1 );

		$this->assertSame(
			[
				Records::id( 0, 'page', 'archive' ) => '/archive/',
				Records::id( $this->ids['about'], 'page', 'company/info' ) => '/company/info/',
				Records::id( $this->ids['team'], 'page', 'crew' ) => '/crew/',
				Records::id( $this->ids['about'], 'page', 'old-about' ) => '/old-about/',
			],
			self::olds( $page ),
			'Sorted by old URL, the root-list entry among them.'
		);
		$this->assertSame( 4, $page['total'] );
		$this->assertFalse( $page['capped'] );
		$this->assertSame(
			[
				'url'  => 'https://example.org/crew/',
				'code' => 302,
			],
			$page['rows'][2]['target']
		);
		$this->assertNull( $page['rows'][0]['target'], 'A root-list entry without an override.' );
		$this->assertSame( $this->ids['about'] . '.' . md5( 'page:old-about' ), Records::id( $this->ids['about'], 'page', 'old-about' ) );
	}

	public function test_an_entry_of_a_type_no_longer_supported_or_with_another_type_s_hash_is_not_a_row(): void {
		$this->ledger->record( $this->ids['about'], 'old-about' );
		// The hash in the key is for another post type.
		Meta_Guard::writing( fn() => add_post_meta( $this->ids['team'], Ledger::key( 'hg_docs', 'crew' ), 'crew' ) );

		$this->assertSame( [ Records::id( $this->ids['about'], 'page', 'old-about' ) ], array_keys( self::olds( $this->records->page( '', '', 1 ) ) ) );

		update_option( Settings::OPTION, [ 'post_types' => [] ] );
		Post_Types::reset();
		$this->assertSame( 0, $this->records->page( '', '', 1 )['total'] );
	}

	public function test_twenty_rows_a_page_in_old_url_order(): void {
		for ( $i = 1; $i <= 22; $i++ ) {
			$this->ledger->record( $this->ids['about'], sprintf( 'old-%02d', $i ) );
		}
		$this->ledger->record_root( 'page', 'old-105' );

		$first  = $this->records->page( '', '', 1 );
		$second = $this->records->page( '', '', 2 );

		$this->assertSame( 23, $first['total'] );
		$this->assertCount( Records::PER_PAGE, $first['rows'] );
		$this->assertSame( '/old-01/', $first['rows'][0]['old'] );
		$this->assertSame( [ '/old-105/', '/old-11/' ], [ $first['rows'][10]['old'], $first['rows'][11]['old'] ], 'A root-list entry sorts with the others.' );
		$this->assertSame( [ '/old-20/', '/old-21/', '/old-22/' ], array_values( self::olds( $second ) ) );
	}

	public function test_search_matches_the_old_url(): void {
		$this->ledger->record( $this->ids['about'], 'company/about-us' );
		$this->ledger->record( $this->ids['team'], 'people/crew' );
		$this->ledger->record_root( 'page', 'about-archive' );

		$this->assertSame( [ '/about-archive/', '/company/about-us/' ], array_values( self::olds( $this->records->page( '', 'ABOUT', 1 ) ) ) );
		$this->assertSame( [ '/people/crew/' ], array_values( self::olds( $this->records->page( '', '/people/', 1 ) ) ) );
		$this->assertSame( 0, $this->records->page( '', 'nowhere', 1 )['total'] );
	}

	public function test_the_type_filter_lists_one_supported_type_with_its_rewrite_prefix(): void {
		$this->register_docs();
		$guide = self::factory()->post->create(
			[
				'post_type' => 'hg_docs',
				'post_name' => 'guide',
			]
		);
		$this->ledger->record( $guide, 'manual' );
		$this->ledger->record( $this->ids['about'], 'old-about' );

		$this->assertSame( [ '/docs/manual/', '/old-about/' ], array_values( self::olds( $this->records->page( '', '', 1 ) ) ) );
		$this->assertSame( [ '/docs/manual/' ], array_values( self::olds( $this->records->page( 'hg_docs', '', 1 ) ) ) );
		$this->assertSame( 0, $this->records->page( 'post', '', 1 )['total'], 'A type that is not supported lists nothing.' );
	}

	public function test_a_listing_reads_the_newest_entries_up_to_the_cap_and_finds_an_older_one_by_its_exact_old_url(): void {
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->ledger->record( $this->ids['about'], 'old-' . $i );
		}
		$this->ledger->record_root( 'page', 'archive' );
		$cap = static fn(): int => 3;
		add_filter( 'kiln_hierarchy_guard_count_cap', $cap );

		$page = $this->records->page( '', '', 1 );
		$this->assertSame( [ '/archive/', '/old-3/', '/old-4/', '/old-5/' ], array_values( self::olds( $page ) ), 'The newest three, and the root list.' );
		$this->assertTrue( $page['capped'] );
		$this->assertSame( [ '/old-1/' ], array_values( self::olds( $this->records->page( '', home_url( '/old-1/' ), 1 ) ) ), 'Searching its full URL finds an older entry.' );
		remove_filter( 'kiln_hierarchy_guard_count_cap', $cap );
	}

	public function test_a_type_s_filter_lists_that_type_s_newest_entries_whatever_the_other_types_hold(): void {
		$this->register_docs();
		$guide = self::factory()->post->create(
			[
				'post_type' => 'hg_docs',
				'post_name' => 'guide',
			]
		);
		$cap   = static fn(): int => 2;
		add_filter( 'kiln_hierarchy_guard_count_cap', $cap );
		foreach ( [ 'p-1', 'p-2', 'p-3' ] as $path ) {
			$this->ledger->record( $this->ids['about'], $path );
		}
		$this->ledger->record( $guide, 'manual' );
		$this->ledger->record( $this->ids['about'], 'p-4' );

		$all  = $this->records->page( '', '', 1 );
		$docs = $this->records->page( 'hg_docs', '', 1 );
		remove_filter( 'kiln_hierarchy_guard_count_cap', $cap );

		$this->assertSame( [ '/docs/manual/', '/p-4/' ], array_values( self::olds( $all ) ), 'The newest two of every type.' );
		$this->assertTrue( $all['capped'] );
		$this->assertSame( [ '/docs/manual/' ], array_values( self::olds( $docs ) ) );
		$this->assertFalse( $docs['capped'], 'Nothing of that type is older.' );
	}

	public function test_a_page_past_the_last_one_shows_the_last_one(): void {
		for ( $i = 1; $i <= 21; $i++ ) {
			$this->ledger->record( $this->ids['about'], sprintf( 'old-%02d', $i ) );
		}

		$past = $this->records->page( '', '', 5 );
		$this->assertSame( 2, $past['page'] );
		$this->assertSame( [ '/old-21/' ], array_values( self::olds( $past ) ) );

		$this->ledger->forget( $this->ids['about'], 'old-21' );
		$after = $this->records->page( '', '', 2 );
		$this->assertSame( 1, $after['page'], 'After the last row of page 2 is deleted.' );
		$this->assertCount( 20, $after['rows'] );
	}

	public function test_a_listing_costs_the_same_queries_for_a_page_of_entries_or_many(): void {
		$this->assertSame( $this->queries_to_list( Records::PER_PAGE ), $this->queries_to_list( 200 ), 'Statuses are read for the page shown only.' );
	}

	/**
	 * Returns the number of queries for a page of records and their statuses.
	 *
	 * @param int $entries Number of recorded entries.
	 * @return int
	 */
	private function queries_to_list( int $entries ): int {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( Ledger::KEY_PREFIX ) . '%' ) );
		delete_option( Recent_Records::OPTION );
		for ( $i = 1; $i <= $entries; $i++ ) {
			$this->ledger->record( $this->ids['about'], 'many-' . $i );
		}
		wp_cache_flush();
		get_option( Root_List::OPTION );
		get_option( Root_List::TARGETS );
		get_option( Settings::OPTION );
		Post_Types::supported();

		$queries = get_num_queries();
		$this->records->statuses( $this->records->page( '', '', 1 )['rows'] );
		return get_num_queries() - $queries;
	}

	public function test_find_takes_only_the_id_of_a_record_that_exists(): void {
		$this->ledger->record( $this->ids['about'], 'old-about' );
		$this->ledger->record_root( 'page', 'archive' );
		$this->ledger->set_target( 'page', 'archive', 0, '', 302 );

		$found = $this->records->find( Records::id( $this->ids['about'], 'page', 'old-about' ) );
		$this->assertSame( [ $this->ids['about'], 'page', 'old-about', '/old-about/', null ], [ $found['holder'], $found['post_type'], $found['path'], $found['old'], $found['target'] ] );
		$this->assertSame( 302, $this->records->find( Records::id( 0, 'page', 'archive' ) )['target']['code'] );

		$this->assertNull( $this->records->find( Records::id( $this->ids['team'], 'page', 'old-about' ) ), 'Another page holds no such record.' );
		$this->assertNull( $this->records->find( Records::id( 0, 'page', 'old-about' ) ), 'The root list holds no such path.' );
		$this->assertNull( $this->records->find( $this->ids['about'] . '.' . md5( 'hg_docs:old-about' ) ), 'The hash must be of the holder’s own type.' );
		$this->assertNull( $this->records->find( '999999.' . md5( 'page:old-about' ) ) );
		$this->assertNull( $this->records->find( 'about.old-about' ) );

		$this->ledger->record( $this->ids['team'], 'old-team' );
		$key = Ledger::key( 'page', 'old-team' );
		Meta_Guard::writing( fn() => update_post_meta( $this->ids['team'], $key, [ 'old-team' ] ) );
		$this->assertNull( $this->records->find( Records::id( $this->ids['team'], 'page', 'old-team' ) ), 'An entry that is not a path, as an import can bring one in, is no record.' );
		$this->assertNull( $this->records->find( $this->ids['about'] . '.' . md5( 'page:old-about' ) . ' ' ) );
	}

	public function test_find_takes_only_an_id_in_its_one_written_form(): void {
		$this->ledger->record( $this->ids['about'], 'old-about' );
		$this->ledger->record_root( 'page', 'archive' );
		$id   = Records::id( $this->ids['about'], 'page', 'old-about' );
		$root = Records::id( 0, 'page', 'archive' );
		$this->assertNotNull( $this->records->find( $id ), 'Precondition.' );
		$this->assertNotNull( $this->records->find( $root ), 'Precondition: the root list is holder 0.' );

		foreach ( [ $id . "\n", '0' . $id, '00.' . md5( 'page:archive' ), ' ' . $id ] as $other ) {
			$this->assertNull( $this->records->find( $other ), wp_json_encode( $other ) . ' names no record.' );
		}
	}

	public function test_search_ignores_case_in_any_script(): void {
		$this->ledger->record( $this->ids['about'], Paths::normalize( 'café/équipe' ) );
		$this->ledger->record( $this->ids['team'], Paths::normalize( 'Über' ) );

		$this->assertSame( [ '/café/équipe/' ], array_values( self::olds( $this->records->page( '', 'CAFÉ/ÉQUIPE', 1 ) ) ) );
		$this->assertSame( [ '/Über/' ], array_values( self::olds( $this->records->page( '', 'über', 1 ) ) ) );
	}

	public function test_under_plain_permalinks_a_type_s_old_url_keeps_its_rewrite_prefix_and_is_found_by_it(): void {
		$this->register_docs();
		$this->set_permalink_structure( '/%postname%/' );
		$guide = self::factory()->post->create(
			[
				'post_type' => 'hg_docs',
				'post_name' => 'guide',
			]
		);
		$this->ledger->record( $guide, 'old-guide' );
		$this->assertSame( [ '/docs/old-guide/' ], array_values( self::olds( $this->records->page( 'hg_docs', '', 1 ) ) ), 'Precondition: as under pretty permalinks.' );

		$this->set_permalink_structure( '' );

		$this->assertSame( [ '/docs/old-guide/' ], array_values( self::olds( $this->records->page( 'hg_docs', '', 1 ) ) ) );
		$cap = static fn(): int => 0;
		add_filter( 'kiln_hierarchy_guard_count_cap', $cap );
		$this->assertSame( [ '/docs/old-guide/' ], array_values( self::olds( $this->records->page( 'hg_docs', '/docs/old-guide/', 1 ) ) ), 'Past the cap, the exact search reads it the same way.' );
		remove_filter( 'kiln_hierarchy_guard_count_cap', $cap );
	}

	public function test_a_page_target_the_ledger_does_not_record_is_refused_and_the_record_stays(): void {
		$this->ledger->record( $this->ids['about'], 'old-about' );
		$record = $this->records->find( Records::id( $this->ids['about'], 'page', 'old-about' ) );
		$never  = static fn(): bool => false;
		add_filter( 'kiln_hierarchy_guard_should_record', $never );

		$result = $this->records->save( $record['id'], get_permalink( $this->ids['team'] ), 302 );
		remove_filter( 'kiln_hierarchy_guard_should_record', $never );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'kiln_hierarchy_guard_not_saved', $result->get_error_code() );
		$this->assertSame( 'The redirect could not be saved.', $result->get_error_message() );
		$this->assertSame( [ 'old-about' ], $this->ledger->paths_for( $this->ids['about'] ), 'The record stays on its holder.' );
		$this->assertSame( [], $this->ledger->paths_for( $this->ids['team'] ) );
	}

	public function test_a_refusal_says_whether_what_was_entered_is_at_fault(): void {
		$this->ledger->record( $this->ids['about'], 'old-about' );
		$record = $this->records->find( Records::id( $this->ids['about'], 'page', 'old-about' ) );

		$this->assertSame( [ 'invalid' => true ], $this->records->save( $record['id'], 'ftp://example.org/', 0 )->get_error_data() );
		$this->assertSame( [ 'invalid' => true ], $this->records->save( $record['id'], '/old-about/', 0 )->get_error_data() );

		add_filter( 'kiln_hierarchy_guard_should_record', '__return_false' );
		$result = $this->records->save( $record['id'], get_permalink( $this->ids['team'] ), 0 );
		remove_filter( 'kiln_hierarchy_guard_should_record', '__return_false' );
		$this->assertSame( 'kiln_hierarchy_guard_not_saved', $result->get_error_code() );
		$this->assertSame( [ 'invalid' => false ], $result->get_error_data(), 'A save that fails to store is no fault in what was typed.' );
	}

	public function test_saving_a_page_of_the_same_type_moves_the_record_onto_it(): void {
		$this->ledger->record( $this->ids['about'], 'old-about' );
		$this->ledger->set_target( 'page', 'old-about', $this->ids['about'], '', 302 );
		$record = $this->records->find( Records::id( $this->ids['about'], 'page', 'old-about' ) );

		$this->assertTrue( $this->records->save( $record['id'], get_permalink( $this->ids['history'] ), 301 ) );

		$this->assertSame( [], $this->ledger->paths_for( $this->ids['about'] ), 'Forgotten on the old holder.' );
		$this->assertFalse( metadata_exists( 'post', $this->ids['about'], Ledger::target_key( 'page', 'old-about' ) ), 'Its override went with it.' );
		$this->assertSame( [ 'old-about' ], $this->ledger->paths_for( $this->ids['history'] ) );
		$this->assertSame( 301, $this->ledger->target( 'page', 'old-about', $this->ids['history'] )['code'], 'The code moved with the record.' );

		$resolver = new Resolver( $this->ledger );
		$this->assertSame( $this->ids['history'], $resolver->resolve( 'page', 'old-about' )->ID );
		$sub = $this->page( 'timeline', $this->ids['history'] );
		$this->assertSame( $sub, $resolver->resolve( 'page', 'old-about/timeline' )->ID, 'A page target covers the URLs under the old one.' );
		wp_update_post(
			[
				'ID'          => $this->ids['history'],
				'post_parent' => 0,
			]
		);
		$this->assertSame( $this->ids['history'], $resolver->resolve( 'page', 'old-about' )->ID, 'And follows the page when it moves.' );
	}

	public function test_saving_a_page_moves_a_root_entry_out_of_the_root_list(): void {
		$this->ledger->record_root( 'page', 'archive' );
		$this->ledger->set_target( 'page', 'archive', 0, '', 302 );
		$record = $this->records->find( Records::id( 0, 'page', 'archive' ) );

		$this->assertTrue( $this->records->save( $record['id'], get_permalink( $this->ids['company'] ), 302 ) );

		$this->assertSame( [], Root_List::paths( 'page' ) );
		$this->assertFalse( get_option( Root_List::TARGETS ) );
		$this->assertSame( [ 'archive' ], $this->ledger->paths_for( $this->ids['company'] ) );
		$this->assertSame( 302, $this->ledger->target( 'page', 'archive', $this->ids['company'] )['code'] );
		$this->assertSame( $this->ids['about'], ( new Resolver( $this->ledger ) )->resolve( 'page', 'archive/about' )->ID );
	}

	public function test_another_type_s_page_or_any_other_url_makes_a_url_target_on_the_same_holder(): void {
		$this->register_docs();
		$guide = self::factory()->post->create(
			[
				'post_type' => 'hg_docs',
				'post_name' => 'guide',
			]
		);
		$this->ledger->record( $this->ids['about'], 'old-about' );
		$record = $this->records->find( Records::id( $this->ids['about'], 'page', 'old-about' ) );

		$this->assertTrue( $this->records->save( $record['id'], get_permalink( $guide ), 0 ) );
		$this->assertSame(
			[
				'url'  => home_url( '/docs/guide/' ),
				'code' => 0,
			],
			$this->ledger->target( 'page', 'old-about', $this->ids['about'] ),
			'A record belongs to its own post type.'
		);
		$this->assertSame( [ 'old-about' ], $this->ledger->paths_for( $this->ids['about'] ), 'The record stays where it was.' );

		$this->assertTrue( $this->records->save( $record['id'], ' https://jobs.example.org/open?team=web ', 302 ) );
		$this->assertSame(
			[
				'url'  => 'https://jobs.example.org/open?team=web',
				'code' => 302,
			],
			$this->ledger->target( 'page', 'old-about', $this->ids['about'] )
		);
	}

	public function test_the_holder_s_own_url_makes_a_page_target_again(): void {
		$this->ledger->record( $this->ids['about'], 'old-about' );
		$this->ledger->set_target( 'page', 'old-about', $this->ids['about'], 'https://example.org/', 302 );
		$record = $this->records->find( Records::id( $this->ids['about'], 'page', 'old-about' ) );

		$this->assertTrue( $this->records->save( $record['id'], get_permalink( $this->ids['about'] ), 302 ) );

		$this->assertSame(
			[
				'url'  => '',
				'code' => 302,
			],
			$this->ledger->target( 'page', 'old-about', $this->ids['about'] )
		);
	}

	public function test_a_top_level_entry_points_to_no_url_and_an_empty_field_keeps_it_top_level(): void {
		$this->ledger->record_root( 'page', 'archive' );
		$record = $this->records->find( Records::id( 0, 'page', 'archive' ) );
		$this->assertTrue( Records::is_top_level( $record ) );
		$this->assertSame( '', Records::target_url( $record ), 'A top-level entry points to no URL.' );

		$this->assertTrue( $this->records->save( $record['id'], '  ', 302 ) );
		$this->assertSame( [ 'archive' ], Root_List::paths( 'page' ), 'Still in the root list: subpages stay top level.' );
		$this->assertSame(
			[
				'url'  => '',
				'code' => 302,
			],
			$this->ledger->target( 'page', 'archive', 0 )
		);

		$record = $this->records->find( Records::id( 0, 'page', 'archive' ) );
		$this->assertTrue( $this->records->save( $record['id'], '', 0 ) );
		$this->assertNull( $this->ledger->target( 'page', 'archive', 0 ), 'Automatic again, the override goes.' );
	}

	public function test_an_empty_field_keeps_where_the_record_points_now_and_saves_the_code(): void {
		$this->ledger->record( $this->ids['history'], 'old-history' );
		$record = $this->records->find( Records::id( $this->ids['history'], 'page', 'old-history' ) );
		// After the form was opened, rename the page and add another page with its old URL.
		wp_update_post(
			[
				'ID'        => $this->ids['history'],
				'post_name' => 'our-history',
			]
		);
		$this->page( 'history', $this->ids['about'] );

		$this->assertTrue( $this->records->save( $record['id'], '', 301 ) );

		$this->assertSame( $this->ids['history'], $this->ledger->find( 'page', 'old-history' ), 'It still points to the page it pointed to.' );
		$this->assertSame(
			[
				'url'  => '',
				'code' => 301,
			],
			$this->ledger->target( 'page', 'old-history', $this->ids['history'] )
		);

		$this->ledger->set_target( 'page', 'old-history', $this->ids['history'], 'https://jobs.example.org/', 302 );
		$record = $this->records->find( Records::id( $this->ids['history'], 'page', 'old-history' ) );
		$this->assertTrue( $this->records->save( $record['id'], '', 0 ) );
		$this->assertSame(
			[
				'url'  => 'https://jobs.example.org/',
				'code' => 0,
			],
			$this->ledger->target( 'page', 'old-history', $this->ids['history'] ),
			'A URL target stays too.'
		);
	}

	public function test_a_save_whose_override_another_plugin_refuses_says_it_was_not_saved(): void {
		$this->ledger->record( $this->ids['history'], 'old-history' );
		$this->ledger->set_target( 'page', 'old-history', $this->ids['history'], 'https://archive.example.org/', 302 );
		$id     = Records::id( $this->ids['history'], 'page', 'old-history' );
		$refuse = static fn( $check, $object_id, $meta_key ) => str_starts_with( (string) $meta_key, Ledger::TARGET_PREFIX ) ? false : $check;
		add_filter( 'update_post_metadata', $refuse, 20, 3 );

		$saved = [
			'the code alone'       => $this->records->save( $id, '', 301 ),
			'a URL target'         => $this->records->save( $id, 'https://jobs.example.org/', 0 ),
			'its own page again'   => $this->records->save( $id, get_permalink( $this->ids['history'] ), 302 ),
			'another page, a code' => $this->records->save( $id, get_permalink( $this->ids['team'] ), 302 ),
		];
		remove_filter( 'update_post_metadata', $refuse, 20 );

		foreach ( $saved as $what => $result ) {
			$this->assertInstanceOf( \WP_Error::class, $result, $what );
			$this->assertSame( [ Records::ERROR_NOT_SAVED, 'The redirect could not be saved.', [ 'invalid' => false ] ], [ $result->get_error_code(), $result->get_error_message(), $result->get_error_data() ], $what );
		}
		$this->assert_kept_on_history_alone( 'Nothing was saved, so nothing moved.' );
	}

	/**
	 * Asserts that the failed save changed nothing: History has the record and its
	 * custom redirect URL, and Team has neither.
	 *
	 * @param string $why Assertion message.
	 */
	private function assert_kept_on_history_alone( string $why ): void {
		$this->assertSame( [ 'old-history' ], $this->ledger->paths_for( $this->ids['history'] ), $why );
		$this->assertSame(
			[
				'url'  => 'https://archive.example.org/',
				'code' => 302,
			],
			$this->ledger->target( 'page', 'old-history', $this->ids['history'] ),
			$why
		);
		$this->assertSame( [], $this->ledger->paths_for( $this->ids['team'] ), $why );
		$this->assertFalse( metadata_exists( 'post', $this->ids['team'], Ledger::target_key( 'page', 'old-history' ) ), $why );
	}

	public function test_a_retarget_whose_old_record_another_plugin_keeps_says_it_was_not_saved_and_moves_nothing(): void {
		$this->ledger->record( $this->ids['history'], 'old-history' );
		$this->ledger->set_target( 'page', 'old-history', $this->ids['history'], 'https://archive.example.org/', 302 );
		$history = $this->ids['history'];
		$refuse  = static fn( $check, $object_id, $meta_key ) => $history === (int) $object_id && str_starts_with( (string) $meta_key, Ledger::KEY_PREFIX ) ? false : $check;
		add_filter( 'delete_post_metadata', $refuse, 20, 3 );

		$result = $this->records->save( Records::id( $history, 'page', 'old-history' ), get_permalink( $this->ids['team'] ), 302 );
		remove_filter( 'delete_post_metadata', $refuse, 20 );

		$this->assertInstanceOf( \WP_Error::class, $result, 'Not "Redirect updated.": the old record is still there.' );
		$this->assertSame( Records::ERROR_NOT_SAVED, $result->get_error_code() );
		$this->assert_kept_on_history_alone( 'The new page\'s entry and override are taken back.' );
	}

	public function test_a_refused_retarget_to_a_page_that_held_the_path_already_keeps_that_page_s_entry(): void {
		$this->ledger->record( $this->ids['team'], 'old-history' );
		$this->ledger->record( $this->ids['history'], 'old-history' );
		$refuse = static fn( $check, $object_id, $meta_key ) => str_starts_with( (string) $meta_key, Ledger::TARGET_PREFIX ) ? false : $check;
		add_filter( 'update_post_metadata', $refuse, 20, 3 );

		$result = $this->records->save( Records::id( $this->ids['history'], 'page', 'old-history' ), get_permalink( $this->ids['team'] ), 302 );
		remove_filter( 'update_post_metadata', $refuse, 20 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( [ 'old-history' ], $this->ledger->paths_for( $this->ids['team'] ), 'Only what the save added is taken back.' );
		$this->assertSame( [ 'old-history' ], $this->ledger->paths_for( $this->ids['history'] ) );
	}

	public function test_a_refused_move_onto_a_page_that_held_the_path_keeps_that_page_s_own_override(): void {
		$this->ledger->record( $this->ids['history'], 'old-history' );
		$this->ledger->record( $this->ids['team'], 'old-history' );
		$this->ledger->set_target( 'page', 'old-history', $this->ids['team'], 'https://team-own.example.org/', 302 );
		$history = $this->ids['history'];
		$refuse  = static fn( $check, $object_id, $meta_key ) => $history === (int) $object_id && str_starts_with( (string) $meta_key, Ledger::KEY_PREFIX ) ? false : $check;
		add_filter( 'delete_post_metadata', $refuse, 20, 3 );

		$result = $this->records->save( Records::id( $history, 'page', 'old-history' ), get_permalink( $this->ids['team'] ), 301 );
		remove_filter( 'delete_post_metadata', $refuse, 20 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( Records::ERROR_NOT_SAVED, $result->get_error_code() );
		$this->assertSame(
			[
				'url'  => 'https://team-own.example.org/',
				'code' => 302,
			],
			$this->ledger->target( 'page', 'old-history', $this->ids['team'] ),
			'Team\'s own override is put back.'
		);
		$this->assertSame( [ 'old-history' ], $this->ledger->paths_for( $history ), 'History still holds the path.' );
		$this->assertSame( [ 'old-history' ], $this->ledger->paths_for( $this->ids['team'] ) );
	}

	public function test_a_refused_move_onto_a_page_that_held_the_path_with_no_override_leaves_it_with_none(): void {
		$this->ledger->record( $this->ids['history'], 'old-history' );
		$this->ledger->record( $this->ids['team'], 'old-history' );
		$history = $this->ids['history'];
		$refuse  = static fn( $check, $object_id, $meta_key ) => $history === (int) $object_id && str_starts_with( (string) $meta_key, Ledger::KEY_PREFIX ) ? false : $check;
		add_filter( 'delete_post_metadata', $refuse, 20, 3 );

		$result = $this->records->save( Records::id( $history, 'page', 'old-history' ), get_permalink( $this->ids['team'] ), 301 );
		remove_filter( 'delete_post_metadata', $refuse, 20 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( Records::ERROR_NOT_SAVED, $result->get_error_code() );
		$this->assertNull( $this->ledger->target( 'page', 'old-history', $this->ids['team'] ), 'Team had none, so it has none: Automatic, not a chosen 301.' );
		$this->assertFalse( metadata_exists( 'post', $this->ids['team'], Ledger::target_key( 'page', 'old-history' ) ) );
		$this->assertSame( [ 'old-history' ], $this->ledger->paths_for( $history ) );
		$this->assertSame( [ 'old-history' ], $this->ledger->paths_for( $this->ids['team'] ) );
	}

	public function test_a_move_whose_take_back_is_refused_too_leaves_the_new_page_holding_the_path_beside_the_old_record(): void {
		$this->ledger->record( $this->ids['history'], 'old-history' );
		$this->ledger->set_target( 'page', 'old-history', $this->ids['history'], 'https://archive.example.org/', 302 );
		// This also prevents the plugin from deleting the new page's entry.
		$refuse = static fn( $check, $object_id, $meta_key ) => str_starts_with( (string) $meta_key, Ledger::KEY_PREFIX ) ? false : $check;
		add_filter( 'delete_post_metadata', $refuse, 20, 3 );

		$result = $this->records->save( Records::id( $this->ids['history'], 'page', 'old-history' ), get_permalink( $this->ids['team'] ), 301 );
		remove_filter( 'delete_post_metadata', $refuse, 20 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( Records::ERROR_NOT_SAVED, $result->get_error_code() );
		$this->assertSame( [ 'old-history' ], $this->ledger->paths_for( $this->ids['history'] ), 'The old record is kept.' );
		$this->assertSame(
			[
				'url'  => 'https://archive.example.org/',
				'code' => 302,
			],
			$this->ledger->target( 'page', 'old-history', $this->ids['history'] ),
			'With where it pointed.'
		);
		$this->assertSame( [ 'old-history' ], $this->ledger->paths_for( $this->ids['team'] ), 'The new page holds the path beside it.' );
		$this->assertSame( $this->ids['team'], $this->ledger->find( 'page', 'old-history' ), 'And answers for it, as the save asked.' );
	}

	public function test_where_a_record_points_now_is_read_in_the_home_url_s_scheme(): void {
		$this->ledger->record( $this->ids['about'], 'old-about' );
		$this->ledger->record_root( 'page', 'archive' );
		$this->ledger->record( $this->ids['team'], 'crew' );
		$this->ledger->set_target( 'page', 'crew', $this->ids['team'], 'https://jobs.example.org/crew/', 0 );
		$home  = static fn(): string => 'http://example.org';
		add_filter( 'pre_option_home', $home );
		$https = $_SERVER['HTTPS'] ?? null;
		try {
			$_SERVER['HTTPS'] = 'on';
			$this->assertTrue( is_ssl(), 'Precondition: a request over HTTPS, as an admin forced to SSL.' );

			$this->assertSame( 'http://example.org/company/about/', Records::target_url( $this->records->find( Records::id( $this->ids['about'], 'page', 'old-about' ) ) ), 'A page target: the page’s URL.' );
			$this->assertSame( 'https://jobs.example.org/crew/', Records::target_url( $this->records->find( Records::id( $this->ids['team'], 'page', 'crew' ) ) ), 'A URL target: the URL.' );
			$this->assertSame( '', Records::target_url( $this->records->find( Records::id( 0, 'page', 'archive' ) ) ), 'A top-level entry: none.' );
		} finally {
			remove_filter( 'pre_option_home', $home );
			if ( null === $https ) {
				unset( $_SERVER['HTTPS'] );
			} else {
				$_SERVER['HTTPS'] = $https;
			}
		}
	}

	/**
	 * Submitted values for a page record with a custom redirect URL and a 302, and
	 * for a root list record without an override.
	 *
	 * @return array<string,array{0:string,1:string,2:int|null,3:true|string,4:string,5:array{url:string,code:int}|null}>
	 */
	public static function crafted_saves(): array {
		$kept = [
			'url'  => 'https://jobs.example.org/',
			'code' => 302,
		];
		return [
			'empty keeps where it points, and saves the code' => [
				'page',
				'',
				301,
				true,
				'about',
				[
					'url'  => 'https://jobs.example.org/',
					'code' => 301,
				],
			],
			'spaces keep'                               => [
				'page',
				'   ',
				0,
				true,
				'about',
				[
					'url'  => 'https://jobs.example.org/',
					'code' => 0,
				],
			],
			'a tab and a new line keep'                 => [ 'page', "\t\n", 302, true, 'about', $kept ],
			'a scheme in capitals'                      => [
				'page',
				'HTTPS://Careers.Example.ORG/Open',
				0,
				true,
				'about',
				[
					'url'  => 'https://Careers.Example.ORG/Open',
					'code' => 0,
				],
			],
			'a code it does not offer'                  => [
				'page',
				'https://careers.example.org/',
				307,
				true,
				'about',
				[
					'url'  => 'https://careers.example.org/',
					'code' => 0,
				],
			],
			'a page’s path, with spaces'                => [
				'page',
				' /company/about/history/ ',
				301,
				true,
				'history',
				[
					'url'  => '',
					'code' => 301,
				],
			],
			'its holder’s own path'                     => [ 'page', '/company/about/', 0, true, 'about', null ],
			'no code it can read keeps the code it has' => [ 'page', '', null, true, 'about', $kept ],
			'a new URL with no code it can read'        => [
				'page',
				'https://careers.example.org/',
				null,
				true,
				'about',
				[
					'url'  => 'https://careers.example.org/',
					'code' => 302,
				],
			],
			'a page with no code it can read'           => [
				'page',
				'/company/about/history/',
				null,
				true,
				'history',
				[
					'url'  => '',
					'code' => 302,
				],
			],
			'its own old URL'                           => [ 'page', '/old-about/', 0, 'kiln_hierarchy_guard_own_url', 'about', $kept ],
			'its own old URL in capitals'               => [ 'page', '/OLD-ABOUT/', 0, 'kiln_hierarchy_guard_own_url', 'about', $kept ],
			'javascript'                                => [ 'page', 'javascript:alert(1)', 301, 'kiln_hierarchy_guard_not_http', 'about', $kept ],
			'data'                                      => [ 'page', 'data:text/html,x', 301, 'kiln_hierarchy_guard_not_http', 'about', $kept ],
			'ftp'                                       => [ 'page', 'ftp://example.org/', 301, 'kiln_hierarchy_guard_not_http', 'about', $kept ],
			'mailto'                                    => [ 'page', 'mailto:a@example.org', 301, 'kiln_hierarchy_guard_not_http', 'about', $kept ],
			'a path without its slash'                  => [ 'page', 'company/about', 301, 'kiln_hierarchy_guard_not_http', 'about', $kept ],
			'two slashes, another host'                 => [ 'page', '//evil.example/x', 301, 'kiln_hierarchy_guard_not_http', 'about', $kept ],
			'http with no host'                         => [ 'page', 'http:/path', 301, 'kiln_hierarchy_guard_not_http', 'about', $kept ],
			'https: and a path'                         => [ 'page', 'https:path', 301, 'kiln_hierarchy_guard_not_http', 'about', $kept ],
			'three slashes'                             => [ 'page', 'http:///path', 301, 'kiln_hierarchy_guard_not_http', 'about', $kept ],
			'an IPv6 address'                           => [ 'page', 'https://[::1]/x', 301, 'kiln_hierarchy_guard_not_http', 'about', $kept ],
			'a space in the host'                       => [ 'page', ' https://a b.example/ ', 301, 'kiln_hierarchy_guard_characters', 'about', $kept ],
			'an encoded space in the host'              => [ 'page', 'https://a%20b.example/', 301, 'kiln_hierarchy_guard_characters', 'about', $kept ],
			'a pipe in the host, on a top-level entry'  => [ 'root', 'https://a|b.example/', 0, 'kiln_hierarchy_guard_characters', 'root', null ],
			'angle brackets'                            => [ 'page', '<>', 301, 'kiln_hierarchy_guard_not_http', 'about', $kept ],
			'empty keeps a top-level entry top level'   => [
				'root',
				'',
				302,
				true,
				'root',
				[
					'url'  => '',
					'code' => 302,
				],
			],
			'javascript on a top-level entry'           => [ 'root', 'javascript:alert(1)', 0, 'kiln_hierarchy_guard_not_http', 'root', null ],
			'vbscript on a top-level entry'             => [ 'root', 'vbscript:x', 0, 'kiln_hierarchy_guard_not_http', 'root', null ],
			'data on a top-level entry'                 => [ 'root', 'data:text/html,x', 302, 'kiln_hierarchy_guard_not_http', 'root', null ],
			'angle brackets on a top-level entry'       => [ 'root', '<>', 302, 'kiln_hierarchy_guard_not_http', 'root', null ],
		];
	}

	/**
	 * @dataProvider crafted_saves
	 *
	 * @param string                           $fixture Either page or root.
	 * @param string                           $typed   Submitted URL.
	 * @param int|null                         $code    Submitted code, or null when it is invalid.
	 * @param true|string                      $result  True, or the error code.
	 * @param string                           $holder  Slug of the page that has the record after the save, or root.
	 * @param array{url:string,code:int}|null $target  Override after the save.
	 */
	public function test_a_save_keeps_sets_or_refuses_what_it_is_given( string $fixture, string $typed, ?int $code, $result, string $holder, ?array $target ): void {
		$path = 'page' === $fixture ? 'old-about' : 'archive';
		if ( 'page' === $fixture ) {
			$this->ledger->record( $this->ids['about'], $path );
			$this->ledger->set_target( 'page', $path, $this->ids['about'], 'https://jobs.example.org/', 302 );
			$record = $this->records->find( Records::id( $this->ids['about'], 'page', $path ) );
		} else {
			$this->ledger->record_root( 'page', $path );
			$record = $this->records->find( Records::id( 0, 'page', $path ) );
		}
		$before = wp_cache_get_last_changed( Ledger::CACHE_GROUP );

		$saved = $this->records->save( $record['id'], $typed, $code );

		$this->assertSame( $result, is_wp_error( $saved ) ? $saved->get_error_code() : $saved );
		$at = 'root' === $holder ? 0 : $this->ids[ $holder ];
		$this->assertSame( $at, $this->ledger->find( 'page', $path ) );
		$this->assertSame( $target, $this->ledger->target( 'page', $path, $at ) );
		if ( true !== $result ) {
			$this->assertSame( $before, wp_cache_get_last_changed( Ledger::CACHE_GROUP ), 'Nothing is written.' );
		}
	}

	public function test_a_save_of_a_record_that_moved_since_finds_nothing_and_writes_nothing(): void {
		$this->ledger->record( $this->ids['about'], 'old-about' );
		$id = Records::id( $this->ids['about'], 'page', 'old-about' );
		$this->assertTrue( $this->records->save( $id, '/company/about/history/', 301 ) );
		$before = wp_cache_get_last_changed( Ledger::CACHE_GROUP );

		// Submit the same form again with an empty URL and another code.
		$this->assertNull( $this->records->save( $id, '', 302 ) );

		$this->assertFalse( metadata_exists( 'post', $this->ids['about'], Ledger::target_key( 'page', 'old-about' ) ), 'No override on the page that no longer holds it.' );
		$this->assertSame( [ 'old-about' ], $this->ledger->paths_for( $this->ids['history'] ) );
		$this->assertSame(
			[
				'url'  => '',
				'code' => 301,
			],
			$this->ledger->target( 'page', 'old-about', $this->ids['history'] )
		);
		$this->assertSame( $before, wp_cache_get_last_changed( Ledger::CACHE_GROUP ), 'Nothing is written.' );
		$this->assertNull( $this->records->save( '0' . $id, 'https://example.org/', 0 ), 'Nor for an ID in another written form.' );
	}

	public function test_a_path_on_this_site_is_read_as_its_url(): void {
		$this->ledger->record( $this->ids['about'], 'old-about' );
		$record = function (): array {
			return $this->records->find( Records::id( (int) $this->ledger->find( 'page', 'old-about' ), 'page', 'old-about' ) );
		};

		$this->assertTrue( $this->records->save( $record()['id'], '/company/about/history/', 0 ) );
		$this->assertSame( $this->ids['history'], $this->ledger->find( 'page', 'old-about' ), 'A page’s path makes a page target.' );

		$this->assertTrue( $this->records->save( $record()['id'], '/careers/?team=web', 0 ) );
		$this->assertSame( home_url( '/careers/?team=web' ), $this->ledger->target( 'page', 'old-about', $this->ids['history'] )['url'], 'Any other path is a URL on this site.' );

		$this->assertSame( 'kiln_hierarchy_guard_not_http', $this->records->save( $record()['id'], '//evil.example/x', 0 )->get_error_code(), 'Two slashes start another host, not a path.' );
	}

	public function test_a_path_with_the_home_url_s_path_does_not_get_it_twice(): void {
		add_filter( 'pre_option_home', static fn(): string => 'http://example.org/blog' );
		$this->set_permalink_structure( '/%postname%/' );
		$this->ledger->record( $this->ids['about'], 'old-about' );
		$saved = function ( string $url ): string {
			$record = $this->records->find( Records::id( $this->ids['about'], 'page', 'old-about' ) );
			$this->assertTrue( $this->records->save( $record['id'], $url, 0 ), $url );
			return $this->ledger->target( 'page', 'old-about', $this->ids['about'] )['url'] ?? '';
		};

		$this->assertSame( 'http://example.org/blog/careers/?team=web#top', $saved( '/blog/careers/?team=web#top' ) );
		$this->assertSame( 'http://example.org/blog/careers/', $saved( '/careers/' ) );
		$this->assertSame( 'http://example.org/blog/blogs/', $saved( '/blogs/' ), 'Another path that starts with the same letters.' );
		$this->assertSame( 'http://example.org/blog/', $saved( '/blog' ) );
		$this->assertSame( '', $saved( '/blog/company/about/' ), 'The URL of the record’s own page.' );
		$saved( '/careers/' );
		$this->assertSame( '', $saved( '/blog/?page_id=' . $this->ids['about'] ), 'The ID of the record’s own page.' );

		$this->page( 'dest', $this->page( 'blog' ) );
		$about = $this->ids['about'];
		$dest  = url_to_postid( 'http://example.org/blog/blog/dest/' );
		$this->assertGreaterThan( 0, $dest, 'Precondition: a page has the path twice.' );
		$this->assertTrue( $this->records->save( Records::id( $about, 'page', 'old-about' ), '/blog/dest/', 0 ) );
		$this->assertSame( $dest, $this->ledger->find( 'page', 'old-about' ) );
	}

	public function test_a_url_target_at_its_own_old_url_is_refused_and_nothing_is_written(): void {
		$this->ledger->record( $this->ids['about'], 'old-about' );
		$record = $this->records->find( Records::id( $this->ids['about'], 'page', 'old-about' ) );
		$before = wp_cache_get_last_changed( Ledger::CACHE_GROUP );

		foreach ( [ home_url( '/old-about/' ), home_url( '/old-about' ), '/old-about/', home_url( '/old-about/?from=edit#top' ) ] as $value ) {
			$result = $this->records->save( $record['id'], $value, 302 );
			$this->assertInstanceOf( WP_Error::class, $result, $value );
			$this->assertSame( 'kiln_hierarchy_guard_own_url', $result->get_error_code(), $value );
			$this->assertSame( 'That URL is the old URL itself.', $result->get_error_message(), $value );
		}

		$this->assertNull( $this->ledger->target( 'page', 'old-about', $this->ids['about'] ), 'No override written.' );
		$this->assertSame( $before, wp_cache_get_last_changed( Ledger::CACHE_GROUP ) );
		$this->assertTrue( $this->records->save( $record['id'], 'https://example.org/old-about/', 0 ), 'The same path on another host is no loop.' );

		$this->ledger->record( $this->ids['team'], Paths::normalize( 'café' ) );
		$cafe = $this->records->find( Records::id( $this->ids['team'], 'page', 'caf%c3%a9' ) );
		$this->assertNotNull( $cafe, 'Precondition: stored percent-encoded.' );
		foreach ( [ home_url( '/café/' ), home_url( '/caf%C3%A9/' ), home_url( '/caf%c3%a9' ), '/café/', '/CAF%C3%A9/' ] as $value ) {
			$result = $this->records->save( $cafe['id'], $value, 0 );
			$this->assertInstanceOf( WP_Error::class, $result, $value . ' is the old URL as typed or as a browser pastes it.' );
			$this->assertSame( 'kiln_hierarchy_guard_own_url', $result->get_error_code(), $value );
		}
		$this->assertNull( $this->ledger->target( 'page', 'caf%c3%a9', $this->ids['team'] ) );
	}

	public function test_a_url_target_on_another_port_is_saved_and_the_other_scheme_is_the_old_url_itself(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->ledger->record( $this->ids['about'], 'old-about' );
		$record = $this->records->find( Records::id( $this->ids['about'], 'page', 'old-about' ) );
		$host   = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$port   = wp_parse_url( home_url(), PHP_URL_PORT );

		// The same URL with HTTPS, and with an explicit port.
		foreach ( [ set_url_scheme( home_url( '/old-about/' ), 'https' ), 'http://' . $host . ':' . ( $port ?? 80 ) . '/old-about/' ] as $value ) {
			$result = $this->records->save( $record['id'], $value, 0 );
			$this->assertInstanceOf( WP_Error::class, $result, $value . ' is this site.' );
			$this->assertSame( 'kiln_hierarchy_guard_own_url', $result->get_error_code(), $value );
		}

		$other = 'http://' . $host . ':' . ( 8080 === $port ? 8081 : 8080 ) . '/old-about/';
		$this->assertTrue( $this->records->save( $record['id'], $other, 0 ), 'Another port is another site.' );
		$this->assertSame( $other, $this->served_at( '/old-about/' )['url'] ?? null, 'The server agrees.' );
		$this->assertSame( [ '/old-about/' => Records::STATUS_ACTIVE ], $this->statuses_by_old() );
	}



	public function test_an_imported_url_target_is_listed_as_the_server_sends_it(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->ledger->record( $this->ids['about'], 'old-about' );
		// Add the meta directly, like a WordPress import.
		Meta_Guard::writing(
			fn() => add_post_meta(
				$this->ids['about'],
				Ledger::target_key( 'page', 'old-about' ),
				[
					'url'  => ' HTTPS://jobs.example.org/a b ',
					'code' => 0,
				]
			)
		);

		$row = $this->records->find( Records::id( $this->ids['about'], 'page', 'old-about' ) );

		$this->assertSame( 'https://jobs.example.org/a%20b', $row['target']['url'] );
		$this->assertSame( 'https://jobs.example.org/a%20b', $this->served_at( '/old-about/' )['url'] ?? null, 'The server sends the same URL.' );
	}

	public function test_a_link_to_a_page_that_is_not_published_is_refused_and_the_record_stays(): void {
		// url_to_postid() finds unpublished pages by path for users who can edit them.
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->ledger->record( $this->ids['about'], 'old-about' );
		$this->ledger->record( $this->ids['history'], 'shared-old' );
		$this->ledger->record( $this->ids['team'], 'shared-old' );
		$trashed = $this->page( 'gone' );
		wp_trash_post( $trashed );
		$draft   = $this->page( 'soon', 0, 'draft' );
		$private = $this->page( 'staff', 0, 'private' );
		$this->page( 'later', $this->ids['company'], 'draft' );
		$record = $this->records->find( Records::id( $this->ids['about'], 'page', 'old-about' ) );
		$before = wp_cache_get_last_changed( Ledger::CACHE_GROUP );

		$links = [
			'a page in the Trash' => home_url( '/?page_id=' . $trashed ),
			'a draft'             => home_url( '/?page_id=' . $draft ),
			'a preview link'      => home_url( '/?page_id=' . $draft . '&preview=true' ),
			'a private page'      => home_url( '/?page_id=' . $private ),
			'a draft\'s path'     => home_url( '/soon/' ),
			'a local path'        => '/soon',
			'a draft subpage'     => home_url( '/company/later/' ),
			'with a query string' => home_url( '/soon/?utm=1#top' ),
			'with dot segments'   => home_url( '/x/../soon/' ),
			'encoded dots'        => '/x/%2e%2e/soon/',
		];
		foreach ( $links as $label => $link ) {
			$result = $this->records->save( $record['id'], $link, 0 );
			$this->assertInstanceOf( WP_Error::class, $result, $label );
			$this->assertSame( 'kiln_hierarchy_guard_unpublished', $result->get_error_code(), $label );
			$this->assertSame( 'That page isn’t published.', $result->get_error_message(), $label );
		}
		$this->assertSame( [ 'old-about' ], $this->ledger->paths_for( $this->ids['about'] ), 'The record stays on its holder.' );
		$this->assertSame( [], $this->ledger->paths_for( $trashed ) );
		$this->assertSame( $before, wp_cache_get_last_changed( Ledger::CACHE_GROUP ), 'Nothing written.' );
		$this->assertSame( home_url( '/company/about/' ), $this->served_at( '/old-about/' )['url'] ?? null, 'Still served.' );

		// A page in the Trash must not take over the old URL of a published page.
		$older = $this->records->find( Records::id( $this->ids['history'], 'page', 'shared-old' ) );
		$this->assertSame( 'kiln_hierarchy_guard_unpublished', $this->records->save( $older['id'], home_url( '/?page_id=' . $trashed ), 0 )->get_error_code() );
		$this->assertSame( home_url( '/company/about/team/' ), $this->served_at( '/shared-old/' )['url'] ?? null );
	}

	public function test_a_path_without_a_page_of_the_record_s_type_is_kept_as_a_custom_url(): void {
		$this->register_docs();
		self::factory()->post->create(
			[
				'post_type'   => 'hg_docs',
				'post_name'   => 'guide',
				'post_status' => 'draft',
			]
		);
		$this->ledger->record( $this->ids['about'], 'old-about' );
		$id = Records::id( $this->ids['about'], 'page', 'old-about' );

		foreach ( [ '/no-page/', '/docs/guide/', '/' ] as $path ) {
			$this->assertTrue( $this->records->save( $id, home_url( $path ), 0 ), $path );
			$this->assertSame( home_url( $path ), Records::target_url( $this->records->find( $id ) ) );
		}
	}

	/**
	 * Paths of a page, and what a target with that path is.
	 *
	 * @return array<string,array{0:string,1:bool}>
	 */
	public static function paths_of_a_page(): array {
		return [
			'its path'                    => [ '/company/about/history/', true ],
			'in capitals'                 => [ '/Company/About/History', true ],
			'after index.php'             => [ '/index.php/company/about/history/', true ],
			'its ID'                      => [ '/?page_id={id}', true ],
			'its ID as a post'            => [ '/?p={id}&utm=1#top', true ],
			'its ID after index.php'      => [ '/index.php?page_id={id}', true ],
			'its path and ID'             => [ '/company/about/history/?p={id}', true ],
			'the front page'              => [ '/', true ],
			'the front page with its ID'  => [ '/?s=x&page_id={id}', true ],
			'a search'                    => [ '/?s=x', false ],
			'a page as a query'           => [ '/?pagename=about', false ],
			'its feed'                    => [ '/company/about/history/feed/', false ],
			'its feed in a format'        => [ '/company/about/history/feed/atom/', false ],
			'its embed'                   => [ '/company/about/history/embed/', false ],
			'its trackback'               => [ '/company/about/history/trackback/', false ],
			'its second page'             => [ '/company/about/history/2/', false ],
			'its second page of posts'    => [ '/company/about/history/page/2/', false ],
			'its second page of comments' => [ '/company/about/history/comment-page-2/?a=1#top', false ],
			'another path with its ID'    => [ '/careers/?p={id}', false ],
		];
	}

	/**
	 * @dataProvider paths_of_a_page
	 *
	 * @param string $path     Path, with {id} for the page's ID.
	 * @param bool   $attached Whether the record moves to the page.
	 */
	public function test_only_the_path_of_a_page_makes_it_the_target( string $path, bool $attached ): void {
		if ( in_array( $path, [ '/', '/?s=x&page_id={id}', '/?s=x', '/?pagename=about' ], true ) ) {
			update_option( 'show_on_front', 'page' );
			update_option( 'page_on_front', $this->ids['history'] );
		}
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$path = str_replace( '{id}', (string) $this->ids['history'], $path );
		$this->ledger->record( $this->ids['about'], 'old-about' );
		$id = Records::id( $this->ids['about'], 'page', 'old-about' );

		$this->assertTrue( $this->records->save( $id, $path, 0 ) );

		$this->assertSame( $attached ? $this->ids['history'] : $this->ids['about'], $this->ledger->find( 'page', 'old-about' ) );
		if ( ! $attached ) {
			$this->assertSame( home_url( $path ), Records::target_url( $this->records->find( $id ) ), 'Saved as entered.' );
			$this->assertSame( home_url( $path ), $this->served_at( '/old-about/' )['url'] ?? null );
		}
	}

	public function test_an_archive_at_the_path_of_a_draft_is_kept_as_a_custom_url(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		register_post_type(
			'hg_event',
			[
				'public'      => true,
				'has_archive' => 'events',
				'rewrite'     => [ 'slug' => 'event' ],
			]
		);
		flush_rewrite_rules();
		$this->page( 'events', 0, 'draft' );
		$this->ledger->record( $this->ids['about'], 'old-about' );
		$id = Records::id( $this->ids['about'], 'page', 'old-about' );

		$result = $this->records->save( $id, '/events/', 0 );
		unregister_post_type( 'hg_event' );

		$this->assertTrue( $result );
		$this->assertSame( home_url( '/events/' ), Records::target_url( $this->records->find( $id ) ) );
	}

	/**
	 * Home URLs with non-ASCII characters, and the same URL encoded as browsers
	 * copy it.
	 *
	 * @return array<string,array{string,string}>
	 */
	public static function non_ascii_homes(): array {
		return [
			'in the host'            => [ 'http://bücher.example', 'http://bücher.example' ],
			'in the folder'          => [ 'http://example.org/日本', 'http://example.org/%E6%97%A5%E6%9C%AC' ],
			'in the folder, encoded' => [ 'http://example.org/%E6%97%A5%E6%9C%AC', 'http://example.org/%E6%97%A5%E6%9C%AC' ],
		];
	}

	/**
	 * @dataProvider non_ascii_homes
	 *
	 * @param string $home   Home URL.
	 * @param string $copied The home URL as copied from a browser.
	 */
	public function test_an_old_url_is_refused_as_a_target_when_the_home_url_has_non_ascii_characters( string $home, string $copied ): void {
		$this->ledger->record( $this->ids['about'], 'old-a' );
		$this->ledger->record( $this->ids['team'], 'old-b' );
		$id     = Records::id( $this->ids['about'], 'page', 'old-a' );
		$filter = static fn(): string => $home;
		add_filter( 'pre_option_home', $filter );

		$own   = [];
		$other = [];
		foreach ( [ '', $home, $copied ] as $start ) {
			foreach ( [ '/', '/x/../' ] as $dots ) {
				$own[ $start . $dots ]   = $this->error( $this->records->save( $id, $start . $dots . 'old-a/', 0 ) );
				$other[ $start . $dots ] = $this->error( $this->records->save( $id, $start . $dots . 'old-b/', 0 ) );
			}
		}
		$elsewhere = $this->error( $this->records->save( $id, '/elsewhere/', 0 ) );
		remove_filter( 'pre_option_home', $filter );

		$this->assertSame( array_fill_keys( array_keys( $own ), 'That URL is the old URL itself.' ), $own );
		$this->assertSame( array_fill_keys( array_keys( $other ), 'That URL is another old URL this plugin recorded.' ), $other );
		$this->assertSame( '', $elsewhere );
	}

	public function test_a_target_whose_dot_segments_lead_to_an_old_url_is_refused(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->ledger->record( $this->ids['about'], 'old-a' );
		$this->ledger->record( $this->ids['team'], 'old-b' );
		$id = Records::id( $this->ids['about'], 'page', 'old-a' );

		foreach ( [ '/x/../old-a/', '/x/%2e%2e/old-a/', '/x/y/.%2E/%2E./old-a', '/./old-a/', '/../old-a/?a=1' ] as $path ) {
			$this->assertSame( 'That URL is the old URL itself.', $this->error( $this->records->save( $id, home_url( $path ), 0 ) ), $path );
		}
		foreach ( [ '/x/../old-b/', '/x/%2e%2e/old-b/' ] as $path ) {
			$this->assertSame( 'That URL is another old URL this plugin recorded.', $this->error( $this->records->save( $id, home_url( $path ), 0 ) ), $path );
		}
		$this->assertTrue( $this->records->save( $id, home_url( '/files/../no-page/' ), 0 ), 'Leads to no old URL.' );
	}

	/**
	 * Returns the message of an error, or an empty string when there is none.
	 *
	 * @param true|WP_Error $result Result of save().
	 * @return string
	 */
	private function error( $result ): string {
		return $result instanceof WP_Error ? $result->get_error_message() : '';
	}

	public function test_a_target_that_is_another_old_url_this_plugin_redirects_is_refused(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->ledger->record( $this->ids['about'], 'old-a' );
		$this->ledger->record( $this->ids['team'], 'old-b' );
		$this->ledger->set_target( 'page', 'old-b', $this->ids['team'], 'https://example.net/b/', 0 );
		$record = $this->records->find( Records::id( $this->ids['about'], 'page', 'old-a' ) );
		$before = wp_cache_get_last_changed( Ledger::CACHE_GROUP );

		foreach ( [ '/old-b/', home_url( '/old-b/?from=menu' ), set_url_scheme( home_url( '/old-b' ), 'https' ) ] as $value ) {
			$result = $this->records->save( $record['id'], $value, 0 );
			$this->assertInstanceOf( WP_Error::class, $result, $value );
			$this->assertSame( 'kiln_hierarchy_guard_redirected', $result->get_error_code(), $value );
			$this->assertSame( 'That URL is another old URL this plugin recorded.', $result->get_error_message(), $value );
		}
		$this->assertNull( $this->ledger->target( 'page', 'old-a', $this->ids['about'] ), 'Nothing written.' );
		$this->assertSame( $before, wp_cache_get_last_changed( Ledger::CACHE_GROUP ) );
		$this->assertSame( 'kiln_hierarchy_guard_own_url', $this->records->save( $record['id'], '/old-a/', 0 )->get_error_code(), 'Its own old URL keeps its own message.' );
		$this->assertTrue( $this->records->save( $record['id'], '/elsewhere/', 0 ), 'A URL on this site nothing redirects.' );
	}

	public function test_a_url_save_whose_check_for_another_old_url_fails_says_it_was_not_saved_and_writes_nothing(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->ledger->record( $this->ids['about'], 'old-a' );
		$this->ledger->record( $this->ids['team'], 'old-b' );
		$old_b = Ledger::key( 'page', 'old-b' );
		$seek  = static fn( string $query ): bool => str_starts_with( $query, 'SELECT pm.meta_key, pm.post_id FROM' ) && str_contains( $query, $old_b );

		$result = Harness::while_failing( $seek, fn() => $this->records->save( Records::id( $this->ids['about'], 'page', 'old-a' ), '/old-b/', 0 ) );

		$this->assertInstanceOf( WP_Error::class, $result, 'Not saved as if /old-b/ were no old URL: that was never read.' );
		$this->assertSame( Records::ERROR_NOT_SAVED, $result->get_error_code() );
		$this->assertNull( $this->ledger->target( 'page', 'old-a', $this->ids['about'] ), 'Nothing written.' );
	}

	public function test_a_move_whose_read_of_the_new_page_s_override_fails_says_it_was_not_saved_and_moves_nothing(): void {
		$this->ledger->record( $this->ids['history'], 'old-history' );
		$this->ledger->set_target( 'page', 'old-history', $this->ids['history'], 'https://archive.example.org/', 302 );
		$team = $this->ids['team'];
		$read = static fn( string $query ): bool => str_starts_with( $query, 'SELECT meta_value FROM' ) && str_contains( $query, 'post_id = ' . $team . ' ' );

		$result = Harness::while_failing( $read, fn() => $this->records->save( Records::id( $this->ids['history'], 'page', 'old-history' ), get_permalink( $team ), 301 ) );

		$this->assertInstanceOf( WP_Error::class, $result, 'Nothing to take back from if the move then failed.' );
		$this->assertSame( Records::ERROR_NOT_SAVED, $result->get_error_code() );
		$this->assert_kept_on_history_alone( 'Read before any write, so nothing moved.' );
	}

	public function test_a_row_whose_check_for_another_old_url_fails_reads_as_the_rest_of_its_checks_say(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->ledger->record( $this->ids['about'], 'old-a' );
		$this->ledger->set_target( 'page', 'old-a', $this->ids['about'], home_url( '/old-b/' ), 0 );
		$this->ledger->record( $this->ids['team'], 'old-b' );
		$old_b = Ledger::key( 'page', 'old-b' );
		$seek  = static fn( string $query ): bool => str_starts_with( $query, 'SELECT pm.meta_key, pm.post_id FROM' ) && str_contains( $query, $old_b );
		$this->assertSame( Records::STATUS_CHAINED, $this->statuses_by_old()['/old-a/'], 'Precondition.' );
		wp_cache_flush();

		$this->assertSame( Records::STATUS_ACTIVE, Harness::while_failing( $seek, fn() => $this->statuses_by_old()['/old-a/'] ), 'The list still renders; the server itself sends nothing on such a failure.' );
	}

	public function test_a_loop_formed_after_both_saves_is_stopped_by_the_server(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$post  = self::factory()->post->create( [ 'post_name' => 'p' ] );
		$draft = $this->page( 'h', 0, 'draft' );
		$this->ledger->record( $draft, 'old-a' );
		$this->ledger->record( $this->ids['team'], 'p' );
		// Each target is allowed when it is saved: old-a has no published page, and /p/ displays a post.
		$this->assertTrue( $this->records->save( Records::id( $this->ids['team'], 'page', 'p' ), '/old-a/', 0 ) );
		$this->assertTrue( $this->records->save( Records::id( $draft, 'page', 'old-a' ), '/p/', 0 ) );

		wp_trash_post( $post );
		wp_cache_flush();

		$this->assertNull( $this->served_at( '/p/' ), '/p/ would send the browser to /old-a/, which sends it back.' );
		$this->assertNull( $this->served_at( '/old-a/' ) );
		$this->assertSame(
			[
				'/old-a/' => Records::STATUS_CHAINED,
				'/p/'     => Records::STATUS_CHAINED,
			],
			$this->statuses_by_old()
		);
	}

	public function test_a_row_whose_target_is_another_redirect_can_t_be_sent(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		// Save the targets directly in the ledger, without the checks of the form.
		foreach ( [
			'old-a' => '/old-b/',
			'old-b' => '/old-a/',
			'old-c' => '/old-d/',
			'old-d' => 'https://example.net/',
		] as $from => $to ) {
			$holder = $this->page( 'holder-' . $from );
			$this->ledger->record( $holder, $from );
			$this->ledger->set_target( 'page', $from, $holder, str_starts_with( $to, '/' ) ? home_url( $to ) : $to, 0 );
		}
		wp_cache_flush();

		$this->assertSame(
			[
				'/old-a/' => Records::STATUS_CHAINED,
				'/old-b/' => Records::STATUS_CHAINED,
				'/old-c/' => Records::STATUS_CHAINED,
				'/old-d/' => Records::STATUS_ACTIVE,
			],
			$this->statuses_by_old()
		);
		$this->assertNull( $this->served_at( '/old-c/' ), 'The server agrees.' );
		$this->assertSame( 'https://example.net/', $this->served_at( '/old-d/' )['url'] ?? null );
	}

	public function test_on_a_site_in_a_subdirectory_a_url_outside_it_is_another_site(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$origin = untrailingslashit( home_url() );
		$home   = static fn(): string => $origin . '/blog';
		add_filter( 'pre_option_home', $home );
		$this->set_permalink_structure( '/%postname%/' );
		$this->ledger->record( $this->ids['team'], 'about' );
		$holder = $this->page( 'hx' );
		$this->ledger->record( $holder, 'old-x' );
		$outside = $origin . '/about/';

		$this->assertTrue( Server::is_here( $origin . '/blog/about/' ) );
		$this->assertTrue( Server::is_here( $origin . '/blog' ) );
		$this->assertFalse( Server::is_here( $outside ), 'Same host, outside this site’s home path: another site.' );
		$this->assertFalse( Server::is_here( $origin . '/blogger/' ) );
		$this->assertTrue( $this->records->save( Records::id( $holder, 'page', 'old-x' ), $outside, 0 ), 'Not this site’s /blog/about/.' );
		$this->assertSame( Records::STATUS_ACTIVE, $this->statuses_by_old()['/old-x/'] ?? null );
		$this->assertSame( 'kiln_hierarchy_guard_redirected', $this->records->save( Records::id( $holder, 'page', 'old-x' ), $origin . '/blog/about/', 0 )->get_error_code(), 'This site’s own old URL still is.' );
		remove_filter( 'pre_option_home', $home );
	}

	public function test_on_a_subdirectory_subsite_a_main_site_url_that_shares_a_recorded_path_saves_and_is_sent(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only: run with npm run test:php:multisite.' );
		}
		$main = home_url( '/company/about/' );
		$blog = self::factory()->blog->create( [ 'path' => '/sub/' ] );
		switch_to_blog( $blog );
		Post_Types::reset();
		$this->set_permalink_structure( '/%postname%/' );
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$ledger  = new Ledger();
		$records = new Records( $ledger );
		$team    = $this->page( 'team' );
		$holder  = $this->page( 'hx' );
		// The path on the subsite is the same as the path of a page on the main site.
		$ledger->record( $team, 'company/about' );
		$ledger->record( $holder, 'old-x' );
		wp_cache_flush();

		$saved = $records->save( Records::id( $holder, 'page', 'old-x' ), $main, 0 );
		$this->go_to( home_url( '/old-x/' ) );
		$sent = ( new Server( new Resolver( $ledger ) ) )->target_for_current_request();
		restore_current_blog();
		Post_Types::reset();

		$this->assertTrue( $saved, 'The main site’s ' . $main . ' is another site’s URL.' );
		$this->assertSame( $main, $sent['url'] ?? null );
	}

	/**
	 * Asserts that the home path is compared without case. Targets that lead back
	 * to the old URL are refused on save and never sent.
	 *
	 * @param Ledger  $ledger  Ledger of the site.
	 * @param Records $records Records of the site.
	 * @param string  $upper   Home URL with its path in uppercase, such as http://host/SUB.
	 * @param string  $other   Home URL with its path in mixed case, such as http://host/Sub.
	 */
	private function assert_the_home_path_is_read_in_any_case( Ledger $ledger, Records $records, string $upper, string $other ): void {
		$find = fn( int $holder, string $path ): array => $records->find( Records::id( $holder, 'page', $path ) );
		$a    = $this->page( 'ha' );
		$b    = $this->page( 'hb' );
		$c    = $this->page( 'hc' );
		$ledger->record( $a, 'old-a' );
		$ledger->record( $b, 'old-b' );
		$ledger->record( $c, 'old-c' );

		$this->assertSame( 'kiln_hierarchy_guard_own_url', $records->save( $find( $a, 'old-a' )['id'], $upper . '/old-a/', 0 )->get_error_code(), $upper . '/old-a/ is the old URL itself.' );
		$this->assertSame( 'kiln_hierarchy_guard_redirected', $records->save( $find( $b, 'old-b' )['id'], $other . '/old-c/', 0 )->get_error_code(), $other . '/old-c/ is another recorded old URL.' );

		// Save the targets directly in the ledger, without the checks of the form.
		$ledger->set_target( 'page', 'old-a', $a, $upper . '/old-a/', 0 );
		$ledger->set_target( 'page', 'old-b', $b, $other . '/old-c/', 0 );
		$ledger->set_target( 'page', 'old-c', $c, $upper . '/old-b/', 0 );
		wp_cache_flush();
		$rows     = $records->page( '', '', 1 )['rows'];
		$statuses = $records->statuses( $rows );
		$expected = [
			'old-a' => Records::STATUS_LOOP,
			'old-b' => Records::STATUS_CHAINED,
			'old-c' => Records::STATUS_CHAINED,
		];
		foreach ( $rows as $row ) {
			$this->assertSame( $expected[ $row['path'] ], $statuses[ $row['id'] ], $row['old'] . ' can’t be sent.' );
		}
		foreach ( [ home_url( '/old-a/' ), $upper . '/old-a/', home_url( '/old-b/' ), $other . '/old-c/', $upper . '/old-b/' ] as $request ) {
			$this->go_to( $request );
			$this->assertTrue( is_404(), 'Precondition: ' . $request . ' is a 404.' );
			$this->assertNull( ( new Server( new Resolver( $ledger ) ) )->target_for_current_request(), $request . ' sends nothing.' );
		}
	}

	public function test_on_a_site_in_a_subdirectory_its_home_path_is_read_in_any_case(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$origin = untrailingslashit( home_url() );
		$home   = static fn(): string => $origin . '/blog';
		add_filter( 'pre_option_home', $home );
		$this->set_permalink_structure( '/%postname%/' );

		$this->assertTrue( Server::is_here( $origin . '/BLOG/about/' ) );
		$this->assertSame( '/about/', \KilnHierarchyGuard\Paths::relative( $origin . '/Blog/about/' ) );
		$this->assert_the_home_path_is_read_in_any_case( $this->ledger, $this->records, $origin . '/BLOG', $origin . '/Blog' );
		remove_filter( 'pre_option_home', $home );
	}

	public function test_on_a_subdirectory_subsite_its_home_path_is_read_in_any_case(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only: run with npm run test:php:multisite.' );
		}
		$origin = untrailingslashit( home_url() );
		$blog   = self::factory()->blog->create( [ 'path' => '/sub/' ] );
		switch_to_blog( $blog );
		Post_Types::reset();
		$this->set_permalink_structure( '/%postname%/' );
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$ledger = new Ledger();
		try {
			$this->assert_the_home_path_is_read_in_any_case( $ledger, new Records( $ledger ), $origin . '/SUB', $origin . '/Sub' );
		} finally {
			restore_current_blog();
			Post_Types::reset();
		}
	}

	public function test_a_row_is_in_use_when_a_published_post_page_or_attachment_is_at_its_old_url(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->register_docs();
		$this->set_permalink_structure( '/%postname%/' );
		$this->page( 'faq' );
		self::factory()->post->create( [ 'post_name' => 'news' ] );
		self::factory()->post->create(
			[
				'post_name'   => 'soon',
				'post_status' => 'draft',
			]
		);
		self::factory()->attachment->create(
			[
				'post_name'      => 'photo',
				'post_title'     => 'photo',
				'post_parent'    => $this->ids['company'],
				'post_mime_type' => 'image/jpeg',
				'file'           => 'photo.jpg',
			]
		);
		self::factory()->post->create(
			[
				'post_type' => 'hg_docs',
				'post_name' => 'guide',
			]
		);
		foreach ( [ 'faq', 'news', 'soon', 'company/photo', 'docs/guide', 'crew' ] as $path ) {
			$this->ledger->record( $this->ids['team'], $path );
		}
		wp_cache_flush();

		$this->assertSame(
			[
				'/company/photo/' => Records::STATUS_IN_USE,
				'/crew/'          => Records::STATUS_ACTIVE,
				'/docs/guide/'    => Records::STATUS_IN_USE,
				'/faq/'           => Records::STATUS_IN_USE,
				'/news/'          => Records::STATUS_IN_USE,
				'/soon/'          => Records::STATUS_ACTIVE,
			],
			$this->statuses_by_old(),
			'A draft is not shown, so its row is not in use.'
		);
	}

	public function test_status_does_not_check_other_wordpress_urls(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		self::factory()->user->create( [ 'user_nicename' => 'realauthor' ] );
		$this->ledger->record( $this->ids['about'], 'author/realauthor' );

		$this->assertNull( $this->served_at( '/author/realauthor/' ), 'Precondition: the author archive is shown.' );
		$this->assertSame( [ '/author/realauthor/' => Records::STATUS_ACTIVE ], $this->statuses_by_old(), 'Only posts, pages and attachments at the old URL are checked: the stated limitation.' );
	}

	public function test_a_page_at_the_old_url_is_refused(): void {
		$this->ledger->record( $this->ids['about'], 'old-about' );
		$draft  = $this->page( 'old-about', 0, 'draft' );
		$record = $this->records->find( Records::id( $this->ids['about'], 'page', 'old-about' ) );

		$result = $this->records->save( $record['id'], get_permalink( $draft ), 0 );

		$this->assertSame( 'kiln_hierarchy_guard_same_path', $result->get_error_code() );
		$this->assertSame( 'That page is at /old-about/, so it needs no redirect.', $result->get_error_message() );
		$this->assertSame( [ 'old-about' ], $this->ledger->paths_for( $this->ids['about'] ) );
	}

	public function test_a_delete_says_whether_it_deleted_the_record_was_refused_or_found_it_gone(): void {
		$this->ledger->record( $this->ids['about'], 'old-about' );
		$this->ledger->record_root( 'page', 'archive' );
		$post   = $this->records->find( Records::id( $this->ids['about'], 'page', 'old-about' ) );
		$root   = $this->records->find( Records::id( 0, 'page', 'archive' ) );
		$refuse = static fn( $check, $object_id, $meta_key ) => str_starts_with( (string) $meta_key, Ledger::KEY_PREFIX ) ? false : $check;

		add_filter( 'delete_post_metadata', $refuse, 20, 3 );
		$refused = $this->records->delete( $post );
		remove_filter( 'delete_post_metadata', $refuse, 20 );
		$this->assertSame( Records::REFUSED, $refused, 'Another plugin refused it: the record is still there.' );
		$this->assertSame( [ 'old-about' ], $this->ledger->paths_for( $this->ids['about'] ) );

		$this->assertSame( Records::DELETED, $this->records->delete( $post ) );
		$this->assertSame( Records::GONE, $this->records->delete( $post ), 'Its entry was deleted since it was found.' );
		$this->assertSame( Records::DELETED, $this->records->delete( $root ) );
		$this->assertSame( Records::GONE, $this->records->delete( $root ), 'The root list no longer holds it.' );
		wp_delete_post( $this->ids['team'], true );
		$this->assertSame(
			Records::GONE,
			$this->records->delete(
				[
					'holder'    => $this->ids['team'],
					'post_type' => 'page',
					'path'      => 'old-team',
				]
			),
			'Its page was deleted for good.'
		);
		$this->assertSame( [ 'deleted', 'refused', 'gone' ], [ Records::DELETED, Records::REFUSED, Records::GONE ] );
	}

	public function test_delete_removes_the_record_and_its_override_and_the_old_url_is_a_404(): void {
		$this->ledger->record( $this->ids['about'], 'old-about' );
		$this->ledger->set_target( 'page', 'old-about', $this->ids['about'], '', 302 );
		$this->ledger->record_root( 'page', 'archive' );
		$this->ledger->set_target( 'page', 'archive', 0, 'https://example.org/', 0 );
		$resolver = new Resolver( $this->ledger );
		$this->assertNotNull( $resolver->resolve( 'page', 'old-about' ), 'Precondition: it redirects.' );
		$before = wp_cache_get_last_changed( Ledger::CACHE_GROUP );

		$this->assertSame( 'deleted', $this->records->delete( $this->records->find( Records::id( $this->ids['about'], 'page', 'old-about' ) ) ) );
		$this->assertSame( 'deleted', $this->records->delete( $this->records->find( Records::id( 0, 'page', 'archive' ) ) ) );

		$this->assertNotSame( $before, wp_cache_get_last_changed( Ledger::CACHE_GROUP ) );
		$this->assertSame( [], $this->ledger->paths_for( $this->ids['about'] ) );
		$this->assertFalse( metadata_exists( 'post', $this->ids['about'], Ledger::target_key( 'page', 'old-about' ) ) );
		$this->assertFalse( get_option( Root_List::TARGETS ) );
		$this->assertNull( $resolver->resolve( 'page', 'old-about' ) );
		$this->assertNull( $resolver->resolve( 'page', 'archive' ) );
	}

	public function test_each_row_shows_the_first_status_that_applies(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->page( 'news' );
		$draft   = $this->page( 'whats-on', 0, 'draft' );
		$private = $this->page( 'staff', 0, 'private' );
		$trashed = $this->page( 'gone' );
		// Record the entries directly, because creating a page deletes the records of its path.
		$this->ledger->record( $this->ids['about'], 'news' );
		$this->ledger->record( $draft, 'events' );
		$this->ledger->record( $private, 'people' );
		$this->ledger->record( $draft, 'events-feed' );
		$this->ledger->set_target( 'page', 'events-feed', $draft, 'https://example.org/feed/', 0 );
		$this->ledger->record( $trashed, 'old-gone' );
		$this->ledger->set_target( 'page', 'old-gone', $trashed, 'https://example.org/', 0 );
		wp_trash_post( $trashed );
		$this->ledger->record( $this->ids['team'], 'crew' );
		$this->ledger->record_root( 'page', 'archive' );

		$statuses = fn(): array => array_combine( array_column( $this->records->page( '', '', 1 )['rows'], 'old' ), $this->records->statuses( $this->records->page( '', '', 1 )['rows'] ) );

		$this->assertSame(
			[
				'/archive/'     => Records::STATUS_ACTIVE,
				'/crew/'        => Records::STATUS_ACTIVE,
				'/events-feed/' => Records::STATUS_ACTIVE,
				'/events/'      => Records::STATUS_UNPUBLISHED,
				'/news/'        => Records::STATUS_IN_USE,
				'/old-gone/'    => Records::STATUS_UNPUBLISHED,
				'/people/'      => Records::STATUS_UNPUBLISHED,
			],
			$statuses(),
			'A URL target on a draft is served; one whose page is in the Trash is not.'
		);

		update_option( Settings::OPTION, [ 'serve_redirects' => false ] );
		$this->assertSame(
			[
				'/archive/'     => Records::STATUS_OFF,
				'/crew/'        => Records::STATUS_OFF,
				'/events-feed/' => Records::STATUS_OFF,
				'/events/'      => Records::STATUS_UNPUBLISHED,
				'/news/'        => Records::STATUS_IN_USE,
				'/old-gone/'    => Records::STATUS_UNPUBLISHED,
				'/people/'      => Records::STATUS_UNPUBLISHED,
			],
			$statuses(),
			'Only a row that would be active says built-in redirects are off.'
		);
	}

	public function test_a_row_is_in_use_when_a_blog_post_is_shown_at_its_old_url(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->ledger->record( $this->ids['about'], 'news' );
		$this->ledger->record( $this->ids['team'], 'crew' );
		self::factory()->post->create( [ 'post_name' => 'news' ] );

		$this->assertNull( $this->served_at( '/news/' ), 'Precondition: the blog post is shown, so the server never runs.' );
		$this->assertSame(
			[
				'/crew/' => Records::STATUS_ACTIVE,
				'/news/' => Records::STATUS_IN_USE,
			],
			$this->statuses_by_old()
		);
	}



	public function test_an_old_url_deeper_than_the_segment_cap_never_reads_active(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->ledger->record( $this->ids['team'], 'a/b/c' );
		$this->ledger->record( $this->ids['history'], 'a/b' );
		add_filter( 'kiln_hierarchy_guard_max_segments', static fn(): int => 2 );

		$this->assertNull( $this->served_at( '/a/b/c/' ), 'Precondition: the server refuses it.' );
		$this->assertSame(
			[
				'/a/b/'   => Records::STATUS_ACTIVE,
				'/a/b/c/' => Records::STATUS_TOO_DEEP,
			],
			$this->statuses_by_old()
		);

		update_option( Settings::OPTION, [ 'serve_redirects' => false ] );
		$this->assertSame( Records::STATUS_TOO_DEEP, $this->statuses_by_old()['/a/b/c/'], 'Before built-in redirects are off: it can’t be sent even with them on.' );
	}

	public function test_a_url_target_at_its_own_old_url_never_reads_active(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->ledger->record( $this->ids['team'], 'old-crew' );
		// Save the target directly in the ledger, without the checks of the form.
		$this->ledger->set_target( 'page', 'old-crew', $this->ids['team'], home_url( '/old-crew/' ), 0 );

		$this->assertNull( $this->served_at( '/old-crew/' ), 'Precondition: the server refuses the loop.' );
		$this->assertSame( Records::STATUS_LOOP, $this->statuses_by_old()['/old-crew/'] );

		$this->ledger->record( $this->ids['history'], Paths::normalize( 'café' ) );
		foreach ( [ home_url( '/café/' ), home_url( '/caf%C3%A9/' ) ] as $url ) {
			$this->ledger->set_target( 'page', 'caf%c3%a9', $this->ids['history'], $url, 0 );
			$this->assertNull( $this->served_at( '/café/' ), $url . ': the server refuses the loop.' );
			$this->assertSame( Records::STATUS_LOOP, $this->statuses_by_old()['/café/'], $url );
		}
	}

	public function test_under_plain_permalinks_what_the_server_can_t_send_still_says_so(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->ledger->record( $this->ids['team'], 'a/b/c' );
		$this->ledger->record( $this->ids['team'], 'old-crew' );
		$this->ledger->set_target( 'page', 'old-crew', $this->ids['team'], home_url( '/old-crew/' ), 0 );
		$this->ledger->record( $this->ids['history'], 'story' );
		add_filter( 'kiln_hierarchy_guard_max_segments', static fn(): int => 2 );
		$this->set_permalink_structure( '' );

		$this->assertSame(
			[
				'/a/b/c/'    => Records::STATUS_TOO_DEEP,
				'/old-crew/' => Records::STATUS_LOOP,
				'/story/'    => Records::STATUS_PLAIN,
			],
			$this->statuses_by_old(),
			'Whether built-in redirects are on or off, and whatever the permalinks.'
		);
	}

	public function test_a_row_whose_holder_is_in_the_trash_is_unpublished_whatever_answers_its_old_url(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$gone = $this->page( 'gone' );
		$this->ledger->record( $gone, 'legacy/team' );
		$this->ledger->record( $this->ids['about'], 'legacy' );
		wp_trash_post( $gone );
		wp_cache_flush();

		$this->assertSame( home_url( '/company/about/team/' ), $this->served_at( '/legacy/team/' )['url'] ?? null, 'Precondition: the shorter prefix answers, legacy → company/about.' );
		$this->assertSame(
			[
				'/legacy/'      => Records::STATUS_ACTIVE,
				'/legacy/team/' => Records::STATUS_UNPUBLISHED,
			],
			$this->statuses_by_old(),
			'Its own target is why it is not served.'
		);
	}


	public function test_the_status_words_for_each_status(): void {
		$words = [
			Records::STATUS_ACTIVE      => 'Active',
			Records::STATUS_IN_USE      => 'Not active: a page uses this URL',
			Records::STATUS_UNPUBLISHED => 'Not active: the page it points to isn’t published',
			Records::STATUS_TOO_DEEP    => 'Not active: the URL has too many levels',
			Records::STATUS_LOOP        => 'Not active: it points back to its own old URL',
			Records::STATUS_CHAINED     => 'Not active: it points to another redirected URL',
			Records::STATUS_OFF         => 'Not active: built-in redirects are off',
			Records::STATUS_PLAIN       => 'Not active: permalinks are set to Plain',
		];
		foreach ( $words as $status => $label ) {
			$this->assertSame( $label, \KilnHierarchyGuard\Admin\Redirects_Table::status_label( $status ) );
		}
		$this->assertSame( array_keys( $words ), Records::STATUSES, 'Every status, in the order rows are checked for them.' );
	}

	public function test_every_status_constant_is_listed_and_labelled(): void {
		$declared = [];
		foreach ( ( new \ReflectionClass( Records::class ) )->getConstants() as $name => $value ) {
			if ( str_starts_with( $name, 'STATUS_' ) ) {
				$declared[] = $value;
			}
		}
		$this->assertSame( $declared, Records::STATUSES, 'A new STATUS_ constant joins the list.' );
		foreach ( Records::STATUSES as $status ) {
			$this->assertNotSame( '', \KilnHierarchyGuard\Admin\Redirects_Table::status_label( $status ), $status );
		}
	}

	public function test_a_status_the_table_has_no_words_for_fails_loudly_rather_than_showing_a_blank_cell(): void {
		$this->expectException( \UnhandledMatchError::class );
		\KilnHierarchyGuard\Admin\Redirects_Table::status_label( 'shadowed' );
	}


	public function test_a_page_entry_under_another_type_s_rewrite_base_reads_as_the_server_serves_it(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->register_docs();
		$this->set_permalink_structure( '/%postname%/' );
		$draft = $this->page( 'whats-on', 0, 'draft' );
		self::factory()->post->create(
			[
				'post_type' => 'hg_docs',
				'post_name' => 'guide',
			]
		);
		// The rewrite rule of the docs matches these old URLs.
		$this->ledger->record( $this->ids['about'], 'docs/old-guide' );
		$this->ledger->record( $draft, 'docs/old-draft' );
		$this->ledger->record( $this->ids['team'], 'docs/guide' );
		wp_cache_flush();

		$this->assertSame( home_url( '/company/about/' ), $this->served_at( '/docs/old-guide/' )['url'] ?? null, 'Precondition: no doc is there, so the server serves the page entry.' );
		$this->assertNull( $this->served_at( '/docs/old-draft/' ), 'Precondition: its page is a draft.' );
		$this->assertNull( $this->served_at( '/docs/guide/' ), 'Precondition: the doc is shown.' );
		$this->assertSame(
			[
				'/docs/guide/'     => Records::STATUS_IN_USE,
				'/docs/old-draft/' => Records::STATUS_UNPUBLISHED,
				'/docs/old-guide/' => Records::STATUS_ACTIVE,
			],
			$this->statuses_by_old()
		);
	}




	public function test_an_old_url_with_other_scripts_reads_and_searches_as_people_type_it(): void {
		$this->ledger->record( $this->ids['about'], Paths::normalize( 'café/équipe' ) );
		$this->assertSame( [ 'caf%c3%a9/%c3%a9quipe' ], $this->ledger->paths_for( $this->ids['about'] ), 'Precondition: stored percent-encoded.' );

		$this->assertSame( [ '/café/équipe/' ], array_values( self::olds( $this->records->page( '', '', 1 ) ) ) );
		$this->assertSame( [ '/café/équipe/' ], array_values( self::olds( $this->records->page( '', 'café', 1 ) ) ) );
		$this->assertSame( [ '/café/équipe/' ], array_values( self::olds( $this->records->page( '', home_url( '/café/équipe/' ), 1 ) ) ), 'A full URL, as pasted from the browser.' );

		for ( $i = 1; $i <= 3; $i++ ) {
			$this->ledger->record( $this->ids['team'], 'other-' . $i );
		}
		$cap = static fn(): int => 1;
		add_filter( 'kiln_hierarchy_guard_count_cap', $cap );
		$this->assertContains( '/café/équipe/', array_values( self::olds( $this->records->page( '', home_url( '/café/équipe/' ), 1 ) ) ), 'Past the cap too.' );
		remove_filter( 'kiln_hierarchy_guard_count_cap', $cap );
	}

	public function test_a_percent_encoded_path_searches_as_the_same_text_as_a_full_url_does(): void {
		$this->ledger->record( $this->ids['about'], Paths::normalize( 'café' ) );
		$this->ledger->record( $this->ids['team'], Paths::normalize( 'café/équipe' ) );
		$this->ledger->record( $this->ids['history'], 'other' );
		$both = [ '/café/', '/café/équipe/' ];

		$this->assertSame( $both, array_values( self::olds( $this->records->page( '', home_url( '/caf%C3%A9/' ), 1 ) ) ), 'Precondition: a full URL.' );
		$this->assertSame( $both, array_values( self::olds( $this->records->page( '', '/caf%C3%A9/', 1 ) ) ), 'A path, as server logs show it.' );
		$this->assertSame( $both, array_values( self::olds( $this->records->page( '', 'caf%c3%a9', 1 ) ) ), 'A segment.' );
		$this->assertSame( $both, array_values( self::olds( $this->records->page( '', '/café/', 1 ) ) ) );
	}

	public function test_a_custom_type_s_record_reads_too_deep_exactly_where_the_server_stops_counting_its_rewrite_prefix(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->register_docs();
		$this->set_permalink_structure( '/%postname%/' );
		$guide = self::factory()->post->create(
			[
				'post_type' => 'hg_docs',
				'post_name' => 'guide',
			]
		);
		self::factory()->post->create(
			[
				'post_type' => 'hg_docs',
				'post_name' => 'solo',
			]
		);
		$this->ledger->record( $guide, 'a/b' );
		$this->ledger->record( $guide, 'a/b/c' );
		$this->ledger->record_root( 'hg_docs', 'x' );
		$this->ledger->record_root( 'hg_docs', 'x/y' );
		add_filter( 'kiln_hierarchy_guard_max_segments', static fn(): int => 3 );
		wp_cache_flush();

		$this->assertSame( home_url( '/docs/guide/' ), $this->served_at( '/docs/a/b/' )['url'] ?? null, 'Precondition: docs/a/b is three segments, at the cap.' );
		$this->assertNull( $this->served_at( '/docs/a/b/c/' ), 'Precondition: four.' );
		$this->assertSame( home_url( '/docs/solo/' ), $this->served_at( '/docs/x/solo/' )['url'] ?? null, 'Precondition: three.' );
		$this->assertNull( $this->served_at( '/docs/x/y/solo/' ), 'Precondition: four.' );
		$this->assertSame(
			[
				'/docs/a/b/'   => Records::STATUS_ACTIVE,
				'/docs/a/b/c/' => Records::STATUS_TOO_DEEP,
				'/docs/x/'     => Records::STATUS_ACTIVE,
				'/docs/x/y/'   => Records::STATUS_TOO_DEEP,
			],
			$this->statuses_by_old()
		);
	}

	public function test_under_plain_permalinks_a_custom_type_s_depth_still_counts_its_rewrite_slug(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->register_docs();
		$guide = self::factory()->post->create(
			[
				'post_type' => 'hg_docs',
				'post_name' => 'guide',
			]
		);
		$this->ledger->record( $guide, 'a/b' );
		$this->ledger->record( $guide, 'a/b/c' );
		add_filter( 'kiln_hierarchy_guard_max_segments', static fn(): int => 3 );
		$this->set_permalink_structure( '' );

		$this->assertSame(
			[
				'/docs/a/b/'   => Records::STATUS_PLAIN,
				'/docs/a/b/c/' => Records::STATUS_TOO_DEEP,
			],
			$this->statuses_by_old(),
			'docs/a/b/c is four segments, one past the cap, as it would be with pretty permalinks.'
		);
	}

	public function test_a_top_level_entry_at_the_segment_cap_never_reads_active(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->page( 'solo' );
		$this->ledger->record_root( 'page', 'old/parent' );
		$this->ledger->record_root( 'page', 'shallow' );
		add_filter( 'kiln_hierarchy_guard_max_segments', static fn(): int => 2 );

		$this->assertNull( $this->served_at( '/old/parent/solo/' ), 'Precondition: the URLs under it have three segments, past the cap.' );
		$this->assertSame( home_url( '/solo/' ), $this->served_at( '/shallow/solo/' )['url'] ?? null );
		$this->assertSame(
			[
				'/old/parent/' => Records::STATUS_TOO_DEEP,
				'/shallow/'    => Records::STATUS_ACTIVE,
			],
			$this->statuses_by_old()
		);
	}

	public function test_under_plain_permalinks_no_row_reads_active(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->ledger->record( $this->ids['about'], 'old-about' );
		$this->set_permalink_structure( '' );

		$rows = $this->records->page( '', '', 1 )['rows'];

		$this->assertSame( [ '/old-about/' ], array_column( $rows, 'old' ) );
		$this->assertSame( [ Records::STATUS_PLAIN ], array_values( $this->records->statuses( $rows ) ), 'The server serves nothing without pretty permalinks.' );

		update_option( Settings::OPTION, [ 'serve_redirects' => false ] );
		$this->assertSame( [ Records::STATUS_OFF ], array_values( $this->records->statuses( $rows ) ), 'With built-in redirects off too, the switch is the first reason.' );
	}

	public function test_a_page_url_pasted_without_its_slash_or_with_a_query_or_fragment_still_moves_the_record(): void {
		$record = function (): array {
			return $this->records->find( Records::id( $this->ledger->find( 'page', 'old-about' ), 'page', 'old-about' ) );
		};
		$this->ledger->record( $this->ids['about'], 'old-about' );

		$this->assertTrue( $this->records->save( $record()['id'], untrailingslashit( get_permalink( $this->ids['history'] ) ), 0 ) );
		$this->assertSame( $this->ids['history'], $this->ledger->find( 'page', 'old-about' ) );

		$this->assertTrue( $this->records->save( $record()['id'], get_permalink( $this->ids['team'] ) . '?ref=menu', 0 ) );
		$this->assertSame( $this->ids['team'], $this->ledger->find( 'page', 'old-about' ) );

		$this->assertTrue( $this->records->save( $record()['id'], get_permalink( $this->ids['company'] ) . '#contact', 0 ) );
		$this->assertSame( $this->ids['company'], $this->ledger->find( 'page', 'old-about' ) );
		$this->assertNull( $this->ledger->target( 'page', 'old-about', $this->ids['company'] ), 'A page target, with no URL kept.' );
	}

	public function test_a_full_url_search_finds_any_record_at_that_exact_url_whatever_the_newest_list_holds(): void {
		// Add the meta directly, so that the entry isn't on the list of newest records.
		Meta_Guard::writing( fn() => add_post_meta( $this->ids['about'], Ledger::key( 'page', 'not-listed' ), 'not-listed', true ) );
		$this->ledger->record_root( 'page', 'archive' );
		$this->assertSame( [ '/archive/' ], array_values( self::olds( $this->records->page( '', '', 1 ) ) ), 'Precondition: only the root list is listed.' );
		$this->assertFalse( $this->records->page( '', '', 1 )['capped'] );

		$this->assertSame( [ '/not-listed/' ], array_values( self::olds( $this->records->page( '', home_url( '/not-listed/' ), 1 ) ) ) );
		$this->assertSame( [ '/not-listed/' ], array_values( self::olds( $this->records->page( '', '/not-listed/', 1 ) ) ), 'A path works as well.' );
		$this->assertSame( [ '/archive/' ], array_values( self::olds( $this->records->page( '', home_url( '/archive/' ), 1 ) ) ), 'A root-list entry by its full URL.' );
	}

	public function test_an_id_on_the_newest_list_whose_row_is_gone_is_skipped(): void {
		global $wpdb;
		$this->ledger->record( $this->ids['about'], 'old-about' );
		$this->ledger->record( $this->ids['about'], 'old-gone' );
		$this->ledger->record( $this->ids['team'], 'crew' );
		// Delete the row without its hooks, so that its ID stays on the list.
		$wpdb->delete(
			$wpdb->postmeta,
			[
				'post_id'  => $this->ids['about'],
				'meta_key' => Ledger::key( 'page', 'old-gone' ),
			]
		);
		wp_cache_flush();

		$page = $this->records->page( '', '', 1 );

		$this->assertSame( [ '/crew/', '/old-about/' ], array_values( self::olds( $page ) ) );
		$this->assertSame( 2, $page['total'] );
	}

	public function test_a_url_target_on_a_holder_under_a_trashed_parent_is_served_and_only_a_trashed_holder_is_not(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->ledger->record( $this->ids['team'], 'crew' );
		$this->ledger->set_target( 'page', 'crew', $this->ids['team'], 'https://example.org/crew/', 0 );
		$this->ledger->record( $this->ids['history'], 'story' );
		$this->ledger->set_target( 'page', 'story', $this->ids['history'], 'https://example.org/story/', 0 );
		$this->ledger->record( $this->ids['leadership'], 'bosses' );
		$statuses = fn(): array => array_combine( array_column( $this->records->page( '', '', 1 )['rows'], 'old' ), $this->records->statuses( $this->records->page( '', '', 1 )['rows'] ) );

		// The subpages stay under the trashed parent.
		wp_trash_post( $this->ids['about'] );
		wp_cache_flush();
		$this->assertSame(
			[
				'/bosses/' => Records::STATUS_UNPUBLISHED,
				'/crew/'   => Records::STATUS_ACTIVE,
				'/story/'  => Records::STATUS_ACTIVE,
			],
			$statuses(),
			'A URL target is served under a trashed parent; a page target there is not.'
		);
		$this->assertNotNull( ( new Resolver( $this->ledger ) )->resolve( 'page', 'crew' ), 'Rules agree: it is served.' );

		wp_trash_post( $this->ids['history'] );
		wp_cache_flush();
		$this->assertSame( Records::STATUS_UNPUBLISHED, $statuses()['/story/'], 'A holder in the Trash is not served.' );
	}

	public function test_a_failed_write_of_a_root_entry_is_refused(): void {
		add_filter( 'wp_trigger_error_trigger_error', '__return_false' );
		$this->ledger->record_root( 'page', 'archive' );
		$record = $this->records->find( Records::id( 0, 'page', 'archive' ) );
		$writes = static fn( string $query ): bool => ! str_starts_with( $query, 'SELECT' ) && ( str_contains( $query, "'" . Root_List::OPTION . "'" ) || str_contains( $query, "'" . Root_List::TARGETS . "'" ) );

		$this->assertFalse( Harness::while_failing( $writes, fn(): bool => $this->ledger->set_target( 'page', 'archive', 0, 'https://example.org/', 302 ) ) );
		$this->assertSame( Records::REFUSED, Harness::while_failing( $writes, fn(): string => $this->records->delete( $record ) ) );
		$this->assertSame( Records::DELETED, $this->records->delete( $record ), 'The entry was still there.' );
	}
}
