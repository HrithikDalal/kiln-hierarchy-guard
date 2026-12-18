<?php
/**
 * REST routes about the current user's last change.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\REST\Csv_Download;
use KilnHierarchyGuard\Root_List;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Trash\Change_Log;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\REST\Changes_Controller
 * @covers \KilnHierarchyGuard\REST\Csv_Download
 */
final class ChangesControllerTest extends WP_UnitTestCase {

	use Trash_Fixtures;

	/**
	 * Page IDs.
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
	 * Runs a GET request.
	 *
	 * @param string              $route  Route under the plugin's namespace.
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
		$this->assertFalse( $data['capped'], 'While the page is in the Trash, the list is complete.' );
		$this->assertSame(
			[
				'status'   => 'warning',
				'sentence' => '3 old URLs may now show “Page not found”.',
				'view'     => 'View redirects (3)',
				'setup'    => admin_url( 'options-general.php?page=kiln-hierarchy-guard#kiln-hierarchy-guard-redirects' ),
			],
			$data['notice'],
			'The notice the list screen prints for this change, for the scripts to show.'
		);
	}

	public function test_pairs_whose_ledger_read_fails_answer_an_error_the_scripts_word_and_are_not_kept(): void {
		// Nothing built yet, as on a cold cache.
		wp_cache_flush();
		$facts = static fn( string $query ): bool => str_starts_with( $query, 'SELECT pm.meta_key, pm.post_id, pm.meta_value, p.post_status FROM' );

		$failed = Harness::while_failing( $facts, fn(): WP_REST_Response => $this->get( '/changes/' . $this->change_id . '/pairs' ) );

		$this->assertSame( 503, $failed->get_status(), 'Not a list of none.' );
		$this->assertSame( 'kiln_hierarchy_guard_unreadable', $failed->get_data()['code'] );
		$this->assertSame( '', $failed->get_data()['message'], 'The scripts say the redirects couldn’t be loaded, in their own words.' );
		$this->assertSame( 3, $this->get( '/changes/' . $this->change_id . '/pairs' )->get_data()['total'], 'The next request builds the list again: the failure was not kept.' );
	}

	/**
	 * The reads a change's list is built from besides the ledger's: the
	 * roots' statuses, their moved markers, the pages under them, and the
	 * pages at the paths the list asks about.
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
	 * @param string $start How the failing read's query starts.
	 */
	public function test_pairs_whose_other_read_fails_say_neither_gone_nor_none_and_are_not_kept( string $start ): void {
		wp_cache_flush();
		$read = static fn( string $query ): bool => str_starts_with( $query, $start );

		$failed = Harness::while_failing( $read, fn(): WP_REST_Response => $this->get( '/changes/' . $this->change_id . '/pairs' ) );

		$this->assertSame( [ 503, 'kiln_hierarchy_guard_unreadable' ], [ $failed->get_status(), $failed->get_data()['code'] ?? null ], 'Not "A page they belong to was deleted for good", nor a list of none.' );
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
	 * Asserts that the pairs and CSV routes of a change say a page its
	 * redirects belong to was deleted for good.
	 *
	 * @param string $change_id Change ID.
	 */
	private function assert_deleted_for_good( string $change_id ): void {
		foreach ( [ 'pairs', 'csv' ] as $route ) {
			$response = $this->get( '/changes/' . $change_id . '/' . $route, [ 'format' => 'generic' ] );

			$this->assertSame( 404, $response->get_status(), $route );
			$this->assertSame( 'kiln_hierarchy_guard_change_gone', $response->get_data()['code'], $route );
			$this->assertSame( 'These redirects are no longer available. A page they belong to was deleted for good.', $response->get_data()['message'], $route );
		}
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
		// One request, one change with two roots.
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

		// Another admin trashes it, which records no change for this one, then deletes it for good.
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
	 * Roles that can edit no page.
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

		foreach ( [ 'pairs', 'csv' ] as $route ) {
			$this->assertSame( 403, $this->get( '/changes/' . $this->change_id . '/' . $route )->get_status(), $route );
		}
	}

	public function test_an_editor_reads_the_pairs_and_the_csv_of_their_own_change(): void {
		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );
		wp_trash_post( $this->ids['team'] );
		$change = (string) ( new Change_Log() )->latest( $editor )['id'];

		foreach ( [ 'pairs', 'csv' ] as $route ) {
			$this->assertSame( 200, $this->get( '/changes/' . $change . '/' . $route )->get_status(), $route );
		}
		$this->assertSame( 404, $this->get( '/changes/' . $this->change_id . '/pairs' )->get_status(), 'Another user’s change is still gone.' );
	}

	public function test_a_user_who_edits_one_page_by_a_grant_reads_their_own_change(): void {
		// A per-page grant, as a permissions plugin gives through map_meta_cap, with no edit_pages.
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

		foreach ( [ 'pairs', 'csv' ] as $route ) {
			$this->assertSame( 200, $this->get( '/changes/' . $change . '/' . $route )->get_status(), $route );
			$this->assertSame( 404, $this->get( '/changes/' . $this->change_id . '/' . $route )->get_status(), $route . ': another user’s change is still gone.' );
		}
		$this->assertSame( 'These redirects are no longer available. A later change replaced them. Each change’s redirects are listed for 30 minutes.', $this->get( '/changes/' . wp_generate_uuid4() . '/pairs' )->get_data()['message'], 'Any change but their latest says why it is gone.' );
	}

