<?php
/**
 * Redirects old URLs.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Redirects;

use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Read_Failed;
use KilnHierarchyGuard\Settings;
use WpOrg\Requests\Iri;
use WP;
use WP_Post;
use WP_Rewrite;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Redirects 404 requests for recorded URLs. Runs before redirect_canonical(),
 * which would guess a target, and before wp_old_slug_redirect().
 */
final class Server {

	public const PRIORITY = 9;

	/**
	 * Default maximum number of path segments.
	 */
	public const MAX_SEGMENTS = 20;

	/**
	 * Maximum number of segments in front of a page's path, as in `/language/de/`.
	 */
	private const FRONT_SEGMENTS = 2;

	/**
	 * Reasons for not sending a redirect: too many segments, target is the old URL
	 * itself, target is another recorded old URL, the mode isn't
	 * Settings::MODE_REDIRECT, or permalinks are plain.
	 */
	public const REFUSAL_TOO_DEEP = 'too_deep';
	public const REFUSAL_LOOP     = 'loop';
	public const REFUSAL_CHAINED  = 'chained';
	public const REFUSAL_OFF      = 'off';
	public const REFUSAL_PLAIN    = 'plain';

	/**
	 * Resolves old paths.
	 *
	 * @var Resolver
	 */
	private Resolver $resolver;

	/**
	 * Constructor.
	 *
	 * @param Resolver $resolver Resolves old paths.
	 */
	public function __construct( Resolver $resolver ) {
		$this->resolver = $resolver;
	}

	/**
	 * Hooks into core.
	 */
	public function register(): void {
		add_action( 'template_redirect', [ $this, 'maybe_redirect' ], self::PRIORITY );
	}

	/**
	 * Redirects the current 404 request if its URL is recorded.
	 */
	public function maybe_redirect(): void {
		$target = $this->target_for_current_request();
		if ( null === $target ) {
			return;
		}

		// Allow the host of a custom URL for this redirect.
		$allow_host = static fn( $hosts ): array => array_merge( (array) $hosts, [ $target['host'] ] );
		if ( '' !== $target['host'] ) {
			add_filter( 'allowed_redirect_hosts', $allow_host );
		}
		// Prevent browsers from storing redirects that a restore or edit could change.
		// This filter runs after 'wp_redirect', in which other plugins set their own headers.
		$no_cache = static function ( $status ) {
			nocache_headers();
			return $status;
		};
		add_filter( 'wp_redirect_status', $no_cache, PHP_INT_MAX );
		// wp_safe_redirect() would redirect an invalid URL to wp-admin.
		if ( '' !== wp_validate_redirect( $target['url'], '' ) && wp_safe_redirect( $target['url'], $target['status'], 'Hierarchy Guard' ) ) {
			exit;
		}
		remove_filter( 'wp_redirect_status', $no_cache, PHP_INT_MAX );
		remove_filter( 'allowed_redirect_hosts', $allow_host );
	}

	/**
	 * Returns the redirect for the current request, or null when there is none or
	 * the ledger can't be read.
	 *
	 * @return array{url:string,status:int,host:string}|null `host` is the allowed host of a custom URL, or empty for a page.
	 */
	public function target_for_current_request(): ?array {
		$request = $this->request();
		if ( null === $request ) {
			return null;
		}
		try {
			$found = $this->resolve_request( $request['path'] );
			return null !== $found ? $this->sendable( $found, $request ) : null;
		} catch ( Read_Failed ) {
			return null;
		}
	}

	/**
	 * Returns the current request if it is a GET or HEAD request with a 404
	 * response and redirects are enabled. Another plugin may have changed the
	 * response to 410 (Gone).
	 *
	 * @return array{path:string,page:int,paged:int,cpage:int,trackback:bool,feed:string,embed:bool}|null
	 */
	private function request(): ?array {
		global $wp;

		if ( ! is_404() || 410 === http_response_code() || null !== self::switch_refusal() || ! in_array( $this->request_method(), [ 'GET', 'HEAD' ], true ) || ! $wp instanceof WP ) {
			return null;
		}
		$request = self::parse_request( (string) $wp->request );
		return '' !== $request['path'] ? $request : null;
	}

