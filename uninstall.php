<?php
/**
 * Removes what the plugin stores when it is deleted: on each site, its
 * options, job rows, change transients, post meta, scheduled events and
 * Action Scheduler actions; and its pointer from users' dismissed pointers.
 *
 * Under an external object cache, change transients live only in the cache,
 * where they can't be listed; they expire within 35 minutes.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard;

use KilnHierarchyGuard\Admin\Notices;
use KilnHierarchyGuard\Batch\Queue;
use KilnHierarchyGuard\Compat\Yoast;

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// For the class constants only: the main file is not loaded, and no plugin method runs.
spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = __NAMESPACE__ . '\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$file = __DIR__ . '/includes/KilnHierarchyGuard/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

( static function (): void {
	global $wpdb;

	$options = static function () use ( $wpdb ): void {
		$named = [ Settings::OPTION, Plugin::VERSION_OPTION, Plugin::NETWORK_OPTION, Recent_Records::OPTION, Recent_Records::STATE, Root_List::OPTION, Root_List::TARGETS, Queue::STEPPING ];
		// Job slots with their offers, locks, and the transients named by Change_Log::key() and job_key().
		foreach ( [ Queue::JOB_PREFIX, Queue::LOCK_PREFIX, '_transient_kiln_hierarchy_guard_change_', '_transient_timeout_kiln_hierarchy_guard_change_' ] as $prefix ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Rows by prefix, read once at uninstall.
			$named = array_merge( $named, $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) ) );
		}
		array_map( 'delete_option', $named );
	};

	$post_meta = static function () use ( $wpdb ): void {
		$like = $wpdb->esc_like( Meta_Guard::PREFIX ) . '%';
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The keys carry hashes and page IDs, so they are found by prefix, in batches.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, post_id FROM {$wpdb->postmeta} WHERE meta_key LIKE %s LIMIT 1000", $like ) );
			$ids  = array_map( 'intval', wp_list_pluck( $rows, 'meta_id' ) );
			$read = count( $ids );
			if ( 0 === $read ) {
				break;
			}
			$placeholders = implode( ',', array_fill( 0, $read, '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders holds only %d, one per ID read above; the post meta caches are cleared below.
			$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_id IN ( {$placeholders} )", $ids ) );
			foreach ( array_unique( wp_list_pluck( $rows, 'post_id' ) ) as $post_id ) {
				wp_cache_delete( (int) $post_id, 'post_meta' );
			}
		} while ( $deleted && 1000 === $read );
		wp_cache_set_last_changed( Ledger::CACHE_GROUP );
	};

	$schedules = static function (): void {
		foreach ( [ Queue::HOOK, Queue::WATCHDOG, Recent_Records::REBUILD_HOOK, Yoast::HOOK ] as $hook ) {
			wp_unschedule_hook( $hook );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', [], Queue::GROUP );
		}
	};

	$site = static function () use ( $options, $post_meta, $schedules ): void {
		$options();
		$post_meta();
		$schedules();
	};

	// User meta is shared by every site of a network, so once.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Only the users who dismissed the nudge, read once at uninstall.
	$dismissed = $wpdb->get_results( $wpdb->prepare( "SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = 'dismissed_wp_pointers' AND meta_value LIKE %s", '%' . $wpdb->esc_like( Notices::NUDGE_POINTER ) . '%' ) );
	foreach ( $dismissed as $row ) {
		$pointers = explode( ',', (string) $row->meta_value );
		$kept     = array_diff( $pointers, [ Notices::NUDGE_POINTER ] );
		if ( $kept !== $pointers ) {
			update_user_meta( (int) $row->user_id, 'dismissed_wp_pointers', implode( ',', $kept ) );
		}
	}

	if ( ! is_multisite() ) {
		$site();
		return;
	}
	foreach ( get_sites(
		[
			'fields' => 'ids',
			'number' => 0,
		]
	) as $site_id ) {
		switch_to_blog( (int) $site_id );
		$site();
		restore_current_blog();
	}
} )();
