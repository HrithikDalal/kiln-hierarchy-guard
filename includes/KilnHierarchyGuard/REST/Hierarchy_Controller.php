<?php
/**
 * REST routes about one post's hierarchy.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\REST;

use KilnHierarchyGuard\Overview;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Subtree;
use KilnHierarchyGuard\Trash\Operations;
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
 * Backs the editor panel, the Quick Edit warning, the trash dialog and the
 * Tree view's subpages, 50 at a time with tree=1. Every route is read-only
 * and needs edit rights on the post it reads.
 */
final class Hierarchy_Controller {

	public const NAMESPACE   = 'kiln-hierarchy-guard/v1';
	public const MAX_PREVIEW = 50;

	/**
	 * Overview builder.
	 *
	 * @var Overview
	 */
	private Overview $overview;

	/**
	 * Constructor.
	 *
	 * @param Overview $overview Overview builder.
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
					// The Tree view reads only the subpages, without the editor panel's fields.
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
				// A POST, as the dialog sends it: a whole screen of IDs is too long for a URL. It only reads.
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'trash_preview' ],
				'permission_callback' => [ $this, 'can_trash_some' ],
				'args'                => [
					'ids' => [
						'type'     => 'array',
						'items'    => [
							'type'    => 'integer',
							'minimum' => 1,
						],
						// A list screen shows at most 999 rows, every one sent; the preview reads the first 50 and counts the rest in more.
						'maxItems' => 1000,
						'required' => true,
					],
				],
			]
		);
	}

	/**
	 * Whether the current user may trash posts of some supported type: the
	 * preview answers only those who can, and checks each page it reads.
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
	 * Whether the current user may edit the requested post of a supported type.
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
	 * GET /posts/{id}/hierarchy: the editor panel's summary, or with tree=1
	 * only one page of the subpages.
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
	 * POST /trash-preview: what trashing each of the given pages would do to its subpages.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function trash_preview( WP_REST_Request $request ): WP_REST_Response {
		$cap    = Subtree::count_cap();
		$ids    = array_values( array_unique( array_map( 'absint', (array) $request['ids'] ) ) );
		$more   = max( 0, count( $ids ) - self::MAX_PREVIEW );
		$ids    = array_slice( $ids, 0, self::MAX_PREVIEW );
		$pages  = [];
		$total  = 0;
		$capped = $more > 0;
		// The trash moves at most one batch inline across every page it trashes; check no more.
		$checks = Operations::threshold();

		_prime_post_caches( $ids, false, false );
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post instanceof WP_Post || 'trash' === $post->post_status || ! Post_Types::is_supported( (string) $post->post_type ) || ! current_user_can( 'delete_post', $id ) ) {
				continue;
			}
			$type     = (string) $post->post_type;
			$children = Subtree::count_live_children( $id, $type, $cap + 1 );
			if ( 0 === $children ) {
				continue;
			}

			// Every page shares one budget, so a large selection stays one capped walk.
			$budget      = max( 1, $cap - $total );
			$descendants = Subtree::count_live_descendants( $id, $type, $budget );
			$total      += min( $descendants, $budget );
			$capped      = $capped || $descendants > $budget;

			$pages[] = $this->preview_page( $post, $children, $descendants, $budget, $checks );
		}

		return new WP_REST_Response(
			[
				'pages'  => $pages,
				'more'   => $more,
				'total'  => [
					'count'  => min( $total, $cap ),
					'capped' => $capped || $total > $cap,
				],
				'policy' => Settings::trash_policy(),
				'cap'    => $cap,
			]
		);
	}

	/**
	 * The preview of one page with subpages.
	 *
	 * @param WP_Post $post        Page.
	 * @param int     $children    Live children, up to the cap plus one.
	 * @param int     $descendants Live descendants, up to the budget plus one.
	 * @param int     $budget      The cap the descendants were counted against.
	 * @param int     $checks      Capability checks left for this request; reduced here.
	 * @return array<string,mixed>
	 */
	private function preview_page( WP_Post $post, int $children, int $descendants, int $budget, int &$checks ): array {
		$id   = (int) $post->ID;
		$type = (string) $post->post_type;
		$to   = Trash_Handler::moves_under( $post );
		$path = Paths::url( $type, Paths::untrashed_uri( $post ) );

		// The trash leaves a subpage the user can't edit (moving) or delete (trashing) where it is.
		$checked = $checks > 0 ? Subtree::live_children( $id, $type, $checks ) : [];
		$checks -= count( $checked );
		_prime_post_caches( $checked, false, false );

		return [
			'id'          => $id,
			'title'       => Overview::title( $id ),
			'path'        => '' !== $path ? Paths::relative( $path ) : '',
			'policy'      => Trash_Handler::policy_for( $post ),
			'children'    => min( $children, Subtree::count_cap() ),
			'descendants' => [
				'count'  => min( $descendants, $budget ),
				'capped' => $descendants > $budget,
			],
			'fallback'    => self::fallback( $descendants, $budget ),
			'to'          => $to > 0 ? Overview::ref( $to ) : null,
			'example'     => '' !== $path ? self::example( $post, $to, $checked ) : null,
		] + self::denied( $checked );
	}

