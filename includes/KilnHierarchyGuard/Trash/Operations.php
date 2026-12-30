<?php
/**
 * Moves, trashes and restores subpages.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Trash;

use KilnHierarchyGuard\Former_Paths;
use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Meta_Guard;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Read_Failed;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Subpage_Urls;
use KilnHierarchyGuard\Subtree;
use KilnHierarchyGuard\Write_Failed;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs jobs in steps of limited size, so that small jobs finish in the request
 * and large ones continue in the background queue. A job is a plain array
 * created by new_job().
 */
final class Operations {

	/**
	 * Job types.
	 */
	public const TYPE_REPARENT = 'reparent';
	public const TYPE_TRASH    = 'trash_children';
	public const TYPE_RESTORE  = 'restore';
	public const TYPE_CLEANUP  = 'cleanup';

	/**
	 * Phases of a restore: moved subpages first, then trashed ones.
	 */
	public const PHASE_MOVED   = 'moved';
	public const PHASE_TRASHED = 'trashed';

	/**
	 * Default values of a job's optional fields.
	 */
	private const ARGS = [
		'to'          => 0,
		'policy'      => '',
		'fallback'    => false,
		'paths'       => [],
		'back'        => false,
		'urls'        => [
			'count'  => 0,
			'capped' => false,
		],
		'total'       => 0,
		'marks_after' => 0,
	];

	public const DEFAULT_THRESHOLD      = 200;
	public const DEFAULT_CORE_THRESHOLD = 25;

	/**
	 * Minimum time in seconds that a page must have been at its temporary URL for
	 * that URL to be recorded.
	 */
	public const INTERIM_AGE = HOUR_IN_SECONDS;

	/**
	 * Old URL records.
	 *
	 * @var Ledger
	 */
	private Ledger $ledger;

	/**
	 * Moves posts.
	 *
	 * @var Mover
	 */
	private Mover $mover;

	/**
	 * Constructor.
	 *
	 * @param Ledger $ledger Old URL records.
	 * @param Mover  $mover  Moves posts.
	 */
	public function __construct( Ledger $ledger, Mover $mover ) {
		$this->ledger = $ledger;
		$this->mover  = $mover;
	}

	/**
	 * Returns the number of subpages moved per step.
	 *
	 * @return int
	 */
	public static function threshold(): int {
		/**
		 * Filters how many subpages are moved per step.
		 *
		 * @since 1.0.0
		 *
		 * @param int $threshold Number of subpages. Default 200.
		 */
		return max( 1, (int) apply_filters( 'kiln_hierarchy_guard_batch_threshold', self::DEFAULT_THRESHOLD ) );
	}

	/**
	 * Returns the number of wp_trash_post() or wp_untrash_post() calls per step.
	 *
	 * @return int
	 */
	public static function core_threshold(): int {
		/**
		 * Filters how many subpages are trashed or restored per step. Each of them runs
		 * the save hooks of all plugins.
		 *
		 * @since 1.0.0
		 *
		 * @param int $threshold Number of subpages. Default 25.
		 */
		return max( 1, (int) apply_filters( 'kiln_hierarchy_guard_core_call_threshold', self::DEFAULT_CORE_THRESHOLD ) );
	}

	/**
	 * Returns the job type of a trash policy, or null when subpages are left where
	 * they are.
	 *
	 * @param string $policy One of Settings::POLICIES.
	 * @return string|null One of the TYPE_ constants.
	 */
	public static function type_for_policy( string $policy ): ?string {
		return match ( $policy ) {
			Settings::POLICY_REPARENT       => self::TYPE_REPARENT,
			Settings::POLICY_TRASH_CHILDREN => self::TYPE_TRASH,
			Settings::POLICY_KEEP           => null,
		};
	}

	/**
	 * Returns the meta key of the markers that a job adds to subpages, or null when
	 * it adds none.
	 *
	 * @param string $type    One of the TYPE_ constants.
	 * @param int    $root_id Root page ID.
	 * @return string|null
	 */
	public static function marker_key( string $type, int $root_id ): ?string {
		return match ( $type ) {
			self::TYPE_REPARENT => Markers::moved_key( $root_id ),
			self::TYPE_TRASH    => Markers::trashed_key( $root_id ),
			self::TYPE_RESTORE, self::TYPE_CLEANUP => null,
		};
	}

	/**
	 * Sets the last existing marker ID on a new job, so that only its own markers
	 * are counted. For a restore, also counts the subpages. The caller must hold
	 * the root page's lock.
	 *
	 * @param array<string,mixed> $job The job.
	 * @return array<string,mixed>
	 * @throws Read_Failed When the markers could not be read.
	 */
	public static function with_baseline( array $job ): array {
		$key                = self::marker_key( (string) $job['type'], (int) $job['root'] );
		$job['marks_after'] = null === $key ? 0 : Markers::last_id( $key );
		if ( self::TYPE_RESTORE === $job['type'] ) {
			$job['total'] = Markers::count( (int) $job['root'], Subtree::count_cap() );
		}
		return $job;
	}

	/**
	 * Returns the change log action of a job type, or null for a cleanup.
	 *
	 * @param string $type One of the TYPE_ constants.
	 * @return string|null One of the Change_Log::ACTION_ constants.
	 */
	public static function action_for( string $type ): ?string {
		return match ( $type ) {
			self::TYPE_REPARENT, self::TYPE_TRASH => Change_Log::ACTION_TRASH,
			self::TYPE_RESTORE => Change_Log::ACTION_RESTORE,
			self::TYPE_CLEANUP => null,
		};
	}

	/**
	 * Returns how many subpages a job has processed and the total. The total is
	 * null when it is unknown or has reached the count cap.
	 *
	 * @param array<string,mixed> $job The job.
	 * @return array{done:int,total:int|null}
	 */
	public static function progress( array $job ): array {
		$done = 0;
		foreach ( array_diff( Change_Log::COUNT_KEYS, Change_Log::RECOUNT_KEYS ) as $key ) {
			$done += (int) ( $job['counts'][ $key ] ?? 0 );
		}
		$total = (int) $job['total'];
		return [
			'done'  => $done,
			'total' => $total > 0 && $total < Subtree::count_cap() ? $total : null,
		];
	}

	/**
	 * Checks whether a restore has no total and no processed subpages yet.
	 *
	 * @param string|null         $action One of the Change_Log::ACTION_ constants, or null.
	 * @param array<string,mixed> $job    The job.
	 * @return bool
	 */
	public static function nothing_counted( ?string $action, array $job ): bool {
		return Change_Log::ACTION_RESTORE === $action && 0 === (int) ( $job['total'] ?? 0 ) && 0 === self::progress( $job )['done'];
	}

