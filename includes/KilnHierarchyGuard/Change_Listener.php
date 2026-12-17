<?php
/**
 * Turns core post hooks into ledger writes.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard;

use KilnHierarchyGuard\Redirects\Batch_Resolver;
use KilnHierarchyGuard\Trash\Change_Log;
use KilnHierarchyGuard\Trash\Markers;
use KilnHierarchyGuard\Trash\Request;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Records URL changes. Every handler returns as early and as cheaply as it
 * can. A save that records an old path is also the current user's latest
 * change, so the redirects it needs can be offered right after it.
 */
final class Change_Listener {

	/**
	 * Ledger.
	 *
	 * @var Ledger
	 */
	private Ledger $ledger;

	/**
	 * The change log the redirects a save needs are offered from.
	 *
	 * @var Change_Log
	 */
	private Change_Log $log;

	/**
	 * Posts a status change took into or out of the trash in this request, by
	 * ID: core's trash hooks that follow it have nothing left to drop.
	 *
	 * @var array<int,true>
	 */
	private array $crossed = [];

	/**
	 * The path every page of this request's Bulk Edit had before its first
	 * save, by ID, with the selection it was read for.
	 *
	 * @var array{ids:string,paths:array<int,string>}|null
	 */
	private ?array $bulk = null;

	/**
	 * REST route callbacks running now: a save inside one is the block
	 * editor's, or another REST client's.
	 *
	 * @var int
	 */
	private int $rest = 0;

	/**
	 * Constructor.
	 *
	 * @param Ledger     $ledger Ledger.
	 * @param Change_Log $log    Change log.
	 */
	public function __construct( Ledger $ledger, Change_Log $log ) {
		$this->ledger = $ledger;
		$this->log    = $log;
	}

	/**
	 * Hooks into core.
	 */
	public function register(): void {
		add_action( 'post_updated', [ $this, 'on_post_updated' ], 10, 3 );
		add_action( 'before_delete_post', [ $this, 'on_before_delete' ], 10, 2 );
		add_action( 'transition_post_status', [ $this, 'on_status_changed' ], 10, 3 );
		add_action( 'trashed_post', [ $this, 'on_holder_changed' ] );
		add_action( 'untrashed_post', [ $this, 'on_holder_changed' ] );
		add_filter( 'rest_request_before_callbacks', [ $this, 'enter_rest' ] );
		add_filter( 'rest_request_after_callbacks', [ $this, 'leave_rest' ] );
	}

	/**
	 * A REST route callback is about to run.
	 *
	 * @param mixed $response The response so far, unchanged.
	 * @return mixed
	 */
	public function enter_rest( $response ) {
		++$this->rest;
		return $response;
	}

	/**
	 * A REST route callback has run.
	 *
	 * @param mixed $response The response, unchanged.
	 * @return mixed
	 */
	public function leave_rest( $response ) {
		$this->rest = max( 0, $this->rest - 1 );
		return $response;
	}

