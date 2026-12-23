<?php
/**
 * Moves posts to another parent.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Trash;

use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Meta_Guard;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Read_Failed;
use KilnHierarchyGuard\Subtree;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Updates the parent directly in the database, as wp_delete_post() does, so
 * that save hooks don't run and the modified date is kept. A post whose parent
 * or slug was changed after it was read is left as it is.
 */
final class Mover {

	/**
	 * Moves a post, with a slug that is unique under the new parent.
	 *
	 * @param int    $post_id        Post ID.
	 * @param int    $new_parent_id  ID of the new parent, 0 for the top level.
	 * @param string $preferred_slug Slug to use instead of the current one, if it is free.
	 * @param string $reserved_slug  Slug that must not be used under the new parent.
	 * @return array{moved:bool|null,old_parent:int,old_path:string,old_slug:string,slug:string,renamed:bool,recordable:bool} `moved` is the result of apply(), or false when the post doesn't exist.
	 */
	public function move( int $post_id, int $new_parent_id, string $preferred_slug = '', string $reserved_slug = '' ): array {
		$plan = $this->plan( $post_id, $new_parent_id, $preferred_slug, $reserved_slug );
		if ( null === $plan ) {
			return [
				'moved'      => false,
				'old_parent' => 0,
				'old_path'   => '',
				'old_slug'   => '',
				'slug'       => '',
				'renamed'    => false,
				'recordable' => false,
			];
		}
		return array_merge( [ 'moved' => $this->apply( $post_id, $new_parent_id, $plan ) ], $plan );
	}

	/**
	 * Returns the old parent, path and slug of a post and its slug under a new
	 * parent, without changing anything.
	 *
	 * @param int    $post_id        Post ID.
	 * @param int    $new_parent_id  ID of the new parent, 0 for the top level.
	 * @param string $preferred_slug Slug to use instead of the current one, if it is free.
	 * @param string $reserved_slug  Slug that must not be used under the new parent.
	 * @return array{old_parent:int,old_path:string,old_slug:string,slug:string,renamed:bool,recordable:bool}|null Null when the post doesn't exist.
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
				if ( $slug === $reserved_slug ) {
					// Core only applies the filter to the slug it starts with, not to those with a number added.
					$slug = wp_unique_post_slug( $slug, $post_id, $status, (string) $post->post_type, $new_parent_id );
				}
			} finally {
				remove_filter( 'wp_unique_post_slug_is_bad_hierarchical_slug', $reserve, 10 );
			}
		}

		return [
			'old_parent' => (int) $post->post_parent,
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
	 * @param int                                              $post_id       Post ID.
	 * @param int                                              $new_parent_id ID of the new parent, 0 for the top level.
	 * @param array{old_parent:int,old_slug:string,slug:string} $plan          Result of plan().
	 * @return bool|null Whether the update succeeded, or null when the post's parent or slug was changed since plan() read it.
	 * @throws Read_Failed When it can't be checked whether the post was moved.
	 */
	public function apply( int $post_id, int $new_parent_id, array $plan ): ?bool {
		return self::update(
			$post_id,
			[
				'post_parent' => $new_parent_id,
				'post_name'   => $plan['slug'],
			],
			[
				'post_parent' => $plan['old_parent'],
				'post_name'   => $plan['old_slug'],
			]
		);
	}

	/**
	 * Returns a post's parent from the database, without using the cache.
	 *
	 * @param int $post_id Post ID.
	 * @return int|null ID of the parent, 0 for the top level or a missing post, or null when the read failed.
	 */
	public function parent_of( int $post_id ): ?int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_post() can return a cached post from before the update.
		$answered = $wpdb->query( $wpdb->prepare( "SELECT post_parent FROM {$wpdb->posts} WHERE ID = %d", $post_id ) );
		return Ledger::checked( $answered, static fn( array $rows ): int => (int) ( $rows[0]['post_parent'] ?? 0 ) );
	}

	/**
	 * Changes the parent of a trashed post and keeps its slug.
	 *
	 * @param int $post_id       Post ID.
	 * @param int $new_parent_id ID of the new parent.
	 * @return bool|null Whether the update succeeded, or null when the post's parent was changed since it was read.
	 * @throws Read_Failed When it can't be checked whether the post was moved.
	 */
	public function reparent( int $post_id, int $new_parent_id ): ?bool {
		$post = get_post( $post_id );
		return $post instanceof WP_Post ? self::update( $post_id, [ 'post_parent' => $new_parent_id ], [ 'post_parent' => (int) $post->post_parent ] ) : false;
	}

	/**
	 * Gives a post outside the Trash its slug back if the slug still has the suffix
	 * that core adds in the Trash. Core leaves it there when a query fails.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $slug    Slug before the post was trashed.
	 * @throws Read_Failed When it can't be checked whether the slug was changed.
	 */
	public function reset_slug( int $post_id, string $slug ): void {
		Subtree::reload( [ $post_id ] );
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || $post->post_name === $slug || ! Paths::is_trashed_slug( (string) $post->post_name ) ) {
			return;
		}
		$parent = (int) $post->post_parent;
		$plan   = $this->plan( $post_id, $parent, $slug );
		if ( null === $plan ) {
			return;
		}
		if ( '' === $slug ) {
			$plan['slug'] = '';
		}
		if ( $this->apply( $post_id, $parent, $plan ) ) {
			foreach ( [ '_wp_desired_post_slug', '_wp_trash_meta_status', '_wp_trash_meta_time' ] as $key ) {
				Meta_Guard::writing( static fn() => delete_post_meta( $post_id, $key ) );
			}
		}
	}

	/**
	 * Updates columns of a post if they still have the expected values.
	 *
	 * @param int                      $post_id  Post ID.
	 * @param array<string,int|string> $values   New values keyed by column.
	 * @param array<string,int|string> $expected Expected values keyed by column.
	 * @return bool|null Whether the update succeeded, or null when the post has other values.
	 * @throws Read_Failed When the values could not be read.
	 */
	private static function update( int $post_id, array $values, array $expected ): ?bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- wp_update_post() would run all save hooks for each subpage; wp_delete_post() moves subpages the same way.
		$updated = $wpdb->update( $wpdb->posts, $values, $expected + [ 'ID' => $post_id ] );
		if ( false === $updated ) {
			self::report( $post_id );
		}
		clean_post_cache( $post_id );

		// An update that changes no value affects no rows, like one that matches no row.
		if ( 0 === $updated && ! self::has_values( $post_id, $values ) ) {
			return null;
		}
		return false !== $updated;
	}

	/**
	 * Checks the parent and slug of a post in the database.
	 *
	 * @param int                      $post_id Post ID.
	 * @param array<string,int|string> $values  Expected values keyed by column.
	 * @return bool
	 * @throws Read_Failed When the query failed.
	 */
	private static function has_values( int $post_id, array $values ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_post() can return a cached post from before a change.
		$answered = $wpdb->query( $wpdb->prepare( "SELECT post_parent, post_name FROM {$wpdb->posts} WHERE ID = %d", $post_id ) );
		$rows     = Ledger::looked_up( $answered, static fn( array $rows ): array => $rows );

		return [] !== $rows && array_map( 'strval', $values ) === array_intersect_key( $rows[0], $values );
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
