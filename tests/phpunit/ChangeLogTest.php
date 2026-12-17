<?php
/**
 * Per-user change summary.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Redirects\Pairs;
use KilnHierarchyGuard\Trash\Change_Log;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Trash\Change_Log
 */
final class ChangeLogTest extends WP_UnitTestCase {

	use Trash_Fixtures;

	private Change_Log $log;

	private int $admin;

	public function set_up(): void {
		parent::set_up();
		Harness::new_request();
		$this->log   = new Change_Log();
		$this->admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
	}

	/**
	 * A root entry.
	 *
	 * @param int               $root   Root ID.
	 * @param array<string,int> $counts Counts.
	 * @param bool              $job    Whether a job is running.
	 * @return array<string,mixed>
	 */
	private function entry( int $root, array $counts, bool $job = false ): array {
		return [
			'root'     => $root,
			'to'       => 7,
			'policy'   => 'reparent',
			'fallback' => false,
			'path'     => 'company/about',
			'counts'   => $counts,
			'kept_ids' => [],
			'urls'     => [
				'count'  => 3,
				'capped' => false,
			],
			'job'      => $job,
		];
	}

	/**
	 * A background job of the admin's, as Change_Log::update() reads it.
	 *
	 * @param string            $change_id Change ID.
	 * @param int               $root      Root ID.
	 * @param array<string,int> $counts    Counts.
	 * @param int[]             $kept_ids  Kept IDs.
	 * @return array<string,mixed>
	 */
	private function job_of( string $change_id, int $root, array $counts, array $kept_ids ): array {
		return [
			'user'     => $this->admin,
			'change'   => $change_id,
			'root'     => $root,
			'counts'   => $counts,
			'kept_ids' => $kept_ids,
		];
	}

	public function test_an_entry_is_kept_with_every_key_present_and_typed(): void {
		$this->log->record(
			$this->admin,
			'trash',
			'page',
			[
				'root'     => '12',
				'counts'   => [
					'moved' => '3',
					'bogus' => 9,
				],
				'kept_ids' => [ '4' ],
				'urls'     => null,
				'job'      => 1,
			]
		);

		$this->assertSame(
			[
				'root'     => 12,
				'to'       => 0,
				'policy'   => '',
				'fallback' => false,
				'path'     => '',
				'counts'   => [
					'moved'    => 3,
					'trashed'  => 0,
					'restored' => 0,
					'kept'     => 0,
					'denied'   => 0,
					'left'     => 0,
					'renamed'  => 0,
				],
				'kept_ids' => [ 4 ],
				'urls'     => [
					'count'  => 0,
					'capped' => false,
				],
				'job'      => true,
				'failed'   => false,
			],
			$this->log->latest( $this->admin )['roots'][12]
		);
	}

	public function test_a_stored_change_of_an_action_the_code_does_not_know_reads_as_no_change(): void {
		$this->log->record( $this->admin, Change_Log::ACTION_SAVE, 'page', $this->entry( 12, [] ) );
		Harness::new_request();
		$this->assertSame( 'save', $this->log->latest( $this->admin )['action'], 'Precondition: a stored change is read.' );
		$stored           = get_transient( Change_Log::key( $this->admin ) );
		$stored['action'] = 'archive';
		set_transient( Change_Log::key( $this->admin ), $stored, Change_Log::TTL );

		$this->assertNull( $this->log->latest( $this->admin ), 'Read at its edge, so no screen matches an action it has no arm for.' );
		$declared = [];
		foreach ( ( new \ReflectionClass( Change_Log::class ) )->getConstants() as $name => $value ) {
			if ( str_starts_with( $name, 'ACTION_' ) ) {
				$declared[] = $value;
			}
		}
		$this->assertSame( $declared, Change_Log::ACTIONS, 'A new ACTION_ constant joins the list.' );
		$this->assertSame( [ 'trash', 'restore', 'save' ], Change_Log::ACTIONS, 'The stored actions.' );
	}

