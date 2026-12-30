<?php
/**
 * Lists the redirects that a change created.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Redirects;

use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Read_Failed;
use KilnHierarchyGuard\Subtree;
use KilnHierarchyGuard\Trash\Special_Pages;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the list of old URLs of a trash or save and the URLs they redirect to.
 * The list starts from the blocks of Pairs_Blocks and contains only redirects
 * that the server would send, as determined by Batch_Resolver.
 */
final class Pairs {

	public const PER_PAGE = 20;

	/**
	 * Reasons why an old URL has no redirect: other content is displayed at it, its
	 * page isn't published, its page is in the Trash, or it isn't redirected.
	 */
	public const REASON_IN_USE      = 'in_use';
	public const REASON_UNPUBLISHED = 'unpublished';
	public const REASON_TRASH       = 'trash';
	public const REASON_NONE        = 'none';

	/**
	 * Returns all redirects of a change. The list is empty and `gone` is true when
	 * pages it needs were permanently deleted.
	 *
	 * @param array<string,mixed> $change Change from Change_Log.
	 * @return array{post_type:string,pairs:array<int,array{old:string,id:int,temporary:bool,url:string}>,unresolved:array<int,array{old:string,reason:string}>,capped:bool,gone:bool,roots:array<string,int>}
	 * @throws Read_Failed When a query failed. The result isn't cached.
	 */
	public function collect_change( array $change ): array {
		return $this->cached(
			'change:' . (string) ( $change['id'] ?? '' ) . ':' . (int) ( $change['updated'] ?? 0 ),
			function () use ( $change ): array {
				$gone              = false;
				$blocks            = Pairs_Blocks::change_blocks( $change, $gone );
				$collected         = $this->collect( $blocks, (string) ( $change['post_type'] ?? 'page' ) );
				$collected['gone'] = $gone;
				// IDs of the changed pages by old path, for the URLs of the unresolved paths.
				$collected['roots'] = array_column( (array) ( $change['roots'] ?? [] ), 'root', 'path' );
				return $collected;
			}
		);
	}

	/**
	 * Returns all redirects of the blocks, up to the count cap. An old path of a
	 * block that has no redirect is returned in `unresolved` with a reason.
	 *
	 * @param array<int,array<string,mixed>> $blocks    Blocks from Pairs_Blocks.
	 * @param string                         $post_type Post type name.
	 * @return array{post_type:string,pairs:array<int,array{old:string,id:int,temporary:bool,url:string}>,unresolved:array<int,array{old:string,reason:string}>,capped:bool}
	 */
	public function collect( array $blocks, string $post_type ): array {
		$cap        = Subtree::count_cap();
		$unresolved = [];
		$open       = self::open_blocks( $blocks, $post_type );
		$tree       = $this->walk( $open, $post_type, $cap );
		$listing    = self::listing( $open, $tree, $cap );

		// Read the ledger data for all paths with one query.
		$heads  = array_map( static fn( array $block ): string => (string) $block['old'], $open );
		$facts  = Batch_Resolver::ledger_facts( Batch_Resolver::prefixes( array_merge( array_column( $listing['pairs'], 'old' ), $heads ) ), $post_type );
		$unsent = self::unsent_reasons( $open, $listing, Batch_Resolver::holders( $heads, $facts ) );

		return [
			'post_type'  => $post_type,
			'pairs'      => self::served_only( $listing, $unsent, $post_type, $facts, $unresolved ),
			'unresolved' => $unresolved,
			'capped'     => $listing['capped'] || $tree['capped'] || in_array( true, array_column( $blocks, 'capped' ), true ),
		];
	}

	/**
	 * Returns the blocks whose old path has a URL and has changed. A block below a
	 * trashed page keeps only its own old path.
	 *
	 * @param array<int,array<string,mixed>> $blocks    Blocks from Pairs_Blocks.
	 * @param string                         $post_type Post type name.
	 * @return array<int,array<string,mixed>> Blocks keyed by index.
	 */
	private static function open_blocks( array $blocks, string $post_type ): array {
		$open = [];
		foreach ( $blocks as $index => $block ) {
			$old  = (string) $block['old'];
			$base = (string) $block['base'];
			if ( '' === $old || '' === Paths::url( $post_type, $old ) || $old === $base ) {
				continue;
			}
			if ( Paths::has_trashed_segment( $base ) ) {
				$block['children'] = [];
				$block['from']     = 0;
			}
			$open[ $index ] = $block;
		}
		return $open;
	}

