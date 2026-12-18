<?php
/**
 * Bounded queries over a post's subtree.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard;

use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every query here is bounded by a limit or a cap, never by the size of the
 * subtree. "Live" means any status except trash and core's internal
 * auto-draft and inherit. Statuses are read straight from the database
 * where a long-running batch must not trust a cached post.
 */
final class Subtree {

	public const COUNT_CAP = 1000;

	/**
	 * The statuses that are not live: the trash, and core's internal
	 * auto-draft and inherit. Every query here, and the pairs' rows, leaves
	 * them out with post_status NOT IN one %s per status, passing these as
	 * the values.
	 */
	public const NOT_LIVE = [ 'trash', 'auto-draft', 'inherit' ];

	/**
	 * The most levels a level-by-level walk reads, one query each, so a loop
	 * in the parent data or a very deep tree can't make it run on.
	 */
	public const WALK_DEPTH = 50;

	/**
	 * The most a subtree count reports exactly.
	 *
	 * @return int
	 */
	public static function count_cap(): int {
		/**
		 * Filters the cap on subtree counts.
		 *
		 * @since 1.0.0
		 *
		 * @param int $cap Largest count reported exactly, 1,000 by default.
		 */
		return max( 1, (int) apply_filters( 'kiln_hierarchy_guard_count_cap', self::COUNT_CAP ) );
	}

	/**
	 * A post's status read from the database, bypassing the object cache.
	 *
	 * @param int $post_id Post ID.
	 * @return string The status, or an empty string when the post does not exist.
	 */
	public static function status( int $post_id ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A batch must see a restore that happened in another request.
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_status FROM {$wpdb->posts} WHERE ID = %d", $post_id ) );
	}

	/**
	 * Whether a post has at least one live child of its type.
	 *
	 * @param int    $parent_id Parent post ID.
	 * @param string $post_type Post type name.
	 * @return bool
	 */
	public static function has_live_children( int $parent_id, string $post_type ): bool {
		return [] !== self::live_children( $parent_id, $post_type, 1 );
	}

