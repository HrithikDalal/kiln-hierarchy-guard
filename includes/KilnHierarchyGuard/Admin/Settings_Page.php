<?php
/**
 * Settings › Hierarchy Guard.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Admin;

use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Recent_Records;
use KilnHierarchyGuard\Redirects\Providers;
use KilnHierarchyGuard\Redirects\Records;
use KilnHierarchyGuard\Redirects\Server;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Subtree;
use KilnHierarchyGuard\Trash\Trash_Handler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The plugin's two admin pages, under Settings, for users with
 * Settings_Page::CAPABILITY, each a core nav tab of the other: the Settings
 * tab's three fields, saved through the Settings API, and the Redirects
 * tab, whose actions run on its page's load hook. The Settings menu has one
 * item for both. The plugin's row of the Plugins screen links to the first.
 */
final class Settings_Page {

	/**
	 * The pages: the Settings tab, which is the menu item, and the Redirects tab.
	 */
	public const SLUG           = 'kiln-hierarchy-guard';
	public const SLUG_REDIRECTS = 'kiln-hierarchy-guard-redirects';

	public const SECTION = 'kiln_hierarchy_guard';

	/**
	 * Who manages the plugin: the pages, the Plugins row link, the Settings
	 * tab's save, the Redirects tab's actions, and the screens and messages
	 * that point there all ask for it.
	 */
	public const CAPABILITY = 'manage_options';

	/**
	 * The ids the page's links lead to: the Built-in redirects field and the
	 * trash-policy field, both on the Settings tab.
	 */
	public const ANCHOR_REDIRECTS    = 'kiln-hierarchy-guard-redirects';
	public const ANCHOR_TRASH_POLICY = 'kiln-hierarchy-guard-trash-policy';

	/**
	 * The Redirects tab's screen: the hook core returned when it added the
	 * page, '' before then.
	 *
	 * @var string
	 */
	private static string $redirects_screen = '';

	/**
	 * Providers.
	 *
	 * @var Providers
	 */
	private Providers $providers;

	/**
	 * Records.
	 *
	 * @var Records
	 */
	private Records $records;

	/**
	 * The Redirects tab's actions.
	 *
	 * @var Redirect_Edit
	 */
	private Redirect_Edit $edit;

	/**
	 * Constructor.
	 *
	 * @param Providers $providers Redirect plugin detection.
	 * @param Records   $records   Recorded redirects.
	 */
	public function __construct( Providers $providers, Records $records ) {
		$this->providers = $providers;
		$this->records   = $records;
		$this->edit      = new Redirect_Edit( $records );
	}

	/**
	 * Hooks into core.
	 */
	public function register(): void {
		add_action( 'admin_menu', [ $this, 'add_pages' ] );
		// Before core lists the menu for its command palette, on the same hook at 10.
		add_action( 'admin_enqueue_scripts', [ self::class, 'keep_one_menu_item' ], 0 );
		add_filter( 'submenu_file', [ self::class, 'highlight_menu_item' ] );
		add_action( 'admin_init', [ $this, 'add_fields' ] );
		add_filter( 'plugin_action_links_' . plugin_basename( KILN_HIERARCHY_GUARD_FILE ), [ $this, 'action_links' ] );
		add_filter( 'option_page_capability_' . Settings::GROUP, [ self::class, 'capability' ] );
	}

	/**
	 * The capability options.php asks for before it saves the Settings tab,
	 * through core's filter for the tab's group: the page's own.
	 *
	 * @return string
	 */
	public static function capability(): string {
		return self::CAPABILITY;
	}

	/**
	 * A page's URL.
	 *
	 * @param string $slug SLUG or SLUG_REDIRECTS.
	 * @return string
	 */
	public static function url( string $slug = self::SLUG ): string {
		return add_query_arg( 'page', $slug, admin_url( 'options-general.php' ) );
	}

	/**
	 * The Built-in redirects field, for "Set up redirects" links.
	 *
	 * @return string
	 */
	public static function redirects_url(): string {
		return self::url() . '#' . self::ANCHOR_REDIRECTS;
	}

