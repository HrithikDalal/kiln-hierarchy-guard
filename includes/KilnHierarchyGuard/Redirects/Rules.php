<?php
/**
 * The rules that rewrite an old path to the page it leads to now.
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
 * Longest-prefix rewriting with a bounded number of rounds, and the test a
 * page must pass to be redirected to. The one copy of these rules: the
 * server's resolver reads its facts live, a list of pairs reads them ahead.
 * Also a model of whether WordPress answers a request with a 404, which only
 * a list of pairs uses: the server asks WordPress itself.
 */
final class Rules {

	public const MAX_ROUNDS = 5;

	/**
	 * What Ledger_View::find() answers for a path in the root list.
	 */
	public const ROOT = 0;

	/**
	 * The kinds of rule route() finds, by what the rule's query asks for:
	 * the post of the type at the path, a blog post, an attachment, a
	 * category or tag archive by its slug, no rule at all, or a rule the
	 * 404 model does not look into.
	 */
	public const KIND_OWN        = 'own';
	public const KIND_POST       = 'post';
	public const KIND_ATTACHMENT = 'attachment';
	public const KIND_CATEGORY   = 'category';
	public const KIND_TAG        = 'tag';
	public const KIND_NONE       = 'none';
	public const KIND_OTHER      = 'other';