	/**
	 * Creates a job.
	 *
	 * @param string              $type      One of the TYPE_ constants.
	 * @param int                 $root_id   ID of the page being trashed, restored or deleted.
	 * @param string              $post_type Post type of the page.
	 * @param int                 $user_id   ID of the user whose capabilities are checked, or 0 for none.
	 * @param array<string,mixed> $args      Optional fields: to, policy, fallback, paths, back, urls, total, marks_after.
	 * @return array<string,mixed>
	 */
	public static function new_job( string $type, int $root_id, string $post_type, int $user_id, array $args = [] ): array {
		$args = array_merge( self::ARGS, $args );
		$urls = array_merge( self::ARGS['urls'], (array) $args['urls'] );

		return [
			'id'          => wp_generate_uuid4(),
			'type'        => $type,
			'root'        => $root_id,
			'post_type'   => $post_type,
			'user'        => $user_id,
			'change'      => '',
			'to'          => (int) $args['to'],
			'policy'      => (string) $args['policy'],
			'fallback'    => (bool) $args['fallback'],
			'paths'       => array_values( array_map( 'strval', (array) $args['paths'] ) ),
			'back'        => (bool) $args['back'],
			'aliased'     => false,
			'urls'        => [
				'count'  => (int) $urls['count'],
				'capped' => (bool) $urls['capped'],
			],
			'total'       => (int) $args['total'],
			// Markers up to this meta ID belong to an earlier job.
			'marks_after' => (int) $args['marks_after'],
			'cursor'      => 0,
			'phase'       => self::PHASE_MOVED,
			'stack'       => [ [ $root_id, 0 ] ],
			'counts'      => Change_Log::empty_counts(),
			'kept_ids'    => [],
			'work'        => [
				'moves' => 0,
				'calls' => 0,
			],
			'created'     => time(),
			'touched'     => time(),
			'finished'    => false,
		];
	}

	/**
	 * Runs one step of a job.
	 *
	 * @param array<string,mixed> $job   The job.
	 * @param int                 $moves Maximum number of subpages to move or read.
	 * @param int                 $calls Maximum number of wp_trash_post() or wp_untrash_post() calls.
	 * @return array<string,mixed> The updated job. `work` contains the numbers used by this step.
	 * @throws Read_Failed When a read failed. The step can be repeated.
	 * @throws Write_Failed When a recorded URL could not be saved or removed. The step can be repeated.
	 */
	public function step( array $job, int $moves, int $calls ): array {
		$job['work'] = [
			'moves' => 0,
			'calls' => 0,
		];
		$moves       = max( 0, $moves );
		$calls       = max( 0, $calls );

		self::check_user( (int) $job['user'] );
		return match ( $job['type'] ) {
			self::TYPE_REPARENT => $this->step_reparent( $job, $moves ),
			self::TYPE_TRASH    => $this->step_trash_children( $job, $moves, $calls ),
			self::TYPE_RESTORE  => $this->step_restore( $job, $moves, $calls ),
			self::TYPE_CLEANUP  => $this->step_cleanup( $job, $moves ),
		};
	}

	/**
	 * Checks that the job's user can be read. Without their capabilities, every
	 * subpage would be left. A deleted user has none.
	 *
	 * @param int $user_id User ID, or 0 for none.
	 * @throws Read_Failed When a read failed.
	 */
	private static function check_user( int $user_id ): void {
		global $wpdb;

		if ( $user_id <= 0 || get_current_user_id() === $user_id ) {
			return;
		}
		$wpdb->flush();
		get_userdata( $user_id );
		if ( '' !== $wpdb->last_error ) {
			// Core caches the empty result of a failed read.
			wp_cache_delete( $user_id, 'user_meta' );
			throw new Read_Failed( 'The user could not be read.' );
		}
	}

	/**
	 * Moves subpages of the trashed page to their new parent.
	 *
	 * @param array<string,mixed> $job   The job.
	 * @param int                 $moves Maximum number of subpages to read.
	 * @return array<string,mixed>
	 */
	private function step_reparent( array $job, int $moves ): array {
		$root = (int) $job['root'];
		if ( 'trash' !== Subtree::status( $root ) ) {
			// The page was restored in the meantime; its restore moves the subpages back.
			$job['finished'] = true;
			return $job;
		}
		if ( $moves < 1 ) {
			return $job;
		}

		$job      = self::retarget( $job );
		$reserved = self::reserved_slug( $root, (int) $job['to'] );
		$type     = (string) $job['post_type'];
		$children = Subtree::live_children( $root, $type, $moves, (int) $job['cursor'] );
		Subtree::reload( $children );
		$paths = Former_Paths::newest( $root, (array) $job['paths'] );
		$core  = Request::core_ids();
		$moved = [];
		$tried = false;
		try {
			foreach ( $children as $child_id ) {
				$job['cursor'] = $child_id;
				$slug          = (string) get_post_field( 'post_name', $child_id, 'raw' );
				// Core is about to trash this page in the same bulk action.
				if ( ! in_array( $child_id, $core, true ) ) {
					$job = $this->move_child( $job, $child_id, $reserved, $moved );
				}
				// Record the parent's old paths after the first move, so that they exist if a later move is interrupted.
				if ( ! $tried && [] !== $moved ) {
					$tried = true;
					$job   = $this->try_record_aliases( $job );
				}
				if ( end( $moved ) === $child_id || in_array( $child_id, $core, true ) ) {
					Former_Paths::add( [ $child_id => $slug ], $type, $paths );
				}
			}
		} finally {
			// Also runs when a move throws an exception.
			$this->tell_moved( $moved, $root, (int) $job['to'] );
		}

		// Counting the markers includes subpages moved by an interrupted step.
		$job['counts']['moved'] = Markers::tally( Markers::moved_key( $root ), (int) $job['marks_after'] );
		$job['work']['moves']   = count( $children );
		// Finish now if the limit was reached with the last subpage.
		$job['finished'] = count( $children ) < $moves || [] === Subtree::live_children( $root, $type, 1, (int) $job['cursor'] );
		if ( $job['finished'] && $job['counts']['moved'] > 0 ) {
			// The paths aren't recorded yet if the attempt above failed, or if an earlier step was interrupted.
			$job = $this->record_aliases( $job );
		}
		return $job;
	}

