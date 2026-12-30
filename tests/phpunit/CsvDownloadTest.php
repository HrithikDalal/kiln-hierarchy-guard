<?php
/**
 * Tests for the CSV download.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Admin\Csv_Download;
use KilnHierarchyGuard\Admin\Settings_Page;
use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Plugin;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Redirects\Pairs;
use KilnHierarchyGuard\REST\Changes_Controller;
use KilnHierarchyGuard\Root_List;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Trash\Change_Log;
use PHPUnit\Framework\Error\Warning;
use WPDieException;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Admin\Csv_Download
 */
final class CsvDownloadTest extends WP_UnitTestCase {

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
		$GLOBALS['wp_settings_errors'] = [];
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
		foreach ( [ 'action', 'change', 'format', '_wpnonce' ] as $key ) {
			unset( $_GET[ $key ], $_REQUEST[ $key ] );
		}
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	/**
	 * Requests a download URL. Returns "sent" when the file is sent, or the error
	 * message.
	 *
	 * @param string              $url    Download URL.
	 * @param array<string,mixed> $with   Arguments to override, or null to remove one.
	 * @param string              $method Method that handles the URL.
	 * @return string
	 */
	private function follow( string $url, array $with = [], string $method = 'send' ): string {
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		foreach ( array_filter( array_merge( $query, $with ), static fn( $value ): bool => null !== $value ) as $key => $value ) {
			$_GET[ $key ]     = wp_slash( $value );
			$_REQUEST[ $key ] = wp_slash( $value );
		}
		try {
			Plugin::instance()->get( Csv_Download::class )->$method();
		} catch ( Warning $started ) {
			// PHPUnit has already printed output, so sending the headers fails.
			$this->assertStringContainsString( 'headers already sent', $started->getMessage() );
			return 'sent';
		} catch ( WPDieException $stopped ) {
			return $stopped->getMessage();
		}
		return '';
	}

	/**
	 * Returns the CSV file of the current user's latest change.
	 *
	 * @param string $layout Layout.
	 * @return string
	 */
	private function file( string $layout ): string {
		$changes = Plugin::instance()->get( Changes_Controller::class );
		$latest  = ( new Change_Log() )->latest( get_current_user_id() );
		return Harness::csv( $layout, ( new Pairs( new Ledger() ) )->all( $changes->collected( (string) $latest['id'] ) ) );
	}

	public function test_the_url_is_the_plugin_s_own_action_with_its_nonce(): void {
		$this->assertSame(
			admin_url( 'admin-post.php?action=kiln_hierarchy_guard_csv&change=' . $this->change_id . '&format=yoast&_wpnonce=' . wp_create_nonce( 'kiln_hierarchy_guard_csv' ) ),
			Csv_Download::url( $this->change_id, 'yoast' )
		);
		$this->assertNotFalse( has_action( 'admin_post_kiln_hierarchy_guard_csv', [ Plugin::instance()->get( Csv_Download::class ), 'send' ] ) );
		$this->assertFalse( has_action( 'admin_post_nopriv_kiln_hierarchy_guard_csv' ), 'Never for a visitor.' );
	}

	public function test_the_user_downloads_their_own_change(): void {
		$this->assertSame( 'sent', $this->follow( Csv_Download::url( $this->change_id, 'generic' ) ) );
	}

	public function test_without_its_nonce_nothing_is_sent(): void {
		foreach ( [ null, '', 'expired', wp_create_nonce( 'wp_rest' ) ] as $nonce ) {
			unset( $_GET['_wpnonce'], $_REQUEST['_wpnonce'] );
			$this->assertSame( 'The link you followed has expired.', $this->follow( Csv_Download::url( $this->change_id, 'generic' ), [ '_wpnonce' => $nonce ] ) );
		}
	}

	public function test_a_user_without_the_right_gets_nothing_with_a_nonce_of_their_own(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );

