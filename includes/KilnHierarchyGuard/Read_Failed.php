<?php
/**
 * Exception for a failed database read.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard;

use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Thrown when a query fails, to distinguish the failure from an empty result.
 */
final class Read_Failed extends RuntimeException {
}
