<?php
/**
 * Tests for the list of all redirects.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Read_Failed;
use KilnHierarchyGuard\Redirects\All_Pairs;
use KilnHierarchyGuard\Redirects\Records;
use KilnHierarchyGuard\Redirects\Resolver;
use KilnHierarchyGuard\Redirects\Server;
use KilnHierarchyGuard\Root_List;
use KilnHierarchyGuard\Settings;
use WP_UnitTestCase;

/**
 * Compares the list with requests for the old URLs while Hierarchy Guard
 * redirects.
 *
 * @covers \KilnHierarchyGuard\Redirects\All_Pairs
 */
final class AllPairsTest extends WP_UnitTestCase {

	use Trash_Fixtures;

	private Ledger $ledger;

	private Records $records;

	/**
	 * Page IDs, keyed by slug.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	/**
	 * Rewrite rules before the test.
	 *
	 * @var array<string,string>
	 */
	private array $rules_top;

	public function set_up(): void {
		parent::set_up();
		$this->rules_top = $GLOBALS['wp_rewrite']->extra_rules_top;
		update_option( Settings::OPTION, [ 'mode' => Settings::MODE_REDIRECT ] );
		delete_option( Root_List::OPTION );
		delete_option( Root_List::TARGETS );
		Post_Types::reset();
		Harness::new_request();
		$this->set_permalink_structure( '/%postname%/' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->ledger  = new Ledger();
		$this->records = new Records( $this->ledger );
		$this->ids     = $this->make_tree();
	}

	public function tear_down(): void {
		// Flushed rules of a post type remain after it is unregistered.
		$GLOBALS['wp_rewrite']->extra_rules_top = $this->rules_top;
		unregister_post_type( 'hg_docs' );
		Post_Types::reset();
		$this->set_permalink_structure( '' );
		// Core's list query parses the last requested URL.
		$this->go_to( home_url( '/' ) );
		parent::tear_down();
	}

	/**
	 * Saves a page with new values.
	 *
	 * @param string              $slug   Key in $ids.
	 * @param array<string,mixed> $values Post fields.
	 */
	private function save( string $slug, array $values ): void {
		Harness::new_request();
		wp_update_post( [ 'ID' => $this->ids[ $slug ] ] + $values );
		Harness::new_request();
	}

	/**
	 * Returns the list as lines of old URL, target and status code.
	 *
	 * @param All_Pairs|null $all The list, or null for a new one with the default limits.
	 * @return string[]
	 */
	private function lines( ?All_Pairs $all = null ): array {
		$out = [];
		foreach ( ( $all ?? new All_Pairs() )->batches() as $pairs ) {
			foreach ( $pairs as $pair ) {
				$out[] = $pair['old'] . ' ' . $pair['new'] . ' ' . ( $pair['temporary'] ? 302 : 301 );
			}
		}
		return $out;
	}

	/**
	 * Requests an old URL and returns the redirect as a line like those of lines(),
	 * or an empty string.
	 *
	 * @param string $old Old URL, relative to the home URL.
	 * @return string
	 */
	private function answer( string $old ): string {
		$this->go_to( home_url( $old ) );
		$sent = ( new Server( new Resolver( new Ledger() ) ) )->target_for_current_request();
		if ( null === $sent ) {
			return '';
		}
		$to = str_starts_with( $sent['url'], home_url( '/' ) ) ? Paths::relative( $sent['url'] ) : $sent['url'];
		return $old . ' ' . $to . ' ' . $sent['status'];
	}

	/**
	 * Checks that the list has exactly the redirects of the given old URLs, and that
	 * the server sends each of its lines.
	 *
	 * @param string[] $urls Old URLs, whether or not they redirect.
	 * @return string[] The lines.
	 */
	private function assert_lists_what_is_served( array $urls ): array {
		$lines  = $this->lines();
		$served = array_values( array_filter( array_map( [ $this, 'answer' ], $urls ) ) );
		$this->assertEqualsCanonicalizing( $served, $lines );
		return $lines;
	}

	public function test_the_list_has_the_redirects_that_the_server_sends(): void {
		$office = $this->page( 'office' );
		$rooms  = $this->page( 'rooms', $office );
		$this->page( 'garden', $rooms );
		$this->ids += [
			'office'  => $office,
			'rooms'   => $rooms,
			'gone'    => $this->page( 'gone' ),
			'draft'   => $this->page( 'draft' ),
			'taken'   => $this->page( 'taken' ),
			'coded'   => $this->page( 'coded' ),
			'outside' => $this->page( 'outside' ),
			'below'   => $this->page( 'below' ),
		];
		$this->page( 'kept', $this->ids['below'] );
		$urls = [];
		foreach ( [ 'office', 'rooms', 'gone', 'draft', 'taken', 'coded', 'outside' ] as $slug ) {
			$urls[] = Paths::relative( (string) get_permalink( $this->ids[ $slug ] ) );
		}
		$urls = array_merge( $urls, [ '/office/rooms/garden/', '/below/', '/below/kept/' ] );

		// Two records of one page.
		foreach ( [ 'offices', 'studio' ] as $name ) {
			$this->save( 'office', [ 'post_name' => $name ] );
			$urls = array_merge( $urls, [ "/{$name}/", "/{$name}/rooms/", "/{$name}/rooms/garden/" ] );
		}
		// A page that leaves its renamed parent.
		$this->save( 'rooms', [ 'post_parent' => $this->ids['company'] ] );
		// A page in the Trash, a draft, and a new page at an old URL.
		$this->save( 'gone', [ 'post_name' => 'gone-now' ] );
		wp_trash_post( $this->ids['gone'] );
		$this->save( 'draft', [ 'post_name' => 'draft-now' ] );
		$this->save( 'draft', [ 'post_status' => 'draft' ] );
		$this->save( 'taken', [ 'post_name' => 'taken-now' ] );
		$this->page( 'taken' );
		$urls = array_merge( $urls, [ '/gone-now/', '/draft-now/' ] );
		// Another code, another target, and another page as the target.
		$this->save( 'coded', [ 'post_name' => 'coded-now' ] );
		$this->assertTrue( $this->records->save( Records::id( $this->ids['coded'], 'page', 'coded' ), '', 302 ) );
		$this->save( 'outside', [ 'post_name' => 'outside-now' ] );
		$this->assertTrue( $this->records->save( Records::id( $this->ids['outside'], 'page', 'outside' ), 'https://example.org/new/?a=b', 301 ) );
		$this->save( 'team', [ 'post_name' => 'crew' ] );
		$this->assertTrue( $this->records->save( Records::id( $this->ids['team'], 'page', 'company/about/team' ), (string) get_permalink( $this->ids['history'] ), null ) );
		$urls = array_merge( $urls, [ '/company/about/team/', '/company/about/team/leadership/' ] );
		// A trashed page whose subpage moved up.
		wp_trash_post( $this->ids['about'] );
		Harness::new_request();
		$urls = array_merge( $urls, [ '/company/about/', '/company/about/crew/', '/company/about/crew/leadership/', '/company/about/history/' ] );
		// The record of the trashed page is on its parent, so it applies to all subpages there.
		$urls = array_merge( $urls, [ '/company/about/rooms/', '/company/about/rooms/garden/' ] );

		$lines = $this->assert_lists_what_is_served( $urls );

		$this->assertSame(
			[
				'/company/about/history/ /company/history/ 302',
				'/company/about/rooms/ /company/rooms/ 302',
				'/company/about/rooms/garden/ /company/rooms/garden/ 302',
				'/company/about/crew/ /company/crew/ 302',
				'/company/about/crew/leadership/ /company/crew/leadership/ 302',
				'/company/about/team/ /company/history/ 302',
				'/outside/ https://example.org/new/?a=b 301',
				'/coded/ /coded-now/ 302',
				'/studio/rooms/ /company/rooms/ 301',
				'/studio/rooms/garden/ /company/rooms/garden/ 301',
				'/offices/ /studio/ 301',
				'/office/ /studio/ 301',
				'/offices/rooms/ /company/rooms/ 301',
				'/offices/rooms/garden/ /company/rooms/garden/ 301',
				'/office/rooms/ /company/rooms/ 301',
				'/office/rooms/garden/ /company/rooms/garden/ 301',
			],
			$lines,
			'The newest records come first, and URLs that need two of them come after all records.'
		);
	}

	public function test_the_list_is_the_same_in_every_mode(): void {
		$this->save( 'company', [ 'post_name' => 'firm' ] );
		$lines = $this->lines();
		$this->assertCount( 5, $lines );
		foreach ( Settings::MODES as $mode ) {
			update_option( Settings::OPTION, [ 'mode' => $mode ] );
			$this->assertSame( $lines, $this->lines(), $mode );
		}
	}

	public function test_a_page_with_more_subpages_than_a_count_reports_lists_them_all(): void {
		$this->save( 'company', [ 'post_name' => 'firm' ] );
		$this->save( 'company', [ 'post_name' => 'business' ] );
		$cap   = static fn(): int => 1;
		add_filter( 'kiln_hierarchy_guard_count_cap', $cap );
		$lines = $this->lines();
		remove_filter( 'kiln_hierarchy_guard_count_cap', $cap );

		$this->assertCount( 10, $lines );
		$this->assertContains( '/company/about/team/leadership/ /business/about/team/leadership/ 301', $lines );
		$this->assertContains( '/firm/about/team/leadership/ /business/about/team/leadership/ 301', $lines );
	}

	public function test_an_old_url_with_records_in_two_batches_is_listed_once(): void {
		$this->ledger->record( $this->ids['company'], 'shared' );
		$this->ledger->record( $this->ids['company'], 'other' );
		$this->ledger->record( $this->ids['about'], 'shared' );
		$this->ledger->record( $this->ids['team'], 'shared/team' );

		foreach ( [ 1, 2, 3, All_Pairs::BATCH ] as $batch ) {
			$lines = $this->lines( new All_Pairs( All_Pairs::MAX, $batch ) );
			$olds  = array_map( static fn( string $line ): string => (string) strtok( $line, ' ' ), $lines );
			$this->assertSame( array_unique( $olds ), $olds, "Batches of {$batch}." );
			$this->assertSame( $lines, array_map( [ $this, 'answer' ], $olds ) );
			$this->assertContains( '/shared/ /company/about/ 301', $lines, 'The server uses the newest record.' );
			$this->assertSame( $this->lines(), $lines );
		}
	}

	public function test_the_list_stops_at_its_maximum(): void {
		$this->save( 'company', [ 'post_name' => 'firm' ] );
		$all = $this->lines();
		foreach ( [ 1, 3, 5 ] as $max ) {
			$this->assertSame( array_slice( $all, 0, $max ), $this->lines( new All_Pairs( $max ) ) );
		}
	}

	public function test_a_record_without_a_page_is_combined_with_the_pages_and_comes_last(): void {
		$this->ledger->record_root( 'page', 'first' );
		$this->ledger->record_root( 'page', 'second' );
		$this->ledger->record( $this->ids['team'], 'crew' );

		$lines = $this->lines();

		$this->assertSame(
			[
				'/crew/ /company/about/team/ 301',
				'/crew/leadership/ /company/about/team/leadership/ 301',
				'/second/company/ /company/ 301',
				'/second/company/about/ /company/about/ 301',
			],
			array_slice( $lines, 0, 4 )
		);
		$this->assertContains( '/first/company/about/team/leadership/ /company/about/team/leadership/ 301', $lines );
		$this->assertContains( '/first/crew/leadership/ /company/about/team/leadership/ 301', $lines, 'A subpage that became a top-level page and was then moved.' );
		$this->assertCount( 2 + 2 * 5 + 2 * 2, $lines );
		foreach ( $lines as $line ) {
			$this->assertSame( $line, $this->answer( (string) strtok( $line, ' ' ) ) );
		}
		$this->assertSame( '', $this->answer( '/first/' ), 'The old URL itself has no redirect.' );
	}

	public function test_a_record_without_a_page_but_with_a_custom_url_lists_only_its_own_url(): void {
		$this->ledger->record_root( 'page', 'first' );
		$this->assertTrue( $this->records->save( Records::id( 0, 'page', 'first' ), 'https://example.org/', null ) );

		$this->assertSame( [ '/first/ https://example.org/ 301' ], $this->assert_lists_what_is_served( [ '/first/', '/first/company/' ] ) );
	}

	public function test_a_custom_url_that_would_cause_a_loop_is_not_listed(): void {
		$this->ledger->record( $this->ids['team'], 'crew' );
		$this->assertTrue( $this->records->save( Records::id( $this->ids['team'], 'page', 'crew' ), home_url( '/staff/' ), null ) );
		$this->assertSame( [ '/crew/ ' . home_url( '/staff/' ) . ' 301' ], $this->lines() );

		$this->ledger->record( $this->ids['history'], 'staff' );

		$this->assertSame( '', $this->answer( '/crew/' ), 'Its target is now an old URL too.' );
		$this->assertSame( [ '/staff/ /company/about/history/ 301' ], $this->assert_lists_what_is_served( [ '/crew/', '/staff/' ] ) );
	}

	public function test_every_supported_post_type_is_listed_with_its_prefix(): void {
		register_post_type(
			'hg_docs',
			[
				'public'       => true,
				'hierarchical' => true,
				'rewrite'      => [ 'slug' => 'docs' ],
			]
		);
		Post_Types::reset();
		$GLOBALS['wp_rewrite']->flush_rules();
		$doc = self::factory()->post->create(
			[
				'post_type' => 'hg_docs',
				'post_name' => 'manual',
			]
		);
		$this->ledger->record( $doc, 'crew' );
		$this->ledger->record( $this->ids['team'], 'crew' );
		$this->ledger->record( $this->ids['history'], 'docs/past' );

		$this->assertSame(
			[
				'/docs/past/ /company/about/history/ 301',
				'/crew/ /company/about/team/ 301',
				'/crew/leadership/ /company/about/team/leadership/ 301',
				'/docs/crew/ /docs/manual/ 301',
			],
			$this->assert_lists_what_is_served( [ '/docs/crew/', '/crew/', '/crew/leadership/', '/docs/past/' ] )
		);

		update_option( Settings::OPTION, [ 'post_types' => [ 'hg_docs' ] ] );
		$this->assertSame( [ '/docs/crew/ /docs/manual/ 301' ], $this->lines(), 'Post types that aren’t selected are left out.' );
	}

	public function test_old_urls_shared_by_many_posts_are_all_listed(): void {
		$count = \KilnHierarchyGuard\Redirects\Batch_Resolver::FALLBACKS + 5;
		$urls  = [];
		for ( $i = 1; $i <= $count; $i++ ) {
			$page = $this->page( "target-{$i}" );
			$this->ledger->record( $page, "old-{$i}" );
			// Drafts can share a path.
			$this->page( 'same', $page, 'draft' );
			$this->page( 'same', $page, 'draft' );
			$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, [ 'post_name' => 'same' ], [ 'post_parent' => $page ] );
			$one = $this->page( "kid-{$i}", $page );
			$GLOBALS['wpdb']->update(
				$GLOBALS['wpdb']->posts,
				[
					'post_name'   => 'same',
					'post_status' => 'publish',
				],
				[ 'ID' => $one ]
			);
			$urls = array_merge( $urls, [ "/old-{$i}/", "/old-{$i}/same/" ] );
		}
		wp_cache_flush();

		$this->assert_lists_what_is_served( $urls );
	}