	/**
	 * Whether trashing the subpages too would move them up instead, past the
	 * cap, whatever the page's own policy, as the dialog offers each policy;
	 * null when the page was counted against what was left of the shared
	 * budget, so only a full cap can tell.
	 *
	 * @param int $descendants Live descendants, up to the budget plus one.
	 * @param int $budget      The cap the descendants were counted against.
	 * @return bool|null
	 */
	private static function fallback( int $descendants, int $budget ): ?bool {
		if ( $descendants > $budget && $budget < Subtree::count_cap() ) {
			return null;
		}
		return Trash_Handler::effective_policy( Settings::POLICY_TRASH_CHILDREN, $descendants )['fallback'];
	}

	/**
	 * Whether the user can't edit, or can't delete, any of the subpages checked.
	 *
	 * @param int[] $checked Subpages checked.
	 * @return array{denied:bool,denied_trash:bool}
	 */
	private static function denied( array $checked ): array {
		$denied = [
			'denied'       => false,
			'denied_trash' => false,
		];
		foreach ( $checked as $child_id ) {
			$denied['denied']       = $denied['denied'] || ! current_user_can( 'edit_post', $child_id );
			$denied['denied_trash'] = $denied['denied_trash'] || ! current_user_can( 'delete_post', $child_id );
		}
		return $denied;
	}

	/**
	 * What a URL change looks like, on the first published subpage: a draft
	 * has no URL to change. The subpage's URL now, where moving up takes
	 * it, and where it stays while the page is in the Trash, under core's
	 * trashed slug.
	 *
	 * @param WP_Post $post    Page.
	 * @param int     $to      The page its subpages would move under, or 0.
	 * @param int[]   $checked Subpages checked, the ones looked at first.
	 * @return array{from:string,to:string,kept:string}|null
	 */
	private static function example( WP_Post $post, int $to, array $checked ): ?array {
		$type = (string) $post->post_type;
		foreach ( [] !== $checked ? $checked : Subtree::live_children( (int) $post->ID, $type, 1 ) as $candidate ) {
			$child = get_post( $candidate );
			if ( $child instanceof WP_Post && 'publish' === $child->post_status && '' !== $child->post_name ) {
				$slug   = (string) $child->post_name;
				$base   = $to > 0 ? Paths::uri( get_post( $to ) ) . '/' : '';
				$parent = get_post( (int) $post->post_parent );
				$above  = $parent instanceof WP_Post ? Paths::untrashed_uri( $parent ) . '/' : '';
				return [
					'from' => Paths::relative( Paths::url( $type, Paths::untrashed_uri( $post ) . '/' . $slug ) ),
					'to'   => Paths::relative( Paths::url( $type, $base . $slug ) ),
					'kept' => Paths::relative( Paths::url( $type, $above . Paths::trashed_slug( $post ) . '/' . $slug ) ),
				];
			}
		}
		return null;
	}
}
