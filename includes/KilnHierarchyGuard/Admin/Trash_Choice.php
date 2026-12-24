<?php
/**
 * Reads the trash policy selected in the trash dialog.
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
 * Applies the policy that the trash dialog adds to core's trash link or bulk
 * action form.
 */
final class Trash_Choice {

	public const PARAM = 'kiln_hierarchy_guard_policy';

	/**
	 * Hooks into core.
	 */
	public function register(): void {
		// Runs late so that the user's choice overrides other filters.
		add_filter( 'kiln_hierarchy_guard_trash_policy', [ $this, 'filter' ], 99, 2 );
	}

	/**
	 * Returns the policy selected in the dialog, or the current one.
	 *
	 * @param mixed $policy Current policy.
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
	 * Returns the policy selected for a page in the current request, or null.
	 * Verifies core's nonce for the bulk action or the page's trash link.
	 *
	 * @param int $post_id ID of the page being trashed.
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
