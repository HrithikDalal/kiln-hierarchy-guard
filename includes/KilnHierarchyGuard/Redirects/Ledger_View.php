<?php
/**
 * Interface for the data that the redirect rules read.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Redirects;

use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Provides the data for Rules::resolve(). Live_View reads it for each request,
 * and Prefetched_View reads it in advance for many paths.
 */
interface Ledger_View {

	/**
	 * Returns the post that a path belonged to: the newest one that isn't in the
	 * Trash, or else the root list.
	 *
	 * @param string $post_type Post type name.
	 * @param string $prefix    Normalized path.
	 * @return int|null Post ID, Rules::ROOT for a path in the root list, or null for none.
	 */
	public function find( string $post_type, string $prefix ): ?int;

	/**
	 * Returns the custom URL and status code of a record.
	 *
	 * @param string $post_type Post type name.
	 * @param string $prefix    Normalized path.
	 * @param int    $hit       Result of find().
	 * @return array{url:string,code:int}|null
	 */
	public function target( string $post_type, string $prefix, int $hit ): ?array;

	/**
	 * Checks whether a path is recorded on a trashed post.
	 *
	 * @param string $post_type Post type name.
	 * @param string $prefix    Normalized path.
	 * @return bool
	 */
	public function held_in_trash( string $post_type, string $prefix ): bool;

	/**
	 * Returns the trashed posts that a path is recorded on.
	 *
	 * @param string $post_type Post type name.
	 * @param string $prefix    Normalized path.
	 * @return int[]
	 */
	public function trashed_holders( string $post_type, string $prefix ): array;

	/**
	 * Checks whether the newest record of a path belongs to a trashed post.
	 *
	 * @param string $post_type Post type name.
	 * @param string $prefix    Normalized path.
	 * @return bool
	 */
	public function newest_in_trash( string $post_type, string $prefix ): bool;

	/**
	 * Returns a post, or null if it doesn't exist.
	 *
	 * @param int $id Post ID.
	 * @return WP_Post|null
	 */
	public function post( int $id ): ?WP_Post;

	/**
	 * Returns a post's path.
	 *
	 * @param WP_Post $post The post.
	 * @return string
	 */
	public function uri( WP_Post $post ): string;

	/**
	 * Returns the post of the given type at a path, as get_page_by_path() finds it.
	 *
	 * @param string $candidate Normalized path.
	 * @param string $post_type Post type name.
	 * @return WP_Post|null
	 */
	public function page_by_path( string $candidate, string $post_type ): ?WP_Post;
}
