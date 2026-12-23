<?php
/**
 * Processes queued jobs in batches.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Batch;

use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Option_Writer;
use KilnHierarchyGuard\Read_Failed;
use KilnHierarchyGuard\Subtree;
use KilnHierarchyGuard\Trash\Change_Log;
use KilnHierarchyGuard\Trash\Operations;
use KilnHierarchyGuard\Write_Failed;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs queued jobs within a time and memory limit and schedules another run
 * when work is left. A watchdog event restarts jobs whose run died and removes
 * jobs that are older than a week.
 */
final class Processor {

	public const TIME_LIMIT    = 20;
	public const STALE_AFTER   = 10 * MINUTE_IN_SECONDS;
	public const GIVE_UP_AFTER = 7 * DAY_IN_SECONDS;

	/**
	 * Results of run(): locked by another process, nothing to do, finished, or work
	 * left.
	 */
	public const STATE_BUSY   = 'busy';
	public const STATE_IDLE   = 'idle';
	public const STATE_DONE   = 'done';
	public const STATE_QUEUED = 'queued';

	/**
	 * State for a job whose step threw an exception. Set by the callers of run().
	 */
	public const STATE_FAILED = 'failed';

	/**
	 * Number of pages read from the queue at a time.
	 */
	private const ROOTS_PER_READ = 100;

	/**
	 * Delay in seconds for the next run when the request has no time left. Prevents
	 * Action Scheduler from starting the run again in the same request.
	 */
	private const SPENT_DELAY = 5;

	/**
	 * Delay in seconds for the next run after a failed read. A job whose reads fail
	 * for longer than STALE_AFTER is left to the watchdog.
	 */
	private const RETRY_DELAY = MINUTE_IN_SECONDS;

	/**
	 * Results of verdict().
	 */
	private const UNREADABLE = 'unreadable';
	private const DROP       = 'drop';
	private const STALE      = 'stale';
	private const WAITING    = 'waiting';

	/**
	 * Background job queue.
	 *
	 * @var Queue
	 */
	private Queue $queue;

	/**
	 * Trash and restore operations.
	 *
	 * @var Operations
	 */
	private Operations $operations;

	/**
	 * Change log.
	 *
	 * @var Change_Log
	 */
	private Change_Log $log;

	/**
	 * Returns the current time in seconds, or null to use microtime().
	 *
	 * @var (callable(): float)|null
	 */
	private $clock;

	/**
	 * Returns PHP's time limit in seconds, or null to use max_execution_time().
	 *
	 * @var (callable(): int)|null
	 */
	private $limit;

	/**
	 * Constructor.
	 *
	 * @param Queue                 $queue      Background job queue.
	 * @param Operations            $operations Trash and restore operations.
	 * @param Change_Log            $log        Change log.
	 * @param (callable(): float)|null $clock   Returns the current time in seconds. Defaults to microtime().
	 * @param (callable(): int)|null   $limit   Returns PHP's time limit in seconds. Defaults to max_execution_time().
	 */
	public function __construct( Queue $queue, Operations $operations, Change_Log $log, ?callable $clock = null, ?callable $limit = null ) {
		$this->queue      = $queue;
		$this->operations = $operations;
		$this->log        = $log;
		$this->clock      = $clock;
		$this->limit      = $limit;
	}

	/**
	 * Registers the scheduled actions.
	 */
	public function register(): void {
		add_action( Queue::HOOK, [ $this, 'handle' ] );
		add_action( Queue::WATCHDOG, [ $this, 'watchdog' ] );
	}

	/**
	 * Processes the queued jobs, oldest first, until the time limit is reached. The
	 * next run is scheduled before the first step, so that work continues if this
	 * run dies. Pages that are locked or whose step failed are skipped.
	 */
	public function handle(): void {
		$max    = null === $this->limit ? self::max_execution_time() : (int) ( $this->limit )();
		$limit  = self::time_limit( $max );
		$strict = $max > 0;
		$start  = self::box_start( $max, $this->now() );
		if ( $strict && $this->left( $limit, $start ) < 1 ) {
			$this->spent();
			return;
		}
		$carried = $this->queue->passed_over();
		$passed  = $carried;
		$skip    = $carried;
		$busy    = [];
		$retry   = false;
		$this->queue->forget_queued();
		$this->queue->schedule();
		try {
			do {
				$roots = array_diff( $this->queue->roots( self::ROOTS_PER_READ + count( $passed ) ), $passed );
				foreach ( $roots as $root_id ) {
					// Without a time limit in PHP, the first page is always processed.
					$left = $this->left( $limit, $start );
					if ( $this->out_of_time( $start, 0 ) || ( $strict && $left < 1 ) ) {
						$this->stop_early( $carried );
						return;
					}
					$strict   = true;
					$passed[] = $root_id;
					$this->queue->mark_stepping( $root_id, $carried );
					$this->step_root( $root_id, max( 1, $left ), $skip, $busy, $retry );
				}
			} while ( [] !== $roots );

			$this->wind_up( $skip, $busy, $retry );
		} catch ( Read_Failed ) {
			// The queue can't be read, so jobs may be left.
			$this->stop_early( $carried );
		}
	}

