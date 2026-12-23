<?php
/**
 * Stub of Yoast SEO's main function.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

if ( ! function_exists( 'YoastSEO' ) ) {
	/**
	 * Returns an object with the container stub in its classes property.
	 *
	 * @return object
	 */
	function YoastSEO(): object { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound,WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid -- Yoast's function name.
		static $main = null;
		if ( null === $main ) {
			$main = (object) [ 'classes' => new KilnHierarchyGuard\Tests\Yoast_Container() ];
		}
		return $main;
	}
}
