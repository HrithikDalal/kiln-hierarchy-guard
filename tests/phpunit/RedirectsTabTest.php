<?php
/**
 * Tests for the Redirects tab of the settings page.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Admin\Csv_Download;
use KilnHierarchyGuard\Admin\Redirect_Edit;
use KilnHierarchyGuard\Admin\Redirects_Table;
use KilnHierarchyGuard\Admin\Settings_Page;
use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Recent_Records;
use KilnHierarchyGuard\Redirects\All_Pairs;
use KilnHierarchyGuard\Redirects\Providers;
use KilnHierarchyGuard\Redirects\Records;
use KilnHierarchyGuard\Root_List;
use KilnHierarchyGuard\Settings;
use WPDieException;
use WP_HTML_Decoder;
use WP_HTML_Tag_Processor;
use WP_List_Table;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Admin\Redirects_Table
 * @covers \KilnHierarchyGuard\Admin\Redirect_Edit
 * @covers \KilnHierarchyGuard\Admin\Settings_Page
 */
final class RedirectsTabTest extends WP_UnitTestCase {

	use Trash_Fixtures;

	private Ledger $ledger;

	private Records $records;

	private Settings_Page $page;

	/**
	 * Page IDs, keyed by slug.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/template.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		delete_option( Settings::OPTION );
		delete_option( Root_List::OPTION );
		delete_option( Root_List::TARGETS );
		delete_option( Recent_Records::OPTION );
		delete_option( Recent_Records::STATE );
		delete_transient( 'settings_errors' );
		Post_Types::reset();
		$this->set_permalink_structure( '/%postname%/' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->ledger  = new Ledger();
		$this->records = new Records( $this->ledger );
		$this->page    = new Settings_Page( new Providers(), $this->records );
		$this->ids     = $this->make_tree();
		// Set the name of the Settings menu, which core uses for the screen ID.
		$GLOBALS['admin_page_hooks']['options-general.php'] = 'settings';
		$this->page->add_pages();
		set_current_screen( 'settings_page_kiln-hierarchy-guard-redirects' );
	}

	public function tear_down(): void {
		foreach ( [ 'action', 'action2', 'redirect', '_wpnonce', '_wp_http_referer', 's', 'kiln_hierarchy_guard_type', 'paged', 'filter_action', 'kiln_hierarchy_guard_list_nonce' ] as $key ) {
			unset( $_GET[ $key ], $_REQUEST[ $key ], $_POST[ $key ] );
		}
		$GLOBALS['wp_settings_errors'] = [];
		unregister_post_type( 'hg_docs' );
		unset( $GLOBALS['submenu']['options-general.php'], $GLOBALS['admin_page_hooks']['options-general.php'] );
		// Reset the screen that add_pages() stores.
		$screen = new \ReflectionProperty( Settings_Page::class, 'redirects_screen' );
		Harness::open( $screen );
		$screen->setValue( null, '' );
		set_current_screen( 'front' );
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	/**
	 * Returns the HTML of the tab.
	 *
	 * @return string
	 */
	private function rendered(): string {
		ob_start();
		$this->page->render_redirects();
		return (string) ob_get_clean();
	}

	/**
	 * Adds the query arguments of a link to the request.
	 *
	 * @param string $url URL of the link.
	 */
	private function follow( string $url ): void {
		wp_parse_str( (string) wp_parse_url( html_entity_decode( $url ), PHP_URL_QUERY ), $query );
		$this->ask( $query );
	}

	/**
	 * Adds arguments to the request.
	 *
	 * @param array<string,mixed> $args Unslashed arguments.
	 */
	private function ask( array $args ): void {
		foreach ( $args as $key => $value ) {
			$_GET[ $key ]     = wp_slash( $value );
			$_REQUEST[ $key ] = wp_slash( $value );
		}
	}

	/**
	 * Adds list arguments to the request, with the nonce of the list form.
	 *
	 * @param array<string,mixed> $args Unslashed arguments.
	 */
	private function ask_list( array $args ): void {
		$this->ask( $args + [ Redirects_Table::NONCE_ARG => wp_create_nonce( Redirects_Table::NONCE ) ] );
	}

	/**
	 * Submits the bulk Delete action.
	 *
	 * @param array<mixed> $ids   IDs of the selected records.
	 * @param string       $nonce Nonce, or an empty string for a valid one.
	 */
	private function apply_delete( array $ids, string $nonce = '' ): void {
		$this->ask(
			[
				'action'   => 'bulk_delete',
				'redirect' => $ids,
				'_wpnonce' => '' !== $nonce ? $nonce : wp_create_nonce( Redirect_Edit::NONCE_BULK ),
			]
		);
	}

	/**
	 * Returns the notice stored for the next page load.
	 *
	 * @return array{message:string,type:string}
	 */
	private function kept_notice(): array {
		$kept = get_transient( 'settings_errors' );
		$this->assertIsArray( $kept );
		$last = end( $kept );
		return [
			'message' => (string) $last['message'],
			'type'    => (string) $last['type'],
		];
	}

	/**
	 * Records an old path and returns the record ID.
	 *
	 * @param int    $holder Page ID.
	 * @param string $path   Old path.
	 * @return string
	 */
	private function recorded( int $holder, string $path ): string {
		$this->ledger->record( $holder, $path );
		return Records::id( $holder, 'page', $path );
	}

	public function test_the_tab_is_core_s_list_table_with_four_columns_and_nothing_to_add(): void {
		$this->recorded( $this->ids['about'], 'old-about' );

		$html = $this->rendered();

		$this->assertSame( 1, preg_match( '#<a href="([^"]*)" class="nav-tab nav-tab-active" aria-current="page">Redirects</a>#', $html, $tab ) );
		$this->assertSame( admin_url( 'options-general.php?page=kiln-hierarchy-guard-redirects' ), WP_HTML_Decoder::decode_attribute( $tab[1] ), 'As a browser reads the link, however core escapes it.' );
		$this->assertStringContainsString( 'class="wp-list-table widefat fixed striped table-view-list kiln_hierarchy_guard_redirects"', $html );
		foreach ( [ 'Old URL', 'Redirects to', 'Code', 'Status' ] as $column ) {
			$this->assertMatchesRegularExpression( '#<th scope="col" id=\'[a-z_]+\' class=\'manage-column column-[a-z_]+[^\']*\'\s*>' . $column . '</th>#', $html, $column );
		}
		$this->assertStringContainsString( '<td class=\'http_code column-http_code\'', $html, 'Not a cell of class "code": core’s CSS sets that in a monospace font.' );
		$this->assertStringContainsString( '<option value="bulk_delete">Delete</option>', $html );
		$this->assertMatchesRegularExpression( '#id="search-submit" class="button[^"]*" value="Search Redirects"#', $html );
		$this->assertStringContainsString( '<input type="hidden" name="page" value="kiln-hierarchy-guard-redirects"><input type="hidden" id="kiln_hierarchy_guard_list_nonce" name="kiln_hierarchy_guard_list_nonce" value="' . wp_create_nonce( Redirects_Table::NONCE ) . '" />', $html );
		$this->assertStringContainsString( 'name="_wpnonce" value="' . wp_create_nonce( Redirect_Edit::NONCE_BULK ) . '"', $html );
		$this->assertStringNotContainsString( 'page-title-action', $html, 'There is no Add button.' );
		$this->assertStringNotContainsString( 'options.php', $html, 'The Settings tab’s form is not on this tab.' );
	}

	public function test_a_redirect_s_page_titled_0_is_named_as_core_s_list_names_it(): void {
		global $wpdb;
		$wpdb->update( $wpdb->posts, [ 'post_title' => '0' ], [ 'ID' => $this->ids['about'] ] );
		clean_post_cache( $this->ids['about'] );
		$this->recorded( $this->ids['about'], 'old-about' );

		$this->assertStringContainsString( '">(no title)</a>', $this->rendered() );
	}