	public function test_the_csv_of_the_change(): void {
		$response = $this->get( '/changes/' . $this->change_id . '/csv', [ 'format' => 'generic' ] );

		$this->assertSame( "source,target,code\r\n/company/about/history/,/company/history/,302\r\n/company/about/team/,/company/team/,302\r\n/company/about/team/leadership/,/company/team/leadership/,302\r\n", $response->get_data(), 'Restoring about would move its subpages back, so the server answers 302.' );
	}

	public function test_the_pairs_and_the_csv_of_a_save(): void {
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
		$this->assertSame(
			"source,target,regex,code\r\n/company/,/firm/,0,301\r\n/company/about/,/firm/about/,0,301\r\n/company/about/history/,/firm/about/history/,0,301\r\n/company/about/team/,/firm/about/team/,0,301\r\n/company/about/team/leadership/,/firm/about/team/leadership/,0,301\r\n",
			$this->get( '/changes/' . $change['id'] . '/csv', [ 'format' => 'redirection' ] )->get_data()
		);
		$this->assertSame( 404, $this->get( '/changes/' . $this->change_id . '/csv' )->get_status(), 'The save replaced the trash.' );
	}

	public function test_the_csv_route_answers_with_a_flagged_csv_body(): void {
		$request = new WP_REST_Request( 'GET', '/kiln-hierarchy-guard/v1/changes/' . $this->change_id . '/csv' );
		$request->set_query_params( [ 'format' => 'redirection' ] );

		$response = rest_do_request( $request );
		$headers  = $response->get_headers();

		$this->assertSame( 'text/csv; charset=utf-8', $headers['Content-Type'] );
		$this->assertStringContainsString( 'attachment; filename="kiln-hierarchy-guard-redirects-redirection-', $headers['Content-Disposition'] );
		$this->assertStringStartsWith( "source,target,regex,code\r\n/company/about/history/,/company/history/,0,302\r\n", $response->get_data() );

		ob_start();
		$served = ( new Csv_Download() )->serve( false, $response, $request );
		$body   = (string) ob_get_clean();

		$this->assertTrue( $served );
		$this->assertSame( $response->get_data(), $body );
	}

	public function test_a_fields_parameter_on_the_csv_route_still_gives_the_csv(): void {
		$request = new WP_REST_Request( 'GET', '/kiln-hierarchy-guard/v1/changes/' . $this->change_id . '/csv' );
		$request->set_query_params(
			[
				'format'  => 'redirection',
				'_fields' => 'source',
			]
		);

		// What the REST server runs on the response before serving it; core's
		// filter is attached on rest_api_init, which earlier tests may have run.
		add_filter( 'rest_post_dispatch', 'rest_filter_response_fields', 10, 3 );
		$response = apply_filters( 'rest_post_dispatch', rest_ensure_response( rest_do_request( $request ) ), rest_get_server(), $request ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook, run the way the REST server runs it.

		$this->assertSame( 200, $response->get_status() );
		$this->assertStringStartsWith( "source,target,regex,code\r\n/company/about/history/,/company/history/,0,302\r\n", $response->get_data() );
	}

	/**
	 * Paging values the notice never sends, each refused.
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
	 * @param array<string,mixed> $query The query.
	 * @param string              $param The parameter refused.
	 */
	public function test_paging_the_notice_never_sends_is_refused( array $query, string $param ): void {
		$response = $this->get( '/changes/' . $this->change_id . '/pairs', $query );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		$this->assertSame( [ $param ], array_keys( $response->get_data()['data']['params'] ) );
	}

	/**
	 * Paging values read as the numbers they spell.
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
	 * @param array<string,mixed> $query The query.
	 * @param array<int,string>   $olds  The old URLs listed.
	 */
	public function test_paging_is_read_as_the_numbers_it_spells( array $query, array $olds ): void {
		$response = $this->get( '/changes/' . $this->change_id . '/pairs', $query );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $olds, array_column( $response->get_data()['pairs'], 'old' ) );
	}

	/**
	 * A count cap filtered up or down, and the largest page size the pairs
	 * route takes under it: the cap, but never less than 1,000.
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
	 * The routes read the cap when they register, so the REST server is
	 * built again under the filter, and once more after it.
	 *
	 * @dataProvider filtered_caps
	 *
	 * @param int    $cap      The filtered count cap.
	 * @param string $largest  The largest page size taken.
	 * @param string $too_many One more, refused.
	 */
	public function test_the_largest_page_size_follows_a_filtered_count_cap_down_to_1000( int $cap, string $largest, string $too_many ): void {
		$filter                    = static fn(): int => $cap;
		add_filter( 'kiln_hierarchy_guard_count_cap', $filter );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Core's REST server, dropped so the next request builds it again.
		try {
			$taken   = $this->get( '/changes/' . $this->change_id . '/pairs', [ 'per_page' => $largest ] );
			$refused = $this->get( '/changes/' . $this->change_id . '/pairs', [ 'per_page' => $too_many ] );
		} finally {
			remove_filter( 'kiln_hierarchy_guard_count_cap', $filter );
			$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- As above, back to the unfiltered routes.
		}

		$this->assertSame( 200, $taken->get_status() );
		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( [ 'per_page' ], array_keys( $refused->get_data()['data']['params'] ) );
	}

