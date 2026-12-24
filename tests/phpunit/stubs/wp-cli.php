<?php
/**
 * Stub of the WP_CLI class.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- Stub of WP-CLI's class.

require_once __DIR__ . '/wp-cli-halted.php';

/**
 * Stores the output and commands of WP-CLI.
 */
class WP_CLI {

	/**
	 * Printed lines, including prefixes such as "Success: ".
	 *
	 * @var string[]
	 */
	public static array $lines = [];

	/**
	 * Registered commands, keyed by name.
	 *
	 * @var array<string,mixed>
	 */
	public static array $commands = [];

	/**
	 * Registers a command.
	 *
	 * @param string $name    Command name.
	 * @param mixed  $command Class or function that runs the command.
	 */
	public static function add_command( $name, $command ): void {
		self::$commands[ (string) $name ] = $command;
	}

	/**
	 * Prints a line.
	 *
	 * @param string $message Text to print.
	 */
	public static function log( $message ): void {
		self::$lines[] = (string) $message;
	}

	/**
	 * Prints a warning.
	 *
	 * @param string $message Text to print.
	 */
	public static function warning( $message ): void {
		self::$lines[] = 'Warning: ' . $message;
	}

	/**
	 * Prints a success message.
	 *
	 * @param string $message Text to print.
	 */
	public static function success( $message ): void {
		self::$lines[] = 'Success: ' . $message;
	}

	/**
	 * Prints an error and throws an exception.
	 *
	 * @param string $message Text to print.
	 * @throws WP_CLI_Halted Always.
	 */
	public static function error( $message ): void {
		self::$lines[] = 'Error: ' . $message;
		throw new WP_CLI_Halted( (string) $message );
	}
}
