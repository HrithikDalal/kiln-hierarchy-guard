<?php
/**
 * Reads and edits the recorded redirects.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Redirects;

use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Option_Writer;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Read_Failed;
use KilnHierarchyGuard\Recent_Records;
use KilnHierarchyGuard\Root_List;
use KilnHierarchyGuard\Subpage_Urls;
use KilnHierarchyGuard\Subtree;
use KilnHierarchyGuard\Write_Failed;
use WP_Error;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Provides the records of the Redirects tab: old URLs stored in post meta and
 * in the root list. A record's ID consists of the post ID, or 0 for the root
 * list, a dot, and the hash of its path.
 */
final class Records {

	public const PER_PAGE = 20;

	public const STATUS_ACTIVE      = 'active';
	public const STATUS_IN_USE      = 'in_use';
	public const STATUS_UNPUBLISHED = 'unpublished';

	/**
	 * Reasons returned by Server::refusal().
	 */
	public const STATUS_TOO_DEEP = Server::REFUSAL_TOO_DEEP;
	public const STATUS_LOOP     = Server::REFUSAL_LOOP;
	public const STATUS_CHAINED  = Server::REFUSAL_CHAINED;
	public const STATUS_OFF      = Server::REFUSAL_OFF;
	public const STATUS_PLAIN    = Server::REFUSAL_PLAIN;

	/**
	 * All statuses. Each needs a label in Redirects_Table::status_label().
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
	 * Error codes of save(). The error data contains `invalid`, which is true when
	 * the submitted value caused the error.
	 */
	public const ERROR_NOT_HTTP    = 'kiln_hierarchy_guard_not_http';
	public const ERROR_CHARACTERS  = 'kiln_hierarchy_guard_characters';
	public const ERROR_OWN_URL     = 'kiln_hierarchy_guard_own_url';
	public const ERROR_REDIRECTED  = 'kiln_hierarchy_guard_redirected';
	public const ERROR_SAME_PATH   = 'kiln_hierarchy_guard_same_path';
	public const ERROR_UNPUBLISHED = 'kiln_hierarchy_guard_unpublished';
	public const ERROR_NOT_SAVED   = 'kiln_hierarchy_guard_not_saved';

	/**
	 * Results of delete(): deleted, prevented by another plugin, or already
	 * deleted.
	 */
	public const DELETED = 'deleted';
	public const REFUSED = 'refused';
	public const GONE    = 'gone';

	/**
	 * Old URL records.
	 *
	 * @var Ledger
	 */
	private Ledger $ledger;

	/**
	 * Constructor.
	 *
	 * @param Ledger $ledger Old URL records.
	 */
	public function __construct( Ledger $ledger ) {
		$this->ledger = $ledger;
	}

	/**
	 * Returns the ID of a record.
	 *
	 * @param int    $holder    ID of the post, or 0 for the root list.
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return string
	 */
	public static function id( int $holder, string $post_type, string $path ): string {
		return $holder . '.' . Ledger::hash( $post_type, $path );
	}

	/**
	 * Returns the old URL of a record, relative to the home URL and decoded, such
	 * as `/café/`.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @param string $front     Result of Server::front() for the record's post.
	 * @return string
	 */
	public static function old_url( string $post_type, string $path, string $front = '' ): string {
		return Paths::decoded( Paths::relative( Server::old_url( $post_type, $path, $front ) ) );
	}

