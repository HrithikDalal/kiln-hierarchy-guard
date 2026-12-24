<?php
/**
 * Checks that the hierarchy route works without the files of wp-admin. PHPUnit
 * can't check this, because its bootstrap loads them.
 *
 * Usage: php without-admin-includes.php <WordPress root>
 *
 * Prints "kiln-hierarchy-guard-rest-check: ok" when the check passes. Check
 * this line and not only the exit code, because WordPress can also exit with 0
 * while it loads.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

if ( PHP_SAPI !== 'cli' || ! isset( $argv[1] ) ) {
	exit( 1 );
}

$_SERVER['HTTP_HOST']   = 'localhost';
$_SERVER['REQUEST_URI'] = '/wp-json/';
// Load WordPress without a theme and WP-Cron.
define( 'WP_USE_THEMES', false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core's constant.
define( 'DISABLE_WP_CRON', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core's constant.

// Load the plugin unless it is active on the site.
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
 * Prints an error and exits with 1.
 *
 * @param string $why Error message.
 */
function kiln_hierarchy_guard_rest_check_fail( string $why ): void {
	fwrite( STDERR, $why . "\n" );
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
	static function ( array $states, WP_Post $post ): array {
		if ( 'Hierarchy Guard check screen' === $post->post_title ) {
			get_current_screen();
		}
		$states['kiln-hierarchy-guard-check'] = 'checked';
		return $states;
	},
	10,
	2
);

global $wpdb;
$wpdb->query( 'START TRANSACTION' );
try {
	$kiln_hierarchy_guard_parent = wp_insert_post(
		[
			'post_type'   => 'page',
			'post_title'  => 'Hierarchy Guard check',
			'post_status' => 'publish',
		]
	);
	foreach ( [
		'Hierarchy Guard check child'  => 'publish',
		'Hierarchy Guard check screen' => 'draft',
	] as $kiln_hierarchy_guard_title => $kiln_hierarchy_guard_status ) {
		wp_insert_post(
			[
				'post_type'   => 'page',
				'post_title'  => $kiln_hierarchy_guard_title,
				'post_status' => $kiln_hierarchy_guard_status,
				'post_parent' => $kiln_hierarchy_guard_parent,
			]
		);
	}
	$kiln_hierarchy_guard_response = rest_do_request( new WP_REST_Request( 'GET', '/kiln-hierarchy-guard/v1/posts/' . $kiln_hierarchy_guard_parent . '/hierarchy' ) );
	$kiln_hierarchy_guard_states   = $kiln_hierarchy_guard_response->get_data()['children'] ?? [];
	$kiln_hierarchy_guard_states   = array_column( $kiln_hierarchy_guard_states, 'states', 'title' );
} catch ( Throwable $error ) {
	$kiln_hierarchy_guard_error = get_class( $error ) . ': ' . $error->getMessage();
} finally {
	$wpdb->query( 'ROLLBACK' );
}

if ( isset( $kiln_hierarchy_guard_error ) ) {
	kiln_hierarchy_guard_rest_check_fail( $kiln_hierarchy_guard_error );
}
if ( 200 !== $kiln_hierarchy_guard_response->get_status() || [
	'Hierarchy Guard check child'  => [ 'checked' ],
	'Hierarchy Guard check screen' => [ 'Draft' ],
] !== $kiln_hierarchy_guard_states ) {
	kiln_hierarchy_guard_rest_check_fail( 'The route answered ' . $kiln_hierarchy_guard_response->get_status() . ' with the states ' . wp_json_encode( $kiln_hierarchy_guard_states ) . '.' );
}
echo "kiln-hierarchy-guard-rest-check: ok\n";
exit( 0 );
