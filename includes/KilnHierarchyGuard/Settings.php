<?php
/**
 * Plugin settings.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads, defaults and sanitizes the single settings option.
 */
final class Settings {

	public const OPTION = 'kiln_hierarchy_guard_settings';

	/**
	 * The Settings API group the Settings tab saves.
	 */
	public const GROUP = 'kiln_hierarchy_guard';

	/**
	 * The option's keys. The Settings tab names its fields with them.
	 */
	public const KEY_POST_TYPES      = 'post_types';
	public const KEY_TRASH_POLICY    = 'trash_policy';
	public const KEY_SERVE_REDIRECTS = 'serve_redirects';

	public const POLICY_REPARENT       = 'reparent';
	public const POLICY_TRASH_CHILDREN = 'trash_children';
	public const POLICY_KEEP           = 'keep';

	public const POLICIES = [
		self::POLICY_REPARENT,
		self::POLICY_TRASH_CHILDREN,
		self::POLICY_KEEP,
	];

	/**
	 * Default values. post_types null means "every public hierarchical type".
	 *
	 * @return array{post_types:string[]|null,trash_policy:string,serve_redirects:bool}
	 */
	public static function defaults(): array {
		return [
			self::KEY_POST_TYPES      => null,
			self::KEY_TRASH_POLICY    => self::POLICY_REPARENT,
			self::KEY_SERVE_REDIRECTS => false,
		];
	}

	/**
	 * The stored choice of post types: null for every public hierarchical
	 * type, including ones registered later, else the names ticked. The
	 * kiln_hierarchy_guard_post_types filter is applied by Post_Types::supported().
	 *
	 * @return string[]|null
	 */
	public static function post_types(): ?array {
		return self::stored()[ self::KEY_POST_TYPES ];
	}

	/**
	 * Whether the built-in redirect server is on. A save stores a bool.
	 *
	 * @return bool
	 */
	public static function serve_redirects(): bool {
		return true === self::stored()[ self::KEY_SERVE_REDIRECTS ];
	}

	/**
	 * The trash policy as saved, before the kiln_hierarchy_guard_default_trash_policy filter.
	 *
	 * @return string One of Settings::POLICIES.
	 */
	public static function saved_trash_policy(): string {
		return self::stored()[ self::KEY_TRASH_POLICY ];
	}

	/**
	 * The policy used when no dialog could ask the editor.
	 *
	 * @return string One of Settings::POLICIES.
	 */
	public static function trash_policy(): string {
		$policy = self::saved_trash_policy();

		/**
		 * Filters the default trash policy.
		 *
		 * @since 1.0.0
		 *
		 * @param string $policy One of Settings::POLICIES.
		 */
		$policy = (string) apply_filters( 'kiln_hierarchy_guard_default_trash_policy', $policy );

		return in_array( $policy, self::POLICIES, true ) ? $policy : self::POLICY_REPARENT;
	}

	/**
	 * Each trash policy's label and description, in the order of POLICIES:
	 * the Settings tab shows them, and the trash dialog offers them when
	 * several pages are selected. Under plain permalinks no URL changes, so
	 * no description says one does.
	 *
	 * @return array<string,array{label:string,description:string}> By policy.
	 */
	public static function policy_copy(): array {
		$urls = Paths::pretty();
		$copy = [];
		foreach ( self::POLICIES as $policy ) {
			$copy[ $policy ] = self::copy_of( $policy, $urls );
		}
		return $copy;
	}

	/**
	 * One policy's label and description.
	 *
	 * @param string $policy One of POLICIES.
	 * @param bool   $urls   Whether a page's URL changes when it moves.
	 * @return array{label:string,description:string}
	 */
	private static function copy_of( string $policy, bool $urls ): array {
		return match ( $policy ) {
			self::POLICY_REPARENT       => [
				'label'       => __( 'Move subpages up one level', 'kiln-hierarchy-guard' ),
				/* translators: "Their" are the subpages of the page being trashed. */
				'description' => $urls ? __( 'Their URLs change.', 'kiln-hierarchy-guard' ) : '',
			],
			self::POLICY_TRASH_CHILDREN => [
				'label'       => __( 'Trash subpages too', 'kiln-hierarchy-guard' ),
				/* translators: "Their parent" is the page being trashed; "them" are its subpages. */
				'description' => __( 'Restoring their parent restores them with their original status.', 'kiln-hierarchy-guard' ),
			],
			self::POLICY_KEEP           => [
				'label'       => __( 'Leave subpages where they are', 'kiln-hierarchy-guard' ),
				/* translators: "Their" and "them" are the subpages of the page being trashed. */
				'description' => $urls ? __( 'Their URLs will contain “__trashed” until you move them.', 'kiln-hierarchy-guard' ) : '',
			],
		};
	}

	/**
	 * Whether code on the site makes a setting act otherwise than saved,
	 * through its filter: kiln_hierarchy_guard_post_types for the post types,
	 * kiln_hierarchy_guard_default_trash_policy for the policy. Built-in redirects
	 * have no such filter.
	 *
	 * @param string $key One of the KEY_ constants.
	 * @return bool
	 */
	public static function overridden( string $key ): bool {
		return match ( $key ) {
			self::KEY_POST_TYPES      => self::sorted( Post_Types::chosen() ) !== self::sorted( Post_Types::supported() ),
			self::KEY_TRASH_POLICY    => self::saved_trash_policy() !== self::trash_policy(),
			self::KEY_SERVE_REDIRECTS => false,
		};
	}

