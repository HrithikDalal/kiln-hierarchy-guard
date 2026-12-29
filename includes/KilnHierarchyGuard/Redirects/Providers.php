<?php
/**
 * Detects active redirect plugins.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Redirects;

use KilnHierarchyGuard\Export\Csv;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Contains the supported redirect plugins: how to detect them, the URL of their
 * screen, and their CSV import format.
 */
final class Providers {

	/**
	 * Detected plugin, and the filter callbacks that were registered when it was
	 * detected.
	 *
	 * @var array{callbacks:array<int,array<string,mixed>>,provider:array<string,string>|null}|null
	 */
	private static ?array $detected = null;

	/**
	 * Returns all supported redirect plugins. Those without a documented import
	 * format use the generic CSV format.
	 *
	 * @return array<string,array{name:string,active:bool,url:string,csv:string,note?:string}>
	 */
	public function all(): array {
		$providers = [
			'redirection'           => [
				'name'   => 'Redirection',
				'active' => defined( 'REDIRECTION_VERSION' ),
				'url'    => admin_url( 'tools.php?page=redirection.php' ),
				'csv'    => 'redirection',
			],
			'safe-redirect-manager' => [
				'name'   => 'Safe Redirect Manager',
				'active' => function_exists( 'srm_create_redirect' ),
				'url'    => admin_url( 'edit.php?post_type=redirect_rule' ),
				'csv'    => 'srm',
				/* translators: %s: a WP-CLI command, which stays as it is. */
				'note'   => sprintf( __( 'Safe Redirect Manager imports a CSV only from WP-CLI: %s', 'kiln-hierarchy-guard' ), 'wp safe-redirect-manager import <file>' ),
			],
			'yoast-premium'         => [
				'name'   => 'Yoast SEO Premium',
				'active' => defined( 'WPSEO_PREMIUM_VERSION' ),
				'url'    => admin_url( 'admin.php?page=wpseo_redirects' ),
				'csv'    => 'yoast',
			],
			'rank-math'             => [
				'name'   => 'Rank Math',
				'active' => class_exists( 'RankMath\\Helper' ) && is_callable( [ 'RankMath\\Helper', 'is_module_active' ] ) && (bool) call_user_func( [ 'RankMath\\Helper', 'is_module_active' ], 'redirections' ),
				'url'    => admin_url( 'admin.php?page=rank-math-redirections' ),
				'csv'    => 'rank-math',
				'note'   => __( 'Rank Math imports a CSV only in its PRO version.', 'kiln-hierarchy-guard' ),
			],
			'aioseo'                => [
				'name'   => 'All in One SEO',
				'active' => class_exists( 'AIOSEO\\Plugin\\Addon\\Redirects\\Redirects' ),
				'url'    => admin_url( 'admin.php?page=aioseo-redirects' ),
				'csv'    => Csv::GENERIC,
			],
			'seopress-pro'          => [
				'name'   => 'SEOPress PRO',
				'active' => defined( 'SEOPRESS_PRO_VERSION' ),
				'url'    => admin_url( 'edit.php?post_type=seopress_404' ),
				'csv'    => Csv::GENERIC,
			],
			'simple-301'            => [
				'name'   => 'Simple 301 Redirects',
				'active' => class_exists( 'Simple301Redirects' ),
				'url'    => admin_url( 'options-general.php?page=301options' ),
				'csv'    => 'simple-301',
				'note'   => __( 'Simple 301 Redirects imports every row as a 301.', 'kiln-hierarchy-guard' ),
			],
			'eps-301'               => [
				'name'   => '301 Redirects',
				'active' => defined( 'EPS_REDIRECT_VERSION' ),
				'url'    => admin_url( 'options-general.php?page=eps_redirects' ),
				'csv'    => 'eps-301',
			],
		];

		/**
		 * Filters the redirect plugins that Hierarchy Guard detects.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string,array{name:string,active:bool,url:string,csv:string,note?:string}> $providers Plugins keyed by slug: the name, whether it is active, the URL of its redirects screen, a key of Csv::LAYOUTS, and an optional note displayed before importing.
		 */
		return (array) apply_filters( 'kiln_hierarchy_guard_redirect_providers', $providers );
	}

