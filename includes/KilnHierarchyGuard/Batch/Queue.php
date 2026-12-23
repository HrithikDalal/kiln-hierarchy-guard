<?php
/**
 * Background job storage, locks and scheduling.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Batch;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One job slot per root page, so a trash job and a restore job for the same
 * page can never both be pending. Only the holder of the root's lock writes
 * the slot; a request that finds the lock taken leaves its job as an offer,
 * which the holder adopts after its current step.
 *
 * Slots, offers and locks are option rows read and written with direct
 * queries. They are not autoloaded, and get_option() would cache values that
 * another process changes underneath, or fill the notoptions cache with one
 * entry per page. However many roots wait, a site has one scheduled run,
 * which works through them, so a bulk trash writes the cron option once.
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
	 * Whether this request has the run queued in Action Scheduler, so a bulk
	 * trash asks Action Scheduler once rather than once per parent.
	 *
	 * @var bool
	 */
	private bool $queued_in_as = false;

	/**
	 * The stepping note as this process last wrote or took it over, '' for none.
	 *
	 * @var string
	 */
	private string $note = '';

	/**
	 * The roots whose lock this process last took over from a holder whose
	 * lock had expired, as one that died mid-step leaves it.
	 *
	 * @var array<int,bool>
	 */
	private array $taken_over = [];

	/**
	 * This run's mark in its notes, so two runs never write the same value.
	 *
	 * @var string
	 */
	private string $run = '';

	/**
	 * Option name of a root's job slot.
	 *
	 * @param int $root_id Root page.
	 * @return string
	 */
	public static function job_option( int $root_id ): string {
		return self::JOB_PREFIX . $root_id;
	}

	/**
	 * Option name of a root's offer.
	 *
	 * @param int $root_id Root page.
	 * @return string
	 */
	public static function offer_option( int $root_id ): string {
		return self::JOB_PREFIX . $root_id . self::OFFER_SUFFIX;
	}

	/**
	 * Option name of a root's lock.
	 *
	 * @param int $root_id Root page.
	 * @return string
	 */
	public static function lock_option( int $root_id ): string {
		return self::LOCK_PREFIX . $root_id;
	}

	/**
	 * Stores a job in its root's slot, replacing whatever was there. A
	 * stored job always has the watchdog, so a request that dies right after
	 * leaves it something to restart it.
	 *
	 * @param array<string,mixed> $job Job.
	 */
	public function save( array $job ): void {
		$job['touched'] = time();
		$this->write( self::job_option( (int) $job['root'] ), $job );
		Processor::schedule_watchdog();
	}

	/**
	 * The job in a root's slot.
	 *
	 * @param int $root_id Root page.
	 * @return array<string,mixed>|null
	 */
	public function load( int $root_id ): ?array {
		return $this->decode( $this->read( self::job_option( $root_id ) ) );
	}

	/**
	 * Empties a root's slot.
	 *
	 * @param int $root_id Root page.
	 */
	public function delete( int $root_id ): void {
		$this->erase( self::job_option( $root_id ) );
		$this->settle();
	}

	/**
	 * Leaves a job for whoever holds the root's lock, with the watchdog, as
	 * save() does.
	 *
	 * @param array<string,mixed> $job Job.
	 */
	public function offer( array $job ): void {
		$job['touched'] = time();
		$this->write( self::offer_option( (int) $job['root'] ), $job );
		Processor::schedule_watchdog();
	}

	/**
	 * The offer waiting for a root, left in place.
	 *
	 * @param int $root_id Root page.
	 * @return array<string,mixed>|null
	 */
	public function offered( int $root_id ): ?array {
		return $this->decode( $this->read( self::offer_option( $root_id ) ) );
	}

	/**
	 * The job a change started for a root, in the root's slot or waiting as
	 * its offer; null once it finished or a newer one replaced it. The one
	 * answer to whether a change's work on a root still runs.
	 *
	 * @param int    $root_id   Root page.
	 * @param string $change_id Change ID.
	 * @return array<string,mixed>|null
	 */
	public function job_for( int $root_id, string $change_id ): ?array {
		if ( '' === $change_id ) {
			return null;
		}
		foreach ( [ 'load', 'offered' ] as $read ) {
			$job = $this->$read( $root_id );
			if ( null !== $job && (string) ( $job['change'] ?? '' ) === $change_id ) {
				return $job;
			}
		}
		return null;
	}

	/**
	 * Takes the offer waiting for a root. If a newer offer replaces it in
	 * between, nothing is taken and the next look finds the newer one.
	 *
	 * @param int $root_id Root page.
	 * @return array<string,mixed>|null
	 */
	public function take_offer( int $root_id ): ?array {
		global $wpdb;

		$name = self::offer_option( $root_id );
		$raw  = $this->read( $name );
		if ( null === $raw ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- delete_option() can't delete only the value read, so a newer offer would be lost.
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $raw ) );

		return 1 === $deleted ? $this->decode( $raw ) : null;
	}

	/**
	 * Drops the offer waiting for a root.
	 *
	 * @param int $root_id Root page.
	 */
	public function discard_offer( int $root_id ): void {
		$this->erase( self::offer_option( $root_id ) );
		$this->settle();
	}

	/**
	 * Roots with a stored job or offer, oldest first. A root has at most two
	 * rows, so twice the limit in rows holds the limit in roots.
	 *
	 * @param int $limit Most roots to return.
	 * @return int[]
	 */
	public function roots( int $limit = 100 ): array {
		global $wpdb;

		$limit = max( 1, $limit );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The options API can't list options by prefix.
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC LIMIT %d", $wpdb->esc_like( self::JOB_PREFIX ) . '%', 2 * $limit ) );

		$roots = [];
		foreach ( $names as $name ) {
			if ( 1 === preg_match( '/^' . preg_quote( self::JOB_PREFIX, '/' ) . '(\d+)(?:' . preg_quote( self::OFFER_SUFFIX, '/' ) . ')?$/', (string) $name, $match ) ) {
				$roots[ (int) $match[1] ] = true;
			}
		}
		return array_slice( array_keys( $roots ), 0, $limit );
	}

	/**
	 * Drops a root's job or offer row that does not decode, so it keeps no
	 * run or check scheduled. A row written meanwhile has another value, and
	 * stays.
	 *
	 * @param int $root_id Root page.
	 */
	public function drop_unreadable( int $root_id ): void {
		global $wpdb;

		foreach ( [ self::job_option( $root_id ), self::offer_option( $root_id ) ] as $name ) {
			$raw = $this->read( $name );
			if ( null !== $raw && null === $this->decode( $raw ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- delete_option() can't delete only the value read, so a newer job would be lost.
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $raw ) );
			}
		}
		$this->settle();
	}

	/**
	 * Starts a run's stepping note: the roots the note says runs before
	 * passed over, and the root a run died on, which the run passes over
	 * too. The run takes over whatever note it finds, so beside a live run
	 * it also passes that run's root over, until a run ends or the watchdog
	 * retries it. The watchdog retries only the roots it reads, the oldest
	 * 100.
	 *
	 * @return int[] At most PASSED_CAP roots, the newest last.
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
	 * Writes the run's note: the root it is about to step, 0 between roots,
	 * and the roots it passes over, so that if the run dies of an error
	 * nothing can catch, the next run passes that root over too, and the run
	 * after a time stop keeps passing the others over. Runs that overlap
	 * share the one row: a run writes only over the note it wrote or took
	 * over, as unlock() releases only its own lock, so a run beside it keeps
	 * its note.
	 *
	 * @param int   $root_id Root page, or 0.
	 * @param int[] $passed  Roots the run passes over.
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
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- update_option() can't replace only this run's own note.
			$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, self::STEPPING, $this->note ) );
			if ( 1 === $updated ) {
				$this->note = $value;
				return;
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- add_option() would overwrite another run's note.
		$inserted   = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' )", self::STEPPING, $value ) );
		$this->note = 1 === $inserted ? $value : '';
	}

	/**
	 * Deletes the run's note when the run ends without a time stop, so the
	 * next run, as the watchdog starts it, tries the roots it passed over
	 * again. Only the note this run wrote is deleted.
	 */
	public function end_stepping(): void {
		global $wpdb;

		if ( '' !== $this->note ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- delete_option() can't delete only this run's own note.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::STEPPING, $this->note ) );
		}
		$this->note = '';
	}

	/**
	 * Takes roots out of the note's passed-over list, so the next run tries
	 * them: the watchdog's retry of a root left waiting. A note a run
	 * rewrites meanwhile is left as it is.
	 *
	 * @param int[] $roots Roots to try again.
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
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- update_option() can't replace only the value read, so a newer note would be lost.
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", maybe_serialize( $note ), self::STEPPING, $raw ) );
	}

	/**
	 * What the stepping note holds: the root a run is stepping, or died on,
	 * and the roots runs pass over.
	 *
	 * @return array{root:int,passed:int[]}
	 */
	public function noted(): array {
		return self::normalize( $this->decode( $this->read( self::STEPPING ) ) );
	}

	/**
	 * A stepping note as read, with its root and passed-over roots typed.
	 *
	 * @param array<string,mixed>|null $note The note, or null for none.
	 * @return array{root:int,passed:int[]}
	 */
	private static function normalize( ?array $note ): array {
		return [
			'root'   => (int) ( $note['root'] ?? 0 ),
			'passed' => array_values( array_filter( array_map( 'intval', (array) ( $note['passed'] ?? [] ) ), static fn( int $id ): bool => $id > 0 ) ),
		];
	}

	/**
	 * Takes a root's lock. The insert fails while another process holds it;
	 * a lock left by a process that died is taken over once it expires, and
	 * took_over() then says so.
	 *
	 * @param int $root_id Root page.
	 * @return int A token for unlock(), or 0 when the lock is taken.
	 */
	public function lock( int $root_id ): int {
		global $wpdb;

		$name  = self::lock_option( $root_id );
		$now   = time();
		$token = $now + self::LOCK_TTL;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- add_option() overwrites an existing row, so it can't take a lock; WP_Upgrader::create_lock() uses INSERT IGNORE too.
		$inserted                     = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' )", $name, (string) $token ) );
		$this->taken_over[ $root_id ] = false;
		if ( 1 === $inserted ) {
			return $token;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- update_option() can't take over a lock only if it has expired.
		$taken                        = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST( option_value AS UNSIGNED ) < %d", (string) $token, $name, $now ) );
		$this->taken_over[ $root_id ] = 1 === $taken;

		return 1 === $taken ? $token : 0;
	}

	/**
	 * Whether the last lock() of a root took over an expired lock: the
	 * process that held it died, or ran past LOCK_TTL, mid-step.
	 *
	 * @param int $root_id Root page.
	 * @return bool
	 */
	public function took_over( int $root_id ): bool {
		return $this->taken_over[ $root_id ] ?? false;
	}

	/**
	 * When a run can next step one of these roots: when the first of their
	 * locks expires, a lock's value being its expiry, as lock() and
	 * extend() set it; now when one of them is not locked. One query.
	 *
	 * @param int[] $roots Root pages.
	 * @return int A Unix time, or 0 when no root is given.
	 */
	public function lock_expiry( array $roots ): int {
		global $wpdb;

		$names = array_map( [ self::class, 'lock_option' ], array_values( array_unique( array_map( 'intval', $roots ) ) ) );
		if ( [] === $names ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_option() may answer from this process's cache after another process took or released a lock.
		$locks = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS held, MIN( CAST( option_value AS UNSIGNED ) ) AS expiry FROM {$wpdb->options} WHERE option_name IN ( " . implode( ', ', array_fill( 0, count( $names ), '%s' ) ) . ' )',
				$names
			),
			ARRAY_A
		);
		// A root with no lock row is free: a run can step it now.
		return (int) ( $locks['held'] ?? 0 ) < count( $names ) ? time() : (int) $locks['expiry'];
	}

	/**
	 * Releases a root's lock, unless another process has taken it over since.
	 *
	 * @param int $root_id Root page.
	 * @param int $token   Token lock() returned.
	 */
	public function unlock( int $root_id, int $token ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- delete_option() can't delete only this process's own lock.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::lock_option( $root_id ), (string) $token ) );
	}

	/**
	 * Renews a root's lock for another LOCK_TTL, if this process still holds it.
	 *
	 * @param int $root_id Root page.
	 * @param int $token   Token from lock() or the last extend().
	 * @return int The new token, or 0 when another process has taken the lock over.
	 */
	public function extend( int $root_id, int $token ): int {
		global $wpdb;

		// Always a new value, so the update changes a row only while the lock is still ours.
		$renewed = max( time() + self::LOCK_TTL, $token + 1 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- update_option() can't renew only this process's own lock.
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) $renewed, self::lock_option( $root_id ), (string) $token ) );

		return 1 === $updated ? $renewed : 0;
	}

	/**
	 * Schedules the site's run through Action Scheduler when a site has it,
	 * else WP-Cron. One run due by then counts, and a run already in
	 * progress does not: it may be the one about to finish. A run due later,
	 * as for a lock's expiry, gives way to this one, so the earliest run
	 * asked for wins. With a delay the run is due that many seconds ahead
	 * rather than now.
	 *
	 * @param int $delay Seconds until the run is due, 0 for now.
	 * @return bool Whether a run is scheduled.
	 */
	public function schedule( int $delay = 0 ): bool {
		$due = time() + max( 0, $delay );
		if ( function_exists( 'as_enqueue_async_action' ) && $this->schedule_in_as( $delay, $due ) ) {
			return true;
		}
		// Action Scheduler returns 0 before it has initialized; WP-Cron takes over.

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
	 * Schedules the site's run in Action Scheduler, unless a pending one is
	 * due by then; one due later gives way. A request asks Action Scheduler
	 * once while a run due now is queued.
	 *
	 * @param int $delay Seconds until the run is due, 0 for now.
	 * @param int $due   When it is due.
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
	 * Jobs wait: brings back the watchdog, and a run with it, when the cron
	 * option lost the watchdog. The watchdog is read from the cron array in
	 * memory, so Action Scheduler is asked only when it is missing.
	 */
	public function keep_going(): void {
		if ( false === wp_next_scheduled( self::WATCHDOG ) ) {
			Processor::schedule_watchdog();
			$this->schedule();
		}
	}

	/**
	 * Whether the site's run is scheduled.
	 *
	 * @return bool
	 */
	public function is_scheduled(): bool {
		if ( false !== wp_next_scheduled( self::HOOK ) ) {
			return true;
		}
		return function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK, [], self::GROUP );
	}

	/**
	 * Forgets that this request queued the run in Action Scheduler. A run
	 * that starts is that action, no longer pending, so the next schedule()
	 * asks Action Scheduler again, even in a process that runs action after
	 * action.
	 */
	public function forget_queued(): void {
		$this->queued_in_as = false;
	}

	/**
	 * Clears the site's scheduled run.
	 */
	public function unschedule(): void {
		$this->queued_in_as = false;
		wp_clear_scheduled_hook( self::HOOK );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, [], self::GROUP );
		}
	}

	/**
	 * Clears the watchdog once no job or offer is left: it exists only while
	 * jobs wait.
	 */
	private function settle(): void {
		if ( [] === $this->roots( 1 ) ) {
			wp_clear_scheduled_hook( self::WATCHDOG );
		}
	}

	/**
	 * Inserts or replaces an option row.
	 *
	 * @param string              $name  Option name.
	 * @param array<string,mixed> $value Value.
	 */
	private function write( string $name, array $value ): void {
		global $wpdb;

		$data = maybe_serialize( $value );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- update_option() compares with a cached value, which another process may have changed.
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' ) ON DUPLICATE KEY UPDATE option_value = %s", $name, $data, $data ) );
	}

	/**
	 * Reads an option row.
	 *
	 * @param string $name Option name.
	 * @return string|null The raw value, or null when there is no row.
	 */
	private function read( string $name ): ?string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_option() may answer from this process's cache after another process wrote the row.
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );

		return null === $raw ? null : (string) $raw;
	}

	/**
	 * Deletes an option row.
	 *
	 * @param string $name Option name.
	 */
	private function erase( string $name ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- delete_option() would add one entry per page to the notoptions cache.
		$wpdb->delete( $wpdb->options, [ 'option_name' => $name ], [ '%s' ] );
	}

	/**
	 * Unserializes a stored job.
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
