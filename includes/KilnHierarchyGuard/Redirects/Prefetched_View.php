<?php
/**
 * Reads redirect data in advance for many paths.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Redirects;

use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Root_List;
use InvalidArgumentException;
use OutOfBoundsException;
use UnexpectedValueException;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Provides data that Batch_Resolver has read for many paths. Missing data is
 * noted and stops the rules with an exception; Batch_Resolver then reads it and
 * runs the rules again. A request that hasn't been looked up is treated as a
 * 404 until it is read.
 */
final class Prefetched_View implements Ledger_View {

	/**
	 * Post type name.
	 *
	 * @var string
	 */
	private string $post_type;

	/**
	 * Ledger facts by path, shared with Batch_Resolver.
	 *
	 * @var array<string,array{live:int,held:bool,newest:bool,trashed:int[],target?:array{url:string,code:int}|null}>
	 */
	private array $facts;

	/**
	 * Root list paths of the post type as array keys, or null before they are read.
	 *
	 * @var array<string|int,int>|null
	 */
	private ?array $roots = null;

	/**
	 * Post ID for each request path, 0 for none, or Batch_Resolver::UNKNOWN.
	 *
	 * @var array<string,int>
	 */
	private array $requests = [];

	/**
	 * Result of Rules::route() for each request path.
	 *
	 * @var array<string,array{0:bool,1:string,2:string}>
	 */
	private array $routes = [];

	/**
	 * Whether the post or term of a route exists, by kind and slug.
	 *
	 * @var array<string,array<string,bool>>
	 */
	private array $shown = [];

	/**
	 * Post ID for each rewritten path, 0 for none, or Batch_Resolver::UNKNOWN.
	 *
	 * @var array<string,int>
	 */
	private array $candidates = [];

	/**
	 * Paths of posts, keyed by post ID.
	 *
	 * @var array<int,string>
	 */
	private array $uris = [];

	/**
	 * Data to read next.
	 *
	 * @var array{facts:array<string,true>,requests:array<string,true>,candidates:array<string,true>}
	 */
	private array $needs = [
		'facts'      => [],
		'requests'   => [],
		'candidates' => [],
	];

	/**
	 * Request paths of the current run that haven't been looked up.
	 *
	 * @var array<string,true>
	 */
	private array $asked = [];

