<?php
/**
 * Post meta that marks subpages moved or trashed with their parent.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Trash;

use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Meta_Guard;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Read_Failed;
use KilnHierarchyGuard\Write_Failed;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores what a trash changed, so that a restore can reverse it. The meta key
 * contains the root page's ID, so that a restore finds its rows through the
 * meta_key index. The rows are left out of WXR exports, because post IDs differ
 * between sites.
 */
final class Markers {

	public const MOVED_PREFIX   = Meta_Guard::PREFIX . 'moved_';
	public const TRASHED_PREFIX = Meta_Guard::PREFIX . 'trashed_';
	public const ALIASES        = Meta_Guard::PREFIX . 'aliases';

	/**
	 * Meta key of a page trashed in Settings::MODE_WARN. Its old URL isn't recorded
	 * when it is deleted in that mode.
	 */
	public const UNRECORDED = Meta_Guard::PREFIX . 'unrecorded';

	/**
	 * Returns the meta key for subpages moved when a page was trashed.
	 *
	 * @param int $root_id ID of the trashed page.
	 * @return string
	 */
	public static function moved_key( int $root_id ): string {
		return self::MOVED_PREFIX . $root_id;
	}

	/**
	 * Returns the meta key for subpages that are restored together with a page. A
	 * trashed subpage has one for every page above it that was trashed with it, and
	 * gets more when a restore leaves it in the Trash.
	 *
	 * @param int $root_id ID of the trashed page.
	 * @return string
	 */
	public static function trashed_key( int $root_id ): string {
		return self::TRASHED_PREFIX . $root_id;
	}

	/**
	 * Hooks into core.
	 */
	public function register(): void {
		add_filter( 'wxr_export_skip_postmeta', [ $this, 'skip_on_export' ], 10, 2 );
		add_filter( 'wp_untrash_post_status', [ $this, 'previous_status' ], 20, 3 );
		add_action( 'untrash_post', [ $this, 'keep_slug' ] );
	}

	/**
	 * Restores the previous status of a subpage that was trashed with its parent,
	 * instead of core's default of draft. Core has already deleted its own record of
	 * the status when an earlier restore failed.
	 *
	 * @param mixed $new_status      Status that core is about to assign.
	 * @param mixed $post_id         Post ID.
	 * @param mixed $previous_status Status before the post was trashed.
	 * @return string
	 */
	public function previous_status( $new_status, $post_id, $previous_status ): string {
		$keys = self::trashed_keys( (int) $post_id );
		if ( [] === $keys ) {
			return (string) $new_status;
		}
		return '' !== (string) $previous_status ? (string) $previous_status : self::decode_trashed( (string) get_post_meta( (int) $post_id, $keys[0], true ) )['status'];
	}

	/**
	 * Adds the slug that core gives a restored subpage if it is missing. Core has
	 * already deleted it when an earlier restore failed.
	 *
	 * @param mixed $post_id Post ID.
	 */
	public function keep_slug( $post_id ): void {
		$id   = (int) $post_id;
		$keys = self::trashed_keys( $id );
		$slug = [] === $keys ? '' : self::decode_trashed( (string) get_post_meta( $id, $keys[0], true ) )['slug'];
		if ( '' !== $slug && '' === get_post_meta( $id, '_wp_desired_post_slug', true ) ) {
			add_post_meta( $id, '_wp_desired_post_slug', $slug, true );
		}
	}

	/**
	 * Excludes the markers and former paths from WXR exports. Recorded old URLs are
	 * still exported.
	 *
	 * @param mixed $skip     Whether to skip the meta row.
	 * @param mixed $meta_key Meta key.
	 * @return bool
	 */
	public function skip_on_export( $skip, $meta_key ): bool {
		return (bool) $skip || self::ALIASES === $meta_key || Meta_Guard::is_inserted_directly( (string) $meta_key );
	}

	/**
	 * Returns the value of a marker for a moved subpage.
	 *
	 * @param int    $to       ID of the new parent, 0 for the top level.
	 * @param string $original Slug before the move.
	 * @param string $assigned Slug after the move.
	 * @param int    $time     Timestamp of the move.
	 * @return string
	 */
	public static function encode_moved( int $to, string $original, string $assigned, int $time ): string {
		return implode( '|', [ $to, $original, $assigned, $time ] );
	}