	/**
	 * Returns the old path of each block, followed by the pages below it, up to the
	 * cap. Blocks after the cap add only their own old path, which is checked but
	 * not listed.
	 *
	 * @param array<int,array<string,mixed>> $open Blocks keyed by index.
	 * @param array<string,mixed>            $tree Result of walk().
	 * @param int                            $cap  Maximum number of pairs.
	 * @return array{pairs:array<int,array{old:string,id:int}>,heads:array<int,true>,block_of:array<int,int>,counted:int,capped:bool,listed:int|null} `heads` marks the blocks' own paths, `block_of` contains the block of each pair, and `listed` is the number of pairs to list when capped.
	 */
	private static function listing( array $open, array $tree, int $cap ): array {
		$listing = [
			'pairs'    => [],
			'heads'    => [],
			'block_of' => [],
			'counted'  => 0,
			'capped'   => false,
			'listed'   => null,
		];
		foreach ( $open as $index => $block ) {
			self::cap_at( $listing, $cap );
			self::list_head( $listing, $index, $block );
			foreach ( self::listed_by_segment( $block, $tree['tops'][ $index ] ?? [], $tree['kids'] ) as [ $path, $id ] ) {
				if ( self::cap_at( $listing, $cap ) ) {
					break;
				}
				self::add_pair( $listing, $index, $path, $id, false );
			}
		}
		return $listing;
	}

	/**
	 * Checks whether the list has reached the cap, and marks it as capped.
	 *
	 * @param array<string,mixed> $listing The list; see listing().
	 * @param int                 $cap     Maximum number of pairs.
	 * @return bool
	 */
	private static function cap_at( array &$listing, int $cap ): bool {
		if ( $listing['counted'] < $cap ) {
			return false;
		}
		$listing['capped']   = true;
		$listing['listed'] ??= count( $listing['pairs'] );
		return true;
	}

	/**
	 * Adds a block's own old path. The page ID is 0 when its page isn't publicly
	 * viewable.
	 *
	 * @param array<string,mixed> $listing The list; see listing().
	 * @param int                 $index   Block index.
	 * @param array<string,mixed> $block   The block.
	 */
	private static function list_head( array &$listing, int $index, array $block ): void {
		$head = (int) $block['head'];
		$post = $head > 0 ? get_post( $head ) : null;
		if ( $post instanceof WP_Post && is_post_publicly_viewable( $post ) ) {
			self::add_pair( $listing, $index, (string) $block['old'], $head, true );
			return;
		}
		self::add_pair( $listing, $index, (string) $block['old'], 0, true );
	}

	/**
	 * Adds a pair to the list.
	 *
	 * @param array<string,mixed> $listing The list; see listing().
	 * @param int                 $index   Block index.
	 * @param string              $old     Old path.
	 * @param int                 $id      ID of the page it redirects to, or 0 for none.
	 * @param bool                $head    Whether it is the block's own old path.
	 */
	private static function add_pair( array &$listing, int $index, string $old, int $id, bool $head ): void {
		$i = count( $listing['pairs'] );
		if ( $head ) {
			$listing['heads'][ $i ] = true;
		}
		$listing['block_of'][ $i ] = $index;
		$listing['pairs'][]        = [
			'old' => $old,
			'id'  => $id,
		];
		$listing['counted']       += $id > 0 ? 1 : 0;
	}

	/**
	 * Returns the reason to display for each block's old path if it turns out to
	 * have no redirect.
	 *
	 * @param array<int,array<string,mixed>>           $open    Blocks keyed by index.
	 * @param array<string,mixed>                      $listing Result of listing().
	 * @param array<string,array{id:int,trashed:bool}> $holders Result of Batch_Resolver::holders() for the blocks' old paths.
	 * @return array<int,string> REASON_ constants keyed by block index.
	 */
	private static function unsent_reasons( array $open, array $listing, array $holders ): array {
		$out = [];
		foreach ( array_keys( $listing['heads'] ) as $i ) {
			$index = $listing['block_of'][ $i ];
			$old   = $listing['pairs'][ $i ]['old'];
			if ( 0 === $listing['pairs'][ $i ]['id'] ) {
				$out[ $index ] = (string) $open[ $index ]['reason'];
			} else {
				$out[ $index ] = ( $holders[ $old ]['trashed'] ?? false ) ? self::REASON_TRASH : self::REASON_NONE;
			}
		}
		return $out;
	}

