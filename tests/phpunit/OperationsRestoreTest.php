<?php
/**
 * Tests for restoring subpages and for the cleanup.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Redirects\Resolver;
use KilnHierarchyGuard\Root_List;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Trash\Change_Log;
use KilnHierarchyGuard\Trash\Guard;
use KilnHierarchyGuard\Trash\Markers;
use KilnHierarchyGuard\Trash\Mover;
use KilnHierarchyGuard\Trash\Operations;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Trash\Operations
 */
final class OperationsRestoreTest extends WP_UnitTestCase {

	use Trash_Fixtures;

	/**
	 * Page IDs, keyed by slug.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	private Ledger $ledger;

	private Operations $operations;

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings::OPTION );
		delete_option( Root_List::OPTION );
		Post_Types::reset();
		$this->set_permalink_structure( '/%postname%/' );
		$this->ledger     = new Ledger();
		$this->operations = new Operations( $this->ledger, new Mover() );
		$this->ids        = $this->make_tree();
		$this->trash_raw( $this->ids['about'] );
	}

	public function tear_down(): void {
		$this->end_core_bulk();
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	/**
	 * Moves the subpages of About up.
	 */
	private function move_out(): void {
		Harness::run_job(
			$this->operations,
			Operations::new_job(
				Operations::TYPE_REPARENT,
				$this->ids['about'],
				'page',
				0,
				[
					'to'    => $this->ids['company'],
					'paths' => [ 'company/about' ],
				]
			)
		);
	}

	/**
	 * Trashes the subpages of About.
	 */
	private function trash_out(): void {
		Harness::run_job( $this->operations, Operations::new_job( Operations::TYPE_TRASH, $this->ids['about'], 'page', 0 ) );
	}

	/**
	 * Restores the subpages of About.
	 *
	 * @return array<string,mixed>
	 */
	private function restore(): array {
		return Harness::run_job( $this->operations, Operations::new_job( Operations::TYPE_RESTORE, $this->ids['about'], 'page', 0 ) );
	}

	/**
	 * Restores the subpages of About as an editor without a capability for some of
	 * them.
	 *
	 * @param string $capability Meta capability that is denied.
	 * @param int[]  $refused    IDs of the subpages.
	 * @return array<string,mixed>
	 */
	private function restore_without( string $capability, array $refused ): array {
		$user = self::factory()->user->create( [ 'role' => 'editor' ] );
		$deny = static fn( array $caps, string $cap, int $user_id, array $args ): array => $cap === $capability && $user_id === $user && in_array( (int) ( $args[0] ?? 0 ), $refused, true ) ? [ 'do_not_allow' ] : $caps;
		add_filter( 'map_meta_cap', $deny, 10, 4 );
		try {
			return Harness::run_job( $this->operations, Operations::new_job( Operations::TYPE_RESTORE, $this->ids['about'], 'page', $user ) );
		} finally {
			remove_filter( 'map_meta_cap', $deny, 10 );
		}
	}

