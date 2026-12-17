<?php
/**
 * Deletes a post as WordPress does while the plugin is inactive.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

/**
 * For test cases about what a deletion the plugin never saw leaves behind.
 */
trait Inactive_Plugin {

	/**
	 * Deletes a post for good with none of the plugin's callbacks hooked,
	 * then hooks them back exactly as they were.
	 *
	 * @param int $post_id Post ID.
	 */
	private function delete_for_good_while_inactive( int $post_id ): void {
		global $wp_filter;
		$saved = [];
		foreach ( $wp_filter as $name => $hook ) {
			$saved[ $name ] = clone $hook;
		}
		foreach ( $wp_filter as $name => $hook ) {
			foreach ( $hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$owner = self::callback_class( $callback['function'] );
					if ( str_starts_with( $owner, 'KilnHierarchyGuard\\' ) && ! str_starts_with( $owner, 'KilnHierarchyGuard\\Tests\\' ) ) {
						remove_filter( $name, $callback['function'], $priority );
					}
				}
			}
		}
		try {
			wp_delete_post( $post_id, true );
		} finally {
			foreach ( $saved as $name => $hook ) {
				$wp_filter[ $name ] = $hook; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Puts back the hooks taken off above.
			}
		}
	}

	/**
	 * The class a hooked callback belongs to, or the function's name; '' for
	 * a closure.
	 *
	 * @param mixed $callback A hooked callback.
	 */
	private static function callback_class( $callback ): string {
		if ( is_array( $callback ) ) {
			return is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
		}
		return is_string( $callback ) ? $callback : '';
	}
}
