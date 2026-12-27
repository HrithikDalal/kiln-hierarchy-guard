<?php
/**
 * Tests for the list of newest records.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Database_Read;
use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Meta_Guard;
use KilnHierarchyGuard\Plugin;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Recent_Records;
use KilnHierarchyGuard\Redirects\Records;
use KilnHierarchyGuard\Root_List;
use KilnHierarchyGuard\Settings;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Recent_Records
 */
final class RecentRecordsTest extends WP_UnitTestCase {

	use Error_Reports;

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
		// End a deletion that a failed test left open.
		Recent_Records::close_stale();
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	/**
	 * Creates a page with one old path.
	 *
	 * @param string $slug Slug of the page.
	 * @param string $path Old path.
	 * @return int[] Post ID and meta ID of the entry.
	 */
	private function holder( string $slug, string $path ): array {
		global $wpdb;
		$page = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => $slug,
			]
		);
		$this->ledger->record( $page, $path );
		return [ $page, (int) $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $page, Ledger::key( 'page', $path ) ) ) ];
	}

	/**
	 * Deletes a page while another plugin's callback throws an exception.
	 *
	 * @param int    $page Post ID.
	 * @param string $hook Hook of the callback: before_delete_post or delete_post.
	 */
	private function delete_broken_by_another_plugin( int $page, string $hook = 'before_delete_post' ): void {
		$throw = static function (): void {
			throw new \RuntimeException( 'Another plugin failed.' );
		};
		add_action( $hook, $throw, 20 );
		try {
			wp_delete_post( $page, true );
			$this->fail( 'Precondition: the delete is broken off.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'Another plugin failed.', $e->getMessage() );
		}
		remove_action( $hook, $throw, 20 );
	}

	public function test_a_delete_another_plugin_broke_off_is_closed_at_the_next_delete(): void {
		[ $first ]           = $this->holder( 'first', 'shared' );
		[ $broken, $listed ] = $this->holder( 'broken', 'old-broken' );
		$next                = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$this->assertSame( $first, $this->ledger->find( 'page', 'shared' ), 'Precondition: the lookup is cached.' );
		$this->delete_broken_by_another_plugin( $broken );

		wp_delete_post( $next, true );
		[ $second, $entry ] = $this->holder( 'second', 'shared' );

		$this->assertSame( $second, $this->ledger->find( 'page', 'shared' ), 'The newer holder answers: lookups are invalidated again.' );
		$this->assertSame( [ $entry, $listed ], array_slice( Recent_Records::newest( [ 'page' ] )['ids'], 0, 2 ), 'The list is written again, and the page whose delete broke off keeps its entry.' );
	}

	public function test_a_delete_broken_off_once_its_meta_went_takes_its_entries_off_the_list_when_closed(): void {
		[ $kept, $listed ] = $this->holder( 'kept', 'old-kept' );
		[ $broken, $gone ] = $this->holder( 'broken', 'old-broken' );
		$next              = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$this->delete_broken_by_another_plugin( $broken, 'delete_post' );
		$this->assertSame( [], $this->ledger->paths_for( $broken ), 'Precondition: core deleted its meta before delete_post.' );

		wp_delete_post( $next, true );

		$this->assertSame( [ $listed ], Recent_Records::newest( [ 'page' ] )['ids'], 'Its entry is gone, so it leaves the list.' );
		$this->assertNotSame( $gone, $listed );
		$this->assertSame( 'old-kept', $this->ledger->paths_for( $kept )[0] );
	}

	public function test_a_delete_started_inside_another_post_s_delete_still_drops_the_outer_post_s_lookups(): void {
		[ $older ] = $this->holder( 'older', 'shared' );
		[ $newer ] = $this->holder( 'newer', 'shared' );
		$subpage   = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$this->assertSame( $newer, $this->ledger->find( 'page', 'shared' ), 'Precondition: the lookup is cached.' );
		// Another plugin also deletes a subpage without entries.
		$cascade = static function ( $post_id ) use ( $newer, $subpage ): void {
			if ( (int) $post_id === $newer ) {
				wp_delete_post( $subpage, true );
			}
		};
		add_action( 'before_delete_post', $cascade, 10 );

		wp_delete_post( $newer, true );
		remove_action( 'before_delete_post', $cascade, 10 );

		$this->assertFalse( Recent_Records::deleting() );
		$this->assertSame( $older, $this->ledger->find( 'page', 'shared' ), 'The older holder answers once the newer one is gone.' );
	}

	public function test_a_list_write_that_fails_is_reported_and_brought_forward_not_fatal(): void {
		global $wpdb;
		$break = static fn( string $sql ): string => str_starts_with( $sql, 'SELECT option_value FROM' ) && str_contains( $sql, Recent_Records::OPTION ) ? 'SELECT nope FROM nowhere' : $sql;
		$this->ledger->record( $this->about, 'listed' );
		wp_clear_scheduled_hook( Recent_Records::REBUILD_HOOK );
		wp_schedule_single_event( time() + DAY_IN_SECONDS, Recent_Records::REBUILD_HOOK );
		add_filter( 'query', $break );
		$errors = $wpdb->suppress_errors( true );

		$recorded = null;
		$reports  = $this->reports(
			function () use ( &$recorded ): void {
				$recorded = $this->ledger->record( $this->about, 'unlisted' );
			}
		);
		$wpdb->suppress_errors( $errors );
		remove_filter( 'query', $break );

		$this->assertTrue( $recorded, 'The save goes on: the entry is written.' );
		$this->assertSame( 'unlisted', $this->ledger->paths_for( $this->about )[1] );
		$this->assertLessThanOrEqual( time() + MINUTE_IN_SECONDS, wp_next_scheduled( Recent_Records::REBUILD_HOOK ), 'The rebuild that adds it to the list runs soon.' );
		$this->assertCount( 1, self::rebuild_events() );
		if ( null !== $reports ) {
			$this->assertCount( 1, $reports );
			$this->assertStringStartsWith( 'KilnHierarchyGuard\\Recent_Records::write(): The list of the newest redirects on the Redirects tab could not be saved, so it will be rebuilt on the next cron run: kiln_hierarchy_guard_recent_records could not be updated: ', $reports[0] );
			$this->assertStringContainsString( "'", $reports[0], 'The database error reads as text in the log, its quotes as they are.' );
			$this->assertStringNotContainsString( '&#039;', $reports[0] );
		}
	}

	public function test_a_delete_another_plugin_broke_off_is_closed_at_shutdown(): void {
		[ $first ]           = $this->holder( 'first', 'shared' );
		[ $broken, $listed ] = $this->holder( 'broken', 'old-broken' );
		$this->assertSame( $first, $this->ledger->find( 'page', 'shared' ), 'Precondition: the lookup is cached.' );
		$this->delete_broken_by_another_plugin( $broken );

		$this->assertSame( 10, has_action( 'shutdown', [ Recent_Records::class, 'close_stale' ] ) );
		Recent_Records::close_stale();
		[ $second, $entry ] = $this->holder( 'second', 'shared' );

		$this->assertSame( $second, $this->ledger->find( 'page', 'shared' ) );
		$this->assertSame( [ $entry, $listed ], array_slice( Recent_Records::newest( [ 'page' ] )['ids'], 0, 2 ) );
	}

	/**
	 * Returns the meta ID of a post's entry for a path.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $path    Normalized path.
	 * @param string $type    Post type.
	 * @return int
	 */
	private function meta_id( int $post_id, string $path, string $type = 'page' ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $post_id, Ledger::key( $type, $path ) ) );
	}

	public function test_each_entry_recorded_goes_first_on_its_type_s_newest_list(): void {
		global $wpdb;

		$doc = self::factory()->post->create(
			[
				'post_type' => 'hg_docs',
				'post_name' => 'guide',
			]
		);
		$this->ledger->record( $this->about, 'one' );
		$this->ledger->record( $doc, 'manual' );
		$this->ledger->record( $this->about, 'two' );

		$one    = $this->meta_id( $this->about, 'one' );
		$two    = $this->meta_id( $this->about, 'two' );
		$manual = $this->meta_id( $doc, 'manual', 'hg_docs' );
		$this->assertSame(
			[
				'ids'  => [ $two, $one ],
				'more' => false,
			],
			Recent_Records::newest( [ 'page' ] )
		);
		$this->assertSame( [ $two, $manual, $one ], Recent_Records::newest( [ 'page', 'hg_docs' ] )['ids'], 'Types merge newest first.' );
		$this->assertSame( [], Recent_Records::newest( [ 'post' ] )['ids'] );
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Recent_Records::OPTION ) );
		$this->assertContains( $autoload, [ 'no', 'off' ], 'The list is not autoloaded.' );
	}

	public function test_the_newest_list_keeps_the_cap_and_says_older_entries_exist(): void {
		$cap = static fn(): int => 2;
		add_filter( 'kiln_hierarchy_guard_count_cap', $cap );
		foreach ( [ 'one', 'two', 'three' ] as $path ) {
			$this->ledger->record( $this->about, $path );
		}
		remove_filter( 'kiln_hierarchy_guard_count_cap', $cap );

		$this->assertSame(
			[
				'ids'  => [ $this->meta_id( $this->about, 'three' ), $this->meta_id( $this->about, 'two' ) ],
				'more' => true,
			],
			Recent_Records::newest( [ 'page' ] )
		);
	}

	public function test_an_entry_leaves_the_newest_list_however_its_row_goes(): void {
		global $wpdb;

		$other = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'other',
			]
		);
		foreach ( [ 'forgotten', 'pruned', 'taken', 'kept' ] as $path ) {
			$this->ledger->record( $this->about, $path );
		}
		$this->ledger->record( $other, 'deleted-with-its-page' );
		$kept = $this->meta_id( $this->about, 'kept' );

		$this->ledger->forget( $this->about, 'forgotten' );
		$wpdb->update( $wpdb->posts, [ 'post_name' => 'pruned' ], [ 'ID' => $this->about ] );
		clean_post_cache( $this->about );
		$this->ledger->prune( $this->about );
		self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'taken',
			]
		);
		wp_delete_post( $other, true );

		$this->assertSame( [ $kept ], Recent_Records::newest( [ 'page' ] )['ids'] );
	}

	public function test_entries_recorded_in_a_batch_join_the_newest_list_at_its_end(): void {
		$inside = null;
		Ledger::deferred(
			function () use ( &$inside ): void {
				$this->ledger->record( $this->about, 'one' );
				$this->ledger->record( $this->about, 'two' );
				$inside = get_option( Recent_Records::OPTION );
			}
		);

		$this->assertFalse( $inside, 'Nothing is written while deferred.' );
		$this->assertSame( [ $this->meta_id( $this->about, 'two' ), $this->meta_id( $this->about, 'one' ) ], Recent_Records::newest( [ 'page' ] )['ids'] );
	}

	/**
	 * Adds an entry without adding it to the list.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $path    Normalized path.
	 * @return int Meta ID.
	 */
	private function old_entry( int $post_id, string $path ): int {
		return (int) Meta_Guard::writing( static fn() => add_post_meta( $post_id, Ledger::key( 'page', $path ), $path, true ) );
	}

	/**
	 * Runs the cron event that rebuilds the list.
	 */
	public static function run_rebuild(): void {
		do_action( Recent_Records::REBUILD_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The hook is kiln_hierarchy_guard_rebuild_recent.
	}

	/**
	 * Returns the scheduled rebuild events.
	 *
	 * @return array<int,array<string,mixed>> Events with their timestamps.
	 */
	private static function rebuild_events(): array {
		$out = [];
		foreach ( (array) _get_cron_array() as $time => $hooks ) {
			foreach ( (array) ( $hooks[ Recent_Records::REBUILD_HOOK ] ?? [] ) as $event ) {
				$out[] = [ 'time' => (int) $time ] + (array) $event;
			}
		}
		return $out;
	}

	public function test_a_site_without_entries_schedules_no_rebuild(): void {
		Recent_Records::schedule_rebuild();

		$this->assertSame( [], self::rebuild_events() );
		$this->assertFalse( get_option( Recent_Records::STATE ) );
		$this->assertFalse( Recent_Records::building(), 'Nothing to build, so no notice.' );
	}

	public function test_the_first_entry_recorded_schedules_the_daily_rebuild(): void {
		$this->ledger->record( $this->about, 'first' );

		$events = self::rebuild_events();
		$this->assertCount( 1, $events );
		$this->assertGreaterThan( time() + DAY_IN_SECONDS - MINUTE_IN_SECONDS, $events[0]['time'] );
		$this->assertFalse( Recent_Records::building(), 'The entry is on the list already.' );
	}

	public function test_a_rebuild_that_finds_no_entry_schedules_nothing_after_it(): void {
		$this->ledger->record( $this->about, 'gone' );
		$this->ledger->forget( $this->about, 'gone' );
		wp_clear_scheduled_hook( Recent_Records::REBUILD_HOOK );

		self::run_rebuild();

		$this->assertSame( [], self::rebuild_events(), 'The next entry recorded schedules it again.' );
		$this->assertSame( 'done:page', get_option( Recent_Records::STATE ) );
	}

	public function test_an_imported_entry_brings_the_rebuild_forward(): void {
		$this->ledger->record( $this->about, 'kept' );
		$this->assertGreaterThan( time() + HOUR_IN_SECONDS, wp_next_scheduled( Recent_Records::REBUILD_HOOK ), 'Precondition: a day ahead.' );

		$this->assertNull( ( new Meta_Guard() )->check( null, Ledger::key( 'page', 'imported' ), true ), 'An import may add the row.' );
		( new Meta_Guard() )->note_import( Ledger::key( 'page', 'imported' ), true );

		$this->assertLessThanOrEqual( time(), wp_next_scheduled( Recent_Records::REBUILD_HOOK ) );
		$this->assertCount( 1, self::rebuild_events() );
	}

	public function test_an_imported_entry_is_found_where_a_lookup_was_cached(): void {
		$this->ledger->record( $this->about, 'old' );
		$this->assertSame(
			[
				'old/imported' => null,
				'old'          => $this->about,
			],
			$this->ledger->find_prefixes( 'page', 'old/imported' ),
			'Precondition: cached, as it found a holder.'
		);
		Meta_Guard::writing( fn() => add_post_meta( $this->about, Ledger::key( 'page', 'old/imported' ), 'old/imported' ) );
		$this->assertNull( $this->ledger->find_prefixes( 'page', 'old/imported' )['old/imported'], 'Precondition: a row added without a bump is not seen.' );

		( new Meta_Guard() )->note_import( Ledger::key( 'page', 'old/imported' ), true );

		$this->assertSame( $this->about, $this->ledger->find( 'page', 'old/imported' ) );
	}

	public function test_a_row_added_outside_an_import_brings_nothing_forward(): void {
		$this->ledger->record( $this->about, 'kept' );
		$changed = wp_cache_get_last_changed( Ledger::CACHE_GROUP );

		( new Meta_Guard() )->note_import( Ledger::key( 'page', 'other' ), false );
		( new Meta_Guard() )->note_import( '_other_key', true );

		$this->assertSame( $changed, wp_cache_get_last_changed( Ledger::CACHE_GROUP ) );
		$this->assertGreaterThan( time() + HOUR_IN_SECONDS, wp_next_scheduled( Recent_Records::REBUILD_HOOK ) );
	}

	public function test_the_rebuild_reads_the_ledger_s_rows_through_the_meta_key_index(): void {
		global $wpdb;
		$this->ledger->record( $this->about, 'old-about' );
		$sql  = '';
		$keep = static function ( string $query ) use ( &$sql ): string {
			if ( str_contains( $query, 'ORDER BY pm.meta_id DESC LIMIT' ) ) {
				$sql = $query;
			}
			return $query;
		};
		add_filter( 'query', $keep );
		Recent_Records::rebuild();
		remove_filter( 'query', $keep );

		$plan = $wpdb->get_results( 'EXPLAIN ' . $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query prepared by the plugin.
		$this->assertSame( 'meta_key', $plan[0]['key'], 'Not a walk of the primary key through every newer row of other meta.' );
		$this->assertSame( 'range', $plan[0]['type'] );
	}

	public function test_records_made_before_the_list_reach_it_on_the_first_rebuild(): void {
		$first  = $this->old_entry( $this->about, 'first' );
		$second = $this->old_entry( $this->about, 'second' );
		$this->assertSame( [], Recent_Records::newest( [ 'page' ] )['ids'], 'Precondition: not on the list.' );

		Recent_Records::schedule_rebuild();
		$this->assertTrue( Recent_Records::building(), 'Until the first build, the tab says the list is being built.' );
		$this->assertLessThanOrEqual( time(), wp_next_scheduled( Recent_Records::REBUILD_HOOK ), 'The first build runs on the next cron run.' );
		$this->assertFalse( wp_get_schedule( Recent_Records::REBUILD_HOOK ), 'A single event, which schedules the next one when it runs.' );

		$this->assertSame( 'kiln_hierarchy_guard_rebuild_recent', Recent_Records::REBUILD_HOOK );
		self::run_rebuild();

		$this->assertSame( [ $second, $first ], Recent_Records::newest( [ 'page' ] )['ids'] );
		$this->assertFalse( Recent_Records::building() );
		$this->assertSame( 'done:page', get_option( Recent_Records::STATE ), 'Done, for the types it covered.' );
		$this->assertCount( 1, self::rebuild_events(), 'The run scheduled the next one.' );
	}

	public function test_the_rebuild_schedules_its_own_next_run_a_day_later_and_only_one(): void {
		$this->ledger->record( $this->about, 'kept' );
		wp_clear_scheduled_hook( Recent_Records::REBUILD_HOOK );

		self::run_rebuild();

		$events = self::rebuild_events();
		$this->assertCount( 1, $events );
		$this->assertFalse( $events[0]['schedule'] ?? false, 'A single event: once the plugin is inactive, nothing schedules it again.' );
		$this->assertGreaterThan( time() + DAY_IN_SECONDS - MINUTE_IN_SECONDS, $events[0]['time'] );

		self::run_rebuild();
		Recent_Records::schedule_rebuild();
		$this->ledger->record( $this->about, 'one' );
		$this->ledger->forget( $this->about, 'one' );
		$this->assertCount( 1, self::rebuild_events(), 'Never more than one.' );
	}

	/**
	 * Runs the rebuild while another request writes the list. The callback runs
	 * once, before the rebuild's first write.
	 *
	 * @param callable $write Writes the list: fn(): void.
	 */
	private static function rebuild_with_a_write_between( callable $write ): void {
		$done    = false;
		$between = static function ( string $sql ) use ( &$done, $write ): string {
			if ( ! $done && 1 === preg_match( '/^\s*(UPDATE|INSERT)\b/i', $sql ) && str_contains( $sql, Recent_Records::OPTION ) ) {
				$done = true;
				$write();
			}
			return $sql;
		};
		add_filter( 'query', $between );
		self::run_rebuild();
		remove_filter( 'query', $between );
		wp_cache_delete( Recent_Records::OPTION, 'options' );
	}

	/**
	 * Stores the list of pages directly in the database.
	 *
	 * @param array{ids:int[],more:bool} $page List to store.
	 */
	private static function store_page_list( array $page ): void {
		global $wpdb;
		$wpdb->update( $wpdb->options, [ 'option_value' => maybe_serialize( [ 'page' => $page ] ) ], [ 'option_name' => Recent_Records::OPTION ] );
	}

	public function test_the_rebuild_reads_more_itself_when_another_write_lands_before_its_own(): void {
		$a = $this->old_entry( $this->about, 'a' );
		$b = $this->old_entry( $this->about, 'b' );
		update_option( Recent_Records::OPTION, [], false );

		self::rebuild_with_a_write_between(
			static fn() => self::store_page_list(
				[
					'ids'  => [ $b, $a ],
					'more' => true,
				]
			)
		);

		$this->assertSame(
			[
				'ids'  => [ $b, $a ],
				'more' => false,
			],
			Recent_Records::newest( [ 'page' ] ),
			'Every entry fits: the other request’s more was read before the rebuild.'
		);
	}

	public function test_the_rebuild_keeps_an_entry_only_another_write_holds_while_its_row_exists(): void {
		global $wpdb;

		$a = $this->old_entry( $this->about, 'a' );
		update_option( Recent_Records::OPTION, [], false );
		$late = 0;
		self::rebuild_with_a_write_between(
			function () use ( $a, &$late ): void {
				// Recorded after the rebuild has read the entries.
				$late = $this->old_entry( $this->about, 'late' );
				self::store_page_list(
					[
						'ids'  => [ $late, $a ],
						'more' => false,
					]
				);
			}
		);
		$this->assertSame( [ $late, $a ], Recent_Records::newest( [ 'page' ] )['ids'], 'Kept: its row exists.' );

		update_option( Recent_Records::OPTION, [], false );
		$gone = 0;
		self::rebuild_with_a_write_between(
			function () use ( $a, $late, &$gone, $wpdb ): void {
				$gone = $this->old_entry( $this->about, 'gone' );
				$wpdb->delete( $wpdb->postmeta, [ 'meta_id' => $gone ] );
				self::store_page_list(
					[
						'ids'  => [ $gone, $late, $a ],
						'more' => false,
					]
				);
			}
		);
		$this->assertSame( [ $late, $a ], Recent_Records::newest( [ 'page' ] )['ids'], 'Dropped: its row was deleted.' );
	}

	public function test_a_write_that_lands_while_the_rebuild_writes_is_kept_and_does_not_undo_it(): void {
		global $wpdb;

		$a = $this->old_entry( $this->about, 'a' );
		$b = $this->old_entry( $this->about, 'b' );
		$this->ledger->record( $this->about, 'meanwhile' );
		$meanwhile = $this->meta_id( $this->about, 'meanwhile' );
		Recent_Records::schedule_rebuild();
		// Another request records an entry and deletes an older one.
		$new = (int) Meta_Guard::writing( fn() => add_post_meta( $this->about, Ledger::key( 'page', 'new' ), 'new', true ) );

		self::rebuild_with_a_write_between(
			static function () use ( $wpdb, $new, $meanwhile, $b ): void {
				$wpdb->delete( $wpdb->postmeta, [ 'meta_id' => $b ] );
				self::store_page_list(
					[
						'ids'  => [ $new, $meanwhile ],
						'more' => false,
					]
				);
			}
		);

		$this->assertSame( [ $new, $meanwhile, $a ], Recent_Records::newest( [ 'page' ] )['ids'], 'The rebuilt entries join the other write; the one whose row went does not.' );
		$this->assertFalse( Recent_Records::building(), 'Done once the list is written.' );
	}

	public function test_the_rebuild_is_idempotent_keeps_what_was_recorded_and_stops_at_the_cap(): void {
		$old = [];
		foreach ( [ 'a', 'b', 'c' ] as $path ) {
			$old[] = $this->old_entry( $this->about, $path );
		}
		$this->ledger->record( $this->about, 'meanwhile' );
		$meanwhile = $this->meta_id( $this->about, 'meanwhile' );

		Recent_Records::rebuild();
		$once = get_option( Recent_Records::OPTION );
		Recent_Records::rebuild();

		$this->assertSame( $once, get_option( Recent_Records::OPTION ), 'Running it again changes nothing.' );
		$this->assertSame( [ $meanwhile, $old[2], $old[1], $old[0] ], Recent_Records::newest( [ 'page' ] )['ids'] );

		delete_option( Recent_Records::OPTION );
		$cap = static fn(): int => 2;
		add_filter( 'kiln_hierarchy_guard_count_cap', $cap );
		Recent_Records::rebuild();
		remove_filter( 'kiln_hierarchy_guard_count_cap', $cap );
		$this->assertSame(
			[
				'ids'  => [ $meanwhile, $old[2] ],
				'more' => true,
			],
			Recent_Records::newest( [ 'page' ] ),
			'One bounded query per type: the newest, and whether there are older ones.'
		);
	}

	public function test_once_built_a_normal_load_runs_nothing(): void {
		global $wp_filter;

		$this->old_entry( $this->about, 'old' );
		Recent_Records::schedule_rebuild();
		Recent_Records::rebuild();
		Plugin::setup();
		$next = wp_next_scheduled( Recent_Records::REBUILD_HOOK );

		$queries = get_num_queries();
		Plugin::maybe_upgrade();
		$this->assertSame( $queries, get_num_queries(), 'A read of an autoloaded option only.' );
		$this->assertSame( $next, wp_next_scheduled( Recent_Records::REBUILD_HOOK ), 'The daily run is left where it is.' );

		wp_clear_scheduled_hook( Recent_Records::REBUILD_HOOK );
		Recent_Records::schedule_rebuild();
		$this->assertCount( 1, self::rebuild_events(), 'A missing daily run is scheduled again.' );
		$this->assertGreaterThan( time() + HOUR_IN_SECONDS, wp_next_scheduled( Recent_Records::REBUILD_HOOK ), 'A day ahead: the list is built.' );
		$this->assertFalse( Recent_Records::building() );

		// Check all priorities.
		$hooked = static function ( string $hook, string $method ) use ( $wp_filter ): bool {
			foreach ( isset( $wp_filter[ $hook ] ) ? $wp_filter[ $hook ]->callbacks : [] as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if ( [ Recent_Records::class, $method ] === $callback['function'] ) {
						return true;
					}
				}
			}
			return false;
		};
		$this->assertFalse( $hooked( 'admin_init', 'schedule_rebuild' ), 'An admin load schedules nothing.' );
		$this->assertSame( 10, has_action( 'admin_init', [ Plugin::class, 'maybe_upgrade' ] ) );
		$this->assertTrue( $hooked( Recent_Records::REBUILD_HOOK, 'rebuild' ) );
		foreach ( [ 'init', 'wp', 'template_redirect', 'admin_init' ] as $hook ) {
			$this->assertFalse( $hooked( $hook, 'rebuild' ), "The rebuild never runs on $hook." );
		}
	}

	public function test_a_first_build_whose_query_fails_is_not_done_and_runs_again(): void {
		global $wpdb;

		$first = $this->old_entry( $this->about, 'first' );
		Recent_Records::schedule_rebuild();
		$break  = static fn( string $query ): string => str_contains( $query, 'ORDER BY pm.meta_id DESC LIMIT' ) ? 'SELECT nope FROM nowhere' : $query;
		add_filter( 'query', $break );
		$errors = $wpdb->suppress_errors( true );
		self::run_rebuild();
		$wpdb->suppress_errors( $errors );
		remove_filter( 'query', $break );

		$this->assertTrue( Recent_Records::building(), 'A failed query does not mark the list built.' );
		wp_clear_scheduled_hook( Recent_Records::REBUILD_HOOK );
		wp_schedule_single_event( time() + DAY_IN_SECONDS, Recent_Records::REBUILD_HOOK );
		Recent_Records::schedule_rebuild();
		$this->assertLessThanOrEqual( time() + MINUTE_IN_SECONDS, wp_next_scheduled( Recent_Records::REBUILD_HOOK ), 'The next admin load has it run again soon.' );

		self::run_rebuild();
		$this->assertFalse( Recent_Records::building() );
		$this->assertSame( [ $first ], Recent_Records::newest( [ 'page' ] )['ids'] );
	}

	/**
	 * Checks whether a query looks up existing rows by meta ID.
	 *
	 * @param string $query SQL.
	 * @return bool
	 */
	public static function is_existence_lookup( string $query ): bool {
		return str_starts_with( $query, 'SELECT meta_id FROM' ) && str_contains( $query, 'WHERE meta_id IN (' );
	}

	/**
	 * Checks whether a query looks for any entry.
	 *
	 * @param string $query SQL.
	 * @return bool
	 */
	public static function is_any_entry_check( string $query ): bool {
		return str_starts_with( $query, 'SELECT 1 FROM' ) && str_contains( $query, 'WHERE meta_key LIKE' );
	}

	public function test_a_first_build_whose_existence_lookup_fails_writes_nothing_and_is_not_done(): void {
		$first  = $this->old_entry( $this->about, 'first' );
		$second = $this->old_entry( $this->about, 'second' );
		Recent_Records::schedule_rebuild();

		Harness::while_failing( [ self::class, 'is_existence_lookup' ], [ self::class, 'run_rebuild' ] );

		$this->assertTrue( Recent_Records::building(), 'A lookup that failed does not mark the list built.' );
		$this->assertFalse( get_option( Recent_Records::OPTION ), 'The list is left as it was: no row, not an empty list.' );

		self::run_rebuild();
		$this->assertSame( [ $second, $first ], Recent_Records::newest( [ 'page' ] )['ids'], 'The next run builds it.' );
		$this->assertFalse( Recent_Records::building() );
	}

	public function test_a_rebuild_whose_check_for_any_entry_fails_keeps_the_next_run_scheduled(): void {
		$this->old_entry( $this->about, 'old' );
		Recent_Records::schedule_rebuild();
		$this->assertCount( 1, self::rebuild_events(), 'Precondition: one run is scheduled.' );

		Harness::while_failing( [ self::class, 'is_any_entry_check' ], [ self::class, 'run_rebuild' ] );

		$this->assertCount( 1, self::rebuild_events(), 'A check that failed is no answer that nothing is left to rebuild.' );
	}

	public function test_setup_whose_check_for_any_entry_fails_still_starts_the_first_build(): void {
		$this->old_entry( $this->about, 'old' );

		Harness::while_failing( [ self::class, 'is_any_entry_check' ], [ Recent_Records::class, 'schedule_rebuild' ] );

		$this->assertTrue( Recent_Records::building(), 'A check that failed is no answer that there is nothing to build.' );
		$this->assertLessThanOrEqual( time(), wp_next_scheduled( Recent_Records::REBUILD_HOOK ) );
	}

	public function test_once_built_a_check_for_any_entry_that_fails_still_schedules_a_missing_daily_run(): void {
		$this->old_entry( $this->about, 'old' );
		Recent_Records::schedule_rebuild();
		self::run_rebuild();
		$this->assertFalse( Recent_Records::building(), 'Precondition: built.' );
		wp_clear_scheduled_hook( Recent_Records::REBUILD_HOOK );

		Harness::while_failing( [ self::class, 'is_any_entry_check' ], [ Recent_Records::class, 'schedule_rebuild' ] );

		$this->assertCount( 1, self::rebuild_events(), 'A check that failed is no answer that nothing is left to rebuild.' );
		$this->assertGreaterThan( time() + HOUR_IN_SECONDS, wp_next_scheduled( Recent_Records::REBUILD_HOOK ), 'A day ahead: the list is built.' );
	}

	public function test_a_broken_off_delete_whose_existence_lookup_fails_keeps_its_entries_on_the_list(): void {
		[ $broken, $listed ] = $this->holder( 'broken', 'old-broken' );
		$this->delete_broken_by_another_plugin( $broken );

		Harness::while_failing( [ self::class, 'is_existence_lookup' ], [ Recent_Records::class, 'close_stale' ] );

		$this->assertFalse( Recent_Records::deleting(), 'The delete is closed.' );
		$this->assertSame( [ $listed ], Recent_Records::newest( [ 'page' ] )['ids'], 'Its entry, whose row may still exist, stays listed.' );
	}

	public function test_a_delete_whose_read_of_the_post_s_entries_fails_still_takes_them_off_the_list(): void {
		[ $kept, $listed ] = $this->holder( 'kept', 'old-kept' );
		[ $gone ]          = $this->holder( 'gone', 'old-gone' );

		Harness::while_failing(
			static fn( string $query ): bool => str_starts_with( $query, 'SELECT meta_id FROM' ) && str_contains( $query, 'AND meta_key LIKE' ),
			static function () use ( $gone ): void {
				wp_delete_post( $gone, true );
			}
		);

		$this->assertFalse( Recent_Records::deleting() );
		$this->assertSame( [ $listed ], Recent_Records::newest( [ 'page' ] )['ids'], 'Its entry leaves the list as its row is deleted.' );
		$this->assertSame( [ 'old-kept' ], $this->ledger->paths_for( $kept ) );
	}

	public function test_a_type_supported_after_the_first_build_is_built_then(): void {
		$doc   = self::factory()->post->create(
			[
				'post_type' => 'hg_docs',
				'post_name' => 'guide',
			]
		);
		$entry = (int) Meta_Guard::writing( static fn() => add_post_meta( $doc, Ledger::key( 'hg_docs', 'manual' ), 'manual', true ) );
		$this->old_entry( $this->about, 'old' );
		$only = static fn(): array => [ 'page' ];
		add_filter( 'kiln_hierarchy_guard_post_types', $only );
		Post_Types::reset();
		Recent_Records::schedule_rebuild();
		self::run_rebuild();
		$this->assertFalse( Recent_Records::building() );
		$this->assertSame( [], Recent_Records::newest( [ 'hg_docs' ] )['ids'], 'Precondition: the type was not supported then.' );

		remove_filter( 'kiln_hierarchy_guard_post_types', $only );
		$both = static fn(): array => [ 'page', 'hg_docs' ];
		add_filter( 'kiln_hierarchy_guard_post_types', $both );
		Post_Types::reset();
		$next = wp_next_scheduled( Recent_Records::REBUILD_HOOK );
		Recent_Records::schedule_rebuild();

		$this->assertFalse( Recent_Records::building(), 'A first build is done: no notice comes back for a type supported later.' );
		$this->assertSame( $next, wp_next_scheduled( Recent_Records::REBUILD_HOOK ), 'The next daily run builds it.' );
		self::run_rebuild();
		remove_filter( 'kiln_hierarchy_guard_post_types', $both );
		Post_Types::reset();
		$this->assertSame( [ $entry ], Recent_Records::newest( [ 'hg_docs' ] )['ids'] );
	}

	public function test_records_of_a_type_unticked_then_ticked_again_reach_the_list_at_the_next_daily_run(): void {
		$doc   = self::factory()->post->create(
			[
				'post_type' => 'hg_docs',
				'post_name' => 'guide',
			]
		);
		$entry = (int) Meta_Guard::writing( static fn() => add_post_meta( $doc, Ledger::key( 'hg_docs', 'manual' ), 'manual', true ) );
		$only  = static fn(): array => [ 'page' ];
		add_filter( 'kiln_hierarchy_guard_post_types', $only );
		Post_Types::reset();
		wp_clear_scheduled_hook( Recent_Records::REBUILD_HOOK );

		self::run_rebuild();
		remove_filter( 'kiln_hierarchy_guard_post_types', $only );
		Post_Types::reset();

		$this->assertCount( 1, self::rebuild_events(), 'A record of any type exists, so the next daily run stays scheduled.' );
		$both = static fn(): array => [ 'page', 'hg_docs' ];
		add_filter( 'kiln_hierarchy_guard_post_types', $both );
		Post_Types::reset();
		self::run_rebuild();
		remove_filter( 'kiln_hierarchy_guard_post_types', $both );
		Post_Types::reset();
		$this->assertSame( [ $entry ], Recent_Records::newest( [ 'hg_docs' ] )['ids'], 'Ticked again, its records are listed.' );
	}

	public function test_a_rebuild_with_only_a_root_entry_left_schedules_nothing_after_it(): void {
		$this->ledger->record_root( 'page', 'section' );
		wp_clear_scheduled_hook( Recent_Records::REBUILD_HOOK );

		self::run_rebuild();

		$this->assertSame( [], self::rebuild_events(), 'Root-list entries never reach the list, so there is nothing to rebuild.' );
		Recent_Records::schedule_rebuild();
		$this->assertSame( [], self::rebuild_events(), 'Setup asks the same question.' );
	}

	public function test_types_wp_cron_sees_differently_from_wp_admin_never_keep_the_notice_on(): void {
		$this->old_entry( $this->about, 'old' );
		Recent_Records::schedule_rebuild();
		// The post type is registered in wp-admin, but not in WP-Cron.
		$cron = static fn(): array => [ 'page' ];
		add_filter( 'kiln_hierarchy_guard_post_types', $cron );
		Post_Types::reset();
		// WP-Cron removes a single event before it runs.
		wp_clear_scheduled_hook( Recent_Records::REBUILD_HOOK );
		self::run_rebuild();
		remove_filter( 'kiln_hierarchy_guard_post_types', $cron );

		$admin = static fn(): array => [ 'page', 'hg_admin_only' ];
		add_filter( 'kiln_hierarchy_guard_post_types', $admin );
		Post_Types::reset();
		Recent_Records::schedule_rebuild();
		Recent_Records::schedule_rebuild();
		remove_filter( 'kiln_hierarchy_guard_post_types', $admin );
		Post_Types::reset();

		$this->assertFalse( Recent_Records::building(), 'The notice asks only whether a first build completed.' );
		$this->assertGreaterThan( time() + HOUR_IN_SECONDS, wp_next_scheduled( Recent_Records::REBUILD_HOOK ), 'And wp-admin does not keep bringing the run forward.' );
	}

	public function test_a_full_list_that_loses_entries_is_filled_again_from_older_ones(): void {
		$cap = static fn(): int => 2;
		add_filter( 'kiln_hierarchy_guard_count_cap', $cap );
		foreach ( [ 'one', 'two', 'three' ] as $path ) {
			$this->ledger->record( $this->about, $path );
		}
		Recent_Records::rebuild();
		$this->assertTrue( Recent_Records::newest( [ 'page' ] )['more'], 'Precondition: older entries exist than the list holds.' );

		wp_clear_scheduled_hook( Recent_Records::REBUILD_HOOK );
		wp_schedule_single_event( time() + DAY_IN_SECONDS, Recent_Records::REBUILD_HOOK );

		$this->ledger->forget( $this->about, 'three' );

		$this->assertLessThanOrEqual( time() + MINUTE_IN_SECONDS, wp_next_scheduled( Recent_Records::REBUILD_HOOK ), 'The list fell below the cap with older entries left out: the rebuild runs soon.' );
		$this->assertCount( 1, self::rebuild_events(), 'Brought forward, not added.' );
		$this->assertFalse( Recent_Records::building(), 'Quietly: the tab does not say the list is being built for a refill.' );
		self::run_rebuild();
		remove_filter( 'kiln_hierarchy_guard_count_cap', $cap );
		$this->assertSame(
			[
				'ids'  => [ $this->meta_id( $this->about, 'two' ), $this->meta_id( $this->about, 'one' ) ],
				'more' => false,
			],
			Recent_Records::newest( [ 'page' ] ),
			'Every entry fits now, so the list no longer says older ones exist.'
		);
	}

	public function test_a_short_list_of_a_type_no_longer_supported_is_not_filled_again(): void {
		$this->ledger->record( $this->about, 'one' );
		$one = $this->meta_id( $this->about, 'one' );
		update_option(
			Recent_Records::OPTION,
			[
				'retired' => [
					'ids'  => [ $one ],
					'more' => true,
				],
			],
			false
		);
		wp_clear_scheduled_hook( Recent_Records::REBUILD_HOOK );
		wp_schedule_single_event( time() + DAY_IN_SECONDS, Recent_Records::REBUILD_HOOK );

		$this->ledger->forget( $this->about, 'one' );

		$this->assertSame( [], Recent_Records::newest( [ 'retired' ] )['ids'], 'Precondition: the entry left the list.' );
		$this->assertGreaterThan( time() + HOUR_IN_SECONDS, wp_next_scheduled( Recent_Records::REBUILD_HOOK ), 'The rebuild reads supported types only, so it is not brought forward for this one.' );
	}

	public function test_the_daily_rebuild_restores_an_entry_missing_from_the_list(): void {
		$this->ledger->record( $this->about, 'one' );
		$this->ledger->record( $this->about, 'two' );
		Recent_Records::schedule_rebuild();
		Recent_Records::rebuild();
		$one = $this->meta_id( $this->about, 'one' );
		// Remove an entry from the list.
		update_option(
			Recent_Records::OPTION,
			[
				'page' => [
					'ids'  => [ $one ],
					'more' => false,
				],
			],
			false
		);

		self::run_rebuild();

		$this->assertSame( [ $this->meta_id( $this->about, 'two' ), $one ], Recent_Records::newest( [ 'page' ] )['ids'] );
		$this->assertFalse( Recent_Records::building(), 'A daily rebuild is quiet.' );
	}

	public function test_the_daily_rebuild_drops_an_entry_whose_row_is_gone(): void {
		global $wpdb;

		$this->ledger->record( $this->about, 'one' );
		$this->ledger->record( $this->about, 'two' );
		$two = $this->meta_id( $this->about, 'two' );
		// Delete the row without its hook.
		$wpdb->delete( $wpdb->postmeta, [ 'meta_id' => $two ] );
		$this->assertContains( $two, Recent_Records::newest( [ 'page' ] )['ids'], 'Precondition: still listed.' );

		self::run_rebuild();

		$this->assertSame( [ $this->meta_id( $this->about, 'one' ) ], Recent_Records::newest( [ 'page' ] )['ids'] );
	}

	public function test_a_write_to_the_newest_list_keeps_what_another_request_wrote_meanwhile(): void {
		global $wpdb;

		$this->ledger->record( $this->about, 'one' );
		$one = $this->meta_id( $this->about, 'one' );
		get_option( Recent_Records::OPTION );
		// Another request records an entry, so this request's cache is outdated.
		$other = (int) Meta_Guard::writing( fn() => add_post_meta( $this->about, Ledger::key( 'page', 'other' ), 'other', true ) );
		$wpdb->update(
			$wpdb->options,
			[
				'option_value' => maybe_serialize(
					[
						'page' => [
							'ids'  => [ $other, $one ],
							'more' => false,
						],
					]
				),
			],
			[ 'option_name' => Recent_Records::OPTION ]
		);

		$this->ledger->record( $this->about, 'two' );

		$this->assertSame( [ $this->meta_id( $this->about, 'two' ), $other, $one ], Recent_Records::newest( [ 'page' ] )['ids'] );
	}

	public function test_a_write_keeps_the_newest_entries_whatever_order_the_list_was_in(): void {
		$cap = static fn(): int => 2;
		add_filter( 'kiln_hierarchy_guard_count_cap', $cap );
		foreach ( [ 'one', 'two', 'three' ] as $path ) {
			$this->ledger->record( $this->about, $path );
		}
		$one   = $this->meta_id( $this->about, 'one' );
		$three = $this->meta_id( $this->about, 'three' );
		// Store an unsorted list.
		update_option(
			Recent_Records::OPTION,
			[
				'page' => [
					'ids'  => [ $one, $three ],
					'more' => true,
				],
			],
			false
		);

		$this->ledger->record( $this->about, 'four' );
		remove_filter( 'kiln_hierarchy_guard_count_cap', $cap );

		$this->assertSame( [ $this->meta_id( $this->about, 'four' ), $three ], Recent_Records::newest( [ 'page' ] )['ids'], 'Newest first before the cap is applied, so the oldest goes.' );
	}

	public function test_deactivation_clears_the_rebuild_and_an_unfinished_first_build(): void {
		Recent_Records::schedule_rebuild();

		Recent_Records::unschedule_rebuild();

		$this->assertFalse( wp_next_scheduled( Recent_Records::REBUILD_HOOK ) );
		$this->assertFalse( get_option( Recent_Records::STATE ), 'The next activation schedules it again.' );
	}

	public function test_an_entry_recorded_and_deleted_in_the_same_batch_never_reaches_the_newest_list(): void {
		$kept = null;
		Ledger::deferred(
			function () use ( &$kept ): void {
				$this->ledger->record( $this->about, 'kept' );
				$this->ledger->record( $this->about, 'forgotten' );
				$this->ledger->record( $this->about, 'pruned' );
				$kept = $this->meta_id( $this->about, 'kept' );

				$this->ledger->forget( $this->about, 'forgotten' );
				global $wpdb;
				$wpdb->update( $wpdb->posts, [ 'post_name' => 'pruned' ], [ 'ID' => $this->about ] );
				clean_post_cache( $this->about );
				$this->ledger->prune( $this->about );
			}
		);

		$this->assertSame( [ $kept ], Recent_Records::newest( [ 'page' ] )['ids'], 'Only the entry that still exists is listed.' );
	}

	public function test_a_post_deleted_for_good_leaves_the_newest_list_before_core_deletes_its_meta(): void {
		global $wp_filter;
		$hooked = static function ( string $hook, int $priority, string $method ) use ( $wp_filter ): bool {
			foreach ( $wp_filter[ $hook ]->callbacks[ $priority ] ?? [] as $callback ) {
				if ( [ Recent_Records::class, $method ] === $callback['function'] ) {
					return true;
				}
			}
			return false;
		};

		$this->assertTrue( $hooked( 'before_delete_post', PHP_INT_MIN, 'begin_delete' ), 'First on before_delete_post, before core deletes the meta and before other handlers move paths off the post.' );
		$this->assertTrue( $hooked( 'delete_post', PHP_INT_MAX, 'end_delete' ), 'Last on delete_post, once the meta is gone.' );
	}

	public function test_deleting_a_holder_reads_and_writes_the_newest_list_once_however_many_entries_it_holds(): void {
		$this->assertSame( $this->queries_to_delete_a_holder( 5 ), $this->queries_to_delete_a_holder( 50 ), 'Core deletes the meta rows one by one; the list costs the same for each holder.' );
	}

	/**
	 * Counts the additional queries for deleting a page with entries, compared with
	 * a page with other meta.
	 *
	 * @param int $entries Number of entries.
	 * @return int
	 */
	private function queries_to_delete_a_holder( int $entries ): int {
		global $wpdb;

		$keep   = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$holder = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$plain  = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$this->ledger->record( $keep, 'kept-' . $entries );
		for ( $i = 1; $i <= $entries; $i++ ) {
			$this->ledger->record( $holder, 'gone-' . $entries . '-' . $i );
			add_post_meta( $plain, '_plain_' . $i, 'x' );
		}
		$kept = $this->meta_id( $keep, 'kept-' . $entries );

		$queries = get_num_queries();
		wp_delete_post( $holder, true );
		$listed  = get_num_queries() - $queries;
		$queries = get_num_queries();
		wp_delete_post( $plain, true );
		$other = get_num_queries() - $queries;

		$ids = Recent_Records::newest( [ 'page' ] )['ids'];
		$this->assertContains( $kept, $ids, 'Another page’s entry stays.' );
		foreach ( $ids as $id ) {
			$this->assertNotNull( $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_id = %d", $id ) ), 'The deleted page’s entries left the list.' );
		}
		return $listed - $other;
	}

	public function test_deleting_a_holder_with_subpages_writes_the_newest_list_once(): void {
		foreach ( [ 5, 30 ] as $entries ) {
			$holder = self::factory()->post->create(
				[
					'post_type'   => 'page',
					'post_name'   => 'holder-' . $entries,
					'post_parent' => $this->about,
				]
			);
			self::factory()->post->create(
				[
					'post_type'   => 'page',
					'post_name'   => 'kid-' . $entries,
					'post_parent' => $holder,
				]
			);
			for ( $i = 1; $i <= $entries; $i++ ) {
				$this->ledger->record( $holder, 'gone-' . $entries . '-' . $i );
			}

			$writes = 0;
			$count  = static function ( string $query ) use ( &$writes ): string {
				if ( 1 === preg_match( '/^\s*(UPDATE|INSERT)\b/i', $query ) && str_contains( $query, Recent_Records::OPTION ) ) {
					++$writes;
				}
				return $query;
			};
			add_filter( 'query', $count );
			wp_delete_post( $holder, true );
			remove_filter( 'query', $count );

			$this->assertSame( 1, $writes, $entries . ' entries: the holder’s entries leave the list and the paths moved to its parent join it in one write.' );
			$this->assertNotEmpty( $this->ledger->paths_for( $this->about ), 'Precondition: its paths moved to the parent, for its subpage.' );
			foreach ( Recent_Records::newest( [ 'page' ] )['ids'] as $id ) {
				$this->assertNotNull( get_metadata_by_mid( 'post', $id ), 'Every listed entry exists.' );
			}
			$this->assertContains( $this->meta_id( $this->about, 'about/holder-' . $entries ), Recent_Records::newest( [ 'page' ] )['ids'], 'The holder’s own path, now on its parent, is listed.' );
		}
	}

	public function test_the_rebuild_adds_the_row_again_when_another_request_deleted_it_meanwhile(): void {
		global $wpdb;

		$a = $this->old_entry( $this->about, 'a' );
		$b = $this->old_entry( $this->about, 'b' );
		update_option( Recent_Records::OPTION, [], false );

		self::rebuild_with_a_write_between(
			static function () use ( $wpdb ): void {
				$wpdb->delete( $wpdb->options, [ 'option_name' => Recent_Records::OPTION ] );
			}
		);

		$this->assertSame( [ $b, $a ], Recent_Records::newest( [ 'page' ] )['ids'], 'The rebuilt list is written as a new row.' );
	}

	public function test_a_rebuild_that_cannot_be_saved_is_reported_and_runs_again(): void {
		$this->ledger->record( $this->about, 'listed' );
		wp_clear_scheduled_hook( Recent_Records::REBUILD_HOOK );
		delete_option( Recent_Records::OPTION );
		$writes = static fn( string $query ): bool => ! str_starts_with( $query, 'SELECT' ) && str_contains( $query, "'" . Recent_Records::OPTION . "'" );

		$reports = $this->reports( static fn() => Harness::while_failing( $writes, [ Recent_Records::class, 'rebuild' ] ) );

		$this->assertNotFalse( wp_next_scheduled( Recent_Records::REBUILD_HOOK ) );
		if ( null !== $reports ) {
			$this->assertCount( 1, $reports );
			$this->assertStringStartsWith( 'KilnHierarchyGuard\\Recent_Records::rebuild(): The list of the newest redirects on the Redirects tab could not be saved', $reports[0] );
		}
	}

	public function test_the_queries_of_the_redirects_tab_run_on_sqlite_too(): void {
		$this->ledger->record( $this->about, 'listed' );
		$queries = [];
		$collect = static function ( string $query ) use ( &$queries ): string {
			if ( str_contains( $query, 'STRAIGHT_JOIN' ) ) {
				$queries[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $collect );
		Recent_Records::rebuild();
		( new Records( $this->ledger ) )->page( '', '', 1 );
		remove_filter( 'query', $collect );

		$this->assertGreaterThanOrEqual( 2, count( $queries ), 'Precondition: the list and its rows are read with STRAIGHT_JOIN.' );
		foreach ( $queries as $query ) {
			$this->assertSame( str_replace( 'STRAIGHT_JOIN', 'JOIN', $query ), Database_Read::for_sqlite( $query ) );
		}
		$this->assertFalse( has_filter( 'query', [ Database_Read::class, 'for_sqlite' ] ), 'MySQL and MariaDB get the queries as they are.' );
	}

	public function test_text_with_straight_join_is_stored_unchanged_on_sqlite(): void {
		foreach ( [ "INSERT INTO wp_posts ( post_title ) VALUES ( 'a STRAIGHT_JOIN b' )", "SELECT pm.post_id FROM wp_postmeta pm WHERE pm.meta_value = 'pm STRAIGHT_JOIN b'" ] as $query ) {
			$this->assertSame( $query, Database_Read::for_sqlite( $query ) );
		}
	}
}