	/**
	 * The publicly viewable post an old path now leads to, the URL a record's
	 * URL target sends it to, or null. A record with a URL target answers
	 * its exact old path and ends the rounds. The code chosen on the first
	 * record the rounds use that has one replaces the automatic code.
	 *
	 * @param Ledger_View                                 $view      Facts.
	 * @param string                                      $post_type Post type name.
	 * @param string                                      $path      Normalized path.
	 * @param bool                                        $temporary Set to true when a prefix used is held by a page in the trash.
	 * @param array<int,array{0:string,1:int,2:string}>|null $trace  Each round's prefix, holder and rewritten path is added.
	 * @param int|null                                    $code      Set to the chosen 301 or 302, or 0 when the automatic code applies.
	 * @return WP_Post|string|null A post, an http(s) URL from a URL target, or null.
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
	 * Replaces the longest prefix the ledger knows with the location it now maps to.
	 * Ledger hits on trashed posts, or on posts under a trashed ancestor, are
	 * skipped so a shorter prefix can match. An exact old parent path whose page
	 * is only in the trash resolves to nothing: a 301 to the grandparent would
	 * stay in browsers after the page is restored. A live page that is not
	 * an ancestor of that page and recorded the path after it did held it
	 * since, and is redirected to. A record with a URL target answers only
	 * its exact old path: for a longer path it is passed over, so a shorter
	 * prefix can match.
	 *
	 * @param Ledger_View                                 $view      Facts.
	 * @param string                                      $post_type Post type name.
	 * @param string                                      $path      Normalized path.
	 * @param bool                                        $temporary Set to true when the prefix used is held by a page in the trash.
	 * @param array<int,array{0:string,1:int,2:string}>|null $trace  The prefix, its holder and the rewritten path are added.
	 * @param array{url:string,code:int}|null             $override  Set to the override on the record used, null for none.
	 * @return string|null The rewritten path, '' for a URL target, or null when no prefix matched.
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
	 * Where the post that holds a prefix leads the rest of the path: the
	 * holder's path now, or '' for a root-list entry or a URL target. A
	 * holder in the trash, or under a page in the trash, is passed over, so
	 * a shorter prefix can match. An exact old path held for a post in the
	 * trash resolves to nothing.
	 *
	 * @param Ledger_View $view      Facts.
	 * @param string      $post_type Post type name.
	 * @param string      $prefix    The prefix the holder holds.
	 * @param int         $hit       Its holder, Rules::ROOT for a root-list entry.
	 * @param string      $url       The URL target on the holder's record, or ''.
	 * @param bool        $exact     Whether the prefix is the whole path.
	 * @return string|false|null The path to rewrite onto; null to pass the prefix over; false when the path resolves to nothing.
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
	 * Whether an exact old path a post in the trash holds is left alone: the
	 * newest entry for it is that post's, or the live hit is an ancestor of
	 * it, as an alias on a parent is, whenever it was written and wherever
	 * that parent is now.
	 *
	 * @param Ledger_View $view      Facts.
	 * @param string      $post_type Post type name.
	 * @param string      $path      Normalized path.
	 * @param int         $hit       The live post that holds the path.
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
	 * Whether a post found at a rewritten path is one to redirect to: of the
	 * type, viewable by anyone, and not under the trash.
	 *
	 * @param Ledger_View  $view      Facts.
	 * @param WP_Post|null $target    Post found, or null.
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
	 * How WP::parse_request() routes a request for a path of a type: the
	 * first of $wp_rewrite->wp_rewrite_rules() that matches it, in their
	 * order, matched as WordPress matches them. A verbose page rule only
	 * matches when a page with a status it shows is at the path: whether one
	 * is there is the request lookup's to tell, so that rule is noted and the
	 * rules after it are walked on. The rule found is named by what its query
	 * asks for, one of the KIND_ constants:
	 *
	 * - KIND_OWN: the post of the type at the path: the page rule with no
	 *   check, or the type's own rule;
	 * - KIND_POST: a blog post, by its slug alone: a category or a date the
	 *   rule names as well does not change which post the query finds, or
	 *   only narrows it;
	 * - KIND_ATTACHMENT: an attachment, by its slug;
	 * - KIND_CATEGORY, KIND_TAG: the archive of a category or tag, by its slug;
	 * - KIND_NONE: no rule matches, so the request is a 404;
	 * - KIND_OTHER: any other rule, as another type's, a taxonomy's, an
	 *   author's, a date's, a feed's, a verbose page rule for part of the path
	 *   or one this type cannot answer for. What it shows is not looked into.
	 *
	 * @param string $post_type Post type the request is for.
	 * @param string $path      Normalized path, without the type's rewrite prefix.
	 * @return array{0:bool,1:string,2:string} Whether the page rule for the whole path comes first, then the kind of the first other rule that matches and the slug it names.
	 */
	public static function route( string $post_type, string $path ): array {
		global $wp_rewrite;

		$rules = $wp_rewrite instanceof WP_Rewrite ? $wp_rewrite->wp_rewrite_rules() : [];
		if ( ! is_array( $rules ) || [] === $rules ) {
			// With no rules WordPress reads no permalink at all.
			return [ false, self::KIND_OTHER, '' ];
		}
		$request = self::request_path( $post_type, $path );
		// On PATH_INFO permalinks, from the first rule that starts with the index file on, the rules match it in front of the path.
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
	 * A path of a type as WordPress is asked for it: behind the type's rewrite prefix.
	 *
	 * @param string $post_type Post type name.
	 * @param string $path      Normalized path, without the type's rewrite prefix.
	 * @return string
	 */
	public static function request_path( string $post_type, string $path ): string {
		$prefix = Server::prefix( $post_type );
		return '' !== $prefix ? $prefix . '/' . $path : $path;
	}

	/**
	 * What a rewrite rule matched in a request path, as WP::parse_request()
	 * matches it: as it is, or else decoded.
	 *
	 * @param string $pattern The rule's regular expression.
	 * @param string $subject The request path.
	 * @return string[]|null The matches, or null when the rule does not match.
	 */
	private static function rule_matches( string $pattern, string $subject ): ?array {
		if ( 1 === preg_match( '#^' . $pattern . '#', $subject, $matches ) || 1 === preg_match( '#^' . $pattern . '#', urldecode( $subject ), $matches ) ) {
			return $matches;
		}
		return null;
	}

	/**
	 * Whether a verbose page rule that matched is the page rule for the whole
	 * path of a page: only that one has its check read, and the rules after
	 * it are walked on.
	 *
	 * @param string   $query     The rule's query.
	 * @param string[] $matches   What the rule matched.
	 * @param string   $post_type Post type the request is for.
	 * @param string   $path      Normalized path, without the type's rewrite prefix.
	 * @return bool|null Null when the rule is no verbose page rule.
	 */
	private static function page_check( string $query, array $matches, string $post_type, string $path ): ?bool {
		global $wp_rewrite;

		if ( ! $wp_rewrite->use_verbose_page_rules || 1 !== preg_match( '/pagename=\$matches\[([0-9]+)\]/', $query, $index ) ) {
			return null;
		}
		return 'page' === $post_type && (string) ( $matches[ (int) $index[1] ] ?? '' ) === $path;
	}

	/**
	 * Whether WP's main query answers a request for a path with a 404, by
	 * the rule route() found: only then does the resolver run. $at is the
	 * post at the path, get_page_by_path( $path, OBJECT, $post_type ), as the
	 * page rule and a type's own rule find it: it is shown when anyone can
	 * view it. A verbose page rule passes over it when its status does not
	 * let it match, and the next rule decides. A rule this model does not
	 * look into (KIND_OTHER) is taken to show something. A kind that is not
	 * one of the KIND_ constants fails loudly rather than reading as either.
	 *
	 * @param array{0:bool,1:string,2:string} $route  From route().
	 * @param WP_Post|null                    $at     The post at the path, as the page rule finds it.
	 * @param callable                        $exists Whether what a rule asks for is there: fn( string $kind, string $slug ): bool, for KIND_POST, KIND_ATTACHMENT, KIND_CATEGORY or KIND_TAG, a post anyone can view or a term.
	 * @return bool
	 * @throws \UnhandledMatchError For a kind that is none of the KIND_ constants.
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
	 * A matched rule's query variables, as WP::parse_request() reads them:
	 * the matches put into the query, then the query parsed. Empty ones are
	 * left out.
	 *
	 * @param string   $query   The rule's query.
	 * @param string[] $matches What the rule matched.
	 * @return array<string,string>
	 */
	private static function vars( string $query, array $matches ): array {
		parse_str( WP_MatchesMapRegex::apply( (string) preg_replace( '!^.+\?!', '', $query ), $matches ), $vars );
		return array_filter( $vars, static fn( $value ): bool => is_string( $value ) && '' !== $value );
	}

	/**
	 * What a rule's query asks for; see route().
	 *
	 * @param array<string,string> $vars      The rule's query variables, none empty.
	 * @param string               $post_type Post type the request is for.
	 * @param string               $path      Normalized path, without the type's rewrite prefix.
	 * @return array{0:string,1:string} Kind and slug.
	 */
	private static function kind( array $vars, string $post_type, string $path ): array {
		if ( isset( $vars['pagename'] ) ) {
			// The page rule with no verbose check, or a hierarchical type's own rule when the type has no query variable.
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
	 * The query variable a type other than pages names its posts with, or ''.
	 *
	 * @param string $post_type Post type name.
	 * @return string
	 */
	private static function query_var( string $post_type ): string {
		$object = 'page' !== $post_type ? get_post_type_object( $post_type ) : null;
		return null !== $object && is_string( $object->query_var ) ? $object->query_var : '';
	}

	/**
	 * What a rule's query asks for by a slug: a blog post, an attachment, a
	 * category or a tag; see route(). A rule that names anything else besides
	 * is another kind.
	 *
	 * @param array<string,string> $vars The rule's query variables, none empty.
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
			// The query reads a category path by its last slug.
			return self::only( $vars, 'category_name' ) ? [ self::KIND_CATEGORY, wp_basename( $vars['category_name'] ) ] : $other;
		}
		if ( isset( $vars['tag'] ) ) {
			return self::only( $vars, 'tag' ) ? [ self::KIND_TAG, $vars['tag'] ] : $other;
		}
		return $other;
	}

	/**
	 * Whether a rule's query names no variables but the ones allowed.
	 *
	 * @param array<string,string> $vars    The rule's query variables.
	 * @param string               ...$allowed Variables it may name.
	 * @return bool
	 */
	private static function only( array $vars, string ...$allowed ): bool {
		return [] === array_diff( array_keys( $vars ), $allowed );
	}

	/**
	 * Whether the page rule matches a post found at the path: WP::parse_request()
	 * passes over one whose status is neither public, protected nor private
	 * and is left out of search, as a post in the trash.
	 *
	 * @param WP_Post $at The post found.
	 * @return bool
	 */
	private static function page_rule_matches( WP_Post $at ): bool {
		$status = get_post_status_object( (string) $at->post_status );
		return ! ( null !== $status && ! $status->public && ! $status->protected && ! $status->private && $status->exclude_from_search );
	}
}
