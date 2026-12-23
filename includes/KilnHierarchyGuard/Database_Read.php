<?php
/**
 * Reads database rows and detects failed queries.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Returns the rows of a query, or null when it failed. $wpdb->get_results()
 * returns an empty array in both cases.
 */
final class Database_Read {

	/**
	 * Returns the rows of the SELECT that was just run with $wpdb->query().
	 *
	 * @param int|bool $answered Return value of $wpdb->query().
	 * @return array<int,array<string,string|null>>|null Rows as arrays keyed by column, or null when the query failed.
	 */
	public static function rows( $answered ): ?array {
		global $wpdb;

		if ( false === $answered ) {
			return null;
		}
		return array_map( 'get_object_vars', (array) $wpdb->last_result );
	}

	/**
	 * Returns the result of a read, which is repeated once if it fails.
	 *
	 * @param callable $read      The read. Throws Read_Failed when it fails.
	 * @param mixed    $otherwise Result when both reads failed.
	 * @return mixed
	 */
	public static function twice( callable $read, $otherwise ) {
		for ( $i = 0; $i < 2; $i++ ) {
			try {
				return $read();
			} catch ( Read_Failed ) {
				continue;
			}
		}
		return $otherwise;
	}
}
