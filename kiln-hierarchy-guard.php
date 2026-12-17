<?php
/**
 * Plugin Name:       Kiln Hierarchy Guard
 * Plugin URI:        https://github.com/HrithikDalal/kiln-hierarchy-guard
 * Description:       Shows page hierarchy in wp-admin, warns before a slug, parent or trash change breaks subpage URLs, and records old URLs so they can be redirected to their pages.
 * Version:           1.0.0
 * Requires at least: 6.6
 * Requires PHP:      8.0
 * Author:            Hrithik Dalal
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       kiln-hierarchy-guard
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'KILN_HIERARCHY_GUARD_VERSION', '1.0.0' );
define( 'KILN_HIERARCHY_GUARD_FILE', __FILE__ );
define( 'KILN_HIERARCHY_GUARD_DIR', __DIR__ );

/*
 * PSR-4 autoloader for the plugin's own classes. The plugin has no runtime
 * Composer dependencies, so vendor/autoload.php is only needed for tests.
 */
spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'KilnHierarchyGuard\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$relative = substr( $class_name, strlen( $prefix ) );
		$file     = __DIR__ . '/includes/KilnHierarchyGuard/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

register_activation_hook( __FILE__, [ Plugin::class, 'setup' ] );
register_deactivation_hook( __FILE__, [ Batch\Processor::class, 'deactivate' ] );
register_deactivation_hook( __FILE__, [ Recent_Records::class, 'unschedule_rebuild' ] );
register_deactivation_hook( __FILE__, [ Compat\Yoast::class, 'unschedule' ] );

Plugin::instance()->register();
