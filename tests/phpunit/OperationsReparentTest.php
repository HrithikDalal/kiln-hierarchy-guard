<?php
/**
 * Tests for moving subpages up.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Root_List;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Trash\Markers;
use KilnHierarchyGuard\Trash\Mover;
use KilnHierarchyGuard\Trash\Operations;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Trash\Operations
 */
final class OperationsReparentTest extends WP_UnitTestCase {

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
	 * Returns a job that moves the subpages of About to Company.
	 *
	 * @param int $user_id ID of the user who started the job.
	 * @return array<string,mixed>
	 */
	private function job( int $user_id = 0 ): array {
		return Operations::new_job(
			Operations::TYPE_REPARENT,
			$this->ids['about'],
			'page',
			$user_id,
			[
				'to'    => $this->ids['company'],
				'paths' => [ 'company/about' ],
			]
		);
	}

	public function test_moves_every_live_child_to_the_new_parent_and_marks_it(): void {
		$job = Harness::run_job( $this->operations, $this->job() );

		$this->assertTrue( $job['finished'] );
		foreach ( [ 'team', 'history' ] as $slug ) {
			$this->assertSame( $this->ids['company'], (int) get_post( $this->ids[ $slug ] )->post_parent, $slug );
			$moved = Markers::decode_moved( get_post_meta( $this->ids[ $slug ], Markers::moved_key( $this->ids['about'] ), true ) );
			$this->assertSame( $this->ids['company'], $moved['to'] );
			$this->assertSame( $slug, $moved['original'] );
			$this->assertSame( $slug, $moved['assigned'] );
		}
		$this->assertSame( $this->ids['team'], (int) get_post( $this->ids['leadership'] )->post_parent, 'Grandchildren travel with their parent.' );
		$this->assertSame( 2, $job['counts']['moved'] );
	}

	public function test_records_one_alias_on_the_new_parent_and_remembers_it_on_the_root(): void {
		Harness::run_job( $this->operations, $this->job() );

		$this->assertSame( [ 'company/about' ], $this->ledger->paths_for( $this->ids['company'] ) );
		$this->assertSame( [ 'company/about' ], $this->ledger->paths_for( $this->ids['about'] ), 'The page in the trash holds its own path.' );
		$this->assertSame(
			[
				[
					'to'   => $this->ids['company'],
					'path' => 'company/about',
				],
			],
			get_post_meta( $this->ids['about'], Markers::ALIASES, true )
		);
	}

	public function test_under_plain_permalinks_a_move_records_no_alias(): void {
		$this->set_permalink_structure( '' );

		$job = Harness::run_job( $this->operations, $this->job() );

		$this->assertSame(
			[
				'moved'   => 2,
				'company' => [],
				'about'   => [],
				'aliases' => '',
			],
			[
				'moved'   => $job['counts']['moved'],
				'company' => $this->ledger->paths_for( $this->ids['company'] ),
				'about'   => $this->ledger->paths_for( $this->ids['about'] ),
				'aliases' => get_post_meta( $this->ids['about'], Markers::ALIASES, true ),
			],
			'The subpages move, but no URL changes are recorded without pretty permalinks.'
		);
	}

	public function test_no_alias_is_recorded_when_nothing_moved(): void {
		add_filter( 'map_meta_cap', static fn(): array => [ 'do_not_allow' ] );

		$job = Harness::run_job( $this->operations, $this->job( self::factory()->user->create( [ 'role' => 'editor' ] ) ) );

		$this->assertSame( 0, $job['counts']['moved'] );
		$this->assertSame( [], $this->ledger->paths_for( $this->ids['company'] ) );
	}

	public function test_a_renamed_child_keeps_its_old_url_on_record(): void {
		$this->page( 'team', $this->ids['company'] );

		$job = Harness::run_job( $this->operations, $this->job() );

		$this->assertSame( 'team-2', get_post( $this->ids['team'] )->post_name );
		$this->assertSame( 'team-2', Markers::decode_moved( get_post_meta( $this->ids['team'], Markers::moved_key( $this->ids['about'] ), true ) )['assigned'] );
		$this->assertSame( 1, $job['counts']['renamed'] );
		$this->assertSame( $this->ids['team'], $this->ledger->find( 'page', 'company/about/team' ) );
	}

