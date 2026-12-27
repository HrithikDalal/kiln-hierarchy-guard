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
		self::GENERIC => [
			'source' => 'old',
			'target' => 'new',
			'code'   => 'code',
		],
	];

	/**
	 * Formats of plugins that match the full request path. Their paths include the
	 * home URL's path, such as /blog/about/.
	 */
	private const FROM_ROOT = [ 'redirection' ];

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
	 * Returns the header and one row per redirect. Protocol-relative targets get
	 * the home URL's scheme, because Yoast SEO Premium and Simple 301 Redirects
	 * treat them as paths.
	 *
	 * @param string                                                  $layout Key of LAYOUTS.
	 * @param array<int,array{old:string,new:string,temporary?:bool}> $pairs  Old URLs, relative to the home URL, their targets, and whether each redirect is temporary.
	 * @return array<int,string[]>
	 */
	public static function rows( string $layout, array $pairs ): array {
		// Use the home URL's scheme instead of the request's.
		$home   = Paths::home_absolute( '/' );
		$scheme = (string) wp_parse_url( $home, PHP_URL_SCHEME );
		$base   = in_array( $layout, self::FROM_ROOT, true ) ? untrailingslashit( (string) wp_parse_url( $home, PHP_URL_PATH ) ) : '';
		$full   = in_array( $layout, self::FULL_TARGETS, true );
		$rows   = [ array_keys( self::LAYOUTS[ $layout ] ) ];
		foreach ( $pairs as $pair ) {
			$old = $base . (string) $pair['old'];
			$new = (string) $pair['new'];
			if ( str_starts_with( $new, '//' ) ) {
				$new = $scheme . ':' . $new;
			} elseif ( str_starts_with( $new, '/' ) ) {
				$new = $full ? Paths::home_absolute( $new ) : $base . $new;
			}
			if ( in_array( $layout, self::DECODED, true ) ) {
				$old = Paths::decoded( $old );
				$new = Paths::decoded( $new );
			}
			$rows[] = array_map( [ self::class, 'cell' ], self::row( $layout, $old, $new, ! empty( $pair['temporary'] ) ) );
		}
		return $rows;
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
