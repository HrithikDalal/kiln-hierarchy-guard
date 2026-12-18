<?php
/**
 * Scripts for the editor panel, the list screen, the classic editor and the
 * Redirects tab of Settings › Hierarchy Guard.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Admin;

use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\REST\Hierarchy_Controller;
use KilnHierarchyGuard\Redirects\Providers;
use KilnHierarchyGuard\Redirects\Server;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Subtree;
use KilnHierarchyGuard\Trash\Trash_Handler;
use WP_Screen;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Enqueues the compiled bundles from build/ for the editor panel, the list
 * screen, the classic editor and the Redirects tab of Settings › Hierarchy
 * Guard, each with the dependencies its .asset.php file lists and, except
 * the Redirects tab's, which reads only the questions the page prints, its
 * translations and the plugin's settings. A bundle that was never built is
 * skipped, so a checkout without npm still runs. The list-screen bundle
 * loads only when the screen prints something it acts on: a row with
 * subpages, the breadcrumb, a URLs notice or the nudge. In the Tree view its
 * stylesheet, which holds the indents, loads in the head.
 */
final class Assets {

	public const HANDLE_PREFIX = 'kiln-hierarchy-guard-';

	/**
	 * Providers.
	 *
	 * @var Providers
	 */
	private Providers $providers;

	/**
	 * Plugin directory holding build/.
	 *
	 * @var string
	 */
	private string $dir;

	/**
	 * Whether the list screen asked for its script.
	 *
	 * @var bool
	 */
	private bool $wanted = false;

	/**
	 * Whether the Tree view asked for the tree's script.
	 *
	 * @var bool
	 */
	private bool $tree = false;

	/**
	 * Constructor.
	 *
	 * @param Providers $providers Redirect plugin detection.
	 * @param string    $dir       Plugin directory holding build/.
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
		add_action( List_Table::SCRIPT, [ $this, 'want_list_table' ] );
		add_action( Tree_View::SCRIPT, [ $this, 'want_tree' ] );
		add_action( 'admin_footer', [ $this, 'enqueue_list_table' ] );
	}

	/**
	 * Notes that the list screen printed something its script acts on.
	 */
	public function want_list_table(): void {
		$this->wanted = true;
	}

	/**
	 * Notes that the Tree view loads, which needs the tree's script too.
	 */
	public function want_tree(): void {
		$this->tree = true;
	}

	/**
	 * Enqueues the list-screen script in the footer, if the screen asked for
	 * it, and in the Tree view the tree's after it, sharing its settings.
	 * Footer scripts and late styles enqueued here still print.
	 */
	public function enqueue_list_table(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $this->wanted || ! $screen instanceof WP_Screen || 'edit' !== $screen->base || ! Post_Types::is_supported( (string) $screen->post_type ) ) {
			return;
		}
		// Quick Edit's script defines the object the list-table script wraps.
		$this->enqueue( 'list-table', [ 'jquery', 'inline-edit-post' ] );
		if ( $this->tree ) {
			// Its strings are its own; the settings it reads print once, with the list's bundle.
			$this->enqueue( 'tree', [ self::HANDLE_PREFIX . 'list-table' ], false );
		}
	}

	/**
	 * The editor panel, for supported types, and in the Site Editor, whose
	 * Pages screen edits pages too: there the screen names no post type, and
	 * the panel acts only while the page it edits is of a supported type.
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
	 * The classic-editor script where the block editor is off, and the
	 * Redirects tab's script, which asks before a Delete.
	 *
	 * @param mixed $hook_suffix Admin page.
	 */
	public function enqueue_admin( $hook_suffix ): void {
		if ( Settings_Page::screen() === $hook_suffix && Settings_Page::TAB_REDIRECTS === Settings_Page::current_tab() ) {
			// It reads only the questions the page prints: no settings, no strings.
			$this->enqueue( 'redirects', [], false, false );
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen instanceof WP_Screen || ! Post_Types::is_supported( (string) $screen->post_type ) ) {
			return;
		}
		if ( 'edit.php' === $hook_suffix ) {
			// In the head, so the Hierarchy column's width and the Tree view's indents are there as the rows paint; the script follows in the footer when the screen asks for it.
			$this->enqueue_style( 'list-table' );
		}
		if ( in_array( $hook_suffix, [ 'post.php', 'post-new.php' ], true ) && ! $screen->is_block_editor() ) {
			// It binds a jQuery submit handler, which core's own handler runs after.
			$this->enqueue( 'classic', [ 'jquery' ] );
		}
	}

	/**
	 * Enqueues one bundle with its styles and, unless told otherwise, its
	 * translations and settings.
	 *
	 * @param string   $name     Bundle name, as in build/{name}.js.
	 * @param string[] $extra    Script handles the bundle uses without importing them.
	 * @param bool     $settings Whether the bundle reads window.kilnHierarchyGuard printed before it.
	 * @param bool     $strings  Whether the bundle has strings to translate.
	 * @return bool Whether the bundle was built and enqueued.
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
			wp_add_inline_script( $handle, 'window.kilnHierarchyGuard = ' . wp_json_encode( $this->config() ) . ';', 'before' );
		}
		$this->style( $name, $deps, $asset['version'] );

		return true;
	}

	/**
	 * Enqueues one bundle's styles alone, as its script would.
	 *
	 * @param string $name Bundle name, as in build/{name}.css.
	 * @return bool Whether the bundle was built.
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
	 * A built bundle's dependencies and version, from its .asset.php file, or
	 * null when it was never built.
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
	 * Enqueues a bundle's stylesheet, with its right-to-left build, and the
	 * components' styles when the bundle uses them.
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
				// The build's mirrored stylesheet, {name}-rtl.css, loads in its place right to left.
				wp_style_add_data( $handle, 'rtl', 'replace' );
			}
		} elseif ( [] !== $styles ) {
			wp_enqueue_style( 'wp-components' );
		}
	}

	/**
	 * The post type of the screen the bundles load on, '' for none.
	 *
	 * @return string
	 */
	private static function screen_type(): string {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen instanceof WP_Screen ? (string) $screen->post_type : '';
	}

	/**
	 * What every bundle needs to know about the site, keyed by the
	 * Contract's CONFIG_ names.
	 *
	 * @return array<string,mixed>
	 */
	public function config(): array {
		$provider = $this->providers->detect();
		return [
			Contract::CONFIG_NAMESPACE   => Hierarchy_Controller::NAMESPACE,
			Contract::CONFIG_SERVED      => Server::serves( self::screen_type() ),
			Contract::CONFIG_URLS_CHANGE => Paths::pretty(),
			Contract::CONFIG_PROVIDER    => Providers::described( $provider ),
			Contract::CONFIG_SETUP_URL   => Notices::setup_url( $provider ),
			// With the Trash off no setting changes what deleting a page does, so none is offered.
			Contract::CONFIG_POLICY_URL  => current_user_can( Settings_Page::CAPABILITY ) && ! Trash_Handler::trash_is_off() ? Settings_Page::policy_url() : '',
			Contract::CONFIG_POLICY      => Settings::trash_policy(),
			Contract::CONFIG_POLICY_COPY => Settings::policy_copy(),
			Contract::CONFIG_POST_TYPES  => Post_Types::supported(),
			Contract::CONFIG_CAP         => Subtree::count_cap(),
			Contract::CONFIG_LOCALE      => str_replace( '_', '-', get_user_locale() ),
			Contract::CONFIG_REST_NONCE  => wp_create_nonce( 'wp_rest' ),
			Contract::CONFIG_REST_URL    => esc_url_raw( rest_url() ),
		];
	}
}
