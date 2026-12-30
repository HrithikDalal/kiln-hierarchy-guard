<?php
/**
 * Listens for post changes and records old URLs.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard;

use KilnHierarchyGuard\Redirects\Batch_Resolver;
use KilnHierarchyGuard\Trash\Change_Log;
use KilnHierarchyGuard\Trash\Guard;
use KilnHierarchyGuard\Trash\Markers;
use KilnHierarchyGuard\Trash\Request;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Records old paths in the ledger when posts are moved, renamed, published,
 * trashed or deleted.
 */
final class Change_Listener {

	/**
	 * Maximum number of earlier paths checked per save, newest first.
	 */
	private const EARLIER_PATHS = 50;

	/**
	 * Ledger.
	 *
	 * @var Ledger
	 */
	private Ledger $ledger;

	/**
	 * Change log.
	 *
	 * @var Change_Log
	 */
	private Change_Log $log;

	/**
	 * IDs of posts whose status change in this request already cleared the cached
	 * lookups.
	 *
	 * @var array<int,true>
	 */
	private array $crossed = [];

	/**
	 * Selected page IDs of the current Bulk Edit and their paths before it.
	 *
	 * @var array{ids:int[],paths:array<int,string>}|null
	 */
	private ?array $bulk = null;

	/**
	 * Pages that Nested Pages moved in this request, as they were before, keyed by ID.
	 *
	 * @var array<int,WP_Post>
	 */
	private array $sorted = [];

	/**
	 * Number of REST route callbacks currently running.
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
		add_action( 'nestedpages_post_order_updated', [ $this, 'on_nested_pages_sorted' ], 10, 4 );
		add_filter( 'rest_request_before_callbacks', [ $this, 'enter_rest' ] );
		add_filter( 'rest_request_after_callbacks', [ $this, 'leave_rest' ] );
	}

	/**
	 * Counts a REST route callback that is about to run.
	 *
	 * @param mixed $response The response so far, unchanged.
	 * @return mixed
	 */
	public function enter_rest( $response ) {
		++$this->rest;
		return $response;
	}

	/**
	 * Counts down a REST route callback that has finished.
	 *
	 * @param mixed $response The response, unchanged.
	 * @return mixed
	 */
	public function leave_rest( $response ) {
		$this->rest = max( 0, $this->rest - 1 );
		return $response;
	}

	/**
	 * Records a post's old path when its slug or parent changes, and logs the save
	 * as the current user's latest change. For a post without a public URL, the old
	 * paths of the published pages below it are recorded instead. In
	 * Settings::MODE_WARN, only removes entries that are out of date.
	 *
	 * @param int          $post_id Post ID.
	 * @param WP_Post|null $after   Post after the update, or null when core could not read it.
	 * @param WP_Post      $before  Post before the update.
	 */
	public function on_post_updated( int $post_id, ?WP_Post $after, WP_Post $before ): void {
		if ( null === $after || ! Post_Types::is_supported( (string) $after->post_type ) ) {
			return;
		}
		if ( $after->post_name === $before->post_name && (int) $after->post_parent === (int) $before->post_parent ) {
			return;
		}
		// Must run for the first changed page, even one that the checks below skip.
		$bulk_path = $this->bulk_path( $post_id, $before );
		if ( 'trash' === $before->post_status || 'trash' === $after->post_status ) {
			return;
		}
		if ( 'publish' === $before->post_status ) {
			// Remove other entries for the path this page now uses.
			$this->claim( $after );
		}
		$paths = Subpage_Urls::old_paths( $before, $bulk_path ?? Paths::uri( $before, $this->sorted ) );
		if ( [] === $paths ) {
			return;
		}

		if ( Settings::only_warns() ) {
			$this->ledger->prune_all( $post_id, $paths );
			return;
		}

		$this->record_save( $after, $paths, $before );
	}

	/**
	 * Handles a page that the Nested Pages plugin wrote directly to the database. It
	 * writes every page in its list, parents first. During this action, the cache
	 * still has the page's old parent.
	 *
	 * @param mixed $post_id   Post ID.
	 * @param mixed $parent_id New parent ID.
	 * @param mixed $position  Position in the list. Not used.
	 * @param mixed $filtered  Whether the list was filtered. Its parents aren't written.
	 */
	public function on_nested_pages_sorted( $post_id, $parent_id, $position = 0, $filtered = false ): void {
		$before = get_post( (int) $post_id );
		if ( $filtered || ! $before instanceof WP_Post || (int) $parent_id === (int) $before->post_parent ) {
			return;
		}
		clean_post_cache( $before );
		$this->on_post_updated( (int) $before->ID, get_post( (int) $before->ID ), $before );
		$this->sorted[ (int) $before->ID ] = $before;
	}

