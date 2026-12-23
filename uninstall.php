<?php
/**
 * Removes the plugin's data when it is deleted. Change records stored in a
 * persistent object cache can't be listed; they expire within 35 minutes.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Removes the plugin's options, change records, post meta and scheduled events
 * from the current site.
 */
function kiln_hierarchy_guard_uninstall_site(): void {
	global $wpdb;

	delete_option( 'kiln_hierarchy_guard_settings' );
	delete_option( 'kiln_hierarchy_guard_version' );
	delete_option( 'kiln_hierarchy_guard_network_setup' );
	delete_option( 'kiln_hierarchy_guard_recent_records' );
	delete_option( 'kiln_hierarchy_guard_recent_state' );
	delete_option( 'kiln_hierarchy_guard_root_paths' );
	delete_option( 'kiln_hierarchy_guard_root_targets' );
	delete_option( 'kiln_hierarchy_guard_stepping' );

	// Background jobs, locks and change records; their option names end in an ID.
	foreach ( [
		'kiln_hierarchy_guard_job_',
		'kiln_hierarchy_guard_lock_',
		'_transient_kiln_hierarchy_guard_change_',
		'_transient_timeout_kiln_hierarchy_guard_change_',
	] as $prefix ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The options API can't search by name prefix.
		$options = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
		array_map( 'delete_option', $options );
	}

	// Delete post meta 1,000 rows at a time.
	do {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The metadata API can't search by key prefix.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, post_id FROM {$wpdb->postmeta} WHERE meta_key LIKE %s LIMIT 1000", $wpdb->esc_like( '_kiln_hierarchy_guard_' ) . '%' ) );
		$ids  = array_map( 'intval', wp_list_pluck( $rows, 'meta_id' ) );
		$read = count( $ids );
		if ( 0 === $read ) {
			break;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The metadata API can't delete by a list of meta IDs in one query; the caches are cleared below.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->postmeta} WHERE meta_id IN ( " . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' )',
				$ids
			)
		);
		foreach ( array_unique( wp_list_pluck( $rows, 'post_id' ) ) as $post_id ) {
			wp_cache_delete( (int) $post_id, 'post_meta' );
		}
	} while ( $deleted && 1000 === $read );
	wp_cache_set_last_changed( 'kiln_hierarchy_guard' );

	// Core adds this prefix to the user options of a site.
	delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . 'kiln_hierarchy_guard_nudge_dismissed', '', true );

	wp_unschedule_hook( 'kiln_hierarchy_guard_process_batch' );
	wp_unschedule_hook( 'kiln_hierarchy_guard_watchdog' );
	wp_unschedule_hook( 'kiln_hierarchy_guard_rebuild_recent' );
	wp_unschedule_hook( 'kiln_hierarchy_guard_yoast_rebuild' );
	// Action Scheduler stores this option on each site where it created its tables.
	if ( function_exists( 'as_unschedule_all_actions' ) && false !== get_option( 'schema-ActionScheduler_StoreSchema' ) ) {
		as_unschedule_all_actions( '', [], 'kiln-hierarchy-guard' );
	}
}

// User meta is shared by all sites of a network.
delete_metadata( 'user', 0, 'kiln_hierarchy_guard_nudge_dismissed', '', true );

if ( is_multisite() ) {
	$kiln_hierarchy_guard_sites = get_sites(
		[
			'fields' => 'ids',
			'number' => 0,
		]
	);
	foreach ( $kiln_hierarchy_guard_sites as $kiln_hierarchy_guard_site ) {
		switch_to_blog( (int) $kiln_hierarchy_guard_site );
		kiln_hierarchy_guard_uninstall_site();
		restore_current_blog();
	}
} else {
	kiln_hierarchy_guard_uninstall_site();
}
