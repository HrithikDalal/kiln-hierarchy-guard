<?php
/**
 * The newest-records list.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard;

use RuntimeException;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Redirects tab's window on the ledger: per post type, the meta IDs of
 * the newest post entries, newest first, at most Subtree::count_cap(), in
 * an option that is not autoloaded. The only reader and writer of it and of
 * its build state, the owner of its daily rebuild, and of the bracket that
 * holds its writes while a post is deleted for good. Ledger tells it of
 * each entry recorded; it hears of each entry deleted itself.
 */
final class Recent_Records {

	public const OPTION       = 'kiln_hierarchy_guard_recent_records';
	public const STATE        = 'kiln_hierarchy_guard_recent_state';
	public const REBUILD_HOOK = 'kiln_hierarchy_guard_rebuild_recent';

	/**
	 * The build state: a first build is under way, or one has completed,
	 * followed by the post types it was built for, such as done:page.
	 */
	private const STATE_BUILDING = 'building';
	private const STATE_DONE     = 'done:';

	/**
	 * Entries recorded while the ledger's writes are held, meta IDs by post
	 * type, oldest first: they join the list in its one write at the end.
	 *
	 * @var array<string,int[]>
	 */
	private static array $added = [];

	/**
	 * Entries deleted while the ledger's writes are held, meta IDs: they
	 * leave the list in its one write at the end.
	 *
	 * @var int[]
	 */
	private static array $gone = [];

	/**
	 * The post being deleted for good, from before_delete_post to
	 * delete_post, and the meta IDs of its entries, which leave the list
	 * together when the delete is done. Null when no delete is open.
	 *
	 * @var array{post:int,entries:int[]}|null
	 */
	private static ?array $deleting = null;

	/**
	 * The newest post entries of the given types, newest first: the meta IDs
	 * the list keeps per type as entries are recorded, at most
	 * Subtree::count_cap() in all. `more` says older entries exist that the
	 * list no longer holds; when deletes take a full list below the cap,
	 * the rebuild reads the older entries back in and reads `more` afresh.
	 * One option read; an entry deleted since may still be named, and a
	 * reader skips it.
	 *
	 * @param string[] $types Post type names.
	 * @return array{ids:int[],more:bool}
	 */
	public static function newest( array $types ): array {
		$all  = get_option( self::OPTION, [] );
		$all  = is_array( $all ) ? $all : [];
		$ids  = [];
		$more = false;
		foreach ( $types as $type ) {
			$list = is_array( $all[ $type ] ?? null ) ? $all[ $type ] : [];
			$ids  = array_merge( $ids, array_map( 'intval', (array) ( $list['ids'] ?? [] ) ) );
			$more = $more || ! empty( $list['more'] );
		}
		rsort( $ids );
		$cap = Subtree::count_cap();
		return [
			'ids'  => array_slice( $ids, 0, $cap ),
			'more' => $more || count( $ids ) > $cap,
		];
	}

	/**
	 * Schedules the daily rebuild once the ledger holds an entry, on
	 * activation and after an update. It is one single event that schedules
	 * the next a day later, so nothing schedules it again once the plugin is
	 * inactive. A site with no entry schedules nothing; its first entry does
	 * (add()). Until a first build completes, the list reads as being built
	 * and the rebuild runs on the next cron run. A type supported later is
	 * built by the next daily run, with no notice. Whether the rebuild is
	 * needed is Ledger::has_any_entry(), here and in the rebuild: root-list
	 * entries never reach the list, and a failed check counts as yes. Never
	 * runs in a web request.
	 */
	public static function schedule_rebuild(): void {
		$state = (string) get_option( self::STATE );
		if ( str_starts_with( $state, self::STATE_DONE ) ) {
			if ( false === wp_next_scheduled( self::REBUILD_HOOK ) && false !== Ledger::has_any_entry() ) {
				wp_schedule_single_event( time() + DAY_IN_SECONDS, self::REBUILD_HOOK );
			}
			return;
		}
		if ( false === Ledger::has_any_entry() ) {
			return;
		}
		if ( self::STATE_BUILDING !== $state ) {
			update_option( self::STATE, self::STATE_BUILDING, true );
		}
		self::rebuild_soon();
	}

