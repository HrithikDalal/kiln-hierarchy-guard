<?php
/**
 * Runs queued jobs in time-boxed batches.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Batch;

use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Option_Writer;
use KilnHierarchyGuard\Subtree;
use KilnHierarchyGuard\Trash\Change_Log;
use KilnHierarchyGuard\Trash\Operations;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A scheduled run works through the queued roots, oldest first. For each it
 * holds the root's lock and steps its job until the job is done or the run's
 * time or memory runs low, then schedules the next run. A watchdog, scheduled
 * only while jobs wait, restarts a job whose run died each hour, and gives up
 * on one after a week. A run writes its job's record in the user's change
 * log only while it holds the lock: after each step, and when an offer
 * replaces the job.
 */
final class Processor {

	public const TIME_LIMIT    = 20;
	public const STALE_AFTER   = 10 * MINUTE_IN_SECONDS;
	public const GIVE_UP_AFTER = 7 * DAY_IN_SECONDS;

	/**
	 * What run() tells of a root: another process holds its lock, or took
	 * it over during the run; it had nothing to step; its job finished; or
	 * work is left, and a run is scheduled for it.
	 */
	public const STATE_BUSY   = 'busy';
	public const STATE_IDLE   = 'idle';
	public const STATE_DONE   = 'done';
	public const STATE_QUEUED = 'queued';

	/**
	 * A root whose step threw. run() never returns it: a caller that catches
	 * the step's error names the root with it.
	 */
	public const STATE_FAILED = 'failed';

	/**
	 * Queued roots a run reads at a time.
	 */
	private const ROOTS_PER_READ = 100;

	/**
	 * Seconds ahead a run that finds the request's box spent queues its
	 * successor: about the pause Action Scheduler takes before it chains its
	 * next request.
	 */
	private const SPENT_DELAY = 5;

	/**
	 * What the watchdog does with a root, from verdict().
	 */
	private const UNREADABLE = 'unreadable';
	private const DROP       = 'drop';
	private const STALE      = 'stale';
	private const WAITING    = 'waiting';

	/**
	 * Queue.
	 *
	 * @var Queue
	 */
	private Queue $queue;

	/**
	 * Operations.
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
	 * The time in seconds, or null for microtime( true ).
	 *
	 * @var (callable(): float)|null
	 */
	private $clock;

	/**
	 * PHP's time limit in seconds, or null for max_execution_time().
	 *
	 * @var (callable(): int)|null
	 */
	private $limit;

	/**
	 * Constructor.
	 *
	 * @param Queue                 $queue      Queue.
	 * @param Operations            $operations Operations.
	 * @param Change_Log            $log        Change log.
	 * @param (callable(): float)|null $clock   The time in seconds, microtime( true ) when null.
	 * @param (callable(): int)|null   $limit   PHP's time limit in seconds, max_execution_time() when null.
	 */
	public function __construct( Queue $queue, Operations $operations, Change_Log $log, ?callable $clock = null, ?callable $limit = null ) {
		$this->queue      = $queue;
		$this->operations = $operations;
		$this->log        = $log;
		$this->clock      = $clock;
		$this->limit      = $limit;
	}

	/**
	 * Hooks into the schedulers.
	 */
	public function register(): void {
		add_action( Queue::HOOK, [ $this, 'handle' ] );
		add_action( Queue::WATCHDOG, [ $this, 'watchdog' ] );
	}

