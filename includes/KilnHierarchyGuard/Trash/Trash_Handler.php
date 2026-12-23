<?php
/**
 * Applies the trash policy to a page's subpages and reverses it on restore.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Trash;

use KilnHierarchyGuard\Batch\CLI_Command;
use KilnHierarchyGuard\Batch\Queue;
use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Subtree;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Snapshots in wp_trash_post, acts in trashed_post once core has succeeded,
 * and takes back its own moves after any save that brings a page out of the
 * trash. Work beyond the request's budget goes to the batch queue.
 */
final class Trash_Handler {

	/**
	 * Snapshots taken in wp_trash_post, keyed by post ID.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $snapshots = [];

	/**
	 * Pages that left the trash in this request, keyed by ID, valued by post type.
	 *
	 * @var array<int,string>
	 */
	private array $pending = [];

	/**
	 * Inline work done in this request, across every page it trashed or restored.
	 *
	 * @var array{moves:int,calls:int}
	 */
	private array $spent = [
		'moves' => 0,
		'calls' => 0,
	];

	/**
	 * Ledger.
	 *
	 * @var Ledger
	 */
	private Ledger $ledger;

	/**
	 * Operations.
	 *
	 * @var Operations
	 */
	private Operations $operations;

	/**
	 * Queue.
	 *
	 * @var Queue
	 */
	private Queue $queue;

	/**
	 * Change log.
	 *
	 * @var Change_Log
	 */
	private Change_Log $log;

	/**
	 * Constructor.
	 *
	 * @param Ledger     $ledger     Ledger.
	 * @param Operations $operations Operations.
	 * @param Queue      $queue      Queue.
	 * @param Change_Log $log        Change log.
	 */
	public function __construct( Ledger $ledger, Operations $operations, Queue $queue, Change_Log $log ) {
		$this->ledger     = $ledger;
		$this->operations = $operations;
		$this->queue      = $queue;
		$this->log        = $log;
	}

	/**
	 * Hooks into core.
	 */
	public function register(): void {
		add_action( 'wp_trash_post', [ $this, 'before_trash' ] );
		add_action( 'trashed_post', [ $this, 'after_trash' ] );
		add_action( 'transition_post_status', [ $this, 'on_transition' ], 10, 3 );
		add_action( 'wp_after_insert_post', [ $this, 'after_save' ], 20 );
		add_action( 'shutdown', [ $this, 'flush_pending' ] );
		add_action( 'deleted_post', [ $this, 'on_deleted' ], 10, 2 );
	}

	/**
	 * The policy for one page: the setting, then the per-page filter.
	 *
	 * @param WP_Post $post Page being trashed.
	 * @return string One of Settings::POLICIES.
	 */
	public static function policy_for( WP_Post $post ): string {
		$default = Settings::trash_policy();

		/**
		 * Filters the trash policy for one page with subpages.
		 *
		 * @since 1.0.0
		 *
		 * @param string  $policy One of Settings::POLICIES.
		 * @param WP_Post $post   The page being trashed.
		 */
		$policy = (string) apply_filters( 'kiln_hierarchy_guard_trash_policy', $default, $post );

		return in_array( $policy, Settings::POLICIES, true ) ? $policy : $default;
	}

	/**
	 * What trashing a page does to its subpages under a policy: the policy
	 * itself, except that the subpages move up one level when the Trash is
	 * turned off, as a deleted page's subpages always do, and when trashing
	 * them too would trash more than the count cap in one click. The trash,
	 * the editor panel, the classic box and the trash dialog all read it.
	 *
	 * @param string $policy      One of Settings::POLICIES.
	 * @param int    $descendants The page's live descendants, counted up to the cap plus one at least.
	 * @return array{policy:string,fallback:bool} The policy that applies, and whether the cap made it move them up.
	 */
	public static function effective_policy( string $policy, int $descendants ): array {
		if ( self::trash_is_off() ) {
			return [
				'policy'   => Settings::POLICY_REPARENT,
				'fallback' => false,
			];
		}
		// One click must never fill the trash beyond what core can empty in one request.
		$fallback = Settings::POLICY_TRASH_CHILDREN === $policy && $descendants > Subtree::count_cap();
		return [
			'policy'   => $fallback ? Settings::POLICY_REPARENT : $policy,
			'fallback' => $fallback,
		];
	}