	public function test_records_one_change_with_its_root(): void {
		$id = $this->log->record( $this->admin, 'trash', 'page', $this->entry( 12, [ 'moved' => 2 ] ) );

		$change = $this->log->latest( $this->admin );
		$this->assertSame( $id, $change['id'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f-]{36}$/', $id );
		$this->assertSame( 'trash', $change['action'] );
		$this->assertSame( 'page', $change['post_type'] );
		$this->assertSame( [ 12 ], array_keys( $change['roots'] ) );
		$this->assertSame( 7, $change['roots'][12]['to'] );
		$this->assertSame( 2, $change['counts']['moved'] );
		$this->assertSame( 0, $change['counts']['trashed'], 'Every count key is present.' );
		$this->assertFalse( $change['shown'] );
		$this->assertIsInt( $change['time'] );
	}

	public function test_roots_recorded_in_one_request_share_a_change(): void {
		$first  = $this->log->record( $this->admin, 'trash', 'page', $this->entry( 12, [ 'moved' => 2 ] ) );
		$second = $this->log->record( $this->admin, 'trash', 'page', $this->entry( 20, [ 'moved' => 3 ] ) );

		$change = $this->log->latest( $this->admin );
		$this->assertSame( $first, $second );
		$this->assertSame( [ 12, 20 ], array_keys( $change['roots'] ) );
		$this->assertSame( 5, $change['counts']['moved'] );
	}

	public function test_a_new_request_or_action_starts_a_new_change(): void {
		$first = $this->log->record( $this->admin, 'trash', 'page', $this->entry( 12, [] ) );
		Harness::new_request();
		$second = $this->log->record( $this->admin, 'trash', 'page', $this->entry( 20, [] ) );
		$third  = $this->log->record( $this->admin, 'restore', 'page', $this->entry( 20, [] ) );

		$this->assertNotSame( $first, $second );
		$this->assertNotSame( $second, $third );
		$this->assertSame( [ 20 ], array_keys( $this->log->latest( $this->admin )['roots'] ) );
	}

	public function test_update_refreshes_a_root_while_the_change_lasts(): void {
		$id = $this->log->record( $this->admin, 'trash', 'page', $this->entry( 12, [ 'moved' => 200 ], true ) );

		$this->log->update( $this->job_of( $id, 12, [ 'moved' => 1200 ], [ 9 ] ), false );

		$change = $this->log->latest( $this->admin );
		$this->assertSame( 1200, $change['roots'][12]['counts']['moved'] );
		$this->assertSame( 1200, $change['counts']['moved'] );
		$this->assertFalse( $change['roots'][12]['job'] );
		$this->assertSame( [ 9 ], $change['roots'][12]['kept_ids'] );
		$this->assertSame( 7, $change['roots'][12]['to'], 'Fields the batch does not own are kept.' );
		$this->assertSame( 'company/about', $change['roots'][12]['path'], 'The old path the pairs are rebuilt from is kept.' );
	}

	public function test_a_job_s_record_holds_its_root_for_its_change_and_nothing_else(): void {
		$id = $this->log->record( $this->admin, 'trash', 'page', $this->entry( 12, [ 'moved' => 200 ], true ) );
		Harness::new_request();
		$writes = [
			'change' => 0,
			'record' => 0,
		];
		add_filter(
			'pre_set_transient_' . Change_Log::key( $this->admin ),
			static function ( $value ) use ( &$writes ) {
				++$writes['change'];
				return $value;
			}
		);
		add_filter(
			'pre_set_transient_' . Change_Log::job_key( $this->admin, 12 ),
			static function ( $value ) use ( &$writes ) {
				++$writes['record'];
				return $value;
			}
		);

		$this->log->update( $this->job_of( $id, 12, [ 'moved' => 400 ], [ 9 ] ), true );

		$this->assertSame(
			[
				'change' => 0,
				'record' => 1,
			],
			$writes,
			'A job writes its own record, never the change.'
		);
		$this->assertSame( 'kiln_hierarchy_guard_change_' . $this->admin . '_12', Change_Log::job_key( $this->admin, 12 ) );
		$record = get_transient( Change_Log::job_key( $this->admin, 12 ) );
		$this->assertSame( $id, $record['change'] );
		$this->assertSame( 400, $record['counts']['moved'] );
		$this->assertSame( [ 9 ], $record['kept_ids'] );
		$this->assertTrue( $record['job'] );
		$this->assertFalse( $record['failed'] );
		$this->assertIsInt( $record['updated'] );
		$this->assertSame( [ 'change', 'counts', 'kept_ids', 'job', 'failed', 'updated' ], array_keys( $record ) );
		$expires = (int) get_option( '_transient_timeout_' . Change_Log::job_key( $this->admin, 12 ) );
		$this->assertEqualsWithDelta( time() + Change_Log::TTL + 5 * MINUTE_IN_SECONDS, $expires, 2, 'It outlives the change it belongs to.' );
		$this->assertSame( 200, get_transient( Change_Log::key( $this->admin ) )['roots'][12]['counts']['moved'], 'The stored change keeps its own copy.' );
	}

	public function test_a_record_is_laid_over_only_its_own_change_s_root_with_a_job(): void {
		$id = $this->log->record( $this->admin, 'trash', 'page', $this->entry( 12, [ 'moved' => 200 ], true ) );
		$this->log->record( $this->admin, 'trash', 'page', $this->entry( 20, [ 'moved' => 3 ] ) );
		Harness::new_request();

		$this->log->update( $this->job_of( 'another-change', 12, [ 'moved' => 5 ], [] ), false );
		$this->log->update( $this->job_of( $id, 20, [ 'moved' => 7 ], [] ), false );

		$change = $this->log->latest( $this->admin );
		$this->assertSame( 200, $change['roots'][12]['counts']['moved'], 'A record of another change is not laid over this one.' );
		$this->assertTrue( $change['roots'][12]['job'] );
		$this->assertSame( 3, $change['roots'][20]['counts']['moved'], 'A root with no job has no record to read.' );
		$this->assertSame( 203, $change['counts']['moved'] );

		$this->log->update( $this->job_of( $id, 12, [ 'moved' => 300 ], [] ), true );
		$change = $this->log->latest( $this->admin );
		$this->assertSame( 300, $change['roots'][12]['counts']['moved'], 'Its own change’s record is.' );
		$this->assertSame( 303, $change['counts']['moved'], 'The counts are summed with it.' );
	}

	public function test_kept_ids_are_capped_and_no_other_page_ids_are_kept(): void {
		$entry             = $this->entry( 12, [] );
		$entry['kept_ids'] = range( 1, 50 );
		$entry['ids']      = range( 1, 250 );
		$entry['slugs']    = array_fill_keys( range( 1, 250 ), 'slug' );
		$this->log->record( $this->admin, 'trash', 'page', $entry );

		$change = $this->log->latest( $this->admin );
		$this->assertCount( Change_Log::MAX_KEPT, $change['roots'][12]['kept_ids'] );
		$this->assertArrayNotHasKey( 'ids', $change['roots'][12], 'A root keeps no list of the pages it moved.' );
		$this->assertArrayNotHasKey( 'slugs', $change['roots'][12] );
		$this->assertArrayNotHasKey( 'ids', $change, 'Nor does the change.' );
	}

	public function test_the_roots_of_one_request_are_written_once(): void {
		$writes = 0;
		add_filter(
			'pre_set_transient_' . Change_Log::key( $this->admin ),
			static function ( $value ) use ( &$writes ) {
				++$writes;
				return $value;
			}
		);
		$queries = get_num_queries();

		for ( $root = 1; $root <= 200; $root++ ) {
			$id = $this->log->record( $this->admin, 'save', 'page', $this->entry( $root, [ 'moved' => 1 ] ) );
		}

		$this->assertSame( 0, $writes, 'Nothing is written while the request records.' );
		$this->assertSame( $queries, get_num_queries(), 'Recording 200 roots costs no query.' );
		$change = $this->log->latest( $this->admin );
		$this->assertSame( $id, $change['id'], 'The request sees its own change.' );
		$this->assertCount( 200, $change['roots'] );
		$this->assertSame( 200, $change['counts']['moved'], 'Its counts are summed.' );

		Harness::new_request();

		$this->assertSame( 1, $writes, 'The request’s change is written once, when it ends.' );
		$stored = get_transient( Change_Log::key( $this->admin ) );
		$this->assertSame( $id, $stored['id'] );
		$this->assertCount( 200, $stored['roots'] );
	}

	public function test_a_change_waiting_to_be_written_is_written_at_shutdown(): void {
		$this->log->record( $this->admin, 'trash', 'page', $this->entry( 12, [] ) );

		$this->assertSame( 0, has_action( 'shutdown', [ Change_Log::class, 'flush' ] ), 'Before anything else at shutdown, so it is saved before the response ends.' );
		$this->assertFalse( get_transient( Change_Log::key( $this->admin ) ) );

		Change_Log::flush();
		$this->assertSame( [ 12 ], array_keys( get_transient( Change_Log::key( $this->admin ) )['roots'] ) );
	}

	public function test_a_change_recorded_at_shutdown_is_written_at_once(): void {
		$GLOBALS['wp_actions']['shutdown'] = 1;

		$this->log->record( $this->admin, 'restore', 'page', $this->entry( 12, [] ) );

		$this->assertSame( [ 12 ], array_keys( get_transient( Change_Log::key( $this->admin ) )['roots'] ), 'Shutdown has begun, so nothing would write it later.' );
	}

	public function test_marking_the_request_s_change_shown_is_written_with_it(): void {
		$writes = 0;
		add_filter(
			'pre_set_transient_' . Change_Log::key( $this->admin ),
			static function ( $value ) use ( &$writes ) {
				++$writes;
				return $value;
			}
		);
		$id = $this->log->record( $this->admin, 'save', 'page', $this->entry( 12, [], true ) );
		$this->log->mark_shown( $this->admin, $id );
		$this->log->update( $this->job_of( $id, 12, [ 'moved' => 2 ], [] ), false );

		Harness::new_request();

		$this->assertSame( 1, $writes );
		$stored = $this->stored_change( $this->admin );
		$this->assertTrue( $stored['shown'] );
		$this->assertSame( 2, $stored['counts']['moved'] );
	}

	public function test_a_change_from_an_earlier_request_is_updated_at_once(): void {
		$id = $this->log->record( $this->admin, 'trash', 'page', $this->entry( 12, [ 'moved' => 200 ], true ) );
		Harness::new_request();

		$this->log->update( $this->job_of( $id, 12, [ 'moved' => 400 ], [] ), true );
		$this->assertSame( 400, $this->stored_change( $this->admin )['counts']['moved'], 'A background batch writes its progress as it goes.' );

		$this->log->mark_shown( $this->admin, $id );
		$this->assertTrue( get_transient( Change_Log::key( $this->admin ) )['shown'] );

		// The change was written with the record laid over it; the record still wins.
		$this->log->update( $this->job_of( $id, 12, [ 'moved' => 600 ], [] ), false );
		$stored = $this->stored_change( $this->admin );
		$this->assertSame( 600, $stored['counts']['moved'] );
		$this->assertFalse( $stored['roots'][12]['job'] );
		$this->assertTrue( $stored['shown'] );
	}

	public function test_a_run_updates_its_root_before_the_request_s_change_is_written(): void {
		$writes = 0;
		add_filter(
			'pre_set_transient_' . Change_Log::key( $this->admin ),
			static function ( $value ) use ( &$writes ) {
				++$writes;
				return $value;
			}
		);
		$id = $this->log->record( $this->admin, 'trash', 'page', $this->entry( 12, [ 'moved' => 2 ], true ) );

		// A background run finishes root 12's job while the request is still going.
		$seen = $this->in_another_process(
			function () use ( $id ): ?array {
				$this->log->update( $this->job_of( $id, 12, [ 'moved' => 5 ], [] ), false );
				return $this->log->latest( $this->admin );
			}
		);

		$this->assertNull( $seen, 'The change is not written before the request ends.' );
		$this->assertSame( 0, $writes );
		$this->assertSame( 5, $this->log->latest( $this->admin )['roots'][12]['counts']['moved'], 'The request lays the run’s record over its own change too.' );
		Harness::new_request();

		$this->assertSame( 1, $writes, 'The request writes its change once, when it ends.' );
		$stored = $this->stored_change( $this->admin );
		$this->assertSame( $id, $stored['id'] );
		$this->assertFalse( $stored['roots'][12]['job'], 'The run’s record is laid over the change it was written for.' );
		$this->assertSame( 5, $stored['roots'][12]['counts']['moved'] );
		$this->assertSame( 5, $stored['counts']['moved'] );
	}

	public function test_the_request_s_write_never_takes_back_what_a_run_stored(): void {
		$id = $this->log->record( $this->admin, 'trash', 'page', $this->entry( 12, [ 'moved' => 2 ], true ) );
		$this->log->record( $this->admin, 'trash', 'page', $this->entry( 20, [ 'kept' => 1 ] ) );

		// A background run finishes root 12's job before the request ends.
		$this->in_another_process( fn() => $this->log->update( $this->job_of( $id, 12, [ 'moved' => 5 ], [] ), false ) );
		Harness::new_request();

		$stored = $this->stored_change( $this->admin );
		$this->assertSame( $id, $stored['id'] );
		$this->assertFalse( $stored['roots'][12]['job'], 'The run’s update survives the request’s write.' );
		$this->assertSame( 5, $stored['roots'][12]['counts']['moved'] );
		$this->assertSame( 1, $stored['roots'][20]['counts']['kept'], 'The root the request recorded after it is written.' );
		$this->assertSame( 5, $stored['counts']['moved'] );
		$this->assertSame( 1, $stored['counts']['kept'] );
	}

	public function test_the_records_of_999_jobs_are_read_in_one_query_within_5_mb(): void {
		global $wpdb;
		// A bulk trash of 999 parents past the budget: each queued a job, which then moved 200 subpages.
		for ( $root = 1; $root <= 999; $root++ ) {
			$id = $this->log->record( $this->admin, 'trash', 'page', $this->entry( $root, [], true ) );
		}
		for ( $root = 1; $root <= 999; $root++ ) {
			$this->log->update( $this->job_of( $id, $root, [ 'moved' => 200 ], [] ), false );
		}

		wp_cache_flush();
		$queries = $wpdb->num_queries;
		$change  = $this->log->latest( $this->admin );
		$this->assertLessThanOrEqual( 2, $wpdb->num_queries - $queries, 'The request’s own change: the options, then its 999 records in one query.' );
		$this->assertSame( 999 * 200, $change['counts']['moved'] );
		unset( $change );

		// A later request reads the stored change, as any transient, then its records.
		Harness::new_request();
		wp_cache_flush();
		$this->assertIsArray( get_transient( Change_Log::key( $this->admin ) ) );
		$queries = $wpdb->num_queries;
		$before  = memory_get_usage();
		$peak    = function_exists( 'memory_reset_peak_usage' );
		if ( $peak ) {
			memory_reset_peak_usage(); // phpcs:ignore PHPCompatibility.FunctionUse.NewFunctions.memory_reset_peak_usageFound -- Guarded: PHP 8.2 and later measure the peak too.
		}
		$change = $this->log->latest( $this->admin );
		$held   = memory_get_usage() - $before;
		$top    = memory_get_peak_usage() - $before;

		$this->assertSame( 1, $wpdb->num_queries - $queries, 'All 999 records in one query.' );
		$this->assertLessThan( 5 * MB_IN_BYTES, $held, 'Held after the read, records and change included.' );
		if ( $peak ) {
			$this->assertLessThan( 5 * MB_IN_BYTES, $top, 'At its peak.' );
		}
		$this->assertSame( 999 * 200, $change['counts']['moved'] );
		$this->assertSame( [], array_filter( array_column( $change['roots'], 'job' ) ), 'Every record was laid over its root.' );
	}

	public function test_with_an_external_object_cache_the_records_are_read_from_it(): void {
		global $wpdb;
		$was = wp_using_ext_object_cache( true );
		try {
			for ( $root = 1; $root <= 3; $root++ ) {
				$id = $this->log->record( $this->admin, 'trash', 'page', $this->entry( $root, [], true ) );
			}
			Harness::new_request();
			for ( $root = 1; $root <= 3; $root++ ) {
				$this->log->update( $this->job_of( $id, $root, [ 'moved' => $root ], [] ), 3 === $root );
			}

			$queries = $wpdb->num_queries;
			$change  = $this->log->latest( $this->admin );

			$this->assertSame( $queries, $wpdb->num_queries, 'Nothing is read from the database.' );
			$this->assertSame( 6, $change['counts']['moved'] );
			$this->assertFalse( $change['roots'][1]['job'] );
			$this->assertTrue( $change['roots'][3]['job'] );
		} finally {
			// Null would leave the flag as it is.
			wp_using_ext_object_cache( (bool) $was );
		}
	}

	public function test_each_site_keeps_its_own_change_in_the_request(): void {
		$main          = $this->log->record( $this->admin, 'save', 'page', $this->entry( 4, [] ) );
		$entry         = $this->entry( 4, [] );
		$entry['path'] = 'beta';
		$blog          = (int) $GLOBALS['blog_id'];
		// As switch_to_blog() sets it: a real site under multisite, where the
		// change is written to that site's tables; any other ID on a single site.
		$GLOBALS['blog_id'] = is_multisite() ? self::factory()->blog->create() : $blog + 1;
		try {
			$other = $this->log->record( $this->admin, 'save', 'page', $entry );
			$this->assertNotSame( $main, $other, 'A save on another site is a change of its own.' );
			$this->assertSame( 'beta', $this->log->latest( $this->admin )['roots'][4]['path'] );
		} finally {
			$GLOBALS['blog_id'] = $blog;
		}

		$this->assertSame( $main, $this->log->latest( $this->admin )['id'] );
		$this->assertSame( 'company/about', $this->log->latest( $this->admin )['roots'][4]['path'], 'This site’s change keeps its own root.' );
		// Writes both changes now, so neither is left for the next test to write.
		Harness::new_request();
	}

	public function test_a_request_that_saves_on_two_sites_leaves_each_its_own_change(): void {
		$this->two_site_saves( false );
	}

	public function test_a_request_that_ends_on_another_site_writes_each_change_on_its_own_site(): void {
		$this->two_site_saves( true );
	}

	/**
	 * Saves a page on the main site and one on site B in one request, as a
	 * blog-switching plugin does, then ends the request.
	 *
	 * @param bool $end_switched End the request while site B is still current.
	 */
	private function two_site_saves( bool $end_switched ): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only: run with npm run test:php:multisite.' );
		}
		wp_set_current_user( $this->admin );
		Post_Types::reset();
		update_option( 'permalink_structure', '/%postname%/' );
		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		update_option( 'permalink_structure', '/%postname%/' );
		$beta = $this->page( 'beta' );
		restore_current_blog();
		$alpha = $this->page( 'alpha' );
		Harness::new_request();

