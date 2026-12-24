<?php
/**
 * Tests random sequences of trashes, restores and moves.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Batch\Processor;
use KilnHierarchyGuard\Batch\Queue;
use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Root_List;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Trash\Change_Log;
use KilnHierarchyGuard\Trash\Guard;
use KilnHierarchyGuard\Trash\Markers;
use KilnHierarchyGuard\Trash\Mover;
use KilnHierarchyGuard\Trash\Operations;
use RuntimeException;
use WP_UnitTestCase;

/**
 * Runs a sequence of random steps for each seed. Whenever a user who may restore
 * everything restores a page, checks that all subpages trashed with it are back.
 *
 * @covers \KilnHierarchyGuard\Trash\Trash_Handler
 * @covers \KilnHierarchyGuard\Trash\Operations
 * @covers \KilnHierarchyGuard\Batch\Processor
 */
final class RandomSequencesTest extends WP_UnitTestCase {

	private const SEEDS = 300;

	private const STEPS = 8;

	/**
	 * Slugs of the pages, keyed by ID.
	 *
	 * @var array<int,string>
	 */
	private array $names = [];

	/**
	 * For each page in the Trash, the pages that it was trashed with.
	 *
	 * @var array<int,int[]>
	 */
	private array $with = [];

	/**
	 * Status and slug of each page before it was trashed.
	 *
	 * @var array<int,array{0:string,1:string}>
	 */
	private array $before = [];

	/**
	 * Steps of the current sequence.
	 *
	 * @var string[]
	 */
	private array $steps = [];

	/**
	 * Pages that the second user can't edit or delete.
	 *
	 * @var int[]
	 */
	private array $denied = [];

	private int $seed = 0;

	private int $random = 0;

	private int $admin;

	private int $limited;

	private string $policy = Settings::POLICY_TRASH_CHILDREN;

	private int $limit = 1;

