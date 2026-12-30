<?php
/**
 * Tests for the WP-CLI command.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Batch\CLI_Command;
use KilnHierarchyGuard\Batch\Processor;
use KilnHierarchyGuard\Batch\Queue;
use KilnHierarchyGuard\Compat\Yoast;
use KilnHierarchyGuard\Meta_Guard;
use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Plugin;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Trash\Change_Log;
use KilnHierarchyGuard\Trash\Mover;
use KilnHierarchyGuard\Trash\Operations;
use WP_CLI;
use WP_UnitTestCase;
use Yoast\WP\SEO\Integrations\Watchers\Indexable_Post_Watcher;

/**
 * @covers \KilnHierarchyGuard\Batch\CLI_Command
 */
final class CLICommandTest extends WP_UnitTestCase {

	/**
	 * Returns a job with counts.
	 *
	 * @param string            $type   Job type.
	 * @param int               $to     ID of the new parent.
	 * @param array<string,int> $counts Counts.
	 * @return array<string,mixed>
	 */
	private function job( string $type, int $to, array $counts ): array {
		$job           = Operations::new_job( $type, 12, 'page', 0, [ 'to' => $to ] );
		$job['counts'] = array_merge( $job['counts'], $counts );
		return $job;
	}

	public function test_describes_each_kind_of_job_as_an_inline_trash_or_restore_does(): void {
		$this->assertSame( [ 'Moved 1,200 subpages of page 12 up under page 7.' ], CLI_Command::describe( $this->job( Operations::TYPE_REPARENT, 7, [ 'moved' => 1200 ] ) ) );
		$this->assertSame( [ 'Moved 1 subpage of page 12 to the top level.' ], CLI_Command::describe( $this->job( Operations::TYPE_REPARENT, 0, [ 'moved' => 1 ] ) ) );
		$this->assertSame( [ 'Trashed 40 subpages of page 12 with it.' ], CLI_Command::describe( $this->job( Operations::TYPE_TRASH, 0, [ 'trashed' => 40 ] ) ) );
		$this->assertSame( [ 'Moved 4 subpages back under page 12.' ], CLI_Command::describe( $this->job( Operations::TYPE_RESTORE, 0, [ 'moved' => 4 ] ) ) );
		$this->assertSame(
			[ 'Moved 4 subpages back under page 12.', 'Restored 3 subpages of page 12 from the Trash.' ],
			CLI_Command::describe(
				$this->job(
					Operations::TYPE_RESTORE,
					0,
					[
						'moved'    => 4,
						'restored' => 3,
					]
				)
			)
		);
		$this->assertSame( [ 'Page 12: cleaned up after the deleted page.' ], CLI_Command::describe( $this->job( Operations::TYPE_CLEANUP, 0, [] ) ) );
		$this->assertSame( [ 'Page 12: no subpages were left to change.' ], CLI_Command::describe( $this->job( Operations::TYPE_REPARENT, 7, [] ) ) );
	}

	public function test_describes_the_subpages_a_job_left_where_they_are(): void {
		$this->assertSame(
			[
				'Moved 40 subpages of page 12 up under page 7.',
				'Left 1 subpage of page 12 where it is.',
				'Skipped 3 subpages the user cannot change.',
			],
			CLI_Command::describe(
				$this->job(
					Operations::TYPE_REPARENT,
					7,
					[
						'moved'  => 40,
						'kept'   => 4,
						'denied' => 3,
					]
				)
			)
		);
		$this->assertSame(
			[ 'Moved 4 subpages back under page 12.', 'Could not bring back 2 subpages of page 12; they are where they were.' ],
			CLI_Command::describe(
				$this->job(
					Operations::TYPE_RESTORE,
					0,
					[
						'moved' => 4,
						'left'  => 2,
					]
				)
			)
		);
		$this->assertSame(
			[ 'Could not bring back 1 subpage of page 12; it is where it was.' ],
			CLI_Command::describe( $this->job( Operations::TYPE_RESTORE, 0, [ 'left' => 1 ] ) )
		);
	}

