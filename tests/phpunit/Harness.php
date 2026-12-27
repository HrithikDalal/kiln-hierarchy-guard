<?php
/**
 * Helpers for the PHPUnit tests.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Admin\Notices;
use KilnHierarchyGuard\Export\Csv;
use KilnHierarchyGuard\Trash\Change_Log;
use KilnHierarchyGuard\Trash\Operations;
use KilnHierarchyGuard\Trash\Trash_Handler;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Simulates requests, background jobs and database failures.
 */
final class Harness {

	/**
	 * Starts a new request: stores the current change, resets the trash handler's
	 * time budget and forgets the restored pages.
	 */
	public static function new_request(): void {
		$handler = self::handler();
		if ( null !== $handler ) {
			$handler->recount_kept();
			self::fresh_budget( $handler );
		}
		Change_Log::flush();
		self::set( Change_Log::class, null, 'current', [] );
		foreach ( self::hooked( 'untrashed_post', Notices::class ) as $notices ) {
			self::set( Notices::class, $notices, 'restored', [] );
		}
	}

	/**
	 * Returns the objects of a class that are hooked with priority 10.
	 *
	 * @param string       $hook  Hook name.
	 * @param class-string $type Class name.
	 * @return object[]
	 */
	private static function hooked( string $hook, string $type ): array {
		global $wp_filter;
		$callbacks = isset( $wp_filter[ $hook ] ) ? $wp_filter[ $hook ]->callbacks[10] ?? [] : [];
		$objects   = array_map( static fn( array $callback ) => is_array( $callback['function'] ) ? $callback['function'][0] : null, $callbacks );
		return array_filter( $objects, static fn( $item ): bool => $item instanceof $type );
	}

	/**
	 * Returns redirects as a CSV file.
	 *
	 * @param string                                                  $layout One of the Csv::LAYOUTS names.
	 * @param array<int,array{old:string,new:string,temporary?:bool}> $pairs  Redirects.
	 * @return string
	 */
	public static function csv( string $layout, array $pairs ): string {
		$stream = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Writes to memory.
		foreach ( Csv::rows( $layout, $pairs ) as $row ) {
			fputcsv( $stream, $row, ',', '"', '' );
		}
		rewind( $stream );
		return (string) stream_get_contents( $stream );
	}

	/**
	 * Returns the query vars that core passes to the request filter on the list
	 * screen, based on $_GET.
	 *
	 * @return array<string,mixed>
	 */
	public static function list_vars(): array {
		$sort = $_GET['orderby'] ?? '';
		$vars = [
			'post_type'      => 'page',
			'post_status'    => in_array( $_GET['post_status'] ?? '', get_post_stati(), true ) ? $_GET['post_status'] : '',
			'orderby'        => $sort,
			'order'          => $_GET['order'] ?? '',
			'posts_per_page' => 20,
		];
		if ( '' === $sort ) {
			$vars = array_merge(
				$vars,
				[
					'orderby'                => 'menu_order title',
					'order'                  => 'asc',
					'posts_per_page'         => -1,
					'posts_per_archive_page' => -1,
					'fields'                 => 'id=>parent',
				]
			);
		}
		foreach ( (array) apply_filters( 'query_vars', ( new \WP() )->public_query_vars ) as $name ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter.
			if ( ! isset( $vars[ $name ] ) && isset( $_GET[ $name ] ) ) {
				$vars[ $name ] = is_array( $_GET[ $name ] ) ? $_GET[ $name ] : (string) $_GET[ $name ];
			}
		}
		return $vars;
	}

	/**
	 * Opens a page of the list for the request in $_GET with core's list table, and
	 * returns what it displays.
	 *
	 * @param int $paged Page number.
	 * @return array{rows:int,items:int,pages:int} Number of rows, items and pages.
	 */
	public static function list_totals( int $paged ): array {
		require_once ABSPATH . 'wp-admin/includes/class-wp-posts-list-table.php';
		$server                 = $_SERVER;
		$_SERVER['REQUEST_URI'] = '/wp-admin/edit.php';
		$_SERVER['PHP_SELF']    = '/wp-admin/edit.php';
		$_GET['paged']          = (string) $paged;
		$_REQUEST['paged']      = (string) $paged;
		// Core doesn't redirect to the last page in an Ajax request.
		add_filter( 'wp_doing_ajax', '__return_true' );
		try {
			$table = new \WP_Posts_List_Table( [ 'screen' => 'edit-page' ] );
			$table->prepare_items();
			return [
				'rows'  => count( $GLOBALS['wp_query']->posts ),
				'items' => (int) $table->get_pagination_arg( 'total_items' ),
				'pages' => (int) $table->get_pagination_arg( 'total_pages' ),
			];
		} finally {
			remove_filter( 'wp_doing_ajax', '__return_true' );
			unset( $_GET['paged'], $_REQUEST['paged'] );
			$_SERVER = $server;
		}
	}

