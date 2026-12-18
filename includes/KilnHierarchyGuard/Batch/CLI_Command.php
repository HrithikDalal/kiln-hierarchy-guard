<?php
/**
 * WP-CLI access to the batch queue.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Batch;

use KilnHierarchyGuard\Option_Writer;
use KilnHierarchyGuard\Trash\Operations;
use KilnHierarchyGuard\Trash\Trash_Handler;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages Hierarchy Guard background jobs.
 */
final class CLI_Command {

	/**
	 * The command that runs every queued job, as an admin types it: the
	 * name the plugin registers the command under and process_jobs()'s
	 * subcommand. The notices and the CLI lines that name it read it here.
	 */
	public const PROCESS_JOBS = 'wp kiln-hierarchy-guard process-jobs';

	/**
	 * The longest pause --sleep takes, in milliseconds.
	 */
	private const MAX_SLEEP = 60000;

	/**
	 * Runs a root's job gets after its first: each steps until the memory
	 * check stops it, so how far they get varies.
	 */
	private const RUNS = 1000;

	/**
	 * Queue.
	 *
	 * @var Queue
	 */
	private Queue $queue;

	/**
	 * Processor.
	 *
	 * @var Processor
	 */
	private Processor $processor;

	/**
	 * Constructor.
	 *
	 * @param Queue     $queue     Queue.
	 * @param Processor $processor Processor.
	 */
	public function __construct( Queue $queue, Processor $processor ) {
		$this->queue     = $queue;
		$this->processor = $processor;
	}

	/**
	 * Runs every queued job to completion.
	 *
	 * Use this where WP-Cron is disabled or only runs on traffic.
	 *
	 * ## OPTIONS
	 *
	 * [--sleep=<milliseconds>]
	 * : Pause between batches, to spare database replicas: a whole number from 0 to 60000.
	 * ---
	 * default: 250
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp kiln-hierarchy-guard process-jobs
	 *     wp kiln-hierarchy-guard process-jobs --sleep=0
	 *
	 * @subcommand process-jobs
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string,string> $assoc_args Options.
	 */
	public function process_jobs( array $args, array $assoc_args ): void {
		$ran    = $this->drain_all( self::pause( $assoc_args['sleep'] ?? '250' ) );
		$busy   = count( array_filter( $ran['busy'], fn( int $root_id ): bool => null !== $this->queue->load( $root_id ) || null !== $this->queue->offered( $root_id ) ) );
		$failed = count( $ran['failed'] );
		if ( 0 === $busy && 0 === $failed && [] === $ran['queued'] ) {
			\WP_CLI::success( self::summary( $ran['processed'], [] !== $ran['busy'] ) );
			return;
		}
		// Work is left, or failed: the command doesn't end as a success.
		\WP_CLI::log( self::summary( $ran['processed'], true ) );
		if ( $busy > 0 ) {
			\WP_CLI::warning(
				1 === $busy
					? '1 job is still queued because another process is working on it; run this command again once it finishes.'
					: sprintf( '%d jobs are still queued because another process is working on them; run this command again once it finishes.', $busy )
			);
		}
		if ( $failed > 0 ) {
			// Another process working, or work left, is no failure; a job whose step failed is, so the command exits 1.
			\WP_CLI::error( 1 === $failed ? '1 job failed.' : sprintf( '%d jobs failed.', $failed ) );
		}
	}

	/**
	 * The pause between steps --sleep asks for: a whole number of
	 * milliseconds up to a minute, or the command stops with an error.
	 *
	 * @param mixed $sleep The option as WP-CLI passes it: a string, or true for a bare flag.
	 * @return int
	 */
	private static function pause( $sleep ): int {
		$pause = is_string( $sleep ) ? filter_var(
			$sleep,
			FILTER_VALIDATE_INT,
			[
				'options' => [
					'min_range' => 0,
					'max_range' => self::MAX_SLEEP,
				],
			]
		) : false;
		if ( false === $pause ) {
			\WP_CLI::error( 'The --sleep value must be a whole number of milliseconds from 0 to 60000.' );
		}
		return (int) $pause;
	}

	/**
	 * Runs every queued root until none is left that this run can step,
	 * passing over the roots another process holds, those with nothing to
	 * step, those whose step fails and those whose job is still queued
	 * when its runs end.
	 *
	 * @param int $pause Pause between steps, in milliseconds.
	 * @return array{processed:int,busy:int[],idle:int[],failed:int[],queued:int[]} Jobs run to completion, and the roots passed over.
	 */
	private function drain_all( int $pause ): array {
		$ran = [
			'processed' => 0,
			'busy'      => [],
			'idle'      => [],
			'failed'    => [],
			'queued'    => [],
		];
		for ( $pass = 0; $pass < 100; $pass++ ) {
			$roots  = array_diff( $this->queue->roots(), $ran['busy'], $ran['idle'], $ran['failed'], $ran['queued'] );
			$before = $ran['processed'];
			foreach ( $roots as $root_id ) {
				$ran = $this->drain_root( (int) $root_id, $pause, $ran );
			}
			if ( [] === $roots || $ran['processed'] === $before ) {
				break;
			}
		}
		return $ran;
	}

