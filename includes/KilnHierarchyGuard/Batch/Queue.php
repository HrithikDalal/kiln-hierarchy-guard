<?php
/**
 * Stores, locks and schedules background jobs.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Batch;

use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Read_Failed;
use KilnHierarchyGuard\Write_Failed;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores one job per page, so that a trash and a restore of the same page can't
 * run together. Only the process that holds the page's lock may write its job.
 * Other processes store their job as an offer, which the holder takes over. All
 * rows are read and written with direct queries, because get_option() can return
 * values that another process has changed.
 */
final class Queue {

	public const HOOK         = 'kiln_hierarchy_guard_process_batch';
	public const WATCHDOG     = 'kiln_hierarchy_guard_watchdog';
	public const GROUP        = 'kiln-hierarchy-guard';
	public const JOB_PREFIX   = 'kiln_hierarchy_guard_job_';
	public const OFFER_SUFFIX = '_next';
	public const LOCK_PREFIX  = 'kiln_hierarchy_guard_lock_';
	public const LOCK_TTL     = 300;
	public const STEPPING     = 'kiln_hierarchy_guard_stepping';
	public const PASSED_CAP   = 20;

	/**
	 * Whether this request has already queued a run in Action Scheduler.
	 *
	 * @var bool
	 */
	private bool $queued_in_as = false;

	/**
	 * Last STEPPING value written or read by this process.
	 *
	 * @var string
	 */
	private string $note = '';

	/**
	 * Whether the last lock of a page was taken over from an expired one, keyed by
	 * page ID.
	 *
	 * @var array<int,bool>
	 */
	private array $taken_over = [];

	/**
	 * Unique ID of this run, stored in the STEPPING option.
	 *
	 * @var string
	 */
	private string $run = '';

	/**
	 * Returns the option name of a page's job.
	 *
	 * @param int $root_id ID of the page.
	 * @return string
	 */
	public static function job_option( int $root_id ): string {
		return self::JOB_PREFIX . $root_id;
	}

	/**
	 * Returns the option name of a page's offer.
	 *
	 * @param int $root_id ID of the page.
	 * @return string
	 */
	public static function offer_option( int $root_id ): string {
		return self::JOB_PREFIX . $root_id . self::OFFER_SUFFIX;
	}

	/**
	 * Returns the option name of a page's lock.
	 *
	 * @param int $root_id ID of the page.
	 * @return string
	 */
	public static function lock_option( int $root_id ): string {
		return self::LOCK_PREFIX . $root_id;
	}

	/**
	 * Stores a page's job and schedules the watchdog.
	 *
	 * @param array<string,mixed> $job Job.
	 * @return bool Whether the job was stored.
	 */
	public function save( array $job ): bool {
		$job['touched'] = time();
		$saved          = $this->write( self::job_option( (int) $job['root'] ), $job );
		Processor::schedule_watchdog();
		return $saved;
	}

	/**
	 * Returns a page's job.
	 *
	 * @param int $root_id ID of the page.
	 * @return array<string,mixed>|null
	 * @throws Read_Failed When the read failed.
	 */
	public function load( int $root_id ): ?array {
		return $this->job( $this->lookup( self::job_option( $root_id ) ) );
	}

	/**
	 * Deletes a page's job.
	 *
	 * @param int $root_id ID of the page.
	 */
	public function delete( int $root_id ): void {
		$this->erase( self::job_option( $root_id ) );
		$this->settle();
	}

	/**
	 * Stores a job for the process that holds the page's lock to take over.
	 *
	 * @param array<string,mixed> $job Job.
	 */
	public function offer( array $job ): void {
		$job['touched'] = time();
		$this->write( self::offer_option( (int) $job['root'] ), $job );
		Processor::schedule_watchdog();
	}

	/**
	 * Returns a page's offer without removing it.
	 *
	 * @param int $root_id ID of the page.
	 * @return array<string,mixed>|null
	 * @throws Read_Failed When the read failed.
	 */
	public function offered( int $root_id ): ?array {
		return $this->job( $this->lookup( self::offer_option( $root_id ) ) );
	}

	/**
	 * Checks whether a page has an offer. Returns true when the read failed.
	 *
	 * @param int $root_id ID of the page.
	 * @return bool
	 */
	public function has_offer( int $root_id ): bool {
		try {
			return null !== $this->offered( $root_id );
		} catch ( Read_Failed ) {
			return true;
		}
	}

