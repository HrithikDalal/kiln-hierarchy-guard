<?php
/**
 * Tests for trashing and restoring pages with subpages.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Admin\Notices;
use KilnHierarchyGuard\Batch\Processor;
use KilnHierarchyGuard\Batch\Queue;
use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Redirects\Pairs;
use KilnHierarchyGuard\Redirects\Providers;
use KilnHierarchyGuard\Redirects\Resolver;
use KilnHierarchyGuard\Root_List;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Subtree;
use KilnHierarchyGuard\Trash\Change_Log;
use KilnHierarchyGuard\Trash\Markers;
use KilnHierarchyGuard\Trash\Mover;
use KilnHierarchyGuard\Trash\Operations;
use KilnHierarchyGuard\Trash\Trash_Handler;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Trash\Trash_Handler
 */
final class TrashHandlerTest extends WP_UnitTestCase {

	use Trash_Fixtures;

	/**
	 * Page IDs, keyed by slug.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	private int $admin;

	private Ledger $ledger;

	private Resolver $resolver;

	private Queue $queue;

	private Change_Log $log;

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings::OPTION );
		delete_option( Root_List::OPTION );
		Post_Types::reset();
		Harness::new_request();
		Harness::fresh_budget( $this->handler() );
		$this->set_permalink_structure( '/%postname%/' );
		$this->admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin );
		$this->ledger   = new Ledger();
		$this->resolver = new Resolver( $this->ledger );
		$this->queue    = new Queue();
		$this->log      = new Change_Log();
		$this->ids      = $this->make_tree();
	}

	public function tear_down(): void {
		$this->end_core_bulk();
		wp_unschedule_hook( Queue::HOOK );
		wp_unschedule_hook( Queue::WATCHDOG );
		unregister_post_type( 'hg_private' );
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	/**
	 * Returns the plugin's registered handler.
	 *
	 * @return Trash_Handler
	 */
	private function handler(): Trash_Handler {
		$handler = Harness::handler();
		if ( null === $handler ) {
			$this->fail( 'No Trash_Handler registered on trashed_post.' );
		}
		return $handler;
	}

	/**
	 * Creates a Notices instance.
	 *
	 * @return Notices
	 */
	private function notices(): Notices {
		return new Notices( $this->log, $this->queue, new Pairs(), new Providers() );
	}

	/**
	 * Creates a Processor instance.
	 *
	 * @return Processor
	 */
	private function processor(): Processor {
		return new Processor( $this->queue, new Operations( $this->ledger, new Mover() ), $this->log );
	}

