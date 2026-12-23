<?php
/**
 * Redirect rules.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Redirects;

use KilnHierarchyGuard\Paths;
use WP_MatchesMapRegex;
use WP_Post;
use WP_Rewrite;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rewrites old paths to current ones by replacing the longest recorded prefix.
 * Also determines from the rewrite rules whether a request would be a 404, for
 * lists of redirects.
 */
final class Rules {

	public const MAX_ROUNDS = 5;

	/**
	 * Result of Ledger_View::find() for a path in the root list.
	 */
	public const ROOT = 0;

	/**
	 * Kinds of content that a rewrite rule displays: the post at the path, a blog
	 * post, an attachment, a category archive, a tag archive, nothing, or anything
	 * else.
	 */
	public const KIND_OWN        = 'own';
	public const KIND_POST       = 'post';
	public const KIND_ATTACHMENT = 'attachment';
	public const KIND_CATEGORY   = 'category';
	public const KIND_TAG        = 'tag';
	public const KIND_NONE       = 'none';
	public const KIND_OTHER      = 'other';

	/**
	 * Returns the publicly viewable post or the custom URL that an old path
	 * redirects to. A path is rewritten up to MAX_ROUNDS times, because its new
	 * location may also be an old path.
	 *
	 * @param Ledger_View                                 $view      Redirect data.
	 * @param string                                      $post_type Post type name.
	 * @param string                                      $path      Normalized path.
	 * @param bool                                        $temporary Set to true when a prefix is recorded on a trashed page.
	 * @param array<int,array{0:string,1:int,2:string}>|null $trace  Prefix, holder ID and rewritten path of each round.
	 * @param int|null                                    $code      Set to the custom status code, or 0 for the automatic one.
	 * @return WP_Post|string|null A post, an http(s) URL, or null.
	 */
	public static function resolve( Ledger_View $view, string $post_type, string $path, bool &$temporary, ?array &$trace = null, ?int &$code = null ): WP_Post|string|null {
		$seen = [];
		$code = Overrides::CODE_AUTOMATIC;

		for ( $round = 0; $round < self::MAX_ROUNDS; $round++ ) {
			if ( '' === $path || isset( $seen[ $path ] ) ) {
				return null;
			}
			$seen[ $path ] = true;

			$override  = null;
			$candidate = self::rewrite_once( $view, $post_type, $path, $temporary, $trace, $override );
			if ( null === $candidate ) {
				return null;
			}
			if ( Overrides::CODE_AUTOMATIC === $code && null !== $override ) {
				$code = $override['code'];
			}
			if ( null !== $override && '' !== $override['url'] ) {
				return $override['url'];
			}

			$target = $view->page_by_path( $candidate, $post_type );
			if ( self::accepts( $view, $target, $post_type ) ) {
				return $target;
			}

			$path = $candidate;
		}

		return null;
	}

	/**
	 * Replaces the longest recorded prefix of a path with its current location.
	 * Pages in the Trash are skipped, and custom URLs apply only to an exact path.
	 *
	 * @param Ledger_View                                 $view      Redirect data.
	 * @param string                                      $post_type Post type name.
	 * @param string                                      $path      Normalized path.
	 * @param bool                                        $temporary Set to true when the prefix is recorded on a trashed page.
	 * @param array<int,array{0:string,1:int,2:string}>|null $trace  The prefix, its holder ID and the rewritten path are added.
	 * @param array{url:string,code:int}|null             $override  Set to the custom URL and status code of the record, or null.
	 * @return string|null Rewritten path, an empty string for a custom URL, or null for no match.
	 */
	public static function rewrite_once( Ledger_View $view, string $post_type, string $path, bool &$temporary, ?array &$trace = null, ?array &$override = null ): ?string {
		$segments = explode( '/', $path );
		$override = null;

		for ( $length = count( $segments ); $length >= 1; $length-- ) {
			$prefix = implode( '/', array_slice( $segments, 0, $length ) );
			$hit    = $view->find( $post_type, $prefix );
			if ( null === $hit ) {
				continue;
			}

			$exact  = count( $segments ) === $length;
			$target = $view->target( $post_type, $prefix, $hit );
			$url    = null !== $target ? $target['url'] : '';
			if ( '' !== $url && ! $exact ) {
				continue;
			}

			$base = self::holder_base( $view, $post_type, $prefix, $hit, $url, $exact );
			if ( null === $base ) {
				continue;
			}
			if ( false === $base ) {
				return null;
			}

			$remainder = implode( '/', array_slice( $segments, $length ) );

			if ( ! $temporary && $view->held_in_trash( $post_type, $prefix ) ) {
				$temporary = true;
			}

			$candidate = trim( $base . '/' . $remainder, '/' );
			$trace[]   = [ $prefix, $hit, $candidate ];
			$override  = $target;
			return $candidate;
		}

		return null;
	}