	/**
	 * Scheduler entry point: one time-boxed run through the queued roots,
	 * oldest first, reading more roots once it has passed those it read.
	 *
	 * The next run is scheduled before the first step, so a run that dies still
	 * leaves one, and again on a time stop, in case a run beside it cleared it.
	 * At the end the run is cleared unless a root it could step is left.
	 *
	 * Passed over: a root another process holds, as that process schedules its
	 * own next run (in case it died, a run left with only such roots is due
	 * when the first of their locks expires); a root whose step failed,
	 * reported under WP_DEBUG and on its job's record, for the watchdog to
	 * restart while the roots behind it go on; and a root whose step killed
	 * the run, by the runs after it until one ends or the watchdog retries it
	 * (the stepping note carries up to Queue::PASSED_CAP of these). A root with
	 * nothing to step is left to the watchdog, which drops a row that does not
	 * decode.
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
		$this->queue->forget_queued();
		$this->queue->schedule();
		do {
			$roots = array_diff( $this->queue->roots( self::ROOTS_PER_READ + count( $passed ) ), $passed );
			foreach ( $roots as $root_id ) {
				// Whole seconds left. In a box of its own the first root always gets a step, as run()
				// always takes one; once a shared box is spent, no run of the request starts a step.
				$left = $this->left( $limit, $start );
				if ( $this->out_of_time( $start, 0 ) || ( $strict && $left < 1 ) ) {
					$this->time_stop( $carried );
					return;
				}
				$strict   = true;
				$passed[] = $root_id;
				$this->queue->mark_stepping( $root_id, $carried );
				$this->step_root( $root_id, max( 1, $left ), $skip, $busy );
			}
		} while ( [] !== $roots );

		$this->wind_up( $skip, $busy );
	}

	/**
	 * Whole seconds left in the run's time box.
	 *
	 * @param int   $limit Seconds the box holds.
	 * @param float $start When the box started.
	 * @return int
	 */
	private function left( int $limit, float $start ): int {
		return (int) floor( $limit - ( $this->now() - $start ) );
	}

	/**
	 * Ends a run whose request's box was spent before it started. With no
	 * job waiting it ends as a run that found no root does; else its
	 * successor is due a few seconds ahead, so a runner that claims due
	 * actions again in this request doesn't spin on it.
	 */
	private function spent(): void {
		if ( [] === $this->queue->roots( 1 ) ) {
			$this->queue->unschedule();
			return;
		}
		$this->queue->forget_queued();
		$this->queue->schedule( self::SPENT_DELAY );
	}

	/**
	 * Ends a run whose time is up: the note keeps passing its carried roots
	 * over, and its successor is scheduled again, in case a run beside it
	 * cleared it.
	 *
	 * @param int[] $carried Roots runs before this one passed over.
	 */
	private function time_stop( array $carried ): void {
		$this->queue->mark_stepping( 0, $carried );
		$this->queue->forget_queued();
		$this->queue->schedule();
	}

