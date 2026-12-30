<?php
/**
 * CSV export of redirects.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Export;

use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Redirects\Overrides;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds CSV rows in the import format of the detected redirect plugin. The
 * status code is the one that Redirects\Server sends.
 */
final class Csv {

	/**
	 * Format for plugins without a documented import format.
	 */
	public const GENERIC = 'generic';

	/**
	 * Columns of each format, mapping the header to the value of its cells.
	 */
	public const LAYOUTS = [
		'redirection' => [
			'source' => 'old',
			'target' => 'new',
			'regex'  => 'regex',
			'code'   => 'code',
		],
		'srm'         => [
			'source' => 'old',
			'target' => 'new',
			'regex'  => 'regex',
			'code'   => 'code',
		],
		'yoast'       => [
			'Origin' => 'old',
			'Target' => 'new',
			'Type'   => 'code',
			'Format' => 'format',
		],
		'rank-math'   => [
			'source'      => 'old',
			'destination' => 'new',
			'type'        => 'code',
		],
		'simple-301'  => [
			'request'     => 'old',
			'destination' => 'new',
		],
		'eps-301'     => [
			'status' => 'code',
			'source' => 'old',
			'target' => 'new',
		],
		self::GENERIC => [
			'source' => 'old',
			'target' => 'new',
			'code'   => 'code',
		],
	];

	/**
	 * Formats without a header, for plugins that import a header as a redirect.
	 */
	private const WITHOUT_HEADER = [ 'eps-301' ];

	/**
	 * Formats of plugins that match the full request path. Their old URLs include
	 * the home URL's path, such as /blog/about/.
	 */
	private const OLD_FROM_ROOT = [ 'redirection' ];

	/**
	 * Formats of plugins that send a path target as it is. Their targets include
	 * the home URL's path.
	 */
	private const NEW_FROM_ROOT = [ 'redirection', 'eps-301' ];

	/**
	 * Formats of plugins that find an existing redirect only by an old URL without
	 * its first slash.
	 */
	private const WITHOUT_SLASH = [ 'eps-301' ];

	/**
	 * Formats of plugins that treat a path target as relative to the domain. Their
	 * targets are full URLs.
	 */
	private const FULL_TARGETS = [ 'srm' ];

	/**
	 * Formats of plugins whose import removes percent-encoded characters. Their
	 * URLs are decoded.
	 */
	private const DECODED = [ 'simple-301' ];

	/**
	 * Returns one row per redirect, after the header if the format has one.
	 *
	 * @param string                                                  $layout Key of LAYOUTS.
	 * @param array<int,array{old:string,new:string,temporary?:bool}> $pairs  Old URLs, relative to the home URL, their targets, and whether each redirect is temporary.
	 * @param bool                                                    $header Whether these are the first rows of the file.
	 * @return array<int,string[]>
	 */
	public static function rows( string $layout, array $pairs, bool $header = true ): array {
		$urls = self::converter( $layout );
		$rows = $header && ! in_array( $layout, self::WITHOUT_HEADER, true ) ? [ array_keys( self::LAYOUTS[ $layout ] ) ] : [];
		foreach ( $pairs as $pair ) {
			[ $old, $new ] = $urls( (string) $pair['old'], (string) $pair['new'] );
			$rows[]        = array_map( [ self::class, 'cell' ], self::row( $layout, $old, $new, ! empty( $pair['temporary'] ) ) );
		}
		return $rows;
	}

