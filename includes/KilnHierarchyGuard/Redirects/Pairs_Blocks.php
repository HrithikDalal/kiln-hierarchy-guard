<?php
/**
 * Finds the moved pages of a change.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Redirects;

use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Read_Failed;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Subtree;
use KilnHierarchyGuard\Trash\Change_Log;
use KilnHierarchyGuard\Trash\Markers;
use KilnHierarchyGuard\Trash\Trash_Handler;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Returns one block for each page that was moved or trashed in a change. A
 * block contains the old path, the page it redirects to, the new base path, and
 * the subpages below it.
 */
final class Pairs_Blocks {

	/**
	 * Checks whether a change of this type creates redirects. After a restore, the
	 * original URLs work again.
	 *
	 * @param string $action One of the Change_Log::ACTION_ constants.
	 * @return bool
	 */
	public static function lists_pairs( string $action ): bool {
		return match ( $action ) {
			Change_Log::ACTION_SAVE, Change_Log::ACTION_TRASH => true,
			Change_Log::ACTION_RESTORE => false,
		};
	}

	/**
	 * Returns the blocks of a change. A restore has none.
	 *
	 * @param array<string,mixed> $change Change from Change_Log.
	 * @param bool                $gone   Set to true when pages it needs were permanently deleted; no blocks are returned then.
	 * @return array<int,array<string,mixed>> Blocks.
	 */
	public static function change_blocks( array $change, bool &$gone = false ): array {
		$gone = false;
		return match ( $change['action'] ) {
			Change_Log::ACTION_SAVE    => self::save_blocks( $change, $gone ),
			Change_Log::ACTION_TRASH   => self::trash_blocks( $change, $gone ),
			Change_Log::ACTION_RESTORE => [],
		};
	}

	/**
	 * Returns the blocks of a save: one for each page with an old path, with its
	 * current subpages. Permanently deleted pages are left out.
	 *
	 * @param array<string,mixed> $change Save change from Change_Log.
	 * @param bool                $gone   Set to true when only permanently deleted pages had an old path.
	 * @return array<int,array<string,mixed>> Blocks.
	 */
	private static function save_blocks( array $change, bool &$gone ): array {
		$ids = array_map( 'intval', array_keys( (array) $change['roots'] ) );
		Batch_Resolver::prime_with_ancestors( $ids );

		$blocks  = [];
		$deleted = false;
		foreach ( (array) $change['roots'] as $root ) {
			$id   = (int) $root['root'];
			$post = get_post( $id );
			if ( '' === (string) ( $root['path'] ?? '' ) ) {
				continue;
			}
			if ( ! $post instanceof WP_Post ) {
				$deleted = true;
				continue;
			}
			$blocks[] = [
				'old'      => Paths::normalize( (string) $root['path'] ),
				'head'     => $id,
				// Displayed only when the page isn't published.
				'reason'   => Pairs::REASON_UNPUBLISHED,
				'base'     => Paths::uri( $post ),
				'from'     => $id,
				'children' => [],
				'capped'   => false,
			];
		}
		$gone = $deleted && [] === $blocks;
		return $blocks;
	}

	/**
	 * Returns the blocks of a trash: one for each root page that is still in the
	 * Trash and whose subpages were moved up.
	 *
	 * @param array<string,mixed> $change Trash change from Change_Log.
	 * @param bool                $gone   Set to true when such a page was permanently deleted.
	 * @return array<int,array<string,mixed>> Blocks.
	 */
	private static function trash_blocks( array $change, bool &$gone ): array {
		[ $all, $roots ] = self::reparent_roots( (array) $change['roots'] );
		if ( [] === $roots ) {
			return [];
		}

		// Permanently deleted pages are missing from the result.
		$statuses = self::statuses( array_keys( $all ) );
		if ( self::a_mover_is_deleted( $roots, $statuses ) ) {
			$gone = true;
			return [];
		}
		$roots      = array_filter( $roots, static fn( int $root_id ): bool => 'trash' === ( $statuses[ $root_id ] ?? '' ), ARRAY_FILTER_USE_KEY );
		$overflowed = false;
		$moved      = self::moved_children( array_keys( $roots ), (string) $change['post_type'], $overflowed );

		$blocks  = [];
		$targets = [];
		foreach ( $roots as $root_id => $root ) {
			// The new parent may have been trashed or deleted later.
			$to       = self::live_target( (int) $root['to'], $all, $statuses, $targets );
			$blocks[] = self::trash_block( $root, $to, $moved[ $root_id ] ?? [], $overflowed );
		}
		return $blocks;
	}

