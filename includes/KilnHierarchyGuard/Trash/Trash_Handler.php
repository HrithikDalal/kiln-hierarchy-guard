<?php
/**
 * Applies the trash policy to subpages.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Trash;

use KilnHierarchyGuard\Batch\CLI_Command;
use KilnHierarchyGuard\Batch\Queue;
use KilnHierarchyGuard\Database_Read;
use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Option_Writer;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Read_Failed;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Subtree;
use KilnHierarchyGuard\Write_Failed;
use RuntimeException;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads a page's subpages before it is trashed, applies the policy after core
 * has trashed it, and reverses the changes when the page is restored. Work
 * above the per-request limit is added to the background queue.
 */
final class Trash_Handler {

	/**
	 * Data read before each page is trashed, keyed by post ID.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $snapshots = [];

	/**
	 * Post types of the pages that left the Trash in this request, keyed by post
	 * ID.
	 *
	 * @var array<int,string>
	 */
	private array $pending = [];

	/**
	 * Pages trashed in this request whose subpages were left where they are, keyed
	 * by post ID.
	 *
	 * @var array<int,array{user:int,change:string,post_type:string,uri:string}>
	 */
	private array $kept = [];

	/**
	 * IDs of the pages in $kept that lost a subpage to the Trash afterwards, as
	 * keys.
	 *
	 * @var array<int,bool>
	 */
	private array $outdated = [];

	/**
	 * Number of moves and trash or restore calls made in this request.
	 *
	 * @var array{moves:int,calls:int}
	 */
	private array $spent = [
		'moves' => 0,
		'calls' => 0,
	];

	/**
	 * Trash and restore operations.
	 *
	 * @var Operations
	 */
	private Operations $operations;

	/**
	 * Background job queue.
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
	 * @param Operations $operations Trash and restore operations.
	 * @param Queue      $queue      Background job queue.
	 * @param Change_Log $log        Change log.
	 */
	public function __construct( Operations $operations, Queue $queue, Change_Log $log ) {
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
		// Runs before Change_Log::flush() writes the counts.
		add_action( 'shutdown', [ $this, 'recount_kept' ], -1 );
		add_action( 'deleted_post', [ $this, 'on_deleted' ], 10, 2 );
	}