	/**
	 * Returns one page of records, sorted by old URL. The list contains only the
	 * newest records, but a search for an exact old URL finds any record.
	 *
	 * @param string $post_type Post type name, or an empty string for all supported types.
	 * @param string $search    Text to search for in the old URLs, or an empty string.
	 * @param int    $page      Page number, starting at 1.
	 * @return array{rows:array<int,array{id:string,holder:int,post_type:string,path:string,old:string,target:array{url:string,code:int}|null}>,total:int,page:int,capped:bool} The rows, the total number of matches, the current page, and whether older records were left out.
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
			// Match the format of the Old URL column: relative and decoded.
			$needle = Paths::decoded( '' !== (string) wp_parse_url( $search, PHP_URL_HOST ) ? Paths::relative( $search ) : $search );
			$rows   = array_filter( $rows, static fn( array $row ): bool => false !== ( function_exists( 'mb_stripos' ) ? mb_stripos( $row['old'], $needle, 0, 'UTF-8' ) : stripos( $row['old'], $needle ) ) );
			// Also finds records that are older than those listed.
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
	 * Returns a record by its ID, or null if it doesn't exist.
	 *
	 * @param string $id Record ID.
	 * @return array{id:string,holder:int,post_type:string,path:string,old:string,target:array{url:string,code:int}|null}|null
	 */
	public function find( string $id ): ?array {
		// Reject other notations of the same ID, such as leading zeros.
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
			$path = get_post_meta( $holder, Ledger::key_for_hash( $hash ), true );
			$path = is_string( $path ) ? Paths::normalize( $path ) : '';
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
	 * Returns the status of each row: in use when other content is displayed at the
	 * old URL, unpublished when the target page isn't viewable, one of Server's
	 * refusal reasons, or active. Archives and URLs of other plugins aren't
	 * checked.
	 *
	 * @param array<int,array{id:string,holder:int,post_type:string,path:string,old:string,target:array{url:string,code:int}|null}> $rows Rows of one page.
	 * @return array<string,string> STATUS_ constants keyed by row ID.
	 */
	public function statuses( array $rows ): array {
		Batch_Resolver::prime_with_ancestors( array_values( array_filter( array_column( $rows, 'holder' ) ) ) );
		// Shared by all rows, so that lookups are reused.
		$resolver = new Resolver( $this->ledger );

		$out = [];
		foreach ( $rows as $row ) {
			$out[ $row['id'] ] = self::status_of( $row, $resolver );
		}
		return $out;
	}

	/**
	 * Returns the status of one row.
	 *
	 * @param array{id:string,holder:int,post_type:string,path:string,old:string,target:array{url:string,code:int}|null} $row      The row.
	 * @param Resolver                                                                                                   $resolver Resolver shared by all rows.
	 * @return string One of the STATUS_ constants.
	 */
	private static function status_of( array $row, Resolver $resolver ): string {
		$holder = $row['holder'] > 0 ? get_post( $row['holder'] ) : null;
		$url    = null !== $row['target'] ? $row['target']['url'] : '';
		return self::page_reason( $row, $holder, $url ) ?? self::refusal_of( $row, $url, $resolver ) ?? self::STATUS_ACTIVE;
	}

	/**
	 * Returns the reason why the server doesn't send a row's redirect, or null. If
	 * the ledger can't be read, only the target URL check is skipped.
	 *
	 * @param array{holder:int,post_type:string,path:string} $row      The row.
	 * @param string                                         $url      Custom URL, or an empty string.
	 * @param Resolver                                       $resolver Resolver shared by all rows.
	 * @return string|null One of Server's REFUSAL_ constants, or null.
	 */
	private static function refusal_of( array $row, string $url, Resolver $resolver ): ?string {
		$under = self::is_top_level( $row ) ? 1 : 0;
		try {
			return Server::refusal( $row['post_type'], $row['path'], $url, $under, $resolver, Server::front( $row['holder'] ) );
		} catch ( Read_Failed ) {
			return Server::refusal( $row['post_type'], $row['path'], '', $under );
		}
	}

	/**
	 * Returns the status that results from the row's page or from other content at
	 * its old URL.
	 *
	 * @param array{holder:int,post_type:string,path:string} $row    The row.
	 * @param WP_Post|null                                   $holder The page that the redirect belongs to, if any.
	 * @param string                                         $url    Custom URL, or an empty string.
	 * @return string|null A STATUS_ constant, or null for neither.
	 */
	private static function page_reason( array $row, ?WP_Post $holder, string $url ): ?string {
		if ( null !== $holder && 'trash' === $holder->post_status ) {
			// A trashed page has priority over other content at the old URL.
			return self::STATUS_UNPUBLISHED;
		}
		if ( Server::shows_post( self::full_old_url( $row ) ) ) {
			return self::STATUS_IN_USE;
		}
		if ( null !== $holder && ! self::reachable( $holder, $url ) && ! self::works_below( $holder ) ) {
			return self::STATUS_UNPUBLISHED;
		}
		return null;
	}

	/**
	 * Checks whether the redirects of a page without a public URL work for the
	 * published pages below it. They don't while a page above it is in the Trash.
	 *
	 * @param WP_Post $page The page.
	 * @return bool
	 */
	public static function works_below( WP_Post $page ): bool {
		return ! Paths::is_recordable( $page ) && Subpage_Urls::only_these_change( $page ) && ! Paths::has_trashed_segment( Paths::uri( $page ) );
	}

	/**
	 * Returns the absolute old URL of a record, with the scheme of the home URL.
	 *
	 * @param array{holder:int,post_type:string,path:string} $record The record.
	 * @return string
	 */
	private static function full_old_url( array $record ): string {
		return Paths::home_absolute( Paths::relative( Server::old_url( $record['post_type'], $record['path'], Server::front( $record['holder'] ) ) ) );
	}

	/**
	 * Returns the URL that a record redirects to: its custom URL or its page's
	 * permalink. Empty for a root-list record without a custom URL.
	 *
	 * @param array{holder:int,target:array{url:string,code:int}|null} $record The record.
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
	 * Returns the page that a record redirects to if visitors can't view it, for
	 * example a draft or a trashed page.
	 *
	 * @param array{holder:int,target:array{url:string,code:int}|null} $record The record.
	 * @return WP_Post|null Null when the page is viewable or the record has no page.
	 */
	public static function unpublished_page( array $record ): ?WP_Post {
		$page = $record['holder'] > 0 && ( null === $record['target'] || '' === $record['target']['url'] ) ? get_post( $record['holder'] ) : null;
		return $page instanceof WP_Post && ! self::reachable( $page, '' ) ? $page : null;
	}

	/**
	 * Checks whether a record is a root-list record without a custom URL. Its
	 * subpages are at the top level.
	 *
	 * @param array{holder:int,target:array{url:string,code:int}|null} $record The record.
	 * @return bool
	 */
	public static function is_top_level( array $record ): bool {
		return 0 === $record['holder'] && ( null === $record['target'] || '' === $record['target']['url'] );
	}

	/**
	 * Saves the target and status code of a record. A URL of a page of the same
	 * post type moves the record to that page; any other http(s) URL is stored as a
	 * custom URL.
	 *
	 * @param string      $id      Record ID.
	 * @param string      $url     URL or path, or an empty string to keep the target.
	 * @param int|null    $code    One of Overrides::CODES, or null to keep the code.
	 * @param string|null $changed Submitted text if sanitizing changed it, which refuses the save. $url is empty then.
	 * @return true|WP_Error|null Null when the record doesn't exist.
	 */
	public function save( string $id, string $url, ?int $code, ?string $changed = null ) {
		$record = $this->find( $id );
		if ( null === $record ) {
			return null;
		}
		$code ??= null !== $record['target'] ? $record['target']['code'] : Overrides::CODE_AUTOMATIC;
		if ( '' === Overrides::entered( $url ) && null === $changed ) {
			return $this->ledger->set_target( $record['post_type'], $record['path'], $record['holder'], null !== $record['target'] ? $record['target']['url'] : '', $code ) ? true : self::not_saved();
		}
		$clean = Overrides::url( self::without_home_path( $url ) );
		if ( '' === $clean ) {
			return self::invalid( Overrides::entered( $changed ?? $url ), null !== $changed );
		}
		return $this->retarget( $record, $clean, $code );
	}

	/**
	 * Returns the error for an invalid target. A target with a valid start is
	 * refused because of its characters when sanitizing changed it or its host can't
	 * contain them.
	 *
	 * @param string $target  Submitted URL or path.
	 * @param bool   $changed Whether sanitizing changed it.
	 * @return WP_Error
	 */
	private static function invalid( string $target, bool $changed ): WP_Error {
		return ( $changed || Overrides::has_invalid_host( $target ) ) && 1 === preg_match( '#^(?:https?:/)?/[^/]#i', $target )
			? self::refused( self::ERROR_CHARACTERS, __( 'That URL contains characters that can’t be used in a URL.', 'kiln-hierarchy-guard' ) )
			: self::refused( self::ERROR_NOT_HTTP, __( 'Enter a URL that starts with http:// or https://, or a path on this site that starts with /.', 'kiln-hierarchy-guard' ) );
	}

	/**
	 * Removes the home URL's path from the start of an entered path, such as `/blog`
	 * from `/blog/about/`. The path stays as it is when it leads to a page below the
	 * home URL.
	 *
	 * @param string $url URL or path.
	 * @return string
	 */
	private static function without_home_path( string $url ): string {
		$url   = Overrides::entered( $url );
		$home  = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		$start = '#^' . preg_quote( $home, '#' ) . '(?:/+|(?=[?\#])|$)#i';
		if ( '' === $home || 1 !== preg_match( $start, $url ) || 0 !== url_to_postid( (string) strtok( Overrides::url( $url ), '?#' ) ) ) {
			return $url;
		}
		return (string) preg_replace( $start, '/', $url );
	}

	/**
	 * Changes the target of a record to a page of the same post type or to a custom
	 * URL. A page with something else in front of its path, such as another
	 * language, is saved as a custom URL, because the record's old URL would change.
	 *
	 * @param array{id:string,holder:int,post_type:string,path:string,old:string,target:array{url:string,code:int}|null} $record Record from find().
	 * @param string $url  Valid http(s) URL.
	 * @param int    $code One of Overrides::CODES.
	 * @return true|WP_Error
	 */
	private function retarget( array $record, string $url, int $code ) {
		$page = self::page_at( $url, $record['post_type'] );
		try {
			// set_page() refuses an unpublished page.
			$move = null !== $page && ( ! self::reachable( $page, '' ) || Server::front( (int) $page->ID ) === Server::front( $record['holder'] ) );
			return $move ? $this->set_page( $record, $page, $code ) : $this->set_url( $record, $url, $code );
		} catch ( Read_Failed ) {
			return self::not_saved();
		}
	}

	/**
	 * Returns the page at a URL if it has the given post type, regardless of its
	 * status. Returns null for a URL below the page, such as its feed.
	 *
	 * @param string $url       A URL.
	 * @param string $post_type Post type name.
	 * @return WP_Post|null
	 */
	private static function page_at( string $url, string $post_type ): ?WP_Post {
		$url  = Server::resolved( $url );
		$id   = url_to_postid( $url );
		$page = $id > 0 ? get_post( $id ) : null;
		return $page instanceof WP_Post && $page->post_type === $post_type && Server::is_url_of( $url, $page ) ? $page : null;
	}

	/**
	 * Sets a custom URL as the target. Returns an error when it is the old URL
	 * itself or another recorded old URL.
	 *
	 * @param array{holder:int,post_type:string,path:string} $record Record from find().
	 * @param string                                         $url    Valid http(s) URL.
	 * @param int                                            $code   One of Overrides::CODES.
	 * @return true|WP_Error
	 */
	private function set_url( array $record, string $url, int $code ) {
		$refusal = Server::url_refusal( $record['post_type'], $record['path'], $url, new Resolver( $this->ledger ), Server::front( $record['holder'] ) );
		if ( Server::REFUSAL_LOOP === $refusal ) {
			return self::refused( self::ERROR_OWN_URL, __( 'That URL is the old URL itself.', 'kiln-hierarchy-guard' ) );
		}
		// Prevents redirect loops.
		if ( Server::REFUSAL_CHAINED === $refusal ) {
			return self::refused( self::ERROR_REDIRECTED, __( 'That URL is another old URL this plugin recorded.', 'kiln-hierarchy-guard' ) );
		}
		return $this->ledger->set_target( $record['post_type'], $record['path'], $record['holder'], $url, $code ) ? true : self::not_saved();
	}

	/**
	 * Sets a page of the same post type as the target. A record that belongs to
	 * another page is moved to the new one, which must be publicly viewable. If
	 * another plugin prevents part of the move, the changes are reverted.
	 *
	 * @param array{id:string,holder:int,post_type:string,path:string,old:string,target:array{url:string,code:int}|null} $record Record from find().
	 * @param WP_Post $page The target page.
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
		// url_to_postid() also returns unpublished pages.
		if ( ! self::reachable( $page, '' ) ) {
			return self::refused( self::ERROR_UNPUBLISHED, __( 'That page isn’t published.', 'kiln-hierarchy-guard' ) );
		}

		// Read before writing, so that nothing has to be reverted if the read fails.
		$before = $this->ledger->target( $record['post_type'], $path, (int) $page->ID );
		$added  = $this->ledger->record( (int) $page->ID, $path );
		if ( ! $this->ledger->holds( (int) $page->ID, $path ) ) {
			return self::not_saved();
		}
		// Delete the old record last, so that the redirect isn't lost if a write fails.
		if ( ! $this->ledger->set_target( $record['post_type'], $path, (int) $page->ID, '', $code ) || self::DELETED !== $this->delete( $record ) ) {
			$this->take_back( $record, (int) $page->ID, $added, $before );
			return self::not_saved();
		}
		return true;
	}

	/**
	 * Reverts a move that failed.
	 *
	 * @param array{post_type:string,path:string} $record  Record from find().
	 * @param int                                 $page_id ID of the page that the record was moved to.
	 * @param bool                                $added   Whether the move added a record to the page.
	 * @param array{url:string,code:int}|null     $before  Custom URL and status code that the page's record had before.
	 */
	private function take_back( array $record, int $page_id, bool $added, ?array $before ): void {
		if ( $added ) {
			$this->ledger->forget( $page_id, $record['path'] );
			return;
		}
		$this->ledger->set_target( $record['post_type'], $record['path'], $page_id, $before['url'] ?? '', $before['code'] ?? Overrides::CODE_AUTOMATIC );
	}

	/**
	 * Returns the error for a failed write.
	 *
	 * @return WP_Error
	 */
	private static function not_saved(): WP_Error {
		return self::refused( self::ERROR_NOT_SAVED, __( 'The redirect could not be saved.', 'kiln-hierarchy-guard' ), false );
	}

	/**
	 * Returns an error for a failed save.
	 *
	 * @param string $code    One of the ERROR_ constants.
	 * @param string $message Error message.
	 * @param bool   $invalid Whether the submitted value caused the error.
	 * @return WP_Error
	 */
	private static function refused( string $code, string $message, bool $invalid = true ): WP_Error {
		return new WP_Error( $code, $message, [ 'invalid' => $invalid ] );
	}

	/**
	 * Deletes a record and its custom URL and status code.
	 *
	 * @param array{holder:int,post_type:string,path:string} $record Record from find().
	 * @return string DELETED, REFUSED or GONE.
	 */
	public function delete( array $record ): string {
		if ( $record['holder'] <= 0 ) {
			try {
				return $this->ledger->forget_root( $record['post_type'], $record['path'] ) ? self::DELETED : self::GONE;
			} catch ( Write_Failed $e ) {
				Option_Writer::report( __METHOD__, $e );
				return self::REFUSED;
			}
		}
		return match ( $this->ledger->forgotten( $record['holder'], $record['path'] ) ) {
			true  => self::DELETED,
			false => self::REFUSED,
			null  => self::GONE,
		};
	}

	/**
	 * Compares two rows by old URL, post type and post ID.
	 *
	 * @param array{old:string,post_type:string,holder:int} $a First row.
	 * @param array{old:string,post_type:string,holder:int} $b Second row.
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
	 * Returns the newest records stored in post meta, up to the count cap.
	 *
	 * @param string[] $types Post type names.
	 * @return array{0:array<string,array<string,mixed>>,1:bool} Rows keyed by ID, and whether there are older records.
	 */
	private function window( array $types ): array {
		global $wpdb;

		$recent = Recent_Records::newest( $types );
		if ( [] === $recent['ids'] ) {
			return [ [], $recent['more'] ];
		}
		$ids = $recent['ids'];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_metadata_by_mid() reads one row at a time, without the post type.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.post_id, pm.meta_key, pm.meta_value, p.post_type FROM {$wpdb->postmeta} pm STRAIGHT_JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_id IN ( " . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' )',
				$ids
			),
			ARRAY_A
		);

		return [ self::rows( (array) $rows, $types ), $recent['more'] ];
	}

