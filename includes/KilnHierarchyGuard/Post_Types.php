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
 * The hierarchical post types the plugin acts on. Memoised per request.
 */
final class Post_Types {

	/**
	 * Memoised list.
	 *
	 * @var string[]|null
	 */
	private static ?array $cache = null;

	/**
	 * The post types the Settings tab offers, and the only ones a save keeps:
	 * every public hierarchical type.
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
	 * Supported post type names: the types chosen on the Settings tab, then
	 * the kiln_hierarchy_guard_post_types filter.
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
	 * The types chosen on the Settings tab that are still registered, before
	 * the filter: every candidate while every type is ticked.
	 *
	 * @return string[]
	 */
	public static function chosen(): array {
		$candidates = self::candidates();
		$configured = Settings::post_types();
		return null === $configured ? $candidates : array_values( array_intersect( $configured, $candidates ) );
	}

	/**
	 * Whether a post type is supported.
	 *
	 * @param string $type Post type name.
	 * @return bool
	 */
	public static function is_supported( string $type ): bool {
		return in_array( $type, self::supported(), true );
	}

	/**
	 * One of a post type's own labels, as it registered them, such as
	 * all_items or parent_item_colon, or the fallback when it has none.
	 *
	 * @param string $type     Post type name.
	 * @param string $label    Label key.
	 * @param string $fallback Label for a type without one.
	 * @return string
	 */
	public static function label( string $type, string $label, string $fallback ): string {
		$object = get_post_type_object( $type );
		$value  = null !== $object && isset( $object->labels->{$label} ) ? (string) $object->labels->{$label} : '';
		return '' !== $value ? $value : $fallback;
	}

	/**
	 * Clears the memoised list. Hooked to post type registration and settings saves.
	 */
	public static function reset(): void {
		self::$cache = null;
	}
}
