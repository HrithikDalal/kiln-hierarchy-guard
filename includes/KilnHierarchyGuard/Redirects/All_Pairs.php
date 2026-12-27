<?php
/**
 * Lists every redirect.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Redirects;

use Generator;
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
 * Settings::MODE_REDIRECT, in any mode. Each record gives its own old path, the
 * paths of the current subpages below it, and the same paths below earlier
 * paths of the pages above it. Batch_Resolver then decides which of these
 * paths redirect, and where to.
 */
final class All_Pairs {

	/**
	 * Maximum number of redirects in the list.
	 */
	public const MAX = 50000;

	/**
	 * Number of records read at a time.
	 */
	public const BATCH = 200;

	/**
	 * Number of meta or post IDs read at a time.
	 */
	private const IDS = 10000;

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
	 * Number of records to read at a time.
	 *
	 * @var int
	 */
	private int $batch;

	/**
	 * Paths already resolved, by post type.
	 *
	 * @var array<string,array<string,true>>
	 */
	private array $tried = [];

	/**
	 * Old URLs already returned.
	 *
	 * @var array<string,true>
	 */
	private array $listed = [];

	/**
	 * Paths of the root list, newest first, by post type.
	 *
	 * @var array<string,string[]>
	 */
	private array $roots = [];

	/**
	 * Old paths of the records of each post type that has a root list.
	 *
	 * @var array<string,array<string,true>>
	 */
	private array $old = [];

