<?php
/**
 * Hierarchy summary of a page, for the editor panel and the meta box.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard;

use Error;
use KilnHierarchyGuard\Admin\List_Table;
use KilnHierarchyGuard\Redirects\Providers;
use KilnHierarchyGuard\Redirects\Server;
use KilnHierarchyGuard\Trash\Change_Log;
use KilnHierarchyGuard\Trash\Special_Pages;
use KilnHierarchyGuard\Trash\Trash_Handler;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the summary of a post's ancestors, subpages and trash outcome. All
 * counts stop at the count cap.
 */
final class Overview {

	public const CHILDREN_PER_PAGE     = 10;
	public const MAX_CHILDREN_PER_PAGE = 50;

	/**
	 * Redirect plugin detection.
	 *
	 * @var Providers
	 */
	private Providers $providers;

	/**
	 * Change log.
	 *
	 * @var Change_Log
	 */
	private Change_Log $log;

	/**
	 * Constructor.
	 *
	 * @param Providers  $providers Redirect plugin detection.
	 * @param Change_Log $log       Change log.
	 */
	public function __construct( Providers $providers, Change_Log $log ) {
		$this->providers = $providers;
		$this->log       = $log;
	}

	/**
	 * Returns the summary of a post.
	 *
	 * @param WP_Post $post          Post.
	 * @param int     $children_page Page of children, from 1.
	 * @param int     $per_page      Children per page, at most MAX_CHILDREN_PER_PAGE.
	 * @return array<string,mixed>
	 */
	public function describe( WP_Post $post, int $children_page = 1, int $per_page = self::CHILDREN_PER_PAGE ): array {
		$id       = (int) $post->ID;
		$type     = (string) $post->post_type;
		$cap      = Subtree::count_cap();
		$subpages = $this->subpages( $post, $children_page, $per_page );

		$descendants = self::descendants( $id, $type, $cap, $subpages['children_total'] );
		$outcome     = $subpages['children_total'] > 0 ? Trash_Handler::effective_policy( Trash_Handler::policy_for( $post ), $descendants )['policy'] : null;
		$provider    = $this->providers->detect();
		$all         = [
			'count'  => min( $descendants, $cap ),
			'capped' => $descendants > $cap,
		];

		return [
			'id'            => $id,
			'status'        => (string) $post->post_status,
			// Whether changing the slug or parent changes the page's public URL.
			'urls_change'   => Paths::is_recordable( $post ),
			// Whether it changes only the URLs of pages below it.
			'subpages_only' => $subpages['children_total'] > 0 && Subpage_Urls::only_these_change( $post ),
			// Whether the page is the front page or above it, one of the Contract::FRONT_ constants or an empty string.
			'front'         => Special_Pages::front_from( $id, Special_Pages::front_path() ),
			'ancestors'     => $this->ancestors( $post ),
		] + $subpages + [
			'descendants'   => $all,
			// Whether there are more subpages than the ones listed here.
			'show_all'      => $all['capped'] || $all['count'] > count( $subpages['children'] ),
			'latest_change' => $this->latest_change( $id ),
			'redirects'     => [
				// Whether redirects are served for the post type.
				'served'   => Server::serves( $type ),
				// Whether old URLs are recorded.
				'recorded' => ! Settings::only_warns(),
				'provider' => Providers::described( $provider ),
			],
			// One of Settings::POLICIES, or null without subpages.
			'trash_outcome' => $outcome,
			'trash_note'    => null !== $outcome ? self::trash_note( $outcome, $subpages, $all, $post ) : '',
			'list_url'      => List_Table::filter_url( $type, $id ),
		];
	}

	/**
	 * Counts a post's descendants. A failed read returns the number of children.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $post_type Post type name.
	 * @param int    $cap       Stop counting past this number.
	 * @param int    $children  Number of children.
	 * @return int The count, or $cap + 1 when there are more.
	 */
	private static function descendants( int $post_id, string $post_type, int $cap, int $children ): int {
		try {
			return $children > 0 ? Subtree::count_live_descendants( $post_id, $post_type, $cap ) : 0;
		} catch ( Read_Failed ) {
			return $children;
		}
	}

