<?php
/**
 * Summary of the last trash, restore or URL-changing save, per user.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Trash;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Feeds the outcome notice and Undo. One change per request: a bulk trash of
 * three parents is one change with three roots, and a later change replaces
 * it. A save that changed a page's URL is a change too, rooted at the page.
 * Titles, URLs and old/new pairs are never stored; they are computed when
 * shown.
 *
 * A request keeps its change in memory, where latest() reads it, and writes
 * it once at shutdown (at once if shutdown has begun), then again only when
 * a notice marks it shown, with the job records folded in. A root whose
 * subpages a background job works on gets its own record (counts, kept IDs,
 * whether it still runs), written only by a process that holds the root's
 * lock. latest() lays each record over its root, so a run never writes the
 * change, and no write of the change takes back what a run stored. On
 * multisite each site keeps its own changes and job records, even for one
 * request that saves on two sites.
 */
final class Change_Log {

	public const TTL      = 30 * MINUTE_IN_SECONDS;
	public const MAX_KEPT = 20;

	public const COUNT_KEYS = [ 'moved', 'trashed', 'restored', 'kept', 'denied', 'left', 'renamed' ];

	/**
	 * The counts that count some subpages a second time: denied ones are
	 * among the kept, renamed ones among the moved. Every other count takes
	 * each subpage a job handled once.
	 */
	public const RECOUNT_KEYS = [ 'denied', 'renamed' ];

	/**
	 * What a change did. Each place that reads one matches every action,
	 * with no default, so a new one fails until each place handles it. A
	 * stored change of an action not on ACTIONS is read as no change.
	 */
	public const ACTION_TRASH   = 'trash';
	public const ACTION_RESTORE = 'restore';
	public const ACTION_SAVE    = 'save';

	public const ACTIONS = [
		self::ACTION_TRASH,
		self::ACTION_RESTORE,
		self::ACTION_SAVE,
	];

	/**
	 * Where a save was made: the classic editor's form, the Pages list's
	 * Quick Edit or Bulk Edit, the block editor, or anywhere else.
	 */
	public const ORIGIN_CLASSIC = 'classic';
	public const ORIGIN_LIST    = 'list';
	public const ORIGIN_EDITOR  = 'editor';
	public const ORIGIN_OTHER   = 'other';

	/**
	 * The fields of a root's entry a job's record holds.
	 */
	private const JOB_FIELDS = [
		'counts'   => true,
		'kept_ids' => true,
		'job'      => true,
		'failed'   => true,
	];

	/**
	 * A root's entry with nothing set: every key and its type.
	 */
	private const ENTRY = [
		'root'     => 0,
		'to'       => 0,
		'policy'   => '',
		'fallback' => false,
		'path'     => '',
		'counts'   => [],
		'kept_ids' => [],
		'urls'     => [],
		'job'      => false,
		'failed'   => false,
	];

	/**
	 * The change each user started in this request, by site ID and user ID.
	 *
	 * @var array<int,array<int,string>>
	 */
	private static array $current = [];

	/**
	 * Changes of this request not written yet, by site ID and user ID.
	 *
	 * @var array<int,array<int,array<string,mixed>>>
	 */
	private static array $pending = [];

	/**
	 * Transient key for a user's change.
	 *
	 * @param int $user_id User ID.
	 * @return string
	 */
	public static function key( int $user_id ): string {
		return 'kiln_hierarchy_guard_change_' . $user_id;
	}

	/**
	 * Transient key for the record a background job keeps of its root.
	 *
	 * @param int $user_id User whose change the job is part of.
	 * @param int $root_id Root page.
	 * @return string
	 */
	public static function job_key( int $user_id, int $root_id ): string {
		return self::key( $user_id ) . '_' . $root_id;
	}

	/**
	 * Every count at zero.
	 *
	 * @return array<string,int>
	 */
	public static function empty_counts(): array {
		return array_fill_keys( self::COUNT_KEYS, 0 );
	}

	/**
	 * Writes the changes this request recorded, each on its own site. Runs
	 * first at shutdown.
	 */
	public static function flush(): void {
		foreach ( self::$pending as $site_id => $changes ) {
			foreach ( array_keys( $changes ) as $user_id ) {
				self::write( (int) $site_id, (int) $user_id );
			}
		}
	}

