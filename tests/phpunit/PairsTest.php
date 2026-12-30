<?php
/**
 * Tests for the pairs of old and new URLs.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Admin\Notices;
use KilnHierarchyGuard\Batch\Queue;
use KilnHierarchyGuard\Export\Csv;
use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Read_Failed;
use KilnHierarchyGuard\Redirects\Batch_Resolver;
use KilnHierarchyGuard\Redirects\Pairs;
use KilnHierarchyGuard\Redirects\Pairs_Blocks;
use KilnHierarchyGuard\Redirects\Providers;
use KilnHierarchyGuard\Redirects\Records;
use KilnHierarchyGuard\Redirects\Resolver;
use KilnHierarchyGuard\Redirects\Server;
use KilnHierarchyGuard\Root_List;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Trash\Change_Log;
use KilnHierarchyGuard\Trash\Markers;
use KilnHierarchyGuard\Trash\Trash_Handler;
use WP_Post;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Redirects\Pairs
 */
final class PairsTest extends WP_UnitTestCase {

	use Trash_Fixtures;

	/**
	 * Page IDs, keyed by slug.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	private int $admin;

	private Pairs $pairs;

	private Change_Log $log;

	/**
	 * Rewrite rules before the test.
	 *
	 * @var array<string,string>
	 */
	private array $rules_top;

