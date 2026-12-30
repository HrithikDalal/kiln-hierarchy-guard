<?php
/**
 * Tests for the REST routes of the current user's latest change.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Admin\Csv_Download;
use KilnHierarchyGuard\Batch\Queue;
use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Recent_Records;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Redirects\Pairs;
use KilnHierarchyGuard\Root_List;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Trash\Change_Log;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\REST\Changes_Controller
 */
final class ChangesControllerTest extends WP_UnitTestCase {

	use Trash_Fixtures;

	/**
	 * Page IDs, keyed by slug.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	private int $admin;

	private string $change_id;

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings::OPTION );
		delete_option( Root_List::OPTION );
		Post_Types::reset();
		Harness::new_request();
		$this->set_permalink_structure( '/%postname%/' );
		$this->admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin );
		$this->ids = $this->make_tree();
		wp_trash_post( $this->ids['about'] );
		$this->change_id = (string) ( new Change_Log() )->latest( $this->admin )['id'];
	}

	public function tear_down(): void {
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	/**
	 * Sends a GET request.
	 *
	 * @param string              $route  Route without the namespace.
	 * @param array<string,mixed> $params Query parameters.
	 * @return WP_REST_Response
	 */
	private function get( string $route, array $params = [] ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/kiln-hierarchy-guard/v1' . $route );
		$request->set_query_params( $params );
		return rest_do_request( $request );
	}

	public function test_the_pairs_of_the_user_s_last_trash(): void {
		$data = $this->get( '/changes/' . $this->change_id . '/pairs' )->get_data();

		$this->assertSame( 3, $data['total'] );
		$this->assertSame( [ '/company/about/history/', '/company/about/team/', '/company/about/team/leadership/' ], array_column( $data['pairs'], 'old' ) );
		$this->assertSame( [ '/company/about/' ], array_column( $data['unresolved'], 'old' ) );
		$this->assertSame( Csv_Download::url( $this->change_id, 'generic' ), $data['csv'], 'Where the modal’s button downloads them.' );
		$this->assertFalse( $data['capped'], 'While the page is in the Trash, the list is complete.' );
		$this->assertSame(
			[
				'status'   => 'warning',
				'sentence' => '3 old URLs may now show “Page not found”.',
				'view'     => 'View redirects (3)',
				'setup'    => admin_url( 'options-general.php?page=kiln-hierarchy-guard#kiln-hierarchy-guard-mode-redirect' ),
			],
			$data['notice'],
			'The notice the list screen prints for this change, for the scripts to show.'
		);
	}

	/**
	 * Returns the layouts of redirect plugins with the URLs of the first pair and of
	 * the first unresolved URL on a site in the folder /blog.
	 *
	 * @return array<string,array{0:string,1:string,2:string,3:string}>
	 */
	public static function layouts_in_a_folder(): array {
		return [
			'Redirection'           => [ 'redirection', '/blog/company/about/history/', '/blog/company/history/', '/blog/company/about/' ],
			'Safe Redirect Manager' => [ 'srm', '/company/about/history/', 'http://example.org/blog/company/history/', '/company/about/' ],
			'301 Redirects'         => [ 'eps-301', 'company/about/history/', '/blog/company/history/', 'company/about/' ],
			'Simple 301 Redirects'  => [ 'simple-301', '/company/about/history/', '/company/history/', '/company/about/' ],
			'no plugin of its own'  => [ 'generic', '/company/about/history/', '/company/history/', '/company/about/' ],
		];
	}

	/**
	 * @dataProvider layouts_in_a_folder
	 *
	 * @param string $layout Key of Csv::LAYOUTS.
	 * @param string $old    Expected old URL of the first pair.
	 * @param string $target Expected target of the first pair.
	 * @param string $trashed Expected old URL of the trashed page.
	 */
	public function test_on_a_site_in_a_folder_the_pairs_have_the_urls_of_the_csv( string $layout, string $old, string $target, string $trashed ): void {
		$this->with_layout( $layout );
		add_filter( 'pre_option_home', static fn(): string => 'http://example.org/blog' );

		$data = $this->get( '/changes/' . $this->change_id . '/pairs' )->get_data();

		$this->assertSame( [ $old, $target ], [ $data['pairs'][0]['old'], $data['pairs'][0]['new'] ] );
		$this->assertSame( [ $trashed ], array_column( $data['unresolved'], 'old' ) );
		$this->assertStringContainsString( 'format=' . $layout, $data['csv'] );
		$csv = Harness::csv( $layout, ( new Pairs() )->all( ( new Pairs() )->collect_change( ( new Change_Log() )->latest( $this->admin ) ) ) );
		foreach ( $data['pairs'] as $pair ) {
			$this->assertStringContainsString( $pair['old'] . ',' . $pair['new'], $csv, 'The CSV has the same URLs.' );
		}
	}