	/**
	 * Returns a sentence describing what happens to the subpages when the page is
	 * trashed.
	 *
	 * @param string                                                  $outcome  One of Settings::POLICIES.
	 * @param array{children_total:int,children_capped:bool}          $subpages Direct subpage count.
	 * @param array{count:int,capped:bool}                            $all      Count of subpages at all levels.
	 * @param WP_Post                                                 $post     The page.
	 * @return string
	 */
	private static function trash_note( string $outcome, array $subpages, array $all, WP_Post $post ): string {
		$children = (int) $subpages['children_total'];
		$direct   = Subtree::format_count( $children, (bool) $subpages['children_capped'] );
		return match ( $outcome ) {
			Settings::POLICY_TRASH_CHILDREN => self::trashed_note( $all, $post ),
			Settings::POLICY_KEEP           => self::kept_note( $children, $direct, $post ),
			Settings::POLICY_REPARENT       => self::reparent_note( $children, $direct, $post ),
		};
	}

	/**
	 * Returns the note for a page whose subpages are trashed with it. The front page,
	 * posts page, privacy policy page and the pages below them stay.
	 *
	 * @param array{count:int,capped:bool} $all  Count of subpages at all levels.
	 * @param WP_Post                      $post The page.
	 * @return string
	 */
	private static function trashed_note( array $all, WP_Post $post ): string {
		$staying = Special_Pages::staying( [ (int) $post->ID ], [] );
		$count   = $all['count'];
		if ( [] !== $staying ) {
			$count = Database_Read::twice( static fn(): int => min( $count, Subtree::count_live_below( [ (int) $post->ID ], [], (string) $post->post_type, Subtree::count_cap(), $staying ) ), $count );
		}
		return implode(
			' ',
			array_filter(
				[
					/* translators: %s: number of subpages at every level. */
					$count > 0 ? sprintf( _n( 'Trashing this page moves its %s subpage to the Trash too.', 'Trashing this page moves its %s subpages to the Trash too.', $count, 'kiln-hierarchy-guard' ), Subtree::format_count( $count, $all['capped'] ) ) : '',
					[] !== $staying ? __( 'The front page, posts page and privacy policy page don’t go to the Trash with their parent.', 'kiln-hierarchy-guard' ) : '',
				]
			)
		);
	}

	/**
	 * Returns the note for a page whose direct subpages stay where they are. It
	 * says that their URLs change when at least one of them gets a new URL. The
	 * front page keeps its URL when it is one of them, and when it is the only one,
	 * the URLs of its own subpages change.
	 *
	 * @param int     $children Number of direct subpages.
	 * @param string  $direct   The number, formatted.
	 * @param WP_Post $post     The page.
	 * @return string
	 */
	private static function kept_note( int $children, string $direct, WP_Post $post ): string {
		if ( Trash_Handler::would_change_urls_below_front_page( $post ) ) {
			return __( 'Trashing this page leaves the front page, its only subpage, where it is, but changes the URLs of the front page’s subpages.', 'kiln-hierarchy-guard' );
		}
		if ( ! Trash_Handler::would_change_urls( $post ) ) {
			/* translators: %s: number of direct subpages. */
			return sprintf( _n( 'Trashing this page leaves its %s subpage where it is.', 'Trashing this page leaves its %s subpages where they are.', $children, 'kiln-hierarchy-guard' ), $direct );
		}
		/* translators: %s: number of direct subpages. */
		$note = sprintf( _n( 'Trashing this page leaves its %s subpage where it is, but changes its URL.', 'Trashing this page leaves its %s subpages where they are, but changes their URLs.', $children, 'kiln-hierarchy-guard' ), $direct );
		return self::is_above_front_page( $post ) ? $note . ' ' . __( 'The front page’s URL stays the same.', 'kiln-hierarchy-guard' ) : $note;
	}

