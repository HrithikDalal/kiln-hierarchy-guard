<?php
/**
 * Keeps the paths that subpages had below trashed and deleted pages.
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
 * When a page is trashed or deleted, only its own path is recorded, on the page
 * that its subpages move under. This class also stores the path that each moved
 * subpage had, for the CSV file of all redirects. Nothing else reads it. The
 * paths are left out of WXR exports. A failed read or write is only reported.
 */
final class Former_Paths {

	/**
	 * Prefix of the meta keys with a former path of the page itself.
	 */
	public const PREFIX = Meta_Guard::PREFIX . 'former_';

	/**
	 * Prefix of the meta keys with a recorded path that belonged to a trashed or
	 * deleted page below this page.
	 */
	public const BELOW = Meta_Guard::PREFIX . 'below_';

	/**
	 * Maximum number of paths of a trashed or deleted page that its subpages keep.
	 */
	private const PATHS = 10;

	/**
	 * Number of rows added per query.
	 */
	private const ROWS = 200;

	/**
	 * Returns the meta key of a path.
	 *
	 * @param string $prefix    PREFIX or BELOW.
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return string
	 */
	public static function key( string $prefix, string $post_type, string $path ): string {
		return $prefix . Ledger::hash( $post_type, $path );
	}

	/**
	 * Returns the newest paths of a page that is trashed or deleted.
	 *
	 * @param int      $post_id Post ID.
	 * @param string[] $own     Its path before the trash, or an empty array when it isn't recorded.
	 * @return string[] Normalized paths. Only its own path when the others could not be read.
	 */
	public static function newest( int $post_id, array $own ): array {
		if ( ! Paths::pretty() ) {
			return [];
		}
		$earlier = [];
		try {
			$earlier = array_filter( self::of( [ $post_id ] ), static fn( array $path ): bool => ! $path['below'] );
		} catch ( Read_Failed $e ) {
			Option_Writer::report( __METHOD__, $e );
		}
		$paths = array_filter( [ ...$own, ...array_column( $earlier, 'path' ) ], static fn( string $path ): bool => '' !== $path && ! Paths::has_trashed_segment( $path ) );
		return array_slice( array_unique( $paths ), 0, self::PATHS );
	}

	/**
	 * Stores the paths that subpages had below a page.
	 *
	 * @param array<int,string> $slugs     Slugs of the subpages below the page, by post ID.
	 * @param string            $post_type Post type name.
	 * @param string[]          $paths     Result of newest() for the page.
	 */
	public static function add( array $slugs, string $post_type, array $paths ): void {
		$rows = [];
		foreach ( array_filter( $slugs, 'strlen' ) as $id => $slug ) {
			foreach ( $paths as $path ) {
				$rows[] = [ $id, self::key( self::PREFIX, $post_type, "{$path}/{$slug}" ), "{$path}/{$slug}" ];
			}
		}
		self::insert( $rows );
	}

	/**
	 * Stores the paths of the direct subpages of a page that is about to be deleted.
	 *
	 * @param WP_Post  $page The page.
	 * @param string[] $own  Its path, or an empty array when it isn't recorded.
	 */
	public static function add_below_deleted( WP_Post $page, array $own ): void {
		$paths = self::newest( (int) $page->ID, $own );
		if ( [] === $paths ) {
			return;
		}
		try {
			$children = Subtree::children_in_any_status( (int) $page->ID, (string) $page->post_type, Subtree::count_cap() );
		} catch ( Read_Failed $e ) {
			Option_Writer::report( __METHOD__, $e );
			return;
		}
		_prime_post_caches( $children, false, true );
		$slugs = [];
		foreach ( array_filter( array_map( 'get_post', $children ) ) as $child ) {
			$slugs[ (int) $child->ID ] = '' !== $child->post_name ? basename( Paths::untrashed_uri( $child ) ) : '';
		}
		self::add( $slugs, (string) $page->post_type, $paths );
	}

	/**
	 * Stores that a recorded path belonged to a page below another page.
	 *
	 * @param int    $post_id   ID of the page that the path is recorded on.
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 */
	public static function add_mark( int $post_id, string $post_type, string $path ): void {
		self::insert( [ [ $post_id, self::key( self::BELOW, $post_type, $path ), $path ] ] );
	}

	/**
	 * Returns the recorded and former paths of pages, newest first.
	 *
	 * @param int[] $ids Post IDs.
	 * @return array<int,array{type:string,path:string,holder:int,below:bool}> `below` is true for a path that only a page below the holder had.
	 * @throws Read_Failed When the query failed.
	 */
	public static function of( array $ids ): array {
		global $wpdb;

		if ( [] === $ids ) {
			return [];
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The metadata API can't search by key prefix, and get_post_meta() can't tell a failed read from an empty result.
		$answered = $wpdb->query(
			$wpdb->prepare(
				"SELECT pm.post_id, pm.meta_key, pm.meta_value, p.post_type FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.post_id IN ( " . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' ) AND pm.meta_key LIKE %s ORDER BY pm.meta_id DESC',
				array_merge( $ids, [ $wpdb->esc_like( Meta_Guard::PREFIX ) . '%' ] )
			)
		);
		$found    = [];
		$below    = [];
		$former   = [];
		foreach ( Ledger::looked_up( $answered, static fn( array $rows ): array => $rows ) as $row ) {
			$type = (string) $row['post_type'];
			$path = Paths::normalize( (string) $row['meta_value'] );
			$at   = $row['post_id'] . ':' . $path;
			$key  = (string) $row['meta_key'];
			$own  = self::key( self::PREFIX, $type, $path ) === $key;
			if ( '' !== $path && ( $own || Ledger::key( $type, $path ) === $key ) ) {
				$found[ $at ] ??= [
					'type'   => $type,
					'path'   => $path,
					'holder' => (int) $row['post_id'],
				];
				if ( $own ) {
					$former[ $at ] = true;
				}
			} elseif ( self::key( self::BELOW, $type, $path ) === $key ) {
				$below[ $at ] = true;
			}
		}
		return array_map( static fn( string $at ): array => $found[ $at ] + [ 'below' => isset( $below[ $at ] ) && ! isset( $former[ $at ] ) ], array_keys( $found ) );
	}

	/**
	 * Adds rows, except those that exist. A failed query is only reported.
	 *
	 * @param array<int,array{0:int,1:string,2:string}> $rows Post ID, meta key and path.
	 */
	private static function insert( array $rows ): void {
		global $wpdb;

		if ( [] === $rows ) {
			return;
		}
		update_postmeta_cache( array_unique( array_column( $rows, 0 ) ) );
		$rows = array_filter( $rows, static fn( array $row ): bool => ! metadata_exists( 'post', $row[0], $row[1] ) );
		foreach ( array_chunk( $rows, self::ROWS ) as $chunk ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- add_post_meta() adds one row at a time.
			$added = $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES " . implode( ', ', array_fill( 0, count( $chunk ), '( ' . implode( ', ', array_fill( 0, 3, '%s' ) ) . ' )' ) ),
					array_merge( ...$chunk )
				)
			);
			wp_cache_delete_multiple( array_unique( array_column( $chunk, 0 ) ), 'post_meta' );
			if ( false === $added ) {
				Option_Writer::report( __METHOD__, new Write_Failed( 'The former paths could not be saved.' ) );
			}
		}
	}
}
