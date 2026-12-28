<?php
/**
 * Tests for resolving a batch of old paths.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Read_Failed;
use KilnHierarchyGuard\Redirects\Batch_Resolver;
use KilnHierarchyGuard\Redirects\Prefetched_View;
use KilnHierarchyGuard\Redirects\Rules;
use KilnHierarchyGuard\Root_List;
use InvalidArgumentException;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Redirects\Prefetched_View
 * @covers \KilnHierarchyGuard\Redirects\Batch_Resolver
 * @covers \KilnHierarchyGuard\Redirects\Rules
 */
final class BatchResolverTest extends WP_UnitTestCase {

	public function test_a_view_answers_for_its_own_type_only(): void {
		$facts = [];
		$view  = new Prefetched_View( 'page', $facts );

		$this->expectException( InvalidArgumentException::class );
		$view->find( 'hg_docs', 'company' );
	}

	public function test_a_view_s_read_of_the_root_list_that_fails_is_thrown(): void {
		( new Ledger() )->record_root( 'page', 'old' );
		$facts = [
			'old' => [
				'live'    => 0,
				'held'    => false,
				'newest'  => false,
				'trashed' => [],
			],
		];
		foreach ( [
			'the root list' => Root_List::OPTION,
			'its overrides' => Root_List::TARGETS,
		] as $what => $option ) {
			wp_cache_delete( $option, 'options' );
			$view   = new Prefetched_View( 'page', $facts );
			$thrown = false;
			try {
				Harness::while_failing(
					static fn( string $query ): bool => str_contains( $query, "option_name = '" . $option . "'" ),
					static fn(): array => [ $view->find( 'page', 'old' ), $view->target( 'page', 'old', Rules::ROOT ) ]
				);
			} catch ( Read_Failed ) {
				$thrown = true;
			}
			$this->assertTrue( $thrown, $what . ': not read as none, which the list would keep.' );
		}
	}

	public function test_a_view_reads_the_root_list_once_for_all_its_prefixes(): void {
		$ledger = new Ledger();
		$ledger->record_root( 'page', 'old' );
		$ledger->record_root( 'page', 'old/a/b' );
		wp_cache_delete( Root_List::OPTION, 'options' );
		$reads = 0;
		$count = static function ( string $query ) use ( &$reads ): string {
			$reads += (int) str_contains( $query, "option_name = '" . Root_List::OPTION . "'" );
			return $query;
		};
		add_filter( 'query', $count );
		$none  = [
			'live'    => 0,
			'held'    => false,
			'newest'  => false,
			'trashed' => [],
		];
		$facts = [
			'old'       => $none,
			'old/a'     => $none,
			'old/a/b'   => $none,
			'old/a/b/c' => $none,
		];
		$view  = new Prefetched_View( 'page', $facts );

		$found = array_map( static fn( string $prefix ): ?int => $view->find( 'page', $prefix ), array_keys( $facts ) );
		remove_filter( 'query', $count );

		$this->assertSame( [ Rules::ROOT, null, Rules::ROOT, null ], $found );
		$this->assertSame( 1, $reads );
	}

	/**
	 * Runs first_around() with one post type before and one after the current type.
	 *
	 * @param int $before Result of the type before.
	 * @param int $own    Result of the current type.
	 * @return array{0:int,1:array{0:string,1:string}|null} The result and the candidate that decides it.
	 */
	private function around( int $before, int $own ): array {
		$method = new \ReflectionMethod( Batch_Resolver::class, 'first_around' );
		Harness::open( $method );
		$by   = null;
		$args = [
			[ [ [ 'hg_api', 'x' ] ], true, [ [ 'page', 'docs/api/x' ] ] ],
			[
				'hg_api' => [ 'x' => $before ],
				'page'   => [ 'docs/api/x' => 42 ],
			],
			$own,
			&$by,
		];
		return [ $method->invokeArgs( null, $args ), $by ];
	}