	/**
	 * Returns all root pages of a change, and those whose subpages were moved up,
	 * both keyed by ID.
	 *
	 * @param array<int,array<string,mixed>> $entries Root page entries of the change.
	 * @return array{0:array<int,array<string,mixed>>,1:array<int,array<string,mixed>>} All, then the ones that moved their subpages up.
	 */
	private static function reparent_roots( array $entries ): array {
		$all   = [];
		$roots = [];
		foreach ( $entries as $root ) {
			$all[ (int) $root['root'] ] = $root;
			if ( Settings::POLICY_REPARENT === ( $root['policy'] ?? '' ) && '' !== (string) ( $root['path'] ?? '' ) ) {
				$roots[ (int) $root['root'] ] = $root;
			}
		}
		return [ $all, $roots ];
	}

	/**
	 * Checks whether a root page whose subpages were moved up was permanently
	 * deleted. The original slugs of its subpages are deleted with it.
	 *
	 * @param array<int,array<string,mixed>> $roots    Root pages whose subpages were moved up, keyed by ID.
	 * @param array<int,string>              $statuses Post statuses keyed by root page ID. Deleted pages are missing.
	 * @return bool
	 */
	private static function a_mover_is_deleted( array $roots, array $statuses ): bool {
		foreach ( $roots as $root_id => $root ) {
			if ( ! isset( $statuses[ $root_id ] ) && (int) ( $root['counts']['moved'] ?? 0 ) > 0 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Returns the block of a trashed root page.
	 *
	 * @param array<string,mixed>                $root     The root page's entry.
	 * @param int                                $to       ID of the page that the subpages are under now, or 0 for the top level.
	 * @param array<int,array<string,mixed>>     $children The moved subpages with their original slugs.
	 * @param bool                               $capped   Whether the number of moved subpages is above the cap.
	 * @return array<string,mixed> Block.
	 */
	private static function trash_block( array $root, int $to, array $children, bool $capped ): array {
		$parent = $to > 0 ? get_post( $to ) : null;
		return [
			'old'      => Paths::normalize( (string) $root['path'] ),
			'head'     => 0,
			'reason'   => Pairs::REASON_TRASH,
			'base'     => $parent instanceof WP_Post ? Paths::uri( $parent ) : '',
			'from'     => 0,
			'children' => $children,
			'capped'   => $capped,
		];
	}

	/**
	 * Returns the current statuses of posts from the database.
	 *
	 * @param int[] $ids Post IDs.
	 * @return array<int,string> Statuses keyed by post ID. Deleted posts are missing.
	 * @throws Read_Failed When the query failed.
	 */
	private static function statuses( array $ids ): array {
		global $wpdb;

		$ids = array_map( 'intval', $ids );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_post_status() can return a stale cached status and can't report a failed read.
		$answered = $wpdb->query(
			$wpdb->prepare(
				"SELECT ID, post_status FROM {$wpdb->posts} WHERE ID IN ( " . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' )',
				$ids
			)
		);
		$rows     = Ledger::looked_up( $answered, static fn( array $rows ): array => $rows );

		$out = [];
		foreach ( $rows as $row ) {
			$out[ (int) $row['ID'] ] = (string) $row['post_status'];
		}
		return $out;
	}

	/**
	 * Returns the subpages that were moved up from each root page and aren't in the
	 * Trash, with their original slugs.
	 *
	 * @param int[]  $root_ids   IDs of the trashed root pages.
	 * @param string $type       Post type name.
	 * @param bool   $overflowed Set to true when there are more moved subpages than the count cap.
	 * @return array<int,array<int,array{id:int,parent:int,segment:string,slug:string,status:string}>>
	 */
	private static function moved_children( array $root_ids, string $type, bool &$overflowed ): array {
		$found = self::moved_markers( $root_ids, $overflowed );
		if ( [] === $found ) {
			return [];
		}

		$root_ids = array_map( 'intval', $root_ids );
		$root_of  = [];
		$original = [];
		foreach ( $found as $id => $moves ) {
			$root            = self::left_root( $moves, $root_ids );
			$root_of[ $id ]  = $root;
			$original[ $id ] = (string) $moves[ $root ]['original'];
		}

		$out = [];
		foreach ( self::rows( array_keys( $root_of ), $type ) as $row ) {
			$id                       = (int) $row['ID'];
			$slug                     = '' !== $original[ $id ] ? $original[ $id ] : (string) $row['post_name'];
			$out[ $root_of[ $id ] ][] = Pairs::node( $row, $slug );
		}
		return $out;
	}

	/**
	 * Returns the decoded moved markers of the root pages.
	 *
	 * @param int[] $root_ids   IDs of the trashed root pages.
	 * @param bool  $overflowed Set to true when there are more markers than the count cap.
	 * @return array<int,array<int,array{to:int,original:string,assigned:string,time:int}>> Markers keyed by subpage ID, then by root page ID.
	 * @throws Read_Failed When the query failed.
	 */
	private static function moved_markers( array $root_ids, bool &$overflowed ): array {
		global $wpdb;

		$overflowed = false;
		if ( [] === $root_ids ) {
			return [];
		}
		$keys = [];
		foreach ( $root_ids as $root_id ) {
			$keys[ Markers::moved_key( (int) $root_id ) ] = (int) $root_id;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The metadata API can't search by key across posts.
		$answered   = $wpdb->query(
			$wpdb->prepare(
				"SELECT meta_key, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ( " . implode( ', ', array_fill( 0, count( $keys ), '%s' ) ) . ' ) LIMIT %d',
				array_merge( array_keys( $keys ), [ Subtree::count_cap() + 1 ] )
			)
		);
		$markers    = Ledger::looked_up( $answered, static fn( array $rows ): array => $rows );
		$overflowed = count( $markers ) > Subtree::count_cap();

		$found = [];
		foreach ( $markers as $marker ) {
			$found[ (int) $marker['post_id'] ][ $keys[ (string) $marker['meta_key'] ] ] = Markers::decode_moved( (string) $marker['meta_value'] );
		}
		return $found;
	}

	/**
	 * Returns the root page that a subpage was moved from. If several root pages of
	 * a bulk trash moved it, this is the first one.
	 *
	 * @param array<int,array{to:int,original:string,assigned:string,time:int}> $moves    Markers of the subpage, keyed by root page ID.
	 * @param int[]                                                            $root_ids IDs of the trashed root pages.
	 * @return int Root page ID.
	 */
	private static function left_root( array $moves, array $root_ids ): int {
		if ( count( $moves ) > 1 ) {
			$tos = array_map( static fn( array $moved ): int => (int) $moved['to'], $moves );
			foreach ( $moves as $candidate => $moved ) {
				if ( in_array( (int) $moved['to'], $root_ids, true ) && ! in_array( (int) $candidate, $tos, true ) ) {
					return (int) $candidate;
				}
			}
		}
		return (int) array_key_first( $moves );
	}

	/**
	 * Returns the page that a root page's subpages are under now. If the page they
	 * were moved to has since been trashed or deleted, this is the page that they
	 * were moved to next.
	 *
	 * @param int                            $to       ID of the page they were first moved to, or 0 for the top level.
	 * @param array<int,array<string,mixed>> $all      All root pages of the change, keyed by ID.
	 * @param array<int,string>              $statuses Post statuses keyed by root page ID. Deleted pages are missing.
	 * @param array<int,int>                 $memo     Results found so far, keyed by $to; updated.
	 * @return int Page ID, or 0 for the top level.
	 */
	private static function live_target( int $to, array $all, array $statuses, array &$memo ): int {
		$start = $to;
		if ( isset( $memo[ $start ] ) ) {
			return $memo[ $start ];
		}
		$seen = [];
		while ( $to > 0 && ! isset( $seen[ $to ] ) ) {
			$seen[ $to ] = true;
			if ( $to !== $start && isset( $memo[ $to ] ) ) {
				$to = $memo[ $to ];
				break;
			}
			if ( isset( $all[ $to ] ) && ! isset( $statuses[ $to ] ) ) {
				$to = (int) $all[ $to ]['to'];
				continue;
			}
			$page = get_post( $to );
			if ( $page instanceof WP_Post ) {
				$to = 'trash' === $page->post_status ? Trash_Handler::trash_moved_under( $page ) : $to;
				break;
			}
			if ( ! isset( $all[ $to ] ) ) {
				break;
			}
			$to = (int) $all[ $to ]['to'];
		}
		$memo[ $start ] = $to;
		return $to;
	}

	/**
	 * Returns the posts with the given IDs that aren't in the Trash, by menu order
	 * and title.
	 *
	 * @param int[]  $ids  Post IDs.
	 * @param string $type Post type name.
	 * @return array<int,array<string,string>>
	 * @throws Read_Failed When the query failed.
	 */
	private static function rows( array $ids, string $type ): array {
		global $wpdb;

		$ids = array_map( 'intval', $ids );
		if ( [] === $ids ) {
			return [];
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_posts() can't tell a failed read from an empty result.
		$answered = $wpdb->query(
			$wpdb->prepare(
				"SELECT ID, post_parent, post_name, post_status FROM {$wpdb->posts} WHERE ID IN ( " . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' ) AND post_type = %s AND post_status NOT IN ( ' . implode( ', ', array_fill( 0, count( Subtree::NOT_LIVE ), '%s' ) ) . ' ) ORDER BY menu_order ASC, post_title ASC, ID ASC',
				array_merge( $ids, [ $type ], Subtree::NOT_LIVE )
			)
		);
		return Ledger::looked_up( $answered, static fn( array $rows ): array => $rows );
	}
}