	/**
	 * Adds or replaces one root's entry in the user's change for this request.
	 *
	 * @param int                 $user_id   User whose change it is. Nothing is stored for 0.
	 * @param string              $action    What happened: one of the ACTION_ constants.
	 * @param string              $post_type Post type of the root.
	 * @param array<string,mixed> $entry     Keys: root, to, policy, fallback, path, counts, kept_ids, urls, job, failed.
	 * @param string              $origin    Where a save was made: one of the ORIGIN_ constants. Kept from the change's first root.
	 * @param bool                $shown     Whether the screen it was made on already shows it. Kept from the change's first root.
	 * @return string The change ID, or an empty string when nothing was stored.
	 */
	public function record( int $user_id, string $action, string $post_type, array $entry, string $origin = self::ORIGIN_OTHER, bool $shown = false ): string {
		if ( $user_id <= 0 ) {
			return '';
		}

		$site   = get_current_blog_id();
		$change = null;
		if ( isset( self::$current[ $site ][ $user_id ] ) ) {
			$existing = self::$pending[ $site ][ $user_id ] ?? $this->latest( $user_id );
			if ( null !== $existing && self::$current[ $site ][ $user_id ] === $existing['id'] && $action === $existing['action'] ) {
				$change = $existing;
			}
		}
		if ( null === $change ) {
			$change                             = [
				'id'        => wp_generate_uuid4(),
				'action'    => $action,
				'post_type' => $post_type,
				'roots'     => [],
				'counts'    => self::empty_counts(),
				'time'      => time(),
				'updated'   => time(),
				'origin'    => $origin,
				'shown'     => $shown,
			];
			self::$current[ $site ][ $user_id ] = $change['id'];
		}

		$root                     = (int) ( $entry['root'] ?? 0 );
		$change['roots'][ $root ] = self::entry( $entry );
		$change['updated']        = time();

		self::save( $user_id, $change );

		return $change['id'];
	}

	/**
	 * Writes a background job's record of its root: what the job has done so
	 * far, for the change it was started with. It never reads or writes the
	 * change itself; latest() lays the record over the change's entry for
	 * that root.
	 *
	 * Only the job's own run writes it, while it holds the root's lock, or the
	 * run or request that replaces the job, under the same lock. So no other
	 * process writes the record in between, and it is written whole. The lock
	 * and the job are the site's own, so the record is written on the job's
	 * site. It is kept for thirty-five minutes from its last write, five more
	 * than the change's TTL.
	 *
	 * A step that failed is recorded too, so the notice says the work
	 * stopped; the job's next step that goes through clears it.
	 *
	 * @param array<string,mixed> $job     The job: its user, change, root, counts so far and kept IDs.
	 * @param bool                $running Whether the job still has work left.
	 * @param bool                $failed  Whether its step failed.
	 */
	public function update( array $job, bool $running, bool $failed = false ): void {
		$user_id   = (int) ( $job['user'] ?? 0 );
		$change_id = (string) ( $job['change'] ?? '' );
		if ( $user_id <= 0 || '' === $change_id ) {
			return;
		}
		$entry = self::entry(
			[
				'counts'   => $job['counts'] ?? [],
				'kept_ids' => $job['kept_ids'] ?? [],
				'job'      => $running,
				'failed'   => $failed,
			]
		);

		set_transient(
			self::job_key( $user_id, (int) ( $job['root'] ?? 0 ) ),
			array_merge(
				[ 'change' => $change_id ],
				array_intersect_key( $entry, self::JOB_FIELDS ),
				[ 'updated' => time() ]
			),
			self::TTL + 5 * MINUTE_IN_SECONDS
		);
	}

	/**
	 * Runs a job's step, and when it throws, records on the job's record
	 * that the step failed, so the notice says the work stopped, then lets
	 * the failure go on. The one place a thrown step is recorded, for an
	 * inline step and a background run alike; a run that takes over a dead
	 * run's lock records that run's job too (Processor::note_dead_run()).
	 * Its caller holds the root's lock, as update() requires.
	 *
	 * @param array<string,mixed>                                $job  Job, with its change.
	 * @param callable(array<string,mixed>):array<string,mixed> $step Runs one step of the job.
	 * @return array<string,mixed> The stepped job.
	 * @throws \Throwable What the step threw.
	 */
	public function run_step( array $job, callable $step ): array {
		try {
			return $step( $job );
		} catch ( \Throwable $e ) {
			$this->failed( $job );
			throw $e;
		}
	}

