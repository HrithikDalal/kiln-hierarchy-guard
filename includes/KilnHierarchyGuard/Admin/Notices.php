<?php
/**
 * The outcome notice after a trash, a restore or a URL-changing save, background progress, and the redirects nudge.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Admin;

use KilnHierarchyGuard\Batch\CLI_Command;
use KilnHierarchyGuard\Batch\Queue;
use KilnHierarchyGuard\Export\Csv;
use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Overview;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Read_Failed;
use KilnHierarchyGuard\REST\Hierarchy_Controller;
use KilnHierarchyGuard\Redirects\Pairs;
use KilnHierarchyGuard\Redirects\Pairs_Blocks;
use KilnHierarchyGuard\Redirects\Providers;
use KilnHierarchyGuard\Redirects\Server;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Subtree;
use KilnHierarchyGuard\Trash\Change_Log;
use KilnHierarchyGuard\Trash\Operations;
use KilnHierarchyGuard\Trash\Request;
use WP_Post;
use WP_Screen;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Trashing from the editor or the Pages list lands on core's "moved to the
 * Trash" notice. This adds what happened to the subpages to it once per
 * change, keeping core's Undo link last, and prints the URLs the trash
 * changed as a notice of its own, styled by what handles them. A Bulk Edit
 * that changed URLs gets the same URLs notice on the list core returns to,
 * and a save in the classic editor on the edit screen it lands on, each
 * only there. While a background batch runs, the list screen says how far
 * it got.
 */
final class Notices {

	public const NUDGE_POINTER = 'kiln_hierarchy_guard_nudge';
	public const MAX_PROGRESS  = 3;

	/**
	 * Change log.
	 *
	 * @var Change_Log
	 */
	private Change_Log $log;

	/**
	 * Queue.
	 *
	 * @var Queue
	 */
	private Queue $queue;

	/**
	 * Pairs.
	 *
	 * @var Pairs
	 */
	private Pairs $pairs;

	/**
	 * Providers.
	 *
	 * @var Providers
	 */
	private Providers $providers;

	/**
	 * The change core's notice showed on this request, if any.
	 *
	 * @var array<string,mixed>|null
	 */
	private ?array $shown = null;

	/**
	 * Constructor.
	 *
	 * @param Change_Log $log       Change log.
	 * @param Queue      $queue     Queue.
	 * @param Pairs      $pairs     Pairs.
	 * @param Providers  $providers Redirect plugin detection.
	 */
	public function __construct( Change_Log $log, Queue $queue, Pairs $pairs, Providers $providers ) {
		$this->log       = $log;
		$this->queue     = $queue;
		$this->pairs     = $pairs;
		$this->providers = $providers;
	}

	/**
	 * Hooks into core.
	 */
	public function register(): void {
		add_filter( 'bulk_post_updated_messages', [ $this, 'append' ], 10, 2 );
		add_action( 'admin_notices', [ $this, 'render' ] );
		add_action( 'load-edit.php', [ $this, 'carry_restored_ids' ] );
	}

	/**
	 * Core's trash, and its row Restore link, send the list the IDs they
	 * acted on; its bulk untrash, which Undo uses too, does not. This puts
	 * the IDs it restores on its redirect, so the notice tells of the change
	 * those pages made, matched by ID like the others.
	 */
	public function carry_restored_ids(): void {
		$ids = Request::restored_ids();
		if ( [] === $ids ) {
			return;
		}
		add_filter(
			'wp_redirect',
			static fn( $location ) => is_string( $location ) ? add_query_arg( 'ids', implode( ',', $ids ), $location ) : $location
		);
	}

	/**
	 * Adds what happened to the subpages to core's trashed or untrashed message.
	 *
	 * @param mixed $messages Messages by post type, then by action.
	 * @param mixed $counts   Counts by action.
	 * @return mixed
	 */
	public function append( $messages, $counts ) {
		$found = $this->told_change( $messages, $counts );
		if ( null === $found ) {
			return $messages;
		}
		[ $change, $slot, $key ] = $found;

		$this->log->mark_shown( get_current_user_id(), (string) $change['id'] );
		$this->shown = $change;

		$extra = $this->told( $change );
		if ( [] === $extra ) {
			return $messages;
		}
		$messages[ $key ][ $slot ] = self::first_sentence( $change, $slot, (int) $counts[ $slot ], (string) $messages[ $key ][ $slot ] ) . ' ' . str_replace( '%', '%%', implode( ' ', $extra ) );

		return $messages;
	}

