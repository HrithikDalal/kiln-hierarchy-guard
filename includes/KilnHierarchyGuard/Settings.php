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
 * Reads and sanitizes the plugin's settings, which are stored in one option.
 */
final class Settings {

	public const OPTION = 'kiln_hierarchy_guard_settings';

	/**
	 * Settings API group.
	 */
	public const GROUP = 'kiln_hierarchy_guard';

	/**
	 * Keys of the option, also used as field names.
	 */
	public const KEY_MODE            = 'mode';
	public const KEY_POST_TYPES      = 'post_types';
	public const KEY_TRASH_POLICY    = 'trash_policy';
	public const KEY_SERVE_REDIRECTS = 'serve_redirects';

	/**
	 * What the plugin does about a change that affects subpages: only warn; also
	 * apply the trash policy and record old URLs; or also redirect them.
	 */
	public const MODE_WARN     = 'warn';
	public const MODE_HANDLE   = 'handle';
	public const MODE_REDIRECT = 'redirect';

	public const MODES = [
		self::MODE_WARN,
		self::MODE_HANDLE,
		self::MODE_REDIRECT,
	];

	public const POLICY_REPARENT       = 'reparent';
	public const POLICY_TRASH_CHILDREN = 'trash_children';
	public const POLICY_KEEP           = 'keep';

	public const POLICIES = [
		self::POLICY_REPARENT,
		self::POLICY_TRASH_CHILDREN,
		self::POLICY_KEEP,
	];

	/**
	 * Returns the default settings. A null post_types means all public hierarchical
	 * types.
	 *
	 * @return array{mode:string,post_types:string[]|null,trash_policy:string,serve_redirects:bool}
	 */
	public static function defaults(): array {
		return [
			self::KEY_MODE            => self::MODE_HANDLE,
			self::KEY_POST_TYPES      => null,
			self::KEY_TRASH_POLICY    => self::POLICY_REPARENT,
			self::KEY_SERVE_REDIRECTS => false,
		];
	}

	/**
	 * Returns the selected post types before filtering, or null for all public
	 * hierarchical types.
	 *
	 * @return string[]|null
	 */
	public static function post_types(): ?array {
		return self::stored()[ self::KEY_POST_TYPES ];
	}

	/**
	 * Returns the mode.
	 *
	 * @return string One of Settings::MODES.
	 */
	public static function mode(): string {
		return self::stored()[ self::KEY_MODE ];
	}

	/**
	 * Checks whether the plugin only warns: subpages of a trashed page stay where
	 * they are, and old URLs aren't recorded.
	 *
	 * @return bool
	 */
	public static function only_warns(): bool {
		return self::MODE_WARN === self::mode();
	}

	/**
	 * Checks whether the plugin redirects old URLs.
	 *
	 * @return bool
	 */
	public static function serve_redirects(): bool {
		return self::MODE_REDIRECT === self::mode();
	}

	/**
	 * Returns the label of a mode.
	 *
	 * @param string $mode One of Settings::MODES.
	 * @return string
	 */
	public static function mode_label( string $mode ): string {
		return match ( $mode ) {
			self::MODE_WARN     => __( 'Only warn', 'kiln-hierarchy-guard' ),
			self::MODE_HANDLE   => __( 'Warn and list the redirects to add', 'kiln-hierarchy-guard' ),
			self::MODE_REDIRECT => __( 'Warn and redirect automatically', 'kiln-hierarchy-guard' ),
		};
	}

	/**
	 * Returns the saved trash policy, before filtering.
	 *
	 * @return string One of Settings::POLICIES.
	 */
	public static function saved_trash_policy(): string {
		return self::stored()[ self::KEY_TRASH_POLICY ];
	}

