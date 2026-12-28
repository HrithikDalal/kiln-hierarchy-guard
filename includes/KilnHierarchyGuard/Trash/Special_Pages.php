<?php
/**
 * Front page, posts page and privacy policy page below a trashed page.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Trash;

use KilnHierarchyGuard\Admin\Contract;
use KilnHierarchyGuard\Database_Read;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Subtree;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tells which of these pages stayed below a trashed page, so that they can be
 * named.
 */
final class Special_Pages {

	public const FRONT   = 'front';
	public const POSTS   = 'posts';
	public const PRIVACY = 'privacy';

	/**
	 * Returns the IDs of the front page, posts page and privacy policy page. A page
	 * with two of these roles is listed once.
	 *
	 * @return array<string,int> IDs keyed by FRONT, POSTS or PRIVACY.
	 */
	public static function ids(): array {
		$posts = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_for_posts' ) : 0;
		return array_unique(
			array_filter(
				[
					self::FRONT   => Operations::front_page_id(),
					self::POSTS   => $posts,
					self::PRIVACY => (int) get_option( 'wp_page_for_privacy_policy' ),
				]
			)
		);
	}

	/**
	 * Returns the ID of the front page when it keeps its URL while the URLs of other
	 * pages change: it is published and permalinks aren't Plain.
	 *
	 * @since 1.0.1
	 *
	 * @return int 0 when there is none.
	 */
	public static function fixed_front_page(): int {
		$front = Paths::pretty() ? Operations::front_page_id() : 0;
		return $front > 0 && 'publish' === get_post_status( $front ) ? $front : 0;
	}

	/**
	 * Returns the front page from fixed_front_page() and the pages above it, up to
	 * and including the first one that isn't live.
	 *
	 * @since 1.0.1
	 *
	 * @return int[] IDs, starting with the front page. Empty when there is none.
	 */
	public static function front_path(): array {
		$front = self::fixed_front_page();
		if ( 0 === $front ) {
			return [];
		}
		$path = [ $front ];
		foreach ( get_post_ancestors( $front ) as $above ) {
			$path[] = (int) $above;
			if ( ! Subtree::is_live( (string) get_post_status( $above ) ) ) {
				break;
			}
		}
		return $path;
	}

	/**
	 * Returns where the front page is, seen from a page.
	 *
	 * @since 1.0.1
	 *
	 * @param int   $post_id Post ID.
	 * @param int[] $path    Result of front_path().
	 * @return string Contract::FRONT_SELF, Contract::FRONT_BELOW, or an empty string.
	 */
	public static function front_from( int $post_id, array $path ): string {
		return match ( array_search( $post_id, $path, true ) ) {
			false   => '',
			0       => Contract::FRONT_SELF,
			default => Contract::FRONT_BELOW,
		};
	}

	/**
	 * Returns which of these pages are live and below any of the given pages. They
	 * stay out of the Trash unless they are selected themselves.
	 *
	 * @param int[] $ids      IDs of the pages.
	 * @param int[] $selected IDs of all selected pages.
	 * @return int[]
	 */
	public static function staying( array $ids, array $selected ): array {
		return array_filter( array_diff( Operations::special_ids(), $selected ), static fn( int $page ): bool => Subtree::is_live( (string) get_post_status( $page ) ) && [] !== array_intersect( $ids, get_post_ancestors( $page ) ) );
	}

	/**
	 * Returns which of these pages stayed where they are when a page was trashed,
	 * and whether that changed their URL. For the front page, whose URL never
	 * changes, it is whether the URLs of its subpages changed.
	 *
	 * @param array<string,mixed> $root A root page's entry from Change_Log.
	 * @return array<string,bool> Whether URLs changed, keyed by FRONT, POSTS or PRIVACY.
	 */
	public static function left( array $root ): array {
		$post = get_post( (int) $root['root'] );
		if ( ! $post instanceof WP_Post ) {
			return [];
		}
		$moved = Paths::pretty() && Paths::uri( $post ) !== Paths::untrashed_uri( $post );
		$left  = [];
		foreach ( self::ids() as $name => $id ) {
			if ( self::stayed( $id, $root ) ) {
				$left[ $name ] = $moved && ( self::FRONT === $name ? self::front_has_subpages() : 'publish' === get_post_status( $id ) );
			}
		}
		return $left;
	}

	/**
	 * Checks whether a page is counted as left where it is in a root page's entry.
	 *
	 * @param int                 $id   Page ID.
	 * @param array<string,mixed> $root A root page's entry from Change_Log.
	 * @return bool
	 */
	private static function stayed( int $id, array $root ): bool {
		$page = get_post( $id );
		if ( ! $page instanceof WP_Post || 'trash' === $page->post_status ) {
			return false;
		}
		return match ( $root['policy'] ) {
			Settings::POLICY_KEEP           => (int) $page->post_parent === (int) $root['root'],
			Settings::POLICY_TRASH_CHILDREN => in_array( $id, $root['kept_ids'], true ),
			default                         => false,
		};
	}

	/**
	 * Checks whether the front page has a published subpage.
	 *
	 * @return bool False when the subpages could not be read.
	 */
	private static function front_has_subpages(): bool {
		return Database_Read::twice( static fn(): bool => Trash_Handler::front_page_has_subpages(), false );
	}
}