	/**
	 * Returns the pairs that the server redirects, and adds a row to $unresolved
	 * for each block's old path that it doesn't.
	 *
	 * @param array<string,mixed>                        $listing    Result of listing().
	 * @param array<int,string>                          $unsent     Result of unsent_reasons().
	 * @param string                                     $post_type  Post type name.
	 * @param array<string,array{live:int,held:bool,newest:bool,trashed:int[],target?:array{url:string,code:int}|null}> $facts      Ledger facts by path.
	 * @param array<int,array{old:string,reason:string}> $unresolved Old paths without a redirect; updated.
	 * @return array<int,array{old:string,id:int,temporary:bool,url:string}>
	 */
	private static function served_only( array $listing, array $unsent, string $post_type, array $facts, array &$unresolved ): array {
		$temporary = [];
		$chosen    = [];
		$served    = Batch_Resolver::served( array_values( array_unique( array_column( $listing['pairs'], 'old' ) ) ), $post_type, $facts, $temporary, $chosen );
		$kept      = array_diff_key( $listing['pairs'], self::unserved( $served, $listing, $unsent, $unresolved ) );
		// Paths added after the cap are only checked, not listed.
		$kept = array_filter( $kept, static fn( int $i ): bool => $i < ( $listing['listed'] ?? PHP_INT_MAX ), ARRAY_FILTER_USE_KEY );
		foreach ( $kept as $i => $pair ) {
			// A block's own path may redirect to a different page.
			if ( $served[ $pair['old'] ] > 0 ) {
				$kept[ $i ]['id'] = $served[ $pair['old'] ];
			}
		}
		// Another plugin can read the terms of every post for its permalink.
		_prime_post_caches( array_filter( array_column( $kept, 'id' ) ), Server::links_change(), false );
		$kept = array_map( static fn( array $pair ): array => $pair + self::served_as( $pair, $post_type, $chosen[ $pair['old'] ] ?? [], isset( $temporary[ $pair['old'] ] ) ), $kept );
		return array_values( Server::links_change() ? array_filter( $kept, static fn( array $pair ): bool => ! self::leads_to_itself( $pair, $post_type ) ) : $kept );
	}

	/**
	 * Checks whether a page's current URL is the pair's old URL, as when another
	 * plugin sets the permalink.
	 *
	 * @param array{old:string,id:int,url:string} $pair      The pair.
	 * @param string                              $post_type Post type name.
	 * @return bool
	 */
	private static function leads_to_itself( array $pair, string $post_type ): bool {
		return '' === $pair['url'] && Server::same_path( (string) get_permalink( $pair['id'] ), Paths::url( $post_type, $pair['old'], Server::front( $pair['id'] ) ) );
	}

	/**
	 * Returns the pairs that aren't listed, and adds a row to $unresolved for each
	 * block's old path among them.
	 *
	 * @param array<string,int>                          $served     Result of Batch_Resolver::served().
	 * @param array<string,mixed>                        $listing    Result of listing().
	 * @param array<int,string>                          $unsent     Result of unsent_reasons().
	 * @param array<int,array{old:string,reason:string}> $unresolved Old paths without a redirect; updated.
	 * @return array<int,true> Keyed by pair index.
	 */
	private static function unserved( array $served, array $listing, array $unsent, array &$unresolved ): array {
		$dropped = [];
		foreach ( $listing['pairs'] as $i => $pair ) {
			$target = $served[ $pair['old'] ] ?? 0;
			$head   = isset( $listing['heads'][ $i ] );
			if ( self::listable( $pair['id'], $target, $head ) ) {
				continue;
			}
			$dropped[ $i ] = true;
			if ( $head ) {
				$unresolved[] = [
					'old'    => $pair['old'],
					'reason' => 0 === $target ? $unsent[ $listing['block_of'][ $i ] ] : self::REASON_IN_USE,
				];
			}
		}
		return $dropped;
	}