	/**
	 * Returns the number of whole seconds left.
	 *
	 * @param int   $limit Time limit in seconds.
	 * @param float $start Start time.
	 * @return int
	 */
	private function left( int $limit, float $start ): int {
		return (int) floor( $limit - ( $this->now() - $start ) );
	}

	/**
	 * Ends a run that started with no time left, and schedules the next one if
	 * there are jobs.
	 */
	private function spent(): void {
		if ( ! $this->queue->has_any() ) {
			$this->queue->unschedule();
			return;
		}
		$this->queue->forget_queued();
		$this->queue->schedule( self::SPENT_DELAY );
	}

	/**
	 * Ends a run that can't go through the whole queue and schedules the next one.
	 *
	 * @param int[] $carried IDs of pages skipped by earlier runs.
	 */
	private function stop_early( array $carried ): void {
		$this->queue->mark_stepping( 0, $carried );
		$this->queue->forget_queued();
		$this->queue->schedule();
	}

	/**
	 * Processes one page's job and records whether the page was skipped.
	 *
	 * @param int   $root_id ID of the page.
	 * @param int   $left    Seconds left.
	 * @param int[] $skip    IDs of skipped pages, by reference.
	 * @param int[] $busy    IDs of pages locked by another process, by reference.
	 * @param bool  $retry   Whether a job must be tried again soon, by reference.
	 */
	private function step_root( int $root_id, int $left, array &$skip, array &$busy, bool &$retry ): void {
		try {
			$state = $this->run( $root_id, $left )['state'];
		} catch ( Throwable $e ) {
			$state = self::STATE_FAILED;
			$retry = $retry || ( $e instanceof Read_Failed && $this->saved_lately( $root_id ) );
			wp_trigger_error(
				__METHOD__,
				sprintf(
					/* translators: 1: post ID, 2: the error's message. */
					__( 'The background job for post %1$d failed: %2$s', 'kiln-hierarchy-guard' ),
					$root_id,
					Option_Writer::text( $e )
				)
			);
		}
		[ $passed, $held ] = match ( $state ) {
			self::STATE_BUSY                      => [ true, true ],
			self::STATE_IDLE, self::STATE_FAILED  => [ true, false ],
			self::STATE_DONE, self::STATE_QUEUED  => [ false, false ],
		};
		if ( $passed ) {
			$skip[] = $root_id;
		}
		if ( $held ) {
			$busy[] = $root_id;
		}
	}

	/**
	 * Checks whether a page's job or offer was saved in the last STALE_AFTER
	 * seconds. A failed step doesn't save it.
	 *
	 * @param int $root_id ID of the page.
	 * @return bool False when the read failed.
	 */
	private function saved_lately( int $root_id ): bool {
		try {
			return self::touched( $this->queue->load( $root_id ), $this->queue->offered( $root_id ) ) >= time() - self::STALE_AFTER;
		} catch ( Read_Failed ) {
			return false;
		}
	}

	/**
	 * Ends a run that went through the whole queue. Another run is scheduled only
	 * if jobs are left; for locked pages it is due when the first lock expires.
	 *
	 * @param int[] $skip  IDs of skipped pages.
	 * @param int[] $busy  IDs of the skipped pages that were locked.
	 * @param bool  $retry Whether a skipped page's job must be tried again soon.
	 * @throws Read_Failed When the queue could not be read.
	 */
	private function wind_up( array $skip, array $busy, bool $retry ): void {
		$this->queue->end_stepping();
		$this->queue->unschedule();
		$waiting = $this->queue->roots( self::ROOTS_PER_READ + count( $skip ) );
		if ( [] !== array_diff( $waiting, $skip ) ) {
			$this->queue->schedule();
			return;
		}
		if ( $retry ) {
			$this->queue->schedule( self::RETRY_DELAY );
		}
		if ( [] !== array_intersect( $waiting, $busy ) ) {
			// Only pages that are still in the queue.
			$this->queue->schedule( max( 0, $this->queue->lock_expiry( array_intersect( $waiting, $busy ) ) - time() ) );
		}
	}