	/**
	 * Fires the action for moved subpages.
	 *
	 * @param int[] $moved IDs of the moved subpages.
	 * @param int   $root  ID of the trashed page.
	 * @param int   $to    ID of the new parent, 0 for the top level.
	 */
	private function tell_moved( array $moved, int $root, int $to ): void {
		if ( [] !== $moved ) {
			/**
			 * Fires after subpages were moved to a new parent, both when their parent is
			 * trashed and when it is restored. The move doesn't run save_post, so plugins
			 * that cache permalinks can update them here.
			 *
			 * @since 1.0.0
			 *
			 * @param int[] $ids  IDs of the moved posts.
			 * @param int   $from ID of the old parent, 0 for the top level.
			 * @param int   $to   ID of the new parent, 0 for the top level.
			 */
			do_action( 'kiln_hierarchy_guard_children_reparented', $moved, $root, $to );
		}
	}

	/**
	 * Sets a new target if the job's target was trashed or deleted since the last
	 * step.
	 *
	 * @param array<string,mixed> $job The job.
	 * @return array<string,mixed>
	 */
	private static function retarget( array $job ): array {
		$to = (int) $job['to'];
		if ( $to <= 0 || Subtree::is_live( Subtree::status( $to ) ) ) {
			return $job;
		}
		$post           = Subtree::post( (int) $job['root'] );
		$job['to']      = null !== $post ? Trash_Handler::trash_moved_under( $post ) : 0;
		$job['aliased'] = false;
		return $job;
	}

	/**
	 * Returns the slug that the trashed page gets back when restored, which its
	 * subpages must not use under the same parent.
	 *
	 * @param int $root_id ID of the trashed page.
	 * @param int $to      ID of the new parent.
	 * @return string Slug, or an empty string when the page has a different parent.
	 */
	private static function reserved_slug( int $root_id, int $to ): string {
		$root = Subtree::post( $root_id );
		if ( null === $root || (int) $root->post_parent !== $to ) {
			return '';
		}
		$reserved = (string) get_post_meta( $root_id, '_wp_desired_post_slug', true );
		return '' !== $reserved ? $reserved : Paths::strip_trashed_suffix( (string) $root->post_name );
	}

	/**
	 * Moves one subpage, or counts it as kept if the user can't edit it, its marker
	 * can't be saved, someone changed it in the meantime or the move fails.
	 *
	 * @param array<string,mixed> $job      The job.
	 * @param int                 $child_id Subpage ID.
	 * @param string              $reserved Slug that must not be used.
	 * @param int[]               $moved    IDs of the moved subpages, by reference.
	 * @return array<string,mixed>
	 */
	private function move_child( array $job, int $child_id, string $reserved, array &$moved ): array {
		$post = Subtree::post( $child_id );
		if ( null === $post || (int) $post->post_parent !== (int) $job['root'] ) {
			return $this->keep( $job, $child_id, false );
		}
		if ( ! $this->can( (int) $job['user'], 'edit_post', $child_id ) ) {
			return $this->keep( $job, $child_id, true );
		}
		$plan = $this->mover->plan( $child_id, (int) $job['to'], '', $reserved );
		if ( null === $plan || ! $this->mark_and_move( $job, $child_id, $plan, $moved ) ) {
			return $this->keep( $job, $child_id, false );
		}

		if ( $plan['renamed'] ) {
			++$job['counts']['renamed'];
			// The redirect of the parent's old path doesn't match a renamed slug.
			$this->ledger->record_all( Subpage_Urls::old_paths( $post, $plan['old_path'] ) );
		}
		$job['back'] = ! empty( $job['back'] ) || $this->is_back( $child_id );
		return $job;
	}

	/**
	 * Checks whether a moved subpage is at a path recorded for it earlier. False when
	 * the same bulk action will trash a page above it, which moves it again, and for
	 * a front page without subpages, whose URL never changes.
	 *
	 * @param int $child_id Subpage ID.
	 * @return bool
	 * @throws Read_Failed When the front page's subpages could not be read.
	 */
	private function is_back( int $child_id ): bool {
		$post = get_post( $child_id );
		return $post instanceof WP_Post
			&& $this->ledger->holds( $child_id, Paths::uri( $post ) )
			&& [] === array_intersect( get_post_ancestors( $post ), Request::core_ids() )
			&& ( self::front_page_id() !== $child_id || Trash_Handler::front_page_has_subpages() );
	}

	/**
	 * Adds the marker of a subpage and moves it. A subpage that isn't moved has no
	 * marker.
	 *
	 * @param array<string,mixed>                                                                                  $job      The job.
	 * @param int                                                                                                  $child_id Subpage ID.
	 * @param array{old_parent:int,old_path:string,old_slug:string,slug:string,renamed:bool} $plan     Result of Mover::plan().
	 * @param int[]                                                                                                $moved    IDs of the moved subpages, by reference.
	 * @return bool Whether the subpage was moved.
	 * @throws \Throwable When a hook throws, or it can't be checked whether the subpage was moved.
	 */
	private function mark_and_move( array $job, int $child_id, array $plan, array &$moved ): bool {
		$to  = (int) $job['to'];
		$key = Markers::moved_key( (int) $job['root'] );
		// Add the marker before moving, so that an interrupted move can still be restored. A marker left by an interrupted step is replaced.
		Markers::remove_key( $child_id, $key );
		if ( ! Markers::add( $child_id, $key, Markers::encode_moved( $to, $plan['old_slug'], $plan['slug'], time() ) ) ) {
			return false;
		}
		try {
			$applied = $this->mover->apply( $child_id, $to, $plan );
		} catch ( \Throwable $e ) {
			// The exception may have been thrown after the update.
			$parent = $this->mover->parent_of( $child_id );
			if ( $to === $parent ) {
				$moved[] = $child_id;
			} elseif ( null !== $parent ) {
				Markers::remove_key( $child_id, $key );
			}
			throw $e;
		}
		if ( true !== $applied ) {
			Markers::remove_key( $child_id, $key );
			return false;
		}
		$moved[] = $child_id;
		return true;
	}