	public function test_on_a_site_at_the_root_of_its_domain_the_pairs_stay_paths(): void {
		$this->with_layout( 'srm' );
		$data = $this->get( '/changes/' . $this->change_id . '/pairs' )->get_data();
		$this->assertSame( [ '/company/about/history/', '/company/history/' ], [ $data['pairs'][0]['old'], $data['pairs'][0]['new'] ] );
	}

	/**
	 * Has a redirect plugin with the given CSV layout detected.
	 *
	 * @param string $layout Key of Csv::LAYOUTS.
	 */
	private function with_layout( string $layout ): void {
		add_filter(
			'kiln_hierarchy_guard_redirect_providers',
			static fn(): array => [
				'some' => [
					'name'   => 'Some Redirects',
					'active' => true,
					'url'    => admin_url( 'tools.php?page=some' ),
					'csv'    => $layout,
				],
			]
		);
	}

	public function test_the_pairs_say_whether_a_background_job_still_moves_subpages(): void {
		$this->assertFalse( $this->get( '/changes/' . $this->change_id . '/pairs' )->get_data()['moving'] );

		Harness::new_request();
		wp_untrash_post( $this->ids['about'] );
		wp_update_post(
			[
				'ID'          => $this->ids['about'],
				'post_status' => 'publish',
			]
		);
		add_filter( 'kiln_hierarchy_guard_batch_threshold', static fn(): int => 1 );
		Harness::new_request();
		wp_trash_post( $this->ids['about'] );
		$log    = new Change_Log();
		$change = $log->latest( $this->admin );
		$job    = ( new Queue() )->load( $this->ids['about'] );
		$this->assertNotNull( $job, 'Precondition: one of two subpages is left for the job.' );

		$this->assertTrue( $this->get( '/changes/' . $change['id'] . '/pairs' )->get_data()['moving'] );

		$log->failed( $job );
		$this->assertFalse( $this->get( '/changes/' . $change['id'] . '/pairs' )->get_data()['moving'], 'The job stopped because of an error.' );
	}

	public function test_pairs_whose_ledger_read_fails_answer_an_error_the_scripts_word_and_are_not_kept(): void {
		// Empty cache.
		wp_cache_flush();
		$facts = static fn( string $query ): bool => str_starts_with( $query, 'SELECT pm.meta_key, pm.post_id, pm.meta_value, p.post_status FROM' );

		$failed = Harness::while_failing( $facts, fn(): WP_REST_Response => $this->get( '/changes/' . $this->change_id . '/pairs' ) );

		$this->assertSame( 503, $failed->get_status(), 'Not a list of none.' );
		$this->assertSame( 'kiln_hierarchy_guard_unreadable', $failed->get_data()['code'] );
		$this->assertSame( '', $failed->get_data()['message'], 'The scripts say the redirects couldn’t be loaded, in their own words.' );
		$this->assertSame( 3, $this->get( '/changes/' . $this->change_id . '/pairs' )->get_data()['total'], 'The next request builds the list again: the failure was not kept.' );
	}

