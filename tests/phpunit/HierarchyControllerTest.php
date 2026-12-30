<?php
/**
 * Tests for the hierarchy and trash preview routes.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Overview;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Root_List;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Trash\Change_Log;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\REST\Hierarchy_Controller
 * @covers \KilnHierarchyGuard\Overview
 */
final class HierarchyControllerTest extends WP_UnitTestCase {

	use Trash_Fixtures;

	/**
	 * Page IDs, keyed by slug.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	private int $admin;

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

	/**
	 * Requests the trash preview with a JSON body.
	 *
	 * @param array<string,mixed> $body Body, such as [ 'ids' => [ 42 ] ], or empty for none.
	 * @return WP_REST_Response
	 */
	private function preview( array $body = [] ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/kiln-hierarchy-guard/v1/trash-preview' );
		$request->set_header( 'Content-Type', 'application/json' );
		if ( [] !== $body ) {
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		return rest_do_request( $request );
	}

	/**
	 * Renames a page, so that its old path is recorded.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $slug    New slug.
	 */
	private function rename( int $post_id, string $slug ): void {
		wp_update_post(
			[
				'ID'        => $post_id,
				'post_name' => $slug,
			]
		);
	}

	public function test_the_hierarchy_route_needs_edit_rights_on_a_supported_post(): void {
		$route = '/posts/' . $this->ids['about'] . '/hierarchy';

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$this->assertSame( 403, $this->get( $route )->get_status() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->get( $route )->get_status() );

		wp_set_current_user( $this->admin );
		$this->assertSame( 404, $this->get( '/posts/999999/hierarchy' )->get_status() );
		$this->assertSame( 404, $this->get( '/posts/' . self::factory()->post->create() . '/hierarchy' )->get_status(), 'Posts are not hierarchical.' );
		$this->assertSame( 200, $this->get( $route )->get_status() );
	}

	public function test_the_hierarchy_of_a_page(): void {
		$data = $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data();

		$this->assertSame( [ 'Company' ], array_column( $data['ancestors'], 'title' ) );
		$this->assertSame( [ 'History', 'Team' ], array_column( $data['children'], 'title' ) );
		$this->assertSame( [ 0, 1 ], array_column( $data['children'], 'children_count' ) );
		$this->assertSame( home_url( '/company/about/team/' ), $data['children'][1]['view_link'] );
		$this->assertSame( 2, $data['children_total'] );
		$this->assertFalse( $data['has_more'] );
		$this->assertSame(
			[
				'count'  => 3,
				'capped' => false,
			],
			$data['descendants']
		);
		$this->assertArrayNotHasKey( 'old_paths', $data, 'The panel shows where the page is now, not its past URLs.' );
		$this->assertNull( $data['latest_change'] );
		$this->assertSame(
			[
				'served'   => false,
				'recorded' => true,
				'provider' => null,
			],
			$data['redirects']
		);
		$this->assertTrue( $data['urls_change'], 'A published page with pretty permalinks.' );
		$this->assertSame( [ true, true ], array_column( $data['children'], 'urls_change' ) );
		$this->assertSame( Settings::POLICY_REPARENT, $data['trash_outcome'] );
		$this->assertSame( 'Trashing this page moves its 2 subpages under “Company” and changes their URLs.', $data['trash_note'] );
		$this->assertTrue( $data['show_all'], 'Three subpages in all, two of them listed.' );
		$this->assertArrayNotHasKey( 'trash_policy', $data, 'The outcome is the one code; the note is its sentence.' );
		$this->assertArrayNotHasKey( 'trash_fallback', $data );
		$this->assertArrayNotHasKey( 'trash_to', $data );
		$this->assertStringContainsString( 'kiln_hierarchy_guard_under=' . $this->ids['about'], $data['list_url'] );
	}

	public function test_the_latest_change_is_the_user_s_save_of_this_page(): void {
		$this->rename( $this->ids['about'], 'about-us' );
		$change = ( new Change_Log() )->latest( $this->admin );

		$this->assertSame( $change['id'], $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data()['latest_change'] );
		$this->assertNull( $this->get( '/posts/' . $this->ids['team'] . '/hierarchy' )->get_data()['latest_change'], 'The save moved team too, but its root is about.' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->assertNull( $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data()['latest_change'], 'Another user’s change is not this user’s.' );
		wp_set_current_user( $this->admin );

		Harness::new_request();
		wp_trash_post( $this->ids['team'] );
		$this->assertNull( $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data()['latest_change'], 'A trash replaced the save.' );
	}

	public function test_children_are_paged(): void {
		for ( $i = 1; $i <= 11; $i++ ) {
			$this->page( 'extra-' . $i, $this->ids['about'] );
		}

		$first  = $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data();
		$second = $this->get( '/posts/' . $this->ids['about'] . '/hierarchy', [ 'children_page' => 2 ] )->get_data();

		$this->assertCount( Overview::CHILDREN_PER_PAGE, $first['children'] );
		$this->assertTrue( $first['has_more'] );
		$this->assertCount( 3, $second['children'] );
		$this->assertFalse( $second['has_more'] );
		$this->assertSame( 13, $second['children_total'] );
	}

	public function test_the_tree_takes_children_50_at_a_time_and_paging_stops_at_the_cap(): void {
		for ( $i = 1; $i <= 58; $i++ ) {
			$this->page( sprintf( 'extra-%02d', $i ), $this->ids['about'] );
		}
		$route = '/posts/' . $this->ids['about'] . '/hierarchy';

		$first  = $this->get( $route, [ 'children_per_page' => 50 ] )->get_data();
		$second = $this->get(
			$route,
			[
				'children_page'     => 2,
				'children_per_page' => 50,
			]
		)->get_data();

		$this->assertCount( 50, $first['children'] );
		$this->assertTrue( $first['has_more'] );
		$this->assertCount( 10, $second['children'] );
		$this->assertFalse( $second['has_more'] );
		$this->assertCount( Overview::CHILDREN_PER_PAGE, $this->get( $route )->get_data()['children'], 'Without it, children still come 10 to a page.' );
		$this->assertSame( 400, $this->get( $route, [ 'children_per_page' => 51 ] )->get_status(), 'At most 50.' );

		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 55 );
		$capped = $this->get(
			$route,
			[
				'children_page'     => 2,
				'children_per_page' => 50,
			]
		)->get_data();
		$this->assertCount( 5, $capped['children'], 'The 51st to the 55th, then the cap.' );
		$this->assertFalse( $capped['has_more'] );
		$this->assertTrue( $capped['children_capped'] );
		$this->assertSame(
			[],
			$this->get(
				$route,
				[
					'children_page'     => 3,
					'children_per_page' => 50,
				]
			)->get_data()['children']
		);
	}

	public function test_the_tree_s_argument_sends_only_the_subpages_for_fewer_queries(): void {
		global $wpdb;
		$route  = '/posts/' . $this->ids['about'] . '/hierarchy';
		$params = [ 'children_per_page' => 50 ];
		// The first request after a flush also loads options.
		wp_cache_flush();
		$this->get( $route, $params );

		wp_cache_flush();
		$queries = $wpdb->num_queries;
		$full    = $this->get( $route, $params )->get_data();
		$panel   = $wpdb->num_queries - $queries;

		wp_cache_flush();
		$queries = $wpdb->num_queries;
		$tree    = $this->get( $route, $params + [ 'tree' => '1' ] )->get_data();
		$cost    = $wpdb->num_queries - $queries;

		$this->assertSame( [ 'id', 'child_of', 'texts', 'children', 'children_total', 'children_capped', 'has_more' ], array_keys( $tree ), 'What the tree reads: no ancestors, descendants, redirects or trash policy.' );
		foreach ( array_keys( $tree ) as $key ) {
			$this->assertSame( $full[ $key ], $tree[ $key ], "The panel's {$key} too." );
		}
		$this->assertLessThan( $panel, $cost, 'Without the descendants walk, the nearest ancestor and the change log.' );
		$this->assertSame( array_keys( $full ), array_keys( $this->get( $route, [ 'tree' => 'false' ] )->get_data() ), 'Off by default.' );
		foreach ( [ 'view', 'edit', 'embed' ] as $context ) {
			$response = $this->get( $route, [ 'context' => $context ] );
			$this->assertSame( 200, $response->get_status(), "REST's own context={$context} is left to REST." );
			$this->assertSame( array_keys( $full ), array_keys( $response->get_data() ) );
		}
	}

	public function test_each_child_carries_what_the_list_s_columns_show(): void {
		$author = self::factory()->user->create(
			[
				'role'         => 'editor',
				'display_name' => 'Priya',
			]
		);
		wp_update_post(
			[
				'ID'          => $this->ids['history'],
				'post_author' => $author,
				'post_date'   => '2026-09-02 15:04:00',
			]
		);
		$draft = $this->page( 'press', $this->ids['about'], 'draft' );

		$children = array_column( $this->get( '/posts/' . $this->ids['about'] . '/hierarchy', [ 'children_per_page' => 50 ] )->get_data()['children'], null, 'id' );
		$history  = $children[ $this->ids['history'] ];

		$this->assertSame( 'Priya', $history['author'] );
		$this->assertSame(
			[
				'label'  => 'Published',
				'date'   => '2026/09/02 at 3:04 pm',
				'missed' => false,
			],
			$history['date'],
			'As core’s Date column words it.'
		);
		$this->assertSame( 'Last Modified', $children[ $draft ]['date']['label'] );
		parse_str( (string) wp_parse_url( $history['trash_link'], PHP_URL_QUERY ), $args );
		$this->assertSame( 'trash', $args['action'] );
		$this->assertSame( (string) $this->ids['history'], $args['post'] );
		$this->assertSame( 1, wp_verify_nonce( $args['_wpnonce'], 'trash-post_' . $this->ids['history'] ), 'A nonce the server made for this user.' );
		$this->assertStringNotContainsString( '&amp;', $history['trash_link'], 'Sent raw, like every other link.' );
	}

	public function test_a_scheduled_child_is_dated_as_scheduled(): void {
		$future = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'future',
				'post_parent' => $this->ids['about'],
				'post_date'   => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			]
		);

		$children = array_column( $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data()['children'], null, 'id' );

