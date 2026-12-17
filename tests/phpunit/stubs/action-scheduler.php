<?php
/**
 * Action Scheduler's functions, as the queue calls them.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

use KilnHierarchyGuard\Tests\Action_Scheduler_Stub;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Action Scheduler's own names, stubbed for tests.

if ( ! function_exists( 'as_enqueue_async_action' ) ) {
	/**
	 * Queues an action, or returns 0 as before initialization.
	 *
	 * @param string $hook Hook.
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
	 * Queues an action due at a time, or returns 0 as before initialization.
	 *
	 * @param int    $timestamp When it is due.
	 * @param string $hook      Hook.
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
	 * Pending action IDs, those due by a time when the query names one.
	 *
	 * @param array<string,mixed> $args Query: date and date_compare as Action Scheduler reads them.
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
	 * Drops the pending action due first.
	 */
	function as_unschedule_action(): void {
		if ( ! Action_Scheduler_Stub::$on || [] === Action_Scheduler_Stub::$due ) {
			return;
		}
		$first = array_search( min( Action_Scheduler_Stub::$due ), Action_Scheduler_Stub::$due, true );
		unset( Action_Scheduler_Stub::$queued[ $first ], Action_Scheduler_Stub::$due[ $first ] );
	}

	/**
	 * Whether an action is pending.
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
	 * Drops pending actions, and records what it was asked.
	 *
	 * @param string       $hook  Hook, '' for any.
	 * @param array<mixed> $args  Arguments to match.
	 * @param string       $group Group, '' for any.
	 */
	function as_unschedule_all_actions( $hook = '', $args = [], $group = '' ): void {
		if ( Action_Scheduler_Stub::$on ) {
			Action_Scheduler_Stub::$unscheduled[] = [ (string) $hook, (array) $args, (string) $group ];
			Action_Scheduler_Stub::$queued        = [];
			Action_Scheduler_Stub::$due           = [];
		}
	}
}