	/**
	 * The trash-policy field, for "Change this in Settings" links.
	 *
	 * @return string
	 */
	public static function policy_url(): string {
		return self::url() . '#' . self::ANCHOR_TRASH_POLICY;
	}

	/**
	 * The Redirects tab's screen, as core named it when it added the page:
	 * its admin hook suffix and its screen ID. '' before the page is added.
	 *
	 * @return string
	 */
	public static function redirects_screen(): string {
		return self::$redirects_screen;
	}

	/**
	 * Adds both pages under Settings, and the Redirects tab's load hook;
	 * keeps the screen core names that tab.
	 */
	public function add_pages(): void {
		$title = __( 'Hierarchy Guard', 'kiln-hierarchy-guard' );
		add_options_page( $title, $title, self::CAPABILITY, self::SLUG, [ $this, 'render' ] );
		$hook = add_options_page( $title, $title, self::CAPABILITY, self::SLUG_REDIRECTS, [ $this, 'render_redirects' ] );
		if ( is_string( $hook ) ) {
			self::$redirects_screen = $hook;
			add_action( 'load-' . $hook, [ $this, 'load_redirects' ] );
		}
	}

	/**
	 * Takes the Redirects tab out of the Settings menu, where the tabs lead
	 * to it. Core has checked who may open the page and read its title by
	 * now, and prints the menu later.
	 */
	public static function keep_one_menu_item(): void {
		remove_submenu_page( 'options-general.php', self::SLUG_REDIRECTS );
	}

	/**
	 * Marks the plugin's menu item as the current one on the Redirects tab too.
	 *
	 * @param string|null $submenu_file The current menu item, or null for core to find it.
	 * @return string|null
	 */
	public static function highlight_menu_item( $submenu_file ) {
		$screen = get_current_screen();
		return null !== $screen && self::$redirects_screen === $screen->id ? self::SLUG : $submenu_file;
	}

	/**
	 * Before the Redirects tab prints: runs its action and sends the browser
	 * on; otherwise names the list for screen readers and in the browser
	 * title. Assets enqueues the tab's script, which asks before a Delete.
	 */
	public function load_redirects(): void {
		$url = $this->edit->handle();
		if ( null !== $url ) {
			wp_safe_redirect( $url );
			exit;
		}
		$screen = get_current_screen();
		if ( null !== $screen ) {
			$screen->set_screen_reader_content(
				[
					'heading_pagination' => __( 'Redirects list navigation', 'kiln-hierarchy-guard' ),
					'heading_list'       => __( 'Redirects list', 'kiln-hierarchy-guard' ),
				]
			);
		}
		add_filter( 'admin_title', [ $this, 'admin_title' ] );
	}

	/**
	 * The browser title of the Redirects tab and the Edit view: the view's name first.
	 *
	 * @param string $admin_title The admin page's title, as core builds it.
	 * @return string
	 */
	public function admin_title( $admin_title ): string {
		$view = $this->edit->is_editing() ? __( 'Edit redirect', 'kiln-hierarchy-guard' ) : _x( 'Redirects', 'settings tab', 'kiln-hierarchy-guard' );
		/* translators: 1: the view of the page, such as Redirects; 2: the page's title, as the browser shows it. */
		return sprintf( __( '%1$s ‹ %2$s', 'kiln-hierarchy-guard' ), $view, (string) $admin_title );
	}

	/**
	 * Puts a "Settings" link first on the plugin's row of the Plugins screen.
	 *
	 * @param array<int|string,string> $links Action links.
	 * @return array<int|string,string>
	 */
	public function action_links( array $links ): array {
		if ( current_user_can( self::CAPABILITY ) ) {
			$links = array_merge( [ 'settings' => sprintf( '<a href="%1$s">%2$s</a>', esc_url( self::url() ), esc_html__( 'Settings', 'kiln-hierarchy-guard' ) ) ], $links );
		}
		return $links;
	}

