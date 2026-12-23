<?php
/**
 * Runs the plugin's 404 rules with live lookups.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Redirects\Rules;
use WP_Post;
use WP_Term;

/**
 * Used to check the results that lists calculate from preloaded data.
 */
final class Live_Model {

	/**
	 * Checks whether a request for a path is a 404.
	 *
	 * @param string $path      Normalized path.
	 * @param string $post_type Post type name.
	 * @return bool
	 */
	public static function is_404( string $path, string $post_type = 'page' ): bool {
		$there = get_page_by_path( $path, OBJECT, $post_type );
		return Rules::is_404(
			Rules::route( $post_type, $path ),
			$there instanceof WP_Post ? $there : null,
			static function ( string $kind, string $slug ): bool {
				global $wpdb;
				if ( 'category' === $kind || 'tag' === $kind ) {
					return get_term_by( 'slug', $slug, 'category' === $kind ? 'category' : 'post_tag' ) instanceof WP_Term;
				}
				foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_type = %s", $slug, $kind ) ) as $id ) {
					if ( is_post_publicly_viewable( (int) $id ) ) {
						return true;
					}
				}
				return false;
			}
		);
	}
}