	/**
	 * Whether the site deletes posts outright instead of trashing them
	 * (EMPTY_TRASH_DAYS 0). Then a deleted page's subpages always move up
	 * one level, whatever the policy.
	 *
	 * @return bool
	 */
	public static function trash_is_off(): bool {
		return ! EMPTY_TRASH_DAYS;
	}

	/**
	 * Where a trash or delete done now moves a page's subpages up to: where
	 * a trash moves them (trash_moved_under()), or, with the Trash off, the
	 * page's own parent, whatever that parent's status, as core's
	 * wp_delete_post() moves them. 0 for the top level.
	 *
	 * @param WP_Post $post The page trashed or deleted.
	 * @return int
	 */
	public static function moves_under( WP_Post $post ): int {
		return self::trash_is_off() ? (int) $post->post_parent : self::trash_moved_under( $post );
	}

	/**
	 * Where a trash moves a page's subpages up to: its nearest ancestor not
	 * in the Trash, 0 for the top level, worked out now. A page in the Trash
	 * was trashed while the Trash was on, so this rule applies to it even
	 * after the Trash is turned off; moves_under() answers where a trash or
	 * delete done now would move them.
	 *
	 * @param WP_Post $post The page trashed.
	 * @return int
	 */
	public static function trash_moved_under( WP_Post $post ): int {
		return Subtree::nearest_live_ancestor( $post );
	}

	/**
	 * Resolves the policy and snapshots paths. Writes nothing for the page: the trash can still fail.
	 *
	 * @param mixed $post_id Post being trashed.
	 */
	public function before_trash( $post_id ): void {
		$id = (int) $post_id;
		unset( $this->snapshots[ $id ] );
		if ( Guard::covers( $id ) ) {
			return;
		}
		$post = get_post( $id );
		if ( ! $post instanceof WP_Post || ! Post_Types::is_supported( (string) $post->post_type ) ) {
			return;
		}
		$type = (string) $post->post_type;
		if ( ! Subtree::has_live_children( $id, $type ) ) {
			$this->log->retire( get_current_user_id(), Change_Log::ACTION_TRASH );
			return;
		}

		$cap         = Subtree::count_cap();
		$descendants = Subtree::count_live_descendants( $id, $type, $cap );
		$applied     = self::effective_policy( self::policy_for( $post ), $descendants );

		$paths = array_values(
			array_unique(
				array_filter(
					array_merge( [ Paths::untrashed_uri( $post ) ], $this->ledger->paths_for( $id ) ),
					static fn( string $path ): bool => '' !== $path && ! Paths::has_trashed_segment( $path )
				)
			)
		);

		$this->snapshots[ $id ] = [
			'policy'    => $applied['policy'],
			'fallback'  => $applied['fallback'],
			'to'        => self::moves_under( $post ),
			'paths'     => $paths,
			'post_type' => $type,
			'urls'      => [
				'count'  => min( $descendants, $cap ),
				'capped' => $descendants > $cap,
			],
		];
	}

