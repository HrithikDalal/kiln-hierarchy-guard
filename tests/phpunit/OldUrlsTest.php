<?php
/**
 * Tests for the old URLs of pages that change more than once.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Redirects\All_Pairs;
use KilnHierarchyGuard\Redirects\Pairs;
use KilnHierarchyGuard\Redirects\Resolver;
use KilnHierarchyGuard\Redirects\Server;
use KilnHierarchyGuard\Root_List;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Trash\Change_Log;
use KilnHierarchyGuard\Trash\Markers;
use WP_UnitTestCase;

/**
 * Applies changes to pages, each in a request of its own, and then requests their
 * old URLs.
 *
 * @covers \KilnHierarchyGuard\Change_Listener
 * @covers \KilnHierarchyGuard\Trash\Operations
 */
final class OldUrlsTest extends WP_UnitTestCase {

	use Error_Reports;
	use Trash_Fixtures;

	/**
	 * Page IDs, keyed by the first slug.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	private Ledger $ledger;

	public function set_up(): void {
		parent::set_up();
		$this->use_mode( Settings::MODE_REDIRECT );
		delete_option( Root_List::OPTION );
		delete_option( Root_List::TARGETS );
		Post_Types::reset();
		Harness::new_request();
		$this->set_permalink_structure( '/%postname%/' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
		$this->ledger = new Ledger();
		$this->ids    = [ 'about' => $this->page( 'about' ) ];

		$this->ids['team']       = $this->page( 'team', $this->ids['about'] );
		$this->ids['leadership'] = $this->page( 'leadership', $this->ids['team'] );
		$this->ids['services']   = $this->page( 'services' );
	}

	public function tear_down(): void {
		$this->set_permalink_structure( '' );
		$this->go_to( home_url( '/' ) );
		parent::tear_down();
	}

	/**
	 * Selects a mode. Subpages of a trashed page move up one level.
	 *
	 * @param string $mode One of the Settings::MODE_ constants.
	 */
	private function use_mode( string $mode ): void {
		update_option(
			Settings::OPTION,
			[
				'mode'                     => $mode,
				Settings::KEY_TRASH_POLICY => Settings::POLICY_REPARENT,
			]
		);
	}