	/**
	 * Checks whether a pair can be listed: it redirects to a URL or to its own
	 * page. A block's own path may redirect to any page.
	 *
	 * @param int  $id     ID of the pair's page, or 0 for none.
	 * @param int  $target Result of Batch_Resolver::served() for the path.
	 * @param bool $head   Whether it is the block's own old path.
	 * @return bool
	 */
	private static function listable( int $id, int $target, bool $head ): bool {
		if ( Batch_Resolver::URL === $target ) {
			return true;
		}
		return $target > 0 && ( $head || $target === $id );
	}

	/**
	 * Returns the custom URL of a pair and whether its status code is temporary.
	 *
	 * @param array{old:string,id:int}  $pair      The pair.
	 * @param string                    $post_type Post type name.
	 * @param array{code?:int,url?:string} $chosen    Custom status code and URL of the record.
	 * @param bool                      $temporary Whether a restore could still undo the move.
	 * @return array{temporary:bool,url:string}
	 */
	private static function served_as( array $pair, string $post_type, array $chosen, bool $temporary ): array {
		$url    = (string) ( $chosen['url'] ?? '' );
		$post   = '' === $url ? get_post( $pair['id'] ) : null;
		$status = Server::status_for( (int) ( $chosen['code'] ?? Overrides::CODE_AUTOMATIC ), $temporary, $post instanceof WP_Post ? $post : null, Server::request_path( Paths::url( $post_type, $pair['old'], Server::front( $pair['id'] ) ) ) );
		return [
			'temporary' => Server::is_temporary( $status ),
			'url'       => $url,
		];
	}

	/**
	 * Returns one page of the list, with URLs relative to the home URL. Custom URLs
	 * stay absolute.
	 *
	 * @param array<string,mixed> $collected Result of collect_change().
	 * @param int                 $page      Page number, starting at 1.
	 * @param int                 $per_page  Number of pairs per page.
	 * @return array{pairs:array<int,array{old:string,new:string,temporary:bool}>,unresolved:array<int,array{old:string,reason:string}>,total:int,capped:bool,page:int,pages:int}
	 */
	public function page( array $collected, int $page, int $per_page ): array {
		$type     = (string) $collected['post_type'];
		$per_page = max( 1, $per_page );
		$total    = count( $collected['pairs'] );
		$pages    = max( 1, (int) ceil( $total / $per_page ) );
		$page     = min( max( 1, $page ), $pages );

		return [
			'pairs'      => $this->urls( array_slice( $collected['pairs'], ( $page - 1 ) * $per_page, $per_page ), $type ),
			'unresolved' => array_map(
				static fn( array $row ): array => [
					'old'    => Paths::relative( Paths::url( $type, $row['old'], Server::front( (int) ( $collected['roots'][ $row['old'] ] ?? 0 ) ) ) ),
					'reason' => $row['reason'],
				],
				$collected['unresolved']
			),
			'total'      => $total,
			'capped'     => (bool) $collected['capped'],
			'page'       => $page,
			'pages'      => $pages,
		];
	}

	/**
	 * Returns all pairs for the CSV download, with URLs relative to the home URL.
	 * Custom URLs stay absolute.
	 *
	 * @param array<string,mixed> $collected Result of collect_change().
	 * @return array<int,array{old:string,new:string,temporary:bool}>
	 */
	public function all( array $collected ): array {
		$out = [];
		foreach ( array_chunk( $collected['pairs'], 100 ) as $chunk ) {
			foreach ( $this->urls( $chunk, (string) $collected['post_type'] ) as $row ) {
				$out[] = $row;
			}
		}
		return $out;
	}

	/**
	 * Returns the number of pairs and whether the list was capped.
	 *
	 * @param array<string,mixed> $collected Result of collect_change().
	 * @return array{count:int,capped:bool}
	 */
	public function count( array $collected ): array {
		return [
			'count'  => count( $collected['pairs'] ),
			'capped' => (bool) $collected['capped'],
		];
	}

	/**
	 * Returns the number of pairs that lead to the front page.
	 *
	 * @param array<string,mixed> $collected Result of collect_change().
	 * @return int 0 when the list was capped.
	 */
	public function count_front( array $collected ): int {
		$front = $collected['capped'] ? 0 : Special_Pages::fixed_front_page();
		return $front > 0 ? count( array_keys( array_column( $collected['pairs'], 'id' ), $front, true ) ) : 0;
	}