	/**
	 * Records on a job's record that its step failed, while it still waits:
	 * the notice then says the work stopped, until a step goes through. Its
	 * caller holds the root's lock, as update() requires.
	 *
	 * @param array<string,mixed> $job Job, with its change.
	 */
	public function failed( array $job ): void {
		$this->update( $job, true, true );
	}

	/**
	 * The latest change for a user: the one this request has waiting, or the
	 * stored one, with each of its jobs' records laid over its root. A
	 * stored change of an action the code doesn't know, as a renamed action
	 * would leave for up to its TTL, is none.
	 *
	 * @param int $user_id User ID.
	 * @return array<string,mixed>|null
	 */
	public function latest( int $user_id ): ?array {
		$site   = get_current_blog_id();
		$change = self::$pending[ $site ][ $user_id ] ?? get_transient( self::key( $user_id ) );
		if ( ! is_array( $change ) || ! isset( $change['id'] ) || ! in_array( $change['action'] ?? null, self::ACTIONS, true ) ) {
			return null;
		}
		self::lay_jobs_over( $user_id, $change );
		return self::summed( $change );
	}

	/**
	 * Marks a change as shown, so a later page load does not repeat it.
	 *
	 * @param int    $user_id   User ID.
	 * @param string $change_id Change ID.
	 */
	public function mark_shown( int $user_id, string $change_id ): void {
		$change = $this->latest( $user_id );
		if ( null === $change || $change_id !== $change['id'] ) {
			return;
		}
		$change['shown'] = true;
		self::save( $user_id, $change );
	}

	/**
	 * Marks the user's last trash or restore as shown when a later one, which
	 * changed no subpages and so records nothing, is what core's message on
	 * the list is about. A change this request recorded is left: core's
	 * message is about both.
	 *
	 * @param int    $user_id User ID.
	 * @param string $action  What the later request did: ACTION_TRASH or ACTION_RESTORE.
	 */
	public function retire( int $user_id, string $action ): void {
		$change = $user_id > 0 ? $this->latest( $user_id ) : null;
		if ( null === $change || $action !== $change['action'] || ( self::$current[ get_current_blog_id() ][ $user_id ] ?? '' ) === $change['id'] ) {
			return;
		}
		$this->mark_shown( $user_id, (string) $change['id'] );
	}

	/**
	 * Saves a change: the one this request recorded waits in memory until the
	 * request ends, and one from an earlier request, which a notice marks
	 * shown, is written now. Once shutdown has begun nothing would write it
	 * later, so it is written now too.
	 *
	 * set_transient() returns false both when the save fails and when nothing
	 * changed, so its result says nothing reliable here. Nothing depends on it:
	 * a change that was not saved is simply not shown.
	 *
	 * @param int                 $user_id User ID.
	 * @param array<string,mixed> $change  Change.
	 */
	private static function save( int $user_id, array $change ): void {
		$site = get_current_blog_id();
		if ( ( self::$current[ $site ][ $user_id ] ?? '' ) !== $change['id'] ) {
			unset( self::$pending[ $site ][ $user_id ] );
			set_transient( self::key( $user_id ), self::summed( $change ), self::TTL );
			return;
		}
		self::$pending[ $site ][ $user_id ] = $change;
		if ( did_action( 'shutdown' ) ) {
			self::write( $site, $user_id );
		} elseif ( false === has_action( 'shutdown', [ self::class, 'flush' ] ) ) {
			add_action( 'shutdown', [ self::class, 'flush' ], 0 );
		}
	}