	/**
	 * Checks whether a page has a job or an offer. Returns true when a read failed.
	 *
	 * @param int $root_id ID of the page.
	 * @return bool
	 */
	public function has( int $root_id ): bool {
		try {
			return null !== $this->load( $root_id ) || null !== $this->offered( $root_id );
		} catch ( Read_Failed ) {
			return true;
		}
	}

	/**
	 * Returns a page's job or offer if it belongs to the given change, or null when
	 * there is none or a read failed.
	 *
	 * @param int    $root_id   ID of the page.
	 * @param string $change_id Change ID.
	 * @return array<string,mixed>|null
	 */
	public function job_for( int $root_id, string $change_id ): ?array {
		if ( '' === $change_id ) {
			return null;
		}
		try {
			foreach ( [ 'load', 'offered' ] as $read ) {
				$job = $this->$read( $root_id );
				if ( null !== $job && (string) ( $job['change'] ?? '' ) === $change_id ) {
					return $job;
				}
			}
		} catch ( Read_Failed ) {
			return null;
		}
		return null;
	}

	/**
	 * Removes and returns a page's offer. Returns null if the offer was replaced in
	 * the meantime.
	 *
	 * @param int $root_id ID of the page.
	 * @return array<string,mixed>|null
	 * @throws Read_Failed When the read failed.
	 */
	public function take_offer( int $root_id ): ?array {
		$name = self::offer_option( $root_id );
		$raw  = $this->lookup( $name );
		if ( null === $raw ) {
			return null;
		}

		return 1 === $this->erase_unchanged( $name, $raw ) ? $this->job( $raw ) : null;
	}

	/**
	 * Deletes an offer that was saved as the page's job. An offer that replaced it
	 * in the meantime is kept.
	 *
	 * @param array<string,mixed> $offer Offer from offered().
	 * @throws Write_Failed When the query failed.
	 */
	public function drop_offer( array $offer ): void {
		if ( false === $this->erase_unchanged( self::offer_option( (int) $offer['root'] ), maybe_serialize( $offer ) ) ) {
			throw new Write_Failed( 'The offer could not be deleted.' );
		}
	}

	/**
	 * Deletes a page's offer.
	 *
	 * @param int $root_id ID of the page.
	 */
	public function discard_offer( int $root_id ): void {
		$this->erase( self::offer_option( $root_id ) );
		$this->settle();
	}

	/**
	 * Returns the IDs of pages with a job or an offer, oldest first.
	 *
	 * @param int $limit Maximum number of pages.
	 * @return int[]
	 * @throws Read_Failed When the query failed.
	 */
	public function roots( int $limit = 100 ): array {
		global $wpdb;

		$limit = max( 1, $limit );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The options API can't search by name prefix.
		$answered = $wpdb->query( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC LIMIT %d", $wpdb->esc_like( self::JOB_PREFIX ) . '%', 2 * $limit ) );
		$names    = Ledger::looked_up( $answered, static fn( array $rows ): array => array_column( $rows, 'option_name' ) );

		$roots = [];
		foreach ( $names as $name ) {
			if ( 1 === preg_match( '/^' . preg_quote( self::JOB_PREFIX, '/' ) . '(\d+)(?:' . preg_quote( self::OFFER_SUFFIX, '/' ) . ')?$/', (string) $name, $match ) ) {
				$roots[ (int) $match[1] ] = true;
			}
		}
		return array_slice( array_keys( $roots ), 0, $limit );
	}

	/**
	 * Checks whether any page has a job or an offer. Returns true when the read
	 * failed.
	 *
	 * @return bool
	 */
	public function has_any(): bool {
		try {
			return [] !== $this->roots( 1 );
		} catch ( Read_Failed ) {
			return true;
		}
	}

	/**
	 * Deletes a page's job or offer if it can't be read as one.
	 *
	 * @param int $root_id ID of the page.
	 */
	public function drop_unreadable( int $root_id ): void {
		global $wpdb;

		foreach ( [ self::job_option( $root_id ), self::offer_option( $root_id ) ] as $name ) {
			$raw = $this->read( $name );
			if ( null !== $raw && null === $this->job( $raw ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- delete_option() can't delete only an unchanged row, so a newer job could be lost.
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $raw ) );
			}
		}
		$this->settle();
	}

