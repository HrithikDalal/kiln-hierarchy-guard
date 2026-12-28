<?php
/**
 * Resolves many old paths at once.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Redirects;

use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Read_Failed;
use KilnHierarchyGuard\Subtree;
use KilnHierarchyGuard\Trash\Markers;
use OutOfBoundsException;
use UnexpectedValueException;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs the rules in Rules for many paths with a fixed number of queries.
 * Whether WordPress displays something at a path is determined by
 * Rules::is_404(), not by a main query.
 */
final class Batch_Resolver {

	/**
	 * Result for a path where WordPress displays something, so that no redirect
	 * applies.
	 */
	public const NOT_404 = -1;

	/**
	 * Result for a path shared by several posts when the limit of
	 * get_page_by_path() calls was reached.
	 */
	public const UNKNOWN = -2;

	/**
	 * Result for a path that redirects to a URL. served() returns the URL in
	 * $chosen.
	 */
	public const URL = -3;

	/**
	 * Default maximum number of get_page_by_path() calls per batch.
	 */
	public const FALLBACKS = 20;

	/**
	 * Maximum average number of posts per slug that are read with one query. Above
	 * it, the posts are read level by level, and only those below the posts found on
	 * the level above.
	 */
	private const POSTS_PER_SLUG = 10;

	/**
	 * Post type for each kind of route that displays a post.
	 */
	private const KIND_TYPES = [
		Rules::KIND_POST       => 'post',
		Rules::KIND_ATTACHMENT => 'attachment',
	];

	/**
	 * Taxonomy for each kind of route that displays an archive.
	 */
	private const KIND_TAXONOMIES = [
		Rules::KIND_CATEGORY => 'category',
		Rules::KIND_TAG      => 'post_tag',
	];

	/**
	 * Returns the post that each path redirects to, as Server would redirect it,
	 * including paths that another post type's records match first. Paths that
	 * can't be determined return 0.
	 *
	 * @param string[]                                $paths     Normalized old paths.
	 * @param string                                  $post_type Post type name.
	 * @param array<string,array{live:int,held:bool,newest:bool,trashed:int[],target?:array{url:string,code:int}|null}> $facts     Ledger facts by path. Facts read here are added.
	 * @param array<string,true>|null                 $temporary Set to the paths that redirect with status 302 because a restore could still undo the move.
	 * @param array<string,array{url:string,code:int}>|null $chosen Set to the custom URL and status code of each path that has one.
	 * @param int                                     $fallbacks Maximum number of get_page_by_path() calls per post type.
	 * @return array<string,int> Post ID by path, which may be of another post type; 0 for none, or NOT_404 or URL.
	 */
	public static function served( array $paths, string $post_type, array &$facts, ?array &$temporary = null, ?array &$chosen = null, int $fallbacks = self::FALLBACKS ): array {
		$out     = [];
		$held    = [];
		$answers = [];
		$ours    = self::within_room( self::run( $paths, $post_type, $facts, true, $held, $answers, $fallbacks ), $post_type, $out );
		$found   = self::decided_around( $ours, $post_type, $held, $answers, $fallbacks );

		$chains = [];
		$chosen = [];
		$urls   = [];
		foreach ( $found as $start => $target ) {
			$start         = (string) $start;
			$out[ $start ] = self::UNKNOWN === $target ? 0 : $target;
			if ( isset( $answers[ $start ] ) ) {
				$chosen[ $start ] = $answers[ $start ];
			}
			if ( $target > 0 ) {
				$chains[ $start ] = array_merge( [ $target ], array_map( 'intval', get_post_ancestors( $target ) ) );
			} elseif ( self::URL === $target && isset( $held[ $start ] ) ) {
				$urls[ $start ] = true;
			}
		}
		$temporary = self::temporary( $chains, $held ) + $urls;
		return $out;
	}

	/**
	 * Removes the paths that have too many segments for the server to redirect, and
	 * adds their results to $out.
	 *
	 * @param array<string,int> $ours      Results for this post type, by path.
	 * @param string            $post_type Post type name.
	 * @param array<string,int> $out       Results by path; updated.
	 * @return array<string,int> Results for the remaining paths.
	 */
	private static function within_room( array $ours, string $post_type, array &$out ): array {
		$within = [];
		foreach ( $ours as $path => $target ) {
			$path = (string) $path;
			if ( Server::too_deep( $post_type, $path ) ) {
				$out[ $path ] = self::NOT_404 === $target ? self::NOT_404 : 0;
				continue;
			}
			$within[ $path ] = $target;
		}
		return $within;
	}

