<?php
/**
 * Serves redirects for old hierarchical URLs.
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
use WP;
use WP_Post;
use WP_Rewrite;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs on 404s at template_redirect priority 9, before redirect_canonical()
 * and its fuzzy guess, and before wp_old_slug_redirect().
 */
final class Server {

	public const PRIORITY = 9;

	/**
	 * Default cap on request path segments.
	 */
	public const MAX_SEGMENTS = 20;

	/**
	 * Why the server would not send a record's redirect, as refusal() names
	 * it: deeper than the segment cap, a URL target at its own old URL, a
	 * URL target that is another old URL this plugin redirects, built-in
	 * redirects off, plain permalinks.
	 */
	public const REFUSAL_TOO_DEEP = 'too_deep';
	public const REFUSAL_LOOP     = 'loop';
	public const REFUSAL_CHAINED  = 'chained';
	public const REFUSAL_OFF      = 'off';
	public const REFUSAL_PLAIN    = 'plain';

	/**
	 * Resolver.
	 *
	 * @var Resolver
	 */
	private Resolver $resolver;

	/**
	 * Constructor.
	 *
	 * @param Resolver $resolver Resolver.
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
	 * Redirects and exits when the current 404 maps to a page or a URL.
	 */
	public function maybe_redirect(): void {
		$target = $this->target_for_current_request();
		if ( null === $target ) {
			return;
		}

		// An administrator can point a redirect at another site, so that site's host is allowed for this redirect.
		$allow_host = static fn( $hosts ): array => array_merge( (array) $hosts, [ $target['host'] ] );
		if ( '' !== $target['host'] ) {
			add_filter( 'allowed_redirect_hosts', $allow_host );
		}
		// wp_safe_redirect() sends visitors to wp-admin when it refuses a URL, so the URL is checked first: a refused one leaves the 404.
		if ( '' !== wp_validate_redirect( $target['url'], '' ) ) {
			// A restore or an edit can make a redirect wrong, so browsers are asked not to keep it.
			nocache_headers();
			if ( wp_safe_redirect( $target['url'], $target['status'], 'Hierarchy Guard' ) ) {
				exit;
			}
		}
		remove_filter( 'allowed_redirect_hosts', $allow_host );
	}

	/**
	 * The redirect for the current request, or null when there is none: a
	 * 404 the server answers, the record that answers it, then what it sends.
	 * A ledger lookup that failed on the way, for the record or for whether a
	 * URL target is another old URL, sends nothing: WordPress's own 404
	 * stands for this request, and the next one looks again.
	 *
	 * @return array{url:string,status:int,host:string}|null The host is the one saved with a URL target, '' for a page.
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
	 * The current request, split as parse_request() splits it, while it is a
	 * GET or HEAD 404 on a site whose switches let the server answer.
	 *
	 * @return array{path:string,page:int,paged:int,cpage:int,trackback:bool,feed:string,embed:bool}|null
	 */
	private function request(): ?array {
		global $wp;

		if ( ! is_404() || null !== self::switch_refusal() || ! in_array( $this->request_method(), [ 'GET', 'HEAD' ], true ) || ! $wp instanceof WP ) {
			return null;
		}
		$request = self::parse_request( (string) $wp->request );
		return '' !== $request['path'] ? $request : null;
	}

	/**
	 * What answers a request path: the first candidate type the server may
	 * look at, as it refuses a path past the segment cap before it looks,
	 * whose resolve leads somewhere.
	 *
	 * @param string $path Normalized request path, suffixes removed.
	 * @return array{type:string,path:string,target:WP_Post|string,temporary:bool,code:int}|null
	 */
	private function resolve_request( string $path ): ?array {
		foreach ( self::candidates( $path ) as [ $type, $candidate ] ) {
			if ( null !== self::refusal( $type, $candidate, '' ) ) {
				continue;
			}
			$temporary = false;
			$code      = 0;
			$target    = $this->resolver->resolve( $type, $candidate, $temporary, $code );
			if ( null !== $target ) {
				return [
					'type'      => $type,
					'path'      => $candidate,
					'target'    => $target,
					'temporary' => (bool) $temporary,
					'code'      => (int) $code,
				];
			}
		}
		return null;
	}