	/**
	 * Adds the Settings tab's fields, in a section without a heading.
	 */
	public function add_fields(): void {
		add_settings_section( self::SECTION, '', '__return_null', self::SLUG );

		add_settings_field( 'kiln_hierarchy_guard_post_types', __( 'Post types', 'kiln-hierarchy-guard' ), [ $this, 'render_post_types' ], self::SLUG, self::SECTION );
		add_settings_field( 'kiln_hierarchy_guard_trash_policy', __( 'Trashing a page with subpages', 'kiln-hierarchy-guard' ), [ $this, 'render_trash_policy' ], self::SLUG, self::SECTION );
		add_settings_field( 'kiln_hierarchy_guard_serve_redirects', __( 'Built-in redirects', 'kiln-hierarchy-guard' ), [ $this, 'render_serve_redirects' ], self::SLUG, self::SECTION );
	}

	/**
	 * Prints the Settings tab: its fields in a Settings API form.
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		echo '<div class="wrap">';
		$this->render_heading( self::SLUG );
		echo '<form action="options.php" method="post">';
		settings_fields( Settings::GROUP );
		do_settings_sections( self::SLUG );
		submit_button();
		echo '</form></div>';
	}

	/**
	 * Prints the Redirects tab: the Edit view when it is asked for, else the list.
	 */
	public function render_redirects(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		echo '<div class="wrap">';
		// The search heading belongs to the list, not the Edit view, whose links carry the list's search.
		$this->render_heading( self::SLUG_REDIRECTS, $this->edit->is_editing() ? '' : Redirects_Table::search() );
		if ( ! $this->edit->render() ) {
			$this->render_list();
		}
		echo '</div>';
	}

	/**
	 * The heading, with the search when there is one, and the tabs.
	 *
	 * @param string $slug   The page shown, SLUG or SLUG_REDIRECTS.
	 * @param string $search The list's search text.
	 */
	private function render_heading( string $slug, string $search = '' ): void {
		if ( '' === $search ) {
			echo '<h1>' . esc_html__( 'Hierarchy Guard', 'kiln-hierarchy-guard' ) . '</h1>';
		} else {
			echo '<h1 class="wp-heading-inline">' . esc_html__( 'Hierarchy Guard', 'kiln-hierarchy-guard' ) . '</h1> ';
			/* translators: %s: the search text. */
			printf( '<span class="subtitle">' . esc_html__( 'Search results for: %s', 'kiln-hierarchy-guard' ) . '</span>', '<strong><span dir="ltr">' . esc_html( $search ) . '</span></strong>' );
		}
		$this->render_tabs( $slug );
		// Core moves notices to just after this, below the tabs.
		echo '<hr class="wp-header-end">';
	}

	/**
	 * The Redirects tab's list: its notices, the search box and the table,
	 * in a GET form back to this page, as core's list screens have it.
	 */
	private function render_list(): void {
		$table = new Redirects_Table( $this->records );
		$table->prepare_items();

		foreach ( $this->redirects_notices( $table->is_capped() ) as [ $message, $type ] ) {
			$this->inline_notice( $message, $type );
		}

		$bulk = __( 'Delete the selected redirects?', 'kiln-hierarchy-guard' ) . ' ' . __( 'This can’t be undone.', 'kiln-hierarchy-guard' );
		echo '<form method="get" id="kiln-hierarchy-guard-redirects-list"';
		Contract::print_attributes( [ Contract::DATA_CONFIRM => $bulk ] );
		echo '>';
		printf( '<input type="hidden" name="page" value="%s">', esc_attr( self::SLUG_REDIRECTS ) );
		wp_nonce_field( Redirects_Table::NONCE, Redirects_Table::NONCE_ARG, false );
		$table->search_box( __( 'Search Redirects', 'kiln-hierarchy-guard' ), 'kiln-hierarchy-guard-search' );
		$table->display();
		echo '</form>';
		$checks = __( 'At each old URL, the Status column checks only for a post or page.', 'kiln-hierarchy-guard' );
		/* translators: "It" is the Status column. */
		$others = __( 'It doesn’t check archives or other plugins’ redirect rules.', 'kiln-hierarchy-guard' );
		$shared = __( 'If two recorded redirects have the same old URL, only one is served, though both may show Active.', 'kiln-hierarchy-guard' );
		printf( '<p class="description">%s</p>', esc_html( $checks . ' ' . $others . ' ' . $shared ) );
	}

