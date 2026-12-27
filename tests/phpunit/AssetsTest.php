<?php
/**
 * Tests for the scripts and their settings.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Admin\Assets;
use KilnHierarchyGuard\Admin\Settings_Page;
use KilnHierarchyGuard\Admin\Tree_View;
use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Redirects\Providers;
use KilnHierarchyGuard\Redirects\Records;
use KilnHierarchyGuard\Settings;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Admin\Assets
 */
final class AssetsTest extends WP_UnitTestCase {

	private string $dir;

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings::OPTION );
		Post_Types::reset();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->dir = get_temp_dir() . 'kiln-hierarchy-guard-assets-' . wp_generate_password( 6, false );
		wp_mkdir_p( $this->dir . '/build' );
	}

	public function tear_down(): void {
		foreach ( (array) glob( $this->dir . '/build/*' ) as $file ) {
			unlink( (string) $file );
		}
		rmdir( $this->dir . '/build' );
		rmdir( $this->dir );
		foreach ( [ 'list-table', 'tree', 'redirects', 'editor' ] as $bundle ) {
			wp_dequeue_script( 'kiln-hierarchy-guard-' . $bundle );
			wp_deregister_script( 'kiln-hierarchy-guard-' . $bundle );
		}
		foreach ( [ 'list-table', 'editor' ] as $bundle ) {
			wp_dequeue_style( 'kiln-hierarchy-guard-' . $bundle );
			wp_deregister_style( 'kiln-hierarchy-guard-' . $bundle );
		}
		wp_dequeue_style( 'wp-components' );
		set_current_screen( 'front' );
		// Remove the admin pages, so that each test adds the ones it needs.
		$screen = new \ReflectionProperty( Settings_Page::class, 'redirects_screen' );
		Harness::open( $screen );
		$screen->setValue( null, '' );
		unset( $GLOBALS['admin_page_hooks']['options-general.php'], $GLOBALS['submenu']['options-general.php'], $GLOBALS['_parent_pages'], $GLOBALS['_registered_pages'] );
		parent::tear_down();
	}

	/**
	 * Adds the plugin's pages below a parent menu. Core derives the screen ID from
	 * the menu's name.
	 *
	 * @param string $menu Name of the parent menu, such as settings.
	 */
	private function add_page( string $menu ): void {
		$GLOBALS['admin_page_hooks']['options-general.php'] = $menu;
		( new Settings_Page( new Providers(), new Records( new Ledger() ) ) )->add_pages();
	}

	/**
	 * Creates an empty script and its asset file.
	 *
	 * @param string   $name Bundle name.
	 * @param string[] $deps Dependencies.
	 */
	private function build( string $name, array $deps ): void {
		$list = implode( ', ', array_map( static fn( string $dep ): string => "'" . $dep . "'", $deps ) );
		file_put_contents( $this->dir . '/build/' . $name . '.asset.php', "<?php return array( 'dependencies' => array( {$list} ), 'version' => 'abc123' );" );
		file_put_contents( $this->dir . '/build/' . $name . '.js', '' );
	}

	public function test_a_bundle_that_was_never_built_is_skipped(): void {
		$this->assertFalse( ( new Assets( new Providers(), $this->dir ) )->enqueue( 'list-table' ) );
		$this->assertFalse( wp_script_is( 'kiln-hierarchy-guard-list-table', 'enqueued' ) );
	}

	public function test_a_built_bundle_is_enqueued_with_its_dependencies_and_settings(): void {
		$this->build( 'list-table', [ 'wp-api-fetch', 'wp-components', 'wp-element', 'wp-i18n' ] );

		$this->assertTrue( ( new Assets( new Providers(), $this->dir ) )->enqueue( 'list-table' ) );

		$script = wp_scripts()->registered['kiln-hierarchy-guard-list-table'];
		$this->assertSame( [ 'wp-api-fetch', 'wp-components', 'wp-element', 'wp-i18n' ], $script->deps );
		$this->assertSame( 'abc123', $script->ver );
		$this->assertStringContainsString( 'window.kilnHierarchyGuard = {', implode( '', (array) $script->extra['before'] ) );
		$this->assertSame( 'kiln-hierarchy-guard', $script->textdomain );
		$this->assertTrue( wp_style_is( 'wp-components', 'enqueued' ), 'Components need their styles.' );
	}

	public function test_a_provider_name_with_markup_leaves_none_in_the_settings_script(): void {
		$this->build( 'list-table', [] );
		add_filter(
			'kiln_hierarchy_guard_redirect_providers',
			static fn(): array => [
				'other' => [
					'name'   => 'Me & <!--<script>',
					'active' => true,
					'url'    => 'https://example.org/wp-admin/',
					'csv'    => 'generic',
				],
			]
		);

		( new Assets( new Providers(), $this->dir ) )->enqueue( 'list-table' );

		$script = implode( '', (array) wp_scripts()->registered['kiln-hierarchy-guard-list-table']->extra['before'] );
		$this->assertStringNotContainsString( '<', $script );
		$this->assertStringContainsString( 'Me &', $script, 'Precondition: the name is among the settings.' );
	}

	public function test_the_editor_bundle_loads_in_the_block_editor_of_a_supported_type_and_in_the_site_editor(): void {
		$this->build( 'editor', [] );
		$assets = new Assets( new Providers(), $this->dir );

		set_current_screen( 'post' );
		$assets->enqueue_editor();
		$this->assertFalse( wp_script_is( 'kiln-hierarchy-guard-editor', 'enqueued' ), 'Posts are not hierarchical.' );

		set_current_screen( 'site-editor' );
		$assets->enqueue_editor();
		$this->assertTrue( wp_script_is( 'kiln-hierarchy-guard-editor', 'enqueued' ), 'The Site Editor’s Pages screen edits pages: the panel checks the type it edits.' );
		wp_dequeue_script( 'kiln-hierarchy-guard-editor' );

		set_current_screen( 'page' );
		$assets->enqueue_editor();
		$this->assertTrue( wp_script_is( 'kiln-hierarchy-guard-editor', 'enqueued' ) );
	}

	public function test_a_bundle_s_right_to_left_stylesheet_replaces_it_right_to_left(): void {
		$assets = new Assets( new Providers(), $this->dir );
		foreach ( [ 'list-table', 'editor' ] as $bundle ) {
			$this->build( $bundle, [] );
			file_put_contents( $this->dir . '/build/' . $bundle . '.css', '' );
			file_put_contents( $this->dir . '/build/' . $bundle . '-rtl.css', '' );

			$assets->enqueue( $bundle );

			$this->assertSame( 'replace', wp_styles()->get_data( 'kiln-hierarchy-guard-' . $bundle, 'rtl' ), "{$bundle}-rtl.css loads in its place right to left." );
		}
	}

	public function test_a_stylesheet_without_a_right_to_left_build_is_left_alone(): void {
		$this->build( 'list-table', [] );
		file_put_contents( $this->dir . '/build/list-table.css', '' );

		( new Assets( new Providers(), $this->dir ) )->enqueue( 'list-table' );

		$this->assertFalse( wp_styles()->get_data( 'kiln-hierarchy-guard-list-table', 'rtl' ) );
	}

	public function test_the_scripts_read_whether_the_screen_s_type_is_served_and_whether_urls_change(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->set_permalink_structure( '/%postname%/' );
		set_current_screen( 'edit-page' );

		$config = ( new Assets( new Providers(), $this->dir ) )->config();
		$this->assertTrue( $config['served'] );
		$this->assertTrue( $config['urlsChange'] );

		set_current_screen( 'front' );
		$this->assertFalse( ( new Assets( new Providers(), $this->dir ) )->config()['served'], 'A screen of no type.' );

		set_current_screen( 'edit-page' );
		$this->set_permalink_structure( '' );
		$config = ( new Assets( new Providers(), $this->dir ) )->config();
		$this->assertFalse( $config['served'] );
		$this->assertFalse( $config['urlsChange'] );
		delete_option( Settings::OPTION );
	}

	public function test_the_settings_every_bundle_reads(): void {
		$config = ( new Assets( new Providers(), $this->dir ) )->config();

		$this->assertSame( 'kiln-hierarchy-guard/v1', $config['namespace'] );
		$this->assertFalse( $config['served'] );
		$this->assertTrue( $config['recorded'] );
		$this->assertFalse( $config['hasSubpages'], 'No page is being edited.' );
		$this->assertFalse( $config['urlsChange'], 'This test site has plain permalinks.' );
		$this->assertNull( $config['provider'] );
		$this->assertSame( admin_url( 'options-general.php?page=kiln-hierarchy-guard-redirects' ), $config['setupUrl'], 'This test site has plain permalinks and built-in redirects off: the Redirects tab names both.' );
		$this->assertSame( admin_url( 'options-general.php?page=kiln-hierarchy-guard#kiln-hierarchy-guard-trash-policy' ), $config['policyUrl'] );
		$this->assertSame( Settings::POLICY_REPARENT, $config['policy'] );
		$this->assertSame( [ 'reparent', 'trash_children', 'keep' ], array_keys( $config['policyCopy'] ), 'The trash dialog’s options, in order.' );
		$this->assertSame(
			[
				'label'       => 'Leave subpages where they are',
				'description' => '',
			],
			$config['policyCopy']['keep'],
			'Their labels and descriptions, as the Settings tab shows them: none about URLs under plain permalinks.'
		);
		$this->assertContains( 'page', $config['postTypes'] );
		$this->assertSame( 1000, $config['cap'] );
		$this->assertSame( 'en-US', $config['locale'] );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$editor = ( new Assets( new Providers(), $this->dir ) )->config();
		$this->assertSame( '', $editor['setupUrl'], 'Only users who can change the setting get the link.' );
		$this->assertSame( '', $editor['policyUrl'] );
	}

	public function test_under_only_warn_the_scripts_read_keep_and_links_to_visible_settings(): void {
		update_option(
			Settings::OPTION,
			[
				'mode'         => 'warn',
				'trash_policy' => 'trash_children',
			]
		);
		$this->set_permalink_structure( '/%postname%/' );
		$filter = static fn(): string => Settings::POLICY_REPARENT;
		add_filter( 'kiln_hierarchy_guard_default_trash_policy', $filter );

		$config = ( new Assets( new Providers(), $this->dir ) )->config();
		remove_filter( 'kiln_hierarchy_guard_default_trash_policy', $filter );
		$this->set_permalink_structure( '' );
		delete_option( Settings::OPTION );

		$this->assertSame( Settings::POLICY_KEEP, $config['policy'] );
		$this->assertFalse( $config['recorded'] );
		$this->assertSame( admin_url( 'options-general.php?page=kiln-hierarchy-guard#kiln-hierarchy-guard-mode' ), $config['policyUrl'], 'The trash row is hidden.' );
		$this->assertSame( '', $config['setupUrl'], 'Nothing to set up.' );
	}

	public function test_the_block_editor_reads_whether_the_page_has_subpages(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$parent = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$child  = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_parent' => $parent,
			]
		);
		$assets = new Assets( new Providers(), $this->dir );
		$has    = static function ( int $post_id, bool $block_editor = true ) use ( $assets ): bool {
			$GLOBALS['post'] = get_post( $post_id );
			set_current_screen( 'page' );
			get_current_screen()->is_block_editor( $block_editor );
			return $assets->config()['hasSubpages'];
		};

		$this->assertTrue( $has( $parent ) );
		$this->assertFalse( $has( $child ) );
		$this->assertFalse( $has( $parent, false ), 'The classic editor doesn’t need it.' );
		$this->assertFalse( Harness::while_failing( static fn( string $query ): bool => str_contains( $query, 'post_parent = ' . $parent ), static fn(): bool => $has( $parent ) ), 'The query failed.' );

		$cannot = static fn( array $caps, string $cap ): array => 'delete_post' === $cap ? [ 'do_not_allow' ] : $caps;
		add_filter( 'map_meta_cap', $cannot, 10, 2 );
		$this->assertFalse( $has( $parent ), 'The user can’t trash the page.' );
		remove_filter( 'map_meta_cap', $cannot );

		wp_trash_post( $child );
		$this->assertFalse( $has( $parent ), 'Its only subpage is in the Trash.' );

		$GLOBALS['post'] = get_post( $parent );
		set_current_screen( 'edit-page' );
		$this->assertFalse( $assets->config()['hasSubpages'], 'Not an editor.' );
		unset( $GLOBALS['post'] );
	}

	public function test_the_list_screen_gets_the_list_table_bundle_only_when_it_asks(): void {
		$this->build( 'list-table', [] );
		set_current_screen( 'edit-page' );
		$assets = new Assets( new Providers(), $this->dir );

		$assets->enqueue_list_table();
		$this->assertFalse( wp_script_is( 'kiln-hierarchy-guard-list-table', 'enqueued' ), 'Nothing on the screen needs it.' );

		$assets->want_list_table();
		$assets->enqueue_list_table();
		$this->assertTrue( wp_script_is( 'kiln-hierarchy-guard-list-table', 'enqueued' ) );
		$deps = wp_scripts()->registered['kiln-hierarchy-guard-list-table']->deps;
		$this->assertContains( 'jquery', $deps );
		$this->assertContains( 'inline-edit-post', $deps, 'It wraps Quick Edit, so Quick Edit loads first.' );
	}

	public function test_only_the_tree_view_gets_the_tree_s_bundle_after_the_list_s(): void {
		$this->build( 'list-table', [] );
		$this->build( 'tree', [ 'wp-a11y' ] );
		set_current_screen( 'edit-page' );
		$assets = new Assets( new Providers(), $this->dir );
		$assets->want_list_table();

		$assets->enqueue_list_table();
		$this->assertFalse( wp_script_is( 'kiln-hierarchy-guard-tree', 'enqueued' ), 'The flat list never runs the tree.' );

		$assets->want_tree();
		$assets->enqueue_list_table();
		$this->assertTrue( wp_script_is( 'kiln-hierarchy-guard-tree', 'enqueued' ) );
		$this->assertSame( [ 'wp-a11y', 'kiln-hierarchy-guard-list-table', 'wp-i18n' ], wp_scripts()->registered['kiln-hierarchy-guard-tree']->deps, 'Its own, from its asset file; the list’s, whose settings it reads and whose trash dialog it uses; and wp-i18n, which core adds for its translations.' );
		$this->assertSame( 'kiln-hierarchy-guard', wp_scripts()->registered['kiln-hierarchy-guard-tree']->textdomain );
		$this->assertFalse( wp_scripts()->get_data( 'kiln-hierarchy-guard-tree', 'before' ), 'The settings print once, with the list’s bundle.' );
	}

	public function test_the_tree_view_asks_for_the_tree_s_bundle(): void {
		global $wp_filter;
		$found = false;
		foreach ( $wp_filter['kiln_hierarchy_guard_tree_script']->callbacks[10] ?? [] as $callback ) {
			$found = $found || ( is_array( $callback['function'] ) && $callback['function'][0] instanceof Assets && 'want_tree' === $callback['function'][1] );
		}
		$this->assertTrue( $found );

		$pagenow = $GLOBALS['pagenow'] ?? '';
		set_current_screen( 'edit-page' );
		$GLOBALS['pagenow'] = 'edit.php';
		$_GET               = [
			'post_type'          => 'page',
			Tree_View::QUERY_VAR => Tree_View::VIEW,
		];
		$tree               = new Tree_View();
		$tree->filter_request( Harness::list_vars() );
		ob_start();
		$tree->controls( 'page' );
		ob_end_clean();
		$_GET               = [];
		$GLOBALS['pagenow'] = $pagenow;
		$this->assertSame( 1, did_action( 'kiln_hierarchy_guard_tree_script' ) );
	}

	public function test_an_unsupported_screen_gets_nothing(): void {
		$this->build( 'list-table', [] );
		set_current_screen( 'edit-post' );
		$assets = new Assets( new Providers(), $this->dir );

		$assets->want_list_table();
		$assets->enqueue_list_table();

		$this->assertFalse( wp_script_is( 'kiln-hierarchy-guard-list-table', 'enqueued' ) );
	}

	public function test_the_plugin_listens_for_the_list_screen_s_request(): void {
		global $wp_filter;
		$found = false;
		foreach ( $wp_filter['kiln_hierarchy_guard_list_script']->callbacks[10] ?? [] as $callback ) {
			$found = $found || ( is_array( $callback['function'] ) && $callback['function'][0] instanceof Assets );
		}

		$this->assertTrue( $found );
	}

	public function test_the_list_s_stylesheet_loads_in_the_head_of_every_list_screen_and_its_script_in_the_footer(): void {
		$this->build( 'list-table', [] );
		file_put_contents( $this->dir . '/build/list-table.css', '' );
		set_current_screen( 'edit-page' );
		$assets = new Assets( new Providers(), $this->dir );

		$assets->enqueue_admin( 'edit.php' );

		$this->assertTrue( wp_style_is( 'kiln-hierarchy-guard-list-table', 'enqueued' ), 'The column’s width and the tree’s indents are there as the rows paint.' );
		$this->assertSame( 'abc123', wp_styles()->registered['kiln-hierarchy-guard-list-table']->ver );
		$this->assertFalse( wp_script_is( 'kiln-hierarchy-guard-list-table', 'enqueued' ), 'The script still waits for the footer.' );
	}

	public function test_the_redirects_tab_gets_the_bundle_that_asks_before_a_delete(): void {
		$this->build( 'redirects', [ 'wp-dom-ready' ] );
		$assets = new Assets( new Providers(), $this->dir );
		$this->add_page( 'settings' );

		$assets->enqueue_admin( 'settings_page_kiln-hierarchy-guard' );
		$this->assertFalse( wp_script_is( 'kiln-hierarchy-guard-redirects', 'enqueued' ), 'Not on the Settings tab.' );

		$assets->enqueue_admin( 'settings_page_kiln-hierarchy-guard-redirects' );
		$this->assertTrue( wp_script_is( 'kiln-hierarchy-guard-redirects', 'enqueued' ) );
		$script = wp_scripts()->registered['kiln-hierarchy-guard-redirects'];
		$this->assertStringNotContainsString( 'window.kilnHierarchyGuard', implode( '', (array) ( $script->extra['before'] ?? [] ) ), 'It reads only the questions the page prints: no settings, and no REST nonce.' );
		$this->assertEmpty( $script->textdomain ?? '', 'It has no strings of its own.' );

		wp_dequeue_script( 'kiln-hierarchy-guard-redirects' );
		$assets->enqueue_admin( 'options-general.php' );
		$this->assertFalse( wp_script_is( 'kiln-hierarchy-guard-redirects', 'enqueued' ), 'Not on another settings page.' );
	}

	public function test_the_redirects_tab_s_bundle_loads_on_the_screen_core_gave_the_page(): void {
		$this->build( 'redirects', [ 'wp-dom-ready' ] );
		$assets = new Assets( new Providers(), $this->dir );
		// Under another menu the page has a different screen ID.
		$this->add_page( 'tools' );

		$assets->enqueue_admin( 'settings_page_kiln-hierarchy-guard-redirects' );
		$this->assertFalse( wp_script_is( 'kiln-hierarchy-guard-redirects', 'enqueued' ), 'Not a screen the page has.' );

		$assets->enqueue_admin( 'tools_page_kiln-hierarchy-guard-redirects' );
		$this->assertTrue( wp_script_is( 'kiln-hierarchy-guard-redirects', 'enqueued' ), 'The page’s own screen asks before a Delete.' );
	}
}
