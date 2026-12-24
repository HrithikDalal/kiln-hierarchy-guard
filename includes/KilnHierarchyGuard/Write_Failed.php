<?php
/**
 * Exception for a failed database write.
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
 * Thrown when a value could not be stored.
 */
final class Write_Failed extends RuntimeException {
}