	/**
	 * Applies the snapshot's policy now that core has trashed the post.
	 *
	 * @param mixed $post_id Trashed post.
	 */
	public function after_trash( $post_id ): void {
		$id = (int) $post_id;
		if ( Guard::covers( $id ) || ! isset( $this->snapshots[ $id ] ) ) {
			return;
		}
		$snapshot = $this->snapshots[ $id ];
		unset( $this->snapshots[ $id ] );

		$post_type = (string) $snapshot['post_type'];
		$user      = get_current_user_id();
		$cap       = Subtree::count_cap();
		$type      = Operations::type_for_policy( (string) $snapshot['policy'] );

		if ( null === $type ) {
			$kept = Subtree::count_live_children( $id, $post_type, $cap );
			$this->log->record(
				$user,
				Change_Log::ACTION_TRASH,
				$post_type,
				[
					'root'   => $id,
					'to'     => (int) $snapshot['to'],
					'policy' => Settings::POLICY_KEEP,
					'counts' => [ 'kept' => $kept ],
					'urls'   => $snapshot['urls'],
				]
			);
			$this->cli( [ self::left_line( $kept, $id ) ] );
			return;
		}

		$job = Operations::new_job(
			$type,
			$id,
			$post_type,
			$user,
			[
				'to'       => (int) $snapshot['to'],
				'policy'   => (string) $snapshot['policy'],
				'fallback' => (bool) $snapshot['fallback'],
				'paths'    => $snapshot['paths'],
				'urls'     => $snapshot['urls'],
				'total'    => Operations::TYPE_REPARENT === $type ? Subtree::count_live_children( $id, $post_type, $cap ) : (int) $snapshot['urls']['count'],
			]
		);

		$this->dispatch( $job );
	}

	/**
	 * Notes a page leaving the trash by any route. The restore itself waits
	 * until the page's own save has finished.
	 *
	 * @param mixed $new_status New status.
	 * @param mixed $old_status Old status.
	 * @param mixed $post       Post.
	 */
	public function on_transition( $new_status, $old_status, $post ): void {
		// Runs on every status change on the site: the cheapest checks come first.
		if ( 'trash' !== $old_status || 'trash' === $new_status || ! $post instanceof WP_Post ) {
			return;
		}
		$id = (int) $post->ID;
		if ( Guard::covers( $id ) || ! Post_Types::is_supported( (string) $post->post_type ) ) {
			return;
		}

		// Restored on its own, the subpage drops out of its parent's restore.
		Markers::clear_trashed_rows( $id );
		$this->pending[ $id ] = (string) $post->post_type;
	}

	/**
	 * Restores a page's subpages once its own save is complete.
	 *
	 * @param mixed $post_id Saved post.
	 */
	public function after_save( $post_id ): void {
		$id = (int) $post_id;
		if ( ! isset( $this->pending[ $id ] ) ) {
			return;
		}
		$type = $this->pending[ $id ];
		unset( $this->pending[ $id ] );

		$this->start_restore( $id, $type, true );
	}

	/**
	 * Queues the restores of pages whose save never reached wp_after_insert_post.
	 */
	public function flush_pending(): void {
		foreach ( $this->pending as $id => $type ) {
			unset( $this->pending[ $id ] );
			$this->start_restore( (int) $id, $type, false );
		}
	}

	/**
	 * Cleans up after a root page that was deleted for good.
	 *
	 * @param mixed $post_id Deleted post.
	 * @param mixed $post    Its object, as core passes it.
	 */
	public function on_deleted( $post_id, $post ): void {
		$id = (int) $post_id;
		if ( ! $post instanceof WP_Post || ! Post_Types::is_supported( (string) $post->post_type ) ) {
			return;
		}
		if ( [] !== Markers::rows( Markers::moved_key( $id ), 1 ) ) {
			$this->dispatch( Operations::new_job( Operations::TYPE_CLEANUP, $id, (string) $post->post_type, 0 ) );
			return;
		}
		if ( null === $this->queue->load( $id ) && null === $this->queue->offered( $id ) ) {
			return;
		}
		$token = $this->queue->lock( $id );
		if ( 0 === $token ) {
			// A run holds the lock; it finds the page gone at its next step and ends the job.
			return;
		}
		$this->queue->delete( $id );
		$this->queue->discard_offer( $id );
		$this->queue->unlock( $id, $token );
	}