	/**
	 * Trashes the descendants of the trashed page, one branch at a time.
	 *
	 * @param array<string,mixed> $job   The job.
	 * @param int                 $moves Maximum number of subpages to read.
	 * @param int                 $calls Maximum number of wp_trash_post() calls.
	 * @return array<string,mixed>
	 */
	private function step_trash_children( array $job, int $moves, int $calls ): array {
		// With the Trash disabled, wp_trash_post() deletes permanently.
		if ( 'trash' !== Subtree::status( (int) $job['root'] ) || Trash_Handler::trash_is_off() ) {
			$job['finished'] = true;
			return $job;
		}

		$walk = [
			'stack' => (array) $job['stack'],
			'seen'  => 0,
			'used'  => 0,
		];
		while ( [] !== $walk['stack'] && $walk['used'] < $calls && $walk['seen'] < $moves ) {
			[ $job, $walk ] = $this->trash_level( $job, $walk, min( $calls - $walk['used'], $moves - $walk['seen'] ) );
		}

		$job['stack'] = self::live_frames( $walk['stack'], (string) $job['post_type'], Markers::trashed_key( (int) $job['root'] ) );
		// Counting the markers includes subpages trashed by an interrupted step.
		$job['counts']['trashed'] = Markers::tally( Markers::trashed_key( (int) $job['root'] ), (int) $job['marks_after'] );
		$job['work']              = [
			'moves' => $walk['seen'],
			'calls' => $walk['used'],
		];
		$job['finished']          = [] === $job['stack'];

		return $job;
	}

	/**
	 * Trashes the next subpages of the page at the top of the stack, and adds those
	 * with subpages of their own to the stack.
	 *
	 * @param array<string,mixed>                       $job   The job.
	 * @param array{stack:array<int,int[]>,seen:int,used:int} $walk  The stack, and the numbers of subpages read and calls made.
	 * @param int                                       $limit Maximum number of subpages to read.
	 * @return array{0:array<string,mixed>,1:array{stack:array<int,int[]>,seen:int,used:int}}
	 */
	private function trash_level( array $job, array $walk, int $limit ): array {
		$type  = (string) $job['post_type'];
		$top   = count( $walk['stack'] ) - 1;
		$under = (int) $walk['stack'][ $top ][0];
		if ( 'trash' !== Subtree::status( $under ) ) {
			// Someone restored this page in the meantime, so its subpages stay.
			array_pop( $walk['stack'] );
			return [ $job, $walk ];
		}
		// Includes subpages trashed by an interrupted step, whose own subpages may not be trashed yet.
		$kids = Subtree::children_to_trash( $under, $type, $limit, (int) $walk['stack'][ $top ][1], Markers::trashed_key( (int) $job['root'] ) );
		if ( [] === $kids['live'] && [] === $kids['marked'] ) {
			array_pop( $walk['stack'] );
			return [ $job, $walk ];
		}
		update_postmeta_cache( $kids['live'] );

		$with                     = self::trashed_together( (int) $job['root'], $under );
		$core                     = Request::core_ids();
		$special                  = self::special_ids();
		$now_trashed              = [];
		$walk['stack'][ $top ][1] = max( [ (int) $walk['stack'][ $top ][1], ...$kids['marked'] ] );
		foreach ( $kids['live'] as $kid ) {
			$walk['stack'][ $top ][1] = max( (int) $walk['stack'][ $top ][1], $kid );
			++$walk['seen'];
			if ( in_array( $kid, $core, true ) ) {
				continue;
			}
			$result        = $this->trash_child( $job, $kid, $under, $with, $special );
			$job           = $result['job'];
			$walk['used'] += $result['calls'];
			if ( $result['in_trash'] ) {
				$now_trashed[] = $kid;
			}
		}

		// Subpages trashed by an interrupted step are always added, because pages deeper in the branch may be left.
		$parents = array_merge( $kids['marked'], Subtree::with_live_children( $now_trashed, $type ) );
		rsort( $parents );
		foreach ( $parents as $parent_id ) {
			$walk['stack'][] = [ $parent_id, 0 ];
		}
		return [ $job, $walk ];
	}

	/**
	 * Returns the IDs of the front page, posts page and privacy policy page, which
	 * aren't trashed with their parent.
	 *
	 * @return int[]
	 */
	public static function special_ids(): array {
		return array_values( array_filter( array_map( 'intval', [ get_option( 'page_on_front' ), get_option( 'page_for_posts' ), get_option( 'wp_page_for_privacy_policy' ) ] ) ) );
	}

	/**
	 * Returns the ID of the front page, whose URL never changes.
	 *
	 * @return int 0 when the front page shows the latest posts.
	 */
	public static function front_page_id(): int {
		return 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
	}

	/**
	 * Returns the pages that the subpages of a page are trashed with: the job's
	 * page, the page itself, and the trashed ones between them.
	 *
	 * @param int $root  ID of the job's page.
	 * @param int $under ID of the page.
	 * @return int[]
	 * @throws Read_Failed When a read failed.
	 */
	private static function trashed_together( int $root, int $under ): array {
		$post = $root === $under ? null : Subtree::post( $under );
		return null === $post ? [ $root ] : [ $root, $under, ...Subtree::trashed_above( $post, $root ) ];
	}

	/**
	 * Trashes one subpage, or counts it as kept when it is a special page, someone
	 * moved it in the meantime, the user can't delete it, its marker can't be saved
	 * or a filter prevents it.
	 *
	 * @param array<string,mixed> $job     The job.
	 * @param int                 $kid     Subpage ID.
	 * @param int                 $under   ID of the page that it was found under.
	 * @param int[]               $with    Result of trashed_together().
	 * @param int[]               $special IDs of the front page, posts page and privacy policy page.
	 * @return array{job:array<string,mixed>,calls:int,in_trash:bool}
	 */
	private function trash_child( array $job, int $kid, int $under, array $with, array $special ): array {
		// A live page can have markers left by an interrupted step.
		Markers::clear_trashed_rows( $kid );
		// Trashing these pages would change the site's settings.
		if ( in_array( $kid, $special, true ) ) {
			return self::trashed( $this->keep( $job, $kid, false ), 0, false );
		}
		// wp_trash_post() saves every column of the cached post.
		Subtree::reload( [ $kid ] );
		$post = Subtree::post( $kid );
		if ( null === $post || (int) $post->post_parent !== $under ) {
			return self::trashed( $this->keep( $job, $kid, false ), 0, false );
		}
		if ( ! $this->can( (int) $job['user'], 'delete_post', $kid ) ) {
			return self::trashed( $this->keep( $job, $kid, true ), 0, false );
		}

		// Add the markers before trashing, so that an interrupted trash can still be restored.
		if ( ! Markers::add_trashed( $kid, $with, Markers::encode_trashed( $post ) ) ) {
			return self::trashed( $this->keep( $job, $kid, false ), 0, false );
		}
		try {
			Guard::run( [ $kid ], static fn() => wp_trash_post( $kid ) );
		} finally {
			// Also runs when a hook throws an exception. A pre_trash_post filter can return true without trashing the post.
			$in_trash = 'trash' === Subtree::status( $kid );
			if ( ! $in_trash ) {
				$this->mover->reset_slug( $kid, (string) $post->post_name );
				Markers::clear_trashed_rows( $kid );
			}
		}
		return self::trashed( $in_trash ? $job : $this->keep( $job, $kid, false ), 1, $in_trash );
	}