	public function test_a_moved_subpage_the_user_cannot_edit_stays_where_it_is(): void {
		$this->move_out();
		$this->untrash_raw( $this->ids['about'] );

		$job = $this->restore_without( 'edit_post', [ $this->ids['team'] ] );

		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['team'] )->post_parent );
		$this->assertSame( $this->ids['about'], (int) get_post( $this->ids['history'] )->post_parent, 'One the user can edit goes back.' );
		$this->assertSame( 1, $job['counts']['left'] );
		$this->assertSame( 1, $job['counts']['moved'] );
		$this->assertSame( [], $this->marked_ids( Markers::moved_key( $this->ids['about'] ) ), 'No later restore moves it.' );
		$this->assertSame( $this->ids['team'], ( new Resolver( $this->ledger ) )->resolve( 'page', 'company/about/team' )->ID, 'Its URL from before the trash keeps working.' );
	}

	public function test_a_moved_subpage_in_the_trash_the_user_cannot_edit_stays_where_it_is(): void {
		$this->page( 'team', $this->ids['company'] );
		$this->move_out();
		$this->trash_raw( $this->ids['team'] );
		$this->untrash_raw( $this->ids['about'] );

		$job = $this->restore_without( 'edit_post', [ $this->ids['team'] ] );

		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['team'] )->post_parent );
		$this->assertSame( 'team-2', get_post_meta( $this->ids['team'], '_wp_desired_post_slug', true ) );
		$this->assertSame( 1, $job['counts']['left'] );
		$this->assertSame( [], $this->marked_ids( Markers::moved_key( $this->ids['about'] ) ) );
	}

	public function test_a_subpage_back_under_its_parent_the_user_cannot_edit_is_not_changed(): void {
		$this->page( 'team', $this->ids['company'] );
		$this->move_out();
		$this->trash_raw( $this->ids['team'] );
		$this->untrash_raw( $this->ids['about'] );
		wp_update_post(
			[
				'ID'          => $this->ids['team'],
				'post_parent' => $this->ids['about'],
			]
		);
		$desired = get_post_meta( $this->ids['team'], '_wp_desired_post_slug', true );
		$before  = get_post( $this->ids['team'] )->to_array();

		$job = $this->restore_without( 'edit_post', [ $this->ids['team'] ] );

		$this->assertSame( $before, get_post( $this->ids['team'] )->to_array() );
		$this->assertSame( $desired, get_post_meta( $this->ids['team'], '_wp_desired_post_slug', true ) );
		$this->assertSame( 1, $job['counts']['left'] );
		$this->assertSame( [], $this->marked_ids( Markers::moved_key( $this->ids['about'] ) ) );
	}

	public function test_a_trashed_subpage_the_user_cannot_delete_stays_in_the_trash(): void {
		$this->trash_out();
		$this->untrash_raw( $this->ids['about'] );

		$job = $this->restore_without( 'delete_post', [ $this->ids['team'] ] );

		$this->assertSame( 'trash', get_post_status( $this->ids['team'] ) );
		$this->assertSame( 'publish', get_post_status( $this->ids['history'] ), 'One the user can restore comes back.' );
		$this->assertSame( 'trash', get_post_status( $this->ids['leadership'] ), 'The subpage below it stays too.' );
		$this->assertSame( 2, $job['counts']['left'] );
		$this->assertSame( 1, $job['counts']['restored'] );
		$this->assertSame( [ $this->ids['team'], $this->ids['leadership'] ], $this->marked_ids( Markers::trashed_key( $this->ids['about'] ) ), 'Their rows stay, so they still get their previous status when they are restored.' );
	}

	public function test_moved_children_go_back_under_the_restored_parent(): void {
		$this->move_out();
		$this->untrash_raw( $this->ids['about'] );

		$job = $this->restore();

		$this->assertTrue( $job['finished'] );
		foreach ( [ 'team', 'history' ] as $slug ) {
			$this->assertSame( $this->ids['about'], (int) get_post( $this->ids[ $slug ] )->post_parent, $slug );
		}
		$this->assertSame( [], Markers::rows( Markers::moved_key( $this->ids['about'] ), 10 ), 'Each row is deleted once handled.' );
		$this->assertSame( 2, $job['counts']['moved'] );
		$this->assertNull( $this->ledger->find( 'page', 'company/team' ), 'An undo right away records no interim URL.' );
	}

	public function test_an_older_move_keeps_its_interim_url(): void {
		$this->move_out();
		$this->age_moved_markers( $this->ids['about'], 2 * HOUR_IN_SECONDS );
		$this->untrash_raw( $this->ids['about'] );

		$this->restore();

		$this->assertSame( $this->ids['team'], $this->ledger->find( 'page', 'company/team' ), 'Links made while the parent was in the trash keep working.' );
	}

	public function test_the_aliases_are_removed_once_the_parent_is_back(): void {
		$this->move_out();
		$this->assertSame( $this->ids['company'], $this->ledger->find( 'page', 'company/about' ), 'Precondition.' );
		$this->untrash_raw( $this->ids['about'] );

		$this->restore();

		$this->assertNull( $this->ledger->find( 'page', 'company/about' ) );
		$this->assertSame( '', get_post_meta( $this->ids['about'], Markers::ALIASES, true ) );
	}

	public function test_a_parent_that_came_back_at_another_path_takes_over_its_old_path(): void {
		global $wpdb;

		$this->move_out();
		$this->untrash_raw( $this->ids['about'] );
		// Core adds a number when another page has the slug.
		$wpdb->update( $wpdb->posts, [ 'post_name' => 'about-2' ], [ 'ID' => $this->ids['about'] ] );
		clean_post_cache( $this->ids['about'] );

		$this->restore();

		$this->assertSame( $this->ids['about'], $this->ledger->find( 'page', 'company/about' ) );
	}

	public function test_a_renamed_child_gets_its_original_slug_back(): void {
		$this->page( 'team', $this->ids['company'] );
		$this->move_out();
		$this->assertSame( 'team-2', get_post( $this->ids['team'] )->post_name, 'Precondition.' );
		$this->untrash_raw( $this->ids['about'] );

		$job = $this->restore();

		$this->assertSame( 'team', get_post( $this->ids['team'] )->post_name );
		$this->assertSame( 0, $job['counts']['renamed'] );
		$this->assertNull( $this->ledger->find( 'page', 'company/about/team' ), 'The entry equal to the current path is pruned.' );
	}

	public function test_a_child_an_editor_renamed_since_keeps_its_new_slug(): void {
		$this->page( 'team', $this->ids['company'] );
		$this->move_out();
		wp_update_post(
			[
				'ID'        => $this->ids['team'],
				'post_name' => 'crew',
			]
		);
		$this->untrash_raw( $this->ids['about'] );

		$this->restore();

		$this->assertSame( 'crew', get_post( $this->ids['team'] )->post_name );
		$this->assertSame( $this->ids['about'], (int) get_post( $this->ids['team'] )->post_parent );
	}

	public function test_a_child_moved_elsewhere_is_left_alone(): void {
		$this->move_out();
		wp_update_post(
			[
				'ID'          => $this->ids['team'],
				'post_parent' => $this->ids['history'],
			]
		);
		$this->untrash_raw( $this->ids['about'] );

		$job = $this->restore();

		$this->assertSame( $this->ids['history'], (int) get_post( $this->ids['team'] )->post_parent );
		$this->assertSame( '', get_post_meta( $this->ids['team'], Markers::moved_key( $this->ids['about'] ), true ), 'Its row is deleted either way.' );
		$this->assertSame( 1, $job['counts']['left'] );
		$this->assertSame( 1, $job['counts']['moved'], 'Only history moves back.' );
	}

	public function test_a_moved_child_trashed_since_goes_back_under_its_parent_in_the_trash(): void {
		$this->page( 'team', $this->ids['company'] );
		$this->move_out();
		$this->trash_raw( $this->ids['team'] );
		$this->assertSame( 'team-2', get_post_meta( $this->ids['team'], '_wp_desired_post_slug', true ), 'Precondition.' );
		$this->untrash_raw( $this->ids['about'] );

		$this->restore();

		$this->assertSame( 'trash', get_post_status( $this->ids['team'] ) );
		$this->assertSame( $this->ids['about'], (int) get_post( $this->ids['team'] )->post_parent );
		$this->assertSame( 'team', get_post_meta( $this->ids['team'], '_wp_desired_post_slug', true ), 'Restoring it later gives back its original slug.' );
	}

	public function test_subpages_trashed_with_the_parent_return_with_their_previous_status(): void {
		$plans = $this->page( 'plans', $this->ids['team'], 'draft' );
		$this->trash_out();
		$this->untrash_raw( $this->ids['about'] );

		$job = $this->restore();

		$this->assertSame( 'publish', get_post_status( $this->ids['team'] ) );
		$this->assertSame( 'publish', get_post_status( $this->ids['leadership'] ) );
		$this->assertSame( 'draft', get_post_status( $plans ) );
		$this->assertSame( [], Markers::rows( Markers::trashed_key( $this->ids['about'] ), 10 ) );
		$this->assertSame( 4, $job['counts']['restored'] );
	}

	public function test_covers_each_subpage_while_restoring_it(): void {
		$this->trash_out();
		$this->untrash_raw( $this->ids['about'] );
		$covered = [];
		add_action(
			'untrash_post',
			static function ( $post_id ) use ( &$covered ): void {
				$covered[] = Guard::covers( (int) $post_id );
			}
		);

		$this->restore();

		$this->assertSame( [ true, true, true ], $covered );
	}

	public function test_subpages_core_is_about_to_restore_are_left_to_core(): void {
		$this->trash_out();
		// The selection is read when the list screen loads.
		$this->start_core_bulk( 'untrash', [ $this->ids['about'], $this->ids['team'] ] );
		$this->untrash_raw( $this->ids['about'] );

		$this->restore();

		$this->assertSame( 'trash', get_post_status( $this->ids['team'] ), 'Core restores it next in its bulk loop.' );
		$this->assertSame( [ $this->ids['team'], $this->ids['leadership'] ], $this->marked_ids( Markers::trashed_key( $this->ids['about'] ) ), 'Their rows stay so core gives them their previous status.' );
		$this->assertSame( 'publish', get_post_status( $this->ids['history'] ) );
	}

	public function test_stops_while_the_parent_is_in_the_trash(): void {
		$this->move_out();

		$job = $this->restore();

		$this->assertTrue( $job['finished'] );
		$this->assertSame( 0, $job['counts']['moved'] );
		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['team'] )->post_parent );
	}

	public function test_a_budget_that_ends_on_the_last_moved_subpage_finishes_the_job(): void {
		$this->move_out();
		$this->untrash_raw( $this->ids['about'] );

		$job = $this->operations->step( Operations::new_job( Operations::TYPE_RESTORE, $this->ids['about'], 'page', 0 ), 2, 25 );

		$this->assertTrue( $job['finished'] );
		$this->assertSame( 2, $job['counts']['moved'] );
	}

	public function test_a_budget_that_ends_on_the_last_trashed_subpage_finishes_the_job(): void {
		$this->trash_out();
		$this->untrash_raw( $this->ids['about'] );

		$job = $this->operations->step( Operations::new_job( Operations::TYPE_RESTORE, $this->ids['about'], 'page', 0 ), 200, 3 );

		$this->assertTrue( $job['finished'] );
		$this->assertSame( 3, $job['counts']['restored'] );
	}

	public function test_a_budget_one_short_of_the_trashed_subpages_leaves_the_job_unfinished(): void {
		$this->trash_out();
		$this->untrash_raw( $this->ids['about'] );

		$job = $this->operations->step( Operations::new_job( Operations::TYPE_RESTORE, $this->ids['about'], 'page', 0 ), 200, 2 );

		$this->assertFalse( $job['finished'] );
		$this->assertSame( 2, $job['counts']['restored'] );
	}

	public function test_a_restore_in_a_phase_it_does_not_know_fails_loudly_rather_than_restoring_the_trashed(): void {
		$this->trash_out();
		$this->untrash_raw( $this->ids['about'] );
		$job          = Operations::new_job( Operations::TYPE_RESTORE, $this->ids['about'], 'page', 0 );
		$job['phase'] = 'moving';

		$this->expectException( \UnhandledMatchError::class );
		$this->operations->step( $job, 200, 25 );
	}

	public function test_a_job_of_a_type_it_does_not_know_fails_loudly_rather_than_finishing(): void {
		$job         = Operations::new_job( Operations::TYPE_REPARENT, $this->ids['about'], 'page', 0 );
		$job['type'] = 'trash_childrn';

		$this->expectException( \UnhandledMatchError::class );
		$this->operations->step( $job, 200, 25 );
	}

	public function test_each_policy_has_its_job_and_each_job_its_change(): void {
		$this->assertSame( Operations::TYPE_REPARENT, Operations::type_for_policy( Settings::POLICY_REPARENT ) );
		$this->assertSame( Operations::TYPE_TRASH, Operations::type_for_policy( Settings::POLICY_TRASH_CHILDREN ) );
		$this->assertNull( Operations::type_for_policy( Settings::POLICY_KEEP ), 'Leaving subpages where they are needs no job.' );
		$this->assertSame( Change_Log::ACTION_TRASH, Operations::action_for( Operations::TYPE_REPARENT ) );
		$this->assertSame( Change_Log::ACTION_TRASH, Operations::action_for( Operations::TYPE_TRASH ) );
		$this->assertSame( Change_Log::ACTION_RESTORE, Operations::action_for( Operations::TYPE_RESTORE ) );
		$this->assertNull( Operations::action_for( Operations::TYPE_CLEANUP ), 'A cleanup after a page deleted for good records no change.' );
		$this->assertSame( [ 'reparent', 'trash_children', 'restore', 'cleanup', 'moved', 'trashed' ], [ Operations::TYPE_REPARENT, Operations::TYPE_TRASH, Operations::TYPE_RESTORE, Operations::TYPE_CLEANUP, Operations::PHASE_MOVED, Operations::PHASE_TRASHED ], 'The stored types and phases.' );
	}

	public function test_cleanup_deletes_the_moved_rows_of_a_deleted_root(): void {
		$this->move_out();
		Markers::add( $this->ids['leadership'], Markers::trashed_key( $this->ids['about'] ), '1' );

		$job = Operations::new_job( Operations::TYPE_CLEANUP, $this->ids['about'], 'page', 0 );
		$job = $this->operations->step( $job, 1, 0 );
		$this->assertFalse( $job['finished'] );

		$job = Harness::run_job( $this->operations, $job );

		$this->assertTrue( $job['finished'] );
		$this->assertSame( [], Markers::rows( Markers::moved_key( $this->ids['about'] ), 10 ) );
		$this->assertSame( [ $this->ids['leadership'] ], $this->marked_ids( Markers::trashed_key( $this->ids['about'] ) ), 'A subpage still in the trash keeps its previous status.' );
	}

	public function test_an_untrash_another_plugin_answers_true_for_is_not_counted(): void {
		$this->trash_out();
		$this->untrash_raw( $this->ids['about'] );
		$blocked = $this->ids['team'];
		add_filter( 'pre_untrash_post', static fn( $check, $post ) => $post->ID === $blocked ? true : $check, 10, 2 );

		$job = $this->restore();

		$this->assertSame( 'trash', get_post_status( $blocked ) );
		$this->assertSame( 'publish', get_post_status( $this->ids['history'] ) );
		$this->assertSame( 'trash', get_post_status( $this->ids['leadership'] ), 'The subpage below it stays too.' );
		$this->assertSame( 1, $job['counts']['restored'] );
		$this->assertSame( 2, $job['counts']['left'] );
		$this->assertSame( [ $blocked, $this->ids['leadership'] ], $this->marked_ids( Markers::trashed_key( $this->ids['about'] ) ), 'Their rows stay for when they do leave the trash.' );
	}

	public function test_reports_the_subpages_it_moves_back(): void {
		$this->move_out();
		$this->untrash_raw( $this->ids['about'] );
		$seen = [];
		add_action(
			'kiln_hierarchy_guard_children_reparented',
			static function ( array $ids, int $from, int $to ) use ( &$seen ): void {
				$seen[] = [ $ids, $from, $to ];
			},
			10,
			3
		);

		$this->restore();

		$this->assertSame( [ [ [ $this->ids['team'], $this->ids['history'] ], $this->ids['company'], $this->ids['about'] ] ], $seen );
	}

	public function test_a_retry_after_a_step_that_died_counts_the_subpages_it_already_moved_back(): void {
		$this->move_out();
		$this->age_moved_markers( $this->ids['about'], 2 * HOUR_IN_SECONDS );
		$this->untrash_raw( $this->ids['about'] );
		$history = $this->ids['history'];
		$die     = static function ( $post_id ) use ( $history ): void {
			if ( $history === (int) $post_id ) {
				throw new \RuntimeException( 'The request died.' );
			}
		};
		add_action( 'clean_post_cache', $die );
		try {
			$this->restore();
			$this->fail( 'The step dies after moving both back.' );
		} catch ( \RuntimeException $e ) {
			remove_action( 'clean_post_cache', $die );
		}
		$this->assertSame( $this->ids['about'], (int) get_post( $history )->post_parent, 'Precondition: both are back, their rows not yet deleted.' );
		$seen = [];
		add_action(
			'kiln_hierarchy_guard_children_reparented',
			static function ( array $ids, int $from, int $to ) use ( &$seen ): void {
				$seen[] = [ $ids, $from, $to ];
			},
			10,
			3
		);

		$job = $this->restore();

		$this->assertSame( 2, $job['counts']['moved'], 'Both count as moved back.' );
		$this->assertSame( 0, $job['counts']['left'] );
		$this->assertSame( [ [ [ $this->ids['team'], $history ], $this->ids['company'], $this->ids['about'] ] ], $seen, 'Listeners hear of both.' );
		$this->assertSame( [], Markers::rows( Markers::moved_key( $this->ids['about'] ), 10 ) );
		$this->assertNull( $this->ledger->find( 'page', 'company/about/team' ), 'No URL is recorded for a page that is back at it.' );
		$this->assertSame( $history, $this->ledger->find( 'page', 'company/history' ), 'The interim URL the step that died never recorded keeps working.' );
	}

	public function test_a_subpage_an_editor_put_back_under_its_parent_with_another_slug_is_left_as_it_is(): void {
		$this->move_out();
		wp_update_post(
			[
				'ID'          => $this->ids['team'],
				'post_parent' => $this->ids['about'],
				'post_name'   => 'crew',
			]
		);
		$this->untrash_raw( $this->ids['about'] );

		$job = $this->restore();

		$this->assertSame( 1, $job['counts']['left'], 'Not a page a step that died moved back.' );
		$this->assertSame( 1, $job['counts']['moved'], 'Only history moves back.' );
		$this->assertSame( 'crew', get_post( $this->ids['team'] )->post_name );
	}

	public function test_a_listener_that_fails_leaves_the_rows_for_the_retry_to_tell_again(): void {
		$this->move_out();
		$this->untrash_raw( $this->ids['about'] );
		$fail = static function (): void {
			throw new \RuntimeException( 'Another plugin failed.' );
		};
		add_action( 'kiln_hierarchy_guard_children_reparented', $fail );
		try {
			$this->restore();
			$this->fail( 'The listener throws.' );
		} catch ( \RuntimeException $e ) {
			remove_action( 'kiln_hierarchy_guard_children_reparented', $fail );
		}

		$this->assertCount( 2, Markers::rows( Markers::moved_key( $this->ids['about'] ), 10 ), 'The rows go only after the listeners heard.' );
		$this->assertSame( 2, $this->restore()['counts']['moved'] );
	}

	public function test_a_move_back_whose_update_fails_is_left_and_keeps_its_row(): void {
		global $wpdb;
		$this->page( 'team', $this->ids['company'] );
		$this->move_out();
		$this->trash_raw( $this->ids['team'] );
		$this->untrash_raw( $this->ids['about'] );
		$failing = [ $this->ids['team'], $this->ids['history'] ];
		$break   = static function ( string $query ) use ( $wpdb, $failing ): string {
			foreach ( $failing as $id ) {
				if ( str_starts_with( $query, "UPDATE `{$wpdb->posts}`" ) && str_ends_with( $query, "`ID` = {$id}" ) ) {
					return "UPDATE `{$wpdb->posts}` SET no_such_column = 1 WHERE `ID` = {$id}";
				}
			}
			return $query;
		};
		// The failed update is reported with wp_trigger_error().
		add_filter( 'wp_trigger_error_trigger_error', '__return_false' );
		add_filter( 'query', $break );
		$suppressed = $wpdb->suppress_errors();

		$job = $this->restore();

		$wpdb->suppress_errors( $suppressed );
		remove_filter( 'query', $break );
		$this->assertSame( 0, $job['counts']['moved'] );
		$this->assertSame( 2, $job['counts']['left'], 'A page in the Trash and a live one, neither moved back.' );
		$this->assertSame( [ $this->ids['team'], $this->ids['history'] ], $this->marked_ids( Markers::moved_key( $this->ids['about'] ) ), 'Their rows stay for a later restore.' );
		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['history'] )->post_parent );
		$target = ( new Resolver( $this->ledger ) )->resolve( 'page', 'company/about/history' );
		$this->assertSame( $this->ids['history'], $target ? $target->ID : null, 'The live one left where it is keeps its URL from before the trash.' );
	}

	public function test_subpages_that_did_not_come_back_to_their_url_keep_it(): void {
		$this->move_out();
		wp_update_post(
			[
				'ID'          => $this->ids['team'],
				'post_parent' => $this->ids['history'],
			]
		);
		wp_update_post(
			[
				'ID'        => $this->ids['history'],
				'post_name' => 'past',
			]
		);
		$this->untrash_raw( $this->ids['about'] );

		$this->restore();

		$resolver = new Resolver( $this->ledger );
		$this->assertSame( $this->ids['team'], $resolver->resolve( 'page', 'company/about/team' )->ID, 'Moved elsewhere while the parent was in the trash.' );
		$this->assertSame( $this->ids['history'], $resolver->resolve( 'page', 'company/about/history' )->ID, 'Renamed while the parent was in the trash.' );
	}

	public function test_the_original_url_is_kept_while_the_parent_s_parent_is_still_in_the_trash(): void {
		$this->move_out();
		$this->trash_raw( $this->ids['company'] );
		wp_update_post(
			[
				'ID'          => $this->ids['team'],
				'post_parent' => $this->ids['history'],
			]
		);
		$this->untrash_raw( $this->ids['about'] );

		$this->restore();

		$this->assertSame( $this->ids['team'], $this->ledger->find( 'page', 'company/about/team' ), 'Recorded as the URL visitors had, not under company__trashed.' );
	}

	public function test_a_subpage_moved_after_the_restore_read_it_is_not_overwritten(): void {
		global $wpdb;
		$this->move_out();
		$this->untrash_raw( $this->ids['about'] );
		$elsewhere = $this->page( 'elsewhere' );
		$history   = $this->ids['history'];
		// The slug is chosen after the page was read and before it is moved.
		$change = static function ( $slug, $post_id ) use ( $wpdb, $history, $elsewhere ) {
			if ( $history === (int) $post_id ) {
				$wpdb->update( $wpdb->posts, [ 'post_parent' => $elsewhere ], [ 'ID' => $history ] );
			}
			return $slug;
		};
		add_filter( 'wp_unique_post_slug', $change, 10, 2 );

		$job = $this->restore();

		remove_filter( 'wp_unique_post_slug', $change, 10 );
		clean_post_cache( $history );
		$this->assertSame( $elsewhere, (int) get_post( $history )->post_parent );
		$this->assertSame( 1, $job['counts']['left'] );
		$this->assertSame( 1, $job['counts']['moved'] );
		$this->assertSame( [], $this->marked_ids( Markers::moved_key( $this->ids['about'] ) ) );
	}

	public function test_a_page_below_one_left_in_the_trash_is_restored_together_with_it(): void {
		$this->trash_out();
		$this->untrash_raw( $this->ids['about'] );

		$job = $this->restore_without( 'delete_post', [ $this->ids['team'] ] );

		$this->assertSame( 'trash', get_post_status( $this->ids['leadership'] ) );
		$this->assertSame( 2, $job['counts']['left'] );

		$this->untrash_raw( $this->ids['team'] );
		$job = Harness::run_job( $this->operations, Operations::new_job( Operations::TYPE_RESTORE, $this->ids['team'], 'page', 0 ) );

		$this->assertSame( 1, $job['counts']['restored'] );
		$this->assertSame( 'publish', get_post_status( $this->ids['leadership'] ) );
		$this->assertStringEndsWith( '/company/about/team/leadership/', get_permalink( $this->ids['leadership'] ) );
	}

	public function test_a_subpage_the_user_cannot_edit_gets_a_permanent_redirect_and_no_later_undo_moves_it(): void {
		$this->move_out();
		( new Resolver( $this->ledger ) )->resolve( 'page', 'company/about/team', $temporary );
		$this->assertTrue( $temporary, 'Precondition: a restore could still move it back.' );
		$this->untrash_raw( $this->ids['about'] );

		$this->restore_without( 'edit_post', [ $this->ids['team'] ] );

		$target = ( new Resolver( $this->ledger ) )->resolve( 'page', 'company/about/team', $temporary );
		$this->assertSame( $this->ids['team'], $target->ID );
		$this->assertFalse( $temporary );

		$this->trash_raw( $this->ids['about'] );
		$this->move_out();
		$this->untrash_raw( $this->ids['about'] );
		$this->restore();

		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['team'] )->post_parent );
		$this->assertSame( $this->ids['about'], (int) get_post( $this->ids['history'] )->post_parent );
	}
}