	/**
	 * Returns the default trash policy, used when the user hasn't chosen one.
	 *
	 * @return string One of Settings::POLICIES.
	 */
	public static function trash_policy(): string {
		$policy = self::saved_trash_policy();

		/**
		 * Filters the default trash policy. Has no effect while the setting is "Only
		 * warn".
		 *
		 * @since 1.0.0
		 *
		 * @param string $policy One of Settings::POLICIES.
		 */
		$policy = (string) apply_filters( 'kiln_hierarchy_guard_default_trash_policy', $policy );

		return in_array( $policy, self::POLICIES, true ) ? $policy : self::POLICY_REPARENT;
	}

	/**
	 * Returns the trash policy that applies when the user hasn't chosen one. In
	 * MODE_WARN, subpages always stay where they are.
	 *
	 * @return string One of Settings::POLICIES.
	 */
	public static function applied_trash_policy(): string {
		return self::only_warns() ? self::POLICY_KEEP : self::trash_policy();
	}

	/**
	 * Returns the label and description of each trash policy, in the order of
	 * POLICIES.
	 *
	 * @return array<string,array{label:string,description:string}> Keyed by policy.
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
	 * Returns the label and description of one policy.
	 *
	 * @param string $policy One of POLICIES.
	 * @param bool   $urls   Whether moving a page changes its URL.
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
	 * Checks whether a filter changes the saved value of a setting.
	 *
	 * @param string $key One of the KEY_ constants.
	 * @return bool
	 */
	public static function overridden( string $key ): bool {
		return match ( $key ) {
			self::KEY_POST_TYPES      => self::sorted( Post_Types::chosen() ) !== self::sorted( Post_Types::supported() ),
			self::KEY_TRASH_POLICY    => self::saved_trash_policy() !== self::trash_policy(),
			self::KEY_MODE, self::KEY_SERVE_REDIRECTS => false,
		};
	}

	/**
	 * Registers the option with its default and sanitize callback.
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
	 * Sanitizes the option for register_setting(). Missing or invalid keys keep
	 * their stored value.
	 *
	 * @param mixed $input Raw option value.
	 * @return array{mode:string,post_types:string[]|null,trash_policy:string,serve_redirects:bool}
	 */
	public static function sanitize( $input ): array {
		$stored = self::stored();
		if ( ! is_array( $input ) ) {
			return $stored;
		}
		$types  = array_key_exists( self::KEY_POST_TYPES, $input ) ? self::read_post_types( $input[ self::KEY_POST_TYPES ] ) : false;
		$policy = self::read_policy( $input[ self::KEY_TRASH_POLICY ] ?? null );
		$mode   = self::submitted_mode( $input, $stored[ self::KEY_MODE ] );

		return [
			self::KEY_MODE            => $mode,
			self::KEY_POST_TYPES      => false !== $types ? $types : $stored[ self::KEY_POST_TYPES ],
			self::KEY_TRASH_POLICY    => $policy ?? $stored[ self::KEY_TRASH_POLICY ],
			self::KEY_SERVE_REDIRECTS => self::MODE_REDIRECT === $mode,
		];
	}

	/**
	 * Returns the mode to store. A changed mode has priority over a changed
	 * serve_redirects.
	 *
	 * @param array<mixed> $input  Submitted settings.
	 * @param string       $stored Stored mode.
	 * @return string One of Settings::MODES.
	 */
	private static function submitted_mode( array $input, string $stored ): string {
		$mode = self::one_of( $input[ self::KEY_MODE ] ?? null, self::MODES );
		if ( null !== $mode && $mode !== $stored ) {
			return $mode;
		}
		$serve = $input[ self::KEY_SERVE_REDIRECTS ] ?? null;
		if ( ! rest_is_boolean( $serve ) || rest_sanitize_boolean( $serve ) === ( self::MODE_REDIRECT === $stored ) ) {
			return $stored;
		}
		return self::mode_for( rest_sanitize_boolean( $serve ) );
	}