	/**
	 * Runs in a separate process, because it defines WP_CLI.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_command_the_plugin_registers_answers_to_its_name(): void {
		require_once __DIR__ . '/stubs/wp-cli.php';
		define( 'WP_CLI', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WP-CLI's constant.

		( new Plugin() )->register();

		$names = array_keys( array_filter( WP_CLI::$commands, static fn( $command ): bool => $command instanceof CLI_Command ) );
		$this->assertCount( 1, $names, 'One command is registered.' );
		preg_match( '/@subcommand (\S+)/', (string) ( new \ReflectionMethod( CLI_Command::class, 'process_jobs' ) )->getDocComment(), $sub );
		$this->assertSame( 'wp ' . $names[0] . ' ' . ( $sub[1] ?? '' ), CLI_Command::PROCESS_JOBS );
		$this->assertSame( 'wp kiln-hierarchy-guard process-jobs', CLI_Command::PROCESS_JOBS );
	}

	/**
	 * Runs in a separate process, because it defines WP_CLI.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_restore_under_wp_cli_says_which_subpages_another_plugin_kept_in_the_trash(): void {
		require_once __DIR__ . '/stubs/wp-cli.php';
		define( 'WP_CLI', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WP-CLI's constant.
		add_filter( 'kiln_hierarchy_guard_trash_policy', static fn(): string => Settings::POLICY_TRASH_CHILDREN );
		$about = self::factory()->post->create( [ 'post_type' => 'page' ] );
		self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_parent' => $about,
			]
		);
		$kept = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_parent' => $about,
			]
		);
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		wp_trash_post( $about );
		add_filter( 'pre_untrash_post', static fn( $untrash, $post ) => (int) $post->ID === $kept ? true : $untrash, 10, 2 );
		WP_CLI::$lines = [];

		wp_untrash_post( $about );

		$this->assertSame( 'trash', get_post_status( $kept ), 'Precondition: the filter kept it in the Trash.' );
		$this->assertSame(
			[
				"Restored 1 subpage of page {$about} from the Trash.",
				"Could not bring back 1 subpage of page {$about}; it is where it was.",
			],
			WP_CLI::$lines
		);
	}

	/**
	 * Values of --sleep and the pause in milliseconds, or null for an error.
	 *
	 * @return array<string,array{mixed,int|null}>
	 */
	public static function sleep_values(): array {
		return [
			'the default as text'  => [ '250', 250 ],
			'the default'          => [ 250, 250 ],
			'none'                 => [ '0', 0 ],
			'the most'             => [ '60000', 60000 ],
			'past the most'        => [ '60001', null ],
			'letters'              => [ 'abc', null ],
			'negative'             => [ '-5', null ],
			'an exponent'          => [ '1e9', null ],
			'empty'                => [ '', null ],
			'--no-sleep'           => [ false, null ],
			'a fraction'           => [ '2.5', null ],
			'a number and letters' => [ '250ms', null ],
		];
	}

