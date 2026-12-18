<?php
/**
 * Detects installed redirect plugins.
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
 * Known redirect plugins: a presence check, the URL of their redirects screen,
 * which CSV layout they import, and what to know before importing it.
 */
final class Providers {

	/**
	 * The provider detected in this request, with the filter's callbacks it
	 * was read with.
	 *
	 * @var array{callbacks:array<int,array<string,mixed>>,provider:array<string,string>|null}|null
	 */
	private static ?array $detected = null;

	/**
	 * Every known provider, active or not. A provider with the generic layout
	 * has no documented import format, so its download isn't named after it.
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
		];

		/**
		 * Filters the redirect plugins Hierarchy Guard can detect.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string,array{name:string,active:bool,url:string,csv:string,note?:string}> $providers Keyed by slug: the plugin's name, whether it is active, its redirects screen, one of the Csv::LAYOUTS names, and an optional sentence shown before importing.
		 */
		return (array) apply_filters( 'kiln_hierarchy_guard_redirect_providers', $providers );
	}

	/**
	 * What the scripts and the hierarchy route say about a detected provider:
	 * its fields, without its slug.
	 *
	 * @param array{slug:string,name:string,url:string,csv:string,note:string}|null $provider From detect().
	 * @return array{name:string,url:string,csv:string,note:string}|null
	 */
	public static function described( ?array $provider ): ?array {
		return null !== $provider ? array_diff_key( $provider, [ 'slug' => true ] ) : null;
	}

	/**
	 * The first active provider, with its slug, or null, read once a request
	 * while the filter's callbacks stay the same. The one place the filter's
	 * output is read: every field is text, the layout one Csv
	 * knows, and a field that isn't is told to developers and replaced.
	 *
	 * @return array{slug:string,name:string,url:string,csv:string,note:string}|null
	 */
	public function detect(): ?array {
		// Read once a request, so a filter's bad field is told once; again when the filter's callbacks change.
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
	 * Forgets the provider detected: on a switch to another site, whose
	 * active plugins may differ.
	 */
	public static function reset(): void {
		self::$detected = null;
	}

	/**
	 * The first active provider, cleaned, or null.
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
	 * A provider's fields as the plugin uses them.
	 *
	 * @param string              $slug     Its key in the filter.
	 * @param array<string,mixed> $provider What the filter gives.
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
