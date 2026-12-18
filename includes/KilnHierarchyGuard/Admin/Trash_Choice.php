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
	 * The policy the current request chose for a page, or null.
	 *
	 * @param int $post_id Page being trashed.
	 * @return string|null
	 */
	public static function chosen( int $post_id ): ?string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- trashes() verifies core's own nonce for the request.
		$policy = Settings::read_policy( isset( $_REQUEST[ self::PARAM ] ) ? sanitize_key( wp_unslash( $_REQUEST[ self::PARAM ] ) ) : null );
		return null !== $policy && is_admin() && self::trashes( $post_id ) ? $policy : null;
	}

	/**
	 * Whether this request is core's own trash of the page, its nonce
	 * verified: the row's Trash link to post.php, or the list's bulk action
	 * in edit.php.
	 *
	 * @param int $post_id Page being trashed.
	 * @return bool
	 */
	private static function trashes( int $post_id ): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read to verify core's own nonce below.
		$nonce = isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '';
		// Core's list table reads only `action`; its script keeps both selects in step.
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( '' === $nonce || 'trash' !== $action ) {
			return false;
		}
		return match ( (string) ( $GLOBALS['pagenow'] ?? '' ) ) {
			'post.php' => self::row_target() === $post_id && false !== wp_verify_nonce( $nonce, 'trash-post_' . $post_id ),
			'edit.php' => in_array( $post_id, Request::core_ids(), true ) && false !== wp_verify_nonce( $nonce, 'bulk-posts' ),
			default    => false,
		};
	}

	/**
	 * The page the row's Trash link names, read as core's post.php reads it:
	 * post from the query, else post_ID from the body, each cast to an
	 * integer, so a negative ID names no page; none when both are sent and
	 * differ, where core stops.
	 *
	 * @return int
	 */
	private static function row_target(): int {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing -- trashes() verifies core's own nonce.
		$query = isset( $_GET['post'] ) ? intval( wp_unslash( $_GET['post'] ) ) : null;
		$body  = isset( $_POST['post_ID'] ) ? intval( wp_unslash( $_POST['post_ID'] ) ) : null;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing
		if ( null !== $query && null !== $body && $query !== $body ) {
			return 0;
		}
		return $query ?? $body ?? 0;
	}
}
