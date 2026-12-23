<?php
/**
 * Tests for trashing subpages.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Trash\Guard;
use KilnHierarchyGuard\Trash\Markers;
use KilnHierarchyGuard\Trash\Mover;
use KilnHierarchyGuard\Trash\Operations;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Trash\Operations
 */
final class OperationsTrashTest extends WP_UnitTestCase {

	use Trash_Fixtures;

	/**
	 * Page IDs, keyed by slug.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	private Operations $operations;

	public function set_up(): void {
		parent::set_up();
		$this->operations   = new Operations( new Ledger(), new Mover() );
		$this->ids          = $this->make_tree();
		$this->ids['plans'] = $this->page( 'plans', $this->ids['team'], 'draft' );
		$this->trash_raw( $this->ids['about'] );
	}

	public function tear_down(): void {
		$this->end_core_bulk();
		parent::tear_down();
	}

	/**
	 * Returns a job that trashes the subpages of About.
	 *
	 * @param int $user_id ID of the user who started the job.
	 * @return array<string,mixed>
	 */
	private function job( int $user_id = 0 ): array {
		return Operations::new_job( Operations::TYPE_TRASH, $this->ids['about'], 'page', $user_id );
	}

	public function test_trashes_every_live_descendant_and_marks_it(): void {
		$job = Harness::run_job( $this->operations, $this->job() );

		$this->assertTrue( $job['finished'] );
		foreach ( [ 'team', 'history', 'leadership', 'plans' ] as $slug ) {
			$this->assertSame( 'trash', get_post_status( $this->ids[ $slug ] ), $slug );
		}
		$this->assertEqualSets( [ $this->ids['team'], $this->ids['history'], $this->ids['leadership'], $this->ids['plans'] ], $this->marked_ids( Markers::trashed_key( $this->ids['about'] ) ) );
		$this->assertSame( 4, $job['counts']['trashed'] );
		$this->assertSame( [], $job['stack'] );
	}