	/**
	 * Starts a run and returns the pages to skip: those skipped by earlier runs,
	 * and the page being processed when a run died.
	 *
	 * @return int[] At most PASSED_CAP page IDs, newest last.
	 */
	public function passed_over(): array {
		$raw        = $this->read( self::STEPPING );
		$this->note = $raw ?? '';
		$this->run  = wp_generate_uuid4();
		$note       = $this->noted();
		$roots      = $note['passed'];
		if ( $note['root'] > 0 ) {
			$roots[] = $note['root'];
		}
		return array_slice( array_values( array_unique( $roots ) ), -self::PASSED_CAP );
	}

	/**
	 * Stores the page about to be processed and the pages being skipped, so that
	 * the next run can skip a page that ends the process. Only this run's own value
	 * is overwritten.
	 *
	 * @param int   $root_id ID of the page, or 0 for none.
	 * @param int[] $passed  IDs of the pages being skipped.
	 */
	public function mark_stepping( int $root_id, array $passed ): void {
		global $wpdb;

		$value = maybe_serialize(
			[
				'run'    => $this->run,
				'root'   => $root_id,
				'passed' => array_values( array_map( 'intval', $passed ) ),
			]
		);
		if ( $value === $this->note ) {
			return;
		}
		if ( '' !== $this->note ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- update_option() can't update only this run's own value.
			$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, self::STEPPING, $this->note ) );
			if ( 1 === $updated ) {
				$this->note = $value;
				return;
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- add_option() would overwrite another run's value.
		$inserted   = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' )", self::STEPPING, $value ) );
		$this->note = 1 === $inserted ? $value : '';
	}