	/**
	 * Applies changes, each in a request of its own.
	 *
	 * @param string ...$steps Page, action and value, such as `about slug company`, `team parent services`, `team status draft`, `about trash`, `about restore` or `about delete`.
	 */
	private function apply( string ...$steps ): void {
		foreach ( $steps as $step ) {
			[ $page, $action, $value ] = explode( ' ', $step . ' ' );
			$id                        = $this->ids[ $page ];
			Harness::new_request();
			match ( $action ) {
				'slug'    => wp_update_post( [ 'ID' => $id, 'post_name' => $value ] ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- One step per line.
				'parent'  => wp_update_post( [ 'ID' => $id, 'post_parent' => $this->ids[ $value ] ?? 0 ] ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- One step per line.
				'status'  => wp_update_post( [ 'ID' => $id, 'post_status' => $value ] ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- One step per line.
				'trash'   => wp_trash_post( $id ),
				'restore' => wp_untrash_post( $id ),
				'delete'  => wp_delete_post( $id, true ),
			};
		}
		Harness::new_request();
	}

	/**
	 * Returns the redirect that a logged-out visitor gets for a URL.
	 *
	 * @param string $url URL relative to the home URL.
	 * @return string Target relative to the home URL, or an empty string.
	 */
	private function visit( string $url ): string {
		$user = get_current_user_id();
		wp_set_current_user( 0 );
		$this->go_to( home_url( $url ) );
		$sent = ( new Server( new Resolver( new Ledger() ) ) )->target_for_current_request();
		wp_set_current_user( $user );
		return null === $sent ? '' : Paths::relative( $sent['url'] );
	}

	/**
	 * Checks the redirects of old URLs, and that the list of all redirects has the
	 * same ones.
	 *
	 * @param array<string,string> $expected Targets keyed by old URL, an empty string for none.
	 */
	private function assert_redirects( array $expected ): void {
		$listed = [];
		foreach ( ( new All_Pairs() )->batches() as $pairs ) {
			$listed += array_column( $pairs, 'new', 'old' );
		}
		foreach ( $expected as $old => $new ) {
			$this->assertSame( $new, $this->visit( $old ), $old );
			$this->assertSame( $new, $listed[ $old ] ?? '', "{$old} in the list" );
		}
	}

	/**
	 * @dataProvider changes_in_turn
	 * @param string[]             $steps    Steps for apply().
	 * @param array<string,string> $expected Targets keyed by old URL.
	 */
	public function test_every_earlier_url_redirects_when_a_page_and_its_subpage_change_in_turn( array $steps, array $expected ): void {
		$this->apply( ...$steps );

		$this->assert_redirects( $expected );
	}

	/**
	 * @return array<string,array{0:string[],1:array<string,string>}>
	 */
	public static function changes_in_turn(): array {
		return [
			'renamed'             => [
				[ 'about slug company', 'team slug people', 'about slug firm' ],
				[
					'/about/team/'            => '/firm/people/',
					'/about/team/leadership/' => '/firm/people/leadership/',
					'/company/team/'          => '/firm/people/',
					'/company/people/'        => '/firm/people/',
				],
			],
			'parent renamed back' => [
				[ 'about slug company', 'team slug people', 'about slug about' ],
				[
					'/about/team/'            => '/about/people/',
					'/about/team/leadership/' => '/about/people/leadership/',
					'/company/team/'          => '/about/people/',
				],
			],
			'subpage moved'       => [
				[ 'about slug company', 'team parent services', 'about slug firm' ],
				[
					'/about/team/'            => '/services/team/',
					'/about/team/leadership/' => '/services/team/leadership/',
					'/company/team/'          => '/services/team/',
				],
			],
			'three levels'        => [
				[ 'about slug company', 'team slug people', 'leadership slug board', 'team slug crew', 'about slug firm' ],
				[
					'/about/team/leadership/'     => '/firm/crew/board/',
					'/company/team/leadership/'   => '/firm/crew/board/',
					'/company/people/leadership/' => '/firm/crew/board/',
					'/company/people/board/'      => '/firm/crew/board/',
					'/about/team/'                => '/firm/crew/',
				],
			],
			'parent in the Trash' => [
				[ 'about slug company', 'about trash', 'team slug people' ],
				[
					'/about/team/'            => '/people/',
					'/about/team/leadership/' => '/people/leadership/',
					'/company/team/'          => '/people/',
				],
			],
			'parent deleted'      => [
				[ 'about slug company', 'about trash', 'about delete', 'team slug people' ],
				[
					'/about/team/'   => '/people/',
					'/company/team/' => '/people/',
				],
			],
			'parent private'      => [
				[ 'about status private', 'about slug company', 'team slug people', 'about slug firm' ],
				[
					'/about/team/'   => '/firm/people/',
					'/company/team/' => '/firm/people/',
				],
			],
		];
	}

	/**
	 * @dataProvider changes_with_a_trash_in_between
	 * @param string[]             $steps    Steps for apply().
	 * @param array<string,string> $expected Targets keyed by old URL.
	 */
	public function test_the_earlier_urls_below_a_page_still_redirect_when_it_changes_after_a_trash( array $steps, array $expected ): void {
		$this->ids['board'] = $this->page( 'board', $this->ids['leadership'] );

		$this->apply( ...$steps );

		$this->assert_redirects( $expected );
	}

	/**
	 * @return array<string,array{0:string[],1:array<string,string>}>
	 */
	public static function changes_with_a_trash_in_between(): array {
		return [
			'renamed, trashed, renamed'                => [
				[ 'about slug company', 'leadership trash', 'team slug people' ],
				[
					'/about/team/leadership/board/'   => '/company/people/board/',
					'/company/team/leadership/board/' => '/company/people/board/',
				],
			],
			'renamed, trashed, restored, renamed'      => [
				[ 'about slug company', 'team trash', 'team restore', 'board slug council', 'team slug people' ],
				[
					'/about/team/leadership/board/'   => '/company/people/leadership/council/',
					'/company/team/leadership/board/' => '/company/people/leadership/council/',
				],
			],
			'moved, renamed above, trashed, renamed'   => [
				[ 'team parent services', 'services slug offers', 'leadership trash', 'team slug people' ],
				[
					'/services/team/leadership/board/' => '/offers/people/board/',
					'/offers/team/leadership/board/'   => '/offers/people/board/',
				],
			],
			'moved, trashed, renamed, restored, moved' => [
				[ 'team parent services', 'leadership trash', 'board slug council', 'leadership restore', 'leadership parent about' ],
				[
					'/about/team/leadership/board/'    => '/about/leadership/council/',
					'/services/team/leadership/board/' => '/about/leadership/council/',
				],
			],
		];
	}

	public function test_an_earlier_url_below_a_page_does_not_hide_those_of_a_page_that_moved_away(): void {
		$this->ids['board'] = $this->page( 'board', $this->ids['leadership'] );
		$this->ids['news']  = $this->page( 'news', $this->ids['services'] );

		$this->apply( 'about slug company', 'news parent team', 'news parent board', 'team slug people', 'news parent none', 'team slug crew' );

		$this->assert_redirects( [ '/company/team/leadership/board/news/' => '/news/' ] );
	}

	public function test_a_url_that_another_page_uses_now_is_not_recorded(): void {
		$this->apply( 'about slug company' );
		$this->ids['new']  = $this->page( 'about' );
		$this->ids['crew'] = $this->page( 'team', $this->ids['new'] );

		$this->apply( 'team slug people' );

		$this->assertSame( [ 'company/team' ], $this->ledger->paths_for( $this->ids['team'] ) );
		$this->apply( 'crew slug crew' );
		$this->assert_redirects(
			[
				'/about/team/'   => '/about/crew/',
				'/company/team/' => '/company/people/',
			]
		);
	}

	public function test_a_url_of_a_page_in_the_trash_is_not_recorded(): void {
		$this->apply( 'about slug company' );
		$this->ids['new']  = $this->page( 'about' );
		$this->ids['crew'] = $this->page( 'team', $this->ids['new'] );
		$this->apply( 'crew trash', 'team slug people' );

		$this->assertSame( [ 'company/team' ], $this->ledger->paths_for( $this->ids['team'] ) );
		$this->assert_redirects( [ '/about/team/' => '' ] );
	}

	public function test_a_url_that_the_page_never_had_is_not_recorded(): void {
		$this->ids['news'] = $this->page( 'news' );
		$this->apply( 'about slug company', 'news parent about', 'news slug blog' );

		$this->assertSame( [ 'news', 'company/news' ], $this->ledger->paths_for( $this->ids['news'] ) );
	}

	public function test_a_change_records_a_limited_number_of_earlier_urls_newest_first(): void {
		foreach ( range( 1, 60 ) as $n ) {
			$this->ledger->record( $this->ids['about'], "about-{$n}" );
		}

		$this->apply( 'team slug people' );

		$paths = $this->ledger->paths_for( $this->ids['team'] );
		$this->assertCount( 51, $paths, 'The old path and 50 earlier ones.' );
		$this->assertContains( 'about-60/team', $paths );
		$this->assertContains( 'about-11/team', $paths );
		$this->assertNotContains( 'about-10/team', $paths );
	}

	public function test_the_earlier_urls_below_a_page_count_towards_the_limit(): void {
		$this->ids['board'] = $this->page( 'board', $this->ids['leadership'] );
		$this->apply( 'leadership trash' );
		foreach ( range( 1, 60 ) as $n ) {
			$this->ledger->record( $this->ids['about'], "about-{$n}" );
		}

		$this->apply( 'team slug people' );

		$paths = [ ...$this->ledger->paths_for( $this->ids['team'] ), ...$this->ledger->paths_for( $this->ids['leadership'] ) ];
		$this->assertCount( 53, $paths, 'Three old ones and 50 earlier ones.' );
		$this->assertContains( 'about-60/team/leadership', $paths );
		$this->assertContains( 'about-44/team', $paths );
		$this->assertNotContains( 'about-43/team', $paths );
	}

	public function test_a_bulk_edit_of_a_page_and_its_subpage_keeps_the_earlier_url(): void {
		$this->apply( 'about slug company' );

		$this->bulk_edit( [ $this->ids['about'], $this->ids['team'] ], $this->ids['services'] );
		Harness::new_request();

		$this->assert_redirects( [ '/about/team/' => '/services/team/' ] );
	}

	public function test_only_warn_records_no_earlier_urls(): void {
		$this->apply( 'about slug company' );
		$this->use_mode( Settings::MODE_WARN );

		$this->apply( 'team slug people', 'team parent services' );

		$this->assertSame( [], $this->ledger->paths_for( $this->ids['team'] ) );
	}

	public function test_the_redirects_of_a_change_are_only_those_of_that_change(): void {
		$this->apply( 'about slug company', 'team slug people' );

		$pairs = new Pairs();
		$page  = $pairs->page( $pairs->collect_change( ( new Change_Log() )->latest( get_current_user_id() ) ), 1, 100 );
		$this->assertSame(
			[
				'/company/team/'            => '/company/people/',
				'/company/team/leadership/' => '/company/people/leadership/',
			],
			array_column( $page['pairs'], 'new', 'old' )
		);
		$this->assertContains( 'about/team', $this->ledger->paths_for( $this->ids['team'] ) );
	}

	public function test_a_failed_query_for_the_earlier_urls_does_not_stop_the_save(): void {
		$this->apply( 'about slug company' );
		$reports = Harness::while_failing(
			static fn( string $query ): bool => str_contains( $query, 'ORDER BY pm.meta_id DESC' ),
			fn(): ?array => $this->reports( fn() => $this->apply( 'team slug people' ) )
		);

		if ( null !== $reports ) {
			$this->assertCount( 1, $reports );
			$this->assertStringContainsString( 'record_save', $reports[0] );
		}

		$this->assertSame( 'company/people', get_page_uri( $this->ids['team'] ) );
		$this->assertSame( [ 'company/team' ], $this->ledger->paths_for( $this->ids['team'] ) );
	}

	/**
	 * @dataProvider restore_orders
	 * @param string[] $steps Steps for apply().
	 */
	public function test_a_subpage_moved_twice_goes_back_to_its_parent_in_any_order( array $steps ): void {
		$this->ids['board'] = $this->page( 'board', $this->ids['leadership'] );

		$this->apply( ...$steps );

		$this->assertSame( 'about/team/leadership/board', get_page_uri( $this->ids['board'] ) );
		$this->assertSame( 'about/team/leadership', get_page_uri( $this->ids['leadership'] ) );
		$this->assert_no_markers();
		$this->assert_redirects( [ '/about/team/leadership/board/' => '' ] );
	}

	/**
	 * @return array<string,array{0:string[]}>
	 */
	public static function restore_orders(): array {
		$trash = [ 'leadership trash', 'team trash', 'about trash' ];
		return [
			'last trashed first'  => [ [ ...$trash, 'about restore', 'team restore', 'leadership restore' ] ],
			'first trashed first' => [ [ ...$trash, 'leadership restore', 'team restore', 'about restore' ] ],
			'first, last, middle' => [ [ ...$trash, 'leadership restore', 'about restore', 'team restore' ] ],
			'middle, first, last' => [ [ ...$trash, 'team restore', 'leadership restore', 'about restore' ] ],
			'middle, last, first' => [ [ ...$trash, 'team restore', 'about restore', 'leadership restore' ] ],
			'last, first, middle' => [ [ ...$trash, 'about restore', 'leadership restore', 'team restore' ] ],
			'two of them'         => [ [ 'leadership trash', 'team trash', 'leadership restore', 'team restore' ] ],
		];
	}

	/**
	 * @dataProvider user_moves
	 * @param string[] $steps Steps for apply().
	 */
	public function test_a_subpage_that_a_user_moved_stays_there( array $steps ): void {
		$this->apply( ...$steps );

		$this->assertSame( $this->ids['services'], wp_get_post_parent_id( $this->ids['leadership'] ) );
		$this->assertSame( 'publish', get_post_status( $this->ids['leadership'] ) );
	}

	/**
	 * @return array<string,array{0:string[]}>
	 */
	public static function user_moves(): array {
		return [
			'between the two' => [ [ 'team trash', 'leadership parent services', 'about trash', 'team restore', 'about restore' ] ],
			'after the two'   => [ [ 'team trash', 'about trash', 'leadership parent services', 'team restore', 'about restore' ] ],
		];
	}

	public function test_a_url_between_two_moves_redirects_after_the_restore_if_it_was_used_for_an_hour(): void {
		$this->apply( 'team trash' );
		$this->age_moved_markers( $this->ids['team'], DAY_IN_SECONDS );
		$this->apply( 'about trash', 'team restore', 'about restore' );

		$this->assertSame( 'about/team/leadership', get_page_uri( $this->ids['leadership'] ), 'Precondition.' );
		$this->assert_redirects( [ '/about/leadership/' => '/about/team/leadership/' ] );
	}

	/**
	 * Asserts that no page has a marker.
	 */
	private function assert_no_markers(): void {
		foreach ( $this->ids as $slug => $id ) {
			$this->assertSame( [], $this->marked_ids( Markers::moved_key( $id ) ), $slug );
			$this->assertSame( [], $this->marked_ids( Markers::trashed_key( $id ) ), $slug );
		}
	}
}
