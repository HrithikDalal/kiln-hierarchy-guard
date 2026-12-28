<?php
/**
 * Tests for pages that aren't published and have published subpages.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Admin\Notices;
use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Overview;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Redirects\Providers;
use KilnHierarchyGuard\Redirects\All_Pairs;
use KilnHierarchyGuard\Redirects\Pairs;
use KilnHierarchyGuard\Redirects\Records;
use KilnHierarchyGuard\Redirects\Resolver;
use KilnHierarchyGuard\Redirects\Server;
use KilnHierarchyGuard\Root_List;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Subpage_Urls;
use KilnHierarchyGuard\Trash\Change_Log;
use KilnHierarchyGuard\Batch\Queue;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Change_Listener
 * @covers \KilnHierarchyGuard\Subtree
 */
final class UnpublishedParentTest extends WP_UnitTestCase {

	use Trash_Fixtures;

	private Ledger $ledger;

	private int $user;

	public function set_up(): void {
		parent::set_up();
		update_option( Settings::OPTION, [ 'mode' => 'redirect' ] );
		delete_option( Root_List::OPTION );
		Post_Types::reset();
		Harness::new_request();
		$this->set_permalink_structure( '/%postname%/' );
		$this->ledger = new Ledger();
		$this->user   = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->user );
	}

	public function tear_down(): void {
		$this->set_permalink_structure( '' );
		$this->go_to( home_url( '/' ) );
		parent::tear_down();
	}

	/**
	 * Saves a page in a request of its own.
	 *
	 * @param int                 $post_id Page ID.
	 * @param array<string,mixed> $values  Post fields.
	 */
	private function save( int $post_id, array $values ): void {
		Harness::new_request();
		wp_update_post( [ 'ID' => $post_id ] + $values );
		Harness::new_request();
	}

	/**
	 * Creates a draft without a slug.
	 *
	 * @param int $parent_id Parent page ID.
	 * @return int Page ID.
	 */
	private function slugless( int $parent_id = 0 ): int {
		$id = $this->page( '', $parent_id, 'draft' );
		wp_update_post(
			[
				'ID'         => $id,
				'post_title' => 'New section',
			]
		);
		$this->assertSame( '', get_post( $id )->post_name, 'Precondition: core gives a draft no slug.' );
		return $id;
	}

	/**
	 * Returns the redirect that a logged-out visitor gets for a URL.
	 *
	 * @param string $url URL relative to the home URL.
	 * @return string Target relative to the home URL, or an empty string.
	 */
	private function visit( string $url ): string {
		wp_set_current_user( 0 );
		$this->go_to( home_url( $url ) );
		$sent = ( new Server( new Resolver( new Ledger() ) ) )->target_for_current_request();
		wp_set_current_user( $this->user );
		return null === $sent ? '' : Paths::relative( $sent['url'] );
	}

	/**
	 * Returns the window's list of the latest change.
	 *
	 * @return array{pairs:array<string,string>,unresolved:string[]}
	 */
	private function window(): array {
		$change = ( new Change_Log() )->latest( $this->user );
		if ( null === $change ) {
			return [
				'pairs'      => [],
				'unresolved' => [],
			];
		}
		$pairs = new Pairs();
		$page  = $pairs->page( $pairs->collect_change( $change ), 1, 100 );
		return [
			'pairs'      => array_column( $page['pairs'], 'new', 'old' ),
			'unresolved' => array_column( $page['unresolved'], 'old' ),
		];
	}

	/**
	 * Returns the redirects in the CSV file with all old URLs.
	 *
	 * @return array<string,string> New URLs keyed by old URL.
	 */
	private function csv(): array {
		$out = [];
		foreach ( ( new All_Pairs() )->batches() as $pairs ) {
			$out += array_column( $pairs, 'new', 'old' );
		}
		return $out;
	}

	/**
	 * Checks that the window, the CSV file and the server have exactly these
	 * redirects after a save, and that the save has a notice about them.
	 *
	 * @param array<string,string> $expected New URLs keyed by old URL.
	 * @param string               $message  Message.
	 */
	private function assert_redirects( array $expected, string $message = '' ): void {
		$this->assertEquals(
			[
				'pairs'      => $expected,
				'unresolved' => [],
			],
			$this->window(),
			$message
		);
		$this->assertEquals( $expected, $this->csv(), $message );
		foreach ( $expected as $old => $new ) {
			$this->assertSame( $new, $this->visit( $old ), $message );
		}
		$notice = ( new Notices( new Change_Log(), new Queue(), new Pairs(), new Providers() ) )->change_notice( (array) ( new Change_Log() )->latest( $this->user ) );
		$this->assertSame( Notices::notice_model( count( $expected ), (string) count( $expected ), 'page', null ), $notice, $message );
	}

	/**
	 * Returns the statuses in the Redirects tab.
	 *
	 * @return array<string,string> Records::STATUS_ constants keyed by page ID and old path.
	 */
	private function listed_statuses(): array {
		$records  = new Records( new Ledger() );
		$rows     = $records->page( '', '', 1 )['rows'];
		$statuses = $records->statuses( $rows );
		$out      = [];
		foreach ( $rows as $row ) {
			$out[ $row['holder'] . ' ' . $row['path'] ] = $statuses[ $row['id'] ];
		}
		return $out;
	}

	public static function statuses(): array {
		return [
			'private' => [ 'private' ],
			'draft'   => [ 'draft' ],
			'pending' => [ 'pending' ],
			'future'  => [ 'future' ],
		];
	}

	/**
	 * @dataProvider statuses
	 */
	public function test_a_new_slug_redirects_the_published_subpages_and_not_the_page( string $status ): void {
		$members = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => 'members',
				'post_status' => $status,
				'post_date'   => 'future' === $status ? '2099-01-01 00:00:00' : '2020-01-01 00:00:00',
			]
		);
		$this->assertSame( $status, get_post_status( $members ), 'Precondition.' );
		$guide = $this->page( 'guide', $members );
		$this->page( 'faq', $guide );
		$this->page( 'plans', $members, 'draft' );

		$this->save( $members, [ 'post_name' => 'member-area' ] );

		$this->assert_redirects(
			[
				'/members/guide/'     => '/member-area/guide/',
				'/members/guide/faq/' => '/member-area/guide/faq/',
			]
		);
		$this->assertSame( '', $this->visit( '/members/' ), 'Nothing leads to the page itself.' );
		$this->assertSame( '', $this->visit( '/members/plans/' ), 'Nor to a draft.' );
	}

	public function test_moving_a_private_page_redirects_its_published_subpages(): void {
		$about   = $this->page( 'about' );
		$members = $this->page( 'members', 0, 'private' );
		$this->page( 'guide', $members );

		$this->save( $members, [ 'post_parent' => $about ] );

		$this->assert_redirects( [ '/members/guide/' => '/about/members/guide/' ] );
		$this->assertSame( '', $this->visit( '/members/' ) );
	}

	public function test_a_published_page_below_a_draft_subpage_counts(): void {
		$members = $this->page( 'members', 0, 'private' );
		$drafted = $this->page( 'drafted', $members, 'draft' );
		$this->page( 'guide', $drafted );

		$this->save( $members, [ 'post_name' => 'member-area' ] );

		$this->assert_redirects( [ '/members/drafted/guide/' => '/member-area/drafted/guide/' ] );
	}

	public function test_a_private_page_without_published_subpages_records_nothing(): void {
		$members = $this->page( 'members', 0, 'private' );
		$this->page( 'plans', $members, 'draft' );

		$this->save( $members, [ 'post_name' => 'member-area' ] );

		$this->assertFalse( Ledger::has_any_record() );
		$this->assertNull( ( new Change_Log() )->latest( $this->user ) );
	}

	public function test_the_front_page_alone_below_a_private_page_records_nothing(): void {
		$members = $this->page( 'members', 0, 'private' );
		$front   = $this->page( 'home', $members );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front );

		$this->save( $members, [ 'post_name' => 'member-area' ] );

		$this->assertFalse( Ledger::has_any_record() );
	}

	public function test_only_warn_records_nothing(): void {
		update_option( Settings::OPTION, [ 'mode' => 'warn' ] );
		$members = $this->page( 'members', 0, 'private' );
		$this->page( 'guide', $members );
		$section = $this->slugless();
		$this->page( 'existing', $section );

		$this->save( $members, [ 'post_name' => 'member-area' ] );
		$this->save( $section, [ 'post_status' => 'publish' ] );

		$this->assertFalse( Ledger::has_any_record() );
		$this->assertNull( ( new Change_Log() )->latest( $this->user ) );
	}

	public function test_publishing_a_draft_without_a_slug_redirects_the_pages_moved_under_it(): void {
		$page    = $this->page( 'existing-page' );
		$child   = $this->page( 'detail', $page );
		$section = $this->slugless();
		$this->save( $page, [ 'post_parent' => $section ] );
		$this->assertSame( [], $this->ledger->paths_for( $page ), 'The move under it changes no URL.' );
		$this->assertSame( 'existing-page/detail', get_page_uri( $child ), 'Precondition.' );

		$this->save( $section, [ 'post_status' => 'publish' ] );

		$this->assertSame( 'new-section/existing-page', get_page_uri( $page ), 'Precondition.' );
		$this->assert_redirects(
			[
				'/existing-page/'        => '/new-section/existing-page/',
				'/existing-page/detail/' => '/new-section/existing-page/detail/',
			]
		);
		$latest = ( new Overview( new Providers(), new Change_Log() ) )->describe( get_post( $section ) )['latest_change'];
		$this->assertNotNull( $latest, 'The editor of the saved page finds the change.' );
	}

	public function test_a_draft_without_a_slug_leaves_the_records_of_the_page_above_it_alone(): void {
		$about   = $this->page( 'about' );
		$section = $this->slugless( $about );
		$this->page( 'team', $section );
		$other = $this->page( 'other' );

		$this->save( $section, [ 'post_parent' => $other ] );
		$this->assertSame( [], $this->ledger->paths_for( $section ), 'It has no path of its own.' );
		$this->save( $section, [ 'post_status' => 'publish' ] );

		$this->assertSame( '/other/new-section/team/', $this->visit( '/about/team/' ) );
		$this->assertSame( [], array_merge( $this->ledger->paths_for( $about ), $this->ledger->paths_for( $other ), $this->ledger->paths_for( $section ) ) );
	}

	public function test_a_restored_parent_that_gets_a_new_slug_redirects_its_subpages(): void {
		add_filter( 'kiln_hierarchy_guard_trash_policy', static fn(): string => Settings::POLICY_KEEP );
		$about = $this->page( 'about' );
		$this->page( 'team', $about );
		wp_trash_post( $about );
		wp_untrash_post( $about );
		$this->assertSame( 'draft', get_post_status( $about ), 'Precondition.' );
		$this->assertSame( 'about', get_post( $about )->post_name, 'Precondition.' );

		$this->save( $about, [ 'post_name' => 'company' ] );
		$this->assertSame( '/company/team/', $this->visit( '/about/team/' ), 'While it is a draft.' );
		$this->assertSame( '', $this->visit( '/about/' ) );
		$this->save( $about, [ 'post_status' => 'publish' ] );

		$this->assertSame( '/company/team/', $this->visit( '/about/team/' ) );
	}

	public function test_an_old_url_of_a_published_page_stays_when_a_private_page_leaves_it(): void {
		$first = $this->page( 'members' );
		$this->save( $first, [ 'post_name' => 'club' ] );
		$members = $this->page( 'members', 0, 'private' );
		$this->page( 'guide', $members );
		$this->assertSame( '/club/', $this->visit( '/members/' ), 'Precondition.' );

		$this->save( $members, [ 'post_name' => 'member-area' ] );

		$this->assertSame( '/club/', $this->visit( '/members/' ) );
		$this->assertSame( '/member-area/guide/', $this->visit( '/members/guide/' ) );
	}

	public function test_a_bulk_edit_uses_the_paths_from_before_it(): void {
		$members = $this->page( 'members', 0, 'private' );
		$section = $this->slugless( $members );
		$this->page( 'guide', $section );
		$target = $this->page( 'target' );

		$done = $this->bulk_edit( [ $members, $section ], $target );
		Harness::new_request();

		$this->assertSame( [ $members, $section ], $done['updated'], 'Precondition.' );
		$this->save( $section, [ 'post_status' => 'publish' ] );
		$this->assertSame( '/target/new-section/guide/', $this->visit( '/members/guide/' ) );
	}

	/**
	 * Trashes a page in a request of its own and moves its subpages up.
	 *
	 * @param int $post_id Page ID.
	 */
	private function trash_and_move_up( int $post_id ): void {
		Harness::new_request();
		add_filter( 'kiln_hierarchy_guard_trash_policy', static fn(): string => Settings::POLICY_REPARENT, 20 );
		wp_trash_post( $post_id );
		Harness::new_request();
	}

	/**
	 * Creates a draft with the slug of a published page. Both have a published
	 * subpage.
	 *
	 * @return array{0:int,1:int} IDs of the published page and of the draft.
	 */
	private function two_with_the_same_slug(): array {
		$about = $this->page( 'about' );
		$this->page( 'team', $about );
		$draft = $this->page( 'about', 0, 'draft' );
		$this->page( 'guide', $draft );
		$this->assertSame( 'about', get_post( $draft )->post_name, 'Precondition.' );
		return [ $about, $draft ];
	}

	public function test_trashing_a_page_redirects_its_subpages_after_a_draft_left_the_same_slug(): void {
		[ $about, $draft ] = $this->two_with_the_same_slug();
		$this->save( $draft, [ 'post_name' => 'about-new' ] );

		$this->trash_and_move_up( $about );

		$this->assertSame( '/team/', $this->visit( '/about/team/' ) );
		$this->assertSame( [ '/about/team/' => '/team/' ], $this->window()['pairs'] );
		$this->assertSame( '/about-new/guide/', $this->visit( '/about/guide/' ) );
	}

	public function test_trashing_a_page_redirects_its_subpages_after_a_restored_page_had_its_slug(): void {
		add_filter( 'kiln_hierarchy_guard_trash_policy', static fn(): string => Settings::POLICY_KEEP );
		$first = $this->page( 'about' );
		$this->page( 'guide', $first );
		wp_trash_post( $first );
		Harness::new_request();
		$second = $this->page( 'about' );
		$this->page( 'team', $second );
		wp_untrash_post( $first );
		$this->save( $first, [ 'post_status' => 'publish' ] );
		$this->assertSame( 'about-2', get_post( $first )->post_name, 'Precondition.' );

		$this->trash_and_move_up( $second );

		$this->assertSame( '/team/', $this->visit( '/about/team/' ) );
		$this->assertSame( [ '/about/team/' => '/team/' ], $this->window()['pairs'] );
	}

	public function test_renaming_a_page_keeps_the_redirects_below_a_draft_that_had_the_same_slug(): void {
		[ $about, $draft ] = $this->two_with_the_same_slug();
		$this->save( $draft, [ 'post_name' => 'about-new' ] );
		$this->assertSame( '/about-new/guide/', $this->visit( '/about/guide/' ), 'Precondition.' );

		$this->save( $about, [ 'post_name' => 'firm' ] );

		$this->assertSame( '/firm/', $this->visit( '/about/' ) );
		$this->assertSame( '/firm/team/', $this->visit( '/about/team/' ) );
		$this->assertSame( '/about-new/guide/', $this->visit( '/about/guide/' ) );
	}

	public function test_a_draft_published_with_another_slug_lists_only_the_url_of_its_subpage(): void {
		$members = $this->page( 'members', 0, 'draft' );
		$this->page( 'guide', $members );

		$this->save(
			$members,
			[
				'post_name'   => 'club',
				'post_status' => 'publish',
			]
		);

		$this->assert_redirects( [ '/members/guide/' => '/club/guide/' ] );
		$this->assertSame( '', $this->visit( '/members/' ) );
	}

	public function test_the_redirects_tab_lists_the_redirect_below_a_private_page_as_active(): void {
		$members = $this->page( 'members', 0, 'private' );
		$guide   = $this->page( 'guide', $members );

		$this->save( $members, [ 'post_name' => 'club' ] );

		$this->assertSame( [ $guide . ' members/guide' => Records::STATUS_ACTIVE ], $this->listed_statuses() );
	}

	public function test_the_redirects_tab_lists_a_working_redirect_on_a_draft_as_active(): void {
		$about = $this->page( 'about' );
		$team  = $this->page( 'team', $about );
		$this->save( $about, [ 'post_name' => 'company' ] );
		$this->save( $about, [ 'post_status' => 'draft' ] );
		$this->assertSame( '/company/team/', $this->visit( '/about/team/' ), 'Precondition.' );
		$this->assertSame( [ $about . ' about' => Records::STATUS_ACTIVE ], $this->listed_statuses() );

		$this->save( $team, [ 'post_status' => 'draft' ] );

		$this->assertSame( '', $this->visit( '/about/team/' ), 'Precondition.' );
		$this->assertSame( [ $about . ' about' => Records::STATUS_UNPUBLISHED ], $this->listed_statuses() );
	}

	public function test_the_redirects_tab_lists_a_redirect_on_a_draft_below_a_trashed_page_as_not_active(): void {
		$area  = $this->page( 'area' );
		$about = $this->page( 'about', $area );
		$this->page( 'team', $about );
		$this->save( $about, [ 'post_name' => 'company' ] );
		$this->save( $about, [ 'post_status' => 'draft' ] );
		$this->assertSame( '/area/company/team/', $this->visit( '/area/about/team/' ), 'Precondition.' );
		$this->assertSame( [ $about . ' area/about' => Records::STATUS_ACTIVE ], $this->listed_statuses(), 'Precondition.' );

		$this->trash_raw( $area );

		$this->assertSame( '', $this->visit( '/area/about/team/' ), 'Precondition.' );
		$this->assertSame( [ $about . ' area/about' => Records::STATUS_UNPUBLISHED ], $this->listed_statuses() );
	}

	public function test_a_private_subpage_that_gets_a_number_redirects_the_page_below_it(): void {
		$this->page( 'members' );
		$about   = $this->page( 'about' );
		$members = $this->page( 'members', $about, 'private' );
		$guide   = $this->page( 'guide', $members );

		$this->trash_and_move_up( $about );

		$this->assertSame( 'members-2/guide', get_page_uri( $guide ), 'Precondition.' );
		$this->assertSame( '/members-2/guide/', $this->visit( '/about/members/guide/' ) );
		$this->assertSame( [], $this->ledger->paths_for( $members ) );
		$this->assertSame( [ 'about/members/guide' ], $this->ledger->paths_for( $guide ) );

		$this->age_moved_markers( $about, DAY_IN_SECONDS );
		wp_untrash_post( $about );
		$this->save( $about, [ 'post_status' => 'publish' ] );

		$this->assertSame( 'about/members/guide', get_page_uri( $guide ), 'Precondition.' );
		$this->assertSame( '/about/members/guide/', $this->visit( '/members-2/guide/' ) );
		$this->assertSame( [], $this->ledger->paths_for( $members ) );
	}

	/**
	 * Selects a mode.
	 *
	 * @param string $mode One of the Settings::MODE_ constants.
	 */
	private function use_mode( string $mode ): void {
		update_option( Settings::OPTION, [ 'mode' => $mode ] );
	}

	/**
	 * @testWith ["redirect"]
	 *           ["warn"]
	 */
	public function test_a_private_page_renamed_there_and_back_leaves_no_record_of_a_current_url( string $mode ): void {
		$members = $this->page( 'members', 0, 'private' );
		$guide   = $this->page( 'guide', $members );
		$this->save( $members, [ 'post_name' => 'club' ] );
		$this->assertSame( [ 'members/guide' ], $this->ledger->paths_for( $guide ), 'Precondition.' );

		$this->use_mode( $mode );
		$this->save( $members, [ 'post_name' => 'members' ] );

		$this->assertSame( Settings::MODE_WARN === $mode ? [] : [ 'club/guide' ], $this->ledger->paths_for( $guide ) );
	}

	public function test_an_old_url_leads_to_the_page_that_had_it_last_below_private_pages(): void {
		$first = $this->page( 'members', 0, 'private' );
		$this->page( 'guide', $first );
		$this->save( $first, [ 'post_name' => 'club' ] );
		$second = $this->page( 'team', 0, 'private' );
		$this->page( 'guide', $second );
		$this->save( $second, [ 'post_name' => 'members' ] );
		$this->save( $second, [ 'post_name' => 'staff' ] );
		$this->assertSame( '/staff/guide/', $this->visit( '/members/guide/' ), 'Precondition.' );

		$this->save( $first, [ 'post_name' => 'members' ] );
		$this->save( $first, [ 'post_name' => 'club' ] );

		$this->assertSame( '/club/guide/', $this->visit( '/members/guide/' ) );
	}

	public function test_a_restored_draft_leaves_no_record_of_the_current_url_below_it(): void {
		$this->page( 'drafted' );
		$about   = $this->page( 'about' );
		$drafted = $this->page( 'drafted', $about, 'draft' );
		$guide   = $this->page( 'guide', $drafted );
		$this->trash_and_move_up( $about );
		$this->assertSame( 'drafted-2/guide', get_page_uri( $guide ), 'Precondition.' );
		$this->assertSame( [ 'about/drafted/guide' ], $this->ledger->paths_for( $guide ), 'Precondition.' );

		wp_untrash_post( $about );
		Harness::new_request();

		$this->assertSame( 'about/drafted/guide', get_page_uri( $guide ), 'Precondition.' );
		$this->assertSame( [], $this->ledger->paths_for( $guide ) );
	}

	public function test_a_bulk_edit_keeps_the_records_of_a_selected_subpage(): void {
		$target  = $this->page( 'target' );
		$members = $this->page( 'members', $target, 'private' );
		$guide   = $this->page( 'guide', $members );
		$this->save( $members, [ 'post_parent' => 0 ] );
		$this->assertSame( '/members/guide/', $this->visit( '/target/members/guide/' ), 'Precondition.' );

		$done = $this->bulk_edit( [ $members, $guide ], $target );
		Harness::new_request();

		$this->assertSame( [ $members, $guide ], $done['updated'], 'Precondition.' );
		$this->assertSame( 'target/guide', get_page_uri( $guide ), 'Precondition.' );
		$this->assertSame( '/target/guide/', $this->visit( '/target/members/guide/' ) );
		$this->assertSame( '/target/guide/', $this->visit( '/members/guide/' ) );
	}

	public function test_a_bulk_edit_keeps_the_records_below_two_selected_pages(): void {
		$target  = $this->page( 'target' );
		$members = $this->page( 'members', 0, 'private' );
		$section = $this->page( 'section', $members, 'private' );
		$guide   = $this->page( 'guide', $section );
		$this->save( $members, [ 'post_parent' => $target ] );
		$this->assertSame( '/target/members/section/guide/', $this->visit( '/members/section/guide/' ), 'Precondition.' );

		$done = $this->bulk_edit( [ $members, $section ], 0 );
		Harness::new_request();

		$this->assertSame( [ $members, $section ], $done['updated'], 'Precondition.' );
		$this->assertSame( 'section/guide', get_page_uri( $guide ), 'Precondition.' );
		$this->assertSame( '/section/guide/', $this->visit( '/target/members/section/guide/' ) );
		$this->assertSame( '/section/guide/', $this->visit( '/members/section/guide/' ) );
	}

	public function test_a_published_page_after_many_drafts_on_its_level_redirects(): void {
		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 3 );
		$section = $this->slugless();
		$drafted = [];
		foreach ( range( 1, 5 ) as $n ) {
			$drafted[] = $this->page( "draft-{$n}", $section, 'draft' );
		}
		$this->page( 'live', $section );
		foreach ( range( 6, 9 ) as $n ) {
			$this->page( "draft-{$n}", $drafted[0], 'draft' );
		}
		$this->page( 'deep', $drafted[0] );

		$this->save( $section, [ 'post_status' => 'publish' ] );

		$this->assertSame( '/new-section/live/', $this->visit( '/live/' ) );
		$this->assertSame( '/new-section/draft-1/deep/', $this->visit( '/draft-1/deep/' ) );
	}

	public function test_a_save_with_more_subpages_than_the_cap_says_so(): void {
		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 3 );
		$sentence = function ( int $subpages ): string {
			$members = $this->page( 'members', 0, 'private' );
			foreach ( range( 1, $subpages ) as $n ) {
				$this->page( "guide-{$n}", $members );
			}
			$this->save( $members, [ 'post_name' => 'club' ] );
			$change = (array) ( new Change_Log() )->latest( $this->user );
			return ( new Notices( new Change_Log(), new Queue(), new Pairs(), new Providers() ) )->change_notice( $change )['sentence'];
		};

		$this->assertSame( '3 old URLs now redirect to their new pages.', $sentence( 3 ) );
		$this->assertSame( '3+ old URLs now redirect to their new pages.', $sentence( 5 ) );
	}

	public function test_a_deleted_subpage_leaves_the_other_redirects_of_its_save(): void {
		$members = $this->page( 'members', 0, 'private' );
		$first   = $this->page( 'first', $members );
		$second  = $this->page( 'second', $members );
		$this->save( $members, [ 'post_name' => 'club' ] );

		wp_delete_post( $second, true );
		Harness::new_request();
		$this->assertSame( [ '/members/first/' => '/club/first/' ], $this->window()['pairs'] );
		$collect = fn(): array => ( new Pairs() )->collect_change( (array) ( new Change_Log() )->latest( $this->user ) );
		$this->assertFalse( $collect()['gone'] );

		wp_delete_post( $first, true );
		Harness::new_request();
		$this->assertTrue( $collect()['gone'], 'No page is left.' );
	}

	public function test_the_pages_with_changing_subpage_urls_are_found_together(): void {
		$front   = $this->page( 'home' );
		$members = $this->page( 'members', 0, 'private' );
		$drafted = $this->page( 'drafted', $members, 'draft' );
		$deeper  = $this->page( 'deeper', $drafted, 'draft' );
		$empty   = $this->page( 'empty', 0, 'draft' );
		$this->page( 'plans', $empty, 'draft' );
		$above = $this->page( 'above', 0, 'draft' );
		wp_update_post(
			[
				'ID'          => $front,
				'post_parent' => $above,
			]
		);
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front );
		$guide = $this->page( 'guide', $deeper );
		$ids   = [ $deeper, $drafted, $members, $empty, $above, $guide, $front ];
		$facts = static fn( array $of ): array => array_keys( array_filter( Subpage_Urls::of( array_map( 'get_post', $of ) ) ) );

		$this->assertSame( [ $deeper, $drafted, $members ], $facts( $ids ) );
		$this->assertSame( [ $members, $drafted, $deeper ], $facts( array_reverse( $ids ) ) );
		foreach ( $ids as $id ) {
			$this->assertSame( in_array( $id, [ $deeper, $drafted, $members ], true ) ? [ $id ] : [], $facts( [ $id ] ) );
		}

		$this->page( 'offers', $front );
		$this->assertSame( [ $above, $front ], $facts( [ $above, $front, $empty ] ), 'A page below the front page.' );
	}

	public function test_the_front_page_counts_only_with_a_published_page_below_it(): void {
		$front = $this->page( 'home' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front );
		$only    = static fn(): bool => Subpage_Urls::only_these_change( get_post( $front ) );
		$this->assertFalse( $only() );
		$drafted = $this->page( 'drafted', $front, 'draft' );
		$this->page( 'secret', $front, 'private' );
		$this->assertFalse( $only(), 'Its subpages have no public URL.' );

		$this->page( 'offers', $drafted );

		$this->assertTrue( $only(), 'A page below its draft is published.' );
		$this->assertFalse( Records::works_below( get_post( $front ) ), 'Its own redirects are for its own URL.' );
		$this->set_permalink_structure( '' );
		$this->assertFalse( $only(), 'Plain permalinks never change.' );
	}

	public function test_the_summary_says_which_urls_change(): void {
		$overview = new Overview( new Providers(), new Change_Log() );
		$facts    = static fn( int $id ): array => array_intersect_key( $overview->describe( get_post( $id ) ), array_flip( [ 'urls_change', 'subpages_only' ] ) );
		$members  = $this->page( 'members', 0, 'private' );
		$none     = [
			'urls_change'   => false,
			'subpages_only' => false,
		];
		$this->assertSame( $none, $facts( $members ) );
		$guide = $this->page( 'guide', $members );

		$this->assertEquals( [ 'subpages_only' => true ] + $none, $facts( $members ) );
		$this->assertSame( [ 'urls_change' => true ] + $none, $facts( $guide ) );
		$this->set_permalink_structure( '' );
		$this->assertSame( $none, $facts( $members ), 'Plain permalinks never change.' );
	}

	public function test_the_trash_window_sees_the_published_page_below_a_private_subpage(): void {
		$about   = $this->page( 'about' );
		$members = $this->page( 'members', $about, 'private' );
		$this->page( 'guide', $members );
		$request = new \WP_REST_Request( 'POST', '/kiln-hierarchy-guard/v1/trash-preview' );
		$request->set_body_params( [ 'ids' => [ $about ] ] );

		$page = rest_do_request( $request )->get_data()['pages'][0];

		$this->assertSame(
			[
				'from'   => '/about/members/guide/',
				'to'     => '/members/guide/',
				'kept'   => '/about__trashed/members/guide/',
				'direct' => false,
			],
			$page['example']
		);
	}
}