		wp_update_post(
			[
				'ID'        => $alpha,
				'post_name' => 'alpha-2',
			]
		);
		switch_to_blog( $site );
		wp_update_post(
			[
				'ID'        => $beta,
				'post_name' => 'beta-2',
			]
		);
		if ( $end_switched ) {
			Harness::new_request();
		}
		restore_current_blog();
		Harness::new_request();

		$main = get_transient( Change_Log::key( $this->admin ) );
		switch_to_blog( $site );
		$other = get_transient( Change_Log::key( $this->admin ) );
		restore_current_blog();

		$this->assertIsArray( $main );
		$this->assertSame( [ $alpha => 'alpha' ], array_column( $main['roots'], 'path', 'root' ), 'The main site’s change has its own save only.' );
		$this->assertIsArray( $other, 'Site B keeps a change of its own.' );
		$this->assertSame( [ $beta => 'beta' ], array_column( $other['roots'], 'path', 'root' ) );
		$this->assertNotSame( $main['id'], $other['id'] );
		$pairs = new Pairs();
		$this->assertSame( [ '/alpha/' ], array_column( $pairs->page( $pairs->collect_change( $main ), 1, 100 )['pairs'], 'old' ) );
	}

	public function test_nothing_is_stored_without_a_user(): void {
		$this->assertSame( '', $this->log->record( 0, 'trash', 'page', $this->entry( 12, [] ) ) );
		$this->assertFalse( get_transient( Change_Log::key( 0 ) ) );
	}

	public function test_mark_shown(): void {
		$id = $this->log->record( $this->admin, 'trash', 'page', $this->entry( 12, [] ) );

		$this->log->mark_shown( $this->admin, $id );
		$this->assertTrue( $this->log->latest( $this->admin )['shown'] );
	}
}