	public function test_each_column_reads_as_the_spec_has_it(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$draft = $this->page( 'whats-on', 0, 'draft' );
		$this->recorded( $this->ids['about'], 'old-about' );
		$this->recorded( $draft, 'events' );
		$this->recorded( $this->ids['team'], 'careers' );
		$this->ledger->set_target( 'page', 'careers', $this->ids['team'], 'https://jobs.example.org/', 302 );
		$this->ledger->record_root( 'page', 'archive' );

		$html = $this->rendered();

		$this->assertStringContainsString( '<span class="code">/old-about/</span></a> and the URLs under it', $html, 'Core’s monospace, left to right in a right-to-left language too, without code’s grey fill behind the link.' );
		$this->assertStringNotContainsString( '<code>/old-about/</code></a>', $html );
		$this->assertStringContainsString( '<span class="code">/careers/</span><', $html, 'A URL target covers its exact old URL only.' );
		$this->assertStringContainsString( '>The URLs under <a class="row-title"', $html, 'A top-level entry never redirects its old URL itself.' );
		$this->assertStringContainsString( '<span class="code">/archive/</span></a>', $html );
		$this->assertStringNotContainsString( '<span class="code">/archive/</span></a> and the URLs under it', $html );
		$this->assertStringContainsString( '<span class="code">/archive/</span></a><p class="description">This redirect stays even after the pages under it are gone, so delete it once you no longer need it.</p>', $html );
		$this->assertSame( 1, substr_count( $html, 'This redirect stays even after the pages under it are gone' ), 'Only the root-list record says so: the others go when their page does.' );
		$this->assertStringContainsString( '<a href="' . esc_url( get_edit_post_link( $this->ids['about'] ) ) . '">About</a><br><span dir="ltr">/company/about/</span>', $html );
		$this->assertStringContainsString( '">Whats-on</a> &mdash; <span class=\'post-state\'>Draft</span><br><span dir="ltr">/?page_id=' . $draft . '</span>', $html );
		$this->assertStringContainsString( '<span dir="ltr">https://jobs.example.org/</span>', $html );
		$this->assertStringContainsString( '>Top level<', $html );
		$this->assertSame( 3, substr_count( $html, '>Automatic<' ) );
		$this->assertStringContainsString( '>302<', $html );
		$this->assertSame( 3, substr_count( $html, '>Active<' ) );
		$this->assertStringContainsString( '>Not active: the page it points to isn’t published<', $html );
		$this->assertStringContainsString( '<input id="cb-select-' . Records::id( $this->ids['about'], 'page', 'old-about' ) . '" type="checkbox" name="redirect[]" value="' . Records::id( $this->ids['about'], 'page', 'old-about' ) . '" data-kiln-hierarchy-guard-confirm-one="Delete the redirect from /old-about/? This can’t be undone." /><label for="cb-select-' . Records::id( $this->ids['about'], 'page', 'old-about' ) . '"><span class="screen-reader-text">Select the redirect from /old-about/</span></label>', $html, 'Core’s markup: the label after the box fills the cell, so the whole cell ticks it.' );
		$this->assertStringContainsString( 'aria-label="Delete the redirect from /old-about/" data-kiln-hierarchy-guard-confirm="Delete the redirect from /old-about/? This can’t be undone."', $html );
		$this->assertStringContainsString( 'data-kiln-hierarchy-guard-confirm-one="Delete the redirect from /old-about/? This can’t be undone."', $html, 'A bulk Delete of one row asks about that row.' );
		$this->assertStringContainsString( '<form method="get" id="kiln-hierarchy-guard-redirects-list" data-kiln-hierarchy-guard-confirm="Delete the selected redirects? This can’t be undone.">', $html );
	}

	public function test_the_table_is_on_the_screen_core_gave_the_page(): void {
		// Core uses the name of the parent menu for the screen ID.
		$GLOBALS['admin_page_hooks']['options-general.php'] = 'tools';
		$this->page->add_pages();

		$this->assertSame( 'tools_page_kiln-hierarchy-guard-redirects', ( new Redirects_Table( $this->records ) )->screen->id );
	}

	public function test_a_row_with_no_status_computed_never_reads_active(): void {
		$this->recorded( $this->ids['about'], 'old-about' );
		$table  = new Redirects_Table( $this->records );
		$column = new \ReflectionMethod( $table, 'column_status' );
		Harness::open( $column );
		$record = $this->records->find( Records::id( $this->ids['about'], 'page', 'old-about' ) );

		$this->assertSame( '', $column->invoke( $table, $record ), 'Statuses were never read for this row: the cell stays empty.' );
		$this->assertSame( 'Active', Redirects_Table::status_label( Records::STATUS_ACTIVE ) );
	}

	public function test_the_post_type_filter_appears_only_when_two_types_are_supported(): void {
		$this->recorded( $this->ids['about'], 'old-about' );
		$this->assertStringNotContainsString( 'name="kiln_hierarchy_guard_type"', $this->rendered() );

		register_post_type(
			'hg_docs',
			[
				'public'       => true,
				'hierarchical' => true,
				'label'        => 'Docs',
			]
		);
		Post_Types::reset();
		$html = $this->rendered();
		$this->assertStringContainsString( '<select name="kiln_hierarchy_guard_type" id="kiln-hierarchy-guard-post-type">', $html );
		$this->assertStringContainsString( '<option value="">All post types</option>', $html );
		$this->assertStringContainsString( '<option value="hg_docs">Docs</option>', $html );

		$this->ask_list( [ 'kiln_hierarchy_guard_type' => 'hg_docs' ] );
		$html = $this->rendered();
		$this->assertStringContainsString( '<option value="hg_docs" selected=\'selected\'>Docs</option>', $html );
		$this->assertStringContainsString( 'No redirects found.', $html, 'Under a filter, not “No redirects have been recorded yet.”' );
	}

	public function test_no_argument_of_the_tab_is_one_wp_admin_reads_before_the_page_loads(): void {
		register_post_type(
			'hg_docs',
			[
				'public'       => true,
				'hierarchical' => true,
			]
		);
		Post_Types::reset();
		$id = $this->recorded( $this->ids['about'], 'old-about' );
		$this->ask_list( [ 'kiln_hierarchy_guard_type' => 'page' ] );
		$html = $this->rendered();
		$this->follow( Redirect_Edit::delete_url( $id ) );
		$after = ( new Redirect_Edit( $this->records ) )->handle();

		// wp-admin/admin.php reads post_type and taxonomy before it loads the page.
		preg_match_all( '#name="([^"]+)"#', $html, $names );
		$this->assertEmpty( array_intersect( [ 'post_type', 'taxonomy' ], $names[1] ) );
		$this->assertStringNotContainsString( 'post_type=', $html );
		$this->assertStringContainsString( 'kiln_hierarchy_guard_type=page', $after );
		$this->assertStringNotContainsString( 'post_type=', $after );
	}

	public function test_rows_come_twenty_a_page(): void {
		for ( $i = 1; $i <= 21; $i++ ) {
			$this->recorded( $this->ids['about'], sprintf( 'old-%02d', $i ) );
		}

		$html = $this->rendered();
		$this->assertStringContainsString( '21 items', $html );
		$this->assertSame( 20, substr_count( $html, 'name="redirect[]"' ) );

		$this->ask_list( [ 'paged' => '2' ] );
		$html = $this->rendered();
		$this->assertSame( 1, substr_count( $html, 'name="redirect[]"' ) );
		$this->assertStringContainsString( '/old-21/', $html );
	}

	/**
	 * Detects a redirect plugin with the given name.
	 *
	 * @param string $name Name of the plugin.
	 */
	private function with_provider( string $name ): void {
		add_filter(
			'kiln_hierarchy_guard_redirect_providers',
			static fn(): array => [
				'custom' => [
					'name'   => $name,
					'active' => true,
				],
			]
		);
	}

	/**
	 * Returns the notices above the list.
	 *
	 * @return array<int,array{0:string,1:string}> Type and HTML of each notice.
	 */
	private function notices(): array {
		preg_match_all( '#<div class="notice notice-(\w+) inline"><p>(.*?)</p></div>#', $this->rendered(), $found, PREG_SET_ORDER );
		return array_map( static fn( array $notice ): array => [ $notice[1], $notice[2] ], $found );
	}

	/**
	 * Returns a link to the mode setting.
	 *
	 * @return string HTML.
	 */
	private static function settings_link(): string {
		return '<a href="' . esc_url( admin_url( 'options-general.php?page=kiln-hierarchy-guard#kiln-hierarchy-guard-mode' ) ) . '">Settings tab</a>';
	}

