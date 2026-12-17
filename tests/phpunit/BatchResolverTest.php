<?php
/**
 * The facts a batch of old paths is resolved on.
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
	 * What first_around() answers for a type tried before this one, this
	 * type's own answer, and a page tried after it.
	 *
	 * @param int $before What the type tried before answers.
	 * @param int $own    This type's own answer.
	 * @return array{0:int,1:array{0:string,1:string}|null} The answer, and the candidate that decides.
	 */
	private function around( int $before, int $own ): array {
		$method = new \ReflectionMethod( Batch_Resolver::class, 'first_around' );
		$method->setAccessible( true );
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
		// A blog post at the old path: WordPress shows it there.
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
}