	/**
	 * Returns the mode that a value of serve_redirects stands for.
	 *
	 * @param bool $serve Whether old URLs are redirected.
	 * @return string MODE_REDIRECT or MODE_HANDLE.
	 */
	private static function mode_for( bool $serve ): string {
		return $serve ? self::MODE_REDIRECT : self::MODE_HANDLE;
	}

	/**
	 * Reads the submitted post types. The form's hidden input makes an empty
	 * selection arrive as [ '' ].
	 *
	 * @param mixed $types Submitted value.
	 * @return string[]|null|false Null for all types; false when the value is invalid.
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
	 * Returns the post types to store. Null means all types, including ones
	 * registered later. Stored types that aren't registered at the moment are kept.
	 *
	 * @param string[] $ticked Submitted post type names.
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
	 * Returns the stored post types that aren't currently registered, for example
	 * because their plugin is inactive.
	 *
	 * @return string[]
	 */
	public static function missing_types(): array {
		return array_values( array_diff( self::post_types() ?? [], Post_Types::candidates() ) );
	}

	/**
	 * Validates a submitted trash policy.
	 *
	 * @param mixed $policy Submitted value, unslashed.
	 * @return string|null One of Settings::POLICIES, or null when invalid.
	 */
	public static function read_policy( $policy ): ?string {
		return self::one_of( $policy, self::POLICIES );
	}

	/**
	 * Validates a submitted value that must be one of a list.
	 *
	 * @param mixed    $value   Submitted value, unslashed.
	 * @param string[] $allowed Allowed values.
	 * @return string|null Null when invalid.
	 */
	private static function one_of( $value, array $allowed ): ?string {
		$value = is_string( $value ) ? sanitize_key( $value ) : '';
		return in_array( $value, $allowed, true ) ? $value : null;
	}

	/**
	 * Sorts names so that two lists can be compared.
	 *
	 * @param string[] $names Names.
	 * @return string[]
	 */
	private static function sorted( array $names ): array {
		sort( $names );
		return $names;
	}

	/**
	 * Returns the stored settings merged over the defaults. Invalid values are
	 * replaced by the default. If mode and serve_redirects disagree, or there is no
	 * valid mode, serve_redirects decides the mode.
	 *
	 * @return array{mode:string,post_types:string[]|null,trash_policy:string,serve_redirects:bool}
	 */
	private static function stored(): array {
		$stored = get_option( self::OPTION, [] );
		$stored = is_array( $stored ) ? $stored : [];
		$valid  = array_filter( array_intersect_key( $stored, self::defaults() ), static fn( $value, string $key ): bool => self::saved_shape( $key, $value ), ARRAY_FILTER_USE_BOTH );
		$read   = array_merge( self::defaults(), $valid );

		$redirects = self::MODE_REDIRECT === $read[ self::KEY_MODE ];
		$serve     = $valid[ self::KEY_SERVE_REDIRECTS ] ?? $redirects;
		if ( $serve !== $redirects ) {
			$read[ self::KEY_MODE ] = self::mode_for( $serve );
		}
		$read[ self::KEY_SERVE_REDIRECTS ] = self::MODE_REDIRECT === $read[ self::KEY_MODE ];
		return $read;
	}

	/**
	 * Checks whether a stored value has the correct type for its key.
	 *
	 * @param string $key   One of the KEY_ constants.
	 * @param mixed  $value Stored value.
	 * @return bool
	 */
	private static function saved_shape( string $key, $value ): bool {
		return match ( $key ) {
			self::KEY_POST_TYPES      => null === $value || ( is_array( $value ) && array_values( $value ) === $value && [] === array_filter( $value, static fn( $type ): bool => ! is_string( $type ) ) ),
			self::KEY_MODE            => in_array( $value, self::MODES, true ),
			self::KEY_TRASH_POLICY    => in_array( $value, self::POLICIES, true ),
			self::KEY_SERVE_REDIRECTS => is_bool( $value ),
		};
	}
}
