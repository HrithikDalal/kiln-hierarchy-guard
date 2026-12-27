<?php
/**
 * Settings screen.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Admin;

use KilnHierarchyGuard\Export\Csv;
use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Recent_Records;
use KilnHierarchyGuard\Redirects\All_Pairs;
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
 * Adds the Settings and Redirects tabs under Settings > Hierarchy Guard, and a
 * link on the Plugins screen. Each tab is a separate admin page with one shared
 * menu item.
 */
final class Settings_Page {

	/**
	 * Slugs of the Settings tab and the Redirects tab.
	 */
	public const SLUG           = 'kiln-hierarchy-guard';
	public const SLUG_REDIRECTS = 'kiln-hierarchy-guard-redirects';

	public const SECTION = 'kiln_hierarchy_guard';

	/**
	 * Capability required for both tabs.
	 */
	public const CAPABILITY = 'manage_options';

	/**
	 * Element IDs of the settings fields. Each radio button's ID adds a hyphen and
	 * its value.
	 */
	public const ANCHOR_MODE         = 'kiln-hierarchy-guard-mode';
	public const ANCHOR_TRASH_POLICY = 'kiln-hierarchy-guard-trash-policy';
	private const ANCHOR_POST_TYPES  = 'kiln-hierarchy-guard-post-types';

	/**
	 * CSS classes of the trash policy's table row and of the message about leaving
	 * MODE_REDIRECT.
	 */
	private const CLASS_TRASH_ROW = 'kiln-hierarchy-guard-trash-row';
	private const CLASS_LEAVING   = 'kiln-hierarchy-guard-leaving';

	/**
	 * Hook suffix of the Redirects tab, set when the page is added.
	 *
	 * @var string
	 */
	private static string $redirects_screen = '';

	/**
	 * Redirect plugin detection.
	 *
	 * @var Providers
	 */
	private Providers $providers;

	/**
	 * Redirect records.
	 *
	 * @var Records
	 */
	private Records $records;

	/**
	 * Edit form and actions of the Redirects tab.
	 *
	 * @var Redirect_Edit
	 */
	private Redirect_Edit $edit;

	/**
	 * Constructor.
	 *
	 * @param Providers $providers Redirect plugin detection.
	 * @param Records   $records   Redirect records.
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
		// Must run before core reads the menu for the command palette at priority 10.
		add_action( 'admin_enqueue_scripts', [ self::class, 'keep_one_menu_item' ], 0 );
		add_filter( 'submenu_file', [ self::class, 'highlight_menu_item' ] );
		add_action( 'admin_init', [ $this, 'add_fields' ] );
		add_filter( 'plugin_action_links_' . plugin_basename( KILN_HIERARCHY_GUARD_FILE ), [ $this, 'action_links' ] );
		add_filter( 'option_page_capability_' . Settings::GROUP, [ self::class, 'capability' ] );
	}

	/**
	 * Returns the capability that options.php requires to save the settings.
	 *
	 * @return string
	 */
	public static function capability(): string {
		return self::CAPABILITY;
	}

	/**
	 * Returns the URL of a tab.
	 *
	 * @param string $slug SLUG or SLUG_REDIRECTS.
	 * @return string
	 */
	public static function url( string $slug = self::SLUG ): string {
		return add_query_arg( 'page', $slug, admin_url( 'options-general.php' ) );
	}

	/**
	 * Returns the URL of the mode field, or of one of its options.
	 *
	 * @param string $mode One of Settings::MODES, or an empty string for the whole field.
	 * @return string
	 */
	public static function mode_url( string $mode = '' ): string {
		return self::url() . '#' . ( '' !== $mode ? self::option_id( self::ANCHOR_MODE, $mode ) : self::ANCHOR_MODE );
	}

	/**
	 * Returns the URL of the setting that decides what happens to the subpages of a
	 * trashed page: the trash policy, or the mode when the trash policy is hidden.
	 *
	 * @return string
	 */
	public static function policy_url(): string {
		return Settings::only_warns() ? self::mode_url() : self::url() . '#' . self::ANCHOR_TRASH_POLICY;
	}

