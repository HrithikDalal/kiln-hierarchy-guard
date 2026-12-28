<?php
/**
 * Loads the plugin's admin scripts and styles.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Admin;

use KilnHierarchyGuard\Database_Read;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\REST\Hierarchy_Controller;
use KilnHierarchyGuard\Redirects\Providers;
use KilnHierarchyGuard\Redirects\Server;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Subtree;
use KilnHierarchyGuard\Trash\Trash_Handler;
use WP_Post;
use WP_Screen;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Enqueues the bundles in build/ on the admin screens that use them. A bundle
 * that hasn't been built is skipped.
 */
final class Assets {

	public const HANDLE_PREFIX = 'kiln-hierarchy-guard-';

	/**
	 * Redirect plugin detection.
	 *
	 * @var Providers
	 */
	private Providers $providers;

	/**
	 * Plugin directory that contains build/.
	 *
	 * @var string
	 */
	private string $dir;

	/**
	 * Whether the list screen needs the list-table script.
	 *
	 * @var bool
	 */
	private bool $wanted = false;

	/**
	 * Whether the list screen needs the tree script.
	 *
	 * @var bool
	 */
	private bool $tree = false;

	/**
	 * Constructor.
	 *
	 * @param Providers $providers Redirect plugin detection.
	 * @param string    $dir       Plugin directory that contains build/.
	 */
	public function __construct( Providers $providers, string $dir = KILN_HIERARCHY_GUARD_DIR ) {
		$this->providers = $providers;
		$this->dir       = rtrim( $dir, '/\\' );
	}

	/**
	 * Hooks into core.
	 */
	public function register(): void {
		add_action( 'enqueue_block_editor_assets', [ $this, 'enqueue_editor' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_admin' ] );
		add_action( 'kiln_hierarchy_guard_list_script', [ $this, 'want_list_table' ] );
		add_action( 'kiln_hierarchy_guard_tree_script', [ $this, 'want_tree' ] );
		add_action( 'admin_footer', [ $this, 'enqueue_list_table' ] );
	}

	/**
	 * Marks the list-table script as needed.
	 */
	public function want_list_table(): void {
		$this->wanted = true;
	}

	/**
	 * Marks the tree script as needed.
	 */
	public function want_tree(): void {
		$this->tree = true;
	}

	/**
	 * Enqueues the list-table script, and the tree script in the Tree view, in the
	 * footer.
	 */
	public function enqueue_list_table(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $this->wanted || ! $screen instanceof WP_Screen || 'edit' !== $screen->base || ! Post_Types::is_supported( (string) $screen->post_type ) ) {
			return;
		}
		// The script extends the object defined by core's inline-edit-post.
		$this->enqueue( 'list-table', [ 'jquery', 'inline-edit-post' ] );
		if ( $this->tree ) {
			// The tree script uses the settings printed for list-table.
			$this->enqueue( 'tree', [ self::HANDLE_PREFIX . 'list-table' ], false );
		}
	}

	/**
	 * Enqueues the editor panel script. The Site Editor's screen has no post type,
	 * so the script checks the edited page itself.
	 */
	public function enqueue_editor(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen instanceof WP_Screen ) {
			return;
		}
		if ( 'site-editor' !== $screen->base && ! Post_Types::is_supported( (string) $screen->post_type ) ) {
			return;
		}
		$this->enqueue( 'editor' );
	}

	/**
	 * Enqueues the list-table styles, the classic editor script and the Redirects
	 * tab script on their screens.
	 *
	 * @param mixed $hook_suffix Current admin page.
	 */
	public function enqueue_admin( $hook_suffix ): void {
		if ( '' !== $hook_suffix && Settings_Page::redirects_screen() === $hook_suffix ) {
			// This script uses no settings or translations.
			$this->enqueue( 'redirects', [], false, false );
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen instanceof WP_Screen || ! Post_Types::is_supported( (string) $screen->post_type ) ) {
			return;
		}
		if ( 'edit.php' === $hook_suffix ) {
			// Loaded in the head to avoid a layout shift.
			$this->enqueue_style( 'list-table' );
		}
		if ( in_array( $hook_suffix, [ 'post.php', 'post-new.php' ], true ) && ! $screen->is_block_editor() ) {
			// The script adds a jQuery submit handler.
			$this->enqueue( 'classic', [ 'jquery' ] );
		}
	}

	/**
	 * Enqueues a bundle's script, translations, settings and styles.
	 *
	 * @param string   $name     Bundle name, as in build/{name}.js.
	 * @param string[] $extra    Additional script dependencies.
	 * @param bool     $settings Whether to print window.kilnHierarchyGuard before the script.
	 * @param bool     $strings  Whether the script has translatable strings.
	 * @return bool False when the bundle hasn't been built.
	 */
	public function enqueue( string $name, array $extra = [], bool $settings = true, bool $strings = true ): bool {
		$asset = $this->asset( $name );
		if ( null === $asset ) {
			return false;
		}

		$handle = self::HANDLE_PREFIX . $name;
		$deps   = array_values( array_unique( array_merge( $asset['dependencies'], $extra ) ) );
		$url    = plugins_url( 'build/' . $name . '.js', $this->dir . '/kiln-hierarchy-guard.php' );

		wp_enqueue_script( $handle, $url, $deps, $asset['version'], true );
		if ( $strings ) {
			wp_set_script_translations( $handle, 'kiln-hierarchy-guard' );
		}
		if ( $settings ) {
			wp_add_inline_script( $handle, 'window.kilnHierarchyGuard = ' . wp_json_encode( $this->config(), JSON_HEX_TAG | JSON_UNESCAPED_SLASHES ) . ';', 'before' );
		}
		$this->style( $name, $deps, $asset['version'] );

		return true;
	}