	/**
	 * Applies the records of the other post types that the server tries before or
	 * after this one.
	 *
	 * @param array<string,int>                        $found     Results for this post type, by path.
	 * @param string                                   $post_type Post type name.
	 * @param array<string,true>                       $held      Paths that use a prefix recorded on a trashed page; updated.
	 * @param array<string,array{url:string,code:int}> $answers   Custom URLs and status codes by path; updated.
	 * @param int                                      $fallbacks Maximum number of get_page_by_path() calls per post type.
	 * @return array<string,int> Results by path.
	 */
	private static function decided_around( array $found, string $post_type, array &$held, array &$answers, int $fallbacks ): array {
		[ $around, $asks ] = self::tried_around( $found, $post_type );
		$resolved          = [];
		$how               = [];
		foreach ( $asks as $type => $by_path ) {
			$other             = [];
			$resolved[ $type ] = self::run( array_map( 'strval', array_keys( $by_path ) ), (string) $type, $other, false, $how[ $type ]['held'], $how[ $type ]['answers'], $fallbacks );
		}
		foreach ( $around as $start => $candidates ) {
			$by              = null;
			$found[ $start ] = self::first_around( $candidates, $resolved, $found[ $start ], $by );
			if ( null !== $by ) {
				// Use the status code and URL of the other post type's record.
				[ $type, $path ] = $by;
				unset( $held[ $start ], $answers[ $start ] );
				$held    += isset( $how[ $type ]['held'][ $path ] ) ? [ $start => true ] : [];
				$answers += isset( $how[ $type ]['answers'][ $path ] ) ? [ $start => $how[ $type ]['answers'][ $path ] ] : [];
			}
		}
		return $found;
	}

	/**
	 * Returns the other post types to try for each path. Those after this post type
	 * are tried only when it has no result.
	 *
	 * @param array<string,int> $found     Results for this post type, by path.
	 * @param string            $post_type Post type name.
	 * @return array{0:array<string,array{0:array<int,array{0:string,1:string}>,1:bool,2:array<int,array{0:string,1:string}>}>,1:array<string,array<string,true>>} For each path, the candidates before this post type, whether this post type is tried, and the candidates after it; and the paths to resolve for each post type.
	 */
	private static function tried_around( array $found, string $post_type ): array {
		$around = [];
		$asks   = [];
		foreach ( $found as $start => $target ) {
			if ( $target < 0 && self::URL !== $target ) {
				continue;
			}
			$start                    = (string) $start;
			[ $before, $own, $after ] = self::candidates_around( $post_type, $start );
			$after                    = 0 === $target ? $after : [];
			foreach ( array_merge( $before, $after ) as [ $type, $path ] ) {
				$asks[ $type ][ $path ] = true;
			}
			if ( [] !== $before || [] !== $after || ! $own ) {
				$around[ $start ] = [ $before, $own, $after ];
			}
		}
		return [ $around, $asks ];
	}

	/**
	 * Splits the candidates of Server::candidates() into those before and after
	 * this post type.
	 *
	 * @param string $post_type Post type name.
	 * @param string $start     Normalized old path.
	 * @return array{0:array<int,array{0:string,1:string}>,1:bool,2:array<int,array{0:string,1:string}>} Candidates before, whether this post type is a candidate, and candidates after.
	 */
	private static function candidates_around( string $post_type, string $start ): array {
		$all = Server::candidates( Rules::request_path( $post_type, $start ) );
		foreach ( $all as $i => [ $type, $path ] ) {
			if ( $type === $post_type && $path === $start ) {
				return [ array_slice( $all, 0, $i ), true, array_slice( $all, $i + 1 ) ];
			}
		}
		return [ $all, false, [] ];
	}

	/**
	 * Returns the result for a path from the first candidate that has one, with
	 * this post type's result in its place in the order.
	 *
	 * @param array{0:array<int,array{0:string,1:string}>,1:bool,2:array<int,array{0:string,1:string}>} $candidates From candidates_around().
	 * @param array<string,array<string,int>> $resolved Results by post type and path.
	 * @param int                             $own      Result for this post type.
	 * @param array{0:string,1:string}|null   $by       Set to the post type and path of the candidate that was used.
	 * @return int
	 */
	private static function first_around( array $candidates, array $resolved, int $own, ?array &$by ): int {
		[ $before, $tried, $after ] = $candidates;
		$answer                     = self::first_of( $before, $resolved, $tried ? $own : 0, $by );
		return null === $by && 0 === $answer ? self::first_of( $after, $resolved, 0, $by ) : $answer;
	}

	/**
	 * Returns the result of the first candidate that has one, or the given default.
	 *
	 * @param array<int,array{0:string,1:string}> $tried    Pairs of post type and path, in order.
	 * @param array<string,array<string,int>>     $resolved Results by post type and path.
	 * @param int                                 $target   Default result.
	 * @param array{0:string,1:string}|null       $by       Set to the post type and path of the candidate that was used.
	 * @return int
	 */
	private static function first_of( array $tried, array $resolved, int $target, ?array &$by = null ): int {
		foreach ( $tried as [ $type, $path ] ) {
			$first = $resolved[ $type ][ $path ] ?? self::UNKNOWN;
			if ( 0 !== $first ) {
				// An unknown result returns 0, because the server may use this candidate.
				$by = [ $type, $path ];
				return $first > 0 || self::URL === $first ? $first : 0;
			}
		}
		return $target;
	}

