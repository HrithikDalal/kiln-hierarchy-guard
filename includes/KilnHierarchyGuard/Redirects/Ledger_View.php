<?php
/**
 * What the resolver's rules read.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Redirects;

use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The facts Rules::resolve() asks for: the ledger, posts and core's path
 * lookups. The resolver the server runs reads them live (Live_View), and
 * passes on the ledger's KilnHierarchyGuard\Read_Failed for a lookup that
 * failed; a list of pairs reads them ahead for every path at once
 * (Prefetched_View).
 */
interface Ledger_View {

	/**
	 * What a path used to lead to, as Ledger::find() answers it: the newest
	 * post not in the trash that holds it or, with none, the root list.
	 *
	 * @param string $post_type Post type name.
	 * @param string $prefix    Normalized path.
	 * @return int|null Post ID, Rules::ROOT when the path is in the root list, null when unknown.
	 */
	public function find( string $post_type, string $prefix ): ?int;

	/**
	 * The override on the record find() answered with, as Ledger::target() reads it.
	 *
	 * @param string $post_type Post type name.
	 * @param string $prefix    Normalized path.
	 * @param int    $hit       What find() answered: the holder, or Rules::ROOT.
	 * @return array{url:string,code:int}|null
	 */
	public function target( string $post_type, string $prefix, int $hit ): ?array;

	/**
	 * Whether a post in the trash holds a path, as Ledger::held_in_trash() answers it.
	 *
	 * @param string $post_type Post type name.
	 * @param string $prefix    Normalized path.
	 * @return bool
	 */
	public function held_in_trash( string $post_type, string $prefix ): bool;

	/**
	 * The posts in the trash that hold a path, as Ledger::trashed_holders() answers it.
	 *
	 * @param string $post_type Post type name.
	 * @param string $prefix    Normalized path.
	 * @return int[]
	 */
	public function trashed_holders( string $post_type, string $prefix ): array;

	/**
	 * Whether the newest entry for a path is held by a post in the trash, as Ledger::newest_in_trash() answers it.
	 *
	 * @param string $post_type Post type name.
	 * @param string $prefix    Normalized path.
	 * @return bool
	 */
	public function newest_in_trash( string $post_type, string $prefix ): bool;

	/**
	 * A post, or null when there is none.
	 *
	 * @param int $id Post ID.
	 * @return WP_Post|null
	 */
	public function post( int $id ): ?WP_Post;

	/**
	 * A post's path, as Paths::uri() builds it.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	public function uri( WP_Post $post ): string;

	/**
	 * The post get_page_by_path( $candidate, OBJECT, [ $post_type ] ) finds.
	 *
	 * @param string $candidate Normalized path.
	 * @param string $post_type Post type name.
	 * @return WP_Post|null
	 */
	public function page_by_path( string $candidate, string $post_type ): ?WP_Post;
}
