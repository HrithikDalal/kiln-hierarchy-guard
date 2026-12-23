<?php
/**
 * Path helpers.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard;

use WP_Post;
use WP_Rewrite;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds and normalizes page paths. A path is the page URI without the post
 * type's rewrite prefix, for example `about/team`.
 */
final class Paths {

	/**
	 * Suffix core adds to trashed slugs: `__trashed`, or `__trashed-2` and up when
	 * that slug is taken.
	 */
	private const TRASHED_SUFFIX = '/__trashed(?:-\d+)?$/';

	/**
	 * Normalizes a path like get_page_by_path(), and also drops empty segments.
	 *
	 * @param string $path Raw or decoded path, with or without slashes.
	 * @return string Normalized path without leading, trailing or empty segments.
	 */
	public static function normalize( string $path ): string {
		$path  = rawurlencode( urldecode( $path ) );
		$path  = str_replace( [ '%2F', '%20' ], [ '/', ' ' ], $path );
		$parts = explode( '/', trim( $path, '/' ) );
		$parts = array_map( 'sanitize_title_for_query', $parts );
		$parts = array_filter( $parts, static fn( string $part ): bool => '' !== $part );

		return implode( '/', $parts );
	}

	/**
	 * Returns the path of a post, built from its slug and its ancestors' slugs.
	 * Ancestors with an empty slug are skipped, as in get_page_uri().
	 *
	 * @param WP_Post             $post      Post object.
	 * @param array<int,WP_Post>  $as_before Post objects to use instead of the current ones, keyed by ID.
	 * @return string Normalized path, for example `company/about`.
	 */
	public static function uri( WP_Post $post, array $as_before = [] ): string {
		return self::chain( $post, static fn( WP_Post $item ): string => (string) $item->post_name, $as_before );
	}

	/**
	 * Returns the path a post had before it or its ancestors were trashed.
	 *
	 * @param WP_Post $post Post object.
	 * @return string Normalized path.
	 */
	public static function untrashed_uri( WP_Post $post ): string {
		return self::chain( $post, static fn( WP_Post $item ): string => self::untrashed_slug( $item ) );
	}

	/**
	 * Joins the slugs of a post and its ancestors, top level first.
	 *
	 * @param WP_Post            $post      Post object.
	 * @param callable           $slug_of   Returns the slug to use for one post.
	 * @param array<int,WP_Post> $as_before Ancestors to use instead of the current ones, keyed by ID.
	 * @return string Normalized path.
	 */
	private static function chain( WP_Post $post, callable $slug_of, array $as_before = [] ): string {
		$segments  = [ (string) $slug_of( $post ) ];
		$parent_id = (int) $post->post_parent;
		// Track visited IDs to stop at a parent loop.
		$seen = [ (int) $post->ID => true ];

		while ( $parent_id > 0 && ! isset( $seen[ $parent_id ] ) ) {
			$seen[ $parent_id ] = true;
			$parent             = $as_before[ $parent_id ] ?? get_post( $parent_id );
			if ( ! $parent instanceof WP_Post ) {
				break;
			}
			$slug = (string) $slug_of( $parent );
			if ( '' !== $slug ) {
				array_unshift( $segments, $slug );
			}
			$parent_id = (int) $parent->post_parent;
		}

		return self::normalize( implode( '/', $segments ) );
	}

	/**
	 * Returns the slug a post had before it was trashed.
	 *
	 * @param WP_Post $post Post object.
	 * @return string
	 */
	private static function untrashed_slug( WP_Post $post ): string {
		$slug = (string) $post->post_name;
		if ( ! self::is_trashed_slug( $slug ) ) {
			return $slug;
		}
		$desired = (string) get_post_meta( $post->ID, '_wp_desired_post_slug', true );
		return '' !== $desired ? $desired : self::strip_trashed_suffix( $slug );
	}

	/**
	 * Returns the slug core will give a live post when it is trashed.
	 *
	 * @param WP_Post $post The live post.
	 * @return string
	 */
	public static function trashed_slug( WP_Post $post ): string {
		$slug = (string) $post->post_name;
		if ( ! str_ends_with( $slug, '__trashed' ) ) {
			// WordPress 7.2 replaces _truncate_post_slug() with wp_truncate_slug().
			$slug = ( function_exists( 'wp_truncate_slug' ) ? wp_truncate_slug( $slug, 191 ) : _truncate_post_slug( $slug, 191 ) ) . '__trashed';
		}
		return wp_unique_post_slug( $slug, (int) $post->ID, 'trash', (string) $post->post_type, (int) $post->post_parent );
	}

	/**
	 * Checks whether the site uses pretty permalinks. Plain permalinks don't change
	 * when a page moves.
	 *
	 * @return bool
	 */
	public static function pretty(): bool {
		return '' !== (string) get_option( 'permalink_structure' );
	}