	/**
	 * Returns the trash policy for a page. In Settings::MODE_WARN, subpages always
	 * stay where they are.
	 *
	 * @param WP_Post $post The page being trashed.
	 * @return string One of Settings::POLICIES.
	 */
	public static function policy_for( WP_Post $post ): string {
		if ( Settings::only_warns() ) {
			return Settings::POLICY_KEEP;
		}
		$default = Settings::trash_policy();

		/**
		 * Filters the trash policy for a page that has subpages. Isn't applied while
		 * the setting is "Only warn".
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
	 * Returns the policy that is applied to a page. Subpages are moved up instead
	 * when the Trash is disabled or when there are too many to trash.
	 *
	 * @param string $policy      One of Settings::POLICIES.
	 * @param int    $descendants Number of descendants, counted at least up to the cap plus one.
	 * @return array{policy:string,fallback:bool} The policy, and whether the number of descendants changed it.
	 */
	public static function effective_policy( string $policy, int $descendants ): array {
		if ( self::trash_is_off() ) {
			return [
				'policy'   => Settings::POLICY_REPARENT,
				'fallback' => false,
			];
		}
		// Above the count cap, the subpages move up one level instead.
		$fallback = Settings::POLICY_TRASH_CHILDREN === $policy && $descendants > Subtree::count_cap();
		return [
			'policy'   => $fallback ? Settings::POLICY_REPARENT : $policy,
			'fallback' => $fallback,
		];
	}

	/**
	 * Checks whether the Trash is disabled with EMPTY_TRASH_DAYS.
	 *
	 * @return bool
	 */
	public static function trash_is_off(): bool {
		return ! EMPTY_TRASH_DAYS;
	}

	/**
	 * Returns the ID of the page that subpages move under when a page is trashed or
	 * deleted, or 0 for the top level. With the Trash disabled this is the page's
	 * parent, as in wp_delete_post().
	 *
	 * @param WP_Post $post The page being trashed or deleted.
	 * @return int
	 * @throws Read_Failed When the ancestors could not be read.
	 */
	public static function moves_under( WP_Post $post ): int {
		if ( ! self::trash_is_off() ) {
			return self::trash_moved_under( $post );
		}
		// The parent may not exist, for example after an import.
		return $post->post_parent > 0 && get_post( $post->post_parent ) instanceof WP_Post ? (int) $post->post_parent : 0;
	}

	/**
	 * Returns the ID of the nearest ancestor that isn't in the Trash, or 0 for the
	 * top level. Subpages of a trashed page move under it.
	 *
	 * @param WP_Post $post The trashed page.
	 * @return int
	 * @throws Read_Failed When the ancestors could not be read.
	 */
	public static function trash_moved_under( WP_Post $post ): int {
		return Subtree::nearest_live_ancestor( $post );
	}

	/**
	 * Stores the policy and paths of a page before it is trashed.
	 *
	 * @param mixed $post_id ID of the post being trashed.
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
		if ( Markers::has_trashed_row( $id ) ) {
			// Left by an interrupted restore. The page is now trashed on its own.
			Markers::clear_trashed_rows( $id );
		}
		$type = (string) $post->post_type;
		if ( ! self::may_have_subpages( $id, $type ) ) {
			$this->log->retire( get_current_user_id(), Change_Log::ACTION_TRASH );
			return;
		}

		$cap         = Subtree::count_cap();
		$descendants = Database_Read::twice( static fn(): int => Subtree::count_live_descendants( $id, $type, $cap ), 0 );
		$applied     = self::effective_policy( self::policy_for( $post ), $descendants );
		// Also caches the ancestors, which are part of the path. A job replaces a target that isn't live before it moves subpages.
		$to = Database_Read::twice( static fn(): int => self::moves_under( $post ), (int) $post->post_parent );

		$this->snapshots[ $id ] = [
			'policy'    => $applied['policy'],
			'fallback'  => $applied['fallback'],
			'to'        => $to,
			// The job adds the paths recorded earlier.
			'paths'     => [ Paths::untrashed_uri( $post ) ],
			'post_type' => $type,
			'uri'       => Paths::uri( $post ),
			'urls'      => [
				'count'  => min( $descendants, $cap ),
				'capped' => $descendants > $cap,
			],
		];
	}

	/**
	 * Checks whether a page has live subpages. Returns true when the read failed, so
	 * that a job checks again.
	 *
	 * @param int    $post_id   ID of the page.
	 * @param string $post_type Post type name.
	 * @return bool
	 */
	private static function may_have_subpages( int $post_id, string $post_type ): bool {
		try {
			return Subtree::has_live_children( $post_id, $post_type );
		} catch ( Read_Failed ) {
			return true;
		}
	}

	/**
	 * Applies the policy after a page was trashed.
	 *
	 * @param mixed $post_id ID of the trashed post.
	 */
	public function after_trash( $post_id ): void {
		$id     = (int) $post_id;
		$parent = (int) wp_get_post_parent_id( $id );
		if ( isset( $this->kept[ $parent ] ) ) {
			$this->outdated[ $parent ] = true;
		}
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
			$kept   = self::kept_fields( $id, $post_type, (string) $snapshot['uri'] );
			$change = $this->log->record(
				$user,
				Change_Log::ACTION_TRASH,
				$post_type,
				[
					'root'   => $id,
					'to'     => (int) $snapshot['to'],
					'policy' => Settings::POLICY_KEEP,
					'urls'   => $snapshot['urls'],
				] + $kept
			);

			$this->kept[ $id ] = [
				'user'      => $user,
				'change'    => $change,
				'post_type' => $post_type,
				'uri'       => (string) $snapshot['uri'],
			];
			$this->cli( [ self::left_line( $kept['counts']['kept'], $id ) ] );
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
	 * Returns the fields of a change log entry that describe the subpages left where
	 * they are.
	 *
	 * @param int    $post_id   ID of the trashed page.
	 * @param string $post_type Post type name.
	 * @param string $before    The page's path before it was trashed.
	 * @return array{counts:array{kept:int},new_urls:bool}
	 */
	private static function kept_fields( int $post_id, string $post_type, string $before ): array {
		return [
			'counts'   => [ 'kept' => Subtree::count_live_children( $post_id, $post_type, Subtree::count_cap() ) ],
			'new_urls' => self::changes_urls( $post_id, $post_type, $before ),
		];
	}

	/**
	 * Counts the subpages left where they are again if some of them were trashed
	 * later in this request, such as by the same bulk action.
	 */
	public function recount_kept(): void {
		foreach ( array_intersect_key( $this->kept, $this->outdated ) as $id => $page ) {
			$this->log->amend( $page['user'], $page['change'], $id, self::kept_fields( $id, $page['post_type'], $page['uri'] ) );
		}
		$this->kept     = [];
		$this->outdated = [];
	}

	/**
	 * Checks whether trashing a page changed the URL of a published subpage. It
	 * contains the page's slug, which core changes. The front page, posts page and
	 * privacy policy page don't count; see Special_Pages::left() for them. If the
	 * front page is the only subpage, its own subpages are checked instead.
	 *
	 * @param int    $post_id   ID of the trashed page.
	 * @param string $post_type Post type name.
	 * @param string $before    The page's path before it was trashed.
	 * @return bool
	 */
	private static function changes_urls( int $post_id, string $post_type, string $before ): bool {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || Paths::url( $post_type, $before ) === Paths::url( $post_type, Paths::uri( $post ) ) ) {
			return false;
		}
		try {
			$special = Special_Pages::ids();
			return [] !== Subtree::published_below( $post_id, $post_type, 1, $special, false )
				|| ( [ Operations::front_page_id() ] === Subtree::live_children( $post_id, $post_type, 2 ) && self::front_page_has_subpages() );
		} catch ( Read_Failed ) {
			return false;
		}
	}

	/**
	 * Checks whether trashing a page would change the URL of a direct subpage that
	 * is published, apart from the front page. It contains the page's slug, which core
	 * changes unless it ends in "__trashed". The front page's URL has no slug.
	 *
	 * @param WP_Post $post A live page with subpages.
	 * @return bool False when the subpages could not be read.
	 */
	public static function would_change_urls( WP_Post $post ): bool {
		if ( ! self::would_change_slug( $post ) ) {
			return false;
		}
		return Database_Read::twice( static fn(): bool => [] !== array_diff( Subtree::published_children( [ (int) $post->ID ], (string) $post->post_type, 2 ), [ Operations::front_page_id() ] ), false );
	}

	/**
	 * Checks whether the published front page is the only subpage of a page, and
	 * trashing the page would change the URLs of the front page's subpages.
	 *
	 * @param WP_Post $post A live page.
	 * @return bool False when the subpages could not be read.
	 */
	public static function would_change_urls_below_front_page( WP_Post $post ): bool {
		$front = Special_Pages::fixed_front_page();
		if ( 0 === $front || (int) wp_get_post_parent_id( $front ) !== (int) $post->ID || ! self::would_change_slug( $post ) ) {
			return false;
		}
		return Database_Read::twice( static fn(): bool => Subtree::live_children( (int) $post->ID, (string) $post->post_type, 2 ) === [ $front ] && self::front_page_has_subpages(), false );
	}

	/**
	 * Checks whether trashing a page changes a slug that is part of its subpages'
	 * URLs.
	 *
	 * @param WP_Post $post A live page.
	 * @return bool
	 */
	private static function would_change_slug( WP_Post $post ): bool {
		return '' !== Paths::url( (string) $post->post_type, Paths::uri( $post ) ) && ! str_ends_with( (string) $post->post_name, '__trashed' );
	}

	/**
	 * Checks whether the front page has a published subpage. Its URL contains the
	 * slugs of the pages above the front page.
	 *
	 * @return bool
	 * @throws Read_Failed When the subpages could not be read.
	 */
	public static function front_page_has_subpages(): bool {
		$id = Operations::front_page_id();
		return $id > 0 && [] !== Subtree::published_children( [ $id ], 'page', 1 );
	}

	/**
	 * Notes that a page left the Trash. Its subpages are restored after the page is
	 * saved.
	 *
	 * @param mixed $new_status New status.
	 * @param mixed $old_status Old status.
	 * @param mixed $post       The post.
	 */
	public function on_transition( $new_status, $old_status, $post ): void {
		// Runs for every status change, so the cheapest checks come first.
		if ( 'trash' !== $old_status || 'trash' === $new_status || ! $post instanceof WP_Post ) {
			return;
		}
		$id = (int) $post->ID;
		if ( Guard::covers( $id ) || ! Post_Types::is_supported( (string) $post->post_type ) ) {
			return;
		}

		// A subpage restored on its own is no longer restored with its parent.
		Markers::clear_trashed_rows( $id );
		$this->pending[ $id ] = (string) $post->post_type;
	}

	/**
	 * Restores a page's subpages after the page was saved.
	 *
	 * @param mixed $post_id ID of the saved post.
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
	 * Queues restores for pages whose save didn't fire wp_after_insert_post.
	 */
	public function flush_pending(): void {
		foreach ( $this->pending as $id => $type ) {
			unset( $this->pending[ $id ] );
			$this->start_restore( (int) $id, $type, false );
		}
	}

	/**
	 * Cleans up the markers and jobs of a permanently deleted page.
	 *
	 * @param mixed $post_id ID of the deleted post.
	 * @param mixed $post    The deleted post.
	 */
	public function on_deleted( $post_id, $post ): void {
		$id = (int) $post_id;
		if ( ! $post instanceof WP_Post || ! Post_Types::is_supported( (string) $post->post_type ) ) {
			return;
		}
		if ( self::may_have_moved( $id ) ) {
			$this->dispatch( Operations::new_job( Operations::TYPE_CLEANUP, $id, (string) $post->post_type, 0 ) );
			return;
		}
		if ( ! $this->queue->has( $id ) ) {
			return;
		}
		$token = $this->queue->lock( $id );
		if ( 0 === $token ) {
			// The process holding the lock ends the job in its next step.
			return;
		}
		$this->queue->delete( $id );
		$this->queue->discard_offer( $id );
		$this->queue->unlock( $id, $token );
	}

	/**
	 * Checks whether subpages were moved when a page was trashed. Returns true when
	 * the read failed, so that a job checks again.
	 *
	 * @param int $root_id ID of the page.
	 * @return bool
	 */
	private static function may_have_moved( int $root_id ): bool {
		try {
			return [] !== Markers::rows( Markers::moved_key( $root_id ), 1 );
		} catch ( Read_Failed ) {
			return true;
		}
	}

	/**
	 * Returns the WP-CLI messages for a trash or restore, including the work left
	 * in the queue.
	 *
	 * @param array<string,mixed> $job    The job after its first step.
	 * @param bool                $queued Whether the job has work left.
	 * @return string[]
	 */
	public static function cli_lines( array $job, bool $queued ): array {
		if ( null === Operations::action_for( (string) $job['type'] ) ) {
			return [];
		}
		$lines = self::outcome_lines( $job );
		// A restore that has counted no subpages yet may turn out to have none.
		if ( $queued && ! Operations::nothing_counted( Operations::action_for( (string) $job['type'] ), $job ) ) {
			$lines[] = self::queued_line( $job );
		}
		return $lines;
	}

	/**
	 * Returns the WP-CLI messages for what a job did to subpages. Empty for a
	 * cleanup.
	 *
	 * @param array<string,mixed> $job The job.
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
	 * Returns the WP-CLI message for the work left in the queue.
	 *
	 * @param array<string,mixed> $job The job after its first step.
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
	 * Returns the WP-CLI messages for a trash.
	 *
	 * @param array<string,mixed> $job The job.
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
	 * Returns the WP-CLI message for subpages that were left where they are.
	 *
	 * @param int $count Number of subpages.
	 * @param int $root  ID of the trashed page.
	 * @return string
	 */
	private static function left_line( int $count, int $root ): string {
		return sprintf( 'Left %s of page %d where %s.', CLI_Command::subpages( $count ), $root, 1 === $count ? 'it is' : 'they are' );
	}

	/**
	 * Returns the WP-CLI messages for a restore.
	 *
	 * @param array<string,mixed> $job The job.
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
			$lines[] = sprintf( 'Restored %s of page %d from the Trash.', CLI_Command::subpages( (int) $counts['restored'] ), $root );
		}
		if ( (int) $counts['left'] > 0 ) {
			$left    = (int) $counts['left'];
			$lines[] = sprintf( 'Could not bring back %s of page %d; %s where %s.', CLI_Command::subpages( $left ), $root, 1 === $left ? 'it is' : 'they are', 1 === $left ? 'it was' : 'they were' );
		}
		return $lines;
	}

	/**
	 * Starts the restore of a page's subpages, or finishes it immediately when
	 * there are none and the page isn't back at a URL recorded for it. If another process holds the lock or the database fails, the
	 * job is always queued.
	 *
	 * @param int    $root_id ID of the restored page.
	 * @param string $type    Post type of the page.
	 * @param bool   $inline  Whether to run the first step in this request.
	 */
	private function start_restore( int $root_id, string $type, bool $inline ): void {
		$post = get_post( $root_id );
		$back = $post instanceof WP_Post && ( new Ledger() )->holds( $root_id, Paths::uri( $post ) );
		try {
			$size = $back ? null : $this->end_if_nothing_to_restore( $root_id, $type );
			if ( 0 === $size ) {
				$this->log->retire( get_current_user_id(), Change_Log::ACTION_RESTORE );
				return;
			}
			$total = $size ?? Markers::count( $root_id, Subtree::count_cap() );
		} catch ( Read_Failed | Write_Failed ) {
			// The job counts the subpages itself.
			$total = 0;
		}
		// dispatch() takes the lock again.
		$args = [
			'total' => $total,
			'back'  => $back,
		];
		$this->dispatch( Operations::new_job( Operations::TYPE_RESTORE, $root_id, $type, get_current_user_id(), $args ), $inline );
	}

	/**
	 * Counts the subpages to restore while holding the page's lock, and ends the
	 * restore when there are none.
	 *
	 * @param int    $root_id ID of the restored page.
	 * @param string $type    Post type of the page.
	 * @return int|null Number of subpages, up to the cap, or null when another process holds the lock.
	 * @throws Read_Failed When the subpages could not be counted.
	 * @throws Write_Failed When a recorded URL could not be removed.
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
	 * Runs the first step of a job and queues the rest. If another process is
	 * working on the page, the job is offered to that process. If the database
	 * fails, the whole job is queued.
	 *
	 * @param array<string,mixed> $job    The job.
	 * @param bool                $inline Whether to run the first step in this request.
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
		$ready   = false;
		try {
			$this->supersede( $root );
			// Save the job first, so that it can be continued if the step fails.
			$job['change'] = $this->summarize( $job, true );
			$job           = Operations::with_baseline( $job );
			$ready         = true;
			$this->queue->save( $job );

			$job           = $this->step_inline( $job, $inline );
			$running       = empty( $job['finished'] );
			$job['change'] = $this->summarize( $job, $running );
			if ( $running ) {
				$this->queue->save( $job );
			} else {
				$this->queue->delete( $root );
			}
		} catch ( Read_Failed | Write_Failed $e ) {
			$this->postpone( $job, $ready, $e );
		} finally {
			$this->queue->unlock( $root, $token );
			// Schedule after unlocking, so that the next run can get the lock.
			if ( $running || $this->queue->has_offer( $root ) ) {
				$this->queue->schedule();
			}
		}
		$this->cli( self::cli_lines( $job, $running ) );
	}

	/**
	 * Queues a job whose first step failed, and reports the error. The caller must
	 * hold the page's lock.
	 *
	 * @param array<string,mixed> $job   The job from before the step.
	 * @param bool                $ready Whether with_baseline() was applied. An offer gets it when it is processed.
	 * @param RuntimeException    $error The error.
	 */
	private function postpone( array $job, bool $ready, RuntimeException $error ): void {
		if ( $ready ) {
			$this->queue->save( $job );
		} else {
			$job['change'] = $this->summarize( $job, true );
			$this->queue->offer( $job );
		}
		wp_trigger_error(
			__METHOD__,
			sprintf(
				/* translators: 1: post ID, 2: the error's message. */
				__( 'The background job for post %1$d failed: %2$s', 'kiln-hierarchy-guard' ),
				(int) $job['root'],
				Option_Writer::text( $error )
			)
		);
	}

	/**
	 * Runs the first step of a job within the request's remaining limits.
	 *
	 * @param array<string,mixed> $job    The job.
	 * @param bool                $inline Whether to run the step in this request.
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
	 * Marks the page's current job and offer as finished in the change log before a
	 * new job replaces them. The caller must hold the page's lock.
	 *
	 * @param int $root_id Root page ID.
	 */
	private function supersede( int $root_id ): void {
		foreach ( [ $this->queue->load( $root_id ), $this->queue->take_offer( $root_id ) ] as $old ) {
			if ( null !== $old ) {
				$this->log->update( $old, false );
			}
		}
	}

	/**
	 * Checks whether a job that trashes the subpages of a page leaves the posts
	 * page, the privacy policy page or a page below the front page at a changed URL.
	 * Returns false when one of the pages that stay isn't published.
	 *
	 * @param array<string,mixed> $job The job.
	 * @return bool
	 */
	private static function leaves_changed_urls( array $job ): bool {
		if ( Operations::TYPE_TRASH !== $job['type'] || ! Paths::pretty() ) {
			return false;
		}
		$left = array_filter( Operations::special_ids(), static fn( int $page ): bool => 'trash' !== get_post_status( $page ) && in_array( (int) $job['root'], get_post_ancestors( $page ), true ) );
		if ( [] !== array_filter( $left, static fn( int $page ): bool => 'publish' !== get_post_status( $page ) ) ) {
			return false;
		}
		try {
			return [] !== array_diff( $left, [ Operations::front_page_id() ] ) || ( [] !== $left && self::front_page_has_subpages() );
		} catch ( Read_Failed ) {
			return false;
		}
	}

	/**
	 * Records a job in the user's change log. Cleanups aren't recorded.
	 *
	 * @param array<string,mixed> $job     The job.
	 * @param bool                $running Whether the job has work left.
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
				// Used to build the redirect list.
				'path'     => (string) ( $job['paths'][0] ?? '' ),
				'counts'   => (array) $job['counts'],
				'kept_ids' => (array) $job['kept_ids'],
				'urls'     => (array) $job['urls'],
				'new_urls' => self::leaves_changed_urls( $job ),
				'back'     => (bool) $job['back'],
				'job'      => $running,
			]
		);
	}

	/**
	 * Prints messages in WP-CLI.
	 *
	 * @param string[] $lines Messages.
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
