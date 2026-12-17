<?php
/**
 * The recorded redirects, as the Redirects tab lists and edits them.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Redirects;

use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Read_Failed;
use KilnHierarchyGuard\Recent_Records;
use KilnHierarchyGuard\Root_List;
use KilnHierarchyGuard\Subtree;
use WP_Error;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One record per ledger entry: a post's _kiln_hierarchy_guard_path_{md5} row, or
 * one root-list entry. A listing reads the newest Subtree::count_cap() post
 * entries, which the ledger keeps a list of per type, and the root list,
 * which holds at most Root_List::CAP paths per type; it sorts and searches
 * those, and reads targets and statuses for one page of rows only. A
 * record's ID is its holder's post ID, 0 for the root list, then a dot and
 * its hash.
 */
final class Records {

	public const PER_PAGE = 20;

	public const STATUS_ACTIVE      = 'active';
	public const STATUS_IN_USE      = 'in_use';
	public const STATUS_UNPUBLISHED = 'unpublished';

	/**
	 * What the server refuses, as Server::refusal() names it.
	 */
	public const STATUS_TOO_DEEP = Server::REFUSAL_TOO_DEEP;
	public const STATUS_LOOP     = Server::REFUSAL_LOOP;
	public const STATUS_CHAINED  = Server::REFUSAL_CHAINED;
	public const STATUS_OFF      = Server::REFUSAL_OFF;
	public const STATUS_PLAIN    = Server::REFUSAL_PLAIN;

	/**
	 * Every status a row can have. Redirects_Table::status_label() words
	 * each one, with no default.
	 */
	public const STATUSES = [
		self::STATUS_ACTIVE,
		self::STATUS_IN_USE,
		self::STATUS_UNPUBLISHED,
		self::STATUS_TOO_DEEP,
		self::STATUS_LOOP,
		self::STATUS_CHAINED,
		self::STATUS_OFF,
		self::STATUS_PLAIN,
	];

	/**
	 * Why a save was refused, as the WP_Error's code. Its data says whether
	 * what was entered is at fault: ['invalid' => bool].
	 */
	public const ERROR_NOT_HTTP    = 'kiln_hierarchy_guard_not_http';
	public const ERROR_OWN_URL     = 'kiln_hierarchy_guard_own_url';
	public const ERROR_REDIRECTED  = 'kiln_hierarchy_guard_redirected';
	public const ERROR_SAME_PATH   = 'kiln_hierarchy_guard_same_path';
	public const ERROR_UNPUBLISHED = 'kiln_hierarchy_guard_unpublished';
	public const ERROR_NOT_SAVED   = 'kiln_hierarchy_guard_not_saved';

	/**
	 * How a delete went, as delete() says: the record was deleted; another
	 * plugin refused the delete, so it is still there; or it was gone
	 * already, deleted since it was found.
	 */
	public const DELETED = 'deleted';
	public const REFUSED = 'refused';
	public const GONE    = 'gone';

	/**
	 * Ledger.
	 *
	 * @var Ledger
	 */
	private Ledger $ledger;

	/**
	 * Constructor.
	 *
	 * @param Ledger $ledger Ledger.
	 */
	public function __construct( Ledger $ledger ) {
		$this->ledger = $ledger;
	}

	/**
	 * A record's ID: its holder, 0 for the root list, a dot, and the hash its key carries.
	 *
	 * @param int    $holder    Post that holds the record, 0 for the root list.
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return string
	 */
	public static function id( int $holder, string $post_type, string $path ): string {
		return $holder . '.' . Ledger::hash( $post_type, $path );
	}

	/**
	 * A record's old URL relative to the home URL, as people read it: such
	 * as `/about/team/`, or `/café/` for a path stored percent-encoded.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return string
	 */
	public static function old_url( string $post_type, string $path ): string {
		return rawurldecode( Paths::relative( Server::old_url( $post_type, $path ) ) );
	}

