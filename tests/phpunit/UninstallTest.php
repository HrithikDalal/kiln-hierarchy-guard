<?php
/**
 * Tests for uninstall.php.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Admin\Notices;
use KilnHierarchyGuard\Batch\Queue;
use KilnHierarchyGuard\Compat\Yoast;
use KilnHierarchyGuard\Former_Paths;
use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Meta_Guard;
use KilnHierarchyGuard\Plugin;
use KilnHierarchyGuard\Recent_Records;
use KilnHierarchyGuard\Root_List;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Trash\Change_Log;
use KilnHierarchyGuard\Trash\Markers;
use KilnHierarchyGuard\Trash\Operations;
use WP_UnitTestCase;

/**
 * Each test runs in a separate process, because uninstall.php requires the
 * WP_UNINSTALL_PLUGIN constant.
 *
 * @coversNothing
 */
final class UninstallTest extends WP_UnitTestCase {

	private const NAMED_OPTIONS = [
		Settings::OPTION,
		Plugin::VERSION_OPTION,
		Plugin::NETWORK_OPTION,
		Recent_Records::OPTION,
		Recent_Records::STATE,
		Root_List::OPTION,
		Root_List::TARGETS,
		Queue::STEPPING,
	];

	private const HOOKS = [ Queue::HOOK, Queue::WATCHDOG, Recent_Records::REBUILD_HOOK, Yoast::HOOK ];

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_deleting_the_plugin_removes_what_it_stores(): void {
		$seeded = $this->seed();
		$other  = self::factory()->user->create();
		update_user_meta( $seeded['user'], Notices::NUDGE_META, '1' );
		update_user_meta( $other, Notices::NUDGE_META, '1' );
		update_user_option( $other, Notices::NUDGE_META, '1' );
		update_user_meta( $other, 'dismissed_wp_pointers', 'wp496_privacy' );
		require_once __DIR__ . '/stubs/action-scheduler.php';
		Action_Scheduler_Stub::reset();
		Action_Scheduler_Stub::$on = true;
		as_enqueue_async_action( Queue::HOOK );
		update_option( 'schema-ActionScheduler_StoreSchema', '7.0.1' );

		$this->uninstall();

		$this->assert_removed( $seeded );
		$this->assertSame( [], Action_Scheduler_Stub::$queued, 'Action Scheduler actions are cancelled.' );
		$this->assertSame( [ [ '', [], Queue::GROUP ] ], Action_Scheduler_Stub::$unscheduled, 'Every hook of the plugin\'s group, cancelled once.' );
		$this->assertFalse( metadata_exists( 'user', $seeded['user'], Notices::NUDGE_META ) );
		$this->assertFalse( metadata_exists( 'user', $other, Notices::NUDGE_META ), 'For every user.' );
		$this->assertFalse( get_user_option( Notices::NUDGE_META, $other ), 'Also the one of the site.' );
		$this->assertSame( 'wp496_privacy', get_user_meta( $other, 'dismissed_wp_pointers', true ), 'Core’s own user meta stays.' );
		Action_Scheduler_Stub::reset();
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_deleting_the_plugin_leaves_action_scheduler_alone_on_a_site_without_its_tables(): void {
		require_once __DIR__ . '/stubs/action-scheduler.php';
		Action_Scheduler_Stub::reset();
		Action_Scheduler_Stub::$on = true;

		$this->uninstall();

		$this->assertSame( [], Action_Scheduler_Stub::$unscheduled );
		Action_Scheduler_Stub::reset();
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_deleting_the_plugin_cleans_every_site_of_a_network(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only: run with npm run test:php:multisite.' );
		}
		$main = $this->seed();
		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		$sub = $this->seed();
		restore_current_blog();

		$this->uninstall();

		$this->assert_removed( $main );
		switch_to_blog( $site );
		$this->assert_removed( $sub );
		restore_current_blog();
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_deleting_the_plugin_removes_the_dismissed_notices_of_deleted_sites_only(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only: run with npm run test:php:multisite.' );
		}
		global $wpdb;
		$user  = self::factory()->user->create();
		$site  = self::factory()->blog->create();
		$flag  = $wpdb->get_blog_prefix( $site ) . Notices::NUDGE_META;
		$other = [
			'other_' . Notices::NUDGE_META,
			$wpdb->base_prefix . 'x_' . Notices::NUDGE_META,
			$wpdb->base_prefix . $site . '_other_' . Notices::NUDGE_META,
			$flag . '_too',
			$wpdb->get_blog_prefix( $site ) . 'capabilities_kept',
		];
		foreach ( [ $flag, ...$other ] as $key ) {
			update_user_meta( $user, $key, '1' );
		}
		update_user_option( $user, Notices::NUDGE_META, '1' );
		wp_delete_site( $site );
		$this->assertTrue( metadata_exists( 'user', $user, $flag ), 'Precondition: core keeps it.' );

		$this->uninstall();

		$this->assertFalse( metadata_exists( 'user', $user, $flag ) );
		$this->assertFalse( metadata_exists( 'user', $user, $wpdb->get_blog_prefix() . Notices::NUDGE_META ) );
		foreach ( $other as $key ) {
			$this->assertTrue( metadata_exists( 'user', $user, $key ), $key );
		}
	}

	/**
	 * The plugin's classes aren't loaded during an uninstall, so uninstall.php
	 * repeats their names as strings.
	 */
	public function test_the_file_s_names_are_the_ones_the_plugin_writes(): void {
		$names = [];
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A file of the plugin.
		foreach ( token_get_all( (string) file_get_contents( dirname( __DIR__, 2 ) . '/uninstall.php' ) ) as $token ) {
			if ( is_array( $token ) && T_CONSTANT_ENCAPSED_STRING === $token[0] && 1 === preg_match( '/kiln.hierarchy.guard/', $token[1] ) ) {
				$names[] = trim( $token[1], "'" );
			}
		}
		$expected = array_merge(
			self::NAMED_OPTIONS,
			self::HOOKS,
			[
				Queue::JOB_PREFIX,
				Queue::LOCK_PREFIX,
				'_transient_' . substr( Change_Log::key( 1 ), 0, -1 ),
				'_transient_timeout_' . substr( Change_Log::key( 1 ), 0, -1 ),
				Meta_Guard::PREFIX,
				Notices::NUDGE_META,
				Ledger::CACHE_GROUP,
				Queue::GROUP,
			]
		);
		sort( $names );
		sort( $expected );

		$this->assertSame( $expected, $names );
	}

	/**
	 * Stores all kinds of plugin data on the current site, and other data that must
	 * stay.
	 *
	 * @return array{root:int,child:int,user:int}
	 */
	private function seed(): array {
		$root  = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$child = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_parent' => $root,
			]
		);
		$user  = self::factory()->user->create();

