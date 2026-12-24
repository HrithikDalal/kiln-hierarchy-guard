<?php
/**
 * Tests for sites where another plugin adds a language in front of the path.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Redirects\Pairs;
use KilnHierarchyGuard\Redirects\Records;
use KilnHierarchyGuard\Redirects\Resolver;
use KilnHierarchyGuard\Redirects\Server;
use KilnHierarchyGuard\Root_List;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Trash\Change_Log;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Redirects\Server
 */
final class LanguagePathTest extends WP_UnitTestCase {

	use Trash_Fixtures;

	/**
	 * Page IDs, keyed by slug.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	/**
	 * Segments in front of the path, keyed by post ID.
	 *
	 * @var array<int,string>
	 */
	private array $fronts = [];

	private int $admin;

	/**
	 * Rewrite rules before the test.
	 *
	 * @var array<string,string>
	 */
	private array $rules_top;

	public function set_up(): void {
		global $wp_rewrite;
		parent::set_up();
		$this->rules_top = $wp_rewrite->extra_rules_top;
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		delete_option( Root_List::OPTION );
		delete_option( Root_List::TARGETS );
		Post_Types::reset();
		$this->set_permalink_structure( '/%postname%/' );
		$this->ids   = $this->make_tree();
		$this->admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin );
		Harness::new_request();
	}

	public function tear_down(): void {
		global $wp_rewrite;
		// Flushed rules of a post type remain after it is unregistered.
		$wp_rewrite->extra_rules_top = $this->rules_top;
		unregister_post_type( 'hg_docs' );
		Post_Types::reset();
		$this->set_permalink_structure( '' );
		// Core's list query parses the last requested URL.
		$this->go_to( home_url( '/' ) );
		parent::tear_down();
	}

	/**
	 * Adds segments in front of the path in the permalinks of posts, like a
	 * translation plugin.
	 *
	 * @param string $front Segments, such as `de`.
	 * @param int[]  $ids   Post IDs.
	 */
	private function put_in_front( string $front, array $ids ): void {
		$this->fronts += array_fill_keys( $ids, $front );
		$filter        = function ( string $url, $post ): string {
			$id = is_object( $post ) ? (int) $post->ID : (int) $post;
			return isset( $this->fronts[ $id ] ) ? str_replace( $this->home(), $this->home() . $this->fronts[ $id ] . '/', $url ) : $url;
		};
		add_filter( 'page_link', $filter, 10, 2 );
		add_filter( 'post_type_link', $filter, 10, 2 );
	}

	/**
	 * Returns what comes before the path in every permalink.
	 *
	 * @return string
	 */
	private function home(): string {
		return home_url( str_starts_with( (string) get_option( 'permalink_structure' ), '/index.php/' ) ? '/index.php/' : '/' );
	}

	/**
	 * Renames a page.
	 *
	 * @param string $slug Slug of the page in the tree.
	 * @param string $to   New slug.
	 */
	private function rename( string $slug, string $to ): void {
		wp_update_post(
			[
				'ID'        => $this->ids[ $slug ],
				'post_name' => $to,
			]
		);
	}

	/**
	 * Returns the URL that a request is redirected to, or null.
	 *
	 * @param string $path Path relative to the home URL.
	 * @return string|null
	 */
	private function sent( string $path ): ?string {
		$this->go_to( home_url( $path ) );
		return ( new Server( new Resolver( new Ledger() ) ) )->target_for_current_request()['url'] ?? null;
	}

	public function test_an_old_url_with_a_language_redirects_and_every_list_shows_it(): void {
		$this->put_in_front( 'de', $this->ids );
		$this->rename( 'about', 'firm' );

		$this->assertSame( home_url( '/de/company/firm/team/' ), $this->sent( '/de/company/about/team/' ) );
		$this->assertSame( home_url( '/de/company/firm/team/page/2/' ), $this->sent( '/de/company/about/team/page/2/' ) );
		$this->assertNull( $this->sent( '/fr/company/about/team/' ), 'The page isn’t in this language.' );

		$rows = ( new Records( new Ledger() ) )->page( '', '', 1 )['rows'];
		$this->assertContains( '/de/company/about/', array_column( $rows, 'old' ), 'Redirects tab.' );

		$pairs = new Pairs();
		$this->assertContains(
			[ '/de/company/about/team/', '/de/company/firm/team/' ],
			array_map( static fn( array $pair ): array => [ $pair['old'], $pair['new'] ], $pairs->page( $pairs->collect_change( ( new Change_Log() )->latest( $this->admin ) ), 1, 20 )['pairs'] ),
			'Window and CSV.'
		);
	}

	public function test_a_trashed_page_and_its_preview_show_the_language(): void {
		$this->put_in_front( 'de', $this->ids );
		$request = new WP_REST_Request( 'POST', '/kiln-hierarchy-guard/v1/trash-preview' );
		$request->set_body_params( [ 'ids' => [ $this->ids['about'] ] ] );

		$page = rest_do_request( $request )->get_data()['pages'][0];
		wp_trash_post( $this->ids['about'] );
		$pairs = new Pairs();

		$this->assertSame( '/de/company/about/', $page['path'] );
		$this->assertStringStartsWith( '/de/company/about/', $page['example']['from'] );
		$this->assertStringStartsWith( '/de/company/', $page['example']['to'] );
		$this->assertStringStartsWith( '/de/company/about__trashed/', $page['example']['kept'] );
		$this->assertSame( [ '/de/company/about/' ], array_column( $pairs->page( $pairs->collect_change( ( new Change_Log() )->latest( $this->admin ) ), 1, 20 )['unresolved'], 'old' ) );
	}

	public function test_a_custom_url_is_sent_for_the_old_url_with_the_language(): void {
		$this->put_in_front( 'de', $this->ids );
		$this->rename( 'about', 'firm' );
		$records = new Records( new Ledger() );
		$id      = (string) array_search( '/de/company/about/', array_column( $records->page( '', '', 1 )['rows'], 'old', 'id' ), true );

		$this->assertTrue( $records->save( $id, 'https://example.org/firma/', 301 ) );
		$this->assertSame( 'https://example.org/firma/', $this->sent( '/de/company/about/' ) );
		$this->assertNull( $this->sent( '/fr/company/about/' ) );
		$this->assertSame( Records::ERROR_OWN_URL, $records->save( $id, home_url( '/de/company/about/' ), 301 )->get_error_code() );
	}

	public function test_a_page_entered_with_its_language_is_the_target(): void {
		$this->put_in_front( 'de', $this->ids );
		// Core doesn't know the language in front of the path.
		add_filter( 'url_to_postid', static fn( string $url ): string => str_replace( home_url( '/de/' ), home_url( '/' ), $url ) );
		$ledger  = new Ledger();
		$records = new Records( $ledger );
		$save    = function ( string $path ) use ( $ledger, $records ): int {
			$ledger->record( $this->ids['about'], 'old-about' );
			$this->assertTrue( $records->save( Records::id( $this->ids['about'], 'page', 'old-about' ), $path, 0 ), $path );
			$holder = (int) $ledger->find( 'page', 'old-about' );
			$ledger->forget( $holder, 'old-about' );
			return $holder;
		};

		$this->assertSame( $this->ids['history'], $save( '/de/company/about/history/' ) );
		$this->assertSame( $this->ids['history'], $save( '/de/?page_id=' . $this->ids['history'] ) );
		$this->assertSame( $this->ids['history'], $save( '/?page_id=' . $this->ids['history'] ) );
		$this->assertSame( $this->ids['about'], $save( '/de/company/about/history/feed/' ) );
	}

	public function test_a_page_in_another_language_is_saved_as_a_url_and_the_old_url_stays(): void {
		$german = $this->page( 'ueber' );
		$this->put_in_front( 'de', [ $german ] );
		// Core doesn't know the language in front of the path.
		add_filter( 'url_to_postid', static fn( string $url ): string => str_replace( home_url( '/de/' ), home_url( '/' ), $url ) );
		$ledger  = new Ledger();
		$records = new Records( $ledger );
		$ledger->record( $german, 'alt' );
		$ledger->record( $this->ids['about'], 'old-about' );

		$this->assertTrue( $records->save( Records::id( $german, 'page', 'alt' ), '/company/about/', 301 ) );
		$this->assertTrue( $records->save( Records::id( $this->ids['about'], 'page', 'old-about' ), '/de/ueber/', 301 ) );

		$this->assertEqualsCanonicalizing( [ '/de/alt/', '/old-about/' ], array_column( $records->page( '', '', 1 )['rows'], 'old' ) );
		$this->assertSame( home_url( '/company/about/' ), $this->sent( '/de/alt/' ) );
		$this->assertSame( home_url( '/de/ueber/' ), $this->sent( '/old-about/' ) );

		$draft = $this->page( 'entwurf', 0, 'draft' );
		$this->put_in_front( 'de', [ $draft ] );
		$this->assertSame( Records::ERROR_UNPUBLISHED, $records->save( Records::id( $this->ids['about'], 'page', 'old-about' ), '/?page_id=' . $draft, 301 )->get_error_code() );
	}

	public function test_an_old_url_from_before_the_languages_were_added_still_redirects(): void {
		$german = $this->page( 'ueber' );
		$team   = $this->page( 'team', $german );
		$ledger = new Ledger();
		$ledger->record( $german, 'alt' );
		$this->put_in_front( 'de', [ $german, $team ] );

		$this->assertSame( home_url( '/de/ueber/' ), $this->sent( '/alt/' ) );
		$this->assertSame( home_url( '/de/ueber/team/' ), $this->sent( '/alt/team/' ) );
		$this->assertSame( home_url( '/de/ueber/team/' ), $this->sent( '/de/alt/team/' ) );
		$this->assertNull( $this->sent( '/fr/alt/team/' ) );
	}

	public function test_a_search_for_an_older_record_needs_its_language(): void {
		$this->put_in_front( 'de', $this->ids );
		$ledger = new Ledger();
		foreach ( [ 'old-1', 'old-2', 'old-3' ] as $path ) {
			$ledger->record( $this->ids['about'], $path );
		}
		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 1 );
		$found = static fn( string $search ): array => array_column( ( new Records( new Ledger() ) )->page( '', $search, 1 )['rows'], 'old' );

		$this->assertSame( [ '/de/old-3/' ], $found( '' ), 'Precondition: the others are older than those listed.' );
		$this->assertSame( [ '/de/old-1/' ], $found( '/de/old-1/' ) );
		$this->assertSame( [ '/de/old-1/' ], $found( home_url( '/de/old-1/' ) ) );
		$this->assertSame( [], $found( '/old-1/' ), 'Never a URL.' );
		$this->assertSame( [], $found( '/fr/old-1/' ) );
	}

	public function test_a_search_for_an_older_record_works_with_index_php_in_the_url(): void {
		$this->set_permalink_structure( '/index.php/%postname%/' );
		$ledger = new Ledger();
		foreach ( [ 'old-1', 'old-2' ] as $path ) {
			$ledger->record( $this->ids['about'], $path );
		}
		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 1 );

		$this->assertSame( [ '/index.php/old-1/' ], array_column( ( new Records( new Ledger() ) )->page( '', '/index.php/old-1/', 1 )['rows'], 'old' ) );
	}

	public function test_the_status_filter_gets_the_path_with_the_language_in_the_window_too(): void {
		$this->put_in_front( 'de', $this->ids );
		$paths = [];
		add_filter(
			'kiln_hierarchy_guard_redirect_status',
			static function ( int $status, $post, string $path ) use ( &$paths ): int {
				$paths[] = $path;
				return $status;
			},
			10,
			3
		);
		$this->rename( 'about', 'firm' );

		( new Pairs() )->collect_change( ( new Change_Log() )->latest( $this->admin ) );

		$this->assertContains( 'de/company/about/team', $paths );
		$this->assertNotContains( 'company/about/team', $paths );
	}

	/**
	 * Permalink structures and the segments in front of the path.
	 *
	 * @return array<string,array{0:string,1:string,2:string}>
	 */
	public static function forms(): array {
		return [
			'two segments' => [ '/%postname%/', 'language/de', '/' ],
			'index.php'    => [ '/index.php/%postname%/', 'de', '/index.php/' ],
		];
	}

	/**
	 * @dataProvider forms
	 *
	 * @param string $structure Permalink structure.
	 * @param string $front     Segments in front of the path.
	 * @param string $base      What comes before the segments.
	 */
	public function test_other_forms_of_the_url( string $structure, string $front, string $base ): void {
		$this->set_permalink_structure( $structure );
		$this->put_in_front( $front, $this->ids );
		$this->rename( 'about', 'firm' );

		$this->assertContains( $base . $front . '/company/about/', array_column( ( new Records( new Ledger() ) )->page( '', '', 1 )['rows'], 'old' ) );
		$_SERVER['PATH_INFO'] = '/' . $front . '/company/about/team/';
		$sent                 = $this->sent( $base . $front . '/company/about/team/' );
		unset( $_SERVER['PATH_INFO'] );
		$this->assertSame( home_url( $base . $front . '/company/firm/team/' ), $sent );
	}

	public function test_a_custom_post_type_has_the_language_before_its_prefix(): void {
		register_post_type(
			'hg_docs',
			[
				'public'       => true,
				'hierarchical' => true,
				'rewrite'      => [
					'slug'         => 'docs',
					'hierarchical' => true,
				],
			]
		);
		Post_Types::reset();
		$this->set_permalink_structure( '/%postname%/' );
		$guide = self::factory()->post->create(
			[
				'post_type' => 'hg_docs',
				'post_name' => 'guide',
			]
		);
		$this->put_in_front( 'de', [ $guide ] );
		wp_update_post(
			[
				'ID'        => $guide,
				'post_name' => 'handbook',
			]
		);

		$this->assertSame( home_url( '/de/docs/handbook/' ), $this->sent( '/de/docs/guide/' ) );
		$this->assertContains( '/de/docs/guide/', array_column( ( new Records( new Ledger() ) )->page( '', '', 1 )['rows'], 'old' ) );
	}

	public function test_a_page_called_de_is_an_ordinary_page(): void {
		$german = $this->page( 'de' );
		$about  = $this->page( 'about', $german );
		$this->page( 'team', $about );
		// Another plugin filters permalinks without changing the path.
		add_filter( 'page_link', static fn( string $url ): string => $url );
		wp_update_post(
			[
				'ID'        => $about,
				'post_name' => 'firm',
			]
		);
		$this->rename( 'about', 'us' );

		$this->assertSame( home_url( '/de/firm/team/' ), $this->sent( '/de/about/team/' ) );
		$this->assertNull( $this->sent( '/de/company/about/' ), 'Not the old URL of /company/us/.' );
		$this->assertSame( home_url( '/company/us/' ), $this->sent( '/company/about/' ) );
		$this->assertEqualsCanonicalizing( [ '/company/about/', '/de/about/' ], array_column( ( new Records( new Ledger() ) )->page( '', '', 1 )['rows'], 'old' ) );
	}
}
