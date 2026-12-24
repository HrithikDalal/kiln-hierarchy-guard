<?php
/**
 * Tests for resolving old paths.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Redirects\Batch_Resolver;
use KilnHierarchyGuard\Redirects\Live_View;
use KilnHierarchyGuard\Redirects\Resolver;
use KilnHierarchyGuard\Root_List;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Trash\Markers;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Redirects\Resolver
 * @covers \KilnHierarchyGuard\Redirects\Rules
 */
final class ResolverTest extends WP_UnitTestCase {

	use Inactive_Plugin;

	private Ledger $ledger;

	private Resolver $resolver;

	private int $company;

	private int $about;

	private int $team;

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings::OPTION );
		delete_option( Root_List::OPTION );
		delete_option( Root_List::TARGETS );
		Post_Types::reset();
		$this->set_permalink_structure( '/%postname%/' );
		// Keep the subpages in place when a page is trashed.
		add_filter( 'kiln_hierarchy_guard_trash_policy', static fn(): string => Settings::POLICY_KEEP );

		$this->ledger   = new Ledger();
		$this->resolver = new Resolver( $this->ledger );
		$this->company  = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'company',
			]
		);
		$this->about    = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => 'about',
				'post_parent' => $this->company,
			]
		);
		$this->team     = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => 'team',
				'post_parent' => $this->about,
			]
		);
	}

	public function tear_down(): void {
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	public function test_a_page_left_with_the_moved_row_of_a_root_deleted_for_good_is_redirected_to_for_good(): void {
		$gone = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$this->ledger->record( $this->team, 'old-team' );
		Markers::add( $this->team, Markers::moved_key( $gone ), '0|team|team|1' );
		$this->delete_for_good_while_inactive( $gone );

		$temporary = null;
		$this->assertSame( $this->team, $this->resolver->resolve( 'page', 'old-team', $temporary )->ID );
		$this->assertFalse( $temporary, 'A 301: no restore can move it back.' );

		Markers::add( $this->team, Markers::moved_key( $this->company ), '0|team|team|1' );
		$this->resolver->resolve( 'page', 'old-team', $temporary );
		$this->assertTrue( $temporary, 'A 302 while a page that moved it is still there.' );
	}

	public function test_an_unknown_path_twenty_segments_deep_costs_one_ledger_query_and_leaves_nothing_cached(): void {
		$path = implode( '/', array_map( static fn( int $i ): string => "seg-{$i}", range( 1, 20 ) ) );
		get_option( Root_List::OPTION );

		$queries = get_num_queries();
		$this->assertNull( $this->resolver->resolve( 'page', $path ) );
		$this->assertSame( 1, get_num_queries() - $queries, 'Every prefix in one query.' );

		$queries = get_num_queries();
		$this->assertNull( ( new Resolver( $this->ledger ) )->resolve( 'page', $path ) );
		$this->assertSame( 1, get_num_queries() - $queries, 'A read that found nothing is not cached, so a crawl of missing URLs fills no cache.' );
	}

	public function test_a_path_whose_prefix_is_held_is_cached_for_the_whole_path(): void {
		$this->ledger->record( $this->about, 'old-about' );
		$this->assertSame( $this->about, $this->ledger->find( 'page', 'old-about' ), 'Precondition: read once.' );

		$queries = get_num_queries();
		$this->assertSame(
			[
				'old-about/x' => null,
				'old-about'   => $this->about,
			],
			$this->ledger->find_prefixes( 'page', 'old-about/x' )
		);
		$this->assertSame( 1, get_num_queries() - $queries, 'A read under another path.' );
		$queries = get_num_queries();
		$this->assertSame(
			[
				'old-about/x' => null,
				'old-about'   => $this->about,
			],
			$this->ledger->find_prefixes( 'page', 'old-about/x' )
		);
		$this->assertSame( 0, get_num_queries() - $queries, 'It found a holder, so it is cached.' );
	}

	public function test_a_deep_unknown_path_is_read_fifty_prefixes_a_query_and_cached_as_a_short_list(): void {
		$path = implode( '/', array_map( static fn( int $i ): string => "seg-{$i}", range( 1, 200 ) ) );
		get_option( Root_List::OPTION );

		$queries = get_num_queries();
		$this->assertNull( $this->resolver->resolve( 'page', $path ) );
		$this->assertSame( 4, get_num_queries() - $queries, 'Fifty prefixes a query.' );

		$queries = get_num_queries();
		$this->assertNull( ( new Resolver( $this->ledger ) )->resolve( 'page', $path ) );
		$this->assertSame( 4, get_num_queries() - $queries, 'Nothing found, nothing cached.' );

		$this->ledger->record( $this->about, 'seg-1' );
		$this->assertCount( 50, $this->ledger->find_prefixes( 'page', $path ) );
		$held   = implode( '/', array_map( static fn( int $i ): string => "seg-{$i}", range( 1, 50 ) ) );
		$found  = $this->ledger->find_prefixes( 'page', $held );
		$cached = wp_cache_get( 'prefixes:' . md5( 'page:' . $held ) . ':' . wp_cache_get_last_changed( Ledger::CACHE_GROUP ), Ledger::CACHE_GROUP );
		$this->assertSame( $this->about, $found['seg-1'] );
		$this->assertIsArray( $cached );
		$this->assertLessThan( 500, strlen( maybe_serialize( $cached ) ), 'One answer per prefix, without the prefixes.' );
	}

	public function test_an_entry_deeper_than_one_read_is_still_found(): void {
		$deep = implode( '/', array_map( static fn( int $i ): string => "level-{$i}", range( 1, 120 ) ) );
		$this->ledger->record( $this->about, $deep );
		$view     = new Live_View( $this->ledger );
		$segments = explode( '/', $deep . '/x/y' );

		$hits = [];
		for ( $length = count( $segments ); $length >= 1; $length-- ) {
			$hit = $view->find( 'page', implode( '/', array_slice( $segments, 0, $length ) ) );
			if ( null !== $hit ) {
				$hits[ $length ] = $hit;
			}
		}

		$this->assertSame( [ 120 => $this->about ], $hits, 'Asked longest first, as the rules ask.' );
		$this->assertSame( $this->about, $this->ledger->find( 'page', $deep ) );
	}

	/**
	 * Unusual request paths. A segment is limited to 200 bytes, like in core's
	 * sanitize_title().
	 *
	 * @return array<string,array{0:string,1:string|null,2:int,3:array<string,string>,4:string|null}> Path, first prefix, number of prefixes, slugs keyed by matching prefix, and slug of the page that the path resolves to.
	 */
	public static function crafted_paths(): array {
		$deep = implode( '/', array_map( static fn( int $i ): string => "seg-{$i}", range( 1, 60 ) ) );
		return [
			'all-digit segments'             => [ '2024/05/old', '2024/05/old', 3, [ '2024/05/old' => 'about' ], 'about' ],
			'an all-digit prefix'            => [ '2024/05/old/7', '2024/05/old/7', 4, [ '2024/05/old' => 'about' ], null ],
			'percent-encoded'                => [ '/caf%E2%80%99/', 'caf%e2%80%99', 1, [ 'caf%e2%80%99' => 'about' ], 'about' ],
			'raw curly apostrophe'           => [ "caf\u{2019}", 'caf%e2%80%99', 1, [ 'caf%e2%80%99' => 'about' ], 'about' ],
			'a plus sign'                    => [ 'A+B', 'a-b', 1, [ 'a-b' => 'team' ], 'team' ],
			'upper case'                     => [ '2024/05/OLD', '2024/05/old', 3, [ '2024/05/old' => 'about' ], 'about' ],
			'an empty segment'               => [ '2024//05/old', '2024/05/old', 3, [ '2024/05/old' => 'about' ], 'about' ],
			'dot segments'                   => [ '../2024/05/old/.', '2024/05/old', 3, [ '2024/05/old' => 'about' ], 'about' ],
			'encoded slashes'                => [ '%2F%2F2024%2F05/old', '2024/05/old', 3, [ '2024/05/old' => 'about' ], 'about' ],
			'empty'                          => [ '', null, 0, [], null ],
			'slashes only'                   => [ '///', null, 0, [], null ],
			'sixty segments'                 => [ $deep, $deep, 50, [], null ],
			'one five-thousand-byte segment' => [ str_repeat( 'z', 5000 ), str_repeat( 'z', 200 ), 1, [], null ],
		];
	}

	/**
	 * @dataProvider crafted_paths
	 *
	 * @param string                $path     Request path.
	 * @param string|null           $first    First prefix that is looked up, or null.
	 * @param int                   $count    Number of prefixes that are looked up.
	 * @param array<string,string>  $hits     Slugs of the pages, keyed by matching prefix.
	 * @param string|null           $resolves Slug of the page that the path resolves to, or null.
	 */
	public function test_a_crafted_path_is_looked_up_by_its_normalized_prefixes( string $path, ?string $first, int $count, array $hits, ?string $resolves ): void {
		$this->ledger->record( $this->about, '2024/05/old' );
		$this->ledger->record( $this->about, 'caf%e2%80%99' );
		$this->ledger->record( $this->team, 'a-b' );
		$ids = [
			'about' => $this->about,
			'team'  => $this->team,
		];

		// The ledger expects a normalized path.
		$found = $this->ledger->find_prefixes( 'page', Paths::normalize( $path ) );

		$this->assertCount( $count, $found );
		$this->assertSame( $first, [] === $found ? null : (string) array_key_first( $found ) );
		$this->assertSame( array_map( static fn( string $name ): int => $ids[ $name ], $hits ), array_filter( $found, static fn( ?int $id ): bool => null !== $id ) );
		$result = $this->resolver->resolve( 'page', $path );
		$this->assertSame( null === $resolves ? null : $ids[ $resolves ], $result instanceof \WP_Post ? $result->ID : $result );
	}

	public function test_a_holder_trashed_after_its_prefix_was_read_is_checked_again_on_the_next_ask(): void {
		global $wpdb;
		$this->ledger->record( $this->about, 'old-about' );
		$this->ledger->record_root( 'page', 'old-about' );
		$view = new Live_View( $this->ledger );
		$this->assertNull( $view->find( 'page', 'old-about/x' ) );
		$this->assertSame( $this->about, $view->find( 'page', 'old-about' ) );

		// Trash the page directly, without a change in the ledger.
		$wpdb->update( $wpdb->posts, [ 'post_status' => 'trash' ], [ 'ID' => $this->about ] );
		clean_post_cache( $this->about );

		$this->assertSame( 0, $view->find( 'page', 'old-about' ), 'The root list answers, as find() does.' );
		$this->assertSame( 0, $this->ledger->find( 'page', 'old-about' ) );
	}

	public function test_each_prefix_of_a_path_answers_as_its_own_lookup_does(): void {
		$this->ledger->record( $this->about, 'old-about' );
		$this->ledger->record_root( 'page', 'archive' );

		$this->assertSame(
			[
				'old-about/x/y' => null,
				'old-about/x'   => null,
				'old-about'     => $this->about,
			],
			$this->ledger->find_prefixes( 'page', 'old-about/x/y' )
		);
		$this->assertSame( [ 'archive' => 0 ], $this->ledger->find_prefixes( 'page', 'archive' ) );
		$this->assertSame( [], $this->ledger->find_prefixes( 'page', '' ) );
	}

	public function test_resolves_a_subpage_after_its_parent_was_renamed(): void {
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'company-info',
			]
		);

		$target = $this->resolver->resolve( 'page', 'company/about/team' );
		$this->assertNotNull( $target );
		$this->assertSame( $this->team, $target->ID );
	}

	public function test_resolves_the_renamed_page_itself(): void {
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'company-info',
			]
		);

		$this->assertSame( $this->about, $this->resolver->resolve( 'page', '/Company/About/' )->ID );
	}

	public function test_resolves_chained_changes_across_rounds(): void {
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'company-info',
			]
		);
		wp_update_post(
			[
				'ID'          => $this->team,
				'post_parent' => $this->company,
			]
		);

		// The first step finds company/company-info/team, which doesn't exist. The second step uses the record of team and finds company/team.
		$this->assertSame( $this->team, $this->resolver->resolve( 'page', 'company/about/team' )->ID );
	}

	public function test_unknown_paths_return_null(): void {
		$this->ledger->record( $this->about, 'nothing' );
		$this->assertSame( $this->team, $this->resolver->resolve( 'page', 'nothing/team' )->ID ?? null, 'A recorded path resolves.' );

		$this->assertNull( $this->resolver->resolve( 'page', 'nothing/here' ), 'A recorded prefix, then no page.' );
		$this->assertNull( $this->resolver->resolve( 'page', 'elsewhere/here' ), 'No recorded prefix at all.' );
		$this->assertNull( $this->resolver->resolve( 'page', '' ) );
	}

	public function test_root_paths_resolve_to_top_level_pages(): void {
		wp_delete_post( $this->company, true );

		$this->assertSame( $this->team, $this->resolver->resolve( 'page', 'company/about/team' )->ID );
		$this->assertSame( $this->about, $this->resolver->resolve( 'page', 'company/about' )->ID );
	}

	public function test_target_must_be_publicly_viewable(): void {
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'company-info',
			]
		);
		$this->assertSame( $this->team, $this->resolver->resolve( 'page', 'company/about/team' )->ID ?? null, 'Published, it resolves.' );
		wp_update_post(
			[
				'ID'          => $this->team,
				'post_status' => 'draft',
			]
		);

		$this->assertNull( $this->resolver->resolve( 'page', 'company/about/team' ) );
	}

	public function test_lookups_are_scoped_to_the_post_type(): void {
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'company-info',
			]
		);
		$this->assertSame( $this->team, $this->resolver->resolve( 'page', 'company/about/team' )->ID ?? null, 'Looked up as a page, it resolves.' );

		$this->assertNull( $this->resolver->resolve( 'post', 'company/about/team' ) );
	}

	public function test_cycles_terminate(): void {
		$a = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'a',
			]
		);
		$b = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'b',
			]
		);
		$this->ledger->record( $a, 'b' );
		$this->ledger->record( $b, 'a' );

		$this->assertNull( $this->resolver->resolve( 'page', 'a/missing' ) );

		$missing = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => 'missing',
				'post_parent' => $b,
			]
		);
		$this->assertSame( $missing, $this->resolver->resolve( 'page', 'a/missing' )->ID ?? null, 'Once b/missing exists, the first round lands on it.' );
	}

	public function test_attachment_with_same_slug_does_not_hijack(): void {
		global $wpdb;

		$attachment = self::factory()->attachment->create_object(
			[
				'file'           => 'team.jpg',
				'post_parent'    => $this->about,
				'post_mime_type' => 'image/jpeg',
			]
		);
		// Set the slug directly, because wp_unique_post_slug() would add a number.
		$wpdb->update( $wpdb->posts, [ 'post_name' => 'team' ], [ 'ID' => $attachment ] );
		clean_post_cache( $attachment );
		$this->assertSame( 'team', get_post( $attachment )->post_name, 'Precondition: attachment and page share the slug.' );
		$this->assertSame( $this->about, (int) get_post( $attachment )->post_parent, 'Precondition: attachment and page share the parent.' );

		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'company-info',
			]
		);

		$target = $this->resolver->resolve( 'page', 'company/about/team' );
		$this->assertNotNull( $target );
		$this->assertSame( 'page', $target->post_type );
		$this->assertSame( $this->team, $target->ID );
	}

	public function test_a_renamed_then_trashed_parent_does_not_lead_into_the_trash(): void {
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'about-us',
			]
		);
		wp_trash_post( $this->about );
		$this->assertSame( $this->about, (int) get_post( $this->team )->post_parent, 'Precondition: the subpage stays under the trashed parent.' );

		$this->assertNull( $this->resolver->resolve( 'page', 'company/about/team' ) );
	}

	public function test_a_trashed_ledger_hit_gives_way_to_a_shorter_prefix(): void {
		// Move about to elsewhere, add a new about/team in its place, rename company to firm, and trash the old about.
		$elsewhere = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'elsewhere',
			]
		);
		wp_update_post(
			[
				'ID'          => $this->about,
				'post_parent' => $elsewhere,
			]
		);
		$new_about = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => 'about',
				'post_parent' => $this->company,
			]
		);
		$new_team  = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => 'team',
				'post_parent' => $new_about,
			]
		);
		wp_update_post(
			[
				'ID'        => $this->company,
				'post_name' => 'firm',
			]
		);
		// The new page removed this record of the old one. Add it again, like an import.
		$this->ledger->record( $this->about, 'company/about' );
		wp_trash_post( $this->about );
		$this->assertTrue( $this->ledger->held_in_trash( 'page', 'company/about' ), 'Precondition: the longest prefix is held only by the trashed page.' );

		$this->assertSame( $new_team, $this->resolver->resolve( 'page', 'company/about/team' )->ID );
	}

	public function test_a_target_under_a_trashed_ancestor_is_refused(): void {
		wp_update_post(
			[
				'ID'        => $this->team,
				'post_name' => 'crew',
			]
		);
		wp_trash_post( $this->about );
		$this->assertSame( 'publish', get_post_status( $this->team ), 'Precondition: the ledger hit itself is live.' );
		$this->assertSame( 'company/about__trashed/crew', get_page_uri( $this->team ), 'Precondition: its URL runs through the trash.' );

		$this->assertNull( $this->resolver->resolve( 'page', 'company/about/team' ) );
	}

	public function test_a_target_under_a_numbered_trashed_ancestor_is_refused(): void {
		// Trash another page with the slug about first, so that core adds a number to __trashed.
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'about-tmp',
			]
		);
		$earlier = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => 'about',
				'post_parent' => $this->company,
			]
		);
		wp_trash_post( $earlier );
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'about',
			]
		);
		wp_update_post(
			[
				'ID'        => $this->team,
				'post_name' => 'crew',
			]
		);
		wp_trash_post( $this->about );
		$this->assertSame( 'about__trashed-2', get_post( $this->about )->post_name, 'Precondition: core numbered the trashed slug.' );
		$this->assertSame( 'company/about__trashed-2/crew', get_page_uri( $this->team ), 'Precondition: the live subpage sits under it.' );

		$this->assertNull( $this->resolver->resolve( 'page', 'company/about/team' ) );
	}

	public function test_a_hit_under_a_trashed_ancestor_gives_way_to_a_shorter_prefix(): void {
		wp_update_post(
			[
				'ID'        => $this->team,
				'post_name' => 'crew',
			]
		);
		wp_trash_post( $this->about );
		$this->assertSame( 'company/about__trashed/crew', get_page_uri( $this->team ), 'Precondition: the ledger hit lives under the trash.' );

		// The shorter prefix company/about leads to company.
		$replacement = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => 'team',
				'post_parent' => $this->company,
			]
		);
		$this->ledger->record_alias( 'page', $this->company, 'company/about' );

		$target = $this->resolver->resolve( 'page', 'company/about/team' );
		$this->assertNotNull( $target );
		$this->assertSame( $replacement, $target->ID );
	}

	public function test_an_old_parent_path_whose_page_is_only_in_the_trash_does_not_redirect(): void {
		global $wpdb;

		// The same data as after the trash of about: team is under company, company has an alias, and about has a record of its own path.
		wp_trash_post( $this->about );
		$wpdb->update( $wpdb->posts, [ 'post_parent' => $this->company ], [ 'ID' => $this->team ] );
		clean_post_cache( $this->team );
		$this->ledger->record_alias( 'page', $this->company, 'company/about' );
		$this->ledger->record( $this->about, 'company/about' );

		$this->assertSame( $this->team, $this->resolver->resolve( 'page', 'company/about/team' )->ID, 'Subpage URLs still resolve.' );
		$this->assertNull( $this->resolver->resolve( 'page', 'company/about' ), 'A browser would keep a 301 to the grandparent after a restore.' );

		wp_delete_post( $this->about, true );

		$this->assertSame( $this->company, $this->resolver->resolve( 'page', 'company/about' )->ID, 'Once the page is gone for good, its old URL leads to its parent.' );
	}

	public function test_an_older_path_of_a_page_in_the_trash_does_not_redirect_either(): void {
		global $wpdb;

		$this->ledger->record( $this->about, 'company/about-us' );
		wp_trash_post( $this->about );
		$wpdb->update( $wpdb->posts, [ 'post_parent' => $this->company ], [ 'ID' => $this->team ] );
		clean_post_cache( $this->team );
		foreach ( [ 'company/about', 'company/about-us' ] as $path ) {
			$this->ledger->record_alias( 'page', $this->company, $path );
			$this->ledger->record( $this->about, $path );
		}

		$this->assertSame( $this->team, $this->resolver->resolve( 'page', 'company/about-us/team' )->ID, 'The live alias wins over the trashed page holding the same path.' );
		$this->assertNull( $this->resolver->resolve( 'page', 'company/about-us' ) );
	}

	public function test_a_page_in_the_trash_under_a_trashed_parent_does_not_redirect(): void {
		global $wpdb;

		$leadership = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => 'leadership',
				'post_parent' => $this->team,
			]
		);
		wp_trash_post( $this->about );
		wp_trash_post( $this->team );
		// The same data as after both trashes: leadership is under company.
		$wpdb->update( $wpdb->posts, [ 'post_parent' => $this->company ], [ 'ID' => $leadership ] );
		clean_post_cache( $leadership );
		$this->ledger->record_alias( 'page', $this->company, 'company/about/team' );
		$this->ledger->record( $this->team, 'company/about/team' );

		$this->assertSame( $leadership, $this->resolver->resolve( 'page', 'company/about/team/leadership' )->ID );
		$this->assertNull( $this->resolver->resolve( 'page', 'company/about/team' ) );
	}

	public function test_a_top_level_page_in_the_trash_does_not_hide_its_root_list_alias(): void {
		global $wpdb;

		// The same data as after the trash of a top-level page: its subpage is at the top level.
		wp_trash_post( $this->company );
		$wpdb->update( $wpdb->posts, [ 'post_parent' => 0 ], [ 'ID' => $this->about ] );
		clean_post_cache( $this->about );
		$this->ledger->record_alias( 'page', 0, 'company' );
		$this->ledger->record( $this->company, 'company' );

		$this->assertSame( $this->about, $this->resolver->resolve( 'page', 'company/about' )->ID );
		$this->assertSame( $this->team, $this->resolver->resolve( 'page', 'company/about/team' )->ID );
		$this->assertNull( $this->resolver->resolve( 'page', 'company' ) );

		// Deleting company doesn't update the ledger, so its cached record must be ignored.
		wp_delete_post( $this->company, true );

		$this->assertSame( $this->about, $this->resolver->resolve( 'page', 'company/about' )->ID );
	}

	public function test_a_redirect_a_restore_can_undo_is_temporary(): void {
		global $wpdb;

		wp_trash_post( $this->about );
		$wpdb->update( $wpdb->posts, [ 'post_parent' => $this->company ], [ 'ID' => $this->team ] );
		clean_post_cache( $this->team );
		Markers::add( $this->team, Markers::moved_key( $this->about ), Markers::encode_moved( $this->company, 'team', 'team', time() ) );
		$this->ledger->record_alias( 'page', $this->company, 'company/about' );
		$this->ledger->record( $this->about, 'company/about' );

		$temporary = false;
		$this->assertSame( $this->team, $this->resolver->resolve( 'page', 'company/about/team', $temporary )->ID );
		$this->assertTrue( $temporary, 'The page the old URL belonged to is only in the trash.' );

		// A permanent deletion also removes the page's record and its markers.
		Markers::remove_key( $this->team, Markers::moved_key( $this->about ) );
		wp_delete_post( $this->about, true );

		$this->assertSame( $this->team, $this->resolver->resolve( 'page', 'company/about/team', $temporary )->ID );
		$this->assertFalse( $temporary );
	}

	public function test_a_redirect_to_a_subpage_a_restore_will_move_back_is_temporary(): void {
		$this->ledger->record( $this->team, 'company/about/team-old' );
		Markers::add( $this->team, Markers::moved_key( $this->about ), Markers::encode_moved( $this->about, 'team', 'team', time() ) );

		$temporary = false;
		$this->assertSame( $this->team, $this->resolver->resolve( 'page', 'company/about/team-old', $temporary )->ID );
		$this->assertTrue( $temporary );
	}

	public function test_a_redirect_to_a_page_under_a_moved_subpage_is_temporary(): void {
		$alice = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => 'alice',
				'post_parent' => $this->team,
			]
		);
		$this->ledger->record( $alice, 'company/about/team/alice-old' );
		Markers::add( $this->team, Markers::moved_key( $this->about ), Markers::encode_moved( $this->about, 'team', 'team', time() ) );

		$temporary = false;
		$this->assertSame( $alice, $this->resolver->resolve( 'page', 'company/about/team/alice-old', $temporary )->ID );
		$this->assertTrue( $temporary, 'alice moves back with team when the trashed page is restored.' );
	}

	/**
	 * Moves team to company, adds a new team page with the subpage crew under
	 * about, and renames about to about-us.
	 *
	 * @param string $status Status of the new team page.
	 * @return array{0:int,1:int} IDs of the new team and crew pages.
	 */
	private function team_replaced( string $status ): array {
		wp_update_post(
			[
				'ID'          => $this->team,
				'post_parent' => $this->company,
			]
		);
		$new_team = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => 'team',
				'post_parent' => $this->about,
				'post_status' => $status,
			]
		);
		$crew     = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => 'crew',
				'post_parent' => $new_team,
			]
		);
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'about-us',
			]
		);
		return [ $new_team, $crew ];
	}

	public function test_a_page_that_took_a_recorded_path_keeps_it_after_its_parent_is_renamed(): void {
		[ $new_team, $crew ] = $this->team_replaced( 'publish' );

		$this->assertSame( $new_team, $this->resolver->resolve( 'page', 'company/about/team' )->ID, 'The URL last showed the new team.' );
		$this->assertSame( $crew, $this->resolver->resolve( 'page', 'company/about/team/crew' )->ID );
		$this->assertSame( [], $this->ledger->paths_for( $this->team ), 'The old team gave up the path the new team took.' );
	}

	/**
	 * Creates a published page.
	 *
	 * @param string $slug  Slug.
	 * @param int    $under Parent ID.
	 * @return int
	 */
	private function page( string $slug, int $under = 0 ): int {
		return self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => $slug,
				'post_parent' => $under,
			]
		);
	}

	/**
	 * Changes the slug or the parent of a page.
	 *
	 * @param int                      $id      Page ID.
	 * @param array<string,int|string> $changes Fields to change.
	 */
	private function change( int $id, array $changes ): void {
		wp_update_post( [ 'ID' => $id ] + $changes );
	}

	/**
	 * Returns the ID of the page that a path resolves to, or 0.
	 *
	 * @param string $path Normalized path.
	 * @return int
	 */
	private function led_to( string $path ): int {
		return (int) ( $this->resolver->resolve( 'page', $path )->ID ?? 0 );
	}

	public function test_old_subpage_urls_still_redirect_after_another_page_takes_the_parent_s_old_path(): void {
		$lead = $this->page( 'lead', $this->team );
		$this->change( $this->about, [ 'post_name' => 'about-us' ] );
		$this->assertSame( [ $this->team, $lead ], [ $this->led_to( 'company/about/team' ), $this->led_to( 'company/about/team/lead' ) ], 'Precondition.' );

		$taker = $this->page( 'about', $this->company );

		$this->assertSame( [], $this->ledger->paths_for( $this->about ), 'The new page takes the path itself.' );
		$this->assertSame( [ $this->team, $lead ], [ $this->led_to( 'company/about/team' ), $this->led_to( 'company/about/team/lead' ) ] );

		$this->change( $taker, [ 'post_name' => 'about-new' ] );

		$this->assertSame( [ $taker, $this->team, $lead ], [ $this->led_to( 'company/about' ), $this->led_to( 'company/about/team' ), $this->led_to( 'company/about/team/lead' ) ], 'Each old URL leads to the page it showed last.' );
	}

	public function test_a_subpage_of_the_page_that_took_the_path_keeps_its_url(): void {
		$history = $this->page( 'history', $this->about );
		$this->change( $this->about, [ 'post_name' => 'about-us' ] );
		$taker = $this->page( 'other', $this->company );
		$team  = $this->page( 'team', $taker );

		$this->change( $taker, [ 'post_name' => 'about' ] );

		$this->assertSame( [], $this->ledger->paths_for( $this->team ), 'A live page is at that URL.' );
		$this->assertSame( $history, $this->led_to( 'company/about/history' ) );

		$this->change( $taker, [ 'post_name' => 'about-new' ] );

		$this->assertSame( [ $team, $history ], [ $this->led_to( 'company/about/team' ), $this->led_to( 'company/about/history' ) ] );
	}

	public function test_a_subpage_that_left_the_renamed_parent_still_redirects_after_the_path_is_taken(): void {
		$this->change( $this->about, [ 'post_name' => 'about-us' ] );
		$this->change( $this->team, [ 'post_parent' => 0 ] );
		$this->assertSame( $this->team, $this->led_to( 'company/about/team' ), 'Precondition.' );

		$this->page( 'about', $this->company );

		$this->assertSame( $this->team, $this->led_to( 'company/about/team' ) );
	}

	public function test_a_subpage_that_left_the_renamed_parent_still_redirects_after_the_parent_gets_its_old_path_back(): void {
		$lead = $this->page( 'lead', $this->team );
		$this->change( $this->about, [ 'post_name' => 'about-us' ] );
		$this->change( $this->team, [ 'post_parent' => 0 ] );
		$this->assertSame( [ $this->team, $lead ], [ $this->led_to( 'company/about/team' ), $this->led_to( 'company/about/team/lead' ) ], 'Precondition.' );

		$this->change( $this->about, [ 'post_name' => 'about' ] );

		$this->assertSame( [ $this->team, $lead ], [ $this->led_to( 'company/about/team' ), $this->led_to( 'company/about/team/lead' ) ] );
		$this->assertSame( [ 'company/about-us' ], $this->ledger->paths_for( $this->about ) );
	}

	public function test_a_path_that_never_led_to_the_subpages_leaves_no_records_on_them(): void {
		$jobs = $this->page( 'jobs', $this->company );
		$this->change( $this->about, [ 'post_name' => 'about-us' ] );
		// Subpages of a trashed page were moved up under Company.
		$this->ledger->record( $this->company, 'company/press' );
		$this->ledger->set_target( 'page', 'company/about', $this->about, 'https://example.org/', 0 );

		$this->page( 'press', $this->company );
		$this->page( 'about', $this->company );

		$this->assertSame( [], $this->ledger->paths_for( $jobs ), 'Not every subpage of Company was below the trashed page.' );
		$this->assertSame( [], $this->ledger->paths_for( $this->team ), 'A custom URL applies only to the exact path.' );
	}

	public function test_a_draft_at_a_recorded_path_does_not_take_it(): void {
		[ $new_team ] = $this->team_replaced( 'draft' );

		$this->assertSame( $this->team, $this->resolver->resolve( 'page', 'company/about/team' )->ID, 'The URL last showed the old team.' );
		$this->assertNotSame( $new_team, $this->team );
	}

	public function test_a_newer_page_s_old_url_resolves_while_an_older_holder_is_in_the_trash(): void {
		add_filter( 'kiln_hierarchy_guard_trash_policy', static fn(): string => Settings::POLICY_REPARENT, 20 );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$history = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => 'history',
				'post_parent' => $this->about,
			]
		);
		wp_trash_post( $this->about );
		$this->assertSame( $this->company, (int) get_post( $history )->post_parent, 'Precondition: the trash moved the subpages up.' );
		$this->assertNull( $this->resolver->resolve( 'page', 'company/about' ), 'Precondition: the trashed page\'s own URL is not redirected.' );

		$newer = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => 'about',
				'post_parent' => $this->company,
			]
		);
		wp_update_post(
			[
				'ID'        => $newer,
				'post_name' => 'about-us',
			]
		);

		$temporary = false;
		$this->assertSame( $newer, $this->resolver->resolve( 'page', 'company/about', $temporary )->ID );
		$this->assertTrue( $temporary, 'A restore of the page in the trash would take the URL back.' );

		wp_delete_post( $this->about, true );

		$temporary = false;
		$this->assertSame( $newer, $this->resolver->resolve( 'page', 'company/about', $temporary )->ID );
		$this->assertFalse( $temporary );
	}

	public function test_an_older_entry_of_a_page_not_its_ancestor_does_not_beat_a_page_in_the_trash_live_and_in_batch(): void {
		$elsewhere = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => 'elsewhere',
				'post_parent' => $this->company,
			]
		);
		// A record like one from an import, which no save has removed.
		$this->ledger->record( $elsewhere, 'company/about' );
		wp_trash_post( $this->about );
		$this->assertSame( $elsewhere, $this->resolver->resolve( 'page', 'company/about' )->ID ?? null, 'Before the newer entry, the older one answers.' );
		$facts = [];
		$this->assertSame( [ 'company/about' => $elsewhere ], Batch_Resolver::served( [ 'company/about' ], 'page', $facts ), 'And in batch.' );
		$this->ledger->record( $this->about, 'company/about' );

		$this->assertNull( $this->resolver->resolve( 'page', 'company/about' ), 'The page in the trash holds the newest entry.' );
		$facts = [];
		$this->assertSame( [ 'company/about' => 0 ], Batch_Resolver::served( [ 'company/about' ], 'page', $facts ), 'And in batch.' );
	}

	public function test_a_url_target_answers_its_exact_old_path_with_its_url(): void {
		$this->ledger->record( $this->about, 'old/about' );
		$this->ledger->set_target( 'page', 'old/about', $this->about, 'https://example.org/about/', 0 );

		$code = null;
		$this->assertSame( 'https://example.org/about/', $this->resolver->resolve( 'page', '/Old/About/', $temporary, $code ) );
		$this->assertFalse( $temporary );
		$this->assertSame( 0, $code, 'No code was chosen: the automatic one applies.' );
	}

	public function test_past_a_url_target_a_longer_path_resolves_as_if_the_record_were_not_there(): void {
		$this->ledger->record( $this->company, 'old' );
		$this->ledger->record( $this->about, 'old/about' );
		$this->assertSame( $this->about, $this->resolver->resolve( 'page', 'old/about' )->ID, 'Precondition: the record answers.' );

		$this->ledger->set_target( 'page', 'old/about', $this->about, 'https://example.org/about/', 0 );

		$this->assertSame( $this->team, $this->resolver->resolve( 'page', 'old/about/team' )->ID, 'The shorter prefix answers: old/about/team → company/about/team.' );
		$this->ledger->forget( $this->company, 'old' );
		$this->assertNull( $this->resolver->resolve( 'page', 'old/about/team' ), 'With no shorter prefix, nothing answers.' );
	}

	public function test_a_chosen_code_replaces_the_automatic_one_and_the_first_along_a_chain_wins(): void {
		$this->ledger->record( $this->company, 'legacy' );
		$this->ledger->record( $this->about, 'company/old-about' );
		$this->ledger->set_target( 'page', 'company/old-about', $this->about, '', 301 );

		// The first step changes legacy to company, and the second step changes company/old-about to company/about.
		$this->assertSame( $this->team, $this->resolver->resolve( 'page', 'legacy/old-about/team', $temporary, $code )->ID );
		$this->assertSame( 301, $code );

		$this->ledger->set_target( 'page', 'legacy', $this->company, '', 302 );
		$this->assertSame( $this->team, $this->resolver->resolve( 'page', 'legacy/old-about/team', $temporary, $code )->ID );
		$this->assertSame( 302, $code, 'The first record used that has a chosen code decides.' );
		$this->assertFalse( $temporary, 'A chosen code leaves the automatic flag as it was.' );
	}

	public function test_a_root_entry_s_override_is_read_from_its_option(): void {
		$this->ledger->record_root( 'page', 'archive' );
		$this->assertSame( $this->company, $this->resolver->resolve( 'page', 'archive/company' )->ID, 'Precondition: the root entry maps archive/company to company.' );

		$this->ledger->set_target( 'page', 'archive', 0, 'https://example.org/archive/', 302 );

		$this->assertSame( 'https://example.org/archive/', $this->resolver->resolve( 'page', 'archive', $temporary, $code ) );
		$this->assertSame( 302, $code );
		$this->assertNull( $this->resolver->resolve( 'page', 'archive/company' ), 'A URL target covers its exact path only.' );
	}

	public function test_a_url_target_on_a_page_in_the_trash_is_not_served(): void {
		$this->ledger->record( $this->about, 'old-about' );
		$this->ledger->set_target( 'page', 'old-about', $this->about, 'https://example.org/', 0 );
		$this->assertSame( 'https://example.org/', $this->resolver->resolve( 'page', 'old-about' ), 'Before the trash, the URL target answers.' );
		wp_trash_post( $this->about );

		$this->assertNull( $this->resolver->resolve( 'page', 'old-about' ), 'A record lives with its page: in the trash, nothing answers.' );
	}

	public function test_the_batch_resolver_reads_overrides_as_the_live_one_does(): void {
		$this->ledger->record( $this->company, 'old' );
		$this->ledger->record( $this->about, 'old/about' );
		$this->ledger->set_target( 'page', 'old/about', $this->about, 'https://example.org/about/', 0 );
		$this->ledger->set_target( 'page', 'old', $this->company, '', 302 );
		$this->ledger->record_root( 'page', 'archive' );
		$this->ledger->set_target( 'page', 'archive', 0, 'https://example.org/archive/', 301 );

		$facts     = [];
		$temporary = [];
		$chosen    = [];
		$served    = Batch_Resolver::served( [ 'old/about', 'old/about/team', 'archive', 'archive/company' ], 'page', $facts, $temporary, $chosen );

		ksort( $served );
		ksort( $chosen );
		$this->assertSame(
			[
				'archive'         => Batch_Resolver::URL,
				'archive/company' => 0,
				'old/about'       => Batch_Resolver::URL,
				'old/about/team'  => $this->team,
			],
			$served
		);
		$this->assertSame(
			[
				'archive'        => [
					'url'  => 'https://example.org/archive/',
					'code' => 301,
				],
				'old/about'      => [
					'url'  => 'https://example.org/about/',
					'code' => 0,
				],
				'old/about/team' => [
					'url'  => '',
					'code' => 302,
				],
			],
			$chosen
		);
		foreach ( [ 'old/about', 'old/about/team', 'archive', 'archive/company' ] as $path ) {
			$this->assert_batch_agrees( $path, $served, $chosen, $temporary );
		}
	}

	/**
	 * Asserts that Resolver and Batch_Resolver give the same target, code and
	 * temporary flag for a path. The flag is compared only without a custom code.
	 *
	 * @param string                                   $path      Normalized path.
	 * @param array<string,int>                        $served    Targets from Batch_Resolver::served().
	 * @param array<string,array{url:string,code:int}> $chosen    Overrides from Batch_Resolver::served().
	 * @param array<string,true>                       $temporary Temporary paths from Batch_Resolver::served().
	 */
	private function assert_batch_agrees( string $path, array $served, array $chosen, array $temporary ): void {
		$live_temporary = false;
		$live           = $this->resolver->resolve( 'page', $path, $live_temporary, $live_code );
		if ( is_string( $live ) ) {
			$this->assertSame( Batch_Resolver::URL, $served[ $path ] ?? null, $path . ': a URL target, in the batch too.' );
			$this->assertSame( $live, $chosen[ $path ]['url'] ?? null, $path . ': the same URL.' );
		} else {
			$this->assertSame( null === $live ? 0 : $live->ID, $served[ $path ] ?? null, $path );
			$this->assertSame( '', $chosen[ $path ]['url'] ?? '', $path . ': no URL target.' );
		}
		$this->assertSame( $live_code, $chosen[ $path ]['code'] ?? 0, $path );
		if ( null !== $live && 0 === $live_code ) {
			$this->assertSame( $live_temporary, isset( $temporary[ $path ] ), $path . ': the same automatic code.' );
		}
	}

	public function test_a_chain_that_ends_at_a_url_target_is_served_that_url_live_and_in_batch(): void {
		$this->ledger->record( $this->company, 'legacy' );
		$this->ledger->record( $this->about, 'company/old-about' );
		$this->ledger->set_target( 'page', 'company/old-about', $this->about, 'https://example.org/about/', 0 );

		// The first step changes legacy to company, and the second step finds the custom redirect URL of company/old-about.
		$this->assertSame( 'https://example.org/about/', $this->resolver->resolve( 'page', 'legacy/old-about', $temporary, $code ) );
		$this->assertSame( 0, $code );
		$this->assertNull( $this->resolver->resolve( 'page', 'legacy/old-about/team' ), 'A URL target answers its exact path only, at the end of a chain too.' );

		$facts     = [];
		$temporary = [];
		$chosen    = [];
		$served    = Batch_Resolver::served( [ 'legacy/old-about', 'legacy/old-about/team' ], 'page', $facts, $temporary, $chosen );
		$this->assertSame( Batch_Resolver::URL, $served['legacy/old-about'] );
		$this->assertSame( 0, $served['legacy/old-about/team'] );
		foreach ( [ 'legacy/old-about', 'legacy/old-about/team' ] as $path ) {
			$this->assert_batch_agrees( $path, $served, $chosen, $temporary );
		}
	}

	public function test_a_url_answer_through_a_prefix_a_page_in_the_trash_holds_is_temporary_live_and_in_batch(): void {
		$old = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'old-company',
			]
		);
		$this->ledger->record( $old, 'legacy' );
		$this->ledger->record( $this->company, 'legacy' );
		wp_trash_post( $old );
		$this->ledger->record( $this->about, 'company/old-about' );
		$this->ledger->set_target( 'page', 'company/old-about', $this->about, 'https://example.org/about/', 0 );

		$temporary = false;
		$this->assertSame( 'https://example.org/about/', $this->resolver->resolve( 'page', 'legacy/old-about', $temporary, $code ) );
		$this->assertTrue( $temporary, 'A restore of the page in the Trash could take legacy back.' );

		$facts  = [];
		$flags  = [];
		$chosen = [];
		$served = Batch_Resolver::served( [ 'legacy/old-about' ], 'page', $facts, $flags, $chosen );
		$this->assertSame( Batch_Resolver::URL, $served['legacy/old-about'] );
		$this->assertSame( [ 'legacy/old-about' => true ], $flags );
	}

	public function test_a_page_target_under_a_trashed_page_is_passed_over_and_a_url_target_there_is_not(): void {
		$this->ledger->record( $this->company, 'firm' );
		$this->ledger->record( $this->team, 'firm/crew' );
		wp_trash_post( $this->about );
		wp_cache_flush();

		// The page of firm/crew is under a trashed parent, so firm is used, which leads to company/crew. No page has that path.
		$this->assertNull( $this->resolver->resolve( 'page', 'firm/crew' ) );
		$this->ledger->record( $this->company, 'firm/crew' );
		$this->assertSame( $this->company, $this->resolver->resolve( 'page', 'firm/crew' )->ID, 'A newer live holder outside the Trash answers.' );
		$this->ledger->forget( $this->company, 'firm/crew' );

		$this->ledger->set_target( 'page', 'firm/crew', $this->team, 'https://example.org/crew/', 0 );
		$this->assertSame( 'https://example.org/crew/', $this->resolver->resolve( 'page', 'firm/crew' ), 'A URL target does not lead to its page, so where the page sits does not matter.' );

		$facts     = [];
		$temporary = [];
		$chosen    = [];
		$served    = Batch_Resolver::served( [ 'firm/crew' ], 'page', $facts, $temporary, $chosen );
		$this->assert_batch_agrees( 'firm/crew', $served, $chosen, $temporary );
	}
}