	/**
	 * The change core's trashed or untrashed message tells of on this
	 * screen: the user's latest, unshown, of the screen's supported type,
	 * matching the IDs core passes, with a message of core's to add to.
	 *
	 * @param mixed $messages Messages by post type, then by action.
	 * @param mixed $counts   Counts by action.
	 * @return array{0:array<string,mixed>,1:string,2:string}|null The change, core's slot and the messages' key, or null.
	 */
	private function told_change( $messages, $counts ): ?array {
		if ( ! is_array( $messages ) || ! is_array( $counts ) || ( empty( $counts['trashed'] ) && empty( $counts['untrashed'] ) ) ) {
			return null;
		}
		$type   = (string) ( $GLOBALS['typenow'] ?? '' );
		$change = Post_Types::is_supported( $type ) ? $this->log->latest( get_current_user_id() ) : null;
		if ( null === $change || ! empty( $change['shown'] ) || $type !== $change['post_type'] ) {
			return null;
		}
		$slot = self::core_slot( (string) $change['action'] );
		if ( null === $slot || empty( $counts[ $slot ] ) || ! $this->matches( $change ) ) {
			return null;
		}
		$key = isset( $messages[ $type ][ $slot ] ) ? $type : 'post';
		return isset( $messages[ $key ][ $slot ] ) ? [ $change, $slot, $key ] : null;
	}

	/**
	 * Core's first sentence, or for one page trashed or restored, the same
	 * sentence with its title, ready for core's sprintf() with the count.
	 *
	 * @param array<string,mixed> $change The change.
	 * @param string              $slot   Core's slot: trashed or untrashed.
	 * @param int                 $count  Core's count for the slot.
	 * @param string              $first  Core's message.
	 * @return string HTML.
	 */
	private static function first_sentence( array $change, string $slot, int $count, string $first ): string {
		$roots = array_values( (array) $change['roots'] );
		if ( 1 !== $count || 1 !== count( $roots ) ) {
			return $first;
		}
		$title = Overview::title_html( (int) $roots[0]['root'] );
		$first = 'trashed' === $slot
			/* translators: %s: page title. */
			? sprintf( esc_html__( '“%s” moved to the Trash.', 'kiln-hierarchy-guard' ), $title )
			/* translators: %s: page title. */
			: sprintf( esc_html__( '“%s” restored from the Trash.', 'kiln-hierarchy-guard' ), $title );
		// Core runs the message through sprintf() with the count.
		return str_replace( '%', '%%', $first );
	}

	/**
	 * Which of core's messages tells of a change: trashed or untrashed. A
	 * save's notice is its own, on the screen the save was made from.
	 *
	 * @param string $action One of the Change_Log::ACTION_ constants.
	 * @return string|null Core's key, or null for a save.
	 */
	private static function core_slot( string $action ): ?string {
		return match ( $action ) {
			Change_Log::ACTION_TRASH   => 'trashed',
			Change_Log::ACTION_RESTORE => 'untrashed',
			Change_Log::ACTION_SAVE    => null,
		};
	}

	/**
	 * What the notice about the URLs a trash or a save changed says, for the
	 * list screen and the classic editor to print and the scripts to show:
	 * its status, its sentence, the label of its "View redirects" link (none
	 * while the server serves them) and where to set redirects up (none
	 * when that isn't offered).
	 *
	 * A list whose ledger read failed has nothing to say for this load, and
	 * is built again on the next.
	 *
	 * @param array<string,mixed> $change A change from Change_Log.
	 * @return array{status:string,sentence:string,view:string,setup:string}|null Null when no URL changed, or the list couldn't be read.
	 */
	public function change_notice( array $change ): ?array {
		if ( ! Pairs_Blocks::lists_pairs( (string) $change['action'] ) ) {
			return null;
		}
		try {
			$count = $this->pairs->count( $this->pairs->collect_change( $change ) );
		} catch ( Read_Failed ) {
			return null;
		}
		if ( 0 === $count['count'] ) {
			return null;
		}
		return self::notice_model( $count['count'], Subtree::format_count( $count['count'], $count['capped'] ), (string) $change['post_type'], $this->providers->detect() );
	}

	/**
	 * The notice for a number of changed URLs of a type, by what handles
	 * their redirects: the server, whenever it serves the type
	 * (Server::serves()); else the redirect plugin detected; else nothing.
	 *
	 * @param int                      $n        Old URLs.
	 * @param string                   $shown    The number as shown, such as 12 or 1,000+.
	 * @param string                   $type     Post type name.
	 * @param array<string,mixed>|null $provider The redirect plugin detected, or null.
	 * @return array{status:string,sentence:string,view:string,setup:string}
	 */
	public static function notice_model( int $n, string $shown, string $type, ?array $provider ): array {
		$served = Server::serves( $type );
		return [
			'status'   => $served ? 'success' : ( null !== $provider ? 'info' : 'warning' ),
			'sentence' => $served ? self::served_sentence( $n, $shown ) : self::unserved_sentence( $n, $shown, $provider ),
			/* translators: %s: number of redirects, such as 12 or 1,000+. */
			'view'     => $served ? '' : sprintf( __( 'View redirects (%s)', 'kiln-hierarchy-guard' ), $shown ),
			'setup'    => self::setup_url( $provider ),
		];
	}

