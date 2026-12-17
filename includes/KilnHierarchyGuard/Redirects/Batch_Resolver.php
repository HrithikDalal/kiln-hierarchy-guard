<?php
/**
 * What the server serves, for many old paths at once, as a model of it tells.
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
 * Runs Rules for every path of a list of pairs on facts read ahead: the
 * ledger for every prefix in one query a round, get_page_by_path() for every
 * path in one query a round, and the posts found primed a level at a time.
 * No query grows with the number of paths. What WordPress shows at a path is
 * Rules::is_404()'s model of it, not a main query.
 */
final class Batch_Resolver {

	/**
	 * What served() answers for a path WordPress shows something at, by
	 * Rules::is_404(): a published page, a blog post, an attachment, an
	 * archive, or what a rule the model does not look into shows. No
	 * redirect reaches it.
	 */
	public const NOT_404 = -1;

	/**
	 * What lookup() answers for a path several posts share when core could
	 * not be asked any more. As a request it is taken as one of them showing
	 * there; as a rewritten path it ends the run, which is then not served.
	 */
	public const UNKNOWN = -2;

	/**
	 * What served() answers for a path a record's URL target answers: the
	 * URL is in the $chosen it sets.
	 */
	public const URL = -3;

	/**
	 * Most paths several posts share that core's own get_page_by_path() is asked about, per batch.
	 */
	public const FALLBACKS = 20;

	/**
	 * The post type the route kinds that ask for a post read, by kind.
	 */
	private const KIND_TYPES = [
		Rules::KIND_POST       => 'post',
		Rules::KIND_ATTACHMENT => 'attachment',
	];

	/**
	 * The taxonomy the route kinds that ask for an archive read, by kind.
	 */
	private const KIND_TAXONOMIES = [
		Rules::KIND_CATEGORY => 'category',
		Rules::KIND_TAG      => 'post_tag',
	];