	public function test_while_redirects_are_only_listed_a_notice_says_where_to_add_them(): void {
		$this->recorded( $this->ids['about'], 'old-about' );
		$lists = 'Hierarchy Guard lists these redirects, but doesn’t redirect the old URLs itself. ';

		$this->assertSame( [ [ 'info', $lists . 'Add them in your redirect plugin, or choose “Warn and redirect automatically” on the ' . self::settings_link() . '.' ] ], $this->notices() );

		$this->with_provider( 'Custom & Co' );
		$this->assertSame( [ [ 'info', $lists . 'Add them in Custom &amp; Co.' ] ], $this->notices(), 'One notice, which names the plugin.' );

		$this->with_provider( '' );
		$this->assertSame( [ [ 'info', $lists . 'Add them in your redirect plugin.' ] ], $this->notices() );
	}

	public function test_while_redirects_are_served_a_notice_names_only_the_redirect_plugin(): void {
		update_option( Settings::OPTION, [ 'mode' => 'redirect' ] );
		$this->recorded( $this->ids['about'], 'old-about' );
		$this->assertSame( [], $this->notices() );

		$this->with_provider( 'Redirection' );
		$this->assertSame( [ [ 'info', 'Redirection is active and can redirect old URLs to their new pages instead.' ] ], $this->notices() );

		$this->with_provider( '' );
		$this->assertSame( [ [ 'info', 'A redirect plugin is active and can redirect old URLs to their new pages instead.' ] ], $this->notices() );
	}

	public function test_under_only_warn_one_notice_says_that_nothing_is_recorded_or_redirected(): void {
		update_option( Settings::OPTION, [ 'mode' => 'warn' ] );
		$this->recorded( $this->ids['about'], 'old-about' );
		$warn = [ [ 'info', '“Only warn” is selected on the ' . self::settings_link() . ', so Hierarchy Guard doesn’t record old URLs or redirect the ones listed here.' ] ];

		$this->assertSame( $warn, $this->notices() );
		$this->with_provider( 'Redirection' );
		$this->assertSame( $warn, $this->notices(), 'Whether or not a redirect plugin is active.' );
		$this->set_permalink_structure( '' );
		$this->assertSame( $warn, $this->notices(), 'Whatever the permalinks.' );
	}

	public function test_without_records_no_notice_speaks_of_these_redirects(): void {
		foreach ( Settings::MODES as $mode ) {
			update_option( Settings::OPTION, [ 'mode' => $mode ] );
			foreach ( [ '/%postname%/', '' ] as $structure ) {
				$this->set_permalink_structure( $structure );
				$this->assertSame( [], $this->notices(), $mode );
			}
		}
	}

	public function test_an_empty_list_says_what_will_be_listed_or_why_nothing_is_recorded(): void {
		$empty = 'No redirects have been recorded yet.';
		$later = $empty . ' When a page’s URL changes, you can view and download its redirect here.</td>';
		$plain = $empty . ' Permalinks are set to Plain, so URL changes aren’t recorded.</td>';
		$warn  = '>No redirects have been recorded. While “Only warn” is selected, Hierarchy Guard doesn’t record old URLs.</td>';
		$this->assertStringContainsString( $later, $this->rendered() );
		update_option( Settings::OPTION, [ 'mode' => 'redirect' ] );
		$this->assertStringContainsString( $later, $this->rendered() );
		update_option( Settings::OPTION, [ 'mode' => 'warn' ] );
		$this->assertStringContainsString( $warn, $this->rendered() );
		delete_option( Settings::OPTION );

		$this->set_permalink_structure( '' );
		$this->assertStringContainsString( $plain, $this->rendered() );
		update_option( Settings::OPTION, [ 'mode' => 'redirect' ] );
		$this->assertStringContainsString( $plain, $this->rendered() );
		update_option( Settings::OPTION, [ 'mode' => 'warn' ] );
		$this->assertStringContainsString( $warn, $this->rendered(), 'The mode is the reason.' );
	}

	public function test_the_note_about_two_redirects_from_one_url_shows_only_while_a_row_can_be_active(): void {
		$this->recorded( $this->ids['about'], 'old-about' );
		foreach ( [
			'warn'     => false,
			'handle'   => false,
			'redirect' => true,
		] as $mode => $shown ) {
			update_option( Settings::OPTION, [ 'mode' => $mode ] );
			$html = $this->rendered();
			$this->assertStringContainsString( 'The Status column notices when a post or page uses an old URL. It doesn’t check archives or other plugins’ redirect rules.', $html, $mode );
			$this->assertSame( $shown, str_contains( $html, 'If two recorded redirects have the same old URL, only one works, though both may show Active.' ), $mode );
			$this->assertSame( $shown, str_contains( $html, '>Active<' ), $mode );
			$this->assertSame( ! $shown, str_contains( $html, '>Not redirected by Hierarchy Guard<' ), $mode );
		}
	}

	/**
	 * Returns the labels of the tabs on the given page.
	 *
	 * @param string $method Method that prints the page.
	 * @return string[]
	 */
	private function tabs( string $method ): array {
		ob_start();
		$this->page->$method();
		preg_match_all( '#class="nav-tab[^>]*>([^<]+)</a>#', (string) ob_get_clean(), $found );
		return $found[1];
	}

	public function test_under_only_warn_the_redirects_tab_shows_only_with_records(): void {
		$this->assertSame( [ 'Settings', 'Redirects' ], $this->tabs( 'render' ), 'The other modes always have both tabs.' );
		update_option( Settings::OPTION, [ 'mode' => 'warn' ] );

		$this->assertSame( [ 'Settings' ], $this->tabs( 'render' ) );
		$this->assertSame( [ 'Settings', 'Redirects' ], $this->tabs( 'render_redirects' ), 'An old link still opens the page, which shows its own tab.' );

		$this->recorded( $this->ids['about'], 'old-about' );
		$this->assertSame( [ 'Settings', 'Redirects' ], $this->tabs( 'render' ) );
	}

	public function test_under_only_warn_a_redirect_can_still_be_edited_and_deleted(): void {
		$id = $this->recorded( $this->ids['about'], 'old-about' );
		update_option( Settings::OPTION, [ 'mode' => 'warn' ] );

		$this->assertNotWPError( $this->records->save( $id, get_permalink( $this->ids['team'] ), 301 ) );
		$this->assertSame( [ 'old-about' ], $this->ledger->paths_for( $this->ids['team'] ), 'Recorded on its new page.' );
	}

	public function test_a_list_limited_by_the_cap_says_how_to_find_another(): void {
		update_option( Settings::OPTION, [ 'mode' => 'redirect' ] );
		$this->recorded( $this->ids['about'], 'old-about' );
		$cap = static fn(): int => 1;
		add_filter( 'kiln_hierarchy_guard_count_cap', $cap );
		$this->recorded( $this->ids['team'], 'old-team' );
		$html = $this->rendered();
		remove_filter( 'kiln_hierarchy_guard_count_cap', $cap );
		$this->assertStringContainsString( 'Only the newest 1 recorded redirect is listed. To find another, search for its full old URL.', $html );
		$this->assertStringContainsString( '<span class="displaying-num">1+ item</span>', $html, 'Past the cap, the count is a lower bound.' );
	}

	public function test_a_capped_count_translated_with_a_percent_sign_prints_as_translated(): void {
		$this->recorded( $this->ids['about'], 'old-about' );
		$this->recorded( $this->ids['team'], 'old-team' );
		$cap       = static fn(): int => 1;
		$translate = static fn( $translation, $single ) => '%s item' === $single ? '%s <item> (100%%)' : $translation;
		add_filter( 'kiln_hierarchy_guard_count_cap', $cap );
		add_filter( 'ngettext_kiln-hierarchy-guard', $translate, 10, 2 );
		$html = $this->rendered();
		remove_filter( 'ngettext_kiln-hierarchy-guard', $translate, 10 );
		remove_filter( 'kiln_hierarchy_guard_count_cap', $cap );

		$this->assertSame( 2, substr_count( $html, '<span class="displaying-num">1+ &lt;item&gt; (100%)</span>' ), 'Top and bottom; escaped, and its % kept through core’s sprintf().' );
		$this->assertStringNotContainsString( '<item>', $html );
	}