	public function test_a_retry_after_a_trash_that_failed_marks_the_subpage_once(): void {
		$history = $this->ids['history'];
		$failed  = false;
		$fail    = static function ( $post_id ) use ( $history, &$failed ): void {
			if ( $history === (int) $post_id && ! $failed ) {
				$failed = true;
				throw new \RuntimeException( 'Another plugin failed.' );
			}
		};
		add_action( 'wp_trash_post', $fail, 1 );
		try {
			Harness::run_job( $this->operations, $this->job() );
			$this->fail( 'The trash of history throws.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'publish', get_post_status( $history ), 'Precondition: marked, not trashed.' );
		}

		$job = Harness::run_job( $this->operations, $this->job() );

		$this->assertSame( 'trash', get_post_status( $history ) );
		$this->assertSame( 4, $job['counts']['trashed'], 'The retry counts the subpage the failed step trashed too.' );
		$this->assertSame( 'trash', get_post_status( $this->ids['leadership'] ), 'Under team, which the failed step trashed before it reached history, the retry still walks.' );
		$this->assertSame( [ $history ], array_values( array_filter( $this->marked_ids( Markers::trashed_key( $this->ids['about'] ) ), static fn( int $id ): bool => $history === $id ) ), 'One row, however often its trash was tried.' );
	}

	public function test_a_new_job_has_every_optional_field_typed_and_unset_by_default(): void {
		$job = Operations::new_job( Operations::TYPE_TRASH, 12, 'page', 3 );
		$this->assertSame(
			[
				'to'          => 0,
				'policy'      => '',
				'fallback'    => false,
				'paths'       => [],
				'urls'        => [
					'count'  => 0,
					'capped' => false,
				],
				'total'       => 0,
				'marks_after' => 0,
			],
			array_intersect_key( $job, array_flip( [ 'to', 'policy', 'fallback', 'paths', 'urls', 'total', 'marks_after' ] ) )
		);

		$job = Operations::new_job(
			Operations::TYPE_TRASH,
			12,
			'page',
			3,
			[
				'to'          => '7',
				'paths'       => [ 5 ],
				'urls'        => [ 'count' => '3' ],
				'marks_after' => '2',
			]
		);
		$this->assertSame( 7, $job['to'] );
		$this->assertSame( [ '5' ], $job['paths'] );
		$this->assertSame(
			[
				'count'  => 3,
				'capped' => false,
			],
			$job['urls'],
			'A count given without the flag is not capped.'
		);
		$this->assertSame( 2, $job['marks_after'] );
	}

	public function test_marks_a_restore_left_from_an_earlier_trash_are_not_counted(): void {
		foreach ( [ 'stale', 'older' ] as $slug ) {
			$stale = $this->page( $slug );
			$this->trash_raw( $stale );
			Markers::add( $stale, Markers::trashed_key( $this->ids['about'] ), '1' );
		}

		$job = Harness::run_job( $this->operations, Operations::with_baseline( Operations::new_job( Operations::TYPE_TRASH, $this->ids['about'], 'page', 0 ) ) );

		$this->assertSame( 4, $job['counts']['trashed'], 'Its four subpages, not the pages an earlier restore left in the Trash.' );
	}

	public function test_a_retry_walks_under_every_page_the_step_that_died_trashed_however_deep(): void {
		$t1    = $this->page( 't1', $this->ids['about'] );
		$t2    = $this->page( 't2', $t1 );
		$t3    = $this->page( 't3', $t2 );
		$job   = $this->job();
		$once  = true;
		$throw = static function ( $post_id ) use ( &$once, $t2 ): void {
			if ( $once && (int) $post_id === $t2 ) {
				$once = false;
				throw new \RuntimeException( 'The request died after trashing t2.' );
			}
		};
		add_action( 'trashed_post', $throw, 99 );
		try {
			Harness::run_job( $this->operations, $job );
			$this->fail( 'The step dies.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( [ 'trash', 'trash', 'publish' ], [ get_post_status( $t1 ), get_post_status( $t2 ), get_post_status( $t3 ) ], 'Precondition: t1 and t2 trashed, t3 not reached.' );
		}

		// Run the job as it was saved before the failed step.
		$done = Harness::run_job( $this->operations, $job );

		$this->assertSame( 'trash', get_post_status( $t3 ), 'Under t1 and t2, which hold no live subpage of their own, the walk still goes.' );
		$this->assertTrue( $done['finished'] );
		$this->assertSame( 7, $done['counts']['trashed'] );
	}

	public function test_covers_each_subpage_while_trashing_it(): void {
		$covered = [];
		add_action(
			'wp_trash_post',
			static function ( $post_id ) use ( &$covered ): void {
				$covered[] = Guard::covers( (int) $post_id );
			}
		);

		Harness::run_job( $this->operations, $this->job() );

		$this->assertSame( [ true, true, true, true ], $covered );
	}

	public function test_a_descendant_the_user_cannot_delete_keeps_its_own_subtree(): void {
		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		$locked = $this->ids['team'];
		add_filter(
			'map_meta_cap',
			static function ( array $caps, string $cap, int $user_id, array $args ) use ( $locked ): array {
				return 'delete_post' === $cap && isset( $args[0] ) && (int) $args[0] === $locked ? [ 'do_not_allow' ] : $caps;
			},
			10,
			4
		);

		$job = Harness::run_job( $this->operations, $this->job( $editor ) );

		$this->assertSame( 'publish', get_post_status( $locked ) );
		$this->assertSame( 'publish', get_post_status( $this->ids['leadership'] ), 'Not expanded past a kept page.' );
		$this->assertSame( 'trash', get_post_status( $this->ids['history'] ) );
		$this->assertSame( 1, $job['counts']['denied'] );
		$this->assertSame( [ $locked ], $job['kept_ids'] );
	}

	public function test_the_front_page_stays_out_of_the_trash(): void {
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->ids['history'] );

		$job = Harness::run_job( $this->operations, $this->job() );

		$this->assertSame( 'publish', get_post_status( $this->ids['history'] ) );
		$this->assertSame( 'page', get_option( 'show_on_front' ), 'The homepage setting is untouched.' );
		$this->assertSame( 1, $job['counts']['kept'] );
		$this->assertSame( 0, $job['counts']['denied'] );
	}

	public function test_a_small_budget_spreads_the_work_across_steps(): void {
		$job   = $this->job();
		$steps = 0;
		while ( ! $job['finished'] && $steps < 50 ) {
			$job = $this->operations->step( $job, 200, 1 );
			$this->assertLessThanOrEqual( 1, $job['work']['calls'] );
			++$steps;
		}

		$this->assertTrue( $job['finished'] );
		$this->assertSame( 4, $job['counts']['trashed'] );
		$this->assertGreaterThanOrEqual( 4, $steps );
	}

	public function test_a_budget_that_ends_on_the_last_subpage_finishes_the_job(): void {
		$job = $this->operations->step( $this->job(), 200, 4 );

		$this->assertTrue( $job['finished'] );
		$this->assertSame( 4, $job['counts']['trashed'] );
		$this->assertSame( [], $job['stack'] );
	}

	public function test_a_budget_one_short_of_the_subtree_leaves_the_job_unfinished(): void {
		$job = $this->operations->step( $this->job(), 200, 3 );

		$this->assertFalse( $job['finished'] );
		$this->assertSame( 3, $job['counts']['trashed'] );
	}

	public function test_stops_once_the_parent_leaves_the_trash(): void {
		$this->untrash_raw( $this->ids['about'] );

		$job = Harness::run_job( $this->operations, $this->job() );

		$this->assertTrue( $job['finished'] );
		$this->assertSame( 'publish', get_post_status( $this->ids['team'] ) );
	}

	public function test_progress_counts_each_subpage_handled_once_and_tells_no_total_at_the_cap(): void {
		$job           = Operations::new_job( Operations::TYPE_TRASH, $this->ids['about'], 'page', 0, [ 'total' => 40 ] );
		$job['counts'] = array_merge(
			$job['counts'],
			[
				'moved'    => 1,
				'trashed'  => 2,
				'restored' => 4,
				'kept'     => 8,
				'left'     => 16,
				'denied'   => 8,
				'renamed'  => 1,
			]
		);

		$this->assertSame(
			[
				'done'  => 31,
				'total' => 40,
			],
			Operations::progress( $job ),
			'Denied subpages are among the kept, renamed ones among the moved.'
		);
		$job['total'] = 999;
		$this->assertSame( 999, Operations::progress( $job )['total'] );
		$job['total'] = 1000;
		$this->assertNull( Operations::progress( $job )['total'], 'At the cap, the total is only where counting stopped.' );
		$job['total'] = 0;
		$this->assertNull( Operations::progress( $job )['total'] );
	}

	public function test_subpages_core_is_about_to_trash_are_left_to_core(): void {
		$this->start_core_bulk_trash_of_trashed( [ $this->ids['about'], $this->ids['team'] ] );

		$job = Harness::run_job( $this->operations, $this->job() );

		$this->assertSame( 'publish', get_post_status( $this->ids['team'] ), 'Core trashes it next in its bulk loop.' );
		$this->assertSame( 'publish', get_post_status( $this->ids['leadership'] ), 'Its own trash handles its subpages.' );
		$this->assertSame( 'trash', get_post_status( $this->ids['history'] ) );
		$this->assertSame( 1, $job['counts']['trashed'] );
	}

	public function test_a_trash_another_plugin_blocks_leaves_no_marker(): void {
		$blocked = $this->ids['history'];
		add_filter( 'pre_trash_post', static fn( $check, $post ) => $post->ID === $blocked ? false : $check, 10, 2 );

		$job = Harness::run_job( $this->operations, $this->job() );

		$this->assertSame( 'publish', get_post_status( $blocked ) );
		$this->assertSame( '', get_post_meta( $blocked, Markers::trashed_key( $this->ids['about'] ), true ) );
		$this->assertSame( 1, $job['counts']['kept'] );
		$this->assertSame( 3, $job['counts']['trashed'] );
	}

	public function test_a_trash_another_plugin_answers_true_for_changes_nothing_under_it(): void {
		$blocked = $this->ids['team'];
		add_filter( 'pre_trash_post', static fn( $check, $post ) => $post->ID === $blocked ? true : $check, 10, 2 );

		$job = Harness::run_job( $this->operations, $this->job() );

		$this->assertSame( 'publish', get_post_status( $blocked ) );
		$this->assertSame( 'publish', get_post_status( $this->ids['leadership'] ), 'Not expanded past a page that stayed live.' );
		$this->assertSame( 'draft', get_post_status( $this->ids['plans'] ) );
		$this->assertSame( '', get_post_meta( $blocked, Markers::trashed_key( $this->ids['about'] ), true ) );
		$this->assertSame( 1, $job['counts']['kept'] );
		$this->assertSame( 1, $job['counts']['trashed'] );
	}

	public function test_a_subpage_whose_marker_cannot_be_saved_is_not_trashed(): void {
		$history = $this->ids['history'];
		$key     = Markers::trashed_key( $this->ids['about'] );
		$marker  = static fn( string $query ): bool => str_starts_with( $query, 'INSERT INTO' ) && str_contains( $query, $key ) && str_contains( $query, "({$history}, " );

		$job = Harness::while_failing( $marker, fn(): array => Harness::run_job( $this->operations, $this->job() ) );

		$this->assertSame( 'publish', get_post_status( $history ) );
		$this->assertSame( 'trash', get_post_status( $this->ids['team'] ) );
		$this->assertSame( 1, $job['counts']['kept'] );
		$this->assertSame( [ $history ], $job['kept_ids'] );
		$this->assertSame( 3, $job['counts']['trashed'] );
	}

	public function test_a_subpage_moved_or_renamed_after_the_step_read_it_is_not_overwritten(): void {
		global $wpdb;
		$elsewhere = $this->page( 'elsewhere' );
		$renamed   = $this->page( 'renamed', $this->ids['about'] );
		$history   = $this->ids['history'];
		$team      = $this->ids['team'];
		// Team is trashed first, after the step has read all the subpages.
		$change = static function ( $post_id ) use ( $wpdb, $elsewhere, $renamed, $history, $team ): void {
			if ( $team !== (int) $post_id ) {
				return;
			}
			get_post( $history );
			get_post( $renamed );
			$wpdb->update( $wpdb->posts, [ 'post_parent' => $elsewhere ], [ 'ID' => $history ] );
			$wpdb->update( $wpdb->posts, [ 'post_name' => 'new-name' ], [ 'ID' => $renamed ] );
		};
		add_action( 'wp_trash_post', $change );

		$job = Harness::run_job( $this->operations, $this->job() );

		remove_action( 'wp_trash_post', $change );
		clean_post_cache( $history );
		clean_post_cache( $renamed );
		$this->assertSame( [ 'publish', $elsewhere ], [ get_post_status( $history ), (int) get_post( $history )->post_parent ] );
		$this->assertSame( [ 'trash', 'new-name__trashed' ], [ get_post_status( $renamed ), get_post( $renamed )->post_name ] );
		$this->assertSame( 1, $job['counts']['kept'] );
	}
}
