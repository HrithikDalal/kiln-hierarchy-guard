<?php
/**
 * What tests do between two requests that one PHP process runs.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Export\Csv;
use KilnHierarchyGuard\Trash\Change_Log;
use KilnHierarchyGuard\Trash\Operations;
use KilnHierarchyGuard\Trash\Trash_Handler;
use ReflectionProperty;

/**
 * The plugin has no long-running process, so it never starts a new
 * request within one; tests that run several requests in one process do
 * it here.
 */
final class Harness {

	/**
	 * Starts a new request: for the change log, what the last one recorded
	 * is written, and the next record() begins a new change; the plugin's
	 * trash handler has its whole inline budget again.
	 */
	public static function new_request(): void {
		Change_Log::flush();
		self::set( Change_Log::class, null, 'current', [] );
		$handler = self::handler();
		if ( null !== $handler ) {
			self::fresh_budget( $handler );
		}
	}

	/**
	 * The CSV file of pairs in a layout, as Csv_Download writes it.
	 *
	 * @param string                                                  $layout One of the Csv::LAYOUTS names.
	 * @param array<int,array{old:string,new:string,temporary?:bool}> $pairs  Pairs.
	 * @return string
	 */
	public static function csv( string $layout, array $pairs ): string {
		$stream = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Memory, not a file.
		foreach ( Csv::rows( $layout, $pairs ) as $row ) {
			fputcsv( $stream, $row, ',', '"', '' ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fputcsv -- Writes to memory.
		}
		rewind( $stream );
		return (string) stream_get_contents( $stream );
	}

	/**
	 * The query vars core hands the request filter on the list screen for the
	 * request in $_GET: what wp_edit_posts_query() asks for, then every query
	 * var core reads from the request, text as text.
	 *
	 * @return array<string,mixed>
	 */
	public static function list_vars(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- The request a test built, read as core reads it.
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
		foreach ( (array) apply_filters( 'query_vars', ( new \WP() )->public_query_vars ) as $name ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter, run as core runs it.
			if ( ! isset( $vars[ $name ] ) && isset( $_GET[ $name ] ) ) {
				$vars[ $name ] = is_array( $_GET[ $name ] ) ? $_GET[ $name ] : (string) $_GET[ $name ];
			}
		}
		// phpcs:enable
		return $vars;
	}

	/**
	 * The trash handler the plugin hooked, as a request has it.
	 *
	 * @return Trash_Handler|null Null when none is hooked.
	 */
	public static function handler(): ?Trash_Handler {
		global $wp_filter;
		foreach ( isset( $wp_filter['trashed_post'] ) ? $wp_filter['trashed_post']->callbacks[10] ?? [] : [] as $callback ) {
			if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof Trash_Handler ) {
				return $callback['function'][0];
			}
		}
		return null;
	}

	/**
	 * Starts a fresh inline budget on a handler, as a new request has.
	 *
	 * @param Trash_Handler $handler The handler.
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
	 * Runs a job to completion in this process with the default budgets.
	 *
	 * @param Operations          $operations Operations.
	 * @param array<string,mixed> $job        Job.
	 * @return array<string,mixed> The finished job.
	 */
	public static function run_job( Operations $operations, array $job ): array {
		for ( $i = 0; $i < 10000 && empty( $job['finished'] ); $i++ ) {
			$job = $operations->step( $job, Operations::threshold(), Operations::core_threshold() );
		}
		return $job;
	}

	/**
	 * Runs code while every query a predicate picks fails, as a lock wait
	 * timeout or a dropped connection fails it: the database reports an
	 * error and the query returns nothing.
	 *
	 * @param callable $fails Whether a query fails: fn( string $query ): bool.
	 * @param callable $run   The code to run.
	 * @return mixed What $run returned.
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
	 * Runs code while the database connection is gone and can't be made
	 * again, past the start of template_redirect, as the server runs: core's
	 * wpdb then answers every query false without an error message, for
	 * once template_redirect has begun it no longer stops the request. The
	 * connection, still in its test transaction, is put back after, and so
	 * are the warnings core stops reporting under WP_DEBUG while it tries to
	 * connect, which it reports again only from a try it no longer makes.
	 *
	 * @param callable $run The code to run.
	 * @return mixed What $run returned.
	 */
	public static function while_disconnected( callable $run ) {
		global $wpdb, $wp_actions;

		$dbh     = $wpdb->dbh;
		$ready   = $wpdb->ready;
		$errors  = error_reporting(); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- Read, to put back.
		$retries = $wpdb->reconnect_retries;
		$started = $wp_actions['template_redirect'] ?? null;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Counted as begun, as for the server's own callback, and put back below.
		$wp_actions['template_redirect'] = max( 1, (int) $started );
		$wpdb->reconnect_retries         = 0;
		$wpdb->dbh                       = null;
		try {
			return $run();
		} finally {
			error_reporting( $errors ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting,WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- Put back as it was.
			$wpdb->dbh               = $dbh;
			$wpdb->ready             = $ready;
			$wpdb->reconnect_retries = $retries;
			if ( null === $started ) {
				unset( $wp_actions['template_redirect'] );
			} else {
				$wp_actions['template_redirect'] = $started; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Put back as it was.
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
		$reflection->setAccessible( true );
		$reflection->setValue( $instance, $value );
	}
}