	/**
	 * Runs a page's job while holding its lock.
	 *
	 * @param int $root_id    ID of the page.
	 * @param int $time_limit Time limit in seconds, 0 for none.
	 * @param int $pause_ms   Pause between steps, in milliseconds.
	 * @param int $max_steps  Maximum number of steps, 0 for no limit.
	 * @return array{state:string,job:array<string,mixed>|null} `state` is one of the STATE_ constants except STATE_FAILED; `job` is the last processed job.
	 */
	public function run( int $root_id, int $time_limit = 0, int $pause_ms = 0, int $max_steps = 0 ): array {
		$token = $this->queue->lock( $root_id );
		if ( 0 === $token ) {
			// The process holding the lock schedules its own next run.
			return self::result( self::STATE_BUSY, null );
		}

		$start = $this->now();
		$job   = null;
		$last  = null;
		$steps = 0;
		try {
			$this->note_dead_run( $root_id );
			while ( true ) {
				$job = $this->adopt( $root_id, $job );
				if ( null === $job ) {
					break;
				}
				$job   = $this->step( $job );
				$last  = $job;
				$token = $this->queue->extend( $root_id, $token );
				if ( 0 === $token ) {
					// The lock expired and another run took it over, along with the job.
					return self::result( self::STATE_BUSY, $last );
				}
				$job = $this->persist( $root_id, $job );
				if ( null !== $job && $this->stops( $start, $time_limit, $max_steps, ++$steps, $pause_ms ) ) {
					break;
				}
			}
		} finally {
			$this->queue->unlock( $root_id, $token );
		}

		// Schedule after unlocking, so that the next run can get the lock.
		if ( null !== $job || $this->queue->has_offer( $root_id ) ) {
			$this->queue->schedule();
		}
		if ( null !== $job ) {
			return self::result( self::STATE_QUEUED, $last );
		}
		return self::result( null === $last ? self::STATE_IDLE : self::STATE_DONE, $last );
	}

	/**
	 * Marks the job as failed when the previous run died while processing it. A
	 * successful step clears the mark.
	 *
	 * @param int $root_id ID of the page.
	 */
	private function note_dead_run( int $root_id ): void {
		$job = $this->queue->took_over( $root_id ) ? $this->queue->load( $root_id ) : null;
		if ( null !== $job ) {
			$this->log->failed( $job );
		}
	}

	/**
	 * Runs one step of a job and records a failure in the change log.
	 *
	 * @param array<string,mixed> $job Job.
	 * @return array<string,mixed> The updated job.
	 */
	private function step( array $job ): array {
		return $this->log->run_step( $job, fn( array $job ): array => Ledger::deferred( fn() => $this->operations->step( $job, Operations::threshold(), Operations::core_threshold() ) ) );
	}

	/**
	 * Saves a job after a step, or deletes it when it is finished.
	 *
	 * @param int                 $root_id ID of the page.
	 * @param array<string,mixed> $job     The updated job.
	 * @return array<string,mixed>|null The job, or null when finished.
	 */
	private function persist( int $root_id, array $job ): ?array {
		$done = ! empty( $job['finished'] );
		$this->log->update( $job, ! $done );
		if ( ! $done ) {
			$this->queue->save( $job );
			return $job;
		}
		$this->queue->delete( $root_id );

		/**
		 * Fires when a background batch job completes.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string,mixed> $job The finished job.
		 */
		do_action( 'kiln_hierarchy_guard_job_finished', $job );
		return null;
	}

	/**
	 * Frees memory after a step and checks whether the run must stop. Pauses if it
	 * continues.
	 *
	 * @param float $start      Start time of the run.
	 * @param int   $time_limit Time limit in seconds, 0 for none.
	 * @param int   $max_steps  Maximum number of steps, 0 for no limit.
	 * @param int   $steps      Number of steps done.
	 * @param int   $pause_ms   Pause between steps, in milliseconds.
	 * @return bool
	 */
	private function stops( float $start, int $time_limit, int $max_steps, int $steps, int $pause_ms ): bool {
		$this->flush_runtime();
		if ( ( $max_steps > 0 && $steps >= $max_steps ) || $this->out_of_time( $start, $time_limit ) ) {
			return true;
		}
		if ( $pause_ms > 0 ) {
			usleep( $pause_ms * 1000 );
		}
		return false;
	}