	/**
	 * Records the old paths of a save and logs it.
	 *
	 * @param WP_Post           $after  The saved page.
	 * @param array<int,string> $paths  Result of Subpage_Urls::old_paths().
	 * @param WP_Post           $before The page before the save.
	 */
	private function record_save( WP_Post $after, array $paths, WP_Post $before ): void {
		$held = $this->ledger->record_all( $paths );
		try {
			Ledger::deferred( fn() => $this->record_earlier( $paths, $before ) );
		} catch ( Read_Failed $e ) {
			Option_Writer::report( __METHOD__, $e );
		}
		$back = $this->ledger->prune_all( (int) $after->ID, $paths );

		// Log the change only when the ledger holds an old path or held the new one.
		if ( [] !== $held || $back ) {
			$this->log_save( $after, $held + [ (int) $after->ID => '' ], $back );
		}
	}

	/**
	 * Records the paths that a page had below earlier paths of the pages above it,
	 * because their redirects lead to where the page was before the save. For example,
	 * when `about` was renamed to `company` and `company/team` now moves, `about/team`
	 * is recorded for it too. Leaves out paths with a record and those of another page.
	 *
	 * @param array<int,string> $paths  Result of Subpage_Urls::old_paths().
	 * @param WP_Post           $before The page before the save.
	 * @throws Read_Failed When a query failed.
	 */
	private function record_earlier( array $paths, WP_Post $before ): void {
		$type = (string) $before->post_type;
		$left = self::EARLIER_PATHS;
		foreach ( $this->unrecorded_paths( $paths, $before ) as [ $id, $path, $moved ] ) {
			if ( --$left < 0 ) {
				return;
			}
			if ( null === $this->ledger->holders( $type, $path )[ $path ] && null === get_page_by_path( $path, OBJECT, $type ) && $this->ledger->record( $id, $path ) && $moved ) {
				Former_Paths::add_mark( $id, $type, $path );
			}
		}
	}

	/**
	 * Returns the paths of earlier_paths() without a record. After each one that the
	 * caller records, it returns the records below the page's old path, moved below
	 * that path. A redirect uses the longest recorded path, so the new record would
	 * hide them.
	 *
	 * @param array<int,string> $paths  Result of Subpage_Urls::old_paths().
	 * @param WP_Post           $before The page before the save.
	 * @return iterable<array{0:int,1:string,2:bool}> Post ID, path, and whether it is a moved record.
	 * @throws Read_Failed When a query failed.
	 */
	private function unrecorded_paths( array $paths, WP_Post $before ): iterable {
		$type = (string) $before->post_type;
		$rows = null;
		foreach ( $this->earlier_paths( $paths, $before ) as [ $id, $path ] ) {
			if ( $this->ledger->holds( $id, $path ) ) {
				continue;
			}
			yield [ $id, $path, false ];
			if ( ! $this->ledger->holds( $id, $path ) ) {
				continue;
			}
			$rows ??= $this->records_below( $type, $this->path_before( $before ) );
			foreach ( $rows as $row ) {
				if ( str_starts_with( $row['meta_value'], $paths[ $id ] . '/' ) ) {
					yield [ (int) $row['post_id'], $path . substr( $row['meta_value'], strlen( $paths[ $id ] ) ), true ];
				}
			}
		}
	}

	/**
	 * Returns the newest records below a path.
	 *
	 * @param string $type Post type name.
	 * @param string $path Normalized path.
	 * @return array<int,array<string,string>> Rows with `post_id` and `meta_value`.
	 * @throws Read_Failed When the query failed.
	 */
	private function records_below( string $type, string $path ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The metadata API can't search by the start of a value.
		$answered = $wpdb->query( $wpdb->prepare( "SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm FORCE INDEX ( meta_key ) STRAIGHT_JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key LIKE %s AND pm.meta_value LIKE %s AND p.post_type = %s ORDER BY pm.meta_id DESC LIMIT %d", $wpdb->esc_like( Ledger::KEY_PREFIX ) . '%', $wpdb->esc_like( $path . '/' ) . '%', $type, self::EARLIER_PATHS ) );
		return Ledger::looked_up( $answered, static fn( array $rows ): array => $rows );
	}

