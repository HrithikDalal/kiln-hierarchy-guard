<?php
/**
 * What the WP-CLI stub throws where WP-CLI would exit with an error.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- Beside WP-CLI's own name, stubbed for tests.

/**
 * Stops a command, as WP_CLI::error() does by exiting.
 */
class WP_CLI_Halted extends RuntimeException {
}