	/**
	 * Writes the change this request has waiting for a user on a site, with
	 * that site current.
	 *
	 * @param int $site_id Site ID.
	 * @param int $user_id User ID.
	 */
	private static function write( int $site_id, int $user_id ): void {
		if ( ! isset( self::$pending[ $site_id ][ $user_id ] ) ) {
			return;
		}
		$change = self::$pending[ $site_id ][ $user_id ];
		unset( self::$pending[ $site_id ][ $user_id ] );

		$switched = is_multisite() && get_current_blog_id() !== $site_id;
		if ( $switched ) {
			switch_to_blog( $site_id );
		}
		try {
			set_transient( self::key( $user_id ), self::summed( $change ), self::TTL );
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * Lays each of the change's jobs' records over its root. Only a root
	 * whose entry says a job was queued has a record to read, and a record
	 * counts only for the change it was written for. A record always wins over
	 * the change's own copy of its root, so a change written with what an
	 * earlier read laid over it is harmless. The change is changed in place,
	 * so a read holds one copy of its roots, not two.
	 *
	 * @param int                 $user_id User ID.
	 * @param array<string,mixed> $change  Change.
	 */
	private static function lay_jobs_over( int $user_id, array &$change ): void {
		$roots = [];
		foreach ( (array) $change['roots'] as $root_id => $root ) {
			if ( ! empty( $root['job'] ) ) {
				$roots[] = (int) $root_id;
			}
		}
		if ( [] === $roots ) {
			return;
		}

		foreach ( self::records( $user_id, $roots ) as $root_id => $record ) {
			if ( ! is_array( $record ) || ( $record['change'] ?? '' ) !== $change['id'] ) {
				continue;
			}
			$change['roots'][ $root_id ] = self::entry( array_merge( $change['roots'][ $root_id ], array_intersect_key( $record, self::JOB_FIELDS ) ) );
			$change['updated']           = max( (int) ( $change['updated'] ?? 0 ), (int) ( $record['updated'] ?? 0 ) );
		}
	}

	/**
	 * The job records of a user's roots, in one read: from an external object
	 * cache when the site has one, else in one query for all their option rows.
	 *
	 * @param int   $user_id User ID.
	 * @param int[] $roots   Root pages.
	 * @return \Generator<int,mixed> What each root's transient holds, false when it has none, by root.
	 */
	private static function records( int $user_id, array $roots ): \Generator {
		$keys = [];
		foreach ( $roots as $root_id ) {
			$keys[ $root_id ] = self::job_key( $user_id, $root_id );
		}

		if ( wp_using_ext_object_cache() ) {
			$found = wp_cache_get_multiple( array_values( $keys ), 'transient' );
			foreach ( $keys as $root_id => $key ) {
				yield $root_id => $found[ $key ] ?? false;
			}
			return;
		}

		$names = [];
		foreach ( $keys as $key ) {
			$names[] = '_transient_' . $key;
			$names[] = '_transient_timeout_' . $key;
		}
		// get_transient() then finds each row, or its absence, in the cache.
		wp_prime_option_caches( $names );
		foreach ( $keys as $root_id => $key ) {
			// One at a time, so a read holds one record, not all of them.
			yield $root_id => get_transient( $key );
		}
	}

	/**
	 * The change with its roots' counts summed.
	 *
	 * @param array<string,mixed> $change Change.
	 * @return array<string,mixed>
	 */
	private static function summed( array $change ): array {
		$counts = self::empty_counts();
		foreach ( $change['roots'] as $root ) {
			foreach ( self::COUNT_KEYS as $key ) {
				$counts[ $key ] += (int) ( $root['counts'][ $key ] ?? 0 );
			}
		}
		$change['counts'] = $counts;

		return $change;
	}

	/**
	 * One root's entry with every key present and typed.
	 *
	 * @param array<string,mixed> $entry Raw entry.
	 * @return array<string,mixed>
	 */
	private static function entry( array $entry ): array {
		$entry = array_merge( self::ENTRY, $entry );
		$urls  = array_merge(
			[
				'count'  => 0,
				'capped' => false,
			],
			(array) $entry['urls']
		);

		return [
			'root'     => (int) $entry['root'],
			'to'       => (int) $entry['to'],
			'policy'   => (string) $entry['policy'],
			'fallback' => (bool) $entry['fallback'],
			'path'     => (string) $entry['path'],
			'counts'   => array_map( 'intval', array_merge( self::empty_counts(), array_intersect_key( (array) $entry['counts'], self::empty_counts() ) ) ),
			'kept_ids' => array_slice( array_map( 'intval', (array) $entry['kept_ids'] ), 0, self::MAX_KEPT ),
			'urls'     => [
				'count'  => (int) $urls['count'],
				'capped' => (bool) $urls['capped'],
			],
			'job'      => (bool) $entry['job'],
			'failed'   => (bool) $entry['failed'],
		];
	}
}