	/**
	 * Records the old path of a post whose slug or parent changed, and, once
	 * the ledger holds that path on the post, the save as the current user's
	 * latest change: the post at its old path under its new parent. With no
	 * user, as in cron, nothing is shown. In a Bulk Edit the old path is the
	 * one the page had before the request, as a parent saved before its
	 * subpage would otherwise give the subpage a path it had only inside it.
	 * The change says where the save was made; a screen that shows it in
	 * place, the block editor's or Quick Edit's, records it as shown.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $after   Post after the update.
	 * @param WP_Post $before  Post before the update.
	 */
	public function on_post_updated( int $post_id, WP_Post $after, WP_Post $before ): void {
		if ( ! Post_Types::is_supported( (string) $after->post_type ) ) {
			return;
		}
		if ( $after->post_name === $before->post_name && (int) $after->post_parent === (int) $before->post_parent ) {
			return;
		}
		// Read at the request's first save that moved anything, before any check that may skip it.
		$bulk_path = $this->bulk_path( $post_id, $before );
		if ( 'trash' === $before->post_status || 'trash' === $after->post_status ) {
			return;
		}
		if ( 'publish' === $before->post_status ) {
			// A published page moved or renamed onto a path takes it; a page being published takes it in on_status_changed().
			$this->ledger->claim( $after );
		}
		if ( ! Paths::is_recordable( $before ) ) {
			return;
		}

		$path = $bulk_path ?? Paths::uri( $before );
		$this->ledger->record( $post_id, $path );
		$this->ledger->prune( $post_id );

		// Only an old path the ledger now holds on the post is redirected to it; anything else is no change to offer.
		$user = get_current_user_id();
		if ( $user > 0 && $this->ledger->holds( $post_id, $path ) ) {
			$origin = $this->origin();
			$this->log->record(
				$user,
				Change_Log::ACTION_SAVE,
				(string) $after->post_type,
				[
					'root'   => $post_id,
					'to'     => (int) $after->post_parent,
					'path'   => $path,
					'policy' => '',
					'counts' => Change_Log::empty_counts(),
				],
				$origin,
				Change_Log::ORIGIN_EDITOR === $origin || ( Change_Log::ORIGIN_LIST === $origin && wp_doing_ajax() )
			);
		}
	}