	/**
	 * Checks whether the front page is a direct subpage of a page and keeps its URL.
	 *
	 * @param WP_Post $post The page.
	 * @return bool
	 */
	private static function is_above_front_page( WP_Post $post ): bool {
		$front = Special_Pages::fixed_front_page();
		return $front > 0 && (int) wp_get_post_parent_id( $front ) === (int) $post->ID;
	}

	/**
	 * Returns the note for a page whose direct subpages move, or an empty string
	 * when the page they move under can't be read.
	 *
	 * @param int     $children Number of direct subpages.
	 * @param string  $direct   The number, formatted.
	 * @param WP_Post $post     The page.
	 * @return string
	 */
	private static function reparent_note( int $children, string $direct, WP_Post $post ): string {
		try {
			$to = Trash_Handler::moves_under( $post );
		} catch ( Read_Failed ) {
			return '';
		}
		return Trash_Handler::trash_is_off() ? self::deleted_note( $children, $direct, $to ) : self::moved_note( $children, $direct, $to, $post );
	}

	/**
	 * Returns the note for a site with the Trash turned off, where deleting a page
	 * moves its subpages.
	 *
	 * @param int    $children Number of direct subpages.
	 * @param string $direct   The number, formatted.
	 * @param int    $to       ID of the page they move under, or 0.
	 * @return string
	 */
	private static function deleted_note( int $children, string $direct, int $to ): string {
		if ( $to > 0 ) {
			/* translators: 1: number of direct subpages, 2: title of the page they would move under. */
			return sprintf( _n( 'Deleting this page permanently moves its %1$s subpage under “%2$s”.', 'Deleting this page permanently moves its %1$s subpages under “%2$s”.', $children, 'kiln-hierarchy-guard' ), $direct, self::ref( $to )['title'] );
		}
		/* translators: %s: number of direct subpages. */
		return sprintf( _n( 'Deleting this page permanently makes its %s subpage a top-level page.', 'Deleting this page permanently makes its %s subpages top-level pages.', $children, 'kiln-hierarchy-guard' ), $direct );
	}

	/**
	 * Returns the note for a page whose direct subpages move when it is trashed. It
	 * says that their URLs change, unless none is published, one is the front page or
	 * the page has no slug.
	 *
	 * @param int     $children Number of direct subpages.
	 * @param string  $direct   The number, formatted.
	 * @param int     $to       ID of the page they move under, or 0.
	 * @param WP_Post $post     The page.
	 * @return string
	 */
	private static function moved_note( int $children, string $direct, int $to, WP_Post $post ): string {
		$changes = '' !== $post->post_name && Trash_Handler::would_change_urls( $post ) && ! self::is_above_front_page( $post );
		if ( $to > 0 ) {
			$text = $changes
				? /* translators: 1: number of direct subpages, 2: title of the page they would move under. */
				_n( 'Trashing this page moves its %1$s subpage under “%2$s” and changes its URL.', 'Trashing this page moves its %1$s subpages under “%2$s” and changes their URLs.', $children, 'kiln-hierarchy-guard' )
				: /* translators: 1: number of direct subpages, 2: title of the page they would move under. */
				_n( 'Trashing this page moves its %1$s subpage under “%2$s”.', 'Trashing this page moves its %1$s subpages under “%2$s”.', $children, 'kiln-hierarchy-guard' );
			return sprintf( $text, $direct, self::ref( $to )['title'] );
		}
		$text = $changes
			? /* translators: %s: number of direct subpages. */
			_n( 'Trashing this page makes its %s subpage a top-level page and changes its URL.', 'Trashing this page makes its %s subpages top-level pages and changes their URLs.', $children, 'kiln-hierarchy-guard' )
			: /* translators: %s: number of direct subpages. */
			_n( 'Trashing this page makes its %s subpage a top-level page.', 'Trashing this page makes its %s subpages top-level pages.', $children, 'kiln-hierarchy-guard' );
		return sprintf( $text, $direct );
	}