	/**
	 * Enqueues only a bundle's styles.
	 *
	 * @param string $name Bundle name, as in build/{name}.css.
	 * @return bool False when the bundle hasn't been built.
	 */
	public function enqueue_style( string $name ): bool {
		$asset = $this->asset( $name );
		if ( null === $asset ) {
			return false;
		}
		$this->style( $name, $asset['dependencies'], $asset['version'] );
		return true;
	}

	/**
	 * Returns a bundle's dependencies and version from its .asset.php file, or null
	 * when it hasn't been built.
	 *
	 * @param string $name Bundle name.
	 * @return array{dependencies:string[],version:string}|null
	 */
	private function asset( string $name ): ?array {
		$asset_file = $this->dir . '/build/' . $name . '.asset.php';
		if ( ! is_readable( $asset_file ) ) {
			return null;
		}
		$asset = require $asset_file;
		if ( ! is_array( $asset ) ) {
			return null;
		}
		return [
			'dependencies' => array_map( 'strval', (array) ( $asset['dependencies'] ?? [] ) ),
			'version'      => (string) ( $asset['version'] ?? KILN_HIERARCHY_GUARD_VERSION ),
		];
	}

	/**
	 * Enqueues a bundle's stylesheet, and the wp-components styles if the bundle
	 * needs them.
	 *
	 * @param string   $name    Bundle name.
	 * @param string[] $deps    The bundle's script dependencies.
	 * @param string   $version Build version.
	 */
	private function style( string $name, array $deps, string $version ): void {
		$handle = self::HANDLE_PREFIX . $name;
		$styles = in_array( 'wp-components', $deps, true ) ? [ 'wp-components' ] : [];
		if ( is_readable( $this->dir . '/build/' . $name . '.css' ) ) {
			wp_enqueue_style( $handle, plugins_url( 'build/' . $name . '.css', $this->dir . '/kiln-hierarchy-guard.php' ), $styles, $version );
			if ( is_readable( $this->dir . '/build/' . $name . '-rtl.css' ) ) {
				// Load {name}-rtl.css instead in right-to-left languages.
				wp_style_add_data( $handle, 'rtl', 'replace' );
			}
		} elseif ( [] !== $styles ) {
			wp_enqueue_style( 'wp-components' );
		}
	}

	/**
	 * Returns the current screen's post type, or an empty string.
	 *
	 * @return string
	 */
	private static function screen_type(): string {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen instanceof WP_Screen ? (string) $screen->post_type : '';
	}

	/**
	 * Checks whether the page open in the block editor has subpages and the user can
	 * trash it.
	 *
	 * @return bool False on other screens, or when the subpages could not be read.
	 */
	private static function has_subpages(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post   = get_post();
		if ( ! $screen instanceof WP_Screen || 'post' !== $screen->base || ! $screen->is_block_editor() || ! $post instanceof WP_Post || ! current_user_can( 'delete_post', $post->ID ) ) {
			return false;
		}
		return Database_Read::twice( static fn(): bool => Subtree::has_live_children( (int) $post->ID, (string) $post->post_type ), false );
	}

	/**
	 * Returns the settings passed to the scripts, keyed by the Contract::CONFIG_
	 * constants.
	 *
	 * @return array<string,mixed>
	 */
	public function config(): array {
		$provider = $this->providers->detect();
		return [
			Contract::CONFIG_NAMESPACE    => Hierarchy_Controller::NAMESPACE,
			Contract::CONFIG_SERVED       => Server::serves( self::screen_type() ),
			Contract::CONFIG_RECORDED     => ! Settings::only_warns(),
			Contract::CONFIG_URLS_CHANGE  => Paths::pretty(),
			Contract::CONFIG_HAS_SUBPAGES => self::has_subpages(),
			Contract::CONFIG_PROVIDER     => Providers::described( $provider ),
			Contract::CONFIG_SETUP_URL    => Notices::setup_url( $provider ),
			// The trash policy has no effect when the Trash is turned off.
			Contract::CONFIG_POLICY_URL   => current_user_can( Settings_Page::CAPABILITY ) && ! Trash_Handler::trash_is_off() ? Settings_Page::policy_url() : '',
			Contract::CONFIG_POLICY       => Settings::applied_trash_policy(),
			Contract::CONFIG_POLICY_COPY  => Settings::policy_copy(),
			Contract::CONFIG_POST_TYPES   => Post_Types::supported(),
			Contract::CONFIG_CAP          => Subtree::count_cap(),
			Contract::CONFIG_LOCALE       => str_replace( '_', '-', get_user_locale() ),
		];
	}
}
