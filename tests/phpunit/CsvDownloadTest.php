<?php
/**
 * The CSV download of a change's redirects.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Admin\Csv_Download;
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
		foreach ( [ 'action', 'change', 'format', '_wpnonce' ] as $key ) {
			unset( $_GET[ $key ], $_REQUEST[ $key ] );
		}
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	/**
	 * Follows a download URL, as a click on it would, and gives how it
	 * ended: 'sent' once every check passed and the file starts, or what the
	 * request died with.
	 *
	 * @param string              $url  Download URL.
	 * @param array<string,mixed> $with Arguments that differ from the URL's; null for one left out.
	 * @return string
	 */
	private function follow( string $url, array $with = [] ): string {
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		foreach ( array_filter( array_merge( $query, $with ), static fn( $value ): bool => null !== $value ) as $key => $value ) {
			$_GET[ $key ]     = wp_slash( $value );
			$_REQUEST[ $key ] = wp_slash( $value );
		}
		try {
			Plugin::instance()->get( Csv_Download::class )->send();
		} catch ( Warning $started ) {
			// The file starts with its headers, and PHPUnit has printed by now.
			$this->assertStringContainsString( 'headers already sent', $started->getMessage() );
			return 'sent';
		} catch ( WPDieException $stopped ) {
			return $stopped->getMessage();
		}
		return '';
	}

	/**
	 * The file of the current user's latest change, in a layout.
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

		$this->assertSame( 'These redirects are no longer available. A page they belong to was deleted for good.', $this->follow( Csv_Download::url( $this->change_id, 'generic' ) ) );
	}

	/**
	 * Changes and layouts the links never name, and how each ends.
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
	 * @param array<string,mixed> $with Arguments that differ from the link's.
	 * @param bool                $sent Whether a file is sent: the generic one for a layout it doesn't know.
	 */
	public function test_a_crafted_download_sends_the_user_s_own_change_or_nothing( array $with, bool $sent ): void {
		$ended = $this->follow( Csv_Download::url( $this->change_id, 'generic' ), $with );

		$this->assertSame( $sent, 'sent' === $ended );
		$this->assertSame( ! $sent, str_starts_with( $ended, 'These redirects are no longer available.' ) );
	}

	/**
	 * Each layout's first two lines.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function layouts(): array {
		return [
			'Redirection'          => [ 'redirection', "source,target,regex,code\n/company/about/history/,/company/history/,0,302\n" ],
			'Yoast SEO Premium'    => [ 'yoast', "Origin,Target,Type,Format\n/company/about/history/,/company/history/,302,plain\n" ],
			'Rank Math'            => [ 'rank-math', "source,destination,type\n/company/about/history/,/company/history/,302\n" ],
			'Simple 301 Redirects' => [ 'simple-301', "request,destination\n/company/about/history/,/company/history/\n" ],
		];
	}

	/**
	 * @dataProvider layouts
	 *
	 * @param string $layout Layout.
	 * @param string $start  The file's first two lines.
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
}
