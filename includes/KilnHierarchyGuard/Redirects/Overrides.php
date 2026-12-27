<?php
/**
 * Validation of custom redirect targets and status codes.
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
 * Validates the URL and status code that an administrator can set for a
 * redirect. The edit form, stored and imported values, and the server all use
 * these checks.
 */
final class Overrides {

	public const CODE_AUTOMATIC = 0;
	public const CODE_301       = 301;
	public const CODE_302       = 302;

	/**
	 * Valid status codes, in the order of the edit form.
	 */
	public const CODES = [
		self::CODE_AUTOMATIC,
		self::CODE_301,
		self::CODE_302,
	];

	/**
	 * Returns the status code for a submitted or stored value.
	 *
	 * @param mixed $value An integer or a string of digits.
	 * @return int|null One of CODES, or null when invalid.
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
	 * Trims a submitted URL or path.
	 *
	 * @param string $value Submitted value.
	 * @return string
	 */
	public static function entered( string $value ): string {
		return trim( $value );
	}

	/**
	 * Returns a sanitized http or https URL that wp_validate_redirect() accepts, or
	 * an empty string.
	 *
	 * @param string $url URL.
	 * @return string Sanitized URL, or an empty string when invalid.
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
		// wp_validate_redirect() rejects these characters, for example in IPv6 addresses.
		$names = $host . wp_parse_url( $url, PHP_URL_USER ) . wp_parse_url( $url, PHP_URL_PASS );
		return false === strpbrk( $names, ':/?#@' ) && ! self::has_invalid_host( $url ) ? $url : '';
	}

	/**
	 * Checks whether the host of a URL contains characters that can't be in a host
	 * name, encoded or not. Letters of every language are valid. IPv6 addresses
	 * aren't host names, so they return false.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function has_invalid_host( string $url ): bool {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( '' === $host || str_contains( $host, ':' ) ) {
			return false;
		}
		// Matches ASCII letters, digits, dots, hyphens and underscores, and other characters except spaces and control characters.
		return 1 !== preg_match( '/^(?:[a-z0-9._-]|[^\x00-\x7F\p{Z}\p{Cc}])+$/iu', rawurldecode( $host ) );
	}

	/**
	 * Returns the full URL for a submitted or stored target. A path is relative to
	 * the home URL.
	 *
	 * @param string $value URL or path.
	 * @return string Sanitized URL, or an empty string when invalid.
	 */
	public static function url( string $value ): string {
		$url = self::entered( $value );
		if ( str_starts_with( $url, '/' ) && ! str_starts_with( $url, '//' ) ) {
			$url = Paths::home_absolute( $url );
		}
		return self::sendable( $url );
	}

	/**
	 * Reads a stored override. Returns null when it has neither a valid URL nor a
	 * status code.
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
	 * Prepares an override for storage. URLs on this site are stored as paths, so
	 * that they stay valid when the domain changes.
	 *
	 * @param string $url  URL, or an empty string.
	 * @param int    $code One of CODES.
	 * @return array{url:string,code:int}|null Null when there is neither a valid URL nor a status code.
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
		$path = Paths::relative( $target['url'] );
		if ( str_starts_with( $path, '//' ) ) {
			// Without the domain, this would be read as a protocol-relative URL.
			return $target;
		}
		$fragment      = (string) wp_parse_url( $target['url'], PHP_URL_FRAGMENT );
		$target['url'] = $path . ( '' !== $fragment ? '#' . $fragment : '' );
		return $target;
	}

	/**
	 * Checks whether a URL uses http or https.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function is_http( string $url ): bool {
		return in_array( strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ), [ 'http', 'https' ], true );
	}
}
