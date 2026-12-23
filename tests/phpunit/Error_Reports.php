<?php
/**
 * Records errors from wp_trigger_error().
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

/**
 * For tests that check error reports.
 */
trait Error_Reports {

	/**
	 * Runs a callback and returns the errors it reports, as "function(): message".
	 * Returns null before WordPress 7.0, where the hook doesn't run while WP_DEBUG
	 * is off.
	 *
	 * @param callable $run Callback.
	 * @return string[]|null
	 */
	private function reports( callable $run ): ?array {
		$reports = [];
		$record  = static function ( string $function_name, string $message ) use ( &$reports ): void {
			$reports[] = "{$function_name}(): {$message}";
		};
		add_action( 'wp_trigger_error_always_run', $record, 10, 2 );
		add_filter( 'wp_trigger_error_trigger_error', '__return_false' );
		try {
			$run();
		} finally {
			remove_action( 'wp_trigger_error_always_run', $record, 10 );
			remove_filter( 'wp_trigger_error_trigger_error', '__return_false' );
		}
		return version_compare( get_bloginfo( 'version' ), '7.0', '>=' ) ? $reports : null;
	}
}
