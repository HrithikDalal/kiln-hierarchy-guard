<?php
/**
 * Yoast SEO compatibility.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Compat;

use KilnHierarchyGuard\Batch\Processor;
use KilnHierarchyGuard\Meta_Guard;
use Throwable;
use Yoast\WP\SEO\Integrations\Watchers\Indexable_Post_Watcher;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rebuilds Yoast SEO's indexables for pages that the plugin moves with a direct
 * update, because Yoast rebuilds them only on wp_insert_post. Pages with
 * subpages are rebuilt in a scheduled run, since saving their indexable also
 * updates every page below them.
 */
final class Yoast {

	public const HOOK    = 'kiln_hierarchy_guard_yoast_rebuild';
	public const PENDING = Meta_Guard::PREFIX . 'yoast_pending';

	/**
	 * Number of pending pages read at a time.
	 */
	private const BATCH = 20;

	/**
	 * Returns the current time in seconds, or null to use microtime().
	 *
	 * @var (callable(): float)|null
	 */
	private $clock;

	/**
	 * Returns PHP's time limit in seconds, or null to use
	 * Processor::max_execution_time().
	 *
	 * @var (callable(): int)|null
	 */
	private $limit;

	/**
	 * Constructor.
	 *
	 * @param (callable(): float)|null $clock Returns the current time in seconds. Defaults to microtime().
	 * @param (callable(): int)|null   $limit Returns PHP's time limit in seconds. Defaults to Processor::max_execution_time().
	 */
	public function __construct( ?callable $clock = null, ?callable $limit = null ) {
		$this->clock = $clock;
		$this->limit = $limit;
	}

	/**
	 * Hooks into core.
	 */
	public function register(): void {
		add_action( 'kiln_hierarchy_guard_children_reparented', [ $this, 'rebuild' ] );
		add_action( self::HOOK, [ $this, 'rebuild_pending' ] );
		add_filter( 'wxr_export_skip_postmeta', [ $this, 'skip_on_export' ], 10, 2 );
	}

	/**
	 * Rebuilds the indexables of moved pages. Pages with subpages are marked as
	 * pending and rebuilt in a scheduled run.
	 *
	 * @param mixed $ids IDs of the moved posts.
	 */
	public function rebuild( $ids ): void {
		$watcher = self::watcher();
		if ( null === $watcher ) {
			return;
		}
		$ids     = array_values( array_filter( array_map( 'intval', (array) $ids ) ) );
		$parents = self::with_children( $ids );
		foreach ( $ids as $id ) {
			if ( in_array( $id, $parents, true ) ) {
				Meta_Guard::writing( static fn() => update_post_meta( $id, self::PENDING, '1' ) );
				continue;
			}
			self::build( $watcher, $id );
		}
		if ( [] !== $parents ) {
			self::schedule();
		}
	}

	/**
	 * Rebuilds the indexables of pending pages in a scheduled run.
	 */
	public function rebuild_pending(): void {
		$this->run();
	}

	/**
	 * Rebuilds the indexables of pending pages, oldest first, until none is left or
	 * the time limit is reached.
	 *
	 * @return int Number of pending pages that were rebuilt.
	 */
	private function run(): int {
		$watcher = self::watcher();
		if ( null === $watcher ) {
			return 0;
		}
		// Uses the same time limit as the background jobs.
		$max   = null === $this->limit ? Processor::max_execution_time() : (int) ( $this->limit )();
		$limit = Processor::time_limit( $max );
		$start = Processor::box_start( $max, $this->now() );
		$after = 0;
		$built = 0;
		// Schedule first, so that work continues if this run is interrupted.
		self::schedule();
		while ( true ) {
			$flags = self::pending( self::BATCH, $after );
			if ( [] === $flags ) {
				break;
			}
			foreach ( $flags as $meta_id => $id ) {
				if ( $this->now() - $start >= $limit ) {
					return $built;
				}
				// Continue after this row even if it can't be deleted.
				$after = $meta_id;
				// Delete the marker first, so that a page whose rebuild ends the process isn't tried again.
				Meta_Guard::writing( static fn() => delete_post_meta( $id, self::PENDING ) );
				$built += self::build( $watcher, $id ) ? 1 : 0;
			}
		}
		wp_clear_scheduled_hook( self::HOOK );
		// Pages marked during this run didn't schedule a new one.
		if ( [] !== self::pending( 1, $after ) ) {
			self::schedule();
		}
		return $built;
	}

