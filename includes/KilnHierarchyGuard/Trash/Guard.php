<?php
/**
 * Tracks the posts that the plugin is trashing or restoring.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Trash;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps the plugin's hooks from handling its own trash and restore calls. Only
 * the given post IDs are covered, so calls by other plugins in the same request
 * are still handled.
 */
final class Guard {

	/**
	 * Number of nested runs covering each post, keyed by post ID.
	 *
	 * @var array<int,int>
	 */
	private static array $covered = [];

	/**
	 * Runs a callback while the given posts are covered.
	 *
	 * @param int[]    $ids      IDs of the posts that the callback changes.
	 * @param callable $callback Callback to run.
	 * @return mixed The callback's return value.
	 */
	public static function run( array $ids, callable $callback ) {
		$ids = array_map( 'intval', $ids );
		foreach ( $ids as $id ) {
			self::$covered[ $id ] = ( self::$covered[ $id ] ?? 0 ) + 1;
		}
		try {
			return $callback();
		} finally {
			foreach ( $ids as $id ) {
				if ( --self::$covered[ $id ] <= 0 ) {
					unset( self::$covered[ $id ] );
				}
			}
		}
	}

	/**
	 * Checks whether the plugin is trashing or restoring a post.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function covers( int $post_id ): bool {
		return isset( self::$covered[ $post_id ] );
	}
}
