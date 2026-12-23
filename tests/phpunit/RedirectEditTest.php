<?php
/**
 * The Edit view of a recorded redirect.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Admin\Redirect_Edit;
use KilnHierarchyGuard\Admin\Settings_Page;
use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Recent_Records;
use KilnHierarchyGuard\Redirects\Providers;
use KilnHierarchyGuard\Redirects\Records;
use KilnHierarchyGuard\Root_List;
use KilnHierarchyGuard\Settings;
use WPDieException;
use WP_HTML_Decoder;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Admin\Redirect_Edit
 */
final class RedirectEditTest extends WP_UnitTestCase {

	use Trash_Fixtures;

	private Ledger $ledger;

	private Records $records;

	private Redirect_Edit $edit;

	/**
	 * Page IDs.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	private string $id;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/template.php';
		delete_option( Settings::OPTION );
		delete_option( Root_List::OPTION );
		delete_option( Root_List::TARGETS );
		delete_option( Recent_Records::OPTION );
		delete_transient( 'settings_errors' );
		Post_Types::reset();
		$this->set_permalink_structure( '/%postname%/' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->ledger  = new Ledger();
		$this->records = new Records( $this->ledger );
		$this->edit    = new Redirect_Edit( $this->records );
		$this->ids     = $this->make_tree();
		$this->ledger->record( $this->ids['about'], 'old-about' );
		$this->id = Records::id( $this->ids['about'], 'page', 'old-about' );
	}

	public function tear_down(): void {
		foreach ( [ 'action', 'redirect', '_wpnonce', 'target', 'code', 's', 'kiln_hierarchy_guard_type', 'paged' ] as $key ) {
			unset( $_GET[ $key ], $_POST[ $key ], $_REQUEST[ $key ] );
		}
		$GLOBALS['wp_settings_errors'] = [];
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	/**
	 * Puts a link's query into the request, as a click on it would.
	 *
	 * @param string $url Link.
	 */
	private function follow( string $url ): void {
		wp_parse_str( (string) wp_parse_url( html_entity_decode( $url ), PHP_URL_QUERY ), $query );
		foreach ( $query as $key => $value ) {
			$_GET[ $key ]     = $value;
			$_REQUEST[ $key ] = $value;
		}
	}

	/**
	 * Posts the Edit form, as Save does.
	 *
	 * @param string $url   Redirect to.
	 * @param string $code  Code radio value.
	 * @param string $nonce Nonce, or '' for the form's own.
	 */
	private function submit( string $url, string $code, string $nonce = '' ): void {
		$fields = [
			'action'   => 'save',
			'redirect' => $this->id,
			'_wpnonce' => '' !== $nonce ? $nonce : wp_create_nonce( Redirect_Edit::NONCE_SAVE . $this->id ),
			'target'   => $url,
			'code'     => $code,
		];
		foreach ( $fields as $key => $value ) {
			$_POST[ $key ]    = wp_slash( $value );
			$_REQUEST[ $key ] = wp_slash( $value );
		}
	}

	/**
	 * The notice kept for the tab's next load, or '' for none.
	 *
	 * @return string
	 */
	private function said(): string {
		$kept = get_transient( 'settings_errors' );
		return is_array( $kept ) && [] !== $kept ? (string) end( $kept )['message'] : '';
	}

	/**
	 * The Edit view as it prints, or '' when it does not.
	 *
	 * @return string
	 */
	private function view(): string {
		ob_start();
		$this->edit->render();
		return (string) ob_get_clean();
	}

	public function test_every_action_constant_is_listed(): void {
		$constants = array_values(
			array_filter(
				( new \ReflectionClass( Redirect_Edit::class ) )->getConstants(),
				static fn( string $name ): bool => str_starts_with( $name, 'ACTION_' ),
				ARRAY_FILTER_USE_KEY
			)
		);

		$this->assertSame( [ 'edit', 'save', 'delete' ], Redirect_Edit::ACTIONS );
		$this->assertSame( Redirect_Edit::ACTIONS, $constants, 'A new ACTION_ constant joins the list.' );
	}

	public function test_an_action_the_tab_does_not_have_runs_nothing(): void {
		$this->submit( 'https://example.org/', '302' );
		foreach ( [ 'export', 'delete2', 'saving' ] as $action ) {
			$_POST['action']    = $action;
			$_REQUEST['action'] = $action;

			$this->assertNull( $this->edit->handle(), $action );
			$this->assertFalse( $this->edit->is_editing(), $action );
		}

		$this->assertNull( $this->ledger->target( 'page', 'old-about', $this->ids['about'] ) );
		$this->assertSame( [ 'old-about' ], $this->ledger->paths_for( $this->ids['about'] ) );
	}