	/**
	 * Where a save is being made: inside a REST route, as the block editor
	 * saves; the Pages list's Quick Edit or Bulk Edit; the classic editor's
	 * form; or anywhere else.
	 *
	 * @return string One of the Change_Log::ORIGIN_ constants.
	 */
	private function origin(): string {
		if ( $this->rest > 0 ) {
			return Change_Log::ORIGIN_EDITOR;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read only; core checked the save's own nonce before saving.
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		if ( wp_doing_ajax() ) {
			return 'inline-save' === $action ? Change_Log::ORIGIN_LIST : Change_Log::ORIGIN_OTHER;
		}
		if ( '' !== Request::bulk_edit_key() ) {
			return Change_Log::ORIGIN_LIST;
		}
		return 'post.php' === ( $GLOBALS['pagenow'] ?? '' ) && 'editpost' === $action ? Change_Log::ORIGIN_CLASSIC : Change_Log::ORIGIN_OTHER;
	}

	/**
	 * In a Bulk Edit, the path a page had before the request. At its first
	 * save that changed a slug or parent nothing else has moved yet, so every
	 * selected page's path is read then, the saved page's from before its
	 * save, in one query per level. Outside a Bulk Edit, null at no cost.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $before  Post before the update.
	 * @return string|null
	 */
	private function bulk_path( int $post_id, WP_Post $before ): ?string {
		$key = Request::bulk_edit_key();
		if ( '' === $key ) {
			return null;
		}
		if ( null === $this->bulk || $key !== $this->bulk['ids'] ) {
			$ids = Request::bulk_edit_ids();
			Batch_Resolver::prime_with_ancestors( $ids );
			$as_before = [ $post_id => $before ];
			$paths     = [];
			foreach ( $ids as $id ) {
				$post = $as_before[ $id ] ?? get_post( $id );
				if ( $post instanceof WP_Post ) {
					$paths[ $id ] = Paths::uri( $post, $as_before );
				}
			}
			$this->bulk = [
				'ids'   => $key,
				'paths' => $paths,
			];
		}
		return $this->bulk['paths'][ $post_id ] ?? null;
	}

	/**
	 * Before core re-parents a deleted post's children, records the paths they
	 * used to live under on their new parent, or in the root list.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post being deleted.
	 */
	public function on_before_delete( int $post_id, WP_Post $post ): void {
		if ( ! Post_Types::is_supported( (string) $post->post_type ) ) {
			return;
		}
		if ( ! Paths::pretty() ) {
			return;
		}
		if ( ! $this->has_children( $post_id, (string) $post->post_type ) ) {
			return;
		}

		// A subpage trashed together with its parent: a page it was carried to
		// could be deleted next, so each of its own subpages keeps its URL from
		// before the trash itself. Only the trash-the-subpages policy makes such
		// a row, and only for a subtree within the count cap.
		if ( Markers::has_trashed_row( $post_id ) ) {
			$this->record_on_children( $post_id, (string) $post->post_type );
			return;
		}

		$paths = array_merge( [ Paths::uri( $post ), Paths::untrashed_uri( $post ) ], $this->ledger->paths_for( $post_id ) );
		$paths = array_unique(
			array_filter(
				$paths,
				static fn( string $path ): bool => '' !== $path && ! Paths::has_trashed_segment( $path )
			)
		);

		foreach ( $paths as $path ) {
			$this->ledger->record_alias( (string) $post->post_type, (int) $post->post_parent, $path );
		}
	}

	/**
	 * Records each direct child's path from before the trash on the child,
	 * for a child that was published then: one in the trash by the status
	 * core kept from before its trash.
	 *
	 * @param int    $post_id   The post being deleted.
	 * @param string $post_type Its post type.
	 */
	private function record_on_children( int $post_id, string $post_type ): void {
		$ids = Subtree::children_in_any_status( $post_id, $post_type, Subtree::count_cap() );

		Ledger::deferred(
			function () use ( $ids ): void {
				// Primes posts and their meta a hundred at a time, so no one query reads the whole cap.
				foreach ( array_chunk( $ids, 100 ) as $chunk ) {
					_prime_post_caches( $chunk, false, true );
					foreach ( $chunk as $id ) {
						$child = get_post( $id );
						if ( ! $child instanceof WP_Post ) {
							continue;
						}
						$was = 'trash' === $child->post_status ? (string) get_post_meta( $id, '_wp_trash_meta_status', true ) : (string) $child->post_status;
						if ( 'publish' === $was ) {
							$this->ledger->record( $id, Paths::untrashed_uri( $child ) );
						}
					}
				}
			}
		);
	}

	/**
	 * A page that was not published is published: it takes its path from
	 * whatever page recorded it (Ledger::claim()). Or a post went into or out
	 * of the trash by a status change, as wp_update_post(), WP-CLI's `post
	 * update` and the REST API make it with no wp_trash_post() or
	 * wp_untrash_post(): see on_holder_changed(). Core's own trash and restore
	 * make the same change first.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       Post.
	 */
	public function on_status_changed( string $new_status, string $old_status, WP_Post $post ): void {
		if ( $new_status === $old_status ) {
			return;
		}
		if ( 'publish' === $new_status ) {
			// A page published, or published again, takes its path.
			$this->ledger->claim( $post );
		}
		if ( 'trash' !== $new_status && 'trash' !== $old_status ) {
			return;
		}
		$this->crossed[ (int) $post->ID ] = true;
		$this->drop_lookups( (int) $post->ID, (string) $post->post_type );
	}

	/**
	 * A post that holds ledger entries went to the trash or came back: the
	 * ledger's cached lookups may name it, or a holder it hid, so they are
	 * dropped. Trashing a page with no subpages writes nothing to the ledger.
	 * When the status change before this hook dropped them, nothing is left to do.
	 *
	 * @param int $post_id Post ID.
	 */
	public function on_holder_changed( int $post_id ): void {
		if ( isset( $this->crossed[ $post_id ] ) ) {
			unset( $this->crossed[ $post_id ] );
			return;
		}
		$type = get_post_type( $post_id );
		if ( false !== $type ) {
			$this->drop_lookups( $post_id, $type );
		}
	}

	/**
	 * Drops the ledger's cached lookups when a supported post holds any entry.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $post_type Post type name.
	 */
	private function drop_lookups( int $post_id, string $post_type ): void {
		if ( Post_Types::is_supported( $post_type ) && Ledger::has_entries( $post_id ) ) {
			Ledger::invalidate();
		}
	}

	/**
	 * Whether a post has at least one child of the same type, in any status:
	 * core re-parents trashed and auto-draft children too.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $post_type Post type name.
	 */
	private function has_children( int $post_id, string $post_type ): bool {
		return [] !== Subtree::children_in_any_status( $post_id, $post_type, 1 );
	}
}
