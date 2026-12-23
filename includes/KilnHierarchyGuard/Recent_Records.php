<?php
/**
 * The newest-records list.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard;

use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps a list of the newest ledger entries for the Redirects tab: meta IDs by
 * post type, newest first, up to Subtree::count_cap(). A daily cron event
 * rebuilds the list from the database.
 */
final class Recent_Records {

	public const OPTION       = 'kiln_hierarchy_guard_recent_records';
	public const STATE        = 'kiln_hierarchy_guard_recent_state';
	public const REBUILD_HOOK = 'kiln_hierarchy_guard_rebuild_recent';

	/**
	 * Values of the STATE option: the first build is running, or done for the
	 * listed post types, such as done:page.
	 */
	private const STATE_BUILDING = 'building';
	private const STATE_DONE     = 'done:';

	/**
	 * Meta IDs waiting to be added to the list, by post type, oldest first.
	 *
	 * @var array<string,int[]>
	 */
	private static array $added = [];

	/**
	 * Meta IDs waiting to be removed from the list.
	 *
	 * @var int[]
	 */
	private static array $gone = [];

	/**
	 * ID of the post being permanently deleted and the meta IDs of its entries, or
	 * null.
	 *
	 * @var array{post:int,entries:int[]}|null
	 */
	private static ?array $deleting = null;

	/**
	 * Returns the newest entries of the given post types. The list may still
	 * contain entries that were deleted, so callers must skip missing ones.
	 *
	 * @param string[] $types Post type names.
	 * @return array{ids:int[],more:bool} `more` is true when older entries exist outside the list.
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
	 * Schedules the rebuild if the ledger has entries. The first build runs on the
	 * next cron run; later ones run daily.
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
	 * Moves the rebuild to the next cron run, unless it is due within a minute.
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
	 * Schedules the next daily rebuild if none is scheduled.
	 */
	private static function schedule_next(): void {
		if ( false === wp_next_scheduled( self::REBUILD_HOOK ) ) {
			wp_schedule_single_event( time() + DAY_IN_SECONDS, self::REBUILD_HOOK );
		}
	}

	/**
	 * Returns the STATE value for a list built for the given post types.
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
	 * Unschedules the rebuild and resets an unfinished first build.
	 */
	public static function unschedule_rebuild(): void {
		wp_clear_scheduled_hook( self::REBUILD_HOOK );
		if ( self::STATE_BUILDING === get_option( self::STATE ) ) {
			delete_option( self::STATE );
		}
	}

	/**
	 * Checks whether the first build is still running.
	 *
	 * @return bool
	 */
	public static function building(): bool {
		return self::STATE_BUILDING === get_option( self::STATE );
	}

	/**
	 * Rebuilds the list from the database and schedules the next run. A post type
	 * whose query fails keeps its current list.
	 */
	public static function rebuild(): void {
		self::schedule_next();

		$cap    = Subtree::count_cap();
		$types  = Post_Types::supported();
		$found  = self::read_newest( $types, $cap );
		$unread = [];
		try {
			Option_Writer::apply(
				self::OPTION,
				static function ( array $now ) use ( $types, $found, $cap, &$unread ): array {
					return self::rebuilt( $now, $types, $found, $cap, $unread );
				}
			);
		} catch ( Write_Failed $e ) {
			self::report( __METHOD__, $e );
			self::rebuild_soon();
			return;
		}
		if ( [] === $unread ) {
			update_option( self::STATE, self::done_state( $types ), true );
		}
		if ( false === Ledger::has_any_entry() ) {
			wp_clear_scheduled_hook( self::REBUILD_HOOK );
		}
	}