	/**
	 * The Redirects tab's notices above the table, in order: the list still
	 * being built, built-in redirects off, plain permalinks, the redirect
	 * plugin detected, and the list past its cap.
	 *
	 * @param bool $capped Whether the table lists only the newest records.
	 * @return array<int,array{0:string,1:string}> Each notice's escaped HTML and type.
	 */
	private function redirects_notices( bool $capped ): array {
		$notices = [];
		if ( Recent_Records::building() ) {
			$building = __( 'The list of recorded redirects is still being built.', 'kiln-hierarchy-guard' );
			/* translators: "it" is the list of recorded redirects. */
			$older     = __( 'Older redirects will appear when it’s finished.', 'kiln-hierarchy-guard' );
			$notices[] = [ esc_html( $building . ' ' . $older ), 'info' ];
		}
		foreach ( Server::switch_refusals() as $reason ) {
			$notices[] = [ self::switch_notice( $reason ), 'warning' ];
		}
		$provider = $this->providers->detect();
		if ( null !== $provider ) {
			$notices[] = [ esc_html( self::provider_note( $provider['name'] ) ), 'info' ];
		}
		if ( $capped ) {
			$cap = Subtree::count_cap();
			/* translators: %s: the most recorded redirects listed, such as 1,000. */
			$only      = sprintf( _n( 'Only the newest %s recorded redirect is listed.', 'Only the newest %s recorded redirects are listed.', $cap, 'kiln-hierarchy-guard' ), number_format_i18n( $cap ) );
			$another   = __( 'To find another, search for its full old URL.', 'kiln-hierarchy-guard' );
			$notices[] = [ esc_html( $only . ' ' . $another ), 'info' ];
		}
		return $notices;
	}

	/**
	 * The Redirects tab's notice for one switch that stops the server, with
	 * a link to its setting.
	 *
	 * @param string $reason Server::REFUSAL_OFF or Server::REFUSAL_PLAIN.
	 * @return string Escaped HTML.
	 */
	private static function switch_notice( string $reason ): string {
		return match ( $reason ) {
			Server::REFUSAL_OFF   => self::off_notice(),
			Server::REFUSAL_PLAIN => self::plain_notice(),
		};
	}

	/**
	 * The Redirects tab's notice while built-in redirects are off.
	 *
	 * @return string Escaped HTML.
	 */
	private static function off_notice(): string {
		$off = esc_html__( 'Built-in redirects are off, so these redirects aren’t served.', 'kiln-hierarchy-guard' );
		/* translators: %s: URL of the Built-in redirects field on the Settings tab. */
		$on = sprintf( __( 'Turn on built-in redirects in the <a href="%s">Settings tab</a>.', 'kiln-hierarchy-guard' ), esc_url( self::redirects_url() ) );
		return $off . ' ' . wp_kses( $on, [ 'a' => [ 'href' => [] ] ] );
	}

	/**
	 * The Redirects tab's notice while permalinks are Plain.
	 *
	 * @return string Escaped HTML.
	 */
	private static function plain_notice(): string {
		$plain = esc_html__( 'Built-in redirects need a permalink structure other than Plain, so these redirects aren’t served.', 'kiln-hierarchy-guard' );
		/* translators: %s: URL of Settings › Permalinks. */
		$choose = sprintf( __( 'Choose one in <a href="%s">Permalink settings</a>.', 'kiln-hierarchy-guard' ), esc_url( admin_url( 'options-permalink.php' ) ) );
		return $plain . ' ' . wp_kses( $choose, [ 'a' => [ 'href' => [] ] ] );
	}