	/**
	 * What the server sends for what answered: the target's URL with the
	 * request's suffixes and query, and its status, both through their
	 * filters; null when the URL is refused.
	 *
	 * @param array{type:string,path:string,target:WP_Post|string,temporary:bool,code:int}                $found   From resolve_request().
	 * @param array{path:string,page:int,paged:int,cpage:int,trackback:bool,feed:string,embed:bool} $request Parsed request.
	 * @return array{url:string,status:int,host:string}|null
	 */
	private function sendable( array $found, array $request ): ?array {
		// A URL target is sent as it was set; the suffixes are re-applied to a page only.
		$post = $found['target'] instanceof WP_Post ? $found['target'] : null;
		$url  = null !== $post ? $this->page_url( $post, $request ) : self::url_target( (string) $found['target'] );
		if ( '' === $url ) {
			return null;
		}
		$status = self::status_for( $found['code'], $found['temporary'], $post, $request['path'] );

		/**
		 * Filters the URL a hierarchy redirect sends visitors to. A page
		 * target's URL still passes wp_validate_redirect(). A URL target's is
		 * sent only while it is http(s) and on the host that was saved, on
		 * this site, or on one that allowed_redirect_hosts adds.
		 *
		 * @since 1.0.0
		 *
		 * @param string       $url    Target URL, with the request's query string appended.
		 * @param WP_Post|null $target The post being redirected to, null for a URL target.
		 * @param string       $path   The requested path, normalized, suffixes removed.
		 */
		$url = (string) apply_filters( 'kiln_hierarchy_guard_redirect_url', $this->append_query_string( $url ), $post, $request['path'] );
		$url = null !== $post ? wp_validate_redirect( $url, '' ) : Overrides::sendable( $url );
		if ( '' === $url || null !== self::url_refusal( $found['type'], $found['path'], null !== $post ? '' : $url, $this->resolver ) || $this->requested( $url, null !== $post ) ) {
			return null;
		}
		return [
			'url'    => $url,
			'status' => $status,
			// As core compares it, after wp_sanitize_redirect() encoded a non-English host.
			'host'   => null !== $post ? '' : (string) wp_parse_url( wp_sanitize_redirect( (string) $found['target'] ), PHP_URL_HOST ),
		];
	}

	/**
	 * A page target's URL: its permalink with the request's suffixes, or ''.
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
	 * A URL target as it is sent: one on this site in the scheme core gives a
	 * permalink, https in an SSL request, else the home URL's, which the
	 * target already has.
	 *
	 * @param string $url The URL target.
	 * @return string
	 */
	private static function url_target( string $url ): string {
		return is_ssl() && self::is_here( $url ) ? set_url_scheme( $url, 'https' ) : $url;
	}

	/**
	 * Whether a URL is the one being requested, which would loop. The raw
	 * request path is compared, decoded and normalized as a request is read
	 * (/café/ and /caf%C3%A9/ are one path): on PATH_INFO permalinks
	 * $wp->request omits index.php while the target keeps it, and the
	 * request may carry suffixes its record's old URL doesn't. The query
	 * string is carried over, so it is left out of the comparison. A URL
	 * target on another host, or another port of this one, never loops.
	 *
	 * @param string $url  The URL to send.
	 * @param bool   $page Whether it is a page target's.
	 * @return bool
	 */
	private function requested( string $url, bool $page ): bool {
		return ( $page || self::is_here( $url ) ) && self::same_path( $url, $this->request_uri() );
	}

	/**
	 * The status a redirect is sent with: the code chosen on the Redirects
	 * tab, or the automatic one, 302 while a restore from the trash could
	 * still undo the move the redirect follows and 301 otherwise, through
	 * the status filter; anything but a redirect status is 301. The server
	 * sends it, and a change's pairs read it.
	 *
	 * @param int          $code      The code chosen on the record, or Overrides::CODE_AUTOMATIC.
	 * @param bool         $temporary Whether a restore could still undo the move.
	 * @param WP_Post|null $post      The post redirected to, null for a URL target.
	 * @param string       $path      The requested path, normalized, suffixes removed.
	 * @return int
	 */
	public static function status_for( int $code, bool $temporary, ?WP_Post $post, string $path ): int {
		/**
		 * Filters the HTTP status used for a hierarchy redirect.
		 *
		 * @since 1.0.0
		 *
		 * @param int          $status Status code: the 301 or 302 chosen on the Redirects tab, or else 301, or 302 while a restore from the trash could still undo the move the redirect follows.
		 * @param WP_Post|null $target The post being redirected to, null for a URL target.
		 * @param string       $path   The requested path, normalized, suffixes removed.
		 */
		$status = (int) apply_filters( 'kiln_hierarchy_guard_redirect_status', Overrides::CODE_AUTOMATIC !== $code ? $code : ( $temporary ? Overrides::CODE_302 : Overrides::CODE_301 ), $post, $path );
		return in_array( $status, [ 301, 302, 307, 308 ], true ) ? $status : 301;
	}