	/**
	 * The page each path is redirected to, for every path at once, as far as
	 * a model of the server can tell it: the request must be a 404 by
	 * Rules::is_404(), and Rules::resolve() must lead to the page, on facts
	 * read ahead. Where the model cannot tell for sure, the path is not
	 * served. A path with more segments than the server's cap is not served,
	 * though whether something is shown there is still told. Every request
	 * is looked up before it is answered, so NOT_404 is exact: a path the
	 * rules lead nowhere is looked up too. The server tries a type whose
	 * rewrite prefix starts the request before this one, longest prefix
	 * first, so a path one of those resolves is that post's, or its URL
	 * target's, sent as that type's record says; so is a path this type's
	 * own answer leads nowhere that a type tried after it resolves. A
	 * redirected path is temporary when the server would answer it with a
	 * 302: a restore from the trash could still undo the move the redirect
	 * follows. A record's override is honoured as the server honours it: a
	 * URL target answers its exact old path with URL, and a chosen code is
	 * set in $chosen.
	 *
	 * @param string[]                                $paths     Normalized old paths: the count cap's, and one more per block.
	 * @param string                                  $post_type Post type name.
	 * @param array<string,array{live:int,held:bool,newest:bool,trashed:int[],target?:array{url:string,code:int}|null}> $facts     Ledger facts read so far, by path; more are added, for every path.
	 * @param array<string,true>|null                 $temporary Set to the redirected paths that are temporary.
	 * @param array<string,array{url:string,code:int}>|null $chosen Set to the URL target and the chosen code of each path the deciding record answers with an override.
	 * @return array<string,int> Post ID by path, a post of another type when the server tries that type first or, when this type's own answer leads nowhere, after it; 0 for none, NOT_404 when something is shown there, URL for a URL target.
	 */
	public static function served( array $paths, string $post_type, array &$facts, ?array &$temporary = null, ?array &$chosen = null ): array {
		$out     = [];
		$held    = [];
		$answers = [];
		$ours    = self::within_room( self::run( $paths, $post_type, $facts, true, $held, $answers ), $post_type, $out );
		$found   = self::decided_around( $ours, $post_type, $held, $answers );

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
	 * The answers for the paths the server may redirect: those not too deep
	 * for the type's room (Server::too_deep()). The server redirects no
	 * deeper request, so each of those is answered NOT_404 when something
	 * is shown there, else 0, and goes no further.
	 *
	 * @param array<string,int> $ours      This type's answers, by path.
	 * @param string            $post_type Post type name.
	 * @param array<string,int> $out       Answers by path; one is added for each path past the room.
	 * @return array<string,int> The answers for the paths within it.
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
	 * What each path the type's records answer leads to among the types the
	 * server tries around this one: a post of another type, or its URL
	 * target, when one tried before it redirects there, 0 when one may;
	 * else this type's own answer; and when that is 0, what the first type
	 * tried after it that leads anywhere answers, as the server goes on
	 * past a type that leads nowhere. Where another type decides, its
	 * record's chosen code and URL target, and whether a page in the trash
	 * holds a prefix it used, replace this type's.
	 *
	 * @param array<string,int>                        $found     This type's answers, by path.
	 * @param string                                   $post_type Post type name.
	 * @param array<string,true>                       $held      Paths led through a prefix a page in the trash holds; updated.
	 * @param array<string,array{url:string,code:int}> $answers   URL targets and chosen codes, by path; updated.
	 * @return array<string,int> The answers, by path.
	 */
	private static function decided_around( array $found, string $post_type, array &$held, array &$answers ): array {
		[ $around, $asks ] = self::tried_around( $found, $post_type );
		$resolved          = [];
		$how               = [];
		foreach ( $asks as $type => $by_path ) {
			$other             = [];
			$resolved[ $type ] = self::run( array_map( 'strval', array_keys( $by_path ) ), (string) $type, $other, false, $how[ $type ]['held'], $how[ $type ]['answers'] );
		}
		foreach ( $around as $start => $candidates ) {
			$by              = null;
			$found[ $start ] = self::first_around( $candidates, $resolved, $found[ $start ], $by );
			if ( null !== $by ) {
				// Another type's record decides how the server sends it.
				[ $type, $path ] = $by;
				unset( $held[ $start ], $answers[ $start ] );
				$held    += isset( $how[ $type ]['held'][ $path ] ) ? [ $start => true ] : [];
				$answers += isset( $how[ $type ]['answers'][ $path ] ) ? [ $start => $how[ $type ]['answers'][ $path ] ] : [];
			}
		}
		return $found;
	}

	/**
	 * The candidates the server tries around this type's own, for each path
	 * that leads to a post or URL, or to nothing, and every path of each
	 * other type to ask. Those after this type's own are asked only for a
	 * path its own answer leads nowhere: the server never reaches them for
	 * the others.
	 *
	 * @param array<string,int> $found     This type's answers, by path.
	 * @param string            $post_type Post type name.
	 * @return array{0:array<string,array{0:array<int,array{0:string,1:string}>,1:bool,2:array<int,array{0:string,1:string}>}>,1:array<string,array<string,true>>} By path, the candidates before, whether this type's own is tried, and the candidates after; the paths to ask by type.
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
	 * The type and path candidates the server tries for a request
	 * (Server::candidates()), split at this type's own: those before it,
	 * whether it is among them, and those after it.
	 *
	 * @param string $post_type Post type name.
	 * @param string $start     Normalized old path.
	 * @return array{0:array<int,array{0:string,1:string}>,1:bool,2:array<int,array{0:string,1:string}>}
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
	 * What a path leads to among the candidates around this type's own: the
	 * first tried before it that leads anywhere, or may; else this type's
	 * own answer; when that is 0, the first tried after it that leads
	 * anywhere, or may.
	 *
	 * @param array{0:array<int,array{0:string,1:string}>,1:bool,2:array<int,array{0:string,1:string}>} $candidates From candidates_around().
	 * @param array<string,array<string,int>> $resolved What each candidate leads to, by type and path.
	 * @param int                             $own      This type's answer.
	 * @param array{0:string,1:string}|null   $by       Set to the type and path of the candidate that decides, if one does.
	 * @return int
	 */
	private static function first_around( array $candidates, array $resolved, int $own, ?array &$by ): int {
		[ $before, $tried, $after ] = $candidates;
		$answer                     = self::first_of( $before, $resolved, $tried ? $own : 0, $by );
		return null === $by && 0 === $answer ? self::first_of( $after, $resolved, 0, $by ) : $answer;
	}

	/**
	 * What a path leads to when the server tries other candidates, before
	 * this type's own or after it: the first of them that leads anywhere
	 * decides, as a post of that type or URL for its URL target, or 0 when
	 * it may; when none does, the answer given.
	 *
	 * @param array<int,array{0:string,1:string}> $tried    The candidates to try, in order.
	 * @param array<string,array<string,int>>     $resolved What each leads to, by type and path.
	 * @param int                                 $target   This type's answer, or 0 when it is not tried.
	 * @param array{0:string,1:string}|null       $by       Set to the type and path of the candidate that decides, if one does.
	 * @return int
	 */
	private static function first_of( array $tried, array $resolved, int $target, ?array &$by = null ): int {
		foreach ( $tried as [ $type, $path ] ) {
			$first = $resolved[ $type ][ $path ] ?? self::UNKNOWN;
			if ( 0 !== $first ) {
				// The server redirects there first, or may: not here.
				$by = [ $type, $path ];
				return $first > 0 || self::URL === $first ? $first : 0;
			}
		}
		return $target;
	}

	/**
	 * The paths the server answers with a 302, as Resolver::resolve() tells
	 * it: a prefix the rules used is held by a page in the trash, or the
	 * target or a page above it sits where the trash flow moved it. One query.
	 *
	 * @param array<string,int[]> $chains Each path's target and the pages above it, by path.
	 * @param array<string,true>  $held   Paths whose rules used a prefix a page in the trash holds.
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
	 * Rules::resolve() for every path at once, after Rules::is_404() when
	 * $requests: each run of the rules that asks for a fact not read yet
	 * stops; the facts every run asked for are read in one query, ledger
	 * facts or path lookups, and the runs start again. The paths go round by
	 * round together, so each round costs one ledger query, one
	 * get_page_by_path() lookup for every rewritten path, the request lookups
	 * with the first, and the posts found primed a level at a time. A run
	 * that reaches a rewritten path core could not be asked about any more
	 * ends UNKNOWN, as does one the waves do not finish.
	 *
	 * @param string[]                                $paths     Normalized old paths.
	 * @param string                                  $post_type Post type name.
	 * @param array<string,array{live:int,held:bool,newest:bool,trashed:int[]}> $facts     Ledger facts read so far, by path; more are added.
	 * @param bool                                    $requests  Whether each path is a request that must be a 404 first.
	 * @param array<string,true>|null                 $held      Set to the paths led to a post or URL through a prefix a page in the trash holds.
	 * @param array<string,array{url:string,code:int}>|null $answers Set to each answered path's URL target and chosen code, where it has either.
	 * @return array<string,int> Post ID by path; 0 for none, NOT_404 when something is shown there, URL for a URL target, UNKNOWN when it cannot be told.
	 */
	private static function run( array $paths, string $post_type, array &$facts, bool $requests, ?array &$held = null, ?array &$answers = null ): array {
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

		$budget = self::FALLBACKS;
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
	 * Reads what the last wave of runs asked for: ledger facts in one query,
	 * the request and candidate lookups in one more, and primes the live
	 * posts that hold a prefix of the path each run rewrites next and the
	 * posts found, with the pages above them.
	 *
	 * @param Prefetched_View                                                    $view      The runs' view.
	 * @param string                                                             $post_type Post type name.
	 * @param array<string,array{live:int,held:bool,newest:bool,trashed:int[]}> $facts     Ledger facts read so far, by path, shared with the view; more are added.
	 * @param int                                                                $budget    How many more times core may be asked; lowered.
	 * @param array<string,string>                                               $pending   The path each run rewrites next, by the path it started from.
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
	 * The live posts the ledger has holding a prefix of each path.
	 *
	 * @param array<string,string>                                               $pending The path each run rewrites next.
	 * @param array<string,array{live:int,held:bool,newest:bool,trashed:int[]}> $facts   Ledger facts read so far, by path.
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
	 * One run of the rules for one path, on the facts read so far. A run
	 * that is decided adds its answer to $result; one that asked for a fact
	 * not read yet, or answered a request lookup it has not read yet, goes on
	 * in the next wave from the path it rewrote last.
	 *
	 * @param Prefetched_View     $view      The runs' view.
	 * @param string              $start     The path the run started from.
	 * @param string              $post_type Post type name.
	 * @param bool                $requests  Whether the path is a request that must be a 404 first.
	 * @param array<string,array> $result    Answers, temporary paths and chosen overrides so far, by path: out, held and answers, as run() returns and sets them.
	 * @return string|null The path the run goes on from, or null once it is decided.
	 */
	private static function run_one( Prefetched_View $view, string $start, string $post_type, bool $requests, array &$result ): ?string {
		$trace     = [];
		$temporary = false;
		$code      = Overrides::CODE_AUTOMATIC;
		$view->begin();
		try {
			// Only a 404 reaches the resolver.
			$target = ! $requests || $view->is_404( $start, $post_type ) ? Rules::resolve( $view, $post_type, $start, $temporary, $trace, $code ) : null;
			if ( null === $target && $requests && ! $view->knows( $start ) ) {
				// Something may be shown there: the request is looked up before it is answered.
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
			// The facts it asked for are read next; it runs again then.
			unset( $unread );
		} catch ( UnexpectedValueException $unknown ) {
			// Which of the posts at a rewritten path core finds is not known: that ends it.
			unset( $unknown );
			$result['out'][ $start ] = self::UNKNOWN;
			return null;
		}
		$view->keep();
		return [] !== $trace ? (string) $trace[ count( $trace ) - 1 ][2] : $start;
	}

	/**
	 * Adds a run's answer: the post or URL it leads to, the URL target and
	 * code it chose where it has either, and whether it is temporary.
	 *
	 * @param array<string,array> $result    Answers so far; see run_one().
	 * @param string              $start     The path the run started from.
	 * @param WP_Post|string      $target    The post, or the URL of a URL target.
	 * @param int                 $code      The code chosen, or Overrides::CODE_AUTOMATIC.
	 * @param bool                $temporary Whether a prefix the rules used is held by a page in the trash.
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
	 * What the ledger says about each path, the way Ledger::find(),
	 * Ledger::held_in_trash(), Ledger::newest_in_trash() and
	 * Ledger::target() read it: the newest post of the type not in the trash
	 * that holds it, whether a post in the trash holds it, whether the newest
	 * entry is one, which posts in the trash hold it, and the override beside
	 * the live holder's record. One query, through Ledger::looked_up(): one
	 * that failed is thrown, so no list is built, or cached, on it.
	 *
	 * @param string[] $paths     Normalized paths, at most a few per pair listed.
	 * @param string   $post_type Post type name.
	 * @return array<string,array{live:int,held:bool,newest:bool,trashed:int[],target:array{url:string,code:int}|null}> Facts by path, for every path asked about.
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
		$placeholders = implode( ',', array_fill( 0, count( $keys ) + count( $targets ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders holds only %s, two per path listed or prefix of one (its entry and its override), bounded by the count cap and one own old path per block; a range on the meta_key index.
		$rows = Ledger::looked_up( $wpdb->query( $wpdb->prepare( "SELECT pm.meta_key, pm.post_id, pm.meta_value, p.post_status FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key IN ( {$placeholders} ) AND p.post_type = %s ORDER BY pm.meta_id DESC", ...array_merge( array_keys( $keys ), array_keys( $targets ), [ $post_type ] ) ) ), static fn( array $rows ): array => $rows );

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
	 * Folds the ledger's rows, newest first, into each path's facts: the
	 * newest holder not in the trash, whether one in the trash holds it,
	 * whether the newest entry is one, and which do. Override rows are set
	 * aside by path and holder.
	 *
	 * @param array<string,array<string,mixed>> $out       Blank facts by path.
	 * @param array<int,array<string,string>>   $rows      Rows, newest first.
	 * @param array<string,string>              $keys      Path by entry key.
	 * @param array<string,string>              $targets   Path by override key.
	 * @param array<string,array<int,mixed>>    $overrides Set to the stored overrides, by path and holder.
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
	 * Every path and each of its shorter prefixes, once.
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
	 * The live post each old path leads to in the ledger, the one the resolver
	 * picks: the newest entry among posts not in the trash, and whether it sits
	 * under a page in the trash, which makes the resolver pass over it.
	 *
	 * @param string[]                                $paths Normalized old paths.
	 * @param array<string,array{live:int,held:bool,newest:bool,trashed:int[]}> $facts From ledger_facts(), for these paths.
	 * @return array<string,array{id:int,trashed:bool}> Holder by path; a path no live post holds is absent.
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
	 * get_page_by_path() for many paths in one query, two ways: as the main
	 * query looks a request up, for the type and attachments, where a post of
	 * the type wins over an attachment; and as the resolver looks a candidate
	 * up, for the type alone. Between two posts at one full path core's row
	 * order decides, and WordPress versions order the rows differently, so
	 * core's own get_page_by_path() is asked, at most $budget times; past
	 * that the path counts as UNKNOWN, as a request and as a candidate.
	 * Each request path is routed by the rewrite rules (Rules::route()), and
	 * what the rule after the page rule asks for is read too: blog posts and
	 * attachments by slug in the same query, categories and tags in one more.
	 * The posts found are primed.
	 *
	 * @param string[] $paths      Normalized paths, looked up as a request is.
	 * @param string[] $candidates Normalized paths, looked up as the resolver does.
	 * @param string   $post_type  Post type name.
	 * @param int      $budget     How many more times core may be asked; lowered.
	 * @return array{0:array<string,int>,1:array<string,int>,2:array<string,array{0:bool,1:string,2:string}>,3:array<string,array<string,bool>>} Post ID by path for each, a path no post uses now absent; each request path's route; and whether what the routes ask for is there, by kind and slug.
	 */
	private static function lookup( array $paths, array $candidates, string $post_type, int &$budget ): array {
		[ $routes, $asked ] = self::routes( $paths, $post_type );
		$names              = self::names( array_merge( $paths, $candidates ), $asked );
		if ( [] === $names ) {
			return [ [], [], $routes, [] ];
		}

		$rows  = self::named_rows( $names, self::types_read( $paths, $asked, $post_type ) );
		$named = [];
		foreach ( $rows as $id => $row ) {
			$named[ (string) $row->post_name ][ (int) $id ] = $row;
		}
		[ $at, $unsure_at ]       = self::match( $paths, $rows, $named, $post_type, true );
		[ $there, $unsure_there ] = self::match( $candidates, $rows, $named, $post_type, false );
		// As a request a path is looked up for the type and attachments, as a candidate for the type alone.
		$at    = self::ask_core( $unsure_at, $at, $post_type, $budget );
		$there = self::ask_core( $unsure_there, $there, [ $post_type ], $budget );

		$shown = self::shown_posts( $asked, $named );
		self::prime_found( array_merge( array_values( $at ), array_values( $there ) ), $shown );
		return [ $at, $there, $routes, self::viewable( $shown ) + self::terms( $asked ) ];
	}

	/**
	 * How the rewrite rules route each request path (Rules::route()), and
	 * the slugs those routes ask for, by kind.
	 *
	 * @param string[] $paths     Normalized paths, looked up as a request is.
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
	 * The slugs to read: every segment of the paths, and the slugs of the
	 * blog posts and attachments the routes ask for.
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
	 * The post types the rows are read for: the type, with attachments and,
	 * when a route asks for a blog post, posts, where requests are looked up.
	 *
	 * @param string[]                         $paths     Normalized paths, looked up as a request is.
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
	 * The rows of the types read whose slug is one of the names, by ID, in
	 * the order core's query reads them on the post_name index.
	 *
	 * @param string[] $names Slugs.
	 * @param string[] $types Post types.
	 * @return array<int,object> Rows by ID.
	 * @throws Read_Failed When the read failed, so no list is built, or kept, on it.
	 */
	private static function named_rows( array $names, array $types ): array {
		global $wpdb;

		$placeholders = implode( ',', array_fill( 0, count( $names ), '%s' ) );
		$type_list    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders and $type_list hold only %s, one per segment of the paths and slug a rule asks for and one per post type; core's get_page_by_path() query for every path at once, on the post_name index.
		$rows = Ledger::looked_up( $wpdb->query( $wpdb->prepare( "SELECT ID, post_name, post_parent, post_type FROM {$wpdb->posts} WHERE post_name IN ( {$placeholders} ) AND post_type IN ( {$type_list} )", ...array_merge( $names, $types ) ) ), static fn( array $rows ): array => array_combine( array_map( 'intval', array_column( $rows, 'ID' ) ), array_map( static fn( array $row ): object => (object) $row, $rows ) ) );
		// Core's own query reads one slug's rows by ID on the post_name index, and its loop keeps the first or the last.
		ksort( $rows );
		return $rows;
	}

	/**
	 * Core's own get_page_by_path() for the paths where the row order decides
	 * between two posts at one full path, at most $budget times; past that
	 * the path counts as UNKNOWN.
	 *
	 * @param string[]          $unsure    Paths to ask about.
	 * @param array<string,int> $found     Post ID by path so far.
	 * @param string|string[]   $post_type The type, which core reads with attachments, or the types alone.
	 * @param int               $budget    How many more times core may be asked; lowered.
	 * @return array<string,int> Post ID by path; a path no post uses now is absent.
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
	 * The blog posts and attachments the routes ask for, by kind and slug.
	 *
	 * @param array<string,array<string,true>>  $asked Slugs by kind.
	 * @param array<string,array<int,object>>   $named Rows by slug, by ID within a slug.
	 * @return array<string,array<string,int[]>> Post IDs by kind and slug.
	 */
	private static function shown_posts( array $asked, array $named ): array {
		$shown = [];
		foreach ( self::KIND_TYPES as $kind => $type ) {
			foreach ( array_keys( $asked[ $kind ] ?? [] ) as $slug ) {
				$shown[ $kind ][ (string) $slug ] = [];
				foreach ( $named[ (string) $slug ] ?? [] as $id => $row ) {
					if ( $type === (string) $row->post_type ) {
						$shown[ $kind ][ (string) $slug ][] = (int) $id;
					}
				}
			}
		}
		return $shown;
	}

	/**
	 * Primes the posts found at the paths, and the blog posts and attachments
	 * the routes ask for with the pages above them: an attachment is viewable
	 * as its parent is.
	 *
	 * @param int[]                             $found Post IDs found at the paths, UNKNOWN or 0 included.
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
	 * Whether anyone can view one of the posts the routes ask for, by kind and slug.
	 *
	 * @param array<string,array<string,int[]>> $shown From shown_posts().
	 * @return array<string,array<string,bool>>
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
	 * Whether the categories and tags the rules ask for exist, in one query:
	 * an archive is shown for a term with no posts too. When they cannot be
	 * read, each is taken to exist.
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
	 * The matching loop of get_page_by_path() for each path, on rows already read.
	 *
	 * @param string[]                        $paths       Normalized paths.
	 * @param array<int,object>               $rows        Rows by ID.
	 * @param array<string,array<int,object>> $named       The same rows by slug, by ID within a slug.
	 * @param string                          $post_type   Post type name.
	 * @param bool                            $attachments Whether attachments take part, a post of the type winning over them; otherwise the type alone does.
	 * @return array{0:array<string,int>,1:string[]} Post ID by path, and the paths where the row order decides between full matches.
	 */
	private static function match( array $paths, array $rows, array $named, string $post_type, bool $attachments ): array {
		$out    = [];
		$unsure = [];
		$types  = $attachments ? [ $post_type, 'attachment' ] : [ $post_type ];
		foreach ( array_unique( array_map( 'strval', $paths ) ) as $path ) {
			[ $found, $several ] = self::decide( self::full_matches( $path, $rows, $named, $types ), $post_type, $attachments );
			if ( $several ) {
				$unsure[] = $path;
			}
			if ( $found > 0 ) {
				$out[ $path ] = $found;
			}
		}
		return [ $out, $unsure ];
	}

	/**
	 * The posts at a full path, by type, in the order the rows were read: each
	 * row with the path's last slug whose parents, climbed as core climbs
	 * them, spell the rest of it up to the top level.
	 *
	 * @param string                          $path  Normalized path.
	 * @param array<int,object>               $rows  Rows by ID.
	 * @param array<string,array<int,object>> $named The same rows by slug, by ID within a slug.
	 * @param string[]                        $types The post types that take part.
	 * @return array<string,int[]> Post IDs by type.
	 */
	private static function full_matches( string $path, array $rows, array $named, array $types ): array {
		$segments = explode( '/', $path );
		$matches  = [];
		foreach ( $named[ (string) end( $segments ) ] ?? [] as $page ) {
			if ( in_array( (string) $page->post_type, $types, true ) && self::climbs_to_top( $page, $rows, $segments, $types ) ) {
				$matches[ (string) $page->post_type ][] = (int) $page->ID;
			}
		}
		return $matches;
	}

	/**
	 * Whether a row's parents spell its path up to the top level, climbed as
	 * get_page_by_path() climbs them: only through rows of the path's own
	 * slugs and types.
	 *
	 * @param object            $page     The row with the path's last slug.
	 * @param array<int,object> $rows     Rows by ID.
	 * @param string[]          $segments The path's segments.
	 * @param string[]          $types    The post types that take part.
	 * @return bool
	 */
	private static function climbs_to_top( object $page, array $rows, array $segments, array $types ): bool {
		$reversed = array_reverse( $segments );
		$count    = 0;
		$up       = $page;
		while ( 0 !== (int) $up->post_parent ) {
			$parent = $rows[ (int) $up->post_parent ] ?? null;
			// Core only climbs through rows of the path's own slugs and types.
			if ( null === $parent || ! in_array( (string) $parent->post_name, $segments, true ) || ! in_array( (string) $parent->post_type, $types, true ) ) {
				break;
			}
			++$count;
			if ( ! isset( $reversed[ $count ] ) || (string) $parent->post_name !== $reversed[ $count ] ) {
				break;
			}
			$up = $parent;
		}
		return 0 === (int) $up->post_parent && count( $reversed ) === $count + 1 && (string) $up->post_name === $reversed[ $count ];
	}

	/**
	 * Which of the posts at a full path core's loop keeps: as a request a
	 * post of the type over any attachment; as a candidate any match. Where
	 * two of those are left, core's row order decides, which differs between
	 * WordPress versions.
	 *
	 * @param array<string,int[]> $matches     Post IDs by type, from full_matches().
	 * @param string              $post_type   Post type name.
	 * @param bool                $attachments Whether the path is looked up as a request.
	 * @return array{0:int,1:bool} The post kept, 0 for none, and whether the order decides.
	 */
	private static function decide( array $matches, string $post_type, bool $attachments ): array {
		$first    = $attachments && isset( $matches[ $post_type ] );
		$deciding = $first ? $matches[ $post_type ] : array_merge( [], ...array_values( $matches ) );
		$found    = 0;
		if ( [] !== $deciding ) {
			$found = $first ? $deciding[0] : (int) end( $deciding );
		}
		return [ $found, count( $deciding ) > 1 ];
	}

	/**
	 * Primes posts and their ancestors, one query per level at most.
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