	/**
	 * Checks whether a post has a public URL to record.
	 *
	 * @param WP_Post $post Post object, usually from before the update.
	 * @return bool
	 */
	public static function is_recordable( WP_Post $post ): bool {
		if ( ! self::pretty() ) {
			return false;
		}
		if ( ! Post_Types::is_supported( (string) $post->post_type ) ) {
			return false;
		}
		if ( 'publish' !== $post->post_status ) {
			return false;
		}
		$name = (string) $post->post_name;
		if ( '' === $name || self::is_trashed_slug( $name ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Checks whether a slug has core's trashed suffix.
	 *
	 * @param string $slug Post slug or path segment.
	 * @return bool
	 */
	public static function is_trashed_slug( string $slug ): bool {
		return 1 === preg_match( self::TRASHED_SUFFIX, $slug );
	}

	/**
	 * Removes core's trashed suffix from a slug.
	 *
	 * @param string $slug Post slug.
	 * @return string The slug without `__trashed` or `__trashed-N`.
	 */
	public static function strip_trashed_suffix( string $slug ): string {
		return (string) preg_replace( self::TRASHED_SUFFIX, '', $slug );
	}

	/**
	 * Checks whether any segment of a path is a trashed slug.
	 *
	 * @param string $path Normalized path.
	 * @return bool
	 */
	public static function has_trashed_segment( string $path ): bool {
		foreach ( explode( '/', $path ) as $segment ) {
			if ( self::is_trashed_slug( $segment ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Returns the URL of a post type's path, built like get_page_link() and
	 * get_post_permalink().
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Path without the type's rewrite prefix, such as `about/team`.
	 * @param string $front     Result of Server::front() for the post, such as `de`.
	 * @return string Absolute URL, or an empty string without pretty permalinks.
	 */
	public static function url( string $post_type, string $path, string $front = '' ): string {
		global $wp_rewrite;

		if ( ! $wp_rewrite instanceof WP_Rewrite || ! self::pretty() ) {
			return '';
		}
		$path = self::normalize( $path );

		if ( 'page' === $post_type ) {
			$struct = self::behind( $front, (string) $wp_rewrite->get_page_permastruct() );
			return user_trailingslashit( home_url( str_replace( '%pagename%', $path, $struct ) ), 'page' );
		}

		$struct = $wp_rewrite->get_extra_permastruct( $post_type );
		if ( ! is_string( $struct ) || '' === $struct ) {
			return '';
		}
		return home_url( user_trailingslashit( str_replace( '%' . $post_type . '%', $path, self::behind( $front, $struct ) ) ) );
	}

	/**
	 * Puts segments in front of a permalink structure, after index.php.
	 *
	 * @param string $front  Segments, or an empty string.
	 * @param string $struct Permalink structure.
	 * @return string
	 */
	private static function behind( string $front, string $struct ): string {
		return '' !== $front ? (string) preg_replace( '#^/?(index\.php/)?#', '${1}' . $front . '/', $struct ) : $struct;
	}

	/**
	 * Converts a path on this site to a full URL that uses the home URL's scheme.
	 * home_url() alone uses https in any SSL request.
	 *
	 * @param string $path Path relative to the home URL, with any query and fragment.
	 * @return string
	 */
	public static function home_absolute( string $path ): string {
		$scheme = strtolower( (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_SCHEME ) );
		return home_url( $path, in_array( $scheme, [ 'http', 'https' ], true ) ? $scheme : null );
	}

	/**
	 * Converts a URL on this site to a path relative to the home URL, such as
	 * `/about/team/`.
	 *
	 * @param string $url Absolute URL on this site.
	 * @return string Path starting with a slash, including any query string.
	 */
	public static function relative( string $url ): string {
		$home  = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );

		// Remove the home path case-insensitively, like WP::parse_request().
		if ( '' !== $home && '/' !== $home && 0 === strcasecmp( untrailingslashit( $path ), untrailingslashit( $home ) ) ) {
			$path = '/';
		} elseif ( '' !== $home && '/' !== $home && 0 === stripos( $path, $home ) ) {
			$path = '/' . substr( $path, strlen( $home ) );
		}
		if ( '' === $path ) {
			$path = '/';
		}

		return $path . ( '' !== $query ? '?' . $query : '' );
	}

	/**
	 * Decodes a URL for display. An encoded slash stays encoded, because it doesn't
	 * separate two pages. So does a segment that isn't valid UTF-8, because
	 * esc_html() would return an empty string for it.
	 *
	 * @param string $url URL or path.
	 * @return string
	 */
	public static function decoded( string $url ): string {
		return implode(
			'/',
			array_map(
				static function ( string $segment ): string {
					$decoded = rawurldecode( (string) preg_replace( '/%(?=2f)/i', '%25', $segment ) );
					return '' !== wp_check_invalid_utf8( $decoded ) ? $decoded : $segment;
				},
				explode( '/', $url )
			)
		);
	}
}