	/**
	 * Returns the path that a page had before the save.
	 *
	 * @param WP_Post $page The page.
	 * @return string Normalized path.
	 */
	private function path_before( WP_Post $page ): string {
		return $this->bulk['paths'][ (int) $page->ID ] ?? Paths::uri( $page, $this->sorted );
	}

	/**
	 * Returns the paths for record_earlier(), newest first.
	 *
	 * @param array<int,string> $paths  Result of Subpage_Urls::old_paths().
	 * @param WP_Post           $before The page before the save.
	 * @return iterable<array{0:int,1:string}> Post ID and path.
	 * @throws Read_Failed When the query failed.
	 */
	private function earlier_paths( array $paths, WP_Post $before ): iterable {
		$above = [];
		foreach ( [ $before, ...array_filter( array_map( 'get_post', get_post_ancestors( $before ) ) ) ] as $page ) {
			$above[ (int) $page->ID ] = $this->path_before( $page );
		}
		$levels = array_flip( array_keys( $above ) );
		$lowest = count( $above );
		foreach ( Former_Paths::of( array_keys( $above ) ) as $earlier ) {
			$holder = $earlier['holder'];
			// A page further down has a newer path, so it wasn't below this one yet.
			if ( $earlier['below'] || $levels[ $holder ] > $lowest || ( $paths[ $holder ] ?? '' ) === $earlier['path'] ) {
				continue;
			}
			$lowest = $levels[ $holder ];
			foreach ( $paths as $id => $path ) {
				if ( str_starts_with( $path . '/', $above[ $holder ] . '/' ) && ! Paths::has_trashed_segment( $earlier['path'] ) ) {
					yield [ $id, $earlier['path'] . substr( $path, strlen( $above[ $holder ] ) ) ];
				}
			}
		}
	}

	/**
	 * Logs a save as the current user's latest change.
	 *
	 * @param WP_Post           $after The saved page.
	 * @param array<int,string> $paths Old paths keyed by post ID. The path is empty for a saved page that had no public URL.
	 * @param bool              $back  Whether pages are back at an earlier URL.
	 */
	private function log_save( WP_Post $after, array $paths, bool $back ): void {
		$user = get_current_user_id();
		if ( 0 === $user ) {
			return;
		}
		$origin = $this->origin();
		foreach ( $paths as $id => $path ) {
			$this->log->record(
				$user,
				Change_Log::ACTION_SAVE,
				(string) $after->post_type,
				[
					'root'   => $id,
					'to'     => (int) wp_get_post_parent_id( $id ),
					'path'   => $path,
					'policy' => '',
					'counts' => Change_Log::empty_counts(),
					'back'   => $back,
				],
				$origin,
				Change_Log::ORIGIN_EDITOR === $origin || ( Change_Log::ORIGIN_LIST === $origin && wp_doing_ajax() )
			);
		}
	}

	/**
	 * Returns where the current save was made.
	 *
	 * @return string One of the Change_Log::ORIGIN_ constants.
	 */
	private function origin(): string {
		if ( $this->rest > 0 ) {
			return Change_Log::ORIGIN_EDITOR;
		}
		if ( doing_action( 'wp_ajax_inline-save' ) || [] !== Request::bulk_edit_ids() ) {
			return Change_Log::ORIGIN_LIST;
		}
		return did_action( 'admin_action_editpost' ) ? Change_Log::ORIGIN_CLASSIC : Change_Log::ORIGIN_OTHER;
	}