	/**
	 * The sentence while the server serves the old URLs.
	 *
	 * @param int    $n     Old URLs.
	 * @param string $shown The number as shown.
	 * @return string
	 */
	private static function served_sentence( int $n, string $shown ): string {
		/* translators: %s: number of old URLs, such as 12 or 1,000+. */
		return sprintf( _n( '%s old URL now redirects to its new page.', '%s old URLs now redirect to their new pages.', $n, 'kiln-hierarchy-guard' ), $shown );
	}

	/**
	 * The sentence while the server doesn't serve the old URLs: where to add
	 * their redirects, or that they may show "Page not found".
	 *
	 * @param int                      $n        Old URLs.
	 * @param string                   $shown    The number as shown.
	 * @param array<string,mixed>|null $provider The redirect plugin detected, or null.
	 * @return string
	 */
	private static function unserved_sentence( int $n, string $shown, ?array $provider ): string {
		if ( null === $provider ) {
			/* translators: %s: number of old URLs, such as 12 or 1,000+. */
			return sprintf( _n( '%s old URL may now show “Page not found”.', '%s old URLs may now show “Page not found”.', $n, 'kiln-hierarchy-guard' ), $shown );
		}
		$name = (string) $provider['name'];
		/* translators: %s: number of URLs, such as 12 or 1,000+. */
		$text = sprintf( _n( '%s URL changed.', '%s URLs changed.', $n, 'kiln-hierarchy-guard' ), $shown ) . ' ';
		return $text . ( '' !== $name
			/* translators: %s: name of the redirect plugin; "its" and "their" are the changed URLs'. */
			? sprintf( _n( 'Add its redirect in %s.', 'Add their redirects in %s.', $n, 'kiln-hierarchy-guard' ), $name )
			/* translators: "its" and "their" are the changed URLs'. */
			: _n( 'Add its redirect in your redirect plugin.', 'Add their redirects in your redirect plugin.', $n, 'kiln-hierarchy-guard' ) );
	}

	/**
	 * Where to set up redirects, by the site's switches that stop the server
	 * (Server::switch_refusals()), the same for every type: built-in
	 * redirects off, their checkbox; plain permalinks, whether built-in
	 * redirects are on or off, the Redirects tab, whose notices name each
	 * and link to its setting. With the switches on, the server serves the
	 * type, or the type isn't viewable, which no setting changes: nothing is
	 * offered. Nor is it while a redirect plugin is detected, or to a user
	 * who can't change the settings. Every notice, nudge and modal that
	 * offers "Set up redirects" reads it.
	 *
	 * @param array<string,mixed>|null $provider The redirect plugin detected, or null.
	 * @return string URL, or ''.
	 */
	public static function setup_url( ?array $provider ): string {
		if ( null !== $provider || ! current_user_can( Settings_Page::CAPABILITY ) ) {
			return '';
		}
		$reasons = Server::switch_refusals();
		if ( in_array( Server::REFUSAL_PLAIN, $reasons, true ) ) {
			return Settings_Page::url( Settings_Page::TAB_REDIRECTS );
		}
		return [] === $reasons ? '' : Settings_Page::redirects_url();
	}

	/**
	 * The notice about the URLs a trash or a save changed, as the list
	 * screen and the classic editor print it: change_notice()'s sentence,
	 * its "View redirects" as a CSV download the list script turns into the
	 * modal's button, and "Set up redirects".
	 *
	 * @param array<string,mixed> $change A trash or save change.
	 * @return array{type:string,message:string}|null Null when no URL changed.
	 */
	public function urls_notice( array $change ): ?array {
		$notice = $this->change_notice( $change );
		if ( null === $notice ) {
			return null;
		}
		$message = esc_html( $notice['sentence'] );
		if ( '' !== $notice['view'] ) {
			$message .= ' ' . $this->download_link( (string) $change['id'], $notice['view'] );
		}
		if ( '' !== $notice['setup'] ) {
			$message .= sprintf( '<span class="%1$s" aria-hidden="true"> ·</span> <a href="%2$s">%3$s</a>', esc_attr( Contract::CLASS_DIVIDER ), esc_url( $notice['setup'] ), esc_html__( 'Set up redirects', 'kiln-hierarchy-guard' ) );
		}
		return [
			'type'    => $notice['status'],
			'message' => $message,
		];
	}

	/**
	 * The link that downloads a change's CSV, in the detected redirect
	 * plugin's layout, carrying the change and the modal button's label.
	 *
	 * @param string $change_id Change ID.
	 * @param string $label     "View redirects (12)".
	 * @return string HTML.
	 */
	private function download_link( string $change_id, string $label ): string {
		$provider = $this->providers->detect();
		return sprintf(
			'<a href="%1$s" class="%2$s"%3$s download>%4$s</a>',
			esc_url( self::change_csv_url( $change_id, null !== $provider ? $provider['csv'] : Csv::GENERIC ) ),
			esc_attr( Contract::CLASS_VIEW_REDIRECTS ),
			Contract::attributes(
				[
					Contract::DATA_CHANGE => $change_id,
					Contract::DATA_LABEL  => $label,
				]
			),
			esc_html__( 'Download redirects (CSV)', 'kiln-hierarchy-guard' )
		);
	}