	/**
	 * WP-CLI lines about a trash or restore, with what is left for the queue
	 * when work is; none for a cleanup.
	 *
	 * @param array<string,mixed> $job    Job after its inline step.
	 * @param bool                $queued Whether work is left for the queue.
	 * @return string[]
	 */
	public static function cli_lines( array $job, bool $queued ): array {
		// A cleanup after a page deleted for good says nothing.
		if ( null === Operations::action_for( (string) $job['type'] ) ) {
			return [];
		}
		$lines = self::outcome_lines( $job );
		// A restore handed off with nothing counted may have nothing to bring back: it says nothing is queued.
		if ( $queued && ! Operations::nothing_counted( Operations::action_for( (string) $job['type'] ), $job ) ) {
			$lines[] = self::queued_line( $job );
		}
		return $lines;
	}

	/**
	 * WP-CLI lines about what a trash or restore did to the subpages: the
	 * one table an inline trash or restore and the process-jobs command
	 * both print; none for a cleanup.
	 *
	 * @param array<string,mixed> $job Job.
	 * @return string[]
	 */
	public static function outcome_lines( array $job ): array {
		$lines = match ( Operations::action_for( (string) $job['type'] ) ) {
			Change_Log::ACTION_TRASH   => self::trash_lines( $job ),
			Change_Log::ACTION_RESTORE => self::restore_lines( $job ),
			null                       => [],
		};
		if ( (int) $job['counts']['denied'] > 0 ) {
			$lines[] = sprintf( 'Skipped %s the user cannot change.', CLI_Command::subpages( (int) $job['counts']['denied'] ) );
		}
		return $lines;
	}

	/**
	 * The WP-CLI line about the work left for the queue: how much, when the
	 * total is known.
	 *
	 * @param array<string,mixed> $job Job after its inline step.
	 * @return string
	 */
	private static function queued_line( array $job ): string {
		$progress = Operations::progress( $job );
		$more     = null === $progress['total'] ? 0 : $progress['total'] - $progress['done'];
		if ( $more < 1 ) {
			return sprintf( 'The rest are queued. Run `%s` to finish now.', CLI_Command::PROCESS_JOBS );
		}
		return 1 === $more
			? sprintf( '1 more is queued. Run `%s` to finish now.', CLI_Command::PROCESS_JOBS )
			: sprintf( '%s more are queued. Run `%s` to finish now.', number_format( $more ), CLI_Command::PROCESS_JOBS );
	}

	/**
	 * WP-CLI lines about the subpages a trash moved up, trashed or left.
	 *
	 * @param array<string,mixed> $job Job.
	 * @return string[]
	 */
	private static function trash_lines( array $job ): array {
		$root   = (int) $job['root'];
		$counts = (array) $job['counts'];
		$lines  = [];
		if ( (int) $counts['moved'] > 0 ) {
			$lines[] = (int) $job['to'] > 0
				? sprintf( 'Moved %s of page %d up under page %d.', CLI_Command::subpages( (int) $counts['moved'] ), $root, (int) $job['to'] )
				: sprintf( 'Moved %s of page %d to the top level.', CLI_Command::subpages( (int) $counts['moved'] ), $root );
		}
		if ( (int) $counts['trashed'] > 0 ) {
			$lines[] = sprintf( 'Trashed %s of page %d with it.', CLI_Command::subpages( (int) $counts['trashed'] ), $root );
		}
		$stayed = (int) $counts['kept'] - (int) $counts['denied'];
		if ( $stayed > 0 ) {
			$lines[] = self::left_line( $stayed, $root );
		}
		return $lines;
	}

	/**
	 * The WP-CLI line about subpages of a trashed page left where they are.
	 *
	 * @param int $count Subpages.
	 * @param int $root  Trashed page.
	 * @return string
	 */
	private static function left_line( int $count, int $root ): string {
		return sprintf( 'Left %s of page %d where %s.', CLI_Command::subpages( $count ), $root, 1 === $count ? 'it is' : 'they are' );
	}

