<?php
/**
 * One read of the database, told apart from a failed one.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one rule for whether a read failed: $wpdb->query() answers false.
 * Every failure does, the ones the database names in $wpdb->last_error and
 * the ones it doesn't, as a connection gone away that core can't make
 * again once template_redirect has begun, or a connection never made.
 * $wpdb->get_results() answers an empty list for all of them, the same as
 * for no rows.
 */
final class Database_Read {

	/**
	 * The rows the SELECT just run returned, each an array by column, or
	 * null when it failed. The caller runs it as
	 * $wpdb->query( $wpdb->prepare( … ) ) and passes what query() answered.
	 *
	 * @param int|bool $answered What $wpdb->query() answered.
	 * @return array<int,array<string,string|null>>|null
	 */
	public static function rows( $answered ): ?array {
		global $wpdb;

		if ( false === $answered ) {
			return null;
		}
		return array_map( 'get_object_vars', (array) $wpdb->last_result );
	}
}