	public function set_up(): void {
		global $wp_rewrite;
		parent::set_up();
		$this->rules_top = $wp_rewrite->extra_rules_top;
		delete_option( Settings::OPTION );
		delete_option( Root_List::OPTION );
		delete_option( Root_List::TARGETS );
		Post_Types::reset();
		Harness::new_request();
		$this->set_permalink_structure( '/%postname%/' );
		$this->admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin );
		$this->pairs = new Pairs();
		$this->log   = new Change_Log();
		$this->ids   = $this->make_tree();
	}

	public function tear_down(): void {
		global $wp_rewrite;
		// Flushed rules of a post type remain after it is unregistered.
		$wp_rewrite->extra_rules_top = $this->rules_top;
		$this->set_permalink_structure( '' );
		// WP_UnitTestCase doesn't unregister post types.
		unregister_post_type( 'hg_docs' );
		parent::tear_down();
	}

	/**
	 * Returns the pairs as "old -> new" lines.
	 *
	 * @param array<string,mixed> $collected Collected pairs.
	 * @return array<int,string> Lines.
	 */
	private function lines( array $collected ): array {
		return array_map( static fn( array $pair ): string => $pair['old'] . ' -> ' . $pair['new'], $this->pairs->page( $collected, 1, 100 )['pairs'] );
	}

	/**
	 * Asserts that the resolver finds the listed page for each old path.
	 *
	 * @param array<string,mixed> $collected Collected pairs.
	 */
	private function assert_the_resolver_agrees( array $collected ): void {
		$resolver = new Resolver( new Ledger() );
		foreach ( $collected['pairs'] as $pair ) {
			$target = $resolver->resolve( (string) $collected['post_type'], $pair['old'] );
			$this->assertSame( $pair['id'], $target ? (int) $target->ID : 0, $pair['old'] );
		}
	}

	/**
	 * Returns the pairs of the administrator's latest change.
	 *
	 * @return array<string,mixed>
	 */
	private function last_change(): array {
		return $this->pairs->collect_change( $this->log->latest( $this->admin ) );
	}

	/**
	 * Saves a page and returns the recorded change.
	 *
	 * @param int                 $post_id Page ID.
	 * @param array<string,mixed> $fields  Fields to save.
	 * @return array<string,mixed>
	 */
	private function save( int $post_id, array $fields ): array {
		Harness::new_request();
		wp_update_post( array_merge( [ 'ID' => $post_id ], $fields ) );
		$change = $this->log->latest( $this->admin );
		$this->assertIsArray( $change, 'The save recorded a change.' );
		$this->assertSame( 'save', $change['action'] );
		return $change;
	}

	/**
	 * Renames a page and returns the recorded change.
	 *
	 * @param int    $post_id Page ID.
	 * @param string $slug    New slug.
	 * @return array<string,mixed>
	 */
	private function rename( int $post_id, string $slug ): array {
		return $this->save( $post_id, [ 'post_name' => $slug ] );
	}

	/**
	 * The two queries for subpages: the IDs, and the rows in order.
	 *
	 * @return array<string,array{0:callable}>
	 */
	public static function children_reads(): array {
		return [
			'their IDs'  => [ static fn( string $query ): bool => str_starts_with( $query, 'SELECT ID FROM ' ) && str_contains( $query, 'WHERE post_parent IN (' ) ],
			'their rows' => [ static fn( string $query ): bool => str_starts_with( $query, 'SELECT ID, post_parent, post_name, post_status FROM ' ) && str_contains( $query, 'ORDER BY menu_order' ) && ! str_contains( $query, 'post_type' ) ],
		];
	}

	/**
	 * @dataProvider children_reads
	 *
	 * @param callable $read Checks whether a query should fail.
	 */
	public function test_a_list_whose_read_of_the_subpages_fails_is_neither_built_nor_kept( callable $read ): void {
		$change = $this->rename( $this->ids['about'], 'about-us' );
		wp_cache_flush();

		$thrown = false;
		try {
			Harness::while_failing( $read, fn(): array => $this->pairs->collect_change( $change ) );
		} catch ( Read_Failed ) {
			$thrown = true;
		}

		$this->assertTrue( $thrown, 'Not a list that leaves its subpages out.' );
		$this->assertSame(
			[
				'/company/about/ -> /company/about-us/',
				'/company/about/history/ -> /company/about-us/history/',
				'/company/about/team/ -> /company/about-us/team/',
				'/company/about/team/leadership/ -> /company/about-us/team/leadership/',
			],
			$this->lines( $this->pairs->collect_change( $change ) ),
			'The next request builds the list again: nothing was kept.'
		);
	}

	public function test_a_trash_lists_the_moved_subpages_under_the_old_path(): void {
		wp_trash_post( $this->ids['about'] );
		$collected = $this->last_change();

		$this->assertSame(
			[
				'/company/about/history/ -> /company/history/',
				'/company/about/team/ -> /company/team/',
				'/company/about/team/leadership/ -> /company/team/leadership/',
			],
			$this->lines( $collected )
		);
		$this->assertSame(
			[
				[
					'old'    => '/company/about/',
					'reason' => 'trash',
				],
			],
			$this->pairs->page( $collected, 1, 20 )['unresolved'],
			'The trashed page itself has no target.'
		);
		$this->assertFalse( $collected['capped'], 'While the page is in the Trash, the list is complete.' );
		$this->assertFalse( $collected['gone'] );
	}

	public function test_a_subpage_renamed_on_the_move_is_listed_at_its_old_slug(): void {
		$this->page( 'team', $this->ids['company'] );

		wp_trash_post( $this->ids['about'] );

		$this->assertContains( '/company/about/team/ -> /company/team-2/', $this->lines( $this->last_change() ) );
	}

	public function test_once_every_root_is_deleted_for_good_nothing_is_listed(): void {
		wp_trash_post( $this->ids['about'] );
		$change = $this->log->latest( $this->admin );
		wp_delete_post( $this->ids['about'], true );

		$collected = $this->pairs->collect_change( $change );

		$this->assertTrue( $collected['gone'], 'Its moved markers went with it, so there is no list.' );
		$this->assertSame( [], $collected['pairs'] );
		$this->assertSame( [], $collected['unresolved'] );
		$this->assertFalse( $collected['capped'] );
		$this->assertNull( ( new Notices( $this->log, new Queue(), new Pairs(), new Providers() ) )->urls_notice( $change ), 'No notice offers it.' );
		$this->assertSame( $this->ids['team'], ( new Resolver( new Ledger() ) )->resolve( 'page', 'company/about/team' )->ID, 'The built-in redirects still serve the old URLs.' );
	}

	public function test_one_parent_deleted_for_good_among_others_in_the_trash_makes_the_list_gone(): void {
		$sibling = $this->page( 'careers', $this->ids['company'] );
		$this->page( 'jobs', $sibling );
		// Trash both pages in the same request, so that they are one change.
		wp_trash_post( $this->ids['about'] );
		wp_trash_post( $sibling );
		$change = $this->log->latest( $this->admin );

		$collected = $this->pairs->collect_change( $change );
		$this->assertFalse( $collected['capped'], 'While both are in the Trash, the list is complete.' );
		$this->assertFalse( $collected['gone'] );
		$this->assertSame(
			[
				'/company/about/history/ -> /company/history/',
				'/company/about/team/ -> /company/team/',
				'/company/about/team/leadership/ -> /company/team/leadership/',
				'/company/careers/jobs/ -> /company/jobs/',
			],
			$this->lines( $collected )
		);

		wp_delete_post( $this->ids['about'], true );
		$collected = $this->pairs->collect_change( $change );

		$this->assertTrue( $collected['gone'], 'About had redirects to list, and they are gone with it.' );
		$this->assertSame( [], $collected['pairs'], 'Careers, still in the Trash, lists nothing either.' );
		$this->assertSame( [], $collected['unresolved'] );
		$this->assertFalse( $collected['capped'] );
		$this->assertNull( ( new Notices( $this->log, new Queue(), new Pairs(), new Providers() ) )->urls_notice( $change ), 'No notice offers it.' );
		$this->assertSame( $this->ids['team'], ( new Resolver( new Ledger() ) )->resolve( 'page', 'company/about/team' )->ID, 'The built-in redirects still serve the old URLs.' );
	}

	public function test_a_parent_deleted_for_good_beside_one_restored_makes_the_list_gone(): void {
		$sibling = $this->page( 'careers', $this->ids['company'] );
		$this->page( 'jobs', $sibling );
		wp_trash_post( $this->ids['about'] );
		wp_trash_post( $sibling );
		$change = $this->log->latest( $this->admin );

		Harness::new_request();
		wp_untrash_post( $sibling );
		Harness::new_request();
		wp_delete_post( $this->ids['about'], true );
		$collected = $this->pairs->collect_change( $change );

		$this->assertTrue( $collected['gone'] );
		$this->assertSame( [], $collected['pairs'] );
		$this->assertFalse( $collected['capped'] );
	}

	public function test_a_parent_deleted_for_good_that_moved_nothing_leaves_the_others_listed(): void {
		// Page p has no subpages to move, because its only subpage is in the same bulk action.
		$p   = $this->page( 'p', $this->ids['company'] );
		$c   = $this->page( 'c', $p );
		$ids = [ $this->ids['about'], $p, $c ];
		$this->start_core_bulk( 'trash', $ids );
		foreach ( $ids as $id ) {
			wp_trash_post( $id );
		}
		$this->end_core_bulk();
		$change = $this->log->latest( $this->admin );
		$this->assertSame( Settings::POLICY_REPARENT, $change['roots'][ $p ]['policy'], 'Precondition.' );
		$this->assertSame( 'company/p', $change['roots'][ $p ]['path'], 'Precondition.' );
		$this->assertSame( 0, $change['roots'][ $p ]['counts']['moved'], 'Precondition: p moved nothing.' );
		$before = $this->pairs->collect_change( $change );

		wp_delete_post( $p, true );
		$collected = $this->pairs->collect_change( $change );

		$this->assertFalse( $collected['gone'], 'P had no redirect to list.' );
		$this->assertFalse( $collected['capped'], 'The list is complete.' );
		$this->assertSame(
			[
				'/company/about/history/ -> /company/history/',
				'/company/about/team/ -> /company/team/',
				'/company/about/team/leadership/ -> /company/team/leadership/',
			],
			$this->lines( $collected )
		);
		$this->assertSame( $this->lines( $before ), $this->lines( $collected ), 'The same list as before the delete.' );
		$this->assert_the_resolver_agrees( $collected );
	}

	public function test_once_the_page_a_save_moved_is_deleted_for_good_the_list_is_gone(): void {
		$careers = $this->page( 'careers', $this->ids['company'] );
		$this->page( 'jobs', $careers );
		$change = $this->rename( $careers, 'join-us' );
		$this->assertSame( [ '/company/careers/ -> /company/join-us/', '/company/careers/jobs/ -> /company/join-us/jobs/' ], $this->lines( $this->pairs->collect_change( $change ) ), 'Precondition.' );

		// Another administrator's action isn't recorded as a change of this one.
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		Harness::new_request();
		wp_trash_post( $careers );
		Harness::new_request();
		wp_delete_post( $careers, true );
		wp_set_current_user( $this->admin );
		$this->assertSame( $change['id'], $this->log->latest( $this->admin )['id'], 'Precondition: the save is still the admin\'s latest change.' );

		$collected = $this->pairs->collect_change( $change );

		$this->assertTrue( $collected['gone'] );
		$this->assertSame( [], $collected['pairs'] );
		$this->assertFalse( $collected['capped'] );
	}

	/**
	 * Returns the block for trashing About with its subpages moved up.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function blocks_of_about_s_trash(): array {
		return [
			[
				'old'      => 'company/about',
				'head'     => 0,
				'reason'   => 'trash',
				'base'     => 'company',
				'from'     => 0,
				'children' => [
					[
						'id'      => $this->ids['history'],
						'parent'  => $this->ids['company'],
						'segment' => 'history',
						'slug'    => 'history',
						'status'  => 'publish',
					],
					[
						'id'      => $this->ids['team'],
						'parent'  => $this->ids['company'],
						'segment' => 'team',
						'slug'    => 'team',
						'status'  => 'publish',
					],
				],
				'capped'   => false,
			],
		];
	}

	public function test_pages_whose_url_another_plugin_keeps_are_not_listed(): void {
		$kept = [ $this->ids['about'], $this->ids['team'] ];
		$urls = array_combine( $kept, array_map( 'get_permalink', $kept ) );
		add_filter( 'page_link', static fn( string $url, int $id ): string => $urls[ $id ] ?? $url, 10, 2 );

		$change    = $this->save( $this->ids['about'], [ 'post_name' => 'about-us' ] );
		$collected = $this->pairs->collect_change( $change );

		$olds = array_column( $collected['pairs'], 'id' );
		$this->assertNotContains( $this->ids['about'], $olds );
		$this->assertNotContains( $this->ids['team'], $olds );
		$this->assertContains( $this->ids['history'], $olds, 'Its URL did change.' );
		$this->assertSame( [], $collected['unresolved'], 'The kept URL still works.' );
		$this->assertSame( count( $collected['pairs'] ), $this->pairs->count( $collected )['count'] );
		foreach ( $this->pairs->all( $collected ) as $row ) {
			$this->assertNotSame( $row['old'], $row['new'] );
		}
	}

	public function test_a_kept_url_that_the_user_sends_elsewhere_is_listed(): void {
		$url = get_permalink( $this->ids['history'] );
		add_filter( 'page_link', fn( string $link, int $id ): string => $id === $this->ids['history'] ? $url : $link, 10, 2 );
		$change = $this->save( $this->ids['history'], [ 'post_name' => 'our-history' ] );
		$this->assertSame( [], $this->lines( $this->pairs->collect_change( $change ) ) );

		$this->send_to_url( 'company/about/history', 'https://elsewhere.test/h/' );
		$this->assertSame( [ '/company/about/history/ -> https://elsewhere.test/h/' ], $this->lines( $this->pairs->collect_change( $change ) ) );
	}

	public function test_a_restored_page_needs_no_redirects(): void {
		wp_trash_post( $this->ids['about'] );
		$change = $this->log->latest( $this->admin );
		$this->assertSame(
			[
				'/company/about/history/ -> /company/history/',
				'/company/about/team/ -> /company/team/',
				'/company/about/team/leadership/ -> /company/team/leadership/',
			],
			$this->lines( $this->pairs->collect_change( $change ) ),
			'While the page is in the Trash, its moved subpages are listed.'
		);
		$this->assertSame( $this->blocks_of_about_s_trash(), Pairs_Blocks::change_blocks( $change ), 'From one block.' );
		wp_untrash_post( $this->ids['about'] );

		$this->assertSame( [], Pairs_Blocks::change_blocks( $change ) );
	}

	public function test_every_reason_an_old_url_has_no_new_one_is_listed(): void {
		$declared = [];
		foreach ( ( new \ReflectionClass( Pairs::class ) )->getConstants() as $name => $value ) {
			if ( str_starts_with( $name, 'REASON_' ) ) {
				$declared[] = $value;
			}
		}
		$this->assertSame( [ 'in_use', 'unpublished', 'trash', 'none' ], $declared, 'The codes the scripts word.' );
	}

	public function test_a_saved_page_s_old_url_whose_newest_holder_sits_under_the_trash_is_listed_as_in_the_trash(): void {
		$change = $this->rename( $this->ids['about'], 'about-us' );
		$hidden = $this->page( 'hidden' );
		$newer  = $this->page( 'newer', $hidden );
		( new Ledger() )->record( $newer, 'company/about' );
		$collected = $this->pairs->collect_change( $change );
		$this->assertSame(
			[
				'lines'      => [ '/company/about/ -> /hidden/newer/' ],
				'unresolved' => [],
			],
			[
				'lines'      => $this->lines( $collected ),
				'unresolved' => $this->pairs->page( $collected, 1, 20 )['unresolved'],
			],
			'With its newest holder live, the old URL leads to that page, and the list says so.'
		);

		$this->trash_raw( $hidden );

		$this->assertSame(
			[
				[
					'old'    => '/company/about/',
					'reason' => 'trash',
				],
			],
			$this->pairs->page( $this->pairs->collect_change( $change ), 1, 20 )['unresolved'],
			'The resolver passes over the holder under the Trash and leads the old URL nowhere.'
		);
	}

	public function test_an_old_subpage_url_with_its_own_record_is_listed_though_the_old_url_above_it_leads_elsewhere(): void {
		$this->rename( $this->ids['team'], 'crew' );
		$this->rename( $this->ids['about'], 'about-x' );
		$this->rename( $this->ids['company'], 'old-co' );
		$x     = $this->page( 'x' );
		$about = $this->page( 'about', $x );
		// Team has the record for company/about/team, and the old About for company/about.
		$this->save(
			$this->ids['team'],
			[
				'post_parent' => $about,
				'post_name'   => 'team',
			]
		);
		$this->rename( $x, 'company' );
		$this->rename( $x, 'corp' );

		$collected = $this->last_change();

		$this->assertSame(
			[
				'/company/ -> /corp/',
				'/company/about/team/ -> /corp/about/team/',
				'/company/about/team/leadership/ -> /corp/about/team/leadership/',
			],
			$this->lines( $collected ),
			'/company/about/ leads to the old About, but Team holds /company/about/team/, a longer prefix, which the server reads first.'
		);
		$this->assert_the_resolver_agrees( $collected );
	}

	public function test_an_old_subpage_url_with_its_own_record_is_listed_though_another_page_took_the_block_s_own_old_url(): void {
		$this->rename( $this->ids['team'], 'crew' );
		$this->rename( $this->ids['about'], 'about-x' );
		$this->rename( $this->ids['company'], 'old-co' );
		$x     = $this->page( 'x' );
		$about = $this->page( 'about', $x );
		$this->save(
			$this->ids['team'],
			[
				'post_parent' => $about,
				'post_name'   => 'team',
			]
		);
		$this->rename( $x, 'company' );
		$change = $this->rename( $x, 'corp' );
		// Another page takes /company/ and is then renamed.
		$this->rename( $this->page( 'company' ), 'company2' );

		$collected = $this->pairs->collect_change( $change );

		$this->assertSame(
			[
				'/company/ -> /company2/',
				'/company/about/team/ -> /corp/about/team/',
				'/company/about/team/leadership/ -> /corp/about/team/leadership/',
			],
			$this->lines( $collected ),
			'/company/ leads to the other page now, as listed, but Team holds /company/about/team/, a longer prefix, which the server reads first.'
		);
		$this->assertSame( [], $this->pairs->page( $collected, 1, 20 )['unresolved'] );
		$this->assert_the_resolver_agrees( $collected );
	}

	public function test_an_old_subpage_url_another_page_s_record_sends_to_a_url_is_listed_with_that_url(): void {
		$change = $this->rename( $this->ids['about'], 'about-us' );
		// Other pages take both old paths and are then renamed.
		$taker = $this->page( 'about', $this->ids['company'] );
		$team2 = $this->page( 'team', $taker );
		$this->rename( $team2, 'team2' );
		$this->rename( $taker, 'about-y' );
		$records = new Records( new Ledger() );
		$this->assertTrue( $records->save( Records::id( $team2, 'page', 'company/about/team' ), 'https://example.org/x/', null ), 'An administrator sends the record to a URL.' );

		$collected = $this->pairs->collect_change( $change );
		$served    = [];
		foreach ( [ 'company/about', 'company/about/history', 'company/about/team', 'company/about/team/leadership' ] as $old ) {
			$served[ $old ] = $this->target_on_request( $old )['url'] ?? '';
		}

		$this->assertSame(
			[
				'/company/about/ -> /company/about-y/',
				'/company/about/team/ -> https://example.org/x/',
			],
			$this->lines( $collected ),
			'The block\'s own old URL leads to the page that took it, and the server sends the subpage\'s old URL to the URL the other record holds.'
		);
		$this->assertSame( [], $this->pairs->page( $collected, 1, 20 )['unresolved'] );
		$this->assertSame(
			[
				'company/about'                 => home_url( '/company/about-y/' ),
				'company/about/history'         => '',
				'company/about/team'            => 'https://example.org/x/',
				'company/about/team/leadership' => '',
			],
			$served,
			'What the server sends for each old URL of the block.'
		);
	}

	public function test_a_saved_page_s_old_url_another_page_s_record_sends_to_a_url_is_listed_with_that_url(): void {
		$change = $this->rename( $this->ids['about'], 'about-us' );
		// Another page takes the old path, is renamed, and gets a custom redirect URL.
		$taker = $this->page( 'about', $this->ids['company'] );
		$this->rename( $taker, 'about-y' );
		$records = new Records( new Ledger() );
		$this->assertTrue( $records->save( Records::id( $taker, 'page', 'company/about' ), 'https://example.org/y/', null ) );

		$collected = $this->pairs->collect_change( $change );

		$this->assertSame( [ '/company/about/ -> https://example.org/y/' ], $this->lines( $collected ), 'The server sends the old URL to the URL the other record holds.' );
		$this->assertSame( [], $this->pairs->page( $collected, 1, 20 )['unresolved'] );
		$this->assertSame( 'https://example.org/y/', $this->target_on_request( 'company/about' )['url'] ?? '' );
	}

	/**
	 * Adds a custom redirect URL to the record of an old path.
	 *
	 * @param string $path Normalized path.
	 * @param string $url  Redirect URL.
	 */
	private function send_to_url( string $path, string $url ): void {
		$holder = ( new Ledger() )->find( 'page', $path );
		$this->assertNotNull( $holder, 'Precondition: a record holds /' . $path . '/.' );
		$this->assertTrue( ( new Records( new Ledger() ) )->save( Records::id( (int) $holder, 'page', $path ), $url, null ) );
	}

	/**
	 * Returns the pairs and unresolved rows of a change, and the redirect target of
	 * a path.
	 *
	 * @param array<string,mixed> $change Change.
	 * @param string              $path   Normalized path.
	 * @return array{lines:string[],unresolved:array<int,array{old:string,reason:string}>,served:string}
	 */
	private function listed_and_served( array $change, string $path ): array {
		$collected = $this->pairs->collect_change( $change );
		return [
			'lines'      => $this->lines( $collected ),
			'unresolved' => $this->pairs->page( $collected, 1, 100 )['unresolved'],
			'served'     => $this->target_on_request( $path )['url'] ?? '',
		];
	}

	public function test_a_trash_s_own_old_url_another_page_took_and_left_reads_as_the_server_sends_it(): void {
		Harness::new_request();
		wp_trash_post( $this->ids['about'] );
		$change = $this->log->latest( $this->admin );
		$taker  = $this->page( 'about', $this->ids['company'] );
		$this->rename( $taker, 'about-q' );

		$this->assertSame(
			[
				'lines'      => [ '/company/about/ -> /company/about-q/' ],
				'unresolved' => [],
				'served'     => home_url( '/company/about-q/' ),
			],
			$this->listed_and_served( $change, 'company/about' ),
			'The server sends the old URL to the page that took it, and the list says so.'
		);
		$this->assertSame(
			[ '/company/about/ -> /company/about-q/' => [ 302, 302 ] ],
			$this->statuses( $this->pairs->collect_change( $change ) ),
			'About in the Trash still holds the old URL, so the server answers it with a 302, and the CSV says so.'
		);

		$this->send_to_url( 'company/about', 'https://elsewhere.test/q/' );

		$this->assertSame(
			[
				'lines'      => [ '/company/about/ -> https://elsewhere.test/q/' ],
				'unresolved' => [],
				'served'     => 'https://elsewhere.test/q/',
			],
			$this->listed_and_served( $change, 'company/about' ),
			'The server sends it to the URL its record holds, and the list says so.'
		);
	}

	public function test_an_unpublished_page_s_old_url_another_page_took_and_left_reads_as_the_server_sends_it(): void {
		$change = $this->rename( $this->ids['about'], 'about-us' );
		Harness::new_request();
		wp_update_post(
			[
				'ID'          => $this->ids['about'],
				'post_status' => 'draft',
			]
		);
		$this->assertSame(
			[
				[
					'old'    => '/company/about/',
					'reason' => 'unpublished',
				],
			],
			$this->pairs->page( $this->pairs->collect_change( $change ), 1, 100 )['unresolved'],
			'Precondition: the server sends the old URL nowhere, and the page is not published.'
		);
		$taker = $this->page( 'about', $this->ids['company'] );
		$this->rename( $taker, 'about-q' );

		$this->assertSame(
			[
				'lines'      => [ '/company/about/ -> /company/about-q/' ],
				'unresolved' => [],
				'served'     => home_url( '/company/about-q/' ),
			],
			$this->listed_and_served( $change, 'company/about' )
		);
		$this->assertSame( [ '/company/about/ -> /company/about-q/' => [ 301, 301 ] ], $this->statuses( $this->pairs->collect_change( $change ) ) );

		$this->send_to_url( 'company/about', 'https://elsewhere.test/q/' );

		$this->assertSame(
			[
				'lines'      => [ '/company/about/ -> https://elsewhere.test/q/' ],
				'unresolved' => [],
				'served'     => 'https://elsewhere.test/q/',
			],
			$this->listed_and_served( $change, 'company/about' )
		);
	}

	public function test_an_unpublished_page_s_own_old_url_sent_to_a_url_stays_listed(): void {
		$change = $this->rename( $this->ids['about'], 'about-us' );
		$this->send_to_url( 'company/about', 'https://elsewhere.test/a/' );
		Harness::new_request();
		wp_update_post(
			[
				'ID'          => $this->ids['about'],
				'post_status' => 'draft',
			]
		);

		$this->assertSame(
			[
				'lines'      => [ '/company/about/ -> https://elsewhere.test/a/' ],
				'unresolved' => [],
				'served'     => 'https://elsewhere.test/a/',
			],
			$this->listed_and_served( $change, 'company/about' ),
			'The page is a draft now, but its record still sends the old URL to the URL, and the server does.'
		);
	}

	public function test_a_trash_s_own_old_url_a_new_page_takes_reads_in_use_while_there_and_is_listed_to_it_after_it_leaves(): void {
		Harness::new_request();
		wp_trash_post( $this->ids['about'] );
		$change = $this->log->latest( $this->admin );
		$new    = $this->page( 'about', $this->ids['company'] );
		$in_use = [
			[
				'old'    => '/company/about/',
				'reason' => 'in_use',
			],
		];

		$this->assertSame(
			[
				'lines'      => [],
				'unresolved' => $in_use,
				'served'     => '',
			],
			$this->listed_and_served( $change, 'company/about' ),
			'The new page shows there: no redirect, and the row says other content shows there.'
		);

		$this->rename( $new, 'about-n' );

		$this->assertSame(
			[
				'lines'      => [ '/company/about/ -> /company/about-n/' ],
				'unresolved' => [],
				'served'     => home_url( '/company/about-n/' ),
			],
			$this->listed_and_served( $change, 'company/about' ),
			'The server sends it to the new page where it went, and the list says so: the row would say it needs no redirect.'
		);
		$this->assertSame( [ '/company/about/ -> /company/about-n/' => [ 302, 302 ] ], $this->statuses( $this->pairs->collect_change( $change ) ) );
	}

	/**
	 * Trashes Team, which moves Leadership up to About, and runs each step in a new
	 * request. Returns the redirects for the old URLs of Team and Leadership.
	 *
	 * @param string[] $steps Steps, such as "trash about", "delete about", "restore company" or "restore team".
	 * @return array{team:?array,leadership:?array}
	 */
	private function restored_after_its_parent( array $steps ): array {
		add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
		Harness::new_request();
		wp_trash_post( $this->ids['team'] );
		foreach ( $steps as $step ) {
			Harness::new_request();
			[ $verb, $page ] = explode( ' ', $step );
			match ( $verb ) {
				'trash'   => wp_trash_post( $this->ids[ $page ] ),
				'delete'  => wp_delete_post( $this->ids[ $page ], true ),
				'restore' => wp_untrash_post( $this->ids[ $page ] ),
			};
		}
		$this->assertSame( 'company/team', get_page_uri( $this->ids['team'] ), 'Precondition: Team is back, under Company.' );
		return [
			'team'       => $this->target_on_request( 'company/about/team' ),
			'leadership' => $this->target_on_request( 'company/about/team/leadership' ),
		];
	}

	/**
	 * Returns the expected redirects for the old URLs of the restored Team and of
	 * Leadership.
	 *
	 * @return array{team:array,leadership:array}
	 */
	private function team_s_own_redirects(): array {
		return [
			'team'       => [
				'url'    => home_url( '/company/team/' ),
				'status' => 301,
				'host'   => '',
			],
			'leadership' => [
				'url'    => home_url( '/company/leadership/' ),
				'status' => 301,
				'host'   => '',
			],
		];
	}

	public function test_a_page_restored_after_its_parent_was_trashed_and_deleted_gets_its_own_old_url_back(): void {
		$this->assertSame(
			$this->team_s_own_redirects(),
			$this->restored_after_its_parent( [ 'trash about', 'delete about', 'restore team' ] ),
			'About\'s trash carried Team\'s old URL up to Company; once Team is back, that URL is Team\'s again.'
		);
	}

	public function test_a_page_restored_while_its_parent_is_in_the_trash_keeps_its_own_old_url_after_the_parent_is_deleted(): void {
		$expected                      = $this->team_s_own_redirects();
		$expected['leadership']['url'] = home_url( '/company/team/leadership/' );
		$this->assertSame(
			$expected,
			$this->restored_after_its_parent( [ 'trash about', 'restore team', 'delete about' ] ),
			'Leadership is back under Team.'
		);
	}

	public function test_a_page_restored_after_its_parent_was_deleted_for_good_gets_its_own_old_url_back(): void {
		$this->assertSame(
			$this->team_s_own_redirects(),
			$this->restored_after_its_parent( [ 'delete about', 'restore team' ] ),
			'About\'s delete carried Team\'s old URL up to Company; once Team is back, that URL is Team\'s again.'
		);
	}

	public function test_a_page_restored_while_the_page_above_holding_its_old_url_is_in_the_trash_gets_its_own_old_url_back(): void {
		$this->assertSame(
			$this->team_s_own_redirects(),
			$this->restored_after_its_parent( [ 'trash about', 'delete about', 'trash company', 'restore team', 'restore company' ] ),
			'About\'s delete carried Team\'s old URL up to Company, which is in the Trash when Team comes back; once Company is back too, that URL is Team\'s.'
		);
	}

	public function test_a_page_restored_with_no_subpages_left_to_bring_back_gets_its_own_old_url_back(): void {
		$this->assertSame(
			[
				'team'       => [
					'url'    => home_url( '/company/team/' ),
					'status' => 301,
					'host'   => '',
				],
				'leadership' => null,
			],
			$this->restored_after_its_parent( [ 'trash about', 'delete about', 'trash leadership', 'delete leadership', 'restore team' ] ),
			'Leadership is gone for good, so Team\'s restore has nothing to move back; About\'s delete carried Team\'s old URL up to Company, and that URL is Team\'s again.'
		);
	}

	public function test_a_saved_page_s_old_url_sent_to_a_url_is_listed_though_the_page_is_under_the_trash_now(): void {
		$change = $this->save( $this->ids['history'], [ 'post_parent' => $this->ids['team'] ] );
		$this->send_to_url( 'company/about/history', 'https://elsewhere.test/h/' );
		$this->trash_raw( $this->ids['team'] );

		$this->assertSame(
			[
				'lines'      => [ '/company/about/history/ -> https://elsewhere.test/h/' ],
				'unresolved' => [],
				'served'     => 'https://elsewhere.test/h/',
			],
			$this->listed_and_served( $change, 'company/about/history' ),
			'History sits under the Trash now, so nothing under it is listed, but its record still sends its old URL to the URL.'
		);
	}

	public function test_trashes_and_saves_list_pairs_and_restores_do_not(): void {
		$this->assertTrue( Pairs_Blocks::lists_pairs( Change_Log::ACTION_TRASH ) );
		$this->assertTrue( Pairs_Blocks::lists_pairs( Change_Log::ACTION_SAVE ) );
		$this->assertFalse( Pairs_Blocks::lists_pairs( Change_Log::ACTION_RESTORE ) );
		$this->assertSame( [ 'trash', 'restore', 'save' ], [ Change_Log::ACTION_TRASH, Change_Log::ACTION_RESTORE, Change_Log::ACTION_SAVE ], 'The stored actions.' );
	}

	public function test_a_change_of_an_unknown_action_fails_loudly_rather_than_listing_nothing(): void {
		$this->expectException( \UnhandledMatchError::class );
		Pairs_Blocks::change_blocks(
			[
				'action' => 'archive',
				'roots'  => [],
			]
		);
	}

	public function test_only_a_trash_that_moved_subpages_up_has_pairs(): void {
		wp_trash_post( $this->ids['about'] );
		$this->assertSame(
			[
				'/company/about/history/ -> /company/history/',
				'/company/about/team/ -> /company/team/',
				'/company/about/team/leadership/ -> /company/team/leadership/',
			],
			$this->lines( $this->last_change() ),
			'Moving the subpages up lists them.'
		);
		$this->assertSame( $this->blocks_of_about_s_trash(), Pairs_Blocks::change_blocks( $this->log->latest( $this->admin ) ), 'From one block.' );
		Harness::new_request();
		wp_untrash_post( $this->ids['about'] );

		Harness::new_request();
		add_filter( 'kiln_hierarchy_guard_trash_policy', static fn(): string => Settings::POLICY_KEEP );
		wp_trash_post( $this->ids['about'] );
		$change = $this->log->latest( $this->admin );
		$this->assertSame( 'trash', $change['action'], 'Precondition: the same page trashed again, leaving its subpages where they are.' );

		$this->assertSame( [], Pairs_Blocks::change_blocks( $change ) );

		$this->assertSame( [], Pairs_Blocks::change_blocks( [ 'action' => 'restore' ] ) );
	}

	public function test_the_blocks_of_a_bulk_trash_cost_the_same_few_queries(): void {
		$roots = [];
		foreach ( [ 'a', 'b', 'c', 'd' ] as $slug ) {
			$roots[] = $this->page( 'parent-' . $slug, $this->ids['company'] );
			$this->page( 'kid-' . $slug, end( $roots ) );
		}
		foreach ( $roots as $root ) {
			wp_trash_post( $root );
		}
		$change = $this->log->latest( $this->admin );

		$queries = get_num_queries();
		Pairs_Blocks::change_blocks( $change );

		$this->assertLessThanOrEqual( 4, get_num_queries() - $queries, 'Statuses, markers and moved pages in one query each, whatever the number of roots.' );
	}

	public function test_a_trash_lists_a_subpage_renamed_before_it_at_the_slug_it_had_then(): void {
		wp_update_post(
			[
				'ID'        => $this->ids['team'],
				'post_name' => 'crew',
			]
		);
		wp_trash_post( $this->ids['about'] );
		$change = $this->log->latest( $this->admin );

		$this->assertContains( '/company/about/crew/ -> /company/crew/', $this->lines( $this->pairs->collect_change( $change ) ), 'The URL that worked until the trash.' );
	}

	public function test_a_child_trashed_before_its_parent_in_one_bulk_action_keeps_its_pairs(): void {
		$orders = [
			'child first'  => true,
			'parent first' => false,
		];
		foreach ( $orders as $order => $child_first ) {
			Harness::new_request();
			$b   = $this->page( 'b', $this->ids['company'] );
			$a   = $this->page( 'a', $b );
			$kid = $this->page( 'kid', $a );
			$ids = $child_first ? [ $a, $b ] : [ $b, $a ];

			$this->start_core_bulk( 'trash', $ids );
			foreach ( $ids as $id ) {
				wp_trash_post( $id );
			}
			$this->end_core_bulk();
			$change = $this->log->latest( $this->admin );

			$collected = $this->pairs->collect_change( $change );
			$this->assertSame( [ '/company/b/a/kid/ -> /company/kid/' ], $this->lines( $collected ), $order );
			$this->assert_the_resolver_agrees( $collected );
			$this->assertSame( (int) $this->ids['company'], (int) get_post( $kid )->post_parent, $order );
			$this->assertNotNull( ( new Notices( $this->log, new Queue(), new Pairs(), new Providers() ) )->urls_notice( $change ), $order );

			wp_delete_post( $a, true );
			$collected = $this->pairs->collect_change( $change );
			$this->assertTrue( $collected['gone'], $order . ': a moved its kid up, so once it is deleted for good the list is gone.' );
			$this->assertSame( [], $collected['pairs'], $order );

			foreach ( [ $kid, $b ] as $id ) {
				wp_delete_post( $id, true );
			}
		}
	}

	public function test_a_root_whose_target_went_to_the_trash_since_lists_its_subpages_where_that_trash_moved_them(): void {
		$change = $this->team_then_about_trashed( $this->ids, $this->ids['company'] );

		$this->assertSame(
			[
				'company/about/team' => 'company',
				'company/about'      => 'company',
			],
			array_column( Pairs_Blocks::change_blocks( $change ), 'base', 'old' ),
			'Team\'s subpage moved up under About, and About\'s trash moved it on under Company.'
		);
		$this->assertSame( $this->ids['company'], Trash_Handler::moves_under( get_post( $this->ids['about'] ) ), 'Where the Trash moves About\'s subpages.' );
		$this->assertSame( $this->ids['company'], (int) get_post_field( 'post_parent', $this->ids['leadership'] ) );
	}

	public function test_a_subpage_two_roots_moved_is_listed_from_the_root_it_left_whatever_order_its_markers_are_read_in(): void {
		global $wpdb;
		// Run both orders of the marker keys. The marker of b is always written first.
		$rounds = [
			'b sorts first' => true,
			'b sorts last'  => false,
		];
		foreach ( $rounds as $order => $b_first ) {
			$slug   = $b_first ? 'f' : 'l';
			$sorted = [ $this->page( $slug . '-1' ), $this->page( $slug . '-2' ) ];
			usort( $sorted, static fn( int $x, int $y ): int => strcmp( Markers::moved_key( $x ), Markers::moved_key( $y ) ) );
			[ $b, $a ] = $b_first ? $sorted : array_reverse( $sorted );
			$wpdb->update(
				$wpdb->posts,
				[
					'post_name'   => $slug . '-b',
					'post_parent' => $this->ids['company'],
				],
				[ 'ID' => $b ]
			);
			$wpdb->update(
				$wpdb->posts,
				[
					'post_name'   => $slug . '-a',
					'post_parent' => $b,
				],
				[ 'ID' => $a ]
			);
			clean_post_cache( $a );
			clean_post_cache( $b );
			$kid = $this->page( $slug . '-kid', $a );
			$wpdb->update( $wpdb->posts, [ 'post_parent' => $this->ids['company'] ], [ 'ID' => $kid ] );
			clean_post_cache( $kid );
			$old = 'company/' . $slug . '-b/' . $slug . '-a/' . $slug . '-kid';
			( new Ledger() )->record( $kid, $old );
			$this->trash_raw( $a );
			$this->trash_raw( $b );
			// Markers of a bulk action that trashed a and then b.
			$now = time();
			Markers::add( $kid, Markers::moved_key( $b ), Markers::encode_moved( $this->ids['company'], $slug . '-kid', $slug . '-kid', $now ) );
			Markers::add( $kid, Markers::moved_key( $a ), Markers::encode_moved( $b, $slug . '-kid', $slug . '-kid', $now ) );
			$root   = static fn( int $id, string $path, int $to ): array => [
				'root'   => $id,
				'policy' => 'reparent',
				'path'   => $path,
				'to'     => $to,
				'counts' => [ 'moved' => 1 ],
			];
			$change = [
				'id'        => $order,
				'updated'   => $now,
				'action'    => Change_Log::ACTION_TRASH,
				'post_type' => 'page',
				'roots'     => [
					$a => $root( $a, 'company/' . $slug . '-b/' . $slug . '-a', $b ),
					$b => $root( $b, 'company/' . $slug . '-b', $this->ids['company'] ),
				],
			];

			$collected = $this->pairs->collect_change( $change );

			$this->assertSame( [ '/' . $old . '/ -> /company/' . $slug . '-kid/' ], $this->lines( $collected ), $order . ': the kid left a, whose move took it up to b.' );
			$this->assert_the_resolver_agrees( $collected );
		}
	}

	public function test_an_old_subpage_url_a_live_page_uses_under_a_hidden_page_is_not_listed(): void {
		wp_trash_post( $this->ids['about'] );
		$change = $this->log->latest( $this->admin );
		// A published page under a draft uses company/about/team.
		$draft = $this->page( 'about', $this->ids['company'], 'draft' );
		$this->page( 'team', $draft );

		$lines = $this->lines( $this->pairs->collect_change( $change ) );

		$this->assertNotContains( '/company/about/team/ -> /company/team/', $lines, 'A redirect plugin would hide the live page.' );
		$this->assertContains( '/company/about/history/ -> /company/history/', $lines );
		$this->assertContains( '/company/about/team/leadership/ -> /company/team/leadership/', $lines, 'No live page uses that one.' );
	}

	public function test_collecting_a_bulk_trash_costs_the_same_queries_for_two_roots_or_six(): void {
		$two = $this->queries_to_collect_bulk( 'two', 2 );
		$six = $this->queries_to_collect_bulk( 'six', 6 );

		$this->assertSame( $two, $six, 'The pages at the old paths are looked up for every block at once.' );
	}

	/**
	 * Returns the number of queries for collecting a bulk trash. Each root page has
	 * one subpage.
	 *
	 * @param string $prefix Slug prefix.
	 * @param int    $roots  Number of root pages.
	 * @return int
	 */
	private function queries_to_collect_bulk( string $prefix, int $roots ): int {
		Harness::new_request();
		$ids = [];
		for ( $i = 1; $i <= $roots; $i++ ) {
			$ids[] = $this->page( $prefix . '-' . $i, $this->ids['company'] );
			$this->page( $prefix . '-kid-' . $i, end( $ids ) );
		}
		foreach ( $ids as $id ) {
			wp_trash_post( $id );
		}
		$change = $this->log->latest( $this->admin );
		wp_cache_flush();

		$queries   = get_num_queries();
		$collected = $this->pairs->collect_change( $change );
		$this->assertCount( $roots, $collected['pairs'] );
		return get_num_queries() - $queries;
	}

	public function test_a_trash_lists_a_subpage_moved_in_and_renamed_at_the_url_it_had_until_the_trash(): void {
		// Careers was moved from Company to About, and then renamed to jobs.
		$careers = $this->page( 'careers', $this->ids['company'] );
		wp_update_post(
			[
				'ID'          => $careers,
				'post_parent' => $this->ids['about'],
			]
		);
		wp_update_post(
			[
				'ID'        => $careers,
				'post_name' => 'jobs',
			]
		);
		wp_trash_post( $this->ids['about'] );
		$change = $this->log->latest( $this->admin );

		$collected = $this->pairs->collect_change( $change );
		$this->assertContains( '/company/about/jobs/ -> /company/jobs/', $this->lines( $collected ), 'The URL that worked until the trash.' );
		$this->assertNotContains( '/company/about/careers/ -> /company/jobs/', $this->lines( $collected ), 'That URL never existed.' );
		$this->assert_the_resolver_agrees( $collected );
	}

	public function test_a_trash_lists_a_subpage_renamed_before_it_moved_in_at_the_url_it_had_until_the_trash(): void {
		$services = $this->page( 'services', $this->ids['company'] );
		wp_update_post(
			[
				'ID'        => $services,
				'post_name' => 'our-services',
			]
		);
		wp_update_post(
			[
				'ID'          => $services,
				'post_parent' => $this->ids['about'],
			]
		);
		wp_trash_post( $this->ids['about'] );

		$collected = $this->last_change();

		$this->assertContains( '/company/about/our-services/ -> /company/our-services/', $this->lines( $collected ) );
		$this->assertNotContains( '/company/about/services/ -> /company/our-services/', $this->lines( $collected ), 'That URL never existed.' );
		$this->assert_the_resolver_agrees( $collected );
	}

	public function test_a_trash_of_a_top_level_page_lists_a_subpage_at_the_url_it_had_until_the_trash(): void {
		$services = $this->page( 'services' );
		$web      = $this->page( 'web-design' );
		wp_update_post(
			[
				'ID'        => $web,
				'post_name' => 'web',
			]
		);
		wp_update_post(
			[
				'ID'          => $web,
				'post_parent' => $services,
			]
		);
		wp_trash_post( $services );

		$collected = $this->last_change();

		$this->assertSame( [ '/services/web/ -> /web/' ], $this->lines( $collected ), '/services/web-design/ never existed.' );
		$this->assert_the_resolver_agrees( $collected );
	}

	public function test_a_long_chain_of_deleted_targets_costs_no_more_queries_than_a_short_one(): void {
		$short = $this->queries_to_collect_chain( 'short', 4 );
		$long  = $this->queries_to_collect_chain( 'long', 12 );

		$this->assertSame( $short, $long, 'Each deleted root is followed once, without a read.' );
	}

	/**
	 * Returns the number of queries for collecting a bulk trash of nested pages.
	 * All root pages but the first are then permanently deleted.
	 *
	 * @param string $prefix Slug prefix.
	 * @param int    $length Number of root pages.
	 * @return int
	 */
	private function queries_to_collect_chain( string $prefix, int $length ): int {
		Harness::new_request();
		$chain  = [];
		$parent = $this->ids['company'];
		for ( $i = 1; $i <= $length; $i++ ) {
			$parent  = $this->page( $prefix . '-' . $i, $parent );
			$chain[] = $parent;
		}
		$kid = $this->page( $prefix . '-kid', $parent );
		// Add another subpage to each page above the first, so that each is a root page of the trash.
		foreach ( array_slice( $chain, 0, -1 ) as $id ) {
			$this->page( $prefix . '-leaf-' . $id, $id );
		}
		$ids    = array_reverse( $chain );
		$keep   = array_slice( $ids, 1 );
		$policy = static fn( string $policy, \WP_Post $post ): string => in_array( $post->ID, $keep, true ) ? Settings::POLICY_KEEP : $policy;
		add_filter( 'kiln_hierarchy_guard_trash_policy', $policy, 10, 2 );
		$this->start_core_bulk( 'trash', $ids );
		foreach ( $ids as $id ) {
			wp_trash_post( $id );
		}
		$this->end_core_bulk();
		remove_filter( 'kiln_hierarchy_guard_trash_policy', $policy, 10 );
		$change = $this->log->latest( $this->admin );
		$this->assertCount( $length, $change['roots'], 'Precondition: every page of the chain is a root.' );
		foreach ( $keep as $id ) {
			wp_delete_post( $id, true );
		}
		wp_cache_flush();

		$queries   = get_num_queries();
		$collected = $this->pairs->collect_change( $change );
		$cost      = get_num_queries() - $queries;
		$old       = '/company/' . implode( '/', array_map( static fn( int $i ): string => $prefix . '-' . $i, range( 1, $length ) ) ) . '/' . $prefix . '-kid/';
		$this->assertSame( [ $old . ' -> /company/' . $prefix . '-kid/' ], $this->lines( $collected ) );
		$this->assertSame( [ $kid ], array_column( $collected['pairs'], 'id' ) );
		$this->assertFalse( $collected['gone'], 'No root deleted for good had a redirect to list.' );
		$this->assertFalse( $collected['capped'] );
		$this->assert_the_resolver_agrees( $collected );
		return $cost;
	}

	/**
	 * Requests a path as a logged-out visitor and returns the path of the redirect
	 * target, or an empty string.
	 *
	 * @param string $path Normalized path.
	 * @return string
	 */
	private function served_on_request( string $path ): string {
		$target = $this->target_on_request( $path );
		return null === $target ? '' : Paths::relative( $target['url'] );
	}

	/**
	 * Requests a path as a logged-out visitor and returns the redirect.
	 *
	 * @param string $path Normalized path.
	 * @return array{url:string,status:int}|null
	 */
	private function target_on_request( string $path ): ?array {
		$user = get_current_user_id();
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		wp_set_current_user( 0 );
		$this->go_to( Paths::url( 'page', $path ) );
		$target = ( new Server( new Resolver( new Ledger() ) ) )->target_for_current_request();
		wp_set_current_user( $user );
		delete_option( Settings::OPTION );
		return $target;
	}

	/**
	 * Returns the status code of each pair in the CSV file and in the server's
	 * response.
	 *
	 * @param array<string,mixed> $collected Collected pairs.
	 * @return array<string,array{0:int,1:int}> Both status codes, keyed by "old -> new" line.
	 */
	private function statuses( array $collected ): array {
		$out = [];
		foreach ( $this->pairs->all( $collected ) as $row ) {
			$target                                    = $this->target_on_request( Paths::normalize( $row['old'] ) );
			$out[ $row['old'] . ' -> ' . $row['new'] ] = [ $row['temporary'] ? 302 : 301, null === $target ? 0 : $target['status'] ];
		}
		return $out;
	}

	/**
	 * Sets the permalink structure and registers the built-in taxonomies again,
	 * because their rewrite rules depend on it.
	 *
	 * @param string $structure Permalink structure.
	 */
	private function use_permalinks( string $structure ): void {
		global $wp_rewrite;
		$this->set_permalink_structure( $structure );
		create_initial_taxonomies();
		$wp_rewrite->flush_rules();
	}

	public function test_under_postname_permalinks_a_404_is_told_as_before(): void {
		$this->use_permalinks( '/%postname%/' );
		$news     = $this->page( 'news' );
		$services = $this->page( 'services', $this->ids['company'] );
		$renames  = [
			$news                 => 'updates',
			$services             => 'offers',
			$this->ids['company'] => 'company-new',
		];
		foreach ( $renames as $id => $slug ) {
			wp_update_post(
				[
					'ID'        => $id,
					'post_name' => $slug,
				]
			);
		}
		// A category archive, a blog post with one path segment, and an attachment at the second of two segments.
		self::factory()->category->create(
			[
				'slug' => 'news',
				'name' => 'News',
			]
		);
		self::factory()->post->create(
			[
				'post_name'   => 'company',
				'post_status' => 'publish',
			]
		);
		self::factory()->post->create(
			[
				'post_name'   => 'history',
				'post_status' => 'publish',
			]
		);
		self::factory()->attachment->create(
			[
				'post_name'      => 'services',
				'post_title'     => 'services',
				'post_parent'    => $news,
				'post_mime_type' => 'image/jpeg',
				'file'           => 'services.jpg',
			]
		);
		$facts = [];

		$served = Batch_Resolver::served( [ 'news', 'company', 'company/services', 'company/about', 'company/about/history' ], 'page', $facts );
		ksort( $served );

		$this->assertSame(
			[
				'company'               => Batch_Resolver::NOT_404,
				'company/about'         => $this->ids['about'],
				'company/about/history' => $this->ids['history'],
				'company/services'      => Batch_Resolver::NOT_404,
				'news'                  => $news,
			],
			$served
		);
		$this->assertSame( '', $this->served_on_request( 'company' ) );
		$this->assertSame( '/company-new/about/', $this->served_on_request( 'company/about' ) );
		$this->assertSame( '/company-new/about/history/', $this->served_on_request( 'company/about/history' ) );
		$this->assertSame( '', $this->served_on_request( 'company/services' ) );
		$this->assertSame( '/updates/', $this->served_on_request( 'news' ) );
	}

	public function test_a_save_change_has_one_block_per_page_it_saved(): void {
		$change = $this->rename( $this->ids['about'], 'about-us' );

		$this->assertSame(
			[
				[
					'old'      => 'company/about',
					'head'     => $this->ids['about'],
					'reason'   => 'unpublished',
					'base'     => 'company/about-us',
					'from'     => $this->ids['about'],
					'children' => [],
					'capped'   => false,
				],
			],
			Pairs_Blocks::change_blocks( $change ),
			'The page at its old path, its subtree walked at its current slugs.'
		);

		wp_delete_post( $this->ids['about'], true );
		$gone = false;
		$this->assertSame( [], Pairs_Blocks::change_blocks( $change, $gone ), 'A page deleted since has no URL to list.' );
		$this->assertTrue( $gone, 'The list is gone with it.' );
	}

	public function test_a_rename_lists_the_page_and_its_subpages_at_the_urls_they_had(): void {
		$collected = $this->pairs->collect_change( $this->rename( $this->ids['about'], 'about-us' ) );

		$this->assertSame(
			[
				'/company/about/ -> /company/about-us/',
				'/company/about/history/ -> /company/about-us/history/',
				'/company/about/team/ -> /company/about-us/team/',
				'/company/about/team/leadership/ -> /company/about-us/team/leadership/',
			],
			$this->lines( $collected ),
			'Depth first, in menu order then title.'
		);
		$this->assertSame( [], $collected['unresolved'] );
		$this->assert_the_resolver_agrees( $collected );
	}

	public function test_a_move_lists_the_page_and_its_subpages_at_the_urls_they_had(): void {
		$collected = $this->pairs->collect_change( $this->save( $this->ids['team'], [ 'post_parent' => $this->ids['company'] ] ) );

		$this->assertSame(
			[
				'/company/about/team/ -> /company/team/',
				'/company/about/team/leadership/ -> /company/team/leadership/',
			],
			$this->lines( $collected )
		);
		$this->assert_the_resolver_agrees( $collected );
	}

	public function test_saves_in_one_request_list_every_page_they_moved(): void {
		Harness::new_request();
		// One request, like a bulk edit.
		foreach ( [ 'team', 'history' ] as $page ) {
			wp_update_post(
				[
					'ID'          => $this->ids[ $page ],
					'post_parent' => $this->ids['company'],
				]
			);
		}
		$collected = $this->last_change();

		$this->assertSame(
			[
				'/company/about/team/ -> /company/team/',
				'/company/about/team/leadership/ -> /company/team/leadership/',
				'/company/about/history/ -> /company/history/',
			],
			$this->lines( $collected )
		);
		$this->assert_the_resolver_agrees( $collected );
	}

	public function test_a_bulk_edit_of_a_parent_and_its_subpage_lists_their_urls_from_before_it(): void {
		Harness::new_request();

		// Core saves the pages in the order of the list, so About is first.
		$this->bulk_edit( [ $this->ids['about'], $this->ids['team'] ], 0 );
		$collected = $this->last_change();

		$this->assertSame(
			[
				'/company/about/ -> /about/',
				'/company/about/history/ -> /about/history/',
				'/company/about/team/ -> /team/',
				'/company/about/team/leadership/ -> /team/leadership/',
			],
			$this->lines( $collected ),
			'No URL that lasted only inside the request, and none of the URLs before it missing.'
		);
		$this->assert_the_resolver_agrees( $collected );
	}

	public function test_a_pair_is_temporary_where_the_server_answers_302(): void {
		$this->assertSame(
			[
				'/company/about/ -> /company/about-us/' => [ 301, 301 ],
				'/company/about/history/ -> /company/about-us/history/' => [ 301, 301 ],
				'/company/about/team/ -> /company/about-us/team/' => [ 301, 301 ],
				'/company/about/team/leadership/ -> /company/about-us/team/leadership/' => [ 301, 301 ],
			],
			$this->statuses( $this->pairs->collect_change( $this->rename( $this->ids['about'], 'about-us' ) ) ),
			'A rename nothing can undo.'
		);

		// Restoring About would move Team back.
		Harness::new_request();
		wp_trash_post( $this->ids['about'] );
		$this->assertSame(
			[
				'/company/team/ -> /company/crew/' => [ 302, 302 ],
				'/company/team/leadership/ -> /company/crew/leadership/' => [ 302, 302 ],
			],
			$this->statuses( $this->pairs->collect_change( $this->rename( $this->ids['team'], 'crew' ) ) ),
			'A target the trash moved.'
		);
	}

	public function test_a_pair_through_an_old_path_a_page_in_the_trash_holds_is_temporary(): void {
		// The first page left this path and is in the Trash.
		$earlier = $this->page( 'promo' );
		$this->rename( $earlier, 'promo-old' );
		wp_trash_post( $earlier );
		$promo = $this->page( 'promo' );
		$this->page( 'kid', $promo );

		$collected = $this->pairs->collect_change( $this->rename( $promo, 'sale' ) );

		$this->assertSame(
			[
				'/promo/ -> /sale/'         => [ 302, 302 ],
				'/promo/kid/ -> /sale/kid/' => [ 302, 302 ],
			],
			$this->statuses( $collected ),
			'The newer page held /promo/ since, but a restore of the earlier page would take it back.'
		);
		$this->assertSame( [], $this->pairs->page( $collected, 1, 20 )['unresolved'] );
	}

	public function test_a_save_lists_no_draft_subpage_but_its_published_subpages(): void {
		wp_update_post(
			[
				'ID'          => $this->ids['team'],
				'post_status' => 'draft',
			]
		);

		$this->assertSame(
			[
				'/company/about/ -> /company/about-us/',
				'/company/about/history/ -> /company/about-us/history/',
				'/company/about/team/leadership/ -> /company/about-us/team/leadership/',
			],
			$this->lines( $this->pairs->collect_change( $this->rename( $this->ids['about'], 'about-us' ) ) )
		);
	}

	public function test_a_saved_page_that_is_not_published_now_is_listed_as_unresolved(): void {
		$change = $this->save(
			$this->ids['about'],
			[
				'post_name'   => 'about-us',
				'post_status' => 'draft',
			]
		);

		$page = $this->pairs->page( $this->pairs->collect_change( $change ), 1, 100 );

		$this->assertSame(
			[
				[
					'old'    => '/company/about/',
					'reason' => 'unpublished',
				],
			],
			$page['unresolved']
		);
		$this->assertSame( 3, $page['total'], 'Its published subpages still redirect.' );
	}

	public function test_a_save_s_pairs_are_paged(): void {
		$collected = $this->pairs->collect_change( $this->rename( $this->ids['about'], 'about-us' ) );

		$page = $this->pairs->page( $collected, 2, 3 );

		$this->assertSame( 4, $page['total'] );
		$this->assertSame( 2, $page['pages'] );
		$this->assertSame( 2, $page['page'] );
		$this->assertSame( [ '/company/about/team/leadership/' ], array_column( $page['pairs'], 'old' ) );
		$this->assertSame( 2, $this->pairs->page( $collected, 9, 3 )['page'], 'A page past the end shows the last one.' );
		$this->assertCount( 4, $this->pairs->all( $collected ), 'A download has every pair.' );
	}

	public function test_a_save_s_walk_stops_at_the_count_cap(): void {
		$change = $this->rename( $this->ids['about'], 'about-us' );
		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 2 );

		$this->assertSame(
			[
				'count'  => 2,
				'capped' => true,
			],
			$this->pairs->count( $this->pairs->collect_change( $change ) )
		);
	}

	public function test_a_block_that_ends_at_the_count_cap_leaves_the_next_page_s_own_old_url_unlisted(): void {
		$b = $this->page( 'b', $this->ids['company'] );
		$this->page( 'bk', $b );
		$w = $this->page( 'w', $this->ids['company'] );
		Harness::new_request();
		$this->bulk_edit( [ $b, $w ], 0 );
		$change = $this->log->latest( $this->admin );
		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 2 );

		$collected = $this->pairs->collect_change( $change );
		$this->assertSame(
			[
				'lines'  => [
					'/company/b/ -> /b/',
					'/company/b/bk/ -> /b/bk/',
				],
				'count'  => [
					'count'  => 2,
					'capped' => true,
				],
				'served' => '/w/',
			],
			[
				'lines'  => $this->lines( $collected ),
				'count'  => $this->pairs->count( $collected ),
				'served' => $this->served_on_request( 'company/w' ),
			],
			'B\'s block fills the cap with its last subpage, so W\'s own old URL, served, is past it and not listed.'
		);
	}

	public function test_a_later_page_s_own_old_url_past_the_count_cap_still_reads_as_the_server_serves_it(): void {
		$x = $this->page( 'x', $this->ids['company'] );
		Harness::new_request();
		$this->bulk_edit( [ $this->ids['about'], $x ], 0 );
		$change = $this->log->latest( $this->admin );
		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 2 );

		$collected = $this->pairs->collect_change( $change );
		$this->assertSame(
			[
				'lines'      => [
					'/company/about/ -> /about/',
					'/company/about/history/ -> /about/history/',
				],
				'unresolved' => [],
				'count'      => [
					'count'  => 2,
					'capped' => true,
				],
				'served'     => '/x/',
			],
			[
				'lines'      => $this->lines( $collected ),
				'unresolved' => $this->pairs->page( $collected, 1, 100 )['unresolved'],
				'count'      => $this->pairs->count( $collected ),
				'served'     => $this->served_on_request( 'company/x' ),
			],
			'The list stops at the cap, in its order: X\'s own old URL is served but past the cap, so it is not listed.'
		);

		// A new page takes the old path of x.
		$this->page( 'x', $this->ids['company'] );

		$this->assertSame(
			[
				'lines'      => [
					'/company/about/ -> /about/',
					'/company/about/history/ -> /about/history/',
				],
				'unresolved' => [
					[
						'old'    => '/company/x/',
						'reason' => 'in_use',
					],
				],
				'shown'      => 'page x',
			],
			$this->listed_and_shown( $change, 'company/x' ),
			'The cap stops About\'s subpages, but X\'s own old URL is still checked: a page shows there now.'
		);
		$this->assertTrue( $this->pairs->collect_change( $change )['capped'] );
	}

	public function test_a_moved_subpage_in_core_s_internal_statuses_since_is_not_listed(): void {
		global $wpdb;
		wp_trash_post( $this->ids['about'] );
		$change = $this->log->latest( $this->admin );

		foreach ( [ 'auto-draft', 'inherit' ] as $status ) {
			$wpdb->update( $wpdb->posts, [ 'post_status' => $status ], [ 'ID' => $this->ids['team'] ] );
			clean_post_cache( $this->ids['team'] );
			// Clear the cached list.
			wp_cache_flush();

			$this->assertSame(
				[ '/company/about/history/ -> /company/history/' ],
				$this->lines( $this->pairs->collect_change( $change ) ),
				"A subpage in {$status} is not live, so neither it nor the subpages under it are listed."
			);
		}
	}

	public function test_a_trash_whose_moved_subpages_pass_the_count_cap_is_capped_though_one_is_in_the_trash_since(): void {
		$docs = $this->page( 'docs', $this->ids['company'] );
		$kids = [];
		foreach ( [ 'a', 'b', 'c', 'd' ] as $slug ) {
			$kids[ $slug ] = $this->page( $slug, $docs );
		}
		wp_trash_post( $docs );
		$change = $this->log->latest( $this->admin );
		$this->trash_raw( $kids['d'] );
		$four = static fn(): int => 4;
		add_filter( 'kiln_hierarchy_guard_count_cap', $four );

		$this->assertSame(
			[
				'count'  => 3,
				'capped' => false,
			],
			$this->pairs->count( $this->pairs->collect_change( $change ) ),
			'Four moved subpages are read whole under a cap of four.'
		);

		remove_filter( 'kiln_hierarchy_guard_count_cap', $four );
		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 3 );
		// Clear the cached list.
		wp_cache_flush();

		$this->assertSame(
			[
				'count'  => 3,
				'capped' => true,
			],
			$this->pairs->count( $this->pairs->collect_change( $change ) ),
			'The moved subpages are read one past the cap of three, so more may have moved than were read, whatever is in the Trash since.'
		);
	}

	public function test_a_save_s_walk_costs_two_queries_per_level_and_is_then_cached(): void {
		$change  = $this->rename( $this->ids['about'], 'about-us' );
		$queries = get_num_queries();

		$this->pairs->collect_change( $change );

		$this->assertLessThanOrEqual( 10, get_num_queries() - $queries, 'One path lookup for the old path, an index read and a sort per level (about; team and history; leadership), the ledger for the paths listed and their prefixes, the lookups of the resolver’s check of every pair at once, and which pages listed a trash moved.' );

		$queries = get_num_queries();
		$this->pairs->collect_change( $change );
		$this->assertSame( 0, get_num_queries() - $queries, 'The collected pairs are cached until a post changes.' );
	}

	public function test_without_pretty_permalinks_a_save_lists_nothing(): void {
		$change = $this->rename( $this->ids['about'], 'about-us' );
		$this->assertCount( 4, $this->pairs->collect_change( $change )['pairs'] );

		$this->set_permalink_structure( '' );
		$collected = $this->pairs->collect_change( $change );

		$this->assertSame( [], $collected['pairs'], 'No URL ever held the path, and a permalink change is not served from the cache.' );
		$this->assertSame( [], $collected['unresolved'] );
		$this->assertSame( [], $this->pairs->all( $collected ) );
	}

	public function test_an_old_url_a_live_page_uses_now_is_not_redirected(): void {
		$change = $this->rename( $this->ids['about'], 'about-us' );
		$about  = $this->page( 'about', $this->ids['company'] );
		$this->page( 'team', $about );

		$collected = $this->pairs->collect_change( $change );

		$this->assertSame(
			[],
			$this->lines( $collected ),
			'The new page took /company/about/: the URL is its now, so the old page\'s subpages are not reached through it.'
		);
		$this->assertSame(
			[
				[
					'old'    => '/company/about/',
					'reason' => 'in_use',
				],
			],
			$this->pairs->page( $collected, 1, 100 )['unresolved']
		);
		$this->assert_the_resolver_agrees( $collected );
	}

	public function test_a_save_back_to_the_current_path_lists_nothing(): void {
		$first = $this->rename( $this->ids['about'], 'about-us' );
		$this->assertSame(
			[
				'/company/about/ -> /company/about-us/',
				'/company/about/history/ -> /company/about-us/history/',
				'/company/about/team/ -> /company/about-us/team/',
				'/company/about/team/leadership/ -> /company/about-us/team/leadership/',
			],
			$this->lines( $this->pairs->collect_change( $first ) ),
			'Before the save back, the old URLs are listed.'
		);
		$this->rename( $this->ids['about'], 'about' );

		$this->assertSame( [], $this->pairs->collect_change( $first )['pairs'], 'The old path is the page’s URL again.' );
	}

	public function test_a_saved_page_in_the_trash_since_lists_nothing(): void {
		$change = $this->rename( $this->ids['about'], 'about-us' );
		$this->assertSame(
			[
				'/company/about/ -> /company/about-us/',
				'/company/about/history/ -> /company/about-us/history/',
				'/company/about/team/ -> /company/about-us/team/',
				'/company/about/team/leadership/ -> /company/about-us/team/leadership/',
			],
			$this->lines( $this->pairs->collect_change( $change ) ),
			'Before the trash, the old URLs are listed.'
		);
		$this->trash_raw( $this->ids['about'] );

		$this->assertSame( [], $this->pairs->collect_change( $change )['pairs'], 'Its subpages now sit under a __trashed URL.' );
	}

	public function test_a_save_lists_a_subpage_renamed_before_it_at_the_url_it_had_right_before_the_save(): void {
		$this->rename( $this->ids['team'], 'crew' );
		$collected = $this->pairs->collect_change( $this->rename( $this->ids['about'], 'about-us' ) );

		$this->assertContains( '/company/about/crew/ -> /company/about-us/crew/', $this->lines( $collected ), 'The URL crew had until about moved.' );
		$this->assertNotContains( '/company/about/team/ -> /company/about-us/crew/', $this->lines( $collected ), 'That URL belongs to crew’s own, earlier change.' );
		$this->assert_the_resolver_agrees( $collected );
	}

	public function test_a_subpage_moved_and_renamed_in_one_save_is_listed_at_the_url_it_had(): void {
		$this->rename( $this->ids['about'], 'about-us' );
		// Change the parent and the slug in one save, like Quick Edit.
		$change = $this->save(
			$this->ids['team'],
			[
				'post_parent' => $this->ids['history'],
				'post_name'   => 'crew',
			]
		);

		$collected = $this->pairs->collect_change( $change );

		$this->assertSame(
			[
				'/company/about-us/team/ -> /company/about-us/history/crew/',
				'/company/about-us/team/leadership/ -> /company/about-us/history/crew/leadership/',
			],
			$this->lines( $collected )
		);
		$this->assertSame( '/company/about-us/history/crew/', $this->served_on_request( 'company/about-us/team' ) );
		$this->assert_the_resolver_agrees( $collected );
	}

	public function test_collecting_a_save_costs_the_same_few_queries_for_fifty_subpages(): void {
		$five  = $this->queries_to_collect_save( 'services', 5 );
		$fifty = $this->queries_to_collect_save( 'products', 50 );

		$this->assertSame( $five, $fifty, 'Lookups are batched for every block and page, never one per subpage.' );
		$this->assertLessThanOrEqual( 12, $fifty );
	}

	public function test_collecting_a_save_under_a_hidden_page_costs_the_same_few_queries_for_fifty_subpages(): void {
		$five  = $this->queries_to_collect_save( 'services', 5, true );
		$fifty = $this->queries_to_collect_save( 'products', 50, true );

		$this->assertSame( $five, $fifty, 'The pages at the old subpage paths are looked up at once, never one per subpage.' );
	}

	/**
	 * Returns the number of queries for collecting a rename of a page with
	 * subpages.
	 *
	 * @param string $slug     Old slug of the page.
	 * @param int    $subpages Number of subpages.
	 * @param bool   $hidden   Whether a private page takes the old slug.
	 * @return int
	 */
	private function queries_to_collect_save( string $slug, int $subpages, bool $hidden = false ): int {
		$parent = $this->page( $slug, $this->ids['company'] );
		for ( $i = 1; $i <= $subpages; $i++ ) {
			$this->page( $slug . '-' . $i, $parent );
		}
		$change = $this->rename( $parent, $slug . '-now' );
		if ( $hidden ) {
			$this->page( $slug, $this->ids['company'], 'private' );
		}
		wp_cache_flush();

		$queries   = get_num_queries();
		$collected = $this->pairs->collect_change( $change );
		$this->assertCount( $subpages + 1, $collected['pairs'] );
		return get_num_queries() - $queries;
	}

	public function test_with_two_pages_at_one_path_the_pairs_follow_the_one_core_finds(): void {
		$services = $this->page( 'services', $this->ids['company'] );
		// Core allows a draft to have the slug of a published page.
		$draft = $this->page( 'services', $this->ids['company'], 'draft' );

		$collected = $this->pairs->collect_change( $this->rename( $this->ids['company'], 'company-new' ) );

		$this->assertSame( 'company-new/services', Paths::uri( get_post( $services ) ) );
		// get_page_by_path() returns the draft before WordPress 7.2, and the published page since then.
		$found = get_page_by_path( 'company-new/services', OBJECT, [ 'page' ] );
		$found = $found instanceof WP_Post ? $found->ID : 0;
		$this->assertContains( $found, [ $services, $draft ], 'Precondition: core finds one of the two.' );
		$this->assertSame( $services === $found, in_array( '/company/services/ -> /company-new/services/', $this->lines( $collected ), true ), 'The pair is listed only when core finds the page a visitor can view.' );
		$this->assertContains( '/company/about/ -> /company-new/about/', $this->lines( $collected ) );
		$this->assertSame( $services === $found ? '/company-new/services/' : '', $this->served_on_request( 'company/services' ) );
		$this->assert_the_resolver_agrees( $collected );
	}

	public function test_an_old_url_a_blog_post_uses_now_is_not_listed(): void {
		$news   = $this->page( 'news' );
		$change = $this->rename( $news, 'updates' );
		self::factory()->post->create(
			[
				'post_type'   => 'post',
				'post_name'   => 'news',
				'post_status' => 'publish',
			]
		);

		$collected = $this->pairs->collect_change( $change );

		$this->assertSame( [], $this->lines( $collected ), 'WordPress shows the blog post at /news/.' );
		$this->assertSame(
			[
				[
					'old'    => '/news/',
					'reason' => 'in_use',
				],
			],
			$this->pairs->page( $collected, 1, 100 )['unresolved']
		);
		$this->assertSame( '', $this->served_on_request( 'news' ) );
	}

	public function test_an_old_url_an_attachment_uses_now_is_not_listed(): void {
		$services = $this->page( 'services', $this->ids['company'] );
		$gallery  = $this->page( 'gallery' );
		$change   = $this->rename( $services, 'offers' );
		$this->assertSame( [ '/company/services/ -> /company/offers/' ], $this->lines( $this->pairs->collect_change( $change ) ), 'Before the attachment, the old URL is listed.' );
		$this->assertSame( '/company/offers/', $this->served_on_request( 'company/services' ), 'And served.' );
		// WordPress displays an attachment at any parent path that ends with its slug.
		self::factory()->attachment->create(
			[
				'post_name'      => 'services',
				'post_title'     => 'services',
				'post_parent'    => $gallery,
				'post_mime_type' => 'image/jpeg',
				'file'           => 'services.jpg',
			]
		);

		$this->assertSame( [], $this->lines( $this->pairs->collect_change( $change ) ) );
		$this->assertSame( '', $this->served_on_request( 'company/services' ) );
	}

	/**
	 * Requests a path as a logged-out visitor and returns the type and slug of the
	 * displayed post, or an empty string for a 404.
	 *
	 * @param string $path Normalized path.
	 * @return string
	 */
	private function shown_on_request( string $path ): string {
		$user = get_current_user_id();
		wp_set_current_user( 0 );
		$this->go_to( Paths::url( 'page', $path ) );
		$shown = get_queried_object();
		$out   = ! is_404() && $shown instanceof \WP_Post ? $shown->post_type . ' ' . $shown->post_name : '';
		wp_set_current_user( $user );
		return $out;
	}

	/**
	 * Returns the pairs and unresolved rows of a change, and the displayed post for
	 * a path.
	 *
	 * @param array<string,mixed> $change Change.
	 * @param string              $path   Normalized path.
	 * @return array{lines:string[],unresolved:array<int,array{old:string,reason:string}>,shown:string}
	 */
	private function listed_and_shown( array $change, string $path ): array {
		$collected = $this->pairs->collect_change( $change );
		return [
			'lines'      => $this->lines( $collected ),
			'unresolved' => $this->pairs->page( $collected, 1, 100 )['unresolved'],
			'shown'      => $this->shown_on_request( $path ),
		];
	}

	public function test_a_blog_post_shown_at_the_old_url_of_a_saved_page_now_in_the_trash_reads_in_use(): void {
		$studio = $this->page( 'studio' );
		$change = $this->save( $this->ids['company'], [ 'post_parent' => $studio ] );
		self::factory()->post->create(
			[
				'post_type'   => 'post',
				'post_name'   => 'company',
				'post_status' => 'publish',
			]
		);
		Harness::new_request();
		wp_trash_post( $this->ids['company'] );

		$this->assertSame(
			[
				'lines'      => [],
				'unresolved' => [
					[
						'old'    => '/company/',
						'reason' => 'in_use',
					],
				],
				'shown'      => 'post company',
			],
			$this->listed_and_shown( $change, 'company' ),
			'WordPress shows the blog post at the old URL, so the row says it is in use, not that the page is not published.'
		);
	}

	public function test_an_attachment_shown_at_the_old_url_of_a_saved_page_now_in_the_trash_reads_in_use(): void {
		$studio   = $this->page( 'studio' );
		$services = $this->page( 'services', $this->ids['company'] );
		$change   = $this->save(
			$services,
			[
				'post_parent' => $this->ids['team'],
				'post_name'   => 'offers',
			]
		);
		// WordPress displays an attachment at any parent path that ends with its slug.
		self::factory()->attachment->create(
			[
				'post_name'      => 'services',
				'post_title'     => 'services',
				'post_parent'    => $studio,
				'post_mime_type' => 'image/jpeg',
				'file'           => 'services.jpg',
			]
		);
		Harness::new_request();
		wp_trash_post( $services );

		$this->assertSame(
			[
				'lines'      => [],
				'unresolved' => [
					[
						'old'    => '/company/services/',
						'reason' => 'in_use',
					],
				],
				'shown'      => 'attachment services',
			],
			$this->listed_and_shown( $change, 'company/services' )
		);
	}

	public function test_a_page_now_at_an_old_url_deeper_than_the_server_s_segment_cap_reads_in_use(): void {
		add_filter( 'kiln_hierarchy_guard_max_segments', static fn(): int => 3 );
		$change = $this->rename( $this->ids['leadership'], 'leaders' );
		$this->page( 'leadership', $this->ids['team'] );

		$this->assertSame(
			[
				'lines'      => [],
				'unresolved' => [
					[
						'old'    => '/company/about/team/leadership/',
						'reason' => 'in_use',
					],
				],
				'shown'      => 'page leadership',
			],
			$this->listed_and_shown( $change, 'company/about/team/leadership' ),
			'The server redirects nothing that deep, but WordPress shows the new page there.'
		);
	}

	public function test_an_old_url_deeper_than_the_server_s_segment_cap_is_not_listed(): void {
		add_filter( 'kiln_hierarchy_guard_max_segments', static fn(): int => 3 );

		$lines = $this->lines( $this->pairs->collect_change( $this->rename( $this->ids['company'], 'company-new' ) ) );

		$this->assertContains( '/company/about/team/ -> /company-new/about/team/', $lines );
		$this->assertNotContains( '/company/about/team/leadership/ -> /company-new/about/team/leadership/', $lines, 'The server refuses a request of four segments.' );
		$this->assertSame( '', $this->served_on_request( 'company/about/team/leadership' ) );
	}

	public function test_a_saved_page_s_own_old_url_deeper_than_the_server_s_segment_cap_is_not_listed(): void {
		add_filter( 'kiln_hierarchy_guard_max_segments', static fn(): int => 3 );

		$collected = $this->pairs->collect_change( $this->rename( $this->ids['leadership'], 'leaders' ) );

		$this->assertSame( [], $this->lines( $collected ), 'The server refuses /company/about/team/leadership/, four segments, before it looks anything up.' );
		$this->assertSame(
			[
				[
					'old'    => '/company/about/team/leadership/',
					'reason' => 'none',
				],
			],
			$this->pairs->page( $collected, 1, 20 )['unresolved']
		);
		$this->assertSame( '', $this->served_on_request( 'company/about/team/leadership' ) );
	}

	public function test_a_custom_type_s_old_url_deeper_than_the_server_s_segment_cap_with_its_prefix_is_not_listed(): void {
		global $wp_rewrite;
		register_post_type(
			'hg_docs',
			[
				'public'       => true,
				'hierarchical' => true,
				'rewrite'      => [ 'slug' => 'docs' ],
			]
		);
		Post_Types::reset();
		$wp_rewrite->flush_rules();
		$guide   = self::factory()->post->create(
			[
				'post_type' => 'hg_docs',
				'post_name' => 'guide',
			]
		);
		$install = self::factory()->post->create(
			[
				'post_type'   => 'hg_docs',
				'post_name'   => 'install',
				'post_parent' => $guide,
			]
		);
		self::factory()->post->create(
			[
				'post_type'   => 'hg_docs',
				'post_name'   => 'step',
				'post_parent' => $install,
			]
		);
		$change = $this->rename( $guide, 'handbook' );
		add_filter( 'kiln_hierarchy_guard_max_segments', static fn(): int => 3 );

		$this->assertSame(
			[
				'/docs/guide/ -> /docs/handbook/',
				'/docs/guide/install/ -> /docs/handbook/install/',
			],
			$this->lines( $this->pairs->collect_change( $change ) ),
			'The prefix counts toward the cap: /docs/guide/install/step/ is four segments.'
		);
		$this->assertSame( '/docs/handbook/install/', $this->served_on_request( 'docs/guide/install' ) );
		$this->assertSame( '', $this->served_on_request( 'docs/guide/install/step' ), 'The server refuses a request of four segments.' );
	}

	public function test_an_old_url_whose_newer_holder_nobody_can_view_leads_nowhere(): void {
		$change = $this->rename( $this->ids['about'], 'about-us' );
		$other  = $this->page( 'about', $this->ids['company'] );
		$this->rename( $other, 'about-y' );
		wp_update_post(
			[
				'ID'          => $other,
				'post_status' => 'draft',
			]
		);

		$collected = $this->pairs->collect_change( $change );

		$this->assertSame( [], $this->lines( $collected ) );
		$this->assertSame(
			[
				[
					'old'    => '/company/about/',
					'reason' => 'none',
				],
			],
			$this->pairs->page( $collected, 1, 100 )['unresolved'],
			'The resolver follows the draft, which nobody can view, so the URL leads nowhere.'
		);
		$this->assertSame( '', $this->served_on_request( 'company/about' ) );
	}

	public function test_under_category_permalinks_an_old_url_a_category_uses_now_is_not_listed(): void {
		$this->use_permalinks( '/%category%/%postname%/' );
		$news   = $this->page( 'news' );
		$change = $this->rename( $news, 'updates' );
		self::factory()->category->create(
			[
				'slug' => 'news',
				'name' => 'News',
			]
		);

		$collected = $this->pairs->collect_change( $change );

		$this->assertSame( [], $this->lines( $collected ), 'WordPress shows the category archive at /news/, with no posts in it too.' );
		$this->assertSame(
			[
				[
					'old'    => '/news/',
					'reason' => 'in_use',
				],
			],
			$this->pairs->page( $collected, 1, 100 )['unresolved']
		);
		$this->assertSame( '', $this->served_on_request( 'news' ) );
	}

	public function test_under_category_permalinks_an_old_url_a_blog_post_uses_now_is_not_listed(): void {
		$this->use_permalinks( '/%category%/%postname%/' );
		$press = $this->page( 'press' );
		$this->page( 'release', $press );
		$this->page( 'archive', $press );
		$change   = $this->rename( $press, 'media' );
		$category = self::factory()->category->create(
			[
				'slug' => 'press',
				'name' => 'Press',
			]
		);
		$post     = self::factory()->post->create(
			[
				'post_name'     => 'release',
				'post_status'   => 'publish',
				'post_category' => [ $category ],
			]
		);

		$lines = $this->lines( $this->pairs->collect_change( $change ) );

		$this->assertSame( '/press/release/', Paths::relative( (string) get_permalink( $post ) ), 'The old URL of the page is the blog post\'s.' );
		$this->assertSame( [ '/press/archive/ -> /media/archive/' ], $lines, 'The category is shown at /press/ and the blog post at /press/release/.' );
		$this->assertSame( '', $this->served_on_request( 'press' ) );
		$this->assertSame( '', $this->served_on_request( 'press/release' ) );
		$this->assertSame( '/media/archive/', $this->served_on_request( 'press/archive' ) );
	}

	public function test_under_a_blog_front_an_old_url_a_blog_post_uses_now_is_not_listed(): void {
		$this->use_permalinks( '/blog/%postname%/' );
		$blog = $this->page( 'blog' );
		$this->page( 'foo', $blog );
		$this->page( 'bar', $blog );
		$change = $this->rename( $blog, 'journal' );
		$post   = self::factory()->post->create(
			[
				'post_name'   => 'foo',
				'post_status' => 'publish',
			]
		);

		$lines = $this->lines( $this->pairs->collect_change( $change ) );

		$this->assertSame( '/blog/foo/', Paths::relative( (string) get_permalink( $post ) ), 'The old URL of the page is the blog post\'s.' );
		$this->assertSame( [ '/blog/ -> /journal/', '/blog/bar/ -> /journal/bar/' ], $lines );
		$this->assertSame( '', $this->served_on_request( 'blog/foo' ) );
		$this->assertSame( '/journal/bar/', $this->served_on_request( 'blog/bar' ) );
	}

	public function test_under_a_blog_front_an_old_url_a_category_uses_now_is_not_listed(): void {
		$this->use_permalinks( '/blog/%postname%/' );
		$blog = $this->page( 'blog' );
		$this->page( 'news', $this->page( 'category', $blog ) );
		$change = $this->rename( $blog, 'journal' );
		$term   = self::factory()->category->create(
			[
				'slug' => 'news',
				'name' => 'News',
			]
		);
		$news   = $this->page( 'news' );

		$lines = $this->lines( $this->pairs->collect_change( $change ) );

		$this->assertSame( '/blog/category/news/', Paths::relative( (string) get_term_link( $term ) ), 'The old URL of the page is the category\'s.' );
		$this->assertSame( [ '/blog/ -> /journal/', '/blog/category/ -> /journal/category/' ], $lines );
		$this->assertSame( '', $this->served_on_request( 'blog/category/news' ) );
		$this->assertSame( [ '/news/ -> /updates/' ], $this->lines( $this->pairs->collect_change( $this->rename( $news, 'updates' ) ) ), 'Under this front the categories live under /blog/category/.' );
		$this->assertSame( '/updates/', $this->served_on_request( 'news' ) );
	}

	/**
	 * Creates a page and a doc with the same old URL. Registers a post type at
	 * /docs/, renames its Guide post to Handbook, and renames the Docs page, which
	 * has a Guide subpage.
	 *
	 * @param bool $flush Whether to flush the rewrite rules.
	 * @return array<string,mixed> Change that renamed the Docs page.
	 */
	private function docs_beside_pages( bool $flush ): array {
		global $wp_rewrite;
		register_post_type(
			'hg_docs',
			[
				'public'       => true,
				'hierarchical' => true,
				'rewrite'      => [ 'slug' => 'docs' ],
			]
		);
		Post_Types::reset();
		if ( $flush ) {
			$wp_rewrite->flush_rules();
		}
		$doc = self::factory()->post->create(
			[
				'post_type' => 'hg_docs',
				'post_name' => 'guide',
			]
		);
		wp_update_post(
			[
				'ID'        => $doc,
				'post_name' => 'handbook',
			]
		);
		$docs = $this->page( 'docs' );
		$this->page( 'guide', $docs );
		return $this->rename( $docs, 'documentation' );
	}

	public function test_an_old_url_the_server_sends_to_a_type_with_that_prefix_first_is_not_listed(): void {
		$lines = $this->lines( $this->pairs->collect_change( $this->docs_beside_pages( false ) ) );

		$this->assertSame( [ '/docs/ -> /documentation/' ], $lines );
		$this->assertSame( '/docs/handbook/', $this->served_on_request( 'docs/guide' ), 'With no rule for the type yet the request is a 404, and the server tries the type whose prefix starts the path first.' );
	}

	public function test_an_old_url_the_author_rule_takes_is_not_listed_though_the_server_redirects_it(): void {
		$this->use_permalinks( '/%postname%/' );
		$author = $this->page( 'author' );
		$this->page( 'jane', $author );

		$lines = $this->lines( $this->pairs->collect_change( $this->rename( $author, 'people' ) ) );

		$this->assertSame( [ '/author/ -> /people/' ], $lines, 'WordPress hands /author/jane/ to the author rule, which the 404 model does not look into.' );
		$this->assertSame( '/people/jane/', $this->served_on_request( 'author/jane' ), 'With no user jane it is a 404, and the server redirects it.' );
	}

	public function test_an_old_url_a_type_s_rewrite_rule_takes_is_not_listed(): void {
		$lines = $this->lines( $this->pairs->collect_change( $this->docs_beside_pages( true ) ) );

		$this->assertSame( [ '/docs/ -> /documentation/' ], $lines, 'WordPress hands /docs/guide/ to the type\'s rule, which the 404 model does not look into.' );
		$this->assertSame( '/docs/handbook/', $this->served_on_request( 'docs/guide' ) );
	}

	/**
	 * Returns the pairs, unresolved rows and status codes of a change.
	 *
	 * @param array<string,mixed> $change Change.
	 * @return array{lines:string[],unresolved:array<int,array{old:string,reason:string}>,statuses:array<string,array{0:int,1:int}>}
	 */
	private function listed_with_statuses( array $change ): array {
		$collected = $this->pairs->collect_change( $change );
		return [
			'lines'      => $this->lines( $collected ),
			'unresolved' => $this->pairs->page( $collected, 1, 100 )['unresolved'],
			'statuses'   => $this->statuses( $collected ),
		];
	}

	public function test_a_change_s_own_old_url_another_type_redirects_is_listed_as_that_type_s_record_sends_it(): void {
		// Without flushed rules, /docs/ URLs are 404s. The server checks the post type with this prefix first.
		register_post_type(
			'hg_docs',
			[
				'public'       => true,
				'hierarchical' => true,
				'rewrite'      => [ 'slug' => 'docs' ],
			]
		);
		Post_Types::reset();
		$records = new Records( new Ledger() );
		$docs    = $this->page( 'docs' );

		// The doc has a custom 302.
		$doc = self::factory()->post->create(
			[
				'post_type' => 'hg_docs',
				'post_name' => 'guide',
			]
		);
		wp_update_post(
			[
				'ID'        => $doc,
				'post_name' => 'handbook',
			]
		);
		$this->assertTrue( $records->save( Records::id( $doc, 'hg_docs', 'guide' ), '', 302 ) );
		$chosen = $this->rename( $this->page( 'guide', $docs ), 'guide2' );

		// The doc moved up when its parent was trashed, so its redirect is an automatic 302.
		$set = self::factory()->post->create(
			[
				'post_type' => 'hg_docs',
				'post_name' => 'set',
			]
		);
		self::factory()->post->create(
			[
				'post_type'   => 'hg_docs',
				'post_name'   => 'part',
				'post_parent' => $set,
			]
		);
		Harness::new_request();
		wp_trash_post( $set );
		$automatic = $this->rename( $this->page( 'part', $this->page( 'set', $docs ) ), 'part2' );

		// The doc has a custom redirect URL.
		$manual = self::factory()->post->create(
			[
				'post_type' => 'hg_docs',
				'post_name' => 'manual',
			]
		);
		wp_update_post(
			[
				'ID'        => $manual,
				'post_name' => 'manual2',
			]
		);
		$this->assertTrue( $records->save( Records::id( $manual, 'hg_docs', 'manual' ), 'https://elsewhere.test/d/', null ) );
		$url = $this->rename( $this->page( 'manual', $docs ), 'manual-page' );

		// The page has a custom redirect URL, but the doc's record is used first.
		$tip = self::factory()->post->create(
			[
				'post_type' => 'hg_docs',
				'post_name' => 'tip',
			]
		);
		wp_update_post(
			[
				'ID'        => $tip,
				'post_name' => 'tip-new',
			]
		);
		$this->assertTrue( $records->save( Records::id( $tip, 'hg_docs', 'tip' ), '', 302 ) );
		$page = $this->page( 'tip', $docs );
		$own  = $this->rename( $page, 'tip-page' );
		$this->assertTrue( $records->save( Records::id( $page, 'page', 'docs/tip' ), 'https://own.test/', null ) );

		$this->assertSame(
			[
				'chosen'    => [
					'lines'      => [ '/docs/guide/ -> /docs/handbook/' ],
					'unresolved' => [],
					'statuses'   => [ '/docs/guide/ -> /docs/handbook/' => [ 302, 302 ] ],
				],
				'automatic' => [
					'lines'      => [ '/docs/set/part/ -> /docs/part/' ],
					'unresolved' => [],
					'statuses'   => [ '/docs/set/part/ -> /docs/part/' => [ 302, 302 ] ],
				],
				'url'       => [
					'lines'      => [ '/docs/manual/ -> https://elsewhere.test/d/' ],
					'unresolved' => [],
					'statuses'   => [ '/docs/manual/ -> https://elsewhere.test/d/' => [ 301, 301 ] ],
				],
				'own'       => [
					'lines'      => [ '/docs/tip/ -> /docs/tip-new/' ],
					'unresolved' => [],
					'statuses'   => [ '/docs/tip/ -> /docs/tip-new/' => [ 302, 302 ] ],
				],
			],
			[
				'chosen'    => $this->listed_with_statuses( $chosen ),
				'automatic' => $this->listed_with_statuses( $automatic ),
				'url'       => $this->listed_with_statuses( $url ),
				'own'       => $this->listed_with_statuses( $own ),
			],
			'The other type\'s record decides where and how the server sends each old URL, and the list says the same.'
		);
	}

	public function test_a_custom_type_s_own_old_url_a_type_tried_after_it_redirects_is_listed_as_that_type_s_record_sends_it(): void {
		global $wp_rewrite;
		// The post type's rule matches the URL, but no doc has it. The server checks the post type and then pages.
		register_post_type(
			'hg_docs',
			[
				'public'       => true,
				'hierarchical' => true,
				'rewrite'      => [ 'slug' => 'docs' ],
			]
		);
		Post_Types::reset();
		$wp_rewrite->flush_rules();
		$manual = $this->page( 'guide', $this->page( 'docs' ) );
		$this->rename( $manual, 'manual' );
		$doc     = self::factory()->post->create(
			[
				'post_type' => 'hg_docs',
				'post_name' => 'guide',
			]
		);
		$renamed = $this->rename( $doc, 'handbook' );
		wp_update_post(
			[
				'ID'          => $doc,
				'post_status' => 'draft',
			]
		);

		$this->assertSame( '/docs/manual/', $this->served_on_request( 'docs/guide' ), 'Precondition: the doc leads nowhere, so the page record answers.' );
		$this->assertSame(
			[
				'lines'      => [ '/docs/guide/ -> /docs/manual/' ],
				'unresolved' => [],
				'statuses'   => [ '/docs/guide/ -> /docs/manual/' => [ 301, 301 ] ],
			],
			$this->listed_with_statuses( $renamed ),
			'The type tried after it decides where the server sends it, and the list says the same.'
		);

		// The override of the page's record is used: first a custom 302, then a redirect URL.
		$records = new Records( new Ledger() );
		$page    = Records::id( $manual, 'page', 'docs/guide' );
		$this->assertTrue( $records->save( $page, '', 302 ) );
		$this->assertSame( [ '/docs/guide/ -> /docs/manual/' => [ 302, 302 ] ], $this->listed_with_statuses( $renamed )['statuses'], 'Its chosen code, not the doc record\'s Automatic.' );
		$this->assertTrue( $records->save( $page, 'https://elsewhere.test/m/', null ) );
		$this->assertSame(
			[
				'lines'      => [ '/docs/guide/ -> https://elsewhere.test/m/' ],
				'unresolved' => [],
				'statuses'   => [ '/docs/guide/ -> https://elsewhere.test/m/' => [ 302, 302 ] ],
			],
			$this->listed_with_statuses( $renamed ),
			'Its URL target, with its code.'
		);
	}

	public function test_past_the_fallbacks_a_path_two_pages_share_leads_to_no_pair(): void {
		$company = $this->ids['company'];
		for ( $i = 1; $i <= Batch_Resolver::FALLBACKS; $i++ ) {
			$this->page( 'a' . $i, $company );
			// Core allows a draft to have the slug of a published page.
			$this->page( 'a' . $i, $company, 'draft' );
		}
		$draft = $this->page( 'kid', 0, 'draft' );
		$kid   = $this->page( 'kid', $company );
		$this->rename( $kid, 'kid-moved' );
		$this->page( 'kid', $company );
		// Two pages have the path company/kid.
		wp_update_post(
			[
				'ID'          => $draft,
				'post_parent' => $company,
			]
		);
		$change = $this->rename( $company, 'company-new' );

		$collected = $this->pairs->collect_change( $change );

		$this->assertNotContains( '/company/kid/', array_map( static fn( string $line ): string => strtok( $line, ' ' ), $this->lines( $collected ) ), 'Core was asked about twenty paths before this one, so which page it finds there is not known.' );
		$this->assertContains( '/company/about/ -> /company-new/about/', $this->lines( $collected ) );
		$this->assert_the_resolver_agrees( $collected );
	}

	public function test_a_save_s_walk_stops_where_the_server_s_segment_cap_does(): void {
		add_filter( 'kiln_hierarchy_guard_max_segments', static fn(): int => 4 );
		$shallow = $this->queries_to_collect_deep( 'shallow', 0 );
		$deep    = $this->queries_to_collect_deep( 'deep', 8 );

		$this->assertSame( $shallow, $deep, 'The pages below four segments can list nothing, so they are not read.' );
	}

	/**
	 * Returns the number of queries for collecting a rename of a page with a deep
	 * subtree.
	 *
	 * @param string $slug  Old slug of the page.
	 * @param int    $below Number of nested pages under Leadership.
	 * @return int
	 */
	private function queries_to_collect_deep( string $slug, int $below ): int {
		$root   = $this->page( $slug );
		$parent = $this->page( 'leadership', $this->page( 'team', $this->page( 'about', $root ) ) );
		for ( $i = 1; $i <= $below; $i++ ) {
			$parent = $this->page( 'level-' . $i, $parent );
		}
		$change = $this->rename( $root, $slug . '-now' );
		wp_cache_flush();

		$queries   = get_num_queries();
		$collected = $this->pairs->collect_change( $change );
		$cost      = get_num_queries() - $queries;
		$this->assertSame(
			[
				'/' . $slug . '/ -> /' . $slug . '-now/',
				'/' . $slug . '/about/ -> /' . $slug . '-now/about/',
				'/' . $slug . '/about/team/ -> /' . $slug . '-now/about/team/',
				'/' . $slug . '/about/team/leadership/ -> /' . $slug . '-now/about/team/leadership/',
			],
			$this->lines( $collected )
		);
		return $cost;
	}

	public function test_a_record_s_url_target_is_listed_for_its_exact_old_url_as_the_server_sends_it(): void {
		$change = $this->rename( $this->ids['about'], 'about-us' );
		( new Ledger() )->set_target( 'page', 'company/about', $this->ids['about'], 'https://example.org/about/', 0 );

		$collected = $this->pairs->collect_change( $change );

		$this->assertSame( [ '/company/about/ -> https://example.org/about/' ], $this->lines( $collected ), 'Only the exact old URL redirects; the subpages’ old URLs no longer do.' );
		$this->assertSame( [ '/company/about/ -> https://example.org/about/' => [ 301, 301 ] ], $this->statuses( $collected ) );
		$this->assertSame( 'https://example.org/about/', $this->target_on_request( 'company/about' )['url'] );
		$this->assertNull( $this->target_on_request( 'company/about/team' ) );

		( new Ledger() )->set_target( 'page', 'company/about', $this->ids['about'], home_url( '/careers/?from=about#jobs' ), 0 );
		$this->assertSame( [ '/company/about/ -> ' . home_url( '/careers/?from=about#jobs' ) ], $this->lines( $this->pairs->collect_change( $change ) ), 'A URL on this site is listed as it was set, absolute, with its query and #fragment.' );
		$this->assertSame( home_url( '/careers/?from=about#jobs' ), $this->target_on_request( 'company/about' )['url'], 'As the server sends it.' );
	}

	public function test_every_csv_layout_lists_a_same_site_url_target_with_the_home_url_s_scheme_and_path(): void {
		$https = $_SERVER['HTTPS'] ?? null;
		$home  = static fn(): string => 'http://example.org/blog';
		add_filter( 'pre_option_home', $home );
		try {
			$change = $this->rename( $this->ids['about'], 'about-us' );
			( new Ledger() )->set_target( 'page', 'company/about', $this->ids['about'], 'http://example.org/blog/careers/', 302 );
			$_SERVER['HTTPS'] = 'on';
			$pairs            = $this->pairs->all( $this->pairs->collect_change( $change ) );
			$files            = [];
			foreach ( array_keys( Csv::LAYOUTS ) as $layout ) {
				$files[ $layout ] = Harness::csv( $layout, $pairs );
			}
		} finally {
			remove_filter( 'pre_option_home', $home );
			if ( null === $https ) {
				unset( $_SERVER['HTTPS'] );
			} else {
				$_SERVER['HTTPS'] = $https;
			}
		}

		$this->assertSame( '/careers/', get_post_meta( $this->ids['about'], Ledger::target_key( 'page', 'company/about' ), true )['url'], 'Precondition: stored as its path.' );
		$this->assertSame(
			[
				'redirection' => "source,target,regex,code\n/blog/company/about/,http://example.org/blog/careers/,0,302\n",
				'srm'         => "source,target,regex,code\n/company/about/,http://example.org/blog/careers/,0,302\n",
				'yoast'       => "Origin,Target,Type,Format\n/company/about/,http://example.org/blog/careers/,302,plain\n",
				'rank-math'   => "source,destination,type\n/company/about/,http://example.org/blog/careers/,302\n",
				'simple-301'  => "request,destination\n/company/about/,http://example.org/blog/careers/\n",
				'eps-301'     => "302,company/about/,http://example.org/blog/careers/\n",
				'generic'     => "source,target,code\n/company/about/,http://example.org/blog/careers/,302\n",
			],
			$files,
			'A full URL with the home URL’s scheme and path in every layout, in an admin forced to SSL too.'
		);
	}

	public function test_a_url_target_with_a_chosen_302_is_listed_and_served_as_a_302(): void {
		$change = $this->rename( $this->ids['about'], 'about-us' );
		( new Ledger() )->set_target( 'page', 'company/about', $this->ids['about'], 'https://example.org/about/', 302 );

		$this->assertSame( [ '/company/about/ -> https://example.org/about/' => [ 302, 302 ] ], $this->statuses( $this->pairs->collect_change( $change ) ) );
	}

	public function test_a_root_entry_s_url_target_answers_its_own_old_url_only_in_the_list_as_on_the_server(): void {
		$services = $this->page( 'services' );
		$this->page( 'web', $services );
		wp_trash_post( $services );
		$change = $this->log->latest( $this->admin );
		$this->assertSame( [ '/services/web/ -> /web/' ], $this->lines( $this->pairs->collect_change( $change ) ), 'Precondition: the root entry leads the subpage to the top level.' );

		( new Ledger() )->set_target( 'page', 'services', 0, 'https://example.org/services/', 0 );

		$this->assertSame( [ '/services/ -> https://example.org/services/' ], $this->lines( $this->pairs->collect_change( $change ) ), 'A URL target answers its exact old URL only, so the subpage’s old URL no longer redirects; the trashed page’s own old URL is listed as the server sends it.' );
		$this->assertNull( $this->target_on_request( 'services/web' ), 'The server agrees.' );
		$this->assertSame( 'https://example.org/services/', $this->target_on_request( 'services' )['url'] ?? null );
	}

	public function test_the_csv_lists_a_url_target_absolute_as_the_server_sends_it(): void {
		$change = $this->rename( $this->ids['about'], 'about-us' );
		( new Ledger() )->set_target( 'page', 'company/about', $this->ids['about'], home_url( '/careers/' ), 302 );

		$pairs = $this->pairs->all( $this->pairs->collect_change( $change ) );

		$this->assertSame( '/careers/', get_post_meta( $this->ids['about'], Ledger::target_key( 'page', 'company/about' ), true )['url'], 'Precondition: a URL on this site is stored as its path.' );
		$this->assertSame( "source,target,regex,code\n/company/about/," . home_url( '/careers/' ) . ",0,302\n", Harness::csv( 'redirection', $pairs ) );
		$this->assertSame( "source,target,regex,code\n/company/about/," . home_url( '/careers/' ) . ",0,302\n", Harness::csv( 'srm', $pairs ), 'Safe Redirect Manager gets a full URL.' );
		$this->assertSame( home_url( '/careers/' ), $this->target_on_request( 'company/about' )['url'] );
	}

	public function test_a_chosen_code_is_the_code_listed_and_the_code_served(): void {
		$change = $this->rename( $this->ids['about'], 'about-us' );
		( new Ledger() )->set_target( 'page', 'company/about', $this->ids['about'], '', 302 );

		$this->assertSame(
			[
				'/company/about/ -> /company/about-us/' => [ 302, 302 ],
				'/company/about/history/ -> /company/about-us/history/' => [ 302, 302 ],
				'/company/about/team/ -> /company/about-us/team/' => [ 302, 302 ],
				'/company/about/team/leadership/ -> /company/about-us/team/leadership/' => [ 302, 302 ],
			],
			$this->statuses( $this->pairs->collect_change( $change ) )
		);
	}

	public function test_the_status_filter_decides_whether_a_pair_is_listed_as_temporary_as_it_decides_what_is_served(): void {
		$change = $this->rename( $this->ids['about'], 'about-us' );
		$filter = static fn( int $status, ?\WP_Post $post, string $path ): int => ( null !== $post && 'team' === $post->post_name ) || 'company/about/history' === $path ? 302 : $status;
		add_filter( 'kiln_hierarchy_guard_redirect_status', $filter, 10, 3 );

		$this->assertSame(
			[
				'/company/about/ -> /company/about-us/' => [ 301, 301 ],
				'/company/about/history/ -> /company/about-us/history/' => [ 302, 302 ],
				'/company/about/team/ -> /company/about-us/team/' => [ 302, 302 ],
				'/company/about/team/leadership/ -> /company/about-us/team/leadership/' => [ 301, 301 ],
			],
			$this->statuses( $this->pairs->collect_change( $change ) ),
			'The filter gets the page redirected to and the requested path, as the server passes them.'
		);
	}

	public function test_the_status_filter_gets_a_custom_type_s_requested_path_with_its_rewrite_prefix(): void {
		global $wp_rewrite;
		register_post_type(
			'hg_docs',
			[
				'public'       => true,
				'hierarchical' => true,
				'rewrite'      => [ 'slug' => 'docs' ],
			]
		);
		Post_Types::reset();
		$wp_rewrite->flush_rules();
		$guide = self::factory()->post->create(
			[
				'post_type' => 'hg_docs',
				'post_name' => 'guide',
			]
		);
		self::factory()->post->create(
			[
				'post_type'   => 'hg_docs',
				'post_name'   => 'install',
				'post_parent' => $guide,
			]
		);
		$change = $this->rename( $guide, 'handbook' );
		add_filter( 'kiln_hierarchy_guard_redirect_status', static fn( int $status, ?\WP_Post $post, string $path ): int => 'docs/guide/install' === $path ? 302 : $status, 10, 3 );

		$this->assertSame(
			[
				'/docs/guide/'         => false,
				'/docs/guide/install/' => true,
			],
			array_column( $this->pairs->all( $this->pairs->collect_change( $change ) ), 'temporary', 'old' )
		);
	}

	public function test_a_filtered_307_is_listed_as_temporary_and_a_308_as_permanent(): void {
		$change = $this->rename( $this->ids['about'], 'about-us' );
		add_filter( 'kiln_hierarchy_guard_redirect_status', static fn( int $status, ?\WP_Post $post ): int => null !== $post && 'team' === $post->post_name ? 307 : 308, 10, 2 );

		$listed = array_column( $this->pairs->all( $this->pairs->collect_change( $change ) ), 'temporary', 'old' );

		$this->assertSame(
			[
				'/company/about/'                 => false,
				'/company/about/history/'         => false,
				'/company/about/team/'            => true,
				'/company/about/team/leadership/' => false,
			],
			$listed
		);
	}

	public function test_an_edit_to_a_root_entry_shows_in_a_list_already_cached(): void {
		$services = $this->page( 'services' );
		$this->page( 'web', $services );
		wp_trash_post( $services );
		$change = $this->log->latest( $this->admin );
		$this->assertSame( [ '/services/web/ -> /web/' => [ 302, 302 ] ], $this->statuses( $this->pairs->collect_change( $change ) ), 'Precondition: a restore could undo it, and the list is cached now.' );

		( new Ledger() )->set_target( 'page', 'services', 0, '', 301 );

		$this->assertSame( [ '/services/web/ -> /web/' => [ 301, 301 ] ], $this->statuses( $this->pairs->collect_change( $change ) ), 'A root-list edit writes no post, so the cache key has the ledger’s.' );
	}
}
