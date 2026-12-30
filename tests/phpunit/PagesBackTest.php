<?php
/**
 * Tests for the text about pages that are back at an earlier URL.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Admin\Notices;
use KilnHierarchyGuard\Batch\Processor;
use KilnHierarchyGuard\Batch\Queue;
use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Redirects\Pairs;
use KilnHierarchyGuard\Redirects\Providers;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Trash\Change_Log;
use KilnHierarchyGuard\Trash\Mover;
use KilnHierarchyGuard\Trash\Operations;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Changes pages, undoes the change and reads the notices.
 *
 * @covers \KilnHierarchyGuard\Admin\Notices
 * @covers \KilnHierarchyGuard\Change_Listener
 * @covers \KilnHierarchyGuard\Trash\Operations
 * @covers \KilnHierarchyGuard\Trash\Trash_Handler
 */
final class PagesBackTest extends WP_UnitTestCase {

	use Trash_Fixtures;

	private const TEXT = 'Some pages are back at an earlier URL. If you added redirects from those URLs, delete them, or the pages won’t open.';

	private const TEXT_WITH_PLUGIN = 'Some pages are back at an earlier URL. If you added redirects from those URLs, delete them in Redirection, or the pages won’t open.';

	/**
	 * Page IDs, keyed by slug.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	private Change_Log $log;

	private Notices $notices;

	public function set_up(): void {
		parent::set_up();
		$this->use_mode( Settings::MODE_HANDLE );
		Post_Types::reset();
		Harness::new_request();
		$this->set_permalink_structure( '/%postname%/' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
		$this->log          = new Change_Log();
		$this->notices      = new Notices( $this->log, new Queue(), new Pairs(), new Providers() );
		$this->ids          = $this->make_tree();
		$GLOBALS['typenow'] = 'page';
	}

	public function tear_down(): void {
		unset( $GLOBALS['typenow'], $GLOBALS['post'] );
		$_GET = [];
		$this->set_permalink_structure( '' );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Selects a mode and what happens to the subpages of a trashed page.
	 *
	 * @param string $mode   One of the Settings::MODE_ constants.
	 * @param string $policy One of the Settings::POLICY_ constants.
	 */
	private function use_mode( string $mode, string $policy = Settings::POLICY_REPARENT ): void {
		update_option(
			Settings::OPTION,
			[
				Settings::KEY_MODE         => $mode,
				Settings::KEY_TRASH_POLICY => $policy,
			]
		);
	}

	/**
	 * Adds an active redirect plugin.
	 *
	 * @param string $name Name of the plugin.
	 */
	private function with_provider( string $name ): void {
		add_filter(
			'kiln_hierarchy_guard_redirect_providers',
			static fn(): array => [
				'redirection' => [
					'name'   => $name,
					'active' => true,
					'url'    => admin_url( 'tools.php?page=redirection.php' ),
					'csv'    => 'redirection',
				],
			]
		);
	}

	/**
	 * Renames a page in a request of its own.
	 *
	 * @param string $page Key in $ids.
	 * @param string $slug New slug.
	 */
	private function rename( string $page, string $slug ): void {
		Harness::new_request();
		wp_update_post(
			[
				'ID'        => $this->ids[ $page ],
				'post_name' => $slug,
			]
		);
	}

	/**
	 * Returns the notice of the user's latest change.
	 *
	 * @return array<string,string>|null
	 */
	private function notice(): ?array {
		return $this->notices->change_notice( $this->log->latest( get_current_user_id() ) );
	}

	/**
	 * Returns the notices that a screen prints in the next request.
	 *
	 * @param string $screen  Screen ID.
	 * @param int    $post_id ID of the post on the edit screen, or 0.
	 * @return string HTML.
	 */
	private function rendered( string $screen = 'edit-page', int $post_id = 0 ): string {
		Harness::new_request();
		set_current_screen( $screen );
		if ( $post_id > 0 ) {
			get_current_screen()->is_block_editor( false );
			$GLOBALS['post'] = get_post( $post_id );
		}
		ob_start();
		$this->notices->render();
		return (string) ob_get_clean();
	}