	/**
	 * Live direct children, lowest ID first, after a cursor.
	 *
	 * @param int    $parent_id Parent post ID.
	 * @param string $post_type Post type name.
	 * @param int    $limit     Maximum IDs to return.
	 * @param int    $after_id  Only IDs above this one.
	 * @return int[]
	 */
	public static function live_children( int $parent_id, string $post_type, int $limit, int $after_id = 0 ): array {
		global $wpdb;

		if ( $limit < 1 ) {
			return [];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Cursor over the post_parent index; every batch writes, so a cache would serve stale pages.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = %s AND post_status NOT IN ( " . implode( ', ', array_fill( 0, count( self::NOT_LIVE ), '%s' ) ) . ' ) AND ID > %d ORDER BY ID ASC LIMIT %d',
				array_merge( [ $parent_id, $post_type ], self::NOT_LIVE, [ $after_id, $limit ] )
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * The direct children a trash of the subtree walks, lowest ID first,
	 * after a cursor: the live ones, and those in the Trash that carry the
	 * trash's marker, under which a step that died may have left live
	 * subpages.
	 *
	 * @param int    $parent_id Parent post ID.
	 * @param string $post_type Post type name.
	 * @param int    $limit     Maximum IDs to return.
	 * @param int    $after_id  Only IDs above this one.
	 * @param string $marker    The trash's marker key.
	 * @return array{live:int[],marked:int[]}
	 */
	public static function children_to_trash( int $parent_id, string $post_type, int $limit, int $after_id, string $marker ): array {
		global $wpdb;

		$kids = [
			'live'   => [],
			'marked' => [],
		];
		if ( $limit < 1 ) {
			return $kids;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Cursor over the post_parent index; every batch writes, so a cache would serve stale pages.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_status FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = %s AND ID > %d AND ( post_status NOT IN ( " . implode( ', ', array_fill( 0, count( self::NOT_LIVE ), '%s' ) ) . " ) OR ( post_status = 'trash' AND EXISTS ( SELECT 1 FROM {$wpdb->postmeta} WHERE post_id = {$wpdb->posts}.ID AND meta_key = %s ) ) ) ORDER BY ID ASC LIMIT %d",
				array_merge( [ $parent_id, $post_type, $after_id ], self::NOT_LIVE, [ $marker, $limit ] )
			),
			ARRAY_A
		);
		foreach ( (array) $rows as $row ) {
			$kids[ self::is_live( (string) $row['post_status'] ) ? 'live' : 'marked' ][] = (int) $row['ID'];
		}
		return $kids;
	}

	/**
	 * Direct children in any status, lowest ID first, as core's own
	 * re-parent on a delete finds them: one read of the post_parent index
	 * that stops at the limit, never sorting every child, and no query
	 * filter of another plugin narrows it.
	 *
	 * @param int    $parent_id Parent post ID.
	 * @param string $post_type Post type name.
	 * @param int    $limit     Maximum IDs to return.
	 * @return int[]
	 */
	public static function children_in_any_status( int $parent_id, string $post_type, int $limit ): array {
		global $wpdb;

		if ( $limit < 1 ) {
			return [];
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Index range on post_parent, bounded by LIMIT; once per post deleted for good.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = %s ORDER BY ID ASC LIMIT %d", $parent_id, $post_type, $limit ) );

		return array_map( 'intval', $ids );
	}

	/**
	 * Number of live direct children, stopping at a cap.
	 *
	 * @param int    $parent_id Parent post ID.
	 * @param string $post_type Post type name.
	 * @param int    $cap       Stop counting at this number.
	 * @return int
	 */
	public static function count_live_children( int $parent_id, string $post_type, int $cap ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Index range on post_parent, bounded by LIMIT.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM ( SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = %s AND post_status NOT IN ( " . implode( ', ', array_fill( 0, count( self::NOT_LIVE ), '%s' ) ) . ' ) LIMIT %d ) AS children',
				array_merge( [ $parent_id, $post_type ], self::NOT_LIVE, [ max( 1, $cap ) ] )
			)
		);
	}

	/**
	 * Counts live descendants level by level, stopping once the count passes the cap.
	 *
	 * @param int    $root_id   Root post ID.
	 * @param string $post_type Post type name.
	 * @param int    $cap       Stop counting past this number.
	 * @return int The count, or $cap + 1 when there are more.
	 */
	public static function count_live_descendants( int $root_id, string $post_type, int $cap ): int {
		global $wpdb;

		$cap   = max( 1, $cap );
		$count = 0;
		$level = [ $root_id ];
		$depth = 0;

		while ( [] !== $level && $count <= $cap && $depth < self::WALK_DEPTH ) {
			++$depth;
			$in = implode( ',', array_fill( 0, count( $level ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in holds only %d, one per post of the level; LIMIT bounds each level by the remaining cap.
			$level  = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent IN ( {$in} ) AND post_type = %s AND post_status NOT IN ( " . implode( ', ', array_fill( 0, count( self::NOT_LIVE ), '%s' ) ) . ' ) LIMIT %d', array_merge( array_map( 'intval', $level ), [ $post_type ], self::NOT_LIVE, [ $cap + 1 - $count ] ) ) ) );
			$count += count( $level );
		}

		return min( $count, $cap + 1 );
	}

	/**
	 * Which of the given posts have at least one live child.
	 *
	 * @param int[]  $ids       Post IDs, at most a batch.
	 * @param string $post_type Post type name.
	 * @return int[]
	 */
	public static function with_live_children( array $ids, string $post_type ): array {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( [] === $ids ) {
			return [];
		}

		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in holds only %d, one per post, at most one batch of them.
		$parents = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_parent FROM {$wpdb->posts} WHERE post_parent IN ( {$in} ) AND post_type = %s AND post_status NOT IN ( " . implode( ', ', array_fill( 0, count( self::NOT_LIVE ), '%s' ) ) . ' )', ...array_merge( $ids, [ $post_type ], self::NOT_LIVE ) ) );

		$parents = array_map( 'intval', $parents );
		return array_values( array_filter( $ids, static fn( int $id ): bool => in_array( $id, $parents, true ) ) );
	}

	/**
	 * The closest live ancestor, or 0 for top level. Its one caller is
	 * Trash_Handler::trash_moved_under(), which owns where a trash moves a
	 * page's subpages: read that, or moves_under() for where a trash or
	 * delete done now would move them.
	 *
	 * @param WP_Post $post Post object.
	 * @return int
	 */
	public static function nearest_live_ancestor( WP_Post $post ): int {
		foreach ( get_post_ancestors( $post ) as $ancestor_id ) {
			if ( self::is_live( self::status( (int) $ancestor_id ) ) ) {
				return (int) $ancestor_id;
			}
		}
		return 0;
	}

	/**
	 * Whether a status is live: a post exists with it, and it is none of NOT_LIVE.
	 *
	 * @param string $status Post status, '' for no post.
	 * @return bool
	 */
	public static function is_live( string $status ): bool {
		return '' !== $status && ! in_array( $status, self::NOT_LIVE, true );
	}

	/**
	 * Live direct-child counts for a screenful of posts, each stopping at the cap.
	 * One statement: a capped subquery per post, joined with UNION ALL.
	 *
	 * @param int[]  $ids       Post IDs, at most one list-table page of them.
	 * @param string $post_type Post type name.
	 * @param int    $cap       Stop counting each post's children at this number.
	 * @return array<int,int> Count by post ID; posts without live children are 0.
	 */
	public static function child_counts( array $ids, string $post_type, int $cap ): array {
		global $wpdb;

		$ids    = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$counts = array_fill_keys( $ids, 0 );
		if ( [] === $ids ) {
			return $counts;
		}

		$cap  = max( 1, $cap );
		$args = [];
		foreach ( $ids as $id ) {
			$args = array_merge( $args, [ $id, $id, $post_type ], self::NOT_LIVE, [ $cap, $id ] );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One part per post, each an index range on post_parent bounded by LIMIT; their values come as one array, in order.
		$rows = $wpdb->get_results( $wpdb->prepare( implode( ' UNION ALL ', array_fill( 0, count( $ids ), "( SELECT %d AS parent_id, COUNT(*) AS children FROM ( SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = %s AND post_status NOT IN ( " . implode( ', ', array_fill( 0, count( self::NOT_LIVE ), '%s' ) ) . ' ) LIMIT %d ) AS c%d )' ) ), $args ), ARRAY_A );
		foreach ( (array) $rows as $row ) {
			$counts[ (int) $row['parent_id'] ] = (int) $row['children'];
		}

		return $counts;
	}

	/**
	 * Live children of the given parents, at most $limit, in menu order then
	 * title then ID. The first query follows the post_parent index in its own
	 * order and stops at the limit, so past it the set holds the children of
	 * the lowest parent IDs, each parent's oldest first; the second sorts
	 * only that bounded set. No query reads every child of a large parent.
	 * A read that failed reads as none.
	 *
	 * @param int[]  $parent_ids Parent post IDs; 0 stands for top level.
	 * @param string $post_type  Post type name.
	 * @param int    $limit      Most children to read.
	 * @return array<int,array{ID:string,post_parent:string,post_name:string,post_status:string}>
	 */
	public static function ordered_children( array $parent_ids, string $post_type, int $limit ): array {
		return self::children_read( $parent_ids, $post_type, $limit, static fn( $answered ): array => Database_Read::rows( $answered ) ?? [] );
	}

	/**
	 * ordered_children() for a change's redirect list: a read that failed is
	 * thrown, so no list is built, or kept, without the pages it missed.
	 *
	 * @param int[]  $parent_ids Parent post IDs; 0 stands for top level.
	 * @param string $post_type  Post type name.
	 * @param int    $limit      Most children to read.
	 * @return array<int,array{ID:string,post_parent:string,post_name:string,post_status:string}>
	 * @throws Read_Failed When a read failed.
	 */
	public static function lookup_children( array $parent_ids, string $post_type, int $limit ): array {
		return self::children_read( $parent_ids, $post_type, $limit, static fn( $answered ): array => Ledger::looked_up( $answered, static fn( array $rows ): array => $rows ) );
	}

	/**
	 * The two reads of ordered_children(), each through $read.
	 *
	 * @param int[]    $parent_ids Parent post IDs; 0 stands for top level.
	 * @param string   $post_type  Post type name.
	 * @param int      $limit      Most children to read.
	 * @param callable $read       Takes what $wpdb->query() answered for each SELECT and gives its rows (Database_Read::rows()).
	 * @return array<int,array{ID:string,post_parent:string,post_name:string,post_status:string}>
	 */
	private static function children_read( array $parent_ids, string $post_type, int $limit, callable $read ): array {
		global $wpdb;

		$parent_ids = array_values( array_unique( array_map( 'intval', $parent_ids ) ) );
		if ( [] === $parent_ids || $limit < 1 ) {
			return [];
		}

		$in = implode( ',', array_fill( 0, count( $parent_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in holds only %d, one per parent; the index's own order lets LIMIT stop the read.
		$ids = array_column( $read( $wpdb->query( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent IN ( {$in} ) AND post_type = %s AND post_status NOT IN ( " . implode( ', ', array_fill( 0, count( self::NOT_LIVE ), '%s' ) ) . ' ) ORDER BY post_parent ASC, ID ASC LIMIT %d', array_merge( $parent_ids, [ $post_type ], self::NOT_LIVE, [ $limit ] ) ) ) ), 'ID' );
		if ( [] === $ids ) {
			return [];
		}

		$ids          = array_map( 'intval', $ids );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders holds only %d, one per ID read above, at most $limit of them.
		return $read( $wpdb->query( $wpdb->prepare( "SELECT ID, post_parent, post_name, post_status FROM {$wpdb->posts} WHERE ID IN ( {$placeholders} ) ORDER BY menu_order ASC, post_title ASC, ID ASC", $ids ) ) );
	}

	/**
	 * Live descendants in the order a tree lists them, stopping at the cap:
	 * each page followed by its own subpages, siblings in menu order then
	 * title. The levels are read one query each, nearest the root first, so
	 * past the cap the levels nearest the root are the ones kept.
	 *
	 * @param int    $root_id   Root post ID.
	 * @param string $post_type Post type name.
	 * @param int    $cap       Most IDs to return.
	 * @return array{ids:int[],capped:bool} IDs in tree order; capped when more exist.
	 */
	public static function descendant_ids( int $root_id, string $post_type, int $cap ): array {
		$cap   = max( 1, $cap );
		$rows  = [];
		$found = 0;
		$level = [ $root_id ];
		$depth = 0;

		while ( [] !== $level && $found <= $cap && $depth < self::WALK_DEPTH ) {
			++$depth;
			$read   = self::ordered_children( $level, $post_type, $cap + 1 - $found );
			$rows   = array_merge( $rows, $read );
			$found += count( $read );
			$level  = array_map( 'intval', array_column( $read, 'ID' ) );
		}

		// A page read again, as a parent loop in the data brings the root back, is listed once.
		$kids = [];
		$seen = [ $root_id => true ];
		foreach ( array_slice( $rows, 0, $cap ) as $row ) {
			$id = (int) $row['ID'];
			if ( ! isset( $seen[ $id ] ) ) {
				$seen[ $id ]                         = true;
				$kids[ (int) $row['post_parent'] ][] = $id;
			}
		}
		$ids   = [];
		$stack = array_reverse( $kids[ $root_id ] ?? [] );
		while ( [] !== $stack ) {
			$id    = array_pop( $stack );
			$ids[] = $id;
			$stack = array_merge( $stack, array_reverse( $kids[ $id ] ?? [] ) );
		}

		return [
			'ids'    => $ids,
			'capped' => $found > $cap,
		];
	}

	/**
	 * A count for display: "1,000", or "1,000+" when more exist, as plain
	 * text, as the scripts get every name and count: core gives a locale
	 * that spaces thousands the entity &nbsp;, which is read here as the
	 * no-break space it names. HTML takes it escaped, as plain text.
	 *
	 * @param int  $count  Count, already at most the cap.
	 * @param bool $capped Whether more exist.
	 * @return string Plain text.
	 */
	public static function format_count( int $count, bool $capped = false ): string {
		$number = html_entity_decode( number_format_i18n( $count ), ENT_QUOTES, 'UTF-8' );
		/* translators: %s: a number that is a lower bound, such as 1,000. */
		return $capped ? sprintf( __( '%s+', 'kiln-hierarchy-guard' ), $number ) : $number;
	}
}