	/**
	 * Name of the hook that throws an exception, or an empty string.
	 *
	 * @var string
	 */
	private string $throws = '';

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings::OPTION );
		delete_option( Root_List::OPTION );
		Post_Types::reset();
		$this->set_permalink_structure( '/%postname%/' );
		$this->admin   = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$this->limited = self::factory()->user->create( [ 'role' => 'administrator' ] );
		add_filter( 'wp_trigger_error_trigger_error', '__return_false' );
		add_filter( 'kiln_hierarchy_guard_trash_policy', fn(): string => $this->policy );
		add_filter( 'kiln_hierarchy_guard_batch_threshold', fn(): int => $this->limit );
		add_filter( 'kiln_hierarchy_guard_core_call_threshold', fn(): int => $this->limit );
		add_filter(
			'map_meta_cap',
			fn( array $caps, string $cap, int $user, array $args ): array => $user === $this->limited && in_array( $cap, [ 'edit_post', 'delete_post' ], true ) && in_array( (int) ( $args[0] ?? 0 ), $this->denied, true ) ? [ 'do_not_allow' ] : $caps,
			10,
			4
		);
		foreach ( [ 'wp_trash_post', 'trashed_post', 'untrash_post', 'untrashed_post' ] as $hook ) {
			add_action( $hook, fn( $id ) => $this->maybe_throw( $hook, (int) $id ), 5 );
		}
	}

	public function tear_down(): void {
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	public function test_a_restore_brings_back_every_subpage_trashed_with_the_page(): void {
		global $wpdb;

		$wpdb->query( 'SAVEPOINT before_sequence' );
		for ( $seed = 1; $seed <= self::SEEDS; $seed++ ) {
			$this->seed   = $seed;
			$this->random = $seed * 7919;
			$this->run_sequence();
			$wpdb->query( 'ROLLBACK TO SAVEPOINT before_sequence' );
		}
	}

	/**
	 * Creates pages, runs random steps, and then restores the pages that are still
	 * in the Trash one after the other.
	 */
	private function run_sequence(): void {
		wp_cache_flush();
		$this->steps  = [];
		$this->with   = [];
		$this->before = [];
		$this->limit  = $this->below( 4 ) + 1;
		$this->make_pages();

		for ( $i = 0; $i < self::STEPS; $i++ ) {
			$this->random_step();
		}
		$this->finish_jobs();
		$trashed = $this->in_status( true );
		while ( [] !== $trashed ) {
			$this->restore( $this->one_of( $trashed ), $this->admin, false );
			$trashed = $this->in_status( true );
		}
	}

	/**
	 * Creates a random tree of pages with random statuses.
	 */
	private function make_pages(): void {
		$this->names = [];
		$tree        = [];
		foreach ( range( 'a', 'j' ) as $name ) {
			$parent             = [] === $this->names || 0 === $this->below( 8 ) ? 0 : $this->one_of( array_keys( $this->names ) );
			$status             = $this->one_of( [ 'publish', 'publish', 'publish', 'private', 'draft' ] );
			$id                 = self::factory()->post->create(
				[
					'post_type'   => 'page',
					'post_title'  => $name,
					'post_name'   => $name,
					'post_status' => $status,
					'post_parent' => $parent,
				]
			);
			$this->names[ $id ] = $name;
			$tree[]             = "{$name} ({$status}) below " . $this->label( $parent );
		}
		$this->denied  = array_values( array_filter( array_keys( $this->names ), fn(): bool => 0 === $this->below( 4 ) ) );
		$this->steps[] = implode( ', ', $tree ) . '. Not allowed: ' . implode( ', ', array_map( [ $this, 'label' ], $this->denied ) ) . ". Limit: {$this->limit}";
	}

	/**
	 * Trashes, restores or moves a random page, or runs the jobs.
	 */
	private function random_step(): void {
		$live    = $this->in_status( false );
		$trashed = $this->in_status( true );
		$user    = 0 === $this->below( 4 ) ? $this->limited : $this->admin;
		$broken  = 0 === $this->below( 3 );
		$step    = $this->below( 10 );
		if ( $step < 4 && [] !== $live ) {
			$this->trash( $this->one_of( $live ), $user, $broken );
		} elseif ( $step < 7 && [] !== $trashed ) {
			$this->restore( $this->one_of( $trashed ), $user, $broken );
		} elseif ( 7 === $step && [] !== $live ) {
			$this->move( $this->one_of( $live ) );
		} elseif ( 8 === $step ) {
			$this->finish_jobs();
		} else {
			$this->watch( 'run the jobs once', 0, $broken, fn() => $this->next_run() );
		}
	}

	/**
	 * Trashes a page.
	 *
	 * @param int  $id     Page ID.
	 * @param int  $user   User ID.
	 * @param bool $broken Whether the request is interrupted.
	 */
	private function trash( int $id, int $user, bool $broken ): void {
		$this->policy = 0 === $this->below( 4 ) ? Settings::POLICY_REPARENT : Settings::POLICY_TRASH_CHILDREN;
		$this->watch( 'trash ' . $this->label( $id ) . " ({$this->policy})", $user, $broken, static fn() => wp_trash_post( $id ), $id );
	}

	/**
	 * Restores a page. If the user may restore everything, also runs the jobs and
	 * checks the pages, unless the jobs are left for a later step.
	 *
	 * @param int  $id     Page ID.
	 * @param int  $user   User ID.
	 * @param bool $broken Whether the request is interrupted.
	 */
	private function restore( int $id, int $user, bool $broken ): void {
		$later  = $broken && 0 === $this->below( 2 );
		$alone  = [] === ( new Queue() )->roots();
		$pages  = $this->pages();
		$closed = $this->trashed_with( $id, $pages );
		$moved  = Markers::tally( Markers::moved_key( $id ) );
		$change = $this->change()['id'];
		$this->watch( 'restore ' . $this->label( $id ), $user, $broken, static fn() => wp_untrash_post( $id ), $id );
		if ( $later || $user !== $this->admin ) {
			return;
		}
		$this->finish_jobs();
		if ( 'trash' === $this->pages()[ $id ][0] ) {
			// An earlier trash of a page above it was still running.
			return;
		}
		$this->check( $id, $pages, $closed );
		if ( $alone ) {
			$this->check_counts( $id, $pages, $closed, $moved, $change );
		}
	}

	/**
	 * Moves a page below another one, or to the top level.
	 *
	 * @param int $id Page ID.
	 */
	private function move( int $id ): void {
		$pages   = $this->pages();
		$targets = array_filter( $this->in_status( false ), fn( int $to ): bool => $to !== $id && ! in_array( $id, $this->above( $to, $pages ), true ) );
		$to      = $this->one_of( [ 0, ...$targets ] );
		$this->watch(
			'move ' . $this->label( $id ) . ' below ' . $this->label( $to ),
			$this->admin,
			false,
			static fn() => wp_update_post(
				[
					'ID'          => $id,
					'post_parent' => $to,
				]
			)
		);
	}

	/**
	 * Runs a callback as a request, and notes which pages it trashed together.
	 *
	 * @param string   $step   Description.
	 * @param int      $user   User ID.
	 * @param bool     $broken Whether the request is interrupted.
	 * @param callable $run    Callback.
	 * @param int      $target Page that the user trashes or restores, or 0 for none.
	 */
	private function watch( string $step, int $user, bool $broken, callable $run, int $target = 0 ): void {
		$old  = $this->pages();
		$jobs = [ $target, ...( new Queue() )->roots() ];
		if ( $user === $this->limited ) {
			$step .= ' as the second user';
		}
		wp_cache_flush();
		Harness::new_request();
		wp_set_current_user( $user );
		if ( $broken ) {
			$step .= $this->interrupt( $run );
		} else {
			$run();
		}
		$this->steps[] = $step;
		$this->release_locks();
		$this->note( $old, $this->pages(), $target, $jobs );
	}

	/**
	 * Runs a callback while one of the plugin's reads fails, or while another plugin
	 * throws an exception.
	 *
	 * @param callable $run Callback.
	 * @return string Description.
	 */
	private function interrupt( callable $run ): string {
		if ( 0 === $this->below( 2 ) ) {
			$this->throws = $this->one_of( [ 'wp_trash_post', 'trashed_post', 'untrash_post', 'untrashed_post' ] );
			$hook         = $this->throws;
			try {
				$run();
			} catch ( RuntimeException $e ) {
				return ', ' . $e->getMessage();
			} finally {
				$this->throws = '';
			}
			return ", {$hook} would throw";
		}
		$nth    = $this->below( 40 );
		$failed = '';
		$fails  = static function ( string $query ) use ( &$nth, &$failed ): bool {
			if ( ! str_starts_with( $query, 'SELECT' ) || '' !== $failed || ! self::by_plugin() || $nth-- > 0 ) {
				return false;
			}
			$failed = $query;
			return true;
		};
		set_error_handler( static fn( int $code, string $message, string $file ): bool => ! str_contains( $file, '/includes/KilnHierarchyGuard/' ), E_WARNING ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Core reads properties of a post that it could not load.
		try {
			Harness::while_failing( $fails, $run );
		} finally {
			restore_error_handler();
		}
		return ", failed query: {$failed}";
	}

	/**
	 * Throws an exception once if a subpage reaches a hook.
	 *
	 * @param string $hook Hook name.
	 * @param int    $id   Page ID.
	 * @throws RuntimeException When this hook is the one that throws.
	 */
	private function maybe_throw( string $hook, int $id ): void {
		if ( $hook === $this->throws && Guard::covers( $id ) ) {
			$this->throws = '';
			throw new RuntimeException( "{$hook} threw" );
		}
	}

	/**
	 * Checks whether the plugin's code runs the current query.
	 *
	 * @return bool
	 */
	private static function by_plugin(): bool {
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Finds the plugin's own queries.
			if ( str_contains( $frame['file'] ?? '', '/includes/KilnHierarchyGuard/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Updates the lists of pages trashed together. A subpage that a job trashes was
	 * trashed with the job's page, and with the trashed pages between them. When it
	 * could be one of several jobs, the closest page is used.
	 *
	 * @param array<int,array{0:string,1:int,2:string}> $old    Result of pages() before the step.
	 * @param array<int,array{0:string,1:int,2:string}> $pages  Result of pages() after the step.
	 * @param int                                       $target Page that the user trashed or restored, or 0.
	 * @param int[]                                     $jobs   IDs of the pages with a job during the step.
	 */
	private function note( array $old, array $pages, int $target, array $jobs ): void {
		foreach ( $pages as $id => $page ) {
			if ( 'trash' !== $page[0] ) {
				unset( $this->with[ $id ] );
			} elseif ( 'trash' !== $old[ $id ][0] ) {
				$this->before[ $id ] = [ $old[ $id ][0], $old[ $id ][2] ];
				$this->with[ $id ]   = [];
				$above               = $id === $target ? [] : array_filter( $this->above( $id, $pages ), static fn( int $page ): bool => 'trash' === $pages[ $page ][0] );
				foreach ( $above as $page_id ) {
					$this->with[ $id ][] = $page_id;
					if ( in_array( $page_id, $jobs, true ) ) {
						break;
					}
				}
			}
		}
	}

	/**
	 * Returns the pages in the Trash that a restore of a page must bring back: those
	 * trashed with it, or with one of these.
	 *
	 * @param int                                       $id    Page ID.
	 * @param array<int,array{0:string,1:int,2:string}> $pages Result of pages().
	 * @return int[]
	 */
	private function trashed_with( int $id, array $pages ): array {
		$back = [ $id ];
		do {
			$more = array_filter( array_keys( $this->with ), fn( int $page ): bool => ! in_array( $page, $back, true ) && [] !== array_intersect( $this->with[ $page ], $back ) );
			$back = array_merge( $back, $more );
		} while ( [] !== $more );
		return array_values( array_diff( $back, [ $id ] ) );
	}

	/**
	 * Checks the pages after a restore.
	 *
	 * @param int                                       $root   ID of the restored page.
	 * @param array<int,array{0:string,1:int,2:string}> $old    Result of pages() before the restore.
	 * @param int[]                                     $closed Result of trashed_with() before the restore.
	 */
	private function check( int $root, array $old, array $closed ): void {
		$pages = $this->pages();
		foreach ( $closed as $id ) {
			$above = $this->trashed_between( $id, $root, $pages );
			if ( 'trash' === $pages[ $id ][0] ) {
				$by_itself = array_diff( $above, $closed );
				$this->assertNotSame( [], $by_itself, $this->message( $this->label( $id ) . ' was trashed with ' . $this->label( $root ) . ' and stays in the Trash' ) );
				// Restoring one of the pages above it brings it back.
				$this->with[ $id ] = array_values( array_unique( array_merge( $this->with[ $id ], $above ) ) );
				continue;
			}
			$this->assertSame( $this->before[ $id ], [ $pages[ $id ][0], $pages[ $id ][2] ], $this->message( $this->label( $id ) . ' has another status or slug' ) );
		}
	}

	/**
	 * Checks the counts of a restore, and that no restored subpage is below a page
	 * in the Trash.
	 *
	 * @param int                                       $root   ID of the restored page.
	 * @param array<int,array{0:string,1:int,2:string}> $old    Result of pages() before the restore.
	 * @param int[]                                     $closed Result of trashed_with() before the restore.
	 * @param int                                       $moved  Number of subpages that were moved when the page was trashed.
	 * @param string                                    $before ID of the change before the restore.
	 */
	private function check_counts( int $root, array $old, array $closed, int $moved, string $before ): void {
		$pages = $this->pages();
		$left  = count( array_filter( $closed, static fn( int $id ): bool => 'trash' === $pages[ $id ][0] ) );
		$back  = array_filter( array_keys( $pages ), static fn( int $id ): bool => $id !== $root && 'trash' === $old[ $id ][0] && 'trash' !== $pages[ $id ][0] );
		foreach ( $back as $id ) {
			$this->assertSame( [], $this->trashed_between( $id, $root, $pages ), $this->message( $this->label( $id ) . ' is live below a page in the Trash' ) );
		}
		$change = $this->change();
		// A restore without subpages adds no change.
		$counts = $change['id'] !== $before ? $change['counts'] : Change_Log::empty_counts();
		$this->assertSame( count( $back ), $counts['restored'], $this->message( 'The number of restored subpages is wrong' ) );
		// Also counts moved subpages that aren't moved back.
		$stay = Markers::tally( Markers::trashed_key( $root ) );
		$this->assertGreaterThanOrEqual( $left, $stay, $this->message( 'A subpage that stays in the Trash has no marker' ) );
		$this->assertContains( $counts['left'], range( $stay, $stay + $moved ), $this->message( "{$stay} subpages stay in the Trash, and {$counts['left']} are counted" ) );
	}

	/**
	 * Returns the ID and counts of the newest change.
	 *
	 * @return array{id:string,counts:array<string,int>}
	 */
	private function change(): array {
		Harness::new_request();
		$change = ( new Change_Log() )->latest( $this->admin );
		return [
			'id'     => (string) ( $change['id'] ?? '' ),
			'counts' => $change['counts'] ?? [],
		];
	}

	/**
	 * Returns the pages in the Trash between a page and the restored page, or all
	 * those above it when it is no longer below the restored page.
	 *
	 * @param int                                       $id    Page ID.
	 * @param int                                       $root  ID of the restored page.
	 * @param array<int,array{0:string,1:int,2:string}> $pages Result of pages().
	 * @return int[]
	 */
	private function trashed_between( int $id, int $root, array $pages ): array {
		$above = $this->above( $id, $pages );
		$place = array_search( $root, $above, true );
		return array_values( array_filter( false === $place ? $above : array_slice( $above, 0, $place ), static fn( int $page ): bool => 'trash' === $pages[ $page ][0] ) );
	}

	/**
	 * Returns the pages above a page, closest first.
	 *
	 * @param int                                       $id    Page ID.
	 * @param array<int,array{0:string,1:int,2:string}> $pages Result of pages().
	 * @return int[]
	 */
	private function above( int $id, array $pages ): array {
		$above = [];
		for ( $parent = $pages[ $id ][1]; $parent > 0; $parent = $pages[ $parent ][1] ) {
			$above[] = $parent;
		}
		return $above;
	}

	/**
	 * Returns the status, parent and slug of each page.
	 *
	 * @return array<int,array{0:string,1:int,2:string}>
	 */
	private function pages(): array {
		global $wpdb;
		$pages = [];
		foreach ( $wpdb->get_results( "SELECT ID, post_status, post_parent, post_name FROM {$wpdb->posts} WHERE ID IN ( " . implode( ', ', array_keys( $this->names ) ) . ' ) ORDER BY ID' ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only integers.
			$pages[ (int) $row->ID ] = [ $row->post_status, (int) $row->post_parent, $row->post_name ];
		}
		return $pages;
	}

	/**
	 * Returns the IDs of the pages that are in the Trash, or of those that are not.
	 *
	 * @param bool $trashed Whether to return the pages in the Trash.
	 * @return int[]
	 */
	private function in_status( bool $trashed ): array {
		return array_keys( array_filter( $this->pages(), static fn( array $page ): bool => ( 'trash' === $page[0] ) === $trashed ) );
	}

	/**
	 * Processes the queue until it is empty.
	 */
	private function finish_jobs(): void {
		$runs = 0;
		while ( [] !== ( new Queue() )->roots() ) {
			$this->assertLessThan( 20, $runs++, $this->message( 'The jobs do not finish' ) );
			$this->watch( 'run the jobs', 0, false, fn() => $this->next_run() );
		}
	}

	/**
	 * Processes the queue once, in a new process.
	 */
	private function next_run(): void {
		( new Processor( new Queue(), new Operations( new Ledger(), new Mover() ), new Change_Log() ) )->handle();
	}

	/**
	 * Lets the locks of an interrupted request expire.
	 */
	private function release_locks(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( Queue::LOCK_PREFIX ) . '%' ) );
		wp_cache_flush();
	}

	/**
	 * Returns a random number that depends only on the seed.
	 *
	 * @param int $limit Upper limit.
	 * @return int A number from 0 up to, but not including, the limit.
	 */
	private function below( int $limit ): int {
		$this->random = ( $this->random * 1103515245 + 12345 ) & 0x7fffffff;
		return ( $this->random >> 12 ) % $limit;
	}

	/**
	 * Returns a random item.
	 *
	 * @param array<int,mixed> $items Items.
	 * @return mixed
	 */
	private function one_of( array $items ) {
		return array_values( $items )[ $this->below( count( $items ) ) ];
	}

	private function label( int $id ): string {
		return $this->names[ $id ] ?? 'the top level';
	}

	/**
	 * Returns the message of a failed assertion.
	 *
	 * @param string $problem What is wrong.
	 * @return string
	 */
	private function message( string $problem ): string {
		return "{$problem}. Seed {$this->seed}:\n- " . implode( "\n- ", $this->steps );
	}
}