	/**
	 * Brings the rebuild forward to the next cron run, the one event moved
	 * rather than another added, unless it is due within a minute already:
	 * when deletes leave a full list short, and for entries an import adds,
	 * which reach the list only through the rebuild.
	 */
	public static function rebuild_soon(): void {
		$next = wp_next_scheduled( self::REBUILD_HOOK );
		if ( false !== $next && $next <= time() + MINUTE_IN_SECONDS ) {
			return;
		}
		wp_clear_scheduled_hook( self::REBUILD_HOOK );
		wp_schedule_single_event( time(), self::REBUILD_HOOK );
	}

	/**
	 * Schedules the next daily run, from the rebuild itself and when an entry
	 * is recorded, unless one is scheduled already.
	 */
	private static function schedule_next(): void {
		if ( false === wp_next_scheduled( self::REBUILD_HOOK ) ) {
			wp_schedule_single_event( time() + DAY_IN_SECONDS, self::REBUILD_HOOK );
		}
	}

	/**
	 * The state that says the list is built, for the types it was built for.
	 *
	 * @param string[] $types Post type names.
	 * @return string
	 */
	private static function done_state( array $types ): string {
		$types = array_map( 'strval', $types );
		sort( $types );
		return self::STATE_DONE . implode( ',', $types );
	}

	/**
	 * Clears the daily rebuild on deactivation; a first build not finished
	 * is started again on the next activation.
	 */
	public static function unschedule_rebuild(): void {
		wp_clear_scheduled_hook( self::REBUILD_HOOK );
		if ( self::STATE_BUILDING === get_option( self::STATE ) ) {
			delete_option( self::STATE );
		}
	}

	/**
	 * Whether the list is still being built for the first time: no first
	 * build has completed, whatever types it covered.
	 *
	 * @return bool
	 */
	public static function building(): bool {
		return self::STATE_BUILDING === get_option( self::STATE );
	}

	/**
	 * The daily WP-Cron rebuild. It reads each supported type's newest
	 * Subtree::count_cap() entries again, in one query per type ordered by
	 * meta ID, with LIMIT cap + 1 to tell whether older entries exist. So
	 * within a day an entry a lost write dropped comes back, and one whose row
	 * was deleted without its hook goes; meanwhile a search for a full old URL
	 * finds any record. It writes through Option_Writer onto the list as stored
	 * then (rebuilt()), keeping what other requests wrote meanwhile, and
	 * running it again changes nothing. The first build marks the list built,
	 * for those types; a failed query leaves that type's list as it was and
	 * the list unmarked. It first schedules the next daily run, unless no post
	 * holds an entry: then the next entry recorded schedules it. A failed check
	 * keeps it scheduled, and so do entries of a type not supported now, so
	 * they are listed once the type is supported again.
	 */
	public static function rebuild(): void {
		self::schedule_next();

		$cap    = Subtree::count_cap();
		$types  = Post_Types::supported();
		$found  = self::read_newest( $types, $cap );
		$unread = [];
		Option_Writer::apply(
			self::OPTION,
			static function ( array $now ) use ( $types, $found, $cap, &$unread ): array {
				return self::rebuilt( $now, $types, $found, $cap, $unread );
			}
		);
		if ( [] === $unread ) {
			update_option( self::STATE, self::done_state( $types ), true );
		}
		if ( false === Ledger::has_any_entry() ) {
			wp_clear_scheduled_hook( self::REBUILD_HOOK );
		}
	}