	/**
	 * Returns the target of a request path from the first post type that has one.
	 *
	 * @param string $path Normalized request path without suffixes.
	 * @return array{type:string,path:string,front:string,target:WP_Post|string,temporary:bool,code:int}|null
	 */
	private function resolve_request( string $path ): ?array {
		foreach ( self::attempts( $path ) as [ $type, $candidate, $front ] ) {
			if ( null !== self::refusal( $type, $candidate, '' ) ) {
				continue;
			}
			$temporary = false;
			$code      = 0;
			$target    = $this->resolver->resolve( $type, $candidate, $temporary, $code, $front );
			if ( null !== $target ) {
				return [
					'type'      => $type,
					'path'      => $candidate,
					'front'     => $front,
					'target'    => $target,
					'temporary' => (bool) $temporary,
					'code'      => (int) $code,
				];
			}
		}
		return null;
	}

	/**
	 * Builds the URL and status code of a redirect. Returns null when the URL isn't
	 * valid or would cause a loop.
	 *
	 * @param array{type:string,path:string,front:string,target:WP_Post|string,temporary:bool,code:int}   $found   Result of resolve_request().
	 * @param array{path:string,page:int,paged:int,cpage:int,trackback:bool,feed:string,embed:bool} $request Parsed request.
	 * @return array{url:string,status:int,host:string}|null
	 */
	private function sendable( array $found, array $request ): ?array {
		// Suffixes such as page numbers are added only to pages.
		$post = $found['target'] instanceof WP_Post ? $found['target'] : null;
		$url  = null !== $post ? $this->page_url( $post, $request ) : self::url_target( (string) $found['target'] );
		if ( '' === $url ) {
			return null;
		}
		$status = self::status_for( $found['code'], $found['temporary'], $post, $request['path'] );

		/**
		 * Filters the URL of a redirect. For a custom URL, the host must be the saved
		 * one, this site's, or one added with allowed_redirect_hosts.
		 *
		 * @since 1.0.0
		 *
		 * @param string       $url    Target URL, including the request's query string.
		 * @param WP_Post|null $target Target post, or null for a custom URL.
		 * @param string       $path   Normalized request path without suffixes.
		 */
		$url = (string) apply_filters( 'kiln_hierarchy_guard_redirect_url', $this->append_query_string( $url ), $post, $request['path'] );
		$url = null !== $post ? wp_validate_redirect( $url, '' ) : Overrides::sendable( $url );
		if ( '' === $url || null !== self::url_refusal( $found['type'], $found['path'], null !== $post ? '' : $url, $this->resolver, $found['front'] ) || $this->requested( $url, null !== $post ) ) {
			return null;
		}
		return [
			'url'    => $url,
			'status' => $status,
			// Core compares the host after wp_sanitize_redirect() has encoded it.
			'host'   => null !== $post ? '' : (string) wp_parse_url( wp_sanitize_redirect( (string) $found['target'] ), PHP_URL_HOST ),
		];
	}

	/**
	 * Returns the permalink of a page with the suffixes of the request, or an empty
	 * string.
	 *
	 * @param WP_Post                                                                                $post    Target post.
	 * @param array{path:string,page:int,paged:int,cpage:int,trackback:bool,feed:string,embed:bool} $request Parsed request.
	 * @return string
	 */
	private function page_url( WP_Post $post, array $request ): string {
		$url = get_permalink( $post );
		return is_string( $url ) && '' !== $url ? $this->reapply_suffixes( $url, $post, $request ) : '';
	}

