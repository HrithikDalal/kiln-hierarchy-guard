<?php
/**
 * Plugin bootstrap.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates the plugin's objects and registers their hooks.
 */
final class Plugin {

	public const VERSION_OPTION = 'kiln_hierarchy_guard_version';
	public const NETWORK_OPTION = 'kiln_hierarchy_guard_network_setup';

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Whether register() has run.
	 *
	 * @var bool
	 */
	private bool $registered = false;

	/**
	 * Objects created by register(), keyed by class name.
	 *
	 * @var array<string,object>
	 */
	private array $services = [];

	/**
	 * Returns the shared instance.
	 *
	 * @return Plugin
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Returns one of the plugin's registered objects, for example to unhook it:
	 *
	 * remove_action( 'template_redirect', [ Plugin::instance()->get( Redirects\Server::class ), 'maybe_redirect' ], Redirects\Server::PRIORITY );
	 *
	 * @since 1.0.0
	 *
	 * @param string $class_name Class name, such as Redirects\Server::class.
	 * @return object|null Null, with a _doing_it_wrong() notice, for a class the plugin keeps no object of.
	 */
	public function get( string $class_name ): ?object {
		$class_name = ltrim( $class_name, '\\' );
		if ( ! isset( $this->services[ $class_name ] ) ) {
			/* translators: %s: the class name asked for, such as KilnHierarchyGuard\Redirects\Server. */
			_doing_it_wrong( __METHOD__, esc_html( sprintf( __( 'Hierarchy Guard keeps no object of the class %s.', 'kiln-hierarchy-guard' ), $class_name ) ), '1.0.0' );
			return null;
		}
		return $this->services[ $class_name ];
	}

	/**
	 * Stores an object so that get() can return it.
	 *
	 * @template T of object
	 * @param T $service The object.
	 * @return T
	 */
	private function keep( object $service ): object {
		$this->services[ get_class( $service ) ] = $service;
		return $service;
	}

	/**
	 * Sets up the current site: schedules the events it needs and stores the plugin
	 * version.
	 */
	public static function setup(): void {
		Batch\Processor::activate();
		Recent_Records::schedule_rebuild();
		Compat\Yoast::resume();
		try {
			Former_Paths::store_marked();
		} catch ( Read_Failed | Write_Failed $e ) {
			Option_Writer::report( __METHOD__, $e );
		}
		update_option( self::VERSION_OPTION, KILN_HIERARCHY_GUARD_VERSION, true );
		if ( is_multisite() ) {
			update_option( self::NETWORK_OPTION, self::network_activated(), true );
		}
	}

	/**
	 * Clears the plugin's scheduled events, on every site when deactivated for the
	 * network.
	 *
	 * @param mixed $network_wide Whether the plugin is deactivated for the whole network.
	 */
	public static function deactivate( $network_wide ): void {
		if ( ! is_multisite() || ! $network_wide ) {
			self::clear_events();
			return;
		}
		$sites = get_sites(
			[
				'fields' => 'ids',
				'number' => 0,
			]
		);
		foreach ( $sites as $site ) {
			switch_to_blog( (int) $site );
			self::clear_events();
			restore_current_blog();
		}
	}

	/**
	 * Clears the plugin's scheduled events on the current site.
	 */
	private static function clear_events(): void {
		Batch\Processor::deactivate();
		Recent_Records::unschedule_rebuild();
		Compat\Yoast::unschedule();
	}

	/**
	 * Runs setup() when the stored version is out of date, or when the plugin was
	 * network-activated after this site was set up. Core runs the activation hook
	 * on one site of a network only.
	 */
	public static function maybe_upgrade(): void {
		if ( KILN_HIERARCHY_GUARD_VERSION !== get_option( self::VERSION_OPTION ) || ( is_multisite() && self::network_activated() !== (int) get_option( self::NETWORK_OPTION, 0 ) ) ) {
			self::setup();
		}
	}