	/**
	 * Returns one page of a post's subpages with their total count.
	 *
	 * @param WP_Post $post          Post.
	 * @param int     $children_page Page of children, from 1.
	 * @param int     $per_page      Children per page, at most MAX_CHILDREN_PER_PAGE.
	 * @return array{id:int,child_of:string,texts:array<string,string>,children:array<int,array<string,mixed>>,children_total:int,children_capped:bool,has_more:bool}
	 */
	public function subpages( WP_Post $post, int $children_page = 1, int $per_page = self::CHILDREN_PER_PAGE ): array {
		$id            = (int) $post->ID;
		$type          = (string) $post->post_type;
		$cap           = Subtree::count_cap();
		$children_page = max( 1, $children_page );
		$per_page      = max( 1, min( self::MAX_CHILDREN_PER_PAGE, $per_page ) );
		$total         = Subtree::count_live_children( $id, $type, $cap + 1 );

		Core_Texts::load();
		return [
			'id'              => $id,
			'child_of'        => self::child_of( $post ),
			'texts'           => Core_Texts::row(),
			'children'        => $this->children( $id, $type, $children_page, $per_page, $total > $cap ? null : $total ),
			'children_total'  => min( $total, $cap ),
			'children_capped' => $total > $cap,
			'has_more'        => $children_page * $per_page < min( $total, $cap ),
		];
	}

	/**
	 * Returns the ID of the current user's latest change if it is a save of this
	 * post. Returns null in Settings::MODE_WARN.
	 *
	 * @param int $post_id Post ID.
	 * @return string|null
	 */
	private function latest_change( int $post_id ): ?string {
		$change = Settings::only_warns() ? null : $this->log->latest( get_current_user_id() );
		if ( null === $change || Change_Log::ACTION_SAVE !== $change['action'] || ! isset( $change['roots'][ $post_id ] ) ) {
			return null;
		}
		return (string) $change['id'];
	}

	/**
	 * Returns a post's title as plain text, without the "Private:" or "Protected:"
	 * prefix. An empty title becomes "(no title)".
	 *
	 * @param int  $post_id Post ID.
	 * @param bool $strip   Whether to strip markup from the title.
	 * @return string
	 */
	public static function title( int $post_id, bool $strip = true ): string {
		return self::named( self::filtered_title( $post_id ), $strip );
	}

	/**
	 * Returns a post's title escaped for HTML.
	 *
	 * @param int $post_id Post ID.
	 * @return string HTML.
	 */
	public static function title_html( int $post_id ): string {
		return self::name_html( self::title( $post_id ) );
	}