	/**
	 * Returns a custom URL, using https for this site's URLs when the request uses
	 * SSL.
	 *
	 * @param string $url Custom URL.
	 * @return string
	 */
	private static function url_target( string $url ): string {
		return is_ssl() && self::is_here( $url ) ? set_url_scheme( $url, 'https' ) : $url;
	}

	/**
	 * Checks whether a URL is the requested one, which would cause a loop.
	 *
	 * @param string $url  URL to redirect to.
	 * @param bool   $page Whether the target is a page.
	 * @return bool
	 */
	private function requested( string $url, bool $page ): bool {
		return ( $page || self::is_here( $url ) ) && self::same_path( $url, $this->request_uri() );
	}

	/**
	 * Returns the status code of a redirect: the custom one, or 302 while a restore
	 * could still undo the move, or 301.
	 *
	 * @param int          $code      Custom status code, or Overrides::CODE_AUTOMATIC.
	 * @param bool         $temporary Whether a restore could still undo the move.
	 * @param WP_Post|null $post      Target post, or null for a custom URL.
	 * @param string       $path      Normalized request path without suffixes.
	 * @return int
	 */
	public static function status_for( int $code, bool $temporary, ?WP_Post $post, string $path ): int {
		/**
		 * Filters the HTTP status code of a redirect. Allowed values are 301, 302, 307
		 * and 308.
		 *
		 * @since 1.0.0
		 *
		 * @param int          $status Custom status code, or 302 while a restore could still undo the move, or 301.
		 * @param WP_Post|null $target Target post, or null for a custom URL.
		 * @param string       $path   Normalized request path without suffixes.
		 */
		$status = (int) apply_filters( 'kiln_hierarchy_guard_redirect_status', Overrides::CODE_AUTOMATIC !== $code ? $code : ( $temporary ? Overrides::CODE_302 : Overrides::CODE_301 ), $post, $path );
		return in_array( $status, [ 301, 302, 307, 308 ], true ) ? $status : 301;
	}

	/**
	 * Checks whether a status code is temporary.
	 *
	 * @param int $status Result of status_for().
	 * @return bool
	 */
	public static function is_temporary( int $status ): bool {
		return in_array( $status, [ Overrides::CODE_302, 307 ], true );
	}

	/**
	 * Checks whether old URLs of a post type are redirected.
	 *
	 * @param string $type Post type name.
	 * @return bool
	 */
	public static function serves( string $type ): bool {
		return null === self::switch_refusal() && is_post_type_viewable( $type );
	}

	/**
	 * Returns the first reason why the redirect of a record isn't sent.
	 *
	 * @param string        $type     Post type name.
	 * @param string        $path     Normalized old path without the rewrite prefix.
	 * @param string        $url      Custom URL, or an empty string.
	 * @param int           $under    Number of segments that requests have after the path: 1 for a root-list record without a custom URL.
	 * @param Resolver|null $resolver Resolver to use, or null for a new one.
	 * @param string        $front    Result of front() for the post that the record belongs to.
	 * @return string|null One of the REFUSAL_ constants, or null.
	 */
	public static function refusal( string $type, string $path, string $url, int $under = 0, ?Resolver $resolver = null, string $front = '' ): ?string {
		if ( self::too_deep( $type, $path, $under ) ) {
			return self::REFUSAL_TOO_DEEP;
		}
		return self::url_refusal( $type, $path, $url, $resolver, $front ) ?? self::switch_refusal();
	}

	/**
	 * Returns the reason why a custom URL can't be the target of an old path: it is
	 * the old URL itself or another recorded old URL.
	 *
	 * @param string        $type     Post type name.
	 * @param string        $path     Normalized old path without the rewrite prefix.
	 * @param string        $url      Custom URL, or an empty string.
	 * @param Resolver|null $resolver Resolver to use, or null for a new one.
	 * @param string        $front    Result of front() for the post that the record belongs to.
	 * @return string|null REFUSAL_LOOP, REFUSAL_CHAINED, or null.
	 */
	public static function url_refusal( string $type, string $path, string $url, ?Resolver $resolver = null, string $front = '' ): ?string {
		$url = self::resolved( $url );
		if ( ! self::is_here( $url ) ) {
			return null;
		}
		if ( self::same_path( $url, self::old_url( $type, $path, $front ) ) ) {
			return self::REFUSAL_LOOP;
		}
		return self::redirected( $resolver ?? new Resolver( new Ledger() ), $url ) ? self::REFUSAL_CHAINED : null;
	}

