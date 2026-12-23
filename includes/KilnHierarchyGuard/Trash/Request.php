<?php
/**
 * Reads the bulk action of the current list-table request.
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
 * Provides the IDs that core's bulk trash, restore or edit is about to process.
 * The plugin leaves these posts to core, because core calls wp_die() when a
 * post is already trashed or restored.
 */
final class Request {

	/**
	 * IDs that core's bulk trash or restore will process.
	 *
	 * @var int[]
	 */
	private static array $core = [];

	/**
	 * IDs that core's Bulk Edit will save.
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
	 * Reads the bulk selection before core processes it.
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

		// The Filter button also submits the bulk action field.
		$action = empty( $_REQUEST['filter_action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		if ( 'trash' === $action || 'untrash' === $action ) {
			self::$core = self::loop( $action, $ids );
		} elseif ( 'edit' === $action && isset( $_REQUEST['bulk_edit'] ) ) {
			self::$bulk = array_values( array_unique( array_filter( $ids, static fn( int $id ): bool => $id > 0 ) ) );
		}
	}

	/**
	 * Returns the IDs that core's bulk trash or restore will process in this
	 * request.
	 *
	 * @return int[]
	 */
	public static function core_ids(): array {
		return self::$core;
	}

	/**
	 * Returns the IDs that core's Bulk Edit will save in this request, in list
	 * order.
	 *
	 * @return int[]
	 */
	public static function bulk_edit_ids(): array {
		return self::$bulk;
	}

	/**
	 * Returns the IDs that core processes before it stops with wp_die(). Core stops
	 * at a post that is missing, not permitted, or already trashed or restored, and
	 * skips posts locked by another user when trashing.
	 *
	 * @param string $action Action: trash or untrash.
	 * @param int[]  $values Selected IDs.
	 * @return int[]
	 */
	private static function loop( string $action, array $values ): array {
		$trash = 'untrash' !== $action;
		_prime_post_caches( array_filter( $values, static fn( int $id ): bool => $id > 0 ), false, $trash );
		$ids = [];
		foreach ( $values as $value ) {
			// With ID 0, get_post() returns the global post, as it does in core.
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