	public function test_under_plain_permalinks_a_notice_says_what_does_not_work(): void {
		$link = '<a href="' . esc_url( admin_url( 'options-permalink.php' ) ) . '">Permalink settings</a>';
		update_option( Settings::OPTION, [ 'mode' => 'redirect' ] );
		$this->recorded( $this->ids['about'], 'old-about' );
		$this->set_permalink_structure( '' );

		$this->assertSame( [ [ 'warning', 'Redirects need a permalink structure other than Plain, so these aren’t active. Choose one in ' . $link . '.' ] ], $this->notices() );
		$this->assertStringContainsString( '>Not active: permalinks are set to Plain<', $this->rendered() );

		update_option( Settings::OPTION, [ 'mode' => 'handle' ] );
		$this->assertSame(
			[
				[ 'info', 'Hierarchy Guard lists these redirects, but doesn’t redirect the old URLs itself. Add them in your redirect plugin.' ],
				[ 'info', 'Permalinks are set to Plain, so URL changes aren’t recorded. To record them, choose another structure in ' . $link . '.' ],
			],
			$this->notices(),
			'Redirecting automatically needs another permalink structure too.'
		);

		$this->with_provider( 'Redirection' );
		$this->assertSame(
			[
				[ 'info', 'Hierarchy Guard lists these redirects, but doesn’t redirect the old URLs itself. Add them in Redirection.' ],
				[ 'info', 'Permalinks are set to Plain, so URL changes aren’t recorded. To record them, choose another structure in ' . $link . '.' ],
			],
			$this->notices()
		);
	}

	public function test_delete_from_a_row_deletes_the_record_and_says_which_redirect_was_deleted(): void {
		$id = $this->recorded( $this->ids['about'], 'old-about' );
		$this->ledger->set_target( 'page', 'old-about', $this->ids['about'], '', 302 );
		$this->follow( Redirect_Edit::delete_url( $id ) );

		$url = ( new Redirect_Edit( $this->records ) )->handle();

		$this->assertSame( admin_url( 'options-general.php?page=kiln-hierarchy-guard-redirects&settings-updated=true' ), $url );
		$this->assertSame( [], $this->ledger->paths_for( $this->ids['about'] ) );
		$this->assertFalse( metadata_exists( 'post', $this->ids['about'], Ledger::target_key( 'page', 'old-about' ) ) );
		$this->assertSame(
			[
				'message' => 'The redirect from <code>/old-about/</code> was deleted.',
				'type'    => 'success',
			],
			$this->kept_notice()
		);
	}

	public function test_a_delete_without_its_own_nonce_deletes_nothing(): void {
		$id    = $this->recorded( $this->ids['about'], 'old-about' );
		$other = $this->recorded( $this->ids['team'], 'old-team' );
		$this->follow( Redirect_Edit::delete_url( $other ) );
		$this->ask( [ 'redirect' => $id ] );

		try {
			( new Redirect_Edit( $this->records ) )->handle();
			$this->fail( 'Another record’s nonce must not delete this one.' );
		} catch ( WPDieException $refused ) {
			unset( $refused );
		}
		$this->assertSame( [ 'old-about' ], $this->ledger->paths_for( $this->ids['about'] ) );
	}

	public function test_bulk_delete_deletes_the_rows_ticked(): void {
		$ids = [ $this->recorded( $this->ids['about'], 'old-about' ), $this->recorded( $this->ids['team'], 'old-team' ) ];
		$this->recorded( $this->ids['history'], 'old-history' );
		$this->apply_delete( $ids );

		$url = ( new Redirect_Edit( $this->records ) )->handle();

		$this->assertStringContainsString( 'settings-updated=true', $url );
		$this->assertSame( [], $this->ledger->paths_for( $this->ids['about'] ) );
		$this->assertSame( [], $this->ledger->paths_for( $this->ids['team'] ) );
		$this->assertSame( [ 'old-history' ], $this->ledger->paths_for( $this->ids['history'] ) );
		$this->assertSame( '2 redirects deleted.', $this->kept_notice()['message'] );
	}

	/**
	 * Requests with selected records that don't run the bulk Delete action.
	 *
	 * @return array<string,array{0:array<string,mixed>,1:bool}> Request arguments, and whether the request is refused.
	 */
	public static function other_deletes(): array {
		return [
			'the bottom selector alone, as core reads it' => [
				[
					'action'  => '-1',
					'action2' => 'bulk_delete',
				],
				false,
			],
			'a row’s Delete with the bulk nonce'          => [ [ 'action' => 'delete' ], true ],
			'the action as an array'                      => [ [ 'action' => [ 'bulk_delete' ] ], false ],
			'the action in capitals'                      => [ [ 'action' => 'BULK_DELETE' ], false ],
		];
	}

	/**
	 * @dataProvider other_deletes
	 *
	 * @param array<string,mixed> $args    Changed request arguments.
	 * @param bool                $refused Whether the request is refused.
	 */
	public function test_only_the_bulk_delete_deletes_the_rows_ticked( array $args, bool $refused ): void {
		$this->apply_delete( [ $this->recorded( $this->ids['about'], 'old-about' ) ] );
		$this->ask( $args );

		try {
			( new Redirect_Edit( $this->records ) )->handle();
			$this->assertFalse( $refused );
		} catch ( WPDieException $stopped ) {
			$this->assertTrue( $refused );
		}

		$this->assertSame( [ 'old-about' ], $this->ledger->paths_for( $this->ids['about'] ) );
	}

	/**
	 * Actions of nonces that aren't valid for the bulk Delete action.
	 *
	 * @return array<string,array{0:string|null}> Nonce action, or null for no nonce.
	 */
	public static function foreign_nonce_actions(): array {
		return [
			'none at all'           => [ null ],
			'the old shared action' => [ 'bulk-redirects' ],
			'another list'          => [ 'bulk-posts' ],
			'the edit view’s save'  => [ Redirect_Edit::NONCE_SAVE ],
			'wrong case'            => [ 'BULK-KILN_HIERARCHY_GUARD_REDIRECTS' ],
		];
	}

	/**
	 * @dataProvider foreign_nonce_actions
	 *
	 * @param string|null $action Nonce action, or null for no nonce. The record ID is appended to the action of the Edit form.
	 */
	public function test_a_bulk_delete_signed_for_another_action_deletes_nothing( ?string $action ): void {
		$id = $this->recorded( $this->ids['about'], 'old-about' );
		$this->ask(
			[
				'action'   => 'bulk_delete',
				'redirect' => [ $id ],
			]
		);
		if ( null !== $action ) {
			$this->ask( [ '_wpnonce' => wp_create_nonce( Redirect_Edit::NONCE_SAVE === $action ? $action . $id : $action ) ] );
		}

		try {
			( new Redirect_Edit( $this->records ) )->handle();
			$this->fail( 'A foreign nonce must stop the request.' );
		} catch ( WPDieException $stopped ) {
			$this->assertSame( [ 'old-about' ], $this->ledger->paths_for( $this->ids['about'] ) );
		}
	}

	/**
	 * Values of the post type filter and the post type that is used.
	 *
	 * @return array<string,array{0:mixed,1:string}>
	 */
	public static function crafted_types(): array {
		return [
			'array'            => [ [ 'page' ], '' ],
			'unknown'          => [ 'nope', '' ],
			'not hierarchical' => [ 'post', '' ],
			'empty'            => [ '', '' ],
			'markup'           => [ 'page<script>', '' ],
			'upper case'       => [ 'PAGE', 'page' ],
			'slashed'          => [ 'pa\\ge', 'page' ],
		];
	}

	/**
	 * @dataProvider crafted_types
	 *
	 * @param mixed  $value    Value of the kiln_hierarchy_guard_type argument.
	 * @param string $expected Post type, or an empty string for all.
	 */
	public function test_a_crafted_post_type_filter_falls_back_to_every_type( $value, string $expected ): void {
		$this->ask_list( [ 'kiln_hierarchy_guard_type' => $value ] );

		$this->assertSame( $expected, Redirects_Table::list_args()['kiln_hierarchy_guard_type'] ?? '' );
		$this->assertStringContainsString( 'id="kiln-hierarchy-guard-redirects-list"', $this->rendered(), 'The tab renders without a warning.' );
	}