	/**
	 * Start of each query that a change's list needs, except the ledger's.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function list_reads(): array {
		return [
			'the roots\' statuses' => [ 'SELECT ID, post_status FROM' ],
			'their moved markers'  => [ 'SELECT meta_key, post_id, meta_value FROM' ],
			'the pages under them' => [ 'SELECT ID, post_parent, post_name, post_status FROM' ],
			'the pages at a path'  => [ 'SELECT ID, post_name, post_parent, post_type FROM' ],
		];
	}

	/**
	 * @dataProvider list_reads
	 *
	 * @param string $start Start of the failing query.
	 */
	public function test_pairs_whose_other_read_fails_say_neither_gone_nor_none_and_are_not_kept( string $start ): void {
		wp_cache_flush();
		$read = static fn( string $query ): bool => str_starts_with( $query, $start );

		$failed = Harness::while_failing( $read, fn(): WP_REST_Response => $this->get( '/changes/' . $this->change_id . '/pairs' ) );

		$this->assertSame( [ 503, 'kiln_hierarchy_guard_unreadable' ], [ $failed->get_status(), $failed->get_data()['code'] ?? null ], 'Not "A page they belong to was permanently deleted", nor a list of none.' );
		$this->assertSame( 3, $this->get( '/changes/' . $this->change_id . '/pairs' )->get_data()['total'], 'The next request builds the list again.' );
	}

	public function test_the_pairs_route_s_notice_is_the_one_the_list_prints_whatever_the_page_asked(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );

		$data = $this->get(
			'/changes/' . $this->change_id . '/pairs',
			[
				'page'     => 2,
				'per_page' => 1,
			]
		)->get_data();

