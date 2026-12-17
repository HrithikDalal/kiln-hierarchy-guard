<?php
/**
 * Old and new URL pairs for the redirects a change needs.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Redirects;

use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Read_Failed;
use KilnHierarchyGuard\Subtree;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lists the old URLs a change left behind and where each leads now.
 *
 * A block starts at one old path (Pairs_Blocks). Its head is the post that
 * path leads to, or none. Below it come the published pages that lived under
 * the old path, depth first in menu order: the first-level pages at the
 * slugs they had under it, the pages below them at their current slugs,
 * which is exact while the change is fresh. Every block of a change is walked
 * together, one query pair per level, and no walk goes past the count cap or
 * the server's segment cap. Last, every pair is checked against a model of
 * the server (Batch_Resolver): the request must be a 404 by the site's
 * rewrite rules as Rules::is_404() reads them, and the resolver's rules must
 * lead to the pair's page, or to the URL target an administrator set on its
 * record, with the code chosen there. A pair the model cannot vouch for is
 * left out. Nothing is stored: the collected pairs are cached for a few
 * minutes, keyed on the posts' and the ledger's last change.
 */
final class Pairs {

	public const PER_PAGE  = 20;
	public const CACHE_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Why an old URL has no new one: something is shown there, the page it
	 * leads to isn't published, it is in the Trash, or nothing is served
	 * there.
	 * The scripts word each one.
	 */
	public const REASON_IN_USE      = 'in_use';
	public const REASON_UNPUBLISHED = 'unpublished';
	public const REASON_TRASH       = 'trash';
	public const REASON_NONE        = 'none';

	public const REASONS = [
		self::REASON_IN_USE,
		self::REASON_UNPUBLISHED,
		self::REASON_TRASH,
		self::REASON_NONE,
	];

	/**
	 * Every pair of a change: one block per page a save moved or renamed, or
	 * per root of a trash whose subpages moved up, while it is in the trash.
	 * Once one of those pages is deleted for good, the list is gone, with no
	 * pairs.
	 *
	 * @param array<string,mixed> $change A change from Change_Log.
	 * @return array{post_type:string,pairs:array<int,array{old:string,id:int,temporary:bool,url:string}>,unresolved:array<int,array{old:string,reason:string}>,capped:bool,gone:bool}
	 * @throws Read_Failed When a read the build needs failed; nothing is cached.
	 */
	public function collect_change( array $change ): array {
		return $this->cached(
			'change:' . (string) ( $change['id'] ?? '' ) . ':' . (int) ( $change['updated'] ?? 0 ),
			function () use ( $change ): array {
				$gone              = false;
				$blocks            = Pairs_Blocks::change_blocks( $change, $gone );
				$collected         = $this->collect( $blocks, (string) ( $change['post_type'] ?? 'page' ) );
				$collected['gone'] = $gone;
				return $collected;
			}
		);
	}

