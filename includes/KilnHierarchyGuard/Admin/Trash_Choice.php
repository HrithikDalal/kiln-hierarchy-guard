<?php
/**
 * The trash policy the Pages list dialog sends with a trash request.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Admin;

use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Trash\Request;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The trash dialog adds the editor's choice to core's own trash link or bulk
 * form. Core checks its nonce before it trashes anything; this checks the
 * same nonce again and applies the choice only to the pages the request names.
 */
final class Trash_Choice {

	public const PARAM = 'kiln_hierarchy_guard_policy';

	/**
	 * Hooks into core.
	 */
	public function register(): void {
		// Late, so an editor's explicit choice wins over other filters.
		add_filter( 'kiln_hierarchy_guard_trash_policy', [ $this, 'filter' ], 99, 2 );
	}

	/**
	 * Uses the dialog's choice for a page this request trashes.
	 *
	 * @param mixed $policy Policy so far.
	 * @param mixed $post   The page being trashed.
	 * @return mixed
	 */
	public function filter( $policy, $post ) {
		if ( ! $post instanceof WP_Post ) {
			return $policy;
		}
		$chosen = self::chosen( (int) $post->ID );
		return null !== $chosen ? $chosen : $policy;
	}

	/**
	 * The policy the current request chose for a page, or null: read once
	 * core's own nonce for its trash is verified, the list's for a page its
	 * bulk action trashes, else the page's own Trash link's.
	 *
	 * @param int $post_id Page being trashed.
	 * @return string|null
	 */
	public static function chosen( int $post_id ): ?string {
		$action = in_array( $post_id, Request::core_ids(), true ) ? 'bulk-posts' : 'trash-post_' . $post_id;
		if ( ! is_admin() || ! isset( $_REQUEST['_wpnonce'], $_REQUEST['kiln_hierarchy_guard_policy'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ), $action ) ) {
			return null;
		}
		if ( ! current_user_can( 'delete_post', $post_id ) ) {
			return null;
		}
		return Settings::read_policy( sanitize_key( wp_unslash( $_REQUEST['kiln_hierarchy_guard_policy'] ) ) );
	}
}