	/**
	 * Builds the return value of trash_child().
	 *
	 * @param array<string,mixed> $job      The job.
	 * @param int                 $calls    Number of wp_trash_post() calls made.
	 * @param bool                $in_trash Whether the subpage is in the Trash.
	 * @return array{job:array<string,mixed>,calls:int,in_trash:bool}
	 */
	private static function trashed( array $job, int $calls, bool $in_trash ): array {
		return [
			'job'      => $job,
			'calls'    => $calls,
			'in_trash' => $in_trash,
		];
	}

	/**
	 * Removes pages without remaining subpages from the top of the stack.
	 *
	 * @param array<int,int[]> $stack  Pairs of page ID and the last subpage ID read.
	 * @param string           $type   Post type.
	 * @param string           $marker Meta key of the trash job's markers.
	 * @return array<int,int[]>
	 */
	private static function live_frames( array $stack, string $type, string $marker ): array {
		$frame = end( $stack );
		while ( false !== $frame && [] === array_merge( ...array_values( Subtree::children_to_trash( (int) $frame[0], $type, 1, (int) $frame[1], $marker ) ) ) ) {
			array_pop( $stack );
			$frame = end( $stack );
		}
		return $stack;
	}

	/**
	 * Reverses a trash: moves subpages back, then restores the trashed ones. The
	 * markers of restored subpages are deleted last, so that a step that fails counts
	 * these subpages when it is repeated.
	 *
	 * @param array<string,mixed> $job   The job.
	 * @param int                 $moves Maximum number of subpages to move.
	 * @param int                 $calls Maximum number of wp_untrash_post() calls.
	 * @return array<string,mixed>
	 * @throws Read_Failed When a read failed.
	 * @throws Write_Failed When a marker could not be saved or a recorded URL could not be removed.
	 */
	private function step_restore( array $job, int $moves, int $calls ): array {
		if ( in_array( Subtree::status( (int) $job['root'] ), [ '', 'trash' ], true ) ) {
			// The page was trashed again before all its subpages were moved back.
			if ( self::PHASE_MOVED === $job['phase'] ) {
				$job['counts']['left'] += Markers::tally( Markers::moved_key( (int) $job['root'] ), (int) $job['cursor'] );
			}
			$job['finished'] = true;
			return $job;
		}

		$phase = $job['phase'];
		$job   = match ( $phase ) {
			self::PHASE_MOVED   => $this->restore_moved( $job, $moves ),
			self::PHASE_TRASHED => $job,
		};
		if ( self::PHASE_MOVED === $job['phase'] ) {
			return $job;
		}

		try {
			[ $next, $restored ] = $this->restore_trashed( $job, $calls );
			if ( ! empty( $next['finished'] ) ) {
				$this->end_restore( (int) $job['root'], (string) $job['post_type'] );
			}
		} catch ( Read_Failed | Write_Failed $e ) {
			if ( self::PHASE_MOVED !== $phase ) {
				throw $e;
			}
			// Keeps the counts of the subpages that this step moved back. The next step continues with the trashed ones.
			return $job;
		}
		Markers::clear_trashed_rows( ...$restored );
		return $next;
	}

	/**
	 * Moves subpages back to the restored page. The markers are deleted last, so
	 * that an interrupted step is repeated.
	 *
	 * @param array<string,mixed> $job   The job.
	 * @param int                 $moves Maximum number of markers to read.
	 * @return array<string,mixed>
	 */
	private function restore_moved( array $job, int $moves ): array {
		if ( $moves < 1 ) {
			return $job;
		}

		$root = (int) $job['root'];
		$rows = Markers::rows( Markers::moved_key( $root ), $moves, (int) $job['cursor'] );
		Subtree::reload( array_column( $rows, 'post_id' ) );
		$by_from = [];
		$done    = [];
		foreach ( $rows as $row ) {
			$job['cursor'] = $row['meta_id'];
			$chain         = Markers::moved_again( $row );
			$moved         = Markers::joined( $chain );
			$result        = $this->restore_row( $job, $row['post_id'], $moved );
			$job           = $result['job'];
			if ( $result['back'] ) {
				$by_from[ $moved['to'] ][] = $row['post_id'];
				$this->keep_urls_between( $chain );
			}
			if ( ! $result['stays'] ) {
				$done = array_merge( $done, $chain );
			}
		}

		foreach ( $by_from as $from => $ids ) {
			/** This action is documented in includes/KilnHierarchyGuard/Trash/Operations.php */
			do_action( 'kiln_hierarchy_guard_children_reparented', $ids, (int) $from, $root );
		}
		$job['work']['moves'] = count( $rows );
		if ( count( $rows ) < $moves || [] === Markers::rows( Markers::moved_key( $root ), 1, (int) $job['cursor'] ) ) {
			$job['phase']  = self::PHASE_TRASHED;
			$job['cursor'] = 0;
		}
		// Deleted after the last read, so that a step that fails counts these subpages when it is repeated.
		Markers::remove( $done );

		return $job;
	}

	/**
	 * Moves one subpage back and counts it. A subpage that the user can't edit is
	 * left where it is, and so is one that is now above the restored page.
	 *
	 * @param array<string,mixed>                                         $job   The job.
	 * @param int                                                         $id    Subpage ID.
	 * @param array{to:int,original:string,assigned:string,time:int} $moved Decoded marker.
	 * @return array{job:array<string,mixed>,back:bool,stays:bool} The job, whether the subpage is back and not in the Trash, and whether its marker is kept.
	 */
	private function restore_row( array $job, int $id, array $moved ): array {
		$post = Subtree::post( $id );
		if ( null === $post ) {
			return self::row( $job, false, false );
		}
		if ( ! $this->can( (int) $job['user'], 'edit_post', $id ) || in_array( $id, get_post_ancestors( (int) $job['root'] ), true ) ) {
			return $this->leave( $job, $id, $moved, false );
		}
		if ( (int) $post->post_parent !== $moved['to'] ) {
			return $this->moved_since( $job, $post, $moved );
		}
		if ( 'trash' === $post->post_status ) {
			return $this->back_in_trash( $job, $post, $moved );
		}
		return $this->move_back( $job, $post, $moved );
	}