	public function test_the_edit_link_opens_the_view_behind_its_nonce(): void {
		$this->assertStringContainsString( 'options-general.php?page=kiln-hierarchy-guard-redirects&action=edit&redirect=' . $this->id . '&_wpnonce=', WP_HTML_Decoder::decode_attribute( Redirect_Edit::edit_url( $this->id ) ) );
		$this->follow( Redirect_Edit::edit_url( $this->id ) );

		$this->assertNull( $this->edit->handle(), 'The view prints on this load.' );
		$home = static fn(): string => 'http://example.org';
		add_filter( 'pre_option_home', $home );
		$html = $this->view();
		remove_filter( 'pre_option_home', $home );

		$this->assertStringContainsString( '<h2>Edit redirect</h2>', $html );
		$this->assertStringContainsString( '<form method="post" action="' . esc_url( Settings_Page::url( Settings_Page::SLUG_REDIRECTS ) ) . '">', $html );
		$this->assertStringContainsString( '<tr><th scope="row">Old URL</th><td><code>/old-about/</code> and the URLs under it</td></tr>', $html );
		$this->assertStringContainsString( '<td><p id="kiln-hierarchy-guard-target-now">This redirect now points to <code>http://example.org/company/about/</code>.</p><input type="text" class="regular-text code" id="kiln-hierarchy-guard-target" name="target" value="" dir="ltr" aria-describedby="kiln-hierarchy-guard-target-now kiln-hierarchy-guard-target-description">', $html, 'Where it points now, as text; the field starts empty. A text field, so a path is not stopped by the browser; not marked invalid before a save.' );
		$this->assertStringContainsString( '<div id="kiln-hierarchy-guard-target-description"><p class="description">Leave this empty to keep where it points now.</p><p class="description">If you enter a page on this site, the redirect follows that page when it moves, and URLs under <code>/old-about/</code> go to the matching URLs under that page.</p><p class="description">If you enter any other URL, only <code>/old-about/</code> itself redirects there, and this redirect no longer covers the URLs under it.</p><p class="description">You can enter a path on this site, such as <code>/about/team/</code>, instead of a full URL.</p></div>', $html, 'One sentence a line, for each kind of target.' );
		$this->assertStringContainsString( 'URLs under <code>/old-about/</code> go to', $html, 'The old URL prints in <code> in the help, so it reads left to right in a right-to-left admin.' );
		$this->assertMatchesRegularExpression( '#<input type="radio" name="code" value="0" aria-describedby="kiln-hierarchy-guard-code-automatic-description"\s+checked=\'checked\'> Automatic</label><p class="description" id="kiln-hierarchy-guard-code-automatic-description">Uses 301 \(permanent\), or 302 \(temporary\) while a restore from the Trash can still undo the move.</p>#', $html );
		$this->assertStringContainsString( '301 (permanent)', $html );
		$this->assertStringContainsString( '302 (temporary)', $html );
		$this->assertStringContainsString( 'name="_wpnonce" value="' . wp_create_nonce( Redirect_Edit::NONCE_SAVE . $this->id ) . '"', $html );
		$this->assertMatchesRegularExpression( '#<input type="submit" name="submit" id="submit" class="button button-primary" value="Save"\s*/> <a class="button" href="[^"]+">Cancel</a> <span id="delete-link"><a class="delete" href="[^"]*action=delete[^"]*" data-kiln-hierarchy-guard-confirm="Delete the redirect from /old-about/\? This can’t be undone.">Delete</a></span>#', $html, 'Core’s red delete link, which asks first.' );
	}

	public function test_the_view_of_a_url_target_says_where_it_points_and_its_code(): void {
		$this->ledger->set_target( 'page', 'old-about', $this->ids['about'], 'https://jobs.example.org/', 302 );
		$this->follow( Redirect_Edit::edit_url( $this->id ) );

		$html = $this->view();

		$this->assertStringContainsString( '<td><code>/old-about/</code></td>', $html, 'A URL target covers the exact old URL only.' );
		$this->assertStringContainsString( '<p id="kiln-hierarchy-guard-target-now">This redirect now points to <code>https://jobs.example.org/</code>.</p><input type="text" class="regular-text code" id="kiln-hierarchy-guard-target" name="target" value=""', $html );
		$this->assertMatchesRegularExpression( '#value="302"\s+checked=\'checked\'#', $html );
	}

	public function test_the_view_of_a_page_target_that_is_not_served_names_the_page_and_why(): void {
		wp_update_post(
			[
				'ID'          => $this->ids['about'],
				'post_status' => 'draft',
			]
		);
		$this->follow( Redirect_Edit::edit_url( $this->id ) );

		$this->assertStringContainsString( '<p id="kiln-hierarchy-guard-target-now">This redirect points to About, which isn’t published, so it isn’t served.</p>', $this->view(), 'A draft.' );

		wp_update_post(
			[
				'ID'          => $this->ids['about'],
				'post_status' => 'publish',
				'post_title'  => '<i>Lab</i> Co',
			]
		);
		wp_trash_post( $this->ids['about'] );

		$this->assertStringContainsString( '<p id="kiln-hierarchy-guard-target-now">This redirect points to &lt;i&gt;Lab&lt;/i&gt; Co, which isn’t published, so it isn’t served.</p>', $this->view(), 'In the Trash, its title escaped.' );

		wp_untrash_post( $this->ids['about'] );
		wp_update_post(
			[
				'ID'          => $this->ids['about'],
				'post_status' => 'publish',
			]
		);
		$this->assertStringContainsString( '<p id="kiln-hierarchy-guard-target-now">This redirect now points to <code>', $this->view(), 'Published again, it is served.' );
	}