	/**
	 * Restores a page as core's Undo link does, and returns the notices of the Pages
	 * list.
	 *
	 * @param string $page Key in $ids.
	 * @return string HTML.
	 */
	private function undone( string $page ): string {
		Harness::new_request();
		wp_untrash_post( $this->ids[ $page ] );
		$change = (string) ( $this->log->latest( get_current_user_id() )['id'] ?? '' );
		Harness::new_request();
		$_GET = [
			Notices::ARG_CHANGE => $change,
			Notices::ARG_DRAFTS => '0',
			Notices::ARG_NONCE  => wp_create_nonce( Notices::ARG_CHANGE . '_' . $change . '_0' ),
		];
		$this->notices->append( [ 'post' => [ 'untrashed' => '%s post restored from the Trash.' ] ], [ 'untrashed' => 1 ] );
		return $this->rendered();
	}

	public function test_a_rename_that_is_undone_says_that_pages_are_back(): void {
		$this->rename( 'about', 'about-us' );
		$this->assertArrayNotHasKey( 'back', $this->notice(), 'A first rename.' );

		$this->rename( 'about', 'about' );

		$this->assertSame( '4 old URLs may now show “Page not found”. ' . self::TEXT, $this->notice()['sentence'] );
		$this->assertSame( self::TEXT, $this->notice()['back'], 'For the redirects window.' );
		$this->assertSame( 'View redirects (4)', $this->notice()['view'] );
	}

	public function test_the_redirect_plugin_is_named(): void {
		$this->with_provider( 'Redirection' );
		$this->rename( 'about', 'about-us' );
		$this->rename( 'about', 'about' );

		$this->assertSame( '4 URLs changed. Add their redirects in Redirection. ' . self::TEXT_WITH_PLUGIN, $this->notice()['sentence'] );
	}

	public function test_a_redirect_plugin_without_a_name_is_not_named(): void {
		$this->with_provider( '' );
		$this->rename( 'about', 'about-us' );
		$this->rename( 'about', 'about' );

		$this->assertSame( self::TEXT, $this->notice()['back'] );
	}

	public function test_a_second_rename_to_a_new_url_does_not_say_it(): void {
		$this->rename( 'about', 'about-us' );
		$this->rename( 'about', 'who-we-are' );

		$this->assertArrayNotHasKey( 'back', $this->notice() );
	}

	public function test_only_the_mode_that_lists_the_redirects_says_it(): void {
		$this->use_mode( Settings::MODE_REDIRECT );
		$this->rename( 'about', 'about-us' );
		$this->rename( 'about', 'about' );
		$this->assertSame( '4 old URLs now redirect to their new pages.', $this->notice()['sentence'] );
		$this->assertArrayNotHasKey( 'back', $this->notice() );

		$this->use_mode( Settings::MODE_WARN );
		$this->rename( 'about', 'about-us' );
		$this->rename( 'about', 'about' );
		$this->assertStringNotContainsString( 'back at an earlier URL', $this->rendered() );
	}

