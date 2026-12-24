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
 * Stores the old paths of posts and looks them up. Each path is a post meta row
 * whose key contains a hash of the post type and path, so a lookup uses the
 * meta_key index. Paths passed to this class must be normalized with
 * Paths::normalize().
 */
final class Ledger {

	public const KEY_PREFIX    = Meta_Guard::PREFIX . 'path_';
	public const TARGET_PREFIX = Meta_Guard::PREFIX . 'target_';
	public const CACHE_GROUP   = 'kiln_hierarchy_guard';

	/**
	 * Maximum number of path prefixes read in one query.
	 */
	public const PREFIXES_PER_READ = 50;

	/**
	 * Nesting depth of deferred() calls.
	 *
	 * @var int
	 */
	private static int $defer_depth = 0;

	/**
	 * Whether cached lookups must be invalidated when deferred writes finish.
	 *
	 * @var bool
	 */
	private static bool $bump_pending = false;

	/**
	 * Returns the hash of a post type and path, used in meta keys and record IDs.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return string 32 hex digits.
	 */
	public static function hash( string $post_type, string $path ): string {
		return md5( $post_type . ':' . $path );
	}

	/**
	 * Returns the meta key of an entry.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return string
	 */
	public static function key( string $post_type, string $path ): string {
		return self::key_for_hash( self::hash( $post_type, $path ) );
	}

	/**
	 * Returns the meta key of an entry from its hash.
	 *
	 * @param string $hash Hash from hash().
	 * @return string
	 */
	public static function key_for_hash( string $hash ): string {
		return self::KEY_PREFIX . $hash;
	}

	/**
	 * Returns the meta key of a record's redirect override.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return string
	 */
	public static function target_key( string $post_type, string $path ): string {
		return self::TARGET_PREFIX . self::hash( $post_type, $path );
	}

	/**
	 * Records an old path of a post or of its children.
	 *
	 * @param int    $post_id  ID of the post the path maps to.
	 * @param string $old_path Normalized old path.
	 * @return bool True when a new entry was written.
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
		// An override without an entry is left over from an entry that was deleted.
		if ( ! self::delete_target( $post_id, self::target_key( (string) $post->post_type, $old_path ) ) ) {
			return false;
		}

		$meta_id = Meta_Guard::writing( static fn() => add_post_meta( $post_id, $key, $old_path, true ) );
		if ( ! is_int( $meta_id ) ) {
			// Refused by another plugin, or the insert failed.
			return false;
		}
		Recent_Records::add( (string) $post->post_type, [ $meta_id ] );
		Edge_Purge::old_url( (string) $post->post_type, $old_path, $post_id );
		self::bump();

		return true;
	}

	/**
	 * Checks whether a post has an entry for a path.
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
	 * Records an old parent path whose children are now at the top level.
	 *
	 * @param string $post_type Post type name.
	 * @param string $old_path  Normalized old path.
	 * @return bool True when a new entry was written.
	 * @throws Write_Failed When the root list could not be saved.
	 */
	public function record_root( string $post_type, string $old_path ): bool {
		if ( '' === $old_path ) {
			return false;
		}

		$evicted = Root_List::add( $post_type, $old_path );
		if ( null === $evicted ) {
			return false;
		}

		// Adding an entry to a full root list removes the oldest ones.
		foreach ( $evicted as $gone ) {
			Edge_Purge::old_url( $post_type, (string) $gone );
		}
		Edge_Purge::old_url( $post_type, $old_path );
		self::bump();

		return true;
	}

	/**
	 * Records the old parent path of moved children on their new parent, or in the
	 * root list for the top level.
	 *
	 * @param string $post_type     Post type name.
	 * @param int    $new_parent_id New parent ID, 0 for top level.
	 * @param string $old_path      The old parent path, normalized.
	 * @return bool True when a new entry was written.
	 * @throws Write_Failed When the root list could not be saved.
	 */
	public function record_alias( string $post_type, int $new_parent_id, string $old_path ): bool {
		if ( $new_parent_id > 0 ) {
			return $this->record( $new_parent_id, $old_path );
		}
		return $this->record_root( $post_type, $old_path );
	}