	/**
	 * Counts a subpage that isn't moved back, and records its URL from before the
	 * trash.
	 *
	 * @param array<string,mixed>                                         $job   The job.
	 * @param int                                                         $id    Subpage ID.
	 * @param array{to:int,original:string,assigned:string,time:int} $moved Decoded marker.
	 * @param bool                                                        $stays Whether its marker is kept, so that a later restore tries again.
	 * @return array{job:array<string,mixed>,back:bool,stays:bool}
	 */
	private function leave( array $job, int $id, array $moved, bool $stays ): array {
		++$job['counts']['left'];
		$this->keep_original_url( $id, (int) $job['root'], $moved['original'] );
		return self::row( $job, false, $stays );
	}

	/**
	 * Handles a subpage that is no longer under the parent it was moved to. It
	 * counts as moved back if it is under the restored page with its old or
	 * assigned slug; otherwise a user moved it and it is left there.
	 *
	 * @param array<string,mixed>                                         $job   The job.
	 * @param WP_Post                                                     $post  The subpage.
	 * @param array{to:int,original:string,assigned:string,time:int} $moved Decoded marker.
	 * @return array{job:array<string,mixed>,back:bool,stays:bool}
	 */
	private function moved_since( array $job, WP_Post $post, array $moved ): array {
		$root = (int) $job['root'];
		if ( (int) $post->post_parent === $root && in_array( Paths::strip_trashed_suffix( (string) $post->post_name ), [ $moved['original'], $moved['assigned'] ], true ) ) {
			// An interrupted step may not have finished; repeating these writes is safe.
			$live = Subtree::is_live( (string) $post->post_status );
			if ( $live ) {
				$this->settle_back( (int) $post->ID, $root, $moved, self::interim( $moved ) );
			} else {
				self::keep_desired_slug( (int) $post->ID, $moved );
			}
			++$job['counts']['moved'];
			return self::row( $job, $live, false );
		}
		return $this->leave( $job, (int) $post->ID, $moved, false );
	}

	/**
	 * Moves a subpage that was trashed separately back under the restored page. It
	 * stays in the Trash. If the update fails, the marker is kept.
	 *
	 * @param array<string,mixed>                                         $job   The job.
	 * @param WP_Post                                                     $post  The subpage.
	 * @param array{to:int,original:string,assigned:string,time:int} $moved Decoded marker.
	 * @return array{job:array<string,mixed>,back:bool,stays:bool}
	 */
	private function back_in_trash( array $job, WP_Post $post, array $moved ): array {
		$id     = (int) $post->ID;
		$result = $this->mover->reparent( $id, (int) $job['root'] );
		if ( true !== $result ) {
			return $this->leave( $job, $id, $moved, false === $result );
		}
		self::keep_desired_slug( $id, $moved );
		++$job['counts']['moved'];
		return self::row( $job, false, false );
	}

	/**
	 * Sets the slug that a trashed subpage gets when it is restored to the one it
	 * had before it was moved.
	 *
	 * @param int                                                     $id    Subpage ID.
	 * @param array{to:int,original:string,assigned:string,time:int} $moved Decoded marker.
	 */
	private static function keep_desired_slug( int $id, array $moved ): void {
		if ( $moved['original'] !== $moved['assigned'] && get_post_meta( $id, '_wp_desired_post_slug', true ) === $moved['assigned'] ) {
			update_post_meta( $id, '_wp_desired_post_slug', $moved['original'] );
		}
	}

	/**
	 * Moves a subpage back under the restored page, with its original slug unless a
	 * user has changed it. If the update fails, the marker is kept.
	 *
	 * @param array<string,mixed>                                         $job   The job.
	 * @param WP_Post                                                     $post  The subpage.
	 * @param array{to:int,original:string,assigned:string,time:int} $moved Decoded marker.
	 * @return array{job:array<string,mixed>,back:bool,stays:bool}
	 */
	private function move_back( array $job, WP_Post $post, array $moved ): array {
		$id        = (int) $post->ID;
		$root      = (int) $job['root'];
		$preferred = ( '' !== $moved['original'] && (string) $post->post_name === $moved['assigned'] ) ? $moved['original'] : '';
		$interim   = Paths::uri( $post );
		$result    = $this->mover->move( $id, $root, $preferred );
		if ( true !== $result['moved'] ) {
			return $this->leave( $job, $id, $moved, false === $result['moved'] );
		}

		$this->settle_back( $id, $root, $moved, $interim );
		if ( '' !== $preferred ? $result['slug'] !== $preferred : $result['renamed'] ) {
			++$job['counts']['renamed'];
		}
		++$job['counts']['moved'];
		return self::row( $job, true, false );
	}

	/**
	 * Updates the recorded URLs of a subpage that was moved back.
	 *
	 * @param int                                                     $id      Subpage ID.
	 * @param int                                                     $root    ID of the restored page.
	 * @param array{to:int,original:string,assigned:string,time:int} $moved   Decoded marker.
	 * @param string                                                  $interim Path of the subpage while its parent was in the Trash.
	 */
	private function settle_back( int $id, int $root, array $moved, string $interim ): void {
		$post = get_post( $id );
		if ( ! $post instanceof WP_Post ) {
			return;
		}
		$paths = Subpage_Urls::old_paths( $post, $interim );
		if ( time() - $moved['time'] >= self::INTERIM_AGE ) {
			$this->ledger->record_all( $paths );
		}
		$this->ledger->prune_all( $id, $paths );
		if ( (string) $post->post_name !== $moved['original'] ) {
			$this->keep_original_url( $id, $root, $moved['original'] );
		}
	}

	/**
	 * Records the URLs that a subpage had between two moves, if it had them for
	 * INTERIM_AGE.
	 *
	 * @param array<int,array{meta_id:int,post_id:int,value:string}> $chain Result of Markers::moved_again().
	 */
	private function keep_urls_between( array $chain ): void {
		$until = null;
		foreach ( array_reverse( $chain ) as $row ) {
			$moved = Markers::decode_moved( $row['value'] );
			if ( null !== $until && $until - $moved['time'] >= self::INTERIM_AGE ) {
				$this->keep_original_url( $row['post_id'], $moved['to'], $moved['assigned'] );
			}
			$until = $moved['time'];
		}
	}

	/**
	 * Returns the path that a subpage had while its parent was in the Trash.
	 *
	 * @param array{to:int,original:string,assigned:string,time:int} $moved Decoded marker.
	 * @return string
	 */
	private static function interim( array $moved ): string {
		$to = $moved['to'] > 0 ? get_post( $moved['to'] ) : null;
		return $to instanceof WP_Post ? Paths::normalize( Paths::uri( $to ) . '/' . $moved['assigned'] ) : $moved['assigned'];
	}

