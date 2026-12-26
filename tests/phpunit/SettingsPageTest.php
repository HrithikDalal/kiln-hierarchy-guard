<?php
/**
 * Tests for the settings page.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Admin\Settings_Page;
use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Redirects\Providers;
use KilnHierarchyGuard\Redirects\Records;
use KilnHierarchyGuard\Settings;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Admin\Settings_Page
 * @covers \KilnHierarchyGuard\Settings::register_option
 */
final class SettingsPageTest extends WP_UnitTestCase {

	private Settings_Page $page;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/template.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		delete_option( Settings::OPTION );
		Post_Types::reset();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->page = new Settings_Page( new Providers(), new Records( new Ledger() ) );
	}

	public function tear_down(): void {
		// Remove the menu items and fields that add_pages() and add_fields() add to core's globals.
		unset( $GLOBALS['wp_settings_sections'][ Settings_Page::SLUG ], $GLOBALS['wp_settings_fields'][ Settings_Page::SLUG ], $GLOBALS['submenu']['options-general.php'], $GLOBALS['_registered_pages'], $GLOBALS['_parent_pages'], $GLOBALS['admin_page_hooks']['options-general.php'] );
		// Reset the screen that add_pages() stores.
		$screen = new \ReflectionProperty( Settings_Page::class, 'redirects_screen' );
		Harness::open( $screen );
		$screen->setValue( null, '' );
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	/**
	 * Checks whether a hook has a matching callback. Core has callbacks on the same
	 * hooks, so has_action() isn't enough.
	 *
	 * @param string   $hook     Hook name.
	 * @param callable $matches  Checks a callback: fn( mixed $callback ): bool.
	 * @param int|null $priority Priority, or null for any.
	 * @return bool
	 */
	private function hooked( string $hook, callable $matches, ?int $priority = 10 ): bool {
		global $wp_filter;
		$all = isset( $wp_filter[ $hook ] ) ? $wp_filter[ $hook ]->callbacks : [];
		foreach ( null === $priority ? $all : [ $all[ $priority ] ?? [] ] as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( $matches( $callback['function'] ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Checks whether a Settings_Page method is hooked at priority 10.
	 *
	 * @param string $hook   Hook name.
	 * @param string $method Method name.
	 * @return bool
	 */
	private function page_on( string $hook, string $method ): bool {
		return $this->hooked( $hook, static fn( $callback ): bool => is_array( $callback ) && $callback[0] instanceof Settings_Page && $method === $callback[1] );
	}

	public function test_the_plugin_hooks_the_page_the_fields_and_the_plugins_row_link(): void {
		$this->assertTrue( $this->page_on( 'admin_menu', 'add_pages' ) );
		$this->assertTrue( $this->page_on( 'admin_init', 'add_fields' ) );
		$this->assertTrue( $this->page_on( 'plugin_action_links_' . plugin_basename( KILN_HIERARCHY_GUARD_FILE ), 'action_links' ) );
		$this->assertSame( 'kiln-hierarchy-guard.php', wp_basename( plugin_basename( KILN_HIERARCHY_GUARD_FILE ) ), 'The link follows the plugin’s file, whatever its folder is named.' );
	}

	public function test_the_settings_tab_s_save_asks_for_the_capability_the_page_asks_for(): void {
		$this->assertTrue( $this->hooked( 'option_page_capability_kiln_hierarchy_guard', static fn( $callback ): bool => [ Settings_Page::class, 'capability' ] === $callback ), 'Core\'s filter for the group options.php saves.' );
		$this->assertSame( 'kiln_hierarchy_guard', Settings::GROUP );
		$this->assertSame( 'manage_options', Settings_Page::CAPABILITY );
		$this->assertSame( Settings_Page::CAPABILITY, apply_filters( 'option_page_capability_kiln_hierarchy_guard', 'edit_posts' ), 'Whatever core passes, the page\'s own.' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter.
	}

	public function test_the_option_is_registered_on_init_in_the_page_s_group(): void {
		global $wp_registered_settings;

		$this->assertTrue( $this->hooked( 'init', static fn( $callback ): bool => [ Settings::class, 'register_option' ] === $callback ), 'Registering on init lets the sanitize callback cover WP-CLI and REST writes.' );
		$this->assertFalse( $this->hooked( 'admin_init', static fn( $callback ): bool => [ Settings::class, 'register_option' ] === $callback, null ), 'Not on admin_init, which WP-CLI and REST never run.' );

		unregister_setting( Settings::GROUP, Settings::OPTION );
		$this->assertArrayNotHasKey( Settings::OPTION, $wp_registered_settings, 'Precondition: the bootstrap init registration is undone.' );
		Settings::register_option();

		$this->assertSame( [ Settings::class, 'sanitize' ], $wp_registered_settings[ Settings::OPTION ]['sanitize_callback'] );
		$this->assertSame( 'kiln_hierarchy_guard', $wp_registered_settings[ Settings::OPTION ]['group'] );
	}

	public function test_both_tabs_are_pages_under_settings_for_users_who_can_manage_options(): void {
		global $submenu;

		$this->page->add_pages();

		$this->assertSame(
			[
				[ 'Hierarchy Guard', 'manage_options', 'kiln-hierarchy-guard' ],
				[ 'Hierarchy Guard', 'manage_options', 'kiln-hierarchy-guard-redirects' ],
			],
			array_map( static fn( array $item ): array => array_slice( $item, 0, 3 ), array_values( $submenu['options-general.php'] ) )
		);
		$this->assertStringEndsWith( '/wp-admin/options-general.php?page=kiln-hierarchy-guard', Settings_Page::url() );
		$this->assertStringEndsWith( '/wp-admin/options-general.php?page=kiln-hierarchy-guard-redirects', Settings_Page::url( Settings_Page::SLUG_REDIRECTS ) );
	}

	public function test_core_refuses_both_pages_to_users_who_cannot_manage_options(): void {
		global $submenu, $_wp_submenu_nopriv;
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$this->page->add_pages();

		$this->assertArrayNotHasKey( 'options-general.php', $submenu ?? [] );
		$this->assertTrue( $_wp_submenu_nopriv['options-general.php']['kiln-hierarchy-guard'] );
		$this->assertTrue( $_wp_submenu_nopriv['options-general.php']['kiln-hierarchy-guard-redirects'] );
		$this->assertSame( '', Settings_Page::redirects_screen(), 'No screen, so no load hook and no script.' );
		unset( $_wp_submenu_nopriv['options-general.php'] );
	}

	public function test_the_settings_menu_has_one_item_for_both_pages(): void {
		global $submenu;
		// Core sets this name when it builds the menu.
		$GLOBALS['admin_page_hooks']['options-general.php'] = 'settings';
		$this->page->add_pages();

		Settings_Page::keep_one_menu_item();

		$this->assertSame( [ 'kiln-hierarchy-guard' ], array_values( array_column( $submenu['options-general.php'], 2 ) ) );
		$this->assertTrue( $this->hooked( 'admin_enqueue_scripts', static fn( $callback ): bool => [ Settings_Page::class, 'keep_one_menu_item' ] === $callback, 0 ), 'Before core lists the menu for the command palette, at 10.' );
	}

	public function test_the_menu_item_is_the_current_one_on_both_pages(): void {
		$GLOBALS['admin_page_hooks']['options-general.php'] = 'settings';
		$this->page->add_pages();
		$this->assertSame( 'settings_page_kiln-hierarchy-guard-redirects', Settings_Page::redirects_screen() );
		$this->assertTrue( $this->hooked( 'submenu_file', static fn( $callback ): bool => [ Settings_Page::class, 'highlight_menu_item' ] === $callback ) );

		set_current_screen( 'settings_page_kiln-hierarchy-guard-redirects' );
		$this->assertSame( 'kiln-hierarchy-guard', Settings_Page::highlight_menu_item( null ) );
		set_current_screen( 'settings_page_kiln-hierarchy-guard' );
		$this->assertNull( Settings_Page::highlight_menu_item( null ), 'Core finds the page’s own item.' );
		set_current_screen( 'edit-page' );
		$this->assertSame( 'edit.php?post_type=page', Settings_Page::highlight_menu_item( 'edit.php?post_type=page' ), 'Another screen keeps its own.' );
		set_current_screen( 'front' );
	}

	public function test_the_fields_are_on_the_page_and_nothing_is_on_settings_writing(): void {
		global $wp_settings_sections, $wp_settings_fields;

		$this->page->add_fields();

		$this->assertSame( '', $wp_settings_sections[ Settings_Page::SLUG ][ Settings_Page::SECTION ]['title'], 'The page’s heading is enough.' );
		$this->assertSame( [ 'kiln_hierarchy_guard_post_types', 'kiln_hierarchy_guard_trash_policy', 'kiln_hierarchy_guard_serve_redirects' ], array_keys( $wp_settings_fields[ Settings_Page::SLUG ][ Settings_Page::SECTION ] ) );
		$this->assertArrayNotHasKey( 'kiln_hierarchy_guard', $wp_settings_sections['writing'] ?? [] );
		$this->assertArrayNotHasKey( 'kiln_hierarchy_guard', $wp_settings_fields['writing'] ?? [] );
	}

	public function test_the_settings_tab_is_a_settings_api_form_under_core_nav_tabs(): void {
		$this->page->add_fields();

		ob_start();
		$this->page->render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '<h1>Hierarchy Guard</h1>', $html );
		$this->assertStringContainsString( '<nav class="nav-tab-wrapper wp-clearfix" aria-label="Secondary menu">', $html );
		$this->assertMatchesRegularExpression( '#</nav><hr class="wp-header-end"><form#', $html, 'Core’s notices land below the tabs.' );
		$this->assertMatchesRegularExpression( '#<a href="[^"]*options-general\.php\?page=kiln-hierarchy-guard" class="nav-tab nav-tab-active" aria-current="page">Settings</a>#', $html );
		$this->assertStringContainsString( '<form action="options.php" method="post">', $html );
		$this->assertStringContainsString( "name='option_page' value='kiln_hierarchy_guard'", $html );
		$this->assertStringContainsString( 'name="kiln_hierarchy_guard_settings[trash_policy]"', $html );
		$this->assertStringContainsString( 'id="submit"', $html );
	}

	public function test_without_manage_options_neither_page_prints_anything(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		ob_start();
		$this->page->render();
		$this->page->render_redirects();
		$this->assertSame( '', (string) ob_get_clean() );
	}

	public function test_the_plugins_row_gets_a_settings_link_first_for_administrators(): void {
		$links = $this->page->action_links( [ 'deactivate' => '<a href="#">Deactivate</a>' ] );

		$this->assertSame( [ 'settings', 'deactivate' ], array_keys( $links ) );
		$this->assertSame( '<a href="' . esc_url( admin_url( 'options-general.php?page=kiln-hierarchy-guard' ) ) . '">Settings</a>', $links['settings'] );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertSame( [ 'deactivate' ], array_keys( $this->page->action_links( [ 'deactivate' => '<a href="#">Deactivate</a>' ] ) ) );
	}

	public function test_post_types_field_lists_hierarchical_types_with_current_state(): void {
		ob_start();
		$this->page->render_post_types();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'name="kiln_hierarchy_guard_settings[post_types][]"', $html );
		$this->assertStringContainsString( 'value="page"', $html );
		$this->assertMatchesRegularExpression( '/value="page"[^>]*checked/', $html );
		$this->assertStringNotContainsString( 'value="post"', $html );
		$this->assertStringContainsString( '<p class="description">Public hierarchical post types appear here automatically. While every type is ticked, post types added later are included too.</p>', $html, 'Pages is the only type listed: nothing to explain about messages, and nothing overrides the choice.' );
	}

	public function test_with_another_type_listed_the_field_says_messages_speak_of_pages(): void {
		register_post_type(
			'hg_docs',
			[
				'public'       => true,
				'hierarchical' => true,
			]
		);
		ob_start();
		$this->page->render_post_types();
		$html = (string) ob_get_clean();
		unregister_post_type( 'hg_docs' );

		$this->assertStringContainsString( '<p class="description">Public hierarchical post types appear here automatically. While every type is ticked, post types added later are included too. Hierarchy Guard’s messages say “page” and “subpage” for every post type.</p>', $html );
	}

	public function test_the_field_says_later_types_are_included_only_while_no_stored_type_is_missing(): void {
		foreach ( [ 'hg_docs', 'hg_later' ] as $type ) {
			register_post_type(
				$type,
				[
					'public'       => true,
					'hierarchical' => true,
				]
			);
		}
		update_option( Settings::OPTION, [ 'post_types' => [ 'page', 'hg_docs' ] ] );
		$this->assertSame( [ 'page', 'hg_docs' ], Settings::post_types(), 'Precondition: a partial choice.' );
		ob_start();
		$this->page->render_post_types();
		$partial = (string) ob_get_clean();

		unregister_post_type( 'hg_docs' );
		ob_start();
		$this->page->render_post_types();
		$missing = (string) ob_get_clean();
		unregister_post_type( 'hg_later' );

		$this->assertStringContainsString( 'While every type is ticked, post types added later are included too.', $partial, 'A partial choice of types all on offer: ticking every one stores "every type".' );
		$this->assertStringContainsString( '<p class="description">Public hierarchical post types appear here automatically. Hierarchy Guard’s messages say', $missing, 'Documentation is stored but gone, so ticking every type on offer keeps a list: later types would not be included.' );
	}

	public function test_post_types_field_always_submits_the_key(): void {
		ob_start();
		$this->page->render_post_types();
		$html = (string) ob_get_clean();

		$hidden = '<input type="hidden" name="kiln_hierarchy_guard_settings[post_types][]" value="">';
		$this->assertStringContainsString( $hidden, $html );
		$this->assertLessThan( strpos( $html, 'type="checkbox"' ), strpos( $html, $hidden ), 'The hidden input comes before the checkboxes.' );
	}

	public function test_post_types_field_shows_the_stored_choice_not_the_filtered_list(): void {
		register_post_type(
			'hg_docs',
			[
				'public'       => true,
				'hierarchical' => true,
			]
		);
		$filter = static fn( array $types ): array => array_values( array_diff( $types, [ 'hg_docs' ] ) );
		add_filter( 'kiln_hierarchy_guard_post_types', $filter );
		Post_Types::reset();
		$this->assertNotContains( 'hg_docs', Post_Types::supported(), 'Precondition: the filter removes the type.' );

		ob_start();
		$this->page->render_post_types();
		$html = (string) ob_get_clean();
		remove_filter( 'kiln_hierarchy_guard_post_types', $filter );
		unregister_post_type( 'hg_docs' );

		$this->assertMatchesRegularExpression( '/value="hg_docs"[^>]*checked/', $html, 'With the all-types default stored, a filtered-out type still renders checked.' );
		$this->assertStringContainsString( 'for every post type. Code on this site changes this setting.</p>', $html, 'And the field says the filter acts otherwise.' );
	}

	public function test_the_policy_field_says_when_code_changes_the_setting_and_still_shows_the_saved_choice(): void {
		update_option( Settings::OPTION, [ 'trash_policy' => Settings::POLICY_REPARENT ] );
		$filter = static fn(): string => Settings::POLICY_TRASH_CHILDREN;
		add_filter( 'kiln_hierarchy_guard_default_trash_policy', $filter );

		ob_start();
		$this->page->render_trash_policy();
		$html = (string) ob_get_clean();
		remove_filter( 'kiln_hierarchy_guard_default_trash_policy', $filter );

		$this->assertMatchesRegularExpression( '/value="reparent"\s+checked/', $html, 'The saved choice, so a save never stores the filter\'s answer.' );
		$this->assertStringContainsString( 'With JavaScript on, the Pages list asks each time. Code on this site changes this setting.</p>', $html );
	}

	public function test_serve_redirects_field_names_the_detected_provider_or_says_none_found(): void {
		ob_start();
		$this->page->render_serve_redirects();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '<input type="hidden" name="kiln_hierarchy_guard_settings[serve_redirects]" value="0"><label><input type="checkbox" id="kiln-hierarchy-guard-redirects" name="kiln_hierarchy_guard_settings[serve_redirects]" value="1" >', $html, 'Unticked, the box sends nothing, so the hidden 0 before it says off.' );
		$this->assertStringNotContainsString( 'checked', $html );
		$this->assertStringContainsString( 'No redirect plugin was found.', $html );

		$filter = static function ( array $providers ): array {
			$providers['custom'] = [
				'name'   => 'Custom Redirects',
				'active' => true,
				'url'    => admin_url( 'admin.php?page=x' ),
				'csv'    => 'generic',
			];
			return $providers;
		};
		add_filter( 'kiln_hierarchy_guard_redirect_providers', $filter );
		ob_start();
		$this->page->render_serve_redirects();
		$html = (string) ob_get_clean();
		remove_filter( 'kiln_hierarchy_guard_redirect_providers', $filter );

		$this->assertStringContainsString( 'Custom Redirects is active and can redirect old URLs to their new pages instead.', $html );
	}

	public function test_trash_policy_field_renders_three_radios_with_the_stored_choice(): void {
		update_option( Settings::OPTION, [ 'trash_policy' => Settings::POLICY_KEEP ] );

		ob_start();
		$this->page->render_trash_policy();
		$html = (string) ob_get_clean();

		$this->assertSame( 3, substr_count( $html, 'type="radio"' ) );
		$this->assertStringContainsString( '<fieldset id="kiln-hierarchy-guard-trash-policy">', $html, 'The target of the editor panel’s Settings link.' );
		$this->assertMatchesRegularExpression( '/value="keep"\s+checked/', $html );
		$this->assertStringContainsString( 'Move subpages up one level', $html );
		$this->assertStringContainsString( 'Trash subpages too', $html );
		$this->assertStringContainsString( 'Leave subpages where they are', $html );
		$this->assertStringContainsString( 'Applies whenever there’s no chance to ask, for example in the editor, the REST API or WP-CLI. With JavaScript on, the Pages list asks each time.', $html );
		$this->assertStringNotContainsString( 'The Trash is turned off', $html, 'This test site keeps its Trash.' );
		$this->assertStringNotContainsString( 'Code on this site', $html, 'No filter changes it.' );
	}

	public function test_each_trash_policy_says_what_it_does_to_the_subpages(): void {
		$this->set_permalink_structure( '/%postname%/' );
		ob_start();
		$this->page->render_trash_policy();
		$html = (string) ob_get_clean();

		foreach (
			[
				Settings::POLICY_REPARENT       => 'Their URLs change.',
				Settings::POLICY_TRASH_CHILDREN => 'Restoring their parent restores them with their original status.',
				Settings::POLICY_KEEP           => 'Their URLs will contain “__trashed” until you move them.',
			] as $policy => $description
		) {
			$this->assertStringContainsString( 'value="' . $policy . '"', $html );
			$this->assertMatchesRegularExpression( '/value="' . $policy . '"[^>]*aria-describedby="kiln-hierarchy-guard-policy-' . $policy . '"/', $html );
			// The description follows the label of its option.
			$this->assertMatchesRegularExpression( '#<div style="margin-bottom:12px"><label><input [^>]*value="' . $policy . '"[^>]*>[^<]*</label><p class="description" id="kiln-hierarchy-guard-policy-' . $policy . '" style="margin-top:0;margin-inline-start:24px">' . preg_quote( esc_html( $description ), '#' ) . '</p></div>#', $html );
		}
		$this->assertMatchesRegularExpression( '#</div><p class="description">[^<]+</p></fieldset>$#', $html, 'The help for the whole field comes after the last option\'s space.' );
	}

	public function test_under_plain_permalinks_no_policy_says_the_subpages_urls_change(): void {
		$this->set_permalink_structure( '' );
		ob_start();
		$this->page->render_trash_policy();
		$html = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'URLs', $html );
		$this->assertStringContainsString( '<p class="description" id="kiln-hierarchy-guard-policy-trash_children" style="margin-top:0;margin-inline-start:24px">Restoring their parent restores them with their original status.</p>', $html );
		$this->assertMatchesRegularExpression( '#<div style="margin-bottom:12px"><label><input type="radio" name="kiln_hierarchy_guard_settings\[trash_policy\]" value="reparent" [^>]*> Move subpages up one level</label></div>#', $html, 'No description, and nothing describing it.' );
		$this->assertStringNotContainsString( 'kiln-hierarchy-guard-policy-keep', $html );
	}

	public function test_under_plain_permalinks_the_redirects_help_says_only_that_they_need_another_structure(): void {
		$this->set_permalink_structure( '' );
		foreach ( [ false, true ] as $on ) {
			update_option( Settings::OPTION, [ 'serve_redirects' => $on ] );
			ob_start();
			$this->page->render_serve_redirects();
			$html = (string) ob_get_clean();

			$this->assertStringContainsString( '<p class="description">No redirect plugin was found. Built-in redirects need a permalink structure other than Plain.</p>', $html, 'Nothing is recorded, and turning them on has no effect.' );
		}
	}

	public function test_the_redirects_help_asks_to_turn_them_on_only_while_they_are_off(): void {
		$this->set_permalink_structure( '/%postname%/' );
		ob_start();
		$this->page->render_serve_redirects();
		$off = (string) ob_get_clean();
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		ob_start();
		$this->page->render_serve_redirects();
		$on = (string) ob_get_clean();

		$this->assertStringContainsString( 'Turn this on so old URLs reach their new pages.', $off );
		$this->assertStringNotContainsString( 'Turn this on', $on );
		$this->assertStringContainsString( 'No redirect plugin was found. URL changes are recorded either way.', $on );
	}

	public function test_a_provider_without_a_name_gets_a_generic_sentence(): void {
		$filter = static fn(): array => [
			'custom' => [
				'active' => true,
				'url'    => '',
				'csv'    => 'generic',
			],
		];
		add_filter( 'kiln_hierarchy_guard_redirect_providers', $filter );
		ob_start();
		$this->page->render_serve_redirects();
		$html = (string) ob_get_clean();
		remove_filter( 'kiln_hierarchy_guard_redirect_providers', $filter );

		$this->assertStringContainsString( 'A redirect plugin is active and can redirect old URLs to their new pages instead.', $html );
	}

	public function test_settings_links_open_the_page_at_their_field(): void {
		ob_start();
		$this->page->render_serve_redirects();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'id="kiln-hierarchy-guard-redirects"', $html );
		ob_start();
		$this->page->render_trash_policy();
		$this->assertStringContainsString( '<fieldset id="kiln-hierarchy-guard-trash-policy">', (string) ob_get_clean() );
		$this->assertSame( admin_url( 'options-general.php?page=kiln-hierarchy-guard#kiln-hierarchy-guard-redirects' ), Settings_Page::redirects_url() );
		$this->assertSame( admin_url( 'options-general.php?page=kiln-hierarchy-guard#kiln-hierarchy-guard-trash-policy' ), Settings_Page::policy_url() );
	}

	public function test_the_settings_globals_do_not_leak_into_the_next_test(): void {
		global $wp_settings_sections;

		$this->assertArrayNotHasKey( Settings_Page::SLUG, $wp_settings_sections ?? [], 'tear_down() removed what an earlier add_fields() registered.' );
	}
}