	/**
	 * Returns the data of a detected plugin for scripts and REST responses, without
	 * its slug.
	 *
	 * @param array{slug:string,name:string,url:string,csv:string,note:string}|null $provider Result of detect().
	 * @return array{name:string,url:string,csv:string,notes:string[]}|null
	 */
	public static function described( ?array $provider ): ?array {
		if ( null === $provider ) {
			return null;
		}
		return [
			'name'  => $provider['name'],
			'url'   => $provider['url'],
			'csv'   => $provider['csv'],
			'notes' => self::import_notes( $provider ),
		];
	}

	/**
	 * Returns the notes about importing the CSV into a detected plugin, its own note
	 * first.
	 *
	 * @param array{name:string,note:string}|null $provider Result of detect().
	 * @return string[] Sentences. Empty without a plugin.
	 */
	public static function import_notes( ?array $provider ): array {
		if ( null === $provider ) {
			return [];
		}
		$skip = '' !== $provider['name']
			? /* translators: %s: name of the redirect plugin. */
			sprintf( __( 'If %s already added any of these redirects itself, skip those rows.', 'kiln-hierarchy-guard' ), $provider['name'] )
			: __( 'If your redirect plugin already added any of these redirects itself, skip those rows.', 'kiln-hierarchy-guard' );
		return '' !== $provider['note'] ? [ $provider['note'], $skip ] : [ $skip ];
	}

	/**
	 * Returns the first active redirect plugin, or null. Invalid values from the
	 * filter are replaced with defaults.
	 *
	 * @return array{slug:string,name:string,url:string,csv:string,note:string}|null
	 */
	public function detect(): ?array {
		// Detect again when the filter's callbacks have changed.
		$callbacks = $GLOBALS['wp_filter']['kiln_hierarchy_guard_redirect_providers']->callbacks ?? [];
		if ( null === self::$detected || $callbacks !== self::$detected['callbacks'] ) {
			self::$detected = [
				'callbacks' => $callbacks,
				'provider'  => $this->first_active(),
			];
		}
		return self::$detected['provider'];
	}

	/**
	 * Clears the detected plugin. Used when switching sites.
	 */
	public static function reset(): void {
		self::$detected = null;
	}

	/**
	 * Returns the first active redirect plugin, or null.
	 *
	 * @return array{slug:string,name:string,url:string,csv:string,note:string}|null
	 */
	private function first_active(): ?array {
		foreach ( $this->all() as $slug => $provider ) {
			if ( is_array( $provider ) && ! empty( $provider['active'] ) ) {
				return self::cleaned( (string) $slug, $provider );
			}
		}
		return null;
	}

	/**
	 * Validates the data of a redirect plugin and reports invalid values with
	 * _doing_it_wrong().
	 *
	 * @param string              $slug     Key of the plugin in the filter.
	 * @param array<string,mixed> $provider Value from the filter.
	 * @return array{slug:string,name:string,url:string,csv:string,note:string}
	 */
	private static function cleaned( string $slug, array $provider ): array {
		$clean    = [ 'slug' => $slug ];
		$defaults = [
			'name' => '',
			'url'  => '',
			'csv'  => Csv::GENERIC,
			'note' => '',
		];
		foreach ( $defaults as $field => $default ) {
			$value = $provider[ $field ] ?? $default;
			if ( ! is_string( $value ) || ( 'csv' === $field && ! isset( Csv::LAYOUTS[ $value ] ) ) ) {
				/* translators: 1: the redirect plugin's key in the filter, such as redirection; 2: the field, such as csv. */
				_doing_it_wrong( self::class . '::detect', esc_html( sprintf( __( 'The kiln_hierarchy_guard_redirect_providers filter gives the redirect plugin “%1$s” a “%2$s” value Hierarchy Guard can’t use.', 'kiln-hierarchy-guard' ), $slug, $field ) ), '1.0.0' );
				$value = $default;
			}
			$clean[ $field ] = $value;
		}
		$clean['name'] = trim( $clean['name'] );
		$clean['url']  = esc_url_raw( $clean['url'] );
		return $clean;
	}
}