	/**
	 * Returns the current path of the post that a prefix is recorded on, or an
	 * empty string for the root list or a custom URL.
	 *
	 * @param Ledger_View $view      Redirect data.
	 * @param string      $post_type Post type name.
	 * @param string      $prefix    Recorded prefix.
	 * @param int         $hit       Post ID, or Rules::ROOT for the root list.
	 * @param string      $url       Custom URL, or an empty string.
	 * @param bool        $exact     Whether the prefix is the complete path.
	 * @return string|false|null Null to try a shorter prefix, or false when the path must not be redirected.
	 */
	private static function holder_base( Ledger_View $view, string $post_type, string $prefix, int $hit, string $url, bool $exact ): string|false|null {
		if ( $hit <= 0 ) {
			return '';
		}
		$post = $view->post( $hit );
		if ( ! $post instanceof WP_Post || 'trash' === $post->post_status ) {
			return null;
		}
		$base = '';
		if ( '' === $url ) {
			$base = $view->uri( $post );
			if ( Paths::has_trashed_segment( $base ) ) {
				return null;
			}
		}
		return $exact && self::held_for_trash( $view, $post_type, $prefix, $hit ) ? false : $base;
	}

	/**
	 * Checks whether an old path must not be redirected because it belongs to a
	 * trashed page: either the newest record is on a trashed page, or $hit is an
	 * ancestor of one.
	 *
	 * @param Ledger_View $view      Redirect data.
	 * @param string      $post_type Post type name.
	 * @param string      $path      Normalized path.
	 * @param int         $hit       ID of the post that the path would redirect to.
	 * @return bool
	 */
	private static function held_for_trash( Ledger_View $view, string $post_type, string $path, int $hit ): bool {
		$holders = $view->trashed_holders( $post_type, $path );
		if ( [] === $holders ) {
			return false;
		}
		if ( $view->newest_in_trash( $post_type, $path ) ) {
			return true;
		}
		foreach ( $holders as $holder ) {
			$post = $view->post( $holder );
			if ( $post instanceof WP_Post && in_array( $hit, array_map( 'intval', get_post_ancestors( $post ) ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Checks whether a post can be a redirect target: it has the post type, is
	 * publicly viewable and isn't below a trashed page.
	 *
	 * @param Ledger_View  $view      Redirect data.
	 * @param WP_Post|null $target    The post, or null.
	 * @param string       $post_type Post type name.
	 * @return bool
	 */
	public static function accepts( Ledger_View $view, ?WP_Post $target, string $post_type ): bool {
		return $target instanceof WP_Post
			&& $target->post_type === $post_type
			&& is_post_publicly_viewable( $target )
			&& ! Paths::has_trashed_segment( $view->uri( $target ) );
	}

	/**
	 * Finds the rewrite rule for a request in the same way as WP::parse_request().
	 * Verbose page rules match only if the page exists, which isn't checked here,
	 * so the next matching rule is returned as well.
	 *
	 * @param string $post_type Post type the request is for.
	 * @param string $path      Normalized path without the rewrite prefix.
	 * @return array{0:bool,1:string,2:string} Whether a page rule matches first, and the kind and slug of the next matching rule.
	 */
	public static function route( string $post_type, string $path ): array {
		global $wp_rewrite;

		$rules = $wp_rewrite instanceof WP_Rewrite ? $wp_rewrite->wp_rewrite_rules() : [];
		if ( ! is_array( $rules ) || [] === $rules ) {
			// Without rewrite rules, WordPress doesn't read permalinks.
			return [ false, self::KIND_OTHER, '' ];
		}
		$request = self::request_path( $post_type, $path );
		// With index.php permalinks, some rules include the index file.
		$file    = $wp_rewrite->using_index_permalinks() ? $wp_rewrite->index : $request;
		$subject = $request;
		$page    = false;
		foreach ( $rules as $match => $query ) {
			$match = (string) $match;
			if ( $file !== $request && str_starts_with( $match, $file ) ) {
				$subject = $file . '/' . $request;
			}
			$matches = self::rule_matches( $match, $subject );
			if ( null === $matches ) {
				continue;
			}
			$whole = self::page_check( (string) $query, $matches, $post_type, $path );
			if ( null === $whole ) {
				return array_merge( [ $page ], self::kind( self::vars( (string) $query, $matches ), $post_type, $path ) );
			}
			if ( ! $whole ) {
				return [ false, self::KIND_OTHER, '' ];
			}
			$page = true;
		}
		return [ $page, self::KIND_NONE, '' ];
	}

	/**
	 * Adds the post type's rewrite prefix to a path.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path without the rewrite prefix.
	 * @return string
	 */
	public static function request_path( string $post_type, string $path ): string {
		$prefix = Server::prefix( $post_type );
		return '' !== $prefix ? $prefix . '/' . $path : $path;
	}

	/**
	 * Matches a rewrite rule against a request path and its decoded form, as
	 * WP::parse_request() does.
	 *
	 * @param string $pattern Regular expression of the rule.
	 * @param string $subject Request path.
	 * @return string[]|null The matches, or null.
	 */
	private static function rule_matches( string $pattern, string $subject ): ?array {
		if ( 1 === preg_match( '#^' . $pattern . '#', $subject, $matches ) || 1 === preg_match( '#^' . $pattern . '#', urldecode( $subject ), $matches ) ) {
			return $matches;
		}
		return null;
	}

	/**
	 * Checks whether a verbose page rule matches the complete path of a page.
	 *
	 * @param string   $query     Query string of the rule.
	 * @param string[] $matches   Matches of the rule.
	 * @param string   $post_type Post type the request is for.
	 * @param string   $path      Normalized path without the rewrite prefix.
	 * @return bool|null Null when it isn't a verbose page rule.
	 */
	private static function page_check( string $query, array $matches, string $post_type, string $path ): ?bool {
		global $wp_rewrite;

		if ( ! $wp_rewrite->use_verbose_page_rules || 1 !== preg_match( '/pagename=\$matches\[([0-9]+)\]/', $query, $index ) ) {
			return null;
		}
		return 'page' === $post_type && (string) ( $matches[ (int) $index[1] ] ?? '' ) === $path;
	}

	/**
	 * Checks whether a request is a 404, based on the rule found by route(). Rules
	 * of KIND_OTHER are never treated as a 404.
	 *
	 * @param array{0:bool,1:string,2:string} $route  Result of route().
	 * @param WP_Post|null                    $at     Post at the path, as found by get_page_by_path().
	 * @param callable                        $exists Checks whether a post or term exists: fn( string $kind, string $slug ): bool.
	 * @return bool
	 * @throws \UnhandledMatchError For an unknown kind.
	 */
	public static function is_404( array $route, ?WP_Post $at, callable $exists ): bool {
		[ $page, $kind, $slug ] = $route;
		if ( $page && $at instanceof WP_Post && self::page_rule_matches( $at ) ) {
			return ! is_post_publicly_viewable( $at );
		}
		return match ( $kind ) {
			self::KIND_OWN   => ! ( $at instanceof WP_Post && is_post_publicly_viewable( $at ) ),
			self::KIND_NONE  => true,
			self::KIND_POST, self::KIND_ATTACHMENT, self::KIND_CATEGORY, self::KIND_TAG => ! $exists( $kind, $slug ),
			self::KIND_OTHER => false,
		};
	}

	/**
	 * Returns the non-empty query variables of a matched rule, as
	 * WP::parse_request() reads them.
	 *
	 * @param string   $query   Query string of the rule.
	 * @param string[] $matches Matches of the rule.
	 * @return array<string,string>
	 */
	private static function vars( string $query, array $matches ): array {
		parse_str( WP_MatchesMapRegex::apply( (string) preg_replace( '!^.+\?!', '', $query ), $matches ), $vars );
		return array_filter( $vars, static fn( $value ): bool => is_string( $value ) && '' !== $value );
	}

	/**
	 * Returns the kind of content that a rule displays.
	 *
	 * @param array<string,string> $vars      Query variables of the rule.
	 * @param string               $post_type Post type the request is for.
	 * @param string               $path      Normalized path without the rewrite prefix.
	 * @return array{0:string,1:string} Kind and slug.
	 */
	private static function kind( array $vars, string $post_type, string $path ): array {
		if ( isset( $vars['pagename'] ) ) {
			// Rules of post types without a query variable also use `pagename`.
			$own = ( $vars['post_type'] ?? 'page' ) === $post_type && self::only( $vars, 'pagename', 'post_type' ) && $path === $vars['pagename'];
			return $own ? [ self::KIND_OWN, '' ] : [ self::KIND_OTHER, '' ];
		}
		$var = self::query_var( $post_type );
		if ( '' !== $var && isset( $vars[ $var ] ) ) {
			return self::only( $vars, $var ) && $path === $vars[ $var ] ? [ self::KIND_OWN, '' ] : [ self::KIND_OTHER, '' ];
		}
		return self::slug_kind( $vars );
	}

	/**
	 * Returns the query variable of a custom post type, or an empty string.
	 *
	 * @param string $post_type Post type name.
	 * @return string
	 */
	private static function query_var( string $post_type ): string {
		$object = 'page' !== $post_type ? get_post_type_object( $post_type ) : null;
		return null !== $object && is_string( $object->query_var ) ? $object->query_var : '';
	}

	/**
	 * Returns the kind of content for a rule that uses a slug: a blog post,
	 * attachment, category or tag.
	 *
	 * @param array<string,string> $vars Query variables of the rule.
	 * @return array{0:string,1:string} Kind and slug.
	 */
	private static function slug_kind( array $vars ): array {
		$other = [ self::KIND_OTHER, '' ];
		if ( isset( $vars['attachment'] ) ) {
			return self::only( $vars, 'attachment' ) ? [ self::KIND_ATTACHMENT, $vars['attachment'] ] : $other;
		}
		if ( isset( $vars['name'] ) ) {
			return self::only( $vars, 'name', 'category_name', 'year', 'monthnum', 'day', 'hour', 'minute', 'second', 'author_name' ) ? [ self::KIND_POST, $vars['name'] ] : $other;
		}
		if ( isset( $vars['category_name'] ) ) {
			// WP_Query uses the last segment of a category path.
			return self::only( $vars, 'category_name' ) ? [ self::KIND_CATEGORY, wp_basename( $vars['category_name'] ) ] : $other;
		}
		if ( isset( $vars['tag'] ) ) {
			return self::only( $vars, 'tag' ) ? [ self::KIND_TAG, $vars['tag'] ] : $other;
		}
		return $other;
	}

	/**
	 * Checks that a rule uses only the given query variables.
	 *
	 * @param array<string,string> $vars    Query variables of the rule.
	 * @param string               ...$allowed Allowed variable names.
	 * @return bool
	 */
	private static function only( array $vars, string ...$allowed ): bool {
		return [] === array_diff( array_keys( $vars ), $allowed );
	}

	/**
	 * Checks whether WP::parse_request() accepts a page at a page rule. It skips
	 * statuses such as trash.
	 *
	 * @param WP_Post $at The page.
	 * @return bool
	 */
	private static function page_rule_matches( WP_Post $at ): bool {
		$status = get_post_status_object( (string) $at->post_status );
		return ! ( null !== $status && ! $status->public && ! $status->protected && ! $status->private && $status->exclude_from_search );
	}
}