	/**
	 * Whether a redirect status is temporary: 302 or 307.
	 *
	 * @param int $status A status from status_for().
	 * @return bool
	 */
	public static function is_temporary( int $status ): bool {
		return in_array( $status, [ Overrides::CODE_302, 307 ], true );
	}

	/**
	 * Whether the server serves a post type's old URLs: built-in redirects
	 * are on, permalinks aren't Plain, and the type is viewable. Every
	 * warning before a save and every notice after one reads this.
	 *
	 * @param string $type Post type name.
	 * @return bool
	 */
	public static function serves( string $type ): bool {
		return null === self::switch_refusal() && is_post_type_viewable( $type );
	}

	/**
	 * Why the server would not send a record's redirect, the first reason
	 * first: what the record itself makes unsendable, then the site's
	 * switches. A path deeper than the type's room, which the server
	 * refuses before it looks; a URL target that would loop or chain
	 * (url_refusal()); built-in redirects off; plain permalinks.
	 *
	 * @param string        $type     Post type name.
	 * @param string        $path     Normalized old path, without the type's rewrite prefix.
	 * @param string        $url      The record's URL target, or '' for a page target.
	 * @param int           $under    Segments every URL it serves has past the path: 1 for a top-level root-list entry.
	 * @param Resolver|null $resolver The resolver that answers the chained check, or null for a new one.
	 * @return string|null One of the REFUSAL_ constants, or null when it would be sent.
	 */
	public static function refusal( string $type, string $path, string $url, int $under = 0, ?Resolver $resolver = null ): ?string {
		if ( self::too_deep( $type, $path, $under ) ) {
			return self::REFUSAL_TOO_DEEP;
		}
		return self::url_refusal( $type, $path, $url, $resolver ) ?? self::switch_refusal();
	}

	/**
	 * Why the server would not send a URL target for an old path: it is the
	 * old URL itself, which would loop, or another old URL this plugin
	 * redirects (redirected()), which it never sends. A URL on another host
	 * or port is never refused here.
	 *
	 * @param string        $type     Post type name.
	 * @param string        $path     Normalized old path, without the type's rewrite prefix.
	 * @param string        $url      The URL target, or '' for a page target.
	 * @param Resolver|null $resolver The resolver that answers the chained check, or null for a new one.
	 * @return string|null REFUSAL_LOOP, REFUSAL_CHAINED, or null.
	 */
	public static function url_refusal( string $type, string $path, string $url, ?Resolver $resolver = null ): ?string {
		if ( '' === $url || ! self::is_here( $url ) ) {
			return null;
		}
		if ( self::same_path( $url, self::old_url( $type, $path ) ) ) {
			return self::REFUSAL_LOOP;
		}
		return self::redirected( $resolver ?? new Resolver( new Ledger() ), $url ) ? self::REFUSAL_CHAINED : null;
	}

	/**
	 * Every reason the site's switches stop the server, in order: built-in
	 * redirects are off, and permalinks are Plain. Where "Set up redirects"
	 * leads (Notices::setup_url()) and the Redirects tab's notices follow
	 * them.
	 *
	 * @return string[] REFUSAL_OFF and REFUSAL_PLAIN, each when it holds.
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
	 * Why the site's switches stop the server: the first of
	 * switch_refusals().
	 *
	 * @return string|null REFUSAL_OFF, REFUSAL_PLAIN, or null.
	 */
	public static function switch_refusal(): ?string {
		return self::switch_refusals()[0] ?? null;
	}

	/**
	 * Whether an old path, with the segments every URL it serves has past it,
	 * is deeper than the type's room: the server refuses such a request
	 * before it looks anything up. No query.
	 *
	 * @param string $type  Post type name.
	 * @param string $path  Normalized old path, without the type's rewrite prefix.
	 * @param int    $under Segments every URL it serves has past the path.
	 * @return bool
	 */
	public static function too_deep( string $type, string $path, int $under = 0 ): bool {
		return substr_count( $path, '/' ) + 1 + $under > self::room( $type );
	}

