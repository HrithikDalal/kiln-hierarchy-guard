<?php
/**
 * Tests which subpages come back when a page is restored.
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
use KilnHierarchyGuard\Trash\Markers;
use KilnHierarchyGuard\Trash\Mover;
use KilnHierarchyGuard\Trash\Operations;
use WP_UnitTestCase;

/**
 * Trashes and restores pages with core's functions, with a new request for each.
 *
 * @covers \KilnHierarchyGuard\Trash\Trash_Handler
 * @covers \KilnHierarchyGuard\Trash\Operations
 * @covers \KilnHierarchyGuard\Trash\Markers
 */
final class RestoreRulesTest extends WP_UnitTestCase {

	use Trash_Fixtures;

	/**
	 * Page IDs, keyed by slug.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	private int $admin;

	/**
	 * A user who can't delete some of the pages.
	 *
	 * @var int
	 */
	private int $limited;

	/**
	 * IDs of the pages that this user can't delete.
	 *
	 * @var int[]
	 */
	private array $denied = [];

	private string $policy = Settings::POLICY_TRASH_CHILDREN;

	/**
	 * Number of subpages per step.
	 *
	 * @var int
	 */
	private int $limit = 25;

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings::OPTION );
		delete_option( Root_List::OPTION );
		Post_Types::reset();
		Harness::new_request();
		$this->set_permalink_structure( '/%postname%/' );
		add_filter( 'wp_trigger_error_trigger_error', '__return_false' );
		add_filter( 'kiln_hierarchy_guard_trash_policy', fn(): string => $this->policy );
		add_filter( 'kiln_hierarchy_guard_batch_threshold', fn(): int => $this->limit );
		add_filter( 'kiln_hierarchy_guard_core_call_threshold', fn(): int => $this->limit );
		$this->admin   = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$this->limited = self::factory()->user->create( [ 'role' => 'administrator' ] );
		add_filter(
			'map_meta_cap',
			fn( array $caps, string $cap, int $user, array $args ): array => 'delete_post' === $cap && $user === $this->limited && in_array( (int) ( $args[0] ?? 0 ), $this->denied, true ) ? [ 'do_not_allow' ] : $caps,
			10,
			4
		);

		// company / about / { a, b / deep / deeper, c }.
		$ids           = [ 'company' => $this->page( 'company' ) ];
		$ids['about']  = $this->page( 'about', $ids['company'] );
		$ids['a']      = $this->page( 'a', $ids['about'] );
		$ids['b']      = $this->page( 'b', $ids['about'] );
		$ids['c']      = $this->page( 'c', $ids['about'] );
		$ids['deep']   = $this->page( 'deep', $ids['b'] );
		$ids['deeper'] = $this->page( 'deeper', $ids['deep'] );
		$this->ids     = $ids;
	}

	public function tear_down(): void {
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	/**
	 * Runs a callback in a new request.
	 *
	 * @param callable $run  Callback.
	 * @param int      $user User ID.
	 */
	private function request( callable $run, int $user ): void {
		wp_cache_flush();
		Harness::new_request();
		wp_set_current_user( $user );
		$run();
	}

	/**
	 * Trashes a page and leaves its job in the queue.
	 *
	 * @param int $id Page ID.
	 */
	private function trash( int $id ): void {
		$this->request( static fn() => wp_trash_post( $id ), $this->admin );
	}

	/**
	 * Restores a page and leaves its job in the queue.
	 *
	 * @param int      $id   Page ID.
	 * @param int|null $user User ID, or null for the administrator.
	 */
	private function restore( int $id, ?int $user = null ): void {
		$this->request( static fn() => wp_untrash_post( $id ), $user ?? $this->admin );
	}

	/**
	 * Processes the queue until it is empty.
	 */
	private function finish_jobs(): void {
		$runs = 0;
		while ( [] !== ( new Queue() )->roots() ) {
			$this->assertLessThan( 20, $runs++, 'The jobs finish.' );
			$this->next_run();
		}
	}

	/**
	 * Processes the queue once, in a new process.
	 */
	private function next_run(): void {
		$this->request( static fn() => ( new Processor( new Queue(), new Operations( new Ledger(), new Mover() ), new Change_Log() ) )->handle(), 0 );
	}

	/**
	 * Creates subpages of a page.
	 *
	 * @param int $parent_id Page ID.
	 * @param int $count     Number of subpages.
	 * @return int[]
	 */
	private function subpages( int $parent_id, int $count ): array {
		return array_map( fn( int $n ): int => $this->page( "sub-{$n}", $parent_id ), range( 1, $count ) );
	}

	/**
	 * Returns the slugs of the pages in the Trash.
	 *
	 * @return string[]
	 */
	private function trashed(): array {
		wp_cache_flush();
		return array_keys( array_filter( $this->ids, static fn( int $id ): bool => 'trash' === get_post_status( $id ) ) );
	}

	/**
	 * Counts the pages with a status and without the suffix of the Trash.
	 *
	 * @param int[]  $ids    Page IDs.
	 * @param string $status Post status.
	 * @return int
	 */
	private function count_status( array $ids, string $status ): int {
		wp_cache_flush();
		return count( array_filter( $ids, static fn( int $id ): bool => get_post_status( $id ) === $status && ! str_contains( get_post( $id )->post_name, '__trashed' ) ) );
	}

	/**
	 * Returns the counts of the administrator's last change that aren't 0.
	 *
	 * @return array<string,int>
	 */
	private function counts(): array {
		wp_cache_flush();
		Harness::new_request();
		return array_filter( ( new Change_Log() )->latest( $this->admin )['counts'] ?? [] );
	}

	/**
	 * Returns a filter for Harness::while_failing() that lets one query fail.
	 *
	 * @param string $start Start of the query.
	 * @param string $part  Text that the query contains.
	 * @param int    $times How many queries fail.
	 * @return callable
	 */
	private static function fails( string $start, string $part, int $times = 1 ): callable {
		return static function ( string $query ) use ( $start, $part, &$times ): bool {
			return str_starts_with( $query, $start ) && str_contains( $query, $part ) && $times-- > 0;
		};
	}

	public function test_a_page_trashed_again_during_its_restore_brings_back_every_subpage(): void {
		$root = $this->page( 'root' );
		$mid  = $this->page( 'mid', $root );
		$all  = [ $mid, ...$this->subpages( $mid, 40 ) ];
		$this->trash( $root );
		$this->finish_jobs();
		$this->restore( $root );
		$this->trash( $root );
		$this->finish_jobs();
		$this->assertSame( 0, $this->count_status( $all, 'publish' ), 'Precondition.' );

		$this->restore( $root );
		$this->finish_jobs();

		$this->assertSame( 41, $this->count_status( $all, 'publish' ) );
		$this->assertSame( [ 'restored' => 41 ], $this->counts() );
	}

	public function test_a_page_trashed_again_after_a_partly_permitted_restore_brings_back_every_subpage(): void {
		$this->trash( $this->ids['about'] );
		$this->denied = [ $this->ids['b'] ];
		$this->restore( $this->ids['about'], $this->limited );
		$this->assertSame( [ 'b', 'deep', 'deeper' ], $this->trashed(), 'A page below one that stays in the Trash stays there.' );

		$this->trash( $this->ids['about'] );
		$this->restore( $this->ids['about'] );

		$this->assertSame( [], $this->trashed() );
		$this->assertSame( [ 'restored' => 5 ], $this->counts() );
	}

	public function test_a_page_whose_parent_is_trashed_during_its_restore_comes_back_with_its_subpages(): void {
		$this->trash( $this->ids['about'] );
		$this->limit = 1;
		$this->restore( $this->ids['about'] );
		$this->limit = 25;
		$this->trash( $this->ids['company'] );
		$this->finish_jobs();
		$this->assertSame( array_keys( $this->ids ), $this->trashed(), 'Precondition.' );

		$this->restore( $this->ids['company'] );
		$this->finish_jobs();

		$this->assertSame( [], $this->trashed() );
		$this->assertSame( [ 'restored' => 6 ], $this->counts() );
	}

	public function test_restoring_a_page_that_was_left_brings_back_the_subpages_below_it(): void {
		$this->trash( $this->ids['about'] );
		$this->denied = [ $this->ids['b'], $this->ids['deep'] ];
		$this->restore( $this->ids['about'], $this->limited );
		$this->assertSame( [ 'b', 'deep', 'deeper' ], $this->trashed(), 'Precondition.' );

		$this->restore( $this->ids['b'] );

		$this->assertSame( [], $this->trashed() );
	}

	public function test_a_restore_leaves_a_page_that_was_trashed_with_another_page(): void {
		$left = $this->page( 'left', $this->ids['deeper'] );
		$this->trash( $this->ids['b'] );
		$this->trash( $this->ids['about'] );
		$this->request( fn() => wp_delete_post( $this->ids['b'], true ), $this->admin );
		$this->assertSame( $this->ids['about'], get_post( $this->ids['deep'] )->post_parent, 'Precondition: core moves the subpage up.' );
		$this->denied = [ $left ];
		$this->restore( $this->ids['deeper'], $this->limited );
		$this->assertSame( 'trash', get_post_status( $left ), 'Precondition.' );

		$this->restore( $this->ids['about'] );
		$this->finish_jobs();

		$this->assertSame( [ 'deep' ], $this->trashed() );
		$this->assertSame( 'trash', get_post_status( $left ) );
		$this->assertSame(
			[
				'restored' => 2,
				'left'     => 1,
			],
			$this->counts()
		);

		$this->restore( $this->ids['deep'] );
		$this->finish_jobs();

		$this->assertSame( 'publish', get_post_status( $left ) );
	}

	public function test_the_markers_of_a_subpage_are_saved_with_one_query(): void {
		$parent = $this->ids['deeper'];
		foreach ( range( 1, 5 ) as $level ) {
			$parent = $this->page( "level-{$level}", $parent );
		}
		$queries = 0;
		$count   = static function ( string $query ) use ( &$queries ): string {
			$queries += str_starts_with( $query, 'INSERT INTO' ) && str_contains( $query, Markers::TRASHED_PREFIX ) ? 1 : 0;
			return $query;
		};
		add_filter( 'query', $count );
		$this->trash( $this->ids['about'] );
		remove_filter( 'query', $count );

		$this->assertSame( 10, Markers::tally( Markers::trashed_key( $this->ids['about'] ) ), 'Precondition.' );
		$this->assertSame( 10, $queries );
		$this->assertSame( 1, Markers::tally( Markers::trashed_key( get_post( $parent )->post_parent ) ) );
	}

	public function test_a_subpage_never_gets_the_slug_of_the_trashed_page(): void {
		$this->policy = Settings::POLICY_REPARENT;
		$this->page( 'foo' );
		$root = $this->page( 'foo-2' );
		$sub  = $this->page( 'foo', $root );

		$this->trash( $root );
		$this->assertSame( 'foo-2-2', get_post( $sub )->post_name );
		$this->restore( $root );

		$this->assertSame( 'foo-2', get_post( $root )->post_name );
		$this->assertSame( [ $root, 'foo' ], [ get_post( $sub )->post_parent, get_post( $sub )->post_name ] );
	}

	public function test_a_subpage_above_the_restored_page_is_left_where_it_is(): void {
		$this->policy = Settings::POLICY_REPARENT;
		$this->trash( $this->ids['about'] );
		$this->request(
			fn() => wp_update_post(
				[
					'ID'          => $this->ids['about'],
					'post_parent' => $this->ids['deep'],
				]
			),
			$this->admin
		);

		$this->restore( $this->ids['about'] );

		$this->assertSame( [ $this->ids['company'], $this->ids['b'], $this->ids['deep'] ], array_map( static fn( int $id ): int => get_post( $id )->post_parent, [ $this->ids['b'], $this->ids['deep'], $this->ids['about'] ] ) );
		$this->assertSame(
			[
				'moved' => 2,
				'left'  => 1,
			],
			$this->counts()
		);
	}

	public function test_subpages_that_are_not_moved_back_before_the_page_is_trashed_again_are_counted(): void {
		$editor       = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$this->policy = Settings::POLICY_REPARENT;
		$this->trash( $this->ids['about'] );
		$this->limit = 1;
		$this->restore( $this->ids['about'] );
		$this->assertSame( [ 'moved' => 1 ], $this->counts(), 'Precondition.' );

		$this->limit  = 25;
		$this->policy = Settings::POLICY_TRASH_CHILDREN;
		$this->request( fn() => wp_trash_post( $this->ids['company'] ), $editor );
		$this->finish_jobs();

		$this->assertSame(
			[
				'moved' => 1,
				'left'  => 2,
			],
			$this->counts()
		);
	}

	public function test_a_page_restored_during_a_trash_keeps_its_subpages(): void {
		$this->limit = 2;
		$this->trash( $this->ids['about'] );
		$this->assertSame( [ 'about', 'a', 'b' ], $this->trashed(), 'Precondition.' );

		$this->restore( $this->ids['b'] );
		$this->finish_jobs();

		$this->assertSame( [ 'about', 'a', 'c' ], $this->trashed() );
	}

	public function test_a_failed_read_does_not_change_the_counts_of_a_restore(): void {
		$all  = $this->subpages( $this->page( 'root' ), 20 );
		$root = get_post( $all[0] )->post_parent;
		$this->trash( $root );

		Harness::while_failing( self::fails( 'SELECT post_status FROM', "ID = {$all[19]}" ), fn() => $this->restore( $root ) );
		$this->finish_jobs();

		$this->assertSame( 20, $this->count_status( $all, 'publish' ) );
		$this->assertSame( [ 'restored' => 20 ], $this->counts() );
	}

	public function test_a_failed_read_does_not_change_the_counts_of_moved_subpages(): void {
		$this->policy = Settings::POLICY_REPARENT;
		$this->trash( $this->ids['about'] );
		$this->assertSame( [ 'moved' => 3 ], $this->counts(), 'Precondition.' );

		Harness::while_failing( self::fails( 'SELECT meta_id, post_id, meta_value FROM', "guard_trashed_{$this->ids['about']}'" ), fn() => $this->restore( $this->ids['about'] ) );
		$this->finish_jobs();

		$this->assertSame( [ 'moved' => 3 ], $this->counts() );
	}

	public function test_a_restore_whose_update_fails_keeps_the_status_and_slug_for_the_next_one(): void {
		$this->trash( $this->ids['about'] );
		Harness::while_failing( self::fails( 'UPDATE', "`ID` = {$this->ids['a']}" ), fn() => $this->restore( $this->ids['about'] ) );
		$this->finish_jobs();
		$this->assertSame( [ 'a' ], $this->trashed(), 'Precondition.' );
		$this->assertSame(
			[
				'restored' => 4,
				'left'     => 1,
			],
			$this->counts()
		);

		$this->trash( $this->ids['about'] );
		$this->restore( $this->ids['about'] );

		$this->assertSame( [ 'publish', 'a' ], [ get_post( $this->ids['a'] )->post_status, get_post( $this->ids['a'] )->post_name ] );
	}

	public function test_a_trash_whose_update_fails_leaves_the_slug(): void {
		$fails = fn( string $query ): bool => str_starts_with( $query, 'UPDATE' ) && str_contains( $query, "`post_status` = 'trash'" ) && str_contains( $query, "`ID` = {$this->ids['a']}" );
		Harness::while_failing( $fails, fn() => $this->trash( $this->ids['about'] ) );
		$this->finish_jobs();

		$this->assertSame( [ 'publish', 'a' ], [ get_post( $this->ids['a'] )->post_status, get_post( $this->ids['a'] )->post_name ] );
		$this->assertSame(
			[
				'trashed' => 4,
				'kept'    => 1,
			],
			$this->counts()
		);
	}

	public function test_a_draft_without_a_slug_comes_back_without_one(): void {
		$draft = $this->page( '', $this->ids['about'], 'draft' );
		$this->assertSame( '', get_post( $draft )->post_name, 'Precondition.' );

		$this->trash( $this->ids['about'] );
		$this->restore( $this->ids['about'] );

		$this->assertSame( [ 'draft', '' ], [ get_post( $draft )->post_status, get_post( $draft )->post_name ] );
	}

	public function test_an_outage_never_turns_a_page_into_a_draft_or_leaves_the_suffix_of_the_trash(): void {
		global $wpdb;
		$this->trash( $this->ids['about'] );
		$wpdb->query( 'SAVEPOINT trashed' );
		$healthy = $wpdb->num_queries;
		$this->restore( $this->ids['about'] );
		$healthy = $wpdb->num_queries - $healthy;

		for ( $first = 1; $first <= $healthy; $first++ ) {
			$wpdb->query( 'ROLLBACK TO SAVEPOINT trashed' );
			$seen  = 0;
			$fails = static function () use ( &$seen, $first ): bool {
				++$seen;
				return $seen >= $first && $seen < $first + 4;
			};
			set_error_handler( static fn( int $code, string $message, string $file ): bool => ! str_contains( $file, '/includes/KilnHierarchyGuard/' ), E_WARNING ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Core reads properties of a post that it could not load.
			try {
				Harness::while_failing( $fails, fn() => $this->restore( $this->ids['about'] ) );
			} finally {
				restore_error_handler();
			}
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( Queue::LOCK_PREFIX ) . '%' ) );
			$this->finish_jobs();
			$this->trash( $this->ids['about'] );
			$this->restore( $this->ids['about'] );
			$this->finish_jobs();
			wp_cache_flush();
			foreach ( [ 'a', 'b', 'c', 'deep', 'deeper' ] as $slug ) {
				$post = get_post( $this->ids[ $slug ] );
				$this->assertSame( [ 'publish', $slug ], [ $post->post_status, $post->post_name ], "Queries {$first} to " . ( $first + 3 ) . ' failed.' );
			}
		}
	}

	public function test_a_plugin_option_that_cannot_be_saved_does_not_hold_up_the_subpages(): void {
		$this->policy = Settings::POLICY_REPARENT;
		$root         = $this->page( 'root' );
		$all          = $this->subpages( $root, 10 );
		$fails        = static fn( string $query ): bool => ! str_starts_with( $query, 'SELECT' ) && str_contains( $query, "'" . Root_List::OPTION . "'" );

		Harness::while_failing( $fails, fn() => $this->trash( $root ) );

		wp_cache_flush();
		$this->assertSame( array_fill( 0, 10, 0 ), array_map( static fn( int $id ): int => get_post( $id )->post_parent, $all ) );
		$this->finish_jobs();
		$this->assertSame( [ 'moved' => 10 ], $this->counts() );
		$this->assertSame( $all[0], ( new Resolver( new Ledger() ) )->resolve( 'page', 'root/sub-1' )->ID, 'The old URL is recorded once the option can be saved.' );
	}

	public function test_a_subpage_whose_parent_cannot_be_read_is_not_reported_as_moved(): void {
		global $wpdb;
		$this->policy = Settings::POLICY_REPARENT;
		$root         = $this->page( 'root' );
		$sub          = $this->page( 'sub', $root );
		$told         = [];
		add_action(
			'kiln_hierarchy_guard_children_reparented',
			static function ( array $ids ) use ( &$told ): void {
				$told = array_merge( $told, $ids );
			}
		);
		// Another request moves the subpage after it was read.
		add_filter(
			'wp_unique_post_slug',
			function ( string $slug, int $id ) use ( $wpdb, $sub ): string {
				if ( $id === $sub ) {
					$wpdb->update( $wpdb->posts, [ 'post_parent' => $this->ids['company'] ], [ 'ID' => $sub ] );
				}
				return $slug;
			},
			10,
			2
		);

		Harness::while_failing( self::fails( 'SELECT post_parent', "ID = {$sub}", 2 ), fn() => $this->trash( $root ) );

		$this->assertSame( [], $told );
		$this->finish_jobs();
		$this->assertSame( [], $told );
		$this->assertSame( $this->ids['company'], get_post( $sub )->post_parent );
	}

	public function test_a_failed_count_does_not_skip_the_limit_for_large_trees(): void {
		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 3 );

		Harness::while_failing( self::fails( 'SELECT ID FROM', 'post_parent IN' ), fn() => $this->trash( $this->ids['about'] ) );
		$this->finish_jobs();

		$this->assertSame( [ 'about' ], $this->trashed(), 'The subpages of a tree over the limit move up instead.' );
	}

	public function test_a_deep_tree_does_not_need_a_status_query_per_level_and_page(): void {
		$parent = $this->ids['deeper'];
		for ( $level = 0; $level < 12; $level++ ) {
			$parent = $this->page( "level-{$level}", $parent );
		}
		$this->trash( $this->ids['about'] );
		$queries = 0;
		add_filter(
			'query',
			static function ( string $query ) use ( &$queries ): string {
				$queries += str_starts_with( $query, 'SELECT post_status' ) ? 1 : 0;
				return $query;
			}
		);

		$this->restore( $this->ids['about'] );

		$this->assertSame( [], $this->trashed() );
		$this->assertLessThan( 60, $queries, 'Restores 17 subpages.' );
	}

	public function test_a_failed_read_before_a_trash_does_not_lose_old_urls(): void {
		$this->policy = Settings::POLICY_REPARENT;
		( new Ledger() )->record( $this->ids['about'], 'company/old-about' );
		$trashed = did_action( 'trashed_post' );
		$fails   = fn( string $query ): bool => str_starts_with( $query, 'SELECT' ) && str_contains( $query, 'postmeta' ) && str_contains( $query, 'meta_value' ) && str_contains( $query, (string) $this->ids['about'] ) && did_action( 'trashed_post' ) === $trashed;

		Harness::while_failing( $fails, fn() => $this->trash( $this->ids['about'] ) );
		$this->finish_jobs();

		$this->assertSame( $this->ids['a'], ( new Resolver( new Ledger() ) )->resolve( 'page', 'company/old-about/a' )->ID ?? 0 );
	}
}