	/**
	 * The download URL for a change's pairs, signed for the REST cookie check.
	 *
	 * @param string $change_id Change ID.
	 * @param string $layout    CSV layout.
	 * @return string
	 */
	public static function change_csv_url( string $change_id, string $layout ): string {
		return add_query_arg(
			[
				'format'   => $layout,
				'_wpnonce' => wp_create_nonce( 'wp_rest' ),
			],
			rest_url( Hierarchy_Controller::NAMESPACE . '/changes/' . rawurlencode( $change_id ) . '/csv' )
		);
	}

	/**
	 * Prints the URLs notice of a trash or a Bulk Edit, background progress and
	 * the redirects nudge on supported list screens, and a save's URLs notice
	 * on the classic edit screen.
	 */
	public function render(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen instanceof WP_Screen || ! Post_Types::is_supported( (string) $screen->post_type ) ) {
			return;
		}
		if ( 'post' === $screen->base ) {
			$this->render_save( $screen );
			return;
		}
		if ( 'edit' === $screen->base ) {
			$this->render_list( (string) $screen->post_type );
		}
	}

	/**
	 * The list screen's notices: the URLs notice of this load's trash or
	 * restore, which already says what is still running and what to do;
	 * otherwise a save's URLs notice; otherwise background progress and the
	 * redirects nudge.
	 *
	 * @param string $post_type The list's post type.
	 */
	private function render_list( string $post_type ): void {
		if ( null !== $this->shown ) {
			$notice = $this->urls_notice( $this->shown );
			if ( null !== $notice ) {
				/** This action is documented in includes/KilnHierarchyGuard/Admin/List_Table.php */
				do_action( List_Table::SCRIPT ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The plugin's own hook, by its constant: kiln_hierarchy_guard_list_script.
				self::print_urls( $notice );
			}
			return;
		}
		if ( $this->render_list_save( $post_type ) ) {
			return;
		}
		$progress = $this->progress_sentences( $post_type );
		if ( [] !== $progress ) {
			// A job of this user's waits: if the cron option lost its watchdog, it is brought back.
			$this->queue->keep_going();
		}
		foreach ( $progress as $sentence ) {
			wp_admin_notice(
				$sentence,
				[
					'type'               => 'info',
					'additional_classes' => [ 'kiln-hierarchy-guard-progress' ],
				]
			);
		}
		if ( $this->wants_nudge() ) {
			$this->render_nudge( self::setup_url( $this->providers->detect() ) );
		}
	}

	/**
	 * The one-time nudge: old URLs are recorded, but nothing redirects them.
	 *
	 * @param string $setup Where to set redirects up, from setup_url().
	 */
	private function render_nudge( string $setup ): void {
		/** This action is documented in includes/KilnHierarchyGuard/Admin/List_Table.php */
		do_action( List_Table::SCRIPT ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The plugin's own hook, by its constant: kiln_hierarchy_guard_list_script.
		wp_admin_notice(
			sprintf(
				'%1$s <a href="%2$s">%3$s</a>',
				esc_html__( 'Hierarchy Guard has recorded old page URLs, but nothing on this site redirects them yet.', 'kiln-hierarchy-guard' ),
				esc_url( $setup ),
				esc_html__( 'Set up redirects', 'kiln-hierarchy-guard' )
			),
			[
				'type'               => 'info',
				'dismissible'        => true,
				'additional_classes' => [ Contract::CLASS_NUDGE ],
			]
		);
	}

	/**
	 * Prints the URLs notice of the user's latest change on the classic edit
	 * screen, once, when that change is a save of the post being edited made
	 * in the classic editor: the screen that save lands on. Its link
	 * downloads the CSV, which needs no script. The block editor and Quick
	 * Edit raise their own notice, and a Bulk Edit's prints on the Pages list.
	 *
	 * @param WP_Screen $screen Edit screen.
	 */
	private function render_save( WP_Screen $screen ): void {
		$post = get_post();
		if ( $screen->is_block_editor() || ! $post instanceof WP_Post ) {
			return;
		}
		$user   = get_current_user_id();
		$change = $this->log->latest( $user );
		if ( null === $change || Change_Log::ACTION_SAVE !== $change['action'] || Change_Log::ORIGIN_CLASSIC !== $change['origin'] || ! empty( $change['shown'] ) || ! isset( $change['roots'][ (int) $post->ID ] ) ) {
			return;
		}

		$notice = $this->urls_notice( $change );
		$this->log->mark_shown( $user, (string) $change['id'] );
		if ( null !== $notice ) {
			self::print_urls( $notice );
		}
	}

	/**
	 * Prints the URLs notice of the user's latest change on the list screen
	 * of its type, once, when that change is an unshown save made on the
	 * list: a Bulk Edit's, as core redirects back here after it. Quick Edit
	 * shows its own change in place and records it as shown.
	 *
	 * @param string $post_type List screen's post type.
	 * @return bool Whether it printed the notice.
	 */
	private function render_list_save( string $post_type ): bool {
		$user   = get_current_user_id();
		$change = $this->log->latest( $user );
		if ( null === $change || Change_Log::ACTION_SAVE !== $change['action'] || Change_Log::ORIGIN_LIST !== $change['origin'] || ! empty( $change['shown'] ) || $post_type !== $change['post_type'] ) {
			return false;
		}

		$notice = $this->urls_notice( $change );
		$this->log->mark_shown( $user, (string) $change['id'] );
		if ( null === $notice ) {
			return false;
		}
		// The list script turns its download link into the modal's button.
		/** This action is documented in includes/KilnHierarchyGuard/Admin/List_Table.php */
		do_action( List_Table::SCRIPT ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The plugin's own hook, by its constant: kiln_hierarchy_guard_list_script.
		self::print_urls( $notice );
		return true;
	}

	/**
	 * Prints a URLs notice.
	 *
	 * @param array{type:string,message:string} $notice From urls_notice().
	 */
	private static function print_urls( array $notice ): void {
		wp_admin_notice(
			$notice['message'],
			[
				'type'               => $notice['type'],
				'dismissible'        => true,
				'additional_classes' => [ Contract::CLASS_URLS ],
			]
		);
	}

	/**
	 * One sentence per root of the user's change whose batch is still running,
	 * for the first few, then one for the rest, each escaped for HTML.
	 *
	 * @param string $post_type List screen's post type.
	 * @return string[]
	 */
	public function progress_sentences( string $post_type ): array {
		$change = $this->log->latest( get_current_user_id() );
		if ( null !== $this->shown || null === $change || $post_type !== $change['post_type'] ) {
			return [];
		}

		$roots   = array_filter( (array) $change['roots'], static fn( array $root ): bool => ! empty( $root['job'] ) );
		$stopped = array_filter( $roots, static fn( array $root ): bool => ! empty( $root['failed'] ) );
		// Stopped roots first, so each one up to the limit is named.
		$running = array_values( $stopped + $roots );
		$first   = array_slice( $running, 0, self::MAX_PROGRESS );
		_prime_post_caches( array_map( static fn( array $root ): int => (int) $root['root'], $first ), false, false );

		$out = array_values( array_filter( array_map( fn( array $root ): string => $this->root_progress( $change, $root ), $first ) ) );

		// A stopped root past the limit isn't still being processed. One whose job a newer offer replaced is still counted:
		// telling it apart would read the queue for every root of a bulk trash.
		$rest = count( $running ) - count( $first ) - max( 0, count( $stopped ) - self::MAX_PROGRESS );
		if ( $rest > 0 && [] !== $out ) {
			/* translators: %s: number of pages. */
			$out[] = esc_html( sprintf( _n( 'The subpages of %s more page are still being processed in the background.', 'The subpages of %s more pages are still being processed in the background.', $rest, 'kiln-hierarchy-guard' ), number_format_i18n( $rest ) ) );
		}
		return $out;
	}

	/**
	 * One root's progress sentence: how far its job got, or, when its step
	 * keeps failing, that the work stopped and what to do; '' when the
	 * change's job for it no longer runs, or is a restore that has counted
	 * nothing yet (Operations::nothing_counted()).
	 *
	 * @param array<string,mixed> $change The user's change.
	 * @param array<string,mixed> $root   One of its roots.
	 * @return string Escaped for HTML.
	 */
	private function root_progress( array $change, array $root ): string {
		if ( ! empty( $root['failed'] ) ) {
			return null !== $this->waiting_job( $change, $root ) ? self::stopped_sentence( (string) $change['action'], Overview::title_html( (int) $root['root'] ) ) : '';
		}
		$job = $this->telling_job( $change, $root );
		if ( null === $job ) {
			return '';
		}
		$progress = Operations::progress( $job );
		return self::progress_sentence( (string) $change['action'], (string) $root['policy'], Overview::title_html( (int) $root['root'] ), $progress['done'], $progress['total'] ?? 0 );
	}

	/**
	 * The change's own job for one of its roots while it waits, in the
	 * root's slot or as an offer; null once it finished or a newer job of
	 * the page replaced it.
	 *
	 * @param array<string,mixed> $change The change.
	 * @param array<string,mixed> $root   One of its roots.
	 * @return array<string,mixed>|null
	 */
	private function waiting_job( array $change, array $root ): ?array {
		return empty( $root['job'] ) ? null : $this->queue->job_for( (int) $root['root'], (string) $change['id'] );
	}

	/**
	 * The job whose progress a root of the change still tells, the one
	 * answer the progress notice and core's message share: its waiting job,
	 * unless it is a restore that has counted nothing yet
	 * (Operations::nothing_counted()). Whether the job's step keeps
	 * failing, which tells something else, is asked first by each caller.
	 *
	 * @param array<string,mixed> $change The change.
	 * @param array<string,mixed> $root   One of its roots.
	 * @return array<string,mixed>|null
	 */
	private function telling_job( array $change, array $root ): ?array {
		$job = $this->waiting_job( $change, $root );
		return null === $job || Operations::nothing_counted( (string) $change['action'], $job ) ? null : $job;
	}

	/**
	 * One root's sentence when its job's step keeps failing: the subpages
	 * stay where the step left them, so it names what to do, with the
	 * WP-CLI command shown as code.
	 *
	 * @param string $action One of the Change_Log::ACTION_ constants.
	 * @param string $title  The root's title, as HTML.
	 * @return string Escaped for HTML.
	 */
	private static function stopped_sentence( string $action, string $title ): string {
		$command = '<code>' . esc_html( CLI_Command::PROCESS_JOBS ) . '</code>';
		return match ( $action ) {
			/* translators: 1: page title, 2: a WP-CLI command, shown as code. */
			Change_Log::ACTION_TRASH   => sprintf( esc_html__( 'Moving the subpages of “%1$s” stopped because of an error: run %2$s to try again, or restore the page.', 'kiln-hierarchy-guard' ), $title, $command ),
			/* translators: 1: page title, 2: a WP-CLI command, shown as code. */
			Change_Log::ACTION_RESTORE => sprintf( esc_html__( 'Restoring the subpages of “%1$s” stopped because of an error: run %2$s to try again.', 'kiln-hierarchy-guard' ), $title, $command ),
		};
	}

	/**
	 * One root's sentence while its job runs. A save leaves no work to the
	 * queue, so only a trash or a restore is told; a save here fails loudly.
	 *
	 * @param string $action One of the Change_Log::ACTION_ constants.
	 * @param string $policy The root's trash policy.
	 * @param string $title  The root's title, as HTML.
	 * @param int    $done   Subpages done.
	 * @param int    $total  Subpages in all, 0 when not known.
	 * @return string Escaped for HTML.
	 */
	private static function progress_sentence( string $action, string $policy, string $title, int $done, int $total ): string {
		return match ( $action ) {
			Change_Log::ACTION_RESTORE => $total > 0
				/* translators: 1: page title, 2: subpages done, 3: subpages in all. */
				? sprintf( esc_html__( 'Still restoring the subpages of “%1$s” in the background: %2$s of %3$s done.', 'kiln-hierarchy-guard' ), $title, number_format_i18n( $done ), number_format_i18n( $total ) )
				/* translators: 1: page title, 2: subpages done. */
				: sprintf( esc_html__( 'Still restoring the subpages of “%1$s” in the background: %2$s done so far.', 'kiln-hierarchy-guard' ), $title, number_format_i18n( $done ) ),
			Change_Log::ACTION_TRASH   => self::trash_progress_sentence( $policy, $title, $done, $total ),
		};
	}

	/**
	 * A trashed root's sentence while its job runs.
	 *
	 * @param string $policy The root's trash policy.
	 * @param string $title  The root's title, as HTML.
	 * @param int    $done   Subpages done.
	 * @param int    $total  Subpages in all, 0 when not known.
	 * @return string Escaped for HTML.
	 */
	private static function trash_progress_sentence( string $policy, string $title, int $done, int $total ): string {
		if ( Settings::POLICY_TRASH_CHILDREN === $policy ) {
			return $total > 0
				/* translators: 1: page title, 2: subpages done, 3: subpages in all. */
				? sprintf( esc_html__( 'Still moving the subpages of “%1$s” to the Trash in the background: %2$s of %3$s done.', 'kiln-hierarchy-guard' ), $title, number_format_i18n( $done ), number_format_i18n( $total ) )
				/* translators: 1: page title, 2: subpages done. */
				: sprintf( esc_html__( 'Still moving the subpages of “%1$s” to the Trash in the background: %2$s done so far.', 'kiln-hierarchy-guard' ), $title, number_format_i18n( $done ) );
		}
		return $total > 0
			/* translators: 1: page title, 2: subpages done, 3: subpages in all. */
			? sprintf( esc_html__( 'Still moving the subpages of “%1$s” in the background: %2$s of %3$s done.', 'kiln-hierarchy-guard' ), $title, number_format_i18n( $done ), number_format_i18n( $total ) )
			/* translators: 1: page title, 2: subpages done. */
			: sprintf( esc_html__( 'Still moving the subpages of “%1$s” in the background: %2$s done so far.', 'kiln-hierarchy-guard' ), $title, number_format_i18n( $done ) );
	}

	/**
	 * Whether to nudge this user to set up redirects: old URLs were
	 * recorded, setting redirects up is offered (setup_url()), and the user
	 * has not dismissed the nudge.
	 *
	 * @return bool
	 */
	public function wants_nudge(): bool {
		if ( '' === self::setup_url( $this->providers->detect() ) ) {
			return false;
		}
		$dismissed = explode( ',', (string) get_user_meta( get_current_user_id(), 'dismissed_wp_pointers', true ) );
		return ! in_array( self::NUDGE_POINTER, $dismissed, true ) && Ledger::has_any_record();
	}

	/**
	 * What core's message adds for a change: what happened to the subpages,
	 * then, while a job of the change still runs, that the rest are on
	 * their way.
	 *
	 * @param array<string,mixed> $change A change from Change_Log.
	 * @return string[] Each escaped for HTML.
	 */
	public function told( array $change ): array {
		return array_merge( self::sentences( $change ), $this->rest_sentences( $change ) );
	}

	/**
	 * What happened to the subpages, one translatable sentence each, escaped
	 * for HTML where it is built: a page's title is Overview::title_html().
	 *
	 * @param array<string,mixed> $change A change from Change_Log.
	 * @return string[]
	 */
	public static function sentences( array $change ): array {
		$roots  = array_values( (array) $change['roots'] );
		$single = 1 === count( $roots ) ? $roots[0] : null;
		$counts = array_map( 'intval', (array) $change['counts'] );

		// Only a trash or a restore is told in core's messages; a save here fails loudly.
		return match ( $change['action'] ) {
			Change_Log::ACTION_TRASH   => self::trash_sentences( $counts, $single, $roots ),
			Change_Log::ACTION_RESTORE => self::restore_sentences( $counts, $single ),
		};
	}

	/**
	 * That the rest of the subpages are on their way, for the first root
	 * whose job for this change still runs; nothing once every job finished
	 * or a newer one replaced it.
	 *
	 * @param array<string,mixed> $change A change from Change_Log.
	 * @return string[]
	 */
	private function rest_sentences( array $change ): array {
		foreach ( (array) $change['roots'] as $root ) {
			// A root whose step keeps failing isn't on its way; the progress notice says it stopped.
			if ( ! empty( $root['failed'] ) || null === $this->telling_job( $change, $root ) ) {
				continue;
			}
			return [
				Settings::POLICY_TRASH_CHILDREN === $root['policy']
					/* translators: "The rest" are the subpages not yet moved to the Trash. */
					? esc_html__( 'The rest are still going to the Trash in the background.', 'kiln-hierarchy-guard' )
					/* translators: "The rest" are the subpages not yet moved. */
					: esc_html__( 'The rest are still moving in the background.', 'kiln-hierarchy-guard' ),
			];
		}
		return [];
	}

	/**
	 * Sentences for a trash.
	 *
	 * @param array<string,int>                    $counts Summed counts.
	 * @param array<string,mixed>|null             $single The only root, or null for several.
	 * @param array<int,array<string,mixed>>       $roots  Every root.
	 * @return string[]
	 */
	private static function trash_sentences( array $counts, ?array $single, array $roots ): array {
		$out = $counts['moved'] > 0 ? [ self::moved_sentence( $counts['moved'], $single ) ] : [];

		if ( $counts['trashed'] > 0 ) {
			/* translators: %s: number of subpages. */
			$out[] = esc_html( sprintf( _n( '%s subpage moved to the Trash too.', '%s subpages moved to the Trash too.', $counts['trashed'], 'kiln-hierarchy-guard' ), number_format_i18n( $counts['trashed'] ) ) );
		}

		$stayed = $counts['kept'] - $counts['denied'];
		if ( $stayed > 0 ) {
			if ( null !== $single && Settings::POLICY_KEEP === $single['policy'] ) {
				/* translators: %s: number of subpages; "Its" is the trashed page's. */
				$out[] = esc_html( sprintf( _n( 'Its %s subpage stayed where it is.', 'Its %s subpages stayed where they are.', $stayed, 'kiln-hierarchy-guard' ), number_format_i18n( $stayed ) ) );
			} else {
				/* translators: %s: number of subpages. */
				$out[] = esc_html( sprintf( _n( '%s subpage stayed where it is.', '%s subpages stayed where they are.', $stayed, 'kiln-hierarchy-guard' ), number_format_i18n( $stayed ) ) );
			}
		}

		if ( $counts['denied'] > 0 ) {
			/* translators: %s: number of subpages. */
			$out[] = esc_html( sprintf( _n( '%s subpage you don’t have permission to change stayed where it is.', '%s subpages you don’t have permission to change stayed where they are.', $counts['denied'], 'kiln-hierarchy-guard' ), number_format_i18n( $counts['denied'] ) ) );
		}

		if ( [] !== array_filter( array_column( $roots, 'fallback' ) ) ) {
			$cap = Subtree::count_cap();
			/* translators: %s: the most subpages the plugin trashes together with a page, such as 1,000. */
			$out[] = esc_html( sprintf( _n( 'There was more than %s subpage, so they moved up instead of going to the Trash.', 'There were more than %s subpages, so they moved up instead of going to the Trash.', $cap, 'kiln-hierarchy-guard' ), number_format_i18n( $cap ) ) );
		}

		return $out;
	}

	/**
	 * Where a trash moved the subpages: under the page's parent or to the top
	 * level for one page, up one level for several, and for one page whose
	 * parent the user may not read.
	 *
	 * @param int                      $moved  Subpages moved.
	 * @param array<string,mixed>|null $single The only root, or null for several.
	 * @return string Escaped for HTML.
	 */
	private static function moved_sentence( int $moved, ?array $single ): string {
		$to = null !== $single ? (int) $single['to'] : -1;
		if ( 0 === $to ) {
			/* translators: %s: number of subpages. */
			return esc_html( sprintf( _n( '%s subpage is now a top-level page.', '%s subpages are now top-level pages.', $moved, 'kiln-hierarchy-guard' ), number_format_i18n( $moved ) ) );
		}
		if ( $to > 0 && Overview::readable( $to ) ) {
			/* translators: 1: number of subpages, 2: title of the page they now sit under. */
			return sprintf( esc_html( _n( '%1$s subpage moved up under “%2$s”.', '%1$s subpages moved up under “%2$s”.', $moved, 'kiln-hierarchy-guard' ) ), number_format_i18n( $moved ), Overview::title_html( $to ) );
		}
		/* translators: %s: number of subpages. */
		return esc_html( sprintf( _n( '%s subpage moved up one level.', '%s subpages moved up one level.', $moved, 'kiln-hierarchy-guard' ), number_format_i18n( $moved ) ) );
	}

	/**
	 * Sentences for a restore.
	 *
	 * @param array<string,int>        $counts Summed counts.
	 * @param array<string,mixed>|null $single The only root, or null for several.
	 * @return string[]
	 */
	private static function restore_sentences( array $counts, ?array $single ): array {
		$out = [];

		if ( $counts['moved'] > 0 ) {
			if ( null !== $single ) {
				/* translators: 1: number of subpages, 2: title of the restored page. */
				$out[] = sprintf( esc_html( _n( '%1$s subpage moved back under “%2$s”.', '%1$s subpages moved back under “%2$s”.', $counts['moved'], 'kiln-hierarchy-guard' ) ), number_format_i18n( $counts['moved'] ), Overview::title_html( (int) $single['root'] ) );
			} else {
				/* translators: %s: number of subpages. */
				$out[] = esc_html( sprintf( _n( '%s subpage moved back under its parent.', '%s subpages moved back under their parents.', $counts['moved'], 'kiln-hierarchy-guard' ), number_format_i18n( $counts['moved'] ) ) );
			}
		}

		if ( $counts['restored'] > 0 ) {
			$out[] = null !== $single
				/* translators: %s: number of subpages; "it" is the restored page. */
				? esc_html( sprintf( _n( '%s subpage was restored with it.', '%s subpages were restored with it.', $counts['restored'], 'kiln-hierarchy-guard' ), number_format_i18n( $counts['restored'] ) ) )
				/* translators: %s: number of subpages. */
				: esc_html( sprintf( _n( '%s subpage was restored too.', '%s subpages were restored too.', $counts['restored'], 'kiln-hierarchy-guard' ), number_format_i18n( $counts['restored'] ) ) );
		}

		if ( $counts['left'] > 0 ) {
			/* translators: %s: number of subpages. */
			$out[] = esc_html( sprintf( _n( '%s subpage couldn’t be restored and stayed where it is.', '%s subpages couldn’t be restored and stayed where they are.', $counts['left'], 'kiln-hierarchy-guard' ), number_format_i18n( $counts['left'] ) ) );
		}

		if ( $counts['renamed'] > 0 ) {
			/* translators: %s: number of subpages. */
			$out[] = esc_html( sprintf( _n( '%s subpage couldn’t get its old URL back.', '%s subpages couldn’t get their old URLs back.', $counts['renamed'], 'kiln-hierarchy-guard' ), number_format_i18n( $counts['renamed'] ) ) );
		}

		// Core's Restore, unlike Undo, brings a page back as a draft: its subpages' URLs work, its own doesn't until it is published.
		if ( null !== $single && $counts['moved'] + $counts['restored'] > 0 && 'draft' === get_post_status( (int) $single['root'] ) ) {
			/* translators: "It" is the page just restored from the Trash. */
			$out[] = esc_html__( 'It’s a draft now, so visitors can’t see it until you publish it.', 'kiln-hierarchy-guard' );
		}

		return $out;
	}

	/**
	 * Whether the notice on screen belongs to this change.
	 *
	 * @param array<string,mixed> $change Change.
	 * @return bool
	 */
	private function matches( array $change ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read only, to pick the notice text.
		$ids = isset( $_REQUEST['ids'] ) && is_string( $_REQUEST['ids'] ) ? wp_parse_id_list( wp_unslash( $_REQUEST['ids'] ) ) : [];
		return [] !== array_intersect( $ids, array_map( 'intval', array_keys( (array) $change['roots'] ) ) );
	}
}