	public function test_plain_permalinks_never_say_it(): void {
		$this->rename( 'about', 'about-us' );
		$this->rename( 'about', 'about' );
		$this->set_permalink_structure( '' );
		$this->assertStringNotContainsString( 'back at an earlier URL', $this->rendered(), 'A change from before.' );

		wp_trash_post( $this->ids['about'] );
		$this->assertStringNotContainsString( 'back at an earlier URL', $this->undone( 'about' ) );
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public static function places(): array {
		return [
			'the classic editor'                => [ 'classic' ],
			'a Bulk Edit'                       => [ 'bulk' ],
			'a change by another plugin'        => [ 'other' ],
			'Quick Edit, from the server'       => [ 'quick' ],
			'the block editor, from the server' => [ 'blocks' ],
		];
	}

	/**
	 * @dataProvider places
	 *
	 * @param string $place Where the page is moved back.
	 */
	public function test_every_notice_of_a_save_says_it( string $place ): void {
		$id   = $this->ids['team'];
		$back = fn() => wp_update_post(
			[
				'ID'          => $id,
				'post_parent' => $this->ids['about'],
			]
		);
		wp_update_post(
			[
				'ID'          => $id,
				'post_parent' => $this->ids['company'],
			]
		);
		Harness::new_request();

		$html = match ( $place ) {
			'classic' => $this->after( fn() => $this->as_classic_save( $back ), fn(): string => $this->rendered( 'page', $id ) ),
			'bulk'    => $this->after( fn() => $this->bulk_edit( [ $id ], $this->ids['about'] ), fn(): string => $this->rendered() ),
			'other'   => $this->after( $back, fn(): string => $this->rendered() ),
			'quick'   => $this->after( fn() => $this->as_quick_edit( $back ), fn(): string => $this->from_the_server() ),
			'blocks'  => $this->after( fn() => $this->rest_move( $id, $this->ids['about'] ), fn(): string => $this->from_the_server() ),
		};

		$this->assertStringContainsString( self::TEXT, $html );
	}

	/**
	 * Runs a save and then reads its notice.
	 *
	 * @param callable $save Saves the page.
	 * @param callable $read Returns the notice.
	 * @return string
	 */
	private function after( callable $save, callable $read ): string {
		$save();
		return $read();
	}

	/**
	 * Moves a page through the REST route of the block editor.
	 *
	 * @param int $id Post ID.
	 * @param int $to ID of the new parent.
	 */
	private function rest_move( int $id, int $to ): void {
		$request = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $id );
		$request->set_body_params( [ 'parent' => $to ] );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
	}

	/**
	 * Returns the sentence that the scripts load for the latest change.
	 *
	 * @return string
	 */
	private function from_the_server(): string {
		$id   = $this->log->latest( get_current_user_id() )['id'];
		$data = rest_do_request( new WP_REST_Request( 'GET', "/kiln-hierarchy-guard/v1/changes/{$id}/pairs" ) )->get_data();
		return $data['notice']['sentence'];
	}

	public function test_a_private_page_says_it_for_the_published_subpages_below_it(): void {
		wp_update_post(
			[
				'ID'          => $this->ids['about'],
				'post_status' => 'private',
			]
		);
		$this->rename( 'about', 'about-us' );
		$this->assertArrayNotHasKey( 'back', $this->notice() );

		$this->rename( 'about', 'about' );

		$this->assertSame( self::TEXT, $this->notice()['back'] );
	}

	public function test_it_is_said_without_a_redirect_to_list(): void {
		$this->rename( 'about', 'about-us' );
		add_filter( 'kiln_hierarchy_guard_should_record', '__return_false' );
		$this->rename( 'about', 'about' );

		$this->assertSame(
			[
				'status'   => 'warning',
				'sentence' => self::TEXT,
				'view'     => '',
				'setup'    => '',
				'back'     => self::TEXT,
			],
			$this->notice()
		);
		$this->assertStringContainsString( self::TEXT, $this->rendered() );
	}

	public function test_a_front_page_without_subpages_does_not_say_it(): void {
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->ids['history'] );
		$this->rename( 'history', 'our-history' );
		$this->rename( 'history', 'history' );
		$this->assertArrayNotHasKey( 'back', $this->notice(), 'Its URL never changed.' );

