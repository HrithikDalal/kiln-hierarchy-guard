<?php
/**
 * Purges old URLs from WordPress VIP's edge cache.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Asks WordPress VIP's edge to forget an old URL whose redirect changed.
 * VIP's edge keeps a 301 for 30 minutes and a 302 for a minute whatever the
 * response's headers say, and a purge clears that exact URL only: URLs
 * under it keep a cached redirect until it expires. Entries a page's
 * permanent deletion takes with it are not purged: the edge keeps their
 * redirect to a URL that is gone until it expires. Off VIP it does nothing.
 */
final class Edge_Purge {

	/**
	 * Most old URLs one request asks VIP's edge to purge. VIP purges at most
	 * 100 a request and drops the rest, its own purges included.
	 */
	private const LIMIT = 50;

	/**
	 * Old URLs this request asked VIP's edge to purge: the limit is VIP's,
	 * per request, so the count lives as long as the request.
	 *
	 * @var array<string,true>
	 */
	private static array $purged = [];

	/**
	 * Purges the old URL of a path, once a request, up to LIMIT URLs: the
	 * URL core builds for a post of that type at that path (Paths::url()),
	 * where visitors reach it. A type with no such URL has nothing to purge.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 */
	public static function old_url( string $post_type, string $path ): void {
		$available = function_exists( 'wpvip_purge_edge_cache_for_url' ) || function_exists( 'wpcom_vip_purge_edge_cache_for_url' );
		if ( '' === $path || ! $available || count( self::$purged ) >= self::LIMIT ) {
			return;
		}
		$url = Paths::url( $post_type, $path );
		if ( '' === $url || isset( self::$purged[ $url ] ) ) {
			return;
		}
		self::$purged[ $url ] = true;
		if ( function_exists( 'wpvip_purge_edge_cache_for_url' ) ) {
			wpvip_purge_edge_cache_for_url( $url );
		} elseif ( function_exists( 'wpcom_vip_purge_edge_cache_for_url' ) ) {
			// The name VIP deprecated, on an older platform.
			wpcom_vip_purge_edge_cache_for_url( $url );
		}
	}
}