	/**
	 * Parses the value of a marker for a moved subpage.
	 *
	 * @param string $value Stored value.
	 * @return array{to:int,original:string,assigned:string,time:int}
	 */
	public static function decode_moved( string $value ): array {
		$parts = array_pad( explode( '|', $value, 4 ), 4, '' );
		return [
			'to'       => (int) $parts[0],
			'original' => (string) $parts[1],
			'assigned' => (string) $parts[2],
			'time'     => (int) $parts[3],
		];
	}

	/**
	 * Returns the value of the markers of a subpage that is about to be trashed. A
	 * trash that failed can leave core's suffix in the slug.
	 *
	 * @param WP_Post $post The subpage.
	 * @return string
	 */
	public static function encode_trashed( WP_Post $post ): string {
		return $post->post_status . '|' . Paths::strip_trashed_suffix( (string) $post->post_name );
	}

	/**
	 * Parses the value of a marker for a trashed subpage.
	 *
	 * @param string $value Stored value.
	 * @return array{status:string,slug:string}
	 */
	public static function decode_trashed( string $value ): array {
		return array_combine( [ 'status', 'slug' ], array_pad( explode( '|', $value, 2 ), 2, '' ) );
	}

	/**
	 * Adds a marker.
	 *
	 * @param int    $post_id Subpage ID.
	 * @param string $key     Marker key.
	 * @param string $value   Marker value.
	 * @return bool Whether the marker was saved.
	 */
	public static function add( int $post_id, string $key, string $value ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- add_post_meta() would clear the site's cached post queries once per subpage.
		$inserted = $wpdb->insert(
			$wpdb->postmeta,
			[
				'post_id'    => $post_id,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- An insert, not a query by key.
				'meta_key'   => $key,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- An insert, not a query by value.
				'meta_value' => $value,
			],
			[ '%d', '%s', '%s' ]
		);
		wp_cache_delete( $post_id, 'post_meta' );
		return false !== $inserted;
	}