	/**
	 * Builds the return value of run().
	 *
	 * @param string                   $state One of the STATE_ constants.
	 * @param array<string,mixed>|null $job   The last processed job.
	 * @return array{state:string,job:array<string,mixed>|null}
	 */
	private static function result( string $state, ?array $job ): array {
		return [
			'state' => $state,
			'job'   => $job,
		];
	}

	/**
	 * Restarts stale jobs, removes jobs that can't finish, and schedules the next
	 * check while jobs are left.
	 */
	public function watchdog(): void {
		$now   = time();
		$stale = [];
		foreach ( $this->all_roots() as $root_id ) {
			match ( $this->verdict( $root_id, $now ) ) {
				self::UNREADABLE => $this->queue->drop_unreadable( $root_id ),
				self::DROP       => $this->drop( $root_id ),
				self::STALE      => $stale[] = $root_id,
				self::WAITING    => null,
			};
		}
		$this->restart( $stale );
		if ( $this->queue->has_any() ) {
			self::schedule_watchdog();
		}
	}

	/**
	 * Returns the IDs of the pages in the queue, or an empty array when it can't be
	 * read.
	 *
	 * @return int[]
	 */
	private function all_roots(): array {
		try {
			return $this->queue->roots();
		} catch ( Read_Failed ) {
			return [];
		}
	}

	/**
	 * Schedules a run for stale jobs and stops skipping their pages.
	 *
	 * @param int[] $stale IDs of the pages.
	 */
	private function restart( array $stale ): void {
		if ( [] === $stale ) {
			return;
		}
		if ( ! $this->queue->is_scheduled() ) {
			$this->queue->schedule();
		}
		$this->queue->retry( $stale );
	}

	/**
	 * Returns what the watchdog should do with a page's job. After a failed read the
	 * job waits for the next check.
	 *
	 * @param int $root_id ID of the page.
	 * @param int $now     Current timestamp.
	 * @return string UNREADABLE, DROP, STALE or WAITING.
	 */
	private function verdict( int $root_id, int $now ): string {
		try {
			return self::judge( $root_id, $this->queue->load( $root_id ), $this->queue->offered( $root_id ), $now );
		} catch ( Read_Failed ) {
			return self::WAITING;
		}
	}

	/**
	 * Returns the verdict on a job and an offer.
	 *
	 * @param int                      $root_id ID of the page.
	 * @param array<string,mixed>|null $job     The page's job.
	 * @param array<string,mixed>|null $offer   The page's offered job.
	 * @param int                      $now     Current timestamp.
	 * @return string UNREADABLE, DROP, STALE or WAITING.
	 * @throws Read_Failed When the page's status could not be read.
	 */
	private static function judge( int $root_id, ?array $job, ?array $offer, int $now ): string {
		$any = $job ?? $offer;
		if ( null === $any ) {
			return self::UNREADABLE;
		}
		if ( Operations::TYPE_CLEANUP !== ( $any['type'] ?? '' ) && '' === Subtree::status( $root_id ) ) {
			return self::DROP;
		}
		if ( (int) ( $any['created'] ?? 0 ) < $now - self::GIVE_UP_AFTER ) {
			return self::DROP;
		}
		return self::touched( $job, $offer ) < $now - self::STALE_AFTER ? self::STALE : self::WAITING;
	}

	/**
	 * Returns the time a page's job or offer was last saved.
	 *
	 * @param array<string,mixed>|null $job   The page's job.
	 * @param array<string,mixed>|null $offer The page's offered job.
	 * @return int
	 */
	private static function touched( ?array $job, ?array $offer ): int {
		return max( (int) ( $job['touched'] ?? 0 ), (int) ( $offer['touched'] ?? 0 ) );
	}

	/**
	 * Deletes a page's job and offer, unless another process holds the lock.
	 *
	 * @param int $root_id ID of the page.
	 */
	private function drop( int $root_id ): void {
		$token = $this->queue->lock( $root_id );
		if ( 0 === $token ) {
			return;
		}
		$this->queue->delete( $root_id );
		$this->queue->discard_offer( $root_id );
		$this->queue->unlock( $root_id, $token );
	}

	/**
	 * Schedules the next watchdog check in an hour, if none is scheduled. It must
	 * be a single event, so that nothing keeps running after the plugin is removed.
	 */
	public static function schedule_watchdog(): void {
		if ( false === wp_next_scheduled( Queue::WATCHDOG ) ) {
			wp_schedule_single_event( time() + HOUR_IN_SECONDS, Queue::WATCHDOG );
		}
	}

