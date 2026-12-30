<?php
/**
 * WP-CLI command for the background jobs.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Batch;

use KilnHierarchyGuard\Compat\Yoast;
use KilnHierarchyGuard\Option_Writer;
use KilnHierarchyGuard\Read_Failed;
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
	 * Full name of the command, for messages.
	 */
	public const PROCESS_JOBS = 'wp kiln-hierarchy-guard process-jobs';

	/**
	 * Maximum value of --sleep, in milliseconds.
	 */
	private const MAX_SLEEP = 60000;

	/**
	 * Maximum number of additional runs per job.
	 */
	private const RUNS = 1000;

	/**
	 * Background job queue.
	 *
	 * @var Queue
	 */
	private Queue $queue;

	/**
	 * Background job processor.
	 *
	 * @var Processor
	 */
	private Processor $processor;

	/**
	 * Yoast SEO compatibility.
	 *
	 * @var Yoast
	 */
	private Yoast $yoast;

	/**
	 * Constructor.
	 *
	 * @param Queue     $queue     Background job queue.
	 * @param Processor $processor Background job processor.
	 * @param Yoast     $yoast     Yoast SEO compatibility.
	 */
	public function __construct( Queue $queue, Processor $processor, Yoast $yoast ) {
		$this->queue     = $queue;
		$this->processor = $processor;
		$this->yoast     = $yoast;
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
	 * @param string[]                 $args       Positional arguments.
	 * @param array<string,int|string> $assoc_args Options.
	 */
	public function process_jobs( array $args, array $assoc_args ): void {
		$pause = self::pause( $assoc_args['sleep'] ?? '250' );
		try {
			$ran = $this->drain_all( $pause );
		} catch ( Read_Failed $e ) {
			\WP_CLI::error( Option_Writer::text( $e ) );
			return;
		}
		$seo    = $this->yoast->rebuild_all_pending();
		$busy   = count( array_filter( $ran['busy'], fn( int $root_id ): bool => $this->queue->has( $root_id ) ) );
		$failed = count( $ran['failed'] );
		if ( 0 === $busy && 0 === $failed && [] === $ran['queued'] ) {
			\WP_CLI::success( self::summary( $ran['processed'], [] !== $ran['busy'], $seo ) );
			return;
		}
		// Don't report success while jobs are left or have failed.
		\WP_CLI::log( self::summary( $ran['processed'], true, $seo ) );
		if ( $busy > 0 ) {
			\WP_CLI::warning(
				1 === $busy
					? '1 job is still queued because another process is working on it; run this command again once it finishes.'
					: sprintf( '%d jobs are still queued because another process is working on them; run this command again once it finishes.', $busy )
			);
		}
		if ( $failed > 0 ) {
			// Exits with code 1 only when a job failed.
			\WP_CLI::error( 1 === $failed ? '1 job failed.' : sprintf( '%d jobs failed.', $failed ) );
		}
	}

	/**
	 * Validates the --sleep option and exits with an error when it is invalid.
	 *
	 * @param mixed $sleep Option value: a string, or false for --no-sleep. WP-CLI passes the default when --sleep has no value.
	 * @return int
	 */
	private static function pause( $sleep ): int {
		$pause = is_string( $sleep ) || is_int( $sleep ) ? filter_var(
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
	 * Runs the queued jobs until none is left that can be processed.
	 *
	 * @param int $pause Pause between batches, in milliseconds.
	 * @return array{processed:int,busy:int[],idle:int[],failed:int[],queued:int[]} Number of finished jobs, and the IDs of the pages that were skipped.
	 * @throws Read_Failed When the queue could not be read.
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
	 * Runs the job of one page and adds the result to the totals.
	 *
	 * @param int                                                                      $root_id ID of the page.
	 * @param int                                                                      $pause   Pause between batches, in milliseconds.
	 * @param array{processed:int,busy:int[],idle:int[],failed:int[],queued:int[]} $ran     Results so far.
	 * @return array{processed:int,busy:int[],idle:int[],failed:int[],queued:int[]}
	 */
	private function drain_root( int $root_id, int $pause, array $ran ): array {
		try {
			$result = $this->drain( $root_id, $pause );
		} catch ( Throwable $e ) {
			// Continue with the other jobs after an error.
			\WP_CLI::warning( sprintf( 'Page %d: its job failed, so it is left for the next run: %s', $root_id, Option_Writer::text( $e ) ) );
			$result = [
				'state' => Processor::STATE_FAILED,
				'job'   => null,
			];
		}
		$passed = match ( $result['state'] ) {
			Processor::STATE_DONE   => null,
			Processor::STATE_FAILED => 'failed',
			// The page has no job that can be read.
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
	 * Logs that a page is skipped because another process is working on it.
	 *
	 * @param int $root_id ID of the page.
	 * @return string Key of the result list to add the page to.
	 */
	private static function skipped( int $root_id ): string {
		\WP_CLI::log( sprintf( 'Page %d: skipped, another process is working on it.', $root_id ) );
		return 'busy';
	}

	/**
	 * Logs that a page's job isn't finished.
	 *
	 * @param int $root_id ID of the page.
	 * @return string Key of the result list to add the page to.
	 */
	private static function still_queued( int $root_id ): string {
		\WP_CLI::warning( sprintf( 'Page %d: its job is still queued; run this command again to finish it.', $root_id ) );
		return 'queued';
	}

	/**
	 * Logs what a finished job did.
	 *
	 * @param array<string,mixed>|null $job The finished job.
	 */
	private static function finished( ?array $job ): void {
		foreach ( null !== $job ? self::describe( $job ) : [] as $line ) {
			\WP_CLI::log( $line );
		}
	}

	/**
	 * Returns the final message.
	 *
	 * @param int  $processed Number of finished jobs.
	 * @param bool $passed    Whether any page was skipped.
	 * @param int  $seo       Number of pages whose Yoast SEO data was updated.
	 * @return string
	 */
	private static function summary( int $processed, bool $passed, int $seo ): string {
		$parts = [];
		if ( $processed > 0 || $passed ) {
			$parts[] = 1 === $processed ? 'Processed 1 job.' : sprintf( 'Processed %d jobs.', $processed );
		}
		if ( $seo > 0 ) {
			$parts[] = sprintf(
				1 === $seo ? 'Updated the SEO data of %s page in Yoast SEO.' : 'Updated the SEO data of %s pages in Yoast SEO.',
				number_format( $seo )
			);
		}
		return [] === $parts ? 'No queued jobs.' : implode( ' ', $parts );
	}

	/**
	 * Returns the lines that describe a finished job.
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
	 * Returns a count with its noun, such as "1 subpage" or "1,200 subpages".
	 *
	 * @param int $count Number of subpages.
	 * @return string
	 */
	public static function subpages( int $count ): string {
		return number_format( $count ) . ( 1 === $count ? ' subpage' : ' subpages' );
	}

	/**
	 * Runs a page's job until it is finished, locked by another process or out of
	 * runs.
	 *
	 * @param int $root_id ID of the page.
	 * @param int $pause   Pause between batches, in milliseconds.
	 * @return array{state:string,job:array<string,mixed>|null} Result of Processor::run().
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