	public function test_a_change_id_the_notice_never_sends_is_refused(): void {
		foreach ( [ 'pairs', 'csv' ] as $route ) {
			$upper = $this->get( '/changes/' . strtoupper( $this->change_id ) . '/' . $route );
			$this->assertSame( 400, $upper->get_status(), $route . ': the ID in capitals is no UUID as WordPress reads one.' );
			$this->assertSame( 'rest_invalid_param', $upper->get_data()['code'], $route );

			$dashes = $this->get( '/changes/' . str_repeat( '-', 36 ) . '/' . $route );
			$this->assertSame( 400, $dashes->get_status(), $route . ': 36 characters the route takes, but no UUID.' );
			$this->assertSame( 'rest_invalid_param', $dashes->get_data()['code'], $route );

			$this->assertSame( 404, $this->get( '/changes/' . $this->change_id . 'a/' . $route )->get_status(), $route . ': one character too many.' );
		}
		$this->assertSame( 200, $this->get( '/changes/' . $this->change_id . '/pairs' )->get_status(), 'The ID as sent is read.' );
	}

	public function test_the_same_pairs_asked_twice_answer_the_same(): void {
		$this->assertSame( $this->get( '/changes/' . $this->change_id . '/pairs' )->get_data(), $this->get( '/changes/' . $this->change_id . '/pairs' )->get_data() );
		$this->assertSame( $this->get( '/changes/' . $this->change_id . '/csv' )->get_data(), $this->get( '/changes/' . $this->change_id . '/csv' )->get_data() );
	}

	/**
	 * Layouts the download offers no button for.
	 *
	 * @return array<string,array{0:mixed}>
	 */
	public static function crafted_formats(): array {
		return [
			'unknown'          => [ 'excel' ],
			'wrong case'       => [ 'Yoast' ],
			'trailing space'   => [ 'yoast ' ],
			'empty'            => [ '' ],
			'array'            => [ [ 'yoast' ] ],
			'two layouts'      => [ 'yoast,redirection' ],
			'path to a layout' => [ '../yoast' ],
			'slashed'          => [ "yoast\\'" ],
		];
	}

	/**
	 * @dataProvider crafted_formats
	 *
	 * @param mixed $format The format parameter.
	 */
	public function test_a_layout_the_buttons_never_send_is_refused( $format ): void {
		$this->assertSame( 400, $this->get( '/changes/' . $this->change_id . '/csv', [ 'format' => $format ] )->get_status() );
	}

	/**
	 * Each documented layout's first two lines.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function layouts(): array {
		return [
			'Yoast SEO Premium'    => [ 'yoast', "Origin,Target,Type,Format\n/company/about/history/,/company/history/,302,plain\n" ],
			'Rank Math'            => [ 'rank-math', "source,destination,type\r\n/company/about/history/,/company/history/,302\r\n" ],
			'Simple 301 Redirects' => [ 'simple-301', "request,destination\r\n/company/about/history/,/company/history/\r\n" ],
		];
	}

	/**
	 * @dataProvider layouts
	 *
	 * @param string $format Layout.
	 * @param string $start  The file's first two lines.
	 */
	public function test_the_route_gives_each_documented_layout( string $format, string $start ): void {
		$response = $this->get( '/changes/' . $this->change_id . '/csv', [ 'format' => $format ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertStringStartsWith( $start, $response->get_data() );
	}

	public function test_the_gone_message_says_a_later_change_replaced_them_and_how_long_they_are_kept(): void {
		$response = $this->get( '/changes/' . wp_generate_uuid4() . '/pairs' );

		$this->assertSame( 'These redirects are no longer available. A later change replaced them. Each change’s redirects are listed for 30 minutes. Find them on the Redirects tab.', $response->get_data()['message'] );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$response = $this->get( '/changes/' . $this->change_id . '/pairs' );
		$this->assertSame( 'These redirects are no longer available. Each change’s redirects are listed for 30 minutes.', $response->get_data()['message'], 'Only a user who can open the Redirects tab is sent there.' );
	}

	public function test_the_gone_message_of_an_expired_change_says_only_how_long_they_are_kept(): void {
		// A later request, after the change's thirty minutes, with no change since.
		Harness::new_request();
		delete_transient( Change_Log::key( $this->admin ) );

		$response = $this->get( '/changes/' . $this->change_id . '/pairs' );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'These redirects are no longer available. Each change’s redirects are listed for 30 minutes. Find them on the Redirects tab.', $response->get_data()['message'], 'Nothing replaced them.' );
	}
}
