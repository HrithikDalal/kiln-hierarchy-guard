<?php
/**
 * Tests for the background runs and the watchdog.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Admin\Notices;
use KilnHierarchyGuard\Redirects\Pairs;
use KilnHierarchyGuard\Redirects\Providers;
use KilnHierarchyGuard\Batch\Processor;
use KilnHierarchyGuard\Batch\Queue;
use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Subtree;
use KilnHierarchyGuard\Trash\Change_Log;
use KilnHierarchyGuard\Trash\Mover;
use KilnHierarchyGuard\Trash\Operations;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Batch\Processor
 */
final class ProcessorTest extends WP_UnitTestCase {

	use Error_Reports;
	use Trash_Fixtures;

	/**
	 * Page IDs, keyed by slug.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	private Queue $queue;

	private Change_Log $log;

	private Processor $processor;

	/**
	 * Job in the queue.
	 *
	 * @var array<string,mixed>
	 */
	private array $job;

	/**
	 * Original value of REQUEST_TIME_FLOAT, restored after each test.
	 *
	 * @var float|null
	 */
	private ?float $request_time;

	public function set_up(): void {
		parent::set_up();
		$this->request_time = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : null;
		Harness::new_request();
		add_filter( 'kiln_hierarchy_guard_batch_threshold', static fn(): int => 2 );
		$this->queue     = new Queue();
		$this->log       = new Change_Log();
		$this->processor = new Processor( $this->queue, new Operations( new Ledger(), new Mover() ), $this->log );
		$this->ids       = $this->make_tree();
		foreach ( [ 'a', 'b', 'c' ] as $slug ) {
			$this->page( $slug, $this->ids['about'] );
		}
		$this->trash_raw( $this->ids['about'] );
		$this->job = Operations::new_job( Operations::TYPE_REPARENT, $this->ids['about'], 'page', 0, [ 'to' => $this->ids['company'] ] );
		$this->queue->save( $this->job );
	}

	public function tear_down(): void {
		if ( null === $this->request_time ) {
			unset( $_SERVER['REQUEST_TIME_FLOAT'] );
		} else {
			$_SERVER['REQUEST_TIME_FLOAT'] = $this->request_time;
		}
		wp_unschedule_hook( Queue::HOOK );
		wp_unschedule_hook( Queue::WATCHDOG );
		parent::tear_down();
	}

	/**
	 * Changes the timestamps of the stored job.
	 *
	 * @param int $created Time when the job was created.
	 * @param int $touched Time when the job was last updated.
	 */
	private function age_job( int $created, int $touched ): void {
		global $wpdb;
		$job            = $this->queue->load( $this->ids['about'] );
		$job['created'] = $created;
		$job['touched'] = $touched;
		$wpdb->update( $wpdb->options, [ 'option_value' => maybe_serialize( $job ) ], [ 'option_name' => Queue::job_option( $this->ids['about'] ) ] );
	}

