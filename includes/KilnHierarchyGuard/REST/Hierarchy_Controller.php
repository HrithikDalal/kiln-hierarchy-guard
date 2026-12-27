<?php
/**
 * REST routes for a post's hierarchy.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\REST;

use KilnHierarchyGuard\Overview;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Read_Failed;
use KilnHierarchyGuard\Redirects\Server;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Subtree;
use KilnHierarchyGuard\Trash\Operations;
use KilnHierarchyGuard\Trash\Special_Pages;
use KilnHierarchyGuard\Trash\Trash_Handler;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Provides data for the editor panel, Quick Edit, the trash dialog and the Tree
 * view. All routes are read-only.
 */
final class Hierarchy_Controller {

	public const NAMESPACE   = 'kiln-hierarchy-guard/v1';
	public const MAX_PREVIEW = 50;

	/**
	 * Builds the hierarchy summary.
	 *
	 * @var Overview
	 */
	private Overview $overview;

	/**
	 * Constructor.
	 *
	 * @param Overview $overview Builds the hierarchy summary.
	 */
	public function __construct( Overview $overview ) {
		$this->overview = $overview;
	}

	/**
	 * Hooks into core.
	 */
	public function register(): void {
		add_action( 'rest_api_init', [ $this, 'routes' ] );
	}

