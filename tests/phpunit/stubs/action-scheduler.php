<?php
/**
 * Stubs of Action Scheduler's functions.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

use KilnHierarchyGuard\Tests\Action_Scheduler_Stub;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Stubs of Action Scheduler's functions.

if ( ! function_exists( 'as_enqueue_async_action' ) ) {
	/**
	 * Queues an action. Returns 0 when Action Scheduler is not initialized.
	 *
	 * @param string $hook Hook name.
	 * @return int Action ID.
	 */
	function as_enqueue_async_action( $hook ): int {
		if ( ! Action_Scheduler_Stub::$on ) {
			return 0;
		}
		Action_Scheduler_Stub::$queued[] = (string) $hook;
		Action_Scheduler_Stub::$due[]    = time();
		return count( Action_Scheduler_Stub::$queued );
	}

	/**
	 * Schedules an action. Returns 0 when Action Scheduler is not initialized.
	 *
	 * @param int    $timestamp Time to run the action.
	 * @param string $hook      Hook name.
	 * @return int Action ID.
	 */
	function as_schedule_single_action( $timestamp, $hook ): int {
		if ( ! Action_Scheduler_Stub::$on ) {
			return 0;
		}
		Action_Scheduler_Stub::$queued[] = (string) $hook;
		Action_Scheduler_Stub::$due[]    = (int) $timestamp;
		return count( Action_Scheduler_Stub::$queued );
	}

	/**
	 * Returns the IDs of the pending actions, optionally up to a date.
	 *
	 * @param array<string,mixed> $args Query with date and date_compare.
	 * @return int[]
	 */
	function as_get_scheduled_actions( $args = [] ): array {
		if ( ! Action_Scheduler_Stub::$on ) {
			return [];
		}
		++Action_Scheduler_Stub::$asked;
		$ids = array_keys( Action_Scheduler_Stub::$queued );
		if ( isset( $args['date'] ) && '<=' === ( $args['date_compare'] ?? '' ) ) {
			$ids = array_values( array_filter( $ids, static fn( int $id ): bool => ( Action_Scheduler_Stub::$due[ $id ] ?? 0 ) <= (int) $args['date'] ) );
		}
		return $ids;
	}

	/**
	 * Removes the pending action that is due first.
	 */
	function as_unschedule_action(): void {
		if ( ! Action_Scheduler_Stub::$on || [] === Action_Scheduler_Stub::$due ) {
			return;
		}
		$first = array_search( min( Action_Scheduler_Stub::$due ), Action_Scheduler_Stub::$due, true );
		unset( Action_Scheduler_Stub::$queued[ $first ], Action_Scheduler_Stub::$due[ $first ] );
	}

	/**
	 * Checks whether an action is pending.
	 *
	 * @return bool
	 */
	function as_has_scheduled_action(): bool {
		if ( ! Action_Scheduler_Stub::$on ) {
			return false;
		}
		++Action_Scheduler_Stub::$checked;
		return [] !== Action_Scheduler_Stub::$queued;
	}

	/**
	 * Removes all pending actions and stores the arguments of the call.
	 *
	 * @param string       $hook  Hook name, or an empty string for any.
	 * @param array<mixed> $args  Arguments of the action.
	 * @param string       $group Group, or an empty string for any.
	 */
	function as_unschedule_all_actions( $hook = '', $args = [], $group = '' ): void {
		if ( Action_Scheduler_Stub::$on ) {
			Action_Scheduler_Stub::$unscheduled[] = [ (string) $hook, (array) $args, (string) $group ];
			Action_Scheduler_Stub::$queued        = [];
			Action_Scheduler_Stub::$due           = [];
		}
	}
}