	/**
	 * Registers the option with its sanitize callback and defaults. Hooked on
	 * init, so the callback also covers WP-CLI and REST writes.
	 */
	public static function register_option(): void {
		register_setting(
			self::GROUP,
			self::OPTION,
			[
				'type'              => 'array',
				'sanitize_callback' => [ self::class, 'sanitize' ],
				'default'           => self::defaults(),
			]
		);
	}

	/**
	 * Sanitize callback for register_setting(): the one place a saved value
	 * is read. A value it can't read keeps the one stored, or the default
	 * when none is, and so does a key it isn't sent; input that isn't an
	 * array keeps every stored value. The Settings tab sends every key: an
	 * unticked Built-in redirects box sends the 0 of the hidden input
	 * before it.
	 *
	 * @param mixed $input Raw option value.
	 * @return array{post_types:string[]|null,trash_policy:string,serve_redirects:bool}
	 */
	public static function sanitize( $input ): array {
		$stored = self::stored();
		if ( ! is_array( $input ) ) {
			return $stored;
		}
		$types  = array_key_exists( self::KEY_POST_TYPES, $input ) ? self::read_post_types( $input[ self::KEY_POST_TYPES ] ) : false;
		$policy = self::read_policy( $input[ self::KEY_TRASH_POLICY ] ?? null );
		$serve  = $input[ self::KEY_SERVE_REDIRECTS ] ?? null;

		return [
			self::KEY_POST_TYPES      => false !== $types ? $types : $stored[ self::KEY_POST_TYPES ],
			self::KEY_TRASH_POLICY    => $policy ?? $stored[ self::KEY_TRASH_POLICY ],
			self::KEY_SERVE_REDIRECTS => rest_is_boolean( $serve ) ? rest_sanitize_boolean( $serve ) : $stored[ self::KEY_SERVE_REDIRECTS ],
		];
	}

	/**
	 * Post types as sent: null for every type, or a list of names, of which
	 * those not on offer are dropped. The form always sends the key through
	 * a hidden input, so "none ticked" arrives as [ '' ].
	 *
	 * @param mixed $types What arrives.
	 * @return string[]|null|false False when it isn't null or a list of names.
	 */
	private static function read_post_types( $types ) {
		if ( null === $types ) {
			return null;
		}
		if ( ! is_array( $types ) || [] !== array_filter( $types, static fn( $type ): bool => ! is_string( $type ) ) ) {
			return false;
		}
		return self::chosen_types( array_unique( array_map( 'sanitize_key', $types ) ) );
	}

	/**
	 * The choice a save stores: the types ticked among those on offer, plus
	 * the stored ones not on offer now, as while their plugin is inactive,
	 * which the form can't show and so can't untick. Every type on offer
	 * ticked is null, so types registered later are included, but only while
	 * no stored type is missing: otherwise a type left out would come in
	 * once its plugin is back.
	 *
	 * @param string[] $ticked Names sent.
	 * @return string[]|null
	 */
	private static function chosen_types( array $ticked ): ?array {
		$candidates = Post_Types::candidates();
		$ticked     = array_values( array_intersect( $ticked, $candidates ) );
		$missing    = self::missing_types();
		if ( [] === $missing && [] !== $candidates && [] === array_diff( $candidates, $ticked ) ) {
			return null;
		}
		return array_merge( $ticked, $missing );
	}

	/**
	 * The stored post types that aren't on offer now, as while their plugin
	 * is inactive: a save keeps them, and while any is missing, every type
	 * on offer ticked still stores a list (chosen_types()), so the Settings
	 * tab says later types are included only while none is.
	 *
	 * @return string[]
	 */
	public static function missing_types(): array {
		return array_values( array_diff( self::post_types() ?? [], Post_Types::candidates() ) );
	}

	/**
	 * A trash policy as sent, read as the key it spells: by the Settings tab's
	 * save and by the trash dialog's choice.
	 *
	 * @param mixed $policy What arrives, unslashed.
	 * @return string|null One of Settings::POLICIES, or null when it is none.
	 */
	public static function read_policy( $policy ): ?string {
		$policy = is_string( $policy ) ? sanitize_key( $policy ) : '';
		return in_array( $policy, self::POLICIES, true ) ? $policy : null;
	}

	/**
	 * Names in one order, to compare as sets.
	 *
	 * @param string[] $names Names.
	 * @return string[]
	 */
	private static function sorted( array $names ): array {
		sort( $names );
		return $names;
	}

	/**
	 * The stored values over the defaults. A save writes every key in its
	 * own shape; a value in any other shape, as a write that bypassed the
	 * save could leave, is read as the default.
	 *
	 * @return array{post_types:string[]|null,trash_policy:string,serve_redirects:bool}
	 */
	private static function stored(): array {
		$stored = get_option( self::OPTION, [] );
		$stored = is_array( $stored ) ? $stored : [];
		$read   = self::defaults();
		foreach ( array_keys( $read ) as $key ) {
			if ( array_key_exists( $key, $stored ) && self::saved_shape( $key, $stored[ $key ] ) ) {
				$read[ $key ] = $stored[ $key ];
			}
		}
		return $read;
	}

	/**
	 * Whether a stored value has the shape a save writes for its key.
	 *
	 * @param string $key   One of the KEY_ constants.
	 * @param mixed  $value Stored value.
	 * @return bool
	 */
	private static function saved_shape( string $key, $value ): bool {
		return match ( $key ) {
			self::KEY_POST_TYPES      => null === $value || ( is_array( $value ) && array_values( $value ) === $value && [] === array_filter( $value, static fn( $type ): bool => ! is_string( $type ) ) ),
			self::KEY_TRASH_POLICY    => in_array( $value, self::POLICIES, true ),
			self::KEY_SERVE_REDIRECTS => is_bool( $value ),
		};
	}
}