	public function test_the_view_without_its_nonce_or_without_manage_options_is_refused(): void {
		$this->follow( Redirect_Edit::edit_url( $this->id ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( Redirect_Edit::NONCE_EDIT . Records::id( 0, 'page', 'old-about' ) );
		try {
			$this->edit->handle();
			$this->fail( 'Another record’s nonce must not open this one.' );
		} catch ( WPDieException $refused ) {
			unset( $refused );
		}

		// An editor with a nonce of their own for this record: only the capability check can refuse it.
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->follow( Redirect_Edit::edit_url( $this->id ) );
		$this->assertSame( 1, wp_verify_nonce( sanitize_key( wp_unslash( $_REQUEST['_wpnonce'] ?? '' ) ), Redirect_Edit::NONCE_EDIT . $this->id ), 'Precondition: the nonce is good.' );
		try {
			$this->edit->handle();
			$this->fail( 'An editor cannot open the Edit view.' );
		} catch ( WPDieException $refused ) {
			$this->assertSame( 'Sorry, you are not allowed to change redirects.', $refused->getMessage() );
		}
	}

	public function test_the_edit_link_of_a_record_deleted_since_says_it_no_longer_exists(): void {
		$this->follow( Redirect_Edit::edit_url( $this->id ) );
		$this->ledger->forget( $this->ids['about'], 'old-about' );

		$this->assertSame( admin_url( 'options-general.php?page=kiln-hierarchy-guard-redirects&settings-updated=true' ), $this->edit->handle() );

		$kept = get_transient( 'settings_errors' );
		$this->assertSame( 'This redirect no longer exists.', end( $kept )['message'] );
		$this->assertSame( 'error', end( $kept )['type'] );
		$this->assertSame( '', $this->view(), 'No Edit view prints.' );
	}

	public function test_a_refused_save_through_the_page_prints_the_form_again_with_why(): void {
		set_current_screen( 'settings_page_kiln-hierarchy-guard-redirects' );
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$page = new Settings_Page( new Providers(), $this->records );
		$this->submit( 'ftp://example.org/', '301' );

		$page->load_redirects();
		ob_start();
		$page->render_redirects();
		$html = (string) ob_get_clean();
		set_current_screen( 'front' );

		$this->assertSame( [ 'Enter a URL that starts with http:// or https://, or a path on this site that starts with /.' ], array_column( get_settings_errors( 'kiln_hierarchy_guard' ), 'message' ) );
		$this->assertStringContainsString( '<h2>Edit redirect</h2>', $html );
		$this->assertStringContainsString( '<span class="screen-reader-text" id="kiln-hierarchy-guard-target-error">Enter a URL that starts with http:// or https://, or a path on this site that starts with /.</span><input', $html, 'Why, without the notice’s Dismiss button.' );
		$this->assertStringContainsString( 'value="ftp://example.org/" dir="ltr" aria-describedby="kiln-hierarchy-guard-target-error kiln-hierarchy-guard-target-now kiln-hierarchy-guard-target-description" aria-invalid="true" autofocus>', $html, 'Marked invalid, described by why, and focused.' );
		$this->assertMatchesRegularExpression( '#value="301"\s+checked=\'checked\'#', $html );
		$this->assertStringNotContainsString( 'wp-list-table', $html );
		$this->assertNull( $this->ledger->target( 'page', 'old-about', $this->ids['about'] ) );
	}

	public function test_a_save_that_fails_to_store_says_why_without_calling_the_field_invalid(): void {
		set_current_screen( 'settings_page_kiln-hierarchy-guard-redirects' );
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$page = new Settings_Page( new Providers(), $this->records );
		$this->submit( get_permalink( $this->ids['history'] ), '301' );
		add_filter( 'kiln_hierarchy_guard_should_record', '__return_false' );

		$page->load_redirects();
		ob_start();
		$page->render_redirects();
		$html = (string) ob_get_clean();
		remove_filter( 'kiln_hierarchy_guard_should_record', '__return_false' );
		set_current_screen( 'front' );

		$this->assertSame( [ 'The redirect could not be saved.' ], array_column( get_settings_errors( 'kiln_hierarchy_guard' ), 'message' ) );
		$this->assertStringContainsString( '<span class="screen-reader-text" id="kiln-hierarchy-guard-target-error">The redirect could not be saved.</span><input', $html );
		$this->assertStringContainsString( 'dir="ltr" aria-describedby="kiln-hierarchy-guard-target-error kiln-hierarchy-guard-target-now kiln-hierarchy-guard-target-description" autofocus>', $html, 'What was entered is not at fault: described by why and focused, not marked invalid.' );
		$this->assertStringNotContainsString( 'aria-invalid', $html );
	}

	/**
	 * Codes posted with a new URL, and the code the record has after: one
	 * the form can't read keeps the code it had, 302.
	 *
	 * @return array<string,array{0:mixed,1:int}>
	 */
	public static function posted_codes(): array {
		return [
			'Automatic, as the form posts it' => [ '0', 0 ],
			'301, as the form posts it'       => [ '301', 301 ],
			'an array'                        => [ [ '301' ], 302 ],
			'301abc'                          => [ '301abc', 302 ],
			'minus 301'                       => [ '-301', 302 ],
			'307, not offered'                => [ '307', 302 ],
			'a space before 301'              => [ ' 301', 302 ],
			'empty'                           => [ '', 302 ],
			'missing'                         => [ null, 302 ],
		];
	}

	/**
	 * @dataProvider posted_codes
	 *
	 * @param mixed $posted Posted code, or null for none.
	 * @param int   $code   The code after.
	 */
	public function test_a_code_the_form_never_sends_keeps_the_code_the_record_has( $posted, int $code ): void {
		$this->ledger->set_target( 'page', 'old-about', $this->ids['about'], '', 302 );
		$this->submit( 'https://example.org/', '302' );
		unset( $_POST['code'], $_REQUEST['code'] );
		if ( null !== $posted ) {
			$_POST['code']    = $posted;
			$_REQUEST['code'] = $posted;
		}

		$this->assertStringContainsString( 'settings-updated=true', $this->edit->handle() );

		$this->assertSame(
			[
				'url'  => 'https://example.org/',
				'code' => $code,
			],
			$this->ledger->target( 'page', 'old-about', $this->ids['about'] )
		);
	}

	/**
	 * Requests to open the Edit view that its links never make. Each starts
	 * from the record's Edit link and changes one thing; a nonce named here
	 * is made for the ID sent, so only the record lookup can refuse it.
	 *
	 * @return array<string,array{0:array<string,mixed>,1:string|null,2:string}>
	 */
	public static function crafted_opens(): array {
		return [
			'EDIT in capitals'                    => [ [ 'action' => 'EDIT' ], null, 'view' ],
			'the record as an array'              => [ [ 'redirect' => [ 'x' ] ], null, 'refused' ],
			'an empty ID'                         => [ [ 'redirect' => '' ], null, 'refused' ],
			'an empty ID with its own nonce'      => [ [ 'redirect' => '' ], '', 'This redirect no longer exists.' ],
			'a leading zero with its own nonce'   => [ [ 'redirect' => '0{id}' ], '0{id}', 'This redirect no longer exists.' ],
			'a short hash with its own nonce'     => [ [ 'redirect' => '{holder}.abc' ], '{holder}.abc', 'This redirect no longer exists.' ],
			'a trailing new line'                 => [ [ 'redirect' => "{id}\n" ], "{id}\n", 'refused' ],
			'another record’s ID with this nonce' => [ [ 'redirect' => '0.' . str_repeat( 'a', 32 ) ], null, 'refused' ],
		];
	}

	/**
	 * @dataProvider crafted_opens
	 *
	 * @param array<string,mixed> $fields  Request fields that differ from the Edit link's.
	 * @param string|null         $nonce   The ID the nonce is made for, or null for the link's own.
	 * @param string              $outcome view, refused when the request dies, or the notice kept for the tab.
	 */
	public function test_an_open_the_links_never_make_shows_the_view_only_for_its_record( array $fields, ?string $nonce, string $outcome ): void {
		$fill = fn( $value ) => is_string( $value ) ? str_replace( [ '{id}', '{holder}' ], [ $this->id, (string) $this->ids['about'] ], $value ) : $value;
		$this->follow( Redirect_Edit::edit_url( $this->id ) );
		foreach ( $fields as $key => $value ) {
			$_GET[ $key ]     = $fill( $value );
			$_REQUEST[ $key ] = $fill( $value );
		}
		if ( null !== $nonce ) {
			$_REQUEST['_wpnonce'] = wp_create_nonce( Redirect_Edit::NONCE_EDIT . $fill( $nonce ) );
		}

		try {
			$next = $this->edit->handle();
			$said = null === $next ? ( str_contains( $this->view(), '<h2>Edit redirect</h2>' ) ? 'view' : 'nothing' ) : $this->said();
		} catch ( WPDieException $refused ) {
			$said = 'refused';
		}

		$this->assertSame( $outcome, $said );
	}

	/**
	 * Delete links its rows never make, and what each does to /old-about/.
	 *
	 * @return array<string,array{0:array<string,mixed>,1:string|null,2:string,3:bool}>
	 */
	public static function crafted_deletes(): array {
		return [
			'DELETE in capitals'                => [ [ 'action' => 'DELETE' ], null, 'The redirect from <code>/old-about/</code> was deleted.', false ],
			'a leading zero with its own nonce' => [ [ 'redirect' => '0{id}' ], '0{id}', 'This redirect no longer exists.', true ],
			'another record’s ID'               => [ [ 'redirect' => '0.' . str_repeat( 'a', 32 ) ], null, 'refused', true ],
		];
	}

	/**
	 * @dataProvider crafted_deletes
	 *
	 * @param array<string,mixed> $fields  Request fields that differ from the Delete link's.
	 * @param string|null         $nonce   The ID the nonce is made for, or null for the link's own.
	 * @param string              $outcome The notice kept for the tab, or refused when the request dies.
	 * @param bool                $kept    Whether the record is still there.
	 */
	public function test_a_delete_the_links_never_make_deletes_only_its_record( array $fields, ?string $nonce, string $outcome, bool $kept ): void {
		$fill = fn( $value ) => is_string( $value ) ? str_replace( '{id}', $this->id, $value ) : $value;
		$this->follow( Redirect_Edit::delete_url( $this->id ) );
		foreach ( $fields as $key => $value ) {
			$_GET[ $key ]     = $fill( $value );
			$_REQUEST[ $key ] = $fill( $value );
		}
		if ( null !== $nonce ) {
			$_REQUEST['_wpnonce'] = wp_create_nonce( Redirect_Edit::NONCE_DELETE . $fill( $nonce ) );
		}

		try {
			$this->edit->handle();
			$said = $this->said();
		} catch ( WPDieException $refused ) {
			$said = 'refused';
		}

		$this->assertSame( $outcome, $said );
		$this->assertSame( $kept ? [ 'old-about' ] : [], $this->ledger->paths_for( $this->ids['about'] ) );
	}

	public function test_saving_a_page_returns_to_the_tab_with_redirect_updated(): void {
		$this->submit( get_permalink( $this->ids['history'] ), '302' );

		$this->assertSame( admin_url( 'options-general.php?page=kiln-hierarchy-guard-redirects&settings-updated=true' ), $this->edit->handle() );

		$this->assertSame( [], $this->ledger->paths_for( $this->ids['about'] ) );
		$this->assertSame( [ 'old-about' ], $this->ledger->paths_for( $this->ids['history'] ) );
		$this->assertSame( 302, $this->ledger->target( 'page', 'old-about', $this->ids['history'] )['code'] );
		$kept = get_transient( 'settings_errors' );
		$this->assertSame( 'Redirect updated.', end( $kept )['message'] );
		$this->assertSame( 'success', end( $kept )['type'] );
	}

	public function test_saving_any_other_url_makes_a_url_target(): void {
		$this->submit( 'https://jobs.example.org/open?team=web%20design', '0' );

		$this->assertNotNull( $this->edit->handle() );

		$this->assertSame(
			[
				'url'  => 'https://jobs.example.org/open?team=web%20design',
				'code' => 0,
			],
			$this->ledger->target( 'page', 'old-about', $this->ids['about'] ),
			'Percent-encoding survives the save.'
		);
	}

	public function test_a_url_that_is_not_http_prints_the_form_again_with_why(): void {
		$this->submit( 'javascript:alert(1)', '302' );

		$this->assertNull( $this->edit->handle() );

		$this->assertSame( [ 'Enter a URL that starts with http:// or https://, or a path on this site that starts with /.' ], array_column( get_settings_errors( 'kiln_hierarchy_guard' ), 'message' ) );
		$this->assertNull( $this->ledger->target( 'page', 'old-about', $this->ids['about'] ), 'Nothing is saved.' );
		$html = $this->view();
		$this->assertStringContainsString( '<h2>Edit redirect</h2>', $html );
		$this->assertStringContainsString( 'value="javascript:alert(1)"', $html, 'What was entered, to correct.' );
		$this->assertMatchesRegularExpression( '#value="302"\s+checked=\'checked\'#', $html );
	}

	public function test_a_save_without_its_nonce_or_without_manage_options_saves_nothing(): void {
		$admin = get_current_user_id();
		$this->submit( 'https://example.org/', '302', wp_create_nonce( Redirect_Edit::NONCE_SAVE . Records::id( 0, 'page', 'x' ) ) );
		try {
			$this->edit->handle();
			$this->fail( 'Another record’s nonce must not save this one.' );
		} catch ( WPDieException $refused ) {
			unset( $refused );
		}
		$this->assertNull( $this->ledger->target( 'page', 'old-about', $this->ids['about'] ) );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->submit( 'https://example.org/', '302' );
		try {
			$this->edit->handle();
			$this->fail( 'An editor cannot point a redirect off the site.' );
		} catch ( WPDieException $refused ) {
			unset( $refused );
		}
		$this->assertNull( $this->ledger->target( 'page', 'old-about', $this->ids['about'] ) );

		wp_set_current_user( $admin );
		$this->submit( 'https://example.org/', '302' );
		$this->edit->handle();
		$this->assertSame(
			[
				'url'  => 'https://example.org/',
				'code' => 302,
			],
			$this->ledger->target( 'page', 'old-about', $this->ids['about'] ),
			'The same save, by an administrator with the form’s own nonce, is stored.'
		);
	}

	public function test_the_table_offers_edit_and_the_tab_prints_the_view_instead_of_the_table(): void {
		set_current_screen( 'settings_page_kiln-hierarchy-guard-redirects' );
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$page = new Settings_Page( new Providers(), $this->records );

		ob_start();
		$page->render_redirects();
		$list = (string) ob_get_clean();
		$this->assertStringContainsString( '<a href="' . esc_url( Redirect_Edit::edit_url( $this->id ) ) . '" aria-label="Edit the redirect from /old-about/">Edit</a>', $list );

		$this->follow( Redirect_Edit::edit_url( $this->id ) );
		ob_start();
		$page->render_redirects();
		$edit = (string) ob_get_clean();
		set_current_screen( 'front' );

		$this->assertStringContainsString( '<h2>Edit redirect</h2>', $edit );
		$this->assertStringNotContainsString( 'wp-list-table', $edit );
		$this->assertStringContainsString( 'nav-tab nav-tab-active" aria-current="page">Redirects</a>', $edit );
	}

	public function test_a_record_deleted_between_edit_and_save_is_not_written_back(): void {
		$this->submit( 'https://example.org/', '302' );
		$this->ledger->forget( $this->ids['about'], 'old-about' );

		$this->assertSame( admin_url( 'options-general.php?page=kiln-hierarchy-guard-redirects&settings-updated=true' ), $this->edit->handle() );

		$this->assertSame( [], $this->ledger->paths_for( $this->ids['about'] ) );
		$this->assertFalse( metadata_exists( 'post', $this->ids['about'], Ledger::target_key( 'page', 'old-about' ) ), 'No override without its record.' );
		$kept = get_transient( 'settings_errors' );
		$this->assertSame( 'This redirect no longer exists.', end( $kept )['message'] );
	}

	public function test_a_form_left_open_while_the_page_is_renamed_saves_the_code_and_keeps_the_page(): void {
		$this->ledger->record( $this->ids['history'], 'old-history' );
		$this->id = Records::id( $this->ids['history'], 'page', 'old-history' );
		$this->follow( Redirect_Edit::edit_url( $this->id ) );
		$this->assertStringContainsString( 'name="target" value=""', $this->view(), 'The form opens with the field empty.' );
		// In another tab, History is renamed, and a new page takes its old URL.
		wp_update_post(
			[
				'ID'        => $this->ids['history'],
				'post_name' => 'our-history',
			]
		);
		$this->page( 'history', $this->ids['about'] );

		// Only the code was changed.
		$this->submit( '', '301' );

		$this->assertSame( admin_url( 'options-general.php?page=kiln-hierarchy-guard-redirects&settings-updated=true' ), $this->edit->handle() );
		$this->assertSame( 'Redirect updated.', $this->said() );
		$this->assertSame( [ 'old-history' ], $this->ledger->paths_for( $this->ids['history'] ), 'Still on the renamed page.' );
		$this->assertSame(
			[
				'url'  => '',
				'code' => 301,
			],
			$this->ledger->target( 'page', 'old-history', $this->ids['history'] )
		);
	}

	/**
	 * Posts the Edit view's Save can receive that its form never sends, and
	 * what each does to /old-about/, held by About with a URL target and 302.
	 *
	 * @return array<string,array{0:array<string,mixed>,1:string,2:array{url:string,code:int}|null}>
	 */
	public static function crafted_posts(): array {
		$kept = [
			'url'  => 'https://jobs.example.org/',
			'code' => 302,
		];
		return [
			'the target as an array keeps where it points' => [
				[
					'target' => [ 'https://evil.example/' ],
					'code'   => '301',
				],
				'Redirect updated.',
				[
					'url'  => 'https://jobs.example.org/',
					'code' => 301,
				],
			],
			'the target slashed as WordPress adds slashes' => [
				[ 'target' => "https://careers.example.org/o'neil" ],
				'Redirect updated.',
				[
					'url'  => "https://careers.example.org/o'neil",
					'code' => 302,
				],
			],
			'the action in capitals'                       => [ [ 'action' => 'SAVE' ], 'Redirect updated.', $kept ],
			'the record as an array'                       => [ [ 'redirect' => [ 'x' ] ], 'refused', $kept ],
			'another record’s ID with this nonce'          => [ [ 'redirect' => '0.' . str_repeat( 'a', 32 ) ], 'refused', $kept ],
		];
	}

	/**
	 * @dataProvider crafted_posts
	 *
	 * @param array<string,mixed>              $fields  Fields that differ from the form's own, which keeps the target with 302.
	 * @param string                           $outcome The notice kept for the tab, or refused when the request dies.
	 * @param array{url:string,code:int}|null $target  The override after.
	 */
	public function test_a_save_the_form_never_sends_does_only_what_it_says( array $fields, string $outcome, ?array $target ): void {
		$this->ledger->set_target( 'page', 'old-about', $this->ids['about'], 'https://jobs.example.org/', 302 );
		$this->submit( '', '302' );
		foreach ( $fields as $key => $value ) {
			$_POST[ $key ]    = wp_slash( $value );
			$_REQUEST[ $key ] = wp_slash( $value );
		}

		try {
			$this->edit->handle();
			$said = $this->said();
		} catch ( WPDieException $refused ) {
			$said = 'refused';
		}

		$this->assertSame( $outcome, $said );
		$this->assertSame( [ 'old-about' ], $this->ledger->paths_for( $this->ids['about'] ) );
		$this->assertSame( $target, $this->ledger->target( 'page', 'old-about', $this->ids['about'] ) );
	}

	public function test_a_save_sent_twice_after_the_first_moved_the_record_says_it_no_longer_exists(): void {
		$this->submit( '/company/about/history/', '301' );
		$this->assertStringContainsString( 'settings-updated=true', $this->edit->handle() );
		delete_transient( 'settings_errors' );

		$this->submit( '/company/about/history/', '302' );
		$this->edit->handle();

		$this->assertSame( 'This redirect no longer exists.', $this->said() );
		$this->assertSame( [ 'old-about' ], $this->ledger->paths_for( $this->ids['history'] ) );
		$this->assertSame( 301, $this->ledger->target( 'page', 'old-about', $this->ids['history'] )['code'], 'The second save changed nothing.' );
	}

	public function test_a_top_level_entry_s_view_says_where_it_leads_and_keeps_it_when_left_empty(): void {
		$this->ledger->record_root( 'page', 'archive' );
		$this->id = Records::id( 0, 'page', 'archive' );
		$this->follow( Redirect_Edit::edit_url( $this->id ) );

		$html = $this->view();

		$this->assertStringContainsString( '<td><p id="kiln-hierarchy-guard-target-now">URLs under <code>/archive/</code> now go to the same page at the top level, for example <code>/archive/example/</code> to <code>/example/</code>.</p><input type="text" class="regular-text code" id="kiln-hierarchy-guard-target" name="target" value="" dir="ltr" aria-describedby="kiln-hierarchy-guard-target-now kiln-hierarchy-guard-target-description">', $html, 'The field starts empty, and is described by where it leads now too, with an example from its own old URL.' );
		$this->assertStringContainsString( 'id="kiln-hierarchy-guard-target-description"><p class="description">Leave this empty to keep sending them to the same page at the top level.</p><p class="description">Or enter a URL to send them somewhere else.</p><p class="description">If you enter a page on this site,', $html );
		$this->assertStringContainsString( '<tr><th scope="row">Old URL</th><td>The URLs under <code>/archive/</code></td></tr>', $html, 'Its old URL itself is a 404: only the URLs under it redirect.' );

		$this->submit( '', '302' );
		$this->assertStringContainsString( 'settings-updated=true', $this->edit->handle() );
		$this->assertSame( [ 'archive' ], Root_List::paths( 'page' ), 'Still top level.' );
		$this->assertSame( 302, $this->ledger->target( 'page', 'archive', 0 )['code'] );
	}

	public function test_a_top_level_entry_of_a_type_with_a_prefix_gives_an_example_under_that_prefix(): void {
		register_post_type(
			'hg_docs',
			[
				'public'       => true,
				'hierarchical' => true,
				'rewrite'      => [ 'slug' => 'docs' ],
			]
		);
		Post_Types::reset();
		try {
			$this->ledger->record_root( 'hg_docs', 'archive' );
			$this->id = Records::id( 0, 'hg_docs', 'archive' );
			$this->follow( Redirect_Edit::edit_url( $this->id ) );

			$html = $this->view();
		} finally {
			unregister_post_type( 'hg_docs' );
			Post_Types::reset();
		}

		$this->assertStringContainsString( '<p id="kiln-hierarchy-guard-target-now">URLs under <code>/docs/archive/</code> now go to the same page at the top level, for example <code>/docs/archive/example/</code> to <code>/docs/example/</code>.</p>', $html );
	}

	public function test_the_edit_view_keeps_the_list_s_search_filter_and_page_through_save_cancel_and_delete(): void {
		$list = [
			's'                         => 'old about',
			'kiln_hierarchy_guard_type' => 'page',
			'paged'                     => '2',
		];
		foreach ( $list as $key => $value ) {
			$_GET[ $key ]     = $value;
			$_REQUEST[ $key ] = $value;
		}
		$back = admin_url( 'options-general.php?page=kiln-hierarchy-guard-redirects&s=old%20about&kiln_hierarchy_guard_type=page&paged=2' );
		$this->assertStringContainsString( '&s=old+about&kiln_hierarchy_guard_type=page&paged=2', WP_HTML_Decoder::decode_attribute( Redirect_Edit::edit_url( $this->id ) ), 'The row’s Edit link.' );
		$this->follow( Redirect_Edit::edit_url( $this->id ) );

		$html = $this->view();
		set_current_screen( 'settings_page_kiln-hierarchy-guard-redirects' );
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		ob_start();
		( new Settings_Page( new Providers(), $this->records ) )->render_redirects();
		$page = (string) ob_get_clean();
		set_current_screen( 'front' );
		$this->assertStringContainsString( '<h2>Edit redirect</h2>', $page );
		$this->assertStringNotContainsString( 'class="subtitle"', $page, 'The search heading belongs to the list, not the Edit view.' );
		$this->assertStringContainsString( '<h1>Hierarchy Guard</h1>', $page );

		$this->assertStringContainsString( '<input type="hidden" name="s" value="old about"><input type="hidden" name="kiln_hierarchy_guard_type" value="page"><input type="hidden" name="paged" value="2">', $html, 'Save posts them back.' );
		$this->assertStringContainsString( '<a class="button" href="' . esc_url( $back ) . '">Cancel</a>', $html );
		$this->assertStringContainsString( '<a class="delete" href="' . esc_url( Redirect_Edit::delete_url( $this->id ) ) . '"', $html );
		$this->assertStringContainsString( 's=old+about', Redirect_Edit::delete_url( $this->id ) );

		foreach ( [ 'action', 'redirect', '_wpnonce' ] as $key ) {
			unset( $_GET[ $key ] );
		}
		$this->submit( 'https://example.org/', '302' );
		foreach ( $list as $key => $value ) {
			$_POST[ $key ]    = $value;
			$_REQUEST[ $key ] = $value;
		}
		$this->assertSame( $back . '&settings-updated=true', $this->edit->handle(), 'Save returns to the same list.' );
	}

	public function test_the_edit_form_s_own_hidden_fields_save_it(): void {
		$link = Redirect_Edit::edit_url( $this->id );
		$this->follow( $link );
		$html = $this->view();
		// The link's arguments go: only what the form sends is read.
		wp_parse_str( (string) wp_parse_url( html_entity_decode( $link ), PHP_URL_QUERY ), $sent );
		foreach ( array_keys( $sent ) as $key ) {
			unset( $_GET[ $key ], $_REQUEST[ $key ] );
		}
		$doc = new \DOMDocument();
		libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="utf-8"?>' . $html );
		libxml_clear_errors();

		// Posted as a browser posts the form: its hidden fields as printed, whatever they are named.
		foreach ( ( new \DOMXPath( $doc ) )->query( '//form//input[@type="hidden"]' ) as $input ) {
			$_POST[ $input->getAttribute( 'name' ) ]    = $input->getAttribute( 'value' );
			$_REQUEST[ $input->getAttribute( 'name' ) ] = $input->getAttribute( 'value' );
		}
		$_POST['target']    = 'https://example.org/';
		$_REQUEST['target'] = 'https://example.org/';

		$this->assertStringContainsString( 'settings-updated=true', (string) $this->edit->handle() );
		$this->assertSame( 'https://example.org/', $this->ledger->target( 'page', 'old-about', $this->ids['about'] )['url'] );
		unset( $_POST['_wp_http_referer'], $_REQUEST['_wp_http_referer'] );
	}

	public function test_a_path_entered_is_saved_as_the_url_on_this_site(): void {
		$this->submit( '/company/about/history/', '0' );

		$this->assertStringContainsString( 'settings-updated=true', $this->edit->handle() );

		$this->assertSame( [ 'old-about' ], $this->ledger->paths_for( $this->ids['history'] ), 'The path of a page moves the record onto it.' );
	}

	/**
	 * Targets the tests save or refuse, and others a form may send. {home}
	 * stands for the home URL, {slug} for that page's permalink.
	 *
	 * @return array<string,array{string}>
	 */
	public static function typed_targets(): array {
		$targets = [
			'https://example.org/',
			'https://jobs.example.org/',
			'https://jobs.example.org/open?team=web%20design',
			' https://jobs.example.org/open?team=web ',
			' HTTPS://jobs.example.org/a b ',
			"https://careers.example.org/o'neil",
			'https://example.org/old-about/',
			'https://example.org/?a=1&b=2#f',
			'https://example.org/café/',
			'https://example.org/a[1]/',
			'{history}',
			'{team}?ref=menu',
			'{company}#contact',
			'{home}/company/about/history',
			'{home}/café/',
			'{home}/caf%C3%A9/',
			'/company/about/history/',
			'/careers/?team=web',
			'/elsewhere/',
			'/café/',
			'/CAF%C3%A9/',
			'/a b/',
			'/old-about/',
			'{home}/old-about/',
			'ftp://example.org/',
			'javascript:alert(1)',
			'mailto:jobs@example.org',
			'example.org/x',
			'//evil.example/x',
			'?team=web',
			'https://',
			'',
			'  ',
		];
		return array_combine( $targets, array_map( static fn( string $target ): array => [ $target ], $targets ) );
	}

	/**
	 * @dataProvider typed_targets
	 *
	 * @param string $typed Target as typed.
	 */
	public function test_a_target_saved_through_the_form_is_saved_or_refused_as_records_takes_it_as_typed( string $typed ): void {
		$typed = str_replace( '{home}', untrailingslashit( home_url() ), $typed );
		$typed = (string) preg_replace_callback( '/\{(\w+)\}/', fn( array $m ): string => (string) get_permalink( $this->ids[ $m[1] ] ), $typed );
		$this->ledger->record( $this->ids['about'], 'old-direct' );
		$this->ledger->record( $this->ids['about'], 'old-form' );
		$direct = $this->records->save( Records::id( $this->ids['about'], 'page', 'old-direct' ), $typed, 302 );

		$this->id = Records::id( $this->ids['about'], 'page', 'old-form' );
		$this->submit( $typed, '302' );
		$form = null === $this->edit->handle() ? array_column( get_settings_errors( Settings::GROUP ), 'code' ) : [];

		$this->assertSame( is_wp_error( $direct ) ? [ $direct->get_error_code() ] : [], $form, 'Refused alike.' );
		$this->assertSame( $this->ledger->find( 'page', 'old-direct' ), $this->ledger->find( 'page', 'old-form' ), 'Held by the same page.' );
		$this->assertSame( $this->ledger->target( 'page', 'old-direct', (int) $this->ledger->find( 'page', 'old-direct' ) ), $this->ledger->target( 'page', 'old-form', (int) $this->ledger->find( 'page', 'old-form' ) ), 'Stored byte for byte alike.' );
	}

	/**
	 * Targets with tags, control characters or a < that opens no tag, and
	 * what is stored, or shown again when the save is refused.
	 *
	 * @return array<string,array{string,string|null,string|null}>
	 */
	public static function marked_up_targets(): array {
		return [
			'a script in a URL'              => [ 'https://example.org/<script>alert(1)</script>x', 'https://example.org/x', null ],
			'a tag in a path'                => [ '/careers/<b>web</b>/', '/careers/web/', null ],
			'a control character in a URL'   => [ "https://example.org/a\x01b\x7F/", 'https://example.org/ab/', null ],
			'a tag in a URL refused'         => [ 'ftp://<b>example.org</b>/', null, 'ftp://example.org/' ],
			'a control character refused'    => [ "javascript:\x01alert(1)", null, 'javascript:alert(1)' ],
			'tags alone are refused'         => [ '<b></b>', null, '' ],
			'a script alone is refused'      => [ '<script>alert(1)</script>', null, '' ],
			'control characters are refused' => [ "\x01\x02", null, '' ],
			'a stray < in a URL is refused'  => [ 'https://example.org/search?q=a<b', null, 'https://example.org/search?q=a&lt;b' ],
			'a < before a space is refused'  => [ '/careers/a < b/', null, '/careers/a &lt; b/' ],
			'a stray < after a tag'          => [ '/careers/<b>web</b>?q=1<2', null, '/careers/web?q=1&lt;2' ],
			'an encoded < is kept as typed'  => [ 'https://example.org/search?q=a%3Cb', 'https://example.org/search?q=a%3Cb', null ],
			'a tag with a double quote'      => [ '/a<b"c>d/e', null, '/a' ],
			'a tag with a single quote'      => [ "/a<b'c>d/e", null, '/a' ],
			'a processing instruction'       => [ '/a<?b>c/e', null, '/a' ],
			'a comment that never closes'    => [ '/a<!--b>c/e', null, '/a' ],
			'an entity < is kept as typed'   => [ 'https://example.org/search?q=a&lt;b', 'https://example.org/search?q=a&lt;b', null ],
		];
	}

	/**
	 * @dataProvider marked_up_targets
	 *
	 * @param string      $typed  Target as typed.
	 * @param string|null $stored The URL stored, or null when the save is refused.
	 * @param string|null $shown  What the field shows again when it is refused.
	 */
	public function test_a_target_s_tags_and_control_characters_are_dropped_before_it_is_stored_or_shown( string $typed, ?string $stored, ?string $shown ): void {
		$this->submit( $typed, '302' );

		$back = $this->edit->handle();

		if ( null !== $stored ) {
			$this->assertNotNull( $back );
			$this->assertSame( str_starts_with( $stored, '/' ) ? untrailingslashit( home_url() ) . $stored : $stored, Records::target_url( $this->records->find( $this->id ) ?? [] ) );
			return;
		}
		$this->assertNull( $back, 'Refused, not kept as an empty field would be.' );
		$this->assertSame( [ Records::ERROR_NOT_HTTP ], array_column( get_settings_errors( Settings::GROUP ), 'code' ) );
		$this->assertNull( $this->ledger->target( 'page', 'old-about', $this->ids['about'] ), 'Nothing is saved.' );
		$this->assertStringContainsString( 'name="target" value="' . esc_attr( (string) $shown ) . '" dir="ltr"', $this->view() );
	}

	public function test_the_edit_view_is_named_in_the_browser_title(): void {
		set_current_screen( 'settings_page_kiln-hierarchy-guard-redirects' );
		$page = new Settings_Page( new Providers(), $this->records );
		$this->follow( Redirect_Edit::edit_url( $this->id ) );

		$page->load_redirects();

		$this->assertSame( 'Edit redirect ‹ Hierarchy Guard ‹ Site — WordPress', $page->admin_title( 'Hierarchy Guard ‹ Site — WordPress' ) );
		remove_filter( 'admin_title', [ $page, 'admin_title' ] );
		set_current_screen( 'front' );
	}
}
