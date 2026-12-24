<?php
/**
 * Stubs of WordPress VIP's current and deprecated functions for purging a URL.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Stubs of VIP's functions.

if ( ! function_exists( 'wpvip_purge_edge_cache_for_url' ) ) {
	/**
	 * Stores a purged URL.
	 *
	 * @param string $url URL.
	 */
	function wpvip_purge_edge_cache_for_url( $url ): void {
		$GLOBALS['kiln_hierarchy_guard_purged'][] = (string) $url;
	}

	/**
	 * Stores a URL purged with the deprecated function.
	 *
	 * @param string $url URL.
	 */
	function wpcom_vip_purge_edge_cache_for_url( $url ): void {
		$GLOBALS['kiln_hierarchy_guard_purged_deprecated'][] = (string) $url;
	}
}