	/**
	 * Adds the markers of a subpage for each page that it was trashed with. One query
	 * adds them, so that either all or none of them are saved.
	 *
	 * @param int    $post_id  Subpage ID.
	 * @param int[]  $root_ids IDs of the pages.
	 * @param string $value    Value from encode_trashed().
	 * @return bool Whether the markers were saved.
	 */
	public static function add_trashed( int $post_id, array $root_ids, string $value ): bool {
		global $wpdb;

		if ( [] === $root_ids ) {
			return true;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- add_post_meta() would clear the site's cached post queries once per marker.
		$added = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) SELECT %d, CONCAT( %s, ID ), %s FROM {$wpdb->posts} WHERE ID IN ( " . implode( ', ', array_fill( 0, count( $root_ids ), '%d' ) ) . ' )',
				array_merge( [ $post_id, self::TRASHED_PREFIX, $value ], $root_ids )
			)
		);
		wp_cache_delete( $post_id, 'post_meta' );
		return false !== $added;
	}

	/**
	 * Marks the subpages in the Trash that were trashed with other pages as trashed
	 * with a page, unless they are already. Used when a restore brings those other
	 * pages back, so that it brings their subpages back too.
	 *
	 * @param int[] $from    IDs of the other pages.
	 * @param int   $root_id ID of the page.
	 * @return int Number of subpages marked.
	 * @throws Read_Failed When the query failed.
	 * @throws Write_Failed When the markers could not be saved.
	 */
	public static function adopt( array $from, int $root_id ): int {
		global $wpdb;

		if ( [] === $from ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The metadata API can't search by key.
		$answered = $wpdb->query(
			$wpdb->prepare(
				"SELECT DISTINCT m.post_id FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key IN ( " . implode( ', ', array_fill( 0, count( $from ), '%s' ) ) . " ) AND p.post_status = 'trash' AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} r WHERE r.post_id = m.post_id AND r.meta_key = %s )",
				array_merge( array_map( [ self::class, 'trashed_key' ], $from ), [ self::trashed_key( $root_id ) ] )
			)
		);
		$ids      = Ledger::looked_up( $answered, static fn( array $rows ): array => array_map( 'intval', array_column( $rows, 'post_id' ) ) );
		if ( [] === $ids ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The metadata API adds one row at a time.
		$added = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) SELECT post_id, %s, MIN( meta_value ) FROM {$wpdb->postmeta} WHERE post_id IN ( " . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' ) AND meta_key LIKE %s GROUP BY post_id',
				array_merge( [ self::trashed_key( $root_id ) ], $ids, [ $wpdb->esc_like( self::TRASHED_PREFIX ) . '%' ] )
			)
		);
		if ( false === $added ) {
			throw new Write_Failed( 'The markers could not be saved.' );
		}
		wp_cache_delete_multiple( $ids, 'post_meta' );
		return count( $ids );
	}

	/**
	 * Adds or removes the UNRECORDED marker of a page.
	 *
	 * @param int  $post_id    Page ID.
	 * @param bool $unrecorded Whether the page is being trashed in Settings::MODE_WARN.
	 */
	public static function set_unrecorded( int $post_id, bool $unrecorded ): void {
		if ( self::is_unrecorded( $post_id ) === $unrecorded ) {
			return;
		}
		if ( $unrecorded ) {
			self::add( $post_id, self::UNRECORDED, '1' );
		} else {
			self::remove_key( $post_id, self::UNRECORDED );
		}
	}

	/**
	 * Checks whether a page has the UNRECORDED marker. Returns false when the read
	 * failed.
	 *
	 * @param int $post_id Page ID.
	 * @return bool
	 */
	public static function is_unrecorded( int $post_id ): bool {
		return '' !== (string) get_post_meta( $post_id, self::UNRECORDED, true );
	}

	/**
	 * Returns the meta IDs of a subpage's markers for the pages it was trashed with.
	 *
	 * @param int $post_id Subpage ID.
	 * @return array<int,int> Keyed by the ID of the page.
	 * @throws Read_Failed When the query failed.
	 */
	public static function trashed_with( int $post_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_post_meta() can't tell a failed read from an empty result.
		$answered = $wpdb->query( $wpdb->prepare( "SELECT meta_id, meta_key FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s", $post_id, $wpdb->esc_like( self::TRASHED_PREFIX ) . '%' ) );

		$rows = [];
		foreach ( Ledger::looked_up( $answered, static fn( array $rows ): array => $rows ) as $row ) {
			$rows[ (int) substr( (string) $row['meta_key'], strlen( self::TRASHED_PREFIX ) ) ] = (int) $row['meta_id'];
		}
		return $rows;
	}

	/**
	 * Returns the markers with a key, oldest first.
	 *
	 * @param string $key           Marker key.
	 * @param int    $limit         Maximum number of rows.
	 * @param int    $after_meta_id Meta ID to start after.
	 * @return array<int,array{meta_id:int,post_id:int,value:string}>
	 * @throws Read_Failed When the query failed.
	 */
	public static function rows( string $key, int $limit, int $after_meta_id = 0 ): array {
		global $wpdb;

		if ( $limit < 1 ) {
			return [];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The metadata API can't search by key or page by meta ID.
		$answered = $wpdb->query(
			$wpdb->prepare(
				"SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_id > %d ORDER BY meta_id ASC LIMIT %d",
				$key,
				$after_meta_id,
				$limit
			)
		);

		$rows = [];
		foreach ( Ledger::looked_up( $answered, static fn( array $rows ): array => $rows ) as $row ) {
			$rows[] = [
				'meta_id' => (int) $row['meta_id'],
				'post_id' => (int) $row['post_id'],
				'value'   => (string) $row['meta_value'],
			];
		}
		return $rows;
	}

	/**
	 * Returns the marker of a moved subpage, followed by the markers of its later
	 * moves: those made when the page that it was moved to was trashed too. Only the
	 * first one is returned when the subpage isn't where the last move put it.
	 *
	 * @since 1.2.0
	 *
	 * @param array{meta_id:int,post_id:int,value:string} $row A row from rows().
	 * @return array<int,array{meta_id:int,post_id:int,value:string}> Oldest first.
	 * @throws Read_Failed When a query failed.
	 */
	public static function moved_again( array $row ): array {
		$parent = (int) wp_get_post_parent_id( $row['post_id'] );
		$chain  = [ $row ];
		$to     = self::decode_moved( $row['value'] )['to'];
		while ( $to > 0 && $to !== $parent ) {
			$next = self::row_of( $row['post_id'], self::moved_key( $to ) );
			if ( null === $next || $next['meta_id'] <= end( $chain )['meta_id'] ) {
				return [ $row ];
			}
			$chain[] = $next;
			$to      = self::decode_moved( $next['value'] )['to'];
		}
		return $to === $parent ? $chain : [ $row ];
	}

	/**
	 * Joins the markers of consecutive moves into one: from the first parent to the
	 * last one, with the slug that the subpage gets back.
	 *
	 * @since 1.2.0
	 *
	 * @param array<int,array{meta_id:int,post_id:int,value:string}> $chain Result of moved_again().
	 * @return array{to:int,original:string,assigned:string,time:int}
	 */
	public static function joined( array $chain ): array {
		$out = null;
		foreach ( $chain as $row ) {
			$next = self::decode_moved( $row['value'] );
			// A user changed the slug between the two moves if it isn't the assigned one.
			$out = null !== $out && $out['assigned'] === $next['original'] ? [ 'original' => $out['original'] ] + $next : $next;
		}
		return $out;
	}

	/**
	 * Returns a post's marker with a key.
	 *
	 * @param int    $post_id Subpage ID.
	 * @param string $key     Marker key.
	 * @return array{meta_id:int,post_id:int,value:string}|null
	 * @throws Read_Failed When the query failed.
	 */
	private static function row_of( int $post_id, string $key ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_post_meta() can't tell a failed read from an empty result.
		$answered = $wpdb->query( $wpdb->prepare( "SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id DESC LIMIT 1", $post_id, $key ) );
		$rows     = Ledger::looked_up( $answered, static fn( array $rows ): array => $rows );
		return [] === $rows ? null : [
			'meta_id' => (int) $rows[0]['meta_id'],
			'post_id' => $post_id,
			'value'   => (string) $rows[0]['meta_value'],
		];
	}

	/**
	 * Deletes markers.
	 *
	 * @param array<int,array{meta_id:int,post_id:int,value:string}> $rows Rows from rows().
	 */
	public static function remove( array $rows ): void {
		global $wpdb;

		if ( [] === $rows ) {
			return;
		}

		$meta_ids = array_map( static fn( array $row ): int => (int) $row['meta_id'], $rows );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The metadata API deletes one row at a time.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->postmeta} WHERE meta_id IN ( " . implode( ', ', array_fill( 0, count( $meta_ids ), '%d' ) ) . ' )',
				$meta_ids
			)
		);

		$post_ids = array_values( array_unique( array_map( static fn( array $row ): int => (int) $row['post_id'], $rows ) ) );
		wp_cache_delete_multiple( $post_ids, 'post_meta' );
	}

	/**
	 * Deletes a post's markers with a key.
	 *
	 * @param int    $post_id Subpage ID.
	 * @param string $key     Marker key.
	 */
	public static function remove_key( int $post_id, string $key ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- delete_post_meta() would clear the site's cached post queries once per subpage.
		$wpdb->delete(
			$wpdb->postmeta,
			[
				'post_id'  => $post_id,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Limited to one post by post_id.
				'meta_key' => $key,
			],
			[ '%d', '%s' ]
		);
		wp_cache_delete( $post_id, 'post_meta' );
	}

	/**
	 * Counts the markers with a key.
	 *
	 * @param string $key           Marker key.
	 * @param int    $after_meta_id Meta ID to start after.
	 * @return int
	 * @throws Read_Failed When the query failed.
	 */
	public static function tally( string $key, int $after_meta_id = 0 ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The metadata API can't count rows by key.
		$answered = $wpdb->query( $wpdb->prepare( "SELECT COUNT(*) AS markers FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_id > %d", $key, $after_meta_id ) );

		return Ledger::looked_up( $answered, static fn( array $rows ): int => (int) ( $rows[0]['markers'] ?? 0 ) );
	}

	/**
	 * Returns the highest meta ID of the markers with a key, or 0 when there are
	 * none.
	 *
	 * @param string $key Marker key.
	 * @return int
	 * @throws Read_Failed When the query failed.
	 */
	public static function last_id( string $key ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The metadata API can't find the newest row with a key.
		$answered = $wpdb->query( $wpdb->prepare( "SELECT MAX(meta_id) AS newest FROM {$wpdb->postmeta} WHERE meta_key = %s", $key ) );

		return Ledger::looked_up( $answered, static fn( array $rows ): int => (int) ( $rows[0]['newest'] ?? 0 ) );
	}

	/**
	 * Counts the markers of a root page, up to a cap.
	 *
	 * @param int $root_id Root page ID.
	 * @param int $cap     Maximum count.
	 * @return int
	 * @throws Read_Failed When the query failed.
	 */
	public static function count( int $root_id, int $cap ): int {
		return self::counts( [ $root_id ], $cap )[ $root_id ] ?? 0;
	}

	/**
	 * Counts the markers of several root pages with one query, up to a cap for
	 * each.
	 *
	 * @param int[] $root_ids Root page IDs.
	 * @param int   $cap      Maximum count per page.
	 * @return array<int,int> Counts keyed by root page ID.
	 * @throws Read_Failed When the query failed.
	 */
	public static function counts( array $root_ids, int $cap ): array {
		global $wpdb;

		$root_ids = array_values( array_unique( array_filter( array_map( 'intval', $root_ids ) ) ) );
		$counts   = array_fill_keys( $root_ids, 0 );
		if ( [] === $root_ids ) {
			return $counts;
		}
		$keys = [];
		foreach ( $root_ids as $root_id ) {
			$keys[ self::moved_key( $root_id ) ]   = $root_id;
			$keys[ self::trashed_key( $root_id ) ] = $root_id;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The metadata API can't count rows by key.
		$answered = $wpdb->query(
			$wpdb->prepare(
				"SELECT meta_key, COUNT(*) AS markers FROM {$wpdb->postmeta} WHERE meta_key IN ( " . implode( ', ', array_fill( 0, count( $keys ), '%s' ) ) . ' ) GROUP BY meta_key',
				array_keys( $keys )
			)
		);
		foreach ( Ledger::looked_up( $answered, static fn( array $rows ): array => $rows ) as $row ) {
			$root_id            = $keys[ (string) $row['meta_key'] ];
			$counts[ $root_id ] = min( max( 1, $cap ), $counts[ $root_id ] + (int) $row['markers'] );
		}
		return $counts;
	}

	/**
	 * Checks whether a post was trashed together with a parent.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function has_trashed_row( int $post_id ): bool {
		return [] !== self::trashed_keys( $post_id );
	}

	/**
	 * Returns the posts that a restore could still move back: those with a moved
	 * marker whose root page exists.
	 *
	 * @param int[] $post_ids Post IDs.
	 * @return array<int,true> Keyed by post ID.
	 * @throws Read_Failed When the query failed.
	 */
	public static function moved_among( array $post_ids ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ) ) ) );
		if ( [] === $ids ) {
			return [];
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_post_meta() can't tell a failed read from an empty result.
		$answered = $wpdb->query(
			$wpdb->prepare(
				"SELECT post_id, meta_key FROM {$wpdb->postmeta} WHERE post_id IN ( " . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' ) AND meta_key LIKE %s',
				array_merge( $ids, [ $wpdb->esc_like( self::MOVED_PREFIX ) . '%' ] )
			)
		);
		$rows     = Ledger::looked_up( $answered, static fn( array $rows ): array => $rows );

		$roots = [];
		foreach ( $rows as $row ) {
			$roots[ (int) substr( (string) $row['meta_key'], strlen( self::MOVED_PREFIX ) ) ] = true;
		}
		_prime_post_caches( array_keys( $roots ), false, false );
		$found = [];
		foreach ( $rows as $row ) {
			if ( false !== get_post_status( (int) substr( (string) $row['meta_key'], strlen( self::MOVED_PREFIX ) ) ) ) {
				$found[ (int) $row['post_id'] ] = true;
			}
		}
		return $found;
	}

	/**
	 * Deletes the markers of subpages that were trashed with their parent and have
	 * left the Trash.
	 *
	 * @param int ...$post_ids Post IDs.
	 * @return int Number of markers deleted.
	 */
	public static function clear_trashed_rows( int ...$post_ids ): int {
		global $wpdb;

		if ( [] === $post_ids ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The metadata API can't delete by key prefix.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->postmeta} WHERE post_id IN ( " . implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) ) . ' ) AND meta_key LIKE %s',
				array_merge( $post_ids, [ $wpdb->esc_like( self::TRASHED_PREFIX ) . '%' ] )
			)
		);
		wp_cache_delete_multiple( $post_ids, 'post_meta' );
		return (int) $deleted;
	}

	/**
	 * Returns the meta keys of a post's markers for the pages it was trashed with.
	 *
	 * @param int $post_id Post ID.
	 * @return string[]
	 */
	private static function trashed_keys( int $post_id ): array {
		return array_values( array_filter( array_map( 'strval', array_keys( (array) get_post_meta( $post_id ) ) ), static fn( string $key ): bool => str_starts_with( $key, self::TRASHED_PREFIX ) ) );
	}
}