	/**
	 * Reads the newest entries of each post type, up to the cap plus one. Types
	 * whose query fails are left out.
	 *
	 * @param string[] $types Post type names.
	 * @param int      $cap   Maximum number of entries per type.
	 * @return array<string,int[]> Meta IDs by post type.
	 */
	private static function read_newest( array $types, int $cap ): array {
		global $wpdb;

		$found = [];
		foreach ( $types as $type ) {
			// Without the index hint, MySQL may scan postmeta by primary key.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WP_Query can't sort by meta ID.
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
	 * Merges the entries read from the database into the stored list. Lists of
	 * unsupported post types are dropped.
	 *
	 * @param array<string,mixed> $now    The stored list.
	 * @param string[]            $types  Supported post types.
	 * @param array<string,int[]> $found  Result of read_newest().
	 * @param int                 $cap    Maximum number of entries per type.
	 * @param string[]            $unread Set to the types that could not be read.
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
	 * Rebuilds the list of one post type. Entries found only in the database, or
	 * newer than the query result, are kept if their row still exists.
	 *
	 * @param mixed $stored The stored list of the type, if any.
	 * @param int[] $read   Entries of the type from read_newest().
	 * @param int   $cap    Maximum number of entries per type.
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
	 * Returns the meta IDs that still exist.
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
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_metadata_by_mid() reads one row at a time and doesn't report a failed read.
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
	 * Adds new entries to the front of their post type's list.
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
	 * Removes entries from the list when their post meta is deleted. Entries of a
	 * post being permanently deleted are handled by end_delete().
	 *
	 * @param int[]  $meta_ids  Deleted meta IDs.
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
	 * Collects the entry IDs of a post about to be permanently deleted and holds
	 * the ledger's writes until end_delete(), so the list is written once.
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
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_post_meta() doesn't return meta IDs.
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
	 * Removes the deleted post's entries from the list and releases the ledger's
	 * writes.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function end_delete( $post_id ): void {
		if ( null !== self::$deleting && (int) $post_id === self::$deleting['post'] ) {
			self::close( self::$deleting['entries'] );
		}
	}

	/**
	 * Finishes a deletion that another plugin stopped before delete_post. Only
	 * entries whose rows are gone are removed.
	 */
	public static function close_stale(): void {
		if ( null !== self::$deleting ) {
			$entries = self::$deleting['entries'];
			$exists  = self::existing( $entries );
			self::close( null !== $exists ? array_values( array_diff( $entries, $exists ) ) : [] );
		}
	}

	/**
	 * Ends the current deletion and writes the pending changes.
	 *
	 * @param int[] $gone Meta IDs of the deleted entries.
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
	 * Checks whether a post is being permanently deleted.
	 *
	 * @return bool
	 */
	public static function deleting(): bool {
		return null !== self::$deleting;
	}

	/**
	 * Marks entries for removal from the list.
	 *
	 * @param int[] $meta_ids Deleted meta IDs.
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
	 * Writes the pending changes to the list.
	 */
	public static function flush(): void {
		$added       = self::$added;
		$gone        = self::$gone;
		self::$added = [];
		self::$gone  = [];
		self::write( $added, $gone );
	}

	/**
	 * Updates the stored list. When the write fails, or deletions leave a list
	 * short of older entries, the rebuild is moved forward.
	 *
	 * @param array<string,int[]> $added Added meta IDs by post type, oldest first.
	 * @param int[]               $gone  Deleted meta IDs.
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
		} catch ( Write_Failed $e ) {
			// The list can be rebuilt from the entries, so the error doesn't stop the save or deletion.
			self::report( __METHOD__, $e );
			$short = true;
		}
		if ( $short ) {
			self::rebuild_soon();
		}
	}

	/**
	 * Reports under WP_DEBUG that the list could not be saved.
	 *
	 * @param string       $method Method that made the write.
	 * @param Write_Failed $error  The error.
	 */
	private static function report( string $method, Write_Failed $error ): void {
		wp_trigger_error(
			$method,
			sprintf(
				/* translators: %s: the error's message. */
				__( 'The list of the newest redirects on the Redirects tab could not be saved, so it will be rebuilt on the next cron run: %s', 'kiln-hierarchy-guard' ),
				Option_Writer::text( $error )
			)
		);
	}

	/**
	 * Applies added and deleted entries to the stored lists.
	 *
	 * @param array<string,mixed> $all       Stored lists by post type.
	 * @param array<string,int[]> $added     Added meta IDs by post type, oldest first.
	 * @param int[]               $gone      Deleted meta IDs.
	 * @param int                 $cap       Maximum number of entries per list.
	 * @param string[]            $supported The supported post types.
	 * @param bool                $short     Set to true when a list needs a rebuild to read older entries.
	 * @return array<string,mixed>
	 */
	private static function merged( array $all, array $added, array $gone, int $cap, array $supported, bool &$short ): array {
		$short = false;
		foreach ( array_keys( $all + $added ) as $type ) {
			$list = self::list_of( $all, (string) $type );
			$hit  = [] !== array_intersect( array_map( 'intval', (array) ( $list['ids'] ?? [] ) ), $gone );
			if ( $hit || isset( $added[ $type ] ) ) {
				$all[ $type ] = self::merge( $list, $added[ $type ] ?? [], $gone, $cap );
				// Deleted entries may leave room for older ones.
				$short = $short || ( $hit && self::left_short( $all[ $type ], $cap, (string) $type, $supported ) );
			}
		}
		return $all;
	}

	/**
	 * Returns the stored list of one post type.
	 *
	 * @param array<string,mixed> $all  Stored lists by post type.
	 * @param string              $type Post type.
	 * @return array<string,mixed>
	 */
	private static function list_of( array $all, string $type ): array {
		return is_array( $all[ $type ] ?? null ) ? $all[ $type ] : [];
	}

	/**
	 * Checks whether a list has fewer entries than the cap although older ones
	 * exist.
	 *
	 * @param array<string,mixed> $kept      The list after the deletion.
	 * @param int                 $cap       Maximum number of entries per list.
	 * @param string              $type      Post type of the list.
	 * @param string[]            $supported The supported post types.
	 * @return bool
	 */
	private static function left_short( array $kept, int $cap, string $type, array $supported ): bool {
		return $kept['more'] && count( $kept['ids'] ) < $cap && in_array( $type, $supported, true );
	}

	/**
	 * Merges added and deleted entries into one list, newest first.
	 *
	 * @param array<string,mixed>   $stored The stored list.
	 * @param array<int,int|string> $added  Added meta IDs.
	 * @param array<int,int|string> $gone   Deleted meta IDs.
	 * @param int                   $cap    Maximum number of entries to keep.
	 * @return array{ids:int[],more:bool} `more` is true when older entries exist outside the list.
	 */
	public static function merge( array $stored, array $added, array $gone, int $cap ): array {
		$gone = array_flip( array_map( 'intval', $gone ) );
		$ids  = array_unique( array_merge( array_map( 'intval', $added ), array_map( 'intval', (array) ( $stored['ids'] ?? [] ) ) ) );
		$ids  = array_values( array_filter( $ids, static fn( int $id ): bool => ! isset( $gone[ $id ] ) ) );
		// Sort before slicing so the newest entries are kept.
		rsort( $ids );
		return [
			'ids'  => array_slice( $ids, 0, $cap ),
			'more' => ! empty( $stored['more'] ) || count( $ids ) > $cap,
		];
	}

	/**
	 * Checks whether the cached list contains any of the given meta IDs.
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