	/**
	 * Schedules a run and the watchdog on activation if there are unfinished jobs.
	 */
	public static function activate(): void {
		$queue = new Queue();
		if ( $queue->has_any() ) {
			self::schedule_watchdog();
			$queue->schedule();
		}
	}

	/**
	 * Clears all scheduled runs on deactivation. Stored jobs are kept for the next
	 * activation.
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( Queue::WATCHDOG );
		wp_unschedule_hook( Queue::HOOK );
		// Action Scheduler stores this option on each site where it created its tables.
		if ( function_exists( 'as_unschedule_all_actions' ) && false !== get_option( 'schema-ActionScheduler_StoreSchema' ) ) {
			as_unschedule_all_actions( '', [], Queue::GROUP );
		}
	}

	/**
	 * Returns the job to process next. A waiting offer replaces the current job, and
	 * is deleted only after it was saved as the job.
	 *
	 * @param int                      $root_id ID of the page.
	 * @param array<string,mixed>|null $current The job processed so far in this run.
	 * @return array<string,mixed>|null
	 * @throws Read_Failed When the job or the offer could not be read.
	 * @throws Write_Failed When the offer could not be saved as the job or deleted.
	 */
	private function adopt( int $root_id, ?array $current ): ?array {
		$job   = $current ?? $this->queue->load( $root_id );
		$offer = $this->queue->offered( $root_id );
		if ( null === $offer ) {
			return $job;
		}
		if ( null !== $job && $offer['id'] === $job['id'] ) {
			// An earlier run saved the offer as the job, but didn't delete the offer.
			$this->queue->drop_offer( $offer );
			return $job;
		}

		$next = Operations::with_baseline( $offer );
		if ( ! $this->queue->save( $next ) ) {
			throw new Write_Failed( 'The job could not be saved.' );
		}
		$this->queue->drop_offer( $offer );
		if ( null !== $job ) {
			$this->log->update( $job, false );
		}
		return $next;
	}

	/**
	 * Returns the time limit of a scheduled run: TIME_LIMIT, or half of PHP's limit
	 * if that is lower.
	 *
	 * @param int|null $max PHP's time limit in seconds. Defaults to max_execution_time().
	 * @return int
	 */
	public static function time_limit( ?int $max = null ): int {
		$max   = $max ?? self::max_execution_time();
		$limit = self::TIME_LIMIT;
		if ( $max > 0 ) {
			$limit = min( $limit, intdiv( $max, 2 ) );
		}
		return max( 1, $limit );
	}

	/**
	 * Returns PHP's time limit in seconds, or 0 for none.
	 *
	 * @return int
	 */
	public static function max_execution_time(): int {
		return (int) ini_get( 'max_execution_time' );
	}

	/**
	 * Returns the time from which a run's limit is counted. With a PHP time limit
	 * this is the start of the request, because several runs can share one request.
	 *
	 * @param int   $max PHP's time limit in seconds, 0 for none.
	 * @param float $now Current time in seconds.
	 * @return float
	 */
	public static function box_start( int $max, float $now ): float {
		$request = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) filter_var( wp_unslash( $_SERVER['REQUEST_TIME_FLOAT'] ), FILTER_VALIDATE_FLOAT ) : 0.0;
		if ( $max > 0 && $request > 0 && $request <= $now ) {
			return $request;
		}
		return $now;
	}

	/**
	 * Checks whether the time limit is reached or memory use is above 80%.
	 *
	 * @param float $start      Start time of the run.
	 * @param int   $time_limit Time limit in seconds, 0 for none.
	 * @return bool
	 */
	private function out_of_time( float $start, int $time_limit ): bool {
		if ( $time_limit > 0 && $this->now() - $start >= $time_limit ) {
			return true;
		}
		$memory = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		return $memory > 0 && memory_get_usage() > 0.8 * $memory;
	}

	/**
	 * Returns the current time in seconds.
	 *
	 * @return float
	 */
	private function now(): float {
		return null === $this->clock ? microtime( true ) : (float) ( $this->clock )();
	}

	/**
	 * Clears the in-memory object cache and query log between steps.
	 */
	private function flush_runtime(): void {
		global $wpdb;

		if ( wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
		if ( defined( 'SAVEQUERIES' ) && SAVEQUERIES ) {
			$wpdb->queries = [];
		}
	}
}
