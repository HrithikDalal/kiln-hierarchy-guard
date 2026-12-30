<?php
/**
 * Admin notices about trashed, restored and moved pages.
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
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Read_Failed;
use KilnHierarchyGuard\Redirects\Pairs;
use KilnHierarchyGuard\Redirects\Pairs_Blocks;
use KilnHierarchyGuard\Redirects\Providers;
use KilnHierarchyGuard\Redirects\Server;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Subtree;
use KilnHierarchyGuard\Trash\Change_Log;
use KilnHierarchyGuard\Trash\Guard;
use KilnHierarchyGuard\Trash\Operations;
use KilnHierarchyGuard\Trash\Special_Pages;
use KilnHierarchyGuard\Trash\Trash_Handler;
use WP_Post;
use WP_Screen;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds the result for subpages to core's trash and restore messages. Also
 * prints notices about changed URLs, background progress and setting up
 * redirects.
 */
final class Notices {

	public const MAX_PROGRESS = 3;

	/**
	 * Ajax action and nonce name for dismissing the setup notice, and the user meta
	 * key that stores it.
	 */
	public const NUDGE_ACTION = 'kiln_hierarchy_guard_dismiss_nudge';
	public const NUDGE_META   = 'kiln_hierarchy_guard_nudge_dismissed';

	/**
	 * Query arguments of the list screen's URL after a trash or restore: the ID of
	 * the recorded change, the number of restored pages that are drafts, and the
	 * nonce for both.
	 */
	public const ARG_CHANGE = 'kiln_hierarchy_guard_change';
	public const ARG_DRAFTS = 'kiln_hierarchy_guard_drafts';
	public const ARG_NONCE  = 'kiln_hierarchy_guard_nonce';

	/**
	 * Change log.
	 *
	 * @var Change_Log
	 */
	private Change_Log $log;

	/**
	 * Background job queue.
	 *
	 * @var Queue
	 */
	private Queue $queue;

	/**
	 * Builds the redirect list.
	 *
	 * @var Pairs
	 */
	private Pairs $pairs;

	/**
	 * Redirect plugin detection.
	 *
	 * @var Providers
	 */
	private Providers $providers;

	/**
	 * The change added to core's message in this request, if any.
	 *
	 * @var array<string,mixed>|null
	 */
	private ?array $shown = null;

	/**
	 * Notice about a trash or restore that is displayed separately from core's
	 * message. HTML, or an empty string when there is none.
	 *
	 * @var string
	 */
	private string $separate = '';

	/**
	 * IDs of the pages restored in this request.
	 *
	 * @var int[]
	 */
	private array $restored = [];

	/**
	 * Constructor.
	 *
	 * @param Change_Log $log       Change log.
	 * @param Queue      $queue     Background job queue.
	 * @param Pairs      $pairs     Builds the redirect list.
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
		add_action( 'untrashed_post', [ $this, 'on_restored' ] );
		add_filter( 'wp_redirect', [ $this, 'link' ] );
		add_filter( 'removable_query_args', [ self::class, 'removable' ] );
		add_filter( 'bulk_post_updated_messages', [ $this, 'append' ], 10, 2 );
		add_action( 'admin_notices', [ $this, 'render' ] );
		add_action( 'wp_ajax_kiln_hierarchy_guard_dismiss_nudge', [ self::class, 'dismiss_nudge' ] );
	}

	/**
	 * Stores the ID of a page that was restored. Core restores the pages in its
	 * message outside of any hook. A page restored inside one, such as by another
	 * plugin when a page is saved, isn't stored.
	 *
	 * @param mixed $post_id ID of the restored post.
	 */
	public function on_restored( $post_id ): void {
		$id     = (int) $post_id;
		$nested = count( $GLOBALS['wp_current_filter'] ) > 1;
		if ( ! $nested && ! Guard::covers( $id ) && Post_Types::is_supported( (string) get_post_type( $id ) ) ) {
			$this->restored[] = $id;
		}
	}