	/**
	 * Builds the return value of restore_row().
	 *
	 * @param array<string,mixed> $job   The job.
	 * @param bool                $back  Whether the subpage is back and not in the Trash.
	 * @param bool                $stays Whether its marker is kept.
	 * @return array{job:array<string,mixed>,back:bool,stays:bool}
	 */
	private static function row( array $job, bool $back, bool $stays ): array {
		return [
			'job'   => $job,
			'back'  => $back,
			'stays' => $stays,
		];
	}

	/**
	 * Restores subpages that were trashed together with the page, or with a subpage
	 * that this job restores.
	 *
	 * @param array<string,mixed> $job   The job.
	 * @param int                 $calls Maximum number of markers to read and of wp_untrash_post() calls.
	 * @return array{0:array<string,mixed>,1:int[]} The job, and the IDs of the restored subpages.
	 */
	private function restore_trashed( array $job, int $calls ): array {
		if ( $calls < 1 ) {
			return [ $job, [] ];
		}

		$root     = (int) $job['root'];
		$key      = Markers::trashed_key( $root );
		$core     = Request::core_ids();
		$rows     = Markers::rows( $key, $calls, (int) $job['cursor'] );
		$room     = $calls;
		$restored = [];
		update_postmeta_cache( array_column( $rows, 'post_id' ) );

		foreach ( $rows as $row ) {
			$count = $this->untrash_child( $job, $row, $core, $room );
			if ( null === $count ) {
				break;
			}
			$job['cursor'] = $row['meta_id'];
			if ( '' !== $count ) {
				++$job['counts'][ $count ];
			}
			if ( 'restored' === $count ) {
				$restored[] = $row['post_id'];
				$this->mover->reset_slug( $row['post_id'], Markers::decode_trashed( $row['value'] )['slug'] );
			}
		}

		// The new markers follow the cursor.
		$job['total']         += Markers::adopt( $restored, $root );
		$job['work']['calls'] += $calls - $room;
		$job['finished']       = [] === Markers::rows( $key, 1, (int) $job['cursor'] );

		return [ $job, $restored ];
	}

	/**
	 * Restores one subpage from the Trash, after the trashed pages above it that were
	 * trashed with a parent too. It stays in the Trash while a page above it does, and
	 * is restored together with that page.
	 *
	 * @param array<string,mixed>                          $job  The job.
	 * @param array{meta_id:int,post_id:int,value:string} $row  Marker of the subpage.
	 * @param int[]                                        $core IDs that core restores in this request.
	 * @param int                                          $room Remaining number of wp_untrash_post() calls, by reference.
	 * @return string|null Count that the subpage belongs to, '' for none, or null when the limit was reached first.
	 * @throws Read_Failed When a read failed.
	 */
	private function untrash_child( array $job, array $row, array $core, int &$room ): ?string {
		$id = $row['post_id'];
		Subtree::reload( [ $id ] );
		$post = Subtree::post( $id );
		if ( null === $post ) {
			return '';
		}
		if ( 'trash' !== $post->post_status ) {
			// An interrupted step restored it.
			return 'restored';
		}

		$path = [ $id, ...Subtree::trashed_above( $post, (int) $job['root'] ) ];
		if ( [] !== array_intersect( $path, $core ) ) {
			// Core is about to restore this page or one above it in the same bulk action.
			self::mark_for_above( $post, $row['value'] );
			return '';
		}
		foreach ( array_reverse( $path ) as $page_id ) {
			$back = $this->bring_back( $job, $page_id, $page_id === $id, $room );
			if ( null === $back ) {
				return null;
			}
			if ( ! $back ) {
				self::mark_for_above( $post, $row['value'] );
				return 'left';
			}
		}
		return 'restored';
	}

	/**
	 * Restores a page from the Trash. Core requires the same capability to restore a
	 * post as to delete it.
	 *
	 * @param array<string,mixed> $job     The job.
	 * @param int                 $page_id The subpage of the current marker, or a page above it.
	 * @param bool                $turn    Whether it is the subpage of the current marker.
	 * @param int                 $room    Remaining number of wp_untrash_post() calls, by reference.
	 * @return bool|null Whether the page has left the Trash, or null when the limit was reached first.
	 * @throws Read_Failed When a read failed.
	 */
	private function bring_back( array $job, int $page_id, bool $turn, int &$room ): ?bool {
		if ( ( ! $turn && ! self::turn_follows( $job, $page_id ) ) || ! $this->can( (int) $job['user'], 'delete_post', $page_id ) ) {
			return false;
		}
		if ( $room < 1 ) {
			return null;
		}
		--$room;
		if ( ! $turn ) {
			// wp_untrash_post() saves every column of the cached post.
			Subtree::reload( [ $page_id ] );
		}
		self::check_marker( $page_id, Markers::trashed_key( (int) $job['root'] ) );
		Guard::run( [ $page_id ], static fn() => wp_untrash_post( $page_id ) );
		// A pre_untrash_post filter can return true without restoring the post.
		return 'trash' !== Subtree::status( $page_id );
	}

	/**
	 * Checks whether the job restores a page above a subpage, and hasn't left it in
	 * the Trash yet. A page that was trashed by itself or with another page has no
	 * marker for this job.
	 *
	 * @param array<string,mixed> $job     The job.
	 * @param int                 $page_id ID of the page.
	 * @return bool
	 * @throws Read_Failed When a read failed.
	 */
	private static function turn_follows( array $job, int $page_id ): bool {
		return ( Markers::trashed_with( $page_id )[ (int) $job['root'] ] ?? 0 ) > (int) $job['cursor'];
	}

	/**
	 * Marks a subpage that stays in the Trash for each trashed page above it, so that
	 * restoring one of these pages brings it back.
	 *
	 * @param WP_Post $post  The subpage.
	 * @param string  $value Value of its other markers.
	 * @throws Read_Failed When a read failed.
	 * @throws Write_Failed When a marker could not be saved.
	 */
	private static function mark_for_above( WP_Post $post, string $value ): void {
		$above = array_diff( Subtree::trashed_above( $post ), array_keys( Markers::trashed_with( (int) $post->ID ) ) );
		if ( ! Markers::add_trashed( (int) $post->ID, array_values( $above ), $value ) ) {
			throw new Write_Failed( 'A marker could not be saved.' );
		}
	}