	/**
	 * Returns the pairs from the cache, or builds and caches them.
	 *
	 * @param string   $key   Cache key of the change.
	 * @param callable $build Callback that builds the pairs.
	 * @return array<string,mixed>
	 * @throws Read_Failed When a query failed. Nothing is cached.
	 */
	private function cached( string $key, callable $build ): array {
		// Changing the permalink structure doesn't update the last-changed values.
		$key = 'pairs:' . $key . ':' . md5( (string) get_option( 'permalink_structure' ) ) . ':' . wp_cache_get_last_changed( 'posts' ) . ':' . wp_cache_get_last_changed( Ledger::CACHE_GROUP );
		$hit = wp_cache_get( $key, Ledger::CACHE_GROUP );
		if ( is_array( $hit ) ) {
			return $hit;
		}
		$value = $build();
		wp_cache_set( $key, $value, Ledger::CACHE_GROUP, 5 * MINUTE_IN_SECONDS );
		return $value;
	}

	/**
	 * Returns the pages below each block, read level by level for all blocks
	 * together. Pages too deep for the server to redirect aren't read.
	 *
	 * @param array<int,array<string,mixed>> $blocks Blocks keyed by index.
	 * @param string                         $type   Post type name.
	 * @param int                            $cap    Maximum number of pages to read.
	 * @return array{tops:array<int,array<int,array<string,mixed>>>,kids:array<int,array<int,array<string,mixed>>>,capped:bool}
	 */
	private function walk( array $blocks, string $type, int $cap ): array {
		$visited = 0;
		$levels  = self::levels( $blocks, $type );
		$tops    = self::first_level( $blocks, $levels, $type, $cap, $visited );
		$kids    = self::deeper( $tops, $levels, $type, $cap, $visited );
		return [
			'tops'   => $tops,
			'kids'   => $kids,
			'capped' => $visited > $cap,
		];
	}

	/**
	 * Returns how many levels below its old path each block can have before the
	 * server's segment limit is reached. Segments must be counted as in
	 * Server::too_deep().
	 *
	 * @param array<int,array<string,mixed>> $blocks Blocks keyed by index.
	 * @param string                         $type   Post type name.
	 * @return array<int,int> Number of levels keyed by block index.
	 */
	private static function levels( array $blocks, string $type ): array {
		$room   = Server::room( $type );
		$levels = [];
		foreach ( $blocks as $index => $block ) {
			$levels[ $index ] = $room - ( substr_count( (string) $block['old'], '/' ) + 1 );
		}
		return $levels;
	}

	/**
	 * Returns the first level of pages of each block: its listed subpages and the
	 * children of its page.
	 *
	 * @param array<int,array<string,mixed>> $blocks  Blocks keyed by index.
	 * @param array<int,int>                 $levels  Result of levels().
	 * @param string                         $type    Post type name.
	 * @param int                            $cap     Maximum number of pages to read.
	 * @param int                            $visited Number of pages read so far; updated.
	 * @return array<int,array<int,array<string,mixed>>> Nodes keyed by block index.
	 */
	private static function first_level( array $blocks, array $levels, string $type, int $cap, int &$visited ): array {
		$tops  = [];
		$froms = [];
		foreach ( $blocks as $index => $block ) {
			foreach ( (array) $block['children'] as $node ) {
				$tops[ $index ][] = $node;
				++$visited;
			}
			if ( (int) $block['from'] > 0 && $levels[ $index ] >= 1 ) {
				$froms[ (int) $block['from'] ] = $index;
			}
		}
		if ( [] !== $froms && $visited <= $cap ) {
			foreach ( Subtree::lookup_children( array_keys( $froms ), $type, $cap + 1 - $visited ) as $row ) {
				$tops[ $froms[ (int) $row['post_parent'] ] ][] = self::node( $row, (string) $row['post_name'] );
				++$visited;
			}
		}
		return $tops;
	}