	/**
	 * Resolves the `.` and `..` segments of a URL, as browsers do. Non-ASCII
	 * characters are percent-encoded, unless the home URL contains them as they are.
	 *
	 * @param string $url URL, or an empty string.
	 * @return string
	 */
	public static function resolved( string $url ): string {
		$iri     = new Iri( $url );
		$encoded = (string) $iri->uri;
		return self::is_here( $encoded ) ? $encoded : (string) $iri->iri;
	}

	/**
	 * Returns the settings that prevent redirects.
	 *
	 * @return string[] REFUSAL_OFF and REFUSAL_PLAIN, if they apply.
	 */
	public static function switch_refusals(): array {
		$reasons = [];
		if ( ! Settings::serve_redirects() ) {
			$reasons[] = self::REFUSAL_OFF;
		}
		if ( ! Paths::pretty() ) {
			$reasons[] = self::REFUSAL_PLAIN;
		}
		return $reasons;
	}

	/**
	 * Returns the first setting that prevents redirects.
	 *
	 * @return string|null REFUSAL_OFF, REFUSAL_PLAIN, or null.
	 */
	public static function switch_refusal(): ?string {
		return self::switch_refusals()[0] ?? null;
	}

	/**
	 * Checks whether an old path has more segments than the server redirects.
	 *
	 * @param string $type  Post type name.
	 * @param string $path  Normalized old path without the rewrite prefix.
	 * @param int    $under Number of segments that requests have after the path.
	 * @return bool
	 */
	public static function too_deep( string $type, string $path, int $under = 0 ): bool {
		return substr_count( $path, '/' ) + 1 + $under > self::room( $type );
	}

	/**
	 * Returns the maximum number of segments for the old paths of a post type, not
	 * counting its rewrite prefix.
	 *
	 * @param string $type Post type name.
	 * @return int
	 */
	public static function room( string $type ): int {
		$prefix = self::old_prefix( $type );
		return self::max_segments() - ( '' !== $prefix ? substr_count( $prefix, '/' ) + 1 : 0 );
	}

	/**
	 * Returns the absolute URL of an old path. With plain permalinks, this is the
	 * URL that it would have with pretty permalinks.
	 *
	 * @param string $type  Post type name.
	 * @param string $path  Normalized old path.
	 * @param string $front Result of front() for the post that the path belongs to.
	 * @return string
	 */
	public static function old_url( string $type, string $path, string $front = '' ): string {
		$url = Paths::url( $type, $path, $front );
		if ( '' !== $url ) {
			return $url;
		}
		$prefix = self::old_prefix( $type );
		return Paths::home_absolute( '/' . ( '' !== $prefix ? $prefix . '/' : '' ) . $path . '/' );
	}

	/**
	 * Returns the rewrite prefix of a post type. With plain permalinks, this is its
	 * rewrite slug.
	 *
	 * @param string $type Post type name.
	 * @return string
	 */
	public static function old_prefix( string $type ): string {
		$prefix = self::prefix( $type );
		if ( '' !== $prefix || 'page' === $type || Paths::pretty() ) {
			return $prefix;
		}
		$object  = get_post_type_object( $type );
		$rewrite = null !== $object && is_array( $object->rewrite ) ? $object->rewrite : [];
		return Paths::normalize( (string) ( $rewrite['slug'] ?? '' ) );
	}