		update_option( Settings::OPTION, [ Settings::KEY_TRASH_POLICY => Settings::POLICY_KEEP ] );
		update_option( Plugin::VERSION_OPTION, KILN_HIERARCHY_GUARD_VERSION );
		update_option( Plugin::NETWORK_OPTION, 1 );
		update_option( Recent_Records::OPTION, [ 'page' => [ 1 ] ] );
		update_option( Recent_Records::STATE, 'building' );
		update_option( Root_List::OPTION, [ 'page' => [ 'old-root' ] ] );
		update_option( Root_List::TARGETS, [ 'page' => [ 'old-root' => [ 'code' => 301 ] ] ] );
		$this->seed_jobs( $root, $user );
		$this->seed_meta( $root, $child );
		update_option( 'blogdescription', 'Kept' );

		wp_schedule_single_event( time() + HOUR_IN_SECONDS, Queue::HOOK );
		wp_schedule_single_event( time() + DAY_IN_SECONDS, Recent_Records::REBUILD_HOOK );
		wp_schedule_single_event( time(), Yoast::HOOK );
		foreach ( self::HOOKS as $hook ) {
			$this->assertNotFalse( wp_next_scheduled( $hook ), "Precondition: {$hook} is scheduled." );
		}
		return compact( 'root', 'child', 'user' );
	}

	/**
	 * Stores a job, an offer, a lock and the records of a change.
	 *
	 * @param int $root Root page ID.
	 * @param int $user User ID.
	 */
	private function seed_jobs( int $root, int $user ): void {
		$jobs = new Queue();
		$job  = Operations::new_job( Operations::TYPE_REPARENT, $root, 'page', $user, [ 'to' => 0 ] );
		$jobs->save( $job );
		$jobs->offer( $job );
		$this->assertGreaterThan( 0, $jobs->lock( $root ), 'Precondition: the lock is taken.' );
		$jobs->mark_stepping( $root, [] );
		set_transient( Change_Log::key( $user ), [ 'change' => 'seeded' ], Change_Log::TTL );
		set_transient( Change_Log::job_key( $user, $root ), [ 'change' => 'seeded' ], Change_Log::TTL );
	}

	/**
	 * Stores the plugin's post meta and one other meta row, and loads them into the
	 * cache.
	 *
	 * @param int $root  Root page ID.
	 * @param int $child Subpage ID.
	 */
	private function seed_meta( int $root, int $child ): void {
		Meta_Guard::writing(
			static function () use ( $root, $child ): void {
				add_post_meta( $child, Ledger::key( 'page', 'old-root/child' ), 'old-root/child', true );
				add_post_meta( $child, Ledger::target_key( 'page', 'old-root/child' ), 'https://example.org/', true );
				add_post_meta( $root, Markers::ALIASES, [ 'old-root' ], true );
				add_post_meta( $child, Yoast::PENDING, '1', true );
			}
		);
		Markers::add( $child, Markers::moved_key( $root ), Markers::encode_moved( 0, 'child', 'child', time() ) );
		Markers::add( $child, Markers::trashed_key( $root ), 'publish' );
		Former_Paths::add( [ $child => 'child' ], 'page', [ 'old-root' ] );
		Former_Paths::add_mark( $root, 'page', 'old-root/gone' );
		add_post_meta( $child, '_keep', 'kept', true );
		$this->assertCount( 6, $this->own_keys( $child ), 'Precondition: the subpage holds six of the plugin\'s keys.' );
		$this->assertCount( 2, $this->own_keys( $root ) );
	}

	/**
	 * Runs uninstall.php.
	 */
	private function uninstall(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core's constant.
		define( 'WP_UNINSTALL_PLUGIN', plugin_basename( KILN_HIERARCHY_GUARD_FILE ) );
		require dirname( __DIR__, 2 ) . '/uninstall.php';
	}

	/**
	 * Asserts that the plugin's data is deleted and other data is kept.
	 *
	 * @param array{root:int,child:int,user:int} $seeded Return value of seed().
	 */
	private function assert_removed( array $seeded ): void {
		global $wpdb;
		foreach ( self::NAMED_OPTIONS as $name ) {
			$this->assertSame( 'gone', get_option( $name, 'gone' ), "{$name} is deleted." );
		}
		$this->assertFalse( get_transient( Change_Log::key( $seeded['user'] ) ) );
		$this->assertFalse( get_transient( Change_Log::job_key( $seeded['user'], $seeded['root'] ) ) );
		$this->assertSame( [], $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", '%' . $wpdb->esc_like( 'kiln_hierarchy_guard' ) . '%' ) ), 'No option row of the plugin is left.' );
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( Meta_Guard::PREFIX ) . '%' ) ), 'No post meta row of the plugin is left.' );
		$this->assertSame( [], $this->own_keys( $seeded['child'] ), 'The post meta cache is cleared.' );
		$this->assertSame( [], $this->own_keys( $seeded['root'] ) );
		foreach ( self::HOOKS as $hook ) {
			$this->assertFalse( wp_next_scheduled( $hook ), "{$hook} is unscheduled." );
		}
		$this->assertSame( 'kept', get_post_meta( $seeded['child'], '_keep', true ) );
		$this->assertSame( 'Kept', get_option( 'blogdescription' ) );
	}

	/**
	 * Returns the plugin's meta keys of a post.
	 *
	 * @param int $post_id Post ID.
	 * @return string[]
	 */
	private function own_keys( int $post_id ): array {
		return array_values( preg_grep( '/^' . preg_quote( Meta_Guard::PREFIX, '/' ) . '/', array_keys( (array) get_post_meta( $post_id ) ) ) );
	}
}