	/**
	 * Returns the records of an exact old URL.
	 *
	 * @param string[] $types  Post type names.
	 * @param string   $search Absolute URL, or URL relative to the home URL.
	 * @return array<string,array<string,mixed>> Rows keyed by ID.
	 */
	private function exact( array $types, string $search ): array {
		global $wpdb;

		$path = Server::path_of( $search );
		$keys = [];
		foreach ( Server::splits( $path ) as $rest ) {
			foreach ( $types as $type ) {
				$prefix = Server::old_prefix( $type );
				if ( '' === $prefix ) {
					$keys[] = Ledger::key( $type, $rest );
				} elseif ( str_starts_with( $rest, $prefix . '/' ) ) {
					$keys[] = Ledger::key( $type, substr( $rest, strlen( $prefix ) + 1 ) );
				}
			}
		}
		if ( '' === $path || [] === $keys ) {
			return [];
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The metadata API can't search by key across posts.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.post_id, pm.meta_key, pm.meta_value, p.post_type FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key IN ( " . implode( ', ', array_fill( 0, count( $keys ), '%s' ) ) . ' ) LIMIT %d',
				array_merge( $keys, [ self::PER_PAGE ] )
			),
			ARRAY_A
		);

		// Leave out records whose old URL has another language in front.
		return array_filter( self::rows( (array) $rows, $types ), static fn( array $row ): bool => Paths::normalize( Server::front( $row['holder'] ) . '/' . Server::old_prefix( $row['post_type'] ) . '/' . $row['path'] ) === $path );
	}

	/**
	 * Converts meta rows to records. Rows of other post types or with a hash that
	 * doesn't match are skipped.
	 *
	 * @param array<int,array<string,string>> $entries Rows with post_id, meta_key, meta_value and post_type.
	 * @param string[]                        $types   Post type names.
	 * @return array<string,array<string,mixed>> Rows keyed by ID.
	 */
	private static function rows( array $entries, array $types ): array {
		if ( Server::links_change() ) {
			// Server::front() reads the permalink of every post.
			$ids = array_values( array_unique( array_map( 'intval', array_column( $entries, 'post_id' ) ) ) );
			_prime_post_caches( $ids, true, false );
			Batch_Resolver::prime_with_ancestors( $ids );
		}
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
	 * Returns the records of the root list.
	 *
	 * @param string[] $types Post type names.
	 * @return array<string,array<string,mixed>> Rows keyed by ID.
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
	 * Builds a row without its custom URL and status code.
	 *
	 * @param int    $holder    ID of the post, or 0 for the root list.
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
			'old'       => self::old_url( $post_type, $path, Server::front( $holder ) ),
			'target'    => null,
		];
	}

	/**
	 * Adds the custom URLs and status codes to rows.
	 *
	 * @param array<int,array<string,mixed>> $rows Rows of one page.
	 * @return array<int,array{id:string,holder:int,post_type:string,path:string,old:string,target:array{url:string,code:int}|null}>
	 */
	private function with_targets( array $rows ): array {
		global $wpdb;

		$holders = array_values( array_unique( array_filter( array_map( static fn( array $row ): int => (int) $row['holder'], $rows ) ) ) );
		$found   = [];
		if ( [] !== $holders ) {
			_prime_post_caches( $holders, false, false );
			$keys = array_values( array_unique( array_map( static fn( array $row ): string => Ledger::target_key( (string) $row['post_type'], (string) $row['path'] ), $rows ) ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_post_meta() would load all meta of every listed page.
			$overrides = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN ( " . implode( ', ', array_fill( 0, count( $holders ), '%d' ) ) . ' ) AND meta_key IN ( ' . implode( ', ', array_fill( 0, count( $keys ), '%s' ) ) . ' )',
					array_merge( $holders, $keys )
				),
				ARRAY_A
			);
			foreach ( (array) $overrides as $override ) {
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
	 * Checks whether the server can use a record: its page isn't in the Trash and,
	 * without a custom URL, is viewable.
	 *
	 * @param WP_Post $holder The page that the record belongs to.
	 * @param string  $url    Custom URL, or an empty string.
	 * @return bool
	 */
	private static function reachable( WP_Post $holder, string $url ): bool {
		if ( 'trash' === $holder->post_status ) {
			return false;
		}
		return '' !== $url || Rules::accepts( new Live_View( new Ledger() ), $holder, (string) $holder->post_type );
	}
}