	/**
	 * Constructor.
	 *
	 * @param int $max   Maximum number of redirects to return.
	 * @param int $batch Number of records to read at a time.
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
	 * Returns all redirects in batches, with URLs relative to the home URL: those
	 * below the old paths of the records, newest first, then those below their
	 * earlier paths, and those of the root list last. Clears the runtime cache after
	 * each batch.
	 *
	 * @return Generator<int,array<int,array{old:string,new:string,temporary:bool}>>
	 * @throws Read_Failed When a query failed.
	 */
	public function batches(): Generator {
		$this->tried  = [];
		$this->listed = [];
		$this->roots  = [];
		$this->old    = [];
		if ( ! Paths::pretty() ) {
			return;
		}
		$errors = self::query_errors();
		foreach ( $this->paths() as $paths ) {
			$pairs = $this->pairs( $paths );
			self::check_queries( $errors );
			if ( [] !== $pairs ) {
				yield $pairs;
			}
			if ( count( $this->listed ) >= $this->max ) {
				return;
			}
		}
		self::check_queries( $errors );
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
	 * Returns the paths to resolve in groups, without duplicates.
	 *
	 * @return Generator<int,array<int,array{type:string,path:string,holder:int}>>
	 * @throws Read_Failed When a query failed.
	 */
	private function paths(): Generator {
		$types = Post_Types::supported();
		foreach ( $types as $type ) {
			$this->roots[ $type ] = array_reverse( Root_List::lookup_paths( $type ) );
		}
		foreach ( self::batched( $this->batch ) as $ids ) {
			yield from $this->grouped( $this->below( self::blocks( $ids, $types ) ) );
			self::flush();
		}
		foreach ( self::batched( $this->batch ) as $ids ) {
			yield from $this->grouped( $this->below( self::earlier( self::blocks( $ids, $types ) ) ) );
			self::flush();
		}
		foreach ( array_keys( array_filter( $this->roots ) ) as $type ) {
			yield from $this->grouped( $this->below_roots( (string) $type ) );
		}
	}

	/**
	 * Returns the meta IDs of all records in batches, newest first.
	 *
	 * @param int $size Number of IDs per batch.
	 * @return Generator<int,int[]>
	 * @throws Read_Failed When a query failed.
	 */
	private static function batched( int $size ): Generator {
		foreach ( self::record_ids() as $ids ) {
			foreach ( array_chunk( $ids, $size ) as $batch ) {
				yield $batch;
			}
		}
	}

	/**
	 * Clears the runtime cache.
	 */
	private static function flush(): void {
		if ( wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}

	/**
	 * Collects paths into groups of the size to resolve at a time. Paths that were
	 * returned before are left out.
	 *
	 * @param iterable<array{type:string,path:string,holder:int}> $paths The paths.
	 * @return Generator<int,array<int,array{type:string,path:string,holder:int}>>
	 */
	private function grouped( iterable $paths ): Generator {
		$group = [];
		foreach ( $paths as $path ) {
			$path = self::first_tried( $path );
			if ( isset( $this->tried[ $path['type'] ][ $path['path'] ] ) ) {
				continue;
			}
			$this->tried[ $path['type'] ][ $path['path'] ] = true;
			$group[]                                       = $path;
			if ( count( $group ) >= self::PATHS ) {
				yield $group;
				$group = [];
			}
		}
		if ( [] !== $group ) {
			yield $group;
		}
	}

	/**
	 * Replaces the post type and path by those that the server tries first for the
	 * same URL. They differ when a page's path starts with the rewrite prefix of
	 * another post type.
	 *
	 * @param array{type:string,path:string,holder:int} $path The path.
	 * @return array{type:string,path:string,holder:int}
	 */
	private static function first_tried( array $path ): array {
		$first = Server::candidates( Rules::request_path( $path['type'], $path['path'] ) )[0] ?? null;
		return null !== $first ? [
			'type' => $first[0],
			'path' => $first[1],
		] + $path : $path;
	}

	/**
	 * Returns the meta IDs of all records, newest first.
	 *
	 * @return Generator<int,int[]>
	 * @throws Read_Failed When a query failed.
	 */
	private static function record_ids(): Generator {
		global $wpdb;

		$before = PHP_INT_MAX;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WP_Query can't sort by meta ID.
			$answered = $wpdb->query(
				$wpdb->prepare(
					"SELECT meta_id FROM {$wpdb->postmeta} FORCE INDEX ( meta_key ) WHERE meta_key LIKE %s AND meta_id < %d ORDER BY meta_id DESC LIMIT %d",
					$wpdb->esc_like( Ledger::KEY_PREFIX ) . '%',
					$before,
					self::IDS
				)
			);
			$ids      = Ledger::looked_up( $answered, static fn( array $rows ): array => array_map( 'intval', array_column( $rows, 'meta_id' ) ) );
			if ( [] !== $ids ) {
				$before = end( $ids );
				yield $ids;
			}
		} while ( [] !== $ids );
	}

	/**
	 * Returns the old path and the page of each record.
	 *
	 * @param int[]    $ids   Meta IDs.
	 * @param string[] $types Post type names.
	 * @return array<int,array{type:string,path:string,holder:int}> In the order of the meta IDs.
	 * @throws Read_Failed When the query failed.
	 */
	private static function blocks( array $ids, array $types ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_metadata_by_mid() reads one row at a time, without the post type.
		$answered = $wpdb->query(
			$wpdb->prepare(
				"SELECT pm.post_id, pm.meta_key, pm.meta_value, p.post_type FROM {$wpdb->postmeta} pm STRAIGHT_JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_id IN ( " . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' ) ORDER BY pm.meta_id DESC',
				$ids
			)
		);
		return self::valid( Ledger::looked_up( $answered, static fn( array $rows ): array => $rows ), $types );
	}

	/**
	 * Converts meta rows to blocks. Rows of other post types or with a hash that
	 * doesn't match are skipped.
	 *
	 * @param array<int,array<string,string>> $rows  Rows with post_id, meta_key, meta_value and post_type.
	 * @param string[]                        $types Post type names.
	 * @return array<int,array{type:string,path:string,holder:int}>
	 */
	private static function valid( array $rows, array $types ): array {
		$out = [];
		foreach ( $rows as $row ) {
			$type = (string) $row['post_type'];
			$path = Paths::normalize( (string) $row['meta_value'] );
			if ( '' !== $path && in_array( $type, $types, true ) && Ledger::key( $type, $path ) === (string) $row['meta_key'] ) {
				$out[] = [
					'type'   => $type,
					'path'   => $path,
					'holder' => (int) $row['post_id'],
				];
			}
		}
		return $out;
	}

	/**
	 * Returns blocks for the paths that the server first rewrites to the path of one
	 * of the given blocks. For example, when `old` is recorded on a page that is now
	 * at `new`, a block for `new/team` gives one for `old/team`. The server rewrites
	 * a path up to Rules::MAX_ROUNDS times.
	 *
	 * The path of a trashed page can be recorded on the page above it, for the
	 * subpages that moved up. Two such paths of one page aren't combined: `a/b` and
	 * `a/c` would give `a/b/c` and `a/c/b`.
	 *
	 * @param array<int,array{type:string,path:string,holder:int}> $blocks The blocks.
	 * @return array<int,array{type:string,path:string,holder:int}>
	 * @throws Read_Failed When a query failed.
	 */
	private static function earlier( array $blocks ): array {
		$seen = [];
		$out  = [];
		$next = array_map( static fn( array $block ): array => $block + [ 'used' => [ $block['holder'] ] ], $blocks );
		for ( $round = 1; [] !== $next && $round < Rules::MAX_ROUNDS; $round++ ) {
			$added = [];
			foreach ( $next as $block ) {
				$key = $block['type'] . ':' . $block['holder'] . ':' . $block['path'];
				if ( ! isset( $seen[ $key ] ) ) {
					$seen[ $key ] = true;
					$added[]      = $block;
				}
			}
			$next = self::one_earlier( $added );
			$out  = array_merge( $out, $next );
		}
		return $out;
	}

	/**
	 * Returns the blocks whose path the server rewrites once to the path of one of
	 * the given blocks.
	 *
	 * @param array<int,array{type:string,path:string,holder:int,used:int[]}> $blocks The blocks, with the IDs of the pages whose records for trashed subpages can't be added.
	 * @return array<int,array{type:string,path:string,holder:int,used:int[]}>
	 * @throws Read_Failed When a query failed.
	 */
	private static function one_earlier( array $blocks ): array {
		$out = [];
		foreach ( array_unique( array_column( $blocks, 'type' ) ) as $type ) {
			$ours    = array_filter( $blocks, static fn( array $block ): bool => $block['type'] === $type );
			$renamed = self::renamed( Batch_Resolver::prefixes( array_column( $ours, 'path' ) ), $type );
			foreach ( [] !== $renamed ? $ours : [] as $block ) {
				foreach ( Batch_Resolver::prefixes( [ $block['path'] ] ) as $prefix ) {
					$out = array_merge( $out, self::moved_back( $block, $prefix, $renamed[ $prefix ] ?? [] ) );
				}
			}
		}
		return $out;
	}

	/**
	 * Returns a block for each record of a page, with the page's current path at the
	 * start of the block's path replaced by the recorded one.
	 *
	 * @param array{type:string,path:string,holder:int,used:int[]} $block   The block.
	 * @param string                                               $prefix  Current path of the page.
	 * @param array<int,array{path:string,holder:int}>             $records Records of the page.
	 * @return array<int,array{type:string,path:string,holder:int,used:int[]}>
	 */
	private static function moved_back( array $block, string $prefix, array $records ): array {
		$out = [];
		foreach ( $records as $record ) {
			$trashed = str_starts_with( $record['path'], $prefix . '/' );
			$below   = str_starts_with( $block['path'] . '/', $record['path'] . '/' );
			if ( $trashed && ( $below || in_array( $record['holder'], $block['used'], true ) ) ) {
				continue;
			}
			$out[] = [
				'path' => $record['path'] . substr( $block['path'], strlen( $prefix ) ),
				'used' => $trashed ? array_merge( $block['used'], [ $record['holder'] ] ) : $block['used'],
			] + $block;
		}
		return $out;
	}

	/**
	 * Returns the records of the pages that are now at the given paths.
	 *
	 * @param string[] $paths Normalized paths.
	 * @param string   $type  Post type name.
	 * @return array<string,array<int,array{type:string,path:string,holder:int}>> Records by current path.
	 * @throws Read_Failed When a query failed.
	 */
	private static function renamed( array $paths, string $type ): array {
		global $wpdb;

		$at = self::pages_at( $paths, $type );
		if ( [] === $at ) {
			return [];
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The metadata API can't search by key prefix.
		$answered = $wpdb->query(
			$wpdb->prepare(
				"SELECT pm.post_id, pm.meta_key, pm.meta_value, %s AS post_type FROM {$wpdb->postmeta} pm WHERE pm.post_id IN ( " . implode( ', ', array_fill( 0, count( $at ), '%d' ) ) . ' ) AND pm.meta_key LIKE %s ORDER BY pm.meta_id DESC',
				array_merge( [ $type ], array_keys( $at ), [ $wpdb->esc_like( Ledger::KEY_PREFIX ) . '%' ] )
			)
		);
		$out      = [];
		foreach ( self::valid( Ledger::looked_up( $answered, static fn( array $rows ): array => $rows ), [ $type ] ) as $record ) {
			$out[ $at[ $record['holder'] ] ][] = $record;
		}
		return $out;
	}

	/**
	 * Returns the live pages at the given paths that have records.
	 *
	 * @param string[] $paths Normalized paths.
	 * @param string   $type  Post type name.
	 * @return array<int,string> Paths by post ID.
	 * @throws Read_Failed When the query failed.
	 */
	private static function pages_at( array $paths, string $type ): array {
		global $wpdb;

		$slugs = array_values( array_unique( array_map( static fn( string $path ): string => basename( $path ), $paths ) ) );
		if ( [] === $slugs ) {
			return [];
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WP_Query can't search by key prefix, and doesn't report a failed query.
		$answered = $wpdb->query(
			$wpdb->prepare(
				"SELECT p.ID, p.post_status FROM {$wpdb->posts} p WHERE p.post_name IN ( " . implode( ', ', array_fill( 0, count( $slugs ), '%s' ) ) . " ) AND p.post_type = %s AND EXISTS ( SELECT 1 FROM {$wpdb->postmeta} pm WHERE pm.post_id = p.ID AND pm.meta_key LIKE %s )",
				array_merge( $slugs, [ $type, $wpdb->esc_like( Ledger::KEY_PREFIX ) . '%' ] )
			)
		);
		$rows     = Ledger::looked_up( $answered, static fn( array $rows ): array => $rows );
		$ids      = array_map( 'intval', array_column( array_filter( $rows, static fn( array $row ): bool => Subtree::is_live( (string) $row['post_status'] ) ), 'ID' ) );
		return array_intersect( self::uris( $ids ), $paths );
	}

	/**
	 * Returns the current paths of pages.
	 *
	 * @param int[] $ids Post IDs.
	 * @return array<int,string> Paths by post ID.
	 */
	private static function uris( array $ids ): array {
		Batch_Resolver::prime_with_ancestors( $ids );
		$out = [];
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( $post instanceof WP_Post ) {
				$out[ $id ] = Paths::uri( $post );
			}
		}
		return $out;
	}

	/**
	 * Returns the path of each block and the paths of the live subpages of its page
	 * below it.
	 *
	 * @param array<int,array{type:string,path:string,holder:int}> $blocks The blocks.
	 * @return Generator<int,array{type:string,path:string,holder:int}>
	 * @throws Read_Failed When a query failed.
	 */
	private function below( array $blocks ): Generator {
		$kids = [];
		foreach ( array_unique( array_column( $blocks, 'type' ) ) as $type ) {
			$holders = array_column( array_filter( $blocks, static fn( array $block ): bool => $block['type'] === $type ), 'holder' );
			$kids   += $this->kids( array_values( array_unique( $holders ) ), (string) $type );
		}
		foreach ( $blocks as $block ) {
			yield $this->noted( $block );
			foreach ( self::subpaths( $block['holder'], $kids ) as $path ) {
				yield $this->noted( [ 'path' => $block['path'] . '/' . $path ] + $block );
			}
		}
	}

	/**
	 * Adds an old path to $old if its post type has a root list.
	 *
	 * @param array{type:string,path:string,holder:int} $path The path.
	 * @return array{type:string,path:string,holder:int} The same path.
	 */
	private function noted( array $path ): array {
		if ( [] !== $this->roots[ $path['type'] ] ) {
			$this->old[ $path['type'] ][ $path['path'] ] = true;
		}
		return $path;
	}

	/**
	 * Returns the live subpages of pages, read level by level.
	 *
	 * @param int[]  $ids  Post IDs.
	 * @param string $type Post type name.
	 * @return array<int,array<int,string>> Slugs by ID, keyed by parent ID.
	 * @throws Read_Failed When a query failed.
	 */
	private function kids( array $ids, string $type ): array {
		$kids  = [];
		$read  = array_fill_keys( $ids, true );
		$left  = $this->max;
		$level = $ids;
		for ( $depth = 0; [] !== $level && $left > 0 && $depth < Subtree::WALK_DEPTH; $depth++ ) {
			$rows  = Subtree::lookup_children( $level, $type, $left );
			$left -= count( $rows );
			$level = [];
			foreach ( $rows as $row ) {
				$id = (int) $row['ID'];

				$kids[ (int) $row['post_parent'] ][ $id ] = Paths::normalize( (string) $row['post_name'] );
				if ( ! isset( $read[ $id ] ) ) {
					$read[ $id ] = true;
					$level[]     = $id;
				}
			}
		}
		return $kids;
	}

	/**
	 * Returns the paths of the subpages of a page, relative to it, depth first.
	 *
	 * @param int                          $id   Post ID.
	 * @param array<int,array<int,string>> $kids Result of kids().
	 * @return Generator<int,string>
	 */
	private static function subpaths( int $id, array $kids ): Generator {
		$stack = [ [ $id, '', 0 ] ];
		while ( [] !== $stack ) {
			[ $page, $path, $depth ] = array_pop( $stack );
			if ( '' !== $path ) {
				yield $path;
			}
			// A loop in the parent data would never end.
			foreach ( $depth < Subtree::WALK_DEPTH ? array_reverse( $kids[ $page ] ?? [], true ) : [] as $kid => $slug ) {
				// WordPress leaves empty slugs out of a path.
				$stack[] = [ $kid, trim( $path . '/' . $slug, '/' ), $depth + 1 ];
			}
		}
	}

	/**
	 * Returns the paths below each path of the root list: those of all live pages,
	 * then the old paths of the records.
	 *
	 * @param string $type Post type name.
	 * @return Generator<int,array{type:string,path:string,holder:int}>
	 * @throws Read_Failed When a query failed.
	 */
	private function below_roots( string $type ): Generator {
		$roots = array_map(
			static fn( string $path ): array => [
				'type'   => $type,
				'path'   => $path,
				'holder' => 0,
			],
			$this->roots[ $type ]
		);
		$roots = array_merge( $roots, self::earlier( $roots ) );
		foreach ( [ $this->live_paths( $type ), array_map( 'strval', array_keys( $this->old[ $type ] ?? [] ) ) ] as $paths ) {
			foreach ( $roots as $root ) {
				yield $root;
				foreach ( $paths as $path ) {
					yield [ 'path' => $root['path'] . '/' . $path ] + $root;
				}
			}
		}
	}

	/**
	 * Returns the paths of all live pages, up to the maximum number of redirects.
	 *
	 * @param string $type Post type name.
	 * @return string[]
	 * @throws Read_Failed When a query failed.
	 */
	private function live_paths( string $type ): array {
		global $wpdb;

		$out   = [];
		$after = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WP_Query can't page by ID, and doesn't report a failed query.
			$answered = $wpdb->query( $wpdb->prepare( "SELECT ID, post_status FROM {$wpdb->posts} WHERE post_type = %s AND ID > %d ORDER BY ID ASC LIMIT %d", $type, $after, self::PATHS ) );
			$rows     = Ledger::looked_up( $answered, static fn( array $rows ): array => $rows );
			$after    = (int) ( end( $rows )['ID'] ?? 0 );
			$live     = array_column( array_filter( $rows, static fn( array $row ): bool => Subtree::is_live( (string) $row['post_status'] ) ), 'ID' );
			$out      = array_merge( $out, array_values( self::uris( array_map( 'intval', $live ) ) ) );
			self::flush();
			$enough = count( $out ) >= $this->max;
		} while ( [] !== $rows && ! $enough );
		return $out;
	}

	/**
	 * Returns the redirects of the paths that the server redirects.
	 *
	 * @param array<int,array{type:string,path:string,holder:int}> $paths The paths.
	 * @return array<int,array{old:string,new:string,temporary:bool}>
	 * @throws Read_Failed When a query failed.
	 */
	private function pairs( array $paths ): array {
		$out = [];
		foreach ( array_unique( array_column( $paths, 'type' ) ) as $type ) {
			$out += self::sent( array_filter( $paths, static fn( array $path ): bool => $path['type'] === $type ), (string) $type );
		}
		ksort( $out );

		$pairs = [];
		foreach ( $out as $pair ) {
			if ( isset( $this->listed[ $pair['old'] ] ) || count( $this->listed ) >= $this->max ) {
				continue;
			}
			$this->listed[ $pair['old'] ] = true;
			$pairs[]                      = $pair;
		}
		return $pairs;
	}

	/**
	 * Returns the redirects of the paths of one post type.
	 *
	 * @param array<int,array{type:string,path:string,holder:int}> $paths The paths.
	 * @param string                                               $type  Post type name.
	 * @return array<int,array{old:string,new:string,temporary:bool}> With the keys of the paths.
	 * @throws Read_Failed When a query failed.
	 */
	private static function sent( array $paths, string $type ): array {
		$facts     = [];
		$temporary = [];
		$chosen    = [];
		$served    = Batch_Resolver::served( array_column( $paths, 'path' ), $type, $facts, $temporary, $chosen, PHP_INT_MAX );
		$targets   = array_filter( $served, static fn( int $target ): bool => $target > 0 );
		// Another plugin can read the terms of every post for its permalink.
		_prime_post_caches( array_values( array_unique( $targets ) ), Server::links_change(), false );

		$resolver = new Resolver( new Ledger() );
		$out      = [];
		foreach ( $paths as $i => $path ) {
			$old    = $path['path'];
			$target = $served[ $old ] ?? 0;
			$pair   = null;
			if ( $target > 0 ) {
				$pair = self::to_page( $type, $old, $target, (int) ( $chosen[ $old ]['code'] ?? Overrides::CODE_AUTOMATIC ), isset( $temporary[ $old ] ) );
			} elseif ( Batch_Resolver::URL === $target ) {
				$holder = (int) ( $facts[ $old ]['live'] ?? 0 );
				$pair   = self::to_url( $type, $old, $holder > 0 ? $holder : $path['holder'], $chosen[ $old ], isset( $temporary[ $old ] ), $resolver );
			}
			if ( null !== $pair ) {
				$out[ $i ] = $pair;
			}
		}
		return $out;
	}

	/**
	 * Returns the redirect of an old path to a page, or null when the server
	 * doesn't send it.
	 *
	 * @param string $type      Post type name.
	 * @param string $path      Normalized old path.
	 * @param int    $target    ID of the page.
	 * @param int    $code      Status code of the record, or Overrides::CODE_AUTOMATIC.
	 * @param bool   $temporary Whether a restore could still undo the move.
	 * @return array{old:string,new:string,temporary:bool}|null
	 */
	private static function to_page( string $type, string $path, int $target, int $code, bool $temporary ): ?array {
		$post = get_post( $target );
		$old  = Paths::url( $type, $path, Server::front( $target ) );
		$new  = (string) get_permalink( $target );
		if ( '' === $old || '' === wp_validate_redirect( $new, '' ) || Server::same_path( $new, $old ) ) {
			return null;
		}
		return [
			'old'       => Paths::relative( $old ),
			'new'       => Server::is_here( $new ) ? Paths::relative( $new ) : $new,
			'temporary' => Server::is_temporary( Server::status_for( $code, $temporary, $post, Server::request_path( $old ) ) ),
		];
	}

	/**
	 * Returns the redirect of an old path to a custom URL, or null when the server
	 * doesn't send it.
	 *
	 * @param string                     $type      Post type name.
	 * @param string                     $path      Normalized old path.
	 * @param int                        $holder    ID of the page that the record is on, or 0 for the root list.
	 * @param array{url:string,code:int} $chosen    Custom URL and status code.
	 * @param bool                       $temporary Whether a restore could still undo the move.
	 * @param Resolver                   $resolver  Resolver shared by all paths.
	 * @return array{old:string,new:string,temporary:bool}|null
	 */
	private static function to_url( string $type, string $path, int $holder, array $chosen, bool $temporary, Resolver $resolver ): ?array {
		$front = Server::front( $holder );
		$old   = Paths::url( $type, $path, $front );
		$new   = Overrides::sendable( $chosen['url'] );
		if ( '' === $old || '' === $new || null !== Server::url_refusal( $type, $path, $new, $resolver, $front ) ) {
			return null;
		}
		return [
			'old'       => Paths::relative( $old ),
			'new'       => $new,
			'temporary' => Server::is_temporary( Server::status_for( $chosen['code'], $temporary, null, Server::request_path( $old ) ) ),
		];
	}
}