	/**
	 * Every pair of the blocks, up to the count cap.
	 *
	 * A block is skipped when its old path has no URL (plain permalinks, or a
	 * type without a permastruct), or when it leads where it already is; when
	 * its pages now sit under the trash, only its own old path is checked. A
	 * block whose old path WordPress shows something at now, a page, a blog
	 * post, an attachment or an archive, is unresolved, as the served check
	 * finds: redirect plugins redirect before WordPress looks, so listing it
	 * would hide what is shown there. Its old subpage paths no published page
	 * uses are still listed, as the resolver serves them.
	 *
	 * Each first-level page is listed at its old segment under the block's old
	 * path, and the pages below it at their current slugs. Last, every pair,
	 * each block's own old path included, whether or not it has a page of the
	 * change to lead to, is checked against what the resolver serves,
	 * whoever holds its old path now. A pair sent to its page, or to a URL
	 * target, is listed, and so is a block's own old path sent to another
	 * page, to that page; one sent nowhere is unresolved, labelled by what the
	 * server does there (unserved()). Its
	 * subpage paths may have records of their own, which the resolver reads
	 * first.
	 *
	 * @param array<int,array<string,mixed>> $blocks    Blocks.
	 * @param string                         $post_type Post type name.
	 * @return array{post_type:string,pairs:array<int,array{old:string,id:int,temporary:bool,url:string}>,unresolved:array<int,array{old:string,reason:string}>,capped:bool}
	 */
	public function collect( array $blocks, string $post_type ): array {
		$cap        = Subtree::count_cap();
		$unresolved = [];
		$open       = self::open_blocks( $blocks, $post_type );
		$tree       = $this->walk( $open, $post_type, $cap );
		$listing    = self::listing( $open, $tree, $cap );

		// The ledger as the resolver reads it, for every prefix of every path
		// listed, in one query.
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
	 * The blocks that can list anything: their old path has a URL and leads
	 * somewhere else than where it is. A block whose pages now sit under the
	 * trash walks nothing, since no URL under the trash is redirected to,
	 * but its own old path still goes to the served check: its record may
	 * send it to a URL.
	 *
	 * @param array<int,array<string,mixed>> $blocks    Blocks.
	 * @param string                         $post_type Post type name.
	 * @return array<int,array<string,mixed>> Blocks by index.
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
	 * Each block's head and the pages listed below it, up to the cap, with
	 * the block of each pair, and which pairs are a block's own old path.
	 * Every one of them goes to the served check; a head with no page counts
	 * against no cap. Past the cap, each later block still adds its head, so
	 * its own old path is checked too, and gets a row when nothing is served
	 * there; it is not listed. Where the cap was reached, `listed` says how
	 * many pairs, in order, may be listed.
	 *
	 * @param array<int,array<string,mixed>> $open Blocks by index.
	 * @param array<string,mixed>            $tree The walk.
	 * @param int                            $cap  Most pairs.
	 * @return array{pairs:array<int,array{old:string,id:int}>,heads:array<int,true>,block_of:array<int,int>,counted:int,capped:bool,listed:int|null}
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
	 * Whether the listing has reached the cap; the first time, it is marked
	 * capped and the pairs listed so far are the ones that may be listed.
	 *
	 * @param array<string,mixed> $listing The listing so far; see listing().
	 * @param int                 $cap     Most pairs.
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
	 * Adds a block's own old path, leading to its page when anyone can view
	 * it. Otherwise it leads to no page of the change (0); the served check
	 * still lists it if the server sends it to a URL, and labels its row.
	 *
	 * @param array<string,mixed> $listing The listing so far; see listing().
	 * @param int                 $index   Block index.
	 * @param array<string,mixed> $block   Block.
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
	 * Adds a pair to the listing.
	 *
	 * @param array<string,mixed> $listing The listing so far; see listing().
	 * @param int                 $index   Its block's index.
	 * @param string              $old     Old path.
	 * @param int                 $id      The page it leads to, 0 for a head with none.
	 * @param bool                $head    Whether it is its block's own old path.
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
	 * The row each block's own old path gets if the server sends it nowhere
	 * and shows nothing there, by block index: the block's own reason when
	 * its head has no page of the change to lead to (a trash, or a page not
	 * published now); else in the trash when the newest live page that held
	 * it sits under the trash, as the resolver passes over that holder; else
	 * nothing served. Only unserved() reads it, after the served check.
	 *
	 * @param array<int,array<string,mixed>>           $open    Blocks by index.
	 * @param array<string,mixed>                      $listing From listing().
	 * @param array<string,array{id:int,trashed:bool}> $holders From Batch_Resolver::holders(), for the blocks' own old paths.
	 * @return array<int,string> One of the REASON_ constants, by block index.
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
	 * The pairs left that the server serves, and a row for each block's own
	 * old path that has no new URL here.
	 *
	 * Each pair is checked by Batch_Resolver::served(), the one owner of
	 * whether the server sends it, whoever holds its old path now: a 404 at
	 * the old path by the 404 model, rewritten round by round to that page,
	 * with no type the server tries first taking it, nor, when this type's
	 * own answer leads nowhere, a type tried after it. A published page at the
	 * old path, as under a hidden page there now, is reached before any
	 * redirect. What the resolver does not serve is not listed. A block's own
	 * old path that something is shown at is in use.
	 * One it serves nowhere with nothing shown there gets the block's own
	 * reason when it has no page of the change to lead to; else it is in the
	 * trash when the newest live page that held it sits under the trash, or
	 * it leads nowhere. The served check alone tells these apart: it looks
	 * every request up. A pair the server answers with a
	 * 302, as a restore from the trash could still undo it, is temporary. A
	 * pair the server sends to a URL target, whichever record holds it, is
	 * listed with that URL, and a code chosen on that record decides whether
	 * it is temporary.
	 *
	 * @param array<string,mixed>                        $listing    From listing().
	 * @param array<int,string>                          $unsent     From unsent_reasons().
	 * @param string                                     $post_type  Post type name.
	 * @param array<string,array{live:int,held:bool,newest:bool,trashed:int[]}> $facts      Ledger facts read so far, by path.
	 * @param array<int,array{old:string,reason:string}> $unresolved Unresolved rows; one is added per old path with no new URL.
	 * @return array<int,array{old:string,id:int,temporary:bool,url:string}>
	 */
	private static function served_only( array $listing, array $unsent, string $post_type, array $facts, array &$unresolved ): array {
		$temporary = [];
		$chosen    = [];
		$served    = Batch_Resolver::served( array_values( array_unique( array_column( $listing['pairs'], 'old' ) ) ), $post_type, $facts, $temporary, $chosen );
		$kept      = array_diff_key( $listing['pairs'], self::unserved( $served, $listing, $unsent, $unresolved ) );
		// Past the cap a head is only checked: a row if nothing is served there, never a pair.
		$kept = array_filter( $kept, static fn( int $i ): bool => $i < ( $listing['listed'] ?? PHP_INT_MAX ), ARRAY_FILTER_USE_KEY );
		foreach ( $kept as $i => $pair ) {
			// A block's own old path may be sent to another page than its own: it is listed to that one.
			if ( $served[ $pair['old'] ] > 0 ) {
				$kept[ $i ]['id'] = $served[ $pair['old'] ];
			}
		}
		_prime_post_caches( array_filter( array_column( $kept, 'id' ) ), false, false );
		return array_values( array_map( static fn( array $pair ): array => $pair + self::served_as( $pair, $post_type, $chosen[ $pair['old'] ] ?? [], isset( $temporary[ $pair['old'] ] ) ), $kept ) );
	}

	/**
	 * The pairs the server does not send where the list can say. A block's
	 * own old path among them is added as unresolved, labelled by what the
	 * server does there: in use when it shows something there; else the row
	 * unsent_reasons() gives it. This is the only place a row is written.
	 *
	 * @param array<string,int>                          $served     From Batch_Resolver::served().
	 * @param array<string,mixed>                        $listing    From listing().
	 * @param array<int,string>                          $unsent     From unsent_reasons().
	 * @param array<int,array{old:string,reason:string}> $unresolved Unresolved rows; one is added per block's own old path.
	 * @return array<int,true> Pairs by index.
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
	 * Whether the list can say where the server sends a pair: to its page, to
	 * a URL target, or, for a block's own old path, to any page, as when
	 * another page took that path and left it. A subpage's old path sent to
	 * another page is that page's to list.
	 *
	 * @param int  $id     The page the pair leads to, 0 for a head with none.
	 * @param int  $target What Batch_Resolver::served() answered for its old path.
	 * @param bool $head   Whether it is its block's own old path.
	 * @return bool
	 */
	private static function listable( int $id, int $target, bool $head ): bool {
		if ( Batch_Resolver::URL === $target ) {
			return true;
		}
		return $target > 0 && ( $head || $target === $id );
	}

	/**
	 * How the server sends a pair: the URL target its record sets, if any,
	 * and whether the status Server::status_for() gives it, through the
	 * status filter, is temporary. The URL filter is not applied: it needs
	 * the request it is sent for.
	 *
	 * @param array{old:string,id:int}  $pair      Pair.
	 * @param string                    $post_type Post type name.
	 * @param array{code?:int,url?:string} $chosen    What its record chose: a code, a URL target.
	 * @param bool                      $temporary Whether a restore could still undo the move it follows.
	 * @return array{temporary:bool,url:string}
	 */
	private static function served_as( array $pair, string $post_type, array $chosen, bool $temporary ): array {
		$url    = (string) ( $chosen['url'] ?? '' );
		$post   = '' === $url ? get_post( $pair['id'] ) : null;
		$status = Server::status_for( (int) ( $chosen['code'] ?? Overrides::CODE_AUTOMATIC ), $temporary, $post instanceof WP_Post ? $post : null, Server::request_path( Paths::url( $post_type, $pair['old'] ) ) );
		return [
			'temporary' => Server::is_temporary( $status ),
			'url'       => $url,
		];
	}

	/**
	 * One page of pairs as URLs relative to the home URL, a URL target absolute.
	 *
	 * @param array<string,mixed> $collected From collect_change().
	 * @param int                 $page      Page number, from 1.
	 * @param int                 $per_page  Pairs per page.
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
					'old'    => Paths::relative( Paths::url( $type, $row['old'] ) ),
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
	 * Every pair as URLs relative to the home URL, a URL target absolute, for a download.
	 *
	 * @param array<string,mixed> $collected From collect_change().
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
	 * The number of pairs, stopping at the cap.
	 *
	 * @param array<string,mixed> $collected From collect_change().
	 * @return array{count:int,capped:bool}
	 */
	public function count( array $collected ): array {
		return [
			'count'  => count( $collected['pairs'] ),
			'capped' => (bool) $collected['capped'],
		];
	}

	/**
	 * Reads the collected pairs from the cache, or builds and caches them. A
	 * build whose ledger read failed throws Read_Failed before anything is
	 * cached, so the next request builds again.
	 *
	 * @param string   $key   Source key.
	 * @param callable $build Builds the collected pairs.
	 * @return array<string,mixed>
	 * @throws Read_Failed When a read the build needs failed.
	 */
	private function cached( string $key, callable $build ): array {
		// The pairs depend on the permalink structure, which a change of it does not bump, and on the ledger's overrides.
		$key = 'pairs:' . $key . ':' . md5( (string) get_option( 'permalink_structure' ) ) . ':' . wp_cache_get_last_changed( 'posts' ) . ':' . wp_cache_get_last_changed( Ledger::CACHE_GROUP );
		$hit = wp_cache_get( $key, Ledger::CACHE_GROUP );
		if ( is_array( $hit ) ) {
			return $hit;
		}
		$value = $build();
		// phpcs:ignore WordPressVIPMinimum.Performance.LowExpiryCacheTime.CacheTimeUndetermined -- CACHE_TTL is 5 minutes.
		wp_cache_set( $key, $value, Ledger::CACHE_GROUP, self::CACHE_TTL );
		return $value;
	}

	/**
	 * Every block's pages, level by level for all blocks at once, within the
	 * budget. Under a block the walk goes no deeper than the server's segment
	 * cap leaves room for below its old path: a deeper old path is never
	 * looked up, so it can list nothing.
	 *
	 * @param array<int,array<string,mixed>> $blocks Blocks to walk, by index.
	 * @param string                         $type   Post type name.
	 * @param int                            $cap    Most pages to read.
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
	 * How many levels below its old path each block's pages may sit: the
	 * server's room for the type (Server::room()) less its old path's
	 * segments. This bounds how deep the walk reads; it is not a copy of
	 * Server::too_deep(), which the served check still applies to every pair.
	 * It counts segments as too_deep() does, and must keep doing so, or the
	 * walk would stop short of pairs the server serves.
	 *
	 * @param array<int,array<string,mixed>> $blocks Blocks to walk, by index.
	 * @param string                         $type   Post type name.
	 * @return array<int,int> By block index.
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
	 * Each block's first-level pages: those it names, then the children of
	 * the page it starts under, read for all blocks at once within the cap.
	 *
	 * @param array<int,array<string,mixed>> $blocks  Blocks to walk, by index.
	 * @param array<int,int>                 $levels  From levels().
	 * @param string                         $type    Post type name.
	 * @param int                            $cap     Most pages to read.
	 * @param int                            $visited Pages read so far; raised.
	 * @return array<int,array<int,array<string,mixed>>> Nodes by block index.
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
	 * The pages below the first level, a level at a time for all blocks at
	 * once, no deeper than each block's levels and the walk's depth allow,
	 * within the cap.
	 *
	 * @param array<int,array<int,array<string,mixed>>> $tops    From first_level().
	 * @param array<int,int>                            $levels  From levels().
	 * @param string                                    $type    Post type name.
	 * @param int                                       $cap     Most pages to read.
	 * @param int                                       $visited Pages read so far; raised.
	 * @return array<int,array<int,array<string,mixed>>> Nodes by parent ID.
	 */
	private static function deeper( array $tops, array $levels, string $type, int $cap, int &$visited ): array {
		// The levels each page read may still have below it.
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
	 * Old and new URLs for pairs, priming the posts first, each saying
	 * whether the server answers it with a 302. A page's new URL is relative
	 * to the home URL; a URL target is listed as it was set, absolute, with
	 * its query and #fragment, as the server sends it, on this site too.
	 *
	 * @param array<int,array{old:string,id:int,temporary?:bool,url?:string}> $pairs Pairs.
	 * @param string                                                         $type  Post type name.
	 * @return array<int,array{old:string,new:string,temporary:bool}>
	 */
	private function urls( array $pairs, string $type ): array {
		_prime_post_caches( array_filter( array_map( static fn( array $pair ): int => $pair['id'], $pairs ) ), false, false );

		$out = [];
		foreach ( $pairs as $pair ) {
			$old = Paths::url( $type, $pair['old'] );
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
	 * A tree node from a posts row.
	 *
	 * @param array<string,mixed> $row     Row with ID, post_parent, post_name, post_status.
	 * @param string              $segment The node's segment in the old path.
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
	 * Every pair of a block: each first-level page at its old segment under
	 * the block's old path, its subpages below it, depth first.
	 *
	 * @param array<string,mixed>                          $block Block.
	 * @param array<int,array<string,mixed>>               $tops  The block's first-level pages.
	 * @param array<int,array<int,array<string,mixed>>>    $kids  Walked subpages by parent.
	 * @return array<int,array{0:string,1:int}> Old path and page ID, published pages only.
	 */
	private static function listed_by_segment( array $block, array $tops, array $kids ): array {
		$out   = [];
		$stack = array_map( static fn( array $node ): array => [ $node, (string) $block['old'] ], array_reverse( $tops ) );
		while ( [] !== $stack ) {
			[ $node, $parent ] = array_pop( $stack );
			// Core skips an empty slug when it builds a path, so the old path does too.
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