		$this->assertSame(
			[
				'status'   => 'success',
				'sentence' => '3 old URLs now redirect to their new pages.',
				'view'     => '',
				'setup'    => '',
			],
			$data['notice']
		);
	}

	/**
	 * Asserts that the route reports a page that was permanently deleted.
	 *
	 * @param string $change_id Change ID.
	 */
	private function assert_deleted_for_good( string $change_id ): void {
		$response = $this->get( '/changes/' . $change_id . '/pairs' );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'kiln_hierarchy_guard_change_gone', $response->get_data()['code'] );
		$this->assertSame( 'These redirects are no longer available. A page they belong to was permanently deleted.', $response->get_data()['message'] );
	}

	public function test_a_trash_whose_page_was_deleted_for_good_is_gone(): void {
		Harness::new_request();
		wp_delete_post( $this->ids['about'], true );

		$this->assert_deleted_for_good( $this->change_id );
	}

	public function test_a_trash_with_one_page_deleted_for_good_is_gone(): void {
		$careers = $this->page( 'careers', $this->ids['company'] );
		$this->page( 'jobs', $careers );
		$services = $this->page( 'services', $this->ids['company'] );
		$this->page( 'design', $services );
		// Trash two pages in one request.
		Harness::new_request();
		wp_trash_post( $careers );
		wp_trash_post( $services );
		$change = (string) ( new Change_Log() )->latest( $this->admin )['id'];
		Harness::new_request();
		$this->assertSame( 2, $this->get( '/changes/' . $change . '/pairs' )->get_data()['total'], 'Precondition: both are listed while in the Trash.' );

		wp_delete_post( $careers, true );

		$this->assert_deleted_for_good( $change );
	}

	public function test_a_save_whose_page_was_deleted_for_good_is_gone(): void {
		$careers = $this->page( 'careers', $this->ids['company'] );
		$this->page( 'jobs', $careers );
		Harness::new_request();
		wp_update_post(
			[
				'ID'        => $careers,
				'post_name' => 'join-us',
			]
		);
		$change = (string) ( new Change_Log() )->latest( $this->admin )['id'];
		Harness::new_request();
		$this->assertSame( 2, $this->get( '/changes/' . $change . '/pairs' )->get_data()['total'], 'Precondition: the page and its subpage are listed.' );

		// Another administrator trashes and deletes the page.
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		wp_trash_post( $careers );
		Harness::new_request();
		wp_delete_post( $careers, true );
		Harness::new_request();
		wp_set_current_user( $this->admin );

		$this->assert_deleted_for_good( $change );
	}

	public function test_another_user_cannot_read_the_change(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$response = $this->get( '/changes/' . $this->change_id . '/pairs' );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'kiln_hierarchy_guard_change_gone', $response->get_data()['code'] );
	}

	public function test_an_older_change_is_gone(): void {
		$this->assertSame( 404, $this->get( '/changes/' . wp_generate_uuid4() . '/pairs' )->get_status() );
	}

	public function test_a_visitor_is_refused(): void {
		wp_set_current_user( 0 );

		$this->assertSame( 401, $this->get( '/changes/' . $this->change_id . '/pairs' )->get_status() );
	}

	/**
	 * Roles that can't edit pages.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function roles_that_edit_no_page(): array {
		return [
			'a subscriber'                             => [ 'subscriber' ],
			'an author, who edits posts but not pages' => [ 'author' ],
		];
	}

	/**
	 * @dataProvider roles_that_edit_no_page
	 *
	 * @param string $role Role.
	 */
	public function test_a_user_who_can_edit_no_page_is_refused( string $role ): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );

		$this->assertSame( 403, $this->get( '/changes/' . $this->change_id . '/pairs' )->get_status() );
	}

	public function test_an_editor_reads_the_pairs_of_their_own_change(): void {
		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );
		wp_trash_post( $this->ids['team'] );
		$change = (string) ( new Change_Log() )->latest( $editor )['id'];

		$this->assertSame( 200, $this->get( '/changes/' . $change . '/pairs' )->get_status() );
		$this->assertSame( 404, $this->get( '/changes/' . $this->change_id . '/pairs' )->get_status(), 'Another user’s change is still gone.' );
	}

	public function test_a_user_who_edits_one_page_by_a_grant_reads_their_own_change(): void {
		// Let the user edit one page through map_meta_cap.
		$user = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$team = $this->ids['team'];
		add_filter(
			'map_meta_cap',
			static fn( array $caps, string $cap, int $user_id, array $args ): array => $user === $user_id && in_array( $cap, [ 'edit_post', 'delete_post' ], true ) && (int) ( $args[0] ?? 0 ) === $team ? [ 'exist' ] : $caps,
			10,
			4
		);
		wp_set_current_user( $user );
		$this->assertFalse( current_user_can( 'edit_pages' ), 'Precondition: no edit_pages.' );
		wp_trash_post( $team );
		$change = (string) ( new Change_Log() )->latest( $user )['id'];

		$this->assertSame( 200, $this->get( '/changes/' . $change . '/pairs' )->get_status() );
		$this->assertSame( 404, $this->get( '/changes/' . $this->change_id . '/pairs' )->get_status(), 'Another user’s change is still gone.' );
		$this->assertSame( 'These redirects are no longer available. A later change replaced them. Each change’s redirects are listed for 30 minutes.', $this->get( '/changes/' . wp_generate_uuid4() . '/pairs' )->get_data()['message'], 'Any change but their latest says why it is gone.' );
	}

	public function test_the_pairs_of_a_save(): void {
		Harness::new_request();
		add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
		wp_untrash_post( $this->ids['about'] );
		Harness::new_request();
		$this->assertSame( 200, $this->rest_save( $this->ids['company'], 'firm' ) );
		$change = ( new Change_Log() )->latest( $this->admin );
		$this->assertSame( 'save', $change['action'] );
		Harness::new_request();

		$data = $this->get( '/changes/' . $change['id'] . '/pairs', [ 'per_page' => 2 ] )->get_data();
		$this->assertSame( 5, $data['total'] );
		$this->assertSame( 3, $data['pages'] );
		$this->assertSame(
			[
				[
					'old'       => '/company/',
					'new'       => '/firm/',
					'temporary' => false,
				],
				[
					'old'       => '/company/about/',
					'new'       => '/firm/about/',
					'temporary' => false,
				],
			],
			$data['pairs']
		);
		$this->assertSame( 404, $this->get( '/changes/' . $this->change_id . '/pairs' )->get_status(), 'The save replaced the trash.' );
	}

	/**
	 * Invalid paging parameters.
	 *
	 * @return array<string,array{0:array<string,mixed>,1:string}>
	 */
	public static function crafted_paging(): array {
		return [
			'page zero'             => [ [ 'page' => '0' ], 'page' ],
			'page negative'         => [ [ 'page' => '-1' ], 'page' ],
			'page not a number'     => [ [ 'page' => 'two' ], 'page' ],
			'page a fraction'       => [ [ 'page' => '1.5' ], 'page' ],
			'page empty'            => [ [ 'page' => '' ], 'page' ],
			'page an array'         => [ [ 'page' => [ '1' ] ], 'page' ],
			'page slashed'          => [ [ 'page' => "1\\'" ], 'page' ],
			'per page zero'         => [ [ 'per_page' => '0' ], 'per_page' ],
			'per page past 1000'    => [ [ 'per_page' => '1001' ], 'per_page' ],
			'per page not a number' => [ [ 'per_page' => 'two' ], 'per_page' ],
			'per page empty'        => [ [ 'per_page' => '' ], 'per_page' ],
			'per page slashed'      => [ [ 'per_page' => "2\\'" ], 'per_page' ],
			'per page an array'     => [ [ 'per_page' => [ '2' ] ], 'per_page' ],
		];
	}

	/**
	 * @dataProvider crafted_paging
	 *
	 * @param array<string,mixed> $query Query parameters.
	 * @param string              $param Name of the invalid parameter.
	 */
	public function test_paging_the_notice_never_sends_is_refused( array $query, string $param ): void {
		$response = $this->get( '/changes/' . $this->change_id . '/pairs', $query );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		$this->assertSame( [ $param ], array_keys( $response->get_data()['data']['params'] ) );
	}

	/**
	 * Valid paging parameters and the old URLs that they return.
	 *
	 * @return array<string,array{0:array<string,mixed>,1:array<int,string>}>
	 */
	public static function paging_read_as_spelled(): array {
		return [
			'none'                                   => [ [], [ '/company/about/history/', '/company/about/team/', '/company/about/team/leadership/' ] ],
			'one per page'                           => [ [ 'per_page' => '1' ], [ '/company/about/history/' ] ],
			'the second page'                        => [
				[
					'page'     => '2',
					'per_page' => '1',
				],
				[ '/company/about/team/' ],
			],
			'a page past the last reads as the last' => [
				[
					'page'     => '9',
					'per_page' => '1',
				],
				[ '/company/about/team/leadership/' ],
			],
			'per page at 1000'                       => [ [ 'per_page' => '1000' ], [ '/company/about/history/', '/company/about/team/', '/company/about/team/leadership/' ] ],
		];
	}

	/**
	 * @dataProvider paging_read_as_spelled
	 *
	 * @param array<string,mixed> $query Query parameters.
	 * @param array<int,string>   $olds  Expected old URLs.
	 */
	public function test_paging_is_read_as_the_numbers_it_spells( array $query, array $olds ): void {
		$response = $this->get( '/changes/' . $this->change_id . '/pairs', $query );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $olds, array_column( $response->get_data()['pairs'], 'old' ) );
	}

	/**
	 * Filtered count caps, with the largest allowed page size and one that is too
	 * large.
	 *
	 * @return array<string,array{0:int,1:string,2:string}>
	 */
	public static function filtered_caps(): array {
		return [
			'raised to 1,500' => [ 1500, '1500', '1501' ],
			'lowered to 10'   => [ 10, '1000', '1001' ],
		];
	}

	/**
	 * The routes read the cap when they are registered, so the REST server is
	 * created again before and after the test.
	 *
	 * @dataProvider filtered_caps
	 *
	 * @param int    $cap      Filtered count cap.
	 * @param string $largest  Largest allowed page size.
	 * @param string $too_many Page size that is too large.
	 */
	public function test_the_largest_page_size_follows_a_filtered_count_cap_down_to_1000( int $cap, string $largest, string $too_many ): void {
		$filter                    = static fn(): int => $cap;
		add_filter( 'kiln_hierarchy_guard_count_cap', $filter );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Core's REST server, reset for the test.
		try {
			$taken   = $this->get( '/changes/' . $this->change_id . '/pairs', [ 'per_page' => $largest ] );
			$refused = $this->get( '/changes/' . $this->change_id . '/pairs', [ 'per_page' => $too_many ] );
		} finally {
			remove_filter( 'kiln_hierarchy_guard_count_cap', $filter );
			$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Core's REST server, reset after the test.
		}

		$this->assertSame( 200, $taken->get_status() );
		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( [ 'per_page' ], array_keys( $refused->get_data()['data']['params'] ) );
	}

	public function test_a_change_id_the_notice_never_sends_is_refused(): void {
		$upper = $this->get( '/changes/' . strtoupper( $this->change_id ) . '/pairs' );
		$this->assertSame( 400, $upper->get_status(), 'The ID in capitals is no UUID as WordPress reads one.' );
		$this->assertSame( 'rest_invalid_param', $upper->get_data()['code'] );

		$dashes = $this->get( '/changes/' . str_repeat( '-', 36 ) . '/pairs' );
		$this->assertSame( 400, $dashes->get_status(), '36 characters the route takes, but no UUID.' );
		$this->assertSame( 'rest_invalid_param', $dashes->get_data()['code'] );

		$this->assertSame( 404, $this->get( '/changes/' . $this->change_id . 'a/pairs' )->get_status(), 'One character too many.' );
		$this->assertSame( 200, $this->get( '/changes/' . $this->change_id . '/pairs' )->get_status(), 'The ID as sent is read.' );
	}

	public function test_the_same_pairs_asked_twice_answer_the_same(): void {
		$this->assertSame( $this->get( '/changes/' . $this->change_id . '/pairs' )->get_data(), $this->get( '/changes/' . $this->change_id . '/pairs' )->get_data() );
	}

	public function test_the_gone_message_says_a_later_change_replaced_them_and_how_long_they_are_kept(): void {
		$response = $this->get( '/changes/' . wp_generate_uuid4() . '/pairs' );

		$this->assertSame( 'These redirects are no longer available. A later change replaced them. Each change’s redirects are listed for 30 minutes. Find them in Settings › Hierarchy Guard, on the Redirects tab. You can download them there as a CSV.', $response->get_data()['message'] );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$response = $this->get( '/changes/' . $this->change_id . '/pairs' );
		$this->assertSame( 'These redirects are no longer available. Each change’s redirects are listed for 30 minutes.', $response->get_data()['message'], 'Only a user who can open the Redirects tab is sent there.' );
	}

	public function test_the_gone_message_of_an_expired_change_says_only_how_long_they_are_kept(): void {
		// A new request after the change has expired.
		Harness::new_request();
		delete_transient( Change_Log::key( $this->admin ) );

		$response = $this->get( '/changes/' . $this->change_id . '/pairs' );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'These redirects are no longer available. Each change’s redirects are listed for 30 minutes. Find them in Settings › Hierarchy Guard, on the Redirects tab. You can download them there as a CSV.', $response->get_data()['message'], 'Nothing replaced them.' );
	}

	public function test_the_gone_message_names_the_download_only_where_it_has_lines(): void {
		$this->set_permalink_structure( '' );
		$response = $this->get( '/changes/' . wp_generate_uuid4() . '/pairs' );

		$this->assertStringEndsWith( ' Find them in Settings › Hierarchy Guard, on the Redirects tab.', $response->get_data()['message'], 'With plain permalinks, the file would be empty.' );
	}

	public function test_the_gone_message_leaves_out_the_download_while_the_first_list_is_built(): void {
		update_option( Recent_Records::STATE, 'building' );
		$response = $this->get( '/changes/' . wp_generate_uuid4() . '/pairs' );

		$this->assertStringEndsWith( ' Find them in Settings › Hierarchy Guard, on the Redirects tab.', $response->get_data()['message'], 'The tab has no button yet.' );
	}

	public function test_the_gone_message_names_the_tab_only_while_it_lists_redirects(): void {
		$this->assertTrue( Ledger::has_any_record(), 'Precondition.' );
		$ledger = new Ledger();
		foreach ( $this->ids as $id ) {
			foreach ( $ledger->paths_for( $id ) as $path ) {
				$ledger->forget( $id, $path );
			}
		}
		$this->assertFalse( Ledger::has_any_record(), 'Precondition.' );

		$response = $this->get( '/changes/' . wp_generate_uuid4() . '/pairs' );

		$this->assertStringEndsWith( ' are listed for 30 minutes.', $response->get_data()['message'] );
	}

	public function test_the_pairs_route_reads_the_change_once(): void {
		Harness::new_request();
		$reads = 0;
		add_filter(
			'pre_transient_kiln_hierarchy_guard_change_' . $this->admin,
			static function ( $value ) use ( &$reads ) {
				++$reads;
				return $value;
			}
		);

		$this->assertSame( 200, $this->get( '/changes/' . $this->change_id . '/pairs' )->get_status() );

		$this->assertSame( 1, $reads );
	}
}