	public function test_a_bulk_delete_without_the_table_s_nonce_deletes_nothing(): void {
		$this->apply_delete( [ $this->recorded( $this->ids['about'], 'old-about' ) ], 'nope' );

		$this->expectException( WPDieException::class );
		try {
			( new Redirect_Edit( $this->records ) )->handle();
		} finally {
			$this->assertSame( [ 'old-about' ], $this->ledger->paths_for( $this->ids['about'] ) );
		}
	}

	public function test_without_manage_options_nothing_is_deleted(): void {
		$id = $this->recorded( $this->ids['about'], 'old-about' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->follow( Redirect_Edit::delete_url( $id ) );

		$this->expectException( WPDieException::class );
		try {
			( new Redirect_Edit( $this->records ) )->handle();
		} finally {
			$this->assertSame( [ 'old-about' ], $this->ledger->paths_for( $this->ids['about'] ) );
		}
	}

	public function test_a_link_to_a_record_deleted_since_says_so(): void {
		$id = $this->recorded( $this->ids['about'], 'old-about' );
		$this->ledger->forget( $this->ids['about'], 'old-about' );
		$this->follow( Redirect_Edit::delete_url( $id ) );

		( new Redirect_Edit( $this->records ) )->handle();

		$this->assertSame(
			[
				'message' => 'This redirect no longer exists.',
				'type'    => 'error',
			],
			$this->kept_notice()
		);
	}

	public function test_a_record_deleted_by_someone_else_after_it_was_found_says_it_no_longer_exists(): void {
		global $wpdb;
		$id    = $this->recorded( $this->ids['about'], 'old-about' );
		$key   = Ledger::key( 'page', 'old-about' );
		$about = $this->ids['about'];
		// Delete the entry after the record was read and before it is deleted. The query for the override is the last one that reads the record.
		$done    = false;
		$between = static function ( string $query ) use ( &$done, $key, $about, $wpdb ): string {
			if ( ! $done && str_starts_with( $query, 'SELECT post_id, meta_key, meta_value FROM' ) && str_contains( $query, Ledger::target_key( 'page', 'old-about' ) ) ) {
				$done = true;
				$wpdb->delete( $wpdb->postmeta, [ 'meta_key' => $key ] );
				wp_cache_delete( $about, 'post_meta' );
			}
			return $query;
		};
		add_filter( 'query', $between );
		$this->follow( Redirect_Edit::delete_url( $id ) );

		( new Redirect_Edit( $this->records ) )->handle();
		remove_filter( 'query', $between );

		$this->assertTrue( $done, 'Precondition: the row went between the two.' );
		$this->assertSame(
			[
				'message' => 'This redirect no longer exists.',
				'type'    => 'error',
			],
			$this->kept_notice()
		);
	}

	public function test_a_root_list_record_deleted_by_someone_else_after_it_was_found_says_it_no_longer_exists(): void {
		global $wpdb;
		$this->ledger->record_root( 'page', 'old-section' );
		$id = Records::id( 0, 'page', 'old-section' );
		$this->assertSame( [ 'old-section' ], Root_List::paths( 'page' ), 'Precondition: this request has the list cached.' );
		// Delete the option after the record was read and before it is deleted.
		$done    = false;
		$between = static function ( string $query ) use ( &$done, $wpdb ): string {
			if ( ! $done && str_starts_with( $query, 'SELECT option_value FROM' ) && str_contains( $query, Root_List::OPTION ) ) {
				$done = true;
				$wpdb->delete( $wpdb->options, [ 'option_name' => Root_List::OPTION ] );
			}
			return $query;
		};
		add_filter( 'query', $between );
		$this->follow( Redirect_Edit::delete_url( $id ) );

		( new Redirect_Edit( $this->records ) )->handle();
		remove_filter( 'query', $between );

		$this->assertTrue( $done, 'Precondition: the row went between the two.' );
		$this->assertSame(
			[
				'message' => 'This redirect no longer exists.',
				'type'    => 'error',
			],
			$this->kept_notice()
		);
	}

	/**
	 * Prevents ledger entries of the "refused" page from being deleted.
	 *
	 * @param mixed  $check    Value of the delete_post_metadata filter.
	 * @param int    $post_id  Post ID.
	 * @param string $meta_key Meta key.
	 * @return mixed
	 */
	public static function refuse_entry_deletes( $check, $post_id, $meta_key ) {
		return str_starts_with( (string) $meta_key, Ledger::KEY_PREFIX ) && 'refused' === get_post_field( 'post_name', (int) $post_id ) ? false : $check;
	}

	public function test_a_delete_another_plugin_refuses_says_the_redirect_could_not_be_deleted(): void {
		$id = $this->recorded( $this->ids['about'], 'old-about' );
		wp_update_post(
			[
				'ID'        => $this->ids['about'],
				'post_name' => 'refused',
			]
		);
		add_filter( 'delete_post_metadata', [ self::class, 'refuse_entry_deletes' ], 20, 3 );
		$this->follow( Redirect_Edit::delete_url( $id ) );

		( new Redirect_Edit( $this->records ) )->handle();
		remove_filter( 'delete_post_metadata', [ self::class, 'refuse_entry_deletes' ], 20 );

		$this->assertContains( 'old-about', $this->ledger->paths_for( $this->ids['about'] ), 'The record is still there.' );
		$this->assertSame(
			[
				'message' => 'The redirect from <code>/old-about/</code> could not be deleted.',
				'type'    => 'error',
			],
			$this->kept_notice()
		);
	}

	public function test_a_bulk_delete_says_how_many_were_deleted_and_how_many_could_not_be(): void {
		$refused = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'refused',
			]
		);
		$ids     = [
			$this->recorded( $this->ids['about'], 'old-about' ),
			$this->recorded( $this->ids['team'], 'old-team' ),
			$this->recorded( $refused, 'old-refused' ),
			$this->recorded( $refused, 'old-refused-too' ),
			$this->recorded( $this->ids['history'], 'old-history' ),
		];
		$this->ledger->forget( $this->ids['history'], 'old-history' );
		add_filter( 'delete_post_metadata', [ self::class, 'refuse_entry_deletes' ], 20, 3 );
		$this->apply_delete( $ids );

		( new Redirect_Edit( $this->records ) )->handle();
		remove_filter( 'delete_post_metadata', [ self::class, 'refuse_entry_deletes' ], 20 );

		$this->assertSame(
			[
				[ 'kiln_hierarchy_guard_redirects', '2 redirects deleted.', 'success' ],
				[ 'kiln_hierarchy_guard_not_deleted', '2 redirects could not be deleted.', 'error' ],
			],
			array_map( static fn( array $kept ): array => [ $kept['code'], $kept['message'], $kept['type'] ], get_transient( 'settings_errors' ) ),
			'The one gone since is left out, as when every other one is deleted; each notice has its own code, so its own element ID.'
		);

