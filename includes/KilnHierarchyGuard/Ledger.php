<?php
/**
 * The old-path ledger.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard;

use KilnHierarchyGuard\Redirects\Overrides;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores the paths a post (or its moved children) used to live at, and
 * looks them up.
 *
 * One repeatable-by-key post meta row per old path, with the post type and
 * path hashed into the key so a lookup is a single index seek. Paths whose
 * children became top level are kept in the root list instead (Root_List).
 * Each write purges the old URL from VIP's edge (Edge_Purge), tells the
 * newest-records list of an entry recorded (Recent_Records), and
 * invalidates the cached lookups, once per batch while its writes are held.
 * Every path it takes is already normalized (Paths::normalize()), where it
 * entered: a post's own path, the requested path, a URL typed or searched
 * on the Redirects tab. Rows an import adds are trusted as the plugin wrote
 * them: paths_for() returns them as stored, and the Redirects tab
 * normalizes what it reads.
 */
final class Ledger {

	public const KEY_PREFIX    = Meta_Guard::PREFIX . 'path_';
	public const TARGET_PREFIX = Meta_Guard::PREFIX . 'target_';
	public const CACHE_GROUP   = 'kiln_hierarchy_guard';

	/**
	 * Prefixes of a path find_prefixes() reads in one query and keeps in one
	 * cache entry.
	 */
	public const PREFIXES_PER_READ = 50;

	private const CACHE_TTL = 12 * HOUR_IN_SECONDS;

	/**
	 * Nesting depth of deferred() calls, each closed by its own finally.
	 *
	 * @var int
	 */
	private static int $defer_depth = 0;

	/**
	 * Whether a write happened while the ledger's writes were held, so the
	 * cached lookups are invalidated once they no longer are.
	 *
	 * @var bool
	 */
	private static bool $bump_pending = false;

	/**
	 * The hash of a (post type, path) pair that its entry's key, its
	 * override's key and its record ID carry.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return string 32 hex digits.
	 */
	public static function hash( string $post_type, string $path ): string {
		return md5( $post_type . ':' . $path );
	}

	/**
	 * Meta key for a (post type, path) pair.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return string
	 */
	public static function key( string $post_type, string $path ): string {
		return self::key_for_hash( self::hash( $post_type, $path ) );
	}

	/**
	 * Meta key of the entry whose pair has this hash.
	 *
	 * @param string $hash What hash() returns.
	 * @return string
	 */
	public static function key_for_hash( string $hash ): string {
		return self::KEY_PREFIX . $hash;
	}

	/**
	 * Meta key of the override beside a record: the same hash as its entry.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return string
	 */
	public static function target_key( string $post_type, string $path ): string {
		return self::TARGET_PREFIX . self::hash( $post_type, $path );
	}

	/**
	 * Records that $old_path used to lead to $post_id (or to children now under it).
	 *
	 * @param int    $post_id  Post that the path now maps to.
	 * @param string $old_path Normalized old path.
	 * @return bool True when a new entry was written; false when the path was held already, refused, or not written.
	 */
	public function record( int $post_id, string $old_path ): bool {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return false;
		}

		if ( '' === $old_path || Paths::uri( $post ) === $old_path ) {
			return false;
		}

		/**
		 * Filters whether an old path is recorded for a post.
		 *
		 * @since 1.0.0
		 *
		 * @param bool    $record   Whether to record.
		 * @param WP_Post $post     The post the path maps to.
		 * @param string  $old_path The normalized old path.
		 */
		if ( ! apply_filters( 'kiln_hierarchy_guard_should_record', true, $post, $old_path ) ) {
			return false;
		}

		$key = self::key( (string) $post->post_type, $old_path );
		if ( metadata_exists( 'post', $post_id, $key ) ) {
			return false;
		}

		$meta_id = Meta_Guard::writing( static fn() => add_post_meta( $post_id, $key, $old_path, true ) );
		if ( ! is_int( $meta_id ) ) {
			// Another plugin refused the row, or the insert failed: nothing changed.
			return false;
		}
		Recent_Records::add( (string) $post->post_type, [ $meta_id ] );
		Edge_Purge::old_url( (string) $post->post_type, $old_path );
		self::bump();