	/**
	 * Removes other live posts' entries and the root list's entry for a page's
	 * current path. Posts in the trash keep theirs, because they may be restored to
	 * it. Old URLs below the path get entries of their own first.
	 *
	 * @param WP_Post $post The page that now uses the path.
	 * @return bool True when an entry was dropped.
	 * @throws Write_Failed When the root list could not be saved.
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
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WP_Query can't match every status except trash.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND pm.post_id <> %d AND p.post_status <> 'trash' ORDER BY pm.meta_id DESC", $key, (int) $post->ID ) );

		$dropped = false;
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			$holder = get_post( $id );
			Database_Read::twice( fn() => $holder instanceof WP_Post ? $this->pass_on( $holder, $path, Paths::uri( $holder ) ) : null, null );
			$dropped = $this->delete_entry( $id, $type, $path ) || $dropped;
		}
		if ( $dropped ) {
			Edge_Purge::old_url( $type, $path, (int) $post->ID );
			self::bump();
		}

		if ( Root_List::holds( $type, $path ) ) {
			$dropped = $this->forget_root( $type, $path ) || $dropped;
		}

		return $dropped;
	}

	/**
	 * Records the old URLs below an old path on the posts that they lead to, so that
	 * they don't need the path's own entry. An entry with a custom URL applies only
	 * to its exact path, and a path below one of the post's own paths belonged to a
	 * trashed subpage, so both are skipped.
	 *
	 * @param WP_Post $post The post the path's entry is on.
	 * @param string  $path Normalized old path.
	 * @param string  $base Path that the entry led to.
	 * @throws Read_Failed When a lookup failed.
	 */
	private function pass_on( WP_Post $post, string $path, string $base ): void {
		$id    = (int) $post->ID;
		$type  = (string) $post->post_type;
		$above = array_filter( [ $base, ...$this->paths_for( $id ) ], static fn( string $own ): bool => str_starts_with( $path, $own . '/' ) );
		if ( [] !== $above || '' !== ( $this->target( $type, $path, $id )['url'] ?? '' ) ) {
			return;
		}
		self::deferred(
			function () use ( $post, $type, $path, $base ): void {
				foreach ( $this->below( $post, $base ) as $current => $page_id ) {
					$old   = $path . substr( $current, strlen( $base ) );
					$held  = $this->seek( $type, [ $old ] )[0];
					$shown = get_page_by_path( $old, OBJECT, [ $type ] );
					if ( ( null === $held || 'trash' === get_post_status( $held ) ) && ( null === $shown || ! is_post_publicly_viewable( $shown ) ) ) {
						$this->record( $page_id, $old );
					}
				}
			}
		);
	}

