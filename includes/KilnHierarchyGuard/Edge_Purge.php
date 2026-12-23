<?php
/**
 * Purges old URLs from WordPress VIP's edge cache.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard;

use KilnHierarchyGuard\Redirects\Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Purges an old URL from WordPress VIP's edge cache when its redirect changes.
 * Does nothing on other hosts.
 */
final class Edge_Purge {

	/**
	 * Maximum number of URLs purged per request. VIP allows 100 per request in
	 * total, including its own purges.
	 */
	private const LIMIT = 50;

	/**
	 * URLs already purged in this request.
	 *
	 * @var array<string,true>
	 */
	private static array $purged = [];

	/**
	 * Purges the old URL of a path, at most once per request.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @param int    $holder    ID of the post that the path belongs to, or 0 for none.
	 */
	public static function old_url( string $post_type, string $path, int $holder = 0 ): void {
		$available = function_exists( 'wpvip_purge_edge_cache_for_url' ) || function_exists( 'wpcom_vip_purge_edge_cache_for_url' );
		if ( '' === $path || ! $available || count( self::$purged ) >= self::LIMIT ) {
			return;
		}
		$url = Paths::url( $post_type, $path, Server::front( $holder ) );
		if ( '' === $url || isset( self::$purged[ $url ] ) ) {
			return;
		}
		self::$purged[ $url ] = true;
		if ( function_exists( 'wpvip_purge_edge_cache_for_url' ) ) {
			wpvip_purge_edge_cache_for_url( $url );
		} elseif ( function_exists( 'wpcom_vip_purge_edge_cache_for_url' ) ) {
			// Deprecated name of the function, for older VIP environments.
			wpcom_vip_purge_edge_cache_for_url( $url );
		}
	}
}