		return true;
	}

	/**
	 * Whether a post holds an entry for a path: the one place that answers
	 * it from the entry's key.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $path    Normalized path.
	 * @return bool
	 */
	public function holds( int $post_id, string $path ): bool {
		$type = get_post_type( $post_id );
		return false !== $type && metadata_exists( 'post', $post_id, self::key( $type, $path ) );
	}

	/**
	 * Records an old parent path whose children became top level.
	 *
	 * @param string $post_type Post type name.
	 * @param string $old_path  Normalized old path.
	 * @return bool True when a new entry was written.
	 */
	public function record_root( string $post_type, string $old_path ): bool {
		if ( '' === $old_path ) {
			return false;
		}

		$evicted = Root_List::add( $post_type, $old_path );
		if ( null === $evicted ) {
			return false;
		}

		// The oldest entry past the cap, one per new entry, no longer redirects.
		foreach ( $evicted as $gone ) {
			Edge_Purge::old_url( $post_type, (string) $gone );
		}
		Edge_Purge::old_url( $post_type, $old_path );
		self::bump();

		return true;
	}

	/**
	 * Records that children which lived under $old_path now live under a new
	 * parent, or became top level when it is 0.
	 *
	 * @param string $post_type     Post type name.
	 * @param int    $new_parent_id New parent ID, 0 for top level.
	 * @param string $old_path      The old parent path, normalized.
	 * @return bool True when a new entry was written.
	 */
	public function record_alias( string $post_type, int $new_parent_id, string $old_path ): bool {
		if ( $new_parent_id > 0 ) {
			return $this->record( $new_parent_id, $old_path );
		}
		return $this->record_root( $post_type, $old_path );
	}

	/**
	 * A published page took its path: the URL is its now. Other live posts'
	 * entries for that exact path, and the root list's, are dropped; if the
	 * page moves on later, it records the path itself. A post in the trash
	 * keeps its entry, so a redirect stays temporary while a restore could
	 * take the path back. One seek on the meta_key index, plus the root list's
	 * option read: a query the first time a request reads it, as it is not autoloaded.
	 *
	 * @param WP_Post $post The page at its new path.
	 * @return bool True when an entry was dropped.
	 */
	public function claim( WP_Post $post ): bool {
		global $wpdb;

		if ( ! Paths::is_recordable( $post ) ) {
			return false;
		}
		$path = Paths::uri( $post );
		if ( Paths::has_trashed_segment( $path ) ) {
			return false;
		}

		$type = (string) $post->post_type;
		$key  = self::key( $type, $path );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Point lookup on the meta_key index; once per page published, moved or renamed.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND pm.post_id <> %d AND p.post_status <> 'trash'", $key, (int) $post->ID ) );

		$dropped = false;
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			$dropped = $this->delete_entry( $id, $type, $path ) || $dropped;
		}
		if ( $dropped ) {
			Edge_Purge::old_url( $type, $path );
			self::bump();
		}

		if ( Root_List::holds( $type, $path ) ) {
			$dropped = $this->forget_root( $type, $path ) || $dropped;
		}

		return $dropped;
	}

	/**
	 * Removes an entry from a post.
	 *
	 * @param int    $post_id  Post the entry is on.
	 * @param string $old_path Normalized old path.
	 * @return bool True when an entry was removed.
	 */
	public function forget( int $post_id, string $old_path ): bool {
		return true === $this->forgotten( $post_id, $old_path );
	}

	/**
	 * Removes an entry from a post, and says why none was removed.
	 *
	 * @param int    $post_id  Post the entry is on.
	 * @param string $old_path Normalized old path.
	 * @return bool|null True when it was removed; false when another plugin refused the delete; null when there was none, the post or its entry gone.
	 */
	public function forgotten( int $post_id, string $old_path ): ?bool {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return null;
		}

		$key = self::key( (string) $post->post_type, $old_path );
		if ( ! metadata_exists( 'post', $post_id, $key ) ) {
			return null;
		}

		if ( ! $this->delete_entry( $post_id, (string) $post->post_type, $old_path ) ) {
			return false;
		}
		Edge_Purge::old_url( (string) $post->post_type, $old_path );
		self::bump();

		return true;
	}

	/**
	 * Removes a path from the root list.
	 *
	 * @param string $post_type Post type name.
	 * @param string $old_path  Normalized old path.
	 * @return bool True when an entry was removed.
	 */
	public function forget_root( string $post_type, string $old_path ): bool {
		if ( ! Root_List::remove( $post_type, $old_path ) ) {
			return false;
		}

		Edge_Purge::old_url( $post_type, $old_path );
		self::bump();

		return true;
	}

	/**
	 * Removes what record_alias() wrote.
	 *
	 * @param string $post_type     Post type name.
	 * @param int    $new_parent_id The parent the alias was recorded on, 0 for the root list.
	 * @param string $old_path      The old parent path.
	 * @return bool True when an entry was removed.
	 */
	public function forget_alias( string $post_type, int $new_parent_id, string $old_path ): bool {
		if ( $new_parent_id > 0 ) {
			return $this->forget( $new_parent_id, $old_path );
		}
		return $this->forget_root( $post_type, $old_path );
	}

	/**
	 * Runs a callback with the ledger's writes held, then writes once: the
	 * newest-records list once, and one invalidation of the cached lookups.
	 * Batches write many entries; each would otherwise drop every cached
	 * lookup and write the list.
	 *
	 * @param callable $callback Work that writes to the ledger.
	 * @return mixed The callback's return value.
	 */
	public static function deferred( callable $callback ) {
		++self::$defer_depth;
		try {
			return $callback();
		} finally {
			--self::$defer_depth;
			self::settle();
		}
	}

	/**
	 * Whether the ledger's writes are held: inside deferred(), or while a
	 * post's delete is open (Recent_Records::begin_delete()).
	 *
	 * @return bool
	 */
	public static function held(): bool {
		return self::$defer_depth > 0 || Recent_Records::deleting();
	}

	/**
	 * Once nothing holds the ledger's writes: writes the newest-records list
	 * once, with the entries recorded and without those deleted meanwhile,
	 * and invalidates cached lookups if anything was written.
	 */
	public static function settle(): void {
		if ( self::held() ) {
			return;
		}
		Recent_Records::flush();
		if ( self::$bump_pending ) {
			self::$bump_pending = false;
			wp_cache_set_last_changed( self::CACHE_GROUP );
		}
	}

	/**
	 * Drops every cached lookup, as a ledger write does: for a change to a
	 * post that holds entries, which find() would otherwise keep answering for.
	 */
	public static function invalidate(): void {
		self::bump();
	}

	/**
	 * Whether a post holds any ledger entry.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function has_entries( int $post_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Range on the post_id index that stops at the first entry; once per post trashed, restored or deleted.
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s LIMIT 1", $post_id, $wpdb->esc_like( self::KEY_PREFIX ) . '%' ) );
	}

	/**
	 * Old paths recorded on a post, for display.
	 *
	 * @param int $post_id Post ID.
	 * @return string[]
	 */
	public function paths_for( int $post_id ): array {
		$paths = [];
		foreach ( (array) get_post_meta( $post_id ) as $key => $values ) {
			if ( str_starts_with( (string) $key, self::KEY_PREFIX ) && isset( $values[0] ) ) {
				$paths[] = (string) $values[0];
			}
		}
		return $paths;
	}

	/**
	 * Removes the entry on a post that equals its current path.
	 *
	 * @param int $post_id Post ID.
	 * @return int Number of entries removed (0 or 1).
	 */
	public function prune( int $post_id ): int {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return 0;
		}

		$path = Paths::uri( $post );
		$key  = self::key( (string) $post->post_type, $path );
		if ( ! metadata_exists( 'post', $post_id, $key ) ) {
			return 0;
		}

		if ( ! $this->delete_entry( $post_id, (string) $post->post_type, $path ) ) {
			return 0;
		}
		// The edge may still send this URL to where the page was; it leads to the page itself now.
		Edge_Purge::old_url( (string) $post->post_type, $path );
		self::bump();

		return 1;
	}

	/**
	 * Finds what a path used to lead to.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return int|null Post ID, 0 when the path is in the root list, null when unknown.
	 * @throws Read_Failed When the lookup failed.
	 */
	public function find( string $post_type, string $path ): ?int {
		return '' === $path ? null : $this->find_prefixes( $post_type, $path )[ $path ];
	}

	/**
	 * What a path and the next shorter prefixes of it used to lead to, as
	 * find() answers each: holders() read through answer().
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return array<string,int|null> By prefix, the path itself first: post ID, 0 for the root list, null when unknown.
	 * @throws Read_Failed When the lookup failed.
	 */
	public function find_prefixes( string $post_type, string $path ): array {
		$out = [];
		foreach ( $this->holders( $post_type, $path ) as $prefix => $id ) {
			$out[ $prefix ] = $this->answer( $post_type, (string) $prefix, $id );
		}
		return $out;
	}

	/**
	 * The entries' holders of a path and the next shorter prefixes of it: up
	 * to PREFIXES_PER_READ of them, read in one query and, when any is held
	 * or in the root list, cached under the path as one holder per prefix; a
	 * read that found nothing is read again next time. So a 404 several segments deep costs
	 * what a one-segment one does, and a path of any depth costs a bounded
	 * query, cache entry and memory per call. A caller that needs a shorter
	 * prefix than those answered asks again from it, so every depth is
	 * looked up. The holders' status is not read here: see answer(). A
	 * lookup that failed is thrown, and nothing is cached.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return array<string,int|null> By prefix, the path itself first: the live holder, else one in the trash; 0 for the root list; null when unknown.
	 * @throws Read_Failed When the lookup failed.
	 */
	public function holders( string $post_type, string $path ): array {
		if ( '' === $path ) {
			return [];
		}
		$segments = explode( '/', $path );
		$longest  = count( $segments );
		$shortest = max( 1, $longest - self::PREFIXES_PER_READ + 1 );
		$prefixes = [];
		for ( $length = $longest; $length >= $shortest; $length-- ) {
			$prefixes[] = implode( '/', array_slice( $segments, 0, $length ) );
		}

		$cache_key = 'prefixes:' . self::hash( $post_type, $path ) . ':' . wp_cache_get_last_changed( self::CACHE_GROUP );
		$found     = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( ! is_array( $found ) ) {
			$found = $this->seek( $post_type, $prefixes );
			$roots = array_flip( Root_List::lookup_paths( $post_type ) );
			foreach ( $found as $i => $id ) {
				if ( null === $id && isset( $roots[ $prefixes[ $i ] ] ) ) {
					$found[ $i ] = 0;
				}
			}
			// A read that found nothing is not cached: each distinct missing URL would take an entry, unbounded under a crawl, to save one indexed seek.
			if ( [] !== array_filter( $found, static fn( ?int $id ): bool => null !== $id ) ) {
				// phpcs:ignore WordPressVIPMinimum.Performance.LowExpiryCacheTime.CacheTimeUndetermined -- CACHE_TTL is 12 hours, well above 300 seconds.
				wp_cache_set( $cache_key, $found, self::CACHE_GROUP, self::CACHE_TTL );
			}
		}

		$out = [];
		foreach ( $prefixes as $i => $prefix ) {
			$out[ $prefix ] = $found[ $i ] ?? null;
		}
		return $out;
	}

	/**
	 * What find() answers for a prefix whose holder holders() read. The
	 * holder's status is read on every call, because trashing, restoring or
	 * deleting it does not touch the ledger: a holder gone or in the trash
	 * answers as if it held nothing.
	 *
	 * @param string   $post_type Post type name.
	 * @param string   $prefix    Normalized path.
	 * @param int|null $holder    What holders() read for it.
	 * @return int|null Post ID, 0 for the root list, null when unknown.
	 * @throws Read_Failed When the root list could not be read.
	 */
	public function answer( string $post_type, string $prefix, ?int $holder ): ?int {
		if ( null !== $holder && $holder > 0 && in_array( get_post_status( $holder ), [ false, 'trash' ], true ) ) {
			return in_array( $prefix, Root_List::lookup_paths( $post_type ), true ) ? 0 : null;
		}
		return $holder;
	}

	/**
	 * Whether a post in the trash holds this path. The trash flow records a
	 * trashed page's own paths on it, so a hit here means the page at an old
	 * parent path is only in the trash.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return bool
	 * @throws Read_Failed When the query failed.
	 */
	public static function held_in_trash( string $post_type, string $path ): bool {
		global $wpdb;

		if ( '' === $path ) {
			return false;
		}

		return self::looked_up(
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Seek on the meta_key index that stops at the first page in the trash; only for a 404.
			$wpdb->query(
				$wpdb->prepare(
					"SELECT 1 FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_type = %s AND p.post_status = 'trash' LIMIT 1",
					self::key( $post_type, $path ),
					$post_type
				)
			),
			static fn( array $rows ): bool => [] !== $rows
		);
	}

	/**
	 * The posts in the trash that hold a path: one seek on the meta_key
	 * index, as many rows as posts hold that one path.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return int[]
	 * @throws Read_Failed When the query failed.
	 */
	public static function trashed_holders( string $post_type, string $path ): array {
		global $wpdb;

		if ( '' === $path ) {
			return [];
		}

		$ids = self::looked_up(
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Seek on the meta_key index, bounded by the holders of one path; only for a 404.
			$wpdb->query(
				$wpdb->prepare(
					"SELECT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_type = %s AND p.post_status = 'trash'",
					self::key( $post_type, $path ),
					$post_type
				)
			),
			static fn( array $rows ): array => array_column( $rows, 'post_id' )
		);

		return array_values( array_unique( array_map( 'intval', $ids ) ) );
	}

	/**
	 * Whether the newest entry for a path is held by a post in the trash. A
	 * newer entry on a live post that is not an ancestor of that post is
	 * another page's that held the path since; an alias on an ancestor can be
	 * newer too, and Rules tells it apart by the parent chain.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return bool
	 * @throws Read_Failed When the query failed.
	 */
	public static function newest_in_trash( string $post_type, string $path ): bool {
		global $wpdb;

		if ( '' === $path ) {
			return false;
		}

		return self::looked_up(
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Seek on the meta_key index that stops at the newest entry; only for a 404.
			$wpdb->query(
				$wpdb->prepare(
					"SELECT p.post_status FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_type = %s ORDER BY pm.meta_id DESC LIMIT 1",
					self::key( $post_type, $path ),
					$post_type
				)
			),
			static fn( array $rows ): bool => 'trash' === ( $rows[0]['post_status'] ?? null )
		);
	}

	/**
	 * A record's override, set on the Redirects tab or carried in by a
	 * WordPress import, as Overrides::from_store() reads it: a URL target, a
	 * chosen code, or both. A post's record keeps it in the
	 * sibling meta row with the entry's hash, read with one seek and cached
	 * until the ledger changes; a read that failed is thrown, and nothing is
	 * cached. A root-list entry's is read from Root_List.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @param int    $holder    The post that holds the record, 0 for the root list.
	 * @return array{url:string,code:int}|null Null when the record has no override.
	 * @throws Read_Failed When the query failed.
	 */
	public function target( string $post_type, string $path, int $holder ): ?array {
		global $wpdb;

		if ( $holder <= 0 ) {
			return Root_List::lookup_target( $post_type, $path );
		}

		$cache_key = 'target:' . $holder . ':' . self::hash( $post_type, $path ) . ':' . wp_cache_get_last_changed( self::CACHE_GROUP );
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return Overrides::from_store( $cached['target'] ?? null );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Point lookup on the post_id index, one row; cached below.
		$read   = self::looked_up( $wpdb->query( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s LIMIT 1", $holder, self::target_key( $post_type, $path ) ) ), static fn( array $rows ): array => [ $rows[0]['meta_value'] ?? null ] );
		$target = null === $read[0] ? null : maybe_unserialize( (string) $read[0] );
		// phpcs:ignore WordPressVIPMinimum.Performance.LowExpiryCacheTime.CacheTimeUndetermined -- CACHE_TTL is 12 hours, well above 300 seconds.
		wp_cache_set( $cache_key, [ 'target' => $target ], self::CACHE_GROUP, self::CACHE_TTL );

		return Overrides::from_store( $target );
	}

	/**
	 * Stores a record's override, or removes it when it has neither a URL
	 * nor a chosen code. Every call drops the cached lookups.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @param int    $holder    The post that holds the record, 0 for the root list.
	 * @param string $url       An http(s) URL target, or '' for none.
	 * @param int    $code      One of Overrides::CODES.
	 * @return bool Whether what is stored now is what was asked; false when another plugin refused the write or it failed.
	 */
	public function set_target( string $post_type, string $path, int $holder, string $url, int $code ): bool {
		$target = Overrides::to_store( $url, $code );

		if ( $holder > 0 ) {
			$saved = self::set_post_target( $holder, self::target_key( $post_type, $path ), $target );
		} else {
			// Root_List throws when the option can't be written.
			Root_List::set_target( $post_type, $path, $target );
			$saved = true;
		}

		Edge_Purge::old_url( $post_type, $path );
		self::bump();
		return $saved;
	}

	/**
	 * Stores or removes the override beside a post's record, and reads back
	 * whether what is stored now is what was asked: core reports false for a
	 * value stored already and for a row already gone, as for one refused.
	 *
	 * @param int                             $holder The post that holds the record.
	 * @param string                          $key    The override's meta key.
	 * @param array{url:string,code:int}|null $target The override as stored, or null for none.
	 * @return bool
	 */
	private static function set_post_target( int $holder, string $key, ?array $target ): bool {
		if ( null === $target ) {
			Meta_Guard::writing( static fn() => delete_post_meta( $holder, $key ) );
			return ! metadata_exists( 'post', $holder, $key );
		}
		Meta_Guard::writing( static fn() => update_post_meta( $holder, $key, $target ) );
		return get_post_meta( $holder, $key, true ) === $target;
	}

	/**
	 * Whether the ledger holds any record, of any post type: a root-list
	 * entry, else a post's entry. Cached until the ledger changes; a read
	 * that failed answers no, uncached.
	 *
	 * @return bool
	 */
	public static function has_any_record(): bool {
		$key = 'has_any_record:' . wp_cache_get_last_changed( self::CACHE_GROUP );
		$hit = wp_cache_get( $key, self::CACHE_GROUP );
		if ( false !== $hit ) {
			return (bool) $hit;
		}
		$found = Root_List::any();
		$found = false === $found ? self::has_any_entry() : $found;
		if ( null === $found ) {
			// A read that failed is no answer: nothing is cached, and the next load reads again.
			return false;
		}
		wp_cache_set( $key, $found ? 1 : 0, self::CACHE_GROUP, HOUR_IN_SECONDS );
		return $found;
	}

	/**
	 * Whether any post holds an entry: one range read on the meta_key index
	 * that stops at the first.
	 *
	 * @return bool|null Null when the read failed.
	 */
	public static function has_any_entry(): ?bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Range on the meta_key index, LIMIT 1; on activation, after an update, uncached once per daily rebuild from WP-Cron, and cached by has_any_record().
		return self::checked( $wpdb->query( $wpdb->prepare( "SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key LIKE %s LIMIT 1", $wpdb->esc_like( self::KEY_PREFIX ) . '%' ) ), static fn( array $rows ): bool => [] !== $rows );
	}

	/**
	 * What a read of the database gave, or null when its query failed
	 * (Database_Read::rows()): so its caller keeps what it holds rather than
	 * act on an answer it never got. The ledger, the newest-records list,
	 * the moved markers and the redirect lists' reads go through it.
	 *
	 * @param int|bool $answered What $wpdb->query() answered for the SELECT just run.
	 * @param callable $read     Takes its rows, each an array by column, and returns what the caller reads from them, never null.
	 * @return mixed|null Null when the query failed.
	 */
	public static function checked( $answered, callable $read ) {
		$rows = Database_Read::rows( $answered );
		return null !== $rows ? $read( $rows ) : null;
	}

	/**
	 * What an old-URL lookup read, through checked(): one that failed is
	 * thrown, not answered, so it is neither cached nor acted on. The
	 * ledger's lookups, the moved markers the resolver reads and the
	 * redirect lists' reads use it.
	 *
	 * @param int|bool $answered As for checked().
	 * @param callable $read     As for checked().
	 * @return mixed
	 * @throws Read_Failed When the query failed.
	 */
	public static function looked_up( $answered, callable $read ) {
		$result = self::checked( $answered, $read );
		if ( null === $result ) {
			throw new Read_Failed( 'A ledger lookup failed.' );
		}
		return $result;
	}

	/**
	 * Index seeks on the hashed keys of several paths, in one query: for
	 * each, a live holder first, newest entry first. A post in the trash
	 * comes back only when no live post holds the key; find() then answers
	 * as if it held nothing. The rows are the holders of these paths.
	 *
	 * @param string   $post_type Post type name.
	 * @param string[] $paths     Normalized paths, as a list.
	 * @return array<int,int|null> Holder or null, in the order of $paths.
	 * @throws Read_Failed When the query failed.
	 */
	private function seek( string $post_type, array $paths ): array {
		global $wpdb;

		$index = [];
		foreach ( $paths as $i => $path ) {
			$index[ self::key( $post_type, $path ) ] = $i;
		}
		$placeholders = implode( ',', array_fill( 0, count( $index ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders holds only %s, one per path, and the values come as one array; seeks on the meta_key index, cached by the caller.
		$rows = self::looked_up( $wpdb->query( $wpdb->prepare( "SELECT pm.meta_key, pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key IN ( {$placeholders} ) AND p.post_type = %s ORDER BY ( p.post_status = 'trash' ) ASC, pm.meta_id DESC", array_merge( array_keys( $index ), [ $post_type ] ) ) ), static fn( array $rows ): array => $rows );

		$found = array_fill( 0, count( $paths ), null );
		foreach ( $rows as $row ) {
			$i = $index[ (string) $row['meta_key'] ] ?? null;
			if ( null !== $i && null === $found[ $i ] ) {
				$found[ $i ] = (int) $row['post_id'];
			}
		}
		return $found;
	}

	/**
	 * Deletes a post's entry for a path, then the override beside it once
	 * the entry is gone: an entry whose delete another plugin refuses keeps
	 * where it points. Whether it has an override is read before the
	 * delete, while the post's meta is cached: from forget() and prune() as
	 * metadata_exists() read it, so a record without one costs no query;
	 * claim() finds its holders by one query, and loads each holder's meta
	 * once here.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return bool Whether the entry was deleted.
	 */
	private function delete_entry( int $post_id, string $post_type, string $path ): bool {
		$key      = self::key( $post_type, $path );
		$target   = self::target_key( $post_type, $path );
		$override = metadata_exists( 'post', $post_id, $target );
		if ( ! Meta_Guard::writing( static fn() => delete_post_meta( $post_id, $key ) ) ) {
			return false;
		}
		if ( $override ) {
			Meta_Guard::writing( static fn() => delete_post_meta( $post_id, $target ) );
		}
		return true;
	}

	/**
	 * Invalidates every cached lookup, or notes that it is due once the
	 * ledger's writes are no longer held.
	 */
	private static function bump(): void {
		if ( self::held() ) {
			self::$bump_pending = true;
			return;
		}
		wp_cache_set_last_changed( self::CACHE_GROUP );
	}
}
