<?php
/**
 * The root list and its overrides.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard;

use KilnHierarchyGuard\Redirects\Overrides;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Old parent paths whose children became top level, by post type, and the
 * overrides an administrator set on them, each in an option that is not
 * autoloaded. The only reader and writer of both: reads go through the
 * cache by Option_Writer::stored(), which keeps no failed read, and the
 * old-URL lookup's reads throw one; every write goes through
 * Option_Writer, so a write never puts back an older copy over what
 * another request wrote. Paths are normalized by the caller. Ledger calls
 * the writers and purges and invalidates its lookups after them.
 */
final class Root_List {

	public const OPTION  = 'kiln_hierarchy_guard_root_paths';
	public const TARGETS = 'kiln_hierarchy_guard_root_targets';
	public const CAP     = 200;

	/**
	 * The root list's paths of a post type, oldest first.
	 *
	 * @param string $post_type Post type name.
	 * @return string[]
	 */
	public static function paths( string $post_type ): array {
		return self::of_type( Option_Writer::stored( self::OPTION ) ?? [], $post_type );
	}

	/**
	 * The root list's paths of a post type as the old-URL lookup reads them:
	 * a read that failed is thrown, never read as an empty list.
	 *
	 * @param string $post_type Post type name.
	 * @return string[]
	 * @throws Read_Failed When the read failed.
	 */
	public static function lookup_paths( string $post_type ): array {
		return self::of_type( self::looked_up( self::OPTION ), $post_type );
	}

	/**
	 * Whether the root list holds a path.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return bool
	 */
	public static function holds( string $post_type, string $path ): bool {
		return in_array( $path, self::paths( $post_type ), true );
	}

	/**
	 * Whether the root list holds any path, of any post type.
	 *
	 * @return bool|null Null when the read failed.
	 */
	public static function any(): ?bool {
		$all = Option_Writer::stored( self::OPTION );
		return null !== $all ? [] !== array_filter( $all ) : null;
	}

	/**
	 * The override set on a root-list entry, as Overrides::from_store() reads it.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return array{url:string,code:int}|null Null when it has none.
	 */
	public static function target( string $post_type, string $path ): ?array {
		return self::target_in( Option_Writer::stored( self::TARGETS ) ?? [], $post_type, $path );
	}

	/**
	 * The override on a root-list entry as the old-URL lookup reads it: a
	 * read that failed is thrown, never read as none.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return array{url:string,code:int}|null Null when it has none.
	 * @throws Read_Failed When the read failed.
	 */
	public static function lookup_target( string $post_type, string $path ): ?array {
		return self::target_in( self::looked_up( self::TARGETS ), $post_type, $path );
	}

	/**
	 * One of the two options, for the old-URL lookup.
	 *
	 * @param string $option OPTION or TARGETS.
	 * @return array<mixed>
	 * @throws Read_Failed When the read failed.
	 */
	private static function looked_up( string $option ): array {
		$all = Option_Writer::stored( $option );
		if ( null === $all ) {
			throw new Read_Failed( 'The root list could not be read.' );
		}
		return $all;
	}

	/**
	 * A type's paths in the root list as stored.
	 *
	 * @param array<mixed> $all       The option as stored.
	 * @param string       $post_type Post type name.
	 * @return string[]
	 */
	private static function of_type( array $all, string $post_type ): array {
		return is_array( $all[ $post_type ] ?? null ) ? array_map( 'strval', array_values( $all[ $post_type ] ) ) : [];
	}

	/**
	 * A root-list entry's override in the overrides as stored.
	 *
	 * @param array<mixed> $all       The overrides option as stored.
	 * @param string       $post_type Post type name.
	 * @param string       $path      Normalized path.
	 * @return array{url:string,code:int}|null
	 */
	private static function target_in( array $all, string $post_type, string $path ): ?array {
		return Overrides::from_store( is_array( $all[ $post_type ] ?? null ) ? ( $all[ $post_type ][ $path ] ?? null ) : null );
	}

	/**
	 * Adds a path at the end of its type's list. Past CAP paths, the oldest
	 * leave, with their overrides.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return string[]|null The paths the cap pushed out, oldest first; null when the list held the path already.
	 */
	public static function add( string $post_type, string $path ): ?array {
		$evicted = null;
		Option_Writer::apply(
			self::OPTION,
			static function ( array $all ) use ( $post_type, $path, &$evicted ): array {
				$list = is_array( $all[ $post_type ] ?? null ) ? array_values( $all[ $post_type ] ) : [];
				if ( in_array( $path, $list, true ) ) {
					$evicted = null;
					return $all;
				}
				$list[]            = $path;
				$evicted           = array_slice( $list, 0, max( 0, count( $list ) - self::CAP ) );
				$all[ $post_type ] = array_slice( $list, -self::CAP );
				return $all;
			}
		);
		if ( null !== $evicted && [] !== $evicted ) {
			self::drop_targets( $post_type, $evicted );
		}
		return $evicted;
	}

	/**
	 * Removes a path from its type's list, with its override.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return bool Whether the list held it.
	 */
	public static function remove( string $post_type, string $path ): bool {
		$held = false;
		Option_Writer::apply(
			self::OPTION,
			static function ( array $all ) use ( $post_type, $path, &$held ): array {
				$list = is_array( $all[ $post_type ] ?? null ) ? $all[ $post_type ] : [];
				$held = in_array( $path, $list, true );
				if ( $held ) {
					$all[ $post_type ] = array_values( array_diff( $list, [ $path ] ) );
				}
				return $all;
			}
		);
		if ( $held ) {
			self::drop_targets( $post_type, [ $path ] );
		}
		return $held;
	}

	/**
	 * Sets a root-list entry's override, or removes it for null. The option
	 * goes once it holds no override.
	 *
	 * @param string                            $post_type Post type name.
	 * @param string                            $path      Normalized path.
	 * @param array{url:string,code:int}|null $target    The override as stored, or null.
	 */
	public static function set_target( string $post_type, string $path, ?array $target ): void {
		Option_Writer::apply(
			self::TARGETS,
			static function ( array $all ) use ( $post_type, $path, $target ): array {
				$by_path = is_array( $all[ $post_type ] ?? null ) ? $all[ $post_type ] : [];
				if ( null === $target ) {
					unset( $by_path[ $path ] );
				} else {
					$by_path[ $path ] = $target;
				}
				$all[ $post_type ] = $by_path;
				return self::without_empty( $all );
			}
		);
	}

	/**
	 * Removes the overrides of root-list entries that are going.
	 *
	 * @param string   $post_type Post type name.
	 * @param string[] $paths     Normalized paths.
	 */
	public static function drop_targets( string $post_type, array $paths ): void {
		Option_Writer::apply(
			self::TARGETS,
			static function ( array $all ) use ( $post_type, $paths ): array {
				if ( is_array( $all[ $post_type ] ?? null ) ) {
					$all[ $post_type ] = array_diff_key( $all[ $post_type ], array_flip( $paths ) );
				}
				return self::without_empty( $all );
			}
		);
	}

	/**
	 * Overrides by post type, without the types left with none.
	 *
	 * @param array<string,mixed> $all Overrides by post type then path.
	 * @return array<string,array<string,mixed>>
	 */
	private static function without_empty( array $all ): array {
		return array_filter( $all, static fn( $by_path ): bool => is_array( $by_path ) && [] !== $by_path );
	}
}