	/**
	 * Returns a page's path from before the current Bulk Edit, or null outside one.
	 * All selected pages are read at the first save, because saving a parent
	 * changes its subpages' paths.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $before  Post before the update.
	 * @return string|null
	 */
	private function bulk_path( int $post_id, WP_Post $before ): ?string {
		$ids = Request::bulk_edit_ids();
		if ( [] === $ids ) {
			return null;
		}
		if ( null === $this->bulk || $ids !== $this->bulk['ids'] ) {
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
				'ids'   => $ids,
				'paths' => $paths,
			];
		}
		return $this->bulk['paths'][ $post_id ] ?? null;
	}

	/**
	 * Records the paths of a post about to be deleted on its parent, or in the root
	 * list, where core moves its children. If the page was trashed with its parent,
	 * its children record their own paths instead, in every mode. In
	 * Settings::MODE_WARN, the page's own path is recorded only if it was trashed in
	 * another mode. Paths recorded earlier are always copied.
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

		// A page trashed with its subpages: each subpage records its own old path, because the new parent could be deleted next.
		if ( Markers::has_trashed_row( $post_id ) ) {
			$this->record_on_children( $post_id, (string) $post->post_type );
			return;
		}

		$own   = self::records_own_path( $post ) ? [ Paths::uri( $post ), Paths::untrashed_uri( $post ) ] : [];
		$paths = array_merge( $own, Database_Read::twice( fn(): array => $this->ledger->paths_for( $post_id ), [] ) );
		$paths = array_unique(
			array_filter(
				$paths,
				static fn( string $path ): bool => '' !== $path && ! Paths::has_trashed_segment( $path )
			)
		);

		foreach ( $paths as $path ) {
			try {
				$this->ledger->record_alias( (string) $post->post_type, (int) $post->post_parent, $path );
			} catch ( Write_Failed $e ) {
				Option_Writer::report( __METHOD__, $e );
			}
		}
		Former_Paths::add_below_deleted( $post, $own );
	}

	/**
	 * Checks whether the path of a page about to be deleted is recorded. Pages in the
	 * Trash follow the mode in which they were trashed when MODE_WARN is selected now.
	 *
	 * @param WP_Post $post Post being deleted.
	 * @return bool
	 */
	private static function records_own_path( WP_Post $post ): bool {
		if ( ! Settings::only_warns() ) {
			return true;
		}
		return ! Subtree::is_live( (string) $post->post_status ) && ! Markers::is_unrecorded( (int) $post->ID );
	}

	/**
	 * Removes other entries for a post's path. A failed write is only reported, so
	 * that core can finish the save.
	 *
	 * @param WP_Post $post The post that now uses the path.
	 */
	private function claim( WP_Post $post ): void {
		try {
			$this->ledger->claim( $post );
		} catch ( Write_Failed $e ) {
			Option_Writer::report( __METHOD__, $e );
		}
	}

	/**
	 * Records the pre-trash path of each direct child that was published.
	 *
	 * @param int    $post_id   ID of the post being deleted.
	 * @param string $post_type Post type name.
	 */
	private function record_on_children( int $post_id, string $post_type ): void {
		$ids = Subtree::children_in_any_status( $post_id, $post_type, Subtree::count_cap() );

		Ledger::deferred(
			function () use ( $ids ): void {
				// Prime the post and meta caches 100 posts at a time.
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
	 * Removes other entries for a post's path when it is published. When it enters or
	 * leaves the trash, marks whether its path stays unrecorded and clears cached
	 * lookups.
	 *
	 * @param string       $new_status New status.
	 * @param string       $old_status Old status.
	 * @param WP_Post|null $post       Post, or null when core could not read it.
	 */
	public function on_status_changed( string $new_status, string $old_status, ?WP_Post $post ): void {
		if ( null === $post || $new_status === $old_status ) {
			return;
		}
		if ( 'publish' === $new_status ) {
			$this->claim( $post );
		}
		if ( 'trash' !== $new_status && 'trash' !== $old_status ) {
			return;
		}
		if ( Post_Types::is_supported( (string) $post->post_type ) ) {
			// Subpages trashed by a job aren't marked.
			Markers::set_unrecorded( (int) $post->ID, ! Subtree::is_live( $new_status ) && Settings::only_warns() && ! Guard::covers( (int) $post->ID ) );
		}
		$this->crossed[ (int) $post->ID ] = true;
		$this->drop_lookups( (int) $post->ID, (string) $post->post_type );
	}

	/**
	 * Clears cached lookups when a post is trashed or restored, unless
	 * on_status_changed() already did.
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
	 * Clears the ledger's cached lookups if a supported post has entries.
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
	 * Checks whether a post has a child of the same type in any status.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $post_type Post type name.
	 * @return bool
	 */
	private function has_children( int $post_id, string $post_type ): bool {
		return [] !== Subtree::children_in_any_status( $post_id, $post_type, 1 );
	}
}