	/**
	 * Returns the paths that redirect with status 302: those that use a prefix
	 * recorded on a trashed page, or whose target was moved by a trash. Uses one
	 * query.
	 *
	 * @param array<string,int[]> $chains IDs of the target and its ancestors, by path.
	 * @param array<string,true>  $held   Paths that use a prefix recorded on a trashed page.
	 * @return array<string,true>
	 */
	private static function temporary( array $chains, array $held ): array {
		$moved = Markers::moved_among( array_merge( [], ...array_values( $chains ) ) );
		$out   = [];
		foreach ( $chains as $path => $ids ) {
			if ( isset( $held[ $path ] ) || [] !== array_intersect_key( array_flip( $ids ), $moved ) ) {
				$out[ (string) $path ] = true;
			}
		}
		return $out;
	}

	/**
	 * Runs the rules for all paths. A path that needs data that hasn't been read
	 * waits until the data for all paths is read with one query, and is then run
	 * again.
	 *
	 * @param string[]                                $paths     Normalized old paths.
	 * @param string                                  $post_type Post type name.
	 * @param array<string,array{live:int,held:bool,newest:bool,trashed:int[],target?:array{url:string,code:int}|null}> $facts     Ledger facts by path; updated.
	 * @param bool                                    $requests  Whether to check that each path is a 404 first.
	 * @param array<string,true>|null                 $held      Set to the paths that use a prefix recorded on a trashed page.
	 * @param array<string,array{url:string,code:int}>|null $answers Set to the custom URL and status code of each path that has one.
	 * @param int                                     $budget    Maximum number of get_page_by_path() calls.
	 * @return array<string,int> Post ID by path; 0 for none, or NOT_404, URL or UNKNOWN.
	 */
	private static function run( array $paths, string $post_type, array &$facts, bool $requests, ?array &$held = null, ?array &$answers = null, int $budget = self::FALLBACKS ): array {
		$view    = new Prefetched_View( $post_type, $facts );
		$result  = [
			'out'     => [],
			'held'    => [],
			'answers' => [],
		];
		$pending = [];
		foreach ( $paths as $path ) {
			$pending[ $path ] = $path;
		}
		$first = array_values( array_filter( self::prefixes( $paths ), static fn( string $path ): bool => ! isset( $facts[ $path ] ) ) );
		if ( [] !== $first ) {
			$facts += self::ledger_facts( $first, $post_type );
		}

		for ( $wave = 0; [] !== $pending && $wave < 2 * ( Rules::MAX_ROUNDS + 2 ); $wave++ ) {
			self::read_needs( $view, $post_type, $facts, $budget, $pending );
			$next = [];
			foreach ( array_keys( $pending ) as $start ) {
				$again = self::run_one( $view, (string) $start, $post_type, $requests, $result );
				if ( null !== $again ) {
					$next[ (string) $start ] = $again;
				}
			}
			$pending = $next;
		}

		foreach ( array_keys( $pending ) as $start ) {
			$result['out'][ (string) $start ] = self::UNKNOWN;
		}
		$held    = $result['held'];
		$answers = $result['answers'];
		return $result['out'];
	}

	/**
	 * Reads the data requested by the last round and loads the posts that the next
	 * round needs.
	 *
	 * @param Prefetched_View                                                    $view      View used by the rules.
	 * @param string                                                             $post_type Post type name.
	 * @param array<string,array{live:int,held:bool,newest:bool,trashed:int[],target?:array{url:string,code:int}|null}> $facts     Ledger facts by path; updated.
	 * @param int                                                                $budget    Remaining number of get_page_by_path() calls; updated.
	 * @param array<string,string>                                               $pending   Current path of each run, keyed by its original path.
	 */
	private static function read_needs( Prefetched_View $view, string $post_type, array &$facts, int &$budget, array $pending ): void {
		$needs = $view->take_needs();
		if ( [] !== $needs['facts'] ) {
			$facts += self::ledger_facts( $needs['facts'], $post_type );
		}
		$found = [];
		if ( [] !== $needs['requests'] || [] !== $needs['candidates'] ) {
			[ $at, $there, $routes, $shown ] = self::lookup( $needs['requests'], $needs['candidates'], $post_type, $budget );
			$view->add_lookups( $needs['requests'], $at, $needs['candidates'], $there, $routes, $shown );
			$found = array_filter( array_merge( array_values( $at ), array_values( $there ) ), static fn( int $id ): bool => $id > 0 );
		}
		self::prime_with_ancestors( array_values( array_unique( array_merge( self::live_holders( $pending, $facts ), $found ) ) ) );
	}