	public function test_a_type_tried_after_this_one_answers_only_where_none_before_it_may_and_its_own_leads_nowhere(): void {
		$this->assertSame(
			[
				'nothing before, own nowhere' => [ 42, [ 'page', 'docs/api/x' ] ],
				'nothing before, own a page'  => [ 7, null ],
				'one before may'              => [ 0, [ 'hg_api', 'x' ] ],
				'one before leads to a post'  => [ 9, [ 'hg_api', 'x' ] ],
				'one before leads to a URL'   => [ Batch_Resolver::URL, [ 'hg_api', 'x' ] ],
				'nothing before, own a URL'   => [ Batch_Resolver::URL, null ],
			],
			[
				'nothing before, own nowhere' => $this->around( 0, 0 ),
				'nothing before, own a page'  => $this->around( 0, 7 ),
				'one before may'              => $this->around( Batch_Resolver::UNKNOWN, 0 ),
				'one before leads to a post'  => $this->around( 9, 0 ),
				'one before leads to a URL'   => $this->around( Batch_Resolver::URL, 0 ),
				'nothing before, own a URL'   => $this->around( 0, Batch_Resolver::URL ),
			]
		);
	}

	public function test_every_route_kind_has_its_own_answer_to_whether_a_request_is_a_404(): void {
		$kinds   = array_filter( ( new \ReflectionClass( Rules::class ) )->getConstants(), static fn( string $name ): bool => str_starts_with( $name, 'KIND_' ), ARRAY_FILTER_USE_KEY );
		$exists  = static fn( string $kind, string $slug ): bool => 'there' === $slug;
		$answers = [];
		foreach ( $kinds as $name => $kind ) {
			$answers[ $name ] = [ $kind, Rules::is_404( [ false, $kind, 'there' ], null, $exists ), Rules::is_404( [ false, $kind, 'gone' ], null, $exists ) ];
		}

		$this->assertSame(
			[
				'KIND_OWN'        => [ 'own', true, true ],
				'KIND_POST'       => [ 'post', false, true ],
				'KIND_ATTACHMENT' => [ 'attachment', false, true ],
				'KIND_CATEGORY'   => [ 'category', false, true ],
				'KIND_TAG'        => [ 'tag', false, true ],
				'KIND_NONE'       => [ 'none', true, true ],
				'KIND_OTHER'      => [ 'other', false, false ],
			],
			$answers,
			'Its value, then whether a request is a 404 when what the rule asks for is there, and when it is gone. With no post at the path a type\'s own rule shows nothing.'
		);
	}

	public function test_a_route_kind_the_404_model_does_not_know_fails_loudly(): void {
		$this->expectException( \UnhandledMatchError::class );

		Rules::is_404( [ false, 'feed', '' ], null, static fn(): bool => true );
	}

