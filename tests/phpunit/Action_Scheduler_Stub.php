<?php
/**
 * State of the Action Scheduler stubs.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

/**
 * Records the calls to the stubs. When off, the stubs behave like an Action
 * Scheduler that hasn't been initialized.
 */
final class Action_Scheduler_Stub {

	/**
	 * Whether the stubs are on.
	 *
	 * @var bool
	 */
	public static bool $on = false;

	/**
	 * Number of as_get_scheduled_actions() calls.
	 *
	 * @var int
	 */
	public static int $asked = 0;

	/**
	 * Number of as_has_scheduled_action() calls.
	 *
	 * @var int
	 */
	public static int $checked = 0;

	/**
	 * Hooks of the pending actions.
	 *
	 * @var string[]
	 */
	public static array $queued = [];

	/**
	 * Timestamps of the pending actions, in the order they were queued.
	 *
	 * @var int[]
	 */
	public static array $due = [];

	/**
	 * Hook, arguments and group of each as_unschedule_all_actions() call.
	 *
	 * @var array<int,array{0:string,1:array<mixed>,2:string}>
	 */
	public static array $unscheduled = [];

	/**
	 * Turns the stubs on, with Action Scheduler's tables on the current site.
	 */
	public static function turn_on(): void {
		self::$on = true;
		update_option( 'schema-ActionScheduler_StoreSchema', '7.0.1' );
	}

	/**
	 * Turns the stubs off and clears the recorded calls.
	 */
	public static function reset(): void {
		self::$on          = false;
		self::$asked       = 0;
		self::$checked     = 0;
		self::$queued      = [];
		self::$due         = [];
		self::$unscheduled = [];
	}
}