	/**
	 * Runs one root's job and notes the root as passed over when the run
	 * could not step it: another process holds it, it has nothing to step,
	 * or its step failed, which is reported under WP_DEBUG.
	 *
	 * @param int   $root_id Root page.
	 * @param int   $left    Seconds left.
	 * @param int[] $skip    Roots passed over, added to.
	 * @param int[] $busy    Those another process holds, added to.
	 */
	private function step_root( int $root_id, int $left, array &$skip, array &$busy ): void {
		try {
			$state = $this->run( $root_id, $left )['state'];
		} catch ( Throwable $e ) {
			$state = self::STATE_FAILED;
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
	 * Ends a run that went through every root it could: the next run is
	 * cleared, unless a root it could step is left. When the roots left
	 * include some another process holds, it is due when the first of their
	 * locks expires, or now if one of them is free already: that process may
	 * have died with them.
	 *
	 * @param int[] $skip Roots the run passed over.
	 * @param int[] $busy Those of them another process held.
	 */
	private function wind_up( array $skip, array $busy ): void {
		$this->queue->end_stepping();
		$this->queue->unschedule();
		$waiting = $this->queue->roots( self::ROOTS_PER_READ + count( $skip ) );
		if ( [] !== array_diff( $waiting, $skip ) ) {
			$this->queue->schedule();
		} elseif ( [] !== array_intersect( $waiting, $busy ) ) {
			// Only those still waiting: one whose job finished meanwhile is free too, but has nothing to step.
			$this->queue->schedule( max( 0, $this->queue->lock_expiry( array_intersect( $waiting, $busy ) ) - time() ) );
		}
	}

	/**
	 * Steps a root's job while holding its lock.
	 *
	 * @param int $root_id    Root page.
	 * @param int $time_limit Seconds before the run stops and schedules the rest, 0 for no limit.
	 * @param int $pause_ms   Pause between steps, in milliseconds.
	 * @param int $max_steps  Steps before the run stops and schedules the rest, 0 for no limit.
	 * @return array{state:string,job:array<string,mixed>|null} state is STATE_BUSY (another run holds the lock, or took it over), STATE_IDLE, STATE_DONE or STATE_QUEUED; job is the last one stepped.
	 */
	public function run( int $root_id, int $time_limit = 0, int $pause_ms = 0, int $max_steps = 0 ): array {
		$token = $this->queue->lock( $root_id );
		if ( 0 === $token ) {
			// Another run holds the lock; it reschedules itself if work is left.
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
					// Another run took the lock over after it expired; that run owns the job now.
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

		// Scheduled after the unlock, so the next run cannot find this one still holding it.
		if ( null !== $job || null !== $this->queue->offered( $root_id ) ) {
			$this->queue->schedule();
		}
		if ( null !== $job ) {
			return self::result( self::STATE_QUEUED, $last );
		}
		return self::result( null === $last ? self::STATE_IDLE : self::STATE_DONE, $last );
	}

	/**
	 * When this run took the lock over from a run that died mid-step, past
	 * what a catch can record, the job is recorded as failed before it is
	 * stepped again: a step that goes through clears it at once, and one
	 * that dies the same way leaves the notice saying the work stopped.
	 *
	 * @param int $root_id Root page, whose lock this run holds.
	 */
	private function note_dead_run( int $root_id ): void {
		$job = $this->queue->took_over( $root_id ) ? $this->queue->load( $root_id ) : null;
		if ( null !== $job ) {
			$this->log->failed( $job );
		}
	}

	/**
	 * One step of a job, with the default budgets. A step that fails is
	 * recorded while this run holds the lock (Change_Log::run_step()), then
	 * the failure goes on to the caller.
	 *
	 * @param array<string,mixed> $job Job.
	 * @return array<string,mixed> The stepped job.
	 */
	private function step( array $job ): array {
		return $this->log->run_step( $job, fn( array $job ): array => Ledger::deferred( fn() => $this->operations->step( $job, Operations::threshold(), Operations::core_threshold() ) ) );
	}

	/**
	 * Writes a stepped job's record, then deletes the job once it finished
	 * or saves it for its next step.
	 *
	 * @param int                 $root_id Root page.
	 * @param array<string,mixed> $job     Stepped job.
	 * @return array<string,mixed>|null The job, or null once it finished.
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
	 * After a step that left work: frees the step's memory and tells whether
	 * the run stops here, pausing first when it goes on.
	 *
	 * @param float $start      now() at the start of the run.
	 * @param int   $time_limit Seconds, 0 for no limit.
	 * @param int   $max_steps  Steps, 0 for no limit.
	 * @param int   $steps      Steps taken.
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
	 * What run() returns.
	 *
	 * @param string                   $state One of the STATE_ constants run() returns.
	 * @param array<string,mixed>|null $job   The last job stepped.
	 * @return array{state:string,job:array<string,mixed>|null}
	 */
	private static function result( string $state, ?array $job ): array {
		return [
			'state' => $state,
			'job'   => $job,
		];
	}

	/**
	 * Restarts jobs whose run died, retrying a root runs passed over once its
	 * job has waited past STALE_AFTER, drops jobs that can no longer finish
	 * and rows that do not decode, then checks again in an hour while any job
	 * waits.
	 */
	public function watchdog(): void {
		$now   = time();
		$stale = [];
		foreach ( $this->queue->roots() as $root_id ) {
			$job   = $this->queue->load( $root_id );
			$offer = $this->queue->offered( $root_id );
			match ( self::verdict( $root_id, $job, $offer, $now ) ) {
				self::UNREADABLE => $this->queue->drop_unreadable( $root_id ),
				self::DROP       => $this->drop( $root_id ),
				self::STALE      => $stale[] = $root_id,
				self::WAITING    => null,
			};
		}
		$this->restart( $stale );
		if ( [] !== $this->queue->roots( 1 ) ) {
			self::schedule_watchdog();
		}
	}

	/**
	 * Restarts roots whose run has been silent past STALE_AFTER: a run is
	 * scheduled unless one is, and runs stop passing them over.
	 *
	 * @param int[] $stale Roots.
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
	 * What the watchdog does with a root: drop a row that does not decode,
	 * drop a job whose page is gone (a cleanup's page always is) or that has
	 * waited past GIVE_UP_AFTER, retry one whose run has been silent past
	 * STALE_AFTER, or leave it waiting.
	 *
	 * @param int                      $root_id Root page.
	 * @param array<string,mixed>|null $job     The root's job.
	 * @param array<string,mixed>|null $offer   The root's offer.
	 * @param int                      $now     The time.
	 * @return string One of the verdict constants.
	 */
	private static function verdict( int $root_id, ?array $job, ?array $offer, int $now ): string {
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
	 * When a root's job or offer was last written.
	 *
	 * @param array<string,mixed>|null $job   The root's job.
	 * @param array<string,mixed>|null $offer The root's offer.
	 * @return int
	 */
	private static function touched( ?array $job, ?array $offer ): int {
		return max( (int) ( $job['touched'] ?? 0 ), (int) ( $offer['touched'] ?? 0 ) );
	}

	/**
	 * Drops a root's job and offer under its lock. A run holding the lock
	 * means the job is alive: the next check sees it again. Nothing is
	 * recorded: by then the change the job was part of has expired, so no
	 * screen could show it.
	 *
	 * @param int $root_id Root page.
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
	 * Schedules the watchdog an hour ahead, unless it is scheduled already.
	 * It is a single event, so on a site where the plugin is no longer active,
	 * as after a network deactivation, it runs once more with nothing hooked
	 * and is gone.
	 */
	public static function schedule_watchdog(): void {
		if ( false === wp_next_scheduled( Queue::WATCHDOG ) ) {
			wp_schedule_single_event( time() + HOUR_IN_SECONDS, Queue::WATCHDOG );
		}
	}

	/**
	 * Activation: the watchdog restarts jobs left from before, when there are any.
	 */
	public static function activate(): void {
		if ( [] !== ( new Queue() )->roots( 1 ) ) {
			self::schedule_watchdog();
		}
	}

	/**
	 * Deactivation: stop scheduled runs. Stored jobs stay: activation, or on
	 * a network a subsite's first admin load after the plugin is
	 * network-activated again, schedules the watchdog while any wait.
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( Queue::WATCHDOG );
		wp_unschedule_hook( Queue::HOOK );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', [], Queue::GROUP );
		}
	}

	/**
	 * The job to step next: a waiting offer replaces the current job.
	 *
	 * @param int                      $root_id Root page.
	 * @param array<string,mixed>|null $current Job stepped so far in this run.
	 * @return array<string,mixed>|null
	 */
	private function adopt( int $root_id, ?array $current ): ?array {
		$offer = $this->queue->take_offer( $root_id );
		if ( null === $offer ) {
			return $current ?? $this->queue->load( $root_id );
		}

		$replaced = $current ?? $this->queue->load( $root_id );
		if ( null !== $replaced ) {
			$this->log->update( $replaced, false );
		}
		$offer = Operations::with_baseline( $offer );
		$this->queue->save( $offer );
		return $offer;
	}

	/**
	 * Seconds a scheduled run may take: 20, or half of PHP's time limit when that is lower.
	 *
	 * @param int|null $max PHP's time limit in seconds, max_execution_time() when null.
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
	 * PHP's time limit in seconds, 0 for none, as in WP-CLI.
	 *
	 * @return int
	 */
	public static function max_execution_time(): int {
		return (int) ini_get( 'max_execution_time' );
	}

	/**
	 * When a scheduled run's time box starts. Under PHP's time limit it is
	 * the request's start, so the runs of one cron request share one box and
	 * can't take the whole limit between them; without a start above 0 and
	 * not after now, it is the run's own. With no limit, as in WP-CLI or
	 * a long-lived Action Scheduler runner, nothing stops the process for
	 * time, and each run's box starts with the run: counted from the
	 * process's start, a run late in it would never step.
	 *
	 * @param int   $max PHP's time limit in seconds, 0 for none.
	 * @param float $now The run's start, from its clock.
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
	 * Whether the run should stop: its time is up, or memory use passed 80%.
	 *
	 * @param float $start      now() at the start of the run.
	 * @param int   $time_limit Seconds, 0 for no limit.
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
	 * The time in seconds.
	 *
	 * @return float
	 */
	private function now(): float {
		return null === $this->clock ? microtime( true ) : (float) ( $this->clock )();
	}

	/**
	 * Frees the in-process object cache between steps, so a long run does not
	 * keep every post it touched in memory.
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
