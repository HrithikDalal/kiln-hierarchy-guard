<?php
/**
 * Stub of Yoast SEO's post watcher.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace Yoast\WP\SEO\Integrations\Watchers; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Yoast's namespace.

/**
 * Stores the IDs of the posts whose indexables were built.
 */
class Indexable_Post_Watcher {

	/**
	 * Post IDs, in the order of the builds.
	 *
	 * @var int[]
	 */
	public array $built = [];

	/**
	 * Whether every build throws an exception.
	 *
	 * @var bool
	 */
	public bool $broken = false;

	/**
	 * IDs of the posts whose build throws an error.
	 *
	 * @var int[]
	 */
	public array $broken_for = [];

	/**
	 * Called after each build.
	 *
	 * @var (callable(): void)|null
	 */
	public $after = null;

	/**
	 * Stores the ID of a post.
	 *
	 * @param int $post_id Post ID.
	 * @throws \RuntimeException When $broken is true.
	 * @throws \Error When the post is in $broken_for.
	 */
	public function build_indexable( $post_id ): void {
		if ( $this->broken ) {
			throw new \RuntimeException( 'Changed internals.' );
		}
		if ( in_array( (int) $post_id, $this->broken_for, true ) ) {
			throw new \Error( 'A content filter failed.' );
		}
		$this->built[] = (int) $post_id;
		if ( null !== $this->after ) {
			( $this->after )();
		}
	}
}