	public function test_children_the_user_cannot_edit_stay_put(): void {
		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		$locked = $this->ids['history'];
		add_filter(
			'map_meta_cap',
			static function ( array $caps, string $cap, int $user_id, array $args ) use ( $locked ): array {
				return 'edit_post' === $cap && isset( $args[0] ) && (int) $args[0] === $locked ? [ 'do_not_allow' ] : $caps;
			},
			10,
			4
		);

		$job = Harness::run_job( $this->operations, $this->job( $editor ) );

		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['team'] )->post_parent );
		$this->assertSame( $this->ids['about'], (int) get_post( $locked )->post_parent );
		$this->assertSame( 1, $job['counts']['kept'] );
		$this->assertSame( 1, $job['counts']['denied'] );
		$this->assertSame( [ $locked ], $job['kept_ids'] );
		$this->assertSame( '', get_post_meta( $locked, Markers::moved_key( $this->ids['about'] ), true ) );
	}

	public function test_system_contexts_skip_capability_checks(): void {
		add_filter( 'map_meta_cap', static fn(): array => [ 'do_not_allow' ] );

		$this->assertSame( 2, Harness::run_job( $this->operations, $this->job( 0 ) )['counts']['moved'] );
	}

	public function test_a_budget_of_one_moves_one_child_per_step(): void {
		$job = $this->operations->step( $this->job(), 1, 0 );
		$this->assertFalse( $job['finished'] );
		$this->assertSame( 1, $job['counts']['moved'] );
		$this->assertSame( 1, $job['work']['moves'] );

		$job = $this->operations->step( $job, 1, 0 );
		$job = $this->operations->step( $job, 1, 0 );
		$this->assertTrue( $job['finished'] );
		$this->assertSame( 2, $job['counts']['moved'] );
	}

	public function test_a_budget_that_ends_on_the_last_child_finishes_the_job(): void {
		$job = $this->operations->step( $this->job(), 2, 0 );

		$this->assertTrue( $job['finished'] );
		$this->assertSame( 2, $job['counts']['moved'] );
	}

	public function test_a_budget_of_zero_does_nothing_yet(): void {
		$job = $this->operations->step( $this->job(), 0, 25 );

		$this->assertFalse( $job['finished'] );
		$this->assertSame( 0, $job['counts']['moved'] );
	}

	public function test_stops_once_the_parent_leaves_the_trash(): void {
		$this->untrash_raw( $this->ids['about'] );

		$job = Harness::run_job( $this->operations, $this->job() );

		$this->assertTrue( $job['finished'] );
		$this->assertSame( 0, $job['counts']['moved'] );
		$this->assertSame( $this->ids['about'], (int) get_post( $this->ids['team'] )->post_parent );
	}

	public function test_a_target_that_went_to_the_trash_is_passed_for_the_next_live_ancestor(): void {
		$this->trash_raw( $this->ids['company'] );

		$job = Harness::run_job( $this->operations, $this->job() );

		$this->assertSame( 0, $job['to'] );
		$this->assertSame( 0, (int) get_post( $this->ids['team'] )->post_parent );
		$this->assertSame( 0, $this->ledger->find( 'page', 'company/about' ), 'The alias follows the new target.' );
	}

	public function test_a_target_deleted_for_good_is_passed_for_the_next_live_ancestor(): void {
		global $wpdb;
		$wpdb->delete( $wpdb->posts, [ 'ID' => $this->ids['company'] ] );
		clean_post_cache( $this->ids['company'] );

		$job = Harness::run_job( $this->operations, $this->job() );

		$this->assertSame( 0, $job['to'] );
		$this->assertSame( 0, (int) get_post( $this->ids['team'] )->post_parent, 'Moved to the top level, not under a page that is gone.' );
	}

	public function test_children_core_is_about_to_trash_are_left_to_core(): void {
		$this->start_core_bulk_trash_of_trashed( [ $this->ids['about'], $this->ids['team'] ] );

		$job = Harness::run_job( $this->operations, $this->job() );

		$this->assertSame( $this->ids['about'], (int) get_post( $this->ids['team'] )->post_parent, 'Core trashes it next in its bulk loop.' );
		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['history'] )->post_parent );
		$this->assertSame( 1, $job['counts']['moved'] );
		$this->assertSame( 0, $job['counts']['kept'] );
	}

	public function test_a_selected_subpage_someone_else_is_editing_moves_up_with_the_others(): void {
		update_post_meta( $this->ids['team'], '_edit_lock', time() . ':' . self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->start_core_bulk_trash_of_trashed( [ $this->ids['about'], $this->ids['team'] ] );

		$job = Harness::run_job( $this->operations, $this->job() );

		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['team'] )->post_parent, 'Core passes over a page someone is editing, so it is not left under the trashed page.' );
		$this->assertSame( 2, $job['counts']['moved'] );
	}

	public function test_a_selected_subpage_after_an_id_core_stops_at_moves_up_with_the_others(): void {
		$this->start_core_bulk_trash_of_trashed( [ $this->ids['about'], -$this->ids['team'], $this->ids['team'] ] );

		$job = Harness::run_job( $this->operations, $this->job() );

		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['team'] )->post_parent, 'Core stops at the negative ID and never reaches it.' );
		$this->assertSame( 2, $job['counts']['moved'] );
	}

	public function test_a_step_that_dies_after_a_move_keeps_its_mark_its_signal_and_its_count(): void {
		$history = $this->ids['history'];
		$thrown  = false;
		$die     = static function ( $post_id ) use ( $history, &$thrown ): void {
			if ( $history === (int) $post_id && ! $thrown ) {
				$thrown = true;
				throw new \RuntimeException( 'The request died.' );
			}
		};
		$seen    = [];
		add_action(
			'kiln_hierarchy_guard_children_reparented',
			static function ( array $ids, int $from, int $to ) use ( &$seen ): void {
				$seen[] = [ $ids, $from, $to ];
			},
			10,
			3
		);
		add_action( 'clean_post_cache', $die );
		try {
			Harness::run_job( $this->operations, $this->job() );
			$this->fail( 'The step dies right after moving history.' );
		} catch ( \RuntimeException $e ) {
			remove_action( 'clean_post_cache', $die );
		}

		$this->assertSame( $this->ids['company'], (int) get_post( $history )->post_parent, 'Precondition: moved before the step died.' );
		$this->assertSame( [ [ [ $this->ids['team'], $history ], $this->ids['about'], $this->ids['company'] ] ], $seen, 'Listeners hear of both, the step’s last move too.' );
		$this->assertSame( [ $this->ids['team'], $history ], $this->marked_ids( Markers::moved_key( $this->ids['about'] ) ), 'Marked before the move, so a restore brings it back.' );

		$job = Harness::run_job( $this->operations, $this->job() );

		$this->assertSame( 2, $job['counts']['moved'], 'The retry counts the moves the step that died made.' );
	}

	public function test_a_move_the_database_refuses_leaves_no_mark_and_counts_the_child_as_kept(): void {
		global $wpdb;
		$history = $this->ids['history'];
		$break   = static function ( string $query ) use ( $wpdb, $history ): string {
			return str_starts_with( $query, "UPDATE `{$wpdb->posts}`" ) && str_ends_with( $query, "`ID` = {$history}" ) ? "UPDATE `{$wpdb->posts}` SET no_such_column = 1 WHERE `ID` = {$history}" : $query;
		};
		// The failed update is reported with wp_trigger_error().
		add_filter( 'wp_trigger_error_trigger_error', '__return_false' );
		add_filter( 'query', $break );
		$suppressed = $wpdb->suppress_errors();
		$told       = [];
		add_action(
			'kiln_hierarchy_guard_children_reparented',
			static function ( array $ids ) use ( &$told ): void {
				$told = array_merge( $told, $ids );
			}
		);

		$job = Harness::run_job( $this->operations, $this->job() );

		$wpdb->suppress_errors( $suppressed );
		remove_filter( 'query', $break );
		$this->assertSame( $this->ids['about'], (int) get_post( $history )->post_parent );
		$this->assertSame( [ $this->ids['team'] ], $told, 'Listeners hear only of the page that moved.' );
		$this->assertSame( [ $this->ids['team'] ], $this->marked_ids( Markers::moved_key( $this->ids['about'] ) ), 'Its mark, written first, is taken off again.' );
		$this->assertSame( 1, $job['counts']['moved'] );
		$this->assertSame( 1, $job['counts']['kept'] );
	}

	public function test_a_step_that_dies_between_the_mark_and_the_move_marks_the_page_once(): void {
		global $wpdb;
		$team = $this->ids['team'];
		$once = true;
		$die  = static function ( string $query ) use ( $wpdb, $team, &$once ): string {
			if ( $once && str_starts_with( $query, "UPDATE `{$wpdb->posts}`" ) && str_ends_with( $query, "`ID` = {$team}" ) ) {
				$once = false;
				throw new \RuntimeException( 'The request died before the update.' );
			}
			return $query;
		};
		$told = [];
		add_action(
			'kiln_hierarchy_guard_children_reparented',
			static function ( array $ids ) use ( &$told ): void {
				$told[] = $ids;
			}
		);
		add_filter( 'query', $die );
		try {
			Harness::run_job( $this->operations, $this->job() );
			$this->fail( 'The step dies.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( $this->ids['about'], (int) get_post( $team )->post_parent, 'Precondition: marked, not moved.' );
		}
		$this->assertSame( [], $told, 'Nothing moved, so nothing is told.' );

		$done = Harness::run_job( $this->operations, $this->job() );

		$this->assertSame( 2, $done['counts']['moved'], 'Two subpages, each counted once.' );
		$this->assertCount( 1, get_post_meta( $team, Markers::moved_key( $this->ids['about'] ), false ), 'One row, however often its move was tried.' );
		$this->untrash_raw( $this->ids['about'] );
		$this->assertSame( 2, Harness::run_job( $this->operations, Operations::new_job( Operations::TYPE_RESTORE, $this->ids['about'], 'page', 0 ) )['counts']['moved'], 'The restore counts each once too.' );
	}

	public function test_moves_are_told_while_object_cache_invalidation_is_suspended(): void {
		$told = [];
		add_action(
			'kiln_hierarchy_guard_children_reparented',
			static function ( array $ids ) use ( &$told ): void {
				$told = array_merge( $told, $ids );
			}
		);
		// Add the posts to the cache before the move.
		get_post( $this->ids['team'] );
		get_post( $this->ids['history'] );
		$was = wp_suspend_cache_invalidation( true );

		try {
			Harness::run_job( $this->operations, $this->job() );
		} finally {
			wp_suspend_cache_invalidation( $was );
		}

		$this->assertSame( [ $this->ids['team'], $this->ids['history'] ], $told, 'The update says they moved, whatever the cache holds.' );
	}

	public function test_reports_the_moved_children(): void {
		$seen = [];
		add_action(
			'kiln_hierarchy_guard_children_reparented',
			static function ( array $ids, int $from, int $to ) use ( &$seen ): void {
				$seen[] = [ $ids, $from, $to ];
			},
			10,
			3
		);

		Harness::run_job( $this->operations, $this->job() );

		$this->assertSame( [ [ [ $this->ids['team'], $this->ids['history'] ], $this->ids['about'], $this->ids['company'] ] ], $seen );
	}

	public function test_the_budgets_are_filterable_with_a_floor_of_one(): void {
		$this->assertSame( 200, Operations::threshold() );
		$this->assertSame( 25, Operations::core_threshold() );
		add_filter( 'kiln_hierarchy_guard_batch_threshold', static fn(): int => 0 );
		add_filter( 'kiln_hierarchy_guard_core_call_threshold', static fn(): int => -5 );
		$this->assertSame( 1, Operations::threshold() );
		$this->assertSame( 1, Operations::core_threshold() );
	}

	public function test_a_subpage_whose_marker_cannot_be_saved_is_not_moved(): void {
		$team   = $this->ids['team'];
		$key    = Markers::moved_key( $this->ids['about'] );
		$marker = static fn( string $query ): bool => str_starts_with( $query, 'INSERT INTO' ) && str_contains( $query, $key ) && str_contains( $query, "({$team}, " );

		$job = Harness::while_failing( $marker, fn(): array => Harness::run_job( $this->operations, $this->job() ) );

		$this->assertSame( $this->ids['about'], (int) get_post( $team )->post_parent );
		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['history'] )->post_parent );
		$this->assertSame( 1, $job['counts']['kept'] );
		$this->assertSame( [ $team ], $job['kept_ids'] );
		$this->assertSame( 1, $job['counts']['moved'] );
	}

	/**
	 * Column that another process changes during the step.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function columns(): array {
		return [
			'parent' => [ 'post_parent' ],
			'slug'   => [ 'post_name' ],
		];
	}

	/**
	 * @dataProvider columns
	 *
	 * @param string $column Changed column.
	 */
	public function test_a_subpage_changed_after_the_step_read_it_is_not_overwritten( string $column ): void {
		global $wpdb;
		$team     = $this->ids['team'];
		$expected = [
			'post_parent' => $this->ids['about'],
			'post_name'   => 'team',
		];
		$change   = [ $column => 'post_name' === $column ? 'people' : $this->page( 'elsewhere' ) ];
		// The slug is chosen after the page was read and before it is moved.
		add_filter(
			'wp_unique_post_slug',
			static function ( $slug, $post_id ) use ( $wpdb, $team, $change ) {
				if ( $team === (int) $post_id ) {
					$wpdb->update( $wpdb->posts, $change, [ 'ID' => $team ] );
				}
				return $slug;
			},
			10,
			2
		);

		$job = Harness::run_job( $this->operations, $this->job() );

		clean_post_cache( $team );
		$expected = array_merge( $expected, $change );
		$this->assertSame( $expected['post_parent'], (int) get_post( $team )->post_parent );
		$this->assertSame( $expected['post_name'], get_post( $team )->post_name );
		$this->assertSame( 1, $job['counts']['kept'] );
		$this->assertSame( 1, $job['counts']['moved'] );
		$this->assertSame( [ $this->ids['history'] ], $this->marked_ids( Markers::moved_key( $this->ids['about'] ) ), 'A restore does not move it.' );
	}

	public function test_a_step_moves_a_subpage_with_a_stale_cached_copy(): void {
		global $wpdb;
		get_post( $this->ids['team'] );
		$wpdb->update( $wpdb->posts, [ 'post_name' => 'people' ], [ 'ID' => $this->ids['team'] ] );

		$job = Harness::run_job( $this->operations, $this->job() );

		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['team'] )->post_parent );
		$this->assertSame( 'people', get_post( $this->ids['team'] )->post_name );
		$this->assertSame( 2, $job['counts']['moved'] );
	}
}