	public function test_the_processor_is_registered_by_the_plugin(): void {
		global $wp_filter;
		foreach ( [
			Queue::HOOK     => 'handle',
			Queue::WATCHDOG => 'watchdog',
		] as $hook => $method ) {
			$found = false;
			foreach ( $wp_filter[ $hook ]->callbacks[10] ?? [] as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof Processor && $method === $callback['function'][1] ) {
					$found = true;
				}
			}
			$this->assertTrue( $found, $hook );
		}
		$this->assertFalse( has_action( 'admin_init', [ Processor::class, 'schedule_watchdog' ] ), 'Nothing is scheduled on a site with no job.' );
	}

	public function test_one_run_works_through_every_queued_root_oldest_first(): void {
		$other = $this->page( 'other' );
		foreach ( [ 'x', 'y' ] as $slug ) {
			$this->page( $slug, $other );
		}
		$this->trash_raw( $other );
		$this->queue->save( Operations::new_job( Operations::TYPE_REPARENT, $other, 'page', 0, [ 'to' => 0 ] ) );
		$order = [];
		add_action(
			'kiln_hierarchy_guard_children_reparented',
			static function ( array $ids, int $from ) use ( &$order ): void {
				$order[] = $from;
			},
			10,
			2
		);

		$this->processor->handle();

		$this->assertSame( [ $this->ids['about'], $this->ids['about'], $this->ids['about'], $other ], $order, 'About, queued first, moves its five subpages two at a time, then Other.' );
		$this->assertSame( [], $this->queue->roots() );
		$this->assertSame( 0, Subtree::count_live_children( $this->ids['about'], 'page', 10 ) );
		$this->assertSame( 0, Subtree::count_live_children( $other, 'page', 10 ) );
		$this->assertFalse( $this->queue->is_scheduled(), 'Nothing is left for another run.' );
		$this->assertFalse( wp_next_scheduled( Queue::WATCHDOG ), 'With no job left, nothing is scheduled.' );
	}

	public function test_one_run_reads_more_roots_once_it_has_passed_the_first_hundred(): void {
		$parents = [];
		for ( $i = 1; $i <= 120; $i++ ) {
			$parent = $this->page( "many-{$i}" );
			$this->page( "many-{$i}-child", $parent );
			$this->trash_raw( $parent );
			$this->queue->save( Operations::new_job( Operations::TYPE_REPARENT, $parent, 'page', 0, [ 'to' => 0 ] ) );
			$parents[] = $parent;
		}

		$this->processor->handle();

		$this->assertSame( [], $this->queue->roots(), 'All 121 roots, About and the 120, in one run.' );
		$this->assertSame( 0, Subtree::count_live_children( end( $parents ), 'page', 10 ) );
		$this->assertFalse( $this->queue->is_scheduled() );
	}

	public function test_a_root_whose_step_fails_is_passed_over_and_left_to_the_watchdog(): void {
		$other = $this->page( 'other' );
		$this->page( 'x', $other );
		$this->trash_raw( $other );
		$this->queue->save( Operations::new_job( Operations::TYPE_REPARENT, $other, 'page', 0, [ 'to' => 0 ] ) );
		$about     = $this->ids['about'];
		$scheduled = null;
		$queue     = $this->queue;
		add_action(
			'kiln_hierarchy_guard_children_reparented',
			static function ( array $ids, int $from ) use ( $about, $queue, &$scheduled ): void {
				if ( $about === $from ) {
					$scheduled = $queue->is_scheduled();
					// Throws an escaped message, like Option_Writer.
					throw new \RuntimeException( esc_html( "kiln_hierarchy_guard_root_paths could not be updated: Table 'wp.x' doesn't exist" ) );
				}
			},
			10,
			2
		);

		$reports = $this->reports( fn() => $this->processor->handle() );

		$this->assertTrue( $scheduled, 'A next run is scheduled while a step runs, so a run that dies leaves one.' );
		$this->assertSame( [ $about ], $this->queue->roots(), 'Only the failed root is left.' );
		$this->assertSame( 0, Subtree::count_live_children( $other, 'page', 10 ), 'The root behind it was stepped.' );
		$this->assertFalse( $this->queue->is_scheduled(), 'The failed root waits for the watchdog, not the next page load.' );
		$this->assertNotFalse( wp_next_scheduled( Queue::WATCHDOG ) );
		if ( null !== $reports ) {
			$this->assertSame( [ "KilnHierarchyGuard\\Batch\\Processor::step_root(): The background job for post {$about} failed: kiln_hierarchy_guard_root_paths could not be updated: Table 'wp.x' doesn't exist" ], $reports, 'The log reads the message as text.' );
		}
	}

	public function test_a_stored_job_of_a_type_it_does_not_know_is_a_failing_step_not_a_finished_one(): void {
		$this->queue->delete( $this->ids['about'] );
		$job         = Operations::new_job( Operations::TYPE_REPARENT, $this->ids['about'], 'page', 0, [ 'to' => 0 ] );
		$job['type'] = 'trash_childrn';
		$this->queue->save( $job );
		$finished = 0;
		add_action(
			'kiln_hierarchy_guard_job_finished',
			static function () use ( &$finished ): void {
				++$finished;
			}
		);

		$reports = $this->reports( fn() => $this->processor->handle() );

		$this->assertSame( 0, $finished, 'Not reported as finished.' );
		$this->assertSame( [ $this->ids['about'] ], $this->queue->roots(), 'Left for the watchdog, as any failing step.' );
		if ( null !== $reports ) {
			$this->assertSame( [ "KilnHierarchyGuard\\Batch\\Processor::step_root(): The background job for post {$this->ids['about']} failed: " . Harness::unhandled_match( 'trash_childrn' ) ], $reports );
		}
	}

	/**
	 * Queues a job for another trashed page with subpages.
	 *
	 * @param string $slug     Slug.
	 * @param int    $children Number of subpages.
	 * @return int Page ID.
	 */
	private function queue_behind( string $slug, int $children ): int {
		$root = $this->page( $slug );
		for ( $i = 1; $i <= $children; $i++ ) {
			$this->page( "{$slug}-{$i}", $root );
		}
		$this->trash_raw( $root );
		$this->queue->save( Operations::new_job( Operations::TYPE_REPARENT, $root, 'page', 0, [ 'to' => 0 ] ) );
		return $root;
	}

	/**
	 * Returns a processor whose clock advances by 25 seconds in each step, so that
	 * a run stops after one step.
	 *
	 * @return Processor
	 */
	private function slow_steps(): Processor {
		$now   = 1000.0;
		$clock = static function () use ( &$now ): float {
			return $now;
		};
		add_action(
			'kiln_hierarchy_guard_children_reparented',
			static function () use ( &$now ): void {
				$now += 25;
			}
		);
		// No time limit.
		return new Processor( $this->queue, new Operations( new Ledger(), new Mover() ), $this->log, $clock, static fn(): int => 0 );
	}

	/**
	 * Returns processors for a request that started at 1000 seconds. Each step
	 * takes 25 seconds.
	 *
	 * @param int   $max     PHP's time limit in seconds, or 0 for none.
	 * @param int   $stepped Number of steps, updated by reference.
	 * @param float $now     Start time of the clock.
	 * @return Processor
	 */
	private function in_request( int $max, int &$stepped, float $now = 1000.0 ): Processor {
		$_SERVER['REQUEST_TIME_FLOAT'] = 1000.0;
		add_action(
			'kiln_hierarchy_guard_children_reparented',
			static function () use ( &$now, &$stepped ): void {
				$now += 25;
				++$stepped;
			}
		);
		return new Processor(
			$this->queue,
			new Operations( new Ledger(), new Mover() ),
			$this->log,
			static function () use ( &$now ): float {
				return $now;
			},
			static fn(): int => $max
		);
	}

	public function test_under_a_time_limit_a_run_after_one_that_spent_the_request_budget_starts_no_step(): void {
		$this->queue_behind( 'other', 1 );
		$stepped   = 0;
		$processor = $this->in_request( 40, $stepped );

		$processor->handle();
		$this->assertSame( 1, $stepped, 'Precondition: the first run spent the 20 seconds of a 40-second request.' );

		$processor->handle();

		$this->assertSame( 1, $stepped, 'The request has no time left, so the second run starts no step.' );
		$this->assertTrue( $this->queue->is_scheduled(), 'The next run is left to step them.' );
		$this->assertCount( 2, $this->queue->roots(), 'Both roots still wait.' );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_under_a_time_limit_a_run_that_finds_the_request_budget_spent_queues_its_successor_seconds_ahead(): void {
		require_once __DIR__ . '/stubs/action-scheduler.php';
		Action_Scheduler_Stub::$on     = true;
		$stepped                       = 0;
		$processor                     = $this->in_request( 40, $stepped, 1021.0 );
		Action_Scheduler_Stub::$queued = [];
		Action_Scheduler_Stub::$due    = [];

		$processor->handle();

		$this->assertSame( 0, $stepped );
		$this->assertSame( [ Queue::HOOK ], Action_Scheduler_Stub::$queued, 'One successor.' );
		$this->assertGreaterThanOrEqual( time() + 4, Action_Scheduler_Stub::$due[0], 'Not due now, so a runner that claims again in this request finds nothing of it due.' );
		$this->assertLessThanOrEqual( time() + 5, Action_Scheduler_Stub::$due[0], 'Due about 5 seconds later.' );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_under_a_time_limit_a_run_that_finds_the_request_budget_spent_and_no_root_left_clears_the_run(): void {
		require_once __DIR__ . '/stubs/action-scheduler.php';
		Action_Scheduler_Stub::$on = true;
		$this->queue->delete( $this->ids['about'] );
		$stepped                       = 0;
		$processor                     = $this->in_request( 40, $stepped, 1021.0 );
		Action_Scheduler_Stub::$queued = [];
		Action_Scheduler_Stub::$due    = [];

		$processor->handle();

		$this->assertSame( [], Action_Scheduler_Stub::$queued, 'No job waits, so no run is queued.' );
		$this->assertFalse( wp_next_scheduled( Queue::WATCHDOG ), 'The last delete cleared the watchdog.' );
	}

	public function test_under_a_time_limit_a_run_that_finds_the_request_budget_spent_schedules_its_wp_cron_successor_seconds_ahead(): void {
		$stepped   = 0;
		$processor = $this->in_request( 40, $stepped, 1021.0 );
		wp_unschedule_hook( Queue::HOOK );

		$processor->handle();

		$this->assertSame( 0, $stepped );
		$this->assertCount( 1, array_filter( _get_cron_array(), static fn( array $hooks ): bool => isset( $hooks[ Queue::HOOK ] ) ), 'One successor.' );
		$next = (int) wp_next_scheduled( Queue::HOOK );
		$this->assertGreaterThanOrEqual( time() + 4, $next, 'Not due now.' );
		$this->assertLessThanOrEqual( time() + 5, $next, 'Due about 5 seconds later.' );
	}

	public function test_under_a_time_limit_a_missing_request_start_gives_the_run_a_box_of_its_own(): void {
		$stepped   = 0;
		$processor = $this->in_request( 40, $stepped );
		unset( $_SERVER['REQUEST_TIME_FLOAT'] );

		$processor->handle();

		$this->assertSame( 1, $stepped, 'The box starts with the run, so it has time for a step.' );
	}

	public function test_under_a_time_limit_a_zero_request_start_gives_the_run_a_box_of_its_own(): void {
		$stepped                       = 0;
		$processor                     = $this->in_request( 40, $stepped );
		$_SERVER['REQUEST_TIME_FLOAT'] = 0;

		$processor->handle();

		$this->assertSame( 1, $stepped, 'A start of 0 would leave the box always spent, and nothing would ever step.' );
	}

	public function test_with_no_time_limit_each_run_keeps_its_own_time_box(): void {
		$this->queue_behind( 'other', 1 );
		$stepped   = 0;
		$processor = $this->in_request( 0, $stepped );

		$processor->handle();
		$processor->handle();

		$this->assertSame( 2, $stepped, 'Nothing can stop the process for time, so each run takes its step whenever the process started.' );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_each_run_of_a_long_lived_action_scheduler_process_queues_its_successor(): void {
		require_once __DIR__ . '/stubs/action-scheduler.php';
		Action_Scheduler_Stub::$on = true;
		$this->queue_behind( 'other', 1 );
		$processor = $this->slow_steps();
		$this->assertSame( Processor::TIME_LIMIT, Processor::time_limit(), 'Precondition: a 20-second run.' );

		$processor->handle();
		$this->assertSame( [ Queue::HOOK ], Action_Scheduler_Stub::$queued, 'The first run stopped early and queued its successor.' );

		// The next run has started, so it isn't pending.
		Action_Scheduler_Stub::$queued = [];
		$during                        = null;
		add_action(
			'kiln_hierarchy_guard_children_reparented',
			static function () use ( &$during ): void {
				$during = Action_Scheduler_Stub::$queued;
			}
		);
		$processor->handle();

		$this->assertSame( [ Queue::HOOK ], $during, 'While the second run steps, its successor is queued, so it leaves one should it die.' );
		$this->assertSame( [ Queue::HOOK ], Action_Scheduler_Stub::$queued, 'The second run queued its own successor too.' );
		$this->assertCount( 2, $this->queue->roots(), 'Both roots still wait.' );
	}

	public function test_a_root_a_run_died_stepping_is_passed_over_once_so_the_roots_behind_it_go_on(): void {
		$other  = $this->queue_behind( 'other', 1 );
		$marked = [];
		$queue  = $this->queue;
		add_action(
			'kiln_hierarchy_guard_children_reparented',
			static function () use ( $queue, &$marked ): void {
				$marked[] = $queue->noted()['root'];
			}
		);
		$this->died_stepping( $this->ids['about'] );

		$this->processor->handle();

		$this->assertSame( [ $other ], $marked, 'Only Other was stepped, marked while it was.' );
		$this->assertSame( 5, Subtree::count_live_children( $this->ids['about'], 'page', 10 ), 'About was passed over.' );
		$this->assertSame( 0, Subtree::count_live_children( $other, 'page', 10 ) );
		$this->assertSame( [ $this->ids['about'] ], $this->queue->roots() );
		$this->assertSame(
			[
				'root'   => 0,
				'passed' => [],
			],
			$this->queue->noted(),
			'Cleared at the end, so the run the watchdog starts steps About again.'
		);
		$this->assertFalse( $this->queue->is_scheduled(), 'About waits for the watchdog.' );
		$this->assertNotFalse( wp_next_scheduled( Queue::WATCHDOG ) );
	}

	/**
	 * Stores the note that a run leaves when it fails with a fatal error.
	 *
	 * @param int   $root_id ID of the root page that caused the error.
	 * @param int[] $passed  IDs of the root pages that were skipped.
	 */
	private function died_stepping( int $root_id, array $passed = [] ): void {
		$dead = new Queue();
		$dead->passed_over();
		$dead->mark_stepping( $root_id, $passed );
	}

	public function test_two_roots_that_each_kill_the_run_are_both_passed_over_so_the_roots_behind_them_go_on(): void {
		$bad    = $this->queue_behind( 'bad', 1 );
		$behind = $this->queue_behind( 'behind', 1 );
		// One run failed on About, and the next one on Bad.
		$this->died_stepping( $bad, [ $this->ids['about'] ] );

		$this->processor->handle();

		$this->assertSame( 0, Subtree::count_live_children( $behind, 'page', 10 ), 'The root behind them was stepped.' );
		$this->assertSame( 5, Subtree::count_live_children( $this->ids['about'], 'page', 10 ) );
		$this->assertSame( 1, Subtree::count_live_children( $bad, 'page', 10 ) );
		$this->assertSame( [ $this->ids['about'], $bad ], $this->queue->roots() );
		$this->assertSame(
			[
				'root'   => 0,
				'passed' => [],
			],
			$this->queue->noted(),
			'A run that ends leaves both to the watchdog’s run.'
		);
		$this->assertFalse( $this->queue->is_scheduled() );
	}

	public function test_a_root_that_killed_a_run_stays_passed_over_through_time_stops_until_a_run_ends(): void {
		$first  = $this->queue_behind( 'first', 1 );
		$second = $this->queue_behind( 'second', 1 );
		$this->died_stepping( $this->ids['about'] );
		$processor = $this->slow_steps();

		$processor->handle();

		$this->assertSame( 0, Subtree::count_live_children( $first, 'page', 10 ) );
		$this->assertSame( 1, Subtree::count_live_children( $second, 'page', 10 ), 'The run stopped for time.' );
		$this->assertSame(
			[
				'root'   => 0,
				'passed' => [ $this->ids['about'] ],
			],
			$this->queue->noted(),
			'The time stop carries About forward.'
		);

		$processor->handle();

		$this->assertSame( 0, Subtree::count_live_children( $second, 'page', 10 ) );
		$this->assertSame( 5, Subtree::count_live_children( $this->ids['about'], 'page', 10 ), 'The next run passed About over too.' );
		$this->assertSame(
			[
				'root'   => 0,
				'passed' => [],
			],
			$this->queue->noted(),
			'That run ended, so the watchdog’s run tries About again.'
		);
	}

	public function test_the_watchdog_retries_a_passed_over_root_left_waiting(): void {
		$fresh = $this->queue_behind( 'fresh', 1 );
		$this->age_job( time() - HOUR_IN_SECONDS, time() - HOUR_IN_SECONDS );
		$this->died_stepping( 0, [ $this->ids['about'], $fresh ] );

		$this->processor->watchdog();

		$this->assertSame(
			[
				'root'   => 0,
				'passed' => [ $fresh ],
			],
			$this->queue->noted(),
			'About waited past STALE_AFTER: the next run tries it. Fresh was passed over just now.'
		);
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_run_out_of_time_stops_and_keeps_its_successor_even_when_a_run_beside_it_cleared_it(): void {
		require_once __DIR__ . '/stubs/action-scheduler.php';
		Action_Scheduler_Stub::$on = true;
		$other                     = $this->queue_behind( 'other', 2 );
		$processor                 = $this->slow_steps();
		$cleared                   = false;
		add_action(
			'kiln_hierarchy_guard_children_reparented',
			static function () use ( &$cleared ): void {
				if ( ! $cleared ) {
					// Another run ends and clears the scheduled run.
					( new Queue() )->unschedule();
					$cleared = true;
				}
			}
		);

		$processor->handle();

		$this->assertSame( 3, Subtree::count_live_children( $this->ids['about'], 'page', 10 ), 'About took one step of two subpages.' );
		$this->assertSame( 2, Subtree::count_live_children( $other, 'page', 10 ), 'Other waits for the next run.' );
		$this->assertSame( [ Queue::HOOK ], Action_Scheduler_Stub::$queued, 'The next run is queued.' );
		$this->assertSame( 0, $this->queue->noted()['root'] );
	}

	public function test_a_root_another_process_holds_is_passed_over_and_run_again_when_its_lock_expires(): void {
		global $wpdb;
		$other = $this->queue_behind( 'other', 1 );
		$late  = $this->queue_behind( 'late', 1 );
		$token = $this->queue->lock( $other );
		$this->queue->lock( $late );
		$wpdb->update( $wpdb->options, [ 'option_value' => (string) ( $token + 120 ) ], [ 'option_name' => Queue::lock_option( $late ) ] );

		$this->processor->handle();

		$this->assertSame( [ $other, $late ], $this->queue->roots() );
		$this->assertSame( 1, Subtree::count_live_children( $other, 'page', 10 ) );
		$this->assertSame( 0, Subtree::count_live_children( $this->ids['about'], 'page', 10 ) );
		$this->assertEqualsWithDelta( $token, wp_next_scheduled( Queue::HOOK ), 1, 'The next run is due when the first lock expires, in case the process holding it died.' );
		$this->assertNotFalse( wp_next_scheduled( Queue::WATCHDOG ), 'A job waits.' );
		$this->queue->unlock( $other, $token );
	}

	public function test_a_root_whose_lock_is_released_before_the_run_ends_is_run_again_at_once(): void {
		$other  = $this->queue_behind( 'other', 1 );
		$token  = $this->queue->lock( $other );
		$queue  = $this->queue;
		$about  = $this->ids['about'];
		$unlock = static function ( array $ids, int $from ) use ( $queue, $other, $token, $about ): void {
			if ( $about === $from ) {
				$queue->unlock( $other, $token );
			}
		};
		add_action( 'kiln_hierarchy_guard_children_reparented', $unlock, 10, 2 );
		add_filter( 'kiln_hierarchy_guard_batch_threshold', static fn(): int => 10 );
		$this->queue->delete( $about );
		$this->queue->save( Operations::new_job( Operations::TYPE_REPARENT, $about, 'page', 0, [ 'to' => $this->ids['company'] ] ) );

		$before = time();
		$this->processor->handle();

		$this->assertSame( [ $other ], $this->queue->roots(), 'Precondition: other was passed over while its lock was held.' );
		$this->assertLessThanOrEqual( time(), wp_next_scheduled( Queue::HOOK ), 'No lock is held, so the next run is due now.' );
		$this->assertGreaterThanOrEqual( $before, wp_next_scheduled( Queue::HOOK ) );
	}

	/**
	 * Locks two root pages in another process, and runs a callback while About is
	 * processed. The second lock expires 120 seconds after the first.
	 *
	 * @param callable(int,int,int):void $meanwhile Receives the ID and lock token of the first page, and the ID of the second.
	 * @return array{0:int,1:int} Lock token of the first page and expiry time of the second lock.
	 */
	private function two_held_roots( callable $meanwhile ): array {
		global $wpdb;
		$other = $this->queue_behind( 'other', 1 );
		$late  = $this->queue_behind( 'late', 1 );
		$token = $this->queue->lock( $other );
		$this->queue->lock( $late );
		$wpdb->update( $wpdb->options, [ 'option_value' => (string) ( $token + 120 ) ], [ 'option_name' => Queue::lock_option( $late ) ] );
		$about = $this->ids['about'];
		add_action(
			'kiln_hierarchy_guard_children_reparented',
			static function ( array $ids, int $from ) use ( $meanwhile, $about, $other, $token, $late ): void {
				if ( $about === $from ) {
					$meanwhile( $other, $token, $late );
				}
			},
			10,
			2
		);
		add_filter( 'kiln_hierarchy_guard_batch_threshold', static fn(): int => 10 );
		$this->queue->delete( $about );
		$this->queue->save( Operations::new_job( Operations::TYPE_REPARENT, $about, 'page', 0, [ 'to' => $this->ids['company'] ] ) );
		return [ $token, $token + 120 ];
	}

	public function test_a_held_root_freed_during_the_run_is_run_again_at_once_while_another_stays_held(): void {
		$queue = $this->queue;
		$this->two_held_roots( static fn( int $other, int $token ) => $queue->unlock( $other, $token ) );

		$before = time();
		$this->processor->handle();

		$this->assertCount( 2, $this->queue->roots(), 'Precondition: both were passed over.' );
		$this->assertLessThanOrEqual( time(), wp_next_scheduled( Queue::HOOK ), 'One of them is free, so the next run is due now, not when the other lock expires.' );
		$this->assertGreaterThanOrEqual( $before, wp_next_scheduled( Queue::HOOK ) );
	}

	public function test_a_held_root_whose_job_finished_during_the_run_brings_no_run_forward(): void {
		$queue            = $this->queue;
		[ , $late_until ] = $this->two_held_roots(
			static function ( int $other, int $token ) use ( $queue ): void {
				$queue->delete( $other );
				$queue->unlock( $other, $token );
			}
		);

		$this->processor->handle();

		$this->assertCount( 1, $this->queue->roots(), 'Precondition: only Late still waits.' );
		$this->assertEqualsWithDelta( $late_until, wp_next_scheduled( Queue::HOOK ), 1, 'The next run is due when the lock still held expires.' );
	}

	public function test_a_row_that_does_not_decode_schedules_no_run_and_the_watchdog_drops_it(): void {
		global $wpdb;
		$this->queue->delete( $this->ids['about'] );
		$wpdb->insert(
			$wpdb->options,
			[
				'option_name'  => Queue::job_option( $this->ids['about'] ),
				'option_value' => 'a:1:{s:4:"root";',
				'autoload'     => 'off',
			]
		);

		$this->processor->handle();
		$this->assertFalse( $this->queue->is_scheduled(), 'Nothing a run can step is left.' );

		wp_unschedule_hook( Queue::WATCHDOG );
		$this->processor->watchdog();

		$this->assertSame( [], $this->queue->roots() );
		$this->assertFalse( wp_next_scheduled( Queue::WATCHDOG ), 'No job waits.' );
	}

	public function test_a_run_finishes_the_job_and_removes_it(): void {
		$finished = [];
		add_action(
			'kiln_hierarchy_guard_job_finished',
			static function ( array $job ) use ( &$finished ): void {
				$finished[] = $job;
			}
		);

		$result = $this->processor->run( $this->ids['about'] );

		$this->assertSame( 'done', $result['state'] );
		$this->assertSame( 5, $result['job']['counts']['moved'] );
		$this->assertNull( $this->queue->load( $this->ids['about'] ) );
		$this->assertCount( 1, $finished );
		$this->assertSame( 0, Subtree::count_live_children( $this->ids['about'], 'page', 10 ) );
		$this->assertFalse( $this->queue->is_scheduled() );
	}

	public function test_a_run_that_stops_early_saves_progress_and_schedules_the_rest(): void {
		$result = $this->processor->run( $this->ids['about'], 0, 0, 1 );

		$this->assertSame( 'queued', $result['state'] );
		$this->assertSame( 2, $this->queue->load( $this->ids['about'] )['counts']['moved'] );
		$this->assertTrue( $this->queue->is_scheduled() );
	}

	public function test_a_run_backs_off_while_another_holds_the_lock(): void {
		$token = $this->queue->lock( $this->ids['about'] );

		$result = $this->processor->run( $this->ids['about'] );

		$this->assertSame( 'busy', $result['state'] );
		$this->assertSame( 0, $this->queue->load( $this->ids['about'] )['counts']['moved'] );
		$this->queue->unlock( $this->ids['about'], $token );
	}

	public function test_a_run_keeps_the_summary_current(): void {
		$admin         = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$entry         = [
			'root'   => $this->ids['about'],
			'policy' => 'reparent',
			'job'    => true,
		];
		$job           = $this->queue->load( $this->ids['about'] );
		$job['user']   = $admin;
		$job['change'] = $this->log->record( $admin, 'trash', 'page', $entry );
		$this->queue->save( $job );

		$this->processor->run( $this->ids['about'] );

		$root = $this->log->latest( $admin )['roots'][ $this->ids['about'] ];
		$this->assertSame( 5, $root['counts']['moved'] );
		$this->assertFalse( $root['job'] );
	}

	public function test_an_offer_replaces_the_job_and_closes_its_summary(): void {
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$job   = $this->queue->load( $this->ids['about'] );
		$entry = [
			'root' => $this->ids['about'],
			'job'  => true,
		];

		$job['user']   = $admin;
		$job['change'] = $this->log->record( $admin, 'trash', 'page', $entry );
		$this->queue->save( $job );
		$this->untrash_raw( $this->ids['about'] );
		$this->queue->offer( Operations::new_job( Operations::TYPE_RESTORE, $this->ids['about'], 'page', 0 ) );

		$result = $this->processor->run( $this->ids['about'] );

		$this->assertSame( Operations::TYPE_RESTORE, $result['job']['type'] );
		$this->assertNull( $this->queue->offered( $this->ids['about'] ) );
		$this->assertFalse( $this->log->latest( $admin )['roots'][ $this->ids['about'] ]['job'] );
	}

	public function test_nothing_to_do_is_idle(): void {
		$this->queue->delete( $this->ids['about'] );
		$this->assertSame( 'idle', $this->processor->run( $this->ids['about'] )['state'] );
	}

	public function test_the_watchdog_restarts_a_stalled_job(): void {
		$this->age_job( time(), time() - HOUR_IN_SECONDS );
		$this->assertFalse( $this->queue->is_scheduled(), 'Precondition: its run died.' );

		$this->processor->watchdog();

		$this->assertTrue( $this->queue->is_scheduled() );
	}

	public function test_the_watchdog_leaves_a_recent_job_alone(): void {
		$this->processor->watchdog();
		$this->assertFalse( $this->queue->is_scheduled() );
	}

	public function test_the_watchdog_gives_up_after_a_week(): void {
		$admin = $this->job_of_a_user();
		$this->age_job( time() - 8 * DAY_IN_SECONDS, time() - HOUR_IN_SECONDS );

		$this->processor->watchdog();

		$this->assertNull( $this->queue->load( $this->ids['about'] ) );
		$this->assertFalse( get_transient( Change_Log::job_key( $admin, $this->ids['about'] ) ), 'Nothing is recorded: by then no change could show it.' );
	}

	/**
	 * Changes the job to one of an administrator's change.
	 *
	 * @return int User ID.
	 */
	private function job_of_a_user(): int {
		$admin         = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$job           = $this->queue->load( $this->ids['about'] );
		$job['user']   = $admin;
		$job['change'] = $this->log->record(
			$admin,
			'trash',
			'page',
			[
				'root'   => $this->ids['about'],
				'policy' => 'reparent',
				'job'    => true,
			]
		);
		$this->queue->save( $job );
		return $admin;
	}

	public function test_a_run_that_takes_over_a_dead_run_s_lock_records_the_job_stopped_until_a_step_goes_through(): void {
		global $wpdb;
		$admin = $this->job_of_a_user();
		wp_set_current_user( $admin );
		// A run failed and left an expired lock.
		$this->queue->lock( $this->ids['about'] );
		$wpdb->update( $wpdb->options, [ 'option_value' => (string) ( time() - 1 ) ], [ 'option_name' => Queue::lock_option( $this->ids['about'] ) ] );
		$notices = new Notices( $this->log, $this->queue, new Pairs(), new Providers() );
		$during  = null;
		add_action(
			'kiln_hierarchy_guard_children_reparented',
			function () use ( &$during, $admin, $notices ): void {
				$during = $during ?? [
					'failed'   => $this->log->latest( $admin )['roots'][ $this->ids['about'] ]['failed'] ?? false,
					'progress' => $notices->progress_sentences( 'page' ),
				];
			}
		);

		$this->processor->run( $this->ids['about'], 0, 0, 1 );

		$this->assertTrue( $during['failed'], 'Recorded before the step, as the run that died never recorded anything.' );
		$this->assertSame( [ 'Moving the subpages of “About” stopped because of an error: run <code>wp kiln-hierarchy-guard process-jobs</code> to try again, or restore the page.' ], $during['progress'] );
		$this->assertFalse( $this->log->latest( $admin )['roots'][ $this->ids['about'] ]['failed'] ?? true, 'The step went through, so it no longer says the work stopped.' );
	}

	public function test_a_step_that_fails_records_that_the_job_stopped_and_a_later_step_clears_it(): void {
		$admin = $this->job_of_a_user();
		$fail  = static function (): void {
			throw new \RuntimeException( 'Another plugin failed.' );
		};
		add_action( 'kiln_hierarchy_guard_children_reparented', $fail );

		$this->reports( fn() => $this->processor->handle() );

		$root = $this->log->latest( $admin )['roots'][ $this->ids['about'] ];
		// The default makes the assertion fail when the key is missing.
		$this->assertTrue( $root['failed'] ?? false, 'Its change says the step failed.' );
		$this->assertTrue( $root['job'], 'The job still waits, for the watchdog or the WP-CLI command.' );
		$this->assertSame( [ $this->ids['about'] ], $this->queue->roots() );

		remove_action( 'kiln_hierarchy_guard_children_reparented', $fail );
		$this->processor->run( $this->ids['about'] );

		$root = $this->log->latest( $admin )['roots'][ $this->ids['about'] ];
		$this->assertFalse( $root['failed'], 'It went on.' );
		$this->assertFalse( $root['job'] );
		$this->assertSame( 0, Subtree::count_live_children( $this->ids['about'], 'page', 10 ) );
	}

	public function test_a_stored_job_of_a_type_it_does_not_know_records_that_it_stopped(): void {
		$admin       = $this->job_of_a_user();
		$job         = $this->queue->load( $this->ids['about'] );
		$job['type'] = 'trash_childrn';
		$this->queue->save( $job );

		$this->reports( fn() => $this->processor->handle() );

		$this->assertTrue( $this->log->latest( $admin )['roots'][ $this->ids['about'] ]['failed'] ?? false, 'Its change says the step failed.' );
	}

	public function test_the_watchdog_drops_a_job_whose_root_is_gone_but_keeps_a_cleanup(): void {
		global $wpdb;
		$wpdb->delete( $wpdb->posts, [ 'ID' => $this->ids['about'] ] );
		$this->queue->save( Operations::new_job( Operations::TYPE_CLEANUP, 999999, 'page', 0 ) );

		$this->processor->watchdog();

		$this->assertNull( $this->queue->load( $this->ids['about'] ) );
		$this->assertNotNull( $this->queue->load( 999999 ) );
	}

	public function test_the_watchdog_is_one_single_event_an_hour_ahead_and_cleared_on_deactivation(): void {
		Processor::schedule_watchdog();
		$first = wp_next_scheduled( Queue::WATCHDOG );
		Processor::schedule_watchdog();

		$this->assertNotFalse( $first );
		$this->assertSame( $first, wp_next_scheduled( Queue::WATCHDOG ) );
		$this->assertGreaterThanOrEqual( time() + HOUR_IN_SECONDS - 5, $first );
		$this->assertFalse( wp_get_schedule( Queue::WATCHDOG ), 'A single event: with the plugin gone it runs once more and is gone.' );

		$this->queue->schedule();
		Processor::deactivate();

		$this->assertFalse( wp_next_scheduled( Queue::WATCHDOG ) );
		$this->assertFalse( $this->queue->is_scheduled() );
		$this->assertNotNull( $this->queue->load( $this->ids['about'] ), 'Jobs survive deactivation.' );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_deactivation_cancels_actions_only_where_action_scheduler_has_tables(): void {
		require_once __DIR__ . '/stubs/action-scheduler.php';
		Action_Scheduler_Stub::$on = true;

		Processor::deactivate();
		$this->assertSame( [], Action_Scheduler_Stub::$unscheduled, 'A site without the tables.' );

		update_option( 'schema-ActionScheduler_StoreSchema', '7.0.1' );
		Processor::deactivate();
		$this->assertSame( [ [ '', [], Queue::GROUP ] ], Action_Scheduler_Stub::$unscheduled );

		Action_Scheduler_Stub::reset();
	}

	public function test_the_watchdog_checks_again_only_while_a_job_waits(): void {
		$this->processor->watchdog();
		$this->assertNotFalse( wp_next_scheduled( Queue::WATCHDOG ), 'A job waits.' );

		wp_unschedule_hook( Queue::WATCHDOG );
		$this->queue->delete( $this->ids['about'] );
		$this->processor->watchdog();

		$this->assertFalse( wp_next_scheduled( Queue::WATCHDOG ) );
	}

	public function test_activation_continues_a_job_that_a_deactivation_interrupted(): void {
		$this->queue->schedule();
		Processor::deactivate();

		Processor::activate();

		$this->assertNotFalse( wp_next_scheduled( Queue::HOOK ) );
		$this->assertLessThanOrEqual( time(), wp_next_scheduled( Queue::HOOK ), 'The run is due now.' );
	}

	public function test_activation_schedules_the_watchdog_only_when_a_job_waits(): void {
		Processor::activate();
		$this->assertNotFalse( wp_next_scheduled( Queue::WATCHDOG ), 'A job from before waits.' );

		wp_unschedule_hook( Queue::WATCHDOG );
		wp_unschedule_hook( Queue::HOOK );
		$this->queue->delete( $this->ids['about'] );
		Processor::activate();

		$this->assertFalse( wp_next_scheduled( Queue::WATCHDOG ) );
		$this->assertFalse( $this->queue->is_scheduled() );
	}

	public function test_a_run_whose_lock_was_taken_over_stops_without_writing(): void {
		$root = $this->ids['about'];
		add_action(
			'kiln_hierarchy_guard_children_reparented',
			static function () use ( $root ): void {
				global $wpdb;
				// Another process has taken over the lock.
				$wpdb->update( $wpdb->options, [ 'option_value' => (string) ( time() + 999 ) ], [ 'option_name' => Queue::lock_option( $root ) ] );
			}
		);

		$result = $this->processor->run( $root );

		$this->assertSame( 'busy', $result['state'] );
		$this->assertSame( 0, $this->queue->load( $root )['counts']['moved'], 'The slot keeps what the new holder will read.' );
		$this->assertFalse( $this->queue->is_scheduled() );

		// Run the job in the process that took over the lock.
		remove_all_actions( 'kiln_hierarchy_guard_children_reparented' );
		delete_option( Queue::lock_option( $root ) );
		$this->assertSame( 5, $this->processor->run( $root )['job']['counts']['moved'], 'It counts the two moves the run that lost the lock made.' );
	}

	public function test_a_step_that_dies_after_a_move_is_counted_and_told_by_the_next_run(): void {
		$children = Subtree::live_children( $this->ids['about'], 'page', 10 );
		$second   = $children[1];
		$thrown   = false;
		$die      = static function ( $post_id ) use ( $second, &$thrown ): void {
			if ( $second === (int) $post_id && ! $thrown ) {
				$thrown = true;
				throw new \RuntimeException( 'The request died.' );
			}
		};
		$told     = [];
		add_action(
			'kiln_hierarchy_guard_children_reparented',
			static function ( array $ids ) use ( &$told ): void {
				$told = array_merge( $told, $ids );
			}
		);
		add_action( 'clean_post_cache', $die );

		$this->reports( fn() => $this->processor->handle() );
		remove_action( 'clean_post_cache', $die );
		$result = $this->processor->run( $this->ids['about'] );

		$this->assertSame( 'done', $result['state'] );
		$this->assertSame( 5, $result['job']['counts']['moved'] );
		sort( $told );
		$this->assertSame( $children, $told, 'Each moved page is told once.' );
	}

	public function test_the_watchdog_leaves_a_job_whose_run_holds_the_lock(): void {
		$this->age_job( time() - 8 * DAY_IN_SECONDS, time() - HOUR_IN_SECONDS );
		$token = $this->queue->lock( $this->ids['about'] );

		$this->processor->watchdog();

		$this->assertNotNull( $this->queue->load( $this->ids['about'] ), 'A run holds it, so the job is alive.' );
		$this->queue->unlock( $this->ids['about'], $token );
	}

	public function test_a_run_whose_read_of_the_subpages_fails_keeps_the_job_for_a_later_run(): void {
		// The failed step is reported with wp_trigger_error().
		add_filter( 'wp_trigger_error_trigger_error', '__return_false' );
		wp_cache_flush();

		Harness::while_failing( static fn( string $query ): bool => str_starts_with( $query, 'SELECT ID FROM' ), fn() => $this->processor->handle() );

		$this->assertSame( $this->ids['about'], (int) get_post( $this->ids['team'] )->post_parent, 'Precondition: nothing has moved.' );
		$this->assertNotNull( $this->queue->load( $this->ids['about'] ) );
		$this->assertNotFalse( wp_next_scheduled( Queue::WATCHDOG ), 'The watchdog starts the next run.' );

		$this->processor->handle();

		$this->assertSame( [], $this->queue->roots() );
		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['team'] )->post_parent );
		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['history'] )->post_parent );
	}

	public function test_a_run_whose_read_of_the_page_s_status_fails_keeps_the_job(): void {
		// The failed step is reported with wp_trigger_error().
		add_filter( 'wp_trigger_error_trigger_error', '__return_false' );
		wp_cache_flush();

		Harness::while_failing( static fn( string $query ): bool => str_starts_with( $query, 'SELECT post_status FROM' ), fn() => $this->processor->handle() );

		$this->assertNotNull( $this->queue->load( $this->ids['about'] ) );
	}

	public function test_an_offer_is_kept_when_its_markers_cannot_be_read(): void {
		// The failed step is reported with wp_trigger_error().
		add_filter( 'wp_trigger_error_trigger_error', '__return_false' );
		$this->queue->delete( $this->ids['about'] );
		$this->queue->offer( $this->job );

		Harness::while_failing( static fn( string $query ): bool => str_starts_with( $query, 'SELECT MAX(meta_id)' ), fn() => $this->processor->handle() );

		$this->assertSame( [ $this->ids['about'] ], $this->queue->roots() );

		$this->processor->handle();

		$this->assertSame( [], $this->queue->roots() );
		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['team'] )->post_parent );
	}

	public function test_a_failed_read_is_tried_again_after_a_minute_but_not_for_long(): void {
		// The failed step is reported with wp_trigger_error().
		add_filter( 'wp_trigger_error_trigger_error', '__return_false' );
		$run = function (): int {
			wp_cache_flush();
			wp_unschedule_hook( Queue::HOOK );
			Harness::while_failing( static fn( string $query ): bool => str_starts_with( $query, 'SELECT ID FROM' ), fn() => $this->processor->handle() );
			return (int) wp_next_scheduled( Queue::HOOK );
		};

		$this->assertEqualsWithDelta( time() + MINUTE_IN_SECONDS, $run(), 2 );

		$this->age_job( time() - HOUR_IN_SECONDS, time() - Processor::STALE_AFTER - 5 );
		$this->assertSame( 0, $run(), 'The watchdog tries a job that keeps failing.' );
		$this->assertNotFalse( wp_next_scheduled( Queue::WATCHDOG ) );
	}
}
