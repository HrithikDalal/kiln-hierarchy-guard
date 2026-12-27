<?php
/**
 * Keeps the paths that subpages had below trashed and deleted pages.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard;

use KilnHierarchyGuard\Trash\Markers;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * When a page is trashed or deleted, only its own path is recorded, on the page
 * that its subpages move under. This class also stores the path that each moved
 * subpage had, for the CSV file of all redirects. Nothing else reads it. The
 * paths are left out of WXR exports.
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
	 * Stores the paths of the subpages of a page that is trashed or about to be
	 * deleted: below its current path and below each path that it had before.
	 *
	 * @param WP_Post  $page     The page.
	 * @param string[] $own      Its path before the trash, or an empty array when it isn't recorded.
	 * @param int[]    $children IDs of the subpages.
	 * @param string[] $slugs    Slugs that they had below the page, by post ID, if not the current ones.
	 * @throws Read_Failed When the paths of the page could not be read.
	 * @throws Write_Failed When a path could not be saved.
	 */
	public static function store( WP_Post $page, array $own, array $children, array $slugs = [] ): void {
		if ( [] === $children || ! Paths::pretty() ) {
			return;
		}
		foreach ( self::of( [ (int) $page->ID ] ) as $path ) {
			if ( ! $path['below'] ) {
				$own[] = $path['path'];
			}
		}
		$own = array_filter( array_unique( $own ), static fn( string $path ): bool => '' !== $path && ! Paths::has_trashed_segment( $path ) );

		_prime_post_caches( $children, false, true );
		$rows = [];
		foreach ( array_filter( array_map( 'get_post', $children ) ) as $child ) {
			$slug = $slugs[ $child->ID ] ?? ( '' !== $child->post_name ? basename( Paths::untrashed_uri( $child ) ) : '' );
			foreach ( '' !== $slug ? $own : [] as $path ) {
				$rows[] = [ (int) $child->ID, self::key( self::PREFIX, (string) $page->post_type, "{$path}/{$slug}" ), "{$path}/{$slug}" ];
			}
		}
		self::insert( $rows );
	}

	/**
	 * Stores that a recorded path belonged to a page below another page.
	 *
	 * @param int    $post_id   ID of the page that the path is recorded on.
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @throws Write_Failed When it could not be saved.
	 */
	public static function store_below( int $post_id, string $post_type, string $path ): void {
		self::insert( [ [ $post_id, self::key( self::BELOW, $post_type, $path ), $path ] ] );
	}

	/**
	 * Adds the paths of subpages that were moved by a version without this class, as
	 * long as the page that they were below is in the Trash.
	 *
	 * @throws Read_Failed When a read failed.
	 * @throws Write_Failed When a path could not be saved.
	 */
	public static function store_marked(): void {
		$pages = array_filter( array_map( 'get_post', Markers::moved_roots() ) );
		// store() needs these of all pages.
		foreach ( $pages as $page ) {
			$aliases = get_post_meta( $page->ID, Markers::ALIASES, true );
			foreach ( is_array( $aliases ) ? $aliases : [] as $alias ) {
				if ( (int) $alias['to'] > 0 ) {
					self::store_below( (int) $alias['to'], (string) $page->post_type, (string) $alias['path'] );
				}
			}
		}
		foreach ( $pages as $page ) {
			$slugs = array_map( static fn( string $value ): string => Markers::decode_moved( $value )['original'], array_column( Markers::rows( Markers::moved_key( (int) $page->ID ), PHP_INT_MAX ), 'value', 'post_id' ) );
			self::store( $page, [ Paths::untrashed_uri( $page ) ], array_keys( $slugs ), $slugs );
		}
	}

	/**
	 * Returns the recorded and former paths of pages, newest first.
	 *
	 * @param int[] $ids Post IDs.
	 * @return array<int,array{type:string,path:string,holder:int,below:bool}> `below` is true for the path of a page that was below the holder.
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
				"SELECT pm.post_id, pm.meta_key, pm.meta_value, p.post_type FROM {$wpdb->postmeta} pm STRAIGHT_JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.post_id IN ( " . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' ) AND pm.meta_key LIKE %s ORDER BY pm.meta_id DESC',
				array_merge( $ids, [ $wpdb->esc_like( Meta_Guard::PREFIX ) . '%' ] )
			)
		);
		$found    = [];
		$below    = [];
		foreach ( Ledger::looked_up( $answered, static fn( array $rows ): array => $rows ) as $row ) {
			$type = (string) $row['post_type'];
			$path = Paths::normalize( (string) $row['meta_value'] );
			$at   = $row['post_id'] . ':' . $path;
			$key  = (string) $row['meta_key'];
			if ( '' !== $path && in_array( $key, [ Ledger::key( $type, $path ), self::key( self::PREFIX, $type, $path ) ], true ) ) {
				$found[ $at ] ??= [
					'type'   => $type,
					'path'   => $path,
					'holder' => (int) $row['post_id'],
				];
			} elseif ( self::key( self::BELOW, $type, $path ) === $key ) {
				$below[ $at ] = true;
			}
		}
		return array_map( static fn( string $at ): array => $found[ $at ] + [ 'below' => isset( $below[ $at ] ) ], array_keys( $found ) );
	}

	/**
	 * Adds rows, except those that exist.
	 *
	 * @param array<int,array{0:int,1:string,2:string}> $rows Post ID, meta key and path.
	 * @throws Write_Failed When a row could not be saved.
	 */
	private static function insert( array $rows ): void {
		foreach ( array_filter( $rows, static fn( array $row ): bool => ! metadata_exists( 'post', $row[0], $row[1] ) ) as $row ) {
			if ( ! Markers::add( ...$row ) ) {
				throw new Write_Failed( 'A former path could not be saved.' );
			}
		}
	}
}
