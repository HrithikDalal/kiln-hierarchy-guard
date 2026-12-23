<?php
/**
 * The trash flow's units of work.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Trash;

use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Meta_Guard;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Subtree;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Moves, trashes and restores subpages in bounded steps. A job is a plain
 * array, so the same step runs inline for small subtrees and from the batch
 * queue for large ones. Each step takes two budgets: raw moves, which are
 * cheap, and core trash or untrash calls, which run every plugin's save hooks.
 */
final class Operations {

	/**
	 * A job's type. Each place that reads one matches every type, with no
	 * default, so a stored job of a type it doesn't know fails its step.
	 */
	public const TYPE_REPARENT = 'reparent';
	public const TYPE_TRASH    = 'trash_children';
	public const TYPE_RESTORE  = 'restore';
	public const TYPE_CLEANUP  = 'cleanup';

	/**
	 * A restore's phase: moving subpages back, then restoring those trashed with it.
	 */
	public const PHASE_MOVED   = 'moved';
	public const PHASE_TRASHED = 'trashed';

	/**
	 * A job's optional fields, unset: new_job() merges what it is given over them.
	 */
	private const ARGS = [
		'to'          => 0,
		'policy'      => '',
		'fallback'    => false,
		'paths'       => [],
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
	 * A move younger than this is taken back without recording its interim URL:
	 * nobody has had time to link to it.
	 */
	public const INTERIM_AGE = HOUR_IN_SECONDS;

	/**
	 * Ledger.
	 *
	 * @var Ledger
	 */
	private Ledger $ledger;

	/**
	 * Mover.
	 *
	 * @var Mover
	 */
	private Mover $mover;

	/**
	 * Constructor.
	 *
	 * @param Ledger $ledger Ledger.
	 * @param Mover  $mover  Mover.
	 */
	public function __construct( Ledger $ledger, Mover $mover ) {
		$this->ledger = $ledger;
		$this->mover  = $mover;
	}

	/**
	 * Raw moves per step.
	 *
	 * @return int
	 */
	public static function threshold(): int {
		/**
		 * Filters how many subpages one step moves with a direct update.
		 *
		 * @since 1.0.0
		 *
		 * @param int $threshold Moves per step, 200 by default.
		 */
		return max( 1, (int) apply_filters( 'kiln_hierarchy_guard_batch_threshold', self::DEFAULT_THRESHOLD ) );
	}

	/**
	 * Core trash and untrash calls per step.
	 *
	 * @return int
	 */
	public static function core_threshold(): int {
		/**
		 * Filters how many subpages one step trashes or restores through core,
		 * which runs every plugin's save hooks for each of them.
		 *
		 * @since 1.0.0
		 *
		 * @param int $threshold Core calls per step, 25 by default.
		 */
		return max( 1, (int) apply_filters( 'kiln_hierarchy_guard_core_call_threshold', self::DEFAULT_CORE_THRESHOLD ) );
	}

	/**
	 * The job a trash policy starts, or none for leaving subpages where they are.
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
	 * The key of the marks a job writes on the subpages it handles and
	 * counts them by, or none for a job that writes none.
	 *
	 * @param string $type    One of the TYPE_ constants.
	 * @param int    $root_id The job's root.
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
	 * The job with the last mark of its kind already on the root's
	 * subpages, as a restore of an earlier trash leaves them: the job counts
	 * only the marks written after it, its own, so one that replaces an
	 * older mark still counts and the older ones never do. A restore's total
	 * is counted here too: an offer's was counted without the lock, while
	 * the process holding it still marked. Read under the root's lock, just
	 * before the job is first stored, so no step of another job on the root
	 * lands in between.
	 *
	 * @param array<string,mixed> $job A new job, or an offer being adopted.
	 * @return array<string,mixed>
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
	 * The change a job's work is part of, or none for a cleanup after a page
	 * deleted for good.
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
	 * How far a job has got: the subpages it has handled, and how many there
	 * are in all, or null when that isn't known, as for a total counted up
	 * to the cap, which is only where counting stopped.
	 *
	 * @param array<string,mixed> $job Job.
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
	 * Whether a restore's job has counted nothing yet: a total of 0 and
	 * nothing done. Only a restore whose marks no one has counted under its
	 * page's lock yet starts so, as one offered to the process holding that
	 * lock, and it may find none to bring back; until it counts one,
	 * nothing says that work is under way.
	 *
	 * @param string|null         $action One of the Change_Log::ACTION_ constants, or null.
	 * @param array<string,mixed> $job    Job.
	 * @return bool
	 */
	public static function nothing_counted( ?string $action, array $job ): bool {
		return Change_Log::ACTION_RESTORE === $action && 0 === (int) ( $job['total'] ?? 0 ) && 0 === self::progress( $job )['done'];
	}

	/**
	 * A fresh job.
	 *
	 * @param string              $type      One of the TYPE_ constants.
	 * @param int                 $root_id   The page being trashed, restored or deleted.
	 * @param string              $post_type Post type of the subtree.
	 * @param int                 $user_id   User whose capabilities apply, 0 for system contexts.
	 * @param array<string,mixed> $args      Optional: to, policy, fallback, paths, urls, total, marks_after.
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
			'aliased'     => false,
			'urls'        => [
				'count'  => (int) $urls['count'],
				'capped' => (bool) $urls['capped'],
			],
			'total'       => (int) $args['total'],
			// The last of the root's marks when the job began: those up to it, which an earlier restore left, aren't this job's.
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
	 * Runs one bounded step of a job.
	 *
	 * @param array<string,mixed> $job   Job.
	 * @param int                 $moves Most subpages this step may move or look at.
	 * @param int                 $calls Most core trash or untrash calls this step may make.
	 * @return array<string,mixed> The updated job; `work` says what this step spent.
	 */
	public function step( array $job, int $moves, int $calls ): array {
		$job['work'] = [
			'moves' => 0,
			'calls' => 0,
		];
		$moves       = max( 0, $moves );
		$calls       = max( 0, $calls );

		return match ( $job['type'] ) {
			self::TYPE_REPARENT => $this->step_reparent( $job, $moves ),
			self::TYPE_TRASH    => $this->step_trash_children( $job, $moves, $calls ),
			self::TYPE_RESTORE  => $this->step_restore( $job, $moves, $calls ),
			self::TYPE_CLEANUP  => $this->step_cleanup( $job, $moves ),
		};
	}

	/**
	 * Moves the trashed root's live children up, where
	 * Trash_Handler::trash_moved_under() put them when the page was trashed.
	 *
	 * @param array<string,mixed> $job   Job.
	 * @param int                 $moves Most children to look at.
	 * @return array<string,mixed>
	 */
	private function step_reparent( array $job, int $moves ): array {
		$root = (int) $job['root'];
		if ( 'trash' !== Subtree::status( $root ) ) {
			// The page left the trash; its restore takes back what was already moved.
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
		_prime_post_caches( $children, false, false );
		$core  = Request::core_ids();
		$moved = [];
		try {
			foreach ( $children as $child_id ) {
				$job['cursor'] = $child_id;
				// Core trashes one it is about to reach in its bulk loop, with its own policy.
				if ( ! in_array( $child_id, $core, true ) ) {
					$job = $this->move_child( $job, $child_id, $reserved, $moved );
				}
			}
		} finally {
			// Also when a move throws: listeners hear of the pages moved before it.
			$this->tell_moved( $moved, $root, (int) $job['to'] );
		}

		// Counted from the job's marks, so the step after one that died counts that one's moves too.
		$job['counts']['moved'] = Markers::tally( Markers::moved_key( $root ), (int) $job['marks_after'] );
		$job['work']['moves']   = count( $children );
		// A budget that ended on the last child leaves nothing to queue.
		$job['finished'] = count( $children ) < $moves || [] === Subtree::live_children( $root, $type, 1, (int) $job['cursor'] );
		return $job;
	}

	/**
	 * Tells listeners which subpages a trash moved up.
	 *
	 * @param int[] $moved Moved subpages.
	 * @param int   $root  The trashed page they left.
	 * @param int   $to    Their new parent, 0 for top level.
	 */
	private function tell_moved( array $moved, int $root, int $to ): void {
		if ( [] !== $moved ) {
			/**
			 * Fires after subpages were moved to a new parent with a direct update,
			 * when their parent is trashed and again when it is restored. No
			 * save_post runs for them, so search indexes and SEO plugins that cache
			 * permalinks can re-sync these IDs here.
			 *
			 * @since 1.0.0
			 *
			 * @param int[] $ids  Moved post IDs.
			 * @param int   $from The parent they left: the trashed page, or on restore the page they had moved up to, 0 for top level.
			 * @param int   $to   Their new parent, 0 for top level.
			 */
			do_action( 'kiln_hierarchy_guard_children_reparented', $moved, $root, $to );
		}
	}

	/**
	 * The job with a live target: one that went to the trash or away since
	 * the last step is passed for where the subpages move now, as
	 * Trash_Handler::trash_moved_under() decides it for the page in the
	 * Trash, whatever the Trash is set to now.
	 *
	 * @param array<string,mixed> $job Job.
	 * @return array<string,mixed>
	 */
	private static function retarget( array $job ): array {
		$to = (int) $job['to'];
		if ( $to <= 0 || Subtree::is_live( Subtree::status( $to ) ) ) {
			return $job;
		}
		$post           = get_post( (int) $job['root'] );
		$job['to']      = $post instanceof WP_Post ? Trash_Handler::trash_moved_under( $post ) : 0;
		$job['aliased'] = false;
		return $job;
	}

	/**
	 * The slug a subpage must not take under its new parent: the one the
	 * trashed page reclaims when it comes back under that same parent.
	 *
	 * @param int $root_id Trashed page.
	 * @param int $to      New parent.
	 * @return string '' when the page comes back under another parent.
	 */
	private static function reserved_slug( int $root_id, int $to ): string {
		$root = get_post( $root_id );
		if ( ! $root instanceof WP_Post || (int) $root->post_parent !== $to ) {
			return '';
		}
		$reserved = (string) get_post_meta( $root_id, '_wp_desired_post_slug', true );
		return '' !== $reserved ? $reserved : Paths::strip_trashed_suffix( (string) $root->post_name );
	}

	/**
	 * Marks one child of the trashed root, then moves it up, or counts it as
	 * kept, unmarked, when the user may not edit it or the move failed.
	 *
	 * @param array<string,mixed> $job      Job.
	 * @param int                 $child_id Child.
	 * @param string              $reserved Slug the move must not take.
	 * @param int[]               $moved    The step's moved children, added to.
	 * @return array<string,mixed>
	 */
	private function move_child( array $job, int $child_id, string $reserved, array &$moved ): array {
		if ( ! $this->can( (int) $job['user'], 'edit_post', $child_id ) ) {
			return $this->keep( $job, $child_id, true );
		}
		$to   = (int) $job['to'];
		$key  = Markers::moved_key( (int) $job['root'] );
		$plan = $this->mover->plan( $child_id, $to, '', $reserved );
		if ( null === $plan ) {
			return $this->keep( $job, $child_id, false );
		}
		// Marked first, so a step that dies right after the move still leaves the page for its restore and its count. A row a
		// step that died before the move left is replaced, so the page holds one, with the slug this move gives it.
		Markers::remove_key( $child_id, $key );
		Markers::add( $child_id, $key, Markers::encode_moved( $to, $plan['old_slug'], $plan['slug'], time() ) );
		try {
			$applied = $this->mover->apply( $child_id, $to, $plan['slug'] );
		} catch ( \Throwable $e ) {
			// What follows the update can throw after it: the database says whether the page moved, so it is told.
			if ( $this->mover->parent_of( $child_id ) === $to ) {
				$moved[] = $child_id;
			}
			throw $e;
		}
		if ( ! $applied ) {
			Markers::remove_key( $child_id, $key );
			return $this->keep( $job, $child_id, false );
		}
		$moved[] = $child_id;

		if ( $plan['renamed'] ) {
			++$job['counts']['renamed'];
			if ( $plan['recordable'] ) {
				// The alias on the new parent can't reach a renamed slug, so record it here.
				$this->ledger->record( $child_id, $plan['old_path'] );
			}
		}
		// Right after the first move, so a step that dies later still leaves the old URLs a route.
		return empty( $job['aliased'] ) ? $this->record_aliases( $job ) : $job;
	}

	/**
	 * Trashes the trashed root's live descendants, depth first.
	 *
	 * @param array<string,mixed> $job   Job.
	 * @param int                 $moves Most subpages to look at.
	 * @param int                 $calls Most core trash calls.
	 * @return array<string,mixed>
	 */
	private function step_trash_children( array $job, int $moves, int $calls ): array {
		// With the trash turned off, wp_trash_post() would delete the subpages for good.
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
		// Counted from the job's marks, so the step after one that died counts that one's trashes too.
		$job['counts']['trashed'] = Markers::tally( Markers::trashed_key( (int) $job['root'] ), (int) $job['marks_after'] );
		$job['work']              = [
			'moves' => $walk['seen'],
			'calls' => $walk['used'],
		];
		$job['finished']          = [] === $job['stack'];

		return $job;
	}

	/**
	 * Trashes the next live children of the deepest page on the stack, and
	 * puts those of them with live children of their own on top of it.
	 *
	 * @param array<string,mixed>                       $job   Job.
	 * @param array{stack:array<int,int[]>,seen:int,used:int} $walk  The stack, and the subpages seen and core calls used so far.
	 * @param int                                       $limit Most children to look at.
	 * @return array{0:array<string,mixed>,1:array{stack:array<int,int[]>,seen:int,used:int}}
	 */
	private function trash_level( array $job, array $walk, int $limit ): array {
		$type = (string) $job['post_type'];
		$top  = count( $walk['stack'] ) - 1;
		// With the live ones, the subpages this job marked and trashed: a step that died before walking under one left its subpages live.
		$kids = Subtree::children_to_trash( (int) $walk['stack'][ $top ][0], $type, $limit, (int) $walk['stack'][ $top ][1], Markers::trashed_key( (int) $job['root'] ) );
		if ( [] === $kids['live'] && [] === $kids['marked'] ) {
			array_pop( $walk['stack'] );
			return [ $job, $walk ];
		}
		_prime_post_caches( $kids['live'], false, true );

		$core                     = Request::core_ids();
		$special                  = array_values( array_filter( array_map( 'intval', [ get_option( 'page_on_front' ), get_option( 'page_for_posts' ), get_option( 'wp_page_for_privacy_policy' ) ] ) ) );
		$now_trashed              = [];
		$walk['stack'][ $top ][1] = max( [ (int) $walk['stack'][ $top ][1], ...$kids['marked'] ] );
		foreach ( $kids['live'] as $kid ) {
			$walk['stack'][ $top ][1] = max( (int) $walk['stack'][ $top ][1], $kid );
			++$walk['seen'];
			if ( in_array( $kid, $core, true ) ) {
				continue;
			}
			$result        = $this->trash_child( $job, $kid, $special );
			$job           = $result['job'];
			$walk['used'] += $result['calls'];
			if ( $result['in_trash'] ) {
				$now_trashed[] = $kid;
			}
		}

		// A page trashed now is walked when it has live subpages. One a step that died trashed is walked whatever it holds:
		// under it may sit another it trashed, with live subpages; a frame with nothing left pops after one read.
		$under = array_merge( $kids['marked'], Subtree::with_live_children( $now_trashed, $type ) );
		rsort( $under );
		foreach ( $under as $parent_id ) {
			$walk['stack'][] = [ $parent_id, 0 ];
		}
		return [ $job, $walk ];
	}

	/**
	 * Trashes one subpage through core and marks it, or counts it as kept:
	 * a page the site's settings name, one the user may not trash, or one a
	 * filter kept out of the trash.
	 *
	 * @param array<string,mixed> $job     Job.
	 * @param int                 $kid     Subpage.
	 * @param int[]               $special The front page, posts page and privacy page.
	 * @return array{job:array<string,mixed>,calls:int,in_trash:bool}
	 */
	private function trash_child( array $job, int $kid, array $special ): array {
		// Trashing the front page, posts page or privacy page would change site settings.
		if ( in_array( $kid, $special, true ) ) {
			return self::trashed( $this->keep( $job, $kid, false ), 0, false );
		}
		if ( ! $this->can( (int) $job['user'], 'delete_post', $kid ) ) {
			return self::trashed( $this->keep( $job, $kid, true ), 0, false );
		}

		$key = Markers::trashed_key( (int) $job['root'] );
		// Marked first, so the row exists even if this request dies right after the trash; once, however often a step that died tried it.
		if ( ! metadata_exists( 'post', $kid, $key ) ) {
			Markers::add( $kid, $key, '1' );
		}
		Guard::run( [ $kid ], static fn() => wp_trash_post( $kid ) );
		// A pre_trash_post filter can answer true without trashing, so the status decides.
		if ( 'trash' === Subtree::status( $kid ) ) {
			return self::trashed( $job, 1, true );
		}
		Markers::remove_key( $kid, $key );
		return self::trashed( $this->keep( $job, $kid, false ), 1, false );
	}

	/**
	 * What trash_child() returns.
	 *
	 * @param array<string,mixed> $job      Job.
	 * @param int                 $calls    Core trash calls made.
	 * @param bool                $in_trash Whether the subpage is in the trash now.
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
	 * The stack without the frames at its top that have no child left to
	 * walk past their cursor, so a budget that ended on the last subpage
	 * leaves nothing to queue.
	 *
	 * @param array<int,int[]> $stack  Frames of page and cursor.
	 * @param string           $type   Post type.
	 * @param string           $marker The trash's marker key.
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
	 * Takes back the moves and trashes for a restored root: moved subpages
	 * first, then subpages trashed with it.
	 *
	 * @param array<string,mixed> $job   Job.
	 * @param int                 $moves Most moved subpages to handle.
	 * @param int                 $calls Most core untrash calls.
	 * @return array<string,mixed>
	 */
	private function step_restore( array $job, int $moves, int $calls ): array {
		if ( in_array( Subtree::status( (int) $job['root'] ), [ '', 'trash' ], true ) ) {
			$job['finished'] = true;
			return $job;
		}

		$job = match ( $job['phase'] ) {
			self::PHASE_MOVED   => $this->restore_moved( $job, $moves ),
			self::PHASE_TRASHED => $job,
		};
		if ( self::PHASE_MOVED === $job['phase'] ) {
			return $job;
		}

		$job = $this->restore_trashed( $job, $calls );
		if ( ! empty( $job['finished'] ) ) {
			$this->end_restore( (int) $job['root'], (string) $job['post_type'] );
		}
		return $job;
	}

	/**
	 * Moves subpages back under the restored root. Listeners hear of the
	 * pages back before their rows go, and a row whose page is already back
	 * counts as moved back, so a step that died after moving some tells of
	 * them on its retry.
	 *
	 * @param array<string,mixed> $job   Job.
	 * @param int                 $moves Most rows to handle.
	 * @return array<string,mixed>
	 */
	private function restore_moved( array $job, int $moves ): array {
		if ( $moves < 1 ) {
			return $job;
		}

		$root = (int) $job['root'];
		$rows = Markers::rows( Markers::moved_key( $root ), $moves, (int) $job['cursor'] );
		_prime_post_caches( array_column( $rows, 'post_id' ), false, false );
		$by_from = [];
		$done    = [];
		foreach ( $rows as $row ) {
			$job['cursor'] = $row['meta_id'];
			$moved         = Markers::decode_moved( $row['value'] );
			$result        = $this->restore_row( $job, $row['post_id'], $moved );
			$job           = $result['job'];
			if ( $result['back'] ) {
				$by_from[ $moved['to'] ][] = $row['post_id'];
			}
			if ( ! $result['stays'] ) {
				$done[] = $row;
			}
		}

		foreach ( $by_from as $from => $ids ) {
			/** This action is documented in includes/KilnHierarchyGuard/Trash/Operations.php */
			do_action( 'kiln_hierarchy_guard_children_reparented', $ids, (int) $from, $root );
		}
		Markers::remove( $done );
		$job['work']['moves'] = count( $rows );
		if ( count( $rows ) < $moves || [] === Markers::rows( Markers::moved_key( $root ), 1, (int) $job['cursor'] ) ) {
			$job['phase']  = self::PHASE_TRASHED;
			$job['cursor'] = 0;
		}

		return $job;
	}

	/**
	 * Moves one subpage back under the restored root and counts it. One the
	 * job's user can't edit is left as it is, with its row for a restore by
	 * someone who can, and keeps its URL from before the trash.
	 *
	 * @param array<string,mixed>                                         $job   Job.
	 * @param int                                                         $id    Subpage.
	 * @param array{to:int,original:string,assigned:string,time:int} $moved Its moved row.
	 * @return array{job:array<string,mixed>,back:bool,stays:bool} The job with the subpage counted; back when the subpage sits under the root out of the Trash, for listeners; stays when its row stays, as a missing right or an update that failed leaves it for a later restore.
	 */
	private function restore_row( array $job, int $id, array $moved ): array {
		$post = get_post( $id );
		if ( ! $post instanceof WP_Post ) {
			return self::row( $job, false, false );
		}
		if ( ! $this->can( (int) $job['user'], 'edit_post', $id ) ) {
			++$job['counts']['left'];
			$this->keep_original_url( $id, (int) $job['root'], $moved['original'] );
			return self::row( $job, false, true );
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
	 * A subpage no longer where the trash moved it: back under the root
	 * already, with the slug it had or was given, when a step that died
	 * moved it, else moved by an editor since, so it is left there.
	 *
	 * @param array<string,mixed>                                         $job   Job.
	 * @param WP_Post                                                     $post  Subpage.
	 * @param array{to:int,original:string,assigned:string,time:int} $moved Its moved row.
	 * @return array{job:array<string,mixed>,back:bool,stays:bool}
	 */
	private function moved_since( array $job, WP_Post $post, array $moved ): array {
		$root = (int) $job['root'];
		if ( (int) $post->post_parent === $root && in_array( Paths::strip_trashed_suffix( (string) $post->post_name ), [ $moved['original'], $moved['assigned'] ], true ) ) {
			// The step that moved it back may have died before what follows the move: done again, each write is a no-op the second time.
			$live = Subtree::is_live( (string) $post->post_status );
			if ( $live ) {
				$this->settle_back( (int) $post->ID, $root, $moved, self::interim( $moved ) );
			} else {
				self::keep_desired_slug( (int) $post->ID, $moved );
			}
			++$job['counts']['moved'];
			return self::row( $job, $live, false );
		}
		++$job['counts']['left'];
		$this->keep_original_url( (int) $post->ID, $root, $moved['original'] );
		return self::row( $job, false, false );
	}

	/**
	 * A subpage moved up, then trashed on its own: put back under the root,
	 * still in the Trash, with the slug it is to get back when restored.
	 *
	 * @param array<string,mixed>                                         $job   Job.
	 * @param WP_Post                                                     $post  Subpage.
	 * @param array{to:int,original:string,assigned:string,time:int} $moved Its moved row.
	 * @return array{job:array<string,mixed>,back:bool,stays:bool}
	 */
	private function back_in_trash( array $job, WP_Post $post, array $moved ): array {
		$id = (int) $post->ID;
		if ( ! $this->mover->reparent( $id, (int) $job['root'] ) ) {
			++$job['counts']['left'];
			return self::row( $job, false, true );
		}
		self::keep_desired_slug( $id, $moved );
		++$job['counts']['moved'];
		return self::row( $job, false, false );
	}

	/**
	 * Gives a subpage that sits in the Trash back the slug it had before the
	 * trash moved it, for when it is restored.
	 *
	 * @param int                                                     $id    Subpage.
	 * @param array{to:int,original:string,assigned:string,time:int} $moved Its moved row.
	 */
	private static function keep_desired_slug( int $id, array $moved ): void {
		if ( $moved['original'] !== $moved['assigned'] && get_post_meta( $id, '_wp_desired_post_slug', true ) === $moved['assigned'] ) {
			update_post_meta( $id, '_wp_desired_post_slug', $moved['original'] );
		}
	}

	/**
	 * Moves a live subpage back under the root, with its original slug
	 * unless an editor renamed it since, and keeps the URLs it had. One the
	 * database refuses to move stays where it is, with its row for a later
	 * restore, and keeps its URL from before the trash, as one an editor
	 * moved since does (moved_since()).
	 *
	 * @param array<string,mixed>                                         $job   Job.
	 * @param WP_Post                                                     $post  Subpage.
	 * @param array{to:int,original:string,assigned:string,time:int} $moved Its moved row.
	 * @return array{job:array<string,mixed>,back:bool,stays:bool}
	 */
	private function move_back( array $job, WP_Post $post, array $moved ): array {
		$id        = (int) $post->ID;
		$root      = (int) $job['root'];
		$preferred = ( '' !== $moved['original'] && (string) $post->post_name === $moved['assigned'] ) ? $moved['original'] : '';
		$interim   = Paths::uri( $post );
		$result    = $this->mover->move( $id, $root, $preferred );
		if ( ! $result['moved'] ) {
			++$job['counts']['left'];
			$this->keep_original_url( $id, $root, $moved['original'] );
			return self::row( $job, false, true );
		}

		$this->settle_back( $id, $root, $moved, $interim );
		if ( '' !== $preferred ? $result['slug'] !== $preferred : $result['renamed'] ) {
			++$job['counts']['renamed'];
		}
		++$job['counts']['moved'];
		return self::row( $job, true, false );
	}

	/**
	 * What follows moving a subpage back: the URL it had while its parent was
	 * in the Trash keeps working when the move is old enough to have been
	 * linked to, its entry for the URL it is back at goes, and the URL from
	 * before the trash is kept when it didn't get its slug back.
	 *
	 * @param int                                                     $id      Subpage, back under the root.
	 * @param int                                                     $root    Restored root.
	 * @param array{to:int,original:string,assigned:string,time:int} $moved   Its moved row.
	 * @param string                                                  $interim Its URL while the parent was in the Trash.
	 */
	private function settle_back( int $id, int $root, array $moved, string $interim ): void {
		$post = get_post( $id );
		if ( ! $post instanceof WP_Post ) {
			return;
		}
		if ( Paths::is_recordable( $post ) && time() - $moved['time'] >= self::INTERIM_AGE ) {
			// Links made while the parent was in the trash keep working.
			$this->ledger->record( $id, $interim );
		}
		$this->ledger->prune( $id );
		if ( (string) $post->post_name !== $moved['original'] ) {
			$this->keep_original_url( $id, $root, $moved['original'] );
		}
	}

	/**
	 * The URL a subpage had under the page the trash moved it to, with the
	 * slug it was given there.
	 *
	 * @param array{to:int,original:string,assigned:string,time:int} $moved Its moved row.
	 * @return string
	 */
	private static function interim( array $moved ): string {
		$to = $moved['to'] > 0 ? get_post( $moved['to'] ) : null;
		return $to instanceof WP_Post ? Paths::normalize( Paths::uri( $to ) . '/' . $moved['assigned'] ) : $moved['assigned'];
	}

	/**
	 * What restore_row() returns.
	 *
	 * @param array<string,mixed> $job   Job.
	 * @param bool                $back  Whether the subpage sits under the root out of the Trash.
	 * @param bool                $stays Whether its row stays.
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
	 * Restores subpages trashed together with the root. Their marker row makes
	 * core give them their previous status. One the job's user can't delete,
	 * the right core asks for to restore it, stays in the Trash with its row.
	 *
	 * @param array<string,mixed> $job   Job.
	 * @param int                 $calls Most rows to handle.
	 * @return array<string,mixed>
	 */
	private function restore_trashed( array $job, int $calls ): array {
		if ( $calls < 1 ) {
			return $job;
		}

		$root = (int) $job['root'];
		$core = Request::core_ids();
		$rows = Markers::rows( Markers::trashed_key( $root ), $calls, (int) $job['cursor'] );
		$done = [];
		$used = 0;
		_prime_post_caches( array_column( $rows, 'post_id' ), false, false );

		foreach ( $rows as $row ) {
			$job['cursor'] = $row['meta_id'];
			$id            = $row['post_id'];
			if ( in_array( $id, $core, true ) ) {
				// Core restores it next in its bulk loop; the row gives it its previous status.
				continue;
			}
			if ( 'trash' !== get_post_status( $id ) ) {
				$done[] = $row;
				continue;
			}
			if ( ! $this->can( (int) $job['user'], 'delete_post', $id ) ) {
				++$job['counts']['left'];
				continue;
			}

			++$used;
			Guard::run( [ $id ], static fn() => wp_untrash_post( $id ) );
			// A pre_untrash_post filter can answer true without restoring, so the status decides.
			$status = Subtree::status( $id );
			if ( 'trash' === $status ) {
				// Its row stays, so it still gets its previous status whenever it does leave the trash.
				++$job['counts']['left'];
				continue;
			}
			$done[] = $row;
			if ( '' !== $status ) {
				++$job['counts']['restored'];
			}
		}

		Markers::remove( $done );
		$job['work']['calls'] += $used;
		$job['finished']       = count( $rows ) < $calls || [] === Markers::rows( Markers::trashed_key( $root ), 1, (int) $job['cursor'] );

		return $job;
	}

	/**
	 * Ends a restore: the page's own entry for the path it is back at goes,
	 * and forget_aliases() runs. An entry for a path it no longer has stays
	 * and leads to it. The one end of every restore, run under the page's
	 * lock: a restore job's last step, and a page that left the Trash with
	 * no subpages to bring back (Trash_Handler).
	 *
	 * @param int    $root      Restored page.
	 * @param string $post_type Its post type.
	 */
	public function end_restore( int $root, string $post_type ): void {
		$this->ledger->prune( $root );
		$this->forget_aliases( $root, $post_type );
	}

	/**
	 * Removes the aliases a page's trash recorded, and every entry a page
	 * above it holds for one of the page's own old paths: a copy a later
	 * trash or delete of a page above carried up. So the page's own old URL
	 * leads to it again, whether that page above is in the Trash now or not;
	 * the subpages' own URLs from before the trash are recorded on them
	 * (keep_original_url()). A page above it that has lived at one of those
	 * old URLs itself since loses its entry there too. Runs when a restore
	 * ends (end_restore()).
	 *
	 * @param int    $root      Restored page.
	 * @param string $post_type Its post type.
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
	 * Records a subpage's URL from before the trash on it, when the restore
	 * could not give that URL back. The aliases that served it are about to go.
	 *
	 * @param int    $post_id  Subpage.
	 * @param int    $root_id  Restored root.
	 * @param string $original Slug the subpage had before the trash.
	 */
	private function keep_original_url( int $post_id, int $root_id, string $original ): void {
		$post = get_post( $post_id );
		$root = get_post( $root_id );
		if ( '' === $original || ! $post instanceof WP_Post || ! $root instanceof WP_Post || ! Paths::is_recordable( $post ) ) {
			return;
		}
		$this->ledger->record( $post_id, Paths::normalize( Paths::untrashed_uri( $root ) . '/' . $original ) );
	}

	/**
	 * Deletes the moved rows that point at a permanently deleted root. Rows of
	 * subpages trashed with it stay, so those still come back with their
	 * previous status; they go when the subpage is restored or deleted.
	 *
	 * @param array<string,mixed> $job   Job.
	 * @param int                 $moves Most rows to delete.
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
	 * Records the old parent paths on the new parent, once per job and only
	 * after a subpage actually moved, and on the root itself. Remembers the
	 * aliases on the root so the restore can remove them.
	 *
	 * @param array<string,mixed> $job Job.
	 * @return array<string,mixed>
	 */
	private function record_aliases( array $job ): array {
		$job['aliased'] = true;
		if ( ! Paths::pretty() ) {
			return $job;
		}

		$root    = (int) $job['root'];
		$to      = (int) $job['to'];
		$written = [];
		foreach ( (array) $job['paths'] as $path ) {
			if ( $this->ledger->record_alias( (string) $job['post_type'], $to, (string) $path ) ) {
				$written[] = [
					'to'   => $to,
					'path' => (string) $path,
				];
			}
			// Held by the page in the trash, the path tells the resolver not to redirect it.
			$this->ledger->record( $root, (string) $path );
		}

		if ( [] !== $written ) {
			$stored = get_post_meta( $root, Markers::ALIASES, true );
			Meta_Guard::writing( static fn() => update_post_meta( $root, Markers::ALIASES, array_merge( is_array( $stored ) ? $stored : [], $written ) ) );
		}
		return $job;
	}

	/**
	 * Counts a subpage left where it is.
	 *
	 * @param array<string,mixed> $job     Job.
	 * @param int                 $post_id Subpage.
	 * @param bool                $denied  Whether the user lacked the capability.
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
	 * Whether the job's user may act on a post. User 0 is a system context and trusted.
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