	/**
	 * Escapes a plain-text page name for HTML text or an attribute. Unlike
	 * esc_html(), it also encodes existing entities, so "&times;" is displayed as
	 * typed.
	 *
	 * @param string $name Page name as plain text.
	 * @return string HTML.
	 */
	public static function name_html( string $name ): string {
		return htmlspecialchars( $name, ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Returns the filtered title without the "Private:" or "Protected:" prefix.
	 *
	 * @param int $post_id Post ID.
	 * @return string HTML.
	 */
	private static function filtered_title( int $post_id ): string {
		$plain = static fn(): string => '%s';
		add_filter( 'private_title_format', $plain );
		add_filter( 'protected_title_format', $plain );
		$raw = get_the_title( $post_id );
		remove_filter( 'private_title_format', $plain );
		remove_filter( 'protected_title_format', $plain );
		return $raw;
	}

	/**
	 * Converts a filtered title to plain text.
	 *
	 * @param string $raw   Title from filtered_title().
	 * @param bool   $strip Whether to strip markup.
	 * @return string
	 */
	private static function named( string $raw, bool $strip ): string {
		$title = html_entity_decode( $raw, ENT_QUOTES, 'UTF-8' );
		$title = $strip ? wp_strip_all_tags( $title ) : $title;
		// Tests the raw title, like _draft_or_post_title().
		return empty( $raw ) || '' === $title ? Core_Texts::untitled() : $title;
	}

	/**
	 * Returns the parent title used in a subpage row's "Child of" text, matching
	 * core's list table.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	public static function child_of( WP_Post $post ): string {
		// Core's list table escapes titles with this filter.
		$added = false === has_filter( 'the_title', 'esc_html' ) && add_filter( 'the_title', 'esc_html' );
		try {
			/** This filter is documented in wp-includes/post-template.php */
			$title = (string) apply_filters( 'the_title', (string) $post->post_title, (int) $post->ID ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's own filter.
		} finally {
			// Remove the filter even when another callback throws.
			if ( $added ) {
				remove_filter( 'the_title', 'esc_html' );
			}
		}
		return html_entity_decode( wp_strip_all_tags( $title ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Returns a post's ID, title and edit link. The title is hidden when the user
	 * can't read the post, and posts in the Trash have no edit link.
	 *
	 * @param int $post_id Post ID.
	 * @return array{id:int,title:string,edit_link:string|null}
	 */
	public static function ref( int $post_id ): array {
		return [
			'id'        => $post_id,
			'title'     => self::readable( $post_id ) ? self::title( $post_id ) : self::private_label(),
			'edit_link' => 'trash' !== get_post_status( $post_id ) ? self::edit_link( $post_id ) : null,
		];
	}

	/**
	 * Checks whether the current user can read a post.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function readable( int $post_id ): bool {
		return current_user_can( 'read_post', $post_id );
	}

	/**
	 * Returns the label shown instead of the title of a post the user can't read.
	 *
	 * @return string
	 */
	public static function private_label(): string {
		return _x( '(private)', 'title of a page the user can’t read', 'kiln-hierarchy-guard' );
	}

	/**
	 * Returns a post's unescaped edit link, or null when the user can't edit it.
	 *
	 * @param int $post_id Post ID.
	 * @return string|null
	 */
	private static function edit_link( int $post_id ): ?string {
		$link = get_edit_post_link( $post_id, 'raw' );
		return is_string( $link ) && '' !== $link ? $link : null;
	}

	/**
	 * Decodes HTML entities in a text.
	 *
	 * @param string $html Text with entities.
	 * @return string
	 */
	private static function text( string $html ): string {
		return html_entity_decode( $html, ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Returns a post's ancestors, top level first.
	 *
	 * @param WP_Post $post Post.
	 * @return array<int,array{id:int,title:string,edit_link:string|null}>
	 */
	private function ancestors( WP_Post $post ): array {
		$ids = array_reverse( array_map( 'intval', get_post_ancestors( $post ) ) );
		_prime_post_caches( $ids, false, false );

		$out = [];
		foreach ( $ids as $ancestor_id ) {
			$out[] = self::ref( $ancestor_id );
		}
		return $out;
	}

	/**
	 * Returns one page of the live children the current user can read, with the
	 * data for their list rows.
	 *
	 * @param int      $parent_id Parent post ID.
	 * @param string   $type      Post type name.
	 * @param int      $page      Page number, from 1.
	 * @param int      $per_page  Children per page.
	 * @param int|null $total     Number of live children, or null when above the count cap.
	 * @return array<int,array<string,mixed>>
	 */
	private function children( int $parent_id, string $type, int $page, int $per_page, ?int $total ): array {
		$cap    = Subtree::count_cap();
		$offset = ( $page - 1 ) * $per_page;
		if ( $offset >= $cap ) {
			return [];
		}

		// Limited to the count cap, in menu order.
		$rows = array_slice( Subtree::ordered_children( [ $parent_id ], $type, $cap ), $offset, $per_page );
		$ids  = array_map( static fn( array $row ): int => (int) $row['ID'], $rows );
		// Prime meta and terms for the edit locks and row classes.
		_prime_post_caches( $ids, true, true );
		$counts  = Subtree::child_counts( $ids, $type, $cap + 1 );
		$posts   = array_filter( array_map( 'get_post', $ids ) );
		$holders = [];
		foreach ( $posts as $post ) {
			$holders[ (int) $post->ID ] = self::lock_holder( $post );
		}
		// Load all author and lock holder names in one query.
		$names   = self::user_names( array_merge( array_map( static fn( WP_Post $post ): int => (int) $post->post_author, $posts ), $holders ) );
		$pending = self::pending_comments( $ids, $type );
		// array_filter() keeps the keys, so positions still count the hidden children.
		$readable = array_filter( $posts, static fn( WP_Post $post ): bool => self::readable( (int) $post->ID ) );

		$out   = [];
		$front = Special_Pages::front_path();
		// Whether a new slug or parent changes only the URLs of pages below the child.
		$only_below = Subpage_Urls::of( array_filter( $readable, static fn( WP_Post $post ): bool => ( $counts[ (int) $post->ID ] ?? 0 ) > 0 ) );
		foreach ( $readable as $index => $child ) {
			$out[] = self::child_row( $child, $counts[ (int) $child->ID ] ?? 0, null !== $total ? $offset + $index + 1 : null, $total, $holders[ (int) $child->ID ], $names, self::states( $child ), $front, $only_below[ (int) $child->ID ] ?? false ) + [ 'comments' => self::comments( $child, $pending ) ];
		}
		return $out;
	}

	/**
	 * Returns the number of pending comments of each post.
	 *
	 * @param int[]  $ids  Post IDs.
	 * @param string $type Post type name.
	 * @return array<int,int> Counts keyed by post ID. Empty when the post type has no comments.
	 */
	private static function pending_comments( array $ids, string $type ): array {
		if ( [] === $ids || ! post_type_supports( $type, 'comments' ) ) {
			return [];
		}
		// get_pending_comments_num() isn't loaded in REST requests.
		require_once ABSPATH . 'wp-admin/includes/comment.php';
		return get_pending_comments_num( $ids );
	}

	/**
	 * Returns the comment counts of a post for its Comments column. As in core,
	 * a user who can't edit a password-protected post doesn't see them.
	 *
	 * @param WP_Post        $child   The child post.
	 * @param array<int,int> $pending Result of pending_comments().
	 * @return array{approved:int,pending:int,approved_text:string,pending_text:string}|null
	 */
	private static function comments( WP_Post $child, array $pending ): ?array {
		$id = (int) $child->ID;
		if ( post_password_required( $child ) && ! current_user_can( 'edit_post', $id ) ) {
			return null;
		}
		$counts = [
			'approved' => (int) get_comments_number( $child ),
			'pending'  => $pending[ $id ] ?? 0,
		];
		return $counts + Core_Texts::comments( $counts['approved'], $counts['pending'] );
	}

	/**
	 * Returns a child's post states as plain text. When a display_post_states
	 * callback fails, only WordPress's own states are returned: the callback may
	 * call wp-admin functions that REST requests don't load.
	 *
	 * @param WP_Post $child Child.
	 * @return string[]
	 */
	private static function states( WP_Post $child ): array {
		// get_post_states() isn't loaded in REST requests.
		require_once ABSPATH . 'wp-admin/includes/template.php';
		$own  = [];
		$keep = static function ( $states ) use ( &$own ) {
			$own = $states;
			return $states;
		};
		add_filter( 'display_post_states', $keep, PHP_INT_MIN );
		try {
			$states = get_post_states( $child );
		} catch ( Error ) {
			$states = $own;
		} finally {
			remove_filter( 'display_post_states', $keep, PHP_INT_MIN );
		}
		return array_values( array_map( static fn( $state ): string => self::text( wp_strip_all_tags( (string) $state ) ), (array) $states ) );
	}

	/**
	 * Returns the data for one child's row in the Tree view.
	 *
	 * @param WP_Post           $child         The child post.
	 * @param int               $count         Number of live children, up to the cap plus one.
	 * @param int|null          $position      Position among its siblings, or null above the cap.
	 * @param int|null          $setsize       Number of siblings, or null above the cap.
	 * @param int               $holder        ID of the user editing it, or 0.
	 * @param array<int,string> $names         Display names keyed by user ID.
	 * @param string[]          $states        Post states as plain text.
	 * @param int[]             $front         Result of Special_Pages::front_path().
	 * @param bool              $subpages_only Result of Subpage_Urls::of().
	 * @return array<string,mixed>
	 */
	private static function child_row( WP_Post $child, int $count, ?int $position, ?int $setsize, int $holder, array $names, array $states, array $front, bool $subpages_only ): array {
		$child_id = (int) $child->ID;
		$status   = (string) $child->post_status;
		$object   = get_post_status_object( $status );
		$cap      = Subtree::count_cap();
		$raw      = self::filtered_title( $child_id );
		return [
			'id'              => $child_id,
			'title'           => self::named( $raw, false ),
			// Title without markup, for the Hierarchy cell.
			'plain_title'     => self::named( $raw, true ),
			// Core labels untitled posts differently for screen readers.
			'untitled'        => empty( $child->post_title ),
			'edit_link'       => self::edit_link( $child_id ),
			'status'          => $status,
			'status_label'    => null !== $object ? (string) $object->label : $status,
			'urls_change'     => Paths::is_recordable( $child ),
			'subpages_only'   => $subpages_only,
			'front'           => Special_Pages::front_from( $child_id, $front ),
			// The policy selected by default in the trash dialog.
			'policy'          => Trash_Handler::policy_for( $child ),
			'position'        => $position,
			'setsize'         => $setsize,
			'classes'         => self::row_classes( $child ),
			'children_count'  => min( $count, $cap ),
			'children_capped' => $count > $cap,
			// get_the_author_meta() would return the loop's author for an author ID of 0.
			'author'          => $names[ (int) $child->post_author ] ?? '',
			'author_id'       => (int) $child->post_author,
			'states'          => $states,
			'locked_by'       => $names[ $holder ] ?? null,
			'date'            => Core_Texts::date( $child ),
			'view_link'       => self::view_link( $child ),
			'trash_link'      => self::trash_link( $child ),
		];
	}

	/**
	 * Returns the View link for a public post, or for a private post of a viewable
	 * type.
	 *
	 * @param WP_Post $child The child post.
	 * @return string|null
	 */
	private static function view_link( WP_Post $child ): ?string {
		$viewable = is_post_publicly_viewable( $child ) || ( 'private' === $child->post_status && is_post_type_viewable( (string) $child->post_type ) );
		return $viewable ? (string) get_permalink( $child ) : null;
	}

	/**
	 * Returns display names keyed by user ID, using one query for all users.
	 *
	 * @param int[] $ids User IDs; 0 is ignored.
	 * @return array<int,string>
	 */
	private static function user_names( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( [] === $ids ) {
			return [];
		}
		$users = get_users(
			[
				'include' => $ids,
				// Include users from every site of the network.
				'blog_id' => 0,
				'fields'  => [ 'ID', 'display_name' ],
			]
		);
		$names = [];
		foreach ( $users as $user ) {
			$names[ (int) $user->ID ] = self::text( (string) $user->display_name );
		}
		return $names;
	}

	/**
	 * Returns the ID of the user editing a post, or 0. Matches wp_check_post_lock()
	 * but doesn't load the user.
	 *
	 * @param WP_Post $post Post.
	 * @return int User ID, or 0.
	 */
	private static function lock_holder( WP_Post $post ): int {
		$id = (int) $post->ID;
		if ( 'trash' === $post->post_status || ! current_user_can( 'edit_post', $id ) ) {
			return 0;
		}
		$lock = explode( ':', (string) get_post_meta( $id, '_edit_lock', true ) );
		$time = (int) $lock[0];
		// Older locks have no user ID.
		$user = isset( $lock[1] ) ? (int) $lock[1] : (int) get_post_meta( $id, '_edit_last', true );
		/** This filter is documented in wp-admin/includes/ajax-actions.php */
		$window = (int) apply_filters( 'wp_check_post_lock_window', 150 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's own filter.
		return $time > time() - $window && get_current_user_id() !== $user ? $user : 0;
	}

	/**
	 * Returns the CSS classes of a post's row in core's list table, without the
	 * level class. The post_class filters are skipped because themes write them for
	 * the front end.
	 *
	 * @param WP_Post $post Post.
	 * @return string[]
	 */
	public static function row_classes( WP_Post $post ): array {
		$id      = (int) $post->ID;
		$type    = (string) $post->post_type;
		$classes = [
			'iedit',
			'author-' . ( get_current_user_id() === (int) $post->post_author ? 'self' : 'other' ),
			'post-' . $id,
			'type-' . $type,
			'status-' . $post->post_status,
		];
		if ( post_type_supports( $type, 'post-formats' ) ) {
			$format    = get_post_format( $post );
			$classes[] = is_string( $format ) && '' !== $format ? 'format-' . sanitize_html_class( $format ) : 'format-standard';
		}
		$classes = array_merge( $classes, self::password_classes( $post ) );
		if ( is_sticky( $id ) ) {
			// wp-admin uses this class for sticky posts.
			$classes[] = 'status-sticky';
		}
		$classes[] = 'hentry';
		foreach ( get_taxonomies( [ 'public' => true ] ) as $taxonomy ) {
			if ( is_object_in_taxonomy( $type, $taxonomy ) ) {
				$classes = array_merge( $classes, self::term_classes( $post, $taxonomy ) );
			}
		}
		return array_values( array_unique( array_map( 'esc_attr', $classes ) ) );
	}

	/**
	 * Returns the row classes for the post's password and thumbnail.
	 *
	 * @param WP_Post $post Post.
	 * @return string[]
	 */
	private static function password_classes( WP_Post $post ): array {
		$locked  = post_password_required( $post );
		$classes = [];
		if ( $locked ) {
			$classes[] = 'post-password-required';
		} elseif ( '' !== (string) $post->post_password ) {
			$classes[] = 'post-password-protected';
		}
		if ( current_theme_supports( 'post-thumbnails' ) && has_post_thumbnail( $post ) && ! $locked ) {
			$classes[] = 'has-post-thumbnail';
		}
		return $classes;
	}

	/**
	 * Returns the row classes for the post's terms in a taxonomy.
	 *
	 * @param WP_Post $post     Post.
	 * @param string  $taxonomy Taxonomy.
	 * @return string[]
	 */
	private static function term_classes( WP_Post $post, string $taxonomy ): array {
		$terms   = get_the_terms( $post, $taxonomy );
		$classes = [];
		foreach ( is_array( $terms ) ? $terms : [] as $term ) {
			// Matches get_post_class(), which also skips the slug "0".
			if ( empty( $term->slug ) ) {
				continue;
			}
			$term_class = sanitize_html_class( $term->slug, (string) $term->term_id );
			if ( is_numeric( $term_class ) || '' === trim( $term_class, '-' ) ) {
				$term_class = (string) $term->term_id;
			}
			// Matches get_post_class(), which uses the prefix "tag" for post_tag.
			$classes[] = 'post_tag' === $taxonomy ? 'tag-' . $term_class : sanitize_html_class( $taxonomy . '-' . $term_class, $taxonomy . '-' . $term->term_id );
		}
		return $classes;
	}

	/**
	 * Returns the link that moves a post to the Trash, or null when the user can't
	 * trash it or the Trash is turned off.
	 *
	 * @param WP_Post $post Post.
	 * @return string|null
	 */
	public static function trash_link( WP_Post $post ): ?string {
		if ( Trash_Handler::trash_is_off() || 'trash' === $post->post_status ) {
			return null;
		}
		$link = get_delete_post_link( $post );
		// get_delete_post_link() returns an HTML-escaped URL.
		return is_string( $link ) && '' !== $link ? html_entity_decode( $link, ENT_QUOTES, 'UTF-8' ) : null;
	}
}
