<?php
/**
 * Lists every redirect.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Redirects;

use Generator;
use KilnHierarchyGuard\Former_Paths;
use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Read_Failed;
use KilnHierarchyGuard\Recent_Records;
use KilnHierarchyGuard\Root_List;
use KilnHierarchyGuard\Subtree;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the list of all exact old URLs that the server redirects in
 * Settings::MODE_REDIRECT, in any mode. Each recorded or former path of a page
 * gives that path, the paths of the page's current subpages below it, and the
 * same paths below earlier paths of the pages above it. Batch_Resolver then
 * decides which of these paths redirect, and where to.
 */
final class All_Pairs {

	/**
	 * Maximum number of redirects in the list.
	 */
	public const MAX = 50000;

	/**
	 * Number of pages read at a time.
	 */
	public const BATCH = 200;

	/**
	 * Number of paths resolved at a time.
	 */
	private const PATHS = 500;

	/**
	 * Maximum number of redirects to return.
	 *
	 * @var int
	 */
	private int $max;

	/**
	 * Number of pages to read at a time.
	 *
	 * @var int
	 */
	private int $batch;

	/**
	 * Post types and paths already returned by grouped().
	 *
	 * @var array<string,true>
	 */
	private array $tried = [];

	/**
	 * Old URLs already returned.
	 *
	 * @var array<string,true>
	 */
	private array $listed = [];

	/**
	 * Constructor.
	 *
	 * @param int $max   Maximum number of redirects to return.
	 * @param int $batch Number of pages to read at a time.
	 */
	public function __construct( int $max = self::MAX, int $batch = self::BATCH ) {
		$this->max   = $max;
		$this->batch = $batch;
	}

	/**
	 * Checks whether the list could reach its maximum: whether there are more
	 * combinations of a listed record and a published page than that.
	 *
	 * @return bool
	 */
	public static function can_reach_max(): bool {
		$combinations = 0;
		foreach ( Post_Types::supported() as $type ) {
			$records       = count( Recent_Records::newest( [ $type ] )['ids'] ) + count( Root_List::paths( $type ) );
			$combinations += $records * (int) ( wp_count_posts( $type )->publish ?? 0 );
		}
		return $combinations > self::MAX;
	}

	/**
	 * Returns all redirects in batches, with URLs relative to the home URL. In each
	 * post type, the pages with the newest paths come first, URLs that need the paths
	 * of several pages follow, and redirects without a page are last. Clears the
	 * runtime cache before returning each batch.
	 *
	 * @return Generator<int,array<int,array{old:string,new:string,temporary:bool}>>
	 * @throws Read_Failed When a query failed.
	 */
	public function batches(): Generator {
		$this->tried  = [];
		$this->listed = [];
		$errors       = self::query_errors();
		foreach ( Paths::pretty() ? Post_Types::supported() : [] as $type ) {
			foreach ( $this->groups( $type ) as $group ) {
				$pairs = $this->pairs( $group );
				self::check_queries( $errors );
				self::free_memory();
				if ( [] !== $pairs ) {
					yield $pairs;
				}
				if ( count( $this->listed ) >= $this->max ) {
					return;
				}
			}
		}
		self::check_queries( $errors );
	}