	/**
	 * Runs in a separate process, because it loads the WP-CLI stub.
	 *
	 * @dataProvider sleep_values
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @param mixed    $sleep    Value of the option.
	 * @param int|null $expected Pause in milliseconds, or null for an error.
	 */
	public function test_sleep_takes_a_whole_number_of_milliseconds_up_to_a_minute( $sleep, ?int $expected ): void {
		require_once __DIR__ . '/stubs/wp-cli.php';
		$queue = new Queue();
		$root  = self::factory()->post->create( [ 'post_type' => 'page' ] );
		self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_parent' => $root,
			]
		);
		wp_update_post(
			[
				'ID'          => $root,
				'post_status' => 'trash',
			]
		);
		$queue->save( Operations::new_job( Operations::TYPE_REPARENT, $root, 'page', 0, [ 'to' => 0 ] ) );
		$command = new CLI_Command( $queue, new Processor( $queue, new Operations( new Ledger(), new Mover() ), new Change_Log() ), new Yoast() );

		try {
			$command->process_jobs( [], [ 'sleep' => $sleep ] );
			$halted = false;
		} catch ( \WP_CLI_Halted $e ) {
			$halted = true;
		}

		if ( null === $expected ) {
			$this->assertTrue( $halted );
			$this->assertSame( [ 'Error: The --sleep value must be a whole number of milliseconds from 0 to 60000.' ], WP_CLI::$lines );
			$this->assertSame( [ $root ], $queue->roots(), 'Nothing ran.' );
			return;
		}
		$this->assertFalse( $halted );
		$this->assertSame( 'Success: Processed 1 job.', end( WP_CLI::$lines ) );
	}

	/**
	 * Runs in a separate process, because it loads the WP-CLI stub.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_roots_another_process_holds_end_the_run_with_a_warning_naming_how_many_not_success(): void {
		require_once __DIR__ . '/stubs/wp-cli.php';
		$queue = new Queue();
		$roots = [];
		foreach ( [ 'one', 'two', 'three' ] as $slug ) {
			$root = self::factory()->post->create(
				[
					'post_type'  => 'page',
					'post_name'  => $slug,
					'post_title' => $slug,
				]
			);
			self::factory()->post->create(
				[
					'post_type'   => 'page',
					'post_parent' => $root,
				]
			);
			wp_update_post(
				[
					'ID'          => $root,
					'post_status' => 'trash',
				]
			);
			$queue->save( Operations::new_job( Operations::TYPE_REPARENT, $root, 'page', 0, [ 'to' => 0 ] ) );
			$roots[] = $root;
		}
		$queue->lock( $roots[0] );
		$queue->lock( $roots[2] );
		$job = $queue->load( $roots[0] );
		// Another process finishes the first root's job while the command runs the second.
		$finish = static function ( array $ids, int $from ) use ( $queue, $roots ): void {
			if ( $roots[1] === $from ) {
				$queue->delete( $roots[0] );
			}
		};
		add_action( 'kiln_hierarchy_guard_children_reparented', $finish, 10, 2 );
		$command = new CLI_Command( $queue, new Processor( $queue, new Operations( new Ledger(), new Mover() ), new Change_Log() ), new Yoast() );

		$command->process_jobs( [], [ 'sleep' => '0' ] );

		$this->assertSame(
			[
				"Page {$roots[0]}: skipped, another process is working on it.",
				"Moved 1 subpage of page {$roots[1]} to the top level.",
				"Page {$roots[2]}: skipped, another process is working on it.",
				'Processed 1 job.',
				'Warning: 1 job is still queued because another process is working on it; run this command again once it finishes.',
			],
			WP_CLI::$lines,
			'Only a job still queued counts.'
		);

		WP_CLI::$lines = [];
		remove_action( 'kiln_hierarchy_guard_children_reparented', $finish, 10 );
		// Queue the job again, so that it is the newest.
		$queue->save( $job );
		$command->process_jobs( [], [ 'sleep' => '0' ] );
		$this->assertSame(
			[
				"Page {$roots[2]}: skipped, another process is working on it.",
				"Page {$roots[0]}: skipped, another process is working on it.",
				'Processed 0 jobs.',
				'Warning: 2 jobs are still queued because another process is working on them; run this command again once it finishes.',
			],
			WP_CLI::$lines
		);
	}

	/**
	 * Creates a trashed page with many subpages.
	 *
	 * @param int $subpages Number of subpages.
	 * @return int ID of the trashed page.
	 */
	private function trashed_with_subpages( int $subpages ): int {
		global $wpdb;
		$root = self::factory()->post->create( [ 'post_type' => 'page' ] );
		wp_update_post(
			[
				'ID'          => $root,
				'post_status' => 'trash',
			]
		);
		$rows = [];
		for ( $i = 1; $i <= $subpages; $i++ ) {
			$rows[] = $wpdb->prepare( "( %s, 'page', 'publish', %d, '', '', '', '', '', '' )", 'sub-' . $i, $root );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Each row is prepared above.
		$wpdb->query( "INSERT INTO {$wpdb->posts} ( post_name, post_type, post_status, post_parent, post_title, post_content, post_excerpt, to_ping, pinged, post_content_filtered ) VALUES " . implode( ',', $rows ) );
		return $root;
	}

	/**
	 * Runs in a separate process, because it loads the WP-CLI stub and changes the
	 * memory limit.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_job_still_queued_when_the_command_s_runs_end_is_warned_of_and_not_counted(): void {
		require_once __DIR__ . '/stubs/wp-cli.php';
		$queue = new Queue();
		$root  = $this->trashed_with_subpages( 1002 );
		$small = $this->trashed_with_subpages( 1 );
		$queue->save( Operations::new_job( Operations::TYPE_REPARENT, $root, 'page', 0, [ 'to' => 0 ] ) );
		$queue->save( Operations::new_job( Operations::TYPE_REPARENT, $small, 'page', 0, [ 'to' => 0 ] ) );
		add_filter( 'kiln_hierarchy_guard_batch_threshold', static fn(): int => 1 );
		// Memory use is above 80% of the limit, so each run stops after one step.
		ini_set( 'memory_limit', (string) (int) ( memory_get_usage() / 0.8 * 0.9 ) ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- The test runs in a separate process.
		$command = new CLI_Command( $queue, new Processor( $queue, new Operations( new Ledger(), new Mover() ), new Change_Log() ), new Yoast() );

		$command->process_jobs( [], [ 'sleep' => '0' ] );

		$this->assertSame(
			[
				"Warning: Page {$root}: its job is still queued; run this command again to finish it.",
				"Moved 1 subpage of page {$small} to the top level.",
				'Processed 1 job.',
			],
			WP_CLI::$lines,
			'The job is passed over once, on the pass after a job finished too, and not counted as processed.'
		);
		$this->assertSame( [ $root ], $queue->roots(), 'The job is still queued.' );
	}

	/**
	 * Runs in a separate process, because it loads the WP-CLI stub.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_row_that_does_not_decode_is_dropped_and_drained_as_no_job(): void {
		global $wpdb;
		require_once __DIR__ . '/stubs/wp-cli.php';
		$wpdb->insert(
			$wpdb->options,
			[
				'option_name'  => Queue::job_option( 10 ),
				'option_value' => 'a:1:{s:4:"root";',
				'autoload'     => 'off',
			]
		);
		$queue   = new Queue();
		$command = new CLI_Command( $queue, new Processor( $queue, new Operations( new Ledger(), new Mover() ), new Change_Log() ), new Yoast() );

		$command->process_jobs( [], [ 'sleep' => '0' ] );

		$this->assertSame( [ 'Success: No queued jobs.' ], WP_CLI::$lines, 'A root with nothing to step is not a job, and the drain stops at once.' );
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Queue::job_option( 10 ) ) ), 'The row is dropped.' );
	}

	/**
	 * Runs in a separate process, because it loads the WP-CLI stub.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_failed_step_s_message_is_printed_as_text_not_html(): void {
		require_once __DIR__ . '/stubs/wp-cli.php';
		$queue = new Queue();
		$root  = self::factory()->post->create( [ 'post_type' => 'page' ] );
		self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_parent' => $root,
			]
		);
		wp_update_post(
			[
				'ID'          => $root,
				'post_status' => 'trash',
			]
		);
		$queue->save( Operations::new_job( Operations::TYPE_REPARENT, $root, 'page', 0, [ 'to' => 0 ] ) );
		// Throws an escaped message, like Option_Writer.
		$fail = static function (): void {
			throw new \RuntimeException( esc_html( "kiln_hierarchy_guard_root_paths could not be updated: Table 'wp.x' doesn't exist" ) );
		};
		add_action( 'clean_post_cache', $fail );
		$command = new CLI_Command( $queue, new Processor( $queue, new Operations( new Ledger(), new Mover() ), new Change_Log() ), new Yoast() );

		$halted = $this->halts( $command );
		remove_action( 'clean_post_cache', $fail );
		$this->assertTrue( $halted, implode( "\n", WP_CLI::$lines ) );

		$this->assertSame( "Warning: Page {$root}: its job failed, so it is left for the next run: kiln_hierarchy_guard_root_paths could not be updated: Table 'wp.x' doesn't exist", WP_CLI::$lines[0] );
	}

	/**
	 * Runs in a separate process, because it loads the WP-CLI stub.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_root_whose_step_fails_is_warned_of_and_passed_over_and_the_next_one_runs(): void {
		require_once __DIR__ . '/stubs/wp-cli.php';
		$queue = new Queue();
		$bad   = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$good  = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$child = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_parent' => $good,
			]
		);
		wp_update_post(
			[
				'ID'          => $good,
				'post_status' => 'trash',
			]
		);
		$job         = Operations::new_job( Operations::TYPE_REPARENT, $bad, 'page', 0, [ 'to' => 0 ] );
		$job['type'] = 'trash_childrn';
		$queue->save( $job );
		$queue->save( Operations::new_job( Operations::TYPE_REPARENT, $good, 'page', 0, [ 'to' => 0 ] ) );
		$command = new CLI_Command( $queue, new Processor( $queue, new Operations( new Ledger(), new Mover() ), new Change_Log() ), new Yoast() );

		$this->assertTrue( $this->halts( $command ), 'A failure ends the command with an error, exit 1.' );

		$this->assertSame(
			[
				"Warning: Page {$bad}: its job failed, so it is left for the next run: " . Harness::unhandled_match( 'trash_childrn' ),
				"Moved 1 subpage of page {$good} to the top level.",
				'Processed 1 job.',
				'Error: 1 job failed.',
			],
			WP_CLI::$lines
		);
		$this->assertSame( 0, (int) get_post( $child )->post_parent, 'The root behind it ran.' );
		$this->assertSame( [ $bad ], $queue->roots(), 'The failed root is left queued.' );

		WP_CLI::$lines = [];
		$this->assertTrue( $this->halts( $command ) );
		$this->assertSame(
			[
				"Warning: Page {$bad}: its job failed, so it is left for the next run: " . Harness::unhandled_match( 'trash_childrn' ),
				'Processed 0 jobs.',
				'Error: 1 job failed.',
			],
			WP_CLI::$lines,
			'With only the failing root left, the run does not say no job is queued.'
		);
	}

	/**
	 * Runs the command without a pause.
	 *
	 * @param CLI_Command $command Command.
	 * @return bool Whether it stopped with an error.
	 */
	private function halts( CLI_Command $command ): bool {
		try {
			$command->process_jobs( [], [ 'sleep' => '0' ] );
		} catch ( \WP_CLI_Halted $e ) {
			return true;
		}
		return false;
	}

	/**
	 * Runs in a separate process, because it loads the WP-CLI stub.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_failed_roots_end_the_run_with_an_error_naming_how_many_after_the_busy_warning(): void {
		require_once __DIR__ . '/stubs/wp-cli.php';
		$queue = new Queue();
		$roots = [];
		foreach ( [ 'one', 'two', 'three' ] as $slug ) {
			$root = $this->trashed_with_subpages( 1 );
			$job  = Operations::new_job( Operations::TYPE_REPARENT, $root, 'page', 0, [ 'to' => 0 ] );
			if ( 'three' !== $slug ) {
				$job['type'] = 'trash_childrn';
			}
			$queue->save( $job );
			$roots[] = $root;
		}
		$queue->lock( $roots[2] );
		$command = new CLI_Command( $queue, new Processor( $queue, new Operations( new Ledger(), new Mover() ), new Change_Log() ), new Yoast() );

		$this->assertTrue( $this->halts( $command ) );
		$this->assertSame(
			[
				"Warning: Page {$roots[0]}: its job failed, so it is left for the next run: " . Harness::unhandled_match( 'trash_childrn' ),
				"Warning: Page {$roots[1]}: its job failed, so it is left for the next run: " . Harness::unhandled_match( 'trash_childrn' ),
				"Page {$roots[2]}: skipped, another process is working on it.",
				'Processed 0 jobs.',
				'Warning: 1 job is still queued because another process is working on it; run this command again once it finishes.',
				'Error: 2 jobs failed.',
			],
			WP_CLI::$lines
		);
	}

	/**
	 * Runs in a separate process, because it loads the WP-CLI and Yoast SEO stubs.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_pages_waiting_for_yoast_are_rebuilt_after_the_jobs(): void {
		require_once __DIR__ . '/stubs/wp-cli.php';
		require_once __DIR__ . '/stubs/yoast-watcher.php';
		require_once __DIR__ . '/stubs/yoast-main.php';
		$queue = new Queue();
		$yoast = new Yoast();
		$yoast->register();
		$root  = $this->trashed_with_subpages( 1 );
		$child = (int) get_children(
			[
				'post_parent' => $root,
				'fields'      => 'ids',
			]
		)[0];
		self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_parent' => $child,
			]
		);
		$queue->save( Operations::new_job( Operations::TYPE_REPARENT, $root, 'page', 0, [ 'to' => 0 ] ) );
		$watcher        = YoastSEO()->classes->get( Indexable_Post_Watcher::class );
		$watcher->built = [];
		$command        = new CLI_Command( $queue, new Processor( $queue, new Operations( new Ledger(), new Mover() ), new Change_Log() ), $yoast );

		$command->process_jobs( [], [ 'sleep' => '0' ] );

		$this->assertSame( [ $child ], $watcher->built, 'The page that the job moved.' );
		$this->assertSame( '', get_post_meta( $child, Yoast::PENDING, true ) );
		$this->assertSame( 'Success: Processed 1 job. Updated the SEO data of 1 page in Yoast SEO.', end( WP_CLI::$lines ) );
	}

	/**
	 * Runs in a separate process, because it loads the WP-CLI and Yoast SEO stubs.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_run_that_only_updates_yoast_data_says_for_how_many_pages(): void {
		require_once __DIR__ . '/stubs/wp-cli.php';
		require_once __DIR__ . '/stubs/yoast-watcher.php';
		require_once __DIR__ . '/stubs/yoast-main.php';
		$pages   = self::factory()->post->create_many( 4, [ 'post_type' => 'page' ] );
		$queue   = new Queue();
		$command = new CLI_Command( $queue, new Processor( $queue, new Operations( new Ledger(), new Mover() ), new Change_Log() ), new Yoast() );

		YoastSEO()->classes->get( Indexable_Post_Watcher::class )->broken_for = [ $pages[3] ];
		// The failed update of the last page is reported under WP_DEBUG.
		add_filter( 'wp_trigger_error_trigger_error', '__return_false' );
		foreach ( [ [ $pages[0] ], [ $pages[1], $pages[2], $pages[3] ], [ $pages[3] ], [] ] as $waiting ) {
			foreach ( $waiting as $id ) {
				Meta_Guard::writing( static fn() => update_post_meta( $id, Yoast::PENDING, '1' ) );
			}
			$command->process_jobs( [], [ 'sleep' => '0' ] );
		}

		$this->assertSame(
			[
				'Success: Updated the SEO data of 1 page in Yoast SEO.',
				'Success: Updated the SEO data of 2 pages in Yoast SEO.',
				'Success: No queued jobs.',
				'Success: No queued jobs.',
			],
			WP_CLI::$lines,
			'A page whose update failed is not counted.'
		);
	}
}
