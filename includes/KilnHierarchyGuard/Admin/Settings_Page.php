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
 * The plugin's one admin page, under Settings, for users with
 * Settings_Page::CAPABILITY: core nav tabs, the Settings tab's three
 * fields, saved through the Settings API, the Redirects tab, whose actions
 * run on the page's load hook, and a "Settings" link on the plugin's row
 * of the Plugins screen.
 */
final class Settings_Page {

	public const SLUG    = 'kiln-hierarchy-guard';
	public const SECTION = 'kiln_hierarchy_guard';

	/**
	 * Who manages the plugin: the page, its Plugins row link, the Settings
	 * tab's save, the Redirects tab's actions, and the screens and messages
	 * that point there all ask for it.
	 */
	public const CAPABILITY = 'manage_options';

	/**
	 * The page's tabs, as its tab argument names them.
	 */
	public const TAB_SETTINGS  = 'settings';
	public const TAB_REDIRECTS = 'redirects';

	/**
	 * The query argument that names the tab: its links build it, the
	 * Redirects tab's list form sends it, and current_tab() reads it.
	 */
	public const TAB_ARG = 'tab';

	/**
	 * The ids the page's links lead to: the Built-in redirects field and the
	 * trash-policy field, both on the Settings tab.
	 */
	public const ANCHOR_REDIRECTS    = 'kiln-hierarchy-guard-redirects';
	public const ANCHOR_TRASH_POLICY = 'kiln-hierarchy-guard-trash-policy';

	/**
	 * The page's screen: the hook core returned when it added the page, ''
	 * before then.
	 *
	 * @var string
	 */
	private static string $screen = '';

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
		add_action( 'admin_menu', [ $this, 'add_page' ] );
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
	 * The page's URL, on a tab. The Settings tab is the page itself.
	 *
	 * @param string $tab One of the TAB_ constants.
	 * @return string
	 */
	public static function url( string $tab = self::TAB_SETTINGS ): string {
		$args = [ 'page' => self::SLUG ];
		if ( self::TAB_SETTINGS !== $tab ) {
			$args[ self::TAB_ARG ] = $tab;
		}
		return add_query_arg( $args, admin_url( 'options-general.php' ) );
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
	 * The tab the request asks for.
	 *
	 * @return string One of the TAB_ constants; the Settings tab for any other.
	 */
	public static function current_tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Which tab to show; it changes nothing.
		return isset( $_GET[ self::TAB_ARG ] ) && self::TAB_REDIRECTS === sanitize_key( wp_unslash( $_GET[ self::TAB_ARG ] ) ) ? self::TAB_REDIRECTS : self::TAB_SETTINGS;
	}

	/**
	 * The page's screen, as core named it when it added the page: its admin
	 * hook suffix and its screen ID. '' before the page is added.
	 *
	 * @return string
	 */
	public static function screen(): string {
		return self::$screen;
	}

	/**
	 * Adds the page under Settings, and its load hook; keeps the screen core
	 * names the page.
	 */
	public function add_page(): void {
		$hook = add_options_page( __( 'Hierarchy Guard', 'kiln-hierarchy-guard' ), __( 'Hierarchy Guard', 'kiln-hierarchy-guard' ), self::CAPABILITY, self::SLUG, [ $this, 'render' ] );
		if ( is_string( $hook ) ) {
			self::$screen = $hook;
			add_action( 'load-' . $hook, [ $this, 'load' ] );
		}
	}

	/**
	 * Before the page prints: runs the Redirects tab's action and sends the
	 * browser on; otherwise names the tab's list for screen readers and in the
	 * browser title. Assets enqueues the tab's script, which asks before a Delete.
	 */
	public function load(): void {
		if ( self::TAB_REDIRECTS !== self::current_tab() ) {
			return;
		}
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
	 * Prints the page: the heading, the tabs, and the current tab.
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$tab = self::current_tab();
		// The search heading belongs to the list, not the Edit view, whose links carry the list's search.
		$listing = self::TAB_REDIRECTS === $tab && ! $this->edit->is_editing();
		$search  = $listing ? Redirects_Table::search() : '';
		echo '<div class="wrap">';
		if ( '' === $search ) {
			echo '<h1>' . esc_html__( 'Hierarchy Guard', 'kiln-hierarchy-guard' ) . '</h1>';
		} else {
			echo '<h1 class="wp-heading-inline">' . esc_html__( 'Hierarchy Guard', 'kiln-hierarchy-guard' ) . '</h1> ';
			/* translators: %s: the search text. */
			printf( '<span class="subtitle">' . esc_html__( 'Search results for: %s', 'kiln-hierarchy-guard' ) . '</span>', '<strong><span dir="ltr">' . esc_html( $search ) . '</span></strong>' );
		}
		$this->render_tabs( $tab );
		// Core moves notices to just after this, below the tabs.
		echo '<hr class="wp-header-end">';
		match ( $tab ) {
			self::TAB_SETTINGS  => $this->render_settings(),
			self::TAB_REDIRECTS => $this->render_redirects(),
		};
		echo '</div>';
	}

	/**
	 * The Settings tab: its fields in a Settings API form.
	 */
	private function render_settings(): void {
		echo '<form action="options.php" method="post">';
		settings_fields( Settings::GROUP );
		do_settings_sections( self::SLUG );
		submit_button();
		echo '</form>';
	}

	/**
	 * The Redirects tab: the Edit view when it is asked for; otherwise its
	 * notices, the search box and the table, in a GET form back to this tab,
	 * as core's list screens have it.
	 */
	private function render_redirects(): void {
		if ( $this->edit->render() ) {
			return;
		}
		$table = new Redirects_Table( $this->records );
		$table->prepare_items();

		foreach ( $this->redirects_notices( $table->is_capped() ) as [ $message, $type ] ) {
			$this->inline_notice( $message, $type );
		}

		$bulk = __( 'Delete the selected redirects?', 'kiln-hierarchy-guard' ) . ' ' . __( 'This can’t be undone.', 'kiln-hierarchy-guard' );
		echo '<form method="get" id="kiln-hierarchy-guard-redirects-list"';
		Contract::print_attributes( [ Contract::DATA_CONFIRM => $bulk ] );
		echo '>';
		printf( '<input type="hidden" name="page" value="%s">', esc_attr( self::SLUG ) );
		printf( '<input type="hidden" name="%1$s" value="%2$s">', esc_attr( self::TAB_ARG ), esc_attr( self::TAB_REDIRECTS ) );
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
		return $off . ' ' . $on;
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
		return $plain . ' ' . $choose;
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
	 * The tabs, by key.
	 *
	 * @return array<string,string>
	 */
	private function tabs(): array {
		return [
			self::TAB_SETTINGS  => __( 'Settings', 'kiln-hierarchy-guard' ),
			self::TAB_REDIRECTS => _x( 'Redirects', 'settings tab', 'kiln-hierarchy-guard' ),
		];
	}

	/**
	 * Prints core's nav tabs.
	 *
	 * @param string $current The tab shown.
	 */
	private function render_tabs( string $current ): void {
		echo '<nav class="nav-tab-wrapper wp-clearfix" aria-label="' . esc_attr__( 'Secondary menu', 'kiln-hierarchy-guard' ) . '">';
		foreach ( $this->tabs() as $tab => $label ) {
			$active = $tab === $current;
			printf(
				'<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s</a>',
				esc_url( self::url( $tab ) ),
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
