<?php
/**
 * Moves a post under a new parent.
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
 * Re-parents the way wp_delete_post() does: a direct update, so content is not
 * re-filtered and the modified date stays, then a cache clear. The slug is
 * made unique under the new parent first.
 */
final class Mover {

	/**
	 * Moves a post and makes its slug unique under the new parent.
	 *
	 * @param int    $post_id        Post to move.
	 * @param int    $new_parent_id  New parent, 0 for top level.
	 * @param string $preferred_slug Slug to try instead of the current one, such as the one it had before an earlier move.
	 * @param string $reserved_slug  A slug the move must not take under the new parent, such as the one a trashed parent will reclaim.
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
	 * What moving a post would do, before anything is written: its old path
	 * and slug, and the slug it takes, unique under the new parent.
	 *
	 * @param int    $post_id        Post to move.
	 * @param int    $new_parent_id  New parent, 0 for top level.
	 * @param string $preferred_slug Slug to try instead of the current one.
	 * @param string $reserved_slug  A slug the move must not take under the new parent.
	 * @return array{old_path:string,old_slug:string,slug:string,renamed:bool,recordable:bool}|null Null when there is no such post.
	 */
	public function plan( int $post_id, int $new_parent_id, string $preferred_slug = '', string $reserved_slug = '' ): ?array {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return null;
		}

		$old_slug = (string) $post->post_name;
		$slug     = '' !== $preferred_slug ? $preferred_slug : $old_slug;
		if ( '' !== $slug ) {
			// Core skips the uniqueness check for drafts and pending posts. A duplicate
			// path would let an older draft hide a published page from visitors.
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
	 * Moves a post with the slug plan() gave it.
	 *
	 * @param int    $post_id       Post to move.
	 * @param int    $new_parent_id New parent, 0 for top level.
	 * @param string $slug          Its slug under the new parent.
	 * @return bool Whether the update ran.
	 */
	public function apply( int $post_id, int $new_parent_id, string $slug ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- wp_update_post() would run every save hook for each subpage; wp_delete_post() moves subpages the same way. The post cache is cleared next.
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
	 * A post's parent as the database holds it, past any cache: after an
	 * update whose cache clear threw, or ran while invalidation was
	 * suspended.
	 *
	 * @param int $post_id Post.
	 * @return int The parent, 0 for top level or no such post.
	 */
	public function parent_of( int $post_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_post() may answer from a cache that does not hold the update yet.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_parent FROM {$wpdb->posts} WHERE ID = %d", $post_id ) );
	}

	/**
	 * Changes only the parent, for a post that sits in the trash.
	 *
	 * @param int $post_id       Post to move.
	 * @param int $new_parent_id New parent.
	 * @return bool Whether the update ran.
	 */
	public function reparent( int $post_id, int $new_parent_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- wp_update_post() would run every save hook for each subpage; wp_delete_post() moves subpages the same way. The post cache is cleared next.
		$updated = $wpdb->update( $wpdb->posts, [ 'post_parent' => $new_parent_id ], [ 'ID' => $post_id ] );
		if ( false === $updated ) {
			self::report( $post_id );
		}
		clean_post_cache( $post_id );

		return false !== $updated;
	}

	/**
	 * Reports under WP_DEBUG a move the database refused, with its error;
	 * the caller counts the post as left where it is.
	 *
	 * @param int $post_id Post that did not move.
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
