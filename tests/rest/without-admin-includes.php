<?php
/**
 * Loads WordPress as a REST request loads it, with no wp-admin code, and asks
 * the hierarchy route for a page's children while a display_post_states
 * callback asks for the screen. The route needs core's screen.php and
 * template.php there, which the PHPUnit bootstrap always loads, so only a
 * process of its own can tell whether the plugin loads them.
 *
 * Usage: php without-admin-includes.php <WordPress root>
 * Prints "kiln-hierarchy-guard-rest-check: ok" and exits 0 when the route answers
 * with each child's states, else prints why and exits 1. WordPress's own
 * early exits during load (no wp-config.php, maintenance, wp_die()) exit 0
 * too, so the line is what tells a pass.
 * Every write is rolled back.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

if ( PHP_SAPI !== 'cli' || ! isset( $argv[1] ) ) {
	exit( 1 );
}

$_SERVER['HTTP_HOST']   = 'localhost';
$_SERVER['REQUEST_URI'] = '/wp-json/';
// Core's own constants: a page load without a theme, and no cron spawned from this process.
define( 'WP_USE_THEMES', false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
define( 'DISABLE_WP_CRON', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound

// The plugin, loaded as the PHPUnit bootstrap loads it, unless the site has it active.
$GLOBALS['wp_filter']['muplugins_loaded'][10][] = [
	'function'      => static function (): void {
		$main = dirname( __DIR__, 2 ) . '/kiln-hierarchy-guard.php';
		if ( ! in_array( $main, wp_get_active_and_valid_plugins(), true ) ) {
			require $main;
		}
	},
	'accepted_args' => 0,
];

require rtrim( $argv[1], '/' ) . '/wp-load.php';

/**
 * Prints why the check failed and exits 1.
 *
 * @param string $why What went wrong.
 */
function kiln_hierarchy_guard_rest_check_fail( string $why ): void {
	fwrite( STDERR, $why . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- A CLI check's own error stream.
	exit( 1 );
}

if ( function_exists( 'get_current_screen' ) || function_exists( 'get_post_states' ) ) {
	kiln_hierarchy_guard_rest_check_fail( 'wp-admin code is loaded before the route runs, so this check proves nothing.' );
}
$kiln_hierarchy_guard_admins = get_users(
	[
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	]
);
if ( [] === $kiln_hierarchy_guard_admins ) {
	kiln_hierarchy_guard_rest_check_fail( 'The site has no administrator.' );
}
wp_set_current_user( (int) $kiln_hierarchy_guard_admins[0] );
add_filter(
	'display_post_states',
	static function ( array $states ): array {
		$states['kiln-hierarchy-guard-check'] = null === get_current_screen() ? 'no screen' : 'a screen';
		return $states;
	}
);

global $wpdb;
$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The check's writes are rolled back.
try {
	$kiln_hierarchy_guard_parent = wp_insert_post(
		[
			'post_type'   => 'page',
			'post_title'  => 'Hierarchy Guard check',
			'post_status' => 'publish',
		]
	);
	wp_insert_post(
		[
			'post_type'   => 'page',
			'post_title'  => 'Hierarchy Guard check child',
			'post_status' => 'publish',
			'post_parent' => $kiln_hierarchy_guard_parent,
		]
	);
	$kiln_hierarchy_guard_response = rest_do_request( new WP_REST_Request( 'GET', '/kiln-hierarchy-guard/v1/posts/' . $kiln_hierarchy_guard_parent . '/hierarchy' ) );
	$kiln_hierarchy_guard_states   = $kiln_hierarchy_guard_response->get_data()['children'][0]['states'] ?? null;
} catch ( Throwable $error ) {
	$kiln_hierarchy_guard_error = get_class( $error ) . ': ' . $error->getMessage();
} finally {
	$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The check's writes are rolled back.
}

if ( isset( $kiln_hierarchy_guard_error ) ) {
	kiln_hierarchy_guard_rest_check_fail( $kiln_hierarchy_guard_error );
}
if ( 200 !== $kiln_hierarchy_guard_response->get_status() || ! is_array( $kiln_hierarchy_guard_states ) || ! in_array( 'no screen', $kiln_hierarchy_guard_states, true ) ) {
	kiln_hierarchy_guard_rest_check_fail( 'The route answered ' . $kiln_hierarchy_guard_response->get_status() . ' with the states ' . wp_json_encode( $kiln_hierarchy_guard_states ) . '.' );
}
echo "kiln-hierarchy-guard-rest-check: ok\n";
exit( 0 );