	/**
	 * Checks whether two URLs have the same path after decoding and normalizing.
	 * Query strings and fragments are ignored.
	 *
	 * @param string $url   A URL or a request URI.
	 * @param string $other Another URL or request URI.
	 * @return bool
	 */
	public static function same_path( string $url, string $other ): bool {
		return Paths::normalize( (string) wp_parse_url( $url, PHP_URL_PATH ) ) === Paths::normalize( (string) wp_parse_url( $other, PHP_URL_PATH ) );
	}

	/**
	 * Checks whether a URL is another recorded old URL that is redirected. Custom
	 * URLs can't point to one, which prevents loops.
	 *
	 * @param Resolver $resolver Resolves old paths.
	 * @param string   $url      URL on this site.
	 * @return bool
	 */
	public static function redirected( Resolver $resolver, string $url ): bool {
		$path = self::request_path( $url );
		if ( '' === $path ) {
			return false;
		}
		foreach ( self::attempts( $path ) as [ $type, $candidate, $front ] ) {
			if ( null !== $resolver->resolve( $type, $candidate, front: $front ) ) {
				// url_to_postid() reads query arguments such as ?p= before the path.
				return ! self::shows_post( (string) strtok( $url, '?#' ) );
			}
		}
		return false;
	}

	/**
	 * Checks whether a URL displays a publicly viewable post, page or attachment.
	 *
	 * @param string $url URL on this site.
	 * @return bool
	 */
	public static function shows_post( string $url ): bool {
		$id = url_to_postid( $url );
		return $id > 0 && is_post_publicly_viewable( $id );
	}

	/**
	 * Checks whether a URL belongs to this site: it has the same host and port, and
	 * its path is inside the home URL's path. The scheme is ignored.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function is_here( string $url ): bool {
		$home = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$path = trailingslashit( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		// The comparison isn't case-sensitive, as in WP::parse_request().
		return self::origin( $url ) === self::origin( home_url() ) && 0 === stripos( $path, '' !== $home ? $home : '/' );
	}

	/**
	 * Returns the lowercase host of a URL, with the port if it isn't the default
	 * one.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function origin( string $url ): string {
		$parts   = wp_parse_url( $url );
		$parts   = is_array( $parts ) ? $parts : [];
		$port    = (int) ( $parts['port'] ?? 0 );
		$default = 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) ) ? 443 : 80;
		return strtolower( (string) ( $parts['host'] ?? '' ) ) . ( $port > 0 && $port !== $default ? ':' . $port : '' );
	}

	/**
	 * Returns the normalized request path of a URL on this site, without the home
	 * path and suffixes.
	 *
	 * @param string $url URL on this site.
	 * @return string
	 */
	public static function request_path( string $url ): string {
		return self::parse_request( (string) wp_parse_url( Paths::relative( $url ), PHP_URL_PATH ) )['path'];
	}

	/**
	 * Returns the maximum number of path segments of a request.
	 *
	 * @return int
	 */
	public static function max_segments(): int {
		/**
		 * Filters the maximum number of path segments that a request can have to be
		 * redirected.
		 *
		 * @since 1.0.0
		 *
		 * @param int $max Number of segments. Default 20.
		 */
		return (int) apply_filters( 'kiln_hierarchy_guard_max_segments', self::MAX_SEGMENTS );
	}

	/**
	 * Returns the normalized rewrite prefix of a post type. Empty for pages and for
	 * post types without pretty permalinks.
	 *
	 * @param string $type Post type name.
	 * @return string
	 */
	public static function prefix( string $type ): string {
		global $wp_rewrite;

		if ( 'page' === $type || ! $wp_rewrite instanceof WP_Rewrite ) {
			return '';
		}
		$struct = $wp_rewrite->get_extra_permastruct( $type );
		if ( ! is_string( $struct ) || '' === $struct ) {
			return '';
		}
		$prefix = trim( str_replace( '%' . $type . '%', '', $struct ), '/' );
		if ( str_starts_with( $prefix, $wp_rewrite->index . '/' ) ) {
			$prefix = substr( $prefix, strlen( $wp_rewrite->index ) + 1 );
		}
		return Paths::normalize( $prefix );
	}