	/**
	 * Checks that a subpage's meta can be read. Core restores a post as a draft when
	 * it can't read the previous status.
	 *
	 * @param int    $post_id Subpage ID.
	 * @param string $key     Key of a marker that the subpage has.
	 * @throws Read_Failed When the marker is missing from the meta.
	 */
	private static function check_marker( int $post_id, string $key ): void {
		if ( ! metadata_exists( 'post', $post_id, $key ) ) {
			// Core caches the empty result of a failed read.
			wp_cache_delete( $post_id, 'post_meta' );
			throw new Read_Failed( 'The meta of a post could not be read.' );
		}
	}

	/**
	 * Removes the recorded URLs that a restore makes obsolete. The caller must hold
	 * the page's lock.
	 *
	 * @param int    $root      ID of the restored page.
	 * @param string $post_type Post type of the page.
	 * @throws Write_Failed When a recorded URL could not be removed.
	 */
	public function end_restore( int $root, string $post_type ): void {
		$this->ledger->prune( $root );
		$this->forget_aliases( $root, $post_type );
	}

	/**
	 * Removes the old paths that were recorded on the subpages' new parent when the
	 * page was trashed, and copies of the page's old paths on its ancestors.
	 *
	 * @param int    $root      ID of the restored page.
	 * @param string $post_type Post type of the page.
	 */
	private function forget_aliases( int $root, string $post_type ): void {
		$aliases = get_post_meta( $root, Markers::ALIASES, true );
		foreach ( is_array( $aliases ) ? $aliases : [] as $alias ) {
			$this->ledger->forget_alias( $post_type, (int) ( $alias['to'] ?? 0 ), (string) ( $alias['path'] ?? '' ) );
		}
		Meta_Guard::writing( static fn() => delete_post_meta( $root, Markers::ALIASES ) );
		$paths = $this->ledger->paths_for( $root );
		$above = [] === $paths ? [] : array_map( 'intval', get_post_ancestors( $root ) );
		foreach ( $paths as $path ) {
			foreach ( $above as $id ) {
				$this->ledger->forget( $id, $path );
			}
		}
	}

	/**
	 * Records a subpage's URL from before the trash when the restore doesn't bring
	 * that URL back.
	 *
	 * @param int    $post_id  Subpage ID.
	 * @param int    $root_id  ID of the restored page.
	 * @param string $original Slug before the trash.
	 */
	private function keep_original_url( int $post_id, int $root_id, string $original ): void {
		$post = get_post( $post_id );
		$root = get_post( $root_id );
		if ( '' === $original || ! $post instanceof WP_Post || ! $root instanceof WP_Post ) {
			return;
		}
		$this->ledger->record_all( Subpage_Urls::old_paths( $post, Paths::normalize( Paths::untrashed_uri( $root ) . '/' . $original ) ) );
	}

	/**
	 * Deletes the moved markers of a permanently deleted page. The markers of
	 * trashed subpages are kept, because they are needed to restore the previous
	 * status.
	 *
	 * @param array<string,mixed> $job   The job.
	 * @param int                 $moves Maximum number of markers to delete.
	 * @return array<string,mixed>
	 */
	private function step_cleanup( array $job, int $moves ): array {
		if ( $moves < 1 ) {
			return $job;
		}

		$root = (int) $job['root'];
		$rows = Markers::rows( Markers::moved_key( $root ), $moves );
		Markers::remove( $rows );

		$job['work']['moves'] = count( $rows );
		$job['finished']      = count( $rows ) < $moves;
		return $job;
	}

	/**
	 * Works like record_aliases(), but leaves a failure to the end of the job, so
	 * that the other subpages are moved first.
	 *
	 * @param array<string,mixed> $job The job.
	 * @return array<string,mixed>
	 */
	private function try_record_aliases( array $job ): array {
		try {
			return $this->record_aliases( $job );
		} catch ( Read_Failed | Write_Failed ) {
			return $job;
		}
	}

	/**
	 * Records the trashed page's old paths on the subpages' new parent and on the
	 * page itself, unless the job did so already. The paths are also stored in the
	 * page's meta, so that a restore can remove them.
	 *
	 * @param array<string,mixed> $job The job.
	 * @return array<string,mixed>
	 * @throws Read_Failed When the paths recorded earlier could not be read.
	 * @throws Write_Failed When a path could not be saved.
	 */
	private function record_aliases( array $job ): array {
		if ( ! empty( $job['aliased'] ) ) {
			return $job;
		}
		$job['aliased'] = true;
		if ( ! Paths::pretty() ) {
			return $job;
		}

		$root    = (int) $job['root'];
		$to      = (int) $job['to'];
		$written = [];
		$paths   = array_filter( [ ...(array) $job['paths'], ...$this->ledger->paths_for( $root ) ], static fn( $path ): bool => '' !== $path && ! Paths::has_trashed_segment( (string) $path ) );
		try {
			foreach ( array_unique( $paths ) as $path ) {
				if ( $this->ledger->record_alias( (string) $job['post_type'], $to, (string) $path ) ) {
					$written[] = [
						'to'   => $to,
						'path' => (string) $path,
					];
				}
				// Record it on the page too, because the resolver doesn't redirect a path whose newest record is on a page in the Trash.
				$this->ledger->record( $root, (string) $path );
			}
		} finally {
			// Also runs when a path could not be saved.
			if ( [] !== $written ) {
				$stored = get_post_meta( $root, Markers::ALIASES, true );
				Meta_Guard::writing( static fn() => update_post_meta( $root, Markers::ALIASES, array_merge( is_array( $stored ) ? $stored : [], $written ) ) );
			}
		}
		return $job;
	}

	/**
	 * Counts a subpage that is left where it is.
	 *
	 * @param array<string,mixed> $job     The job.
	 * @param int                 $post_id Subpage ID.
	 * @param bool                $denied  Whether the user can't edit or delete it.
	 * @return array<string,mixed>
	 */
	private function keep( array $job, int $post_id, bool $denied ): array {
		++$job['counts']['kept'];
		if ( $denied ) {
			++$job['counts']['denied'];
		}
		if ( count( $job['kept_ids'] ) < Change_Log::MAX_KEPT ) {
			$job['kept_ids'][] = $post_id;
		}
		return $job;
	}

	/**
	 * Checks a capability for the job's user. Always true for user 0.
	 *
	 * @param int    $user_id    User ID.
	 * @param string $capability Meta capability.
	 * @param int    $post_id    Post ID.
	 * @return bool
	 */
	private function can( int $user_id, string $capability, int $post_id ): bool {
		if ( $user_id <= 0 ) {
			return true;
		}
		if ( get_current_user_id() === $user_id ) {
			return current_user_can( $capability, $post_id );
		}
		return user_can( $user_id, $capability, $post_id );
	}
}
