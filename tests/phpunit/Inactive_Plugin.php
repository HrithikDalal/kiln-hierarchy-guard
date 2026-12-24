<?php
/**
 * Deletes posts while the plugin's hooks are removed.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

/**
 * For tests of data that remains when a post is deleted while the plugin is
 * inactive.
 */
trait Inactive_Plugin {

	/**
	 * Permanently deletes a post without the plugin's callbacks, and restores them
	 * afterwards.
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
				$wp_filter[ $name ] = $hook;
			}
		}
	}

	/**
	 * Returns the class or function name of a callback, or an empty string for a
	 * closure.
	 *
	 * @param mixed $callback Callback.
	 * @return string
	 */
	private static function callback_class( $callback ): string {
		if ( is_array( $callback ) ) {
			return is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
		}
		return is_string( $callback ) ? $callback : '';
	}
}