	/**
	 * Splits a request into its path and the suffixes that core adds, such as page
	 * numbers and feeds.
	 *
	 * @param string $request Request path without the home path.
	 * @return array{path:string,page:int,paged:int,cpage:int,trackback:bool,feed:string,embed:bool}
	 */
	private static function parse_request( string $request ): array {
		global $wp_rewrite;

		$index   = $wp_rewrite instanceof WP_Rewrite ? $wp_rewrite->index : 'index.php';
		$request = trim( $request, '/' );
		if ( str_starts_with( $request, $index . '/' ) ) {
			$request = substr( $request, strlen( $index ) + 1 );
		}

		$segments      = array_values( array_filter( explode( '/', $request ), static fn( string $segment ): bool => '' !== $segment ) );
		$parts         = self::suffixes( $segments );
		$parts['path'] = Paths::normalize( implode( '/', $segments ) );

		return $parts;
	}

	/**
	 * Removes the suffix from the segments of a request and returns it.
	 *
	 * @param string[] $segments Segments of the request; updated.
	 * @return array{path:string,page:int,paged:int,cpage:int,trackback:bool,feed:string,embed:bool} The suffix, with an empty path.
	 */
	private static function suffixes( array &$segments ): array {
		global $wp_rewrite;

		$cbase = $wp_rewrite instanceof WP_Rewrite ? $wp_rewrite->comments_pagination_base : 'comment-page';
		$parts = [
			'path'      => '',
			'page'      => 0,
			'paged'     => 0,
			'cpage'     => 0,
			'trackback' => false,
			'feed'      => '',
			'embed'     => false,
		];
		$last  = (string) end( $segments );

		if ( 'embed' === $last ) {
			array_pop( $segments );
			$parts['embed'] = true;
		} elseif ( 'trackback' === $last && count( $segments ) > 1 ) {
			array_pop( $segments );
			$parts['trackback'] = true;
		} elseif ( count( $segments ) > 1 && 1 === preg_match( '/^' . preg_quote( $cbase, '/' ) . '-(\d+)$/', $last, $cpage ) ) {
			array_pop( $segments );
			$parts['cpage'] = (int) $cpage[1];
		} else {
			$parts = self::feed_or_page( $segments, $last ) + $parts;
		}
		return $parts;
	}

	/**
	 * Removes a feed name or page number from the segments of a request and returns
	 * it.
	 *
	 * @param string[] $segments Segments of the request; updated.
	 * @param string   $last     The last segment.
	 * @return array<string,int|string> The feed, the page or the paged number, or nothing.
	 */
	private static function feed_or_page( array &$segments, string $last ): array {
		global $wp_rewrite;

		$feeds = $wp_rewrite instanceof WP_Rewrite ? (array) $wp_rewrite->feeds : [ 'feed', 'rdf', 'rss', 'rss2', 'atom' ];
		if ( in_array( $last, $feeds, true ) ) {
			array_pop( $segments );
			if ( 'feed' === end( $segments ) ) {
				array_pop( $segments );
			}
			return [ 'feed' => 'feed' === $last ? get_default_feed() : $last ];
		}
		if ( '' === $last || ! ctype_digit( $last ) ) {
			return [];
		}
		array_pop( $segments );
		if ( end( $segments ) === self::pagination_base() ) {
			array_pop( $segments );
			return [ 'paged' => (int) $last ];
		}
		return [ 'page' => (int) $last ];
	}

	/**
	 * Returns the part of a URL that comes before the number of a page of posts.
	 *
	 * @return string
	 */
	private static function pagination_base(): string {
		global $wp_rewrite;
		return $wp_rewrite instanceof WP_Rewrite ? $wp_rewrite->pagination_base : 'page';
	}