	/**
	 * Constructor.
	 *
	 * @param string                                  $post_type Post type name.
	 * @param array<string,array{live:int,held:bool,newest:bool,trashed:int[],target?:array{url:string,code:int}|null}> $facts     Ledger facts by path. Batch_Resolver adds more.
	 */
	public function __construct( string $post_type, array &$facts ) {
		$this->post_type = $post_type;
		$this->facts     = &$facts;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $post_type Post type name.
	 * @param string $prefix    Normalized path.
	 */
	public function find( string $post_type, string $prefix ): ?int {
		$this->own( $post_type );
		$fact = $this->fact( $prefix );
		if ( $fact['live'] > 0 ) {
			return $fact['live'];
		}
		$this->roots ??= array_flip( Root_List::lookup_paths( $this->post_type ) );
		return isset( $this->roots[ $prefix ] ) ? Rules::ROOT : null;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $post_type Post type name.
	 * @param string $prefix    Normalized path.
	 * @param int    $hit       Result of find().
	 */
	public function target( string $post_type, string $prefix, int $hit ): ?array {
		$this->own( $post_type );
		if ( $hit > 0 ) {
			$fact = $this->fact( $prefix );
			return $fact['live'] === $hit ? Overrides::from_store( $fact['target'] ?? null ) : null;
		}
		return Root_List::lookup_target( $this->post_type, $prefix );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $post_type Post type name.
	 * @param string $prefix    Normalized path.
	 */
	public function held_in_trash( string $post_type, string $prefix ): bool {
		$this->own( $post_type );
		return $this->fact( $prefix )['held'];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $post_type Post type name.
	 * @param string $prefix    Normalized path.
	 */
	public function newest_in_trash( string $post_type, string $prefix ): bool {
		$this->own( $post_type );
		return $this->fact( $prefix )['newest'] ?? false;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $post_type Post type name.
	 * @param string $prefix    Normalized path.
	 */
	public function trashed_holders( string $post_type, string $prefix ): array {
		$this->own( $post_type );
		return $this->fact( $prefix )['trashed'] ?? [];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $id Post ID.
	 */
	public function post( int $id ): ?WP_Post {
		$post = get_post( $id );
		return $post instanceof WP_Post ? $post : null;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param WP_Post $post The post.
	 */
	public function uri( WP_Post $post ): string {
		$id = (int) $post->ID;
		if ( ! isset( $this->uris[ $id ] ) ) {
			$this->uris[ $id ] = Paths::uri( $post );
		}
		return $this->uris[ $id ];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $candidate Normalized path.
	 * @param string $post_type Post type name.
	 * @throws OutOfBoundsException When the path hasn't been looked up.
	 * @throws UnexpectedValueException When several posts share the path and the result is unknown.
	 */
	public function page_by_path( string $candidate, string $post_type ): ?WP_Post {
		$this->own( $post_type );
		if ( ! isset( $this->candidates[ $candidate ] ) ) {
			$this->needs['candidates'][ $candidate ] = true;
			throw new OutOfBoundsException( 'Not looked up yet.' );
		}
		if ( Batch_Resolver::UNKNOWN === $this->candidates[ $candidate ] ) {
			throw new UnexpectedValueException( 'Not known.' );
		}
		return $this->candidates[ $candidate ] > 0 ? $this->post( $this->candidates[ $candidate ] ) : null;
	}

	/**
	 * Checks whether a request for a path is a 404. Returns true and notes the path
	 * when it hasn't been looked up.
	 *
	 * @param string $path      Normalized path.
	 * @param string $post_type Post type name.
	 * @return bool
	 */
	public function is_404( string $path, string $post_type ): bool {
		$this->own( $post_type );
		if ( ! isset( $this->requests[ $path ] ) ) {
			$this->asked[ $path ] = true;
			return true;
		}
		$there = $this->requests[ $path ];
		if ( Batch_Resolver::UNKNOWN === $there ) {
			// One of the posts that share the path is displayed.
			return false;
		}
		// A path without a route isn't treated as a 404.
		return Rules::is_404( $this->routes[ $path ] ?? [ false, Rules::KIND_OTHER, '' ], $there > 0 ? $this->post( $there ) : null, fn( string $kind, string $slug ): bool => $this->shown[ $kind ][ $slug ] ?? false );
	}

	/**
	 * Checks whether a request path has been looked up.
	 *
	 * @param string $path Normalized path.
	 * @return bool
	 */
	public function knows( string $path ): bool {
		return isset( $this->requests[ $path ] );
	}

	/**
	 * Starts a new run of the rules.
	 */
	public function begin(): void {
		$this->asked = [];
	}

	/**
	 * Checks whether the run used a request path that hasn't been looked up.
	 *
	 * @return bool
	 */
	public function guessed(): bool {
		return [] !== $this->asked;
	}

	/**
	 * Adds the run's missing request paths to the data to read next.
	 */
	public function keep(): void {
		$this->needs['requests'] += $this->asked;
		$this->asked              = [];
	}

	/**
	 * Returns the data to read next and clears the list.
	 *
	 * @return array{facts:string[],requests:string[],candidates:string[]}
	 */
	public function take_needs(): array {
		$out         = array_map( static fn( array $set ): array => array_map( 'strval', array_keys( $set ) ), $this->needs );
		$this->needs = [
			'facts'      => [],
			'requests'   => [],
			'candidates' => [],
		];
		return $out;
	}

	/**
	 * Stores the results of a lookup.
	 *
	 * @param string[]                                       $requests   Request paths that were looked up.
	 * @param array<string,int>                              $at         Post ID by request path. Paths without a post are left out.
	 * @param string[]                                       $candidates Rewritten paths that were looked up.
	 * @param array<string,int>                              $there      Post ID by rewritten path. Paths without a post are left out.
	 * @param array<string,array{0:bool,1:string,2:string}>  $routes     Route of each request path.
	 * @param array<string,array<string,bool>>               $shown      Whether the post or term of a route exists, by kind and slug.
	 */
	public function add_lookups( array $requests, array $at, array $candidates, array $there, array $routes = [], array $shown = [] ): void {
		foreach ( $requests as $path ) {
			$this->requests[ $path ] = (int) ( $at[ $path ] ?? 0 );
		}
		foreach ( $candidates as $path ) {
			$this->candidates[ $path ] = (int) ( $there[ $path ] ?? 0 );
		}
		$this->routes += $routes;
		foreach ( $shown as $kind => $slugs ) {
			foreach ( $slugs as $slug => $there_now ) {
				$this->shown[ (string) $kind ][ (string) $slug ] = ( $this->shown[ (string) $kind ][ (string) $slug ] ?? false ) || $there_now;
			}
		}
	}

	/**
	 * Checks that the post type is the one the data was read for.
	 *
	 * @param string $post_type Post type name.
	 * @throws InvalidArgumentException When the post type is different.
	 */
	private function own( string $post_type ): void {
		if ( $post_type !== $this->post_type ) {
			throw new InvalidArgumentException( 'The facts read are of another post type.' );
		}
	}

	/**
	 * Returns the ledger facts of a path. A missing path is noted together with its
	 * prefixes.
	 *
	 * @param string $prefix Normalized path.
	 * @return array{live:int,held:bool,newest:bool,trashed:int[],target?:array{url:string,code:int}|null}
	 * @throws OutOfBoundsException When the path hasn't been read.
	 */
	private function fact( string $prefix ): array {
		if ( isset( $this->facts[ $prefix ] ) ) {
			return $this->facts[ $prefix ];
		}
		$segments = explode( '/', $prefix );
		for ( $length = count( $segments ); $length >= 1; $length-- ) {
			$shorter = implode( '/', array_slice( $segments, 0, $length ) );
			if ( ! isset( $this->facts[ $shorter ] ) ) {
				$this->needs['facts'][ $shorter ] = true;
			}
		}
		throw new OutOfBoundsException( 'Not read yet.' );
	}
}