	/**
	 * Deletes this run's STEPPING value, so that the next run tries the skipped
	 * pages again.
	 */
	public function end_stepping(): void {
		global $wpdb;

		if ( '' !== $this->note ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- delete_option() can't delete only this run's own value.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::STEPPING, $this->note ) );
		}
		$this->note = '';
	}

	/**
	 * Removes pages from the list of skipped ones, so that the next run tries them
	 * again.
	 *
	 * @param int[] $roots IDs of the pages.
	 */
	public function retry( array $roots ): void {
		global $wpdb;

		$raw  = $this->read( self::STEPPING );
		$note = $this->decode( $raw );
		if ( null === $raw || null === $note ) {
			return;
		}
		$was            = self::normalize( $note );
		$note['passed'] = array_values( array_diff( $was['passed'], $roots ) );
		$note['root']   = in_array( $was['root'], $roots, true ) ? 0 : $was['root'];
		if ( $note['passed'] === $was['passed'] && $note['root'] === $was['root'] ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- update_option() can't update only an unchanged row, so a newer value could be lost.
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", maybe_serialize( $note ), self::STEPPING, $raw ) );
	}

	/**
	 * Returns the stored STEPPING value: the page being processed and the skipped
	 * pages.
	 *
	 * @return array{root:int,passed:int[]}
	 */
	public function noted(): array {
		return self::normalize( $this->decode( $this->read( self::STEPPING ) ) );
	}

	/**
	 * Converts a STEPPING value to integers.
	 *
	 * @param array<string,mixed>|null $note Stored value, or null.
	 * @return array{root:int,passed:int[]}
	 */
	private static function normalize( ?array $note ): array {
		return [
			'root'   => (int) ( $note['root'] ?? 0 ),
			'passed' => array_values( array_filter( array_map( 'intval', (array) ( $note['passed'] ?? [] ) ), static fn( int $id ): bool => $id > 0 ) ),
		];
	}

	/**
	 * Locks a page. An expired lock is taken over.
	 *
	 * @param int $root_id ID of the page.
	 * @return int Token for unlock() and extend(), or 0 when another process holds the lock.
	 */
	public function lock( int $root_id ): int {
		global $wpdb;

		$name  = self::lock_option( $root_id );
		$now   = time();
		$token = $now + self::LOCK_TTL;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- add_option() can overwrite a row that another request has just added.
		$inserted                     = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' )", $name, (string) $token ) );
		$this->taken_over[ $root_id ] = false;
		if ( 1 === $inserted ) {
			return $token;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- update_option() can't update only an expired lock.
		$taken                        = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST( option_value AS UNSIGNED ) < %d", (string) $token, $name, $now ) );
		$this->taken_over[ $root_id ] = 1 === $taken;

		return 1 === $taken ? $token : 0;
	}

	/**
	 * Checks whether the last lock() of a page took over an expired lock.
	 *
	 * @param int $root_id ID of the page.
	 * @return bool
	 */
	public function took_over( int $root_id ): bool {
		return $this->taken_over[ $root_id ] ?? false;
	}

	/**
	 * Returns the time at which the first of the pages can be locked.
	 *
	 * @param int[] $roots IDs of the pages.
	 * @return int Timestamp: now when a page isn't locked, 0 when no page is given.
	 */
	public function lock_expiry( array $roots ): int {
		global $wpdb;

		$names = array_map( [ self::class, 'lock_option' ], array_values( array_unique( array_map( 'intval', $roots ) ) ) );
		if ( [] === $names ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_option() can return a stale cached value when another process changed the lock.
		$locks = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS held, MIN( CAST( option_value AS UNSIGNED ) ) AS expiry FROM {$wpdb->options} WHERE option_name IN ( " . implode( ', ', array_fill( 0, count( $names ), '%s' ) ) . ' )',
				$names
			),
			ARRAY_A
		);
		// Pages without a lock row are free.
		return (int) ( $locks['held'] ?? 0 ) < count( $names ) ? time() : (int) $locks['expiry'];
	}

	/**
	 * Unlocks a page if this process still holds the lock.
	 *
	 * @param int $root_id ID of the page.
	 * @param int $token   Token from lock() or extend().
	 */
	public function unlock( int $root_id, int $token ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- delete_option() can't delete only this process's own lock.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::lock_option( $root_id ), (string) $token ) );
	}

	/**
	 * Extends a lock by LOCK_TTL if this process still holds it.
	 *
	 * @param int $root_id ID of the page.
	 * @param int $token   Token from lock() or the last extend().
	 * @return int The new token, the current one when the query failed, or 0 when another process holds the lock.
	 */
	public function extend( int $root_id, int $token ): int {
		global $wpdb;

		// Must differ from the current token, because an UPDATE with the same value affects no rows.
		$renewed = max( time() + self::LOCK_TTL, $token + 1 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- update_option() can't update only this process's own lock.
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) $renewed, self::lock_option( $root_id ), (string) $token ) );

		if ( false === $updated ) {
			return $token;
		}
		return 1 === $updated ? $renewed : 0;
	}

	/**
	 * Checks whether Action Scheduler is loaded and has its tables on this site. It
	 * stores the option on each site where it created them.
	 *
	 * @return bool
	 */
	public static function has_action_scheduler(): bool {
		return function_exists( 'as_enqueue_async_action' ) && false !== get_option( 'schema-ActionScheduler_StoreSchema' );
	}

	/**
	 * Schedules a run in Action Scheduler if available, or in WP-Cron. An existing
	 * run is kept if it is due earlier, and replaced if it is due later.
	 *
	 * @param int $delay Seconds until the run is due.
	 * @return bool Whether a run is scheduled.
	 */
	public function schedule( int $delay = 0 ): bool {
		$due = time() + max( 0, $delay );
		if ( self::has_action_scheduler() && $this->schedule_in_as( $delay, $due ) ) {
			return true;
		}

		// Use WP-Cron without Action Scheduler, or before it is initialized.
		$next = wp_next_scheduled( self::HOOK );
		if ( false !== $next && $next <= $due ) {
			return true;
		}
		if ( false !== $next ) {
			wp_unschedule_event( $next, self::HOOK );
		}
		return true === wp_schedule_single_event( $due, self::HOOK );
	}

	/**
	 * Schedules a run in Action Scheduler unless one is due earlier.
	 *
	 * @param int $delay Seconds until the run is due.
	 * @param int $due   Timestamp at which the run is due.
	 * @return bool Whether a run is queued.
	 */
	private function schedule_in_as( int $delay, int $due ): bool {
		if ( $this->queued_in_as ) {
			return true;
		}
		$query = [
			'hook'         => self::HOOK,
			'args'         => [],
			'group'        => self::GROUP,
			'status'       => 'pending',
			'date'         => $due,
			'date_compare' => '<=',
			'per_page'     => 1,
		];
		if ( function_exists( 'as_get_scheduled_actions' ) && [] !== as_get_scheduled_actions( $query, 'ids' ) ) {
			$this->queued_in_as = 0 === $delay;
			return true;
		}
		if ( function_exists( 'as_unschedule_action' ) ) {
			as_unschedule_action( self::HOOK, [], self::GROUP );
		}
		$queued = $delay > 0 ? as_schedule_single_action( $due, self::HOOK, [], self::GROUP ) : as_enqueue_async_action( self::HOOK, [], self::GROUP );
		if ( ! $queued ) {
			return false;
		}
		$this->queued_in_as = 0 === $delay;
		return true;
	}

	/**
	 * Schedules the watchdog and a run if the watchdog's cron event is missing.
	 */
	public function keep_going(): void {
		if ( false === wp_next_scheduled( self::WATCHDOG ) ) {
			Processor::schedule_watchdog();
			$this->schedule();
		}
	}

	/**
	 * Checks whether a run is scheduled.
	 *
	 * @return bool
	 */
	public function is_scheduled(): bool {
		if ( false !== wp_next_scheduled( self::HOOK ) ) {
			return true;
		}
		return self::has_action_scheduler() && function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK, [], self::GROUP );
	}

	/**
	 * Resets the flag that a run is queued, so that schedule() checks Action
	 * Scheduler again.
	 */
	public function forget_queued(): void {
		$this->queued_in_as = false;
	}

	/**
	 * Clears the scheduled runs.
	 */
	public function unschedule(): void {
		$this->queued_in_as = false;
		wp_clear_scheduled_hook( self::HOOK );
		if ( self::has_action_scheduler() ) {
			as_unschedule_all_actions( self::HOOK, [], self::GROUP );
		}
	}

	/**
	 * Clears the watchdog when no job or offer is left.
	 */
	private function settle(): void {
		if ( ! $this->has_any() ) {
			wp_clear_scheduled_hook( self::WATCHDOG );
		}
	}

	/**
	 * Stores a job in an option row, and reports a failed query.
	 *
	 * @param string              $name Option name.
	 * @param array<string,mixed> $job  Job.
	 * @return bool Whether the job was stored.
	 */
	private function write( string $name, array $job ): bool {
		global $wpdb;

		$data = maybe_serialize( $job );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- update_option() compares with the cached value, which can be stale when another process changed the row.
		$written = $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' ) ON DUPLICATE KEY UPDATE option_value = %s", $name, $data, $data ) );
		if ( false === $written ) {
			wp_trigger_error(
				__METHOD__,
				sprintf(
					/* translators: 1: post ID, 2: the error's message. */
					__( 'The background job for post %1$d failed: %2$s', 'kiln-hierarchy-guard' ),
					(int) $job['root'],
					$wpdb->last_error
				)
			);
		}
		return false !== $written;
	}

	/**
	 * Reads an option row.
	 *
	 * @param string $name Option name.
	 * @return string|null Raw value, or null when there is no row or the read failed.
	 */
	private function read( string $name ): ?string {
		try {
			return $this->lookup( $name );
		} catch ( Read_Failed ) {
			return null;
		}
	}

	/**
	 * Works like read(), but throws when the read fails.
	 *
	 * @param string $name Option name.
	 * @return string|null Raw value, or null when there is no row.
	 * @throws Read_Failed When the query failed.
	 */
	private function lookup( string $name ): ?string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_option() can return a stale cached value when another process changed the row.
		$answered = $wpdb->query( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		$rows     = Ledger::looked_up( $answered, static fn( array $rows ): array => $rows );

		return isset( $rows[0]['option_value'] ) ? (string) $rows[0]['option_value'] : null;
	}

	/**
	 * Deletes an option row.
	 *
	 * @param string $name Option name.
	 */
	private function erase( string $name ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- delete_option() would add an entry per page to the notoptions cache.
		$wpdb->delete( $wpdb->options, [ 'option_name' => $name ], [ '%s' ] );
	}

	/**
	 * Deletes an option row if it still has the given value.
	 *
	 * @param string $name Option name.
	 * @param string $raw  Raw value.
	 * @return int|false Number of deleted rows, or false when the query failed.
	 */
	private function erase_unchanged( string $name, string $raw ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- delete_option() can't delete only an unchanged row, so a newer value could be lost.
		return $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $raw ) );
	}

	/**
	 * Unserializes a job or an offer. Returns null for anything else.
	 *
	 * @param string|null $raw Raw value.
	 * @return array<string,mixed>|null
	 */
	private function job( ?string $raw ): ?array {
		$job = $this->decode( $raw );
		return isset( $job['type'], $job['user'] ) ? $job : null;
	}

	/**
	 * Unserializes a stored value.
	 *
	 * @param string|null $raw Raw value.
	 * @return array<string,mixed>|null
	 */
	private function decode( ?string $raw ): ?array {
		if ( null === $raw ) {
			return null;
		}
		$job = maybe_unserialize( $raw );
		return is_array( $job ) ? $job : null;
	}
}