	/**
	 * Converts the URLs of one page of a list to the format's notation on a site
	 * whose home URL has a path, so that the list has the URLs of the CSV.
	 *
	 * @since 1.2.0
	 *
	 * @param string              $layout Key of LAYOUTS.
	 * @param array<string,mixed> $page   Result of Redirects\Pairs::page().
	 * @return array<string,mixed>
	 */
	public static function converted( string $layout, array $page ): array {
		if ( '' === self::folder() ) {
			return $page;
		}
		$urls = self::converter( $layout );
		foreach ( $page['pairs'] as $i => $pair ) {
			[ $page['pairs'][ $i ]['old'], $page['pairs'][ $i ]['new'] ] = $urls( (string) $pair['old'], (string) $pair['new'] );
		}
		foreach ( $page['unresolved'] as $i => $row ) {
			[ $page['unresolved'][ $i ]['old'] ] = $urls( (string) $row['old'], '' );
		}
		return $page;
	}

	/**
	 * Returns the path of the home URL without a trailing slash, or an empty string.
	 *
	 * @return string
	 */
	private static function folder(): string {
		return untrailingslashit( (string) wp_parse_url( Paths::home_absolute( '/' ), PHP_URL_PATH ) );
	}

	/**
	 * Returns a function that converts an old URL and its target to the format's
	 * notation. Protocol-relative targets get the home URL's scheme, because Yoast
	 * SEO Premium and Simple 301 Redirects treat them as paths.
	 *
	 * @param string $layout Key of LAYOUTS.
	 * @return \Closure(string,string):array{0:string,1:string}
	 */
	private static function converter( string $layout ): \Closure {
		// Use the home URL's scheme instead of the request's.
		$scheme   = (string) wp_parse_url( Paths::home_absolute( '/' ), PHP_URL_SCHEME );
		$folder   = self::folder();
		$old_base = in_array( $layout, self::OLD_FROM_ROOT, true ) ? $folder : '';
		$new_base = in_array( $layout, self::NEW_FROM_ROOT, true ) ? $folder : '';
		$full     = in_array( $layout, self::FULL_TARGETS, true );
		$bare     = in_array( $layout, self::WITHOUT_SLASH, true );
		$decode   = in_array( $layout, self::DECODED, true );
		return static function ( string $old, string $target ) use ( $scheme, $old_base, $new_base, $full, $bare, $decode ): array {
			$old = $old_base . ( $bare ? ltrim( $old, '/' ) : $old );
			if ( str_starts_with( $target, '//' ) ) {
				$target = $scheme . ':' . $target;
			} elseif ( str_starts_with( $target, '/' ) ) {
				$target = $full ? Paths::home_absolute( $target ) : $new_base . $target;
			}
			return $decode ? [ Paths::decoded( $old ), Paths::decoded( $target ) ] : [ $old, $target ];
		};
	}

	/**
	 * Returns the cells of one redirect.
	 *
	 * @param string $layout    Key of LAYOUTS.
	 * @param string $old_url   Old URL.
	 * @param string $new_url   New URL.
	 * @param bool   $temporary Whether the redirect uses status 302.
	 * @return string[]
	 */
	public static function row( string $layout, string $old_url, string $new_url, bool $temporary = false ): array {
		$cells = [
			'old'    => $old_url,
			'new'    => $new_url,
			'regex'  => '0',
			'code'   => (string) ( $temporary ? Overrides::CODE_302 : Overrides::CODE_301 ),
			'format' => 'plain',
		];
		return array_values( array_map( static fn( string $field ): string => $cells[ $field ], self::LAYOUTS[ $layout ] ) );
	}

	/**
	 * Escapes a cell that a spreadsheet would run as a formula, by adding an
	 * apostrophe.
	 *
	 * @param string $cell Cell value.
	 * @return string
	 */
	public static function cell( string $cell ): string {
		return '' !== $cell && in_array( $cell[0], [ '=', '+', '-', '@', "\t", "\r" ], true ) ? "'" . $cell : $cell;
	}

	/**
	 * Returns the name of the downloaded file.
	 *
	 * @param string $layout Key of LAYOUTS.
	 * @return string
	 */
	public static function filename( string $layout ): string {
		return sprintf( 'kiln-hierarchy-guard-redirects-%s-%s.csv', $layout, gmdate( 'Y-m-d' ) );
	}
}
