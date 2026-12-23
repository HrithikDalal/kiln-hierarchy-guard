<?php
/**
 * Old parent paths of subpages moved to the top level.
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
 * Stores the old parent paths of children moved to the top level, and their
 * redirect overrides, in two options that are not autoloaded. Paths must be
 * normalized. Call the writers through Ledger, which also clears caches.
 */
final class Root_List {

	public const OPTION  = 'kiln_hierarchy_guard_root_paths';
	public const TARGETS = 'kiln_hierarchy_guard_root_targets';
	public const CAP     = 200;

	/**
	 * Returns the paths stored for a post type, oldest first.
	 *
	 * @param string $post_type Post type name.
	 * @return string[]
	 */
	public static function paths( string $post_type ): array {
		return self::of_type( Option_Writer::stored( self::OPTION ) ?? [], $post_type );
	}

	/**
	 * Returns the paths stored for a post type, or throws when the read fails.
	 *
	 * @param string $post_type Post type name.
	 * @return string[]
	 * @throws Read_Failed When the read failed.
	 */
	public static function lookup_paths( string $post_type ): array {
		return self::of_type( self::looked_up( self::OPTION ), $post_type );
	}

	/**
	 * Checks whether a path is in the root list.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return bool
	 */
	public static function holds( string $post_type, string $path ): bool {
		return in_array( $path, self::paths( $post_type ), true );
	}

	/**
	 * Checks whether the root list has any path of any post type.
	 *
	 * @return bool|null Null when the read failed.
	 */
	public static function any(): ?bool {
		$all = Option_Writer::stored( self::OPTION );
		return null !== $all ? [] !== array_filter( $all ) : null;
	}

	/**
	 * Returns the override of a root-list entry.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return array{url:string,code:int}|null Null when it has none.
	 */
	public static function target( string $post_type, string $path ): ?array {
		return self::target_in( Option_Writer::stored( self::TARGETS ) ?? [], $post_type, $path );
	}

	/**
	 * Returns the override of a root-list entry, or throws when the read fails.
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
	 * Reads one of the two options, or throws when the read fails.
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
	 * Returns the paths of a post type from the option value.
	 *
	 * @param array<mixed> $all       The option value.
	 * @param string       $post_type Post type name.
	 * @return string[]
	 */
	private static function of_type( array $all, string $post_type ): array {
		return is_array( $all[ $post_type ] ?? null ) ? array_map( 'strval', array_values( $all[ $post_type ] ) ) : [];
	}

	/**
	 * Returns the override of a path from the option value.
	 *
	 * @param array<mixed> $all       The TARGETS option value.
	 * @param string       $post_type Post type name.
	 * @param string       $path      Normalized path.
	 * @return array{url:string,code:int}|null
	 */
	private static function target_in( array $all, string $post_type, string $path ): ?array {
		return Overrides::from_store( is_array( $all[ $post_type ] ?? null ) ? ( $all[ $post_type ][ $path ] ?? null ) : null );
	}

	/**
	 * Adds a path to the end of its post type's list. Above CAP entries, the oldest
	 * are removed with their overrides. An override left over from an earlier entry
	 * for the path is removed first.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return string[]|null Removed paths, oldest first; null when the path was already in the list.
	 * @throws Write_Failed When the list or the overrides could not be saved.
	 */
	public static function add( string $post_type, string $path ): ?array {
		if ( self::holds_now( $post_type, $path ) ) {
			return null;
		}
		self::set_target( $post_type, $path, null );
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
	 * Removes a path and its override.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return bool Whether the path was in the list.
	 * @throws Write_Failed When the list could not be saved.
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
	 * Sets the override of a root-list entry, or removes it when null. An override
	 * whose entry was deleted by another request isn't kept.
	 *
	 * @param string                            $post_type Post type name.
	 * @param string                            $path      Normalized path.
	 * @param array{url:string,code:int}|null $target    The override to store, or null.
	 * @return bool False when the list doesn't have the path.
	 * @throws Write_Failed When the overrides could not be saved.
	 */
	public static function set_target( string $post_type, string $path, ?array $target ): bool {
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
		if ( null === $target || self::holds_now( $post_type, $path ) ) {
			return true;
		}
		self::set_target( $post_type, $path, null );
		return false;
	}

	/**
	 * Checks whether the list in the database has a path.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path.
	 * @return bool
	 * @throws Write_Failed On a database error.
	 */
	private static function holds_now( string $post_type, string $path ): bool {
		return in_array( $path, self::of_type( Option_Writer::apply( self::OPTION, static fn( array $all ): array => $all ), $post_type ), true );
	}

	/**
	 * Removes the overrides of the given paths. A failed write is only reported,
	 * because the paths themselves are already removed.
	 *
	 * @param string   $post_type Post type name.
	 * @param string[] $paths     Normalized paths.
	 */
	public static function drop_targets( string $post_type, array $paths ): void {
		try {
			Option_Writer::apply(
				self::TARGETS,
				static function ( array $all ) use ( $post_type, $paths ): array {
					if ( is_array( $all[ $post_type ] ?? null ) ) {
						$all[ $post_type ] = array_diff_key( $all[ $post_type ], array_flip( $paths ) );
					}
					return self::without_empty( $all );
				}
			);
		} catch ( Write_Failed $e ) {
			Option_Writer::report( __METHOD__, $e );
		}
	}

	/**
	 * Removes post types that have no overrides.
	 *
	 * @param array<string,mixed> $all Overrides keyed by post type, then path.
	 * @return array<string,array<string,mixed>>
	 */
	private static function without_empty( array $all ): array {
		return array_filter( $all, static fn( $by_path ): bool => is_array( $by_path ) && [] !== $by_path );
	}
}
