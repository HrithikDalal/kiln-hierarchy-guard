<?php
/**
 * Tests for rebuilding Yoast SEO's indexables.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Batch\Processor;
use KilnHierarchyGuard\Compat\Yoast;
use WP_UnitTestCase;
use Yoast\WP\SEO\Integrations\Watchers\Indexable_Post_Watcher;

/**
 * Each test runs in a separate process, because it loads stubs of Yoast SEO.
 *
 * @covers \KilnHierarchyGuard\Compat\Yoast
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class YoastCompatTest extends WP_UnitTestCase {

	use Error_Reports;
	use Trash_Fixtures;

	/**
	 * Page IDs, keyed by slug.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	/**
	 * Name of the test that runs without Yoast's post watcher class.
	 */
	private const WITHOUT_WATCHER = 'test_a_yoast_without_its_post_watcher_class_is_reported_and_the_trash_finishes';

	public function set_up(): void {
		// The stubs are loaded here, because set_up_before_class() also runs in the main process.
		if ( self::WITHOUT_WATCHER !== $this->getName( false ) ) {
			require_once __DIR__ . '/stubs/yoast-watcher.php';
		}
		require_once __DIR__ . '/stubs/yoast-main.php';
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		$this->ids = $this->make_tree();
		if ( ! class_exists( Indexable_Post_Watcher::class ) ) {
			return;
		}

		YoastSEO()->classes->unreachable = false;

		$watcher             = $this->watcher();
		$watcher->built      = [];
		$watcher->broken     = false;
		$watcher->broken_for = [];
		$watcher->after      = null;
	}

	public function tear_down(): void {
		wp_clear_scheduled_hook( Yoast::HOOK );
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	public function test_a_moved_page_without_subpages_is_rebuilt_at_once_and_one_with_subpages_in_a_run_of_its_own(): void {
		wp_trash_post( $this->ids['about'] );

		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['team'] )->post_parent, 'Precondition: the default policy moved them up.' );
		$this->assertSame( [ $this->ids['history'] ], $this->watcher()->built, 'Team has a subpage, so the step leaves it.' );
		$this->assertSame( '1', get_post_meta( $this->ids['team'], Yoast::PENDING, true ) );
		$this->assertNotFalse( wp_next_scheduled( Yoast::HOOK ) );

		( new Yoast() )->rebuild_pending();

		$this->assertSame( [ $this->ids['history'], $this->ids['team'] ], $this->watcher()->built );
		$this->assertSame( '', get_post_meta( $this->ids['team'], Yoast::PENDING, true ) );
		$this->assertFalse( wp_next_scheduled( Yoast::HOOK ), 'Nothing is left for another run.' );
	}

	public function test_the_subpages_a_restore_moves_back_get_their_indexables_rebuilt_again(): void {
		wp_trash_post( $this->ids['about'] );
		( new Yoast() )->rebuild_pending();
		$this->watcher()->built = [];

		wp_untrash_post( $this->ids['about'] );
		( new Yoast() )->rebuild_pending();

		$this->assertSame( $this->ids['about'], (int) get_post( $this->ids['team'] )->post_parent, 'Precondition: the restore moved them back.' );
		$this->assertSame( [ $this->ids['history'], $this->ids['team'] ], $this->watcher()->built );
	}

	public function test_a_page_yoast_fails_on_leaves_the_others_of_the_step_rebuilt(): void {
		$careers                     = $this->page( 'careers', $this->ids['about'] );
		$this->watcher()->broken_for = [ $this->ids['history'] ];

		$reports = $this->reports( fn() => wp_trash_post( $this->ids['about'] ) );

		$this->assertSame( [ $careers ], $this->watcher()->built );
		if ( null !== $reports ) {
			$this->assertSame( [ "KilnHierarchyGuard\\Compat\\Yoast::build(): Yoast SEO could not update its SEO data for post {$this->ids['history']}: A content filter failed." ], $reports );
		}
	}

	public function test_a_yoast_whose_internals_changed_leaves_the_trash_to_finish(): void {
		$this->watcher()->broken = true;

		$reports = $this->reports(
			function (): void {
				wp_trash_post( $this->ids['about'] );
				( new Yoast() )->rebuild_pending();
			}
		);

		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['team'] )->post_parent );
		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['history'] )->post_parent );
		$this->assertSame( '', get_post_meta( $this->ids['team'], Yoast::PENDING, true ), 'Tried once, then left to Yoast.' );
		if ( null !== $reports ) {
			$this->assertSame(
				[
					"KilnHierarchyGuard\\Compat\\Yoast::build(): Yoast SEO could not update its SEO data for post {$this->ids['history']}: Changed internals.",
					"KilnHierarchyGuard\\Compat\\Yoast::build(): Yoast SEO could not update its SEO data for post {$this->ids['team']}: Changed internals.",
				],
				$reports
			);
		}
	}

	public function test_a_watcher_that_cannot_be_reached_is_reported_and_no_page_waits(): void {
		$reports = $this->reports(
			function (): void {
				YoastSEO()->classes->unreachable = true;
				wp_trash_post( $this->ids['about'] );
				( new Yoast() )->rebuild_pending();
				YoastSEO()->classes->unreachable = false;
			}
		);

		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['team'] )->post_parent, 'Precondition: the trash moved them up.' );
		$this->assertSame( [], $this->watcher()->built );
		$this->assertSame( '', get_post_meta( $this->ids['team'], Yoast::PENDING, true ) );
		$this->assertFalse( wp_next_scheduled( Yoast::HOOK ) );
		if ( null !== $reports ) {
			$this->assertSame(
				[
					'KilnHierarchyGuard\\Compat\\Yoast::watcher(): Yoast SEO is active, but its post watcher could not be reached: The container is not ready.',
					'KilnHierarchyGuard\\Compat\\Yoast::watcher(): Yoast SEO is active, but its post watcher could not be reached: The container is not ready.',
				],
				$reports,
				'Once for the step, once for the run.'
			);
		}
	}

	public function test_a_yoast_without_its_post_watcher_class_is_reported_and_the_trash_finishes(): void {
		$this->assertFalse( class_exists( Indexable_Post_Watcher::class ), 'Precondition: Yoast SEO is active, its watcher class is not.' );

		$reports = $this->reports(
			function (): void {
				wp_trash_post( $this->ids['about'] );
				( new Yoast() )->rebuild_pending();
			}
		);

		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['team'] )->post_parent, 'The trash moved them up.' );
		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['history'] )->post_parent );
		$this->assertSame( '', get_post_meta( $this->ids['team'], Yoast::PENDING, true ), 'No page waits for a watcher that is not there.' );
		$this->assertFalse( wp_next_scheduled( Yoast::HOOK ) );
		if ( null !== $reports ) {
			$this->assertSame(
				[
					'KilnHierarchyGuard\\Compat\\Yoast::watcher(): Yoast SEO is active, but its post watcher could not be reached.',
					'KilnHierarchyGuard\\Compat\\Yoast::watcher(): Yoast SEO is active, but its post watcher could not be reached.',
				],
				$reports,
				'Once for the step, once for the run.'
			);
		}
	}

	public function test_a_revision_is_not_a_subpage_that_makes_a_page_wait(): void {
		wp_save_post_revision( $this->ids['history'] );
		self::factory()->post->create(
			[
				'post_type'   => 'revision',
				'post_status' => 'inherit',
				'post_parent' => $this->ids['history'],
				'post_name'   => "{$this->ids['history']}-revision-v1",
			]
		);

		wp_trash_post( $this->ids['about'] );

		$this->assertContains( $this->ids['history'], $this->watcher()->built );
	}

	public function test_an_auto_draft_is_not_a_subpage_that_makes_a_page_wait(): void {
		self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'auto-draft',
				'post_parent' => $this->ids['history'],
			]
		);

		wp_trash_post( $this->ids['about'] );

		$this->assertContains( $this->ids['history'], $this->watcher()->built );
	}

	/**
	 * Returns an instance whose clock advances by 12 seconds with each build, so
	 * that a run ends after two builds.
	 *
	 * @return Yoast
	 */
	private function slow_builds(): Yoast {
		$now                    = 1000.0;
		$this->watcher()->after = static function () use ( &$now ): void {
			$now += 12;
		};
		// No time limit.
		return new Yoast(
			static function () use ( &$now ): float {
				return $now;
			},
			static fn(): int => 0
		);
	}

	public function test_a_run_stops_when_its_time_is_up_and_leaves_the_next_run_scheduled(): void {
		$this->page( 'jobs', $this->page( 'careers', $this->ids['about'] ) );
		$this->page( 'news', $this->page( 'press', $this->ids['about'] ) );
		wp_trash_post( $this->ids['about'] );
		// WP-Cron removes the event before it runs.
		wp_clear_scheduled_hook( Yoast::HOOK );
		$this->watcher()->built = [];
		$this->assertSame( Processor::TIME_LIMIT, Processor::time_limit(), 'Precondition: a 20-second run.' );

		$this->slow_builds()->rebuild_pending();

		$this->assertCount( 2, $this->watcher()->built, 'The second page ends past the 20-second limit, so the third waits.' );
		$this->assertCount(
			1,
			get_posts(
				[
					'post_type' => 'page',
					'meta_key'  => Yoast::PENDING,
					'fields'    => 'ids',
				]
			)
		);
		$this->assertNotFalse( wp_next_scheduled( Yoast::HOOK ), 'Scheduled before the work, so the page left waits for the next run.' );
	}

	/**
	 * Returns an instance whose clock is 21 seconds after the start of the request.
	 *
	 * @param int $max PHP's time limit in seconds, or 0 for none.
	 * @return Yoast
	 */
	private function late_in_request( int $max ): Yoast {
		$_SERVER['REQUEST_TIME_FLOAT'] = 1000.0;
		return new Yoast(
			static fn(): float => 1021.0,
			static fn(): int => $max
		);
	}

	public function test_under_a_time_limit_a_run_starts_no_build_once_the_request_budget_is_spent(): void {
		wp_trash_post( $this->ids['about'] );
		wp_clear_scheduled_hook( Yoast::HOOK );
		$this->watcher()->built = [];

		$this->late_in_request( 40 )->rebuild_pending();

		$this->assertSame( [], $this->watcher()->built, 'An earlier run spent the 20 seconds of a 40-second request.' );
		$this->assertSame( '1', get_post_meta( $this->ids['team'], Yoast::PENDING, true ) );
		$this->assertNotFalse( wp_next_scheduled( Yoast::HOOK ), 'The next run is left to build it.' );
	}

	public function test_with_no_time_limit_a_run_keeps_its_own_time_box(): void {
		wp_trash_post( $this->ids['about'] );
		wp_clear_scheduled_hook( Yoast::HOOK );
		$this->watcher()->built = [];

		$this->late_in_request( 0 )->rebuild_pending();

		$this->assertSame( [ $this->ids['team'] ], $this->watcher()->built, 'Nothing can stop the process for time, so the run builds whenever the process started.' );
	}

	public function test_a_flag_that_cannot_be_taken_off_is_tried_once_and_brings_no_run_back(): void {
		wp_trash_post( $this->ids['about'] );
		$this->watcher()->built = [];
		$keep                   = static fn( $check, $object_id, $meta_key ) => Yoast::PENDING === $meta_key ? false : $check;
		add_filter( 'delete_post_metadata', $keep, 10, 3 );

		// The clock stops the run after two builds, even if the page is tried again.
		$this->slow_builds()->rebuild_pending();
		remove_filter( 'delete_post_metadata', $keep, 10 );

		$this->assertSame( [ $this->ids['team'] ], $this->watcher()->built );
		$this->assertFalse( wp_next_scheduled( Yoast::HOOK ) );
	}

	public function test_all_waiting_pages_are_rebuilt_however_long_it_takes(): void {
		$this->page( 'jobs', $this->page( 'careers', $this->ids['about'] ) );
		$this->page( 'news', $this->page( 'press', $this->ids['about'] ) );
		wp_trash_post( $this->ids['about'] );
		$this->watcher()->built = [];

		$this->slow_builds()->rebuild_all_pending();

		$this->assertCount( 3, $this->watcher()->built, 'One run ends after two pages.' );
		$this->assertFalse( wp_next_scheduled( Yoast::HOOK ) );
	}

	public function test_rebuilding_all_ends_at_a_flag_that_cannot_be_taken_off(): void {
		wp_trash_post( $this->ids['about'] );
		$this->watcher()->built = [];
		$keep                   = static fn( $check, $object_id, $meta_key ) => Yoast::PENDING === $meta_key ? false : $check;
		add_filter( 'delete_post_metadata', $keep, 10, 3 );

		$this->slow_builds()->rebuild_all_pending();
		remove_filter( 'delete_post_metadata', $keep, 10 );

		$this->assertSame( [ $this->ids['team'] ], $this->watcher()->built );
	}

	public function test_deactivation_clears_the_run(): void {
		wp_trash_post( $this->ids['about'] );
		$this->assertNotFalse( wp_next_scheduled( Yoast::HOOK ), 'Precondition: a page waits.' );

		do_action( 'deactivate_' . plugin_basename( KILN_HIERARCHY_GUARD_FILE ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.

		$this->assertFalse( wp_next_scheduled( Yoast::HOOK ) );
	}

	public function test_resume_schedules_the_run_for_pages_still_waiting(): void {
		wp_trash_post( $this->ids['about'] );
		wp_clear_scheduled_hook( Yoast::HOOK );

		Yoast::resume();

		$this->assertNotFalse( wp_next_scheduled( Yoast::HOOK ) );
	}

	public function test_the_pending_flag_stays_out_of_exports(): void {
		$yoast = new Yoast();

		$this->assertTrue( $yoast->skip_on_export( false, Yoast::PENDING ) );
		$this->assertFalse( $yoast->skip_on_export( false, '_kiln_hierarchy_guard_yoast' ) );
		$this->assertTrue( $yoast->skip_on_export( true, 'other' ) );
	}

	/**
	 * Returns the watcher stub.
	 *
	 * @return Indexable_Post_Watcher
	 */
	private function watcher(): Indexable_Post_Watcher {
		return YoastSEO()->classes->get( Indexable_Post_Watcher::class );
	}
}
