<?php
/**
 * Supported post types.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Provides the hierarchical post types the plugin supports, cached per request.
 */
final class Post_Types {

	/**
	 * Cached list of supported types.
	 *
	 * @var string[]|null
	 */
	private static ?array $cache = null;

	/**
	 * Returns the post types offered on the Settings tab: all public hierarchical
	 * types.
	 *
	 * @return string[]
	 */
	public static function candidates(): array {
		return array_values(
			get_post_types(
				[
					'public'       => true,
					'hierarchical' => true,
				],
				'names'
			)
		);
	}

	/**
	 * Returns the supported post types after the kiln_hierarchy_guard_post_types
	 * filter.
	 *
	 * @return string[]
	 */
	public static function supported(): array {
		if ( null !== self::$cache ) {
			return self::$cache;
		}

		/**
		 * Filters the post types Hierarchy Guard acts on.
		 *
		 * @since 1.0.0
		 *
		 * @param string[] $types Post type names.
		 */
		$types = (array) apply_filters( 'kiln_hierarchy_guard_post_types', self::chosen() );

		self::$cache = array_values( array_unique( array_filter( array_map( 'strval', $types ) ) ) );

		return self::$cache;
	}

	/**
	 * Returns the registered post types selected on the Settings tab, before the
	 * filter.
	 *
	 * @return string[]
	 */
	public static function chosen(): array {
		$candidates = self::candidates();
		$configured = Settings::post_types();
		return null === $configured ? $candidates : array_values( array_intersect( $configured, $candidates ) );
	}

	/**
	 * Checks whether a post type is supported.
	 *
	 * @param string $type Post type name.
	 * @return bool
	 */
	public static function is_supported( string $type ): bool {
		return in_array( $type, self::supported(), true );
	}

	/**
	 * Returns one of a post type's labels, or the fallback when it isn't set.
	 *
	 * @param string $type     Post type name.
	 * @param string $label    Label key, such as all_items.
	 * @param string $fallback Text to use when the label is missing.
	 * @return string
	 */
	public static function label( string $type, string $label, string $fallback ): string {
		$object = get_post_type_object( $type );
		$value  = null !== $object && isset( $object->labels->{$label} ) ? (string) $object->labels->{$label} : '';
		return '' !== $value ? $value : $fallback;
	}

	/**
	 * Clears the cached list.
	 */
	public static function reset(): void {
		self::$cache = null;
	}
}