	/**
	 * Returns the post types and paths that a request path can match: custom post
	 * types by the length of their rewrite prefix, then pages.
	 *
	 * @param string $path Normalized request path without suffixes.
	 * @return array<int,array{0:string,1:string}>
	 */
	public static function candidates( string $path ): array {
		global $wp_rewrite;

		$typed = [];
		if ( $wp_rewrite instanceof WP_Rewrite ) {
			foreach ( Post_Types::supported() as $type ) {
				if ( 'page' === $type ) {
					continue;
				}
				$prefix = self::prefix( $type );
				if ( '' !== $prefix && str_starts_with( $path, $prefix . '/' ) ) {
					$typed[] = [ strlen( $prefix ), $type, substr( $path, strlen( $prefix ) + 1 ) ];
				}
			}
		}

		usort( $typed, static fn( array $a, array $b ): int => $b[0] <=> $a[0] );

		$candidates = array_map( static fn( array $entry ): array => [ $entry[1], $entry[2] ], $typed );
		if ( Post_Types::is_supported( 'page' ) ) {
			$candidates[] = [ 'page', $path ];
		}

		return $candidates;
	}

	/**
	 * Returns a request path and, if another plugin can change permalinks, the path
	 * without its first segments, which can be a language.
	 *
	 * @param string $path Normalized request path without suffixes.
	 * @return array<string,string> Paths, keyed by the segments left out.
	 */
	public static function splits( string $path ): array {
		$segments = explode( '/', $path );
		$longest  = self::links_change() ? min( self::FRONT_SEGMENTS, count( $segments ) - 1 ) : 0;
		$splits   = [];
		for ( $length = 0; $length <= $longest; $length++ ) {
			$splits[ implode( '/', array_slice( $segments, 0, $length ) ) ] = implode( '/', array_slice( $segments, $length ) );
		}
		return $splits;
	}

	/**
	 * Returns the candidates of each path from splits().
	 *
	 * @param string $path Normalized request path without suffixes.
	 * @return array<int,array{0:string,1:string,2:string}> Post type, path and the segments left out.
	 */
	public static function attempts( string $path ): array {
		$attempts = [];
		foreach ( self::splits( $path ) as $front => $rest ) {
			foreach ( self::candidates( $rest ) as [ $type, $candidate ] ) {
				$attempts[] = [ $type, $candidate, (string) $front ];
			}
		}
		return $attempts;
	}

	/**
	 * Returns what another plugin adds in front of a post's path in its permalink,
	 * such as the language `de` in `/de/company/about/`.
	 *
	 * @param int $post_id Post ID, or 0 for none.
	 * @return string Segments, or an empty string.
	 */
	public static function front( int $post_id ): string {
		$post = $post_id > 0 && Paths::pretty() && self::links_change() ? get_post( $post_id ) : null;
		if ( null === $post ) {
			return '';
		}
		$link = self::sample_link( $post );
		$path = self::path_of( $link );
		$own  = '/' . Rules::request_path( (string) $post->post_type, Paths::uri( $post ) );
		return self::is_here( $link ) && str_ends_with( $path, $own ) ? substr( $path, 0, -strlen( $own ) ) : '';
	}

	/**
	 * Returns the permalink of a post, with its path even when the post is a draft or
	 * in the Trash.
	 *
	 * @param WP_Post $post Post object.
	 * @return string
	 */
	private static function sample_link( WP_Post $post ): string {
		$sample         = clone $post;
		$sample->filter = 'sample';
		return (string) get_permalink( $sample );
	}

	/**
	 * Returns the normalized path of a URL on this site, without the home path and
	 * index.php, but with suffixes such as `feed`.
	 *
	 * @param string $url URL on this site.
	 * @return string
	 */
	public static function path_of( string $url ): string {
		return Paths::normalize( (string) preg_replace( '#^/index\.php(?:/|$)#', '', (string) strtok( Paths::relative( $url ), '?' ) ) );
	}

