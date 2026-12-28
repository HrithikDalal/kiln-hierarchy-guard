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
 * Tells a failed query from an empty result. $wpdb->get_results() returns an
 * empty array in both cases.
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
	 * Registers the filter that SQLite needs.
	 */
	public static function register(): void {
		if ( is_a( $GLOBALS['wpdb'], 'WP_SQLite_DB' ) ) {
			add_filter( 'query', [ self::class, 'for_sqlite' ] );
		}
	}

	/**
	 * Filter callback: replaces STRAIGHT_JOIN, which SQLite doesn't have, with JOIN in
	 * the plugin's queries on post meta.
	 *
	 * @param mixed $query Query.
	 * @return mixed
	 */
	public static function for_sqlite( $query ) {
		return is_string( $query ) ? preg_replace( '/^(SELECT pm\.[^\'"]*) STRAIGHT_JOIN /', '$1 JOIN ', $query ) ?? $query : $query;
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
