<?php
/**
 * What the current admin request is about to do.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Trash;

use KilnHierarchyGuard\Admin\Contract;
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
	 * The bulk actions the plugin follows, exactly as core's edit.php
	 * compares them.
	 */
	private const ACTION = '/\A(?:un)?trash\z/';

	/**
	 * Core's bulk trash or untrash last read, with the request it was read from.
	 *
	 * @var array{request:array<int,mixed>,action:string,ids:int[]}|null
	 */
	private static ?array $core = null;

	/**
	 * Hooks into core.
	 */
	public static function register(): void {
		add_action( 'load-edit.php', [ self::class, 'prime' ] );
	}

	/**
	 * Reads core's bulk selection when the list loads, before core's loop
	 * runs: the loop's own trashes and restores change the statuses the
	 * read checks, so a read made inside it would stop at a page core had
	 * just handled.
	 */
	public static function prime(): void {
		self::core_bulk();
	}

	/**
	 * Post IDs that core's bulk trash or untrash in edit.php will process in
	 * this request, read as its loop reads them: the IDs before the first
	 * one core stops at with wp_die(), as for an ID it can't find or the
	 * user may not trash or restore, and for a trash without the pages
	 * someone else is editing, which core passes over.
	 *
	 * @return int[]
	 */
	public static function core_ids(): array {
		return self::core_bulk()['ids'];
	}

	/**
	 * The IDs core's bulk untrash in edit.php restores in this request;
	 * empty for any other request.
	 *
	 * @return int[]
	 */
	public static function restored_ids(): array {
		$bulk = self::core_bulk();
		return 'untrash' === $bulk['action'] ? $bulk['ids'] : [];
	}

	/**
	 * Core's bulk trash or untrash in edit.php, read once per request: every
	 * page it trashes or restores asks for it, and it can hold 999 IDs. It is
	 * read again only when the request or its user changes, as in tests.
	 *
	 * @return array{request:array<int,mixed>,action:string,ids:int[]} The action, '' outside a bulk trash or untrash, and its IDs.
	 */
	private static function core_bulk(): array {
		$request = self::requested();
		if ( null === self::$core || $request !== self::$core['request'] ) {
			$action     = 'edit.php' === $request[0] && ! $request[1] ? $request[2] : '';
			self::$core = [
				'request' => $request,
				'action'  => $action,
				'ids'     => '' === $action ? [] : self::loop( $action, $request[3] ?? $request[4] ?? $request[5] ),
			];
		}
		return self::$core;
	}

	/**
	 * What core's bulk trash or untrash reads from the request, each field
	 * sanitized where it is read: the screen, whether Filter was pressed,
	 * the action when it is trash or untrash, the selection from the
	 * media field, the ids list Undo sends, and the checked rows, and the
	 * user.
	 *
	 * @return array<int,mixed>
	 */
	private static function requested(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read only; core verified the bulk-posts nonce before it calls wp_trash_post() or wp_untrash_post().
		$request = [
			$GLOBALS['pagenow'] ?? '',
			! empty( $_REQUEST[ Contract::CORE_FILTER ] ),
			self::action(),
			self::media(),
			self::ids(),
			// The checked rows, each through intval(), as core reads them; core fails on a string and acts on nothing.
			isset( $_REQUEST['post'] ) && is_array( $_REQUEST['post'] ) ? array_map( 'intval', $_REQUEST['post'] ) : [],
			get_current_user_id(),
		];
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return $request;
	}

	/**
	 * The action when it is exactly trash or untrash, else empty: core's
	 * edit.php compares the field as sent, so TRASH acts on nothing.
	 *
	 * @return string
	 */
	private static function action(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read only; core verified the bulk-posts nonce before it calls wp_trash_post() or wp_untrash_post().
		$action = isset( $_REQUEST[ Contract::CORE_BULK_ACTION ] ) ? filter_var( wp_unslash( $_REQUEST[ Contract::CORE_BULK_ACTION ] ), FILTER_VALIDATE_REGEXP, [ 'options' => [ 'regexp' => self::ACTION ] ] ) : false;
		return is_string( $action ) ? $action : '';
	}

	/**
	 * The media field as core's edit.php reads it: null when it is not
	 * sent, nothing when it is empty, else its post IDs (ids()).
	 *
	 * @return int[]|null
	 */
	private static function media(): ?array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read only, as requested() says.
		if ( ! isset( $_REQUEST['media'] ) ) {
			return null;
		}
		if ( empty( $_REQUEST['media'] ) ) {
			return [];
		}
		$values = (array) filter_var( wp_unslash( $_REQUEST['media'] ), FILTER_VALIDATE_INT, FILTER_FORCE_ARRAY );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return self::up_to_the_first_unsure( $values );
	}

	/**
	 * The ids list Undo sends, split at commas as core splits it: null when
	 * it is not sent; nothing for a list sent as an array, where core fails
	 * and acts on nothing; else its post IDs (up_to_the_first_unsure()).
	 *
	 * @return int[]|null
	 */
	private static function ids(): ?array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read only, as requested() says.
		if ( ! isset( $_REQUEST['ids'] ) ) {
			return null;
		}
		$ids = is_string( $_REQUEST['ids'] ) ? filter_var( wp_unslash( $_REQUEST['ids'] ), FILTER_CALLBACK, [ 'options' => [ self::class, 'split_ids' ] ] ) : [];
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return self::up_to_the_first_unsure( (array) $ids );
	}

	/**
	 * The ids list split at commas, each value validated as an integer.
	 *
	 * @param string $ids The list.
	 * @return array<int,int|false>
	 */
	private static function split_ids( string $ids ): array {
		return (array) filter_var( explode( ',', $ids ), FILTER_VALIDATE_INT, FILTER_FORCE_ARRAY );
	}

	/**
	 * Post IDs, each validated as an integer, up to the first value that is
	 * not a positive one. Core may still act on such a value, as on "012",
	 * but the plugin counts on nothing it can't vouch for, so it counts on
	 * nothing from there.
	 *
	 * @param array<int,int|false> $values Values, through FILTER_VALIDATE_INT.
	 * @return int[]
	 */
	private static function up_to_the_first_unsure( array $values ): array {
		$ids = [];
		foreach ( $values as $value ) {
			if ( ! is_int( $value ) || $value <= 0 ) {
				break;
			}
			$ids[] = $value;
		}
		return $ids;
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

	/**
	 * The Bulk Edit selection last read, with its IDs and their key.
	 *
	 * @var array{seen:int[],ids:int[],key:string}|null
	 */
	private static ?array $bulk = null;

	/**
	 * Post IDs core's Bulk Edit in edit.php saves in this request, in the
	 * list's order, which bulk_edit_posts() keeps.
	 *
	 * @return int[]
	 */
	public static function bulk_edit_ids(): array {
		return self::bulk_edit()['ids'];
	}

	/**
	 * The same IDs as one string, to tell one selection from another; empty
	 * outside a Bulk Edit.
	 *
	 * @return string
	 */
	public static function bulk_edit_key(): string {
		return self::bulk_edit()['key'];
	}

	/**
	 * The Bulk Edit selection, parsed once per request: every save in a Bulk
	 * Edit asks for it, and it can hold 999 IDs. It is worked out again
	 * only when the request's selection reads differently, as in tests.
	 *
	 * @return array{ids:int[],key:string,seen?:int[]} The IDs and their key; inside a Bulk Edit also seen, the selection through intval(), kept only to tell whether it changed.
	 */
	private static function bulk_edit(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read only; core verified the bulk-posts nonce before bulk_edit_posts() saves anything.
		if ( 'edit.php' !== ( $GLOBALS['pagenow'] ?? '' ) || ! isset( $_REQUEST['bulk_edit'], $_REQUEST['post'] ) ) {
			return [
				'ids' => [],
				'key' => '',
			];
		}
		// Through intval(), as bulk_edit_posts() reads it, and compared with the selection read last, so the rest is worked out once.
		$read = array_map( 'intval', (array) $_REQUEST['post'] );
		if ( null === self::$bulk || $read !== self::$bulk['seen'] ) {
			// A negative ID names no page, so only IDs above 0 are kept.
			$ids        = array_values( array_unique( array_filter( $read, static fn( int $id ): bool => $id > 0 ) ) );
			self::$bulk = [
				'seen' => $read,
				'ids'  => $ids,
				'key'  => implode( ',', $ids ),
			];
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return self::$bulk;
	}
}