	/**
	 * Returns the IDs of the posts outside the Trash that have one of the paths or
	 * their prefixes recorded.
	 *
	 * @param array<string,string>                                               $pending Current path of each run.
	 * @param array<string,array{live:int,held:bool,newest:bool,trashed:int[],target?:array{url:string,code:int}|null}> $facts   Ledger facts by path.
	 * @return int[]
	 */
	private static function live_holders( array $pending, array $facts ): array {
		$live = [];
		foreach ( $pending as $current ) {
			foreach ( self::prefixes( [ $current ] ) as $prefix ) {
				if ( ( $facts[ $prefix ]['live'] ?? 0 ) > 0 ) {
					$live[] = $facts[ $prefix ]['live'];
				}
			}
		}
		return $live;
	}

	/**
	 * Runs the rules for one path. The result is added to $result, unless data is
	 * missing.
	 *
	 * @param Prefetched_View     $view      View used by the rules.
	 * @param string              $start     Original path of the run.
	 * @param string              $post_type Post type name.
	 * @param bool                $requests  Whether to check that the path is a 404 first.
	 * @param array<string,array> $result    Results so far, with the keys `out`, `held` and `answers`; updated.
	 * @return string|null Path to continue from, or null when the run is finished.
	 */
	private static function run_one( Prefetched_View $view, string $start, string $post_type, bool $requests, array &$result ): ?string {
		$trace     = [];
		$temporary = false;
		$code      = Overrides::CODE_AUTOMATIC;
		$view->begin();
		try {
			// Redirects apply only to 404 requests.
			$target = ! $requests || $view->is_404( $start, $post_type ) ? Rules::resolve( $view, $post_type, $start, $temporary, $trace, $code ) : null;
			if ( null === $target && $requests && ! $view->knows( $start ) ) {
				// Look up the request before returning a result for it.
				$view->keep();
				return $start;
			}
			if ( null === $target ) {
				$result['out'][ $start ] = $view->knows( $start ) && ! $view->is_404( $start, $post_type ) ? self::NOT_404 : 0;
				return null;
			}
			if ( ! $view->guessed() ) {
				self::answer( $result, $start, $target, $code, $temporary );
				return null;
			}
		} catch ( OutOfBoundsException $unread ) {
			// The missing data is read before the next round.
			unset( $unread );
		} catch ( UnexpectedValueException $unknown ) {
			// It is unknown which post get_page_by_path() returns.
			unset( $unknown );
			$result['out'][ $start ] = self::UNKNOWN;
			return null;
		}
		$view->keep();
		return [] !== $trace ? (string) $trace[ count( $trace ) - 1 ][2] : $start;
	}

	/**
	 * Adds the result of a run.
	 *
	 * @param array<string,array> $result    Results so far; updated.
	 * @param string              $start     Original path of the run.
	 * @param WP_Post|string      $target    Post or URL that the path redirects to.
	 * @param int                 $code      Status code of the record, or Overrides::CODE_AUTOMATIC.
	 * @param bool                $temporary Whether a prefix is recorded on a trashed page.
	 */
	private static function answer( array &$result, string $start, WP_Post|string $target, int $code, bool $temporary ): void {
		$url                     = is_string( $target ) ? $target : '';
		$result['out'][ $start ] = '' !== $url ? self::URL : (int) $target->ID;
		if ( '' !== $url || Overrides::CODE_AUTOMATIC !== $code ) {
			$result['answers'][ $start ] = [
				'url'  => $url,
				'code' => $code,
			];
		}
		if ( $temporary ) {
			$result['held'][ $start ] = true;
		}
	}

