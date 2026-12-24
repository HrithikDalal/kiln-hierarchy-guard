<?php
/**
 * Tests for the job queue.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Batch\Queue;
use KilnHierarchyGuard\Plugin;
use KilnHierarchyGuard\Trash\Operations;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Batch\Queue
 */
final class QueueTest extends WP_UnitTestCase {

	use Error_Reports;

	private Queue $queue;

	public function set_up(): void {
		parent::set_up();
		$this->queue = new Queue();
	}

	public function tear_down(): void {
		Action_Scheduler_Stub::reset();
		wp_unschedule_hook( Queue::HOOK );
		wp_unschedule_hook( Queue::WATCHDOG );
		parent::tear_down();
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_bulk_trash_asks_action_scheduler_once_until_the_run_is_cleared(): void {
		require_once __DIR__ . '/stubs/action-scheduler.php';
		Action_Scheduler_Stub::turn_on();
		$queue = new Queue();

		$this->assertTrue( $queue->schedule() );
		$this->assertTrue( $queue->schedule() );
		$this->assertTrue( $queue->schedule() );

		$this->assertSame( 1, Action_Scheduler_Stub::$asked );
		$this->assertSame( [ Queue::HOOK ], Action_Scheduler_Stub::$queued );

		$queue->unschedule();
		$this->assertSame( [], Action_Scheduler_Stub::$queued );
		$queue->schedule();
		$this->assertSame( 2, Action_Scheduler_Stub::$asked );
		$this->assertSame( [ Queue::HOOK ], Action_Scheduler_Stub::$queued );
	}

	public function test_a_saved_job_round_trips_without_autoloading(): void {
		global $wpdb;

		$job = Operations::new_job( Operations::TYPE_REPARENT, 10, 'page', 0, [ 'to' => 2 ] );
		$this->queue->save( $job );

		$loaded = $this->queue->load( 10 );
		$this->assertSame( $job['id'], $loaded['id'] );
		$this->assertSame( 2, $loaded['to'] );
		$this->assertGreaterThanOrEqual( $job['touched'], $loaded['touched'] );
		$this->assertSame( 'off', $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Queue::job_option( 10 ) ) ) );
		$this->assertNull( $this->queue->load( 11 ) );
	}

	public function test_saving_again_replaces_the_root_s_job(): void {
		$first  = Operations::new_job( Operations::TYPE_REPARENT, 10, 'page', 0 );
		$second = Operations::new_job( Operations::TYPE_RESTORE, 10, 'page', 0 );
		$this->queue->save( $first );
		$this->queue->save( $second );

		$this->assertSame( $second['id'], $this->queue->load( 10 )['id'] );

		$this->queue->delete( 10 );
		$this->assertNull( $this->queue->load( 10 ) );
	}

	public function test_an_offer_is_taken_once(): void {
		$job = Operations::new_job( Operations::TYPE_RESTORE, 10, 'page', 0 );
		$this->queue->offer( $job );

		$this->assertSame( $job['id'], $this->queue->offered( 10 )['id'] );
		$this->assertSame( $job['id'], $this->queue->take_offer( 10 )['id'] );
		$this->assertNull( $this->queue->take_offer( 10 ) );
		$this->assertNull( $this->queue->load( 10 ), 'An offer is not a slot.' );
	}

	public function test_roots_lists_slots_and_offers_once(): void {
		$this->queue->save( Operations::new_job( Operations::TYPE_REPARENT, 10, 'page', 0 ) );
		$this->queue->offer( Operations::new_job( Operations::TYPE_RESTORE, 10, 'page', 0 ) );
		$this->queue->offer( Operations::new_job( Operations::TYPE_RESTORE, 11, 'page', 0 ) );

		$this->assertSame( [ 10, 11 ], $this->queue->roots() );
	}

	public function test_roots_counts_roots_however_many_have_offers_beside_their_jobs(): void {
		foreach ( [ 10, 11, 12 ] as $root ) {
			$this->queue->save( Operations::new_job( Operations::TYPE_REPARENT, $root, 'page', 0 ) );
			$this->queue->offer( Operations::new_job( Operations::TYPE_RESTORE, $root, 'page', 0 ) );
		}

		$this->assertSame( [ 10, 11 ], $this->queue->roots( 2 ) );
		$this->assertSame( [ 10 ], $this->queue->roots( 1 ) );
	}

	public function test_only_a_row_that_does_not_decode_is_dropped(): void {
		global $wpdb;
		$wpdb->insert(
			$wpdb->options,
			[
				'option_name'  => Queue::job_option( 10 ),
				'option_value' => 'a:1:{s:4:"root";',
				'autoload'     => 'off',
			]
		);
		$this->queue->offer( Operations::new_job( Operations::TYPE_RESTORE, 10, 'page', 0 ) );
		$this->queue->save( Operations::new_job( Operations::TYPE_REPARENT, 11, 'page', 0 ) );

		$this->queue->drop_unreadable( 10 );
		$this->queue->drop_unreadable( 11 );

		$this->assertNull( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Queue::job_option( 10 ) ) ) );
		$this->assertNotNull( $this->queue->offered( 10 ), 'The offer beside it decodes, and stays.' );
		$this->assertNotNull( $this->queue->load( 11 ) );
	}

	public function test_an_array_that_is_not_a_job_is_dropped(): void {
		global $wpdb;
		$wpdb->insert(
			$wpdb->options,
			[
				'option_name'  => Queue::job_option( 10 ),
				'option_value' => maybe_serialize( [ 'root' => 10 ] ),
				'autoload'     => 'off',
			]
		);
		$this->assertNull( $this->queue->load( 10 ) );

		$this->queue->drop_unreadable( 10 );

		$this->assertSame( [], $this->queue->roots() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_run_is_queued_on_each_site_that_the_request_switches_to(): void {
		require_once __DIR__ . '/stubs/action-scheduler.php';
		Action_Scheduler_Stub::turn_on();
		$queue = Plugin::instance()->get( Queue::class );
		$queue->schedule();
		// The next site has no actions yet.
		Action_Scheduler_Stub::$queued = [];

		do_action( 'switch_blog', get_current_blog_id(), get_current_blog_id(), 'switch' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
		$queue->schedule();

		$this->assertSame( [ Queue::HOOK ], Action_Scheduler_Stub::$queued );
		Action_Scheduler_Stub::reset();
	}

	public function test_overlapping_runs_write_and_delete_only_their_own_stepping_note(): void {
		$first = new Queue();
		$this->assertSame( [], $first->passed_over() );
		$first->mark_stepping( 10, [] );

		$second = new Queue();
		$this->assertSame( [ 10 ], $second->passed_over(), 'A run starting takes the note over, passing the root being stepped over.' );
		$second->mark_stepping( 11, [ 10 ] );

		$first->mark_stepping( 12, [] );
		$this->assertSame(
			[
				'root'   => 11,
				'passed' => [ 10 ],
			],
			$this->queue->noted(),
			'The first run does not overwrite the note the second wrote since.'
		);

		$third = new Queue();
		$third->passed_over();
		$third->mark_stepping( 13, [ 10, 11 ] );
		$second->end_stepping();
		$this->assertSame( 13, $this->queue->noted()['root'], 'The second run’s end leaves the note the third wrote since.' );

		$third->end_stepping();
		$this->assertSame(
			[
				'root'   => 0,
				'passed' => [],
			],
			$this->queue->noted()
		);
		$first->mark_stepping( 14, [] );
		$this->assertSame( 14, $this->queue->noted()['root'], 'With no note left, a run writes its own again.' );
	}

	public function test_a_retry_reads_the_note_once_before_it_writes(): void {
		global $wpdb;
		$run = new Queue();
		$run->passed_over();
		$run->mark_stepping( 0, [ 10, 11, 12 ] );
		$reads = 0;
		$count = static function ( string $query ) use ( &$reads, $wpdb ): string {
			if ( str_starts_with( $query, "SELECT option_value FROM {$wpdb->options}" ) && str_contains( $query, Queue::STEPPING ) ) {
				++$reads;
			}
			return $query;
		};
		add_filter( 'query', $count );

		$this->queue->retry( [ 11 ] );

		remove_filter( 'query', $count );
		$this->assertSame( 1, $reads );
		$this->assertSame(
			[
				'root'   => 0,
				'passed' => [ 10, 12 ],
			],
			$this->queue->noted()
		);
	}

	public function test_the_roots_passed_over_are_capped_and_keep_the_newest(): void {
		$dead = new Queue();
		$dead->passed_over();
		$dead->mark_stepping( 99, range( 1, 30 ) );

		$this->assertSame( array_merge( range( 12, 30 ), [ 99 ] ), $this->queue->passed_over() );
	}

	public function test_a_lock_is_held_until_its_owner_releases_it(): void {
		$token = $this->queue->lock( 10 );

		$this->assertGreaterThan( 0, $token );
		$this->assertSame( 0, $this->queue->lock( 10 ) );
		$this->assertGreaterThan( 0, $this->queue->lock( 11 ), 'Locks are per root.' );

		$this->queue->unlock( 10, $token + 1 );
		$this->assertSame( 0, $this->queue->lock( 10 ), 'Only the owner releases it.' );

		$this->queue->unlock( 10, $token );
		$this->assertGreaterThan( 0, $this->queue->lock( 10 ) );
	}

	public function test_an_expired_lock_is_taken_over(): void {
		global $wpdb;

		$this->queue->lock( 10 );
		$this->assertFalse( $this->queue->took_over( 10 ), 'A free lock is taken, not taken over.' );
		$wpdb->update( $wpdb->options, [ 'option_value' => (string) ( time() - 1 ) ], [ 'option_name' => Queue::lock_option( 10 ) ] );

		$this->assertGreaterThan( 0, $this->queue->lock( 10 ) );
		$this->assertTrue( $this->queue->took_over( 10 ), 'Its holder died, or ran too long, mid-step.' );
		$this->assertSame( 0, $this->queue->lock( 10 ) );
		$this->assertFalse( $this->queue->took_over( 10 ), 'A live lock is not taken.' );
		$this->assertFalse( $this->queue->took_over( 11 ) );
	}

	public function test_the_earliest_run_asked_for_wins(): void {
		$this->queue->schedule( 300 );
		$this->assertGreaterThanOrEqual( time() + 299, wp_next_scheduled( Queue::HOOK ), 'Precondition: due when a lock expires.' );

		$this->queue->schedule();

		$this->assertLessThanOrEqual( time(), wp_next_scheduled( Queue::HOOK ), 'A run asked for now is due now.' );
		$this->assertCount( 1, array_filter( _get_cron_array(), static fn( array $hooks ): bool => isset( $hooks[ Queue::HOOK ] ) ), 'One run, not two.' );
		$this->queue->schedule( 300 );
		$this->assertLessThanOrEqual( time(), wp_next_scheduled( Queue::HOOK ), 'A later one doesn’t push it back.' );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_earliest_run_asked_for_wins_in_action_scheduler(): void {
		require_once __DIR__ . '/stubs/action-scheduler.php';
		Action_Scheduler_Stub::turn_on();
		$queue = new Queue();
		$queue->schedule( 300 );
		$this->assertSame( [ Queue::HOOK ], Action_Scheduler_Stub::$queued, 'Precondition.' );

		$queue->schedule();

		$this->assertSame( [ Queue::HOOK ], array_values( Action_Scheduler_Stub::$queued ), 'One run, not two.' );
		$this->assertLessThanOrEqual( time(), max( Action_Scheduler_Stub::$due ), 'Due now.' );
		$queue->schedule( 300 );
		$this->assertLessThanOrEqual( time(), max( Action_Scheduler_Stub::$due ), 'A later one doesn’t push it back.' );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_site_without_the_tables_of_action_scheduler_uses_wp_cron(): void {
		require_once __DIR__ . '/stubs/action-scheduler.php';
		Action_Scheduler_Stub::$on = true;
		$queue                     = new Queue();

		$this->assertTrue( $queue->schedule() );
		$this->assertTrue( $queue->is_scheduled() );
		$this->assertNotFalse( wp_next_scheduled( Queue::HOOK ) );
		$queue->unschedule();
		$this->assertFalse( $queue->is_scheduled() );

		$this->assertSame( [ 0, 0, [], [] ], [ Action_Scheduler_Stub::$asked, Action_Scheduler_Stub::$checked, Action_Scheduler_Stub::$queued, Action_Scheduler_Stub::$unscheduled ], 'Action Scheduler isn’t called.' );
	}

	public function test_schedule_uses_wp_cron_without_action_scheduler(): void {
		$this->assertFalse( function_exists( 'as_enqueue_async_action' ), 'Precondition: Action Scheduler is not loaded in the test site.' );
		$this->assertFalse( $this->queue->is_scheduled() );

		$this->assertTrue( $this->queue->schedule() );
		$this->assertTrue( $this->queue->schedule(), 'An existing event counts.' );

		$this->assertTrue( $this->queue->is_scheduled() );
		$this->assertCount( 1, array_filter( _get_cron_array(), static fn( array $hooks ): bool => isset( $hooks[ Queue::HOOK ] ) ) );
	}

	public function test_a_stored_job_or_offer_always_has_a_watchdog_and_the_last_delete_clears_it(): void {
		$this->assertFalse( wp_next_scheduled( Queue::WATCHDOG ) );

		$this->queue->save( Operations::new_job( Operations::TYPE_REPARENT, 10, 'page', 0 ) );
		$this->assertNotFalse( wp_next_scheduled( Queue::WATCHDOG ), 'A saved job.' );

		wp_unschedule_hook( Queue::WATCHDOG );
		$this->queue->offer( Operations::new_job( Operations::TYPE_RESTORE, 11, 'page', 0 ) );
		$this->assertNotFalse( wp_next_scheduled( Queue::WATCHDOG ), 'An offer.' );

		$this->queue->delete( 10 );
		$this->assertNotFalse( wp_next_scheduled( Queue::WATCHDOG ), 'The offer still waits.' );
		$this->queue->discard_offer( 11 );
		$this->assertFalse( wp_next_scheduled( Queue::WATCHDOG ), 'Nothing waits.' );
	}

	public function test_dropping_the_last_row_that_does_not_decode_clears_the_watchdog(): void {
		global $wpdb;
		$this->queue->save( Operations::new_job( Operations::TYPE_REPARENT, 10, 'page', 0 ) );
		$wpdb->update( $wpdb->options, [ 'option_value' => 'a:1:{s:4:"root";' ], [ 'option_name' => Queue::job_option( 10 ) ] );

		$this->queue->drop_unreadable( 10 );

		$this->assertSame( [], $this->queue->roots() );
		$this->assertFalse( wp_next_scheduled( Queue::WATCHDOG ) );
	}

	public function test_a_run_scheduled_on_its_own_leaves_the_watchdog_to_the_jobs(): void {
		$this->queue->schedule();

		$this->assertFalse( wp_next_scheduled( Queue::WATCHDOG ), 'Only a stored job or offer needs one.' );
	}

	public function test_extend_renews_only_the_owner_s_lock(): void {
		global $wpdb;

		$token   = $this->queue->lock( 10 );
		$renewed = $this->queue->extend( 10, $token );
		$this->assertGreaterThan( $token, $renewed );

		// Another process has taken over the lock.
		$other = $renewed + 1000;
		$wpdb->update( $wpdb->options, [ 'option_value' => (string) $other ], [ 'option_name' => Queue::lock_option( 10 ) ] );

		$this->assertSame( 0, $this->queue->extend( 10, $renewed ), 'A run whose lock was taken over learns it.' );
		$this->assertGreaterThan( $other, $this->queue->extend( 10, $other ) );
	}

	public function test_a_job_that_cannot_be_saved_is_reported(): void {
		$job = Operations::new_job( Operations::TYPE_REPARENT, 42, 'page', 0 );

		$reports = $this->reports(
			function () use ( $job, &$saved ): void {
				$saved = Harness::while_failing( static fn( string $query ): bool => str_starts_with( $query, 'INSERT INTO' ) && str_contains( $query, Queue::job_option( 42 ) ), fn() => $this->queue->save( $job ) );
			}
		);

		$this->assertFalse( $saved );
		if ( null !== $reports ) {
			$this->assertCount( 1, $reports );
			$this->assertStringStartsWith( 'KilnHierarchyGuard\\Batch\\Queue::write(): The background job for post 42 failed: ', $reports[0] );
		}
	}
}
