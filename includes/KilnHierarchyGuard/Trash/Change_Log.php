<?php
/**
 * Stores each user's last trash, restore or URL change.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Trash;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Provides the data for the admin notices. All changes of one request are
 * combined and written once at shutdown; background jobs write their progress
 * to a separate transient per root page, which latest() merges into the change.
 */
final class Change_Log {

	public const TTL      = 30 * MINUTE_IN_SECONDS;
	public const MAX_KEPT = 20;

	public const COUNT_KEYS = [ 'moved', 'trashed', 'restored', 'kept', 'denied', 'left', 'renamed' ];

	/**
	 * Counts that are also included in another count: denied in kept, renamed in
	 * moved.
	 */
	public const RECOUNT_KEYS = [ 'denied', 'renamed' ];

	/**
	 * Types of changes. A stored change with any other type is ignored.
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
	 * Where a save was made: the classic editor, Quick Edit or Bulk Edit, the block
	 * editor, or elsewhere.
	 */
	public const ORIGIN_CLASSIC = 'classic';
	public const ORIGIN_LIST    = 'list';
	public const ORIGIN_EDITOR  = 'editor';
	public const ORIGIN_OTHER   = 'other';

	/**
	 * Fields of a root page's entry that a background job updates.
	 */
	private const JOB_FIELDS = [
		'counts'   => true,
		'kept_ids' => true,
		'job'      => true,
		'failed'   => true,
	];

	/**
	 * Default values of a root page's entry.
	 */
	private const ENTRY = [
		'root'          => 0,
		'to'            => 0,
		'policy'        => '',
		'fallback'      => false,
		'path'          => '',
		'counts'        => [],
		'kept_ids'      => [],
		'urls'          => [],
		'new_urls'      => false,
		'subpages_only' => false,
		'job'           => false,
		'failed'        => false,
	];

	/**
	 * IDs of the changes started in this request, keyed by site ID and user ID.
	 *
	 * @var array<int,array<int,string>>
	 */
	private static array $current = [];

	/**
	 * Changes not written yet, keyed by site ID and user ID.
	 *
	 * @var array<int,array<int,array<string,mixed>>>
	 */
	private static array $pending = [];

	/**
	 * Returns the transient name of a user's change.
	 *
	 * @param int $user_id User ID.
	 * @return string
	 */
	public static function key( int $user_id ): string {
		return 'kiln_hierarchy_guard_change_' . $user_id;
	}

	/**
	 * Returns the transient name of a background job's progress.
	 *
	 * @param int $user_id ID of the user who made the change.
	 * @param int $root_id Root page ID.
	 * @return string
	 */
	public static function job_key( int $user_id, int $root_id ): string {
		return self::key( $user_id ) . '_' . $root_id;
	}

	/**
	 * Returns all counts set to 0.
	 *
	 * @return array<string,int>
	 */
	public static function empty_counts(): array {
		return array_fill_keys( self::COUNT_KEYS, 0 );
	}

	/**
	 * Writes the changes recorded in this request. Runs at shutdown.
	 */
	public static function flush(): void {
		foreach ( self::$pending as $site_id => $changes ) {
			foreach ( array_keys( $changes ) as $user_id ) {
				self::write( (int) $site_id, (int) $user_id );
			}
		}
	}

	/**
	 * Adds or replaces a root page's entry in the user's change for this request.
	 *
	 * @param int                 $user_id   User ID. Nothing is stored for 0.
	 * @param string              $action    One of the ACTION_ constants.
	 * @param string              $post_type Post type of the root page.
	 * @param array<string,mixed> $entry     Keys: root, to, policy, fallback, path, counts, kept_ids, urls, new_urls, subpages_only, job, failed.
	 * @param string              $origin    One of the ORIGIN_ constants. Used only when the change is created.
	 * @param bool                $shown     Whether the user has already seen the result. Used only when the change is created.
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
	 * Replaces fields of a root page's entry in a change that this request hasn't
	 * written yet.
	 *
	 * @param int                 $user_id   User ID.
	 * @param string              $change_id Change ID.
	 * @param int                 $root_id   Root page ID.
	 * @param array<string,mixed> $fields    Fields of the entry, as in record().
	 */
	public function amend( int $user_id, string $change_id, int $root_id, array $fields ): void {
		$site   = get_current_blog_id();
		$change = self::$pending[ $site ][ $user_id ] ?? [];
		if ( ( $change['id'] ?? '' ) === $change_id && isset( $change['roots'][ $root_id ] ) ) {
			self::$pending[ $site ][ $user_id ]['roots'][ $root_id ] = self::entry( array_merge( $change['roots'][ $root_id ], $fields ) );
		}
	}

