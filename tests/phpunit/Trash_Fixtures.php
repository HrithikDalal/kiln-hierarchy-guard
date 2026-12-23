<?php
/**
 * Shared fixtures for the trash-flow tests.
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
 * Builds a small page tree and moves posts in and out of the trash without
 * running hooks, so a test can exercise one unit at a time.
 */
trait Trash_Fixtures {

	/**
	 * Company / about / { team / leadership, history }.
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
	 * Puts a post in the trash with core's trash meta and suffixed slug, without running hooks.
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
	 * Takes a post out of the trash with its previous status and slug, without
	 * running hooks. Core's own untrash would restore it as a draft.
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
	 * A bulk trash of team, then about, as the Trash left them with the
	 * Trash on: team moved Leadership up under About, then about moved
	 * Leadership and History up under $moved_to, with the old paths the
	 * moves left recorded on them. Written without hooks, so a process with
	 * the Trash turned off can hold it, as after the Trash was turned off.
	 *
	 * @param array<string,int> $ids      From make_tree().
	 * @param int               $moved_to Where about's trash moved its subpages: Company, or 0 when Company was in the Trash.
	 * @return array<string,mixed> The change, as Change_Log records it.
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
	 * Makes every moved marker of a root look older, so a restore treats the
	 * move as one visitors may have bookmarked.
	 *
	 * @param int $root_id Root page.
	 * @param int $seconds How much older.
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
	 * Post IDs carrying a marker key.
	 *
	 * @param string $key Marker key.
	 * @return int[]
	 */
	protected function marked_ids( string $key ): array {
		return array_map( static fn( array $row ): int => $row['post_id'], Markers::rows( $key, 1000 ) );
	}

	/**
	 * Makes the request look like core's bulk action on the Pages list, made
	 * by a user who may trash and restore the pages: an administrator, unless
	 * the test logged a user in. The selection is read at once, as the plugin
	 * reads it when the list loads, before core's loop trashes or restores
	 * anything.
	 *
	 * @param string $action  trash, untrash or edit, core's Bulk Edit.
	 * @param int[]  $ids     Selected IDs.
	 * @param bool   $as_list Pass them the way Undo does, as a comma-separated ids parameter.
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
	 * Starts core's bulk trash of a selection whose first page the test has
	 * already put in the trash, as core's loop has by the time the page's
	 * subpages are handled: the selection is read with that page still out
	 * of the trash, as the plugin reads it when the list loads.
	 *
	 * @param int[] $ids Selected IDs, the trashed page first.
	 */
	protected function start_core_bulk_trash_of_trashed( array $ids ): void {
		$this->untrash_raw( $ids[0] );
		$this->start_core_bulk( 'trash', $ids );
		$this->trash_raw( $ids[0] );
	}

	/**
	 * Undoes start_core_bulk().
	 */
	protected function end_core_bulk(): void {
		$GLOBALS['pagenow'] = 'index.php';
		unset( $_REQUEST['action'], $_REQUEST['_wpnonce'], $_REQUEST['ids'], $_REQUEST['post'], $_REQUEST['filter_action'], $_REQUEST['bulk_edit'] );
		Request::read();
	}

	/**
	 * Runs a save as the classic editor's form sends it: to post.php, where
	 * core announces the editpost action before it saves.
	 *
	 * @param callable $save The save.
	 * @return mixed What the save returns.
	 */
	protected function as_classic_save( callable $save ) {
		global $wp_actions;
		do_action( 'admin_action_editpost' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook, run as admin.php runs it.
		try {
			return $save();
		} finally {
			unset( $wp_actions['admin_action_editpost'] );
		}
	}

	/**
	 * Runs a save as the Pages list's Quick Edit sends it: inside
	 * admin-ajax.php's inline-save action.
	 *
	 * @param callable $save The save.
	 * @return mixed What the save returns.
	 */
	protected function as_quick_edit( callable $save ) {
		$result = null;
		$run    = static function () use ( $save, &$result ): void {
			$result = $save();
		};
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_action( 'wp_ajax_inline-save', $run );
		try {
			do_action( 'wp_ajax_inline-save' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound,WordPress.NamingConventions.ValidHookName.UseUnderscores -- Core's hook, run as admin-ajax.php runs it.
			return $result;
		} finally {
			remove_action( 'wp_ajax_inline-save', $run );
			remove_filter( 'wp_doing_ajax', '__return_true' );
		}
	}

	/**
	 * Saves a page's slug as the block editor does, over the REST API.
	 *
	 * @param int    $post_id Page.
	 * @param string $slug    New slug.
	 * @return int The response status.
	 */
	protected function rest_save( int $post_id, string $slug ): int {
		$request = new \WP_REST_Request( 'POST', '/wp/v2/pages/' . $post_id );
		$request->set_body_params( [ 'slug' => $slug ] );
		return rest_do_request( $request )->get_status();
	}

	/**
	 * Runs code as another process, such as a cron run, would while this
	 * request is still going: with an object cache and a change log of its
	 * own, so it sees only what is stored.
	 *
	 * @param callable $run The code.
	 * @return mixed What it returns.
	 */
	protected function in_another_process( callable $run ) {
		return ( $this->another_process() )( $run );
	}

	/**
	 * A process other than this request, such as one cron process that runs
	 * several jobs. It shares only the database: it has its own object cache
	 * and its own change log in memory, and keeps both across its calls.
	 * Each call restores this request's cache and change log afterwards.
	 *
	 * @return \Closure Takes the code to run in that process and returns what it returns.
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
	 * The user's change as a process that starts now reads it: from storage,
	 * through a fresh object cache, with each job's record laid over it.
	 *
	 * @param int $user_id User ID.
	 * @return array<string,mixed>|null
	 */
	protected function stored_change( int $user_id ): ?array {
		return $this->in_another_process( static fn() => ( new Change_Log() )->latest( $user_id ) );
	}

	/**
	 * An empty object cache set up as WordPress sets up a process's own.
	 *
	 * @param object $like The cache whose global groups it takes.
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
	 * Puts values in Change_Log's static properties.
	 *
	 * @param array<string,array<mixed>> $values Values by property name; a property not given is emptied.
	 * @return array<string,array<mixed>> The values they had.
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
	 * Saves pages the way the Pages list's Bulk Edit does: core's
	 * bulk_edit_posts() in edit.php, on the selection in the list's order,
	 * giving them a new parent.
	 *
	 * @param int[] $ids       Selected pages, in the list's order.
	 * @param int   $parent_id New parent, 0 for the top level.
	 * @return array<string,int[]> What core reports, by updated, skipped and locked.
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