	/**
	 * Clears the runtime cache, which has the content of every page read so far.
	 */
	private static function free_memory(): void {
		if ( wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}

	/**
	 * Throws when more queries on posts and their meta have failed than before.
	 *
	 * @param int $before Earlier result of query_errors().
	 * @throws Read_Failed When there are more.
	 */
	private static function check_queries( int $before ): void {
		if ( self::query_errors() > $before ) {
			throw new Read_Failed( 'A page could not be read.' );
		}
	}

	/**
	 * Returns the number of failed queries on posts and their meta. WordPress
	 * returns an empty result for these.
	 *
	 * @return int
	 */
	private static function query_errors(): int {
		global $wpdb, $EZSQL_ERROR; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Core's variable.

		$tables = '/\b(?:' . preg_quote( $wpdb->posts, '/' ) . '|' . preg_quote( $wpdb->postmeta, '/' ) . ')\b/';
		return count( array_filter( (array) $EZSQL_ERROR, static fn( $error ): bool => is_array( $error ) && 1 === preg_match( $tables, (string) $error['query'] ) ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Core's variable.
	}

	/**
	 * Returns the paths of a post type to resolve, in groups.
	 *
	 * @param string $type Post type name.
	 * @return Generator<int,array<int,array{type:string,path:string,holder:int}>>
	 * @throws Read_Failed When a query failed.
	 */
	private function groups( string $type ): Generator {
		$pages = array_chunk( $this->pages( $type ), $this->batch );
		foreach ( [ false, true ] as $earlier ) {
			foreach ( $pages as $ids ) {
				$paths = Former_Paths::of( $ids );
				yield from $this->grouped( $this->with_subpages( $earlier ? self::earlier( $paths, $type ) : $paths, $type ) );
				self::free_memory();
			}
		}
		$alone = [
			'type'   => $type,
			'holder' => 0,
		];
		yield from $this->grouped( array_map( static fn( string $path ): array => $alone + [ 'path' => $path ], array_reverse( Root_List::lookup_paths( $type ) ) ) );
	}

	/**
	 * Returns the IDs of the pages with recorded or former paths, those with the
	 * newest first.
	 *
	 * @param string $type Post type name.
	 * @return int[]
	 * @throws Read_Failed When the query failed.
	 */
	private function pages( string $type ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WP_Query can't sort by meta ID.
		$answered = $wpdb->query(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.post_type = %s AND ( pm.meta_key LIKE %s OR pm.meta_key LIKE %s ) GROUP BY p.ID ORDER BY MAX( pm.meta_id ) DESC LIMIT %d",
				$type,
				$wpdb->esc_like( Ledger::KEY_PREFIX ) . '%',
				$wpdb->esc_like( Former_Paths::PREFIX ) . '%',
				$this->max
			)
		);
		return self::ids( $answered );
	}

	/**
	 * Returns the post IDs that a query found.
	 *
	 * @param mixed $answered Return value of $wpdb->query().
	 * @return int[]
	 * @throws Read_Failed When the query failed.
	 */
	private static function ids( $answered ): array {
		return Ledger::looked_up( $answered, static fn( array $rows ): array => array_map( 'intval', array_column( $rows, 'ID' ) ) );
	}

	/**
	 * Groups paths by post type, up to the number to resolve at a time. The post type
	 * and path are those that the server tries first for the same URL: they differ when
	 * a page's path starts with the rewrite prefix of another post type. Paths that
	 * were returned before are left out.
	 *
	 * @param iterable<array{type:string,path:string,holder:int}> $paths The paths.
	 * @return Generator<int,array<int,array{type:string,path:string,holder:int}>>
	 */
	private function grouped( iterable $paths ): Generator {
		$groups = [];
		foreach ( $paths as $path ) {
			[ $path['type'], $path['path'] ] = Server::candidates( Rules::request_path( $path['type'], $path['path'] ) )[0] ?? [ $path['type'], $path['path'] ];

			$type = $path['type'];
			$key  = $type . ':' . $path['path'];
			if ( isset( $this->tried[ $key ] ) ) {
				continue;
			}
			$this->tried[ $key ] = true;
			$groups[ $type ][]   = $path;
			if ( count( $groups[ $type ] ) >= self::PATHS ) {
				yield $groups[ $type ];
				unset( $groups[ $type ] );
			}
		}
		yield from array_values( $groups );
	}

	/**
	 * Returns the paths that the server first rewrites to one of the given paths. For
	 * example, when a page moved from `old` to `new`, `new/team` gives `old/team`. The
	 * server rewrites a path up to Rules::MAX_ROUNDS times.
	 *
	 * @param array<int,array<string,mixed>> $paths Result of Former_Paths::of().
	 * @param string                         $type  Post type name.
	 * @return array<int,array<string,mixed>> In the same format.
	 * @throws Read_Failed When a query failed.
	 */
	private static function earlier( array $paths, string $type ): array {
		$out = [];
		for ( $round = 1; [] !== $paths && $round < Rules::MAX_ROUNDS; $round++ ) {
			$parents = array_map( 'dirname', array_column( $paths, 'path' ) );
			$above   = self::paths_of_pages_at( Batch_Resolver::prefixes( array_diff( $parents, [ '.' ] ) ), $type );
			$next    = [];
			foreach ( $paths as $path ) {
				// A page is never below itself. A path marked `below` isn't its holder's own.
				$pages = ( $path['below'] ? [] : [ $path['holder'] => true ] ) + ( $path['pages'] ?? [] );
				foreach ( Batch_Resolver::prefixes( [ dirname( $path['path'] ) ] ) as $prefix ) {
					foreach ( array_diff_key( $above[ $prefix ] ?? [], $pages ) as $page => $others ) {
						foreach ( $others as $other ) {
							$one = $other . substr( $path['path'], strlen( $prefix ) );

							$next[ $path['holder'] . ':' . $one ] = [
								'path'  => $one,
								'pages' => $pages + [ $page => true ],
							] + $path;
						}
					}
				}
			}
			$paths = array_diff_key( $next, $out );
			$out  += $paths;
		}
		return array_values( $out );
	}

	/**
	 * Returns the recorded and former paths of the pages that are or were at the
	 * given paths, also of pages in the Trash.
	 *
	 * @param string[] $paths Normalized paths.
	 * @param string   $type  Post type name.
	 * @return array<string,array<int,string[]>> Keyed by the given path and by page ID.
	 * @throws Read_Failed When a query failed.
	 */
	private static function paths_of_pages_at( array $paths, string $type ): array {
		global $wpdb;

		if ( [] === $paths ) {
			return [];
		}
		$slugs = [];
		$keys  = [];
		foreach ( $paths as $path ) {
			array_push( $slugs, basename( $path ), basename( $path ) . '__trashed' );
			array_push( $keys, Ledger::key( $type, $path ), Former_Paths::key( Former_Paths::PREFIX, $type, $path ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WP_Query can't search by several meta keys, and doesn't report a failed query.
		$answered = $wpdb->query(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_name IN ( " . implode( ', ', array_fill( 0, count( $slugs ), '%s' ) ) . " ) UNION SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ( " . implode( ', ', array_fill( 0, count( $keys ), '%s' ) ) . ' )',
				array_merge( [ $type ], $slugs, $keys )
			)
		);
		$others   = [];
		foreach ( Former_Paths::of( self::ids( $answered ) ) as $other ) {
			if ( ! $other['below'] ) {
				$others[ $other['holder'] ][] = $other['path'];
			}
		}
		Batch_Resolver::prime_with_ancestors( array_keys( $others ) );
		$out = [];
		foreach ( $others as $id => $list ) {
			$post = get_post( $id );
			foreach ( $post instanceof WP_Post ? array_intersect( [ Paths::untrashed_uri( $post ), ...$list ], $paths ) : [] as $path ) {
				$out[ $path ][ $id ] = $list;
			}
		}
		return $out;
	}

	/**
	 * Returns each path, followed by the paths of the live subpages of its page below
	 * it. The path of a page that was below its holder is returned alone.
	 *
	 * @param array<int,array<string,mixed>> $paths Result of Former_Paths::of().
	 * @param string                         $type  Post type name.
	 * @return Generator<int,array<string,mixed>>
	 * @throws Read_Failed When a query failed.
	 */
	private function with_subpages( array $paths, string $type ): Generator {
		$kids  = [];
		$level = array_column( array_filter( $paths, static fn( array $path ): bool => ! $path['below'] ), 'holder' );
		for ( $depth = 0; [] !== $level && $depth < Subtree::WALK_DEPTH; $depth++ ) {
			$rows  = Subtree::lookup_children( $level, $type, $this->max );
			$level = [];
			foreach ( $rows as $row ) {
				if ( ! isset( $kids[ $row['post_parent'] ][ $row['ID'] ] ) ) {
					$kids[ $row['post_parent'] ][ $row['ID'] ] = Paths::normalize( (string) $row['post_name'] );

					$level[] = (int) $row['ID'];
				}
			}
		}
		foreach ( $paths as $path ) {
			yield $path;
			foreach ( $path['below'] ? [] : self::subpaths( $path['holder'], $kids ) as $subpath ) {
				yield [ 'path' => $path['path'] . $subpath ] + $path;
			}
		}
	}

	/**
	 * Returns the paths of the subpages of a page, relative to it.
	 *
	 * @param int                          $id    Post ID.
	 * @param array<int,array<int,string>> $kids  Slugs by ID, keyed by parent ID.
	 * @param int                          $depth Number of levels above.
	 * @return Generator<int,string>
	 */
	private static function subpaths( int $id, array $kids, int $depth = 0 ): Generator {
		// Stops at the maximum depth, also when the parent data has a loop.
		foreach ( $depth < Subtree::WALK_DEPTH ? $kids[ $id ] ?? [] : [] as $kid => $slug ) {
			// WordPress leaves empty slugs out of a path.
			$path = '' !== $slug ? '/' . $slug : '';
			yield $path;
			foreach ( self::subpaths( $kid, $kids, $depth + 1 ) as $subpath ) {
				yield $path . $subpath;
			}
		}
	}

	/**
	 * Returns the redirects of the paths that the server redirects, except those that
	 * were returned before.
	 *
	 * @param array<int,array{type:string,path:string,holder:int}> $paths Paths of one post type.
	 * @return array<int,array{old:string,new:string,temporary:bool}>
	 * @throws Read_Failed When a query failed.
	 */
	private function pairs( array $paths ): array {
		$type      = $paths[0]['type'];
		$facts     = [];
		$temporary = [];
		$chosen    = [];
		$served    = Batch_Resolver::served( array_column( $paths, 'path' ), $type, $facts, $temporary, $chosen, PHP_INT_MAX );
		// Another plugin can read the terms of every post for its permalink.
		_prime_post_caches( array_values( array_unique( array_filter( $served, static fn( int $target ): bool => $target > 0 ) ) ), Server::links_change(), false );

		$resolver = new Resolver( new Ledger() );
		$pairs    = [];
		foreach ( $paths as $path ) {
			$old    = $path['path'];
			$target = $served[ $old ] ?? 0;
			if ( $target <= 0 && Batch_Resolver::URL !== $target ) {
				continue;
			}
			$holder = (int) ( $facts[ $old ]['live'] ?? 0 );
			$pair   = self::pair( $type, $old, $target > 0 ? get_post( $target ) : null, $holder > 0 ? $holder : $path['holder'], $chosen[ $old ] ?? [], isset( $temporary[ $old ] ), $resolver );
			if ( null !== $pair && ! isset( $this->listed[ $pair['old'] ] ) && count( $this->listed ) < $this->max ) {
				$this->listed[ $pair['old'] ] = true;
				$pairs[]                      = $pair;
			}
		}
		return $pairs;
	}

	/**
	 * Returns the redirect of an old path, or null when the server doesn't send it.
	 *
	 * @param string                       $type      Post type name.
	 * @param string                       $path      Normalized old path.
	 * @param WP_Post|null                 $target    The page, or null for a custom URL.
	 * @param int                          $holder    ID of the page that the record is on, or 0 for the root list.
	 * @param array{url?:string,code?:int} $chosen    Custom URL and status code.
	 * @param bool                         $temporary Whether a restore could still undo the move.
	 * @param Resolver                     $resolver  Resolver shared by all paths.
	 * @return array{old:string,new:string,temporary:bool}|null
	 */
	private static function pair( string $type, string $path, ?WP_Post $target, int $holder, array $chosen, bool $temporary, Resolver $resolver ): ?array {
		$front = Server::front( null !== $target ? (int) $target->ID : $holder );
		$old   = Paths::url( $type, $path, $front );
		if ( null !== $target ) {
			$url  = (string) get_permalink( $target );
			$new  = Server::is_here( $url ) ? Paths::relative( $url ) : $url;
			$sent = '' !== wp_validate_redirect( $url, '' ) && ! Server::same_path( $url, $old );
		} else {
			$new  = Overrides::sendable( $chosen['url'] );
			$sent = '' !== $new && null === Server::url_refusal( $type, $path, $new, $resolver, $front );
		}
		return '' === $old || ! $sent ? null : [
			'old'       => Paths::relative( $old ),
			'new'       => $new,
			'temporary' => Server::is_temporary( Server::status_for( (int) ( $chosen['code'] ?? Overrides::CODE_AUTOMATIC ), $temporary, $target, Server::request_path( $old ) ) ),
		];
	}
}