	/**
	 * Restores a page with its previous status, like core's Undo link.
	 *
	 * @param int $post_id Page ID.
	 */
	private function core_undo( int $post_id ): void {
		add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
		try {
			wp_untrash_post( $post_id );
		} finally {
			remove_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10 );
		}
	}

	/**
	 * Sets the trash policy for the rest of the test.
	 *
	 * @param string $policy Trash policy.
	 */
	private function policy( string $policy ): void {
		add_filter( 'kiln_hierarchy_guard_trash_policy', static fn(): string => $policy );
	}

	/**
	 * Adds subpages to about.
	 *
	 * @param string[] $slugs Slugs of the subpages.
	 */
	private function more_subpages( array $slugs ): void {
		foreach ( $slugs as $slug ) {
			$this->ids[ $slug ] = $this->page( $slug, $this->ids['about'] );
		}
	}

	/**
	 * Returns the administrator's latest change.
	 *
	 * @return array<string,mixed>
	 */
	private function change(): array {
		return (array) $this->log->latest( $this->admin );
	}

	/**
	 * Adds a top-level page with subpages and the "keep" policy.
	 *
	 * @param string   $slug     Slug.
	 * @param string[] $subpages Slugs of the subpages.
	 * @return int Page ID.
	 */
	private function keep_policy_page( string $slug, array $subpages ): int {
		$id = $this->page( $slug );
		foreach ( $subpages as $subpage ) {
			$this->page( $subpage, $id );
		}
		add_filter(
			'kiln_hierarchy_guard_trash_policy',
			static fn( string $policy, \WP_Post $post ): string => $id === $post->ID ? Settings::POLICY_KEEP : $policy,
			10,
			2
		);
		return $id;
	}

	/**
	 * Returns the number of redirects for the stored change, as read in another
	 * process.
	 *
	 * @return int
	 */
	private function stored_pair_count(): int {
		return $this->in_another_process(
			function (): int {
				$pairs = new Pairs();
				return count( $pairs->page( $pairs->collect_change( (array) ( new Change_Log() )->latest( $this->admin ) ), 1, 1000 )['pairs'] );
			}
		);
	}

	/**
	 * Trashes or restores pages in a loop, like core's bulk actions, and fails
	 * where core would call wp_die().
	 *
	 * @param string   $action  One of trash, untrash or undo.
	 * @param int[]    $ids     IDs of the selected pages.
	 * @param int|null $dies_at ID of the page where core is expected to call wp_die(), or null.
	 */
	private function core_bulk( string $action, array $ids, ?int $dies_at = null ): void {
		$undo = 'undo' === $action;
		$this->start_core_bulk( $undo ? 'untrash' : $action, $ids, $undo );
		if ( $undo ) {
			add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
		}
		foreach ( $ids as $id ) {
			if ( 'trash' === $action && wp_check_post_lock( $id ) ) {
				continue;
			}
			$result = 'trash' === $action ? wp_trash_post( $id ) : wp_untrash_post( $id );
			if ( false === $result && $dies_at === $id ) {
				break;
			}
			$this->assertNotFalse( $result, "Core's bulk loop would stop with wp_die() at page {$id}." );
		}
		$this->assertTrue( null === $dies_at || false === $result, 'Core’s loop stops where the test says.' );
		if ( $undo ) {
			remove_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10 );
		}
		$this->end_core_bulk();
	}

	public function test_a_subpage_listed_after_a_page_trashed_meanwhile_moves_up_with_the_others(): void {
		// Another user trashed history after the list was loaded, so it is still in the selection.
		wp_trash_post( $this->ids['history'] );
		$this->assertSame( 'trash', get_post_status( $this->ids['history'] ), 'Precondition.' );

		$this->core_bulk( 'trash', [ $this->ids['about'], $this->ids['history'], $this->ids['team'] ], $this->ids['history'] );

		$this->assertSame( 'publish', get_post_status( $this->ids['team'] ), 'Core stopped before team.' );
		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['team'] )->post_parent, 'Not left under about in the Trash.' );
		$this->assertSame( 'company/team', Paths::uri( get_post( $this->ids['team'] ) ) );
	}

	/**
	 * Trashes and restores about while the query that moves team back fails. Team
	 * stays under company and keeps its marker.
	 */
	private function restore_leaving_team_behind(): void {
		global $wpdb;
		wp_trash_post( $this->ids['about'] );
		$team  = $this->ids['team'];
		$break = static function ( string $query ) use ( $wpdb, $team ): string {
			return str_starts_with( $query, "UPDATE `{$wpdb->posts}`" ) && str_ends_with( $query, "`ID` = {$team}" ) ? "UPDATE `{$wpdb->posts}` SET no_such_column = 1 WHERE `ID` = {$team}" : $query;
		};
		// The failed update is reported with wp_trigger_error().
		add_filter( 'wp_trigger_error_trigger_error', '__return_false' );
		add_filter( 'query', $break );
		$suppressed = $wpdb->suppress_errors();
		Harness::new_request();
		Harness::fresh_budget( $this->handler() );
		$this->core_undo( $this->ids['about'] );
		$wpdb->suppress_errors( $suppressed );
		remove_filter( 'query', $break );
		$this->assertSame( $this->ids['company'], (int) get_post( $team )->post_parent, 'Precondition: team’s move back failed, and its row stays for a later restore.' );
		$this->assertSame( [ $team ], $this->marked_ids( Markers::moved_key( $this->ids['about'] ) ) );
		Harness::new_request();
		Harness::fresh_budget( $this->handler() );
	}

	public function test_a_trash_after_a_restore_that_left_a_subpage_counts_only_what_it_moves(): void {
		$this->restore_leaving_team_behind();

		wp_trash_post( $this->ids['about'] );

		$this->assertSame( 1, $this->log->latest( $this->admin )['roots'][ $this->ids['about'] ]['counts']['moved'], 'History alone moved; team’s row is from the trash before.' );
	}

	public function test_a_trash_counts_a_subpage_whose_older_row_it_replaces(): void {
		$this->restore_leaving_team_behind();
		// Move team back to about manually. Its marker from the first trash stays.
		wp_update_post(
			[
				'ID'          => $this->ids['team'],
				'post_parent' => $this->ids['about'],
			]
		);
		Harness::new_request();
		Harness::fresh_budget( $this->handler() );

		wp_trash_post( $this->ids['about'] );

		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['team'] )->post_parent );
		$this->assertSame( 2, $this->log->latest( $this->admin )['roots'][ $this->ids['about'] ]['counts']['moved'], 'Team and history both moved; team’s new row replaced its old one.' );
		$this->assertCount( 1, get_post_meta( $this->ids['team'], Markers::moved_key( $this->ids['about'] ), false ) );
	}

	public function test_a_trash_offered_after_a_restore_that_left_a_subpage_counts_only_what_it_moves(): void {
		$this->restore_leaving_team_behind();
		$token = $this->queue->lock( $this->ids['about'] );

		wp_trash_post( $this->ids['about'] );
		$this->queue->unlock( $this->ids['about'], $token );
		$result = $this->processor()->run( $this->ids['about'] );

		$this->assertSame( 1, $result['job']['counts']['moved'], 'The offer, adopted, counts history alone.' );
	}

	public function test_a_trash_offered_while_a_restore_steps_counts_what_it_moves(): void {
		wp_trash_post( $this->ids['about'] );
		$this->untrash_raw( $this->ids['about'] );
		$careers = $this->page( 'careers', $this->ids['about'] );
		$this->assertCount( 2, Markers::rows( Markers::moved_key( $this->ids['about'] ), 10 ), 'Precondition: the first trash’s rows wait for its restore.' );
		// Another process is restoring the subpages.
		$token = $this->queue->lock( $this->ids['about'] );
		Harness::new_request();
		Harness::fresh_budget( $this->handler() );

		wp_trash_post( $this->ids['about'] );
		$this->assertNotNull( $this->queue->offered( $this->ids['about'] ), 'Precondition: the trash is left as an offer.' );
		// The restore moves team and history back, deletes their markers, and releases the lock.
		$mover = new Mover();
		foreach ( [ $this->ids['team'], $this->ids['history'] ] as $id ) {
			$mover->move( $id, $this->ids['about'] );
		}
		Markers::remove( Markers::rows( Markers::moved_key( $this->ids['about'] ), 10 ) );
		$this->queue->unlock( $this->ids['about'], $token );

		$result = $this->processor()->run( $this->ids['about'] );

		$this->assertSame( $this->ids['company'], (int) get_post( $careers )->post_parent );
		$this->assertSame( 3, $result['job']['counts']['moved'], 'Team, history and careers moved; none of them is the first trash’s.' );
	}

	public function test_an_inline_step_that_throws_leaves_its_job_with_a_watchdog(): void {
		add_action(
			'kiln_hierarchy_guard_children_reparented',
			static function (): void {
				throw new \RuntimeException( 'Another plugin failed.' );
			}
		);

		try {
			wp_trash_post( $this->ids['about'] );
			$this->fail( 'The step throws.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'Another plugin failed.', $e->getMessage() );
		}

		$this->assertSame( Operations::TYPE_REPARENT, $this->queue->load( $this->ids['about'] )['type'], 'Saved before the step.' );
		$this->assertNotFalse( wp_next_scheduled( Queue::WATCHDOG ), 'The watchdog restarts it.' );
		$this->assertTrue( $this->queue->is_scheduled(), 'A run tries it again without waiting for the watchdog.' );
		$root = $this->log->latest( $this->admin )['roots'][ $this->ids['about'] ];
		$this->assertTrue( $root['job'] );
		$this->assertTrue( $root['failed'], 'Its change says the step failed.' );
		$this->assertSame( [ 'Moving the subpages of “About” stopped because of an error: run <code>wp kiln-hierarchy-guard process-jobs</code> to try again, or restore the page.' ], $this->notices()->progress_sentences( 'page' ) );
		$this->assertGreaterThan( 0, $this->queue->lock( $this->ids['about'] ), 'The lock was released.' );
	}

	public function test_the_handler_is_registered_by_the_plugin(): void {
		global $wp_filter;
		$hooks = [
			'wp_trash_post'          => 10,
			'trashed_post'           => 10,
			'transition_post_status' => 10,
			'wp_after_insert_post'   => 20,
			'shutdown'               => 10,
			'deleted_post'           => 10,
		];
		foreach ( $hooks as $hook => $priority ) {
			$found = false;
			foreach ( $wp_filter[ $hook ]->callbacks[ $priority ] ?? [] as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof Trash_Handler ) {
					$found = true;
				}
			}
			$this->assertTrue( $found, $hook );
		}
		foreach ( $wp_filter['wp_untrash_post_status']->callbacks ?? [] as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$this->assertFalse( is_array( $callback['function'] ) && $callback['function'][0] instanceof Trash_Handler, 'Undo gets its status from core.' );
			}
		}
	}

	public function test_trashing_a_parent_moves_its_subpages_up_and_keeps_their_urls(): void {
		wp_trash_post( $this->ids['about'] );

		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['team'] )->post_parent );
		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['history'] )->post_parent );
		$this->assertSame( $this->ids['team'], (int) get_post( $this->ids['leadership'] )->post_parent );
		$this->assertSame( $this->ids['team'], $this->resolver->resolve( 'page', 'company/about/team' )->ID );
		$this->assertSame( $this->ids['leadership'], $this->resolver->resolve( 'page', 'company/about/team/leadership' )->ID );
		$this->assertNull( $this->resolver->resolve( 'page', 'company/about' ), 'The trashed page itself is not redirected.' );

		$change = $this->change();
		$root   = $change['roots'][ $this->ids['about'] ];
		$this->assertSame( 'trash', $change['action'] );
		$this->assertSame( 'page', $change['post_type'] );
		$this->assertSame( Settings::POLICY_REPARENT, $root['policy'] );
		$this->assertSame( $this->ids['company'], $root['to'] );
		$this->assertSame( 2, $root['counts']['moved'] );
		$this->assertSame( 3, $root['urls']['count'] );
		$this->assertFalse( $root['job'] );
	}

	public function test_colliding_slug_gets_a_number_and_its_old_url_still_resolves(): void {
		$this->page( 'team', $this->ids['company'] );

		wp_trash_post( $this->ids['about'] );

		$this->assertSame( 'team-2', get_post( $this->ids['team'] )->post_name );
		$this->assertSame( $this->ids['team'], $this->resolver->resolve( 'page', 'company/about/team' )->ID );
		$this->assertSame( $this->ids['leadership'], $this->resolver->resolve( 'page', 'company/about/team/leadership' )->ID );
	}

	public function test_subpages_the_user_cannot_edit_stay_put(): void {
		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );
		$locked = $this->ids['history'];
		add_filter(
			'map_meta_cap',
			static function ( array $caps, string $cap, int $user_id, array $args ) use ( $locked ): array {
				return 'edit_post' === $cap && isset( $args[0] ) && (int) $args[0] === $locked ? [ 'do_not_allow' ] : $caps;
			},
			10,
			4
		);

		wp_trash_post( $this->ids['about'] );

		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['team'] )->post_parent );
		$this->assertSame( $this->ids['about'], (int) get_post( $locked )->post_parent );
		$root = $this->log->latest( $editor )['roots'][ $this->ids['about'] ];
		$this->assertSame( 1, $root['counts']['denied'] );
		$this->assertSame( [ $locked ], $root['kept_ids'] );
	}

	public function test_a_failed_trash_changes_nothing(): void {
		add_filter( 'wp_insert_post_empty_content', '__return_true' );

		$this->assertFalse( wp_trash_post( $this->ids['about'] ) );

		$this->assertSame( 'publish', get_post_status( $this->ids['about'] ) );
		$this->assertSame( $this->ids['about'], (int) get_post( $this->ids['team'] )->post_parent );
		$this->assertNull( $this->ledger->find( 'page', 'company/about' ) );
		$this->assertSame( [], $this->change() );
	}

	public function test_the_keep_policy_leaves_subpages_in_place(): void {
		$this->policy( Settings::POLICY_KEEP );

		wp_trash_post( $this->ids['about'] );

		$this->assertSame( $this->ids['about'], (int) get_post( $this->ids['team'] )->post_parent );
		$root = $this->change()['roots'][ $this->ids['about'] ];
		$this->assertSame( Settings::POLICY_KEEP, $root['policy'] );
		$this->assertSame( 2, $root['counts']['kept'] );
		$this->assertSame( 3, $root['urls']['count'] );
	}

	/**
	 * Saves the mode.
	 *
	 * @param string $mode One of Settings::MODES.
	 */
	private function select_mode( string $mode ): void {
		update_option( Settings::OPTION, [ 'mode' => $mode ] );
	}

	/**
	 * Requests that trash a page.
	 *
	 * @return array<string,array{0:callable}> Callback that receives the page ID.
	 */
	public static function trash_routes(): array {
		return [
			'wp_trash_post()' => [ static fn( int $id ) => wp_trash_post( $id ) ],
			'the REST API'    => [ static fn( int $id ) => rest_do_request( new \WP_REST_Request( 'DELETE', '/wp/v2/pages/' . $id ) ) ],
			'a status update' => [
				static fn( int $id ) => wp_update_post(
					[
						'ID'          => $id,
						'post_status' => 'trash',
					]
				),
			],
		];
	}

	/**
	 * @dataProvider trash_routes
	 *
	 * @param callable $trash Trashes the page with the given ID.
	 */
	public function test_only_warn_leaves_subpages_in_place_on_every_route( callable $trash ): void {
		$this->select_mode( 'warn' );
		$filter = static fn(): string => Settings::POLICY_TRASH_CHILDREN;
		add_filter( 'kiln_hierarchy_guard_default_trash_policy', $filter );
		add_filter( 'kiln_hierarchy_guard_trash_policy', $filter );

		$trash( $this->ids['about'] );

		$this->assertSame( 'trash', get_post_status( $this->ids['about'] ) );
		foreach ( [ 'team', 'history' ] as $slug ) {
			$this->assertSame( $this->ids['about'], (int) get_post( $this->ids[ $slug ] )->post_parent, $slug );
			$this->assertSame( 'publish', get_post_status( $this->ids[ $slug ] ), $slug );
			$this->assertSame( [], $this->ledger->paths_for( $this->ids[ $slug ] ), $slug );
		}
		$this->assertSame( [], $this->ledger->paths_for( $this->ids['company'] ) );
		$this->assertSame( [], $this->marked_ids( Markers::moved_key( $this->ids['about'] ) ) );
		$this->assertFalse( $this->queue->has( $this->ids['about'] ) );
	}

	public function test_a_bulk_trash_under_only_warn_leaves_subpages_in_place(): void {
		$this->select_mode( 'warn' );
		$this->start_core_bulk( 'trash', [ $this->ids['company'], $this->ids['team'] ] );
		wp_trash_post( $this->ids['company'] );
		wp_trash_post( $this->ids['team'] );

		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['about'] )->post_parent );
		$this->assertSame( $this->ids['team'], (int) get_post( $this->ids['leadership'] )->post_parent );
		$this->assertSame( 'publish', get_post_status( $this->ids['leadership'] ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_wp_cli_says_under_only_warn_that_the_subpages_were_left(): void {
		$cli = new class() {
			/**
			 * Lines printed.
			 *
			 * @var string[]
			 */
			public static array $lines = [];

			/**
			 * Collects a line.
			 *
			 * @param string $line The line.
			 */
			public static function log( string $line ): void {
				self::$lines[] = $line;
			}
		};
		class_alias( $cli::class, 'WP_CLI' );
		define( 'WP_CLI', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WP-CLI's constant.
		$this->select_mode( 'warn' );

		wp_trash_post( $this->ids['about'] );

		$this->assertSame( [ sprintf( 'Left 2 subpages of page %d where they are.', $this->ids['about'] ) ], $cli::$lines );
	}

	public function test_a_page_trashed_before_a_switch_to_only_warn_gets_its_subpages_back(): void {
		wp_trash_post( $this->ids['about'] );
		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['team'] )->post_parent, 'Precondition: moved up.' );
		$this->assertSame( [ 'company/about' ], $this->ledger->paths_for( $this->ids['company'] ), 'Precondition: the move is recorded.' );
		$this->select_mode( 'warn' );

		wp_untrash_post( $this->ids['about'] );

		$this->assertSame( $this->ids['about'], (int) get_post( $this->ids['team'] )->post_parent );
		$this->assertSame( $this->ids['about'], (int) get_post( $this->ids['history'] )->post_parent );
		$this->assertSame( 'company/about/team', get_page_uri( $this->ids['team'] ) );
		$this->assertSame( [], $this->ledger->paths_for( $this->ids['company'] ), 'The record of the move is removed.' );
	}

	public function test_a_page_trashed_with_its_subpages_before_a_switch_to_only_warn_is_restored_with_them(): void {
		update_option( Settings::OPTION, [ 'trash_policy' => 'trash_children' ] );
		wp_trash_post( $this->ids['about'] );
		$this->assertSame( 'trash', get_post_status( $this->ids['leadership'] ), 'Precondition: trashed too.' );
		$this->select_mode( 'warn' );

		wp_untrash_post( $this->ids['about'] );

		$this->assertSame( 'publish', get_post_status( $this->ids['leadership'] ) );
		$this->assertSame( 'company/about/team/leadership', get_page_uri( $this->ids['leadership'] ) );
	}

	public function test_a_page_trashed_under_only_warn_is_restored_after_a_switch(): void {
		$this->select_mode( 'warn' );
		wp_trash_post( $this->ids['about'] );
		$this->assertSame( 'company/about__trashed/team', get_page_uri( $this->ids['team'] ), 'Precondition: the URL changed.' );
		$this->select_mode( 'redirect' );

		wp_untrash_post( $this->ids['about'] );

		wp_publish_post( $this->ids['about'] );
		$this->assertSame( 'company/about/team', get_page_uri( $this->ids['team'] ) );
	}

	public function test_a_job_queued_before_a_switch_to_only_warn_is_finished(): void {
		$one = static fn(): int => 1;
		add_filter( 'kiln_hierarchy_guard_batch_threshold', $one );
		wp_trash_post( $this->ids['about'] );
		$this->assertTrue( $this->queue->has( $this->ids['about'] ), 'Precondition: one subpage is left to move.' );
		$this->select_mode( 'warn' );
		remove_filter( 'kiln_hierarchy_guard_batch_threshold', $one );

		$this->processor()->run( $this->ids['about'] );

		$this->assertFalse( $this->queue->has( $this->ids['about'] ) );
		foreach ( [ 'team', 'history' ] as $slug ) {
			$this->assertSame( $this->ids['company'], (int) get_post( $this->ids[ $slug ] )->post_parent, $slug );
			$this->assertSame( $this->ids[ $slug ], $this->resolver->resolve( 'page', 'company/about/' . $slug )->ID, 'The job records its URLs.' );
		}
	}

	/**
	 * Ways to trash About before the switch to "Only warn", by trash policy and by
	 * how far the job got.
	 *
	 * @return array<string,array{0:string,1:string}> Trash policy, and the state of the job.
	 */
	public static function trashed_before_a_switch(): array {
		return [
			'moved up'                            => [ Settings::POLICY_REPARENT, 'finished' ],
			'moved up, job not started'           => [ Settings::POLICY_REPARENT, 'queued' ],
			'moved up, job offered to a process'  => [ Settings::POLICY_REPARENT, 'offered' ],
			'moved up, job half done'             => [ Settings::POLICY_REPARENT, 'started' ],
			'trashed too'                         => [ Settings::POLICY_TRASH_CHILDREN, 'finished' ],
			'trashed too, job not started'        => [ Settings::POLICY_TRASH_CHILDREN, 'queued' ],
			'trashed too, job offered'            => [ Settings::POLICY_TRASH_CHILDREN, 'offered' ],
			'trashed too, job half done'          => [ Settings::POLICY_TRASH_CHILDREN, 'started' ],
			'trashed too, job run after a switch' => [ Settings::POLICY_TRASH_CHILDREN, 'resumed' ],
			'left where they are'                 => [ Settings::POLICY_KEEP, 'finished' ],
		];
	}

	/**
	 * Trashes About with a policy and leaves its job in a state.
	 *
	 * @param string $policy One of Settings::POLICIES.
	 * @param string $state  State from trashed_before_a_switch().
	 */
	private function trash_about( string $policy, string $state ): void {
		update_option(
			Settings::OPTION,
			[
				'mode'         => 'redirect',
				'trash_policy' => $policy,
			]
		);
		$one = static fn(): int => 1;
		if ( 'finished' !== $state ) {
			add_filter( 'kiln_hierarchy_guard_batch_threshold', $one );
			add_filter( 'kiln_hierarchy_guard_core_call_threshold', $one );
		}
		if ( in_array( $state, [ 'queued', 'resumed' ], true ) ) {
			$other = $this->page( 'other' );
			$this->page( 'below-other', $other );
			wp_trash_post( $other );
		}
		$token = 'offered' === $state ? $this->queue->lock( $this->ids['about'] ) : 0;
		wp_trash_post( $this->ids['about'] );
		if ( 0 !== $token ) {
			$this->queue->unlock( $this->ids['about'], $token );
			$this->assertTrue( $this->queue->has_offer( $this->ids['about'] ), 'Precondition: offered.' );
		}
		remove_filter( 'kiln_hierarchy_guard_batch_threshold', $one );
		remove_filter( 'kiln_hierarchy_guard_core_call_threshold', $one );
		$this->assertSame( in_array( $state, [ 'queued', 'started', 'resumed' ], true ), null !== $this->queue->load( $this->ids['about'] ), 'Precondition: the job.' );
	}

	/**
	 * @dataProvider trashed_before_a_switch
	 *
	 * @param string $policy One of Settings::POLICIES.
	 * @param string $state  State from trashed_before_a_switch().
	 */
	public function test_a_page_trashed_before_a_switch_and_deleted_under_only_warn_keeps_its_old_urls( string $policy, string $state ): void {
		$this->trash_about( $policy, $state );
		if ( in_array( $state, [ 'queued', 'offered', 'resumed' ], true ) ) {
			$this->assertSame( $this->ids['about'], (int) get_post( $this->ids['team'] )->post_parent, 'Precondition: Team is untouched.' );
			$this->assertSame( 'publish', get_post_status( $this->ids['team'] ), 'Precondition: Team is untouched.' );
			$this->assertSame( [], $this->ledger->paths_for( $this->ids['company'] ), 'Precondition: nothing is recorded yet.' );
		}
		$this->select_mode( 'warn' );
		if ( 'resumed' === $state ) {
			$this->processor()->run( $this->ids['about'] );
			$this->assertSame( 'trash', get_post_status( $this->ids['team'] ), 'Precondition: the job ran under Only warn.' );
		}

		wp_delete_post( $this->ids['about'], true );

		$this->select_mode( 'redirect' );
		$this->assertSame( [ 'company/about' ], $this->ledger->paths_for( $this->ids['company'] ) );
		foreach ( [ 'team', 'history' ] as $slug ) {
			if ( 'trash' === get_post_status( $this->ids[ $slug ] ) ) {
				$this->core_undo( $this->ids[ $slug ] );
			}
			$this->assertSame( $this->ids[ $slug ], $this->resolver->resolve( 'page', 'company/about/' . $slug )->ID ?? null, $slug );
		}
	}

	public function test_subpages_trashed_before_a_switch_and_deleted_under_only_warn_leave_their_own_subpages_their_old_urls(): void {
		$this->trash_about( Settings::POLICY_TRASH_CHILDREN, 'finished' );
		$this->select_mode( 'warn' );

		wp_delete_post( $this->ids['team'], true );
		wp_delete_post( $this->ids['about'], true );

		$this->select_mode( 'redirect' );
		$this->core_undo( $this->ids['leadership'] );
		$this->assertSame( $this->ids['leadership'], $this->resolver->resolve( 'page', 'company/about/team/leadership' )->ID ?? null );
	}

	public function test_a_page_trashed_again_after_only_warn_keeps_its_old_urls_too(): void {
		$this->select_mode( 'warn' );
		wp_trash_post( $this->ids['about'] );
		$this->core_undo( $this->ids['about'] );
		$this->trash_about( Settings::POLICY_KEEP, 'finished' );
		$this->select_mode( 'warn' );

		wp_delete_post( $this->ids['about'], true );

		$this->assertSame( [ 'company/about' ], $this->ledger->paths_for( $this->ids['company'] ) );
	}

	public function test_a_page_trashed_under_only_warn_and_deleted_after_a_switch_is_recorded(): void {
		$this->select_mode( 'warn' );
		wp_trash_post( $this->ids['about'] );
		$this->select_mode( 'redirect' );

		wp_delete_post( $this->ids['about'], true );

		$this->assertSame( [ 'company/about' ], $this->ledger->paths_for( $this->ids['company'] ) );
		$this->assertSame( $this->ids['team'], $this->resolver->resolve( 'page', 'company/about/team' )->ID ?? null );
	}

	/**
	 * @dataProvider trash_routes
	 *
	 * @param callable $trash Trashes the page with the given ID.
	 */
	public function test_a_page_trashed_and_deleted_under_only_warn_is_not_recorded_whatever_was_selected_between( callable $trash ): void {
		$this->select_mode( 'warn' );
		$trash( $this->ids['about'] );
		$this->select_mode( 'redirect' );
		$this->select_mode( 'warn' );

		wp_delete_post( $this->ids['about'], true );

		$this->assertFalse( Ledger::has_any_record() );
	}

	public function test_a_page_with_earlier_records_trashed_and_deleted_under_only_warn_passes_on_only_those(): void {
		$this->ledger->record( $this->ids['about'], 'company/who-we-are' );
		$this->select_mode( 'warn' );

		wp_trash_post( $this->ids['about'] );
		wp_delete_post( $this->ids['about'], true );

		$this->assertSame( [ 'company/who-we-are' ], $this->ledger->paths_for( $this->ids['company'] ) );
	}

	public function test_a_page_without_subpages_is_left_to_core(): void {
		wp_trash_post( $this->ids['history'] );

		$this->assertSame( [], $this->change() );
		$this->assertSame( [], $this->queue->roots() );
	}

	public function test_trash_children_then_core_s_undo_restores_previous_statuses(): void {
		$this->policy( Settings::POLICY_TRASH_CHILDREN );
		$plans = $this->page( 'plans', $this->ids['team'], 'draft' );

		wp_trash_post( $this->ids['about'] );
		foreach ( [ 'team', 'history', 'leadership' ] as $slug ) {
			$this->assertSame( 'trash', get_post_status( $this->ids[ $slug ] ), $slug );
		}
		$this->assertSame( 'trash', get_post_status( $plans ) );

		$this->core_undo( $this->ids['about'] );

		$this->assertSame( 'publish', get_post_status( $this->ids['about'] ) );
		foreach ( [ 'team', 'history', 'leadership' ] as $slug ) {
			$this->assertSame( 'publish', get_post_status( $this->ids[ $slug ] ), $slug );
		}
		$this->assertSame( 'draft', get_post_status( $plans ) );
	}

	public function test_core_s_restore_makes_the_parent_a_draft_and_subpages_keep_their_statuses(): void {
		$this->policy( Settings::POLICY_TRASH_CHILDREN );
		$plans = $this->page( 'plans', $this->ids['team'], 'draft' );
		wp_trash_post( $this->ids['about'] );

		wp_untrash_post( $this->ids['about'] );

		$this->assertSame( 'draft', get_post_status( $this->ids['about'] ), 'As core does.' );
		$this->assertSame( 'publish', get_post_status( $this->ids['team'] ) );
		$this->assertSame( 'publish', get_post_status( $this->ids['leadership'] ) );
		$this->assertSame( 'draft', get_post_status( $plans ) );
	}

	public function test_restoring_through_a_status_update_moves_subpages_back_after_the_save(): void {
		wp_trash_post( $this->ids['about'] );
		$during = null;
		$about  = $this->ids['about'];
		$team   = $this->ids['team'];
		add_action(
			'save_post_page',
			static function ( int $post_id ) use ( &$during, $about, $team ): void {
				if ( $post_id === $about ) {
					$during = (int) get_post( $team )->post_parent;
				}
			}
		);

		wp_update_post(
			[
				'ID'          => $this->ids['about'],
				'post_status' => 'publish',
			]
		);

		$this->assertSame( $this->ids['company'], $during, "The page's own save completes first." );
		$this->assertSame( 'about', get_post( $this->ids['about'] )->post_name, 'Precondition: core restored the slug.' );
		$this->assertSame( $this->ids['about'], (int) get_post( $this->ids['team'] )->post_parent );
		$this->assertNull( $this->ledger->find( 'page', 'company/about' ), 'The alias is gone once the page is back.' );
		$this->assertSame( 'restore', $this->change()['action'] );
		$this->assertSame( 2, $this->change()['counts']['moved'] );
	}

	public function test_core_s_undo_restores_the_parent_with_its_status_and_brings_subpages_back(): void {
		wp_trash_post( $this->ids['about'] );

		$this->core_undo( $this->ids['about'] );

		$this->assertSame( 'publish', get_post_status( $this->ids['about'] ), 'Core’s Undo gives it the status it had.' );
		$this->assertSame( $this->ids['about'], (int) get_post( $this->ids['history'] )->post_parent );
	}

	public function test_large_subtrees_move_in_background_batches(): void {
		add_filter( 'kiln_hierarchy_guard_batch_threshold', static fn(): int => 2 );
		$this->more_subpages( [ 'a', 'b', 'c' ] );

		wp_trash_post( $this->ids['about'] );

		$this->assertSame( 3, Subtree::count_live_children( $this->ids['about'], 'page', 10 ), 'Only the first batch ran inline.' );
		$this->assertTrue( $this->queue->is_scheduled() );
		$this->assertTrue( $this->change()['roots'][ $this->ids['about'] ]['job'] );

		$this->processor()->run( $this->ids['about'] );

		$this->assertSame( 0, Subtree::count_live_children( $this->ids['about'], 'page', 10 ) );
		$this->assertNull( $this->queue->load( $this->ids['about'] ) );
		$root = $this->change()['roots'][ $this->ids['about'] ];
		$this->assertSame( 5, $root['counts']['moved'] );
		$this->assertFalse( $root['job'] );
	}

	/**
	 * Adds subpages to about until it has the given number of descendants.
	 *
	 * @param int $descendants Number of descendants.
	 */
	private function fill_about( int $descendants ): void {
		for ( $i = 3; $i < $descendants; $i++ ) {
			$this->page( "kid-{$i}", $this->ids['about'] );
		}
	}

	/**
	 * Asserts that no work for about is left in the queue.
	 *
	 * @param string $message Assertion message.
	 */
	private function assert_finished_inline( string $message ): void {
		$this->assertNull( $this->queue->load( $this->ids['about'] ), $message );
		$this->assertFalse( $this->queue->is_scheduled(), $message );
		$this->assertFalse( $this->change()['roots'][ $this->ids['about'] ]['job'], $message );
	}

	public function test_a_subtree_of_exactly_the_core_budget_is_trashed_and_restored_inline(): void {
		$this->policy( Settings::POLICY_TRASH_CHILDREN );
		$this->fill_about( Operations::DEFAULT_CORE_THRESHOLD );

		wp_trash_post( $this->ids['about'] );

		$this->assertSame( 0, Subtree::count_live_descendants( $this->ids['about'], 'page', 100 ) );
		$this->assert_finished_inline( 'Trash.' );

		Harness::fresh_budget( $this->handler() );
		Harness::new_request();
		wp_untrash_post( $this->ids['about'] );

		$this->assertSame( Operations::DEFAULT_CORE_THRESHOLD, Subtree::count_live_descendants( $this->ids['about'], 'page', 100 ) );
		$this->assert_finished_inline( 'Restore.' );
	}

	public function test_a_subtree_one_past_the_core_budget_queues_the_rest(): void {
		$this->policy( Settings::POLICY_TRASH_CHILDREN );
		$this->fill_about( Operations::DEFAULT_CORE_THRESHOLD + 1 );

		wp_trash_post( $this->ids['about'] );

		$this->assertSame( 'publish', get_post_status( $this->ids['leadership'] ), 'The last subpage is left for the queue.' );
		$this->assertSame( Operations::DEFAULT_CORE_THRESHOLD, $this->queue->load( $this->ids['about'] )['counts']['trashed'] );
		$this->assertTrue( $this->queue->is_scheduled() );
		$this->assertTrue( $this->change()['roots'][ $this->ids['about'] ]['job'] );
	}

	public function test_exactly_the_move_budget_of_subpages_moves_up_inline(): void {
		$this->fill_about( Operations::DEFAULT_THRESHOLD + 1 );

		wp_trash_post( $this->ids['about'] );

		$this->assertSame( 0, Subtree::count_live_children( $this->ids['about'], 'page', 10 ) );
		$this->assert_finished_inline( 'Trash.' );
	}

	public function test_one_past_the_move_budget_of_subpages_queues_the_rest(): void {
		$this->fill_about( Operations::DEFAULT_THRESHOLD + 2 );

		wp_trash_post( $this->ids['about'] );

		$this->assertSame( 1, Subtree::count_live_children( $this->ids['about'], 'page', 10 ) );
		$this->assertTrue( $this->queue->is_scheduled() );
		$this->assertTrue( $this->change()['roots'][ $this->ids['about'] ]['job'] );
	}

	public function test_a_bulk_trash_past_the_budget_queues_every_parent_with_one_event(): void {
		add_filter( 'kiln_hierarchy_guard_batch_threshold', static fn(): int => 1 );
		$parents = [];
		for ( $i = 1; $i <= 5; $i++ ) {
			$parents[] = $this->page( "parent-{$i}" );
			$this->page( "child-{$i}-a", end( $parents ) );
			$this->page( "child-{$i}-b", end( $parents ) );
		}
		$writes = 0;
		$count  = static function () use ( &$writes ): void {
			++$writes;
		};
		add_action( 'update_option_cron', $count );

		foreach ( $parents as $parent ) {
			wp_trash_post( $parent );
		}
		remove_action( 'update_option_cron', $count );

		$this->assertSame( $parents, $this->queue->roots() );
		$this->assertCount( 1, array_filter( _get_cron_array(), static fn( array $hooks ): bool => isset( $hooks[ Queue::HOOK ] ) ) );
		$this->assertLessThanOrEqual( 3, $writes, 'The run, its watchdog and the daily rebuild of the records, once each.' );

		$this->processor()->handle();

		$this->assertSame( [], $this->queue->roots() );
		foreach ( $parents as $parent ) {
			$this->assertSame( 0, Subtree::count_live_children( $parent, 'page', 10 ) );
		}
	}

	public function test_a_bulk_trash_shares_one_budget_and_one_summary(): void {
		add_filter( 'kiln_hierarchy_guard_batch_threshold', static fn(): int => 3 );
		$services = $this->page( 'services' );
		$this->page( 'design', $services );
		$this->page( 'build', $services );

		$this->core_bulk( 'trash', [ $this->ids['about'], $services ] );

		$change = $this->change();
		$this->assertSame( [ $this->ids['about'], $services ], array_keys( $change['roots'] ) );
		$this->assertFalse( $change['roots'][ $this->ids['about'] ]['job'] );
		$this->assertTrue( $change['roots'][ $services ]['job'], 'The second parent got what was left of the budget.' );
		$this->assertSame( 3, $change['counts']['moved'] );
	}

	public function test_restoring_mid_batch_stops_the_job_and_brings_back_what_moved(): void {
		add_filter( 'kiln_hierarchy_guard_batch_threshold', static fn(): int => 2 );
		$this->more_subpages( [ 'a', 'b', 'c' ] );
		wp_trash_post( $this->ids['about'] );

		// Undo is a new request with a new budget.
		Harness::fresh_budget( $this->handler() );
		$this->core_undo( $this->ids['about'] );
		$this->assertSame( 5, Subtree::count_live_children( $this->ids['about'], 'page', 10 ), 'The inline restore already brought back the two that moved.' );
		$this->processor()->run( $this->ids['about'] );

		$this->assertSame( 5, Subtree::count_live_children( $this->ids['about'], 'page', 10 ) );
		$this->assertNull( $this->queue->load( $this->ids['about'] ) );
	}

	public function test_a_restore_while_a_batch_runs_is_handed_to_that_batch(): void {
		add_filter( 'kiln_hierarchy_guard_batch_threshold', static fn(): int => 1 );
		wp_trash_post( $this->ids['about'] );
		$token = $this->queue->lock( $this->ids['about'] );

		$this->core_undo( $this->ids['about'] );

		$this->assertSame( Operations::TYPE_RESTORE, $this->queue->offered( $this->ids['about'] )['type'] );
		$this->assertTrue( $this->change()['roots'][ $this->ids['about'] ]['job'] );

		$this->queue->unlock( $this->ids['about'], $token );
		$this->processor()->run( $this->ids['about'] );

		$this->assertSame( $this->ids['about'], (int) get_post( $this->ids['team'] )->post_parent );
		$this->assertSame( $this->ids['about'], (int) get_post( $this->ids['history'] )->post_parent );
	}

	public function test_a_restore_handed_to_the_process_holding_the_lock_counts_its_total_under_that_lock(): void {
		global $wpdb;
		add_filter( 'kiln_hierarchy_guard_batch_threshold', static fn(): int => 2 );
		$this->more_subpages( [ 'a', 'b', 'c' ] );
		wp_trash_post( $this->ids['about'] );
		$left = array_values( array_filter( [ 'team', 'history', 'a', 'b', 'c' ], fn( string $slug ): bool => (int) get_post( $this->ids[ $slug ] )->post_parent === $this->ids['about'] ) );
		$this->assertCount( 3, $left, 'Precondition: two moved inline, three wait for the job.' );

		Harness::fresh_budget( $this->handler() );
		Harness::new_request();
		$token = $this->queue->lock( $this->ids['about'] );
		$this->core_undo( $this->ids['about'] );
		$this->assertSame( 2, $this->queue->offered( $this->ids['about'] )['total'], 'Precondition: offered with the two marks counted without the lock.' );

		// The process with the lock moves another subpage up.
		$moved = $this->ids[ $left[0] ];
		$wpdb->update( $wpdb->posts, [ 'post_parent' => $this->ids['company'] ], [ 'ID' => $moved ] );
		clean_post_cache( $moved );
		Markers::add( $moved, Markers::moved_key( $this->ids['about'] ), Markers::encode_moved( $this->ids['company'], $left[0], $left[0], time() ) );
		$this->queue->unlock( $this->ids['about'], $token );

		$this->processor()->run( $this->ids['about'], 0, 0, 1 );

		$this->assertSame( 3, $this->queue->load( $this->ids['about'] )['total'], 'Counted when the holder adopted it, between its steps.' );
		Harness::new_request();
		$this->assertSame( [ 'Still restoring the subpages of “About” in the background: 2 of 3 done.' ], $this->notices()->progress_sentences( 'page' ) );
		$this->processor()->run( $this->ids['about'] );
		$this->assertSame( 5, Subtree::count_live_children( $this->ids['about'], 'page', 10 ) );
	}

	public function test_a_background_run_before_the_trash_request_ends_keeps_what_it_did(): void {
		add_filter( 'kiln_hierarchy_guard_batch_threshold', static fn(): int => 2 );
		$this->more_subpages( [ 'a', 'b', 'c' ] );
		// Record a change in an earlier request.
		wp_update_post(
			[
				'ID'        => $this->page( 'older' ),
				'post_name' => 'older-2',
			]
		);
		Harness::new_request();

		wp_trash_post( $this->ids['about'] );
		// Run the job in another process before the trash request ends.
		$seen = $this->in_another_process(
			function (): string {
				$change = (array) $this->log->latest( $this->admin );
				$this->processor()->run( $this->ids['about'] );
				return (string) ( $change['action'] ?? '' );
			}
		);
		Harness::new_request();

		$this->assertSame( 'save', $seen, 'The trash’s change is written once, when its request ends; the run does not need it.' );
		$this->assertNull( $this->queue->load( $this->ids['about'] ), 'Precondition: the run finished the job.' );
		$change = $this->stored_change( $this->admin );
		$root   = $change['roots'][ $this->ids['about'] ];
		$this->assertFalse( $root['job'], 'Nothing is still moving.' );
		$this->assertSame( 5, $root['counts']['moved'] );
		$this->assertSame( 5, $change['counts']['moved'] );
	}

	public function test_the_end_of_the_trash_request_keeps_what_a_background_run_did_since(): void {
		add_filter( 'kiln_hierarchy_guard_batch_threshold', static fn(): int => 2 );
		$this->more_subpages( [ 'a', 'b', 'c' ] );
		$services = $this->keep_policy_page( 'services', [ 'design' ] );

		// The job of about is queued before services is trashed.
		$this->core_bulk( 'trash', [ $this->ids['about'], $services ] );
		// Finish the job in another process before the request ends.
		$this->in_another_process( fn() => $this->processor()->run( $this->ids['about'] ) );
		Harness::new_request();

		$change = $this->stored_change( $this->admin );
		$root   = $change['roots'][ $this->ids['about'] ];
		$this->assertFalse( $root['job'], 'The request’s own write does not take back what the run stored.' );
		$this->assertSame( 5, $root['counts']['moved'] );
		$this->assertSame( 1, $change['roots'][ $services ]['counts']['kept'], 'What the request recorded after the job was queued is written too.' );
		$this->assertSame( 5, $change['counts']['moved'] );
		$this->assertSame( 1, $change['counts']['kept'] );
	}

	public function test_a_restore_handed_to_a_running_batch_keeps_what_that_batch_did(): void {
		add_filter( 'kiln_hierarchy_guard_batch_threshold', static fn(): int => 1 );
		wp_trash_post( $this->ids['about'] );
		// Undo is a new request, and another process has the lock.
		Harness::new_request();
		Harness::fresh_budget( $this->handler() );
		$token = $this->queue->lock( $this->ids['about'] );

		$this->core_undo( $this->ids['about'] );
		$this->assertSame( Operations::TYPE_RESTORE, $this->queue->offered( $this->ids['about'] )['type'], 'Precondition: the restore is offered to the run.' );
		// The other process finishes the restore before the request ends.
		$this->in_another_process(
			function () use ( $token ): void {
				$this->queue->unlock( $this->ids['about'], $token );
				$this->processor()->run( $this->ids['about'] );
			}
		);
		Harness::new_request();

		$change = $this->stored_change( $this->admin );
		$this->assertSame( 'restore', $change['action'] );
		$root = $change['roots'][ $this->ids['about'] ];
		$this->assertFalse( $root['job'], 'The run found the restore’s change and closed it.' );
		$this->assertSame( 1, $root['counts']['moved'], 'The one subpage the trash moved came back.' );
	}

	public function test_a_run_that_finishes_before_a_bulk_trash_ends_keeps_its_root_after_a_later_one(): void {
		// The job of about finishes in another process before the request ends.
		add_filter( 'kiln_hierarchy_guard_batch_threshold', static fn(): int => 2 );
		$this->more_subpages( [ 'a', 'b', 'c' ] );
		$services = $this->keep_policy_page( 'services', [ 'design' ] );

		$this->core_bulk( 'trash', [ $this->ids['about'], $services ] );
		$this->in_another_process( fn() => $this->processor()->run( $this->ids['about'] ) );
		Harness::new_request();

		$change = $this->stored_change( $this->admin );
		$about  = $change['roots'][ $this->ids['about'] ];
		$this->assertFalse( $about['job'] );
		$this->assertSame( 5, $about['counts']['moved'] );
		$this->assertSame( 1, $change['roots'][ $services ]['counts']['kept'] );
		$this->assertSame( [ '5 subpages moved up one level.', '1 subpage stayed where it is, but its URL changed.', 'Its old URL isn’t recorded.' ], $this->notices()->told( $change ), 'Nothing says pages are still moving.' );
		$this->assertNull( $this->queue->load( $this->ids['about'] ), 'No job is left that could correct it later.' );
		$this->assertSame( 6, $this->stored_pair_count() );
	}

	public function test_a_run_that_finishes_between_two_job_roots_of_a_bulk_trash_keeps_its_root(): void {
		// The job of about finishes in another process while the request trashes careers.
		add_filter( 'kiln_hierarchy_guard_batch_threshold', static fn(): int => 2 );
		$this->more_subpages( [ 'a', 'b', 'c' ] );
		$careers = $this->page( 'careers' );
		foreach ( [ 'x', 'y', 'z', 'w' ] as $slug ) {
			$this->page( $slug, $careers );
		}
		$about = $this->ids['about'];
		$ran   = false;
		add_action(
			'wp_trash_post',
			function ( $post_id ) use ( $careers, $about, &$ran ): void {
				if ( $careers === (int) $post_id && ! $ran ) {
					$ran = true;
					$this->in_another_process( fn() => $this->processor()->run( $about ) );
				}
			},
			1
		);

		$this->core_bulk( 'trash', [ $about, $careers ] );
		$this->assertTrue( $ran, 'Precondition: about’s run finished before careers was trashed.' );
		$this->assertNotNull( $this->queue->load( $careers ), 'Precondition: careers queued a job too.' );
		$this->in_another_process( fn() => $this->processor()->run( $careers ) );
		Harness::new_request();

		$change = $this->stored_change( $this->admin );
		$this->assertFalse( $change['roots'][ $about ]['job'] );
		$this->assertSame( 5, $change['roots'][ $about ]['counts']['moved'] );
		$this->assertFalse( $change['roots'][ $careers ]['job'] );
		$this->assertSame( 4, $change['roots'][ $careers ]['counts']['moved'] );
		$this->assertSame( [ '9 subpages moved up one level.' ], $this->notices()->told( $change ) );
		$this->assertSame( 10, $this->stored_pair_count() );
	}

	public function test_a_cron_process_that_runs_two_jobs_keeps_a_root_the_request_wrote_in_between(): void {
		// One process runs the job of about before the request ends, and the job of careers after it.
		add_filter( 'kiln_hierarchy_guard_batch_threshold', static fn(): int => 2 );
		$this->more_subpages( [ 'a', 'b', 'c' ] );
		$careers = $this->page( 'careers' );
		foreach ( [ 'x', 'y', 'z', 'w' ] as $slug ) {
			$this->page( $slug, $careers );
		}
		$services = $this->keep_policy_page( 'services', [ 'design' ] );
		$cron     = $this->another_process();

		$this->core_bulk( 'trash', [ $this->ids['about'], $careers, $services ] );
		$cron( fn() => $this->processor()->run( $this->ids['about'] ) );
		Harness::new_request();
		$cron( fn() => $this->processor()->run( $careers ) );

		$change = $this->stored_change( $this->admin );
		$this->assertFalse( $change['roots'][ $this->ids['about'] ]['job'] );
		$this->assertSame( 5, $change['roots'][ $this->ids['about'] ]['counts']['moved'] );
		$this->assertFalse( $change['roots'][ $careers ]['job'] );
		$this->assertSame( 4, $change['roots'][ $careers ]['counts']['moved'] );
		$this->assertArrayHasKey( $services, $change['roots'], 'The cron process’s second run does not drop the root the request wrote.' );
		$this->assertSame( 1, $change['roots'][ $services ]['counts']['kept'] );
		$this->assertSame( [ '9 subpages moved up one level.', '1 subpage stayed where it is, but its URL changed.', 'Its old URL isn’t recorded.' ], $this->notices()->told( $change ) );
	}

	public function test_a_bulk_trash_of_999_parents_past_the_budget_writes_its_change_once(): void {
		$parents = [];
		for ( $i = 0; $i < 999; $i++ ) {
			$parent    = $this->page( 'p' . $i );
			$parents[] = $parent;
			$this->page( 'c' . $i, $parent );
		}
		$writes = 0;
		add_filter(
			'pre_set_transient_' . Change_Log::key( $this->admin ),
			static function ( $value ) use ( &$writes ) {
				++$writes;
				return $value;
			}
		);

		$this->core_bulk( 'trash', $parents );

		$this->assertSame( 0, $writes, 'Nothing is written while the request trashes.' );
		$this->assertGreaterThanOrEqual( 999 - Operations::DEFAULT_THRESHOLD, count( $this->queue->roots( 1000 ) ), 'Precondition: past the budget, every later parent queues a job.' );
		Harness::new_request();
		$this->assertSame( 1, $writes, 'The change is written once, when the request ends.' );
		$change = $this->stored_change( $this->admin );
		$this->assertCount( 999, $change['roots'] );
		$this->assertSame( Operations::DEFAULT_THRESHOLD, $change['counts']['moved'] );
	}

	public function test_each_site_of_a_network_follows_its_own_mode(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only: run with npm run test:php:multisite.' );
		}
		grant_super_admin( $this->admin );
		$site = self::factory()->blog->create();
		$this->select_mode( 'warn' );
		switch_to_blog( $site );
		update_option( 'permalink_structure', '/%postname%/' );
		$this->select_mode( 'handle' );
		$parent = $this->page( 'parent-b' );
		$child  = $this->page( 'child-b', $parent );
		restore_current_blog();

		// In one request, trash and delete a page on each site.
		wp_trash_post( $this->ids['about'] );
		$this->assertSame( $this->ids['about'], (int) get_post( $this->ids['team'] )->post_parent, 'Left under Only warn.' );
		wp_delete_post( $this->ids['about'], true );
		switch_to_blog( $site );
		wp_trash_post( $parent );
		$moved_to = (int) get_post( $child )->post_parent;
		wp_delete_post( $parent, true );
		$roots = Root_List::paths( 'page' );
		restore_current_blog();

		$this->assertSame( 0, $moved_to, 'Moved up on the other site.' );
		$this->assertSame( [ 'parent-b' ], $roots, 'Recorded on the other site.' );
		$this->assertFalse( Ledger::has_any_record(), 'Not on this one.' );
	}

	public function test_a_job_on_another_site_keeps_its_record_on_that_site(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only: run with npm run test:php:multisite.' );
		}
		grant_super_admin( $this->admin );
		add_filter( 'kiln_hierarchy_guard_batch_threshold', static fn(): int => 2 );
		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		update_option( 'permalink_structure', '/%postname%/' );
		$parent = $this->page( 'parent-b' );
		foreach ( [ 'a', 'b', 'c', 'd' ] as $slug ) {
			$this->page( $slug, $parent );
		}
		restore_current_blog();
		Harness::new_request();
		Harness::fresh_budget( $this->handler() );

		// In one request, trash a page on the second site and save a page on the main site.
		switch_to_blog( $site );
		wp_trash_post( $parent );
		$queued = null !== ( new Queue() )->load( $parent );
		restore_current_blog();
		wp_update_post(
			[
				'ID'        => $this->ids['about'],
				'post_name' => 'about-2',
			]
		);
		Harness::new_request();
		$this->assertTrue( $queued, 'Precondition: the trash queued a job on site B.' );

		// Finish the job on the second site.
		$run    = static fn() => ( new Processor( new Queue(), new Operations( new Ledger(), new Mover() ), new Change_Log() ) )->run( $parent );
		$record = fn() => get_transient( Change_Log::job_key( $this->admin, $parent ) );
		switch_to_blog( $site );
		$this->in_another_process( $run );
		$on_site = $this->in_another_process( $record );
		$other   = $this->stored_change( $this->admin );
		restore_current_blog();
		$on_main = $this->in_another_process( $record );
		$main    = $this->stored_change( $this->admin );

		$this->assertIsArray( $on_site, 'The job’s record is on its own site.' );
		$this->assertFalse( $on_main, 'The main site has none.' );
		$this->assertSame( $other['id'], $on_site['change'] );
		$this->assertSame( 'trash', $other['action'] );
		$this->assertFalse( $other['roots'][ $parent ]['job'], 'Site B’s change has its job’s record laid over it.' );
		$this->assertSame( 4, $other['roots'][ $parent ]['counts']['moved'] );
		$this->assertSame( 'save', $main['action'] );
		$this->assertSame( [ $this->ids['about'] ], array_keys( $main['roots'] ), 'The main site’s change has its own save only.' );
	}

	public function test_bulk_trash_and_undo_of_a_parent_and_its_subpage_round_trip(): void {
		$contact = $this->page( 'contact' );

		$this->core_bulk( 'trash', [ $this->ids['about'], $this->ids['team'], $contact ] );

		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['history'] )->post_parent );
		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['leadership'] )->post_parent, 'Its own trash moved it past both trashed pages.' );

		$this->core_bulk( 'undo', [ $this->ids['about'], $this->ids['team'], $contact ] );

		$this->assertSame( $this->ids['about'], (int) get_post( $this->ids['history'] )->post_parent );
		$this->assertSame( $this->ids['team'], (int) get_post( $this->ids['leadership'] )->post_parent );
		foreach ( [ $this->ids['about'], $this->ids['team'], $contact ] as $id ) {
			$this->assertSame( 'publish', get_post_status( $id ), "Core's Undo keeps every page's status." );
		}
	}

	public function test_bulk_trash_and_undo_with_trash_children_round_trip(): void {
		$this->policy( Settings::POLICY_TRASH_CHILDREN );
		$contact = $this->page( 'contact' );

		$this->core_bulk( 'trash', [ $this->ids['about'], $this->ids['team'], $contact ] );

		foreach ( [ 'team', 'history', 'leadership' ] as $slug ) {
			$this->assertSame( 'trash', get_post_status( $this->ids[ $slug ] ), $slug );
		}

		$this->core_bulk( 'undo', [ $this->ids['about'], $this->ids['team'], $contact ] );

		foreach ( [ 'about', 'team', 'history', 'leadership' ] as $slug ) {
			$this->assertSame( 'publish', get_post_status( $this->ids[ $slug ] ), $slug );
		}
		$this->assertSame( 'publish', get_post_status( $contact ) );
	}

	public function test_restoring_everything_from_the_trash_view_never_stops_core(): void {
		$this->policy( Settings::POLICY_TRASH_CHILDREN );
		wp_trash_post( $this->ids['about'] );

		$this->core_bulk( 'untrash', [ $this->ids['about'], $this->ids['team'], $this->ids['history'], $this->ids['leadership'] ] );

		$this->assertSame( 'draft', get_post_status( $this->ids['about'] ), 'Selected on its own, as core does.' );
		foreach ( [ 'team', 'history', 'leadership' ] as $slug ) {
			$this->assertSame( 'publish', get_post_status( $this->ids[ $slug ] ), $slug );
		}
	}

	public function test_a_subpage_restored_on_its_own_stays_out_of_its_parent_s_restore(): void {
		$this->policy( Settings::POLICY_TRASH_CHILDREN );
		wp_trash_post( $this->ids['about'] );

		wp_untrash_post( $this->ids['history'] );
		$this->assertSame( 'publish', get_post_status( $this->ids['history'] ), 'It still gets its previous status.' );
		wp_trash_post( $this->ids['history'] );

		$this->core_undo( $this->ids['about'] );

		$this->assertSame( 'trash', get_post_status( $this->ids['history'] ), 'Trashed on purpose since.' );
		$this->assertSame( 'publish', get_post_status( $this->ids['team'] ) );
	}

	/**
	 * Trashes about, and then permanently deletes the subpages that moved up, so
	 * that no markers are left.
	 */
	private function trash_about_and_delete_what_it_moved(): void {
		$this->policy( Settings::POLICY_REPARENT );
		wp_trash_post( $this->ids['about'] );
		$this->assertTrue( $this->ledger->holds( $this->ids['about'], 'company/about' ), 'Precondition: in the Trash, About holds its own old URL.' );
		wp_delete_post( $this->ids['team'], true );
		wp_delete_post( $this->ids['history'], true );
		Harness::new_request();
	}

	public function test_a_page_restored_with_nothing_to_bring_back_holds_no_entry_for_the_url_it_is_back_at(): void {
		$this->trash_about_and_delete_what_it_moved();
		wp_untrash_post( $this->ids['about'] );
		wp_publish_post( $this->ids['about'] );

		$this->assertSame( 'company/about', Paths::uri( get_post( $this->ids['about'] ) ), 'Precondition: back at its URL.' );
		$this->assertNull( $this->queue->load( $this->ids['about'] ), 'Precondition: no job.' );
		$this->assertFalse( $this->ledger->holds( $this->ids['about'], 'company/about' ), 'As a restore job ends: no entry for the URL it is back at.' );
	}

	public function test_a_page_restored_while_another_process_holds_its_lock_ends_its_restore_in_that_process(): void {
		$this->trash_about_and_delete_what_it_moved();
		$token = $this->queue->lock( $this->ids['about'] );
		wp_untrash_post( $this->ids['about'] );

		$this->assertTrue( $this->ledger->holds( $this->ids['about'], 'company/about' ), 'Nothing is decided without the lock.' );
		$this->assertSame( Operations::TYPE_RESTORE, $this->queue->offered( $this->ids['about'] )['type'] ?? null, 'The restore waits for the process that holds the lock.' );
		Harness::new_request();
		$this->assertSame( [], $this->notices()->progress_sentences( 'page' ), 'It has counted nothing to bring back, so no progress is told.' );
		$this->assertSame( [], $this->notices()->told( $this->log->latest( $this->admin ) ), 'Nor that the rest are on their way.' );

		$this->queue->unlock( $this->ids['about'], $token );
		$this->processor()->run( $this->ids['about'] );
		$this->assertFalse( $this->ledger->holds( $this->ids['about'], 'company/about' ), 'That process ends the restore.' );
		$this->assertSame( [], $this->queue->roots() );
	}

	public function test_a_subpage_deleted_out_of_the_trash_before_its_parent_s_restore_leaves_its_subpage_its_old_url(): void {
		$this->policy( Settings::POLICY_TRASH_CHILDREN );
		wp_trash_post( $this->ids['about'] );

		wp_delete_post( $this->ids['team'], true );
		wp_untrash_post( $this->ids['about'] );

		$this->assertSame( $this->ids['about'], (int) get_post( $this->ids['leadership'] )->post_parent, 'Precondition: core moved leadership up under about.' );
		$this->assertSame( 'publish', get_post_status( $this->ids['leadership'] ) );
		$this->assertSame( $this->ids['leadership'], $this->resolver->resolve( 'page', 'company/about/team/leadership' )->ID );
		$this->assertSame( [ 'company/about/team/leadership' ], $this->ledger->paths_for( $this->ids['leadership'] ), 'Recorded on the subpage itself.' );
		$this->assertSame( [], $this->ledger->paths_for( $this->ids['about'] ), 'Not on the parent.' );
		$this->assertFalse( get_option( Root_List::OPTION ), 'Not in the root list.' );
	}

	public function test_a_subpage_deleted_out_of_the_trash_records_only_the_urls_its_subpages_showed(): void {
		$this->policy( Settings::POLICY_TRASH_CHILDREN );
		$draft = $this->page( 'draft-kid', $this->ids['team'], 'draft' );
		$older = $this->page( 'older-kid', $this->ids['team'] );
		wp_trash_post( $older );
		Harness::fresh_budget( $this->handler() );
		Harness::new_request();
		wp_trash_post( $this->ids['about'] );

		wp_delete_post( $this->ids['team'], true );

		$this->assertSame( [ 'company/about/team/leadership' ], $this->ledger->paths_for( $this->ids['leadership'] ) );
		$this->assertSame( [], $this->ledger->paths_for( $draft ), 'A draft never had a public URL.' );
		$this->assertSame( [ 'company/about/team/older-kid' ], $this->ledger->paths_for( $older ), 'Published until its own trash: that URL was public.' );
	}

	/**
	 * Trashes about and its subpages as a user who can't delete leadership.
	 */
	private function trash_about_keeping_leadership(): void {
		$this->policy( Settings::POLICY_TRASH_CHILDREN );
		$locked = $this->ids['leadership'];
		$deny   = static function ( array $caps, string $cap, int $user_id, array $args ) use ( $locked ): array {
			return 'delete_post' === $cap && isset( $args[0] ) && (int) $args[0] === $locked ? [ 'do_not_allow' ] : $caps;
		};
		add_filter( 'map_meta_cap', $deny, 10, 4 );
		wp_trash_post( $this->ids['about'] );
		remove_filter( 'map_meta_cap', $deny, 10 );

		$this->assertSame( 'trash', get_post_status( $this->ids['team'] ), 'Precondition: team went with about.' );
		$this->assertSame( 'publish', get_post_status( $this->ids['leadership'] ), 'Precondition: leadership stayed live.' );
	}

	public function test_empty_trash_keeps_the_url_of_a_subpage_the_user_could_not_trash(): void {
		$this->trash_about_keeping_leadership();

		// Delete the subpage before its parent.
		wp_delete_post( $this->ids['team'], true );
		wp_delete_post( $this->ids['about'], true );

		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['leadership'] )->post_parent );
		$this->assertSame( $this->ids['leadership'], $this->resolver->resolve( 'page', 'company/about/team/leadership' )->ID );
		$this->assertSame( [ 'company/about/team/leadership' ], $this->ledger->paths_for( $this->ids['leadership'] ) );
	}

	public function test_empty_trash_parent_first_keeps_the_url_of_a_subpage_the_user_could_not_trash(): void {
		$this->trash_about_keeping_leadership();

		wp_delete_post( $this->ids['about'], true );
		wp_delete_post( $this->ids['team'], true );

		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['leadership'] )->post_parent );
		$this->assertSame( $this->ids['leadership'], $this->resolver->resolve( 'page', 'company/about/team/leadership' )->ID );
		$this->assertSame( [ 'company/about' ], $this->ledger->paths_for( $this->ids['company'] ), 'Only the URL of about itself is on its parent.' );
		$this->assertFalse( get_option( Root_List::OPTION ), 'Nothing in the root list.' );
	}

	public function test_an_older_url_of_a_trashed_page_is_not_redirected_to_its_parent(): void {
		$this->policy( Settings::POLICY_REPARENT );
		wp_update_post(
			[
				'ID'        => $this->ids['about'],
				'post_name' => 'about-us',
			]
		);
		wp_update_post(
			[
				'ID'        => $this->ids['about'],
				'post_name' => 'about',
			]
		);
		$this->assertSame( [ 'company/about-us' ], $this->ledger->paths_for( $this->ids['about'] ), 'Precondition: about holds its older URL.' );

		wp_trash_post( $this->ids['about'] );

		$this->assertNull( $this->resolver->resolve( 'page', 'company/about-us' ), 'A restore would give the page its URLs back.' );
		$this->assertNull( $this->resolver->resolve( 'page', 'company/about' ) );
		$this->assertSame( $this->ids['team'], $this->resolver->resolve( 'page', 'company/about-us/team' )->ID );
	}

	public function test_a_trashed_page_is_not_redirected_to_its_parent_after_the_parent_is_trashed_and_restored(): void {
		$this->policy( Settings::POLICY_REPARENT );
		wp_trash_post( $this->ids['about'] );
		Harness::fresh_budget( $this->handler() );
		Harness::new_request();
		wp_trash_post( $this->ids['company'] );
		Harness::fresh_budget( $this->handler() );
		Harness::new_request();

		wp_untrash_post( $this->ids['company'] );
		wp_publish_post( $this->ids['company'] );

		$this->assertSame( 'trash', get_post_status( $this->ids['about'] ), 'Precondition: about is still in the trash.' );
		$this->assertNull( $this->resolver->resolve( 'page', 'company/about' ) );
		$this->assertSame( $this->ids['history'], $this->resolver->resolve( 'page', 'company/about/history' )->ID );
	}

	public function test_a_trashed_page_is_not_redirected_to_its_parent_after_a_page_above_is_deleted(): void {
		$this->policy( Settings::POLICY_REPARENT );
		$org = $this->page( 'org' );
		wp_update_post(
			[
				'ID'          => $this->ids['company'],
				'post_parent' => $org,
			]
		);
		wp_trash_post( $this->ids['about'] );

		wp_delete_post( $this->ids['company'], true );

		$this->assertSame( $org, (int) get_post( $this->ids['about'] )->post_parent, 'Precondition: core moved about up under org.' );
		$this->assertNull( $this->resolver->resolve( 'page', 'org/company/about' ) );
		$this->assertSame( $this->ids['history'], $this->resolver->resolve( 'page', 'org/company/about/history' )->ID );
	}

	/**
	 * Moves company to a new top-level page.
	 *
	 * @return int ID of the new page.
	 */
	private function company_under_org(): int {
		$org = $this->page( 'org' );
		wp_update_post(
			[
				'ID'          => $this->ids['company'],
				'post_parent' => $org,
			]
		);
		return $org;
	}

	/**
	 * Changes the slug of about to about-us and back, so that company/about-us is
	 * recorded.
	 */
	private function about_was_about_us(): void {
		foreach ( [ 'about-us', 'about' ] as $slug ) {
			wp_update_post(
				[
					'ID'        => $this->ids['about'],
					'post_name' => $slug,
				]
			);
		}
	}

	/**
	 * Renames a page.
	 *
	 * @param int    $id   Page ID.
	 * @param string $slug New slug.
	 */
	private function rename_page( int $id, string $slug ): void {
		wp_update_post(
			[
				'ID'        => $id,
				'post_name' => $slug,
			]
		);
	}

	public function test_a_trashed_page_s_older_url_is_not_redirected_to_its_parent_once_the_parent_is_renamed(): void {
		$this->policy( Settings::POLICY_REPARENT );
		$this->about_was_about_us();
		wp_trash_post( $this->ids['about'] );

		$this->rename_page( $this->ids['company'], 'corp' );

		$this->assertNull( $this->resolver->resolve( 'page', 'company/about-us' ) );
		$this->assertSame( $this->ids['team'], $this->resolver->resolve( 'page', 'company/about-us/team' )->ID );
	}

	public function test_a_trashed_page_s_older_url_is_not_redirected_to_its_parent_once_the_parent_is_moved(): void {
		$this->policy( Settings::POLICY_REPARENT );
		$this->about_was_about_us();
		wp_trash_post( $this->ids['about'] );

		wp_update_post(
			[
				'ID'          => $this->ids['company'],
				'post_parent' => $this->page( 'org' ),
			]
		);

		$this->assertNull( $this->resolver->resolve( 'page', 'company/about-us' ) );
	}

	public function test_a_trashed_page_is_not_redirected_to_its_new_parent_once_that_is_renamed(): void {
		$this->policy( Settings::POLICY_REPARENT );
		$org = $this->company_under_org();
		wp_trash_post( $this->ids['about'] );
		wp_delete_post( $this->ids['company'], true );

		$this->rename_page( $org, 'group' );

		$this->assertSame( $org, (int) get_post( $this->ids['about'] )->post_parent, 'Precondition: core moved about up under org.' );
		$this->assertNull( $this->resolver->resolve( 'page', 'org/company/about' ) );
		$this->assertSame( $this->ids['history'], $this->resolver->resolve( 'page', 'org/company/about/history' )->ID );
	}

	public function test_a_trashed_page_is_not_redirected_to_its_grandparent_once_that_is_renamed(): void {
		$this->policy( Settings::POLICY_REPARENT );
		$org = $this->company_under_org();
		wp_trash_post( $this->ids['about'] );
		Harness::fresh_budget( $this->handler() );
		Harness::new_request();
		wp_trash_post( $this->ids['company'] );

		$this->rename_page( $org, 'group' );

		$this->assertNull( $this->resolver->resolve( 'page', 'org/company/about' ) );
	}

	/**
	 * Policies and the policy that is applied when the cap is 2.
	 *
	 * @return array<string,array{string,int,string,bool}>
	 */
	public static function policies_at_the_cap(): array {
		return [
			'trash, at the cap'       => [ 'trash_children', 2, 'trash_children', false ],
			'trash, past the cap'     => [ 'trash_children', 3, 'reparent', true ],
			'trash, far past the cap' => [ 'trash_children', 1001, 'reparent', true ],
			'trash, none to count'    => [ 'trash_children', 0, 'trash_children', false ],
			'move up, at the cap'     => [ 'reparent', 2, 'reparent', false ],
			'move up, past the cap'   => [ 'reparent', 3, 'reparent', false ],
			'leave, past the cap'     => [ 'keep', 3, 'keep', false ],
			'leave, none to count'    => [ 'keep', 0, 'keep', false ],
		];
	}

	/**
	 * @dataProvider policies_at_the_cap
	 *
	 * @param string $policy      Trash policy.
	 * @param int    $descendants Number of descendants.
	 * @param string $applied     Applied policy.
	 * @param bool   $fallback    Whether the subpages move up because of the cap.
	 */
	public function test_what_trashing_does_is_the_policy_except_past_the_cap( string $policy, int $descendants, string $applied, bool $fallback ): void {
		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 2 );

		$this->assertSame(
			[
				'policy'   => $applied,
				'fallback' => $fallback,
			],
			Trash_Handler::effective_policy( $policy, $descendants )
		);
	}

	public function test_too_many_subpages_to_trash_move_up_instead(): void {
		$this->policy( Settings::POLICY_TRASH_CHILDREN );
		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 2 );

		wp_trash_post( $this->ids['about'] );

		$this->assertSame( 'publish', get_post_status( $this->ids['team'] ) );
		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['team'] )->post_parent );
		$root = $this->change()['roots'][ $this->ids['about'] ];
		$this->assertTrue( $root['fallback'] );
		$this->assertSame( Settings::POLICY_REPARENT, $root['policy'] );
		$this->assertTrue( $root['urls']['capped'] );
	}

	public function test_subpages_of_a_page_under_a_trashed_parent_move_to_the_nearest_live_ancestor(): void {
		$company = $this->ids['company'];
		add_filter( 'kiln_hierarchy_guard_trash_policy', static fn( string $policy, \WP_Post $post ): string => $post->ID === $company ? Settings::POLICY_KEEP : $policy, 10, 2 );
		wp_trash_post( $this->ids['company'] );

		wp_trash_post( $this->ids['about'] );

		$this->assertSame( 0, (int) get_post( $this->ids['team'] )->post_parent );
		$this->assertSame( $this->ids['team'], $this->resolver->resolve( 'page', 'company/about/team' )->ID );
	}

	public function test_deleting_a_trashed_parent_for_good_cleans_up_its_markers(): void {
		wp_trash_post( $this->ids['about'] );
		$this->assertSame( 2, Markers::count( $this->ids['about'], 10 ), 'Precondition.' );

		wp_delete_post( $this->ids['about'], true );

		$this->assertSame( 0, Markers::count( $this->ids['about'], 10 ) );
		$this->assertNull( $this->queue->load( $this->ids['about'] ) );
		$this->assertSame( $this->ids['team'], $this->resolver->resolve( 'page', 'company/about/team' )->ID, 'Old URLs still resolve.' );
		$this->assertSame( $this->ids['company'], $this->resolver->resolve( 'page', 'company/about' )->ID, 'Now that it is gone, its URL leads to its parent.' );
	}

	public function test_a_restore_whose_save_never_finished_is_queued_at_shutdown(): void {
		wp_trash_post( $this->ids['about'] );
		$this->untrash_raw( $this->ids['about'] );
		$this->handler()->on_transition( 'publish', 'trash', get_post( $this->ids['about'] ) );

		$this->handler()->flush_pending();

		$this->assertSame( Operations::TYPE_RESTORE, $this->queue->load( $this->ids['about'] )['type'] );
		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['team'] )->post_parent, 'Nothing runs inline at shutdown.' );

		$this->processor()->run( $this->ids['about'] );

		$this->assertSame( $this->ids['about'], (int) get_post( $this->ids['team'] )->post_parent );
	}

	public function test_unsupported_types_are_ignored(): void {
		register_post_type(
			'hg_private',
			[
				'public'       => false,
				'hierarchical' => true,
			]
		);
		$parent = self::factory()->post->create( [ 'post_type' => 'hg_private' ] );
		$child  = self::factory()->post->create(
			[
				'post_type'   => 'hg_private',
				'post_parent' => $parent,
			]
		);

		wp_trash_post( $parent );

		$this->assertSame( $parent, (int) get_post( $child )->post_parent );
	}

	public function test_cli_lines_say_what_happened(): void {
		$job                     = Operations::new_job(
			Operations::TYPE_REPARENT,
			12,
			'page',
			0,
			[
				'to'    => 7,
				'total' => 900,
			]
		);
		$job['counts']['moved']  = 200;
		$job['counts']['denied'] = 2;
		$job['counts']['kept']   = 2;

		$this->assertSame(
			[
				'Moved 200 subpages of page 12 up under page 7.',
				'Skipped 2 subpages the user cannot change.',
				'698 more are queued. Run `wp kiln-hierarchy-guard process-jobs` to finish now.',
			],
			Trash_Handler::cli_lines( $job, true )
		);

		$job['to']               = 0;
		$job['counts']['denied'] = 0;
		$this->assertSame( [ 'Moved 200 subpages of page 12 to the top level.', 'Left 2 subpages of page 12 where they are.' ], Trash_Handler::cli_lines( $job, false ), 'Kept, though not for want of permission.' );

		$restore                       = Operations::new_job( Operations::TYPE_RESTORE, 12, 'page', 0 );
		$restore['counts']['moved']    = 1;
		$restore['counts']['restored'] = 3;
		$this->assertSame( [ 'Moved 1 subpage back under page 12.', 'Restored 3 subpages of page 12 from the Trash.' ], Trash_Handler::cli_lines( $restore, false ) );

		$job['to']              = 7;
		$job['counts']['moved'] = 899;
		$job['counts']['kept']  = 0;
		$this->assertSame(
			[
				'Moved 899 subpages of page 12 up under page 7.',
				'1 more is queued. Run `wp kiln-hierarchy-guard process-jobs` to finish now.',
			],
			Trash_Handler::cli_lines( $job, true )
		);
		$job['total'] = 1000;
		$this->assertSame( 'The rest are queued. Run `wp kiln-hierarchy-guard process-jobs` to finish now.', Trash_Handler::cli_lines( $job, true )[1], 'At the cap, the total is only where counting stopped.' );

		$cleanup                     = Operations::new_job( Operations::TYPE_CLEANUP, 12, 'page', 0, [ 'total' => 900 ] );
		$cleanup['counts']['denied'] = 2;
		$this->assertSame( [], Trash_Handler::cli_lines( $cleanup, true ), 'A cleanup after a page deleted for good says nothing, queued or not.' );

		$handed = Operations::new_job( Operations::TYPE_RESTORE, 12, 'page', 0, [ 'total' => 0 ] );
		$this->assertSame( [], Trash_Handler::cli_lines( $handed, true ), 'A restore handed off with nothing counted says nothing is queued.' );
		$handed['counts']['moved'] = 1;
		$this->assertSame( [ 'Moved 1 subpage back under page 12.', 'The rest are queued. Run `wp kiln-hierarchy-guard process-jobs` to finish now.' ], Trash_Handler::cli_lines( $handed, true ), 'Once it has brought one back, the rest are queued.' );
		$trash = Operations::new_job( Operations::TYPE_REPARENT, 12, 'page', 0, [ 'total' => 0 ] );
		$this->assertSame( [ 'The rest are queued. Run `wp kiln-hierarchy-guard process-jobs` to finish now.' ], Trash_Handler::cli_lines( $trash, true ), 'A trash says the rest are queued even with nothing counted.' );
	}

	public function test_a_subpage_with_its_parent_s_slug_leaves_the_parent_its_url(): void {
		$twin = $this->page( 'about', $this->ids['about'] );

		wp_trash_post( $this->ids['about'] );

		$this->assertSame( 'about-2', get_post( $twin )->post_name, 'The slug stays free for the parent.' );
		$this->assertSame( $twin, $this->resolver->resolve( 'page', 'company/about/about' )->ID );

		$this->core_undo( $this->ids['about'] );

		$this->assertSame( 'about', get_post( $this->ids['about'] )->post_name );
		$this->assertSame( $this->ids['about'], (int) get_post( $twin )->post_parent );
		$this->assertSame( 'about', get_post( $twin )->post_name );
	}

	public function test_deleting_a_page_whose_batch_is_running_leaves_the_job_to_that_batch(): void {
		$this->policy( Settings::POLICY_TRASH_CHILDREN );
		add_filter( 'kiln_hierarchy_guard_core_call_threshold', static fn(): int => 1 );
		wp_trash_post( $this->ids['about'] );
		$this->assertNotNull( $this->queue->load( $this->ids['about'] ), 'Precondition: a trash job is queued.' );
		$token = $this->queue->lock( $this->ids['about'] );

		wp_delete_post( $this->ids['about'], true );

		$this->assertNotNull( $this->queue->load( $this->ids['about'] ), 'The running batch owns the slot.' );
		$this->queue->unlock( $this->ids['about'], $token );

		$this->processor()->run( $this->ids['about'] );

		$this->assertNull( $this->queue->load( $this->ids['about'] ), 'The batch found the page gone and ended the job.' );
	}

	public function test_deleting_a_page_without_a_job_writes_no_lock(): void {
		$locks = [];
		add_filter(
			'query',
			static function ( $sql ) use ( &$locks ) {
				if ( str_contains( (string) $sql, 'kiln_hierarchy_guard_lock_' ) ) {
					$locks[] = $sql;
				}
				return $sql;
			}
		);

		wp_delete_post( $this->ids['history'], true );

		$this->assertSame( [], $locks );
	}

	public function test_a_failed_write_to_the_root_list_does_not_stop_a_trash(): void {
		add_filter( 'wp_trigger_error_trigger_error', '__return_false' );
		$writes = static fn( string $query ): bool => ! str_starts_with( $query, 'SELECT' ) && str_contains( $query, "'" . Root_List::OPTION . "'" );

		$trashed = Harness::while_failing( $writes, fn() => wp_trash_post( $this->ids['company'] ) );

		$this->assertInstanceOf( \WP_Post::class, $trashed );
		$this->assertSame( 'trash', get_post_status( $this->ids['company'] ) );
		$this->assertSame( 0, (int) get_post( $this->ids['about'] )->post_parent );
	}
}