	/**
	 * One page of records sorted by old URL, how many match, the page shown,
	 * which is the last one when the page asked for is past it, and whether
	 * older post entries exist than the newest ones listed. A search also
	 * finds, by its hashed key, any entry at the exact old URL it names.
	 *
	 * @param string $post_type A supported type to list alone, or '' for every supported type.
	 * @param string $search    Text the old URL contains, or ''.
	 * @param int    $page      Page number, from 1.
	 * @return array{rows:array<int,array{id:string,holder:int,post_type:string,path:string,old:string,target:array{url:string,code:int}|null}>,total:int,page:int,capped:bool}
	 */
	public function page( string $post_type, string $search, int $page ): array {
		$types = Post_Types::supported();
		if ( '' !== $post_type ) {
			$types = in_array( $post_type, $types, true ) ? [ $post_type ] : [];
		}
		if ( [] === $types ) {
			return [
				'rows'   => [],
				'total'  => 0,
				'page'   => 1,
				'capped' => false,
			];
		}

		[ $rows, $capped ] = $this->window( $types );
		$rows             += $this->roots( $types );
		$search            = trim( $search );
		if ( '' !== $search ) {
			// A full URL is matched as the path the Old URL column shows; a URL or a path percent-encoded, decoded as that column is.
			$needle = rawurldecode( '' !== (string) wp_parse_url( $search, PHP_URL_HOST ) ? Paths::relative( $search ) : $search );
			$rows   = array_filter( $rows, static fn( array $row ): bool => false !== ( function_exists( 'mb_stripos' ) ? mb_stripos( $row['old'], $needle, 0, 'UTF-8' ) : stripos( $row['old'], $needle ) ) );
			// Any entry is found by its exact old URL, whether the newest list holds it or not.
			$rows += $this->exact( $types, $search );
		}

		uasort( $rows, [ self::class, 'compare' ] );
		$page  = min( max( 1, $page ), max( 1, (int) ceil( count( $rows ) / self::PER_PAGE ) ) );
		$slice = array_slice( array_values( $rows ), ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE );

		return [
			'rows'   => $this->with_targets( $slice ),
			'total'  => count( $rows ),
			'page'   => $page,
			'capped' => $capped,
		];
	}