		delete_transient( 'settings_errors' );
		$GLOBALS['wp_settings_errors'] = [];
		add_filter( 'delete_post_metadata', [ self::class, 'refuse_entry_deletes' ], 20, 3 );
		$this->apply_delete( [ $ids[2] ] );
		( new Redirect_Edit( $this->records ) )->handle();
		remove_filter( 'delete_post_metadata', [ self::class, 'refuse_entry_deletes' ], 20 );
		$this->assertSame(
			[
				'message' => '1 redirect could not be deleted.',
				'type'    => 'error',
			],
			$this->kept_notice()
		);
		$this->assertCount( 1, get_transient( 'settings_errors' ), 'Nothing was deleted, so nothing says so.' );
	}

	public function test_a_search_drops_the_table_form_s_nonce_from_the_address_and_keeps_the_rest(): void {
		$this->ask_list(
			[
				'_wp_http_referer' => '/wp-admin/options-general.php',
				'_wpnonce'         => wp_create_nonce( Redirect_Edit::NONCE_BULK ),
				'action'           => '-1',
				's'                => 'about us',
			]
		);

		$address = ( new Redirect_Edit( $this->records ) )->handle();

		$this->assertSame( admin_url( 'options-general.php?page=kiln-hierarchy-guard-redirects&s=about%20us&kiln_hierarchy_guard_list_nonce=' . wp_create_nonce( Redirects_Table::NONCE ) ), $address );
		unset( $_GET['_wpnonce'], $_REQUEST['_wpnonce'] );
		$this->follow( $address );
		$this->assertNull( ( new Redirect_Edit( $this->records ) )->handle(), 'The address it gives prints the page.' );
		$this->assertSame( 'about us', Redirects_Table::search() );
	}

	public function test_the_actions_run_on_the_page_s_load_hook(): void {
		global $wp_filter;

		$this->page->add_pages();

		$hook   = 'load-settings_page_kiln-hierarchy-guard-redirects';
		$hooked = false;
		foreach ( $wp_filter[ $hook ]->callbacks[10] ?? [] as $callback ) {
			$hooked = $hooked || ( is_array( $callback['function'] ) && $this->page === $callback['function'][0] && 'load_redirects' === $callback['function'][1] );
		}
		$this->assertTrue( $hooked );
	}

	public function test_a_crafted_bulk_request_deletes_at_most_one_page_and_ignores_nested_values(): void {
		$ids = [];
		for ( $i = 1; $i <= 25; $i++ ) {
			$ids[] = $this->recorded( $this->ids['about'], 'bulk-' . $i );
		}
		$ids[] = [ 'nested' => $ids[0] ];
		$this->apply_delete( $ids );

		( new Redirect_Edit( $this->records ) )->handle();

		$this->assertCount( 5, $this->ledger->paths_for( $this->ids['about'] ), 'Twenty deleted, one page of the table.' );
		$this->assertSame( '20 redirects deleted.', $this->kept_notice()['message'] );
	}

	public function test_filter_never_runs_a_bulk_delete_and_an_empty_selection_returns_to_the_list(): void {
		$id = $this->recorded( $this->ids['about'], 'old-about' );
		$this->apply_delete( [ $id ] );
		$this->ask( [ 'filter_action' => 'Filter' ] );

		$this->assertSame( Settings_Page::url( Settings_Page::SLUG_REDIRECTS ), ( new Redirect_Edit( $this->records ) )->handle(), 'Filter shows the list, as core’s tables do.' );
		$this->assertSame( [ 'old-about' ], $this->ledger->paths_for( $this->ids['about'] ) );

		unset( $_GET['filter_action'], $_REQUEST['filter_action'], $_GET['redirect'], $_REQUEST['redirect'] );
		$this->ask_list( [ 's' => 'about' ] );
		$this->assertSame( add_query_arg( Redirects_Table::list_args(), Settings_Page::url( Settings_Page::SLUG_REDIRECTS ) ), ( new Redirect_Edit( $this->records ) )->handle(), 'Delete with nothing ticked, without JavaScript: back to the list.' );
		$this->assertSame( [ 'old-about' ], $this->ledger->paths_for( $this->ids['about'] ) );
		$this->assertFalse( get_transient( 'settings_errors' ) );
	}

	public function test_the_search_and_filter_buttons_are_the_size_of_core_s_list_buttons(): void {
		$this->recorded( $this->ids['about'], 'old-about' );
		register_post_type(
			'hg_docs',
			[
				'public'       => true,
				'hierarchical' => true,
				'label'        => 'Docs',
			]
		);
		Post_Types::reset();
		$core = new class( [ 'screen' => 'edit-page' ] ) extends WP_List_Table {
			/**
			 * Checks whether the table has rows. Core prints the search box only when it
			 * has.
			 *
			 * @return bool
			 */
			public function has_items() {
				return true;
			}
		};
		ob_start();
		$core->search_box( 'Search', 'core' );
		$button = new WP_HTML_Tag_Processor( (string) ob_get_clean() );
		$this->assertTrue( $button->next_tag( 'input' ) && $button->next_tag( 'input' ) );
		$class = $button->get_attribute( 'class' );

		$html = new WP_HTML_Tag_Processor( $this->rendered() );
		foreach ( [ 'search-submit', 'kiln-hierarchy-guard-filter' ] as $id ) {
			while ( $html->next_tag( 'input' ) && $id !== $html->get_attribute( 'id' ) ) {
				continue;
			}
			$this->assertSame( $id, $html->get_attribute( 'id' ) );
			$this->assertSame( $class, $html->get_attribute( 'class' ), $id . ': compact on WordPress 7.1 and later, as core’s list buttons are, and plain before.' );
		}
	}

	public function test_the_filter_button_the_tab_prints_runs_no_bulk_delete(): void {
		$id = $this->recorded( $this->ids['about'], 'old-about' );
		register_post_type(
			'hg_docs',
			[
				'public'       => true,
				'hierarchical' => true,
				'label'        => 'Docs',
			]
		);
		Post_Types::reset();
		$doc = new \DOMDocument();
		libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="utf-8"?><div>' . $this->rendered() . '</div>' );
		libxml_clear_errors();
		$button = ( new \DOMXPath( $doc ) )->query( '//input[@id="kiln-hierarchy-guard-filter"]' )->item( 0 );

		$this->assertSame( 'filter_action', $button->getAttribute( 'name' ), 'Core\'s name for Filter, which runs no action.' );

		// Submit the Filter button with the Delete action and a selected row.
		$this->apply_delete( [ $id ] );
		$this->ask( [ $button->getAttribute( 'name' ) => $button->getAttribute( 'value' ) ] );
		$this->assertSame( Settings_Page::url( Settings_Page::SLUG_REDIRECTS ), ( new Redirect_Edit( $this->records ) )->handle(), 'Filter shows the list.' );
		$this->assertSame( [ 'old-about' ], $this->ledger->paths_for( $this->ids['about'] ) );
	}

	public function test_a_bulk_delete_of_records_all_gone_since_says_so_in_the_plural(): void {
		$ids = [ $this->recorded( $this->ids['about'], 'old-about' ), $this->recorded( $this->ids['team'], 'old-team' ) ];
		$this->ledger->forget( $this->ids['about'], 'old-about' );
		$this->ledger->forget( $this->ids['team'], 'old-team' );
		$this->apply_delete( $ids );

		( new Redirect_Edit( $this->records ) )->handle();

		$this->assertSame( 'These redirects no longer exist.', $this->kept_notice()['message'] );
	}

	public function test_the_url_of_the_target_page_is_shown_decoded(): void {
		$this->recorded( $this->ids['about'], 'old-about' );
		wp_update_post(
			[
				'ID'        => $this->ids['about'],
				'post_name' => 'من-نحن',
			]
		);

		$this->assertStringContainsString( '<br><span dir="ltr">/company/من-نحن/</span>', $this->rendered() );
	}

	public function test_a_search_for_a_full_url_finds_the_old_url_it_names(): void {
		$this->recorded( $this->ids['about'], Paths::normalize( 'café/équipe' ) );
		$this->recorded( $this->ids['team'], 'other' );
		$this->ask_list( [ 's' => home_url( '/café/équipe/' ) ] );

		$html = $this->rendered();

		$this->assertStringContainsString( '<span class="code">/café/équipe/</span>', $html );
		$this->assertStringNotContainsString( '/other/', $html );
		$this->assertStringContainsString( '<span class="subtitle">Search results for: <strong><span dir="ltr">' . esc_html( home_url( '/café/équipe/' ) ) . '</span></strong></span>', $html, 'A URL searched reads left to right in a right-to-left admin too.' );
	}

	/**
	 * Invalid values for the nonce of the list form.
	 *
	 * @return array<string,array{0:array<string,mixed>}>
	 */
	public static function bad_list_nonces(): array {
		return [
			'none'       => [ [] ],
			'expired'    => [ [ Redirects_Table::NONCE_ARG => 'expired' ] ],
			'an array'   => [ [ Redirects_Table::NONCE_ARG => [ 'x' ] ] ],
			'bulk nonce' => [ [ '_wpnonce' => 'bulk' ] ],
		];
	}

	/**
	 * @dataProvider bad_list_nonces
	 *
	 * @param array<string,mixed> $nonce Request argument with the nonce.
	 */
	public function test_a_search_without_the_list_s_nonce_shows_the_whole_list( array $nonce ): void {
		$this->recorded( $this->ids['about'], 'old-about' );
		$this->recorded( $this->ids['team'], 'old-team' );
		$this->ask(
			$nonce + [
				's'                         => 'about',
				'kiln_hierarchy_guard_type' => 'page',
			]
		);
		if ( isset( $nonce['_wpnonce'] ) ) {
			$this->ask( [ '_wpnonce' => wp_create_nonce( Redirect_Edit::NONCE_BULK ) ] );
		}

		$html = $this->rendered();

		$this->assertStringContainsString( '/old-about/', $html );
		$this->assertStringContainsString( '/old-team/', $html );
		$this->assertStringNotContainsString( 'Search results for', $html );
		$this->assertStringContainsString( 'name="s" value=""', $html );
		$this->assertSame( [], Redirects_Table::list_args(), 'No link carries it.' );
	}

	public function test_the_pagination_works_without_the_list_s_nonce(): void {
		for ( $i = 1; $i <= 21; $i++ ) {
			$this->recorded( $this->ids['about'], sprintf( 'old-%02d', $i ) );
		}
		$this->ask( [ 'paged' => '2' ] );

		$html = $this->rendered();

		$this->assertSame( 1, substr_count( $html, 'name="redirect[]"' ) );
		$this->assertStringContainsString( 'paged=2&amp;kiln_hierarchy_guard_list_nonce=' . wp_create_nonce( Redirects_Table::NONCE ), str_replace( '&#038;', '&amp;', $html ), 'The row’s links come back to this page.' );
	}

	public function test_reading_the_action_adds_no_screen_options_for_the_columns(): void {
		( new Redirect_Edit( $this->records ) )->handle();

		$this->assertFalse( has_filter( 'manage_' . Settings_Page::redirects_screen() . '_columns' ) );
	}

	public function test_a_page_past_the_last_one_shows_the_last_one_with_its_rows(): void {
		for ( $i = 1; $i <= 21; $i++ ) {
			$this->recorded( $this->ids['about'], sprintf( 'old-%02d', $i ) );
		}
		$this->ledger->forget( $this->ids['about'], 'old-21' );
		$this->ask_list( [ 'paged' => '2' ] );

		$html = $this->rendered();

		$this->assertSame( 20, substr_count( $html, 'name="redirect[]"' ) );
		$this->assertStringNotContainsString( 'No redirects have been recorded yet.', $html );
		$this->assertMatchesRegularExpression( "#id='current-page-selector' type='text'\\s+name='paged' value='1'#", $html, 'The pager agrees with the rows.' );
	}

	public function test_the_list_is_named_for_screen_readers_and_in_the_title(): void {
		$this->recorded( $this->ids['about'], 'old-about' );

		$this->page->load_redirects();
		$html = $this->rendered();

		$this->assertMatchesRegularExpression( '#<h2 class=[\'"]screen-reader-text[\'"]>Redirects list</h2>#', $html );
		$this->assertSame( 10, has_filter( 'admin_title', [ $this->page, 'admin_title' ] ) );
		$this->assertSame( 'Redirects ‹ Hierarchy Guard ‹ Site — WordPress', $this->page->admin_title( 'Hierarchy Guard ‹ Site — WordPress' ) );
		$this->assertStringContainsString( '<hr class="wp-header-end">', $html );
		remove_filter( 'admin_title', [ $this->page, 'admin_title' ] );
	}

	public function test_the_row_links_and_the_old_url_keep_the_list_s_search_filter_and_page(): void {
		for ( $i = 1; $i <= 21; $i++ ) {
			$this->recorded( $this->ids['about'], sprintf( 'old-%02d', $i ) );
		}
		$id = Records::id( $this->ids['about'], 'page', 'old-21' );
		$this->ask_list(
			[
				's'                         => 'old',
				'kiln_hierarchy_guard_type' => 'page',
				'paged'                     => '2',
			]
		);

		$html = $this->rendered();
		$edit = Redirect_Edit::edit_url( $id );

		foreach ( [ 's=old', 'kiln_hierarchy_guard_type=page', 'paged=2' ] as $arg ) {
			$this->assertStringContainsString( $arg, $edit );
			$this->assertStringContainsString( $arg, Redirect_Edit::delete_url( $id ) );
		}
		$this->assertStringContainsString( '<a class="row-title" href="' . esc_url( $edit ) . '"><span class="code">/old-21/</span></a> and the URLs under it', $html, 'The old URL links to Edit, as core’s row titles do, named by its own text.' );
		$this->assertStringContainsString( '<a href="' . esc_url( $edit ) . '" aria-label="Edit the redirect from /old-21/">Edit</a>', $html );
		$this->assertStringContainsString( '<a href="' . esc_url( Redirect_Edit::delete_url( $id ) ) . '" class="submitdelete"', $html );

		$this->follow( Redirect_Edit::delete_url( $id ) );
		$this->assertSame( admin_url( 'options-general.php?page=kiln-hierarchy-guard-redirects&s=old&kiln_hierarchy_guard_type=page&paged=2&kiln_hierarchy_guard_list_nonce=' . wp_create_nonce( Redirects_Table::NONCE ) . '&settings-updated=true' ), ( new Redirect_Edit( $this->records ) )->handle(), 'A row’s Delete returns to the same list.' );
	}

	public function test_while_the_list_is_first_built_an_empty_table_says_so(): void {
		update_option( Recent_Records::STATE, 'building' );

		$html = $this->rendered();

		$this->assertStringContainsString( '<td class="colspanchange" colspan="5">No redirects are listed yet.</td>', $html, 'The notice above says why; the cell does not repeat it.' );
		$this->assertStringNotContainsString( 'No redirects have been recorded yet.', $html, 'Records may exist that the list does not hold yet.' );

		update_option( Recent_Records::STATE, 'done:page' );
		$this->assertStringContainsString( 'No redirects have been recorded yet.', $this->rendered() );
	}

	public function test_without_a_selected_post_type_the_empty_table_says_so(): void {
		$this->recorded( $this->ids['about'], 'old-about' );
		update_option( Settings::OPTION, [ 'post_types' => [] ] );
		Post_Types::reset();

		$this->assertStringContainsString( '>No post types are selected in Settings, so there are no redirects to show.</td>', $this->rendered() );
	}

	public function test_a_search_that_sanitizing_empties_is_no_search(): void {
		$this->recorded( $this->ids['about'], 'old-about' );

		foreach ( [ '<script>alert(1)</script>', '<b></b>', " \t ", [ 'about' ] ] as $search ) {
			$this->ask_list( [ 's' => $search ] );
			$html = $this->rendered();

			$this->assertStringContainsString( '/old-about/', $html );
			$this->assertStringNotContainsString( 'Search results for', $html );
			$this->assertStringContainsString( 'name="s" value=""', $html );
			$this->assertSame( [], Redirects_Table::list_args(), 'No link carries it.' );
			$this->assertStringNotContainsString( '<script>', $html );
			$this->assertStringNotContainsString( '<b></b>', $html );
		}
	}

	/**
	 * Search terms and the search that is used.
	 *
	 * @return array<string,array{0:mixed,1:string}>
	 */
	public static function searches(): array {
		return [
			'a path copied from the address bar' => [ '/caf%C3%A9/', '/café/' ],
			'lower-case octets'                  => [ '/caf%c3%a9/', '/café/' ],
			'plain'                              => [ '/café/', '/café/' ],
			'a plus sign'                        => [ 'a+b', 'a+b' ],
			'a literal percent sign'             => [ '100% wool', '100% wool' ],
			'an encoded percent sign'            => [ '100%25 wool', '100% wool' ],
			'encoded twice'                      => [ '/caf%25C3%25A9/', '/caf/' ],
			'tags'                               => [ '<b>about</b><script>x</script>', 'about' ],
			'encoded tags'                       => [ '%3Cb%3Eabout%3C%2Fb%3E%3Cscript%3Ex%3C%2Fscript%3E', 'about' ],
			'octets that are no text'            => [ 'about%FF', '' ],
			'a list'                             => [ [ 'about' ], '' ],
		];
	}

	/**
	 * @dataProvider searches
	 *
	 * @param mixed  $typed  Value of the search field.
	 * @param string $search Search that is used.
	 */
	public function test_a_search_is_decoded_and_its_links_bring_the_same_one_back( $typed, string $search ): void {
		$this->ask_list( [ 's' => $typed ] );
		$this->assertSame( $search, Redirects_Table::search() );

		$link = add_query_arg( Redirects_Table::list_args(), 'https://example.org/' );
		parse_str( (string) wp_parse_url( $link, PHP_URL_QUERY ), $followed );
		$this->ask_list( [ 's' => $followed['s'] ?? '' ] );
		$this->assertSame( $search, Redirects_Table::search(), 'The link brings it back.' );

		$this->ask_list( [ 's' => $search ] );
		$this->assertSame( $search, Redirects_Table::search(), 'So does the search box, sent again.' );
	}

	public function test_an_address_pasted_as_the_browser_copies_it_finds_its_redirect(): void {
		$this->recorded( $this->ids['about'], Paths::normalize( 'café/équipe' ) );
		$this->recorded( $this->ids['team'], 'other' );

		foreach ( [ '/caf%C3%A9/%C3%A9quipe/', home_url( '/caf%C3%A9/%C3%A9quipe/' ) ] as $pasted ) {
			$this->ask_list( [ 's' => $pasted ] );
			$html = $this->rendered();

			$this->assertStringContainsString( '<span class="code">/café/équipe/</span>', $html, $pasted );
			$this->assertStringNotContainsString( '/other/', $html, $pasted );
		}
	}

	public function test_the_search_box_and_the_links_carry_the_search_as_sanitized(): void {
		$this->recorded( $this->ids['about'], Paths::normalize( 'café/équipe' ) );
		$this->recorded( $this->ids['team'], 'other' );
		$this->ask_list( [ 's' => ' <b>' . home_url( '/café/' ) . '</b>équipe/ ' ] );
		$search = home_url( '/café/' ) . 'équipe/';
		$id     = Records::id( $this->ids['about'], 'page', Paths::normalize( 'café/équipe' ) );

		$html = $this->rendered();

		$this->assertStringContainsString( 'name="s" value="' . esc_attr( $search ) . '"', $html );
		$this->assertSame( rawurlencode( $search ), Redirects_Table::list_args()['s'] );
		$this->assertStringNotContainsString( '<b>', $html );
		$this->assertStringContainsString( '<span class="code">/café/équipe/</span>', $html );
		$this->assertStringNotContainsString( '/other/', $html );

		$this->assertStringContainsString( '&amp;s=' . rawurlencode( $search ) . '&amp;', Redirect_Edit::edit_url( $id ), 'The link carries the search as sanitized.' );
		$this->follow( Redirect_Edit::edit_url( $id ) );
		$this->assertSame( $search, Redirects_Table::search(), 'And reads it back the same.' );
		$this->assertSame( rawurlencode( $search ), Redirects_Table::list_args()['s'] );
	}

	public function test_under_the_table_the_tab_says_what_status_checks(): void {
		update_option( Settings::OPTION, [ 'mode' => 'redirect' ] );
		$this->recorded( $this->ids['about'], 'old-about' );

		$this->assertStringContainsString( '</table>', $this->rendered() );
		$this->assertMatchesRegularExpression( '#</table>.*<p class="description">The Status column notices when a post or page uses an old URL. It doesn’t check archives or other plugins’ redirect rules. If two recorded redirects have the same old URL, only one works, though both may show Active.</p>#s', $this->rendered() );
	}

	public function test_while_the_newest_list_is_built_the_tab_says_so(): void {
		$this->recorded( $this->ids['about'], 'old-about' );
		$this->assertStringNotContainsString( 'still being built', $this->rendered() );

		update_option( Recent_Records::STATE, 'building' );
		$this->assertStringContainsString( '<div class="notice notice-info inline"><p>The list of recorded redirects is still being built. Older redirects will appear when it’s finished.</p></div>', $this->rendered() );

		update_option( Recent_Records::STATE, 'done' );
		$this->assertStringNotContainsString( 'still being built', $this->rendered() );
	}

	/**
	 * Returns the download button and what follows it, up to the list.
	 *
	 * @return string Empty when there is no button.
	 */
	private function download(): string {
		return 1 === preg_match( '#<p><a class="button[ "].*?(?=<form)#s', $this->rendered(), $found ) ? $found[0] : '';
	}

	public function test_the_download_button_shows_in_every_mode_while_redirects_are_listed(): void {
		$this->assertSame( '', $this->download(), 'Nothing is listed.' );
		$this->recorded( $this->ids['about'], 'old-about' );
		$class  = '' !== Redirects_Table::list_button() ? 'button button-compact' : 'button';
		$button = sprintf( '<p><a class="%1$s" href="%2$s">Download CSV</a></p>', $class, esc_url( Csv_Download::all_url( 'generic' ) ) );
		foreach ( Settings::MODES as $mode ) {
			update_option( Settings::OPTION, [ 'mode' => $mode ] );
			$this->assertSame( $button, $this->download(), $mode );
		}
	}

	public function test_the_download_button_stays_when_a_search_finds_nothing(): void {
		$this->recorded( $this->ids['about'], 'old-about' );
		$this->ask_list( [ 's' => 'no-such-url' ] );
		$this->assertStringContainsString( 'No redirects match your search.', $this->rendered(), 'Precondition.' );
		$this->assertStringContainsString( '>Download CSV</a>', $this->download() );
	}

	public function test_the_download_button_names_the_detected_redirect_plugin(): void {
		$this->recorded( $this->ids['about'], 'old-about' );
		foreach ( [
			[ 'Rank Math', 'rank-math', 'Download CSV for Rank Math' ],
			[ 'A <plugin>', 'yoast', 'Download CSV for A &lt;plugin&gt;' ],
			[ '', 'yoast', 'Download CSV' ],
			[ 'Custom', 'generic', 'Download CSV' ],
		] as [ $name, $layout, $label ] ) {
			$filter = static fn(): array => [
				'custom' => [
					'name'   => $name,
					'active' => true,
					'url'    => '',
					'csv'    => $layout,
				],
			];
			add_filter( 'kiln_hierarchy_guard_redirect_providers', $filter );
			Providers::reset();
			$button = $this->download();
			remove_filter( 'kiln_hierarchy_guard_redirect_providers', $filter );
			Providers::reset();
			$this->assertStringContainsString( '>' . $label . '</a>', $button );
			$this->assertStringContainsString( 'format=' . $layout . '&#038;', $button );
		}
	}

	public function test_the_import_notes_of_the_detected_redirect_plugin_follow_the_download_button(): void {
		$this->recorded( $this->ids['about'], 'old-about' );
		$this->assertStringNotContainsString( 'class="description"', $this->download(), 'Without a redirect plugin.' );

		$note = 'Custom & Co imports a CSV only from WP-CLI: import <file>';
		add_filter(
			'kiln_hierarchy_guard_redirect_providers',
			static fn(): array => [
				'custom' => [
					'name'   => 'Custom & Co',
					'active' => true,
					'note'   => $note,
				],
			]
		);

		$this->assertStringEndsWith( '</a></p><p class="description">Custom &amp; Co imports a CSV only from WP-CLI: import &lt;file&gt;</p><p class="description">If Custom &amp; Co already added any of these redirects itself, skip those rows.</p>', $this->download() );
	}

	public function test_the_maximum_shows_only_when_the_file_can_reach_it(): void {
		$note = '<p class="description" id="kiln-hierarchy-guard-csv-max">The file includes up to 50,000 old URLs.</p>';
		$this->recorded( $this->ids['about'], 'old-about' );
		$this->assertStringNotContainsString( 'up to', $this->download() );

		$many = static function ( $counts ) {
			$counts->publish = All_Pairs::MAX + 1;
			return $counts;
		};
		add_filter( 'wp_count_posts', $many );
		$button = $this->download();
		remove_filter( 'wp_count_posts', $many );
		$this->assertStringContainsString( ' aria-describedby="kiln-hierarchy-guard-csv-max">Download CSV</a>', $button );
		$this->assertStringEndsWith( $note, $button );

		$cap = static fn(): int => 1;
		add_filter( 'kiln_hierarchy_guard_count_cap', $cap );
		$this->recorded( $this->ids['team'], 'old-team' );
		$button = $this->download();
		remove_filter( 'kiln_hierarchy_guard_count_cap', $cap );
		$this->assertStringEndsWith( $note, $button, 'Not all records are listed.' );
	}
}