	/**
	 * The notice naming the redirect plugin detected; while built-in
	 * redirects are off, the notice after each URL change offers the
	 * redirects to add to it, and this says so.
	 *
	 * @param string $name The plugin's name, or '' when it has none.
	 * @return string
	 */
	private static function provider_note( string $name ): string {
		$active = '' !== $name
			/* translators: %s: name of the detected redirect plugin. */
			? sprintf( __( '%s is active.', 'kiln-hierarchy-guard' ), $name )
			: __( 'A redirect plugin is active.', 'kiln-hierarchy-guard' );
		if ( Settings::serve_redirects() ) {
			return $active;
		}
		return $active . ' ' . ( '' !== $name
			/* translators: %s: name of the detected redirect plugin. */
			? sprintf( __( 'After each URL change, Hierarchy Guard’s notice offers to add these redirects to %s.', 'kiln-hierarchy-guard' ), $name )
			: __( 'After each URL change, Hierarchy Guard’s notice offers to add these redirects to that plugin.', 'kiln-hierarchy-guard' ) );
	}

	/**
	 * A core notice in the page's flow.
	 *
	 * @param string $message Message, escaped HTML: text, links and code.
	 * @param string $type    Notice type.
	 */
	private function inline_notice( string $message, string $type ): void {
		wp_admin_notice(
			wp_kses(
				$message,
				[
					'a'    => [ 'href' => [] ],
					'code' => [],
				]
			),
			[
				'type'               => $type,
				'additional_classes' => [ 'inline' ],
			]
		);
	}

	/**
	 * The tabs, by their pages' slugs.
	 *
	 * @return array<string,string>
	 */
	private function tabs(): array {
		return [
			self::SLUG           => __( 'Settings', 'kiln-hierarchy-guard' ),
			self::SLUG_REDIRECTS => _x( 'Redirects', 'settings tab', 'kiln-hierarchy-guard' ),
		];
	}