	/**
	 * WP-CLI lines about the subpages a restore moved back, restored or left.
	 *
	 * @param array<string,mixed> $job Job.
	 * @return string[]
	 */
	private static function restore_lines( array $job ): array {
		$root   = (int) $job['root'];
		$counts = (array) $job['counts'];
		$lines  = [];
		if ( (int) $counts['moved'] > 0 ) {
			$lines[] = sprintf( 'Moved %s back under page %d.', CLI_Command::subpages( (int) $counts['moved'] ), $root );
		}
		if ( (int) $counts['restored'] > 0 ) {
			$lines[] = sprintf( 'Restored %s of page %d from the trash.', CLI_Command::subpages( (int) $counts['restored'] ), $root );
		}
		if ( (int) $counts['left'] > 0 ) {
			// True of each subpage left: one the database refused to move, one an editor moved since, and one another plugin kept in the Trash.
			$left    = (int) $counts['left'];
			$lines[] = sprintf( 'Could not bring back %s of page %d; %s where %s.', CLI_Command::subpages( $left ), $root, 1 === $left ? 'it is' : 'they are', 1 === $left ? 'it was' : 'they were' );
		}
		return $lines;
	}

	/**
	 * Starts the restore of a page that left the trash. With nothing the
	 * trash flow changed under it to bring back, counted under its lock, the
	 * restore ends there, as a restore job ends (Operations::end_restore()).
	 * Otherwise a restore job is dispatched; so it is when another process
	 * holds the lock, as a step of the page's trash job does: the job waits
	 * for that process as its offer and takes back whatever that step marks.
	 *
	 * @param int    $root_id Restored page.
	 * @param string $type    Its post type.
	 * @param bool   $inline  Whether to do the first batch in this request.
	 */
	private function start_restore( int $root_id, string $type, bool $inline ): void {
		$size = $this->end_if_nothing_to_restore( $root_id, $type );
		if ( 0 === $size ) {
			$this->log->retire( get_current_user_id(), Change_Log::ACTION_RESTORE );
			return;
		}
		// The lock is free again here: dispatch() takes it itself.
		$this->dispatch( Operations::new_job( Operations::TYPE_RESTORE, $root_id, $type, get_current_user_id(), [ 'total' => $size ?? Markers::count( $root_id, Subtree::count_cap() ) ] ), $inline );
	}

	/**
	 * Under a restored page's lock, how many marks its restore has to take
	 * back, ending the restore when there are none.
	 *
	 * @param int    $root_id Restored page.
	 * @param string $type    Its post type.
	 * @return int|null The marks, counted up to the cap; null when another process holds the lock.
	 */
	private function end_if_nothing_to_restore( int $root_id, string $type ): ?int {
		$token = $this->queue->lock( $root_id );
		if ( 0 === $token ) {
			return null;
		}
		try {
			$size = Markers::count( $root_id, Subtree::count_cap() );
			if ( 0 === $size ) {
				$this->operations->end_restore( $root_id, $type );
			}
			return $size;
		} finally {
			$this->queue->unlock( $root_id, $token );
		}
	}

