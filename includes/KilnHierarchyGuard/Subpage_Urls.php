<?php
/**
 * URLs of the published pages below a page without a public URL.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard;

use KilnHierarchyGuard\Trash\Special_Pages;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles pages without a public URL, such as drafts and private pages. Their slug
 * and parent are part of the URLs of the published pages below them.
 */
final class Subpage_Urls {

	/**
	 * Checks whether a new slug or parent changes only the URLs of pages below a
	 * page, because the page itself has no public URL. The front page's URL never
	 * changes.
	 *
	 * @param WP_Post $page The page, usually from before the update.
	 * @return bool False when the subpages could not be read.
	 */
	public static function only_these_change( WP_Post $page ): bool {
		return self::of( [ $page ] )[ (int) $page->ID ];
	}

	/**
	 * Works like only_these_change() for several pages, with the same number of
	 * queries as for one.
	 *
	 * @param WP_Post[] $pages The pages.
	 * @return array<int,bool> Results keyed by post ID.
	 */
	public static function of( array $pages ): array {
		$out  = [];
		$open = [];
		foreach ( $pages as $page ) {
			$out[ (int) $page->ID ] = false;
			if ( self::is_hidden( $page ) ) {
				$open[ (string) $page->post_type ][] = (int) $page->ID;
			}
		}
		foreach ( $open as $type => $ids ) {
			$above = Database_Read::twice( static fn(): array => Subtree::above_published( $ids, (string) $type, Special_Pages::fixed_front_page() ), [] );
			$out   = array_fill_keys( $above, true ) + $out;
		}
		return $out;
	}

	/**
	 * Checks whether a page is live and has no public URL, but its slug can be part
	 * of one.
	 *
	 * @param WP_Post $page The page.
	 * @return bool
	 */
	private static function is_hidden( WP_Post $page ): bool {
		if ( ! Paths::pretty() || ! Post_Types::is_supported( (string) $page->post_type ) || ! Subtree::is_live( (string) $page->post_status ) ) {
			return false;
		}
		return ! Paths::is_recordable( $page ) && ! Paths::is_trashed_slug( (string) $page->post_name );
	}

	/**
	 * Returns the old paths to record when a page's path changes: its own, or those
	 * of the published pages closest to it when the page has no public URL itself.
	 * With more of them than the count cap, one page above the cap is included.
	 *
	 * @param WP_Post $page The page, usually from before the update.
	 * @param string  $path Its old path.
	 * @return array<int,string> Paths keyed by post ID.
	 */
	public static function old_paths( WP_Post $page, string $path ): array {
		$id = (int) $page->ID;
		if ( Paths::is_recordable( $page ) ) {
			return [ $id => $path ];
		}
		$now = get_post( $id );
		if ( ! $now instanceof WP_Post || ! self::only_these_change( $page ) ) {
			return [];
		}
		$base  = strlen( Paths::uri( $now ) );
		$ids   = Database_Read::twice( static fn(): array => Subtree::published_below( $id, (string) $page->post_type, Subtree::count_cap() + 1 ), [] );
		$paths = [];
		_prime_post_caches( $ids, false, true );
		foreach ( $ids as $below ) {
			$post = get_post( $below );
			if ( $post instanceof WP_Post ) {
				$paths[ $below ] = Paths::normalize( $path . '/' . substr( Paths::uri( $post ), $base ) );
			}
		}
		return $paths;
	}
}