	/**
	 * Returns the pages below the first level.
	 *
	 * @param array<int,array<int,array<string,mixed>>> $tops    Result of first_level().
	 * @param array<int,int>                            $levels  Result of levels().
	 * @param string                                    $type    Post type name.
	 * @param int                                       $cap     Maximum number of pages to read.
	 * @param int                                       $visited Number of pages read so far; updated.
	 * @return array<int,array<int,array<string,mixed>>> Nodes keyed by parent ID.
	 */
	private static function deeper( array $tops, array $levels, string $type, int $cap, int &$visited ): array {
		// Number of levels left below each page.
		$below = [];
		foreach ( $tops as $index => $nodes ) {
			foreach ( $nodes as $node ) {
				$below[ (int) $node['id'] ] = max( $below[ (int) $node['id'] ] ?? PHP_INT_MIN, $levels[ $index ] - 1 );
			}
		}
		$kids  = [];
		$level = array_keys( array_filter( $below, static fn( int $left ): bool => $left >= 1 ) );
		for ( $depth = 0; [] !== $level && $visited <= $cap && $depth < Subtree::WALK_DEPTH; $depth++ ) {
			$rows = Subtree::lookup_children( $level, $type, $cap + 1 - $visited );
			$next = [];
			foreach ( $rows as $row ) {
				$node                      = self::node( $row, (string) $row['post_name'] );
				$kids[ $node['parent'] ][] = $node;
				$next[ $node['id'] ]       = max( $next[ $node['id'] ] ?? PHP_INT_MIN, $below[ $node['parent'] ] - 1 );
			}
			$visited += count( $rows );
			$below    = $next;
			$level    = array_keys( array_filter( $below, static fn( int $left ): bool => $left >= 1 ) );
		}
		return $kids;
	}

	/**
	 * Returns the old and new URLs of pairs and whether each redirect is temporary.
	 *
	 * @param array<int,array{old:string,id:int,temporary?:bool,url?:string}> $pairs The pairs.
	 * @param string                                                         $type  Post type name.
	 * @return array<int,array{old:string,new:string,temporary:bool}>
	 */
	private function urls( array $pairs, string $type ): array {
		_prime_post_caches( array_filter( array_map( static fn( array $pair ): int => $pair['id'], $pairs ) ), false, false );

		$out = [];
		foreach ( $pairs as $pair ) {
			$old = Paths::url( $type, $pair['old'], Server::front( $pair['id'] ) );
			$url = (string) ( $pair['url'] ?? '' );
			$new = '' !== $url ? $url : get_permalink( $pair['id'] );
			if ( '' === $old || ! is_string( $new ) || '' === $new ) {
				continue;
			}
			$out[] = [
				'old'       => Paths::relative( $old ),
				'new'       => '' !== $url ? $url : Paths::relative( $new ),
				'temporary' => ! empty( $pair['temporary'] ),
			];
		}
		return $out;
	}

	/**
	 * Converts a posts row to a tree node.
	 *
	 * @param array<string,mixed> $row     Row with ID, post_parent, post_name and post_status.
	 * @param string              $segment Last segment of the page's old path.
	 * @return array{id:int,parent:int,segment:string,slug:string,status:string}
	 */
	public static function node( array $row, string $segment ): array {
		return [
			'id'      => (int) $row['ID'],
			'parent'  => (int) $row['post_parent'],
			'segment' => Paths::normalize( $segment ),
			'slug'    => Paths::normalize( (string) $row['post_name'] ),
			'status'  => (string) $row['post_status'],
		];
	}

	/**
	 * Returns the old path and ID of each published page below a block, depth
	 * first.
	 *
	 * @param array<string,mixed>                          $block The block.
	 * @param array<int,array<string,mixed>>               $tops  First-level pages of the block.
	 * @param array<int,array<int,array<string,mixed>>>    $kids  Subpages keyed by parent ID.
	 * @return array<int,array{0:string,1:int}> Pairs of old path and page ID.
	 */
	private static function listed_by_segment( array $block, array $tops, array $kids ): array {
		$out   = [];
		$stack = array_map( static fn( array $node ): array => [ $node, (string) $block['old'] ], array_reverse( $tops ) );
		while ( [] !== $stack ) {
			[ $node, $parent ] = array_pop( $stack );
			// Core also leaves empty slugs out of a path.
			$path = '' !== $node['segment'] ? $parent . '/' . $node['segment'] : $parent;
			if ( 'publish' === $node['status'] ) {
				$out[] = [ $path, (int) $node['id'] ];
			}
			foreach ( array_reverse( $kids[ $node['id'] ] ?? [] ) as $kid ) {
				$stack[] = [ $kid, $path ];
			}
		}
		return $out;
	}
}
