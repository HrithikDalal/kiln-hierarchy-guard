<?php
/**
 * The hierarchy route where no wp-admin code is loaded, as in a REST request.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use WP_UnitTestCase;

/**
 * Runs tests/rest/without-admin-includes.php in a PHP process of its own:
 * this bootstrap loads wp-admin's includes, so a test in it can't tell
 * whether the plugin loads the ones it needs.
 */
final class RestWithoutAdminTest extends WP_UnitTestCase {

	public function test_the_hierarchy_route_answers_where_no_wp_admin_code_is_loaded(): void {
		$script = dirname( __DIR__ ) . '/rest/without-admin-includes.php';
		$output = [];
		$status = -1;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- The check needs a process of its own; every argument is escaped.
		exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) . ' ' . escapeshellarg( ABSPATH ) . ' 2>&1', $output, $status );

		$this->assertSame( [ 0, [ 'kiln-hierarchy-guard-rest-check: ok' ] ], [ $status, $output ], 'WordPress exits 0 from its own early exits too, so the check’s line is asserted.' );
	}
}
