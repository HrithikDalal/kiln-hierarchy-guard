<?php
/**
 * Queries for a post's subpages.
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
 * Reads and counts a post's subpages with bounded queries. "Live" means any
 * status not in NOT_LIVE.
 */
final class Subtree {

	public const COUNT_CAP = 1000;

	/**
	 * Statuses that are not live.
	 */
	public const NOT_LIVE = [ 'trash', 'auto-draft', 'inherit' ];

	/**
	 * Maximum number of levels read, which also stops loops in the parent data.
	 */
	public const WALK_DEPTH = 50;

	/**
	 * Returns the highest number a subpage count reports exactly.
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
	 * Returns a post's status from the database, bypassing the object cache.
	 *
	 * @param int $post_id Post ID.
	 * @return string The status, or an empty string when the post does not exist.
	 * @throws Read_Failed When the query failed.
	 */
	public static function status( int $post_id ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_post_status() can return a stale cached status when another request changed the post.
		$answered = $wpdb->query( $wpdb->prepare( "SELECT post_status FROM {$wpdb->posts} WHERE ID = %d", $post_id ) );

		return Ledger::looked_up( $answered, static fn( array $rows ): string => (string) ( $rows[0]['post_status'] ?? '' ) );
	}

	/**
	 * Returns a post, or null when it doesn't exist. get_post() returns null for a
	 * failed read too.
	 *
	 * @param int $post_id Post ID.
	 * @return WP_Post|null
	 * @throws Read_Failed When the post exists but could not be read.
	 */
	public static function post( int $post_id ): ?WP_Post {
		if ( $post_id <= 0 ) {
			return null;
		}
		$post = get_post( $post_id );
		if ( null === $post && '' !== self::status( $post_id ) ) {
			throw new Read_Failed( 'A post could not be read.' );
		}
		return $post;
	}

	/**
	 * Loads posts from the database into the cache, replacing copies that may be out
	 * of date.
	 *
	 * @param int[] $ids Post IDs.
	 */
	public static function reload( array $ids ): void {
		wp_cache_delete_multiple( $ids, 'posts' );
		_prime_post_caches( $ids, false, false );
	}

	/**
	 * Checks whether a post has a live child of the same type.
	 *
	 * @param int    $parent_id Parent post ID.
	 * @param string $post_type Post type name.
	 * @return bool
	 * @throws Read_Failed When the query failed.
	 */
	public static function has_live_children( int $parent_id, string $post_type ): bool {
		return [] !== self::live_children( $parent_id, $post_type, 1 );
	}

