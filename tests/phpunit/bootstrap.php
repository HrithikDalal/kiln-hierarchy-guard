<?php
/**
 * PHPUnit bootstrap. Expects the WordPress test library at WP_TESTS_DIR (wp-env sets it).
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

$kiln_hierarchy_guard_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $kiln_hierarchy_guard_tests_dir ) {
	$kiln_hierarchy_guard_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
}

if ( ! file_exists( $kiln_hierarchy_guard_tests_dir . '/includes/functions.php' ) ) {
	echo "Could not find {$kiln_hierarchy_guard_tests_dir}/includes/functions.php. Run the tests with: npm run test:php\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	exit( 1 );
}

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';
require_once $kiln_hierarchy_guard_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		require dirname( __DIR__, 2 ) . '/kiln-hierarchy-guard.php';
	}
);

// A test class that runs with the Trash turned off sets this for its own processes, before WordPress defines the constant.
if ( '0' === getenv( 'KILN_HIERARCHY_GUARD_TESTS_EMPTY_TRASH_DAYS' ) ) {
	define( 'EMPTY_TRASH_DAYS', 0 );
}

require $kiln_hierarchy_guard_tests_dir . '/includes/bootstrap.php';

// A test run in a separate process loads this file again: its tables are installed already.
putenv( 'WP_TESTS_SKIP_INSTALL=1' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- The test bootstrap's own environment, for its child processes.
