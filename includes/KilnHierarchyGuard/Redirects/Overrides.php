<?php
/**
 * What a recorded redirect's override may hold.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Redirects;

use KilnHierarchyGuard\Paths;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Which override values are valid, decided once: the codes an
 * administrator can choose on the Edit view, and the URL targets the
 * server can send. The Edit view's save, every read of a stored override,
 * and the server's last check after its filter ask this class; an
 * override arriving by import is read through the same check.
 */
final class Overrides {

	public const CODE_AUTOMATIC = 0;
	public const CODE_301       = 301;
	public const CODE_302       = 302;

	/**
	 * Every code an override can hold, in the order the Edit view lists them.
	 */
	public const CODES = [
		self::CODE_AUTOMATIC,
		self::CODE_301,
		self::CODE_302,
	];

	/**
	 * The code a value names: one of CODES, as a number or written as a form
	 * posts it, digits only.
	 *
	 * @param mixed $value A posted or stored value.
	 * @return int|null One of CODES, or null when the value names none.
	 */
	public static function code( $value ): ?int {
		foreach ( self::CODES as $code ) {
			if ( $code === $value || (string) $code === $value ) {
				return $code;
			}
		}
		return null;
	}

	/**
	 * A URL or a path as entered, the spaces around it dropped: '' when
	 * nothing was entered.
	 *
	 * @param string $value What was entered, stored or filtered.
	 * @return string
	 */
	public static function entered( string $value ): string {
		return trim( $value );
	}

	/**
	 * A URL target as the server sends it: through esc_url_raw(), and only
	 * while it is http(s), typed so (esc_url_raw() would read `example.org/x`
	 * as http://example.org/x), names a host, and has no part that core's
	 * redirect check refuses.
	 *
	 * @param string $url URL.
	 * @return string The URL, or '' when the server can't send it.
	 */
	public static function sendable( string $url ): string {
		$url = self::entered( $url );
		if ( ! self::is_http( $url ) ) {
			return '';
		}
		$url  = esc_url_raw( $url, [ 'http', 'https' ] );
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( ! self::is_http( $url ) || '' === $host ) {
			return '';
		}
		// wp_validate_redirect() refuses these characters here, as in an IPv6 address.
		$names = $host . wp_parse_url( $url, PHP_URL_USER ) . wp_parse_url( $url, PHP_URL_PASS );
		return false === strpbrk( $names, ':/?#@' ) ? $url : '';
	}

	/**
	 * A URL target as entered or stored: a path starting with one slash is a
	 * URL on this site, read against the home URL with its own scheme; then
	 * what sendable() makes of it.
	 *
	 * @param string $value A URL, or a path on this site.
	 * @return string The URL, or '' when the server can't send it.
	 */
	public static function url( string $value ): string {
		$url = self::entered( $value );
		if ( str_starts_with( $url, '/' ) && ! str_starts_with( $url, '//' ) ) {
			$url = Paths::home_absolute( $url );
		}
		return self::sendable( $url );
	}

	/**
	 * A stored override as it is read: its URL target as url() reads it, or
	 * none, and its code, Automatic when it names none. Null when it holds
	 * neither.
	 *
	 * @param mixed $value Stored value.
	 * @return array{url:string,code:int}|null
	 */
	public static function from_store( $value ): ?array {
		if ( ! is_array( $value ) ) {
			return null;
		}
		$url  = isset( $value['url'] ) && is_string( $value['url'] ) ? self::url( $value['url'] ) : '';
		$code = self::code( $value['code'] ?? null ) ?? self::CODE_AUTOMATIC;
		if ( '' === $url && self::CODE_AUTOMATIC === $code ) {
			return null;
		}
		return [
			'url'  => $url,
			'code' => $code,
		];
	}

	/**
	 * An override as it is stored, read as from_store() reads it: a URL on
	 * this site as its path from the home URL, with its query and fragment,
	 * so it follows the site to a new domain, as after a WordPress import
	 * there; any other URL as it is. Null when it holds neither a URL nor a
	 * chosen code.
	 *
	 * @param string $url  A URL target, or ''.
	 * @param int    $code A code.
	 * @return array{url:string,code:int}|null
	 */
	public static function to_store( string $url, int $code ): ?array {
		$target = self::from_store(
			[
				'url'  => $url,
				'code' => $code,
			]
		);
		if ( null === $target || '' === $target['url'] || ! Server::is_here( $target['url'] ) ) {
			return $target;
		}
		$fragment = (string) wp_parse_url( $target['url'], PHP_URL_FRAGMENT );
		// One leading slash: "//about/" would read back as a protocol-relative URL, and WordPress trims the extra slashes from a request anyway.
		$target['url'] = '/' . ltrim( Paths::relative( $target['url'] ), '/' ) . ( '' !== $fragment ? '#' . $fragment : '' );
		return $target;
	}

	/**
	 * Whether a URL's scheme is http or https, in any case.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function is_http( string $url ): bool {
		return in_array( strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ), [ 'http', 'https' ], true );
	}
}
