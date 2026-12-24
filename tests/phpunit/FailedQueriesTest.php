<?php
/**
 * Tests that no single failed query makes a trash or restore lose pages.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Batch\Processor;
use KilnHierarchyGuard\Batch\Queue;
use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Redirects\Resolver;
use KilnHierarchyGuard\Root_List;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Trash\Change_Log;
use KilnHierarchyGuard\Trash\Mover;
use KilnHierarchyGuard\Trash\Operations;
use WP_Post;
use WP_UnitTestCase;

/**
 * Repeats each trash, restore and deletion, and lets a different query of the
 * plugin fail each time.
 *
 * @covers \KilnHierarchyGuard\Trash\Trash_Handler
 * @covers \KilnHierarchyGuard\Trash\Operations
 * @covers \KilnHierarchyGuard\Batch\Processor
 */
final class FailedQueriesTest extends WP_UnitTestCase {

	use Trash_Fixtures;

	/**
	 * Page IDs, keyed by slug.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	private int $admin;

	/**
	 * The query that failed, with the plugin's file and line.
	 *
	 * @var string
	 */
	private string $failed = '';

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings::OPTION );
		delete_option( Root_List::OPTION );
		Post_Types::reset();
		Harness::new_request();
		$this->set_permalink_structure( '/%postname%/' );
		add_filter( 'wp_trigger_error_trigger_error', '__return_false' );
		$this->admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
	}

	public function tear_down(): void {
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	/**
	 * Returns the policy, the action, whether the job runs in the background, and
	 * whether the page is at the top level.
	 *
	 * @return array<string,array{0:string,1:string,2:bool,3:bool}>
	 */
	public function runs(): array {
		$runs = [];
		foreach ( [ Settings::POLICY_REPARENT, Settings::POLICY_TRASH_CHILDREN ] as $policy ) {
			foreach ( [ 'trash', 'restore', 'delete' ] as $action ) {
				foreach ( [ 'in the request', 'in the background' ] as $where ) {
					$runs[ "{$policy}, {$action} {$where}" ] = [ $policy, $action, 'in the background' === $where, false ];
				}
			}
		}
		// Only these write to the root list.
		foreach ( [ 'trash', 'restore', 'delete' ] as $action ) {
			$runs[ "reparent, {$action} at the top level" ] = [ Settings::POLICY_REPARENT, $action, false, true ];
		}
		return $runs;
	}

	/**
	 * @dataProvider runs
	 *
	 * @param string $policy     Trash policy.
	 * @param string $action     Action: trash, restore or delete.
	 * @param bool   $background Whether the queries fail in the background job.
	 * @param bool   $top        Whether the page is at the top level.
	 */
	public function test_no_failed_query_loses_a_page( string $policy, string $action, bool $background, bool $top ): void {
		global $wpdb;
		add_filter( 'kiln_hierarchy_guard_trash_policy', static fn(): string => $policy );
		if ( $background ) {
			add_filter( 'kiln_hierarchy_guard_batch_threshold', static fn(): int => 2 );
			add_filter( 'kiln_hierarchy_guard_core_call_threshold', static fn(): int => 1 );
		}
		$this->make_pages( $top );
		wp_set_current_user( $this->admin );
		if ( 'trash' !== $action ) {
			wp_trash_post( $this->ids['about'] );
			$this->finish_jobs();
			wp_set_current_user( $this->admin );
		}
		$before = $this->pages();
		wp_set_current_user( $this->admin );
		$run = fn() => $this->act( $action );
		if ( $background ) {
			$run();
			$run = fn() => $this->next_run();
		}
		$user = $background ? 0 : $this->admin;

		$this->start_request( $user );
		$wpdb->query( 'SAVEPOINT before_run' );
		$this->attempt( 0, $user, $run );
		$healthy = $this->pages();
		$counts  = $this->counts();
		$urls    = $this->urls();
		$this->assertSame( [], ( new Queue() )->roots() );

		$n = 0;
		do {
			$wpdb->query( 'ROLLBACK TO SAVEPOINT before_run' );
			$queries = $this->attempt( ++$n, $user, $run );
			$message = "Query {$n} failed: {$this->failed}";

			$this->assertSame( [], ( new Queue() )->roots(), "The job finishes. {$message}" );
			$this->assert_counted( $before, $healthy, $counts, $action, $message );
			$this->assert_urls_kept( $urls, $message );
			$this->assert_nothing_lost( $healthy, $action, $message );
		} while ( $n <= $queries );
	}

	/**
	 * Creates about / { a, b / deep, c }, below company or at the top level.
	 *
	 * @param bool $top Whether about is at the top level.
	 */
	private function make_pages( bool $top ): void {
		$ids          = [ 'company' => $this->page( 'company' ) ];
		$ids['about'] = $this->page( 'about', $top ? 0 : $ids['company'] );
		$ids['a']     = $this->page( 'a', $ids['about'] );
		$ids['b']     = $this->page( 'b', $ids['about'] );
		$ids['c']     = $this->page( 'c', $ids['about'] );
		$ids['deep']  = $this->page( 'deep', $ids['b'] );
		$this->ids    = $ids;
		( new Ledger() )->record( $ids['about'], ( $top ? '' : 'company/' ) . 'old-about' );
	}

	/**
	 * Trashes, restores or deletes the page.
	 *
	 * @param string $action Action: trash, restore or delete.
	 */
	private function act( string $action ): void {
		$about = $this->ids['about'];
		match ( $action ) {
			'trash'   => wp_trash_post( $about ),
			'restore' => wp_untrash_post( $about ),
			'delete'  => wp_delete_post( $about, true ),
		};
	}

	/**
	 * Runs a callback in a new request while the plugin's nth query fails, and
	 * finishes the jobs with a healthy database.
	 *
	 * @param int      $n    Number of the query that fails, or 0 for none.
	 * @param int      $user ID of the current user.
	 * @param callable $run  Callback.
	 * @return int Number of queries that the plugin made.
	 */
	private function attempt( int $n, int $user, callable $run ): int {
		global $wpdb;
		$this->start_request( $user );
		$this->failed = '';
		$queries      = 0;
		$fails        = function ( string $query ) use ( &$queries, $n ): bool {
			$from = self::plugin_line();
			if ( '' === $from || ++$queries !== $n ) {
				return false;
			}
			$this->failed = "{$query} in {$from}";
			return true;
		};
		// Core reads properties of a post that it could not load.
		set_error_handler( static fn( int $code, string $message, string $file ): bool => ! str_contains( $file, '/includes/KilnHierarchyGuard/' ), E_WARNING ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Restored below.
		try {
			Harness::while_failing( $fails, $run );
		} finally {
			restore_error_handler();
		}
		if ( $this->queue_has_rows() ) {
			wp_cache_flush();
			$this->assertTrue( ( new Queue() )->is_scheduled() || false !== wp_next_scheduled( Queue::WATCHDOG ), "A job that is left is scheduled. Query {$n} failed: {$this->failed}" );
		}
		// The locks have expired.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( Queue::LOCK_PREFIX ) . '%' ) );
		$this->finish_jobs();
		return $queries;
	}

	/**
	 * Returns the file and line of the plugin's code that is running, or an empty
	 * string.
	 *
	 * @return string
	 */
	private static function plugin_line(): string {
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Finds the plugin's own queries.
			if ( str_contains( $frame['file'] ?? '', '/includes/KilnHierarchyGuard/' ) ) {
				return basename( $frame['file'] ) . ':' . $frame['line'];
			}
		}
		return '';
	}

	private function queue_has_rows(): bool {
		return [] !== ( new Queue() )->roots();
	}

	/**
	 * Starts a new request with an empty object cache.
	 *
	 * @param int $user ID of the current user.
	 */
	private function start_request( int $user ): void {
		wp_cache_flush();
		Harness::new_request();
		wp_set_current_user( $user );
	}

	/**
	 * Processes the queue once, in a new process.
	 */
	private function next_run(): void {
		( new Processor( new Queue(), new Operations( new Ledger(), new Mover() ), new Change_Log() ) )->handle();
	}

	/**
	 * Processes the queue until it is empty, at most five times.
	 */
	private function finish_jobs(): void {
		for ( $i = 0; $i < 5; $i++ ) {
			$this->start_request( 0 );
			if ( ! $this->queue_has_rows() ) {
				return;
			}
			$this->next_run();
		}
	}

	/**
	 * Returns the status, parent and slug of the pages that exist, keyed by their
	 * first slug.
	 *
	 * @return array<string,array{0:string,1:int,2:string}>
	 */
	private function pages(): array {
		$this->start_request( 0 );
		$pages = [];
		foreach ( $this->ids as $slug => $id ) {
			$post = get_post( $id );
			if ( null !== $post ) {
				$pages[ $slug ] = [ $post->post_status, (int) $post->post_parent, $post->post_name ];
			}
		}
		return $pages;
	}

	/**
	 * Returns the counts of the last change.
	 *
	 * @return array<string,int>
	 */
	private function counts(): array {
		$this->start_request( 0 );
		return ( new Change_Log() )->latest( $this->admin )['counts'] ?? [];
	}

	/**
	 * Returns the ID of the page that each old URL leads to, or 0.
	 *
	 * @return array<string,int>
	 */
	private function urls(): array {
		$this->start_request( 0 );
		$above = 0 === (int) ( get_post( $this->ids['about'] )->post_parent ?? 0 ) ? '' : 'company/';
		$urls  = [];
		foreach ( [ 'about/a', 'about/b', 'about/b/deep', 'old-about/a', 'old-about/b/deep' ] as $path ) {
			$page          = ( new Resolver( new Ledger() ) )->resolve( 'page', $above . $path );
			$urls[ $path ] = $page instanceof WP_Post ? $page->ID : 0;
		}
		return $urls;
	}

	/**
	 * Checks the counts after a failed query: they are the number of subpages that
	 * changed, and don't differ from the healthy run if the pages don't.
	 *
	 * @param array<string,array{0:string,1:int,2:string}> $before  Result of pages() before the action.
	 * @param array<string,array{0:string,1:int,2:string}> $healthy Result of pages() without a failed query.
	 * @param array<string,int>                            $counts  Result of counts() without a failed query.
	 * @param string                                       $action  Action: trash, restore or delete.
	 * @param string                                       $message Message for a failed assertion.
	 */
	private function assert_counted( array $before, array $healthy, array $counts, string $action, string $message ): void {
		// The counts are in the row of the change, and are repeated from the job if its row can't be deleted.
		if ( ! str_starts_with( $this->failed, 'SELECT' ) && ( str_contains( $this->failed, '_change_' ) || 1 === preg_match( '/^DELETE .*' . Queue::JOB_PREFIX . '/', $this->failed ) ) ) {
			return;
		}
		$found = $this->counts();
		$pages = $this->pages();
		if ( $healthy === $pages ) {
			$this->assertSame( $counts, $found, "The counts are right. {$message}" );
		}
		if ( 'delete' !== $action ) {
			$changed = array_filter( [ 'a', 'b', 'c', 'deep' ], static fn( string $slug ): bool => $before[ $slug ] !== $pages[ $slug ] );
			$this->assertSame( count( $changed ), $found['moved'] + $found['trashed'] + $found['restored'], "Every changed subpage is counted. {$message}" );
		}
	}

	/**
	 * Checks that old URLs still lead to the same pages after a failed read.
	 *
	 * @param array<string,int> $urls    Result of urls() without a failed query.
	 * @param string            $message Message for a failed assertion.
	 */
	private function assert_urls_kept( array $urls, string $message ): void {
		if ( str_starts_with( $this->failed, 'SELECT' ) ) {
			$urls = array_filter( $urls );
			$this->assertSame( $urls, array_intersect_key( $this->urls(), $urls ), "The old URLs work. {$message}" );
		}
	}

	/**
	 * Checks the pages after a failed query. A failed read changes nothing in the
	 * end. After a failed write, a page may be left, if that is counted. Restoring a
	 * trashed page still brings all its subpages back.
	 *
	 * @param array<string,array{0:string,1:int,2:string}> $healthy Result of pages() without a failed query.
	 * @param string                              $action  Action: trash, restore or delete.
	 * @param string                              $message Message for a failed assertion.
	 */
	private function assert_nothing_lost( array $healthy, string $action, string $message ): void {
		if ( ! str_starts_with( $this->failed, 'SELECT' ) && $healthy !== $this->pages() ) {
			$counts = ( new Change_Log() )->latest( $this->admin )['counts'];
			$this->assertGreaterThan( 0, $counts['kept'] + $counts['left'], "A page that is left is counted. {$message}" );
		} else {
			$this->assertSame( $healthy, $this->pages(), $message );
		}
		if ( 'trash' !== $action ) {
			return;
		}
		wp_set_current_user( $this->admin );
		wp_untrash_post( $this->ids['about'] );
		$this->finish_jobs();
		$pages = $this->pages();
		foreach ( [ 'a', 'b', 'c', 'deep' ] as $slug ) {
			$this->assertSame( [ 'publish', $this->ids[ 'deep' === $slug ? 'b' : 'about' ], $slug ], $pages[ $slug ], "Restoring brings {$slug} back. {$message}" );
		}
	}
}
