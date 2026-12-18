<?php
/**
 * A ledger read the database failed.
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
 * Thrown by a read the old-URL lookup or a change's redirect list needs
 * when its query failed, so no caller reads the failure as "nothing
 * there". Database_Read::rows() tells the two apart.
 */
final class Read_Failed extends RuntimeException {
}