	/**
	 * Each type's newest entries, newest first, the cap plus one, one query
	 * per type through the meta_key index. A type whose query fails is left
	 * out.
	 *
	 * @param string[] $types Post type names.
	 * @param int      $cap   Most entries per type.
	 * @return array<string,int[]> Meta IDs by post type.
	 */
	private static function read_newest( array $types, int $cap ): array {
		global $wpdb;

		$found = [];
		foreach ( $types as $type ) {
			// The meta_key range reads the ledger's rows only, then sorts them; left alone, the planner walks
			// postmeta's primary key backwards from the newest row, through every newer row of other meta.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WP_Query can't sort by meta ID, which tells the newest entries.
			$answered = $wpdb->query(
				$wpdb->prepare(
					"SELECT pm.meta_id FROM {$wpdb->postmeta} pm FORCE INDEX ( meta_key ) STRAIGHT_JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key LIKE %s AND p.post_type = %s ORDER BY pm.meta_id DESC LIMIT %d",
					$wpdb->esc_like( Ledger::KEY_PREFIX ) . '%',
					$type,
					$cap + 1
				)
			);
			$ids      = Ledger::checked( $answered, static fn( array $rows ): array => array_column( $rows, 'meta_id' ) );
			if ( null !== $ids ) {
				$found[ $type ] = array_map( 'intval', $ids );
			}
		}
		return $found;
	}

	/**
	 * The rebuilt list, from the list as stored now: each supported type's
	 * list read again (reread()). A type whose query or lookup failed keeps
	 * its list as it is, and is named in $unread; an unsupported type's
	 * list goes.
	 *
	 * @param array<string,mixed> $now    The list as stored.
	 * @param string[]            $types  Supported post types.
	 * @param array<string,int[]> $found  What read_newest() read.
	 * @param int                 $cap    Most entries per type.
	 * @param string[]            $unread Set: the types whose list was not read again.
	 * @return array<string,mixed>
	 */
	private static function rebuilt( array $now, array $types, array $found, int $cap, array &$unread ): array {
		$kept   = [];
		$unread = [];
		foreach ( $types as $type ) {
			$list = isset( $found[ $type ] ) ? self::reread( $now[ $type ] ?? null, $found[ $type ], $cap ) : null;
			if ( null !== $list ) {
				$kept[ $type ] = $list;
				continue;
			}
			$unread[] = $type;
			if ( is_array( $now[ $type ] ?? null ) ) {
				$kept[ $type ] = $now[ $type ];
			}
		}
		return $kept;
	}

	/**
	 * One type's list read again: the entries the query read that the list
	 * holds too; any other entry the query read, or the list holds past the
	 * newest the query read, kept while its row exists, in one primary-key
	 * lookup; at most the cap. Whether older entries exist is the rebuild's
	 * own reading.
	 *
	 * @param mixed $stored The type's list as stored, if any.
	 * @param int[] $read   The type's newest entries, as read_newest() read them.
	 * @param int   $cap    Most entries per type.
	 * @return array{ids:int[],more:bool}|null Null when the lookup failed.
	 */
	private static function reread( $stored, array $read, int $cap ): ?array {
		$listed = is_array( $stored ) ? array_map( 'intval', (array) ( $stored['ids'] ?? [] ) ) : [];
		$top    = [] !== $read ? max( $read ) : 0;
		$both   = array_values( array_intersect( $read, $listed ) );
		$unsure = array_merge( array_diff( $read, $listed ), array_filter( $listed, static fn( int $id ): bool => $id > $top ) );
		$exists = self::existing( $unsure );
		if ( null === $exists ) {
			return null;
		}
		return self::merge(
			[
				'ids'  => $both,
				'more' => false,
			],
			$exists,
			[],
			$cap
		);
	}

