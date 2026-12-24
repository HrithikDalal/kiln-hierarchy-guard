<?php
/**
 * Tests for the ledger of old paths.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Edge_Purge;
use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Read_Failed;
use KilnHierarchyGuard\Recent_Records;
use KilnHierarchyGuard\Redirects\Overrides;
use KilnHierarchyGuard\Root_List;
use KilnHierarchyGuard\Settings;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Ledger
 */
final class LedgerTest extends WP_UnitTestCase {

	private Ledger $ledger;

	private int $about;

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings::OPTION );
		delete_option( Root_List::OPTION );
		delete_option( Root_List::TARGETS );
		delete_option( Recent_Records::OPTION );
		delete_option( Recent_Records::STATE );
		wp_clear_scheduled_hook( Recent_Records::REBUILD_HOOK );
		Post_Types::reset();
		$this->set_permalink_structure( '/%postname%/' );
		$this->ledger = new Ledger();
		$this->about  = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'about',
			]
		);
	}

	public function tear_down(): void {
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	public function test_key_hashes_type_and_path_inside_the_index_prefix_length(): void {
		$key = Ledger::key( 'page', 'about/team' );
		$this->assertStringStartsWith( Ledger::KEY_PREFIX, $key );
		$this->assertSame( Ledger::KEY_PREFIX . md5( 'page:about/team' ), $key );
		$this->assertLessThan( 191, strlen( $key ) );
		$this->assertNotSame( $key, Ledger::key( 'hg_docs', 'about/team' ), 'Keys are scoped by post type.' );
	}

	public function test_record_stores_one_entry(): void {
		$this->assertTrue( $this->ledger->record( $this->about, 'about-us' ) );
		$this->assertSame( [ 'about-us' ], $this->ledger->paths_for( $this->about ) );
		$this->assertSame( 'about-us', get_post_meta( $this->about, Ledger::key( 'page', 'about-us' ), true ) );
	}

	/**
	 * Methods that change a record, and the URLs that they purge.
	 *
	 * @return array<string,string[]>
	 */
	public static function purge_sites(): array {
		return [
			'record'                   => [ '/old-about/' ],
			'record_root'              => [ '/section/' ],
			'set_target'               => [ '/old-about/' ],
			'forget'                   => [ '/old-about/' ],
			'forget_root'              => [ '/section/' ],
			'claim'                    => [ '/spot/' ],
			'prune'                    => [ '/about-us/' ],
			'record_root past the cap' => [ '/root-1/', '/newest/' ],
		];
	}

	/**
	 * Runs in a separate process, because it loads stubs of VIP's functions.
	 *
	 * @dataProvider purge_sites
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @param string ...$urls Expected URLs, in order.
	 */
	public function test_each_change_to_an_old_url_s_record_purges_it_from_a_vip_edge_cache( string ...$urls ): void {
		require_once __DIR__ . '/stubs/vip.php';
		$site = (string) $this->dataName();
		$spot = $this->arrange_purge_site( $site );
		$this->forget_purges();

		$this->purge_site( $site, $spot );

		$this->assertSame( array_map( 'home_url', $urls ), $GLOBALS['kiln_hierarchy_guard_purged'], 'VIP\'s current function, for each URL this method changed.' );
		$this->assertSame( [], $GLOBALS['kiln_hierarchy_guard_purged_deprecated'] );
	}

	/**
	 * Creates the record or page that a method needs.
	 *
	 * @param string $site Name of the data set.
	 * @return int ID of the page that takes the path in claim(), or 0.
	 */
	private function arrange_purge_site( string $site ): int {
		global $wpdb;
		switch ( $site ) {
			case 'set_target':
			case 'forget':
				$this->ledger->record( $this->about, 'old-about' );
				break;
			case 'forget_root':
				$this->ledger->record_root( 'page', 'section' );
				break;
			case 'claim':
				$this->ledger->record( $this->about, 'spot' );
				$spot = self::factory()->post->create(
					[
						'post_type' => 'page',
						'post_name' => 'spot-new',
					]
				);
				// Change the slug without a save, so that only claim() runs.
				$wpdb->update( $wpdb->posts, [ 'post_name' => 'spot' ], [ 'ID' => $spot ] );
				clean_post_cache( $spot );
				return $spot;
			case 'record_root past the cap':
				update_option( Root_List::OPTION, [ 'page' => array_map( static fn( int $i ): string => "root-{$i}", range( 1, Root_List::CAP ) ) ], false );
				break;
			case 'prune':
				$this->ledger->record( $this->about, 'about-us' );
				// Change the slug without a save, so that only prune() runs.
				$wpdb->update( $wpdb->posts, [ 'post_name' => 'about-us' ], [ 'ID' => $this->about ] );
				clean_post_cache( $this->about );
				break;
		}
		return 0;
	}

	/**
	 * Runs the method of a data set.
	 *
	 * @param string $site Name of the data set.
	 * @param int    $spot ID of the page that takes the path in claim().
	 */
	private function purge_site( string $site, int $spot ): void {
		switch ( $site ) {
			case 'record':
				$this->ledger->record( $this->about, 'old-about' );
				break;
			case 'record_root':
				$this->ledger->record_root( 'page', 'section' );
				break;
			case 'set_target':
				$this->ledger->set_target( 'page', 'old-about', $this->about, 'https://example.org/', 302 );
				break;
			case 'forget':
				$this->ledger->forget( $this->about, 'old-about' );
				break;
			case 'forget_root':
				$this->ledger->forget_root( 'page', 'section' );
				break;
			case 'claim':
				$this->ledger->claim( get_post( $spot ) );
				break;
			case 'prune':
				$this->ledger->prune( $this->about );
				break;
			case 'record_root past the cap':
				$this->ledger->record_root( 'page', 'newest' );
				break;
		}
	}

	/**
	 * Runs in a separate process, because it loads stubs of VIP's functions.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_page_moved_back_to_its_old_url_purges_that_url_from_a_vip_edge_cache(): void {
		require_once __DIR__ . '/stubs/vip.php';
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'about-us',
			]
		);
		$this->forget_purges();

		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'about',
			]
		);

		$this->assertSame( [ home_url( '/about-us/' ), home_url( '/about/' ) ], $GLOBALS['kiln_hierarchy_guard_purged'], 'The edge forgets the redirect it keeps for /about/, which now leads to the page itself.' );
	}

	/**
	 * Clears the purged URLs and the calls recorded by the stubs.
	 */
	private function forget_purges(): void {
		$GLOBALS['kiln_hierarchy_guard_purged']            = [];
		$GLOBALS['kiln_hierarchy_guard_purged_deprecated'] = [];
		$purged = new \ReflectionProperty( Edge_Purge::class, 'purged' );
		Harness::open( $purged );
		$purged->setValue( null, [] );
	}

	public function test_a_url_target_on_this_site_is_kept_as_a_path_and_follows_the_site_to_a_new_domain(): void {
		$this->ledger->record( $this->about, 'old-about' );
		$this->ledger->set_target( 'page', 'old-about', $this->about, home_url( '/news/?ref=old#latest' ), 302 );
		$this->ledger->record_root( 'page', 'archive' );
		$this->ledger->set_target( 'page', 'archive', 0, home_url( '/blog/' ), 0 );
		$this->ledger->record( $this->about, 'elsewhere' );
		$this->ledger->set_target( 'page', 'elsewhere', $this->about, 'https://jobs.example.org/open/', 0 );

		$this->assertSame( '/news/?ref=old#latest', get_post_meta( $this->about, Ledger::target_key( 'page', 'old-about' ), true )['url'], 'Stored as a path.' );
		$this->assertSame( '/blog/', get_option( Root_List::TARGETS )['page']['archive']['url'] );
		$this->assertSame( 'https://jobs.example.org/open/', get_post_meta( $this->about, Ledger::target_key( 'page', 'elsewhere' ), true )['url'], 'Another site’s URL stays as it is.' );

		$moved = static fn(): string => 'https://new.example.com';
		add_filter( 'pre_option_home', $moved );
		wp_cache_set_last_changed( Ledger::CACHE_GROUP );
		$target = $this->ledger->target( 'page', 'old-about', $this->about );
		$root   = $this->ledger->target( 'page', 'archive', 0 );
		remove_filter( 'pre_option_home', $moved );

		$this->assertSame(
			[
				'url'  => 'https://new.example.com/news/?ref=old#latest',
				'code' => 302,
			],
			$target,
			'Read against the home URL, as after an import on a new domain.'
		);
		$this->assertSame( 'https://new.example.com/blog/', $root['url'] );
	}

	public function test_a_target_kept_as_a_path_is_read_with_the_home_url_s_scheme_whatever_the_request_s(): void {
		$https = $_SERVER['HTTPS'] ?? null;
		$home  = static fn(): string => 'http://example.org';
		add_filter( 'pre_option_home', $home );
		try {
			$this->ledger->record( $this->about, 'old-about' );
			$this->ledger->set_target( 'page', 'old-about', $this->about, 'http://example.org/news/?ref=old#latest', 0 );
			$_SERVER['HTTPS'] = 'on';
			wp_cache_set_last_changed( Ledger::CACHE_GROUP );

			$this->assertSame( 'http://example.org/news/?ref=old#latest', $this->ledger->target( 'page', 'old-about', $this->about )['url'], 'An admin forced to SSL reads what the home URL says.' );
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
	 * URLs entered on a site at http://example.org/blog, with the stored and the
	 * returned value.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function same_site_forms(): array {
		return [
			'the home URL without its slash' => [ 'http://example.org/blog', '/', 'http://example.org/blog/' ],
			'the home URL with its slash'    => [ 'http://example.org/blog/', '/', 'http://example.org/blog/' ],
			'the home URL with a query'      => [ 'http://example.org/blog?ref=1', '/?ref=1', 'http://example.org/blog/?ref=1' ],
			'a page, query and fragment'     => [ 'http://example.org/blog/about/?a=1#team', '/about/?a=1#team', 'http://example.org/blog/about/?a=1#team' ],
			'the other scheme'               => [ 'https://example.org/blog/about/', '/about/', 'http://example.org/blog/about/' ],
			'an upper-case host'             => [ 'http://EXAMPLE.org/blog/about/', '/about/', 'http://example.org/blog/about/' ],
			'an upper-case home path'        => [ 'http://example.org/BLOG/about/', '/about/', 'http://example.org/blog/about/' ],
			'another port'                   => [ 'http://example.org:8080/blog/about/', 'http://example.org:8080/blog/about/', 'http://example.org:8080/blog/about/' ],
			'the www host'                   => [ 'http://www.example.org/blog/about/', 'http://www.example.org/blog/about/', 'http://www.example.org/blog/about/' ],
			'a path outside the home path'   => [ 'http://example.org/other/', 'http://example.org/other/', 'http://example.org/other/' ],
			'a path starting like the home'  => [ 'http://example.org/blogroll/', 'http://example.org/blogroll/', 'http://example.org/blogroll/' ],
			'a doubled slash after the home' => [ 'http://example.org/blog//about/?a=1', 'http://example.org/blog//about/?a=1', 'http://example.org/blog//about/?a=1' ],
			'slashes that look like a host'  => [ 'http://example.org/blog///evil.example/x', 'http://example.org/blog///evil.example/x', 'http://example.org/blog///evil.example/x' ],
		];
	}

	/**
	 * @dataProvider same_site_forms
	 *
	 * @param string $typed  Entered URL.
	 * @param string $stored Stored value.
	 * @param string $read   Returned value.
	 */
	public function test_a_target_on_a_site_in_a_subdirectory_is_kept_as_a_path_only_when_it_is_under_the_home_url( string $typed, string $stored, string $read ): void {
		$home = static fn(): string => 'http://example.org/blog';
		add_filter( 'pre_option_home', $home );
		$this->ledger->record( $this->about, 'old-about' );
		$this->ledger->set_target( 'page', 'old-about', $this->about, $typed, 0 );
		wp_cache_set_last_changed( Ledger::CACHE_GROUP );
		$target = $this->ledger->target( 'page', 'old-about', $this->about );
		remove_filter( 'pre_option_home', $home );

		$this->assertSame( $stored, get_post_meta( $this->about, Ledger::target_key( 'page', 'old-about' ), true )['url'] );
		$this->assertSame( $read, $target['url'] );
	}

	public function test_a_row_another_plugin_refuses_is_no_entry_and_changes_nothing_else(): void {
		$refuse = static fn( $check, $object_id, $meta_key ) => str_starts_with( (string) $meta_key, Ledger::KEY_PREFIX ) ? false : $check;
		add_filter( 'add_post_metadata', $refuse, 20, 3 );
		$before = wp_cache_get_last_changed( Ledger::CACHE_GROUP );

		$recorded = $this->ledger->record( $this->about, 'refused' );
		$aliased  = $this->ledger->record_alias( 'page', $this->about, 'refused-alias' );
		remove_filter( 'add_post_metadata', $refuse, 20 );

		$this->assertFalse( $recorded, 'Nothing was written.' );
		$this->assertFalse( $aliased, 'So the trash does not remember an alias that does not exist.' );
		$this->assertSame( $before, wp_cache_get_last_changed( Ledger::CACHE_GROUP ), 'No cached lookup is dropped for it.' );
		$this->assertFalse( $this->ledger->holds( $this->about, 'refused' ) );
	}

	public function test_holds_says_whether_a_post_holds_a_path(): void {
		$other = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$this->ledger->record( $this->about, 'about-us' );

		$this->assertTrue( $this->ledger->holds( $this->about, 'about-us' ) );
		$this->assertFalse( $this->ledger->holds( $other, 'about-us' ), 'Another post does not.' );
		$this->assertFalse( $this->ledger->holds( $this->about, 'about-them' ) );
		$this->assertFalse( $this->ledger->holds( 999999, 'about-us' ), 'An unknown post holds nothing.' );
	}

	public function test_forget_and_prune_report_a_delete_another_plugin_refuses(): void {
		global $wpdb;
		$this->ledger->record( $this->about, 'kept' );
		$this->ledger->record( $this->about, 'about-us' );
		$wpdb->update( $wpdb->posts, [ 'post_name' => 'about-us' ], [ 'ID' => $this->about ] );
		clean_post_cache( $this->about );
		$refuse = static fn( $check, $object_id, $meta_key ) => str_starts_with( (string) $meta_key, Ledger::KEY_PREFIX ) ? false : $check;
		add_filter( 'delete_post_metadata', $refuse, 20, 3 );
		$before = wp_cache_get_last_changed( Ledger::CACHE_GROUP );

		$forgot = $this->ledger->forget( $this->about, 'kept' );
		$pruned = $this->ledger->prune( $this->about );
		remove_filter( 'delete_post_metadata', $refuse, 20 );

		$this->assertFalse( $forgot );
		$this->assertSame( 0, $pruned );
		$this->assertSame( $before, wp_cache_get_last_changed( Ledger::CACHE_GROUP ) );
		$this->assertSame( [ 'kept', 'about-us' ], $this->ledger->paths_for( $this->about ) );
	}

	public function test_an_entry_whose_delete_another_plugin_refuses_keeps_its_override(): void {
		global $wpdb;
		$this->ledger->record( $this->about, 'kept' );
		$this->ledger->record( $this->about, 'about-us' );
		$this->ledger->record( $this->about, 'spot' );
		foreach ( [ 'kept', 'about-us', 'spot' ] as $path ) {
			$this->ledger->set_target( 'page', $path, $this->about, 'https://example.org/' . $path . '/', 302 );
		}
		$spot = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$wpdb->update( $wpdb->posts, [ 'post_name' => 'spot' ], [ 'ID' => $spot ] );
		clean_post_cache( $spot );
		$wpdb->update( $wpdb->posts, [ 'post_name' => 'about-us' ], [ 'ID' => $this->about ] );
		clean_post_cache( $this->about );
		$refuse = static fn( $check, $object_id, $meta_key ) => str_starts_with( (string) $meta_key, Ledger::KEY_PREFIX ) ? false : $check;
		add_filter( 'delete_post_metadata', $refuse, 20, 3 );

		$forgot  = $this->ledger->forget( $this->about, 'kept' );
		$pruned  = $this->ledger->prune( $this->about );
		$claimed = $this->ledger->claim( get_post( $spot ) );
		remove_filter( 'delete_post_metadata', $refuse, 20 );

		$this->assertSame( [ false, 0, false ], [ $forgot, $pruned, $claimed ] );
		foreach ( [ 'kept', 'about-us', 'spot' ] as $path ) {
			$this->assertSame(
				[
					'url'  => 'https://example.org/' . $path . '/',
					'code' => 302,
				],
				get_post_meta( $this->about, Ledger::target_key( 'page', $path ), true ),
				'The record stays, and so does where it points: ' . $path
			);
		}
	}

	public function test_set_target_says_whether_the_override_is_stored_now(): void {
		$this->ledger->record( $this->about, 'old-about' );
		$refuse = static fn( $check, $object_id, $meta_key ) => str_starts_with( (string) $meta_key, Ledger::TARGET_PREFIX ) ? false : $check;

		add_filter( 'update_post_metadata', $refuse, 20, 3 );
		$refused = $this->ledger->set_target( 'page', 'old-about', $this->about, 'https://example.org/new/', 301 );
		remove_filter( 'update_post_metadata', $refuse, 20 );
		$this->assertFalse( $refused, 'Another plugin refused the write.' );
		$this->assertFalse( metadata_exists( 'post', $this->about, Ledger::target_key( 'page', 'old-about' ) ) );

		$this->assertTrue( $this->ledger->set_target( 'page', 'old-about', $this->about, 'https://example.org/new/', 301 ) );
		$this->assertTrue( $this->ledger->set_target( 'page', 'old-about', $this->about, 'https://example.org/new/', 301 ), 'The same value again is stored, though core reports no change.' );

		add_filter( 'delete_post_metadata', $refuse, 20, 3 );
		$kept = $this->ledger->set_target( 'page', 'old-about', $this->about, '', 0 );
		remove_filter( 'delete_post_metadata', $refuse, 20 );
		$this->assertFalse( $kept, 'Another plugin refused the removal.' );

		$this->assertTrue( $this->ledger->set_target( 'page', 'old-about', $this->about, '', 0 ) );
		$this->assertTrue( $this->ledger->set_target( 'page', 'old-about', $this->about, '', 0 ), 'Nothing to remove: none is stored, as asked.' );
		$this->ledger->record_root( 'page', 'section' );
		$this->assertTrue( $this->ledger->set_target( 'page', 'section', 0, '', 302 ), 'A root-list entry\'s override.' );
	}

	/**
	 * Returns the number of override rows of About in the database.
	 *
	 * @return int
	 */
	private function stored_targets(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s", $this->about, $wpdb->esc_like( Ledger::TARGET_PREFIX ) . '%' ) );
	}

	public function test_an_override_saved_while_its_entry_is_deleted_is_not_kept(): void {
		global $wpdb;
		$this->ledger->record( $this->about, 'old-about' );
		$this->ledger->paths_for( $this->about );
		// Another request deletes the entry just before the override is stored.
		$delete = function ( $check, $post_id, $key ) use ( $wpdb ) {
			if ( Ledger::target_key( 'page', 'old-about' ) === $key ) {
				$wpdb->delete(
					$wpdb->postmeta,
					[
						'post_id'  => $post_id,
						'meta_key' => Ledger::key( 'page', 'old-about' ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Test data.
					]
				);
			}
			return $check;
		};
		add_filter( 'update_post_metadata', $delete, 20, 3 );
		$saved = $this->ledger->set_target( 'page', 'old-about', $this->about, 'https://example.org/new/', 0 );
		remove_filter( 'update_post_metadata', $delete, 20 );

		$this->assertFalse( $saved );
		$this->assertSame( 0, $this->stored_targets() );
	}

	public function test_an_override_stored_while_its_entry_is_deleted_goes_with_it(): void {
		global $wpdb;
		$this->ledger->record( $this->about, 'old-about' );
		// Another request stores an override just before the entry is deleted.
		$store = function ( $check, $post_id, $key ) use ( $wpdb ) {
			if ( Ledger::key( 'page', 'old-about' ) === $key ) {
				$wpdb->insert(
					$wpdb->postmeta,
					[
						'post_id'    => $post_id,
						'meta_key'   => Ledger::target_key( 'page', 'old-about' ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Test data.
						'meta_value' => maybe_serialize( Overrides::to_store( 'https://example.org/new/', 0 ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Test data.
					]
				);
			}
			return $check;
		};
		add_filter( 'delete_post_metadata', $store, 20, 3 );
		$deleted = $this->ledger->forget( $this->about, 'old-about' );
		remove_filter( 'delete_post_metadata', $store, 20 );

		$this->assertTrue( $deleted );
		$this->assertSame( 0, $this->stored_targets() );
	}

	public function test_a_new_entry_never_uses_an_override_left_over_from_a_deleted_one(): void {
		$this->ledger->record( $this->about, 'old-about' );
		$this->ledger->set_target( 'page', 'old-about', $this->about, 'https://example.org/stale/', 0 );
		$refuse = static fn( $check, $object_id, $meta_key ) => str_starts_with( (string) $meta_key, Ledger::TARGET_PREFIX ) ? false : $check;
		add_filter( 'delete_post_metadata', $refuse, 20, 3 );
		$this->ledger->forget( $this->about, 'old-about' );
		$this->assertSame( 1, $this->stored_targets(), 'Precondition: the override could not be removed.' );
		$this->assertFalse( $this->ledger->record( $this->about, 'old-about' ), 'It still can’t be removed.' );
		remove_filter( 'delete_post_metadata', $refuse, 20 );

		$this->assertTrue( $this->ledger->record( $this->about, 'old-about' ) );
		$this->assertNull( $this->ledger->target( 'page', 'old-about', $this->about ) );
	}

	public function test_a_read_of_an_override_that_fails_is_reported_and_not_kept(): void {
		$this->ledger->record( $this->about, 'old-about' );
		$this->ledger->set_target( 'page', 'old-about', $this->about, 'https://example.org/new/', 302 );
		$key  = Ledger::target_key( 'page', 'old-about' );
		$read = static fn( string $query ): bool => str_starts_with( $query, 'SELECT meta_value FROM' ) && str_contains( $query, $key );

		$failed = false;
		try {
			Harness::while_failing( $read, fn() => $this->ledger->target( 'page', 'old-about', $this->about ) );
		} catch ( Read_Failed ) {
			$failed = true;
		}
		$this->assertTrue( $failed, 'A read that failed is no answer, not "no override".' );

		$this->assertSame(
			[
				'url'  => 'https://example.org/new/',
				'code' => 302,
			],
			$this->ledger->target( 'page', 'old-about', $this->about ),
			'The next read reads again: the failure was not cached.'
		);
	}

	public function test_a_read_of_an_override_whose_connection_is_lost_is_reported_and_not_kept(): void {
		// wpdb reports an error when it escapes a value without a connection.
		$this->setExpectedIncorrectUsage( 'wpdb' );
		$this->ledger->record( $this->about, 'old-about' );
		$this->ledger->set_target( 'page', 'old-about', $this->about, 'https://example.org/new/', 302 );

		$failed = false;
		try {
			Harness::while_disconnected( fn() => $this->ledger->target( 'page', 'old-about', $this->about ) );
		} catch ( Read_Failed ) {
			$failed = true;
		}
		$this->assertTrue( $failed, 'A query core answered false, with no error message, is no answer either.' );

		$this->assertSame(
			[
				'url'  => 'https://example.org/new/',
				'code' => 302,
			],
			$this->ledger->target( 'page', 'old-about', $this->about ),
			'The next read reads again: nothing was cached.'
		);
	}

	public function test_a_lookup_of_holders_that_fails_is_reported_and_not_kept(): void {
		$team = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'team',
			]
		);
		$this->ledger->record( $team, 'company/team' );
		$this->ledger->record_root( 'page', 'company' );
		$seek = static fn( string $query ): bool => str_starts_with( $query, 'SELECT pm.meta_key, pm.post_id FROM' );

		$failed = false;
		try {
			Harness::while_failing( $seek, fn() => $this->ledger->find_prefixes( 'page', 'company/team' ) );
		} catch ( Read_Failed ) {
			$failed = true;
		}
		$this->assertTrue( $failed, 'A lookup that failed is no answer, not "only the root list holds these".' );

		$this->assertSame(
			[
				'company/team' => $team,
				'company'      => 0,
			],
			$this->ledger->find_prefixes( 'page', 'company/team' ),
			'The next lookup reads again: the failure was not cached.'
		);
	}

	public function test_record_is_idempotent(): void {
		$this->assertTrue( $this->ledger->record( $this->about, 'about-us' ) );
		$this->assertFalse( $this->ledger->record( $this->about, 'about-us' ) );
		$this->assertCount( 1, $this->ledger->paths_for( $this->about ) );
	}

	public function test_record_refuses_the_current_path_and_empty_paths(): void {
		$this->assertFalse( $this->ledger->record( $this->about, 'about' ) );
		$this->assertFalse( $this->ledger->record( $this->about, '' ) );
		$this->assertSame( [], $this->ledger->paths_for( $this->about ) );
	}

	public function test_record_respects_the_should_record_filter(): void {
		add_filter( 'kiln_hierarchy_guard_should_record', '__return_false' );
		$this->assertFalse( $this->ledger->record( $this->about, 'about-us' ) );
		remove_filter( 'kiln_hierarchy_guard_should_record', '__return_false' );
	}

	public function test_record_ignores_unknown_posts(): void {
		$this->assertFalse( $this->ledger->record( 999999, 'about-us' ) );
	}

	public function test_prune_removes_the_entry_equal_to_the_current_path(): void {
		global $wpdb;

		$this->ledger->record( $this->about, 'old-about' );

		// Change the slug without a save, so that only prune() runs.
		$wpdb->update( $wpdb->posts, [ 'post_name' => 'old-about' ], [ 'ID' => $this->about ] );
		clean_post_cache( $this->about );

		$this->assertSame( 1, $this->ledger->prune( $this->about ) );
		$this->assertSame( [], $this->ledger->paths_for( $this->about ) );
		$this->assertSame( 0, $this->ledger->prune( $this->about ) );
	}

	public function test_find_returns_the_post_for_a_recorded_path(): void {
		$this->ledger->record( $this->about, 'about-us' );

		$this->assertSame( $this->about, $this->ledger->find( 'page', 'about-us' ) );
		$this->assertNull( $this->ledger->find( 'page', 'nope' ) );
		$this->assertNull( $this->ledger->find( 'post', 'about-us' ), 'Lookups are scoped by post type.' );
	}

	public function test_find_prefers_the_newest_entry_when_two_posts_share_an_old_path(): void {
		$other = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'other',
			]
		);
		$this->ledger->record( $this->about, 'shared' );
		$this->ledger->record( $other, 'shared' );

		$this->assertSame( $other, $this->ledger->find( 'page', 'shared' ) );
	}

	public function test_find_caches_a_hit_until_the_ledger_changes_and_never_a_miss(): void {
		$this->assertNull( $this->ledger->find( 'page', 'later' ) );
		$queries = get_num_queries();
		$this->assertNull( $this->ledger->find( 'page', 'later' ) );
		$this->assertSame( 1, get_num_queries() - $queries, 'A miss is read again: caching it would let a crawl fill the cache.' );

		$this->ledger->record( $this->about, 'later' );
		$this->assertSame( $this->about, $this->ledger->find( 'page', 'later' ) );
		$queries = get_num_queries();
		$this->assertSame( $this->about, $this->ledger->find( 'page', 'later' ) );
		$this->assertSame( 0, get_num_queries() - $queries, 'A repeated hit is served from cache.' );

		$this->ledger->forget( $this->about, 'later' );
		$this->assertNull( $this->ledger->find( 'page', 'later' ), 'A ledger write invalidates the cached hit.' );
	}

	public function test_any_record_is_a_post_entry_or_a_root_entry_of_any_type_read_once_until_the_ledger_changes(): void {
		$this->assertFalse( Ledger::has_any_record(), 'Nothing recorded yet.' );

		$this->ledger->record_root( 'hg_docs', 'manuals' );
		$this->assertTrue( Ledger::has_any_record(), 'A root entry alone, of a type not ticked.' );
		$queries = get_num_queries();
		$this->assertTrue( Ledger::has_any_record() );
		$this->assertSame( $queries, get_num_queries(), 'Asked again, served from cache.' );

		$this->ledger->forget_root( 'hg_docs', 'manuals' );
		$this->assertFalse( Ledger::has_any_record(), 'The last root entry gone.' );

		$this->ledger->record( $this->about, 'old-about' );
		$this->assertTrue( Ledger::has_any_record(), 'A post entry alone.' );
	}

	public function test_a_check_for_any_record_that_fails_is_not_kept_as_none(): void {
		global $wpdb;

		// Add the row directly, so that the cache isn't invalidated.
		$wpdb->insert(
			$wpdb->postmeta,
			[
				'post_id'    => $this->about,
				'meta_key'   => Ledger::key( 'page', 'old-about' ),
				'meta_value' => 'old-about', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Test data.
			]
		);
		$break  = static fn( string $query ): string => str_starts_with( $query, 'SELECT 1 FROM' ) && str_contains( $query, 'WHERE meta_key LIKE' ) ? 'SELECT nope FROM nowhere' : $query;
		$errors = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );
		$failed = Ledger::has_any_record();
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $errors );

		$this->assertFalse( $failed, 'A check that failed shows nothing for this load.' );
		$this->assertTrue( Ledger::has_any_record(), 'The next load reads again.' );
	}

	public function test_a_lookup_whose_root_list_read_fails_is_reported_and_not_kept(): void {
		global $wpdb;
		$team = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'team',
			]
		);
		$this->ledger->record( $team, 'company/team' );
		$this->ledger->record_root( 'page', 'company' );
		// A page in the Trash with the same old path.
		$gone = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'gone',
			]
		);
		$this->ledger->record( $gone, 'company' );
		$wpdb->update( $wpdb->posts, [ 'post_status' => 'trash' ], [ 'ID' => $gone ] );
		clean_post_cache( $gone );
		$read = static fn( string $query ): bool => str_contains( $query, "option_name = '" . Root_List::OPTION . "'" );

		// The holders of the path are cached. The root list is read on each lookup.
		$this->assertSame( [ 'company' => 0 ], $this->ledger->find_prefixes( 'page', 'company' ) );
		foreach ( [
			'holders'               => 'company/team',
			'a holder in the trash' => 'company',
		] as $what => $path ) {
			wp_cache_delete( Root_List::OPTION, 'options' );
			$thrown = false;
			try {
				Harness::while_failing( $read, fn() => $this->ledger->find_prefixes( 'page', $path ) );
			} catch ( Read_Failed ) {
				$thrown = true;
			}
			$this->assertTrue( $thrown, $what . ': not read as "the root list holds none".' );
		}

		$this->assertSame(
			[
				'company/team' => $team,
				'company'      => 0,
			],
			$this->ledger->find_prefixes( 'page', 'company/team' ),
			'The next lookup reads again: nothing was cached.'
		);
	}

	public function test_a_check_for_any_record_whose_root_list_read_fails_is_not_kept_as_none(): void {
		// Only the root list has a record.
		$this->ledger->record_root( 'page', 'old' );
		wp_cache_delete( Root_List::OPTION, 'options' );
		$read = static fn( string $query ): bool => str_contains( $query, "option_name = '" . Root_List::OPTION . "'" );

		$this->assertFalse( Harness::while_failing( $read, [ Ledger::class, 'has_any_record' ] ), 'A check that failed shows nothing for this load.' );
		$this->assertTrue( Ledger::has_any_record(), 'The next load reads again: no for an hour was not kept.' );
	}

	public function test_a_lookup_reads_the_root_list_s_row_once_for_all_the_prefixes_it_reads(): void {
		$this->ledger->record_root( 'page', 'old' );
		$this->ledger->record_root( 'page', 'old/a/b' );
		wp_cache_delete( Root_List::OPTION, 'options' );
		$reads = 0;
		$count = static function ( string $query ) use ( &$reads ): string {
			$reads += (int) str_contains( $query, "option_name = '" . Root_List::OPTION . "'" );
			return $query;
		};
		add_filter( 'query', $count );

		$found = $this->ledger->find_prefixes( 'page', 'old/a/b/c/d' );
		remove_filter( 'query', $count );

		$this->assertSame(
			[
				'old/a/b/c/d' => null,
				'old/a/b/c'   => null,
				'old/a/b'     => 0,
				'old/a'       => null,
				'old'         => 0,
			],
			$found
		);
		$this->assertSame( 1, $reads );
	}

	public function test_root_paths_are_found_as_zero_and_capped(): void {
		$this->ledger->record_root( 'page', 'company' );

		$this->assertSame( 0, $this->ledger->find( 'page', 'company' ) );
		$this->assertNull( $this->ledger->find( 'hg_docs', 'company' ) );

		for ( $i = 0; $i < 205; $i++ ) {
			$this->ledger->record_root( 'page', 'old-' . $i );
		}
		$stored = get_option( Root_List::OPTION );
		$this->assertCount( 200, $stored['page'] );
		$this->assertNull( $this->ledger->find( 'page', 'company' ), 'The oldest entries fall off the end.' );
		$this->assertSame( 0, $this->ledger->find( 'page', 'old-204' ) );
	}

	public function test_a_post_entry_wins_over_a_root_entry(): void {
		$this->ledger->record_root( 'page', 'about-us' );
		$this->ledger->record( $this->about, 'about-us' );

		$this->assertSame( $this->about, $this->ledger->find( 'page', 'about-us' ) );
	}

	public function test_record_alias_writes_on_the_new_parent_or_the_root_list(): void {
		$this->assertTrue( $this->ledger->record_alias( 'page', $this->about, 'about/team-old' ) );
		$this->assertSame( $this->about, $this->ledger->find( 'page', 'about/team-old' ) );

		$this->assertTrue( $this->ledger->record_alias( 'page', 0, 'gone' ) );
		$this->assertSame( 0, $this->ledger->find( 'page', 'gone' ) );
		$this->assertFalse( $this->ledger->record_alias( 'page', 0, 'gone' ), 'Already recorded.' );
	}

	public function test_forget_alias_removes_what_record_alias_wrote(): void {
		$this->ledger->record_alias( 'page', $this->about, 'about/old' );
		$this->ledger->record_alias( 'page', 0, 'gone' );
		$this->ledger->record_root( 'page', 'kept' );

		$this->assertTrue( $this->ledger->forget_alias( 'page', $this->about, 'about/old' ) );
		$this->assertTrue( $this->ledger->forget_alias( 'page', 0, 'gone' ) );

		$this->assertNull( $this->ledger->find( 'page', 'about/old' ) );
		$this->assertNull( $this->ledger->find( 'page', 'gone' ) );
		$this->assertSame( 0, $this->ledger->find( 'page', 'kept' ), 'Other root entries stay.' );
		$this->assertFalse( $this->ledger->forget_alias( 'page', 0, 'gone' ) );
		$this->assertFalse( $this->ledger->forget( 999999, 'about/old' ) );
	}

	public function test_deferred_invalidates_cached_lookups_once_at_the_end(): void {
		$this->assertNull( $this->ledger->find( 'page', 'one' ) );
		$before = wp_cache_get_last_changed( Ledger::CACHE_GROUP );
		$inside = null;

		Ledger::deferred(
			function () use ( &$inside ): void {
				$this->ledger->record( $this->about, 'one' );
				$this->ledger->record( $this->about, 'two' );
				$inside = wp_cache_get_last_changed( Ledger::CACHE_GROUP );
			}
		);

		$this->assertSame( $before, $inside, 'No invalidation while deferred.' );
		$this->assertNotSame( $before, wp_cache_get_last_changed( Ledger::CACHE_GROUP ) );
		$this->assertSame( $this->about, $this->ledger->find( 'page', 'one' ) );
	}

	public function test_a_live_holder_answers_and_a_trashed_one_does_not(): void {
		$other = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'other',
			]
		);
		$this->ledger->record( $other, 'shared' );
		$this->ledger->record( $this->about, 'shared' );
		wp_trash_post( $this->about );

		$this->assertSame( $other, $this->ledger->find( 'page', 'shared' ), 'The newer entry is on a page in the trash.' );
		wp_trash_post( $other );
		$this->ledger->record_root( 'page', 'shared' );
		$this->assertSame( 0, $this->ledger->find( 'page', 'shared' ), 'With every holder in the trash, the root list answers.' );
		$this->assertTrue( $this->ledger->held_in_trash( 'page', 'shared' ) );
		$this->assertFalse( $this->ledger->held_in_trash( 'page', 'elsewhere' ) );
		$this->assertFalse( $this->ledger->held_in_trash( 'page', '' ) );
	}

	public function test_an_old_path_answers_again_once_its_page_leaves_the_trash(): void {
		$this->ledger->record( $this->about, 'about-old' );
		wp_trash_post( $this->about );
		$this->assertNull( $this->ledger->find( 'page', 'about-old' ), 'Nothing answers while the page is in the trash.' );

		wp_untrash_post( $this->about );

		$this->assertSame( $this->about, $this->ledger->find( 'page', 'about-old' ), 'No ledger write happened, so the cached answer must still be right.' );
	}

	public function test_held_in_trash_stops_at_the_first_page_in_the_trash(): void {
		global $wpdb;
		for ( $i = 1; $i <= 3; $i++ ) {
			$held = self::factory()->post->create(
				[
					'post_type' => 'page',
					'post_name' => 'held-' . $i,
				]
			);
			$this->ledger->record( $held, 'zz' );
			wp_trash_post( $held );
		}

		$this->assertTrue( Ledger::held_in_trash( 'page', 'zz' ) );
		$this->assertSame( 1, $wpdb->num_rows, 'One row answers the question.' );
		$this->assertFalse( Ledger::held_in_trash( 'page', 'yy' ) );
	}

	public function test_claim_drops_other_pages_entries_for_the_path_a_page_takes(): void {
		$moved   = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'moved',
			]
		);
		$trashed = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'trashed',
			]
		);
		$this->ledger->record( $moved, 'taken' );
		$this->ledger->record( $moved, 'kept' );
		$this->ledger->record( $trashed, 'taken' );
		$this->ledger->record_root( 'page', 'taken' );
		wp_trash_post( $trashed );

		$taker = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'taken',
			]
		);

		$this->assertSame( [ 'kept' ], $this->ledger->paths_for( $moved ), 'A live page gives the path up.' );
		$this->assertSame( [ 'taken' ], $this->ledger->paths_for( $trashed ), 'A page in the trash keeps it, so a redirect stays temporary.' );
		$this->assertSame( [ 'page' => [] ], get_option( Root_List::OPTION ) );
		$this->assertNull( $this->ledger->find( 'page', 'taken' ) );
		$this->assertNotSame( $taker, $moved );
	}

	public function test_a_page_moved_onto_a_recorded_path_claims_it(): void {
		$old = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'old',
			]
		);
		$this->ledger->record( $old, 'about-us' );

		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'about-us',
			]
		);

		$this->assertSame( [], $this->ledger->paths_for( $old ) );
		$this->assertSame( [ 'about' ], $this->ledger->paths_for( $this->about ) );
	}

	public function test_only_a_published_page_claims_a_path(): void {
		$old = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'old',
			]
		);
		$this->ledger->record( $old, 'draft-path' );

		$draft = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => 'draft-path',
				'post_status' => 'draft',
			]
		);
		$this->assertSame( [ 'draft-path' ], $this->ledger->paths_for( $old ), 'A draft shows nothing at the path.' );

		wp_publish_post( $draft );

		$this->assertSame( [], $this->ledger->paths_for( $old ), 'Publishing takes it.' );
	}

	public function test_claim_is_one_seek_on_the_key(): void {
		global $wpdb;

		$post = get_post( $this->about );
		get_option( Root_List::OPTION );
		$queries = $wpdb->num_queries;
		$this->ledger->claim( $post );

		$this->assertSame( 1, $wpdb->num_queries - $queries, 'Nothing to drop costs one query.' );

		wp_cache_delete( Root_List::OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		$queries = $wpdb->num_queries;
		$this->ledger->claim( $post );

		$this->assertSame( 2, $wpdb->num_queries - $queries, 'The root list not read yet costs its option read too.' );
	}

	public function test_an_override_sits_beside_its_record_with_the_same_hash(): void {
		$this->ledger->record( $this->about, 'about-us' );
		$this->ledger->set_target( 'page', Paths::normalize( '/About-Us/' ), $this->about, 'https://example.org/jobs/', 302 );

		$this->assertSame( Ledger::TARGET_PREFIX . md5( 'page:about-us' ), Ledger::target_key( 'page', 'about-us' ) );
		$this->assertSame(
			[
				'url'  => 'https://example.org/jobs/',
				'code' => 302,
			],
			get_post_meta( $this->about, Ledger::target_key( 'page', 'about-us' ), true )
		);
		$this->assertSame(
			[
				'url'  => 'https://example.org/jobs/',
				'code' => 302,
			],
			$this->ledger->target( 'page', 'about-us', $this->about )
		);
		$this->assertSame( [ 'about-us' ], $this->ledger->paths_for( $this->about ), 'The override is not a record of its own.' );
		$this->assertNull( $this->ledger->target( 'page', 'elsewhere', $this->about ) );
	}

	public function test_an_override_with_nothing_left_is_removed(): void {
		$this->ledger->record( $this->about, 'about-us' );
		$this->ledger->set_target( 'page', 'about-us', $this->about, '', 301 );
		$this->assertSame(
			[
				'url'  => '',
				'code' => 301,
			],
			$this->ledger->target( 'page', 'about-us', $this->about ),
			'A chosen code alone is an override.'
		);

		$this->ledger->set_target( 'page', 'about-us', $this->about, '', 0 );

		$this->assertFalse( metadata_exists( 'post', $this->about, Ledger::target_key( 'page', 'about-us' ) ) );
		$this->assertNull( $this->ledger->target( 'page', 'about-us', $this->about ) );
	}

	public function test_a_root_entry_s_override_lives_in_its_own_option(): void {
		global $wpdb;

		$this->ledger->record_root( 'page', 'archive' );
		$this->ledger->set_target( 'page', Paths::normalize( '/Archive/' ), 0, 'https://example.org/archive/', 0 );

		$this->assertSame(
			[
				'page' => [
					'archive' => [
						'url'  => 'https://example.org/archive/',
						'code' => 0,
					],
				],
			],
			get_option( Root_List::TARGETS )
		);
		$this->assertSame( 'https://example.org/archive/', $this->ledger->target( 'page', 'archive', 0 )['url'] );
		$this->assertNull( $this->ledger->target( 'hg_docs', 'archive', 0 ), 'Overrides are scoped by post type.' );
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Root_List::TARGETS ) );
		$this->assertContains( $autoload, [ 'no', 'off' ], 'The option is not autoloaded.' );

		$this->ledger->set_target( 'page', 'archive', 0, '', 0 );
		$this->assertFalse( get_option( Root_List::TARGETS ), 'The last override gone, the option goes too.' );
	}

	public function test_forgetting_or_pruning_a_record_deletes_its_override(): void {
		global $wpdb;

		$this->ledger->record( $this->about, 'gone' );
		$this->ledger->set_target( 'page', 'gone', $this->about, '', 302 );
		$this->ledger->record( $this->about, 'old-about' );
		$this->ledger->set_target( 'page', 'old-about', $this->about, 'https://example.org/', 0 );

		$this->assertTrue( $this->ledger->forget( $this->about, 'gone' ) );
		$this->assertFalse( metadata_exists( 'post', $this->about, Ledger::target_key( 'page', 'gone' ) ) );

		$wpdb->update( $wpdb->posts, [ 'post_name' => 'old-about' ], [ 'ID' => $this->about ] );
		clean_post_cache( $this->about );
		$this->assertSame( 1, $this->ledger->prune( $this->about ) );
		$this->assertFalse( metadata_exists( 'post', $this->about, Ledger::target_key( 'page', 'old-about' ) ) );
	}

	public function test_a_root_entry_forgotten_or_pushed_out_by_the_cap_loses_its_override(): void {
		$this->ledger->record_root( 'page', 'first' );
		$this->ledger->record_root( 'page', 'second' );
		$this->ledger->set_target( 'page', 'first', 0, '', 301 );
		$this->ledger->set_target( 'page', 'second', 0, '', 302 );

		$this->assertTrue( $this->ledger->forget_root( 'page', 'second' ) );
		$this->assertNull( $this->ledger->target( 'page', 'second', 0 ) );
		$this->assertSame( 301, $this->ledger->target( 'page', 'first', 0 )['code'] );

		for ( $i = 0; $i < Root_List::CAP; $i++ ) {
			$this->ledger->record_root( 'page', 'later-' . $i );
		}
		$this->assertNull( $this->ledger->find( 'page', 'first' ), 'Precondition: the oldest entry fell off the end.' );
		$this->assertFalse( get_option( Root_List::TARGETS ), 'Its override went with it.' );
	}

	public function test_a_page_that_takes_a_path_drops_the_overrides_with_the_entries(): void {
		$moved = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'moved',
			]
		);
		$this->ledger->record( $moved, 'taken' );
		$this->ledger->set_target( 'page', 'taken', $moved, 'https://example.org/', 0 );
		$this->ledger->record_root( 'page', 'taken' );
		$this->ledger->set_target( 'page', 'taken', 0, '', 302 );

		self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'taken',
			]
		);

		$this->assertFalse( metadata_exists( 'post', $moved, Ledger::target_key( 'page', 'taken' ) ) );
		$this->assertFalse( get_option( Root_List::TARGETS ) );
	}

	public function test_an_override_is_read_once_and_re_read_after_any_ledger_write(): void {
		$this->ledger->record( $this->about, 'about-us' );
		$this->assertNull( $this->ledger->target( 'page', 'about-us', $this->about ) );

		$queries = get_num_queries();
		$this->assertNull( $this->ledger->target( 'page', 'about-us', $this->about ) );
		$this->assertSame( $queries, get_num_queries(), 'A repeated read is served from the cache.' );

		$before = wp_cache_get_last_changed( Ledger::CACHE_GROUP );
		$this->ledger->set_target( 'page', 'about-us', $this->about, '', 302 );
		$this->assertNotSame( $before, wp_cache_get_last_changed( Ledger::CACHE_GROUP ), 'An edit bumps the ledger cache key.' );
		$this->assertSame( 302, $this->ledger->target( 'page', 'about-us', $this->about )['code'] );
	}

	public function test_both_lookups_are_cached_for_five_minutes(): void {
		$this->ledger->record( $this->about, 'old-about' );
		$this->ledger->set_target( 'page', 'old-about', $this->about, '', 302 );
		$old   = $GLOBALS['wp_object_cache'];
		$cache = new class() extends \WP_Object_Cache {
			/**
			 * Lifetimes in seconds, by key.
			 *
			 * @var array<string,int>
			 */
			public array $lifetimes = [];

			/**
			 * Stores a value and records its lifetime.
			 *
			 * @param int|string $key    Key.
			 * @param mixed      $data   Value.
			 * @param string     $group  Group.
			 * @param int        $expire Lifetime in seconds.
			 * @return bool
			 */
			public function set( $key, $data, $group = 'default', $expire = 0 ) {
				if ( Ledger::CACHE_GROUP === $group && 'last_changed' !== $key ) {
					$this->lifetimes[ $key ] = $expire;
				}
				return parent::set( $key, $data, $group, $expire );
			}
		};

		$GLOBALS['wp_object_cache'] = $cache; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below.
		try {
			$this->ledger->find( 'page', 'old-about' );
			$this->ledger->target( 'page', 'old-about', $this->about );
		} finally {
			$GLOBALS['wp_object_cache'] = $old; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the original.
		}

		$this->assertSame( [ 300, 300 ], array_values( $cache->lifetimes ) );
	}
}
