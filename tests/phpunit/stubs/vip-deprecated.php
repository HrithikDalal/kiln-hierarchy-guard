<?php
/**
 * Stub of WordPress VIP's deprecated function for purging a URL, for platforms
 * without the current one.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Stub of VIP's function.

if ( ! function_exists( 'wpcom_vip_purge_edge_cache_for_url' ) ) {
	/**
	 * Stores a purged URL.
	 *
	 * @param string $url URL.
	 */
	function wpcom_vip_purge_edge_cache_for_url( $url ): void {
		$GLOBALS['kiln_hierarchy_guard_purged_deprecated'][] = (string) $url;
	}
}