	/**
	 * Returns the trash handler that the plugin hooked.
	 *
	 * @return Trash_Handler|null Null when none is hooked.
	 */
	public static function handler(): ?Trash_Handler {
		return array_values( self::hooked( 'trashed_post', Trash_Handler::class ) )[0] ?? null;
	}

	/**
	 * Resets the time budget of a trash handler.
	 *
	 * @param Trash_Handler $handler Trash handler.
	 */
	public static function fresh_budget( Trash_Handler $handler ): void {
		self::set(
			Trash_Handler::class,
			$handler,
			'spent',
			[
				'moves' => 0,
				'calls' => 0,
			]
		);
	}

	/**
	 * Runs a job until it is finished.
	 *
	 * @param Operations          $operations Operations.
	 * @param array<string,mixed> $job        Job.
	 * @return array<string,mixed> Finished job.
	 */
	public static function run_job( Operations $operations, array $job ): array {
		for ( $i = 0; $i < 10000 && empty( $job['finished'] ); $i++ ) {
			$job = $operations->step( $job, Operations::threshold(), Operations::core_threshold() );
		}
		return $job;
	}

	/**
	 * Runs a callback while some queries fail.
	 *
	 * @param callable $fails Whether a query fails: fn( string $query ): bool.
	 * @param callable $run   Callback.
	 * @return mixed Return value of the callback.
	 */
	public static function while_failing( callable $fails, callable $run ) {
		global $wpdb;

		$break  = static fn( string $query ): string => $fails( $query ) ? 'SELECT nope FROM nowhere' : $query;
		$errors = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );
		try {
			return $run();
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $errors );
		}
	}

	/**
	 * Runs a callback without a database connection. After template_redirect has
	 * started, wpdb returns false for each query instead of stopping the request.
	 * The connection and the error reporting are restored afterwards.
	 *
	 * @param callable $run Callback.
	 * @return mixed Return value of the callback.
	 */
	public static function while_disconnected( callable $run ) {
		global $wpdb, $wp_actions;

		$dbh     = $wpdb->dbh;
		$ready   = $wpdb->ready;
		$errors  = error_reporting(); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- Restored below.
		$retries = $wpdb->reconnect_retries;
		// Mark template_redirect as started.
		$started                         = $wp_actions['template_redirect'] ?? null;
		$wp_actions['template_redirect'] = max( 1, (int) $started );
		$wpdb->reconnect_retries         = 0;
		$wpdb->dbh                       = null;
		try {
			return $run();
		} finally {
			error_reporting( $errors ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- Restores the original value.
			$wpdb->dbh               = $dbh;
			$wpdb->ready             = $ready;
			$wpdb->reconnect_retries = $retries;
			if ( null === $started ) {
				unset( $wp_actions['template_redirect'] );
			} else {
				$wp_actions['template_redirect'] = $started;
			}
		}
	}

	/**
	 * Sets a private property.
	 *
	 * @param string      $class_name Class.
	 * @param object|null $instance   Object, or null for a static property.
	 * @param string      $property   Property.
	 * @param mixed       $value      Value.
	 */
	private static function set( string $class_name, ?object $instance, string $property, $value ): void {
		$reflection = new ReflectionProperty( $class_name, $property );
		self::open( $reflection );
		$reflection->setValue( $instance, $value );
	}

	/**
	 * Makes a private property or method accessible in PHP 8.0. Later versions
	 * don't need it, and PHP 8.5 deprecates the call.
	 *
	 * @param ReflectionProperty|ReflectionMethod $member Property or method.
	 */
	public static function open( $member ): void {
		if ( PHP_VERSION_ID < 80100 ) {
			$member->setAccessible( true );
		}
	}

	/**
	 * Returns PHP's error message for a match expression without an arm for a
	 * value. The wording depends on the PHP version.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function unhandled_match( string $value ): string {
		try {
			return match ( $value ) {
				'' => '',
			};
		} catch ( \UnhandledMatchError $e ) {
			return $e->getMessage();
		}
	}
}