	public function test_a_path_something_is_shown_at_is_told_apart_from_one_not_served_or_not_looked_up(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$about  = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'about',
			]
		);
		$ledger = new Ledger();
		$ledger->record( $about, 'old-about' );
		$ledger->record( $about, 'company' );
		$ledger->record( $about, 'w/x/y/z' );
		// A post with the old path as its slug.
		self::factory()->post->create(
			[
				'post_type' => 'post',
				'post_name' => 'company',
			]
		);
		add_filter( 'kiln_hierarchy_guard_max_segments', static fn(): int => 3 );
		$facts = [];

		$served = Batch_Resolver::served( [ 'company', 'old-about', 'nowhere', 'old-about/a/b/c', 'w/x/y/z' ], 'page', $facts );
		$this->set_permalink_structure( '' );
		ksort( $served );

		$this->assertSame(
			[
				'company'         => -1,
				'nowhere'         => 0,
				'old-about'       => $about,
				'old-about/a/b/c' => 0,
				'w/x/y/z'         => 0,
			],
			$served,
			'Something shown at an old path is reached before any record leads on (NOT_404, -1); an old path leads to its page; a 404 no record leads anywhere is not served; past the cap a path is never looked up, even one a record leads to a page from.'
		);
	}

	/**
	 * Creates pages that have subpages with the same slugs, and records an old path of
	 * one of them.
	 *
	 * @param int $others Number of other pages.
	 * @return string[] The old paths of that page and of its subpages.
	 */
	private function pages_with_the_same_subpages( int $others ): array {
		$this->set_permalink_structure( '/%postname%/' );
		for ( $i = 0; $i <= $others; $i++ ) {
			$page = self::factory()->post->create(
				[
					'post_type' => 'page',
					'post_name' => "new-{$others}-{$i}",
				]
			);
			foreach ( [ 'contact', 'team' ] as $slug ) {
				self::factory()->post->create(
					[
						'post_type'   => 'page',
						'post_name'   => $slug,
						'post_parent' => $page,
					]
				);
			}
		}
		( new Ledger() )->record( $page, "old-{$others}" );
		wp_cache_flush();
		return [ "old-{$others}", "old-{$others}/contact", "old-{$others}/team" ];
	}

	/**
	 * Returns the number of rows that WordPress reads while the paths are resolved.
	 *
	 * @param string[] $paths Paths that all redirect.
	 * @return int
	 */
	private function rows_read( array $paths ): int {
		global $wpdb;

		$rows  = 0;
		$count = static function ( string $query ) use ( &$rows, $wpdb ): string {
			$rows += (int) $wpdb->num_rows;
			return $query;
		};
		$facts = [];
		$wpdb->flush();
		add_filter( 'query', $count );
		$served = Batch_Resolver::served( $paths, 'page', $facts );
		$wpdb->query( 'SELECT 1' );
		remove_filter( 'query', $count );

		$this->assertCount( count( $paths ), array_filter( $served ), 'Precondition: all old URLs redirect.' );
		return $rows;
	}

	public function test_the_number_of_rows_read_does_not_grow_with_pages_elsewhere_that_have_the_same_slugs(): void {
		$few  = $this->rows_read( $this->pages_with_the_same_subpages( 30 ) );
		$many = $this->rows_read( $this->pages_with_the_same_subpages( 60 ) );
		$this->set_permalink_structure( '' );

		$this->assertSame( $few, $many );
	}

	public function test_a_post_at_an_old_url_when_many_pages_share_slugs(): void {
		$paths = $this->pages_with_the_same_subpages( 30 );
		self::factory()->post->create( [ 'post_name' => $paths[0] ] );
		wp_cache_flush();
		$levels = 0;
		$count  = static function ( string $query ) use ( &$levels ): string {
			$levels += (int) str_contains( $query, 'post_parent IN' );
			return $query;
		};
		$facts  = [];
		add_filter( 'query', $count );
		$served = Batch_Resolver::served( $paths, 'page', $facts );
		remove_filter( 'query', $count );
		$this->set_permalink_structure( '' );

		$this->assertGreaterThan( 0, $levels, 'Precondition: the pages are read level by level.' );
		$this->assertSame( Batch_Resolver::NOT_404, $served[ $paths[0] ] );
	}

	public function test_a_failed_read_of_a_level_is_thrown(): void {
		$paths  = $this->pages_with_the_same_subpages( 30 );
		$thrown = false;
		try {
			Harness::while_failing(
				static fn( string $query ): bool => str_contains( $query, 'post_parent IN' ),
				static function () use ( $paths ): void {
					$facts = [];
					Batch_Resolver::served( $paths, 'page', $facts );
				}
			);
		} catch ( Read_Failed ) {
			$thrown = true;
		}
		$this->set_permalink_structure( '' );

		$this->assertTrue( $thrown );
	}

	public function test_page_before_attachment_without_core(): void {
		global $wpdb;

		$lookup = new \ReflectionMethod( Batch_Resolver::class, 'lookup' );
		Harness::open( $lookup );
		$attachment = self::factory()->post->create( [ 'post_type' => 'attachment' ] );
		$page       = self::factory()->post->create( [ 'post_type' => 'page' ] );
		foreach ( [ $attachment, $page ] as $id ) {
			$wpdb->update( $wpdb->posts, [ 'post_name' => 'both' ], [ 'ID' => $id ] );
		}
		$budget = 0;

		[ $at ] = $lookup->invokeArgs( null, [ [ 'both' ], [], 'page', &$budget ] );

		$this->assertSame( [ 'both' => $page ], $at );
	}

	/**
	 * Replaces all posts with random ones that share a few slugs, also with several
	 * posts at the same path, missing parents and loops of parents.
	 *
	 * @param int $number Number of posts.
	 */
	private function random_posts( int $number ): void {
		global $wpdb;

		$pick = static fn( array $values ) => $values[ mt_rand( 0, count( $values ) - 1 ) ]; // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand -- Must use the seed.
		$ids  = [];
		$wpdb->query( "DELETE FROM {$wpdb->posts}" );
		for ( $i = 0; $i < $number; $i++ ) {
			$wpdb->insert(
				$wpdb->posts,
				[
					'post_name'   => $pick( [ 'a', 'b', '2020', '007', '%e3%81%82', 'a__trashed' ] ),
					'post_type'   => $pick( [ 'page', 'page', 'page', 'attachment', 'post', 'hg_other' ] ),
					'post_status' => $pick( [ 'publish', 'draft', 'trash' ] ),
					'post_parent' => $pick( [ 0, 0, $pick( [ 999999999, ...$ids ] ), $pick( [ 0, ...$ids ] ) ] ),
				]
			);
			$ids[] = $wpdb->insert_id;
		}
		for ( $i = 0; $i < 4; $i++ ) {
			$wpdb->update( $wpdb->posts, [ 'post_parent' => $pick( $ids ) ], [ 'ID' => $pick( $ids ) ] );
		}
		wp_cache_flush();
	}

	/**
	 * Returns all paths of up to three of the slugs that random_posts() uses.
	 *
	 * @return string[]
	 */
	private static function random_paths(): array {
		$slugs = [ 'a', 'b', '2020', '007', '%e3%81%82', 'a__trashed' ];
		$paths = $slugs;
		$level = $slugs;
		for ( $depth = 0; $depth < 2; $depth++ ) {
			$level = array_merge( ...array_map( static fn( string $path ): array => array_map( static fn( string $slug ): string => "{$path}/{$slug}", $slugs ), $level ) );
			$paths = array_merge( $paths, $level );
		}
		return $paths;
	}

	public function test_paths_are_looked_up_like_get_page_by_path_does(): void {
		$lookup = new \ReflectionMethod( Batch_Resolver::class, 'lookup' );
		Harness::open( $lookup );
		$paths = self::random_paths();
		$kinds = [];
		mt_srand( 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand -- The same posts in every run.
		for ( $round = 0; $round < 6; $round++ ) {
			// All posts are read with one query, or level by level.
			$this->random_posts( 0 === $round % 2 ? 40 : 120 );
			$budget = 0;

			[ $at, $there ] = $lookup->invokeArgs( null, [ $paths, $paths, 'page', &$budget ] );
			foreach ( $paths as $path ) {
				foreach ( [
					[ $at[ $path ] ?? 0, get_page_by_path( $path ) ],
					[ $there[ $path ] ?? 0, get_page_by_path( $path, OBJECT, [ 'page' ] ) ],
				] as [ $found, $post ] ) {
					$core = null !== $post ? (int) $post->ID : 0;

					$kinds[ min( 1, $found ) ] = true;
					$this->assertTrue( $core === $found || ( Batch_Resolver::UNKNOWN === $found && $core > 0 ), "Round {$round}: {$path}" );
				}
			}
		}
		ksort( $kinds );
		$this->assertSame( [ Batch_Resolver::UNKNOWN, 0, 1 ], array_keys( $kinds ), 'Precondition: several posts, none, and one.' );
	}
}
