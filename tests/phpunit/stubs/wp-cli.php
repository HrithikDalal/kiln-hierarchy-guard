<?php
/**
 * WP-CLI's output calls, as the command makes them: each line is recorded.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- WP-CLI's own name, stubbed for tests.

require_once __DIR__ . '/wp-cli-halted.php';

/**
 * Records the lines a command prints.
 */
class WP_CLI {

	/**
	 * Lines, in the order printed; a success line starts "Success: ".
	 *
	 * @var string[]
	 */
	public static array $lines = [];

	/**
	 * Commands added, by name.
	 *
	 * @var array<string,mixed>
	 */
	public static array $commands = [];

	/**
	 * Records a command, as WP-CLI registers it.
	 *
	 * @param string $name    Command name.
	 * @param mixed  $command What runs it.
	 */
	public static function add_command( $name, $command ): void {
		self::$commands[ (string) $name ] = $command;
	}

	/**
	 * Records a line.
	 *
	 * @param string $message Line.
	 */
	public static function log( $message ): void {
		self::$lines[] = (string) $message;
	}

	/**
	 * Records a warning line.
	 *
	 * @param string $message Line.
	 */
	public static function warning( $message ): void {
		self::$lines[] = 'Warning: ' . $message;
	}

	/**
	 * Records a success line.
	 *
	 * @param string $message Line.
	 */
	public static function success( $message ): void {
		self::$lines[] = 'Success: ' . $message;
	}

	/**
	 * Records an error line and stops the command, as WP-CLI's exit does.
	 *
	 * @param string $message Line.
	 * @throws WP_CLI_Halted Always.
	 */
	public static function error( $message ): void {
		self::$lines[] = 'Error: ' . $message;
		throw new WP_CLI_Halted( (string) $message );
	}
}