	/**
	 * The meta IDs whose rows exist: one prepared query on the primary key,
	 * none for no IDs. From the rebuild, and when a delete another plugin
	 * broke off is closed.
	 *
	 * @param int[] $ids Meta IDs, up to twice Subtree::count_cap().
	 * @return int[]|null Null when the lookup failed.
	 */
	private static function existing( array $ids ): ?array {
		global $wpdb;

		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		if ( [] === $ids ) {
			return [];
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_metadata_by_mid() reads one row at a time, and does not say when its read failed.
		$answered = $wpdb->query(
			$wpdb->prepare(
				"SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_id IN ( " . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' )',
				$ids
			)
		);
		$found    = Ledger::checked( $answered, static fn( array $rows ): array => array_column( $rows, 'meta_id' ) );
		return null !== $found ? array_map( 'intval', $found ) : null;
	}

	/**
	 * Puts entries just recorded at the front of their type's list, keeping
	 * at most Subtree::count_cap(); while the ledger's writes are held they
	 * wait and are written once at the end. Schedules the daily run.
	 *
	 * @param string $post_type Post type name.
	 * @param int[]  $meta_ids  Meta IDs, oldest first.
	 */
	public static function add( string $post_type, array $meta_ids ): void {
		self::schedule_next();
		self::$added[ $post_type ] = array_merge( self::$added[ $post_type ] ?? [], $meta_ids );
		Ledger::settle();
	}

	/**
	 * Takes entries out of the list when their rows are deleted, however
	 * that happens: hooked on deleted_post_meta. Other keys cost a prefix
	 * check. An entry going changes what lookups answer, so the cached
	 * lookups are dropped too, once per batch while the ledger's writes are
	 * held: this also covers a post whose delete was closed early by a
	 * delete started inside it. The rows of the post whose delete is open
	 * leave the list all at once, when it is done (begin_delete(),
	 * end_delete()).
	 *
	 * @param int[]  $meta_ids  Meta IDs deleted.
	 * @param int    $object_id Post ID.
	 * @param string $meta_key  Meta key.
	 */
	public static function on_deleted_meta( $meta_ids, $object_id, $meta_key ): void {
		if ( ! str_starts_with( (string) $meta_key, Ledger::KEY_PREFIX ) || ( null !== self::$deleting && (int) $object_id === self::$deleting['post'] ) ) {
			return;
		}
		self::drop( array_map( 'intval', (array) $meta_ids ) );
		Ledger::invalidate();
		Ledger::settle();
	}

	/**
	 * Starts deleting a supported post for good, first on
	 * before_delete_post, which runs before core deletes the post's meta one
	 * row at a time: reads the post's entry IDs in one query and holds the
	 * ledger's writes, so the paths other handlers move off the post
	 * meanwhile, to its parent or the root list, and its own entries
	 * leaving, reach the list in one write when end_delete() closes it.
	 * on_deleted_meta() passes over the post's rows until then. A delete
	 * still open is one another plugin broke off before delete_post: it is
	 * closed first (close_stale()). When the read fails, no delete is
	 * opened: each entry leaves the list as its row is deleted.
	 *
	 * @param int          $post_id Post ID.
	 * @param WP_Post|null $post    The post.
	 */
	public static function begin_delete( $post_id, $post = null ): void {
		global $wpdb;

		if ( ! $post instanceof WP_Post || ! Post_Types::is_supported( (string) $post->post_type ) ) {
			return;
		}
		self::close_stale();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_post_meta() does not return meta IDs; once per post deleted for good.
		$answered = $wpdb->query( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s", (int) $post_id, $wpdb->esc_like( Ledger::KEY_PREFIX ) . '%' ) );
		$ids      = Ledger::checked( $answered, static fn( array $rows ): array => array_column( $rows, 'meta_id' ) );
		if ( null === $ids ) {
			return;
		}

		self::$deleting = [
			'post'    => (int) $post_id,
			'entries' => array_map( 'intval', $ids ),
		];
	}

	/**
	 * Ends what begin_delete() began, last on delete_post, which core fires
	 * once the post's meta is gone and before the post's row is: the post's
	 * entries leave the list, which is written once.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function end_delete( $post_id ): void {
		if ( null !== self::$deleting && (int) $post_id === self::$deleting['post'] ) {
			self::close( self::$deleting['entries'] );
		}
	}

	/**
	 * Closes a delete another plugin broke off between before_delete_post
	 * and delete_post, at the next delete and at shutdown, so the writes it
	 * held go out: its entries whose rows are gone leave the list, in one
	 * primary-key lookup; the others stay, and all of them when the lookup
	 * fails, until the daily rebuild drops those that are gone.
	 */
	public static function close_stale(): void {
		if ( null !== self::$deleting ) {
			$entries = self::$deleting['entries'];
			$exists  = self::existing( $entries );
			self::close( null !== $exists ? array_values( array_diff( $entries, $exists ) ) : [] );
		}
	}

	/**
	 * Closes the open delete: its entries that are gone leave the list with
	 * what was held meanwhile, and cached lookups that may name the post are
	 * dropped when any went.
	 *
	 * @param int[] $gone Meta IDs of the post's entries that are gone.
	 */
	private static function close( array $gone ): void {
		self::$deleting = null;
		self::drop( $gone );
		if ( [] !== $gone ) {
			Ledger::invalidate();
		}
		Ledger::settle();
	}

	/**
	 * Whether a post's delete is open, holding the ledger's writes.
	 *
	 * @return bool
	 */
	public static function deleting(): bool {
		return null !== self::$deleting;
	}

	/**
	 * Notes deleted entries for the next write, and takes them out of the
	 * entries recorded meanwhile: a row deleted in the same batch never
	 * reaches the list.
	 *
	 * @param int[] $meta_ids Meta IDs of the entries deleted.
	 */
	private static function drop( array $meta_ids ): void {
		if ( [] === $meta_ids ) {
			return;
		}
		$gone = array_flip( $meta_ids );
		foreach ( self::$added as $type => $ids ) {
			self::$added[ $type ] = array_values( array_filter( $ids, static fn( int $id ): bool => ! isset( $gone[ $id ] ) ) );
			if ( [] === self::$added[ $type ] ) {
				unset( self::$added[ $type ] );
			}
		}
		self::$gone = array_merge( self::$gone, $meta_ids );
	}

	/**
	 * Writes what was noted since the last write, once: from Ledger once its
	 * writes are no longer held, and straight away when they aren't.
	 */
	public static function flush(): void {
		$added       = self::$added;
		$gone        = self::$gone;
		self::$added = [];
		self::$gone  = [];
		self::write( $added, $gone );
	}

	/**
	 * Writes the list once, through Option_Writer: entries just recorded go
	 * first on their type's list, at most Subtree::count_cap() kept, and
	 * deleted ones leave it (merge()). With only deletes, nothing is read
	 * past the cache or written unless the list names one. A full list that
	 * deletes leave short has the rebuild brought forward, quietly: the tab
	 * says nothing for it. A write that fails is reported under WP_DEBUG and
	 * brings the rebuild forward, which writes the list again from the
	 * entries; the save or delete that got here goes on.
	 *
	 * @param array<string,int[]> $added Meta IDs recorded, by post type, oldest first.
	 * @param int[]               $gone  Meta IDs deleted.
	 */
	private static function write( array $added, array $gone ): void {
		$gone = array_map( 'intval', $gone );
		if ( [] === $added && ( [] === $gone || ! self::names_any( array_flip( $gone ) ) ) ) {
			return;
		}
		$cap       = Subtree::count_cap();
		$supported = Post_Types::supported();
		$short     = false;
		try {
			Option_Writer::apply(
				self::OPTION,
				static function ( array $all ) use ( $added, $gone, $cap, $supported, &$short ): array {
					return self::merged( $all, $added, $gone, $cap, $supported, $short );
				}
			);
		} catch ( RuntimeException $e ) {
			// The list is derived from the entries: the rebuild writes it again, so the save or delete that got here goes on.
			wp_trigger_error(
				__METHOD__,
				sprintf(
					/* translators: %s: the error's message. */
					__( 'The list of the newest redirects on the Redirects tab could not be saved, so it will be rebuilt on the next cron run: %s', 'kiln-hierarchy-guard' ),
					Option_Writer::text( $e )
				)
			);
			$short = true;
		}
		if ( $short ) {
			self::rebuild_soon();
		}
	}

	/**
	 * Every type's list with the entries just recorded added and the deleted
	 * ones taken out; a list neither touches is left as stored.
	 *
	 * @param array<string,mixed> $all       The lists as stored, by post type.
	 * @param array<string,int[]> $added     Meta IDs recorded, by post type, oldest first.
	 * @param int[]               $gone      Meta IDs deleted.
	 * @param int                 $cap       Entries kept per list.
	 * @param string[]            $supported The supported post types.
	 * @param bool                $short     Set: whether deletes left a full list of a supported type short.
	 * @return array<string,mixed>
	 */
	private static function merged( array $all, array $added, array $gone, int $cap, array $supported, bool &$short ): array {
		$short = false;
		foreach ( array_keys( $all + $added ) as $type ) {
			$list = self::list_of( $all, (string) $type );
			$hit  = [] !== array_intersect( array_map( 'intval', (array) ( $list['ids'] ?? [] ) ), $gone );
			if ( $hit || isset( $added[ $type ] ) ) {
				$all[ $type ] = self::merge( $list, $added[ $type ] ?? [], $gone, $cap );
				// Older entries left out of a list deletes took below the cap: the rebuild reads them back.
				$short = $short || ( $hit && self::left_short( $all[ $type ], $cap, (string) $type, $supported ) );
			}
		}
		return $all;
	}

	/**
	 * One type's list as stored, or none.
	 *
	 * @param array<string,mixed> $all  The lists, by post type.
	 * @param string              $type Post type.
	 * @return array<string,mixed>
	 */
	private static function list_of( array $all, string $type ): array {
		return is_array( $all[ $type ] ?? null ) ? $all[ $type ] : [];
	}

	/**
	 * Whether a list of a supported type has older entries left out while it
	 * holds fewer than the cap, which only the rebuild can read back.
	 *
	 * @param array<string,mixed> $kept      The list after a delete.
	 * @param int                 $cap       Entries kept per list.
	 * @param string              $type      Its post type.
	 * @param string[]            $supported The supported post types.
	 * @return bool
	 */
	private static function left_short( array $kept, int $cap, string $type, array $supported ): bool {
		return $kept['more'] && count( $kept['ids'] ) < $cap && in_array( $type, $supported, true );
	}

	/**
	 * A type's list with entries added and deleted: the added go first, the
	 * deleted leave, newest first, at most $cap kept; `more` says older
	 * entries exist that it no longer holds. Every write of the list, the
	 * rebuild's too, is this merge.
	 *
	 * @param array<string,mixed>   $stored The list as stored: ids, more.
	 * @param array<int,int|string> $added  Meta IDs added.
	 * @param array<int,int|string> $gone   Meta IDs deleted.
	 * @param int                   $cap    Most IDs kept.
	 * @return array{ids:int[],more:bool}
	 */
	public static function merge( array $stored, array $added, array $gone, int $cap ): array {
		$gone = array_flip( array_map( 'intval', $gone ) );
		$ids  = array_unique( array_merge( array_map( 'intval', $added ), array_map( 'intval', (array) ( $stored['ids'] ?? [] ) ) ) );
		$ids  = array_values( array_filter( $ids, static fn( int $id ): bool => ! isset( $gone[ $id ] ) ) );
		// Newest first, so the cap's slice keeps the newest entries whatever order the list was in.
		rsort( $ids );
		return [
			'ids'  => array_slice( $ids, 0, $cap ),
			'more' => ! empty( $stored['more'] ) || count( $ids ) > $cap,
		];
	}

	/**
	 * Whether the list, as this request caches it, names any of these meta
	 * IDs: most deletes name none, for one cached read.
	 *
	 * @param array<int,mixed> $gone Meta IDs, as keys.
	 * @return bool
	 */
	private static function names_any( array $gone ): bool {
		$listed = get_option( self::OPTION, [] );
		foreach ( is_array( $listed ) ? $listed : [] as $list ) {
			if ( [] !== array_intersect_key( array_flip( array_map( 'intval', (array) ( $list['ids'] ?? [] ) ) ), $gone ) ) {
				return true;
			}
		}
		return false;
	}
}
