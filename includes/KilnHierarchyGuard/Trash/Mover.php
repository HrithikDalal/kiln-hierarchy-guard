<?php
/**
 * Moves posts to another parent.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Trash;

use KilnHierarchyGuard\Paths;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Updates the parent directly in the database, as wp_delete_post() does, so
 * that save hooks don't run and the modified date is kept.
 */
final class Mover {

	/**
	 * Moves a post, with a slug that is unique under the new parent.
	 *
	 * @param int    $post_id        Post ID.
	 * @param int    $new_parent_id  ID of the new parent, 0 for the top level.
	 * @param string $preferred_slug Slug to use instead of the current one, if it is free.
	 * @param string $reserved_slug  Slug that must not be used under the new parent.
	 * @return array{moved:bool,old_path:string,old_slug:string,slug:string,renamed:bool,recordable:bool}
	 */
	public function move( int $post_id, int $new_parent_id, string $preferred_slug = '', string $reserved_slug = '' ): array {
		$plan = $this->plan( $post_id, $new_parent_id, $preferred_slug, $reserved_slug );
		if ( null === $plan ) {
			return [
				'moved'      => false,
				'old_path'   => '',
				'old_slug'   => '',
				'slug'       => '',
				'renamed'    => false,
				'recordable' => false,
			];
		}
		return array_merge( [ 'moved' => $this->apply( $post_id, $new_parent_id, $plan['slug'] ) ], $plan );
	}

	/**
	 * Returns the old path and slug of a post and its slug under a new parent,
	 * without changing anything.
	 *
	 * @param int    $post_id        Post ID.
	 * @param int    $new_parent_id  ID of the new parent, 0 for the top level.
	 * @param string $preferred_slug Slug to use instead of the current one, if it is free.
	 * @param string $reserved_slug  Slug that must not be used under the new parent.
	 * @return array{old_path:string,old_slug:string,slug:string,renamed:bool,recordable:bool}|null Null when the post doesn't exist.
	 */
	public function plan( int $post_id, int $new_parent_id, string $preferred_slug = '', string $reserved_slug = '' ): ?array {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return null;
		}

		$old_slug = (string) $post->post_name;
		$slug     = '' !== $preferred_slug ? $preferred_slug : $old_slug;
		if ( '' !== $slug ) {
			// Core doesn't make the slugs of drafts and pending posts unique, but a duplicate path can hide a published page.
			$status  = in_array( $post->post_status, [ 'draft', 'pending' ], true ) ? 'publish' : (string) $post->post_status;
			$reserve = static function ( $is_bad, $candidate, $post_type, $post_parent ) use ( $reserved_slug, $new_parent_id ) {
				return (bool) $is_bad || ( '' !== $reserved_slug && (int) $post_parent === $new_parent_id && $candidate === $reserved_slug );
			};
			add_filter( 'wp_unique_post_slug_is_bad_hierarchical_slug', $reserve, 10, 4 );
			try {
				$slug = wp_unique_post_slug( $slug, $post_id, $status, (string) $post->post_type, $new_parent_id );
			} finally {
				remove_filter( 'wp_unique_post_slug_is_bad_hierarchical_slug', $reserve, 10 );
			}
		}

		return [
			'old_path'   => Paths::untrashed_uri( $post ),
			'old_slug'   => $old_slug,
			'slug'       => $slug,
			'renamed'    => $slug !== $old_slug,
			'recordable' => Paths::is_recordable( $post ),
		];
	}

	/**
	 * Moves a post to a new parent with the slug from plan().
	 *
	 * @param int    $post_id       Post ID.
	 * @param int    $new_parent_id ID of the new parent, 0 for the top level.
	 * @param string $slug          Slug under the new parent.
	 * @return bool Whether the update succeeded.
	 */
	public function apply( int $post_id, int $new_parent_id, string $slug ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- wp_update_post() would run all save hooks for each subpage; wp_delete_post() moves subpages the same way.
		$updated = $wpdb->update(
			$wpdb->posts,
			[
				'post_parent' => $new_parent_id,
				'post_name'   => $slug,
			],
			[ 'ID' => $post_id ]
		);
		if ( false === $updated ) {
			self::report( $post_id );
		}
		clean_post_cache( $post_id );

		return false !== $updated;
	}

	/**
	 * Returns a post's parent from the database, without using the cache.
	 *
	 * @param int $post_id Post ID.
	 * @return int ID of the parent, or 0 for the top level or a missing post.
	 */
	public function parent_of( int $post_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_post() can return a cached post from before the update.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_parent FROM {$wpdb->posts} WHERE ID = %d", $post_id ) );
	}

	/**
	 * Changes the parent of a trashed post and keeps its slug.
	 *
	 * @param int $post_id       Post ID.
	 * @param int $new_parent_id ID of the new parent.
	 * @return bool Whether the update succeeded.
	 */
	public function reparent( int $post_id, int $new_parent_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- wp_update_post() would run all save hooks for each subpage; wp_delete_post() moves subpages the same way.
		$updated = $wpdb->update( $wpdb->posts, [ 'post_parent' => $new_parent_id ], [ 'ID' => $post_id ] );
		if ( false === $updated ) {
			self::report( $post_id );
		}
		clean_post_cache( $post_id );

		return false !== $updated;
	}

	/**
	 * Reports a failed update under WP_DEBUG.
	 *
	 * @param int $post_id Post ID.
	 */
	private static function report( int $post_id ): void {
		global $wpdb;

		wp_trigger_error(
			__METHOD__,
			sprintf(
				/* translators: 1: post ID, 2: the database's error message. */
				__( 'Post %1$d could not be moved: %2$s', 'kiln-hierarchy-guard' ),
				$post_id,
				$wpdb->last_error
			)
		);
	}
}