		$this->assertSame( 'These redirects are no longer available.', $this->follow( Csv_Download::url( $this->change_id, 'generic' ) ) );
	}

	public function test_another_user_s_change_is_gone(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$this->assertSame( 'These redirects are no longer available. Each change’s redirects are listed for 30 minutes.', $this->follow( Csv_Download::url( $this->change_id, 'generic' ) ) );
	}

	public function test_a_change_whose_page_was_deleted_for_good_is_gone(): void {
		Harness::new_request();
		wp_delete_post( $this->ids['about'], true );

		$this->assertSame( 'These redirects are no longer available. A page they belong to was permanently deleted.', $this->follow( Csv_Download::url( $this->change_id, 'generic' ) ) );
	}

	/**
	 * Invalid arguments, and whether a file is sent.
	 *
	 * @return array<string,array{0:array<string,mixed>,1:bool}>
	 */
	public static function crafted_downloads(): array {
		return [
			'no change'         => [ [ 'change' => null ], false ],
			'change an array'   => [ [ 'change' => [ 'x' ] ], false ],
			'change with quote' => [ [ 'change' => "x' OR 1=1" ], false ],
			'unknown layout'    => [ [ 'format' => 'excel' ], true ],
			'layout an array'   => [ [ 'format' => [ 'yoast' ] ], true ],
			'layout a path'     => [ [ 'format' => '../yoast' ], true ],
			'no layout'         => [ [ 'format' => null ], true ],
		];
	}

	/**
	 * @dataProvider crafted_downloads
	 *
	 * @param array<string,mixed> $with Arguments to override.
	 * @param bool                $sent Whether a file is sent.
	 */
	public function test_a_crafted_download_sends_the_user_s_own_change_or_nothing( array $with, bool $sent ): void {
		$ended = $this->follow( Csv_Download::url( $this->change_id, 'generic' ), $with );

		$this->assertSame( $sent, 'sent' === $ended );
		$this->assertSame( ! $sent, str_starts_with( $ended, 'These redirects are no longer available.' ) );
	}

	/**
	 * First two lines of each layout.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function layouts(): array {
		return [
			'Redirection'          => [ 'redirection', "source,target,regex,code\n/company/about/history/,/company/history/,0,302\n" ],
			'Yoast SEO Premium'    => [ 'yoast', "Origin,Target,Type,Format\n/company/about/history/,/company/history/,302,plain\n" ],
			'Rank Math'            => [ 'rank-math', "source,destination,type\n/company/about/history/,/company/history/,302\n" ],
			'Simple 301 Redirects' => [ 'simple-301', "request,destination\n/company/about/history/,/company/history/\n" ],
			'301 Redirects'        => [ 'eps-301', "302,company/about/history/,/company/history/\n302,company/about/team/,/company/team/\n" ],
		];
	}

	/**
	 * @dataProvider layouts
	 *
	 * @param string $layout Layout.
	 * @param string $start  First two lines of the file.
	 */
	public function test_each_layout_s_file_of_a_trash( string $layout, string $start ): void {
		$this->assertStringStartsWith( $start, $this->file( $layout ) );
	}

	public function test_the_file_of_a_trash_and_of_a_save(): void {
		$this->assertSame( "source,target,code\n/company/about/history/,/company/history/,302\n/company/about/team/,/company/team/,302\n/company/about/team/leadership/,/company/team/leadership/,302\n", $this->file( 'generic' ), 'Restoring about would move its subpages back, so the server answers 302.' );

		Harness::new_request();
		$this->assertSame( 200, $this->rest_save( $this->ids['company'], 'firm' ) );
		Harness::new_request();

		$this->assertSame(
			"source,target,regex,code\n/company/,/firm/,0,301\n",
			implode( "\n", array_slice( explode( "\n", $this->file( 'redirection' ) ), 0, 2 ) ) . "\n"
		);
	}

	/**
	 * Requests the download of all redirects, and returns "sent" or where it
	 * redirects to instead.
	 *
	 * @param array<string,mixed> $with Arguments to override, or null to remove one.
	 * @return string "sent", the error message, or a URL.
	 */
	private function follow_all( array $with = [] ): string {
		$stop = static function ( $location ): void {
			throw new WPDieException( (string) $location );
		};
		add_filter( 'wp_redirect', $stop );
		$ended = $this->follow( Csv_Download::all_url( 'generic' ), $with, 'send_all' );
		remove_filter( 'wp_redirect', $stop );
		return $ended;
	}

	/**
	 * Returns the CSV file of all redirects.
	 *
	 * @param string $layout Layout.
	 * @return string
	 */
	private function whole_file( string $layout ): string {
		return (string) stream_get_contents( Csv_Download::all( $layout ) );
	}

	public function test_the_url_of_all_redirects_is_an_action_of_its_own_with_its_nonce(): void {
		$this->assertSame(
			admin_url( 'admin-post.php?action=kiln_hierarchy_guard_csv_all&format=yoast&_wpnonce=' . wp_create_nonce( 'kiln_hierarchy_guard_csv_all' ) ),
			Csv_Download::all_url( 'yoast' )
		);
		$this->assertNotFalse( has_action( 'admin_post_kiln_hierarchy_guard_csv_all', [ Csv_Download::class, 'send_all' ] ) );
		$this->assertFalse( has_action( 'admin_post_nopriv_kiln_hierarchy_guard_csv_all' ), 'Never for a visitor.' );
	}

	public function test_all_redirects_are_sent_in_every_mode_and_in_the_requested_layout(): void {
		foreach ( Settings::MODES as $mode ) {
			update_option( Settings::OPTION, [ 'mode' => $mode ] );
			$this->assertSame( 'sent', $this->follow_all(), $mode );
		}
		foreach ( [ 'yoast', 'excel', [ 'yoast' ], '../yoast', null ] as $format ) {
			$this->assertSame( 'sent', $this->follow_all( [ 'format' => $format ] ) );
		}
	}

	public function test_all_redirects_need_their_own_nonce(): void {
		foreach ( [ null, '', 'expired', wp_create_nonce( 'wp_rest' ), wp_create_nonce( Csv_Download::ACTION ) ] as $nonce ) {
			unset( $_GET['_wpnonce'], $_REQUEST['_wpnonce'] );
			$this->assertSame( 'The link you followed has expired.', $this->follow_all( [ '_wpnonce' => $nonce ] ) );
		}
	}

	public function test_all_redirects_need_the_capability_of_the_settings(): void {
		foreach ( [ 'editor', 'subscriber' ] as $role ) {
			wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );
			$this->assertSame( 'Sorry, you are not allowed to download redirects.', $this->follow_all(), $role );
		}
	}

	/**
	 * Checks that the last request led to the Redirects tab with a notice.
	 *
	 * @param string $message Text of the notice.
	 * @param string $type    Type of the notice.
	 * @param string $ended   Result of follow_all().
	 */
	private function assert_left_with( string $message, string $type, string $ended ): void {
		$this->assertSame( add_query_arg( 'settings-updated', 'true', Settings_Page::url( Settings_Page::SLUG_REDIRECTS ) ), $ended );
		$notices = get_transient( 'settings_errors' );
		delete_transient( 'settings_errors' );
		$this->assertSame( [ [ $message, $type ] ], array_map( static fn( array $notice ): array => [ $notice['message'], $notice['type'] ], $notices ) );
	}

	public function test_without_a_redirect_there_is_a_notice_instead_of_an_empty_file(): void {
		$this->set_permalink_structure( '' );
		$this->assert_left_with( 'None of these redirects is needed or possible right now. There’s nothing to download.', 'info', $this->follow_all() );
	}

	public function test_a_failed_query_gives_a_notice_instead_of_a_shortened_file(): void {
		$ended = Harness::while_failing( static fn( string $query ): bool => str_contains( $query, 'post_parent IN' ), fn(): string => $this->follow_all() );
		$this->assert_left_with( 'The redirects couldn’t be loaded.', 'error', $ended );
	}

	public function test_the_file_of_all_redirects_has_one_header(): void {
		$ledger = new Ledger();
		for ( $i = 1; $i <= 300; $i++ ) {
			$ledger->record( $this->ids['leadership'], "former-{$i}" );
		}
		$lines = explode( "\n", rtrim( $this->whole_file( 'redirection' ) ) );

		$this->assertSame( 'source,target,regex,code', $lines[0] );
		$this->assertSame( '/former-300/,/company/team/leadership/,0,302', $lines[1] );
		$this->assertSame( '/former-1/,/company/team/leadership/,0,302', $lines[300] );
		$this->assertCount( 1, preg_grep( '/^source,/', $lines ) );
		$this->assertStringStartsWith( "Origin,Target,Type,Format\n/former-300/,", $this->whole_file( 'yoast' ) );

		$bare = explode( "\n", rtrim( $this->whole_file( 'eps-301' ) ) );
		$this->assertCount( count( $lines ) - 1, $bare, 'No header.' );
		$this->assertSame( '302,former-300/,/company/team/leadership/', $bare[0] );
		$this->assertCount( count( $bare ), preg_grep( '#^30[12],[^/]#', $bare ) );
	}
}