	/**
	 * Returns the IDs of published direct children, lowest first.
	 *
	 * @param int[]  $parent_ids Parent post IDs, at least one.
	 * @param string $post_type  Post type name.
	 * @param int    $limit      Maximum IDs to return.
	 * @return int[]
	 * @throws Read_Failed When the query failed.
	 */
	public static function published_children( array $parent_ids, string $post_type, int $limit ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WP_Query doesn't report a failed query.
		$answered = $wpdb->query( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent IN ( " . implode( ', ', array_fill( 0, count( $parent_ids ), '%d' ) ) . " ) AND post_type = %s AND post_status = 'publish' ORDER BY ID ASC LIMIT %d", array_merge( $parent_ids, [ $post_type, $limit ] ) ) );

		return Ledger::looked_up( $answered, static fn( array $rows ): array => array_map( 'intval', array_column( $rows, 'ID' ) ) );
	}

	/**
	 * Returns the posts that have a published direct child.
	 *
	 * @param int[]  $parent_ids Parent post IDs, at least one.
	 * @param string $post_type  Post type name.
	 * @param int    $left_out   ID of a child that doesn't count, or 0.
	 * @return int[]
	 * @throws Read_Failed When the query failed.
	 */
	private static function parents_of_published( array $parent_ids, string $post_type, int $left_out ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WP_Query doesn't return parents.
		$answered = $wpdb->query( $wpdb->prepare( "SELECT DISTINCT post_parent FROM {$wpdb->posts} WHERE post_parent IN ( " . implode( ', ', array_fill( 0, count( $parent_ids ), '%d' ) ) . " ) AND post_type = %s AND post_status = 'publish' AND ID <> %d", array_merge( $parent_ids, [ $post_type, $left_out ] ) ) );

		return Ledger::looked_up( $answered, static fn( array $rows ): array => array_map( 'intval', array_column( $rows, 'post_parent' ) ) );
	}

	/**
	 * Returns the live direct children that aren't published.
	 *
	 * @param int[]  $parent_ids Parent post IDs, at least one.
	 * @param string $post_type  Post type name.
	 * @param int    $limit      Maximum number of children to read.
	 * @param int    $published  ID of a published child that is returned too, or 0.
	 * @return array<int,int> Parent IDs keyed by post ID.
	 * @throws Read_Failed When the query failed.
	 */
	private static function unpublished_children( array $parent_ids, string $post_type, int $limit, int $published = 0 ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WP_Query doesn't report a failed query.
		$answered = $wpdb->query(
			$wpdb->prepare(
				"SELECT ID, post_parent FROM {$wpdb->posts} WHERE post_parent IN ( " . implode( ', ', array_fill( 0, count( $parent_ids ), '%d' ) ) . " ) AND post_type = %s AND ( post_status <> 'publish' OR ID = %d ) AND post_status NOT IN ( " . implode( ', ', array_fill( 0, count( self::NOT_LIVE ), '%s' ) ) . ' ) ORDER BY ID ASC LIMIT %d',
				array_merge( $parent_ids, [ $post_type, $published ], self::NOT_LIVE, [ $limit ] )
			)
		);

		return Ledger::looked_up( $answered, static fn( array $rows ): array => array_map( 'intval', array_column( $rows, 'post_parent', 'ID' ) ) );
	}

	/**
	 * Returns which posts have a published page below them. Reads at most count_cap()
	 * unpublished children per post and level.
	 *
	 * @param int[]  $ids       Post IDs.
	 * @param string $post_type Post type name.
	 * @param int    $left_out  ID of a post that doesn't count, or 0. The posts below it do.
	 * @return int[] IDs from $ids.
	 * @throws Read_Failed When a query failed.
	 */
	public static function above_published( array $ids, string $post_type, int $left_out = 0 ): array {
		$above = [];
		$found = [];
		$level = $ids;
		$seen  = array_fill_keys( $ids, true );
		$mark  = static function ( int $id ) use ( &$above, &$found ): void {
			while ( $id > 0 && ! isset( $found[ $id ] ) ) {
				$found[ $id ] = true;
				$id           = $above[ $id ] ?? 0;
			}
		};
		$limit = self::count_cap() * count( $ids );
		$depth = 0;
		while ( [] !== $level && $depth < self::WALK_DEPTH ) {
			++$depth;
			array_map( $mark, self::parents_of_published( $level, $post_type, $left_out ) );
			$level = array_values( array_filter( $level, static fn( int $id ): bool => ! isset( $found[ $id ] ) ) );
			$rows  = [] !== $level ? self::unpublished_children( $level, $post_type, $limit, $left_out ) : [];
			$above = $rows + $above;
			// A child that is itself in $ids can be marked before its parent is known.
			array_map( $mark, array_intersect_key( $rows, $found ) );
			$level = array_keys( array_diff_key( $rows, $seen ) );
			$seen += $rows;
		}
		return array_values( array_filter( $ids, static fn( int $id ): bool => isset( $found[ $id ] ) ) );
	}

	/**
	 * Returns the published pages below a post that are closest to it: its published
	 * direct children, and the published pages below its other live children. Reads
	 * at most count_cap() unpublished children per level.
	 *
	 * @param int    $root_id   Root post ID.
	 * @param string $post_type Post type name.
	 * @param int    $limit     Maximum IDs to return.
	 * @param int[]  $left_out  IDs of posts that aren't returned.
	 * @param bool   $below     Whether to return the published pages below the posts in $left_out.
	 * @return int[]
	 * @throws Read_Failed When a query failed.
	 */
	public static function published_below( int $root_id, string $post_type, int $limit, array $left_out = [], bool $below = true ): array {
		$found = [];
		$level = [ $root_id ];
		$seen  = [ $root_id => true ];
		$depth = 0;
		while ( [] !== $level && $depth < self::WALK_DEPTH ) {
			++$depth;
			$published = self::published_children( $level, $post_type, $limit - count( $found ) + count( $left_out ) );
			$found     = array_merge( $found, array_diff( $published, $left_out ) );
			if ( count( $found ) >= $limit ) {
				break;
			}
			$next  = array_keys( self::unpublished_children( $level, $post_type, self::count_cap() ) );
			$next  = $below ? array_merge( $next, array_intersect( $published, $left_out ) ) : array_diff( $next, $left_out );
			$level = array_values( array_filter( $next, static fn( int $id ): bool => ! isset( $seen[ $id ] ) ) );
			$seen += array_fill_keys( $level, true );
		}
		return array_slice( $found, 0, $limit );
	}

	/**
	 * Returns the IDs of live direct children, lowest first.
	 *
	 * @param int    $parent_id Parent post ID.
	 * @param string $post_type Post type name.
	 * @param int    $limit     Maximum IDs to return.
	 * @param int    $after_id  Return only IDs above this one.
	 * @return int[]
	 * @throws Read_Failed When the query failed.
	 */
	public static function live_children( int $parent_id, string $post_type, int $limit, int $after_id = 0 ): array {
		global $wpdb;

		if ( $limit < 1 ) {
			return [];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WP_Query can't page by ID; batches change these rows, so the result can't be cached.
		$answered = $wpdb->query(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = %s AND post_status NOT IN ( " . implode( ', ', array_fill( 0, count( self::NOT_LIVE ), '%s' ) ) . ' ) AND ID > %d ORDER BY ID ASC LIMIT %d',
				array_merge( [ $parent_id, $post_type ], self::NOT_LIVE, [ $after_id, $limit ] )
			)
		);

		return Ledger::looked_up( $answered, static fn( array $rows ): array => array_map( 'intval', array_column( $rows, 'ID' ) ) );
	}

	/**
	 * Returns live posts whose parent is missing or not live.
	 *
	 * @param string $post_type Post type name.
	 * @param int    $limit     Maximum IDs to return.
	 * @return int[]
	 * @throws Read_Failed When the query failed.
	 */
	public static function without_live_parent( string $post_type, int $limit ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WP_Query can't check the status of a parent.
		$answered = $wpdb->query(
			$wpdb->prepare(
				// DISTINCT reads each parent ID only once from the index, which is fast on large sites.
				"SELECT p.ID FROM ( SELECT DISTINCT post_parent AS ID FROM {$wpdb->posts} WHERE post_parent > 0 ) AS a LEFT JOIN {$wpdb->posts} AS parent ON parent.ID = a.ID JOIN {$wpdb->posts} AS p ON p.post_parent = a.ID WHERE ( parent.ID IS NULL OR parent.post_status IN ( " . implode( ', ', array_fill( 0, count( self::NOT_LIVE ), '%s' ) ) . ' ) ) AND p.post_type = %s AND p.post_status NOT IN ( ' . implode( ', ', array_fill( 0, count( self::NOT_LIVE ), '%s' ) ) . ' ) LIMIT %d',
				array_merge( self::NOT_LIVE, [ $post_type ], self::NOT_LIVE, [ $limit ] )
			)
		);

		return Ledger::looked_up( $answered, static fn( array $rows ): array => array_map( 'intval', array_column( $rows, 'ID' ) ) );
	}

	/**
	 * Returns the direct children to process when trashing a subtree: live ones,
	 * and ones already trashed by the same operation, which may still have live
	 * subpages.
	 *
	 * @param int    $parent_id Parent post ID.
	 * @param string $post_type Post type name.
	 * @param int    $limit     Maximum IDs to return.
	 * @param int    $after_id  Return only IDs above this one.
	 * @param string $marker    Meta key of the operation's marker.
	 * @return array{live:int[],marked:int[]}
	 * @throws Read_Failed When the query failed.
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

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WP_Query can't page by ID or match a status or a meta key; batches change these rows, so the result can't be cached.
		$answered = $wpdb->query(
			$wpdb->prepare(
				"SELECT ID, post_status FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = %s AND ID > %d AND ( post_status NOT IN ( " . implode( ', ', array_fill( 0, count( self::NOT_LIVE ), '%s' ) ) . " ) OR ( post_status = 'trash' AND EXISTS ( SELECT 1 FROM {$wpdb->postmeta} WHERE post_id = {$wpdb->posts}.ID AND meta_key = %s ) ) ) ORDER BY ID ASC LIMIT %d",
				array_merge( [ $parent_id, $post_type, $after_id ], self::NOT_LIVE, [ $marker, $limit ] )
			)
		);
		foreach ( Ledger::looked_up( $answered, static fn( array $rows ): array => $rows ) as $row ) {
			$kids[ self::is_live( (string) $row['post_status'] ) ? 'live' : 'marked' ][] = (int) $row['ID'];
		}
		return $kids;
	}

	/**
	 * Returns the IDs of direct children in any status, lowest first.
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
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_children() leaves out statuses excluded from search, such as trash and auto-draft.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = %s ORDER BY ID ASC LIMIT %d", $parent_id, $post_type, $limit ) );

		return array_map( 'intval', $ids );
	}

	/**
	 * Counts live direct children, up to a cap.
	 *
	 * @param int    $parent_id Parent post ID.
	 * @param string $post_type Post type name.
	 * @param int    $cap       Stop counting at this number.
	 * @return int
	 */
	public static function count_live_children( int $parent_id, string $post_type, int $cap ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WP_Query can't stop counting at a cap without loading the IDs.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM ( SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = %s AND post_status NOT IN ( " . implode( ', ', array_fill( 0, count( self::NOT_LIVE ), '%s' ) ) . ' ) LIMIT %d ) AS children',
				array_merge( [ $parent_id, $post_type ], self::NOT_LIVE, [ max( 1, $cap ) ] )
			)
		);
	}

	/**
	 * Counts live descendants level by level, stopping above the cap.
	 *
	 * @param int    $root_id   Root post ID.
	 * @param string $post_type Post type name.
	 * @param int    $cap       Stop counting past this number.
	 * @return int The count, or $cap + 1 when there are more.
	 * @throws Read_Failed When a query failed.
	 */
	public static function count_live_descendants( int $root_id, string $post_type, int $cap ): int {
		return self::count_live_below( [ $root_id ], [], $post_type, $cap );
	}

	/**
	 * Counts the live descendants of several posts level by level, stopping above
	 * the cap. Each post is counted once.
	 *
	 * @param int[]  $root_ids  Root post IDs.
	 * @param int[]  $excluded  IDs of posts that aren't counted. Their descendants are.
	 * @param string $post_type Post type name.
	 * @param int    $cap       Stop counting past this number.
	 * @param int[]  $left_out  IDs of posts that aren't counted, and neither are their descendants.
	 * @return int The count, or $cap + 1 when there are more.
	 * @throws Read_Failed When a query failed.
	 */
	public static function count_live_below( array $root_ids, array $excluded, string $post_type, int $cap, array $left_out = [] ): int {
		global $wpdb;

		$cap   = max( 1, $cap );
		$count = 0;
		$level = $root_ids;
		$skip  = array_fill_keys( $excluded, true );
		$seen  = array_fill_keys( array_merge( $root_ids, $left_out ), true );
		$depth = 0;

		while ( [] !== $level && $count <= $cap && $depth < self::WALK_DEPTH ) {
			++$depth;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WP_Query can't exclude a list of statuses.
			$answered = $wpdb->query(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts} WHERE post_parent IN ( " . implode( ', ', array_fill( 0, count( $level ), '%d' ) ) . ' ) AND post_type = %s AND post_status NOT IN ( ' . implode( ', ', array_fill( 0, count( self::NOT_LIVE ), '%s' ) ) . ' ) LIMIT %d',
					array_merge( $level, [ $post_type ], self::NOT_LIVE, [ $cap + 1 - $count + count( $seen ) + count( $skip ) ] )
				)
			);
			$ids      = Ledger::looked_up( $answered, static fn( array $rows ): array => array_map( 'intval', array_column( $rows, 'ID' ) ) );
			$level    = array_filter( $ids, static fn( int $id ): bool => ! isset( $seen[ $id ] ) );
			$seen    += array_fill_keys( $level, true );
			$count   += count( array_diff_key( array_flip( $level ), $skip ) );
		}

		return min( $count, $cap + 1 );
	}

	/**
	 * Returns the posts that have at least one live child.
	 *
	 * @param int[]  $ids       Post IDs.
	 * @param string $post_type Post type name.
	 * @return int[]
	 * @throws Read_Failed When the query failed.
	 */
	public static function with_live_children( array $ids, string $post_type ): array {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( [] === $ids ) {
			return [];
		}

		// Each subquery stops at the first child.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WordPress has no function that finds which of several posts have children.
		$answered = $wpdb->query(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p WHERE p.ID IN ( " . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . " ) AND ( SELECT 1 FROM {$wpdb->posts} c WHERE c.post_parent = p.ID AND c.post_type = %s AND c.post_status NOT IN ( " . implode( ', ', array_fill( 0, count( self::NOT_LIVE ), '%s' ) ) . ' ) LIMIT 1 ) = 1',
				array_merge( $ids, [ $post_type ], self::NOT_LIVE )
			)
		);

		$parents = Ledger::looked_up( $answered, static fn( array $rows ): array => array_map( 'intval', array_column( $rows, 'ID' ) ) );
		return array_values( array_intersect( $ids, $parents ) );
	}

	/**
	 * Returns the closest live ancestor of a post, or 0 for the top level.
	 *
	 * @param WP_Post $post Post object.
	 * @return int
	 * @throws Read_Failed When a read failed.
	 */
	public static function nearest_live_ancestor( WP_Post $post ): int {
		foreach ( self::ancestor_statuses( $post ) as $ancestor_id => $status ) {
			if ( self::is_live( $status ) ) {
				return $ancestor_id;
			}
		}
		return 0;
	}

	/**
	 * Returns a post's ancestors in the Trash, closest first.
	 *
	 * @param WP_Post $post Post object.
	 * @param int     $root ID of an ancestor to stop at, or 0 for none.
	 * @return int[]
	 * @throws Read_Failed When a read failed.
	 */
	public static function trashed_above( WP_Post $post, int $root = 0 ): array {
		$statuses = self::ancestor_statuses( $post );
		$place    = array_search( $root, array_keys( $statuses ), true );
		return array_keys( false === $place ? $statuses : array_slice( $statuses, 0, $place, true ), 'trash', true );
	}

	/**
	 * Returns the statuses of a post's ancestors, closest first. Stops at a missing
	 * post and at a loop in the parent data.
	 *
	 * @param WP_Post $post Post object.
	 * @return array<int,string> Statuses from the database, or '' for a missing post, keyed by post ID.
	 * @throws Read_Failed When a read failed.
	 */
	private static function ancestor_statuses( WP_Post $post ): array {
		global $wpdb;

		$statuses = [];
		$id       = (int) $post->post_parent;
		while ( $id > 0 && (int) $post->ID !== $id && ! isset( $statuses[ $id ] ) ) {
			$statuses[ $id ] = '';
			$above           = self::post( $id );
			$id              = null !== $above ? (int) $above->post_parent : 0;
		}
		if ( [] === $statuses ) {
			return [];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_post_status() can return a stale cached status when another request changed the post.
		$answered = $wpdb->query( $wpdb->prepare( "SELECT post_status, ID FROM {$wpdb->posts} WHERE ID IN ( " . implode( ', ', array_fill( 0, count( $statuses ), '%d' ) ) . ' )', array_keys( $statuses ) ) );
		foreach ( Ledger::looked_up( $answered, static fn( array $rows ): array => $rows ) as $row ) {
			$statuses[ (int) $row['ID'] ] = (string) $row['post_status'];
		}
		return $statuses;
	}

	/**
	 * Checks whether a status is live.
	 *
	 * @param string $status Post status, or '' when the post doesn't exist.
	 * @return bool
	 */
	public static function is_live( string $status ): bool {
		return '' !== $status && ! in_array( $status, self::NOT_LIVE, true );
	}

	/**
	 * Counts the live direct children of several posts in one query.
	 *
	 * @param int[]  $ids       Post IDs.
	 * @param string $post_type Post type name.
	 * @param int    $cap       Maximum count per post.
	 * @return array<int,int> Counts keyed by post ID.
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

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WordPress has no function that counts the children of several posts.
		$rows = $wpdb->get_results( $wpdb->prepare( implode( ' UNION ALL ', array_fill( 0, count( $ids ), "( SELECT %d AS parent_id, COUNT(*) AS children FROM ( SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = %s AND post_status NOT IN ( " . implode( ', ', array_fill( 0, count( self::NOT_LIVE ), '%s' ) ) . ' ) LIMIT %d ) AS c%d )' ) ), $args ), ARRAY_A );
		foreach ( (array) $rows as $row ) {
			$counts[ (int) $row['parent_id'] ] = (int) $row['children'];
		}

		return $counts;
	}

	/**
	 * Returns the live children of several parents, in menu order, then by title
	 * and ID. A failed read returns an empty array.
	 *
	 * @param int[]  $parent_ids Parent post IDs; 0 for the top level.
	 * @param string $post_type  Post type name.
	 * @param int    $limit      Maximum number of children to read.
	 * @return array<int,array{ID:string,post_parent:string,post_name:string,post_status:string}>
	 */
	public static function ordered_children( array $parent_ids, string $post_type, int $limit ): array {
		return self::children_read( $parent_ids, $post_type, $limit, static fn( $answered ): array => Database_Read::rows( $answered ) ?? [] );
	}

	/**
	 * Works like ordered_children(), but throws when a read fails.
	 *
	 * @param int[]  $parent_ids Parent post IDs; 0 for the top level.
	 * @param string $post_type  Post type name.
	 * @param int    $limit      Maximum number of children to read.
	 * @return array<int,array{ID:string,post_parent:string,post_name:string,post_status:string}>
	 * @throws Read_Failed When a read failed.
	 */
	public static function lookup_children( array $parent_ids, string $post_type, int $limit ): array {
		return self::children_read( $parent_ids, $post_type, $limit, static fn( $answered ): array => Ledger::looked_up( $answered, static fn( array $rows ): array => $rows ) );
	}

	/**
	 * Runs the queries of ordered_children() and lookup_children(). The first query
	 * limits the set by ID, so that the second sorts only those rows.
	 *
	 * @param int[]    $parent_ids Parent post IDs; 0 for the top level.
	 * @param string   $post_type  Post type name.
	 * @param int      $limit      Maximum number of children to read.
	 * @param callable $read       Converts the return value of $wpdb->query() to rows.
	 * @return array<int,array{ID:string,post_parent:string,post_name:string,post_status:string}>
	 */
	private static function children_read( array $parent_ids, string $post_type, int $limit, callable $read ): array {
		global $wpdb;

		$parent_ids = array_values( array_unique( array_map( 'intval', $parent_ids ) ) );
		if ( [] === $parent_ids || $limit < 1 ) {
			return [];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_posts() can't tell a failed read from an empty result.
		$answered = $wpdb->query(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_parent IN ( " . implode( ', ', array_fill( 0, count( $parent_ids ), '%d' ) ) . ' ) AND post_type = %s AND post_status NOT IN ( ' . implode( ', ', array_fill( 0, count( self::NOT_LIVE ), '%s' ) ) . ' ) ORDER BY post_parent ASC, ID ASC LIMIT %d',
				array_merge( $parent_ids, [ $post_type ], self::NOT_LIVE, [ $limit ] )
			)
		);
		$ids      = array_map( 'intval', array_column( $read( $answered ), 'ID' ) );
		if ( [] === $ids ) {
			return [];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_posts() can't tell a failed read from an empty result.
		$answered = $wpdb->query(
			$wpdb->prepare(
				"SELECT ID, post_parent, post_name, post_status FROM {$wpdb->posts} WHERE ID IN ( " . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' ) ORDER BY menu_order ASC, post_title ASC, ID ASC',
				$ids
			)
		);
		return $read( $answered );
	}

	/**
	 * Returns live descendants in tree order: each page is followed by its own
	 * subpages. Above the cap, the levels closest to the root are kept.
	 *
	 * @param int    $root_id   Root post ID.
	 * @param string $post_type Post type name.
	 * @param int    $cap       Maximum number of IDs to return.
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

		// A parent loop can return the same page twice; list it once.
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
	 * Formats a count as plain text, such as "1,000", or "1,000+" when more exist.
	 * Entities that number_format_i18n() returns in some locales are decoded.
	 *
	 * @param int  $count  The count, not above the cap.
	 * @param bool $capped Whether more exist.
	 * @return string Plain text.
	 */
	public static function format_count( int $count, bool $capped = false ): string {
		$number = html_entity_decode( number_format_i18n( $count ), ENT_QUOTES, 'UTF-8' );
		/* translators: %s: a number that is a lower bound, such as 1,000. */
		return $capped ? sprintf( __( '%s+', 'kiln-hierarchy-guard' ), $number ) : $number;
	}
}