		$this->page( 'timeline', $this->ids['history'] );
		$this->rename( 'history', 'our-history' );
		$this->rename( 'history', 'history' );
		$this->assertSame( self::TEXT, $this->notice()['back'], 'The URL of its subpage did.' );
	}

	public function test_a_restore_says_it_once(): void {
		wp_trash_post( $this->ids['about'] );
		$this->assertArrayNotHasKey( 'back', $this->notice(), 'The trash.' );

		$html = $this->undone( 'about' );

		$this->assertStringContainsString( 'kiln-hierarchy-guard-urls', $html );
		$this->assertStringContainsString( self::TEXT, $html );
		$_GET          = [];
		$this->notices = new Notices( $this->log, new Queue(), new Pairs(), new Providers() );
		$this->assertStringNotContainsString( self::TEXT, $this->rendered() );
	}

	public function test_a_restore_that_goes_on_in_the_background_says_it_at_once(): void {
		wp_trash_post( $this->ids['about'] );
		add_filter( 'kiln_hierarchy_guard_batch_threshold', static fn(): int => 1 );

		$html = $this->undone( 'about' );

		$this->assertTrue( $this->log->latest( get_current_user_id() )['roots'][ $this->ids['about'] ]['job'], 'Precondition: a job is left.' );
		$this->assertStringContainsString( self::TEXT, $html );
	}

	public function test_a_restore_without_subpages_to_move_back_says_it(): void {
		wp_trash_post( $this->ids['about'] );
		wp_delete_post( $this->ids['team'], true );
		wp_delete_post( $this->ids['history'], true );

		$this->assertStringContainsString( self::TEXT, $this->undone( 'about' ) );
	}

	public function test_a_restore_of_a_page_without_a_recorded_url_does_not_say_it(): void {
		wp_trash_post( $this->ids['leadership'] );

		$this->assertStringNotContainsString( self::TEXT, $this->undone( 'leadership' ) );
	}

	/**
	 * Moves a page that was next to a page below it, in a request of its own.
	 *
	 * @param string $slug  Slug of the page to create.
	 * @param string $under Key in $ids.
	 * @return int ID of the moved page.
	 */
	private function moved_below( string $slug, string $under ): int {
		$id = $this->page( $slug, (int) wp_get_post_parent_id( $this->ids[ $under ] ) );
		Harness::new_request();
		wp_update_post(
			[
				'ID'          => $id,
				'post_parent' => $this->ids[ $under ],
			]
		);
		Harness::new_request();
		return $id;
	}

	/**
	 * Trashes pages with the bulk action of the Pages list.
	 *
	 * @param string ...$pages Keys in $ids, in the order of the list.
	 */
	private function bulk_trash( string ...$pages ): void {
		$ids = array_map( fn( string $page ): int => $this->ids[ $page ], $pages );
		$this->start_core_bulk( 'trash', $ids );
		array_map( 'wp_trash_post', $ids );
		$this->end_core_bulk();
	}

	public function test_a_trash_that_moves_a_subpage_back_says_it(): void {
		$sub = $this->moved_below( 'sub', 'about' );

		wp_trash_post( $this->ids['about'] );

		$this->assertSame( 'company/sub', get_page_uri( $sub ), 'Precondition.' );
		$this->assertSame( self::TEXT, $this->notice()['back'], 'For the redirects window.' );
		$this->assertStringEndsWith( ' ' . self::TEXT, $this->notice()['sentence'] );
		$this->assertStringEndsWith( ' ' . self::TEXT, $this->from_the_server() );
	}

	public function test_a_trash_to_the_top_level_says_it(): void {
		$sub = $this->moved_below( 'sub', 'company' );

		wp_trash_post( $this->ids['company'] );

		$this->assertSame( 'sub', get_page_uri( $sub ), 'Precondition.' );
		$this->assertSame( self::TEXT, $this->notice()['back'] );
	}

	public function test_a_trash_that_moves_a_subpage_to_another_slug_does_not_say_it(): void {
		$sub = $this->moved_below( 'sub', 'about' );
		$this->page( 'sub', $this->ids['company'] );

		wp_trash_post( $this->ids['about'] );

		$this->assertSame( 'company/sub-2', get_page_uri( $sub ), 'Precondition.' );
		$this->assertArrayNotHasKey( 'back', $this->notice() );
	}

	public function test_a_trash_says_it_when_the_subpage_is_moved_in_the_background(): void {
		$this->moved_below( 'sub', 'about' );
		add_filter( 'kiln_hierarchy_guard_batch_threshold', static fn(): int => 1 );
		wp_trash_post( $this->ids['about'] );
		$this->assertArrayNotHasKey( 'back', $this->notice(), 'The subpage is not back yet.' );

		Harness::new_request();
		( new Processor( new Queue(), new Operations( new Ledger(), new Mover() ), new Change_Log() ) )->run( $this->ids['about'] );

		$this->assertFalse( $this->log->latest( get_current_user_id() )['roots'][ $this->ids['about'] ]['job'], 'Precondition: the job is finished.' );
		$this->assertSame( self::TEXT, $this->notice()['back'] );
	}

	public function test_a_background_trash_that_goes_on_keeps_saying_it(): void {
		$this->moved_below( 'sub', 'about' );
		$this->page( 'later', $this->ids['about'] );
		add_filter( 'kiln_hierarchy_guard_batch_threshold', static fn(): int => 3 );
		wp_trash_post( $this->ids['about'] );
		$this->assertTrue( $this->log->latest( get_current_user_id() )['roots'][ $this->ids['about'] ]['job'], 'Precondition: a job is left.' );
		$this->assertSame( self::TEXT, $this->notice()['back'], 'At once.' );

		Harness::new_request();
		( new Processor( new Queue(), new Operations( new Ledger(), new Mover() ), new Change_Log() ) )->run( $this->ids['about'] );

		$this->assertSame( self::TEXT, $this->notice()['back'], 'After the last step.' );
	}

	public function test_a_bulk_trash_says_it(): void {
		$this->moved_below( 'sub', 'about' );
		$this->ids['other'] = $this->page( 'other' );
		$this->page( 'below', $this->ids['other'] );

		$this->bulk_trash( 'about', 'other' );

		$this->assertCount( 2, $this->log->latest( get_current_user_id() )['roots'], 'Precondition.' );
		$this->assertSame( self::TEXT, $this->notice()['back'] );
	}

	public function test_a_bulk_trash_does_not_say_it_for_a_url_on_the_way(): void {
		$sub = $this->moved_below( 'sub', 'team' );

		$this->bulk_trash( 'team', 'about' );

		$this->assertSame( 'company/sub', get_page_uri( $sub ), 'Precondition.' );
		$this->assertArrayNotHasKey( 'back', $this->notice() );
	}

	public function test_a_normal_trash_does_not_say_it(): void {
		$this->rename( 'team', 'crew' );

		wp_trash_post( $this->ids['about'] );

		$this->assertStringContainsString( 'old URLs may now show', $this->notice()['sentence'] );
		$this->assertArrayNotHasKey( 'back', $this->notice() );
	}

	/**
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function other_settings(): array {
		return [
			'only warn'                => [ Settings::MODE_WARN, Settings::POLICY_REPARENT ],
			'redirect'                 => [ Settings::MODE_REDIRECT, Settings::POLICY_REPARENT ],
			'subpages are trashed too' => [ Settings::MODE_HANDLE, Settings::POLICY_TRASH_CHILDREN ],
			'subpages stay'            => [ Settings::MODE_HANDLE, Settings::POLICY_KEEP ],
		];
	}

	/**
	 * @dataProvider other_settings
	 *
	 * @param string $mode   One of the Settings::MODE_ constants.
	 * @param string $policy One of the Settings::POLICY_ constants.
	 */
	public function test_a_trash_with_other_settings_does_not_say_it( string $mode, string $policy ): void {
		$this->moved_below( 'sub', 'about' );
		$this->use_mode( $mode, $policy );

		wp_trash_post( $this->ids['about'] );

		$this->assertStringNotContainsString( 'back at an earlier URL', (string) wp_json_encode( $this->notice() ) );
	}

	public function test_a_trash_that_moves_the_front_page_does_not_say_it(): void {
		$sub = $this->moved_below( 'sub', 'about' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $sub );

		wp_trash_post( $this->ids['about'] );

		$this->assertSame( 'company/sub', get_page_uri( $sub ), 'Precondition.' );
		$this->assertArrayNotHasKey( 'back', $this->notice(), 'Its URL never changed.' );
	}

	public function test_a_change_stored_without_the_field_is_read(): void {
		$this->rename( 'about', 'about-us' );
		$this->rename( 'about', 'about' );
		$change = $this->log->latest( get_current_user_id() );
		foreach ( array_keys( $change['roots'] ) as $id ) {
			unset( $change['roots'][ $id ]['back'] );
		}

		$this->assertSame( '4 old URLs may now show “Page not found”.', $this->notices->change_notice( $change )['sentence'] );
	}
}