	/**
	 * Rebuilds the indexables of all pending pages, in as many runs as needed. Stops
	 * when a run leaves the oldest pending page in place.
	 *
	 * @since 1.2.0
	 *
	 * @return int Number of pending pages that were rebuilt.
	 */
	public function rebuild_all_pending(): int {
		$built = 0;
		$last  = null;
		$next  = array_key_first( self::pending( 1 ) );
		while ( null !== $next && $next !== $last ) {
			$built += $this->run();
			$last   = $next;
			$next   = array_key_first( self::pending( 1 ) );
		}
		return $built;
	}

	/**
	 * Schedules a run on activation if pages are pending.
	 */
	public static function resume(): void {
		if ( [] !== self::pending( 1 ) ) {
			self::schedule();
		}
	}

	/**
	 * Clears the scheduled run on deactivation.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Excludes the pending marker from WXR exports.
	 *
	 * @param mixed $skip     Whether to skip the meta row.
	 * @param mixed $meta_key Meta key.
	 * @return bool
	 */
	public function skip_on_export( $skip, $meta_key ): bool {
		return (bool) $skip || self::PENDING === (string) $meta_key;
	}

	/**
	 * Returns Yoast's post watcher, or null when Yoast SEO isn't active. Triggers a
	 * notice under WP_DEBUG when Yoast SEO is active but the watcher isn't
	 * available.
	 *
	 * @return object|null
	 */
	private static function watcher(): ?object {
		if ( ! function_exists( 'YoastSEO' ) ) {
			return null;
		}
		$reason = '';
		try {
			$watcher = class_exists( Indexable_Post_Watcher::class ) ? YoastSEO()->classes->get( Indexable_Post_Watcher::class ) : null;
		} catch ( Throwable $e ) {
			$watcher = null;
			$reason  = $e->getMessage();
		}
		if ( is_object( $watcher ) ) {
			return $watcher;
		}
		if ( '' === $reason ) {
			$message = __( 'Yoast SEO is active, but its post watcher could not be reached.', 'kiln-hierarchy-guard' );
		} else {
			/* translators: %s: the error's message. */
			$message = sprintf( __( 'Yoast SEO is active, but its post watcher could not be reached: %s', 'kiln-hierarchy-guard' ), $reason );
		}
		wp_trigger_error( __METHOD__, $message );
		return null;
	}

	/**
	 * Rebuilds the indexable of one post. An error is reported under WP_DEBUG and
	 * doesn't stop the other posts.
	 *
	 * @param object $watcher Yoast's post watcher.
	 * @param int    $id      Post ID.
	 * @return bool Whether it was rebuilt without an error.
	 */
	private static function build( object $watcher, int $id ): bool {
		try {
			$watcher->build_indexable( $id );
			return true;
		} catch ( Throwable $e ) {
			wp_trigger_error(
				__METHOD__,
				sprintf(
					/* translators: 1: post ID, 2: the error's message. */
					__( 'Yoast SEO could not update its SEO data for post %1$d: %2$s', 'kiln-hierarchy-guard' ),
					$id,
					$e->getMessage()
				)
			);
			return false;
		}
	}

	/**
	 * Returns the posts that have children, ignoring revisions and auto-drafts.
	 *
	 * @param int[] $ids Post IDs.
	 * @return int[]
	 */
	private static function with_children( array $ids ): array {
		global $wpdb;

		if ( [] === $ids ) {
			return [];
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WordPress has no function that checks several posts for children.
		$found = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p WHERE p.ID IN ( " . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . " ) AND EXISTS ( SELECT 1 FROM {$wpdb->posts} c WHERE c.post_parent = p.ID AND c.post_type <> 'revision' AND c.post_status <> 'auto-draft' )",
				$ids
			)
		);
		return array_map( 'intval', (array) $found );
	}

	/**
	 * Returns pending pages, oldest first.
	 *
	 * @param int $limit Maximum number of pages.
	 * @param int $after Meta ID of the last row read, or 0 for none.
	 * @return array<int,int> Post IDs keyed by meta ID.
	 */
	private static function pending( int $limit, int $after = 0 ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The metadata API can't search by key or page by meta ID.
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_id > %d ORDER BY meta_id ASC LIMIT %d", self::PENDING, $after, max( 1, $limit ) ) );
		$flags = [];
		foreach ( (array) $rows as $row ) {
			$flags[ (int) $row->meta_id ] = (int) $row->post_id;
		}
		return $flags;
	}

	/**
	 * Returns the current time in seconds.
	 *
	 * @return float
	 */
	private function now(): float {
		return null === $this->clock ? microtime( true ) : (float) ( $this->clock )();
	}

	/**
	 * Schedules the run if it isn't scheduled.
	 */
	private static function schedule(): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time(), self::HOOK );
		}
	}
}