	/**
	 * The most segments an old path of a type may have for the server to
	 * look at it: the segment cap less those of the type's rewrite prefix.
	 *
	 * @param string $type Post type name.
	 * @return int
	 */
	public static function room( string $type ): int {
		$prefix = self::old_prefix( $type );
		return self::max_segments() - ( '' !== $prefix ? substr_count( $prefix, '/' ) + 1 : 0 );
	}

	/**
	 * An old path's URL in full, as the server is asked for it: the URL core
	 * builds for the type at that path, or under plain permalinks the one it
	 * would build with pretty ones, through old_prefix().
	 *
	 * @param string $type Post type name.
	 * @param string $path Normalized old path.
	 * @return string
	 */
	public static function old_url( string $type, string $path ): string {
		$url = Paths::url( $type, $path );
		if ( '' !== $url ) {
			return $url;
		}
		$prefix = self::old_prefix( $type );
		return Paths::home_absolute( '/' . ( '' !== $prefix ? $prefix . '/' : '' ) . $path . '/' );
	}

	/**
	 * The rewrite prefix a type's old URLs are read with: prefix(), or under
	 * plain permalinks, where the type has no permastruct, its rewrite slug,
	 * so an old URL reads, is found and is counted as it would be with
	 * pretty permalinks.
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
	 * Whether two URLs on this site name the same path as the server reads a
	 * request: decoded and normalized, so `/café/`, `/caf%C3%A9/` and
	 * `/caf%c3%a9` are one path. The query and any #fragment are left out.
	 *
	 * @param string $url   A URL or a request URI.
	 * @param string $other Another.
	 * @return bool
	 */
	public static function same_path( string $url, string $other ): bool {
		return Paths::normalize( (string) wp_parse_url( $url, PHP_URL_PATH ) ) === Paths::normalize( (string) wp_parse_url( $other, PHP_URL_PATH ) );
	}

	/**
	 * Whether a URL on this site is another old URL this plugin redirects:
	 * the resolver answers its path through a record, and no published
	 * post, page or attachment is shown there, which would win over the
	 * redirect. A URL target is never sent to one, so redirects that send
	 * each other round, however many and however they came about, stop at a
	 * plain 404. One resolve per same-site URL target sent.
	 *
	 * @param Resolver $resolver Resolver.
	 * @param string   $url      A URL on this site.
	 * @return bool
	 */
	public static function redirected( Resolver $resolver, string $url ): bool {
		$path = self::request_path( $url );
		if ( '' === $path ) {
			return false;
		}
		foreach ( self::candidates( $path ) as [ $type, $candidate ] ) {
			if ( null !== $resolver->resolve( $type, $candidate ) ) {
				// What is shown at the path itself: url_to_postid() reads ?p=, ?page_id= and ?attachment_id= first, and the request's query rides on the target.
				return ! self::shows_post( (string) strtok( $url, '?#' ) );
			}
		}
		return false;
	}

	/**
	 * Whether a published post, page or attachment of any public type that
	 * anyone can view is at a URL, as url_to_postid() finds it.
	 *
	 * @param string $url A URL on this site.
	 * @return bool
	 */
	public static function shows_post( string $url ): bool {
		$id = url_to_postid( $url );
		return $id > 0 && is_post_publicly_viewable( $id );
	}

	/**
	 * Whether a URL is on this site: its host and port are the home URL's,
	 * and its path is under the home URL's path, read in any case as
	 * WordPress routes it, so on a site in a
	 * subdirectory, or a subdirectory multisite's subsite, a URL of the same
	 * host outside it is another site. The scheme is left out, so http and
	 * https on their own default ports are one site, and a port written out
	 * that is its scheme's default counts as none; another port is another
	 * site.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function is_here( string $url ): bool {
		$home = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$path = trailingslashit( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		// In any case, as WP::parse_request() strips the home path and multisite finds a subsite's path.
		return self::origin( $url ) === self::origin( home_url() ) && 0 === stripos( $path, '' !== $home ? $home : '/' );
	}

	/**
	 * A URL's host and port, as is_here() compares them: the host in lower
	 * case, then a colon and the port unless it is the scheme's default.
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
	 * The path the server resolves for a request of a URL on this site: the
	 * home path removed, an index file and the suffixes core appends set
	 * aside, normalized, as target_for_current_request() reads $wp->request.
	 *
	 * @param string $url A URL on this site.
	 * @return string
	 */
	public static function request_path( string $url ): string {
		return self::parse_request( (string) wp_parse_url( Paths::relative( $url ), PHP_URL_PATH ) )['path'];
	}