	/**
	 * Runs the first batch of a job inline, within what is left of this
	 * request's budget, and queues the rest. A job for a page whose batch is
	 * running in another process is handed to that process instead. A run may
	 * update the job before this request ends: it writes the job's own record,
	 * not the change this request writes once at its end (Change_Log).
	 *
	 * @param array<string,mixed> $job    Job.
	 * @param bool                $inline Whether to do any work in this request.
	 */
	private function dispatch( array $job, bool $inline = true ): void {
		$root  = (int) $job['root'];
		$token = $this->queue->lock( $root );
		if ( 0 === $token ) {
			$job['change'] = $this->summarize( $job, true );
			$this->queue->offer( $job );
			$this->queue->schedule();
			$this->cli( self::cli_lines( $job, true ) );
			return;
		}

		$running = true;
		try {
			$this->supersede( $root );
			// Saved with its change before any work, so a step that throws, or a request that dies, leaves the job and its record for the next run.
			$job['change'] = $this->summarize( $job, true );
			$job           = Operations::with_baseline( $job );
			$this->queue->save( $job );

			$job           = $this->step_inline( $job, $inline );
			$running       = empty( $job['finished'] );
			$job['change'] = $this->summarize( $job, $running );
			if ( $running ) {
				$this->queue->save( $job );
			} else {
				$this->queue->delete( $root );
			}
		} finally {
			$this->queue->unlock( $root, $token );
			// Scheduled after the unlock, and when the step threw too: the job waits, and an offer that arrived during the step needs a run.
			if ( $running || null !== $this->queue->offered( $root ) ) {
				$this->queue->schedule();
			}
		}
		$this->cli( self::cli_lines( $job, $running ) );
	}

	/**
	 * The job's first step, within what is left of this request's budget;
	 * none when the budget is spent or the work is not to be done inline. A
	 * step that throws is recorded as failed (Change_Log::run_step()).
	 *
	 * @param array<string,mixed> $job    Job, with its change.
	 * @param bool                $inline Whether to do any work in this request.
	 * @return array<string,mixed>
	 */
	private function step_inline( array $job, bool $inline ): array {
		$moves = $inline ? max( 0, Operations::threshold() - $this->spent['moves'] ) : 0;
		$calls = $inline ? max( 0, Operations::core_threshold() - $this->spent['calls'] ) : 0;
		if ( $moves < 1 && $calls < 1 ) {
			return $job;
		}
		$job                   = $this->log->run_step( $job, fn( array $job ): array => Ledger::deferred( fn() => $this->operations->step( $job, $moves, $calls ) ) );
		$this->spent['moves'] += (int) $job['work']['moves'];
		$this->spent['calls'] += (int) $job['work']['calls'];
		return $job;
	}

	/**
	 * Closes the records of the job and offer this one replaces. It runs
	 * under the root's lock, before the new job is saved, so nothing else
	 * writes those records in between.
	 *
	 * @param int $root_id Root page.
	 */
	private function supersede( int $root_id ): void {
		foreach ( [ $this->queue->load( $root_id ), $this->queue->take_offer( $root_id ) ] as $old ) {
			if ( null !== $old ) {
				$this->log->update( $old, false );
			}
		}
	}

	/**
	 * Records the job's root in the user's change summary. A cleanup after a
	 * page deleted for good is no change.
	 *
	 * @param array<string,mixed> $job     Job.
	 * @param bool                $running Whether work is left for the queue.
	 * @return string Change ID, or an empty string when nothing was recorded.
	 */
	private function summarize( array $job, bool $running ): string {
		$action = Operations::action_for( (string) $job['type'] );
		if ( null === $action ) {
			return '';
		}
		return $this->log->record(
			(int) $job['user'],
			$action,
			(string) $job['post_type'],
			[
				'root'     => (int) $job['root'],
				'to'       => (int) $job['to'],
				'policy'   => (string) $job['policy'],
				'fallback' => (bool) $job['fallback'],
				// The root's own old path: the redirects modal rebuilds the pairs from it.
				'path'     => (string) ( $job['paths'][0] ?? '' ),
				'counts'   => (array) $job['counts'],
				'kept_ids' => (array) $job['kept_ids'],
				'urls'     => (array) $job['urls'],
				'job'      => $running,
			]
		);
	}

	/**
	 * Prints lines when running under WP-CLI.
	 *
	 * @param string[] $lines Lines.
	 */
	private function cli( array $lines ): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}
		foreach ( $lines as $line ) {
			\WP_CLI::log( $line );
		}
	}
}