	/**
	 * Adds the change recorded in this request to core's redirect to the list screen
	 * after a trash or restore, so that the list screen can match it to core's
	 * message. The change ID is empty when there is no change to add.
	 *
	 * @param mixed $location URL of the redirect.
	 * @return mixed
	 */
	public function link( $location ) {
		if ( ! is_string( $location ) || wp_parse_url( $location, PHP_URL_PATH ) !== wp_parse_url( admin_url( 'edit.php' ), PHP_URL_PATH ) ) {
			return $location;
		}
		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $args );
		if ( empty( $args['trashed'] ) && empty( $args['untrashed'] ) ) {
			return $location;
		}
		$trashed = ! empty( $args['trashed'] );
		$change  = $trashed
			? $this->change_of( Change_Log::ACTION_TRASH, wp_parse_id_list( $args['ids'] ?? '' ) )
			: $this->change_of( Change_Log::ACTION_RESTORE, count( $this->restored ) > (int) $args['untrashed'] ? [] : $this->restored );
		$drafts  = $trashed ? 0 : $this->restored_drafts();
		return add_query_arg(
			[
				self::ARG_CHANGE => $change,
				self::ARG_DRAFTS => $drafts,
				self::ARG_NONCE  => wp_create_nonce( self::nonce_action( $change, $drafts ) ),
			],
			$location
		);
	}

	/**
	 * Returns the ID of the change recorded in this request if it only concerns the
	 * given pages. Another plugin can trash or restore more pages in the same
	 * request.
	 *
	 * @param string $action   Change_Log::ACTION_TRASH or Change_Log::ACTION_RESTORE.
	 * @param int[]  $page_ids IDs of the pages in core's message.
	 * @return string An empty string when there is none.
	 */
	private function change_of( string $action, array $page_ids ): string {
		$user   = get_current_user_id();
		$change = $this->log->recorded( $user, $action );
		$roots  = '' === $change ? [] : array_column( $this->log->latest( $user )['roots'] ?? [], 'root' );
		return [] === array_diff( $roots, $page_ids ) ? $change : '';
	}

	/**
	 * Returns the number of pages restored in this request, or 0 when one of them
	 * isn't a draft. Also returns 0 for a single page without subpages.
	 *
	 * @return int
	 */
	private function restored_drafts(): int {
		foreach ( $this->restored as $id ) {
			if ( 'draft' !== get_post_status( $id ) ) {
				return 0;
			}
		}
		$count = count( $this->restored );
		if ( 1 !== $count ) {
			return $count;
		}
		try {
			return Subtree::has_live_children( $this->restored[0], (string) get_post_type( $this->restored[0] ) ) ? 1 : 0;
		} catch ( Read_Failed ) {
			return 0;
		}
	}

	/**
	 * Returns the nonce action for the arguments added to a redirect.
	 *
	 * @param string $change Change ID.
	 * @param int    $drafts Number of restored pages that are drafts.
	 * @return string
	 */
	private static function nonce_action( string $change, int $drafts ): string {
		return self::ARG_CHANGE . '_' . $change . '_' . $drafts;
	}

	/**
	 * Adds the plugin's arguments to those that core removes from the address bar.
	 *
	 * @param mixed $args Names of query arguments.
	 * @return mixed
	 */
	public static function removable( $args ) {
		return is_array( $args ) ? array_merge( $args, [ self::ARG_CHANGE, self::ARG_DRAFTS, self::ARG_NONCE ] ) : $args;
	}

	/**
	 * Returns the arguments that link() added to the current URL.
	 *
	 * @return array{change:string,drafts:int}|null Null when the URL has none. Empty values when the nonce is missing or invalid.
	 */
	private static function linked(): ?array {
		if ( ! isset( $_GET[ self::ARG_CHANGE ] ) && ! isset( $_GET[ self::ARG_DRAFTS ] ) && ! isset( $_GET[ self::ARG_NONCE ] ) ) {
			return null;
		}
		$nonce  = isset( $_GET[ self::ARG_NONCE ] ) ? sanitize_key( wp_unslash( $_GET[ self::ARG_NONCE ] ) ) : '';
		$change = isset( $_GET[ self::ARG_CHANGE ] ) ? sanitize_key( wp_unslash( $_GET[ self::ARG_CHANGE ] ) ) : '';
		$drafts = isset( $_GET[ self::ARG_DRAFTS ] ) ? absint( wp_unslash( $_GET[ self::ARG_DRAFTS ] ) ) : 0;
		$valid  = wp_verify_nonce( $nonce, self::nonce_action( $change, $drafts ) );
		return [
			'change' => $valid ? $change : '',
			'drafts' => $valid ? $drafts : 0,
		];
	}

	/**
	 * Adds the result for subpages to core's trashed or untrashed message.
	 *
	 * @param mixed $messages Messages keyed by post type, then by action.
	 * @param mixed $counts   Counts keyed by action.
	 * @return mixed
	 */
	public function append( $messages, $counts ) {
		$found = self::core_message( $messages, $counts );
		if ( null === $found ) {
			return $messages;
		}
		[ $key, $slot, $count ] = $found;

		$linked = self::linked();
		$first  = (string) $messages[ $key ][ $slot ];
		$change = $this->told_change( $slot, $count, $linked['change'] ?? null );
		$extra  = null === $change ? [] : $this->told( $change, $count );
		if ( [] !== $extra ) {
			$first = self::first_sentence( $change, $slot, $count, $first );
		}
		if ( null !== $linked && 'untrashed' === $slot && $count === $linked['drafts'] ) {
			$extra = array_unique( array_merge( $extra, [ self::draft_sentence( $count ) ] ) );
		}
		if ( [] === $extra ) {
			return $messages;
		}
		$text = $first . ' ' . str_replace( '%', '%%', implode( ' ', $extra ) );
		if ( null === $linked ) {
			// Display the change in a separate notice.
			$this->separate = sprintf( $text, number_format_i18n( $count ) );
			return $messages;
		}
		$messages[ $key ][ $slot ] = $text;
		return $messages;
	}

	/**
	 * Returns which of core's messages is displayed: the post type key, the trashed
	 * or untrashed key, and the number of pages.
	 *
	 * @param mixed $messages Messages keyed by post type, then by action.
	 * @param mixed $counts   Counts keyed by action.
	 * @return array{0:string,1:string,2:int}|null Null for other messages and for post types that aren't supported.
	 */
	private static function core_message( $messages, $counts ): ?array {
		$type = (string) ( $GLOBALS['typenow'] ?? '' );
		if ( ! is_array( $messages ) || ! is_array( $counts ) || ! Post_Types::is_supported( $type ) ) {
			return null;
		}
		$slot  = empty( $counts['trashed'] ) ? 'untrashed' : 'trashed';
		$key   = isset( $messages[ $type ][ $slot ] ) ? $type : 'post';
		$count = (int) ( $counts[ $slot ] ?? 0 );
		return $count > 0 && isset( $messages[ $key ][ $slot ] ) ? [ $key, $slot, $count ] : null;
	}

	/**
	 * Returns the user's latest change if it matches core's message and hasn't been
	 * shown, and marks it as shown.
	 *
	 * @param string      $slot   Core's message key: trashed or untrashed.
	 * @param int         $count  Number of pages in core's message.
	 * @param string|null $linked ID of the change in the URL, or null when the URL has none, as after a trash in the block editor.
	 * @return array<string,mixed>|null
	 */
	private function told_change( string $slot, int $count, ?string $linked ): ?array {
		$change = $this->log->latest( get_current_user_id() );
		if ( null === $change || ! empty( $change['shown'] ) || ( $GLOBALS['typenow'] ?? '' ) !== $change['post_type'] ) {
			return null;
		}
		if ( self::core_slot( (string) $change['action'] ) !== $slot || $count < count( (array) $change['roots'] ) || ! in_array( $linked, [ null, $change['id'] ], true ) ) {
			return null;
		}
		$this->log->mark_shown( get_current_user_id(), (string) $change['id'] );
		$this->shown = $change;
		return $change;
	}

	/**
	 * Returns core's message, or for a single page the same message with the page's
	 * title.
	 *
	 * @param array<string,mixed> $change The change.
	 * @param string              $slot   Core's message key: trashed or untrashed.
	 * @param int                 $count  Number of pages in core's message.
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
			? /* translators: %s: page title. */
			sprintf( esc_html__( '“%s” moved to the Trash.', 'kiln-hierarchy-guard' ), $title )
			: /* translators: %s: page title. */
			sprintf( esc_html__( '“%s” restored from the Trash.', 'kiln-hierarchy-guard' ), $title );
		// Core passes the message to sprintf().
		return str_replace( '%', '%%', $first );
	}

	/**
	 * Returns the key of core's message for an action.
	 *
	 * @param string $action One of the Change_Log::ACTION_ constants.
	 * @return string|null Null for a save, which has its own notice.
	 */
	private static function core_slot( string $action ): ?string {
		return match ( $action ) {
			Change_Log::ACTION_TRASH   => 'trashed',
			Change_Log::ACTION_RESTORE => 'untrashed',
			Change_Log::ACTION_SAVE    => null,
		};
	}

	/**
	 * Returns the content of the notice about URLs changed by a trash or a save, and
	 * about pages that the change put back at an earlier URL. Used in both PHP and
	 * JavaScript.
	 *
	 * @param array<string,mixed> $change A change from Change_Log.
	 * @return array{status:string,sentence:string,view:string,setup:string,back?:string}|null Null when there is nothing to say or the redirect list couldn't be read. `view` and `setup` are empty when their link isn't displayed. `back` is the part of the sentence about pages at an earlier URL.
	 */
	public function change_notice( array $change ): ?array {
		$provider = $this->providers->detect();
		try {
			$back = self::back_sentence( $change, $provider );
			if ( '' === $back && ! Pairs_Blocks::lists_pairs( (string) $change['action'] ) ) {
				return null;
			}
			$collected = $this->pairs->collect_change( $change );
		} catch ( Read_Failed ) {
			return null;
		}
		$count  = $this->pairs->count( $collected );
		$notice = 0 === $count['count'] ? null : self::notice_model( $count['count'], Subtree::format_count( $count['count'], $count['capped'] ), (string) $change['post_type'], $provider, $this->pairs->count_front( $collected ) );
		return '' === $back ? $notice : self::with_back( $notice, $back, null !== $provider );
	}

	/**
	 * Returns the sentences about redirects to delete when a change put pages back at
	 * an earlier URL. Empty unless the user adds the redirects, with Plain permalinks,
	 * and when the only page is the front page without subpages, whose URL never
	 * changes.
	 *
	 * @param array<string,mixed>      $change   A change from Change_Log.
	 * @param array<string,mixed>|null $provider The detected redirect plugin, or null.
	 * @return string
	 * @throws Read_Failed When the front page's subpages could not be read.
	 */
	private static function back_sentence( array $change, ?array $provider ): string {
		$back = array_keys( array_filter( (array) $change['roots'], static fn( array $root ): bool => ! empty( $root['back'] ) ) );
		if ( [] === $back || Settings::MODE_HANDLE !== Settings::mode() || ! Paths::pretty() ) {
			return '';
		}
		if ( [ Special_Pages::fixed_front_page() ] === $back && ! Trash_Handler::front_page_has_subpages() ) {
			return '';
		}
		$name = (string) ( $provider['name'] ?? '' );
		return '' !== $name
			? /* translators: %s: name of the redirect plugin. */
			sprintf( __( 'Some pages are back at an earlier URL. If you added redirects from those URLs, delete them in %s, or the pages won’t open.', 'kiln-hierarchy-guard' ), $name )
			: __( 'Some pages are back at an earlier URL. If you added redirects from those URLs, delete them, or the pages won’t open.', 'kiln-hierarchy-guard' );
	}

	/**
	 * Adds the sentences from back_sentence() to a notice, or builds a notice with
	 * only them.
	 *
	 * @param array{status:string,sentence:string,view:string,setup:string}|null $notice The notice about changed URLs, or null.
	 * @param string                                                             $back   Result of back_sentence().
	 * @param bool                                                               $plugin Whether a redirect plugin was detected.
	 * @return array{status:string,sentence:string,view:string,setup:string,back:string}
	 */
	private static function with_back( ?array $notice, string $back, bool $plugin ): array {
		$notice           ??= [
			'status'   => $plugin ? 'info' : 'warning',
			'sentence' => '',
			'view'     => '',
			'setup'    => '',
		];
		$notice['sentence'] = ltrim( $notice['sentence'] . ' ' . $back );
		return $notice + [ 'back' => $back ];
	}

	/**
	 * Builds the notice's content depending on what serves the redirects: the
	 * plugin, a redirect plugin or nothing.
	 *
	 * @param int                      $n        Number of old URLs.
	 * @param string                   $shown    The number, formatted, such as 12 or 1,000+.
	 * @param string                   $type     Post type name.
	 * @param array<string,mixed>|null $provider The detected redirect plugin, or null.
	 * @param int                      $front    Number of old URLs of the front page, whose own URL never changes.
	 * @return array{status:string,sentence:string,view:string,setup:string}
	 */
	public static function notice_model( int $n, string $shown, string $type, ?array $provider, int $front = 0 ): array {
		$served = Server::serves( $type );
		return [
			'status'   => $served ? 'success' : ( null !== $provider ? 'info' : 'warning' ),
			'sentence' => $served ? self::served_sentence( $n, $shown ) : self::unserved_sentence( $n, $shown, $provider, $front ),
			/* translators: %s: number of redirects, such as 12 or 1,000+. */
			'view'     => $served ? '' : sprintf( __( 'View redirects (%s)', 'kiln-hierarchy-guard' ), $shown ),
			'setup'    => self::setup_url( $provider ),
		];
	}

	/**
	 * Returns the sentence for redirects served by the plugin.
	 *
	 * @param int    $n     Number of old URLs.
	 * @param string $shown The number, formatted.
	 * @return string
	 */
	private static function served_sentence( int $n, string $shown ): string {
		/* translators: %s: number of old URLs, such as 12 or 1,000+. */
		return sprintf( _n( '%s old URL now redirects to its new page.', '%s old URLs now redirect to their new pages.', $n, 'kiln-hierarchy-guard' ), $shown );
	}

	/**
	 * Returns the sentence for redirects that the plugin doesn't serve.
	 *
	 * @param int                      $n        Number of old URLs.
	 * @param string                   $shown    The number, formatted.
	 * @param array<string,mixed>|null $provider The detected redirect plugin, or null.
	 * @param int                      $front    Number of old URLs of the front page.
	 * @return string
	 */
	private static function unserved_sentence( int $n, string $shown, ?array $provider, int $front ): string {
		if ( null !== $provider && 1 === $n && 1 === $front ) {
			return __( 'The front page’s old URL may now show “Page not found”.', 'kiln-hierarchy-guard' ) . ' ' . self::add_sentence( $n, (string) $provider['name'] );
		}
		if ( null === $provider || $n === $front ) {
			/* translators: %s: number of old URLs, such as 12 or 1,000+. */
			return sprintf( _n( '%s old URL may now show “Page not found”.', '%s old URLs may now show “Page not found”.', $n, 'kiln-hierarchy-guard' ), $shown );
		}
		if ( $front > 0 ) {
			$n    -= $front;
			$shown = Subtree::format_count( $n );
		}
		/* translators: %s: number of URLs, such as 12 or 1,000+. */
		$text = sprintf( _n( '%s URL changed.', '%s URLs changed.', $n, 'kiln-hierarchy-guard' ), $shown );
		return $text . ' ' . self::add_sentence( $n, (string) $provider['name'] );
	}

	/**
	 * Returns the sentence saying where to add the redirects.
	 *
	 * @param int    $n    Number of redirects.
	 * @param string $name Name of the redirect plugin, or an empty string when unknown.
	 * @return string
	 */
	private static function add_sentence( int $n, string $name ): string {
		return '' !== $name
			? /* translators: %s: name of the redirect plugin; "its" and "their" are the changed URLs'. */
			sprintf( _n( 'Add its redirect in %s.', 'Add their redirects in %s.', $n, 'kiln-hierarchy-guard' ), $name )
			: /* translators: "its" and "their" are the changed URLs'. */
			_n( 'Add its redirect in your redirect plugin.', 'Add their redirects in your redirect plugin.', $n, 'kiln-hierarchy-guard' );
	}

	/**
	 * Returns the URL of the setting that turns on redirects. Empty when a redirect
	 * plugin is active, the user can't change settings or redirects are already
	 * served, or in Settings::MODE_WARN.
	 *
	 * @param array<string,mixed>|null $provider The detected redirect plugin, or null.
	 * @return string URL, or an empty string.
	 */
	public static function setup_url( ?array $provider ): string {
		if ( null !== $provider || Settings::only_warns() || ! current_user_can( Settings_Page::CAPABILITY ) ) {
			return '';
		}
		$reasons = Server::switch_refusals();
		if ( in_array( Server::REFUSAL_PLAIN, $reasons, true ) ) {
			return Settings_Page::url( Settings_Page::SLUG_REDIRECTS );
		}
		return [] === $reasons ? '' : Settings_Page::mode_url( Settings::MODE_REDIRECT );
	}

	/**
	 * Returns the type and HTML of the notice about changed URLs. Its download link
	 * is replaced by a button in the list-table script.
	 *
	 * @param array<string,mixed> $change A trash or save change.
	 * @return array{type:string,message:string}|null Null when there is no notice.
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
	 * Returns the link that downloads a change's redirects as CSV.
	 *
	 * @param string $change_id Change ID.
	 * @param string $label     Button label for the script, such as "View redirects (12)".
	 * @return string HTML.
	 */
	private function download_link( string $change_id, string $label ): string {
		return sprintf(
			'<a href="%1$s" class="%2$s"%3$s download>%4$s</a>',
			esc_url( $this->csv_url( $change_id ) ),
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
	 * Returns the CSV download URL of a change, in the format of the detected
	 * redirect plugin.
	 *
	 * @param string $change_id Change ID.
	 * @return string Unescaped URL.
	 */
	public function csv_url( string $change_id ): string {
		return Csv_Download::url( $change_id, $this->csv_layout() );
	}

	/**
	 * Returns the CSV format of the detected redirect plugin.
	 *
	 * @since 1.2.0
	 *
	 * @return string Key of Csv::LAYOUTS.
	 */
	public function csv_layout(): string {
		$provider = $this->providers->detect();
		return null !== $provider ? $provider['csv'] : Csv::GENERIC;
	}

	/**
	 * Prints the notices on the list screen and the classic edit screen.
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
	 * Prints the list screen's notices: the result of a trash and changed URLs, or
	 * else background progress and the setup notice.
	 *
	 * @param string $post_type Post type of the list.
	 */
	private function render_list( string $post_type ): void {
		if ( '' !== $this->separate ) {
			wp_admin_notice(
				wp_kses_post( $this->separate ),
				[
					'type'        => 'success',
					'dismissible' => true,
				]
			);
		}
		if ( null !== $this->shown ) {
			$notice = $this->urls_notice( $this->shown );
			if ( null !== $notice ) {
				/** This action is documented in includes/KilnHierarchyGuard/Admin/List_Table.php */
				do_action( 'kiln_hierarchy_guard_list_script' );
				self::print_urls( $notice );
			}
			return;
		}
		if ( $this->render_list_save( $post_type ) ) {
			return;
		}
		$progress = $this->progress_sentences( $post_type );
		if ( [] !== $progress ) {
			// Schedule the watchdog if its cron event is missing.
			$this->queue->keep_going();
		}
		foreach ( $progress as $sentence ) {
			wp_admin_notice(
				wp_kses_post( $sentence ),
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
	 * Prints the notice that old URLs are recorded but not redirected.
	 *
	 * @param string $setup URL from setup_url().
	 */
	private function render_nudge( string $setup ): void {
		/** This action is documented in includes/KilnHierarchyGuard/Admin/List_Table.php */
		do_action( 'kiln_hierarchy_guard_list_script' );
		wp_admin_notice(
			sprintf(
				'%1$s <a href="%2$s">%3$s</a>',
				esc_html__( 'Hierarchy Guard has recorded old page URLs, but it doesn’t redirect them, and no redirect plugin was found.', 'kiln-hierarchy-guard' ),
				esc_url( $setup ),
				esc_html__( 'Set up redirects', 'kiln-hierarchy-guard' )
			),
			[
				'type'               => 'info',
				'dismissible'        => true,
				'additional_classes' => [ Contract::CLASS_NUDGE ],
				'attributes'         => [ Contract::DATA_NONCE => wp_create_nonce( self::NUDGE_ACTION ) ],
			]
		);
	}

	/**
	 * Stores that the current user dismissed the setup notice on this site.
	 */
	public static function dismiss_nudge(): void {
		check_ajax_referer( self::NUDGE_ACTION );
		if ( ! current_user_can( Settings_Page::CAPABILITY ) ) {
			wp_send_json_error( null, 403 );
		}
		update_user_option( get_current_user_id(), self::NUDGE_META, '1' );
		wp_send_json_success();
	}

	/**
	 * Prints the notice about changed URLs after a save in the classic editor,
	 * once.
	 *
	 * @param WP_Screen $screen Current screen.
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
	 * Prints the notice about changed URLs after a Bulk Edit or a change made by
	 * another plugin, once. Quick Edit displays its own notice.
	 *
	 * @param string $post_type Post type of the list.
	 * @return bool Whether a notice was printed.
	 */
	private function render_list_save( string $post_type ): bool {
		$user   = get_current_user_id();
		$change = $this->log->latest( $user );
		if ( null === $change || Change_Log::ACTION_SAVE !== $change['action'] || ! self::is_told_on_list( (string) $change['origin'] ) || ! empty( $change['shown'] ) || $post_type !== $change['post_type'] ) {
			return false;
		}

		$notice = $this->urls_notice( $change );
		$this->log->mark_shown( $user, (string) $change['id'] );
		if ( null === $notice ) {
			return false;
		}
		/** This action is documented in includes/KilnHierarchyGuard/Admin/List_Table.php */
		do_action( 'kiln_hierarchy_guard_list_script' );
		self::print_urls( $notice );
		return true;
	}

	/**
	 * Checks whether the Pages list displays the notice of a save. A save made
	 * outside the editors and the list counts only in Settings::MODE_HANDLE.
	 *
	 * @param string $origin One of the Change_Log::ORIGIN_ constants.
	 * @return bool
	 */
	private static function is_told_on_list( string $origin ): bool {
		return Change_Log::ORIGIN_LIST === $origin
			|| ( Change_Log::ORIGIN_OTHER === $origin && Settings::MODE_HANDLE === Settings::mode() );
	}

	/**
	 * Prints the notice about changed URLs.
	 *
	 * @param array{type:string,message:string} $notice Notice from urls_notice().
	 */
	private static function print_urls( array $notice ): void {
		wp_admin_notice(
			wp_kses_post( $notice['message'] ),
			[
				'type'               => $notice['type'],
				'dismissible'        => true,
				'additional_classes' => [ Contract::CLASS_URLS ],
			]
		);
	}

	/**
	 * Returns a sentence for each page whose subpages are still being processed, up
	 * to MAX_PROGRESS, and one for the rest.
	 *
	 * @param string $post_type Post type of the list.
	 * @return string[] Escaped HTML.
	 */
	public function progress_sentences( string $post_type ): array {
		$change = $this->log->latest( get_current_user_id() );
		if ( null !== $this->shown || null === $change || $post_type !== $change['post_type'] ) {
			return [];
		}

		$roots   = array_filter( (array) $change['roots'], static fn( array $root ): bool => ! empty( $root['job'] ) );
		$stopped = array_filter( $roots, static fn( array $root ): bool => ! empty( $root['failed'] ) );
		// List failed jobs first.
		$running = array_values( $stopped + $roots );
		$first   = array_slice( $running, 0, self::MAX_PROGRESS );
		_prime_post_caches( array_map( static fn( array $root ): int => (int) $root['root'], $first ), false, false );

		$out = array_values( array_filter( array_map( fn( array $root ): string => $this->root_progress( $change, $root ), $first ) ) );

		// Failed jobs above the limit aren't running, so they aren't counted.
		$rest = count( $running ) - count( $first ) - max( 0, count( $stopped ) - self::MAX_PROGRESS );
		if ( $rest > 0 && [] !== $out ) {
			/* translators: %s: number of pages. */
			$out[] = esc_html( sprintf( _n( 'The subpages of %s more page are still being processed in the background.', 'The subpages of %s more pages are still being processed in the background.', $rest, 'kiln-hierarchy-guard' ), number_format_i18n( $rest ) ) );
		}
		return $out;
	}

	/**
	 * Returns the progress sentence for one page of a change, or an empty string
	 * when there is nothing to report.
	 *
	 * @param array<string,mixed> $change The change.
	 * @param array<string,mixed> $root   One of the change's root pages.
	 * @return string Escaped HTML.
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
	 * Returns the unfinished job of a change for one of its root pages.
	 *
	 * @param array<string,mixed> $change The change.
	 * @param array<string,mixed> $root   One of the change's root pages.
	 * @return array<string,mixed>|null
	 */
	private function waiting_job( array $change, array $root ): ?array {
		return empty( $root['job'] ) ? null : $this->queue->job_for( (int) $root['root'], (string) $change['id'] );
	}

	/**
	 * Returns the unfinished job if it has progress to report.
	 *
	 * @param array<string,mixed> $change The change.
	 * @param array<string,mixed> $root   One of the change's root pages.
	 * @return array<string,mixed>|null
	 */
	private function telling_job( array $change, array $root ): ?array {
		$job = $this->waiting_job( $change, $root );
		return null === $job || Operations::nothing_counted( (string) $change['action'], $job ) ? null : $job;
	}

	/**
	 * Returns the sentence for a job that failed.
	 *
	 * @param string $action One of the Change_Log::ACTION_ constants.
	 * @param string $title  The page's title as HTML.
	 * @return string Escaped HTML.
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
	 * Returns the sentence for a running job. Saves have no background jobs.
	 *
	 * @param string $action One of the Change_Log::ACTION_ constants.
	 * @param string $policy Trash policy of the page.
	 * @param string $title  The page's title as HTML.
	 * @param int    $done   Number of subpages processed.
	 * @param int    $total  Total number of subpages, or 0 when unknown.
	 * @return string Escaped HTML.
	 */
	private static function progress_sentence( string $action, string $policy, string $title, int $done, int $total ): string {
		return match ( $action ) {
			Change_Log::ACTION_RESTORE => $total > 0
				? /* translators: 1: page title, 2: subpages done, 3: subpages in all. */
				sprintf( esc_html__( 'Still restoring the subpages of “%1$s” in the background: %2$s of %3$s done.', 'kiln-hierarchy-guard' ), $title, esc_html( number_format_i18n( $done ) ), esc_html( number_format_i18n( $total ) ) )
				: /* translators: 1: page title, 2: subpages done. */
				sprintf( esc_html__( 'Still restoring the subpages of “%1$s” in the background: %2$s done so far.', 'kiln-hierarchy-guard' ), $title, esc_html( number_format_i18n( $done ) ) ),
			Change_Log::ACTION_TRASH   => self::trash_progress_sentence( $policy, $title, $done, $total ),
		};
	}

	/**
	 * Returns the sentence for a running trash job.
	 *
	 * @param string $policy Trash policy of the page.
	 * @param string $title  The page's title as HTML.
	 * @param int    $done   Number of subpages processed.
	 * @param int    $total  Total number of subpages, or 0 when unknown.
	 * @return string Escaped HTML.
	 */
	private static function trash_progress_sentence( string $policy, string $title, int $done, int $total ): string {
		if ( Settings::POLICY_TRASH_CHILDREN === $policy ) {
			return $total > 0
				? /* translators: 1: page title, 2: subpages done, 3: subpages in all. */
				sprintf( esc_html__( 'Still moving the subpages of “%1$s” to the Trash in the background: %2$s of %3$s done.', 'kiln-hierarchy-guard' ), $title, esc_html( number_format_i18n( $done ) ), esc_html( number_format_i18n( $total ) ) )
				: /* translators: 1: page title, 2: subpages done. */
				sprintf( esc_html__( 'Still moving the subpages of “%1$s” to the Trash in the background: %2$s done so far.', 'kiln-hierarchy-guard' ), $title, esc_html( number_format_i18n( $done ) ) );
		}
		return $total > 0
			? /* translators: 1: page title, 2: subpages done, 3: subpages in all. */
			sprintf( esc_html__( 'Still moving the subpages of “%1$s” in the background: %2$s of %3$s done.', 'kiln-hierarchy-guard' ), $title, esc_html( number_format_i18n( $done ) ), esc_html( number_format_i18n( $total ) ) )
			: /* translators: 1: page title, 2: subpages done. */
			sprintf( esc_html__( 'Still moving the subpages of “%1$s” in the background: %2$s done so far.', 'kiln-hierarchy-guard' ), $title, esc_html( number_format_i18n( $done ) ) );
	}

	/**
	 * Checks whether to display the setup notice to the current user.
	 *
	 * @return bool
	 */
	public function wants_nudge(): bool {
		if ( '' === self::setup_url( $this->providers->detect() ) ) {
			return false;
		}
		return false === get_user_option( self::NUDGE_META ) && Ledger::has_any_record();
	}

	/**
	 * Returns the sentences to add to core's message for a change.
	 *
	 * @param array<string,mixed> $change A change from Change_Log.
	 * @param int                 $pages  Number of pages in core's message.
	 * @return string[] Escaped HTML.
	 */
	public function told( array $change, int $pages = 1 ): array {
		return array_merge( self::sentences( $change, $pages ), $this->rest_sentences( $change ) );
	}

	/**
	 * Returns sentences describing what happened to the subpages.
	 *
	 * @param array<string,mixed> $change A change from Change_Log.
	 * @param int                 $pages  Number of pages in core's message, which may include pages without subpages.
	 * @return string[] Escaped HTML.
	 */
	public static function sentences( array $change, int $pages = 1 ): array {
		$roots  = array_values( (array) $change['roots'] );
		$single = 1 === count( $roots ) ? $roots[0] : null;
		$alone  = null !== $single && 1 === $pages;
		$counts = array_map( 'intval', (array) $change['counts'] );

		// Core has no message for a save, so it never reaches this method.
		return match ( $change['action'] ) {
			Change_Log::ACTION_TRASH   => self::trash_sentences( $counts, $single, $roots, $alone ),
			Change_Log::ACTION_RESTORE => self::restore_sentences( $counts, $single, $alone ),
		};
	}

	/**
	 * Returns a sentence saying that the remaining subpages are processed in the
	 * background, if a job is still running.
	 *
	 * @param array<string,mixed> $change A change from Change_Log.
	 * @return string[] Escaped HTML.
	 */
	private function rest_sentences( array $change ): array {
		$root = $this->running_root( $change );
		if ( null === $root ) {
			return [];
		}
		return [
			Settings::POLICY_TRASH_CHILDREN === $root['policy']
				? /* translators: "The rest" are the subpages not yet moved to the Trash. */
				esc_html__( 'The rest are still going to the Trash in the background.', 'kiln-hierarchy-guard' )
				: /* translators: "The rest" are the subpages not yet moved. */
				esc_html__( 'The rest are still moving in the background.', 'kiln-hierarchy-guard' ),
		];
	}

	/**
	 * Returns the first root page of a change whose job is still running. Failed
	 * jobs are left out; the progress notice reports them.
	 *
	 * @param array<string,mixed> $change A change from Change_Log.
	 * @return array<string,mixed>|null
	 */
	public function running_root( array $change ): ?array {
		foreach ( (array) $change['roots'] as $root ) {
			if ( empty( $root['failed'] ) && null !== $this->telling_job( $change, $root ) ) {
				return $root;
			}
		}
		return null;
	}

	/**
	 * Returns the sentences for a trash.
	 *
	 * @param array<string,int>                    $counts Total counts.
	 * @param array<string,mixed>|null             $single The only root page, or null for several.
	 * @param array<int,array<string,mixed>>       $roots  All root pages.
	 * @param bool                                 $alone  Whether core's message is about the single root page only.
	 * @return string[] Escaped HTML.
	 */
	private static function trash_sentences( array $counts, ?array $single, array $roots, bool $alone ): array {
		$out = $counts['moved'] > 0 ? [ self::moved_sentence( $counts['moved'], $single ) ] : [];

		if ( $counts['trashed'] > 0 ) {
			/* translators: %s: number of subpages. */
			$out[] = esc_html( sprintf( _n( '%s subpage moved to the Trash too.', '%s subpages moved to the Trash too.', $counts['trashed'], 'kiln-hierarchy-guard' ), number_format_i18n( $counts['trashed'] ) ) );
		}

		$out = array_merge( $out, self::stayed_sentences( $roots, $alone ) );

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
	 * Returns the sentences for subpages that stayed where they are, without those
	 * that the user can't change. The front page, posts page and privacy policy page
	 * are named, and pages with a changed URL come last. The sentence about old URLs
	 * that aren't recorded is left out in Settings::MODE_WARN.
	 *
	 * @param array<int,array<string,mixed>> $roots All root pages.
	 * @param bool                           $alone Whether core's message is about the single root page only.
	 * @return string[] Escaped HTML.
	 */
	private static function stayed_sentences( array $roots, bool $alone ): array {
		$named     = [];
		$counts    = [
			'same'    => 0,
			'changed' => 0,
		];
		$no_record = 0;
		foreach ( $roots as $root ) {
			$left  = Special_Pages::left( $root );
			$keep  = Settings::POLICY_KEEP === $root['policy'];
			$rest  = max( 0, $root['counts']['kept'] - $root['counts']['denied'] - count( $left ) );
			$urls  = $root['new_urls'] && ( $keep || [] === $left ) ? 'changed' : 'same';
			$named = array_merge( $named, $left );

			$counts[ $urls ] += $rest;
			$no_record       += $keep ? self::changed_urls( 'changed' === $urls ? $rest : 0, $left ) : 0;
		}
		$its = $alone && [] === $named && ( $roots[0]['new_urls'] || Settings::POLICY_KEEP === $roots[0]['policy'] );

		return array_merge(
			$counts['same'] > 0 ? [ self::same_sentence( $counts['same'], $its ) ] : [],
			self::named_sentences( array_filter( $named, static fn( bool $changed ): bool => ! $changed ) ),
			$counts['changed'] > 0 ? [ self::changed_sentence( $counts['changed'], $its ) ] : [],
			self::named_sentences( array_filter( $named ) ),
			$no_record > 0 && ! Settings::only_warns() ? [ self::no_record_sentence( $no_record ) ] : []
		);
	}

	/**
	 * Returns the number of changed URLs, to choose between singular and plural. The
	 * front page counts as two, because its sentence is about all its subpages.
	 *
	 * @param int                $rest Number of other subpages with a changed URL.
	 * @param array<string,bool> $left Result of Special_Pages::left().
	 * @return int
	 */
	private static function changed_urls( int $rest, array $left ): int {
		return $rest + count( array_filter( $left ) ) + ( $left[ Special_Pages::FRONT ] ?? false ? 1 : 0 );
	}

	/**
	 * Returns the sentence for subpages that stayed where they are.
	 *
	 * @param int  $count Number of subpages.
	 * @param bool $its   Whether they are all the subpages of the page in core's message.
	 * @return string Escaped HTML.
	 */
	private static function same_sentence( int $count, bool $its ): string {
		$text = $its
			? /* translators: %s: number of subpages; "Its" is the trashed page's. */
			_n( 'Its %s subpage stayed where it is.', 'Its %s subpages stayed where they are.', $count, 'kiln-hierarchy-guard' )
			: /* translators: %s: number of subpages. */
			_n( '%s subpage stayed where it is.', '%s subpages stayed where they are.', $count, 'kiln-hierarchy-guard' );
		return esc_html( sprintf( $text, number_format_i18n( $count ) ) );
	}

	/**
	 * Returns the sentence for subpages that stayed where they are and got a new
	 * URL.
	 *
	 * @param int  $count Number of subpages.
	 * @param bool $its   Whether they are all the subpages of the page in core's message.
	 * @return string Escaped HTML.
	 */
	private static function changed_sentence( int $count, bool $its ): string {
		$text = $its
			? /* translators: %s: number of subpages; "Its" is the trashed page's. */
			_n( 'Its %s subpage stayed where it is, but its URL changed.', 'Its %s subpages stayed where they are, but their URLs changed.', $count, 'kiln-hierarchy-guard' )
			: /* translators: %s: number of subpages. */
			_n( '%s subpage stayed where it is, but its URL changed.', '%s subpages stayed where they are, but their URLs changed.', $count, 'kiln-hierarchy-guard' );
		return esc_html( sprintf( $text, number_format_i18n( $count ) ) );
	}

	/**
	 * Returns the sentence saying that old URLs aren't recorded.
	 *
	 * @param int $count Number of old URLs.
	 * @return string Escaped HTML.
	 */
	private static function no_record_sentence( int $count ): string {
		return 1 === $count
			? /* translators: "Its" is the subpage's whose URL changed. */
			esc_html__( 'Its old URL isn’t recorded.', 'kiln-hierarchy-guard' )
			: /* translators: "Their" are the subpages whose URLs changed. */
			esc_html__( 'Their old URLs aren’t recorded.', 'kiln-hierarchy-guard' );
	}

	/**
	 * Returns the sentences naming the front page, posts page and privacy policy
	 * page that stayed where they are.
	 *
	 * @param array<string,bool> $left Pages from Special_Pages::left().
	 * @return string[] Escaped HTML.
	 */
	private static function named_sentences( array $left ): array {
		$out = [];
		if ( [ false, false ] === [ $left[ Special_Pages::FRONT ] ?? null, $left[ Special_Pages::POSTS ] ?? null ] ) {
			$out[] = esc_html__( 'The front page and the posts page stayed where they are.', 'kiln-hierarchy-guard' );
			unset( $left[ Special_Pages::FRONT ], $left[ Special_Pages::POSTS ] );
		}
		foreach ( $left as $name => $changed ) {
			$out[] = $changed ? self::named_changed( $name ) : self::named_same( $name );
		}
		return $out;
	}

	/**
	 * Returns the sentence naming a page that stayed where it is.
	 *
	 * @param string $name A Special_Pages constant.
	 * @return string Escaped HTML.
	 */
	private static function named_same( string $name ): string {
		return match ( $name ) {
			Special_Pages::FRONT   => esc_html__( 'The front page stayed where it is.', 'kiln-hierarchy-guard' ),
			Special_Pages::POSTS   => esc_html__( 'The posts page stayed where it is.', 'kiln-hierarchy-guard' ),
			Special_Pages::PRIVACY => esc_html__( 'The privacy policy page stayed where it is.', 'kiln-hierarchy-guard' ),
		};
	}

	/**
	 * Returns the sentence naming a page that stayed where it is while URLs changed.
	 *
	 * @param string $name A Special_Pages constant.
	 * @return string Escaped HTML.
	 */
	private static function named_changed( string $name ): string {
		return match ( $name ) {
			Special_Pages::FRONT   => esc_html__( 'The front page stayed where it is, but the URLs of its subpages changed.', 'kiln-hierarchy-guard' ),
			Special_Pages::POSTS   => esc_html__( 'The posts page stayed where it is, but its URL changed.', 'kiln-hierarchy-guard' ),
			Special_Pages::PRIVACY => esc_html__( 'The privacy policy page stayed where it is, but its URL changed.', 'kiln-hierarchy-guard' ),
		};
	}

	/**
	 * Returns the sentence saying where the subpages were moved.
	 *
	 * @param int                      $moved  Number of subpages moved.
	 * @param array<string,mixed>|null $single The only root page, or null for several.
	 * @return string Escaped HTML.
	 */
	private static function moved_sentence( int $moved, ?array $single ): string {
		$to = null !== $single ? (int) $single['to'] : -1;
		if ( 0 === $to ) {
			/* translators: %s: number of subpages. */
			return esc_html( sprintf( _n( '%s subpage is now a top-level page.', '%s subpages are now top-level pages.', $moved, 'kiln-hierarchy-guard' ), number_format_i18n( $moved ) ) );
		}
		if ( $to > 0 && Overview::readable( $to ) ) {
			/* translators: 1: number of subpages, 2: title of the page they now sit under. */
			return sprintf( esc_html( _n( '%1$s subpage moved up under “%2$s”.', '%1$s subpages moved up under “%2$s”.', $moved, 'kiln-hierarchy-guard' ) ), esc_html( number_format_i18n( $moved ) ), Overview::title_html( $to ) );
		}
		/* translators: %s: number of subpages. */
		return esc_html( sprintf( _n( '%s subpage moved up one level.', '%s subpages moved up one level.', $moved, 'kiln-hierarchy-guard' ), number_format_i18n( $moved ) ) );
	}

	/**
	 * Returns the sentences for a restore.
	 *
	 * @param array<string,int>        $counts Total counts.
	 * @param array<string,mixed>|null $single The only root page, or null for several.
	 * @param bool                     $alone  Whether core's message is about the single root page only.
	 * @return string[] Escaped HTML.
	 */
	private static function restore_sentences( array $counts, ?array $single, bool $alone ): array {
		$out = [];

		if ( $counts['moved'] > 0 ) {
			if ( null !== $single ) {
				/* translators: 1: number of subpages, 2: title of the restored page. */
				$out[] = sprintf( esc_html( _n( '%1$s subpage moved back under “%2$s”.', '%1$s subpages moved back under “%2$s”.', $counts['moved'], 'kiln-hierarchy-guard' ) ), esc_html( number_format_i18n( $counts['moved'] ) ), Overview::title_html( (int) $single['root'] ) );
			} else {
				/* translators: %s: number of subpages. */
				$out[] = esc_html( sprintf( _n( '%s subpage moved back under its parent.', '%s subpages moved back under their parents.', $counts['moved'], 'kiln-hierarchy-guard' ), number_format_i18n( $counts['moved'] ) ) );
			}
		}

		if ( $counts['restored'] > 0 ) {
			$out[] = $alone
				? /* translators: %s: number of subpages; "it" is the restored page. */
				esc_html( sprintf( _n( '%s subpage was restored with it.', '%s subpages were restored with it.', $counts['restored'], 'kiln-hierarchy-guard' ), number_format_i18n( $counts['restored'] ) ) )
				: /* translators: %s: number of subpages. */
				esc_html( sprintf( _n( '%s subpage was restored too.', '%s subpages were restored too.', $counts['restored'], 'kiln-hierarchy-guard' ), number_format_i18n( $counts['restored'] ) ) );
		}

		if ( $counts['left'] > 0 ) {
			/* translators: %s: number of subpages. */
			$out[] = esc_html( sprintf( _n( '%s subpage couldn’t be restored and stayed where it is.', '%s subpages couldn’t be restored and stayed where they are.', $counts['left'], 'kiln-hierarchy-guard' ), number_format_i18n( $counts['left'] ) ) );
		}

		if ( $counts['renamed'] > 0 ) {
			/* translators: %s: number of subpages. */
			$out[] = esc_html( sprintf( _n( '%s subpage couldn’t get its old URL back.', '%s subpages couldn’t get their old URLs back.', $counts['renamed'], 'kiln-hierarchy-guard' ), number_format_i18n( $counts['renamed'] ) ) );
		}

		// Core's Restore link sets the page to draft; Undo restores its previous status.
		if ( $alone && $counts['moved'] + $counts['restored'] > 0 && 'draft' === get_post_status( (int) $single['root'] ) ) {
			$out[] = self::draft_sentence( 1 );
		}

		return $out;
	}

	/**
	 * Returns the sentence saying that the restored pages are drafts.
	 *
	 * @param int $count Number of restored pages.
	 * @return string Escaped HTML.
	 */
	private static function draft_sentence( int $count ): string {
		return 1 === $count
			? /* translators: "It" is the page just restored from the Trash. */
			esc_html__( 'It’s a draft now, so visitors can’t see it until you publish it.', 'kiln-hierarchy-guard' )
			: /* translators: "They" are the pages just restored from the Trash. */
			esc_html__( 'They’re drafts now, so visitors can’t see them until you publish them.', 'kiln-hierarchy-guard' );
	}
}