	/**
	 * The most path segments a request may have to be resolved.
	 *
	 * @return int
	 */
	public static function max_segments(): int {
		/**
		 * Filters the maximum number of path segments a request may have to be resolved.
		 *
		 * @since 1.0.0
		 *
		 * @param int $max Segment cap.
		 */
		return (int) apply_filters( 'kiln_hierarchy_guard_max_segments', self::MAX_SEGMENTS );
	}

	/**
	 * The rewrite prefix a post type's URLs start with, normalized: empty for
	 * pages and for a type without a permastruct.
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
	 * Splits $wp->request into the page path and the suffixes core appends to it.
	 *
	 * @param string $request Home path removed, slashes trimmed, still percent-encoded.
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
	 * Takes the suffix core appends off a request's segments: an embed, a
	 * trackback, a comment page, a feed or a page number.
	 *
	 * @param string[] $segments The request's segments; the suffix is removed.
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
	 * Takes a feed or a page number off a request's segments.
	 *
	 * @param string[] $segments The request's segments; the suffix is removed.
	 * @param string   $last     The last segment.
	 * @return array<string,int|string> The feed, the page or the paged number, or nothing.
	 */
	private static function feed_or_page( array &$segments, string $last ): array {
		global $wp_rewrite;

		$feeds = $wp_rewrite instanceof WP_Rewrite ? (array) $wp_rewrite->feeds : [ 'feed', 'rdf', 'rss', 'rss2', 'atom' ];
		$base  = $wp_rewrite instanceof WP_Rewrite ? $wp_rewrite->pagination_base : 'page';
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
		if ( end( $segments ) === $base ) {
			array_pop( $segments );
			return [ 'paged' => (int) $last ];
		}
		return [ 'page' => (int) $last ];
	}

	/**
	 * The (post type, path) pairs a request path could stand for, most specific first:
	 * hierarchical custom types whose rewrite prefix the path starts with, then pages.
	 *
	 * @param string $path Normalized request path, suffixes removed.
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
	 * Re-applies the suffixes parse_request() set aside, in the shapes core builds them.
	 *
	 * @param string                                                       $url     Target permalink.
	 * @param WP_Post                                                      $target  Target post.
	 * @param array{path:string,page:int,paged:int,cpage:int,trackback:bool,feed:string,embed:bool} $request Parsed request.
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
			return user_trailingslashit( trailingslashit( $url ) . 'page/' . $request['paged'], 'paged' );
		}
		if ( $request['page'] > 1 ) {
			return user_trailingslashit( trailingslashit( $url ) . $request['page'], 'single_paged' );
		}
		return $url;
	}

	/**
	 * Carries the current request's query string over to the target URL,
	 * before any #fragment a URL target has. The query is read from the
	 * request URI, as redirect_canonical() does, because some servers
	 * rewrite QUERY_STRING (nginx's `/index.php?q=$uri&$args`).
	 *
	 * @param string $url Target URL.
	 * @return string
	 */
	private function append_query_string( string $url ): string {
		$query = (string) wp_parse_url( $this->request_uri(), PHP_URL_QUERY );
		if ( '' === $query ) {
			return $url;
		}
		// A URL target may carry a #fragment: the query goes before it, or the browser never sends it.
		$parts    = explode( '#', $url, 2 );
		$parts[0] = $parts[0] . ( str_contains( $parts[0], '?' ) ? '&' : '?' ) . $query;
		return implode( '#', $parts );
	}

	/**
	 * The request URI, sanitized as a URL, empty when there is none (WP-CLI, cron).
	 *
	 * @return string
	 */
	private function request_uri(): string {
		// esc_url_raw() keeps the percent-encoding, which sanitize_text_field() would strip.
		return isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( (string) wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
	}

	/**
	 * The request method, GET when unknown (WP-CLI, tests).
	 */
	private function request_method(): string {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( (string) wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'get';
		return strtoupper( $method );
	}
}