	/**
	 * Checks whether the path of a URL is the path of the post that url_to_postid()
	 * returned for it. The home URL is accepted too, with or without what front()
	 * returns, unless it has a query string without the post's ID, as in `/?s=x`.
	 *
	 * @param string  $url  URL on this site.
	 * @param WP_Post $post The post.
	 * @return bool
	 */
	public static function is_url_of( string $url, WP_Post $post ): bool {
		$front = self::front( (int) $post->ID );
		$own   = ltrim( $front . '/' . Rules::request_path( (string) $post->post_type, Paths::uri( $post ) ), '/' );
		$path  = self::path_of( $url );
		if ( $path === $own ) {
			return true;
		}
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		return in_array( $path, [ self::path_of( self::sample_link( $post ) ), $front, '' ], true )
			&& ( '' === $query || 1 === preg_match( '/(?:^|&)(?:p|page_id)=' . $post->ID . '(?:&|$)/', $query ) );
	}

	/**
	 * Checks whether another plugin can change the permalinks of pages and custom
	 * post types.
	 *
	 * @return bool
	 */
	public static function links_change(): bool {
		return has_filter( 'page_link' ) || has_filter( '_get_page_link' ) || has_filter( 'post_type_link' );
	}

	/**
	 * Adds the suffixes of the request to a permalink.
	 *
	 * @param string                                                       $url     Target permalink.
	 * @param WP_Post                                                      $target  Target post.
	 * @param array{path:string,page:int,paged:int,cpage:int,trackback:bool,feed:string,embed:bool} $request Parsed request.
	 * @return string
	 */
	private function reapply_suffixes( string $url, WP_Post $target, array $request ): string {
		global $wp_rewrite;

		if ( $request['embed'] ) {
			return user_trailingslashit( trailingslashit( $url ) . 'embed', 'embed' );
		}
		if ( '' !== $request['feed'] ) {
			$feed = (string) get_post_comments_feed_link( $target->ID, $request['feed'] );
			return '' !== $feed ? $feed : $url;
		}
		if ( $request['trackback'] ) {
			return user_trailingslashit( trailingslashit( $url ) . 'trackback', 'single_trackback' );
		}
		if ( $request['cpage'] > 0 ) {
			$base = $wp_rewrite instanceof WP_Rewrite ? $wp_rewrite->comments_pagination_base : 'comment-page';
			return user_trailingslashit( trailingslashit( $url ) . $base . '-' . $request['cpage'], 'commentpaged' );
		}
		if ( $request['paged'] > 1 ) {
			return user_trailingslashit( trailingslashit( $url ) . self::pagination_base() . '/' . $request['paged'], 'paged' );
		}
		if ( $request['page'] > 1 ) {
			return user_trailingslashit( trailingslashit( $url ) . $request['page'], 'single_paged' );
		}
		return $url;
	}

	/**
	 * Adds the query string of the request to a URL. It is read from the request
	 * URI, as in redirect_canonical(), because some servers change QUERY_STRING.
	 *
	 * @param string $url Target URL.
	 * @return string
	 */
	private function append_query_string( string $url ): string {
		$query = (string) wp_parse_url( $this->request_uri(), PHP_URL_QUERY );
		if ( '' === $query ) {
			return $url;
		}
		// Insert the query string before the fragment.
		$parts    = explode( '#', $url, 2 );
		$parts[0] = $parts[0] . ( str_contains( $parts[0], '?' ) ? '&' : '?' ) . $query;
		return implode( '#', $parts );
	}

	/**
	 * Returns the sanitized request URI, or an empty string in WP-CLI and cron.
	 *
	 * @return string
	 */
	private function request_uri(): string {
		// sanitize_text_field() would remove percent-encoded characters.
		return isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( (string) wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
	}

	/**
	 * Returns the request method in uppercase. Defaults to GET.
	 *
	 * @return string
	 */
	private function request_method(): string {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( (string) wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'get';
		return strtoupper( $method );
	}
}
