<?php
/**
 * Tests for sites where the Trash is turned off.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Admin\Assets;
use KilnHierarchyGuard\Admin\Meta_Box;
use KilnHierarchyGuard\Admin\Settings_Page;
use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Overview;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Redirects\Pairs;
use KilnHierarchyGuard\Redirects\Pairs_Blocks;
use KilnHierarchyGuard\Redirects\Providers;
use KilnHierarchyGuard\Redirects\Records;
use KilnHierarchyGuard\Redirects\Resolver;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Trash\Change_Log;
use KilnHierarchyGuard\Trash\Mover;
use KilnHierarchyGuard\Trash\Operations;
use KilnHierarchyGuard\Trash\Trash_Handler;
use WP_UnitTestCase;

/**
 * Runs each test in a separate process, because WordPress defines the
 * EMPTY_TRASH_DAYS constant when it loads.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class TrashOffTest extends WP_UnitTestCase {

	use Trash_Fixtures;

	public static function set_up_before_class(): void {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- Environment of the test's child processes.
		putenv( 'KILN_HIERARCHY_GUARD_TESTS_EMPTY_TRASH_DAYS=0' );
		parent::set_up_before_class();
	}

	public static function tear_down_after_class(): void {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- Environment of the test's child processes.
		putenv( 'KILN_HIERARCHY_GUARD_TESTS_EMPTY_TRASH_DAYS' );
		parent::tear_down_after_class();
	}

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings::OPTION );
		Post_Types::reset();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	public function test_with_the_trash_off_every_policy_moves_the_subpages_up(): void {
		$this->assertSame( 0, EMPTY_TRASH_DAYS, 'Precondition: this process runs with the Trash turned off.' );

		foreach ( Settings::POLICIES as $policy ) {
			$this->assertSame(
				[
					'policy'   => 'reparent',
					'fallback' => false,
				],
				Trash_Handler::effective_policy( $policy, 3 ),
				$policy
			);
		}
	}

	public function test_with_the_trash_off_the_subpages_move_under_the_page_s_own_parent_even_in_the_trash(): void {
		$this->assertSame( 0, EMPTY_TRASH_DAYS, 'Precondition: this process runs with the Trash turned off.' );
		$this->assertTrue( Trash_Handler::trash_is_off() );
		$ids = $this->make_tree();
		$this->trash_raw( $ids['company'] );
		$overview = new Overview( new Providers(), new Change_Log() );

		$this->assertSame( $ids['company'], Trash_Handler::moves_under( get_post( $ids['about'] ) ) );
		$this->assertStringEndsWith( 'its 2 subpages under “Company”.', $overview->describe( get_post( $ids['about'] ) )['trash_note'] );

		wp_delete_post( $ids['about'], true );
		$this->assertSame( $ids['company'], (int) get_post_field( 'post_parent', $ids['team'] ), 'Core agrees: under the parent in the Trash.' );
	}

	public function test_with_the_trash_turned_off_since_a_trash_s_list_finds_the_subpages_where_that_trash_moved_them(): void {
		$this->assertSame( 0, EMPTY_TRASH_DAYS, 'Precondition: this process runs with the Trash turned off.' );
		$ids    = $this->make_tree();
		$change = $this->team_then_about_trashed( $ids, $ids['company'] );

		$this->assertSame(
			[
				'company/about/team' => 'company',
				'company/about'      => 'company',
			],
			array_column( Pairs_Blocks::change_blocks( $change ), 'base', 'old' ),
			'Team\'s subpage moved up under About, and About\'s trash moved it on under Company, before the Trash was turned off.'
		);
		$this->assertSame( $ids['company'], Trash_Handler::moves_under( get_post( $ids['about'] ) ), 'Where the Trash moves About\'s subpages: its parent.' );
		$this->assertSame( $ids['company'], (int) get_post_field( 'post_parent', $ids['leadership'] ) );
	}

	public function test_with_the_trash_turned_off_after_a_trash_under_a_parent_in_the_trash_the_list_has_every_pair_the_server_serves(): void {
		$this->assertSame( 0, EMPTY_TRASH_DAYS, 'Precondition: this process runs with the Trash turned off.' );
		$this->set_permalink_structure( '/%postname%/' );
		$ids = $this->make_tree();
		// Company was already in the Trash, so the subpages of About moved to the top level.
		$this->trash_raw( $ids['company'] );
		$change = $this->team_then_about_trashed( $ids, 0 );
		$pairs  = new Pairs();

		$collected = $pairs->collect_change( $change );
		$page      = $pairs->page( $collected, 1, 100 );

		$this->assertSame(
			[
				'company/about/team' => '',
				'company/about'      => '',
			],
			array_column( Pairs_Blocks::change_blocks( $change ), 'base', 'old' ),
			'Where the trash put them, not where a delete would put them now: About was trashed with the Trash on.'
		);
		$this->assertSame(
			[
				'/company/about/team/leadership/ -> /leadership/',
				'/company/about/history/ -> /history/',
			],
			array_map( static fn( array $pair ): string => $pair['old'] . ' -> ' . $pair['new'], $page['pairs'] )
		);
		$this->assertSame(
			[
				[
					'old'    => '/company/about/team/',
					'reason' => 'trash',
				],
				[
					'old'    => '/company/about/',
					'reason' => 'trash',
				],
			],
			$page['unresolved']
		);
		$resolver = new Resolver( new Ledger() );
		foreach ( $collected['pairs'] as $pair ) {
			$this->assertSame( $pair['id'], (int) ( $resolver->resolve( 'page', $pair['old'] )->ID ?? 0 ), $pair['old'] );
		}
		$this->set_permalink_structure( '' );
	}

	public function test_with_the_trash_turned_off_while_a_move_is_queued_its_trashed_target_is_passed_for_where_the_trash_moves_them(): void {
		$this->assertSame( 0, EMPTY_TRASH_DAYS, 'Precondition: this process runs with the Trash turned off.' );
		$ids = $this->make_tree();
		// Team was trashed while the Trash was on. About was trashed before the job that moves Team's subpages to it.
		$this->trash_raw( $ids['team'] );
		$job = Operations::new_job(
			Operations::TYPE_REPARENT,
			$ids['team'],
			'page',
			0,
			[
				'to'    => $ids['about'],
				'paths' => [ 'company/about/team' ],
			]
		);
		$this->trash_raw( $ids['about'] );

		$job = Harness::run_job( new Operations( new Ledger(), new Mover() ), $job );

		$change = [
			'id'        => 'team',
			'updated'   => time(),
			'action'    => Change_Log::ACTION_TRASH,
			'post_type' => 'page',
			'roots'     => [
				$ids['team'] => [
					'root'   => $ids['team'],
					'policy' => 'reparent',
					'path'   => 'company/about/team',
					'to'     => $ids['about'],
					'counts' => [ 'moved' => 1 ],
				],
			],
		];
		$this->assertSame(
			[
				'to'     => $ids['company'],
				'parent' => $ids['company'],
				'listed' => [ 'company/about/team' => 'company' ],
			],
			[
				'to'     => $job['to'],
				'parent' => (int) get_post_field( 'post_parent', $ids['leadership'] ),
				'listed' => array_column( Pairs_Blocks::change_blocks( $change ), 'base', 'old' ),
			],
			'Team was trashed with the Trash on, so Leadership moves under its nearest ancestor not in the Trash, where the list says it went; not under About, in the Trash.'
		);
	}

	public function test_with_the_trash_off_the_note_says_what_deleting_the_page_permanently_does(): void {
		$this->assertSame( 0, EMPTY_TRASH_DAYS, 'Precondition: this process runs with the Trash turned off.' );
		$ids      = $this->make_tree();
		$extra    = $this->page( 'extra', $ids['company'] );
		$overview = new Overview( new Providers(), new Change_Log() );

		$this->assertSame( 'Deleting this page permanently moves its 1 subpage under “About”.', $overview->describe( get_post( $ids['team'] ) )['trash_note'] );
		$this->assertSame( 'Deleting this page permanently makes its 2 subpages top-level pages.', $overview->describe( get_post( $ids['company'] ) )['trash_note'] );
		wp_delete_post( $extra, true );
		$this->assertSame( 'Deleting this page permanently makes its 1 subpage a top-level page.', $overview->describe( get_post( $ids['company'] ) )['trash_note'] );
	}

	public function test_with_the_trash_off_the_note_under_only_warn_says_that_the_subpages_move_up(): void {
		$this->assertSame( 0, EMPTY_TRASH_DAYS, 'Precondition: this process runs with the Trash turned off.' );
		update_option( Settings::OPTION, [ Settings::KEY_MODE => Settings::MODE_WARN ] );
		$ids = $this->make_tree();

		$this->assertSame( 'Deleting this page permanently moves its 1 subpage under “About”.', ( new Overview( new Providers(), new Change_Log() ) )->describe( get_post( $ids['team'] ) )['trash_note'] );
	}

	public function test_with_the_trash_off_no_link_offers_the_policy_setting(): void {
		$this->assertSame( 0, EMPTY_TRASH_DAYS, 'Precondition: this process runs with the Trash turned off.' );

		$config = ( new Assets( new Providers(), dirname( __DIR__, 2 ) ) )->config();

		$this->assertSame( '', $config['policyUrl'], 'No setting changes what deleting does.' );
	}

	public function test_with_the_trash_off_the_settings_help_says_the_subpages_always_move_up(): void {
		$this->assertSame( 0, EMPTY_TRASH_DAYS, 'Precondition: this process runs with the Trash turned off.' );

		ob_start();
		( new Settings_Page( new Providers(), new Records( new Ledger() ) ) )->render_trash_policy();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '<p class="description" id="kiln-hierarchy-guard-trash-policy-help">The Trash is turned off on this site, so deleted pages skip it and their subpages always move up one level.</p>', $html, 'Not that another option can be chosen each time.' );
	}

	public function test_with_the_trash_off_only_warn_says_that_wordpress_moves_the_subpages_up(): void {
		$this->assertSame( 0, EMPTY_TRASH_DAYS, 'Precondition: this process runs with the Trash turned off.' );

		ob_start();
		( new Settings_Page( new Providers(), new Records( new Ledger() ) ) )->render_mode();
		$html = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'stay where they are', $html );
		$this->assertStringContainsString( 'so Hierarchy Guard can’t redirect them later. The Trash is turned off on this site, so when a page is deleted, WordPress moves its subpages up one level.</p>', $html );
	}

	public function test_with_the_trash_off_no_mode_promises_a_choice_for_the_subpages(): void {
		$this->assertSame( 0, EMPTY_TRASH_DAYS, 'Precondition: this process runs with the Trash turned off.' );

		ob_start();
		( new Settings_Page( new Providers(), new Records( new Ledger() ) ) )->render_mode();
		$html = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'You choose what happens', $html );
		$this->assertStringContainsString( '>After each URL change, you get a list of the old and new URLs, with a CSV download, to add in your redirect plugin.</p>', $html );
		$this->assertStringContainsString( '>Hierarchy Guard redirects old URLs to the new ones, so you don’t need a redirect plugin.</p>', $html );
	}

	public function test_with_the_trash_off_the_box_says_the_subpages_move_up(): void {
		$this->assertSame( 0, EMPTY_TRASH_DAYS, 'Precondition: this process runs with the Trash turned off.' );
		require_once ABSPATH . 'wp-admin/includes/template.php';
		$ids = $this->make_tree();
		$box = new Meta_Box( new Overview( new Providers(), new Change_Log() ) );

		foreach ( [ Settings::POLICY_KEEP, Settings::POLICY_TRASH_CHILDREN ] as $policy ) {
			update_option( Settings::OPTION, [ Settings::KEY_TRASH_POLICY => $policy ] );
			ob_start();
			$box->render( get_post( $ids['about'] ) );
			$html = (string) ob_get_clean();

			$this->assertStringContainsString( '<p class="description">Deleting this page permanently moves its 2 subpages under “Company”.</p>', $html, $policy );
		}
	}

	public function test_with_the_trash_off_the_preview_of_a_page_whose_parent_does_not_exist_works(): void {
		global $wpdb;
		$this->assertSame( 0, EMPTY_TRASH_DAYS, 'Precondition: this process runs with the Trash turned off.' );
		$this->set_permalink_structure( '/%postname%/' );
		$ids = $this->make_tree();
		$wpdb->update( $wpdb->posts, [ 'post_parent' => 999999 ], [ 'ID' => $ids['about'] ] );
		clean_post_cache( $ids['about'] );
		$request = new \WP_REST_Request( 'POST', '/kiln-hierarchy-guard/v1/trash-preview' );
		$request->set_body_params( [ 'ids' => [ $ids['about'] ] ] );

		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertNull( $response->get_data()['pages'][0]['to'], 'The subpages move to the top level.' );
		$this->assertSame( '/team/', $response->get_data()['pages'][0]['example']['to'] );
	}
}