	/**
	 * Returns the element ID of a field's option.
	 *
	 * @param string $anchor One of the ANCHOR_ constants.
	 * @param string $value  Value of the option.
	 * @return string
	 */
	private static function option_id( string $anchor, string $value ): string {
		return $anchor . '-' . $value;
	}

	/**
	 * Returns the hook suffix of the Redirects tab, which is also its screen ID.
	 * Empty until the page is added.
	 *
	 * @return string
	 */
	public static function redirects_screen(): string {
		return self::$redirects_screen;
	}

	/**
	 * Adds the two pages and their load actions.
	 */
	public function add_pages(): void {
		$title = __( 'Hierarchy Guard', 'kiln-hierarchy-guard' );
		$hook  = add_options_page( $title, $title, self::CAPABILITY, self::SLUG, [ $this, 'render' ] );
		if ( is_string( $hook ) ) {
			add_action( 'load-' . $hook, [ self::class, 'enqueue_styles' ] );
		}
		$hook = add_options_page( $title, $title, self::CAPABILITY, self::SLUG_REDIRECTS, [ $this, 'render_redirects' ] );
		if ( is_string( $hook ) ) {
			self::$redirects_screen = $hook;
			add_action( 'load-' . $hook, [ $this, 'load_redirects' ] );
		}
	}

	/**
	 * Removes the Redirects tab from the menu. Runs after core has checked access
	 * to the page and read its title.
	 */
	public static function keep_one_menu_item(): void {
		remove_submenu_page( 'options-general.php', self::SLUG_REDIRECTS );
	}

	/**
	 * Highlights the plugin's menu item on the Redirects tab.
	 *
	 * @param string|null $submenu_file Current menu item, or null.
	 * @return string|null
	 */
	public static function highlight_menu_item( $submenu_file ) {
		$screen = get_current_screen();
		return null !== $screen && self::$redirects_screen === $screen->id ? self::SLUG : $submenu_file;
	}

	/**
	 * Adds the Settings tab's styles that follow the selected mode: MODE_WARN hides
	 * the trash policy, and every mode except MODE_REDIRECT shows the message about
	 * leaving it. The hidden options are still submitted.
	 */
	public static function enqueue_styles(): void {
		$style = Assets::HANDLE_PREFIX . 'settings';
		$warn  = '#' . self::option_id( self::ANCHOR_MODE, Settings::MODE_WARN ) . ':checked';
		$list  = '#' . self::option_id( self::ANCHOR_MODE, Settings::MODE_HANDLE ) . ':checked';
		wp_register_style( $style, false, [], KILN_HIERARCHY_GUARD_VERSION );
		wp_enqueue_style( $style );
		wp_add_inline_style( $style, sprintf( 'form:has(%1$s) .%2$s{display:none}', $warn, self::CLASS_TRASH_ROW ) );
		wp_add_inline_style( $style, sprintf( '.%3$s{display:none}form:has(%1$s,%2$s) .%3$s{display:block}', $warn, $list, self::CLASS_LEAVING ) );
	}

	/**
	 * Handles the Redirects tab's actions, or prepares the screen's headings and
	 * title.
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
	 * Adds the current view to the browser title.
	 *
	 * @param string $admin_title Title built by core.
	 * @return string
	 */
	public function admin_title( $admin_title ): string {
		$view = $this->edit->is_editing() ? __( 'Edit redirect', 'kiln-hierarchy-guard' ) : _x( 'Redirects', 'settings tab', 'kiln-hierarchy-guard' );
		/* translators: 1: the view of the page, such as Redirects; 2: the page's title, as the browser shows it. */
		return sprintf( __( '%1$s ‹ %2$s', 'kiln-hierarchy-guard' ), $view, (string) $admin_title );
	}

