<?php
/**
 * What the current admin request is about to do.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Trash;

use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Core's Pages list trashes and restores bulk selections one ID at a time and
 * stops with wp_die() when an ID is already in, or already out of, the trash.
 * The plugin leaves those IDs to core instead of handling them as subpages.
 * Its Bulk Edit saves a selection one page at a time too.
 */
final class Request {

	/**
	 * The IDs core's bulk trash or untrash acts on.
	 *
	 * @var int[]
	 */
	private static array $core = [];

	/**
	 * The IDs core's Bulk Edit saves.
	 *
	 * @var int[]
	 */
	private static array $bulk = [];

	/**
	 * Hooks into core.
	 */
	public static function register(): void {
		add_action( 'load-edit.php', [ self::class, 'read' ] );
	}

	/**
	 * Reads core's bulk selection when the list loads, once, before core's
	 * loop runs: the loop's own trashes and restores change the statuses
	 * loop() checks.
	 */
	public static function read(): void {
		self::$core = [];
		self::$bulk = [];
		if ( ! isset( $_REQUEST['_wpnonce'], $_REQUEST['action'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ), 'bulk-posts' ) ) {
			return;
		}

		$ids = [];
		if ( isset( $_REQUEST['ids'] ) ) {
			$ids = wp_parse_id_list( wp_unslash( $_REQUEST['ids'] ) );
		} elseif ( isset( $_REQUEST['post'] ) ) {
			$ids = array_map( 'intval', (array) wp_unslash( $_REQUEST['post'] ) );
		}

		// The Filter button sends the bulk action's field too, and runs no action.
		$action = empty( $_REQUEST['filter_action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		if ( 'trash' === $action || 'untrash' === $action ) {
			self::$core = self::loop( $action, $ids );
		} elseif ( 'edit' === $action && isset( $_REQUEST['bulk_edit'] ) ) {
			self::$bulk = array_values( array_unique( array_filter( $ids, static fn( int $id ): bool => $id > 0 ) ) );
		}
	}

	/**
	 * Post IDs that core's bulk trash or untrash in edit.php will process in
	 * this request: the IDs before the first one core stops at with
	 * wp_die(), as for an ID it can't find or the user may not trash or
	 * restore, and for a trash without the pages someone else is editing,
	 * which core passes over.
	 *
	 * @return int[]
	 */
	public static function core_ids(): array {
		return self::$core;
	}

	/**
	 * Post IDs core's Bulk Edit in edit.php saves in this request, in the
	 * list's order, which bulk_edit_posts() keeps.
	 *
	 * @return int[]
	 */
	public static function bulk_edit_ids(): array {
		return self::$bulk;
	}

	/**
	 * The IDs core's loop acts on. It stops with wp_die() at the first ID
	 * the user may not trash or restore, as for one that names no post, and
	 * at the first whose trash or restore fails: a page already in the Trash
	 * for a trash, or out of it for a restore, as a page listed twice is by
	 * the time core reaches it again. A trash passes over a page someone else
	 * is editing first, as core checks that before trashing.
	 *
	 * @param string $action trash or untrash.
	 * @param int[]  $values The selection, as core reads it.
	 * @return int[]
	 */
	private static function loop( string $action, array $values ): array {
		$trash = 'untrash' !== $action;
		_prime_post_caches( array_filter( $values, static fn( int $id ): bool => $id > 0 ), false, $trash );
		$ids = [];
		foreach ( $values as $value ) {
			// Core reads 0, which only a checked row can be, as the global post.
			$post = get_post( $value );
			if ( ! $post instanceof WP_Post || ! current_user_can( 'delete_post', $value ) ) {
				break;
			}
			if ( $trash && false !== wp_check_post_lock( $value ) ) {
				continue;
			}
			$id = (int) $post->ID;
			if ( isset( $ids[ $id ] ) || ( 'trash' === $post->post_status ) === $trash ) {
				break;
			}
			$ids[ $id ] = $id;
		}
		return array_values( $ids );
	}
}