		$this->assertSame( 'Scheduled', $children[ $future ]['date']['label'] );
	}

	public function test_a_child_past_its_schedule_is_marked_missed(): void {
		$late = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'future',
				'post_parent' => $this->ids['about'],
				'post_date'   => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			]
		);
		// A missed schedule: a future post with a date in the past.
		global $wpdb;
		$wpdb->update( $wpdb->posts, [ 'post_date' => '2020-01-01 00:00:00' ], [ 'ID' => $late ] );
		clean_post_cache( $late );

		$children = array_column( $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data()['children'], null, 'id' );

		$this->assertSame( 'Missed schedule', $children[ $late ]['date']['label'] );
		$this->assertTrue( $children[ $late ]['date']['missed'], 'Core prints it in its error style.' );
		$this->assertFalse( $children[ $this->ids['team'] ]['date']['missed'] );
	}

	public function test_a_private_child_has_the_view_link_core_prints(): void {
		wp_update_post(
			[
				'ID'          => $this->ids['history'],
				'post_status' => 'private',
			]
		);

		$children = array_column( $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data()['children'], null, 'id' );

		$this->assertSame( get_permalink( $this->ids['history'] ), $children[ $this->ids['history'] ]['view_link'] );
		$this->assertContains( 'Private', $children[ $this->ids['history'] ]['states'] );
	}

	public function test_each_child_carries_core_s_post_states(): void {
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->ids['history'] );
		wp_update_post(
			[
				'ID'            => $this->ids['team'],
				'post_password' => 'secret',
			]
		);

		$children = array_column( $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data()['children'], null, 'id' );

		$this->assertSame( [ 'Front Page' ], $children[ $this->ids['history'] ]['states'] );
		$this->assertSame( [ 'Password protected' ], $children[ $this->ids['team'] ]['states'] );
	}

	public function test_states_authors_and_lock_holders_are_sent_as_the_text_core_s_row_shows(): void {
		// WordPress stores display names with encoded ampersands.
		$tom = self::factory()->user->create(
			[
				'role'         => 'editor',
				'display_name' => 'Tom & Jerry’s',
			]
		);
		wp_update_post(
			[
				'ID'          => $this->ids['history'],
				'post_author' => $tom,
			]
		);
		update_post_meta( $this->ids['team'], '_edit_lock', time() . ':' . $tom );
		// One state is escaped, and the other contains markup.
		add_filter(
			'display_post_states',
			static function ( array $states ): array {
				$states['shop']  = esc_html( 'Shop’s & “Main” <page>' );
				$states['built'] = '<span class="dashicons dashicons-admin-site"></span>Built with X';
				return $states;
			}
		);

		$children = array_column( $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data()['children'], null, 'id' );

		$this->assertSame( 'Tom & Jerry’s', $children[ $this->ids['history'] ]['author'] );
		$this->assertSame( 'Tom & Jerry’s', $children[ $this->ids['team'] ]['locked_by'] );
		$this->assertSame( [ 'Shop’s & “Main” <page>', 'Built with X' ], $children[ $this->ids['history'] ]['states'], 'The script shows each as text, as the browser reads core’s.' );
	}

	public function test_each_child_s_title_is_read_once(): void {
		$reads = 0;
		$team  = $this->ids['team'];
		add_filter(
			'the_title',
			static function ( $title, $post_id = 0 ) use ( &$reads, $team ) {
				$reads += $team === (int) $post_id ? 1 : 0;
				return $title;
			},
			10,
			2
		);

		$this->get( '/posts/' . $this->ids['about'] . '/hierarchy' );

		$this->assertSame( 1, $reads );
	}

	public function test_a_post_state_callback_that_fails_leaves_its_row_without_states(): void {
		// Add a callback that throws an error for one page.
		$team = $this->ids['team'];
		add_filter(
			'display_post_states',
			static function ( array $states, \WP_Post $post ) use ( $team ): array {
				if ( $team === $post->ID ) {
					throw new \Error( 'Call to undefined function get_current_screen()' );
				}
				return $states + [ 'featured' => 'Featured' ];
			},
			10,
			2
		);

		$response = $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' );

		$this->assertSame( 200, $response->get_status() );
		$children = array_column( $response->get_data()['children'], 'states', 'id' );
		$this->assertSame( [], $children[ $team ] );
		$this->assertSame( [ 'Featured' ], $children[ $this->ids['history'] ], 'The other rows keep theirs.' );
	}

	public function test_a_post_state_callback_that_asks_for_the_screen_gets_no_screen_in_the_route(): void {
		// The PHPUnit bootstrap loads wp-admin's files. RestWithoutAdminTest checks the route without them.
		add_filter(
			'display_post_states',
			static function ( array $states ): array {
				$screen = get_current_screen();
				return null === $screen ? $states + [ 'featured' => 'Featured' ] : $states;
			}
		);

		$response = $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ 'Featured' ], $response->get_data()['children'][0]['states'] );
	}

	public function test_children_have_the_author_and_the_comment_counts_of_their_rows(): void {
		$author = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_update_post(
			[
				'ID'          => $this->ids['team'],
				'post_author' => $author,
			]
		);
		foreach ( [ '1', '1', '0', 'spam' ] as $approved ) {
			self::factory()->comment->create(
				[
					'comment_post_ID'  => $this->ids['team'],
					'comment_approved' => $approved,
				]
			);
		}

		$children = array_column( $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data()['children'], null, 'id' );

		$this->assertSame( $author, $children[ $this->ids['team'] ]['author_id'] );
		$this->assertSame(
			[
				'approved'      => 2,
				'pending'       => 1,
				'approved_text' => '2 approved comments',
				'pending_text'  => '1 pending comment',
			],
			$children[ $this->ids['team'] ]['comments']
		);
		$this->assertSame(
			[
				'approved'      => 0,
				'pending'       => 0,
				'approved_text' => 'No comments',
				'pending_text'  => 'No comments',
			],
			$children[ $this->ids['history'] ]['comments']
		);
	}

	public function test_the_comment_texts_are_core_s_for_approved_or_pending_comments_only(): void {
		$comment = fn( string $slug, string $approved ): int => self::factory()->comment->create(
			[
				'comment_post_ID'  => $this->ids[ $slug ],
				'comment_approved' => $approved,
			]
		);
		$comment( 'team', '1' );
		$comment( 'history', '0' );

		$children = array_column( $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data()['children'], 'comments', 'id' );

		$this->assertSame( [ '1 comment', 'No pending comments' ], [ $children[ $this->ids['team'] ]['approved_text'], $children[ $this->ids['team'] ]['pending_text'] ] );
		$this->assertSame( [ 'No approved comments', '1 pending comment' ], [ $children[ $this->ids['history'] ]['approved_text'], $children[ $this->ids['history'] ]['pending_text'] ] );
	}

	public function test_the_texts_of_core_s_rows_come_from_wordpress_s_own_translation(): void {
		wp_update_post(
			[
				'ID'         => $this->ids['team'],
				'post_title' => '',
				'post_date'  => '2026-09-02 15:04:00',
			]
		);
		$german = [
			'Edit &#8220;%s&#8221;' => '&#8222;%s&#8220; bearbeiten',
			'Published'             => 'Veröffentlicht',
			'%1$s at %2$s'          => '%1$s um %2$s Uhr',
			'Y/m/d'                 => 'd.m.Y',
			'g:i a'                 => 'G:i',
			'(no title)'            => '(kein Titel)',
			'No comments'           => 'Keine Kommentare',
		];
		$loaded = [];
		add_filter( 'gettext_default', static fn( string $translation, string $text ): string => $german[ $text ] ?? $translation, 10, 2 );
		add_filter(
			'load_textdomain_mofile',
			static function ( string $file, string $domain ) use ( &$loaded ): string {
				if ( 'default' === $domain ) {
					$loaded[] = basename( $file );
				}
				return $file;
			},
			10,
			2
		);

		$data = $this->get( '/posts/' . $this->ids['about'] . '/hierarchy', [ 'tree' => '1' ] )->get_data();
		$team = array_column( $data['children'], null, 'id' )[ $this->ids['team'] ];

		$this->assertSame( [ 'admin-' . determine_locale() . '.mo' ], $loaded, 'REST requests load only the texts of the site.' );
		$this->assertSame( '„%s“ bearbeiten', $data['texts']['edit_label'] );
		$this->assertSame( 'Trash', $data['texts']['trash_text'] );
		$this->assertSame( 'Veröffentlicht', $team['date']['label'] );
		$this->assertSame( '02.09.2026 um 15:04 Uhr', $team['date']['date'] );
		$this->assertSame( '(kein Titel)', $team['title'] );
		$this->assertSame( 'Keine Kommentare', $team['comments']['approved_text'] );
	}

	public function test_a_child_another_user_is_editing_says_who(): void {
		$other = self::factory()->user->create(
			[
				'role'         => 'editor',
				'display_name' => 'Priya',
			]
		);
		update_post_meta( $this->ids['team'], '_edit_lock', time() . ':' . $other );

		$children = array_column( $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data()['children'], null, 'id' );

		$this->assertSame( 'Priya', $children[ $this->ids['team'] ]['locked_by'] );
		$this->assertNull( $children[ $this->ids['history'] ]['locked_by'] );
	}

	public function test_a_lock_on_a_child_the_user_may_read_but_not_edit_names_no_one(): void {
		$other = self::factory()->user->create(
			[
				'role'         => 'editor',
				'display_name' => 'Priya',
			]
		);
		update_post_meta( $this->ids['team'], '_edit_lock', time() . ':' . $other );
		$team = $this->ids['team'];
		add_filter(
			'map_meta_cap',
			static function ( array $caps, string $cap, int $user_id, array $args ) use ( $team ): array {
				return 'edit_post' === $cap && isset( $args[0] ) && $team === (int) $args[0] ? [ 'do_not_allow' ] : $caps;
			},
			10,
			4
		);

		$children = array_column( $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data()['children'], null, 'id' );

		$this->assertNull( $children[ $team ]['locked_by'], 'Core’s row prints no lock notice on a page the user may not edit.' );
		$this->assertNull( $children[ $team ]['edit_link'] );
	}

	public function test_a_lock_the_user_holds_or_that_expired_names_no_one(): void {
		$other = self::factory()->user->create( [ 'role' => 'editor' ] );
		update_post_meta( $this->ids['team'], '_edit_lock', time() . ':' . $this->admin );
		// Older than core's lock window of 150 seconds.
		update_post_meta( $this->ids['history'], '_edit_lock', ( time() - HOUR_IN_SECONDS ) . ':' . $other );

		$children = array_column( $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data()['children'], null, 'id' );

		$this->assertNull( $children[ $this->ids['team'] ]['locked_by'], 'The user’s own lock is not another user editing.' );
		$this->assertNull( $children[ $this->ids['history'] ]['locked_by'], 'A lock past its window has lapsed.' );
	}

	public function test_a_child_whose_author_is_gone_has_no_author(): void {
		global $wpdb, $authordata;
		$wpdb->update( $wpdb->posts, [ 'post_author' => 999999 ], [ 'ID' => $this->ids['team'] ] );
		$wpdb->update( $wpdb->posts, [ 'post_author' => 0 ], [ 'ID' => $this->ids['history'] ] );
		clean_post_cache( $this->ids['team'] );
		clean_post_cache( $this->ids['history'] );
		// Set the global author, as a post loop does.
		$authordata = get_userdata( $this->admin );

		try {
			$children = array_column( $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data()['children'], null, 'id' );
		} finally {
			$authordata = null;
		}

		$this->assertSame( '', $children[ $this->ids['team'] ]['author'], 'A deleted user.' );
		$this->assertSame( '', $children[ $this->ids['history'] ]['author'], 'No author, not the last loop’s.' );
	}

	public function test_a_page_of_50_children_reads_their_locks_in_one_query(): void {
		global $wpdb;
		for ( $i = 1; $i <= 50; $i++ ) {
			$child = $this->page( sprintf( 'bulk-%02d', $i ), $this->ids['about'] );
			// Use a different author for each page, to detect one query per row.
			$wpdb->update( $wpdb->posts, [ 'post_author' => self::factory()->user->create( [ 'role' => 'author' ] ) ], [ 'ID' => $child ] );
			clean_post_cache( $child );
		}
		$route = '/posts/' . $this->ids['about'] . '/hierarchy';
		// The first request after a flush also loads options.
		wp_cache_flush();
		$this->get( $route, [ 'children_per_page' => 1 ] );

		wp_cache_flush();
		$queries = $wpdb->num_queries;
		$this->assertCount( 1, $this->get( $route, [ 'children_per_page' => 1 ] )->get_data()['children'] );
		$one = $wpdb->num_queries - $queries;

		wp_cache_flush();
		$queries = $wpdb->num_queries;
		$this->assertCount( 50, $this->get( $route, [ 'children_per_page' => 50 ] )->get_data()['children'] );
		$fifty = $wpdb->num_queries - $queries;

		$this->assertSame( $one, $fifty, 'Fifty editable rows cost the queries of one: their meta, edit locks included, loads in one query.' );
	}

	public function test_fifty_children_locked_by_fifty_users_cost_the_queries_of_one_locked_child(): void {
		global $wpdb;
		$children = [ $this->ids['history'], $this->ids['team'] ];
		for ( $i = 1; $i <= 48; $i++ ) {
			$children[] = $this->page( sprintf( 'locked-%02d', $i ), $this->ids['about'] );
		}
		foreach ( $children as $child ) {
			// Use a different user for each lock, to detect one query per row.
			update_post_meta( $child, '_edit_lock', time() . ':' . self::factory()->user->create( [ 'role' => 'editor' ] ) );
		}
		$route = '/posts/' . $this->ids['about'] . '/hierarchy';
		wp_cache_flush();
		$this->get( $route, [ 'children_per_page' => 1 ] );

		wp_cache_flush();
		$queries = $wpdb->num_queries;
		$this->assertNotNull( $this->get( $route, [ 'children_per_page' => 1 ] )->get_data()['children'][0]['locked_by'] );
		$one = $wpdb->num_queries - $queries;

		wp_cache_flush();
		$queries  = $wpdb->num_queries;
		$children = $this->get( $route, [ 'children_per_page' => 50 ] )->get_data()['children'];
		$fifty    = $wpdb->num_queries - $queries;

		$this->assertCount( 50, array_filter( array_column( $children, 'locked_by' ) ) );
		$this->assertSame( $one, $fifty, 'The lock holders are read in one go, however many.' );
	}

	public function test_children_locked_by_a_deleted_user_cost_the_queries_of_one_and_name_no_one(): void {
		global $wpdb;
		$children = [ $this->ids['history'], $this->ids['team'] ];
		for ( $i = 1; $i <= 48; $i++ ) {
			$children[] = $this->page( sprintf( 'gone-%02d', $i ), $this->ids['about'] );
		}
		foreach ( $children as $child ) {
			// Lock the page as a user that doesn't exist.
			update_post_meta( $child, '_edit_lock', time() . ':999999' );
		}
		$route = '/posts/' . $this->ids['about'] . '/hierarchy';
		wp_cache_flush();
		$this->get( $route, [ 'children_per_page' => 1 ] );

		wp_cache_flush();
		$queries = $wpdb->num_queries;
		$this->assertNull( $this->get( $route, [ 'children_per_page' => 1 ] )->get_data()['children'][0]['locked_by'] );
		$one = $wpdb->num_queries - $queries;

		wp_cache_flush();
		$queries = $wpdb->num_queries;
		$found   = $this->get( $route, [ 'children_per_page' => 50 ] )->get_data()['children'];
		$fifty   = $wpdb->num_queries - $queries;

		$this->assertSame( [ null ], array_values( array_unique( array_column( $found, 'locked_by' ) ) ), 'No such user: no one is editing, as core says.' );
		$this->assertSame( $one, $fifty, 'A missing user is looked up once a page, with the authors.' );
	}

	public function test_children_whose_authors_are_gone_cost_the_queries_of_one(): void {
		global $wpdb;
		for ( $i = 1; $i <= 50; $i++ ) {
			$child = $this->page( sprintf( 'orphan-%02d', $i ), $this->ids['about'] );
			// Authors that don't exist.
			$wpdb->update( $wpdb->posts, [ 'post_author' => 900000 + $i ], [ 'ID' => $child ] );
			clean_post_cache( $child );
		}
		$route = '/posts/' . $this->ids['about'] . '/hierarchy';
		// The first request after a flush also loads options.
		wp_cache_flush();
		$this->get( $route, [ 'children_per_page' => 1 ] );

		wp_cache_flush();
		$queries = $wpdb->num_queries;
		$this->assertCount( 1, $this->get( $route, [ 'children_per_page' => 1 ] )->get_data()['children'] );
		$one = $wpdb->num_queries - $queries;

		wp_cache_flush();
		$queries  = $wpdb->num_queries;
		$children = $this->get( $route, [ 'children_per_page' => 50 ] )->get_data()['children'];
		$fifty    = $wpdb->num_queries - $queries;

		$this->assertSame( $one, $fifty, 'The authors are read once a page, found or not.' );
		$this->assertSame( [ '' ], array_values( array_unique( array_column( array_slice( $children, 2 ), 'author' ) ) ), 'No author for a deleted user.' );
	}

	public function test_each_child_carries_its_place_among_its_siblings(): void {
		$route = '/posts/' . $this->ids['about'] . '/hierarchy';

		$second = $this->get(
			$route,
			[
				'children_page'     => 2,
				'children_per_page' => 1,
			]
		)->get_data()['children'][0];
		$this->assertSame( $this->ids['team'], $second['id'] );
		$this->assertSame( 2, $second['position'], 'History, then Team.' );
		$this->assertSame( 2, $second['setsize'] );

		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 1 );
		$capped = $this->get( $route )->get_data()['children'][0];
		$this->assertNull( $capped['position'], 'Past the cap no place is known, as the server prints none.' );
		$this->assertNull( $capped['setsize'] );
	}

	public function test_a_child_s_title_reads_as_core_s_list_prints_it(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/template.php';
		$wpdb->update( $wpdb->posts, [ 'post_title' => '<b>Bold</b> &amp; Co' ], [ 'ID' => $this->ids['team'] ] );
		clean_post_cache( $this->ids['team'] );

		$children = array_column( $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data()['children'], null, 'id' );

		$this->assertSame( '<b>Bold</b> & Co', $children[ $this->ids['team'] ]['title'], 'Core’s list escapes the markup, so it reads as text, and decodes the entity.' );
		$this->assertSame( html_entity_decode( _draft_or_post_title( $this->ids['team'] ), ENT_QUOTES, 'UTF-8' ), $children[ $this->ids['team'] ]['title'] );
		$this->assertSame( 'Bold & Co', $children[ $this->ids['team'] ]['plain_title'], 'The name the server gives the page everywhere else, as its Hierarchy cell carries it.' );
		$this->assertSame( Overview::title( $this->ids['team'] ), $children[ $this->ids['team'] ]['plain_title'] );
	}

	/**
	 * Returns the title and the "Child of" name from core's row, as text. The name
	 * is null in WordPress 6.6, which doesn't print it.
	 *
	 * @param int $post_id Post ID.
	 * @return array{0:string,1:string|null}
	 */
	private static function core_row_text( int $post_id ): array {
		require_once ABSPATH . 'wp-admin/includes/template.php';
		set_current_screen( 'edit-page' );
		$table = _get_list_table( 'WP_Posts_List_Table', [ 'screen' => 'edit-page' ] );
		ob_start();
		$table->display_rows( [ get_post( $post_id ) ] );
		$html = (string) ob_get_clean();
		remove_filter( 'the_title', 'esc_html' );
		set_current_screen( 'front' );
		preg_match( '/<a class="row-title"[^>]*>(.*?)<\/a>/s', $html, $title );
		$child_of = 1 === preg_match( '/<span id="post-hierarchy-\d+" class="hidden">Child of (.*?)<\/span>/s', $html, $match ) ? $match[1] : null;
		$decode   = static fn( string $text ): string => html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		return [ $decode( wp_strip_all_tags( preg_replace( '/<span class="trimmed-post-excerpt">.*?<\/span>/s', '', $title[1] ) ) ), null !== $child_of ? $decode( $child_of ) : null ];
	}

	public function test_a_title_is_empty_as_core_tests_it_before_any_markup_is_stripped(): void {
		global $wpdb;
		$cases = [
			'0'        => [ '(no title)', '(no title)' ],
			''         => [ '(no title)', '(no title)' ],
			'<b>0</b>' => [ '0', '<b>0</b>' ],
			'<b></b>'  => [ '(no title)', '<b></b>' ],
		];
		foreach ( $cases as $stored => [ $stripped, $kept ] ) {
			$wpdb->update( $wpdb->posts, [ 'post_title' => (string) $stored ], [ 'ID' => $this->ids['team'] ] );
			clean_post_cache( $this->ids['team'] );

			$this->assertSame( $stripped, Overview::title( $this->ids['team'] ), "A title of “{$stored}”, as text." );
			$this->assertSame( $kept, Overview::title( $this->ids['team'], false ), "A title of “{$stored}”, as core's list prints it." );
		}
	}

	public function test_the_child_of_name_leaves_no_escaping_behind_even_when_a_title_filter_throws(): void {
		global $wpdb;
		$wpdb->update( $wpdb->posts, [ 'post_title' => '<i>x</i>' ], [ 'ID' => $this->ids['history'] ] );
		clean_post_cache( $this->ids['history'] );

		$this->get( '/posts/' . $this->ids['about'] . '/hierarchy', [ 'tree' => '1' ] );
		$this->assertFalse( has_filter( 'the_title', 'esc_html' ), 'Core’s list escape is the route’s own for one call.' );
		$this->assertSame( '<i>x</i>', get_the_title( $this->ids['history'] ) );

		$about = $this->ids['about'];
		$boom  = static function ( $title, $post_id = 0 ) use ( $about ) {
			if ( $about === (int) $post_id ) {
				throw new \RuntimeException( 'boom' );
			}
			return $title;
		};
		add_filter( 'the_title', $boom, 15, 2 );
		try {
			Overview::child_of( get_post( $about ) );
			$this->fail( 'The filter throws.' );
		} catch ( \RuntimeException $error ) {
			$this->assertSame( 'boom', $error->getMessage() );
		} finally {
			remove_filter( 'the_title', $boom, 15 );
		}

		$this->assertFalse( has_filter( 'the_title', 'esc_html' ), 'A filter that throws leaves no escaping on every later title.' );
		$this->assertSame( '<i>x</i>', get_the_title( $this->ids['history'] ) );
	}

	public function test_the_child_of_name_keeps_an_escape_its_caller_already_had(): void {
		$about = get_post( $this->ids['about'] );
		// Core's display_rows() adds this filter.
		add_filter( 'the_title', 'esc_html' );
		try {
			$this->assertSame( 'About', Overview::child_of( $about ) );
			$this->assertSame( 10, has_filter( 'the_title', 'esc_html' ), 'The caller’s escape is the caller’s to remove.' );

			$boom = static function (): void {
				throw new \RuntimeException( 'boom' );
			};
			add_filter( 'the_title', $boom, 15 );
			try {
				Overview::child_of( $about );
				$this->fail( 'The filter throws.' );
			} catch ( \RuntimeException $error ) {
				$this->assertSame( 'boom', $error->getMessage() );
			} finally {
				remove_filter( 'the_title', $boom, 15 );
			}
			$this->assertSame( 10, has_filter( 'the_title', 'esc_html' ), 'Kept when a later filter throws, too.' );
		} finally {
			remove_filter( 'the_title', 'esc_html' );
		}
	}

	public function test_the_child_of_name_is_core_s_after_every_title_filter(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/template.php';
		$parent = $this->page( 'badge-parent' );
		$child  = $this->page( 'badge-kid', $parent );
		$wpdb->update( $wpdb->posts, [ 'post_title' => 'Badge parent' ], [ 'ID' => $parent ] );
		clean_post_cache( $parent );
		// Adds markup after core's esc_html filter.
		$badge = static fn( $title ) => $title . ' <span class="badge">New</span>';
		add_filter( 'the_title', $badge, 20 );

		$data       = $this->get( '/posts/' . $parent . '/hierarchy', [ 'tree' => '1' ] )->get_data();
		[ , $core ] = self::core_row_text( $child );
		remove_filter( 'the_title', $badge, 20 );

		$this->assertSame( 'Badge parent New', $data['child_of'] );
		if ( null !== $core ) {
			$this->assertSame( $core, $data['child_of'], "WordPress 7.1's own “Child of”." );
		}
	}

	public function test_an_untitled_page_and_a_page_titled_0_read_as_core_s_rows_read_them(): void {
		global $wpdb;
		$cases = [
			'empty' => [ '', '' ],
			'zero'  => [ '0', '0' ],
			'em'    => [ '<em>Em</em> &amp; “Q”', '<em>Em</em> & “Q”' ],
			'priv'  => [ 'Secret', 'Secret', [ 'post_status' => 'private' ] ],
			'pass'  => [ 'Locked', 'Locked', [ 'post_password' => 'secret' ] ],
		];
		foreach ( $cases as $slug => $case ) {
			[ $stored, $name ] = $case;
			$parent            = $this->page( "parent-{$slug}" );
			$child             = $this->page( "child-{$slug}", $parent );
			$wpdb->update( $wpdb->posts, [ 'post_title' => $stored ] + ( $case[2] ?? [] ), [ 'ID' => $parent ] );
			$wpdb->update( $wpdb->posts, [ 'post_title' => in_array( $slug, [ 'empty', 'zero' ], true ) ? $stored : 'Kid' ], [ 'ID' => $child ] );
			clean_post_cache( $parent );
			clean_post_cache( $child );

			$data                           = $this->get( '/posts/' . $parent . '/hierarchy', [ 'tree' => '1' ] )->get_data();
			$loaded                         = $data['children'][0];
			[ $core_title, $core_child_of ] = self::core_row_text( $child );

			$this->assertSame( $name, $data['child_of'], "The name core's subpages are “Child of” under a {$slug} title." );
			if ( null !== $core_child_of ) {
				$this->assertSame( $core_child_of, $data['child_of'], "WordPress 7.1's own “Child of” under a {$slug} title." );
			}
			$this->assertSame( $core_title, $loaded['title'], "Core's title text for a {$slug} subpage." );
			$this->assertSame( in_array( $slug, [ 'empty', 'zero' ], true ), $loaded['untitled'], 'Named “no title” as core names it.' );
			if ( in_array( $slug, [ 'empty', 'zero' ], true ) ) {
				$this->assertSame( '(no title)', $loaded['title'] );
			}
		}
	}

	public function test_each_child_carries_core_s_row_classes(): void {
		$other = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_update_post(
			[
				'ID'          => $this->ids['history'],
				'post_author' => $other,
				'post_status' => 'private',
			]
		);
		wp_update_post(
			[
				'ID'          => $this->ids['team'],
				'post_author' => $this->admin,
			]
		);

		$children = array_column( $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data()['children'], null, 'id' );

		$this->assertSame( [ 'iedit', 'author-other', 'post-' . $this->ids['history'], 'type-page', 'status-private', 'hentry' ], $children[ $this->ids['history'] ]['classes'] );
		$this->assertSame( [ 'iedit', 'author-self', 'post-' . $this->ids['team'], 'type-page', 'status-publish', 'hentry' ], $children[ $this->ids['team'] ]['classes'], 'Not the bare type name core adds outside wp-admin.' );
	}

	public function test_each_child_s_subpages_are_counted_up_to_the_cap_with_whether_more_exist(): void {
		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 1 );
		// Sort Team, which has one subpage, before History.
		wp_update_post(
			[
				'ID'         => $this->ids['history'],
				'menu_order' => 1,
			]
		);

		$about = $this->get( '/posts/' . $this->ids['company'] . '/hierarchy' )->get_data()['children'][0];
		$team  = $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data()['children'][0];

		$this->assertSame( [ $this->ids['about'], 1, true ], [ $about['id'], $about['children_count'], $about['children_capped'] ], 'Two subpages over a cap of 1: 1, and more exist.' );
		$this->assertSame( [ $this->ids['team'], 1, false ], [ $team['id'], $team['children_count'], $team['children_capped'] ], 'One subpage, the cap itself: no more.' );
	}

	public function test_a_child_s_password_and_tag_classes_are_core_s(): void {
		register_taxonomy_for_object_type( 'post_tag', 'page' );
		wp_set_post_tags( $this->ids['team'], [ 'News' ] );
		wp_update_post(
			[
				'ID'            => $this->ids['history'],
				'post_password' => 'secret',
			]
		);
		// Simulate a user who has entered the password.
		add_filter( 'post_password_required', '__return_false' );

		$children = array_column( $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data()['children'], 'classes', 'id' );
		unregister_taxonomy_for_object_type( 'post_tag', 'page' );

		$this->assertSame( [ 'iedit', 'author-self', 'post-' . $this->ids['history'], 'type-page', 'status-publish', 'post-password-protected', 'hentry' ], $children[ $this->ids['history'] ] );
		$this->assertContains( 'tag-news', $children[ $this->ids['team'] ], 'As core: a tag takes the tag- prefix.' );
	}

	public function test_a_term_whose_slug_is_0_gives_no_class_as_core_gives_none(): void {
		global $wpdb;
		register_taxonomy_for_object_type( 'category', 'page' );
		$zero = self::factory()->category->create( [ 'slug' => 'zero' ] );
		$wpdb->update( $wpdb->terms, [ 'slug' => '0' ], [ 'term_id' => $zero ] );
		clean_term_cache( $zero, 'category' );
		wp_set_post_categories( $this->ids['team'], [ $zero ] );

		$classes = array_column( $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data()['children'], 'classes', 'id' )[ $this->ids['team'] ];
		$core    = get_post_class( '', $this->ids['team'] );
		unregister_taxonomy_for_object_type( 'category', 'page' );

		$this->assertNotContains( 'category-' . $zero, $core, 'Core skips an empty() slug.' );
		$this->assertNotContains( 'category-' . $zero, $classes );
	}

	public function test_the_route_builds_the_row_classes_without_the_post_class_filter(): void {
		$called = 0;
		add_filter(
			'post_class',
			static function ( $classes ) use ( &$called ) {
				++$called;
				return $classes;
			}
		);
		update_post_meta( $this->ids['team'], '_thumbnail_id', self::factory()->attachment->create() );
		add_theme_support( 'post-thumbnails' );
		wp_update_post(
			[
				'ID'            => $this->ids['history'],
				'post_password' => 'secret',
			]
		);

		$children = array_column( $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data()['children'], null, 'id' );

		$this->assertSame( 0, $called, 'The route never runs post_class.' );
		$this->assertContains( 'has-post-thumbnail', $children[ $this->ids['team'] ]['classes'] );
		$this->assertContains( 'post-password-required', $children[ $this->ids['history'] ]['classes'], 'As get_post_class() marks it without the password cookie.' );
	}

	public function test_a_child_the_user_may_not_trash_has_no_trash_link(): void {
		$kept = $this->ids['team'];
		add_filter(
			'map_meta_cap',
			static function ( array $caps, string $cap, int $user_id, array $args ) use ( $kept ): array {
				return 'delete_post' === $cap && isset( $args[0] ) && $kept === (int) $args[0] ? [ 'do_not_allow' ] : $caps;
			},
			10,
			4
		);

		$children = array_column( $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data()['children'], null, 'id' );

		$this->assertNull( $children[ $kept ]['trash_link'] );
		$this->assertNotNull( $children[ $this->ids['history'] ]['trash_link'] );
	}

	public function test_the_tree_s_children_need_edit_rights_on_the_page_they_open(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );

		$this->assertSame( 403, $this->get( '/posts/' . $this->ids['about'] . '/hierarchy', [ 'children_per_page' => 50 ] )->get_status() );
	}

	public function test_a_child_the_user_may_not_read_is_left_out(): void {
		$hidden = $this->ids['history'];
		add_filter(
			'map_meta_cap',
			static function ( array $caps, string $cap, int $user_id, array $args ) use ( $hidden ): array {
				return 'read_post' === $cap && isset( $args[0] ) && $hidden === (int) $args[0] ? [ 'do_not_allow' ] : $caps;
			},
			10,
			4
		);

		$data = $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data();

		$this->assertSame( [ 'Team' ], array_column( $data['children'], 'title' ) );
	}

	public function test_post_states_are_asked_only_for_the_children_the_user_may_read(): void {
		$hidden = $this->ids['history'];
		add_filter(
			'map_meta_cap',
			static function ( array $caps, string $cap, int $user_id, array $args ) use ( $hidden ): array {
				return 'read_post' === $cap && isset( $args[0] ) && $hidden === (int) $args[0] ? [ 'do_not_allow' ] : $caps;
			},
			10,
			4
		);
		$asked = [];
		add_filter(
			'display_post_states',
			static function ( array $states, \WP_Post $post ) use ( &$asked ): array {
				$asked[] = (int) $post->ID;
				return $states + [ 'seen' => 'Seen ' . $post->ID ];
			},
			10,
			2
		);

		$children = $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data()['children'];

		$this->assertSame( [ $this->ids['team'] ], $asked, 'Not for the child the user may not read.' );
		$this->assertSame( [ $this->ids['team'] ], array_column( $children, 'id' ) );
		$this->assertSame( [ 'Seen ' . $this->ids['team'] ], $children[0]['states'] );
		$this->assertSame( 2, $children[0]['position'], 'The unseen child keeps its place.' );
	}

	public function test_whether_redirects_are_served_is_the_type_s_answer_whatever_the_page_s_state(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$route = '/posts/' . $this->ids['team'] . '/hierarchy';
		$this->assertTrue( $this->get( $route )->get_data()['redirects']['served'] );

		$this->trash_raw( $this->ids['about'] );
		wp_update_post(
			[
				'ID'          => $this->ids['team'],
				'post_status' => 'private',
			]
		);

		$data = $this->get( $route )->get_data();
		$this->assertTrue( $data['redirects']['served'], 'Before a save, where the page will be is not known: its type is served.' );
		$this->assertFalse( $data['urls_change'], 'A private page has no URL to change.' );
	}

	public function test_under_plain_permalinks_no_url_changes_and_nothing_is_served(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->set_permalink_structure( '' );

		$data = $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data();

		$this->assertFalse( $data['redirects']['served'] );
		$this->assertFalse( $data['urls_change'] );
		$this->assertSame( [ false, false ], array_column( $data['children'], 'urls_change' ) );
	}

	public function test_the_trash_note_s_count_is_plain_text_in_a_locale_that_spaces_thousands(): void {
		// Some locales use a non-breaking space as the thousands separator.
		$spaced = static fn( string $formatted ): string => '1&nbsp;' . $formatted;
		add_filter( 'number_format_i18n', $spaced );
		$data   = $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data();
		remove_filter( 'number_format_i18n', $spaced );

		$this->assertSame( "Trashing this page moves its 1\u{00A0}2 subpages under “Company” and changes their URLs.", $data['trash_note'], 'A no-break space, not "&nbsp;".' );
	}

	public function test_the_trash_policy_shows_the_fallback_for_a_large_subtree(): void {
		add_filter( 'kiln_hierarchy_guard_trash_policy', static fn(): string => Settings::POLICY_TRASH_CHILDREN );
		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 2 );

		$data = $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data();

		$this->assertSame( Settings::POLICY_REPARENT, $data['trash_outcome'] );
		$this->assertSame( 'Trashing this page moves its 2 subpages under “Company” and changes their URLs.', $data['trash_note'] );
		$this->assertTrue( $data['descendants']['capped'] );
	}

	/**
	 * Notes about what trashing a page does, for each policy.
	 *
	 * @return array<string,array{string,string,string}>
	 */
	public static function trash_notes(): array {
		return [
			'move up, under a parent' => [ 'reparent', 'about', 'Trashing this page moves its 2 subpages under “Company” and changes their URLs.' ],
			'move up, to the top'     => [ 'reparent', 'company', 'Trashing this page makes its 1 subpage a top-level page and changes its URL.' ],
			'trash them too'          => [ 'trash_children', 'about', 'Trashing this page moves its 3 subpages to the Trash too.' ],
			'trash one too'           => [ 'trash_children', 'team', 'Trashing this page moves its 1 subpage to the Trash too.' ],
			'leave them'              => [ 'keep', 'about', 'Trashing this page leaves its 2 subpages where they are, but changes their URLs.' ],
			'leave one'               => [ 'keep', 'team', 'Trashing this page leaves its 1 subpage where it is, but changes its URL.' ],
		];
	}

	/**
	 * @dataProvider trash_notes
	 *
	 * @param string $policy Policy.
	 * @param string $page   Slug of the page.
	 * @param string $note   Expected note.
	 */
	public function test_the_trash_note_says_what_trashing_does( string $policy, string $page, string $note ): void {
		update_option( Settings::OPTION, [ Settings::KEY_TRASH_POLICY => $policy ] );

		$data = $this->get( '/posts/' . $this->ids[ $page ] . '/hierarchy' )->get_data();

		$this->assertSame( $policy, $data['trash_outcome'] );
		$this->assertSame( $note, $data['trash_note'] );
	}

	public function test_under_only_warn_nothing_is_recorded_or_announced_and_the_subpages_stay(): void {
		$this->rename( $this->ids['about'], 'about-us' );
		$route = '/posts/' . $this->ids['about'] . '/hierarchy';
		$this->assertNotNull( $this->get( $route )->get_data()['latest_change'], 'Precondition: the save was logged.' );
		update_option(
			Settings::OPTION,
			[
				Settings::KEY_MODE         => Settings::MODE_WARN,
				Settings::KEY_TRASH_POLICY => Settings::POLICY_TRASH_CHILDREN,
			]
		);

		$data = $this->get( $route )->get_data();

		$this->assertNull( $data['latest_change'], 'A save from before the mode was changed isn’t announced.' );
		$this->assertFalse( $data['redirects']['recorded'] );
		$this->assertFalse( $data['redirects']['served'] );
		$this->assertSame( Settings::POLICY_KEEP, $data['trash_outcome'] );
		$this->assertSame( 'Trashing this page leaves its 2 subpages where they are, but changes their URLs.', $data['trash_note'] );
	}

	/**
	 * Subpages that stay where they are, and whether their URLs change.
	 *
	 * @return array<string,array{string,string[],string,string}>
	 */
	public static function kept_urls(): array {
		return [
			'plain permalinks'                => [ '', [], '', 'Trashing this page leaves its 2 subpages where they are.' ],
			'a draft among them'              => [ '/%postname%/', [ 'history' ], '', 'Trashing this page leaves its 2 subpages where they are, but changes their URLs.' ],
			'only drafts'                     => [ '/%postname%/', [ 'history', 'team', 'leadership' ], '', 'Trashing this page leaves its 2 subpages where they are.' ],
			'a page below a draft'            => [ '/%postname%/', [ 'history', 'team' ], '', 'Trashing this page leaves its 2 subpages where they are.' ],
			'the front page and a draft'      => [ '/%postname%/', [ 'team', 'leadership' ], 'history', 'Trashing this page leaves its 2 subpages where they are.' ],
			'the front page is one of them'   => [ '/%postname%/', [], 'history', 'Trashing this page leaves its 2 subpages where they are, but changes their URLs. The front page’s URL stays the same.' ],
			'the front page is further below' => [ '/%postname%/', [], 'leadership', 'Trashing this page leaves its 2 subpages where they are, but changes their URLs.' ],
		];
	}

	/**
	 * @dataProvider kept_urls
	 *
	 * @param string   $structure Permalink structure.
	 * @param string[] $drafts    Slugs of the pages that are drafts.
	 * @param string   $front     Slug of the front page, or an empty string.
	 * @param string   $note      Expected note.
	 */
	public function test_the_note_for_subpages_that_stay_names_only_urls_that_change( string $structure, array $drafts, string $front, string $note ): void {
		update_option( Settings::OPTION, [ Settings::KEY_TRASH_POLICY => Settings::POLICY_KEEP ] );
		$this->set_permalink_structure( $structure );
		foreach ( $drafts as $draft ) {
			wp_update_post(
				[
					'ID'          => $this->ids[ $draft ],
					'post_status' => 'draft',
				]
			);
		}
		if ( '' !== $front ) {
			update_option( 'show_on_front', 'page' );
			update_option( 'page_on_front', $this->ids[ $front ] );
		}

		$this->assertSame( $note, $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data()['trash_note'] );
	}

	/**
	 * Subpages that move up, and whether the note says that their URLs change.
	 *
	 * @return array<string,array{string,string[],string,string,string}>
	 */
	public static function moved_urls(): array {
		return [
			'plain permalinks'                  => [ '', [], '', 'about', 'Trashing this page moves its 2 subpages under “Company”.' ],
			'plain permalinks, to the top'      => [ '', [], '', 'company', 'Trashing this page makes its 1 subpage a top-level page.' ],
			'a draft among them'                => [ '/%postname%/', [ 'history' ], '', 'about', 'Trashing this page moves its 2 subpages under “Company” and changes their URLs.' ],
			'only drafts'                       => [ '/%postname%/', [ 'history', 'team' ], '', 'about', 'Trashing this page moves its 2 subpages under “Company”.' ],
			'the front page is the only one'    => [ '/%postname%/', [], 'leadership', 'team', 'Trashing this page moves its 1 subpage under “About”.' ],
			'the front page is one of them'     => [ '/%postname%/', [], 'history', 'about', 'Trashing this page moves its 2 subpages under “Company”.' ],
			'the front page is further below'   => [ '/%postname%/', [], 'leadership', 'about', 'Trashing this page moves its 2 subpages under “Company” and changes their URLs.' ],
			'the front page is one, to the top' => [ '/%postname%/', [], 'about', 'company', 'Trashing this page makes its 1 subpage a top-level page.' ],
		];
	}

	/**
	 * @dataProvider moved_urls
	 *
	 * @param string   $structure Permalink structure.
	 * @param string[] $drafts    Slugs of the pages that are drafts.
	 * @param string   $front     Slug of the front page, or an empty string.
	 * @param string   $page      Slug of the page.
	 * @param string   $note      Expected note.
	 */
	public function test_the_note_for_subpages_that_move_says_that_their_urls_change( string $structure, array $drafts, string $front, string $page, string $note ): void {
		$this->set_permalink_structure( $structure );
		foreach ( $drafts as $draft ) {
			wp_update_post(
				[
					'ID'          => $this->ids[ $draft ],
					'post_status' => 'draft',
				]
			);
		}
		if ( '' !== $front ) {
			update_option( 'show_on_front', 'page' );
			update_option( 'page_on_front', $this->ids[ $front ] );
		}

		$this->assertSame( $note, $this->get( '/posts/' . $this->ids[ $page ] . '/hierarchy' )->get_data()['trash_note'] );
	}

	public function test_the_note_for_a_draft_without_a_slug_names_no_changed_url(): void {
		$draft = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_title'  => 'Draft',
				'post_status' => 'draft',
				'post_parent' => $this->ids['company'],
			]
		);
		$this->page( 'below', $draft );

		$this->assertSame( '', get_post( $draft )->post_name, 'Precondition: the draft has no slug.' );
		$this->assertSame( 'Trashing this page moves its 1 subpage under “Company”.', $this->get( "/posts/{$draft}/hierarchy" )->get_data()['trash_note'] );
	}

	public function test_the_note_for_trashed_subpages_leaves_out_the_pages_that_stay(): void {
		update_option( Settings::OPTION, [ Settings::KEY_TRASH_POLICY => Settings::POLICY_TRASH_CHILDREN ] );
		update_option( 'show_on_front', 'page' );
		$note   = fn( string $slug ): string => $this->get( '/posts/' . $this->ids[ $slug ] . '/hierarchy' )->get_data()['trash_note'];
		$stay   = 'The front page, posts page and privacy policy page don’t go to the Trash with their parent.';
		$moving = 'Trashing this page moves its 1 subpage to the Trash too.';

		update_option( 'page_for_posts', $this->ids['team'] );
		$this->assertSame( $moving . ' ' . $stay, $note( 'about' ), 'Leadership stays below the posts page.' );
		$this->assertSame( $moving, $note( 'team' ), 'The posts page itself.' );
		update_option( 'page_on_front', $this->ids['leadership'] );
		$this->assertSame( $stay, $note( 'team' ), 'None is trashed.' );
	}

	public function test_the_note_says_that_urls_change_for_a_page_whose_slug_ends_like_a_trashed_one(): void {
		update_option( Settings::OPTION, [ Settings::KEY_TRASH_POLICY => Settings::POLICY_KEEP ] );
		foreach (
			[
				'about__trashed-2' => 'Trashing this page leaves its 2 subpages where they are, but changes their URLs.',
				'about__trashed'   => 'Trashing this page leaves its 2 subpages where they are.',
			] as $slug => $note
		) {
			$this->rename( $this->ids['about'], $slug );

			$this->assertSame( $note, $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data()['trash_note'], $slug );
		}
	}

	public function test_the_note_for_the_front_page_as_the_only_subpage_names_no_changed_url(): void {
		update_option( Settings::OPTION, [ Settings::KEY_TRASH_POLICY => Settings::POLICY_KEEP ] );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->ids['leadership'] );

		$this->assertSame( 'Trashing this page leaves its 1 subpage where it is.', $this->get( '/posts/' . $this->ids['team'] . '/hierarchy' )->get_data()['trash_note'] );
	}

	public function test_the_note_for_the_front_page_as_the_only_subpage_names_the_urls_below_it(): void {
		update_option( Settings::OPTION, [ Settings::KEY_TRASH_POLICY => Settings::POLICY_KEEP ] );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->ids['leadership'] );
		$below = $this->page( 'below', $this->ids['leadership'] );
		$note  = fn(): string => $this->get( '/posts/' . $this->ids['team'] . '/hierarchy' )->get_data()['trash_note'];
		$stays = 'Trashing this page leaves its 1 subpage where it is.';

		$this->assertSame( 'Trashing this page leaves the front page, its only subpage, where it is, but changes the URLs of the front page’s subpages.', $note() );

		$this->rename( $this->ids['team'], 'team__trashed' );
		$this->assertSame( $stays, $note(), 'Trashing the page doesn’t change its slug.' );
		$this->rename( $this->ids['team'], 'team' );

		$this->set_permalink_structure( '' );
		$this->assertSame( $stays, $note(), 'With Plain permalinks.' );
		$this->set_permalink_structure( '/%postname%/' );

		$other = $this->page( 'other', $this->ids['team'] );
		$this->assertSame( 'Trashing this page leaves its 2 subpages where they are, but changes their URLs. The front page’s URL stays the same.', $note(), 'Next to another subpage.' );
		wp_delete_post( $other, true );

		wp_update_post(
			[
				'ID'          => $below,
				'post_status' => 'draft',
			]
		);
		$this->assertSame( $stays, $note(), 'Only a draft is below the front page.' );
	}

	public function test_each_child_holds_its_own_trash_policy_for_the_dialog(): void {
		$team = $this->ids['team'];
		add_filter( 'kiln_hierarchy_guard_trash_policy', static fn( string $policy, \WP_Post $post ): string => $team === (int) $post->ID ? Settings::POLICY_KEEP : $policy, 10, 2 );

		$data = $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data();

		$this->assertSame( [ 'History', 'Team' ], array_column( $data['children'], 'title' ) );
		$this->assertSame( [ Settings::POLICY_REPARENT, Settings::POLICY_KEEP ], array_column( $data['children'], 'policy' ) );
	}

	public function test_under_a_parent_in_the_trash_the_note_names_the_nearest_live_ancestor(): void {
		$this->trash_raw( $this->ids['about'] );

		$data = $this->get( '/posts/' . $this->ids['team'] . '/hierarchy' )->get_data();

		$this->assertSame( 'Trashing this page moves its 1 subpage under “Company” and changes its URL.', $data['trash_note'], 'Not under About, which is in the Trash.' );
	}

	public function test_a_page_without_subpages_has_no_trash_note_and_nothing_more_to_view(): void {
		$data = $this->get( '/posts/' . $this->ids['history'] . '/hierarchy' )->get_data();

		$this->assertNull( $data['trash_outcome'] );
		$this->assertSame( '', $data['trash_note'] );
		$this->assertFalse( $data['show_all'] );
	}

	public function test_view_all_shows_when_the_list_holds_more_than_the_panel(): void {
		$flat = $this->page( 'flat' );
		$this->page( 'one', $flat );
		$this->page( 'two', $flat );
		$route = '/posts/' . $flat . '/hierarchy';

		$this->assertFalse( $this->get( $route )->get_data()['show_all'], 'Both subpages are listed.' );
		$this->assertTrue( $this->get( $route, [ 'children_per_page' => 1 ] )->get_data()['show_all'], 'A second page of subpages.' );
		$this->assertTrue( $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data()['show_all'], 'A grandchild is not listed.' );

		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 1 );
		$this->assertTrue( $this->get( $route )->get_data()['show_all'], 'Past the cap, one listed of more than one.' );
	}

	public function test_a_page_has_no_routes_for_its_old_urls(): void {
		$this->rename( $this->ids['about'], 'about-us' );

		foreach ( [ 'pairs', 'csv' ] as $kind ) {
			$response = $this->get( '/posts/' . $this->ids['about'] . '/' . $kind, [ 'from' => 'company/about' ] );
			$this->assertSame( 404, $response->get_status(), $kind );
			$this->assertSame( 'rest_no_route', $response->get_data()['code'], $kind );
		}
	}

	public function test_an_ancestor_the_user_may_not_read_keeps_its_title(): void {
		$hidden = $this->ids['company'];
		add_filter(
			'map_meta_cap',
			static function ( array $caps, string $cap, int $user_id, array $args ) use ( $hidden ): array {
				return 'read_post' === $cap && isset( $args[0] ) && $hidden === (int) $args[0] ? [ 'do_not_allow' ] : $caps;
			},
			10,
			4
		);

		$data = $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data();

		$this->assertSame( [ '(private)' ], array_column( $data['ancestors'], 'title' ) );
		$this->assertArrayNotHasKey( 'status', $data['ancestors'][0], 'Nothing reads it, and the user may not read the ancestor.' );
		$this->assertSame( 'Trashing this page moves its 2 subpages under “(private)” and changes their URLs.', $data['trash_note'] );
	}

	public function test_an_ancestor_in_the_trash_has_no_edit_link(): void {
		$this->trash_raw( $this->ids['team'] );

		$data = $this->get( '/posts/' . $this->ids['leadership'] . '/hierarchy' )->get_data();

		$this->assertSame( [ 'Company', 'About', 'Team' ], array_column( $data['ancestors'], 'title' ) );
		$this->assertNull( $data['ancestors'][2]['edit_link'], 'Core refuses to edit a page in the Trash.' );
		$this->assertIsString( $data['ancestors'][1]['edit_link'] );
	}

	public function test_the_pairs_of_a_page_nobody_can_view_are_still_served(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->rename( $this->ids['about'], 'about-us' );
		wp_update_post(
			[
				'ID'          => $this->ids['about'],
				'post_status' => 'private',
			]
		);

		$data = $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data();

		$this->assertTrue( $data['redirects']['served'], 'Its published subpages are redirected to.' );

		delete_option( Settings::OPTION );
		$this->assertFalse( $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data()['redirects']['served'] );
	}

	public function test_titles_carry_no_private_or_protected_prefix(): void {
		self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_parent' => $this->ids['about'],
				'post_status' => 'private',
				'post_title'  => 'Secret Page',
			]
		);
		self::factory()->post->create(
			[
				'post_type'     => 'page',
				'post_parent'   => $this->ids['about'],
				'post_status'   => 'publish',
				'post_title'    => 'Guarded Page',
				'post_password' => 'secret',
			]
		);

		$data   = $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data();
		$titles = array_column( $data['children'], 'title' );
		sort( $titles );

		$this->assertSame( [ 'Guarded Page', 'History', 'Secret Page', 'Team' ], $titles );
		$this->assertFalse( has_filter( 'private_title_format' ) );
		$this->assertFalse( has_filter( 'protected_title_format' ) );
	}

	/**
	 * Invalid parameters of the hierarchy route.
	 *
	 * @return array<string,array{0:array<string,mixed>,1:string}>
	 */
	public static function crafted_hierarchy_queries(): array {
		return [
			'page zero'             => [ [ 'children_page' => '0' ], 'children_page' ],
			'page negative'         => [ [ 'children_page' => '-1' ], 'children_page' ],
			'page not a number'     => [ [ 'children_page' => 'abc' ], 'children_page' ],
			'page a fraction'       => [ [ 'children_page' => '1.5' ], 'children_page' ],
			'page empty'            => [ [ 'children_page' => '' ], 'children_page' ],
			'page an array'         => [ [ 'children_page' => [ '2' ] ], 'children_page' ],
			'page slashed'          => [ [ 'children_page' => "2\\'" ], 'children_page' ],
			'per page zero'         => [ [ 'children_per_page' => '0' ], 'children_per_page' ],
			'per page past the max' => [ [ 'children_per_page' => '51' ], 'children_per_page' ],
			'per page not a number' => [ [ 'children_per_page' => 'ten' ], 'children_per_page' ],
			'per page empty'        => [ [ 'children_per_page' => '' ], 'children_per_page' ],
			'per page an array'     => [ [ 'children_per_page' => [ '10' ] ], 'children_per_page' ],
			'per page slashed'      => [ [ 'children_per_page' => "10\\'" ], 'children_per_page' ],
			'tree unknown'          => [ [ 'tree' => 'yes' ], 'tree' ],
			'tree empty'            => [ [ 'tree' => '' ], 'tree' ],
			'tree an array'         => [ [ 'tree' => [ '1' ] ], 'tree' ],
			'tree slashed'          => [ [ 'tree' => "1\\'" ], 'tree' ],
		];
	}

	/**
	 * @dataProvider crafted_hierarchy_queries
	 *
	 * @param array<string,mixed> $query Query parameters.
	 * @param string              $param Name of the invalid parameter.
	 */
	public function test_a_hierarchy_query_the_screens_never_send_is_refused( array $query, string $param ): void {
		$response = $this->get( '/posts/' . $this->ids['about'] . '/hierarchy', $query );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		$this->assertSame( [ $param ], array_keys( $response->get_data()['data']['params'] ) );
	}

	/**
	 * Valid parameters of the hierarchy route and their results.
	 *
	 * @return array<string,array{0:array<string,mixed>,1:bool,2:array<int,string>}>
	 */
	public static function hierarchy_queries_read_as_spelled(): array {
		return [
			'none'                 => [ [], false, [ 'History', 'Team' ] ],
			'tree on'              => [ [ 'tree' => '1' ], true, [ 'History', 'Team' ] ],
			'tree in capitals'     => [ [ 'tree' => 'TRUE' ], true, [ 'History', 'Team' ] ],
			'tree off'             => [ [ 'tree' => 'false' ], false, [ 'History', 'Team' ] ],
			'per page at the max'  => [ [ 'children_per_page' => '50' ], false, [ 'History', 'Team' ] ],
			'one per page'         => [ [ 'children_per_page' => '1' ], false, [ 'History' ] ],
			'a page past the last' => [
				[
					'children_page' => '2',
					'tree'          => '1',
				],
				true,
				[],
			],
		];
	}

	/**
	 * @dataProvider hierarchy_queries_read_as_spelled
	 *
	 * @param array<string,mixed> $query  Query parameters.
	 * @param bool                $tree   Whether the response is for the Tree view.
	 * @param array<int,string>   $titles Titles of the subpages.
	 */
	public function test_a_hierarchy_query_is_read_as_the_value_it_spells( array $query, bool $tree, array $titles ): void {
		$response = $this->get( '/posts/' . $this->ids['about'] . '/hierarchy', $query );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $titles, array_column( $response->get_data()['children'], 'title' ) );
		$this->assertSame( ! $tree, array_key_exists( 'ancestors', $response->get_data() ), 'Only the panel’s answer names the ancestors; the Tree view’s has the subpages alone.' );
	}

	public function test_a_hierarchy_path_the_screens_never_send_is_refused(): void {
		$this->assertSame( 404, $this->get( '/posts/abc/hierarchy' )->get_status(), 'No route matches.' );
		$this->assertSame( 'rest_no_route', $this->get( '/posts/abc/hierarchy' )->get_data()['code'] );
		$this->assertSame( 404, $this->get( '/posts/-' . $this->ids['about'] . '/hierarchy' )->get_status() );
		$this->assertSame( 400, $this->get( '/posts/0/hierarchy' )->get_status() );
		$this->assertSame( 'rest_invalid_param', $this->get( '/posts/0/hierarchy' )->get_data()['code'] );
		$this->assertSame( 200, $this->get( '/posts/00' . $this->ids['about'] . '/hierarchy' )->get_status(), 'Leading zeros read as the same ID.' );
	}

	/**
	 * Invalid IDs for the trash preview.
	 *
	 * @return array<string,array{0:mixed}>
	 */
	public static function crafted_preview_ids(): array {
		return [
			'zero'           => [ [ '0' ] ],
			'negative'       => [ [ '-5' ] ],
			'not a number'   => [ [ 'abc' ] ],
			'a fraction'     => [ [ '1.5' ] ],
			'nested'         => [ [ [ '5' ] ] ],
			'slashed'        => [ [ "5\\'" ] ],
			'one past 1000'  => [ range( 1, 1001 ) ],
			'zero, a number' => [ [ 0 ] ],
			'an object'      => [ [ 'a' => 'b' ] ],
			'a number alone' => [ 4.5 ],
		];
	}

	/**
	 * @dataProvider crafted_preview_ids
	 *
	 * @param mixed $ids IDs in the JSON body.
	 */
	public function test_preview_ids_the_list_never_sends_are_refused( $ids ): void {
		$response = $this->preview( [ 'ids' => $ids ] );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		$this->assertSame( [ 'ids' ], array_keys( $response->get_data()['data']['params'] ) );
	}

	/**
	 * Valid IDs for the trash preview, written as page slugs.
	 *
	 * @return array<string,array{0:string,1:array<int,string>}>
	 */
	public static function preview_ids_read_as_spelled(): array {
		return [
			'one'                     => [ 'about', [ 'about' ] ],
			'a comma list'            => [ 'about,team', [ 'about', 'team' ] ],
			'the same page twice'     => [ 'about,about', [ 'about' ] ],
			'an unknown ID'           => [ '999999999', [] ],
			'a page with no subpages' => [ 'history', [] ],
			'empty'                   => [ '', [] ],
		];
	}

	/**
	 * @dataProvider preview_ids_read_as_spelled
	 *
	 * @param string            $names    Comma-separated page slugs or IDs.
	 * @param array<int,string> $previews Slugs of the pages in the preview.
	 */
	public function test_preview_ids_are_read_as_the_pages_they_name( string $names, array $previews ): void {
		$ids = implode( ',', array_map( fn( string $name ): string => (string) ( $this->ids[ $name ] ?? $name ), array_filter( explode( ',', $names ) ) ) );

		$response = $this->preview( [ 'ids' => $ids ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array_map( fn( string $name ): int => $this->ids[ $name ], $previews ), array_column( $response->get_data()['pages'], 'id' ) );
	}

	public function test_a_preview_without_ids_is_refused(): void {
		$response = $this->preview();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_missing_callback_param', $response->get_data()['code'] );
		$this->assertSame( [ 'ids' ], $response->get_data()['data']['params'] );
	}

	public function test_the_same_preview_asked_twice_answers_the_same(): void {
		$query = [ 'ids' => [ $this->ids['about'], $this->ids['team'] ] ];

		$this->assertSame( $this->preview( $query )->get_data(), $this->preview( $query )->get_data() );
	}

	public function test_a_page_already_in_the_trash_is_not_previewed(): void {
		$query = [ 'ids' => [ $this->ids['about'], $this->ids['team'] ] ];
		$this->assertSame( [ $this->ids['about'], $this->ids['team'] ], array_column( $this->preview( $query )->get_data()['pages'], 'id' ), 'Before the trash, both are previewed.' );

		$this->trash_raw( $this->ids['about'] );
		$data = $this->preview( $query )->get_data();

		$this->assertSame( [ $this->ids['team'] ], array_column( $data['pages'], 'id' ), 'Trashing about again moves nothing.' );
		$this->assertSame(
			[
				'count'   => 1,
				'staying' => 0,
				'capped'  => false,
				'front'   => false,
			],
			$data['total']
		);
	}

	public function test_the_trash_preview_describes_each_page_with_subpages(): void {
		$data = $this->preview( [ 'ids' => [ $this->ids['about'], $this->ids['history'], $this->ids['team'] ] ] )->get_data();

		$this->assertSame( [ $this->ids['about'], $this->ids['team'] ], array_column( $data['pages'], 'id' ), 'History has no subpages.' );
		$about = $data['pages'][0];
		$this->assertSame( 'About', $about['title'] );
		$this->assertSame( '/company/about/', $about['path'] );
		$this->assertSame( 2, $about['children'] );
		$this->assertSame( 3, $about['descendants']['count'] );
		$this->assertSame( 'Company', $about['to']['title'] );
		$this->assertSame(
			[
				'from'   => '/company/about/team/leadership/',
				'to'     => '/company/team/leadership/',
				'kept'   => '/company/about__trashed/team/leadership/',
				'direct' => false,
			],
			$about['example'],
			'The direct subpages are selected themselves.'
		);
		$this->assertFalse( $about['denied'] );
		$this->assertFalse( $about['fallback'] );
		$this->assertSame(
			[
				'count'   => 1,
				'staying' => 0,
				'capped'  => false,
				'front'   => false,
			],
			$data['total']
		);
		$this->assertSame( Settings::POLICY_REPARENT, $data['policy'] );
	}

	public function test_the_trash_preview_counts_the_pages_that_stay_out_of_the_trash(): void {
		$root = $this->page( 'root' );
		$home = $this->page( 'home', $root );
		$news = $this->page( 'news', $root );
		$this->page( 'archive', $news );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $home );
		update_option( 'page_for_posts', $news );
		$previewed = fn(): array => $this->preview( [ 'ids' => [ $root ] ] )->get_data()['pages'][0];

		$page = $previewed();
		$this->assertSame( 3, $page['descendants']['count'] );
		$this->assertSame( 3, $page['staying'], 'The page below the posts page stays too.' );
		$this->assertFalse( $page['denied_trash'], 'Not because of the user’s permissions.' );
		$this->assertNull( $page['only'], 'There are two subpages.' );
		$this->assertFalse( $page['denied'], 'They can be moved up.' );
		$this->assertSame( '/root/news/', $page['example']['from'], 'The URL of the front page never changes.' );
		$this->assertTrue( $page['example']['direct'] );

		$this->page( 'staff', $this->page( 'people', $root ) );
		$page = $previewed();
		$this->assertSame( 5, $page['descendants']['count'] );
		$this->assertSame( 3, $page['staying'] );

		$about = $this->preview( [ 'ids' => [ $this->ids['about'] ] ] )->get_data()['pages'][0];
		$this->assertSame( 0, $about['staying'] );
		$this->assertFalse( $about['denied_trash'] );
	}

	public function test_the_preview_of_a_posts_page_that_is_selected_or_below_too_many_subpages(): void {
		$root = $this->page( 'root' );
		$news = $this->page( 'news', $root );
		foreach ( [ 'a', 'b', 'c', 'd', 'e' ] as $slug ) {
			$this->page( $slug, $news );
		}
		update_option( 'show_on_front', 'page' );
		update_option( 'page_for_posts', $news );
		$previewed = fn( array $ids ): array => array_column( $this->preview( [ 'ids' => $ids ] )->get_data()['pages'], null, 'id' )[ $root ];

		$alone = $previewed( [ $root ] );
		$this->assertSame( [ 6, false, 'posts' ], [ $alone['staying'], $alone['denied_trash'], $alone['only'] ] );
		$both = $previewed( [ $root, $news ] );
		$this->assertSame( [ 0, false, null ], [ $both['staying'], $both['denied_trash'], $both['only'] ], 'The posts page is trashed because it is selected.' );

		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 3 );
		$capped = $previewed( [ $root ] );
		$this->assertSame( [ 3, 3 ], [ $capped['descendants']['count'], $capped['staying'] ], 'Not more pages stay than are counted.' );
		$this->assertTrue( $capped['fallback'] );
		$this->assertFalse( $capped['denied_trash'], 'All of them move up.' );
	}

	public function test_the_preview_names_the_only_subpage_when_it_stays_out_of_the_trash(): void {
		$root = $this->page( 'root' );
		$kid  = $this->page( 'kid', $root );
		$only = fn(): ?string => $this->preview( [ 'ids' => [ $root ] ] )->get_data()['pages'][0]['only'];
		$this->assertNull( $only() );

		update_option( 'wp_page_for_privacy_policy', $kid );
		$this->assertSame( 'privacy', $only() );

		update_option( 'page_on_front', $kid );
		$this->assertSame( 'privacy', $only(), 'The front page shows the latest posts.' );

		update_option( 'show_on_front', 'page' );
		$this->assertSame( 'front', $only() );

		$this->page( 'other', $root );
		$this->assertNull( $only() );
	}

	public function test_the_preview_says_when_the_published_front_page_is_directly_below_a_page(): void {
		$root  = $this->page( 'root' );
		$home  = $this->page( 'home', $root );
		$front = fn( int $id ): bool => $this->preview( [ 'ids' => [ $id ] ] )->get_data()['pages'][0]['front'];
		update_option( 'page_on_front', $home );
		$this->assertFalse( $front( $root ), 'The front page shows the latest posts.' );

		update_option( 'show_on_front', 'page' );
		$this->assertTrue( $front( $root ) );
		$this->page( 'other', $root );
		$this->assertTrue( $front( $root ), 'Next to another subpage.' );
		$this->assertFalse( $front( $this->ids['about'] ) );

		wp_update_post(
			[
				'ID'          => $home,
				'post_status' => 'draft',
			]
		);
		$this->assertFalse( $front( $root ), 'A draft.' );

		update_option( 'page_on_front', $this->ids['leadership'] );
		$this->assertFalse( $front( $this->ids['about'] ), 'Two levels below.' );
		$this->assertTrue( $front( $this->ids['team'] ) );
		$this->set_permalink_structure( '' );
		$this->assertFalse( $front( $this->ids['team'] ), 'With Plain permalinks no URL changes.' );
	}

	public function test_the_total_says_when_the_front_page_is_directly_below_a_selected_page(): void {
		$front = fn( array $ids, array $selected = [] ): bool => $this->preview(
			[
				'ids'      => $ids,
				'selected' => $selected,
			]
		)->get_data()['total']['front'];
		$about = $this->ids['about'];
		$team  = $this->ids['team'];
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->ids['leadership'] );

		$this->assertTrue( $front( [ $about, $team ] ) );
		$this->assertTrue( $front( array_merge( range( 900000, 900049 ), [ $team ] ) ), 'Past the limit.' );
		$this->assertFalse( $front( [ $about ] ), 'Two levels below.' );
		$this->assertFalse( $front( [ $about, $team ], [ $this->ids['leadership'] ] ), 'It is selected itself.' );
	}

	public function test_the_front_page_below_a_trashed_subpage_is_not_below_the_pages_above_it(): void {
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->ids['leadership'] );
		$this->trash_raw( $this->ids['team'] );

		$about = $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data();

		$this->assertSame( 1, $about['descendants']['count'], 'Only History, whose URL changes.' );
		$this->assertSame( '', $about['front'] );
		$this->assertSame( '', $this->get( '/posts/' . $this->ids['company'] . '/hierarchy' )->get_data()['children'][0]['front'] );
	}

	public function test_the_hierarchy_says_whether_the_page_is_the_front_page_or_above_it(): void {
		$front = fn( string $slug ): string => $this->get( '/posts/' . $this->ids[ $slug ] . '/hierarchy' )->get_data()['front'];
		$rows  = fn(): array => array_column( $this->get( '/posts/' . $this->ids['about'] . '/hierarchy' )->get_data()['children'], 'front', 'id' );
		update_option( 'page_on_front', $this->ids['leadership'] );
		$this->assertSame( '', $front( 'team' ), 'The front page shows the latest posts.' );

		update_option( 'show_on_front', 'page' );
		$this->assertSame( [ 'self', 'below', 'below', '' ], array_map( $front, [ 'leadership', 'team', 'company', 'history' ] ) );
		$this->assertEquals(
			[
				$this->ids['history'] => '',
				$this->ids['team']    => 'below',
			],
			$rows()
		);

		$this->set_permalink_structure( '' );
		$this->assertSame( '', $front( 'team' ), 'With Plain permalinks no URL changes.' );
		$this->set_permalink_structure( '/%postname%/' );
		wp_update_post(
			[
				'ID'          => $this->ids['leadership'],
				'post_status' => 'draft',
			]
		);
		$this->assertSame( [ '', '' ], [ $front( 'team' ), $front( 'leadership' ) ], 'A draft.' );
	}

	public function test_the_total_of_the_preview_counts_the_subpages_that_stay_out_of_the_trash_once(): void {
		$first  = $this->page( 'first' );
		$second = $this->page( 'second', $first );
		$home   = $this->page( 'home', $first );
		$news   = $this->page( 'news', $second );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $home );
		update_option( 'page_for_posts', $news );
		$total = fn( int ...$selected ): array => $this->preview(
			[
				'ids'      => [ $first, $second ],
				'selected' => $selected,
			]
		)->get_data()['total'];

		$this->assertSame( [ 2, 2 ], [ $total()['count'], $total()['staying'] ] );
		$this->assertSame( [ 1, 1 ], [ $total( $news )['count'], $total( $news )['staying'] ], 'The posts page is selected itself.' );

		$this->page( 'other', $second );
		$this->assertSame( [ 3, 2 ], [ $total()['count'], $total()['staying'] ] );
	}

	public function test_an_editor_s_preview_doesn_t_blame_permissions_for_the_posts_page(): void {
		$root = $this->page( 'root' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_for_posts', $this->page( 'news', $root ) );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$page = $this->preview( [ 'ids' => [ $root ] ] )->get_data()['pages'][0];

		$this->assertSame( [ 1, false ], [ $page['staying'], $page['denied_trash'] ] );
	}

	public function test_the_kept_example_follows_core_s_trashed_slug(): void {
		$long = $this->page( str_repeat( 'b', 200 ), $this->ids['company'] );
		$this->page( 'kid', $long );

		$data = $this->preview( [ 'ids' => [ $long ] ] )->get_data();

		$this->assertSame( '/company/' . str_repeat( 'b', 191 ) . '__trashed/kid/', $data['pages'][0]['example']['kept'], 'Core cuts the slug to 191 bytes before the suffix.' );
	}

	public function test_under_plain_permalinks_the_preview_shows_no_url(): void {
		$this->set_permalink_structure( '' );

		$about = $this->preview( [ 'ids' => [ $this->ids['about'] ] ] )->get_data()['pages'][0];

		$this->assertSame( '', $about['path'] );
		$this->assertNull( $about['example'], 'No URL changes, so the dialog shows none.' );
	}

	public function test_the_trash_preview_says_when_some_subpages_cannot_be_moved(): void {
		$locked = $this->ids['team'];
		add_filter(
			'map_meta_cap',
			static function ( array $caps, string $cap, int $user_id, array $args ) use ( $locked ): array {
				return 'edit_post' === $cap && isset( $args[0] ) && $locked === (int) $args[0] ? [ 'do_not_allow' ] : $caps;
			},
			10,
			4
		);

		$data = $this->preview( [ 'ids' => [ $this->ids['about'] ] ] )->get_data();

		$this->assertTrue( $data['pages'][0]['denied'] );
	}

	public function test_the_trash_preview_counts_each_subpage_once_and_leaves_out_selected_ones(): void {
		$ids      = $this->ids;
		$previews = [
			'a page alone'               => [ [ 'about' ], [ 'about' ], 3 ],
			'its subpage too'            => [ [ 'about', 'team' ], [ 'about', 'team' ], 2 ],
			'the subpage first'          => [ [ 'team', 'about' ], [ 'team', 'about' ], 2 ],
			'a subpage without subpages' => [ [ 'about' ], [ 'about', 'history' ], 2 ],
			'every subpage'              => [ [ 'about', 'team' ], [ 'about', 'team', 'history', 'leadership' ], 0 ],
			'all levels, about unticked' => [ [ 'company', 'team' ], [ 'company', 'team' ], 3 ],
		];
		foreach ( $previews as $label => [ $parents, $selected, $count ] ) {
			$to_ids = static fn( array $slugs ): array => array_map( static fn( string $slug ): int => $ids[ $slug ], $slugs );
			$data   = $this->preview(
				[
					'ids'      => $to_ids( $parents ),
					'selected' => $to_ids( $selected ),
				]
			)->get_data();
			$this->assertSame(
				[
					'count'   => $count,
					'staying' => 0,
					'capped'  => false,
					'front'   => false,
				],
				$data['total'],
				$label
			);
		}
	}

	public function test_the_trash_preview_shares_one_capped_budget(): void {
		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 2 );

		$data = $this->preview( [ 'ids' => [ $this->ids['company'], $this->ids['team'] ] ] )->get_data();

		$this->assertTrue( $data['pages'][0]['fallback'], 'Company has more subpages than the cap.' );
		$this->assertSame(
			[
				'count'   => 2,
				'staying' => 0,
				'capped'  => true,
				'front'   => false,
			],
			$data['total']
		);
	}

	public function test_the_trash_preview_answers_only_users_who_can_trash_some_supported_type(): void {
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->preview( [ 'ids' => [ $this->ids['about'] ] ] )->get_status(), 'A visitor is asked to log in.' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$this->assertSame( 403, $this->preview( [ 'ids' => [ $this->ids['about'] ] ] )->get_status(), 'A subscriber can trash nothing, so the preview refuses before reading any ID.' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );
		$this->assertSame( 403, $this->preview( [ 'ids' => [ $this->ids['about'] ] ] )->get_status(), 'An author can’t trash pages.' );
	}

	public function test_the_trash_preview_skips_pages_the_user_cannot_trash(): void {
		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		$mine   = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_author' => $editor,
			]
		);
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'contributor' ] ) );
		add_filter(
			'user_has_cap',
			static function ( array $caps ) {
				$caps['delete_pages'] = true;
				return $caps;
			}
		);

		$data = $this->preview( [ 'ids' => [ $this->ids['about'], $mine ] ] )->get_data();

		$this->assertSame( [], $data['pages'], 'Allowed to ask, but not to trash these pages.' );
	}

	public function test_the_trash_preview_carries_each_page_s_own_policy(): void {
		$about = $this->ids['about'];
		add_filter( 'kiln_hierarchy_guard_trash_policy', static fn( string $policy, \WP_Post $post ): string => $about === (int) $post->ID ? Settings::POLICY_KEEP : $policy, 10, 2 );

		$data = $this->preview( [ 'ids' => [ $about, $this->ids['team'] ] ] )->get_data();

		$this->assertSame( [ Settings::POLICY_KEEP, Settings::POLICY_REPARENT ], array_column( $data['pages'], 'policy' ) );
		$this->assertSame( Settings::POLICY_REPARENT, $data['policy'], 'The site default, for a bulk dialog.' );
	}

	public function test_under_only_warn_the_trash_preview_says_that_subpages_stay(): void {
		update_option( Settings::OPTION, [ 'mode' => 'warn' ] );
		$filter = static fn(): string => Settings::POLICY_TRASH_CHILDREN;
		add_filter( 'kiln_hierarchy_guard_default_trash_policy', $filter );
		add_filter( 'kiln_hierarchy_guard_trash_policy', $filter );

		$data = $this->preview( [ 'ids' => [ $this->ids['about'], $this->ids['team'] ] ] )->get_data();

		$this->assertSame( [ Settings::POLICY_KEEP, Settings::POLICY_KEEP ], array_column( $data['pages'], 'policy' ) );
		$this->assertSame( Settings::POLICY_KEEP, $data['policy'] );
	}

	public function test_the_trash_preview_checks_both_rights(): void {
		$locked = $this->ids['team'];
		add_filter(
			'map_meta_cap',
			static function ( array $caps, string $cap, int $user_id, array $args ) use ( $locked ): array {
				return 'delete_post' === $cap && isset( $args[0] ) && $locked === (int) $args[0] ? [ 'do_not_allow' ] : $caps;
			},
			10,
			4
		);

		$page = $this->preview( [ 'ids' => [ $this->ids['about'] ] ] )->get_data()['pages'][0];

		$this->assertFalse( $page['denied'], 'Team can be moved.' );
		$this->assertTrue( $page['denied_trash'], 'Team can’t be trashed.' );

		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 1 );
		$capped = $this->preview( [ 'ids' => [ $this->ids['about'] ] ] )->get_data()['pages'][0];
		$this->assertTrue( $capped['fallback'] );
		$this->assertFalse( $capped['denied_trash'], 'Too many to trash, so Team moves up.' );
	}

	public function test_the_trash_preview_reports_pages_past_its_limit(): void {
		$ids = array_merge( [ $this->ids['about'] ], range( 900000, 900050 ) );

		$data = $this->preview( [ 'ids' => $ids ] )->get_data();

		$this->assertSame( 2, $data['more'] );
		$this->assertSame( [ 3, false ], [ $data['total']['count'], $data['total']['capped'] ], 'The pages past the limit were checked too.' );
	}

	public function test_the_total_counts_the_subpages_of_pages_past_the_limit(): void {
		$ids      = array_merge( range( 900000, 900049 ), [ $this->ids['about'], $this->ids['team'] ] );
		$selected = fn( string ...$slugs ): array => $this->preview(
			[
				'ids'      => $ids,
				'selected' => array_map( fn( string $slug ): int => $this->ids[ $slug ], $slugs ),
			]
		)->get_data();

		$data = $selected();
		$this->assertSame( [ [], 2 ], [ $data['pages'], $data['more'] ] );
		$this->assertSame(
			[
				'count'   => 2,
				'staying' => 0,
				'capped'  => false,
				'front'   => false,
			],
			$data['total'],
			'History and Leadership aren’t selected.'
		);
		$this->assertSame( 0, $selected( 'history', 'leadership' )['total']['count'] );

		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 1 );
		$capped = $selected()['total'];
		$this->assertSame( [ 1, true ], [ $capped['count'], $capped['capped'] ] );
	}

	public function test_the_total_counts_the_posts_page_below_a_page_past_the_limit_as_staying(): void {
		update_option( 'show_on_front', 'page' );
		update_option( 'page_for_posts', $this->ids['history'] );

		$total = $this->preview( [ 'ids' => array_merge( range( 900000, 900049 ), [ $this->ids['about'] ] ) ] )->get_data()['total'];

		$this->assertSame( [ 3, 1 ], [ $total['count'], $total['staying'] ] );
	}

	public function test_a_count_that_stops_still_says_that_a_page_stays_out_of_the_trash(): void {
		$first = $this->page( 'first' );
		$news  = $this->page( 'news', $first );
		$this->page( 'one', $first );
		$this->page( 'two', $first );
		$this->page( 'three', $first );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_for_posts', $news );
		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 3 );
		$total = fn( array $ids ): array => $this->preview( [ 'ids' => array_merge( range( 900000, 900049 ), $ids ) ] )->get_data()['total'];
		$stays = [
			'count'   => 3,
			'staying' => 1,
			'capped'  => true,
			'front'   => false,
		];

		$this->assertSame( $stays, $total( [ $first ] ) );

		$pages = $this->preview( [ 'ids' => [ $this->ids['team'], $first ] ] )->get_data()['pages'];
		$this->assertSame( [ null, 1 ], [ $pages[1]['fallback'], $pages[1]['staying'] ], 'The pages share one count.' );

		$other = $this->page( 'other' );
		$this->page( 'four', $other );
		wp_update_post(
			[
				'ID'          => $news,
				'post_parent' => $other,
			]
		);
		$this->page( 'five', $first );
		add_filter( 'map_meta_cap', static fn( array $caps, string $cap, int $user, array $args ): array => 'delete_post' === $cap && $other === (int) $args[0] ? [ 'do_not_allow' ] : $caps, 10, 4 );
		$this->assertSame( array_merge( $stays, [ 'staying' => 0 ] ), $total( [ $first, $other ] ), 'The user can’t trash the parent of the posts page.' );
	}

	public function test_a_special_page_in_the_trash_is_not_told_as_staying(): void {
		$first = $this->page( 'first' );
		$news  = $this->page( 'news', $first );
		$this->page( 'one', $first );
		$this->page( 'two', $first );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_for_posts', $news );
		$this->trash_raw( $news );
		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 1 );

		$total = $this->preview( [ 'ids' => [ $first ] ] )->get_data()['total'];

		$this->assertSame( [ 1, 0, true ], [ $total['count'], $total['staying'], $total['capped'] ] );
	}

	public function test_the_total_leaves_out_pages_past_the_limit_that_are_not_trashed(): void {
		$ids = array_merge( range( 900000, 900049 ), [ $this->ids['about'] ] );
		$this->trash_raw( $this->ids['about'] );
		$this->assertSame( 0, $this->preview( [ 'ids' => $ids ] )->get_data()['total']['count'], 'About is in the Trash already.' );

		$ids[50] = $this->ids['team'];
		$this->assertSame( 1, $this->preview( [ 'ids' => $ids ] )->get_data()['total']['count'] );
		add_filter( 'map_meta_cap', static fn( array $caps, string $cap ): array => 'delete_post' === $cap ? [ 'do_not_allow' ] : $caps, 10, 2 );
		$this->assertSame( 0, $this->preview( [ 'ids' => $ids ] )->get_data()['total']['count'], 'The user can’t trash Team.' );
	}

	public function test_the_number_of_pages_past_the_limit_does_not_change_the_number_of_queries(): void {
		$queries = function ( array $past ): int {
			$before = get_num_queries();
			$this->preview( [ 'ids' => array_merge( range( 900000, 900049 ), [ $this->ids['about'] ], $past ) ] );
			return get_num_queries() - $before;
		};
		$queries( [] );

		$this->assertSame( $queries( [] ), $queries( range( 900050, 900997 ) ) );
	}

	public function test_the_trash_preview_takes_a_whole_selection_in_the_body_of_a_post(): void {
		// A screen with 999 rows, which would be too many IDs for a query string.
		$response = $this->preview( [ 'ids' => array_merge( [ $this->ids['about'] ], range( 900000, 900997 ) ) ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ $this->ids['about'] ], array_column( $response->get_data()['pages'], 'id' ) );
		$this->assertSame( 949, $response->get_data()['more'], 'The pages past the first 50, which the dialog counts as it is told.' );
	}

	public function test_the_trash_preview_takes_at_most_a_thousand_ids(): void {
		$this->assertSame( 200, $this->preview( [ 'ids' => range( 1, 1000 ) ] )->get_status() );
		$this->assertSame( 400, $this->preview( [ 'ids' => range( 1, 1001 ) ] )->get_status() );
	}

	public function test_the_trash_preview_is_asked_for_with_a_post_only(): void {
		$request = new WP_REST_Request( 'GET', '/kiln-hierarchy-guard/v1/trash-preview' );
		$request->set_query_params( [ 'ids' => [ $this->ids['about'] ] ] );

		$this->assertSame( 404, rest_do_request( $request )->get_status(), 'No route answers a GET: the dialog posts.' );
	}

	public function test_a_page_counted_past_the_shared_budget_has_an_unknown_fallback(): void {
		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 3 );

		$data = $this->preview( [ 'ids' => [ $this->ids['team'], $this->ids['about'] ] ] )->get_data();

		$this->assertFalse( $data['pages'][0]['fallback'], 'Team was counted in full.' );
		$this->assertNull( $data['pages'][1]['fallback'], 'About was counted against what was left.' );
	}

	public function test_the_capability_checks_share_one_batch(): void {
		add_filter( 'kiln_hierarchy_guard_batch_threshold', static fn(): int => 2 );
		$locked = $this->ids['leadership'];
		add_filter(
			'map_meta_cap',
			static function ( array $caps, string $cap, int $user_id, array $args ) use ( $locked ): array {
				return 'edit_post' === $cap && isset( $args[0] ) && $locked === (int) $args[0] ? [ 'do_not_allow' ] : $caps;
			},
			10,
			4
		);

		$data = $this->preview( [ 'ids' => [ $this->ids['about'], $this->ids['team'] ] ] )->get_data();

		$this->assertFalse( $data['pages'][1]['denied'], 'About used the whole batch, so Team’s subpages were not checked.' );
	}

	public function test_the_trash_preview_example_skips_a_draft_subpage_without_a_slug(): void {
		$parent = $this->page( 'parent' );
		self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => '',
				'post_title'  => 'Draft',
				'post_parent' => $parent,
				'post_status' => 'draft',
			]
		);
		$this->page( 'live', $parent );

		$example = $this->preview( [ 'ids' => [ $parent ] ] )->get_data()['pages'][0]['example'];

		$this->assertSame( '/parent/live/', $example['from'] );
		$this->assertNotSame( '/parent/', $example['from'], 'The draft is not the example.' );
	}

	public function test_the_trash_preview_example_is_a_published_subpage_past_the_ones_it_checks(): void {
		add_filter( 'kiln_hierarchy_guard_batch_threshold', static fn(): int => 2 );
		$parent = $this->page( 'parent' );
		foreach ( [ 'one', 'two', 'three' ] as $slug ) {
			$this->page( $slug, $parent, 'draft' );
		}
		$this->page( 'four', $parent );

		$this->assertSame( '/parent/four/', $this->preview( [ 'ids' => [ $parent ] ] )->get_data()['pages'][0]['example']['from'] );
	}

	public function test_the_trash_preview_example_is_not_a_selected_page(): void {
		$parent = $this->page( 'parent' );
		$live   = $this->page( 'live', $parent );
		$this->page( 'draft', $parent, 'draft' );
		$request = [
			'ids'      => [ $parent ],
			'selected' => [ $parent, $live ],
		];
		$this->assertNull( $this->preview( $request )->get_data()['pages'][0]['example'] );

		$this->page( 'below', $live );
		$this->assertSame( '/parent/live/below/', $this->preview( $request )->get_data()['pages'][0]['example']['from'], 'Its own subpage gets a new URL.' );
	}

	public function test_the_trash_preview_example_is_null_when_only_drafts_lack_a_slug(): void {
		$parent = $this->page( 'parent' );
		self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => '',
				'post_title'  => 'Draft',
				'post_parent' => $parent,
				'post_status' => 'draft',
			]
		);

		$page = $this->preview( [ 'ids' => [ $parent ] ] )->get_data()['pages'][0];

		$this->assertNull( $page['example'] );
	}

	public function test_a_preview_whose_read_of_the_ancestors_fails_answers_an_error(): void {
		wp_cache_flush();

		$failed = Harness::while_failing( static fn( string $query ): bool => str_starts_with( $query, 'SELECT post_status, ID FROM' ), fn(): WP_REST_Response => $this->preview( [ 'ids' => [ $this->ids['about'] ] ] ) );

		$this->assertSame( 503, $failed->get_status() );
		$this->assertSame( 'kiln_hierarchy_guard_unreadable', $failed->get_data()['code'] );
		$this->assertSame( '', $failed->get_data()['message'], 'The script has its own message.' );
		$this->assertSame( 200, $this->preview( [ 'ids' => [ $this->ids['about'] ] ] )->get_status() );
	}

	public function test_a_page_whose_subpages_could_not_be_counted_is_still_in_the_total(): void {
		$failed = Harness::while_failing( static fn( string $query ): bool => str_starts_with( $query, 'SELECT COUNT(*) FROM ( SELECT ID' ), fn(): WP_REST_Response => $this->preview( [ 'ids' => [ $this->ids['about'] ] ] ) );

		$this->assertSame( 200, $failed->get_status() );
		$this->assertSame( 3, $failed->get_data()['total']['count'], 'A total of 0 would trash the page without a question.' );
	}
}
