<?php
/**
 * Shared fixtures for tests that trash and restore pages.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Trash\Change_Log;
use KilnHierarchyGuard\Trash\Markers;
use KilnHierarchyGuard\Trash\Request;

/**
 * Creates pages and simulates core's trash, restore and save requests.
 */
trait Trash_Fixtures {

	/**
	 * Creates a tree of pages: company / about / { team / leadership, history }.
	 *
	 * @return array<string,int> Page IDs keyed by slug.
	 */
	protected function make_tree(): array {
		$ids               = [];
		$ids['company']    = $this->page( 'company' );
		$ids['about']      = $this->page( 'about', $ids['company'] );
		$ids['team']       = $this->page( 'team', $ids['about'] );
		$ids['history']    = $this->page( 'history', $ids['about'] );
		$ids['leadership'] = $this->page( 'leadership', $ids['team'] );
		return $ids;
	}

	/**
	 * Creates a page.
	 *
	 * @param string $slug      Slug.
	 * @param int    $parent_id Parent page ID.
	 * @param string $status    Post status.
	 * @return int Page ID.
	 */
	protected function page( string $slug, int $parent_id = 0, string $status = 'publish' ): int {
		return self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => $slug,
				'post_title'  => ucfirst( $slug ),
				'post_parent' => $parent_id,
				'post_status' => $status,
			]
		);
	}

	/**
	 * Moves a post to the Trash without hooks, with core's trash meta and slug
	 * suffix.
	 *
	 * @param int $post_id Post ID.
	 */
	protected function trash_raw( int $post_id ): void {
		global $wpdb;
		$post = get_post( $post_id );
		add_post_meta( $post_id, '_wp_desired_post_slug', $post->post_name );
		add_post_meta( $post_id, '_wp_trash_meta_status', $post->post_status );
		$wpdb->update(
			$wpdb->posts,
			[
				'post_status' => 'trash',
				'post_name'   => $post->post_name . '__trashed',
			],
			[ 'ID' => $post_id ]
		);
		clean_post_cache( $post_id );
	}

	/**
	 * Restores a post from the Trash without hooks, with its previous status and
	 * slug.
	 *
	 * @param int $post_id Post ID.
	 */
	protected function untrash_raw( int $post_id ): void {
		global $wpdb;
		$slug   = (string) get_post_meta( $post_id, '_wp_desired_post_slug', true );
		$status = (string) get_post_meta( $post_id, '_wp_trash_meta_status', true );
		$wpdb->update(
			$wpdb->posts,
			[
				'post_status' => '' !== $status ? $status : 'publish',
				'post_name'   => $slug,
			],
			[ 'ID' => $post_id ]
		);
		delete_post_meta( $post_id, '_wp_desired_post_slug' );
		delete_post_meta( $post_id, '_wp_trash_meta_status' );
		clean_post_cache( $post_id );
	}

	/**
	 * Creates the data of a bulk trash of team and about without hooks. Leadership
	 * moved to about and then to the given parent, and history moved with it.
	 *
	 * @param array<string,int> $ids      Page IDs from make_tree().
	 * @param int               $moved_to ID of the page that the subpages moved to, or 0 for the top level.
	 * @return array<string,mixed> Change in the format of Change_Log.
	 */
	protected function team_then_about_trashed( array $ids, int $moved_to ): array {
		global $wpdb;
		$now = time();
		Markers::add( $ids['leadership'], Markers::moved_key( $ids['team'] ), Markers::encode_moved( $ids['about'], 'leadership', 'leadership', $now ) );
		foreach ( [ 'leadership', 'history' ] as $slug ) {
			Markers::add( $ids[ $slug ], Markers::moved_key( $ids['about'] ), Markers::encode_moved( $moved_to, $slug, $slug, $now ) );
			$wpdb->update( $wpdb->posts, [ 'post_parent' => $moved_to ], [ 'ID' => $ids[ $slug ] ] );
			clean_post_cache( $ids[ $slug ] );
		}
		$ledger = new Ledger();
		$ledger->record( $ids['leadership'], 'company/about/team/leadership' );
		$ledger->record( $ids['leadership'], 'company/about/leadership' );
		$ledger->record( $ids['history'], 'company/about/history' );
		$this->trash_raw( $ids['team'] );
		$this->trash_raw( $ids['about'] );
		$root = static fn( int $root, string $path, int $to, int $moved ): array => [
			'root'   => $root,
			'policy' => 'reparent',
			'path'   => $path,
			'to'     => $to,
			'counts' => [ 'moved' => $moved ],
		];
		return [
			'id'        => 'team-then-about',
			'updated'   => $now,
			'action'    => Change_Log::ACTION_TRASH,
			'post_type' => 'page',
			'roots'     => [
				$ids['team']  => $root( $ids['team'], 'company/about/team', $ids['about'], 1 ),
				$ids['about'] => $root( $ids['about'], 'company/about', $moved_to, 2 ),
			],
		];
	}

	/**
	 * Makes the markers of a trashed page's subpages older.
	 *
	 * @param int $root_id ID of the trashed page.
	 * @param int $seconds Seconds to subtract from the time of the markers.
	 */
	protected function age_moved_markers( int $root_id, int $seconds ): void {
		foreach ( Markers::rows( Markers::moved_key( $root_id ), 1000 ) as $row ) {
			$moved = Markers::decode_moved( $row['value'] );
			$value = Markers::encode_moved( $moved['to'], $moved['original'], $moved['assigned'], $moved['time'] - $seconds );
			Markers::remove( [ $row ] );
			Markers::add( $row['post_id'], Markers::moved_key( $root_id ), $value );
		}
	}

	/**
	 * Returns the IDs of the posts with a marker.
	 *
	 * @param string $key Meta key of the marker.
	 * @return int[]
	 */
	protected function marked_ids( string $key ): array {
		return array_map( static fn( array $row ): int => $row['post_id'], Markers::rows( $key, 1000 ) );
	}

	/**
	 * Sets up the request of a bulk action on the Pages list and reads the
	 * selection. Logs in an administrator when no user is logged in.
	 *
	 * @param string $action  Bulk action, such as trash, untrash or edit.
	 * @param int[]  $ids     IDs of the selected pages.
	 * @param bool   $as_list Whether to send the IDs as a comma-separated list, like the Undo link.
	 */
	protected function start_core_bulk( string $action, array $ids, bool $as_list = false ): void {
		if ( 0 === get_current_user_id() ) {
			wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		}
		$GLOBALS['pagenow']   = 'edit.php';
		$_REQUEST['action']   = $action;
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'bulk-posts' );
		if ( 'edit' === $action ) {
			$_REQUEST['bulk_edit'] = 'Update';
		}
		if ( $as_list ) {
			$_REQUEST['ids'] = implode( ',', $ids );
		} else {
			$_REQUEST['post'] = array_map( 'strval', $ids );
		}
		Request::read();
	}

	/**
	 * Sets up a bulk trash whose first page is already in the Trash. The selection
	 * is read while that page is still published.
	 *
	 * @param int[] $ids IDs of the selected pages, starting with the trashed one.
	 */
	protected function start_core_bulk_trash_of_trashed( array $ids ): void {
		$this->untrash_raw( $ids[0] );
		$this->start_core_bulk( 'trash', $ids );
		$this->trash_raw( $ids[0] );
	}

	/**
	 * Removes the request that start_core_bulk() set up.
	 */
	protected function end_core_bulk(): void {
		$GLOBALS['pagenow'] = 'index.php';
		unset( $_REQUEST['action'], $_REQUEST['_wpnonce'], $_REQUEST['ids'], $_REQUEST['post'], $_REQUEST['filter_action'], $_REQUEST['bulk_edit'] );
		Request::read();
	}

	/**
	 * Runs a save inside the action of the classic editor.
	 *
	 * @param callable $save Saves the page.
	 * @return mixed Return value of the callback.
	 */
	protected function as_classic_save( callable $save ) {
		global $wp_actions;
		do_action( 'admin_action_editpost' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
		try {
			return $save();
		} finally {
			unset( $wp_actions['admin_action_editpost'] );
		}
	}

	/**
	 * Runs a save inside the Ajax action of Quick Edit.
	 *
	 * @param callable $save Saves the page.
	 * @return mixed Return value of the callback.
	 */
	protected function as_quick_edit( callable $save ) {
		$result = null;
		$run    = static function () use ( $save, &$result ): void {
			$result = $save();
		};
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_action( 'wp_ajax_inline-save', $run );
		try {
			do_action( 'wp_ajax_inline-save' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound,WordPress.NamingConventions.ValidHookName.UseUnderscores -- Core's hook.
			return $result;
		} finally {
			remove_action( 'wp_ajax_inline-save', $run );
			remove_filter( 'wp_doing_ajax', '__return_true' );
		}
	}

	/**
	 * Changes a page's slug with the REST API, like the block editor.
	 *
	 * @param int    $post_id Page ID.
	 * @param string $slug    New slug.
	 * @return int Response status.
	 */
	protected function rest_save( int $post_id, string $slug ): int {
		$request = new \WP_REST_Request( 'POST', '/wp/v2/pages/' . $post_id );
		$request->set_body_params( [ 'slug' => $slug ] );
		return rest_do_request( $request )->get_status();
	}

	/**
	 * Runs a function with a new object cache and change log, like another process.
	 *
	 * @param callable $run Function to run.
	 * @return mixed Return value of the function.
	 */
	protected function in_another_process( callable $run ) {
		return ( $this->another_process() )( $run );
	}

	/**
	 * Returns a function that runs code like one other process. The process has its
	 * own object cache and change log, and keeps them between calls.
	 *
	 * @return \Closure Function that receives a callable and returns its result.
	 */
	protected function another_process(): \Closure {
		$cache   = null;
		$statics = [];
		return static function ( callable $run ) use ( &$cache, &$statics ) {
			global $wp_object_cache;
			$request_cache   = $wp_object_cache;
			$wp_object_cache = $cache ?? self::fresh_object_cache( $request_cache );
			$request_statics = self::swap_change_log_statics( $statics );
			try {
				return $run();
			} finally {
				$statics         = self::swap_change_log_statics( $request_statics );
				$cache           = $wp_object_cache;
				$wp_object_cache = $request_cache;
			}
		};
	}

	/**
	 * Returns the latest change of a user, as read in another process.
	 *
	 * @param int $user_id User ID.
	 * @return array<string,mixed>|null
	 */
	protected function stored_change( int $user_id ): ?array {
		return $this->in_another_process( static fn() => ( new Change_Log() )->latest( $user_id ) );
	}

	/**
	 * Creates an empty object cache with the same global groups.
	 *
	 * @param object $like Object cache to copy the groups from.
	 * @return \WP_Object_Cache
	 */
	private static function fresh_object_cache( $like ): \WP_Object_Cache {
		$cache = new \WP_Object_Cache();
		if ( $like instanceof \WP_Object_Cache ) {
			$groups = new \ReflectionProperty( \WP_Object_Cache::class, 'global_groups' );
			$groups->setAccessible( true );
			$cache->add_global_groups( array_keys( (array) $groups->getValue( $like ) ) );
		}
		return $cache;
	}

	/**
	 * Replaces the values of Change_Log's static properties.
	 *
	 * @param array<string,array<mixed>> $values Values, keyed by property name. Other properties are set to an empty array.
	 * @return array<string,array<mixed>> Previous values.
	 */
	private static function swap_change_log_statics( array $values ): array {
		$old = [];
		foreach ( ( new \ReflectionClass( Change_Log::class ) )->getProperties( \ReflectionProperty::IS_STATIC ) as $property ) {
			$property->setAccessible( true );
			$old[ $property->getName() ] = $property->getValue();
			$property->setValue( null, $values[ $property->getName() ] ?? [] );
		}
		return $old;
	}

	/**
	 * Moves pages to a new parent with core's bulk_edit_posts().
	 *
	 * @param int[] $ids       IDs of the selected pages, in the order of the list.
	 * @param int   $parent_id ID of the new parent, or 0 for the top level.
	 * @return array<string,int[]> Result of bulk_edit_posts(): the updated, skipped and locked IDs.
	 */
	protected function bulk_edit( array $ids, int $parent_id ): array {
		require_once ABSPATH . 'wp-admin/includes/post.php';
		$this->start_core_bulk( 'edit', $ids );
		try {
			return bulk_edit_posts(
				[
					'post_type'   => 'page',
					'_status'     => '-1',
					'post'        => array_map( 'strval', $ids ),
					'post_parent' => (string) $parent_id,
				]
			);
		} finally {
			$this->end_core_bulk();
		}
	}
}