	public function test_with_plain_permalinks_the_list_is_empty(): void {
		$this->ledger->record( $this->ids['team'], 'crew' );
		$this->set_permalink_structure( '' );

		$this->assertSame( [], $this->lines() );
	}

	public function test_a_failed_query_never_shortens_the_list(): void {
		$this->ledger->record( $this->ids['company'], 'firm' );
		$this->ledger->record( $this->ids['leadership'], 'company/board' );
		$this->ledger->record( $this->ids['history'], 'past' );
		$this->ledger->record_root( 'page', 'first' );
		$lines   = $this->lines();
		$tables  = [ $GLOBALS['wpdb']->posts, $GLOBALS['wpdb']->postmeta ];
		$stopped = 0;
		$n       = 0;
		$seen    = 0;
		do {
			wp_cache_flush();
			$seen  = 0;
			$fails = static function ( string $query ) use ( &$seen, $n, $tables ): bool {
				return str_replace( $tables, '', $query ) !== $query && $seen++ === $n;
			};
			$got   = Harness::while_failing(
				$fails,
				function (): ?array {
					try {
						return $this->lines();
					} catch ( Read_Failed ) {
						return null;
					}
				}
			);
			if ( null === $got ) {
				++$stopped;
			} else {
				$this->assertSame( $lines, $got, "Query {$n}." );
			}
			++$n;
		} while ( $seen >= $n );
		$this->assertGreaterThan( 10, $stopped );
	}

	public function test_a_site_of_a_network_lists_only_its_own_redirects(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs a network.' );
		}
		$this->ledger->record( $this->ids['team'], 'crew' );
		switch_to_blog( self::factory()->blog->create() );
		$this->set_permalink_structure( '/%postname%/' );
		$page = $this->page( 'here' );
		$this->ledger->record( $page, 'was-here' );
		$there = $this->lines();
		restore_current_blog();
		$this->set_permalink_structure( '/%postname%/' );

		$this->assertSame( [ '/was-here/ /here/ 301' ], $there );
		$this->assertSame( [ '/crew/ /company/about/team/ 301', '/crew/leadership/ /company/about/team/leadership/ 301' ], $this->lines() );
	}
}