	/**
	 * Returns the published subpages directly below a path, and the posts with
	 * entries for paths below it, up to the count cap each.
	 *
	 * @param WP_Post $post The post whose current or last path is $base.
	 * @param string  $base Normalized path.
	 * @return array<string,int> Post IDs keyed by path.
	 * @throws Read_Failed When a query failed.
	 */
	private function below( WP_Post $post, string $base ): array {
		global $wpdb;

		$out      = [];
		$children = Paths::uri( $post ) === $base ? Subtree::live_children( (int) $post->ID, (string) $post->post_type, Subtree::count_cap() ) : [];
		_prime_post_caches( $children, false, true );
		foreach ( array_filter( array_map( 'get_post', $children ) ) as $child ) {
			if ( Paths::is_recordable( $child ) ) {
				$out[ Paths::uri( $child ) ] = (int) $child->ID;
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The metadata API can't search by value across posts.
		$answered = $wpdb->query( $wpdb->prepare( "SELECT pm.meta_value, pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key LIKE %s AND pm.meta_value LIKE %s AND p.post_type = %s AND p.post_status <> 'trash' ORDER BY pm.meta_id DESC LIMIT %d", $wpdb->esc_like( self::KEY_PREFIX ) . '%', $wpdb->esc_like( $base . '/' ) . '%', $post->post_type, Subtree::count_cap() ) );
		// array_column() keeps the last entry of a path, which must be the newest.
		return $out + self::looked_up( $answered, static fn( array $rows ): array => array_map( 'intval', array_column( array_reverse( $rows ), 'post_id', 'meta_value' ) ) );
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
	 * Removes an entry from a post and reports the outcome.
	 *
	 * @param int    $post_id  Post the entry is on.
	 * @param string $old_path Normalized old path.
	 * @return bool|null True when removed, false when another plugin blocked it, null when there was no entry.
	 */
	public function forgotten( int $post_id, string $old_path ): ?bool {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return null;
		}

		$key = self::key( (string) $post->post_type, $old_path );
		if ( ! self::has_meta( $post_id, $key ) ) {
			return null;
		}

		if ( ! $this->delete_entry( $post_id, (string) $post->post_type, $old_path ) ) {
			return false;
		}
		Edge_Purge::old_url( (string) $post->post_type, $old_path, $post_id );
		self::bump();

		return true;
	}

	/**
	 * Removes a path from the root list.
	 *
	 * @param string $post_type Post type name.
	 * @param string $old_path  Normalized old path.
	 * @return bool True when an entry was removed.
	 * @throws Write_Failed When the root list could not be saved.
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
	 * Removes an entry written by record_alias().
	 *
	 * @param string $post_type     Post type name.
	 * @param int    $new_parent_id The parent the alias was recorded on, 0 for the root list.
	 * @param string $old_path      The old parent path.
	 * @return bool True when an entry was removed.
	 * @throws Write_Failed When the root list could not be saved.
	 */
	public function forget_alias( string $post_type, int $new_parent_id, string $old_path ): bool {
		if ( $new_parent_id > 0 ) {
			return $this->forget( $new_parent_id, $old_path );
		}
		return $this->forget_root( $post_type, $old_path );
	}

	/**
	 * Runs a callback and postpones cache invalidation and newest-records updates
	 * until it ends.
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
	 * Checks whether writes are postponed, by deferred() or by a post deletion in
	 * progress.
	 *
	 * @return bool
	 */
	public static function held(): bool {
		return self::$defer_depth > 0 || Recent_Records::deleting();
	}

	/**
	 * Writes the postponed changes, unless writes are still held.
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
	 * Clears all cached lookups.
	 */
	public static function invalidate(): void {
		self::bump();
	}

	/**
	 * Checks whether a post has any ledger entries.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function has_entries( int $post_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The metadata API can't search by key prefix.
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s LIMIT 1", $post_id, $wpdb->esc_like( self::KEY_PREFIX ) . '%' ) );
	}

	/**
	 * Returns the old paths recorded on a post.
	 *
	 * @param int $post_id Post ID.
	 * @return string[]
	 * @throws Read_Failed When the query failed.
	 */
	public function paths_for( int $post_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_post_meta() can't tell a failed read from an empty result.
		$answered = $wpdb->query( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s ORDER BY meta_id ASC", $post_id, $wpdb->esc_like( self::KEY_PREFIX ) . '%' ) );
		return self::looked_up( $answered, static fn( array $rows ): array => array_map( 'strval', array_column( $rows, 'meta_value' ) ) );
	}

	/**
	 * Removes a post's entry for its own current path. With the path from before a
	 * save, old URLs below the current one get entries of their own first.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $before  The post's path before the save, or an empty string to record nothing below the path.
	 * @return int Number of entries removed (0 or 1).
	 */
	public function prune( int $post_id, string $before = '' ): int {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return 0;
		}

		$path = Paths::uri( $post );
		$key  = self::key( (string) $post->post_type, $path );
		if ( ! metadata_exists( 'post', $post_id, $key ) ) {
			return 0;
		}

		if ( '' !== $before ) {
			Database_Read::twice( fn() => $this->pass_on( $post, $path, $before ), null );
		}
		if ( ! $this->delete_entry( $post_id, (string) $post->post_type, $path ) ) {
			return 0;
		}
		// The edge cache may hold a redirect for this URL.
		Edge_Purge::old_url( (string) $post->post_type, $path, $post_id );
		self::bump();

		return 1;
	}

	/**
	 * Finds the post an old path belongs to.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return int|null Post ID, 0 when the path is in the root list, null when not found.
	 * @throws Read_Failed When the lookup failed.
	 */
	public function find( string $post_type, string $path ): ?int {
		return '' === $path ? null : $this->find_prefixes( $post_type, $path )[ $path ];
	}

	/**
	 * Finds the posts that a path and its shorter prefixes belong to.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return array<string,int|null> Results of find() keyed by prefix, longest first.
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
	 * Reads the posts holding a path and its shorter prefixes, up to
	 * PREFIXES_PER_READ prefixes per call. Results may include posts in the trash;
	 * see answer().
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return array<string,int|null> Post ID, 0 for the root list or null, keyed by prefix, longest first.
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
			// Empty results aren't cached, so crawled 404s can't fill the cache.
			if ( [] !== array_filter( $found, static fn( ?int $id ): bool => null !== $id ) ) {
				wp_cache_set( $cache_key, $found, self::CACHE_GROUP, 5 * MINUTE_IN_SECONDS );
			}
		}

		$out = [];
		foreach ( $prefixes as $i => $prefix ) {
			$out[ $prefix ] = $found[ $i ] ?? null;
		}
		return $out;
	}

	/**
	 * Converts a holder read by holders() into the result of find(). The post
	 * status is checked on every call because it isn't part of the cached lookup.
	 *
	 * @param string   $post_type Post type name.
	 * @param string   $prefix    Normalized path.
	 * @param int|null $holder    Value from holders().
	 * @return int|null Post ID, 0 for the root list, null when not found.
	 * @throws Read_Failed When the root list could not be read.
	 */
	public function answer( string $post_type, string $prefix, ?int $holder ): ?int {
		if ( null !== $holder && $holder > 0 && in_array( get_post_status( $holder ), [ false, 'trash' ], true ) ) {
			return in_array( $prefix, Root_List::lookup_paths( $post_type ), true ) ? 0 : null;
		}
		return $holder;
	}

	/**
	 * Checks whether a post in the trash holds a path.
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

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_posts() can't tell a failed read from an empty result.
		$answered = $wpdb->query(
			$wpdb->prepare(
				"SELECT 1 FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_type = %s AND p.post_status = 'trash' LIMIT 1",
				self::key( $post_type, $path ),
				$post_type
			)
		);
		return self::looked_up( $answered, static fn( array $rows ): bool => [] !== $rows );
	}

	/**
	 * Returns the IDs of posts in the trash that hold a path.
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

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_posts() can't tell a failed read from an empty result.
		$answered = $wpdb->query(
			$wpdb->prepare(
				"SELECT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_type = %s AND p.post_status = 'trash'",
				self::key( $post_type, $path ),
				$post_type
			)
		);
		$ids      = self::looked_up( $answered, static fn( array $rows ): array => array_column( $rows, 'post_id' ) );

		return array_values( array_unique( array_map( 'intval', $ids ) ) );
	}

	/**
	 * Checks whether the newest entry for a path belongs to a post in the trash.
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

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WP_Query can't sort by meta ID.
		$answered = $wpdb->query(
			$wpdb->prepare(
				"SELECT p.post_status FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_type = %s ORDER BY pm.meta_id DESC LIMIT 1",
				self::key( $post_type, $path ),
				$post_type
			)
		);
		return self::looked_up( $answered, static fn( array $rows ): bool => 'trash' === ( $rows[0]['post_status'] ?? null ) );
	}

	/**
	 * Returns a record's redirect override: a target URL, a status code or both.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @param int    $holder    ID of the post that holds the record, 0 for the root list.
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

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- get_post_meta() can't tell a failed read from a missing value; the result is cached below.
		$answered = $wpdb->query( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s LIMIT 1", $holder, self::target_key( $post_type, $path ) ) );
		$rows     = self::looked_up( $answered, static fn( array $rows ): array => $rows );
		$target   = isset( $rows[0]['meta_value'] ) ? maybe_unserialize( (string) $rows[0]['meta_value'] ) : null;
		wp_cache_set( $cache_key, [ 'target' => $target ], self::CACHE_GROUP, 5 * MINUTE_IN_SECONDS );

		return Overrides::from_store( $target );
	}

	/**
	 * Stores a record's redirect override, or removes it when it has neither a URL
	 * nor a status code.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @param int    $holder    ID of the post that holds the record, 0 for the root list.
	 * @param string $url       HTTP(S) target URL, or '' for none.
	 * @param int    $code      One of Overrides::CODES.
	 * @return bool Whether the override was saved.
	 */
	public function set_target( string $post_type, string $path, int $holder, string $url, int $code ): bool {
		$target = Overrides::to_store( $url, $code );

		if ( $holder > 0 ) {
			$saved = self::set_post_target( $holder, $post_type, $path, $target );
		} else {
			$saved = self::set_root_target( $post_type, $path, $target );
		}

		Edge_Purge::old_url( $post_type, $path, $holder );
		self::bump();
		return $saved;
	}

	/**
	 * Stores or removes a post's override and verifies the result. The meta
	 * functions also return false when the value is unchanged.
	 *
	 * @param int                             $holder    ID of the post that holds the record.
	 * @param string                          $post_type Post type name.
	 * @param string                          $path      Normalized path.
	 * @param array{url:string,code:int}|null $target    Override to store, or null to remove it.
	 * @return bool
	 */
	private static function set_post_target( int $holder, string $post_type, string $path, ?array $target ): bool {
		$key = self::target_key( $post_type, $path );
		if ( null === $target ) {
			return self::delete_target( $holder, $key );
		}
		Meta_Guard::writing( static fn() => update_post_meta( $holder, $key, $target ) );
		// Another request may have deleted the entry before the override was stored.
		wp_cache_delete( $holder, 'post_meta' );
		if ( ! metadata_exists( 'post', $holder, self::key( $post_type, $path ) ) ) {
			self::delete_target( $holder, $key );
			return false;
		}
		return get_post_meta( $holder, $key, true ) === $target;
	}

	/**
	 * Deletes a post's override if it has one.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     The override's meta key.
	 * @return bool Whether the post has no override now.
	 */
	private static function delete_target( int $post_id, string $key ): bool {
		if ( self::has_meta( $post_id, $key ) ) {
			Meta_Guard::writing( static fn() => delete_post_meta( $post_id, $key ) );
		}
		return ! self::has_meta( $post_id, $key );
	}

	/**
	 * Checks whether a post has a meta key. Core caches the empty result of a failed
	 * read, so it is removed from the cache.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @return bool
	 */
	private static function has_meta( int $post_id, string $key ): bool {
		global $wpdb;

		$wpdb->flush();
		$has = metadata_exists( 'post', $post_id, $key );
		if ( '' !== $wpdb->last_error ) {
			wp_cache_delete( $post_id, 'post_meta' );
		}
		return $has;
	}

	/**
	 * Stores or removes the override of a root-list entry, and reports a failed
	 * write.
	 *
	 * @param string                          $post_type Post type name.
	 * @param string                          $path      Normalized path.
	 * @param array{url:string,code:int}|null $target    Override to store, or null to remove it.
	 * @return bool Whether the override was saved.
	 */
	private static function set_root_target( string $post_type, string $path, ?array $target ): bool {
		try {
			return Root_List::set_target( $post_type, $path, $target );
		} catch ( Write_Failed $e ) {
			Option_Writer::report( __METHOD__, $e );
			return false;
		}
	}

	/**
	 * Checks whether the ledger has any record of any post type.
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
			// A failed read isn't cached.
			return false;
		}
		wp_cache_set( $key, $found ? 1 : 0, self::CACHE_GROUP, HOUR_IN_SECONDS );
		return $found;
	}

	/**
	 * Checks whether any post has a ledger entry.
	 *
	 * @return bool|null Null when the read failed.
	 */
	public static function has_any_entry(): ?bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The metadata API can't search by key prefix across posts; has_any_record() caches the result.
		$answered = $wpdb->query( $wpdb->prepare( "SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key LIKE %s LIMIT 1", $wpdb->esc_like( self::KEY_PREFIX ) . '%' ) );
		return self::checked( $answered, static fn( array $rows ): bool => [] !== $rows );
	}

	/**
	 * Passes the rows of a query to a callback, or returns null when the query
	 * failed.
	 *
	 * @param int|bool $answered Return value of $wpdb->query().
	 * @param callable $read     Receives the rows as arrays keyed by column. Must not return null.
	 * @return mixed|null Null when the query failed.
	 */
	public static function checked( $answered, callable $read ) {
		$rows = Database_Read::rows( $answered );
		return null !== $rows ? $read( $rows ) : null;
	}

	/**
	 * Passes the rows of a query to a callback, or throws when the query failed.
	 *
	 * @param int|bool $answered Return value of $wpdb->query().
	 * @param callable $read     Receives the rows as arrays keyed by column. Must not return null.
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
	 * Finds the posts holding several paths in one query. A live post is preferred
	 * to one in the trash, then the newest entry.
	 *
	 * @param string   $post_type Post type name.
	 * @param string[] $paths     Normalized paths, as a list.
	 * @return array<int,int|null> Post ID or null, in the order of $paths.
	 * @throws Read_Failed When the query failed.
	 */
	private function seek( string $post_type, array $paths ): array {
		global $wpdb;

		$index = [];
		foreach ( $paths as $i => $path ) {
			$index[ self::key( $post_type, $path ) ] = $i;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WP_Query can't sort by meta ID; holders() caches the result.
		$answered = $wpdb->query(
			$wpdb->prepare(
				"SELECT pm.meta_key, pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key IN ( " . implode( ', ', array_fill( 0, count( $index ), '%s' ) ) . " ) AND p.post_type = %s ORDER BY ( p.post_status = 'trash' ) ASC, pm.meta_id DESC",
				array_merge( array_keys( $index ), [ $post_type ] )
			)
		);
		$rows     = self::looked_up( $answered, static fn( array $rows ): array => $rows );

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
	 * Deletes a post's entry for a path, and then its override.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return bool Whether the entry was deleted.
	 */
	private function delete_entry( int $post_id, string $post_type, string $path ): bool {
		$key = self::key( $post_type, $path );
		if ( ! Meta_Guard::writing( static fn() => delete_post_meta( $post_id, $key ) ) ) {
			return false;
		}
		// Another request may have just stored an override that isn't in the cache.
		wp_cache_delete( $post_id, 'post_meta' );
		self::delete_target( $post_id, self::target_key( $post_type, $path ) );
		return true;
	}

	/**
	 * Invalidates cached lookups, or postpones it while writes are held.
	 */
	private static function bump(): void {
		if ( self::held() ) {
			self::$bump_pending = true;
			return;
		}
		wp_cache_set_last_changed( self::CACHE_GROUP );
	}
}