	/**
	 * The record an ID names, with its override, while it exists and its type is supported.
	 *
	 * @param string $id Record ID.
	 * @return array{id:string,holder:int,post_type:string,path:string,old:string,target:array{url:string,code:int}|null}|null
	 */
	public function find( string $id ): ?array {
		global $wpdb;

		// One written form only: no leading zero, nothing after the hash.
		if ( 1 !== preg_match( '/^(0|[1-9]\d{0,19})\.([0-9a-f]{32})\z/', $id, $parts ) ) {
			return null;
		}
		$holder = (int) $parts[1];
		$hash   = $parts[2];

		if ( $holder > 0 ) {
			$post = get_post( $holder );
			if ( ! $post instanceof WP_Post || ! Post_Types::is_supported( (string) $post->post_type ) ) {
				return null;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Point lookup on the post_id index, one row, on an admin action.
			$path = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s LIMIT 1", $holder, Ledger::key_for_hash( $hash ) ) );
			$path = Paths::normalize( (string) $path );
			if ( '' === $path || Ledger::hash( (string) $post->post_type, $path ) !== $hash ) {
				return null;
			}
			return $this->with_targets( [ self::row( $holder, (string) $post->post_type, $path ) ] )[0];
		}

		foreach ( $this->roots( Post_Types::supported() ) as $row ) {
			if ( $row['id'] === $id ) {
				return $this->with_targets( [ $row ] )[0];
			}
		}
		return null;
	}

	/**
	 * Each row's status, from plain checks, the first that applies:
	 *
	 * - in use: a published post, page or attachment of any public type
	 *   that anyone can view is at the old URL, as url_to_postid() finds it,
	 *   so WordPress shows it and the server never runs. Other WordPress
	 *   URLs, such as archives or other plugins' rules, aren't checked;
	 * - unpublished: the page the record points to is not published, or its
	 *   holder is in the Trash, which the resolver passes over. A row whose
	 *   own holder is in the Trash reads so before anything else;
	 * - what the server refuses, Server::refusal(): too deep, loop and
	 *   chained whether built-in redirects are on or off and whatever the
	 *   permalinks, counting for a top-level root-list entry the segment of
	 *   the URLs under it; then off; then plain;
	 * - active: otherwise.
	 *
	 * The checks run for these rows only, one page at most: one lookup of
	 * the old URL each, and one resolve for a same-site URL target.
	 *
	 * @param array<int,array{id:string,holder:int,post_type:string,path:string,old:string,target:array{url:string,code:int}|null}> $rows Rows, one page at most.
	 * @return array<string,string> One of the STATUS_ constants by row ID.
	 */
	public function statuses( array $rows ): array {
		Batch_Resolver::prime_with_ancestors( array_values( array_filter( array_column( $rows, 'holder' ) ) ) );
		// One resolver for the page of rows, so its lookups are shared.
		$resolver = new Resolver( $this->ledger );

		$out = [];
		foreach ( $rows as $row ) {
			$out[ $row['id'] ] = self::status_of( $row, $resolver );
		}
		return $out;
	}

	/**
	 * One row's status: the first check of statuses() that applies, what the
	 * page's state says, then what the server refuses.
	 *
	 * @param array{id:string,holder:int,post_type:string,path:string,old:string,target:array{url:string,code:int}|null} $row      Row.
	 * @param Resolver                                                                                                   $resolver Resolver, shared by the page of rows.
	 * @return string One of the STATUS_ constants.
	 */
	private static function status_of( array $row, Resolver $resolver ): string {
		$holder = $row['holder'] > 0 ? get_post( $row['holder'] ) : null;
		$url    = null !== $row['target'] ? $row['target']['url'] : '';
		return self::page_reason( $row, $holder, $url ) ?? self::refusal_of( $row, $url, $resolver ) ?? self::STATUS_ACTIVE;
	}

	/**
	 * What the server refuses for a row, Server::refusal(). A top-level
	 * root-list entry serves only the URLs one segment under it. A lookup
	 * that failed while checking whether the row's URL target is another old
	 * URL reads, in this list only, as not: the server itself sends nothing
	 * on a lookup that failed.
	 *
	 * @param array{holder:int,post_type:string,path:string} $row      Row.
	 * @param string                                         $url      The URL target, or ''.
	 * @param Resolver                                       $resolver Resolver, shared by the page of rows.
	 * @return string|null One of Server's REFUSAL_ constants, or null.
	 */
	private static function refusal_of( array $row, string $url, Resolver $resolver ): ?string {
		$under = self::is_top_level( $row ) ? 1 : 0;
		try {
			return Server::refusal( $row['post_type'], $row['path'], $url, $under, $resolver );
		} catch ( Read_Failed ) {
			return Server::refusal( $row['post_type'], $row['path'], '', $under );
		}
	}

	/**
	 * Why a row isn't served by its page's state: its own page is in the
	 * Trash, a post is at its old URL, or the page it points to can't be
	 * reached.
	 *
	 * @param array{holder:int,post_type:string,path:string} $row    Row.
	 * @param WP_Post|null                                   $holder The row's page, if it has one.
	 * @param string                                         $url    The URL target, or ''.
	 * @return string|null A STATUS_ constant, or null when the page's state is no reason.
	 */
	private static function page_reason( array $row, ?WP_Post $holder, string $url ): ?string {
		if ( null !== $holder && 'trash' === $holder->post_status ) {
			// Its own page is why it is not served, whatever else is at its old URL.
			return self::STATUS_UNPUBLISHED;
		}
		if ( Server::shows_post( self::full_old_url( $row['post_type'], $row['path'] ) ) ) {
			return self::STATUS_IN_USE;
		}
		if ( null !== $holder && ! self::reachable( $holder, $url ) ) {
			return self::STATUS_UNPUBLISHED;
		}
		return null;
	}

	/**
	 * A record's old URL in full, with the home URL's own scheme whatever
	 * the request's; under plain permalinks, the URL the old path has with
	 * pretty ones.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized old path.
	 * @return string
	 */
	private static function full_old_url( string $post_type, string $path ): string {
		return Paths::home_absolute( Paths::relative( Server::old_url( $post_type, $path ) ) );
	}

	/**
	 * Where a record points now, as the Edit view says: its URL target, or
	 * its page's URL, with the home URL's own scheme whatever the request's.
	 * A root-list entry without a URL target, whose subpages are top level,
	 * points to no URL.
	 *
	 * @param array{holder:int,target:array{url:string,code:int}|null} $record Record.
	 * @return string
	 */
	public static function target_url( array $record ): string {
		$url = null !== $record['target'] ? $record['target']['url'] : '';
		if ( '' !== $url || 0 === $record['holder'] ) {
			return $url;
		}
		$link = get_permalink( $record['holder'] );
		return is_string( $link ) ? Paths::home_absolute( Paths::relative( $link ) ) : '';
	}

	/**
	 * The page a page target points to while the server can't serve it
	 * there: not published, not viewable by anyone, under the Trash or in it.
	 *
	 * @param array{holder:int,target:array{url:string,code:int}|null} $record Record.
	 * @return WP_Post|null Null for a page served, or a URL target or a root-list entry.
	 */
	public static function unpublished_page( array $record ): ?WP_Post {
		$page = $record['holder'] > 0 && ( null === $record['target'] || '' === $record['target']['url'] ) ? get_post( $record['holder'] ) : null;
		return $page instanceof WP_Post && ! self::reachable( $page, '' ) ? $page : null;
	}

	/**
	 * Whether a record is a root-list entry whose subpages are top level: no
	 * holder, and no URL target.
	 *
	 * @param array{holder:int,target:array{url:string,code:int}|null} $record Record.
	 * @return bool
	 */
	public static function is_top_level( array $record ): bool {
		return 0 === $record['holder'] && ( null === $record['target'] || '' === $record['target']['url'] );
	}

	/**
	 * Saves an edit. An empty field keeps where the record points now and
	 * saves the code. Anything typed sets a new target: a path starting with
	 * one slash is a URL on this site, read against the home URL. A URL
	 * that url_to_postid() resolves to a page of the record's own type makes
	 * a page target (set_page()); any other http(s) URL with a host makes a
	 * URL target (set_url()). Anything else is refused and nothing is
	 * written, as is text that sanitizing emptied.
	 *
	 * The record is read here, from its ID, so the save writes what is
	 * stored now; one gone since, or moved, which changes its ID, saves
	 * nothing.
	 *
	 * @param string   $id      Record ID.
	 * @param string   $url     The URL or path entered, or '' to keep where it points.
	 * @param int|null $code    One of Overrides::CODES, or null to keep the code it has.
	 * @param bool     $emptied Whether $url is '' because sanitizing emptied what was entered.
	 * @return true|WP_Error|null Null when no record has that ID.
	 */
	public function save( string $id, string $url, ?int $code, bool $emptied = false ) {
		$record = $this->find( $id );
		if ( null === $record ) {
			return null;
		}
		$code ??= null !== $record['target'] ? $record['target']['code'] : Overrides::CODE_AUTOMATIC;
		if ( '' === Overrides::entered( $url ) && ! $emptied ) {
			return $this->ledger->set_target( $record['post_type'], $record['path'], $record['holder'], null !== $record['target'] ? $record['target']['url'] : '', $code ) ? true : self::not_saved();
		}
		$clean = Overrides::url( $url );
		if ( '' === $clean ) {
			return self::refused( self::ERROR_NOT_HTTP, __( 'Enter a URL that starts with http:// or https://, or a path on this site that starts with /.', 'kiln-hierarchy-guard' ) );
		}
		return $this->retarget( $record, $clean, $code );
	}

	/**
	 * Points a record at a URL entered: a page of its own type (set_page()),
	 * or any other URL (set_url()). Each reads what it checks before it
	 * writes, so a ledger lookup that failed saves nothing.
	 *
	 * @param array{id:string,holder:int,post_type:string,path:string,old:string,target:array{url:string,code:int}|null} $record Record from find().
	 * @param string $url  An http(s) URL with a host.
	 * @param int    $code One of Overrides::CODES.
	 * @return true|WP_Error
	 */
	private function retarget( array $record, string $url, int $code ) {
		$page = self::page_at( $url, $record['post_type'] );
		try {
			return null !== $page ? $this->set_page( $record, $page, $code ) : $this->set_url( $record, $url, $code );
		} catch ( Read_Failed ) {
			return self::not_saved();
		}
	}

	/**
	 * The page of a type a URL names, as url_to_postid() reads it, whatever
	 * its status.
	 *
	 * @param string $url       A URL.
	 * @param string $post_type Post type name.
	 * @return WP_Post|null
	 */
	private static function page_at( string $url, string $post_type ): ?WP_Post {
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.url_to_postid_url_to_postid -- Once per save on an admin screen, never on the front end.
		$id   = url_to_postid( $url );
		$page = $id > 0 ? get_post( $id ) : null;
		return $page instanceof WP_Post && $page->post_type === $post_type ? $page : null;
	}

	/**
	 * Points a record at a URL: another type's page, or any other URL. The
	 * record stays where it is. Refused at the old URL itself, which the
	 * server would refuse as a loop, or at another old URL this plugin
	 * redirects, which the server never sends.
	 *
	 * @param array{holder:int,post_type:string,path:string} $record Record from find().
	 * @param string                                         $url    An http(s) URL with a host.
	 * @param int                                            $code   One of Overrides::CODES.
	 * @return true|WP_Error
	 */
	private function set_url( array $record, string $url, int $code ) {
		$refusal = Server::url_refusal( $record['post_type'], $record['path'], $url, new Resolver( $this->ledger ) );
		if ( Server::REFUSAL_LOOP === $refusal ) {
			return self::refused( self::ERROR_OWN_URL, __( 'That URL is the old URL itself.', 'kiln-hierarchy-guard' ) );
		}
		// Redirects that send each other round would loop.
		if ( Server::REFUSAL_CHAINED === $refusal ) {
			return self::refused( self::ERROR_REDIRECTED, __( 'That URL is another old URL this plugin recorded.', 'kiln-hierarchy-guard' ) );
		}
		return $this->ledger->set_target( $record['post_type'], $record['path'], $record['holder'], $url, $code ) ? true : self::not_saved();
	}

	/**
	 * Points a record at a page of its own type. Its holder makes it a page
	 * target again. Any other page takes the record: it moves onto that
	 * page, out of the root list or off its old holder, and its code goes
	 * with it, while the page is published and anyone can view it, not
	 * under the Trash; a draft's preview or a page in the Trash is refused.
	 * A move another plugin refuses on the way says so and takes back what
	 * it wrote (take_back()); when that plugin refuses the take-back too,
	 * the page keeps the path beside the old record, and the entry recorded
	 * last answers for it.
	 *
	 * @param array{id:string,holder:int,post_type:string,path:string,old:string,target:array{url:string,code:int}|null} $record Record from find().
	 * @param WP_Post $page The page.
	 * @param int     $code One of Overrides::CODES.
	 * @return true|WP_Error
	 */
	private function set_page( array $record, WP_Post $page, int $code ) {
		$path = $record['path'];
		if ( (int) $page->ID === $record['holder'] ) {
			return $this->ledger->set_target( $record['post_type'], $path, $record['holder'], '', $code ) ? true : self::not_saved();
		}
		if ( Paths::uri( $page ) === $path ) {
			/* translators: %s: the old URL, such as /about/team/. */
			return self::refused( self::ERROR_SAME_PATH, sprintf( __( 'That page is at %s, so it needs no redirect.', 'kiln-hierarchy-guard' ), $record['old'] ) );
		}
		// url_to_postid() reads ?page_id= whatever the page's status: the record would move where nothing is served from, a page in the Trash taking another holder's redirect with it.
		if ( ! self::reachable( $page, '' ) ) {
			return self::refused( self::ERROR_UNPUBLISHED, __( 'That page isn’t published.', 'kiln-hierarchy-guard' ) );
		}

		// Read before any write, so a read that failed has nothing to take back.
		$before = $this->ledger->target( $record['post_type'], $path, (int) $page->ID );
		$added  = $this->ledger->record( (int) $page->ID, $path );
		if ( ! $this->ledger->holds( (int) $page->ID, $path ) ) {
			return self::not_saved();
		}
		// The new page's override first, the old record last: a refused write is taken back, unless the take-back is refused too.
		if ( ! $this->ledger->set_target( $record['post_type'], $path, (int) $page->ID, '', $code ) || self::DELETED !== $this->delete( $record ) ) {
			$this->take_back( $record, (int) $page->ID, $added, $before );
			return self::not_saved();
		}
		return true;
	}

	/**
	 * Takes back what a refused move wrote on the new page: the entry it
	 * added, or, on a page that held the path already, the override it had.
	 * A plugin that refuses the old record's delete by its key refuses this
	 * delete too, and the new page then keeps the path beside the old record.
	 *
	 * @param array{post_type:string,path:string} $record  Record from find().
	 * @param int                                 $page_id The page the record was moving to.
	 * @param bool                                $added   Whether the move added the page's entry.
	 * @param array{url:string,code:int}|null     $before  The page's override before the move.
	 */
	private function take_back( array $record, int $page_id, bool $added, ?array $before ): void {
		if ( $added ) {
			$this->ledger->forget( $page_id, $record['path'] );
			return;
		}
		$this->ledger->set_target( $record['post_type'], $record['path'], $page_id, $before['url'] ?? '', $before['code'] ?? Overrides::CODE_AUTOMATIC );
	}

	/**
	 * A save that failed to store: another plugin refused the write, or the
	 * database failed. What was entered isn't at fault.
	 *
	 * @return WP_Error
	 */
	private static function not_saved(): WP_Error {
		return self::refused( self::ERROR_NOT_SAVED, __( 'The redirect could not be saved.', 'kiln-hierarchy-guard' ), false );
	}

	/**
	 * A refused save: why, and whether what was entered is at fault.
	 *
	 * @param string $code    One of the ERROR_ constants.
	 * @param string $message Why, for the screen.
	 * @param bool   $invalid Whether what was entered is at fault; a save that fails to store isn't.
	 * @return WP_Error
	 */
	private static function refused( string $code, string $message, bool $invalid = true ): WP_Error {
		return new WP_Error( $code, $message, [ 'invalid' => $invalid ] );
	}

	/**
	 * Deletes a record and its override, and says how that went. A
	 * root-list entry's delete is never refused: Option_Writer throws when
	 * it can't write, so a list that no longer holds the path means gone.
	 *
	 * @param array{holder:int,post_type:string,path:string} $record Record from find().
	 * @return string DELETED, REFUSED or GONE.
	 */
	public function delete( array $record ): string {
		if ( $record['holder'] <= 0 ) {
			return $this->ledger->forget_root( $record['post_type'], $record['path'] ) ? self::DELETED : self::GONE;
		}
		return match ( $this->ledger->forgotten( $record['holder'], $record['path'] ) ) {
			true  => self::DELETED,
			false => self::REFUSED,
			null  => self::GONE,
		};
	}

	/**
	 * The listing's order: old URL, then post type, then holder.
	 *
	 * @param array{old:string,post_type:string,holder:int} $a A row.
	 * @param array{old:string,post_type:string,holder:int} $b Another row.
	 * @return int
	 */
	private static function compare( array $a, array $b ): int {
		$order = strcmp( $a['old'], $b['old'] );
		if ( 0 === $order ) {
			$order = strcmp( $a['post_type'], $b['post_type'] );
		}
		return 0 !== $order ? $order : $a['holder'] <=> $b['holder'];
	}

	/**
	 * The post entries a listing reads: the newest of the listed types, at
	 * most the count cap, from the ledger's list, in one primary-key lookup
	 * joined to their posts. An entry deleted since the list named it is
	 * simply not found. Rows whose type is not listed, or whose key does not
	 * carry their own type's hash, are left out.
	 *
	 * @param string[] $types Post types to list.
	 * @return array{0:array<string,array<string,mixed>>,1:bool} Rows by ID, and whether older entries exist than were read.
	 */
	private function window( array $types ): array {
		global $wpdb;

		$recent = Recent_Records::newest( $types );
		if ( [] === $recent['ids'] ) {
			return [ [], $recent['more'] ];
		}
		$in = implode( ',', array_fill( 0, count( $recent['ids'] ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in holds only %d, one per meta ID the list names, at most the count cap; primary-key lookups, then each row's post by its primary key.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT pm.post_id, pm.meta_key, pm.meta_value, p.post_type FROM {$wpdb->postmeta} pm STRAIGHT_JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_id IN ( {$in} )", $recent['ids'] ), ARRAY_A );

		return [ self::rows( $rows, $types ), $recent['more'] ];
	}

	/**
	 * The entries at the exact old URL a search names, for every listed type,
	 * a page of them at most: one query.
	 *
	 * @param string[] $types  Post types to list.
	 * @param string   $search An old URL, absolute or relative to the home URL.
	 * @return array<string,array<string,mixed>> Rows by ID.
	 */
	private function exact( array $types, string $search ): array {
		global $wpdb;

		$path = Paths::normalize( (string) wp_parse_url( Paths::relative( $search ), PHP_URL_PATH ) );
		$keys = [];
		foreach ( $types as $type ) {
			$prefix = Server::old_prefix( $type );
			if ( '' === $prefix ) {
				$keys[] = Ledger::key( $type, $path );
			} elseif ( str_starts_with( $path, $prefix . '/' ) ) {
				$keys[] = Ledger::key( $type, substr( $path, strlen( $prefix ) + 1 ) );
			}
		}
		if ( '' === $path || [] === $keys ) {
			return [];
		}
		$placeholders = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders holds only %s, one per supported type; seeks on the meta_key index, bounded by LIMIT.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT pm.post_id, pm.meta_key, pm.meta_value, p.post_type FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key IN ( {$placeholders} ) LIMIT %d", ...array_merge( $keys, [ self::PER_PAGE ] ) ), ARRAY_A );

		return self::rows( $rows, $types );
	}

	/**
	 * Rows from post entries read: a listed type, and a key with its own type's hash.
	 *
	 * @param array<int,array<string,string>> $entries Entries with post_id, meta_key, meta_value and post_type.
	 * @param string[]                        $types   Post types to list.
	 * @return array<string,array<string,mixed>> Rows by ID.
	 */
	private static function rows( array $entries, array $types ): array {
		$out = [];
		foreach ( $entries as $entry ) {
			$type = (string) $entry['post_type'];
			$path = Paths::normalize( (string) $entry['meta_value'] );
			if ( '' === $path || ! in_array( $type, $types, true ) || Ledger::key( $type, $path ) !== (string) $entry['meta_key'] ) {
				continue;
			}
			$row               = self::row( (int) $entry['post_id'], $type, $path );
			$out[ $row['id'] ] = $row;
		}
		return $out;
	}

	/**
	 * The root list's entries for the listed types.
	 *
	 * @param string[] $types Post types to list.
	 * @return array<string,array<string,mixed>> Rows by ID.
	 */
	private function roots( array $types ): array {
		$out = [];
		foreach ( $types as $type ) {
			foreach ( Root_List::paths( $type ) as $path ) {
				$row               = self::row( 0, $type, $path );
				$out[ $row['id'] ] = $row;
			}
		}
		return $out;
	}

	/**
	 * A row without its override.
	 *
	 * @param int    $holder    Post that holds the record, 0 for the root list.
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return array{id:string,holder:int,post_type:string,path:string,old:string,target:null}
	 */
	private static function row( int $holder, string $post_type, string $path ): array {
		return [
			'id'        => self::id( $holder, $post_type, $path ),
			'holder'    => $holder,
			'post_type' => $post_type,
			'path'      => $path,
			'old'       => self::old_url( $post_type, $path ),
			'target'    => null,
		];
	}

	/**
	 * The rows with their overrides: one query for the post entries' sibling
	 * rows, the root list's from its option, and the holders primed.
	 *
	 * @param array<int,array<string,mixed>> $rows Rows, one page at most.
	 * @return array<int,array{id:string,holder:int,post_type:string,path:string,old:string,target:array{url:string,code:int}|null}>
	 */
	private function with_targets( array $rows ): array {
		global $wpdb;

		$holders = array_values( array_unique( array_filter( array_map( static fn( array $row ): int => (int) $row['holder'], $rows ) ) ) );
		$found   = [];
		if ( [] !== $holders ) {
			_prime_post_caches( $holders, false, false );
			$keys = array_values( array_unique( array_map( static fn( array $row ): string => Ledger::target_key( (string) $row['post_type'], (string) $row['path'] ), $rows ) ) );
			$ids  = implode( ',', array_fill( 0, count( $holders ), '%d' ) );
			$in   = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $ids holds only %d and $in only %s, one per row of the page.
			$overrides = (array) $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN ( {$ids} ) AND meta_key IN ( {$in} )", ...array_merge( array_map( 'intval', $holders ), $keys ) ), ARRAY_A );
			foreach ( $overrides as $override ) {
				$found[ (int) $override['post_id'] ][ (string) $override['meta_key'] ] = maybe_unserialize( (string) $override['meta_value'] );
			}
		}

		$out = [];
		foreach ( $rows as $row ) {
			$row['target'] = $row['holder'] > 0
				? Overrides::from_store( $found[ $row['holder'] ][ Ledger::target_key( $row['post_type'], $row['path'] ) ] ?? null )
				: Root_List::target( $row['post_type'], $row['path'] );
			$out[]         = $row;
		}
		return $out;
	}

	/**
	 * Whether the resolver can serve a record through its holder: never from
	 * the Trash, where the resolver passes a holder over; for a page target,
	 * only to a page the resolver redirects to (Rules::accepts()).
	 *
	 * @param WP_Post $holder The record's holder.
	 * @param string  $url    The record's URL target, or ''.
	 * @return bool
	 */
	private static function reachable( WP_Post $holder, string $url ): bool {
		if ( 'trash' === $holder->post_status ) {
			return false;
		}
		return '' !== $url || Rules::accepts( new Live_View( new Ledger() ), $holder, (string) $holder->post_type );
	}
}