	/**
	 * Returns the time the plugin was network-activated, or 0 when it isn't
	 * network-active.
	 *
	 * @return int
	 */
	private static function network_activated(): int {
		$sitewide = get_site_option( 'active_sitewide_plugins', [] );
		return is_array( $sitewide ) ? (int) ( $sitewide[ plugin_basename( KILN_HIERARCHY_GUARD_FILE ) ] ?? 0 ) : 0;
	}

	/**
	 * Registers all hooks. Only the first call has an effect.
	 */
	public function register(): void {
		if ( $this->registered ) {
			return;
		}
		$this->registered = true;

		add_action( 'registered_post_type', [ Post_Types::class, 'reset' ] );
		add_action( 'unregistered_post_type', [ Post_Types::class, 'reset' ] );
		add_action( 'update_option_' . Settings::OPTION, [ Post_Types::class, 'reset' ] );
		add_action( 'add_option_' . Settings::OPTION, [ Post_Types::class, 'reset' ] );
		add_action( 'delete_option_' . Settings::OPTION, [ Post_Types::class, 'reset' ] );
		add_action( 'switch_blog', [ Post_Types::class, 'reset' ] );
		add_action( 'switch_blog', [ Redirects\Providers::class, 'reset' ] );

		// Remove entries from the newest-records list when their post meta is deleted.
		add_action( 'deleted_post_meta', [ Recent_Records::class, 'on_deleted_meta' ], 10, 3 );
		add_action( 'before_delete_post', [ Recent_Records::class, 'begin_delete' ], PHP_INT_MIN, 2 );
		add_action( 'delete_post', [ Recent_Records::class, 'end_delete' ], PHP_INT_MAX );
		// Finish a deletion that another plugin stopped before delete_post.
		add_action( 'shutdown', [ Recent_Records::class, 'close_stale' ] );
		// Daily rebuild of the newest-records list.
		add_action( Recent_Records::REBUILD_HOOK, [ Recent_Records::class, 'rebuild' ] );
		add_action( 'admin_init', [ self::class, 'maybe_upgrade' ] );

		$ledger    = $this->keep( new Ledger() );
		$log       = $this->keep( new Trash\Change_Log() );
		$providers = $this->keep( new Redirects\Providers() );
		$this->keep( new Change_Listener( $ledger, $log ) )->register();
		$this->keep( new Redirects\Server( new Redirects\Resolver( $ledger ) ) )->register();
		add_action( 'init', [ Settings::class, 'register_option' ] );
		$this->keep( new Admin\Settings_Page( $providers, new Redirects\Records( $ledger ) ) )->register();
		$this->keep( new Trash\Markers() )->register();
		$this->keep( new Meta_Guard() )->register();

		$queue      = $this->keep( new Batch\Queue() );
		$operations = $this->keep( new Trash\Operations( $ledger, new Trash\Mover() ) );
		$processor  = $this->keep( new Batch\Processor( $queue, $operations, $log ) );
		$processor->register();
		add_action( 'switch_blog', [ $queue, 'forget_queued' ] );
		$this->keep( new Trash\Trash_Handler( $operations, $queue, $log ) )->register();
		Trash\Request::register();
		$this->keep( new Compat\Yoast() )->register();

		$pairs    = $this->keep( new Redirects\Pairs() );
		$overview = $this->keep( new Overview( $providers, $log ) );
		$notices  = $this->keep( new Admin\Notices( $log, $queue, $pairs, $providers ) );
		$notices->register();
		$tree = $this->keep( new Admin\Tree_View() );
		$tree->register();
		$this->keep( new Admin\Unplaced_Pages( $tree ) )->register();
		$this->keep( new Admin\List_Table( $tree ) )->register();
		$this->keep( new REST\Hierarchy_Controller( $overview ) )->register();
		$this->keep( new Admin\Trash_Choice() )->register();
		$changes = $this->keep( new REST\Changes_Controller( $log, $pairs, $notices ) );
		$changes->register();
		$this->keep( new Admin\Csv_Download( $changes, $pairs ) )->register();
		$this->keep( new Admin\Meta_Box( $overview ) )->register();
		$this->keep( new Admin\Assets( $providers ) )->register();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'kiln-hierarchy-guard', new Batch\CLI_Command( $queue, $processor ) );
		}
	}
}