	/**
	 * Prints core's nav tabs.
	 *
	 * @param string $current The page shown.
	 */
	private function render_tabs( string $current ): void {
		echo '<nav class="nav-tab-wrapper wp-clearfix" aria-label="' . esc_attr__( 'Secondary menu', 'kiln-hierarchy-guard' ) . '">';
		foreach ( $this->tabs() as $slug => $label ) {
			$active = $slug === $current;
			printf(
				'<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s</a>',
				esc_url( self::url( $slug ) ),
				$active ? ' nav-tab-active' : '',
				$active ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
	}

	/**
	 * Checkbox per public hierarchical post type.
	 */
	public function render_post_types(): void {
		$types = Post_Types::candidates();
		// The stored choice, not the filtered list, so a save never persists filter output.
		$selected = Settings::post_types() ?? $types;
		$name     = Settings::OPTION . '[' . Settings::KEY_POST_TYPES . '][]';

		echo '<fieldset><legend class="screen-reader-text"><span>' . esc_html__( 'Post types', 'kiln-hierarchy-guard' ) . '</span></legend>';
		// Always submits the key, so unchecking every box saves [] rather than the null default.
		printf( '<input type="hidden" name="%s" value="">', esc_attr( $name ) );
		foreach ( $types as $type ) {
			printf(
				'<label><input type="checkbox" name="%1$s" value="%2$s" %3$s> %4$s</label><br>',
				esc_attr( $name ),
				esc_attr( $type ),
				checked( in_array( $type, $selected, true ), true, false ),
				esc_html( Post_Types::label( $type, 'name', $type ) )
			);
		}
		$help = __( 'Public hierarchical post types appear here automatically.', 'kiln-hierarchy-guard' );
		if ( [] === Settings::missing_types() ) {
			$help .= ' ' . __( 'While every type is ticked, post types added later are included too.', 'kiln-hierarchy-guard' );
		}
		if ( [] !== array_diff( $types, [ 'page' ] ) ) {
			// Sentences can't take a type's own words; the type's labels appear where core has them.
			$help .= ' ' . __( 'Hierarchy Guard’s messages say “page” and “subpage” for every post type.', 'kiln-hierarchy-guard' );
		}
		echo '<p class="description">' . esc_html( $help . self::overridden( Settings::KEY_POST_TYPES ) ) . '</p>';
		echo '</fieldset>';
	}

	/**
	 * Radio group for the trash policy.
	 */
	public function render_trash_policy(): void {
		$current = Settings::saved_trash_policy();

		echo '<fieldset id="' . esc_attr( self::ANCHOR_TRASH_POLICY ) . '"><legend class="screen-reader-text"><span>' . esc_html__( 'Trashing a page with subpages', 'kiln-hierarchy-guard' ) . '</span></legend>';
		// Each description sits under its own label's text, with space after it, so it reads as that option's.
		foreach ( Settings::policy_copy() as $value => $copy ) {
			$described = '' !== $copy['description'];
			printf(
				'<div style="margin-bottom:12px"><label><input type="radio" name="%1$s" value="%2$s" %3$s%4$s> %5$s</label>',
				esc_attr( Settings::OPTION . '[' . Settings::KEY_TRASH_POLICY . ']' ),
				esc_attr( $value ),
				checked( $current, $value, false ),
				$described ? ' aria-describedby="kiln-hierarchy-guard-policy-' . esc_attr( $value ) . '"' : '',
				esc_html( $copy['label'] )
			);
			if ( $described ) {
				printf( '<p class="description" id="kiln-hierarchy-guard-policy-%1$s" style="margin-top:0;margin-inline-start:24px">%2$s</p>', esc_attr( $value ), esc_html( $copy['description'] ) );
			}
			echo '</div>';
		}

		$help = __( 'Applies whenever there’s no chance to ask, for example in the editor, the REST API or WP-CLI.', 'kiln-hierarchy-guard' ) . ' ' . __( 'With JavaScript on, the Pages list asks each time.', 'kiln-hierarchy-guard' );
		if ( Trash_Handler::trash_is_off() ) {
			$help .= ' ' . __( 'The Trash is turned off on this site, so deleted pages skip it and their subpages always move up one level.', 'kiln-hierarchy-guard' );
		}
		echo '<p class="description">' . esc_html( $help . self::overridden( Settings::KEY_TRASH_POLICY ) ) . '</p>';
		echo '</fieldset>';
	}

	/**
	 * A field's last sentence while a filter makes its setting act otherwise
	 * than the choice it shows, which stays the saved one.
	 *
	 * @param string $key One of the Settings::KEY_ constants.
	 * @return string The sentence with a space before it, or nothing.
	 */
	private static function overridden( string $key ): string {
		return Settings::overridden( $key ) ? ' ' . __( 'Code on this site changes this setting.', 'kiln-hierarchy-guard' ) : '';
	}

	/**
	 * Checkbox for the built-in redirect server, with provider-aware help text.
	 */
	public function render_serve_redirects(): void {
		$provider = $this->providers->detect();

		// An unticked box sends nothing: the hidden 0 before it says off, as a save that leaves the key out keeps it.
		printf(
			'<input type="hidden" name="%2$s" value="0"><label><input type="checkbox" id="%1$s" name="%2$s" value="1" %3$s> %4$s</label>',
			esc_attr( self::ANCHOR_REDIRECTS ),
			esc_attr( Settings::OPTION . '[' . Settings::KEY_SERVE_REDIRECTS . ']' ),
			checked( Settings::serve_redirects(), true, false ),
			esc_html__( 'Redirect old URLs to their new pages', 'kiln-hierarchy-guard' )
		);

		$name = null !== $provider ? $provider['name'] : '';
		if ( null !== $provider && '' !== $name ) {
			/* translators: %s: name of the detected redirect plugin. */
			$help = sprintf( __( '%s is active and can redirect old URLs to their new pages instead.', 'kiln-hierarchy-guard' ), $name );
		} elseif ( null !== $provider ) {
			$help = __( 'A redirect plugin is active and can redirect old URLs to their new pages instead.', 'kiln-hierarchy-guard' );
		} elseif ( Settings::serve_redirects() ) {
			$help = __( 'No redirect plugin was found.', 'kiln-hierarchy-guard' );
		} else {
			$help = __( 'No redirect plugin was found.', 'kiln-hierarchy-guard' ) . ' ' . __( 'Turn this on so old URLs reach their new pages.', 'kiln-hierarchy-guard' );
		}
		if ( Paths::pretty() ) {
			// Under plain permalinks nothing is recorded.
			$help .= ' ' . __( 'URL changes are recorded either way.', 'kiln-hierarchy-guard' );
		}
		echo '<p class="description">' . esc_html( $help ) . '</p>';
	}
}