	/**
	 * Registers the routes.
	 */
	public function routes(): void {
		$id = [
			'type'     => 'integer',
			'minimum'  => 1,
			'required' => true,
		];
		// List screens display up to 999 rows.
		$list = [
			'type'     => 'array',
			'items'    => [
				'type'    => 'integer',
				'minimum' => 1,
			],
			'maxItems' => 1000,
		];

		register_rest_route(
			self::NAMESPACE,
			'/posts/(?P<id>\d+)/hierarchy',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'hierarchy' ],
				'permission_callback' => [ $this, 'can_edit' ],
				'args'                => [
					'id'                => $id,
					'children_page'     => [
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					],
					'children_per_page' => [
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => Overview::MAX_CHILDREN_PER_PAGE,
						'default' => Overview::CHILDREN_PER_PAGE,
					],
					// Returns only the subpages, for the Tree view.
					'tree'              => [
						'type'    => 'boolean',
						'default' => false,
					],
				],
			]
		);

		register_rest_route(
			self::NAMESPACE,
			'/trash-preview',
			[
				// POST, because the list of IDs can be too long for a URL.
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'trash_preview' ],
				'permission_callback' => [ $this, 'can_trash_some' ],
				'args'                => [
					// The first MAX_PREVIEW pages are described. The total covers all of them.
					'ids'      => array_merge( $list, [ 'required' => true ] ),
					// Other pages that are trashed together with these. None of them is counted as a subpage.
					'selected' => array_merge( $list, [ 'default' => [] ] ),
				],
			]
		);
	}

	/**
	 * Checks whether the user can delete posts of a supported type. Each post is
	 * checked separately in trash_preview().
	 *
	 * @return bool
	 */
	public function can_trash_some(): bool {
		foreach ( Post_Types::supported() as $type ) {
			$object = get_post_type_object( $type );
			if ( null !== $object && current_user_can( $object->cap->delete_posts ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Checks whether the user can edit the requested post.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function can_edit( WP_REST_Request $request ) {
		$post = get_post( (int) $request['id'] );
		if ( ! $post instanceof WP_Post || ! Post_Types::is_supported( (string) $post->post_type ) ) {
			return new WP_Error( 'rest_post_invalid_id', __( 'Invalid post ID.', 'kiln-hierarchy-guard' ), [ 'status' => 404 ] );
		}
		if ( ! current_user_can( 'edit_post', (int) $post->ID ) ) {
			return new WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to edit this post.', 'kiln-hierarchy-guard' ), [ 'status' => rest_authorization_required_code() ] );
		}
		return true;
	}

	/**
	 * Returns the hierarchy summary of a post, or only one page of its subpages
	 * when `tree` is set.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function hierarchy( WP_REST_Request $request ): WP_REST_Response {
		$post = get_post( (int) $request['id'] );
		if ( true === $request['tree'] ) {
			return new WP_REST_Response( $this->overview->subpages( $post, (int) $request['children_page'], (int) $request['children_per_page'] ) );
		}
		return new WP_REST_Response( $this->overview->describe( $post, (int) $request['children_page'], (int) $request['children_per_page'] ) );
	}

	/**
	 * Returns what trashing the given pages would do to their subpages. The total
	 * counts each subpage once.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function trash_preview( WP_REST_Request $request ) {
		try {
			return $this->preview( $request );
		} catch ( Read_Failed ) {
			// The script displays its own message for this error.
			return new WP_Error( 'kiln_hierarchy_guard_unreadable', '', [ 'status' => 503 ] );
		}
	}

	/**
	 * Builds the response of trash_preview().
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 * @throws Read_Failed When a read failed.
	 */
	private function preview( WP_REST_Request $request ): WP_REST_Response {
		$cap    = Subtree::count_cap();
		$all    = array_values( array_unique( array_map( 'absint', (array) $request['ids'] ) ) );
		$listed = array_merge( $all, array_map( 'absint', (array) $request['selected'] ) );
		$ids    = array_slice( $all, 0, self::MAX_PREVIEW );
		$past   = array_slice( $all, self::MAX_PREVIEW );
		$pages  = [];
		$roots  = self::parents( $past );
		$read   = 0;
		// One batch is moved per request, so only as many subpages are checked.
		$checks = Operations::threshold();

		_prime_post_caches( $ids, false, false );
		foreach ( $ids as $id ) {
			$post = self::trashable( $id );
			if ( null === $post ) {
				continue;
			}
			$type             = (string) $post->post_type;
			$roots[ $type ][] = $id;
			$children         = Subtree::count_live_children( $id, $type, $cap + 1 );
			if ( 0 === $children ) {
				continue;
			}

			// All pages share the count cap, which limits the total number of posts read.
			$budget      = max( 1, $cap - $read );
			$descendants = Subtree::count_live_descendants( $id, $type, $budget );
			$read       += min( $descendants, $budget );
			$pages[]     = $this->preview_page( $post, $children, $descendants, $budget, $checks, $listed );
		}

		$total = self::count_below( $roots, $listed, $cap );
		$found = array_merge( ...array_values( $roots ) );
		$stay  = self::staying( $found, $listed );
		$moved = [] !== $stay ? self::count_below( $roots, $listed, $cap, $stay ) : $total;

		return new WP_REST_Response(
			[
				'pages'  => $pages,
				'more'   => count( $past ),
				'total'  => [
					'count'   => min( $total, $cap ),
					'staying' => self::count_staying( min( $total, $cap ), $moved, $total > $cap && [] !== $stay ),
					'capped'  => $total > $cap,
					'front'   => self::has_front_page( $found, $stay ),
				],
				'policy' => Settings::applied_trash_policy(),
				'cap'    => $cap,
			]
		);
	}

	/**
	 * Returns a page that the user can trash.
	 *
	 * @param int $id Post ID.
	 * @return WP_Post|null Null when it is missing, in the Trash, not supported or not permitted.
	 */
	private static function trashable( int $id ): ?WP_Post {
		$post = get_post( $id );
		return $post instanceof WP_Post && 'trash' !== $post->post_status && Post_Types::is_supported( (string) $post->post_type ) && current_user_can( 'delete_post', $id ) ? $post : null;
	}

	/**
	 * Returns the pages that have subpages and that the user can trash. The number
	 * of queries doesn't depend on the number of IDs.
	 *
	 * @param int[] $ids Post IDs.
	 * @return array<string,int[]> IDs keyed by post type.
	 * @throws Read_Failed When a query failed.
	 */
	private static function parents( array $ids ): array {
		$parents = [];
		foreach ( Post_Types::supported() as $type ) {
			$found = Subtree::with_live_children( $ids, $type );
			_prime_post_caches( $found, false, false );
			$parents[ $type ] = array_values( array_filter( $found, static fn( int $id ): bool => self::trashable( $id )?->post_type === $type ) );
		}
		return $parents;
	}

	/**
	 * Returns the live special pages below any of the given pages. They stay out of
	 * the Trash unless they are selected themselves.
	 *
	 * @param int[] $ids      IDs of the pages.
	 * @param int[] $selected IDs of all selected pages.
	 * @return int[]
	 */
	private static function staying( array $ids, array $selected ): array {
		return array_filter( array_diff( Operations::special_ids(), $selected ), static fn( int $page ): bool => Subtree::is_live( (string) get_post_status( $page ) ) && [] !== array_intersect( $ids, get_post_ancestors( $page ) ) );
	}

	/**
	 * Returns how many of the counted subpages stay out of the Trash.
	 *
	 * @param int  $count Number of subpages counted.
	 * @param int  $moved Number of subpages counted without the ones that stay.
	 * @param bool $some  Whether at least one stays although the count stopped at its maximum.
	 * @return int
	 */
	private static function count_staying( int $count, int $moved, bool $some ): int {
		return max( $some ? 1 : 0, $count - $moved );
	}

	/**
	 * Counts the live subpages of several pages, each once.
	 *
	 * @param array<string,int[]> $roots    IDs of the pages, keyed by post type.
	 * @param int[]               $excluded IDs of subpages that aren't counted. Their subpages are.
	 * @param int                 $cap      Stop counting a post type past this number.
	 * @param int[]               $left_out IDs of subpages that aren't counted, and neither are their subpages.
	 * @return int
	 * @throws Read_Failed When a query failed.
	 */
	private static function count_below( array $roots, array $excluded, int $cap, array $left_out = [] ): int {
		$count = 0;
		foreach ( $roots as $type => $ids ) {
			$count += Subtree::count_live_below( $ids, $excluded, (string) $type, $cap, $left_out );
		}
		return $count;
	}

	/**
	 * Returns the preview of one page.
	 *
	 * @param WP_Post $post        The page.
	 * @param int     $children    Number of subpages, up to the cap plus one.
	 * @param int     $descendants Number of descendants, up to the budget plus one.
	 * @param int     $budget      Maximum number of descendants counted.
	 * @param int     $checks      Remaining number of subpages to check, by reference.
	 * @param int[]   $selected    IDs of all selected pages.
	 * @return array<string,mixed>
	 * @throws Read_Failed When the subpages or ancestors could not be read.
	 */
	private function preview_page( WP_Post $post, int $children, int $descendants, int $budget, int &$checks, array $selected ): array {
		$id   = (int) $post->ID;
		$type = (string) $post->post_type;
		$to   = Trash_Handler::moves_under( $post );
		$path = Paths::url( $type, Paths::untrashed_uri( $post ), Server::front( $id ) );

		// Subpages that the user can't edit or delete stay where they are.
		$checked = $checks > 0 ? Subtree::live_children( $id, $type, $checks ) : [];
		$checks -= count( $checked );
		_prime_post_caches( $checked, false, false );
		$count    = min( $descendants, $budget );
		$staying  = self::staying( [ $id ], $selected );
		$trashed  = [] !== $staying ? Subtree::count_live_below( [ $id ], [], $type, $budget, $staying ) : $descendants;
		$fallback = self::fallback( $descendants, $budget );

		$denied = self::denied( $checked, $staying );
		// With too many subpages to trash, they move up instead, which needs only the permission to edit them.
		$denied['denied_trash'] = true === $fallback ? $denied['denied'] : $denied['denied_trash'];

		return [
			'id'          => $id,
			'title'       => Overview::title( $id ),
			'path'        => '' !== $path ? Paths::relative( $path ) : '',
			'policy'      => Trash_Handler::policy_for( $post ),
			'children'    => min( $children, Subtree::count_cap() ),
			'descendants' => [
				'count'  => $count,
				'capped' => $descendants > $budget,
			],
			// The front page, posts page and privacy policy page, and the pages below them.
			'staying'     => self::count_staying( $count, $trashed, null === $fallback && [] !== $staying ),
			'only'        => 1 === $children ? self::only( $id, $staying ) : null,
			'front'       => self::has_front_page( [ $id ], $staying ),
			'fallback'    => $fallback,
			'to'          => $to > 0 ? Overview::ref( $to ) : null,
			'example'     => '' !== $path ? self::example( $post, $to, $checked ) : null,
		] + $denied;
	}

	/**
	 * Returns which special page the only subpage of a page is.
	 *
	 * @param int   $id      ID of the page.
	 * @param int[] $staying IDs of the special pages that stay out of the Trash.
	 * @return string|null A Special_Pages constant, or null when the subpage is another page.
	 */
	private static function only( int $id, array $staying ): ?string {
		foreach ( array_intersect( Special_Pages::ids(), $staying ) as $name => $page ) {
			if ( wp_get_post_parent_id( $page ) === $id ) {
				return $name;
			}
		}
		return null;
	}

	/**
	 * Checks whether the front page is directly below any of the given pages and
	 * keeps its URL.
	 *
	 * @param int[] $ids     IDs of the pages.
	 * @param int[] $staying IDs of the special pages that stay out of the Trash.
	 * @return bool
	 */
	private static function has_front_page( array $ids, array $staying ): bool {
		$front = Special_Pages::fixed_front_page();
		return in_array( $front, $staying, true ) && in_array( wp_get_post_parent_id( $front ), $ids, true );
	}

	/**
	 * Checks whether the page has too many descendants to trash them, so they would
	 * be moved up instead. Returns null when the count stopped at a budget below
	 * the cap.
	 *
	 * @param int $descendants Number of descendants, up to the budget plus one.
	 * @param int $budget      Maximum number of descendants counted.
	 * @return bool|null
	 */
	private static function fallback( int $descendants, int $budget ): ?bool {
		if ( $descendants > $budget && $budget < Subtree::count_cap() ) {
			return null;
		}
		return Trash_Handler::effective_policy( Settings::POLICY_TRASH_CHILDREN, $descendants )['fallback'];
	}

	/**
	 * Checks whether there are subpages that the user can't edit or can't delete.
	 *
	 * @param int[] $checked IDs of the subpages to check.
	 * @param int[] $staying IDs of the subpages that stay out of the Trash for every user.
	 * @return array{denied:bool,denied_trash:bool}
	 */
	private static function denied( array $checked, array $staying ): array {
		$denied = [
			'denied'       => false,
			'denied_trash' => false,
		];
		foreach ( $checked as $child_id ) {
			$denied['denied']       = $denied['denied'] || ! current_user_can( 'edit_post', $child_id );
			$denied['denied_trash'] = $denied['denied_trash'] || ( ! in_array( $child_id, $staying, true ) && ! current_user_can( 'delete_post', $child_id ) );
		}
		return $denied;
	}

	/**
	 * Returns example URLs for the first published subpage that isn't the front
	 * page: its current URL, its URL after moving up, and its URL while the page is
	 * in the Trash.
	 *
	 * @param WP_Post $post    The page.
	 * @param int     $to      ID of the page that the subpages would move under, or 0.
	 * @param int[]   $checked IDs of the subpages to look at. If empty, the first subpage is read.
	 * @return array{from:string,to:string,kept:string}|null
	 * @throws Read_Failed When the subpages could not be read.
	 */
	private static function example( WP_Post $post, int $to, array $checked ): ?array {
		$type       = (string) $post->post_type;
		$candidates = [] !== $checked ? $checked : Subtree::live_children( (int) $post->ID, $type, 1 );
		foreach ( array_diff( $candidates, [ Operations::front_page_id() ] ) as $candidate ) {
			$child = get_post( $candidate );
			if ( $child instanceof WP_Post && 'publish' === $child->post_status && '' !== $child->post_name ) {
				$slug   = (string) $child->post_name;
				$base   = $to > 0 ? Paths::uri( get_post( $to ) ) . '/' : '';
				$parent = get_post( (int) $post->post_parent );
				$above  = $parent instanceof WP_Post ? Paths::untrashed_uri( $parent ) . '/' : '';
				$front  = Server::front( $candidate );
				return [
					'from' => Paths::relative( Paths::url( $type, Paths::untrashed_uri( $post ) . '/' . $slug, $front ) ),
					'to'   => Paths::relative( Paths::url( $type, $base . $slug, $front ) ),
					'kept' => Paths::relative( Paths::url( $type, $above . Paths::trashed_slug( $post ) . '/' . $slug, $front ) ),
				];
			}
		}
		return null;
	}
}