	/**
	 * Runs one root's job to completion, prints what it did, and notes the
	 * root when it is passed over.
	 *
	 * @param int                                                                      $root_id Root page.
	 * @param int                                                                      $pause   Pause between steps, in milliseconds.
	 * @param array{processed:int,busy:int[],idle:int[],failed:int[],queued:int[]} $ran     What the command has run so far.
	 * @return array{processed:int,busy:int[],idle:int[],failed:int[],queued:int[]}
	 */
	private function drain_root( int $root_id, int $pause, array $ran ): array {
		try {
			$result = $this->drain( $root_id, $pause );
		} catch ( Throwable $e ) {
			// As a cron run does: the root is passed over, and the roots behind it go on.
			\WP_CLI::warning( sprintf( 'Page %d: its job failed, so it is left for the next run: %s', $root_id, Option_Writer::text( $e ) ) );
			$result = [
				'state' => Processor::STATE_FAILED,
				'job'   => null,
			];
		}
		$passed = match ( $result['state'] ) {
			Processor::STATE_DONE   => null,
			Processor::STATE_FAILED => 'failed',
			// Nothing to step, such as a row that did not decode: not a job.
			Processor::STATE_IDLE   => 'idle',
			Processor::STATE_BUSY   => self::skipped( $root_id ),
			Processor::STATE_QUEUED => self::still_queued( $root_id ),
		};
		if ( null !== $passed ) {
			$ran[ $passed ][] = $root_id;
			return $ran;
		}
		self::finished( $result['job'] );
		++$ran['processed'];
		return $ran;
	}

	/**
	 * Says a root another process holds is passed over.
	 *
	 * @param int $root_id Root page.
	 * @return string The list it is noted in.
	 */
	private static function skipped( int $root_id ): string {
		\WP_CLI::log( sprintf( 'Page %d: skipped, another process is working on it.', $root_id ) );
		return 'busy';
	}

	/**
	 * Says a root whose job is still queued when its runs end is passed
	 * over: work is left, so it is no processed job.
	 *
	 * @param int $root_id Root page.
	 * @return string The list it is noted in.
	 */
	private static function still_queued( int $root_id ): string {
		\WP_CLI::warning( sprintf( 'Page %d: its job is still queued; run this command again to finish it.', $root_id ) );
		return 'queued';
	}

	/**
	 * Prints what a finished job did.
	 *
	 * @param array<string,mixed>|null $job The last job stepped.
	 */
	private static function finished( ?array $job ): void {
		foreach ( null !== $job ? self::describe( $job ) : [] as $line ) {
			\WP_CLI::log( $line );
		}
	}

	/**
	 * The run's last line.
	 *
	 * @param int  $processed Jobs run to completion.
	 * @param bool $passed    Whether a root was passed over, busy, failing or still queued.
	 * @return string
	 */
	private static function summary( int $processed, bool $passed ): string {
		if ( 0 === $processed && ! $passed ) {
			return 'No queued jobs.';
		}
		return 1 === $processed ? 'Processed 1 job.' : sprintf( 'Processed %d jobs.', $processed );
	}

	/**
	 * The lines about a finished job: what its trash or restore did, as an
	 * inline one prints it, or that a cleanup ran.
	 *
	 * @param array<string,mixed> $job Job.
	 * @return string[]
	 */
	public static function describe( array $job ): array {
		$root = (int) $job['root'];
		if ( null === Operations::action_for( (string) $job['type'] ) ) {
			return [ sprintf( 'Page %d: cleaned up after the deleted page.', $root ) ];
		}
		$lines = Trash_Handler::outcome_lines( $job );
		return [] !== $lines ? $lines : [ sprintf( 'Page %d: no subpages were left to change.', $root ) ];
	}

	/**
	 * "1 subpage", "1,200 subpages".
	 *
	 * @param int $count Count.
	 * @return string
	 */
	public static function subpages( int $count ): string {
		return number_format( $count ) . ( 1 === $count ? ' subpage' : ' subpages' );
	}

	/**
	 * Runs a root's job until it is done or another process holds it, after
	 * dropping a row of it that does not decode; after RUNS more runs, it
	 * is left queued.
	 *
	 * @param int $root_id Root page.
	 * @param int $pause   Pause between steps, in milliseconds.
	 * @return array{state:string,job:array<string,mixed>|null} As Processor::run() returns it.
	 */
	private function drain( int $root_id, int $pause ): array {
		$this->queue->drop_unreadable( $root_id );
		$result = $this->processor->run( $root_id, 0, $pause );
		for ( $i = 0; $i < self::RUNS && Processor::STATE_QUEUED === $result['state']; $i++ ) {
			$result = $this->processor->run( $root_id, 0, $pause );
		}
		return $result;
	}
}