	/**
	 * Adds a "Settings" link to the plugin's row on the Plugins screen.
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
	 * Registers the section and fields of the Settings tab.
	 */
	public function add_fields(): void {
		add_settings_section( self::SECTION, '', '__return_null', self::SLUG );

		add_settings_field( 'kiln_hierarchy_guard_mode', __( 'When a change affects subpages', 'kiln-hierarchy-guard' ), [ $this, 'render_mode' ], self::SLUG, self::SECTION );
		add_settings_field( 'kiln_hierarchy_guard_trash_policy', __( 'Trashing a page with subpages', 'kiln-hierarchy-guard' ), [ $this, 'render_trash_policy' ], self::SLUG, self::SECTION, [ 'class' => self::CLASS_TRASH_ROW ] );
		add_settings_field( 'kiln_hierarchy_guard_post_types', __( 'Post types', 'kiln-hierarchy-guard' ), [ $this, 'render_post_types' ], self::SLUG, self::SECTION );
	}

	/**
	 * Prints the Settings tab.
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
	 * Prints the Redirects tab: the edit form or the list.
	 */
	public function render_redirects(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		echo '<div class="wrap">';
		// The edit form's URL also contains the search text, but doesn't display it.
		$this->render_heading( self::SLUG_REDIRECTS, $this->edit->is_editing() ? '' : Redirects_Table::search() );
		if ( ! $this->edit->render() ) {
			$this->render_list();
		}
		echo '</div>';
	}