	/**
	 * Returns what the ledger contains for each path, with one query: the newest
	 * holder that isn't in the Trash and its override, the trashed holders, and
	 * whether the newest record belongs to a trashed post.
	 *
	 * @param string[] $paths     Normalized paths.
	 * @param string   $post_type Post type name.
	 * @return array<string,array{live:int,held:bool,newest:bool,trashed:int[],target:array{url:string,code:int}|null}> Facts by path.
	 * @throws Read_Failed When the query failed.
	 */
	public static function ledger_facts( array $paths, string $post_type ): array {
		global $wpdb;

		$out     = [];
		$keys    = [];
		$targets = [];
		foreach ( $paths as $path ) {
			$out[ (string) $path ]                                       = [
				'live'    => 0,
				'held'    => false,
				'newest'  => false,
				'trashed' => [],
				'target'  => null,
			];
			$keys[ Ledger::key( $post_type, (string) $path ) ]           = (string) $path;
			$targets[ Ledger::target_key( $post_type, (string) $path ) ] = (string) $path;
		}
		if ( [] === $keys ) {
			return [];
		}
		$meta_keys = array_merge( array_keys( $keys ), array_keys( $targets ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WP_Query can't sort by meta ID or return meta rows.
		$answered = $wpdb->query(
			$wpdb->prepare(
				"SELECT pm.meta_key, pm.post_id, pm.meta_value, p.post_status FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key IN ( " . implode( ', ', array_fill( 0, count( $meta_keys ), '%s' ) ) . ' ) AND p.post_type = %s ORDER BY pm.meta_id DESC',
				array_merge( $meta_keys, [ $post_type ] )
			)
		);
		$rows     = Ledger::looked_up( $answered, static fn( array $rows ): array => $rows );

		$overrides = [];
		$out       = self::fold_rows( $out, $rows, $keys, $targets, $overrides );
		foreach ( $overrides as $path => $by_holder ) {
			$live = $out[ $path ]['live'];
			if ( $live > 0 && isset( $by_holder[ $live ] ) ) {
				$out[ $path ]['target'] = Overrides::from_store( $by_holder[ $live ] );
			}
		}
		return $out;
	}

	/**
	 * Combines the rows into facts for each path.
	 *
	 * @param array<string,array<string,mixed>> $out       Empty facts by path.
	 * @param array<int,array<string,string>>   $rows      Meta rows, newest first.
	 * @param array<string,string>              $keys      Paths by record key.
	 * @param array<string,string>              $targets   Paths by override key.
	 * @param array<string,array<int,mixed>>    $overrides Set to the stored overrides, by path and post ID.
	 * @return array<string,array<string,mixed>> Facts by path.
	 */
	private static function fold_rows( array $out, array $rows, array $keys, array $targets, array &$overrides ): array {
		$seen = [];
		foreach ( $rows as $row ) {
			if ( isset( $targets[ (string) $row['meta_key'] ] ) ) {
				$overrides[ $targets[ (string) $row['meta_key'] ] ][ (int) $row['post_id'] ] = maybe_unserialize( (string) $row['meta_value'] );
				continue;
			}
			$path = $keys[ (string) $row['meta_key'] ] ?? '';
			if ( '' === $path ) {
				continue;
			}
			if ( ! isset( $seen[ $path ] ) ) {
				$seen[ $path ]          = true;
				$out[ $path ]['newest'] = 'trash' === (string) $row['post_status'];
			}
			if ( 'trash' === (string) $row['post_status'] ) {
				$out[ $path ]['held']      = true;
				$out[ $path ]['trashed'][] = (int) $row['post_id'];
			} elseif ( 0 === $out[ $path ]['live'] ) {
				$out[ $path ]['live'] = (int) $row['post_id'];
			}
		}
		return $out;
	}

	/**
	 * Returns the paths and all of their prefixes without duplicates.
	 *
	 * @param string[] $paths Normalized paths.
	 * @return string[]
	 */
	public static function prefixes( array $paths ): array {
		$out = [];
		foreach ( $paths as $path ) {
			$segments = explode( '/', (string) $path );
			for ( $length = count( $segments ); $length >= 1; $length-- ) {
				$prefix = implode( '/', array_slice( $segments, 0, $length ) );
				if ( isset( $out[ $prefix ] ) ) {
					break;
				}
				$out[ $prefix ] = true;
			}
		}
		unset( $out[''] );
		return array_map( 'strval', array_keys( $out ) );
	}

	/**
	 * Returns the post outside the Trash that each old path belongs to, and whether
	 * it is below a trashed page.
	 *
	 * @param string[]                                $paths Normalized old paths.
	 * @param array<string,array{live:int,held:bool,newest:bool,trashed:int[],target?:array{url:string,code:int}|null}> $facts Facts from ledger_facts().
	 * @return array<string,array{id:int,trashed:bool}> Holders by path. Paths without a holder are left out.
	 */
	public static function holders( array $paths, array $facts ): array {
		$found = [];
		foreach ( $paths as $path ) {
			$live = $facts[ (string) $path ]['live'] ?? 0;
			if ( $live > 0 ) {
				$found[ (string) $path ] = $live;
			}
		}
		if ( [] === $found ) {
			return [];
		}

		self::prime_with_ancestors( array_values( array_unique( $found ) ) );
		$out = [];
		foreach ( $found as $path => $holder_id ) {
			$holder       = get_post( $holder_id );
			$out[ $path ] = [
				'id'      => $holder_id,
				'trashed' => ! $holder instanceof WP_Post || Paths::has_trashed_segment( Paths::uri( $holder ) ),
			];
		}
		return $out;
	}

	/**
	 * Looks up many paths like get_page_by_path(), using one query for posts and
	 * one for terms, or a few more for posts when many of them share the slugs. When
	 * several posts share a path, the result depends on the WordPress version, so
	 * get_page_by_path() itself is called.
	 *
	 * @param string[] $paths      Normalized paths to look up as requests, which also match attachments and archives.
	 * @param string[] $candidates Normalized paths to look up for the post type only.
	 * @param string   $post_type  Post type name.
	 * @param int      $budget     Remaining number of get_page_by_path() calls; updated.
	 * @return array{0:array<string,int>,1:array<string,int>,2:array<string,array{0:bool,1:string,2:string}>,3:array<string,array<string,bool>>} Post ID by path for requests and for candidates, the route of each request, and whether the content of each route exists.
	 */
	private static function lookup( array $paths, array $candidates, string $post_type, int &$budget ): array {
		[ $routes, $asked ] = self::routes( $paths, $post_type );
		$names              = self::names( array_merge( $paths, $candidates ), $asked );
		if ( [] === $names ) {
			return [ [], [], $routes, [] ];
		}

		$max  = self::POSTS_PER_SLUG * count( $names );
		$rows = self::named_rows( $names, self::types_read( $paths, $asked, $post_type ), $max + 1 );
		if ( count( $rows ) > $max ) {
			$rows = array_merge( self::routed_rows( $asked ), self::rows_by_level( array_merge( $paths, $candidates ), [] !== $paths ? [ $post_type, 'attachment' ] : [ $post_type ] ) );
		}
		$tree = [];
		foreach ( $rows as $row ) {
			$tree[ (int) $row['post_parent'] ][ $row['post_name'] ][ (int) $row['ID'] ] = $row['post_type'];
		}
		// Requests also match attachments; candidates match only the post type.
		[ $at, $unsure_at ]       = self::match( $paths, $tree, [ $post_type, 'attachment' ] );
		[ $there, $unsure_there ] = self::match( $candidates, $tree, [ $post_type ] );

		$at    = self::ask_core( $unsure_at, $at, $post_type, $budget );
		$there = self::ask_core( $unsure_there, $there, [ $post_type ], $budget );
		$shown = self::shown_posts( $asked, $rows );
		self::prime_found( array_merge( array_values( $at ), array_values( $there ) ), $shown );
		return [ $at, $there, $routes, self::viewable( $shown ) + self::terms( $asked ) ];
	}

	/**
	 * Returns the route of each path and the slugs that the routes need, by kind.
	 *
	 * @param string[] $paths     Normalized paths.
	 * @param string   $post_type Post type name.
	 * @return array{0:array<string,array{0:bool,1:string,2:string}>,1:array<string,array<string,true>>} Routes by path, and slugs by kind.
	 */
	private static function routes( array $paths, string $post_type ): array {
		$routes = [];
		$asked  = [];
		foreach ( array_unique( array_map( 'strval', $paths ) ) as $path ) {
			$routes[ $path ]   = Rules::route( $post_type, $path );
			[ , $kind, $slug ] = $routes[ $path ];
			if ( '' !== $slug ) {
				$asked[ $kind ][ $slug ] = true;
			}
		}
		return [ $routes, $asked ];
	}

	/**
	 * Returns all slugs to query: the segments of the paths, and the posts and
	 * attachments that the routes need.
	 *
	 * @param string[]                         $paths Normalized paths.
	 * @param array<string,array<string,true>> $asked Slugs by kind.
	 * @return string[]
	 */
	private static function names( array $paths, array $asked ): array {
		$names = [];
		foreach ( $paths as $path ) {
			foreach ( explode( '/', (string) $path ) as $name ) {
				$names[ $name ] = true;
			}
		}
		foreach ( array_keys( self::KIND_TYPES ) as $kind ) {
			$names += $asked[ $kind ] ?? [];
		}
		unset( $names[''] );
		return array_map( 'strval', array_keys( $names ) );
	}

	/**
	 * Returns the post types to query.
	 *
	 * @param string[]                         $paths     Normalized paths to look up as requests.
	 * @param array<string,array<string,true>> $asked     Slugs by kind.
	 * @param string                           $post_type Post type name.
	 * @return string[]
	 */
	private static function types_read( array $paths, array $asked, string $post_type ): array {
		if ( [] === $paths ) {
			return [ $post_type ];
		}
		return isset( $asked[ Rules::KIND_POST ] ) ? [ $post_type, 'attachment', 'post' ] : [ $post_type, 'attachment' ];
	}

	/**
	 * Queries the posts of the given types and slugs.
	 *
	 * @param string[] $names Slugs.
	 * @param string[] $types Post types.
	 * @param int      $limit Maximum number of rows.
	 * @return array<int,array<string,string>> Rows.
	 * @throws Read_Failed When the query failed.
	 */
	private static function named_rows( array $names, array $types, int $limit = PHP_INT_MAX ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_page_by_path() takes only one path; this query reads all of them.
		$answered = $wpdb->query(
			$wpdb->prepare(
				"SELECT ID, post_name, post_parent, post_type FROM {$wpdb->posts} WHERE post_name IN ( " . implode( ', ', array_fill( 0, count( $names ), '%s' ) ) . ' ) AND post_type IN ( ' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ' ) LIMIT %d',
				array_merge( $names, $types, [ $limit ] )
			)
		);
		return Ledger::looked_up( $answered, static fn( array $rows ): array => $rows );
	}

	/**
	 * Queries the posts and attachments that the routes need.
	 *
	 * @param array<string,array<string,true>> $asked Slugs by kind.
	 * @return array<int,array<string,string>> Rows.
	 * @throws Read_Failed When the query failed.
	 */
	private static function routed_rows( array $asked ): array {
		$names = self::names( [], $asked );
		return [] !== $names ? self::named_rows( $names, array_values( array_intersect_key( self::KIND_TYPES, $asked ) ) ) : [];
	}

	/**
	 * Queries posts that have the slugs of the paths, with one query per level from
	 * the top. Each reads only posts below those found on the level above.
	 *
	 * @param string[] $paths Normalized paths.
	 * @param string[] $types Post types.
	 * @return array<int,array<string,string>> Rows.
	 * @throws Read_Failed When a query failed.
	 */
	private static function rows_by_level( array $paths, array $types ): array {
		global $wpdb;

		$levels = [];
		foreach ( $paths as $path ) {
			foreach ( explode( '/', (string) $path ) as $depth => $name ) {
				$levels[ $depth ][ $name ] = true;
			}
		}
		unset( $levels[0][''] );
		$out     = [];
		$parents = [ 0 ];
		foreach ( $levels as $names ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_page_by_path() takes only one path; this query reads one level of all of them.
			$answered = $wpdb->query(
				$wpdb->prepare(
					"SELECT ID, post_name, post_parent, post_type FROM {$wpdb->posts} WHERE post_parent IN ( " . implode( ', ', array_fill( 0, count( $parents ), '%d' ) ) . ' ) AND post_name IN ( ' . implode( ', ', array_fill( 0, count( $names ), '%s' ) ) . ' ) AND post_type IN ( ' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ' )',
					array_merge( $parents, array_keys( $names ), $types )
				)
			);
			$rows     = Ledger::looked_up( $answered, static fn( array $rows ): array => $rows );
			$parents  = array_column( $rows, 'ID' );
			$out      = array_merge( $out, $rows );
			if ( [] === $parents ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Calls get_page_by_path() for paths that several posts share. Paths above the
	 * limit are set to UNKNOWN.
	 *
	 * @param string[]          $unsure    Paths to look up.
	 * @param array<string,int> $found     Post IDs by path.
	 * @param string|string[]   $post_type Post type argument of get_page_by_path(). A string also matches attachments.
	 * @param int               $budget    Remaining number of calls; updated.
	 * @return array<string,int> Post IDs by path.
	 */
	private static function ask_core( array $unsure, array $found, string|array $post_type, int &$budget ): array {
		foreach ( $unsure as $path ) {
			if ( $budget-- > 0 ) {
				$post = get_page_by_path( $path, OBJECT, $post_type );
				unset( $found[ $path ] );
				if ( $post instanceof WP_Post ) {
					$found[ $path ] = (int) $post->ID;
				}
			} else {
				$found[ $path ] = self::UNKNOWN;
			}
		}
		return $found;
	}

	/**
	 * Returns the IDs of the posts and attachments that the routes need.
	 *
	 * @param array<string,array<string,true>> $asked Slugs by kind.
	 * @param array<int,array<string,string>>  $rows  Rows of the posts.
	 * @return array<string,array<string,int[]>> Post IDs by kind and slug.
	 */
	private static function shown_posts( array $asked, array $rows ): array {
		$shown = [];
		foreach ( self::KIND_TYPES as $kind => $type ) {
			foreach ( array_keys( $asked[ $kind ] ?? [] ) as $slug ) {
				$shown[ $kind ][ (string) $slug ] = [];
			}
			foreach ( $rows as $row ) {
				if ( $type === $row['post_type'] && isset( $asked[ $kind ][ $row['post_name'] ] ) ) {
					$shown[ $kind ][ $row['post_name'] ][] = (int) $row['ID'];
				}
			}
		}
		return $shown;
	}

	/**
	 * Loads the posts into the cache, and the ancestors of the posts that the
	 * routes need. Whether an attachment is viewable depends on its parent.
	 *
	 * @param int[]                             $found Post IDs, or UNKNOWN.
	 * @param array<string,array<string,int[]>> $shown From shown_posts().
	 */
	private static function prime_found( array $found, array $shown ): void {
		$ids = array_values( array_unique( array_filter( $found, static fn( int $id ): bool => $id > 0 ) ) );
		if ( [] !== $ids ) {
			_prime_post_caches( $ids, false, false );
		}
		$others = [];
		foreach ( $shown as $by_slug ) {
			foreach ( $by_slug as $list ) {
				$others = array_merge( $others, $list );
			}
		}
		self::prime_with_ancestors( array_values( array_unique( $others ) ) );
	}

	/**
	 * Checks for each slug whether one of its posts is publicly viewable.
	 *
	 * @param array<string,array<string,int[]>> $shown From shown_posts().
	 * @return array<string,array<string,bool>> By kind and slug.
	 */
	private static function viewable( array $shown ): array {
		$out = [];
		foreach ( $shown as $kind => $by_slug ) {
			foreach ( $by_slug as $slug => $list ) {
				$out[ $kind ][ $slug ] = [] !== array_filter( $list, 'is_post_publicly_viewable' );
			}
		}
		return $out;
	}

	/**
	 * Checks which categories and tags exist, with one query. All are assumed to
	 * exist if the query fails.
	 *
	 * @param array<string,array<string,true>> $asked Slugs by kind.
	 * @return array<string,array<string,bool>> By kind and slug.
	 */
	private static function terms( array $asked ): array {
		$taxonomies = self::KIND_TAXONOMIES;
		$out        = [];
		$slugs      = [];
		foreach ( $taxonomies as $kind => $taxonomy ) {
			foreach ( array_keys( $asked[ $kind ] ?? [] ) as $slug ) {
				$out[ $kind ][ (string) $slug ] = false;
				$slugs[ (string) $slug ]        = true;
			}
		}
		if ( [] === $slugs ) {
			return [];
		}
		$terms = get_terms(
			[
				'taxonomy'               => array_values( $taxonomies ),
				'slug'                   => array_map( 'strval', array_keys( $slugs ) ),
				'hide_empty'             => false,
				'update_term_meta_cache' => false,
			]
		);
		if ( ! is_array( $terms ) ) {
			return array_map( static fn( array $by_slug ): array => array_fill_keys( array_keys( $by_slug ), true ), $out );
		}
		foreach ( $terms as $term ) {
			$kind = array_search( $term->taxonomy, $taxonomies, true );
			if ( false !== $kind && isset( $out[ $kind ][ $term->slug ] ) ) {
				$out[ $kind ][ $term->slug ] = true;
			}
		}
		return $out;
	}

	/**
	 * Matches paths to posts in the same way as get_page_by_path(). A post of the
	 * first type is preferred over the others.
	 *
	 * @param string[]                                           $paths Normalized paths.
	 * @param array<int,array<string,array<int,string>>>         $tree  Post types keyed by parent ID, slug and post ID.
	 * @param string[]                                           $types Post types to match.
	 * @return array{0:array<string,int>,1:string[]} Post IDs by path, and the paths shared by several posts.
	 */
	private static function match( array $paths, array $tree, array $types ): array {
		$out     = [];
		$unsure  = [];
		$parents = [];
		foreach ( array_unique( array_map( 'strval', $paths ) ) as $path ) {
			$found = self::full_matches( $path, $tree, $types, $parents );
			$first = array_keys( $found, $types[0], true );
			$ids   = [] !== $first ? $first : array_keys( $found );
			if ( count( $ids ) > 1 ) {
				$unsure[] = $path;
			} elseif ( [] !== $ids ) {
				$out[ $path ] = $ids[0];
			}
		}
		return [ $out, $unsure ];
	}

	/**
	 * Returns the posts whose full path matches.
	 *
	 * @param string                                     $path    Normalized path.
	 * @param array<int,array<string,array<int,string>>> $tree    Post types keyed by parent ID, slug and post ID.
	 * @param string[]                                   $types   Post types to match, also for the posts above.
	 * @param array<string,int[]>                        $parents IDs of the posts at each path above that have posts below them; updated.
	 * @return array<int,string> Post types by ID.
	 */
	private static function full_matches( string $path, array $tree, array $types, array &$parents ): array {
		$slugs = explode( '/', $path );
		$slug  = array_pop( $slugs );
		$above = implode( '/', $slugs );
		if ( [] !== $slugs ) {
			$parents[ $above ] ??= array_keys( array_intersect_key( self::full_matches( $above, $tree, $types, $parents ), $tree ) );
		}
		$found = [];
		foreach ( [] !== $slugs ? $parents[ $above ] : [ 0 ] as $parent ) {
			$found += array_intersect( $tree[ $parent ][ $slug ] ?? [], $types );
		}
		return $found;
	}

	/**
	 * Loads posts and all of their ancestors into the cache, with one query per
	 * level.
	 *
	 * @param int[] $ids Post IDs.
	 */
	public static function prime_with_ancestors( array $ids ): void {
		for ( $depth = 0; [] !== $ids && $depth < Subtree::WALK_DEPTH; $depth++ ) {
			_prime_post_caches( $ids, false, false );
			$parents = [];
			foreach ( $ids as $id ) {
				$post = get_post( $id );
				if ( $post instanceof WP_Post && (int) $post->post_parent > 0 ) {
					$parents[ (int) $post->post_parent ] = true;
				}
			}
			$ids = array_keys( $parents );
		}
	}
}