	/**
	 * Stores a background job's progress. The caller must hold the root page's
	 * lock.
	 *
	 * @param array<string,mixed> $job     The job.
	 * @param bool                $running Whether the job has work left.
	 * @param bool                $failed  Whether the last step failed.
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
	 * Runs one step of a job, and records the failure if it throws. The caller must
	 * hold the root page's lock.
	 *
	 * @param array<string,mixed>                                $job  The job.
	 * @param callable(array<string,mixed>):array<string,mixed> $step Callback that runs the step.
	 * @return array<string,mixed> The updated job.
	 * @throws \Throwable When the step fails.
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
	 * Records that a job's step failed. The next successful step clears it.
	 *
	 * @param array<string,mixed> $job The job.
	 */
	public function failed( array $job ): void {
		$this->update( $job, true, true );
	}

	/**
	 * Returns the user's latest change, including the progress of its background
	 * jobs.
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
	 * Returns the ID of the change that this request recorded for a user.
	 *
	 * @param int    $user_id User ID.
	 * @param string $action  One of the ACTION_ constants.
	 * @return string An empty string when this request recorded no change with that action.
	 */
	public function recorded( int $user_id, string $action ): string {
		$id     = self::$current[ get_current_blog_id() ][ $user_id ] ?? '';
		$change = '' === $id ? null : $this->latest( $user_id );
		return null !== $change && $id === $change['id'] && $action === $change['action'] ? $id : '';
	}

	/**
	 * Marks a change as shown, so that its notice isn't displayed twice.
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
	 * Marks the user's last change as shown when a later trash or restore affected
	 * no subpages, so that core's message isn't combined with the older change.
	 *
	 * @param int    $user_id User ID.
	 * @param string $action  Action of the later request: ACTION_TRASH or ACTION_RESTORE.
	 */
	public function retire( int $user_id, string $action ): void {
		$change = $user_id > 0 ? $this->latest( $user_id ) : null;
		if ( null === $change || $action !== $change['action'] || ( self::$current[ get_current_blog_id() ][ $user_id ] ?? '' ) === $change['id'] ) {
			return;
		}
		$this->mark_shown( $user_id, (string) $change['id'] );
	}

	/**
	 * Saves a change. Changes recorded in this request are written at shutdown, and
	 * older ones immediately.
	 *
	 * @param int                 $user_id User ID.
	 * @param array<string,mixed> $change  The change.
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
	 * Writes a pending change on the site it belongs to.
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
	 * Merges the progress of background jobs into a change.
	 *
	 * @param int                 $user_id User ID.
	 * @param array<string,mixed> $change  The change, by reference.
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
	 * Yields the stored progress of each root page's job, loaded with one query or
	 * cache request.
	 *
	 * @param int   $user_id User ID.
	 * @param int[] $roots   Root page IDs.
	 * @return \Generator<int,mixed> Stored progress keyed by root page ID, or false when there is none.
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
		// Lets get_transient() read the options from the cache.
		wp_prime_option_caches( $names );
		foreach ( $keys as $root_id => $key ) {
			yield $root_id => get_transient( $key );
		}
	}

	/**
	 * Returns the change with the counts of all root pages added up.
	 *
	 * @param array<string,mixed> $change The change.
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
	 * Returns a root page's entry with all keys set and cast to their types.
	 *
	 * @param array<string,mixed> $entry Partial entry.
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
			'root'          => (int) $entry['root'],
			'to'            => (int) $entry['to'],
			'policy'        => (string) $entry['policy'],
			'fallback'      => (bool) $entry['fallback'],
			'path'          => (string) $entry['path'],
			'counts'        => array_map( 'intval', array_merge( self::empty_counts(), array_intersect_key( (array) $entry['counts'], self::empty_counts() ) ) ),
			'kept_ids'      => array_slice( array_map( 'intval', (array) $entry['kept_ids'] ), 0, self::MAX_KEPT ),
			'urls'          => [
				'count'  => (int) $urls['count'],
				'capped' => (bool) $urls['capped'],
			],
			'new_urls'      => (bool) $entry['new_urls'],
			'subpages_only' => (bool) $entry['subpages_only'],
			'job'           => (bool) $entry['job'],
			'failed'        => (bool) $entry['failed'],
		];
	}
}