	/**
	 * Prints the page heading and the tabs.
	 *
	 * @param string $slug   Slug of the current tab.
	 * @param string $search Search text of the list.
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
		// Core moves admin notices below this element.
		echo '<hr class="wp-header-end">';
	}

	/**
	 * Prints the list with its notices and search box.
	 */
	private function render_list(): void {
		$table = new Redirects_Table( $this->records );
		$table->prepare_items();

		foreach ( $this->redirects_notices( $table->is_capped() ) as [ $message, $type ] ) {
			$this->inline_notice( $message, $type );
		}
		if ( $table->has_items() || [] !== Redirects_Table::list_args( 1 ) ) {
			self::print_download( $this->providers->detect(), $table->is_capped() );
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
		$checks = __( 'The Status column notices when a post or page uses an old URL.', 'kiln-hierarchy-guard' );
		/* translators: "It" is the Status column. */
		$others = __( 'It doesn’t check archives or other plugins’ redirect rules.', 'kiln-hierarchy-guard' );
		$shared = Settings::serve_redirects() ? ' ' . __( 'If two recorded redirects have the same old URL, only one works, though both may show Active.', 'kiln-hierarchy-guard' ) : '';
		printf( '<p class="description">%s</p>', esc_html( $checks . ' ' . $others . $shared ) );
	}

	/**
	 * Prints the button that downloads all redirects, the maximum number of them if
	 * the file could reach it, and the notes about importing the file.
	 *
	 * @param array<string,string>|null $provider The detected redirect plugin, or null.
	 * @param bool                      $capped   Whether the list was limited by the cap.
	 */
	private static function print_download( ?array $provider, bool $capped ): void {
		$layout = $provider['csv'] ?? Csv::GENERIC;
		$name   = Csv::GENERIC !== $layout ? (string) $provider['name'] : '';
		$label  = '' !== $name
			? /* translators: %s: name of the redirect plugin. */
			sprintf( __( 'Download CSV for %s', 'kiln-hierarchy-guard' ), $name )
			: __( 'Download CSV', 'kiln-hierarchy-guard' );
		$long   = $capped || All_Pairs::can_reach_max();
		printf(
			'<p><a class="button%1$s" href="%2$s"%3$s>%4$s</a></p>',
			'' !== Redirects_Table::list_button() ? ' button-compact' : '',
			esc_url( Csv_Download::all_url( $layout ) ),
			$long ? ' aria-describedby="kiln-hierarchy-guard-csv-max"' : '',
			esc_html( $label )
		);
		if ( $long ) {
			/* translators: %s: number of old URLs, such as 50,000. */
			$most = sprintf( _n( 'The file includes up to %s old URL.', 'The file includes up to %s old URLs.', All_Pairs::MAX, 'kiln-hierarchy-guard' ), number_format_i18n( All_Pairs::MAX ) );
			printf( '<p class="description" id="kiln-hierarchy-guard-csv-max">%s</p>', esc_html( $most ) );
		}
		foreach ( Providers::import_notes( $provider ) as $note ) {
			printf( '<p class="description">%s</p>', esc_html( $note ) );
		}
	}

	/**
	 * Returns the notices displayed above the list.
	 *
	 * @param bool $capped Whether the list was limited by the cap.
	 * @return array<int,array{0:string,1:string}> Escaped HTML and type of each notice.
	 */
	private function redirects_notices( bool $capped ): array {
		$notices = [];
		if ( Recent_Records::building() ) {
			$building = __( 'The list of recorded redirects is still being built.', 'kiln-hierarchy-guard' );
			/* translators: "it" is the list of recorded redirects. */
			$older     = __( 'Older redirects will appear when it’s finished.', 'kiln-hierarchy-guard' );
			$notices[] = [ esc_html( $building . ' ' . $older ), 'info' ];
		}
		$provider = $this->providers->detect();
		if ( Ledger::has_any_record() ) {
			$notices = array_merge( $notices, self::mode_notices( $provider ) );
		}
		if ( null !== $provider && Settings::serve_redirects() ) {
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
	 * Returns the notices about what the mode and the permalinks mean for the listed
	 * redirects.
	 *
	 * @param array<string,string>|null $provider The detected redirect plugin, or null.
	 * @return array<int,array{0:string,1:string}> Escaped HTML and type of each notice.
	 */
	private static function mode_notices( ?array $provider ): array {
		if ( Settings::only_warns() ) {
			return [ [ self::warn_notice(), 'info' ] ];
		}
		$notices = [];
		foreach ( Server::switch_refusals() as $reason ) {
			$notices[] = match ( $reason ) {
				Server::REFUSAL_OFF   => [ self::list_notice( $provider ), 'info' ],
				Server::REFUSAL_PLAIN => self::plain_notice(),
			};
		}
		return $notices;
	}

	/**
	 * Returns the notice for MODE_WARN.
	 *
	 * @return string Escaped HTML.
	 */
	private static function warn_notice(): string {
		/* translators: 1: the option “Only warn”, 2: URL of the Settings tab. */
		$text = __( '“%1$s” is selected on the <a href="%2$s">Settings tab</a>, so Hierarchy Guard doesn’t record old URLs or redirect the ones listed here.', 'kiln-hierarchy-guard' );
		return self::with_link( sprintf( $text, esc_html( Settings::mode_label( Settings::MODE_WARN ) ), esc_url( self::mode_url() ) ) );
	}

	/**
	 * Returns the notice for MODE_HANDLE, which says where to add the redirects.
	 * Without a redirect plugin it suggests MODE_REDIRECT, except with plain
	 * permalinks.
	 *
	 * @param array<string,string>|null $provider The detected redirect plugin, or null.
	 * @return string Escaped HTML.
	 */
	private static function list_notice( ?array $provider ): string {
		$name = $provider['name'] ?? '';
		if ( null === $provider && Paths::pretty() ) {
			/* translators: "them" are the listed redirects. 1: the option “Warn and redirect automatically”, 2: URL of the Settings tab. */
			$text = __( 'Add them in your redirect plugin, or choose “%1$s” on the <a href="%2$s">Settings tab</a>.', 'kiln-hierarchy-guard' );
			$add  = self::with_link( sprintf( $text, esc_html( Settings::mode_label( Settings::MODE_REDIRECT ) ), esc_url( self::mode_url() ) ) );
		} elseif ( '' !== $name ) {
			/* translators: "them" are the listed redirects. %s: name of the detected redirect plugin. */
			$add = esc_html( sprintf( __( 'Add them in %s.', 'kiln-hierarchy-guard' ), $name ) );
		} else {
			/* translators: "them" are the listed redirects. */
			$add = esc_html__( 'Add them in your redirect plugin.', 'kiln-hierarchy-guard' );
		}
		return esc_html__( 'Hierarchy Guard lists these redirects, but doesn’t redirect the old URLs itself.', 'kiln-hierarchy-guard' ) . ' ' . $add;
	}

	/**
	 * Returns the notice for plain permalinks.
	 *
	 * @return array{0:string,1:string} Escaped HTML and type.
	 */
	private static function plain_notice(): array {
		if ( ! Settings::serve_redirects() ) {
			$plain = esc_html__( 'Permalinks are set to Plain, so URL changes aren’t recorded.', 'kiln-hierarchy-guard' );
			/* translators: "them" are the URL changes. %s: URL of Settings › Permalinks. */
			$choose = sprintf( __( 'To record them, choose another structure in <a href="%s">Permalink settings</a>.', 'kiln-hierarchy-guard' ), esc_url( admin_url( 'options-permalink.php' ) ) );
			return [ $plain . ' ' . self::with_link( $choose ), 'info' ];
		}
		/* translators: "these" are the listed redirects. */
		$plain = esc_html__( 'Redirects need a permalink structure other than Plain, so these aren’t active.', 'kiln-hierarchy-guard' );
		/* translators: %s: URL of Settings › Permalinks. */
		$choose = sprintf( __( 'Choose one in <a href="%s">Permalink settings</a>.', 'kiln-hierarchy-guard' ), esc_url( admin_url( 'options-permalink.php' ) ) );
		return [ $plain . ' ' . self::with_link( $choose ), 'warning' ];
	}

	/**
	 * Removes all HTML except links.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function with_link( string $html ): string {
		return wp_kses( $html, [ 'a' => [ 'href' => [] ] ] );
	}

	/**
	 * Returns the notice about the detected redirect plugin.
	 *
	 * @param string $name The plugin's name, or '' when unknown.
	 * @return string
	 */
	private static function provider_note( string $name ): string {
		return '' !== $name
			? /* translators: %s: name of the detected redirect plugin. */
			sprintf( __( '%s is active and can redirect old URLs to their new pages instead.', 'kiln-hierarchy-guard' ), $name )
			: __( 'A redirect plugin is active and can redirect old URLs to their new pages instead.', 'kiln-hierarchy-guard' );
	}

	/**
	 * Prints an inline admin notice.
	 *
	 * @param string $message Escaped HTML message.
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
	 * Returns the tab labels keyed by page slug. In MODE_WARN, the Redirects tab
	 * needs recorded URLs, except on its own page.
	 *
	 * @param string $current Slug of the current tab.
	 * @return array<string,string>
	 */
	private function tabs( string $current ): array {
		$tabs = [ self::SLUG => __( 'Settings', 'kiln-hierarchy-guard' ) ];
		if ( self::SLUG_REDIRECTS === $current || ! Settings::only_warns() || Ledger::has_any_record() ) {
			$tabs[ self::SLUG_REDIRECTS ] = _x( 'Redirects', 'settings tab', 'kiln-hierarchy-guard' );
		}
		return $tabs;
	}

	/**
	 * Prints the tabs.
	 *
	 * @param string $current Slug of the current tab.
	 */
	private function render_tabs( string $current ): void {
		echo '<nav class="nav-tab-wrapper wp-clearfix" aria-label="' . esc_attr__( 'Secondary menu', 'kiln-hierarchy-guard' ) . '">';
		foreach ( $this->tabs( $current ) as $slug => $label ) {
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
	 * Prints a checkbox for each public hierarchical post type.
	 */
	public function render_post_types(): void {
		$types = Post_Types::candidates();
		// Use the stored value so that saving doesn't store the filtered one.
		$selected = Settings::post_types() ?? $types;
		$name     = Settings::OPTION . '[' . Settings::KEY_POST_TYPES . '][]';

		self::open_fieldset( self::ANCHOR_POST_TYPES, __( 'Post types', 'kiln-hierarchy-guard' ), true );
		// Submits the key when no checkbox is selected.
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
			// The messages aren't adapted to each post type's labels.
			$help .= ' ' . __( 'Hierarchy Guard’s messages say “page” and “subpage” for every post type.', 'kiln-hierarchy-guard' );
		}
		self::print_help( self::ANCHOR_POST_TYPES, $help . self::overridden( Settings::KEY_POST_TYPES ) );
		echo '</fieldset>';
	}

	/**
	 * Prints the radio buttons for the mode.
	 */
	public function render_mode(): void {
		$provider = $this->providers->detect();
		$pretty   = Paths::pretty();

		self::open_fieldset( self::ANCHOR_MODE, __( 'When a change affects subpages', 'kiln-hierarchy-guard' ), ! $pretty );
		foreach ( Settings::MODES as $mode ) {
			self::print_option( self::ANCHOR_MODE, Settings::KEY_MODE, $mode, Settings::mode_label( $mode ), implode( '<br>', array_map( 'esc_html', self::mode_lines( $mode, $provider ) ) ), Settings::mode() );
		}
		if ( ! $pretty ) {
			$plain = __( 'Permalinks are set to Plain, so renaming or moving a page doesn’t change its URL.', 'kiln-hierarchy-guard' ) . ' ' . __( 'Old URLs are listed and redirected only with another permalink structure.', 'kiln-hierarchy-guard' );
			self::print_help( self::ANCHOR_MODE, $plain );
		}
		if ( null === Server::switch_refusal() && Ledger::has_any_record() ) {
			self::print_leaving();
		}
		echo '</fieldset>';
	}

	/**
	 * Prints the start of a group of radio buttons or checkboxes.
	 *
	 * @param string $anchor Element ID of the field.
	 * @param string $legend Name of the group.
	 * @param bool   $help   Whether print_help() prints a help text for the group.
	 */
	private static function open_fieldset( string $anchor, string $legend, bool $help ): void {
		printf(
			'<fieldset id="%1$s"%2$s><legend class="screen-reader-text"><span>%3$s</span></legend>',
			esc_attr( $anchor ),
			$help ? ' aria-describedby="' . esc_attr( $anchor ) . '-help"' : '',
			esc_html( $legend )
		);
	}

	/**
	 * Prints the help text below a group of radio buttons or checkboxes.
	 *
	 * @param string $anchor Element ID of the field.
	 * @param string $text   Help text.
	 */
	private static function print_help( string $anchor, string $text ): void {
		printf( '<p class="description" id="%1$s-help">%2$s</p>', esc_attr( $anchor ), esc_html( $text ) );
	}

	/**
	 * Prints the message about leaving MODE_REDIRECT. The styles show it while
	 * another mode is selected. The status region around it is always displayed.
	 */
	private static function print_leaving(): void {
		echo '<div role="status">';
		wp_admin_notice(
			esc_html( __( 'When you save, Hierarchy Guard stops redirecting old URLs.', 'kiln-hierarchy-guard' ) . ' ' . __( 'The recorded URLs are kept, and redirect again if you switch back.', 'kiln-hierarchy-guard' ) ),
			[
				'type'               => 'warning',
				'additional_classes' => [ 'inline', self::CLASS_LEAVING ],
			]
		);
		echo '</div>';
	}

	/**
	 * Returns the description of a mode.
	 *
	 * @param string                    $mode     One of Settings::MODES.
	 * @param array<string,string>|null $provider The detected redirect plugin, or null.
	 * @return string[] Lines of text.
	 */
	private static function mode_lines( string $mode, ?array $provider ): array {
		return match ( $mode ) {
			Settings::MODE_WARN     => [ self::warn_line() ],
			Settings::MODE_HANDLE   => self::list_lines( $provider ),
			Settings::MODE_REDIRECT => self::redirect_lines( $provider ),
		};
	}

	/**
	 * Returns the description of MODE_WARN.
	 *
	 * @return string
	 */
	private static function warn_line(): string {
		$warning    = __( 'You see a warning, and WordPress does the rest.', 'kiln-hierarchy-guard' );
		$unrecorded = __( 'Old URLs aren’t recorded, so Hierarchy Guard can’t redirect them later.', 'kiln-hierarchy-guard' );
		return implode(
			' ',
			Trash_Handler::trash_is_off()
				? [ $warning, $unrecorded, __( 'The Trash is turned off on this site, so when a page is deleted, WordPress moves its subpages up one level.', 'kiln-hierarchy-guard' ) ]
				: [ $warning, __( 'Subpages of a trashed page stay where they are.', 'kiln-hierarchy-guard' ), $unrecorded ]
		);
	}

	/**
	 * Returns the description of MODE_HANDLE.
	 *
	 * @param array<string,string>|null $provider The detected redirect plugin, or null.
	 * @return string[] Lines of text.
	 */
	private static function list_lines( ?array $provider ): array {
		$name  = $provider['name'] ?? '';
		$lines = [
			self::with_choice(
				'' !== $name
				? /* translators: %s: name of the detected redirect plugin. */
				sprintf( __( 'After each URL change, you get a list of the old and new URLs, with a CSV download, to add in %s.', 'kiln-hierarchy-guard' ), $name )
				: __( 'After each URL change, you get a list of the old and new URLs, with a CSV download, to add in your redirect plugin.', 'kiln-hierarchy-guard' )
			),
		];
		if ( null === $provider && Paths::pretty() ) {
			/* translators: %s: the option “Warn and redirect automatically”; "one" is a redirect plugin. */
			$choose  = sprintf( __( 'If you don’t use one, choose “%s”.', 'kiln-hierarchy-guard' ), Settings::mode_label( Settings::MODE_REDIRECT ) );
			$lines[] = __( 'No redirect plugin was found.', 'kiln-hierarchy-guard' ) . ' ' . $choose;
		}
		return $lines;
	}

	/**
	 * Returns the description of MODE_REDIRECT.
	 *
	 * @param array<string,string>|null $provider The detected redirect plugin, or null.
	 * @return string[] Lines of text.
	 */
	private static function redirect_lines( ?array $provider ): array {
		$lines = [ self::with_choice( __( 'Hierarchy Guard redirects old URLs to the new ones, so you don’t need a redirect plugin.', 'kiln-hierarchy-guard' ) ) ];
		if ( null !== $provider ) {
			$lines[] = self::provider_note( $provider['name'] );
		}
		return $lines;
	}

	/**
	 * Adds the sentence saying that the trash policy applies, unless the Trash is
	 * disabled.
	 *
	 * @param string $text Text after the sentence.
	 * @return string
	 */
	private static function with_choice( string $text ): string {
		return Trash_Handler::trash_is_off() ? $text : __( 'You choose what happens to the subpages of a trashed page.', 'kiln-hierarchy-guard' ) . ' ' . $text;
	}

	/**
	 * Prints a radio button with its description below the label.
	 *
	 * @param string $anchor      Element ID of the field.
	 * @param string $key         One of the Settings::KEY_ constants.
	 * @param string $value       Value of the option.
	 * @param string $label       Label.
	 * @param string $description Description as HTML, or an empty string for none.
	 * @param string $current     The saved value.
	 */
	private static function print_option( string $anchor, string $key, string $value, string $label, string $description, string $current ): void {
		$id = self::option_id( $anchor, $value );
		printf(
			'<div style="margin-bottom:12px"><label><input type="radio" id="%1$s" name="%2$s" value="%3$s" %4$s%5$s> %6$s</label>',
			esc_attr( $id ),
			esc_attr( Settings::OPTION . '[' . $key . ']' ),
			esc_attr( $value ),
			checked( $current, $value, false ),
			'' !== $description ? ' aria-describedby="' . esc_attr( $id ) . '-description"' : '',
			esc_html( $label )
		);
		if ( '' !== $description ) {
			printf(
				'<p class="description" id="%1$s-description" style="margin-top:0;margin-inline-start:24px">%2$s</p>',
				esc_attr( $id ),
				wp_kses(
					$description,
					[
						'br'   => [],
						'code' => [],
					]
				)
			);
		}
		echo '</div>';
	}

	/**
	 * Prints the radio buttons for the trash policy.
	 */
	public function render_trash_policy(): void {
		self::open_fieldset( self::ANCHOR_TRASH_POLICY, __( 'Trashing a page with subpages', 'kiln-hierarchy-guard' ), true );
		foreach ( Settings::policy_copy() as $policy => $copy ) {
			self::print_option( self::ANCHOR_TRASH_POLICY, Settings::KEY_TRASH_POLICY, $policy, $copy['label'], self::policy_description( $policy, $copy['description'] ), Settings::saved_trash_policy() );
		}

		$help = Trash_Handler::trash_is_off()
			? __( 'The Trash is turned off on this site, so deleted pages skip it and their subpages always move up one level.', 'kiln-hierarchy-guard' )
			: __( 'In the Pages list, you can choose another option each time.', 'kiln-hierarchy-guard' ) . ' ' . __( 'Everywhere else, for example in the editor, this option applies without asking.', 'kiln-hierarchy-guard' );
		self::print_help( self::ANCHOR_TRASH_POLICY, $help . self::overridden( Settings::KEY_TRASH_POLICY ) );
		echo '</fieldset>';
	}

	/**
	 * Returns the description of a trash policy, with an example when it changes
	 * URLs.
	 *
	 * @param string $policy One of Settings::POLICIES.
	 * @param string $short  Description from Settings::policy_copy().
	 * @return string HTML.
	 */
	private static function policy_description( string $policy, string $short ): string {
		if ( ! Paths::pretty() ) {
			return esc_html( $short );
		}
		return match ( $policy ) {
			Settings::POLICY_REPARENT       => esc_html( $short ) . ' ' . self::url_example( '/about/jane/' ),
			Settings::POLICY_TRASH_CHILDREN => esc_html( $short ),
			Settings::POLICY_KEEP           => self::keep_description(),
		};
	}

	/**
	 * Returns the description of POLICY_KEEP with an example.
	 *
	 * @return string HTML.
	 */
	private static function keep_description(): string {
		/* translators: "Their" and "them" are the subpages of the page being trashed. */
		$change = esc_html__( 'Their URLs change until you move them.', 'kiln-hierarchy-guard' );
		/* translators: "Their" are the subpages whose URLs changed. */
		$old = esc_html__( 'Their old URLs aren’t recorded.', 'kiln-hierarchy-guard' );
		return $change . ' ' . self::url_example( '/about/team__trashed/jane/' ) . ' ' . $old;
	}

	/**
	 * Returns a sentence with an example of a subpage's URL before and after its
	 * parent is trashed.
	 *
	 * @param string $after The subpage's URL afterwards.
	 * @return string HTML.
	 */
	private static function url_example( string $after ): string {
		return sprintf(
			/* translators: 1: a subpage's URL, such as /about/team/jane/; 2: its URL afterwards, such as /about/jane/; 3: the URL of the trashed page, such as /about/team/. */
			esc_html__( 'For example, %1$s becomes %2$s when you trash %3$s.', 'kiln-hierarchy-guard' ),
			'<code>/about/team/jane/</code>',
			'<code>' . esc_html( $after ) . '</code>',
			'<code>/about/team/</code>'
		);
	}

	/**
	 * Returns a sentence saying that a filter changes the setting.
	 *
	 * @param string $key One of the Settings::KEY_ constants.
	 * @return string The sentence with a leading space, or an empty string.
	 */
	private static function overridden( string $key ): string {
		return Settings::overridden( $key ) ? ' ' . __( 'Code on this site changes this setting.', 'kiln-hierarchy-guard' ) : '';
	}
}
