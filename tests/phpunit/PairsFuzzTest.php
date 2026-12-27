<?php
/**
 * Randomized tests for the lists of redirects.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

// phpcs:disable WordPress.WP.AlternativeFunctions.rand_mt_rand,WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand -- The histories need a random generator with a seed.

use KilnHierarchyGuard\Batch\Queue;
use KilnHierarchyGuard\Former_Paths;
use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Redirects\All_Pairs;
use KilnHierarchyGuard\Redirects\Live_View;
use KilnHierarchyGuard\Redirects\Pairs;
use KilnHierarchyGuard\Redirects\Records;
use KilnHierarchyGuard\Redirects\Resolver;
use KilnHierarchyGuard\Redirects\Rules;
use KilnHierarchyGuard\Redirects\Server;
use KilnHierarchyGuard\Root_List;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Trash\Change_Log;
use KilnHierarchyGuard\Trash\Trash_Handler;
use WP_Post;
use WP_UnitTestCase;

/**
 * Runs random sequences of page changes, and compares the lists of redirects
 * with the resolver and the server. Every history starts with the same pages.
 * On even seeds, a hierarchical post type uses the path of the Studio page as
 * its rewrite prefix.
 *
 * To reproduce one history, use: --filter 'PairsFuzzTest.*seed 17"'
 *
 * @covers \KilnHierarchyGuard\Redirects\All_Pairs
 * @covers \KilnHierarchyGuard\Redirects\Pairs
 * @covers \KilnHierarchyGuard\Redirects\Pairs_Blocks
 * @covers \KilnHierarchyGuard\Redirects\Batch_Resolver
 */
final class PairsFuzzTest extends WP_UnitTestCase {

	use Trash_Fixtures;

	/**
	 * Number of histories.
	 */
	private const SEEDS = 150;

	/**
	 * Number of steps in a history.
	 */
	private const STEPS = 8;

	/**
	 * Slugs for renamed and new pages. A short list, so that pages take the old
	 * paths of others.
	 */
	private const POOL = [ 'about', 'team', 'history', 'services', 'studio', 'leadership', 'alpha' ];

	/**
	 * Post type of the docs.
	 */
	private const DOCS = 'hg_docs';

	/**
	 * Labels of the created pages, keyed by ID.
	 *
	 * @var array<int,string>
	 */
	private array $made = [];

	/**
	 * Labels of the created docs, keyed by ID.
	 *
	 * @var array<int,string>
	 */
	private array $docs = [];

	/**
	 * Paths that each page has had, oldest first.
	 *
	 * @var array<int,string[]>
	 */
	private array $history = [];

	/**
	 * Paths that each doc has had while it was published, oldest first.
	 *
	 * @var array<int,string[]>
	 */
	private array $doc_history = [];

	/**
	 * Paths that each page has had while it was a draft or private, oldest first.
	 *
	 * @var array<int,string[]>
	 */
	private array $hidden = [];

	/**
	 * Page that last used each path, and whether its own save, creation, publishing
	 * or restore gave it the path.
	 *
	 * @var array<string,array{0:int,1:bool}>
	 */
	private array $last = [];

	/**
	 * Pages that the step saved, created, published or restored.
	 *
	 * @var int[]
	 */
	private array $actors = [];

	/**
	 * Description of each step.
	 *
	 * @var string[]
	 */
	private array $steps = [];

	private int $step = 0;

	/**
	 * Page that the step saved, and its subtree keyed by the paths before the save.
	 * Null when no URL changed.
	 *
	 * @var array{id:int,before:array<string,int>}|null
	 */
	private ?array $saved = null;

	/**
	 * Published subpages of the pages that the step trashed, keyed by the paths
	 * before the step. Null when nothing was trashed.
	 *
	 * @var array<string,int>|null
	 */
	private ?array $trashed = null;

	/**
	 * IDs of the checked changes.
	 *
	 * @var array<string,true>
	 */
	private array $checked = [];

	/**
	 * Checked changes of pages, keyed by ID.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $seen = [];

	/**
	 * Checked changes of docs, keyed by ID.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $seen_docs = [];

	/**
	 * Rewrite rules before the post type was registered.
	 *
	 * @var array<string,string>
	 */
	private array $rules_top = [];

	/**
	 * Whether a step added a custom redirect URL.
	 *
	 * @var bool
	 */
	private bool $overridden = false;

	/**
	 * Failed checks.
	 *
	 * @var string[]
	 */
	private array $failures = [];

	/**
	 * Descriptions of the added blog posts and attachments.
	 *
	 * @var string[]
	 */
	private array $others = [];

	/**
	 * Number of requests.
	 *
	 * @var int
	 */
	private static int $requests = 0;

	/**
	 * Number of steps of each kind.
	 *
	 * @var array<string,int>
	 */
	private static array $kinds = [];

	/**
	 * Counts of changes, pairs and URLs.
	 *
	 * @var array<string,int>
	 */
	private static array $tally = [];

	private int $seed = 0;

	private int $fresh = 0;

	private int $admin;

	private Pairs $pairs;

	private Change_Log $changes;

	public function set_up(): void {
		parent::set_up();
		// The server redirects only when this setting is on.
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		delete_option( Root_List::OPTION );
		Post_Types::reset();
		Harness::new_request();
		$this->set_permalink_structure( '/%postname%/' );
		$this->rules_top = $GLOBALS['wp_rewrite']->extra_rules_top;
		$this->admin     = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin );
		// Restore pages with their previous status.
		add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
		$this->pairs   = new Pairs();
		$this->changes = new Change_Log();
	}

	public function tear_down(): void {
		global $wp_rewrite;
		$this->end_core_bulk();
		wp_unschedule_hook( Queue::HOOK );
		// Flushed rules of a post type remain after it is unregistered.
		$wp_rewrite->extra_rules_top = $this->rules_top;
		$this->set_permalink_structure( '' );
		// WP_UnitTestCase doesn't unregister post types.
		unregister_post_type( self::DOCS );
		parent::tear_down();
	}

	/**
	 * Registers a hierarchical post type with the path of the Studio page as its
	 * rewrite prefix, and flushes the rewrite rules.
	 */
	private function docs_type(): void {
		global $wp_rewrite;
		register_post_type(
			self::DOCS,
			[
				'public'       => true,
				'hierarchical' => true,
				'rewrite'      => [ 'slug' => 'studio' ],
			]
		);
		Post_Types::reset();
		$wp_rewrite->flush_rules();
	}

	public static function tear_down_after_class(): void {
		if ( getenv( 'HG_FUZZ_REPORT' ) ) {
			fwrite( STDERR, sprintf( "real requests: %d\nsteps: %s\nchecked: %s\n", self::$requests, wp_json_encode( self::$kinds ), wp_json_encode( self::$tally ) ) );
		}
		parent::tear_down_after_class();
	}

	/**
	 * Returns the seeds.
	 *
	 * @return array<string,array{int}>
	 */
	public function seeds(): array {
		$out = [];
		// Set HG_FUZZ_SEEDS to run more histories.
		$count = (int) getenv( 'HG_FUZZ_SEEDS' );
		$count = $count > 0 ? $count : self::SEEDS;
		for ( $seed = 1; $seed <= $count; $seed++ ) {
			$out[ 'seed ' . $seed ] = [ $seed ];
		}
		return $out;
	}

	/**
	 * @dataProvider seeds
	 *
	 * @param int $seed Seed for mt_rand().
	 */
	public function test_a_history_lists_what_the_resolver_serves( int $seed ): void {
		$this->seed = $seed;
		mt_srand( $seed );
		$company = $this->make( 'Company', 'company' );
		$about   = $this->make( 'About', 'about', $company );
		$team    = $this->make( 'Team', 'team', $about );
		$this->make( 'Leadership', 'leadership', $team );
		$this->make( 'History', 'history', $about );
		$this->make( 'Services', 'services', $company );
		$studio = $this->make( 'Studio', 'studio' );
		if ( 0 === $seed % 2 ) {
			$this->docs_type();
			$this->make( 'Guide', 'guide', $studio );
			$this->doc( 'Intro', 'intro', $this->doc( 'Manual', 'guide' ) );
		}
		$this->remember();

		for ( $i = 0; $i < self::STEPS; $i++ ) {
			$this->step = $i + 1;
			Harness::new_request();
			Harness::fresh_budget( $this->handler() );
			$this->steps[]        = $this->act();
			$kind                 = (string) preg_replace( '/ (?:[A-Z]\w*#|#|\/).*$/', '', (string) end( $this->steps ) );
			self::$kinds[ $kind ] = ( self::$kinds[ $kind ] ?? 0 ) + 1;
			if ( [] !== ( new Queue() )->roots() ) {
				$this->fail( 'Everything runs inline. ' . $this->story( $seed ) );
			}
			$actors = $this->actors;
			$this->remember();
			$this->failures = array_merge( $this->failures, $this->check_change(), $this->check_taken( $actors ), $this->check_last_holders() );
			if ( str_starts_with( (string) end( $this->steps ), 'override ' ) ) {
				$this->failures = array_merge( $this->failures, $this->check_heads() );
			}
		}

		$end = array_merge( $this->overridden ? $this->check_heads() : [], $this->check_seen_rows(), $this->check_all_pairs() );
		$this->assertSame( [], array_merge( $this->failures, $end, $this->violations() ), $this->story( $seed ) );
	}

	/**
	 * Runs a random step.
	 *
	 * @return string Description of the step.
	 */
	private function act(): string {
		// Steps, keyed by the highest random number that selects each.
		$steps = [
			24  => fn(): ?string => $this->rename(),
			48  => fn(): ?string => $this->move(),
			60  => fn(): ?string => $this->create(),
			78  => fn(): ?string => $this->trash(),
			87  => fn(): ?string => $this->restore(),
			94  => fn(): ?string => $this->delete(),
			100 => fn(): ?string => $this->bulk_trash(),
			108 => fn(): ?string => $this->move( true ),
			114 => fn(): ?string => $this->unpublish(),
			118 => fn(): ?string => $this->republish(),
			124 => fn(): ?string => $this->twin(),
			128 => fn(): ?string => $this->blog_post(),
			132 => fn(): ?string => $this->attachment(),
			140 => fn(): ?string => $this->override(),
			154 => fn(): ?string => $this->rename_doc(),
			164 => fn(): ?string => $this->toggle_doc(),
		];
		for ( $try = 0; $try < 50; $try++ ) {
			$roll = mt_rand( 1, 164 );
			$line = null;
			foreach ( $steps as $most => $step ) {
				if ( $roll <= $most ) {
					$line = $step();
					break;
				}
			}
			if ( null !== $line ) {
				return $line;
			}
		}
		return 'nothing';
	}

	/**
	 * Renames a published page.
	 *
	 * @return string|null Description of the step, or null when it isn't possible.
	 */
	private function rename(): ?string {
		$live = $this->live();
		if ( [] === $live ) {
			return null;
		}
		$id   = $this->pick( $live );
		$slug = mt_rand( 0, 1 ) ? self::POOL[ mt_rand( 0, count( self::POOL ) - 1 ) ] : 'fresh-' . ( ++$this->fresh );
		$from = $this->path( $id );
		$tree = $this->subtree( $id );
		wp_update_post(
			[
				'ID'        => $id,
				'post_name' => $slug,
			]
		);
		if ( $this->path( $id ) !== $from ) {
			// The URL doesn't change when the slug is the same.
			$this->actors[] = $id;
		}
		$this->saved( $id, $from, $tree );
		return sprintf( 'rename %s %s to %s: %s', $this->made[ $id ], $from, $slug, $this->path( $id ) );
	}

	/**
	 * Moves a published page to another parent or to the top level.
	 *
	 * @param bool $rename Whether to rename the page in the same save.
	 * @return string|null Description of the step, or null when it isn't possible.
	 */
	private function move( bool $rename = false ): ?string {
		$live = $this->live();
		if ( [] === $live ) {
			return null;
		}
		$id      = $this->pick( $live );
		$current = (int) get_post( $id )->post_parent;
		$parents = array_values(
			array_filter(
				array_merge( [ 0 ], $live ),
				fn( int $candidate ): bool => $candidate !== $id && $candidate !== $current && ( 0 === $candidate || ! in_array( $id, array_map( 'intval', get_post_ancestors( $candidate ) ), true ) )
			)
		);
		if ( [] === $parents ) {
			return null;
		}
		$parent = $this->pick( $parents );
		$from   = $this->path( $id );
		$update = [
			'ID'          => $id,
			'post_parent' => $parent,
		];
		if ( $rename ) {
			$update['post_name'] = mt_rand( 0, 1 ) ? self::POOL[ mt_rand( 0, count( self::POOL ) - 1 ) ] : 'fresh-' . ( ++$this->fresh );
		}
		$tree = $this->subtree( $id );
		wp_update_post( $update );
		$this->actors[] = $id;
		$this->saved( $id, $from, $tree );
		return sprintf( '%s %s %s under %s%s: %s', $rename ? 'move and rename' : 'move', $this->made[ $id ], $from, 0 === $parent ? 'the top level' : $this->made[ $parent ], $rename ? ' to ' . $update['post_name'] : '', $this->path( $id ) );
	}

	/**
	 * Creates a page under a published page.
	 *
	 * @return string|null Description of the step, or null when it isn't possible.
	 */
	private function create(): ?string {
		$live = $this->live();
		if ( [] === $live ) {
			return null;
		}
		$parent = $this->pick( $live );
		$slug   = self::POOL[ mt_rand( 0, count( self::POOL ) - 1 ) ];
		$id     = $this->make( 'New' . ( count( $this->made ) + 1 ), $slug, $parent );
		return sprintf( 'create %s under %s: %s', $this->made[ $id ], $this->made[ $parent ], $this->path( $id ) );
	}

	/**
	 * Renames a published doc.
	 *
	 * @return string|null Description of the step, or null when it isn't possible.
	 */
	private function rename_doc(): ?string {
		$live = array_values( array_filter( array_keys( $this->docs ), static fn( int $id ): bool => 'publish' === get_post_status( $id ) ) );
		if ( [] === $live ) {
			return null;
		}
		$id   = $this->pick( $live );
		$from = $this->path( $id );
		$slug = mt_rand( 0, 1 ) ? self::POOL[ mt_rand( 0, count( self::POOL ) - 1 ) ] : 'fresh-' . ( ++$this->fresh );
		wp_update_post(
			[
				'ID'        => $id,
				'post_name' => $slug,
			]
		);
		return sprintf( 'rename %s %s to %s: %s', $this->docs[ $id ], $from, $slug, $this->path( $id ) );
	}

	/**
	 * Changes a published doc to a draft, or publishes a draft doc.
	 *
	 * @return string|null Description of the step, or null when there are no docs.
	 */
	private function toggle_doc(): ?string {
		if ( [] === $this->docs ) {
			return null;
		}
		$id     = $this->pick( array_keys( $this->docs ) );
		$status = 'publish' === get_post_status( $id ) ? 'draft' : 'publish';
		wp_update_post(
			[
				'ID'          => $id,
				'post_status' => $status,
			]
		);
		return sprintf( 'make %s %s %s', $this->docs[ $id ], $status, $this->path( $id ) );
	}

	/**
	 * Trashes a published page.
	 *
	 * @return string|null Description of the step, or null when it isn't possible.
	 */
	private function trash(): ?string {
		$live = $this->live();
		if ( [] === $live ) {
			return null;
		}
		$id   = $this->pick( $live );
		$from = $this->path( $id );
		$this->trashing( [ $id ] );
		wp_trash_post( $id );
		return sprintf( 'trash %s %s', $this->made[ $id ], $from );
	}

	/**
	 * Trashes a page and one of its subpages in one bulk action, in random order.
	 *
	 * @return string|null Description of the step, or null when it isn't possible.
	 */
	private function bulk_trash(): ?string {
		$parents = array_values( array_filter( $this->live(), fn( int $id ): bool => [] !== $this->children( $id ) ) );
		if ( [] === $parents ) {
			return null;
		}
		$parent = $this->pick( $parents );
		$child  = $this->pick( $this->children( $parent ) );
		$ids    = mt_rand( 0, 1 ) ? [ $child, $parent ] : [ $parent, $child ];
		$line   = sprintf( 'bulk trash %s %s', $this->made[ $ids[0] ], $this->made[ $ids[1] ] );

		$this->trashing( $ids );
		$this->start_core_bulk( 'trash', $ids );
		foreach ( $ids as $id ) {
			wp_trash_post( $id );
			// Subpages have a URL in between.
			$this->remember();
		}
		$this->end_core_bulk();
		return $line;
	}

	/**
	 * Restores a page from the Trash.
	 *
	 * @return string|null Description of the step, or null when it isn't possible.
	 */
	private function restore(): ?string {
		$trashed = $this->in_trash();
		if ( [] === $trashed ) {
			return null;
		}
		$id     = $this->pick( $trashed );
		$before = [];
		foreach ( $this->live() as $page ) {
			$before[ $page ] = [ $this->path( $page ), (int) get_post( $page )->post_parent ];
		}
		wp_untrash_post( $id );
		$this->moved_back( $before, $id );
		$this->actors[] = $id;
		return sprintf( 'restore %s: %s', $this->made[ $id ], $this->path( $id ) );
	}

	/**
	 * Updates the last page of each path after a restore. A page that moved back
	 * under the restored page doesn't keep the path that it had in between.
	 *
	 * @param array<int,array{0:string,1:int}> $before   Path and parent of each published page before the restore.
	 * @param int                              $restored ID of the restored page.
	 */
	private function moved_back( array $before, int $restored ): void {
		foreach ( $before as $page => [ $path, $parent ] ) {
			$back = $restored !== $parent && (int) get_post( $page )->post_parent === $restored;
			if ( $back && ( $this->last[ $path ][0] ?? 0 ) === $page ) {
				$this->last[ $path ][1] = false;
			}
		}
	}

	/**
	 * Permanently deletes a page from the Trash.
	 *
	 * @return string|null Description of the step, or null when it isn't possible.
	 */
	private function delete(): ?string {
		$trashed = $this->in_trash();
		if ( [] === $trashed ) {
			return null;
		}
		$id = $this->pick( $trashed );
		wp_delete_post( $id, true );
		return sprintf( 'delete %s', $this->made[ $id ] );
	}

	/**
	 * Changes a published page to a draft or a private page.
	 *
	 * @return string|null Description of the step, or null when it isn't possible.
	 */
	private function unpublish(): ?string {
		$live = $this->live();
		if ( [] === $live ) {
			return null;
		}
		$id     = $this->pick( $live );
		$status = mt_rand( 0, 1 ) ? 'draft' : 'private';
		wp_update_post(
			[
				'ID'          => $id,
				'post_status' => $status,
			]
		);
		return sprintf( 'make %s %s %s', $this->made[ $id ], $status, $this->path( $id ) );
	}

	/**
	 * Publishes a draft or private page.
	 *
	 * @return string|null Description of the step, or null when it isn't possible.
	 */
	private function republish(): ?string {
		$hidden = array_values( array_filter( array_keys( $this->made ), static fn( int $id ): bool => in_array( get_post_status( $id ), [ 'draft', 'private' ], true ) ) );
		if ( [] === $hidden ) {
			return null;
		}
		$id = $this->pick( $hidden );
		wp_update_post(
			[
				'ID'          => $id,
				'post_status' => 'publish',
			]
		);
		$this->actors[] = $id;
		return sprintf( 'publish %s: %s', $this->made[ $id ], $this->path( $id ) );
	}

	/**
	 * Adds a draft with the same path as a published page.
	 *
	 * @return string|null Description of the step, or null when it isn't possible.
	 */
	private function twin(): ?string {
		$live = $this->live();
		if ( [] === $live ) {
			return null;
		}
		$of                = $this->pick( $live );
		$post              = get_post( $of );
		$id                = $this->page( (string) $post->post_name, (int) $post->post_parent, 'draft' );
		$this->made[ $id ] = 'Draft' . ( count( $this->made ) + 1 ) . '#' . $id;
		return sprintf( 'draft %s at %s, beside %s', $this->made[ $id ], $this->path( $id ), $this->made[ $of ] );
	}

	/**
	 * Publishes a blog post, with the old path of a page as its slug when there is
	 * one.
	 *
	 * @return string|null Description of the step.
	 */
	private function blog_post(): ?string {
		$slug           = $this->old_segment( 1 );
		$id             = self::factory()->post->create(
			[
				'post_type'   => 'post',
				'post_name'   => $slug,
				'post_status' => 'publish',
			]
		);
		$this->others[] = sprintf( 'post #%d /%s/', $id, get_post( $id )->post_name );
		return sprintf( 'blog post #%d %s', $id, get_post( $id )->post_name );
	}

	/**
	 * Attaches a file to a page, with the last segment of an old path as its slug
	 * when there is one.
	 *
	 * @return string|null Description of the step.
	 */
	private function attachment(): ?string {
		$live           = $this->live();
		$parent         = [] !== $live ? $this->pick( $live ) : 0;
		$slug           = $this->old_segment( 2 );
		$id             = self::factory()->attachment->create(
			[
				'post_name'      => $slug,
				'post_title'     => $slug,
				'post_parent'    => $parent,
				'post_mime_type' => 'image/jpeg',
				'file'           => $slug . '.jpg',
			]
		);
		$this->others[] = sprintf( 'attachment #%d %s under %s', $id, get_post( $id )->post_name, $this->label( $parent ) );
		return sprintf( 'attachment #%d %s under %s', $id, get_post( $id )->post_name, $this->label( $parent ) );
	}

	/**
	 * Returns the last segment of an old path with the given number of segments, or
	 * a random slug.
	 *
	 * @param int $length Number of segments.
	 * @return string
	 */
	private function old_segment( int $length ): string {
		$olds = [];
		foreach ( $this->history as $id => $paths ) {
			foreach ( $paths as $path ) {
				if ( substr_count( $path, '/' ) + 1 === $length && $path !== $this->path( $id ) ) {
					$olds[] = (string) substr( (string) strrchr( '/' . $path, '/' ), 1 );
				}
			}
		}
		$olds = array_values( array_unique( $olds ) );
		return [] !== $olds && mt_rand( 0, 3 ) > 0 ? $olds[ mt_rand( 0, count( $olds ) - 1 ) ] : self::POOL[ mt_rand( 0, count( self::POOL ) - 1 ) ];
	}

	/**
	 * Returns a page and its published subpages, keyed by path.
	 *
	 * @param int $root Page ID.
	 * @return array<string,int> Page IDs by path.
	 */
	private function subtree( int $root ): array {
		$out = [];
		foreach ( array_keys( $this->made ) as $id ) {
			$post = get_post( $id );
			if ( $post instanceof WP_Post && 'publish' === $post->post_status && ( $id === $root || in_array( $root, array_map( 'intval', get_post_ancestors( $post ) ), true ) ) ) {
				$out[ Paths::uri( $post ) ] = $id;
			}
		}
		return $out;
	}

	/**
	 * Stores the save when it changed the page's URL.
	 *
	 * @param int               $id   Page ID.
	 * @param string            $from Path before the save.
	 * @param array<string,int> $tree Subtree, keyed by the paths before the save.
	 */
	private function saved( int $id, string $from, array $tree ): void {
		if ( $this->path( $id ) !== $from ) {
			$this->saved = [
				'id'     => $id,
				'before' => $tree,
			];
		}
	}

	/**
	 * Stores the pages of a trash before it runs.
	 *
	 * @param int[] $roots IDs of the pages to trash.
	 */
	private function trashing( array $roots ): void {
		$before = [];
		foreach ( $roots as $root ) {
			$before += $this->subtree( $root );
		}
		$this->trashed = array_filter( $before, static fn( int $id ): bool => ! in_array( $id, $roots, true ) );
	}

	/**
	 * Checks the list of the administrator's latest change.
	 *
	 * @return string[] Failures.
	 */
	private function check_change(): array {
		$saved         = $this->saved;
		$trashed       = $this->trashed;
		$this->saved   = null;
		$this->trashed = null;
		$change        = $this->changes->latest( $this->admin );
		if ( null !== $saved && ( null === $change || 'save' !== $change['action'] || ! isset( $change['roots'][ $saved['id'] ] ) ) ) {
			return [ sprintf( 'B: step %d saved %s and recorded no change', $this->step, $this->made[ $saved['id'] ] ) ];
		}
		if ( null === $change || isset( $this->checked[ (string) $change['id'] ] ) ) {
			return [];
		}
		$this->checked[ (string) $change['id'] ] = true;
		if ( 'page' === $change['post_type'] ) {
			$this->seen[ (string) $change['id'] ] = $change;
		} else {
			$this->seen_docs[ (string) $change['id'] ] = $change;
		}

		$name      = sprintf( 'the %s of step %d', $change['action'], $this->step );
		$collected = $this->pairs->collect_change( $change );
		$this->tally( $change['action'] . ' changes' );
		$this->tally( $change['action'] . ' pairs', count( $collected['pairs'] ) );
		$out = array_merge( $this->check_pairs( [ $name => $collected ] ), $this->check_rows( $name, $change, $collected ) );
		if ( null !== $saved ) {
			$out = array_merge( $out, $this->check_complete( 'save', $name, $collected, $saved['before'] ) );
		}
		if ( null !== $trashed && 'trash' === $change['action'] ) {
			$out = array_merge( $out, $this->check_complete( 'trash', $name, $collected, $trashed ) );
		}
		return $out;
	}

	/**
	 * Checks that the list has every redirected URL that a save or trash changed.
	 *
	 * @param string              $kind      Either save or trash.
	 * @param string              $name      Name of the list.
	 * @param array<string,mixed> $collected Pairs of the change.
	 * @param array<string,int>   $before    Pages, keyed by the paths before the step.
	 * @return string[] Failures.
	 */
	private function check_complete( string $kind, string $name, array $collected, array $before ): array {
		$code   = 'save' === $kind ? 'B' : 'T';
		$listed = [];
		foreach ( $collected['pairs'] as $pair ) {
			$listed[ $pair['old'] ][ $pair['id'] ] = true;
		}

		$resolver = new Resolver( new Ledger() );
		$out      = [];
		$doubts   = [];
		foreach ( $before as $old => $id ) {
			$old = (string) $old;
			$this->tally( $kind . ' URLs' );
			if ( isset( $listed[ $old ][ $id ] ) ) {
				continue;
			}
			$this->tally( $kind . ' URLs not listed' );
			if ( $this->another_rule_first( $old ) ) {
				continue;
			}
			if ( $this->served( $resolver, $old ) === $id ) {
				$out[] = sprintf( '%s: %s lacks /%s/ -> %s, which the site serves [%s]', $code, $name, $old, $this->label( $id ), $this->describe( $old ) );
				continue;
			}
			// A blog post or an attachment may use the URL. Only a request shows whether it does.
			$there = get_page_by_path( $old, OBJECT, 'page' );
			if ( ! ( $there instanceof WP_Post && is_post_publicly_viewable( $there ) ) && $this->resolved( $resolver, $old ) === $id ) {
				$doubts[ $old ] = $id;
			}
		}
		return array_merge( $out, $this->check_doubts( $code, $name, $doubts ) );
	}

	/**
	 * Returns a failure for each unlisted old URL that the server redirects to its
	 * page.
	 *
	 * @param string            $code   Code of the check, either B or T.
	 * @param string            $name   Name of the list.
	 * @param array<string,int> $doubts Page IDs, keyed by old path.
	 * @return string[]
	 */
	private function check_doubts( string $code, string $name, array $doubts ): array {
		if ( [] === $doubts ) {
			return [];
		}
		$out  = [];
		$user = get_current_user_id();
		wp_set_current_user( 0 );
		$server = new Server( new Resolver( new Ledger() ) );
		foreach ( $doubts as $old => $id ) {
			++self::$requests;
			if ( Paths::relative( (string) get_permalink( $id ) ) === $this->request( $server, (string) $old ) ) {
				$out[] = sprintf( '%s: %s lacks /%s/ -> %s, and a request for it is redirected there [%s]', $code, $name, $old, $this->label( $id ), $this->describe( (string) $old ) );
			}
		}
		wp_set_current_user( $user );
		return $out;
	}

	/**
	 * Adds a custom redirect URL to the record of an old URL.
	 *
	 * @return string|null Description of the step, or null when there is no record.
	 */
	private function override(): ?string {
		$ledger     = new Ledger();
		$candidates = [];
		foreach ( $this->head_paths() as $path ) {
			$holder = $ledger->find( 'page', $path );
			if ( null !== $holder ) {
				$candidates[ $path ] = $holder;
			}
		}
		if ( [] === $candidates ) {
			return null;
		}
		$paths = array_keys( $candidates );
		$path  = (string) $paths[ mt_rand( 0, count( $paths ) - 1 ) ];
		$url   = 'https://elsewhere.test/' . $this->seed . '-' . $this->step . '/';
		if ( true !== ( new Records( $ledger ) )->save( Records::id( (int) $candidates[ $path ], 'page', $path ), $url, null ) ) {
			return null;
		}
		$this->overridden = true;
		return sprintf( 'override /%s/ -> %s', $path, $url );
	}

	/**
	 * Returns the old paths of the root pages.
	 *
	 * @param array<string,mixed>|null $change Change, or null for all checked changes.
	 * @return string[] Sorted paths.
	 */
	private function head_paths( ?array $change = null ): array {
		$out = [];
		foreach ( null !== $change ? [ $change ] : $this->seen as $one ) {
			foreach ( (array) $one['roots'] as $root ) {
				$path = Paths::normalize( (string) ( $root['path'] ?? '' ) );
				if ( '' !== $path ) {
					$out[ $path ] = true;
				}
			}
		}
		$out = array_map( 'strval', array_keys( $out ) );
		sort( $out );
		return $out;
	}

	/**
	 * Checks the lists of all changes after a custom redirect URL was added.
	 *
	 * @return string[] Failures.
	 */
	private function check_heads(): array {
		$out   = [];
		$lists = [];
		foreach ( $this->seen as $id => $change ) {
			$collected = $this->pairs->collect_change( $change );
			if ( $collected['gone'] ) {
				continue;
			}
			$lists[ 'the ' . $change['action'] . ' ' . $id ] = [ $change, $collected ];
		}
		$out = $this->check_pairs( array_map( static fn( array $both ): array => $both[1], $lists ) );

		$user = get_current_user_id();
		wp_set_current_user( 0 );
		$server = new Server( new Resolver( new Ledger() ) );
		foreach ( $lists as $name => [ $change, $collected ] ) {
			$listed = array_column( $collected['pairs'], 'url', 'old' );
			// The list of a trash doesn't include the old URL of a restored root page.
			foreach ( array_diff( $this->head_paths( $change ), $this->restored_paths( $change ) ) as $path ) {
				++self::$requests;
				$got = $this->request( $server, $path );
				$this->tally( 'own old URLs asked after an override' );
				if ( str_starts_with( $got, 'https://elsewhere.test/' ) && ( $listed[ $path ] ?? '' ) !== $got && ! $this->another_rule_first( $path ) ) {
					$out[] = sprintf( 'O: %s lacks /%s/ -> %s, which a request for it gets', $name, $path, $got );
				}
			}
		}
		wp_set_current_user( $user );
		return $out;
	}

	/**
	 * Checks the unresolved rows of all changes at the end of the history.
	 *
	 * @return string[] Failures.
	 */
	private function check_seen_rows(): array {
		$out = [];
		foreach ( $this->seen + $this->seen_docs as $id => $change ) {
			$out = array_merge( $out, $this->check_rows( sprintf( 'the %s %s at the end', $change['action'], $id ), $change, $this->pairs->collect_change( $change ) ) );
		}
		return $out;
	}

	/**
	 * Compares the unresolved rows and the old URLs of the root pages with requests
	 * of a logged-out visitor.
	 *
	 * @param string              $name      Name of the list.
	 * @param array<string,mixed> $change    Change.
	 * @param array<string,mixed> $collected Pairs of the change.
	 * @return string[] Failures.
	 */
	private function check_rows( string $name, array $change, array $collected ): array {
		$user = get_current_user_id();
		wp_set_current_user( 0 );
		$server = new Server( new Resolver( new Ledger() ) );
		$out    = array_merge( $this->check_row_reasons( $server, $name, $collected ), $this->check_heads_accounted( $server, $name, $change, $collected ) );
		wp_set_current_user( $user );
		return $out;
	}

	/**
	 * Checks the reason of each unresolved row with a request for its old URL.
	 *
	 * @param Server              $server    Server.
	 * @param string              $name      Name of the list.
	 * @param array<string,mixed> $collected Pairs of the change.
	 * @return string[] Failures.
	 */
	private function check_row_reasons( Server $server, string $name, array $collected ): array {
		$type = (string) $collected['post_type'];
		$out  = [];
		foreach ( $collected['unresolved'] as $row ) {
			$old = (string) $row['old'];
			++self::$requests;
			$got = $this->request( $server, $old, $status, $type, $is_404 );
			$this->tally( 'rows checked ' . $row['reason'] );
			$line = $this->row_contradiction( (string) $row['reason'], $got, $is_404 );
			if ( '' !== $line && ! ( Pairs::REASON_IN_USE === $row['reason'] && $this->another_rule_first( $old, $type ) ) ) {
				$out[] = sprintf( 'R: %s shows /%s/ as %s, but %s', $name, Rules::request_path( $type, $old ), $row['reason'], $line );
			}
		}
		return $out;
	}

	/**
	 * Returns why a request contradicts the reason of a row, or an empty string.
	 *
	 * @param string $reason One of the REASON_ constants of Pairs.
	 * @param string $got    URL that the request is redirected to, or an empty string.
	 * @param bool   $is_404 Whether the response is a 404.
	 * @return string
	 */
	private function row_contradiction( string $reason, string $got, bool $is_404 ): string {
		if ( '' !== $got ) {
			return 'a request for it is redirected to ' . $got;
		}
		if ( Pairs::REASON_IN_USE === $reason ) {
			return $is_404 ? 'it is a 404 and nothing is redirected' : '';
		}
		return $is_404 ? '' : 'something is shown there';
	}

	/**
	 * Checks that the list has a pair or a row for each redirected old URL of a
	 * root page, unless the list is gone or capped.
	 *
	 * @param Server              $server    Server.
	 * @param string              $name      Name of the list.
	 * @param array<string,mixed> $change    Change.
	 * @param array<string,mixed> $collected Pairs of the change.
	 * @return string[] Failures.
	 */
	private function check_heads_accounted( Server $server, string $name, array $change, array $collected ): array {
		if ( $collected['gone'] || $collected['capped'] ) {
			return [];
		}
		$shown = array_flip( array_merge( array_column( $collected['pairs'], 'old' ), array_column( $collected['unresolved'], 'old' ) ) );
		$out   = [];
		foreach ( (array) $change['roots'] as $root ) {
			$old = Paths::normalize( (string) ( $root['path'] ?? '' ) );
			if ( '' === $old || isset( $shown[ $old ] ) || $this->restored( $change, (int) $root['root'] ) || $this->path( (int) $root['root'] ) === $old ) {
				continue;
			}
			++self::$requests;
			$got = $this->request( $server, $old, $status, (string) $collected['post_type'] );
			$this->tally( 'own old URLs accounted for' );
			if ( '' !== $got ) {
				$out[] = sprintf( 'H: %s neither lists nor shows /%s/, which a request is redirected to %s for', $name, Rules::request_path( (string) $collected['post_type'], $old ), $got );
			}
		}
		return $out;
	}

	/**
	 * Checks whether the URL of a path matches a rewrite rule that is not for
	 * pages, such as the rule for the docs. The lists leave out these URLs.
	 *
	 * @param string $path Normalized path without the rewrite prefix.
	 * @param string $type Post type.
	 * @return bool
	 */
	private function another_rule_first( string $path, string $type = 'page' ): bool {
		[ $page, $kind ] = Rules::route( $type, $path );
		$other           = ! $page && Rules::KIND_OTHER === $kind;
		if ( $other ) {
			$this->tally( 'another rule answers first' );
		}
		return $other;
	}

	/**
	 * Returns the old paths of the root pages that were restored from the Trash.
	 *
	 * @param array<string,mixed> $change Change.
	 * @return string[] Normalized paths.
	 */
	private function restored_paths( array $change ): array {
		$out = [];
		foreach ( (array) $change['roots'] as $root ) {
			if ( $this->restored( $change, (int) $root['root'] ) ) {
				$out[] = Paths::normalize( (string) ( $root['path'] ?? '' ) );
			}
		}
		return $out;
	}

	/**
	 * Checks whether a trashed root page was restored.
	 *
	 * @param array<string,mixed> $change Change.
	 * @param int                 $root   Root page ID.
	 * @return bool
	 */
	private function restored( array $change, int $root ): bool {
		return 'trash' === $change['action'] && 'trash' !== get_post_status( $root );
	}

	/**
	 * Adds to a count.
	 *
	 * @param string $key Name of the count.
	 * @param int    $by  Number to add.
	 */
	private function tally( string $key, int $by = 1 ): void {
		self::$tally[ $key ] = ( self::$tally[ $key ] ?? 0 ) + $by;
	}

	/**
	 * Checks the list of the latest change at the end of the history.
	 *
	 * @return string[]
	 */
	private function violations(): array {
		$lists = $this->lists();
		$out   = $this->check_pairs( $lists );
		if ( [] === $lists ) {
			return $out;
		}
		$change   = $this->changes->latest( $this->admin );
		$expected = $this->deleted_for_good( $change );
		if ( $expected ) {
			$this->tally( 'gone ' . $change['action'] . ' changes at the end' );
		}
		if ( $expected !== $lists['the latest change']['gone'] ) {
			$out[] = sprintf( 'G: the latest change, a %s, is %s', $change['action'], $expected ? 'not gone, though a page it lists redirects for was deleted for good' : 'gone, though no page it lists redirects for was deleted for good' );
		}
		return $out;
	}

	/**
	 * Checks whether a page with listed redirects was permanently deleted.
	 *
	 * @param array<string,mixed> $change Change from Change_Log.
	 * @return bool
	 */
	private function deleted_for_good( array $change ): bool {
		foreach ( $change['roots'] as $root ) {
			$lists = 'save' === $change['action'] || ( 'trash' === $change['action'] && Settings::POLICY_REPARENT === $root['policy'] && '' !== $root['path'] && $root['counts']['moved'] > 0 );
			if ( $lists && false === get_post_status( (int) $root['root'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Returns a failure for each listed pair that the server doesn't redirect with
	 * the same target and status code.
	 *
	 * @param array<string,array<string,mixed>> $lists Pairs, keyed by the name of the list.
	 * @return string[]
	 */
	private function check_pairs( array $lists ): array {
		$out                            = [];
		[ $asked, $asked_urls, $codes ] = $this->asked( $lists, $out );
		if ( [] === $asked && [] === $asked_urls ) {
			return $out;
		}

		// Requests reset the query variables and flush the object cache, so they run last.
		$user = get_current_user_id();
		wp_set_current_user( 0 );
		$server = new Server( new Resolver( new Ledger() ) );
		$out    = array_merge( $out, $this->check_url_pairs( $server, $asked_urls ), $this->check_page_pairs( $server, $asked, $codes ) );
		wp_set_current_user( $user );

		return $out;
	}

	/**
	 * Returns the pairs to request, after checking them with the resolver.
	 *
	 * @param array<string,array<string,mixed>> $lists Pairs, keyed by the name of the list.
	 * @param string[]                          $out   Failures, updated by reference.
	 * @return array{0:array<string,array<int,string>>,1:array<string,array<string,string>>,2:array<string,array<int,int>>} Pages by old path, URLs by old path, and the status codes of the CSV file.
	 */
	private function asked( array $lists, array &$out ): array {
		$resolver   = new Resolver( new Ledger() );
		$asked      = [];
		$asked_urls = [];
		$codes      = [];
		foreach ( $lists as $name => $collected ) {
			$type = (string) $collected['post_type'];
			foreach ( $collected['pairs'] as $pair ) {
				// Path of the request, including the rewrite prefix.
				$old = Rules::request_path( $type, (string) $pair['old'] );
				if ( '' !== ( $pair['url'] ?? '' ) ) {
					$asked_urls[ $old ][ $pair['url'] ] = $name;
					continue;
				}
				// The resolver is checked only for pages.
				$served = 'page' === $type ? $this->served( $resolver, $old ) : $pair['id'];
				if ( $served !== $pair['id'] ) {
					$out[] = sprintf( 'A: %s lists /%s/ -> %s, the site serves %s [%s]', $name, $old, $this->label( $pair['id'] ), $this->label( $served ), $this->describe( $old ) );
				}
				$asked[ $old ][ $pair['id'] ] = $name;
				$codes[ $old ][ $pair['id'] ] = ! empty( $pair['temporary'] ) ? 302 : 301;
			}
		}
		return [ $asked, $asked_urls, $codes ];
	}

	/**
	 * Checks the pairs with a custom redirect URL.
	 *
	 * @param Server                              $server     Server.
	 * @param array<string,array<string,string>> $asked_urls Names of the lists, keyed by old path and URL.
	 * @return string[]
	 */
	private function check_url_pairs( Server $server, array $asked_urls ): array {
		$out = [];
		foreach ( $asked_urls as $old => $urls ) {
			$got = $this->request( $server, (string) $old );
			foreach ( $urls as $url => $name ) {
				++self::$requests;
				if ( $url !== $got ) {
					$out[] = sprintf( 'A: %s lists /%s/ -> %s, a request for it gets %s', $name, $old, $url, '' !== $got ? $got : 'no redirect' );
				}
				$this->tally( 'URL pairs served' );
			}
		}
		return $out;
	}

	/**
	 * Checks the pairs with a page as their target.
	 *
	 * @param Server                           $server Server.
	 * @param array<string,array<int,string>> $asked  Names of the lists, keyed by old path and page ID.
	 * @param array<string,array<int,int>>    $codes  Status codes of the CSV file, keyed by old path and page ID.
	 * @return string[]
	 */
	private function check_page_pairs( Server $server, array $asked, array $codes ): array {
		$out = [];
		foreach ( $asked as $old => $ids ) {
			$got = $this->request( $server, (string) $old, $status );
			foreach ( $ids as $id => $name ) {
				++self::$requests;
				if ( Paths::relative( (string) get_permalink( $id ) ) !== $got ) {
					$out[] = sprintf( 'A: %s lists /%s/ -> %s, a request for it gets %s', $name, $old, $this->label( $id ), '' !== $got ? $got : 'no redirect' );
				} elseif ( $codes[ $old ][ $id ] !== $status ) {
					$out[] = sprintf( 'C: %s lists /%s/ -> %s as a %d, a request for it gets a %d [%s]', $name, $old, $this->label( $id ), $codes[ $old ][ $id ], $status, $this->describe( (string) $old ) );
				}
				$this->tally( 302 === $status ? 'pairs served 302' : 'pairs served 301' );
			}
		}
		return $out;
	}

	/**
	 * Compares the list of all redirects with requests of a logged-out visitor: for
	 * each listed old URL, and for every other path that a page has had.
	 *
	 * @return string[] Failures.
	 */
	private function check_all_pairs(): array {
		$listed = [];
		foreach ( ( new All_Pairs() )->batches() as $pairs ) {
			$listed = array_merge( $listed, array_column( $pairs, null, 'old' ) );
		}
		$had  = $this->had();
		$live = [ ...$this->live(), ...array_keys( $this->docs ) ];
		$user = get_current_user_id();
		wp_set_current_user( 0 );
		$server = new Server( new Resolver( new Ledger() ) );
		$out    = [];
		foreach ( $listed as $pair ) {
			$out[] = $this->wrong_line( $server, $pair );
			$out[] = $this->invented_line( $pair, $had );
		}
		foreach ( $this->history + $this->doc_history as $id => $paths ) {
			$type = isset( $this->docs[ $id ] ) ? self::DOCS : 'page';
			foreach ( array_unique( $paths ) as $path ) {
				if ( ! isset( $listed[ Paths::relative( Paths::url( $type, $path ) ) ] ) ) {
					$out[] = $this->missing_line( $server, $path, $type, in_array( $id, $live, true ) );
				}
			}
		}
		wp_set_current_user( $user );
		return array_values( array_filter( $out ) );
	}

	/**
	 * Returns all URLs that a page or doc has had.
	 *
	 * @return array<string,true> URLs as keys.
	 */
	private function had(): array {
		$had = [];
		foreach ( $this->history + $this->doc_history as $id => $paths ) {
			foreach ( $paths as $path ) {
				$had[ Paths::relative( Paths::url( isset( $this->docs[ $id ] ) ? self::DOCS : 'page', $path ) ) ] = true;
			}
		}
		return $had;
	}

	/**
	 * Compares a listed redirect with the server's answer.
	 *
	 * @param Server                                       $server Server.
	 * @param array{old:string,new:string,temporary:bool} $pair   Redirect.
	 * @return string Failure, or an empty string.
	 */
	private function wrong_line( Server $server, array $pair ): string {
		++self::$requests;
		$got  = $this->request( $server, $pair['old'], $status );
		$code = $pair['temporary'] ? 302 : 301;
		$this->tally( 'lines of all redirects' );
		return $pair['new'] === $got && $code === $status ? '' : sprintf( 'L: the list of all redirects has %s -> %s as a %d, a request for it gets %s as a %d', $pair['old'], $pair['new'], $code, '' !== $got ? $got : 'no redirect', $status );
	}

	/**
	 * Checks that the server doesn't redirect a former path that isn't listed, except
	 * the path of a trashed or deleted page, and one for which unlinked() has a reason.
	 *
	 * @param Server $server Server.
	 * @param string $path   Normalized path.
	 * @param string $type   Post type of the path.
	 * @param bool   $live   Whether the page is published.
	 * @return string Failure, or an empty string.
	 */
	private function missing_line( Server $server, string $path, string $type, bool $live ): string {
		++self::$requests;
		$got = $this->request( $server, $path, $status, $type );
		$how = '' !== $got ? $this->describe( $path ) : '';
		if ( '' === $got ) {
			$this->tally( 'former URLs without a redirect' );
			return '';
		}
		$reason = $live ? $this->unlinked( $path ) : 'of pages that are gone';
		if ( '' !== $reason ) {
			$this->tally( 'missing URLs ' . $reason );
			return '';
		}
		return sprintf( 'M: the list of all redirects lacks /%s/, a request for it gets %s [%s]', $path, $got, $how );
	}

	/**
	 * Returns why the plugin can't know that a page above was at the start of a path:
	 * the page is deleted, or a page above that one changed its URL.
	 *
	 * @param string $path Normalized path.
	 * @return string Reason, or an empty string.
	 */
	private function unlinked( string $path ): string {
		foreach ( $this->history as $id => $paths ) {
			if ( [] === array_filter( $paths, static fn( string $one ): bool => str_starts_with( $path, $one . '/' ) ) ) {
				continue;
			}
			if ( null === get_post( $id ) ) {
				return 'below a deleted page';
			}
			$known = array_column( Former_Paths::of( [ $id ] ), 'path' );
			if ( [] !== array_diff( $paths, $known, [ Paths::untrashed_uri( get_post( $id ) ) ] ) ) {
				return 'below a page whose URL another page changed';
			}
		}
		return '';
	}

	/**
	 * Checks that a page has had a listed old URL. A subpage that was added after the
	 * page above it left the URL counts too, because no date is recorded, and so does
	 * a page that was a draft at that URL.
	 *
	 * @param array{old:string,new:string,temporary:bool} $pair Redirect.
	 * @param array<string,true>                           $had  Old URLs that a page has had, as keys.
	 * @return string Failure, or an empty string.
	 */
	private function invented_line( array $pair, array $had ): string {
		if ( isset( $had[ $pair['old'] ] ) ) {
			return '';
		}
		foreach ( array_keys( $this->made + $this->docs ) as $id ) {
			// The docs' URLs start with the rewrite prefix.
			$old = substr( trim( $pair['old'], '/' ), isset( $this->docs[ $id ] ) ? strlen( 'studio/' ) : 0 );
			foreach ( [ $id, ...get_post_ancestors( $id ) ] as $above ) {
				$below = substr( $this->path( $id ), strlen( $this->path( $above ) ) );
				if ( str_ends_with( $old, $below ) && $this->was_at( $above, substr( $old, 0, strlen( $old ) - strlen( $below ) ) ) ) {
					$this->tally( 'lines of subpages added later, or of drafts' );
					return '';
				}
			}
		}
		return sprintf( 'N: the list of all redirects has %s -> %s, but no page had that URL', $pair['old'], $pair['new'] );
	}

	/**
	 * Checks whether a page has had a path, also as a draft, or one that differs only
	 * in the paths of a page above it.
	 *
	 * @param int    $id     Page ID.
	 * @param string $path   Normalized path.
	 * @param int    $rounds Number of pages above that may differ.
	 * @return bool
	 */
	private function was_at( int $id, string $path, int $rounds = 3 ): bool {
		if ( in_array( $path, [ ...$this->history[ $id ] ?? $this->doc_history[ $id ] ?? [], ...$this->hidden[ $id ] ?? [] ], true ) ) {
			return true;
		}
		foreach ( $rounds > 0 ? $this->swapped( $path ) : [] as $other ) {
			if ( $this->was_at( $id, $other, $rounds - 1 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Replaces the start of a path, where it is a path of a page, by each other path
	 * of that page.
	 *
	 * @param string $path Normalized path.
	 * @return string[]
	 */
	private function swapped( string $path ): array {
		$out = [];
		foreach ( $this->history + $this->doc_history + $this->hidden as $page => $paths ) {
			$paths = array_unique( [ ...$paths, ...$this->hidden[ $page ] ?? [] ] );
			foreach ( $paths as $one ) {
				foreach ( str_starts_with( $path, $one . '/' ) ? array_diff( $paths, [ $one ] ) : [] as $other ) {
					$out[] = $other . substr( $path, strlen( $one ) );
				}
			}
		}
		return $out;
	}

	/**
	 * Requests a path as a logged-out visitor and returns the redirect target.
	 *
	 * @param Server    $server Server.
	 * @param string    $path   Normalized path.
	 * @param int|null  $status Set to the status code of the redirect, or 0.
	 * @param string    $type   Post type of the path.
	 * @param bool|null $is_404 Set to whether the response is a 404.
	 * @return string Path on this site, URL on another site, or an empty string.
	 */
	private function request( Server $server, string $path, ?int &$status = null, string $type = 'page', ?bool &$is_404 = null ): string {
		$this->go_to( Paths::url( $type, $path ) );
		$is_404 = is_404();
		$target = $server->target_for_current_request();
		$status = null === $target ? 0 : (int) $target['status'];
		if ( null === $target ) {
			return '';
		}
		// Keep URLs on other sites absolute.
		return str_starts_with( $target['url'], home_url( '/' ) ) ? Paths::relative( $target['url'] ) : $target['url'];
	}

	/**
	 * Returns the steps of the resolver for a path.
	 *
	 * @param string $path Normalized path.
	 * @return array<int,array{0:string,1:int,2:string}> Matched prefix, ID of the page with the record (0 for the root list), and the resulting path.
	 */
	private function rounds( string $path ): array {
		$trace     = [];
		$temporary = false;
		Rules::resolve( new Live_View( new Ledger() ), 'page', $path, $temporary, $trace );
		return $trace;
	}

	/**
	 * Describes the steps of the resolver for a path.
	 *
	 * @param string $path Normalized path.
	 * @return string
	 */
	private function describe( string $path ): string {
		return implode(
			' ; ',
			array_map( fn( array $round ): string => sprintf( '%s via %s to %s', $round[0], 0 === $round[1] ? 'the root list' : $this->label( $round[1] ), $round[2] ), $this->rounds( $path ) )
		);
	}

	/**
	 * Returns the list of the administrator's latest change.
	 *
	 * @return array<string,array<string,mixed>> Pairs, keyed by the name of the list.
	 */
	private function lists(): array {
		$change = $this->changes->latest( $this->admin );
		return null === $change ? [] : [ 'the latest change' => $this->pairs->collect_change( $change ) ];
	}

	/**
	 * Returns the ID of the page that a path redirects to, or 0. Only a 404 is
	 * redirected.
	 *
	 * @param Resolver $resolver Resolver.
	 * @param string   $path     Normalized path.
	 * @return int Page ID, or 0.
	 */
	private function served( Resolver $resolver, string $path ): int {
		if ( ! Live_Model::is_404( $path ) ) {
			return 0;
		}
		return $this->resolved( $resolver, $path );
	}

	/**
	 * Returns the ID of the page that the resolver finds for a path, even when the
	 * path isn't a 404.
	 *
	 * @param Resolver $resolver Resolver.
	 * @param string   $path     Normalized path.
	 * @return int Page ID, or 0.
	 */
	private function resolved( Resolver $resolver, string $path ): int {
		$target = $resolver->resolve( 'page', $path );
		return $target instanceof WP_Post ? (int) $target->ID : 0;
	}

	/**
	 * Creates a published page.
	 *
	 * @param string $label     Label for the failure message.
	 * @param string $slug      Slug.
	 * @param int    $parent_id Parent page ID.
	 * @return int Page ID.
	 */
	private function make( string $label, string $slug, int $parent_id = 0 ): int {
		$id                = $this->page( $slug, $parent_id );
		$this->made[ $id ] = $label . '#' . $id;
		$this->actors[]    = $id;
		return $id;
	}

	/**
	 * Creates a published doc.
	 *
	 * @param string $label     Label for the failure message.
	 * @param string $slug      Slug.
	 * @param int    $parent_id Parent doc ID.
	 * @return int Doc ID.
	 */
	private function doc( string $label, string $slug, int $parent_id = 0 ): int {
		$id                = self::factory()->post->create(
			[
				'post_type'   => self::DOCS,
				'post_name'   => $slug,
				'post_title'  => $label,
				'post_parent' => $parent_id,
				'post_status' => 'publish',
			]
		);
		$this->docs[ $id ] = $label . '#' . $id;
		return $id;
	}

	/**
	 * Adds the current path of each published page to its history.
	 */
	private function remember(): void {
		foreach ( $this->live() as $id ) {
			$path = $this->path( $id );
			$seen = $this->history[ $id ] ?? [];
			if ( end( $seen ) !== $path ) {
				$this->history[ $id ][] = $path;
			}
			if ( ! isset( $this->last[ $path ] ) || $this->last[ $path ][0] !== $id || in_array( $id, $this->actors, true ) ) {
				$this->last[ $path ] = [ $id, in_array( $id, $this->actors, true ) ];
			}
		}
		foreach ( array_diff( array_keys( $this->made ), $this->live() ) as $id ) {
			$this->hidden[ $id ][] = $this->path( $id );
		}
		foreach ( array_keys( $this->docs ) as $id ) {
			if ( 'publish' === get_post_status( $id ) ) {
				$this->doc_history[ $id ][] = $this->path( $id );
			}
		}
		$this->actors = [];
	}

	/**
	 * Checks that no other post has a record for a path that a page has taken.
	 *
	 * @param int[] $actors Pages that the step saved, created, published or restored.
	 * @return string[] Failures.
	 */
	private function check_taken( array $actors ): array {
		global $wpdb;

		$live  = $this->live();
		$roots = get_option( Root_List::OPTION, [] );
		$roots = is_array( $roots ) ? (array) ( $roots['page'] ?? [] ) : [];
		$out   = [];
		foreach ( array_unique( $actors ) as $id ) {
			if ( ! in_array( $id, $live, true ) ) {
				continue;
			}
			$path = $this->path( $id );
			$this->tally( 'taken URLs checked at once' );
			$others = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND pm.post_id <> %d AND p.post_status <> 'trash'", Ledger::key( 'page', $path ), $id ) ) );
			foreach ( $others as $other ) {
				$out[] = sprintf( 'L: step %d: %s took /%s/, and %s still holds it', $this->step, $this->label( $id ), $path, $this->label( $other ) );
			}
			if ( in_array( $path, $roots, true ) ) {
				$out[] = sprintf( 'L: step %d: %s took /%s/, and the root list still holds it', $this->step, $this->label( $id ), $path );
			}
		}
		return $out;
	}

	/**
	 * Checks that a path leads to the page that last used it.
	 *
	 * @return string[] Failures.
	 */
	private function check_last_holders(): array {
		$ledger = new Ledger();
		$live   = $this->live();
		$out    = [];
		foreach ( $this->last as $path => [ $holder, $own ] ) {
			$path = (string) $path;
			if ( ! $own || ! in_array( $holder, $live, true ) || $this->path( $holder ) === $path ) {
				continue;
			}
			$this->tally( 'taken URLs checked' );
			$found = (int) $ledger->find( 'page', $path );
			if ( $found > 0 && $holder !== $found ) {
				$out[] = sprintf( 'L: step %d: /%s/ last showed %s, which took it itself, and the ledger gives it to %s [%s]', $this->step, $path, $this->label( $holder ), $this->label( $found ), $this->describe( $path ) );
			}
		}
		return $out;
	}

	/**
	 * Returns the IDs of the published pages.
	 *
	 * @return int[]
	 */
	private function live(): array {
		return array_values(
			array_filter(
				array_keys( $this->made ),
				fn( int $id ): bool => 'publish' === get_post_status( $id ) && ! Paths::has_trashed_segment( $this->path( $id ) )
			)
		);
	}

	/**
	 * Returns the IDs of the pages in the Trash.
	 *
	 * @return int[]
	 */
	private function in_trash(): array {
		return array_values( array_filter( array_keys( $this->made ), static fn( int $id ): bool => 'trash' === get_post_status( $id ) ) );
	}

	/**
	 * Returns the IDs of the published subpages of a page.
	 *
	 * @param int $parent_id Page ID.
	 * @return int[]
	 */
	private function children( int $parent_id ): array {
		return array_values( array_filter( $this->live(), static fn( int $id ): bool => (int) get_post( $id )->post_parent === $parent_id ) );
	}

	/**
	 * Returns a random ID.
	 *
	 * @param int[] $ids IDs.
	 * @return int
	 */
	private function pick( array $ids ): int {
		return $ids[ mt_rand( 0, count( $ids ) - 1 ) ];
	}

	/**
	 * Returns the current path of a page.
	 *
	 * @param int $id Page ID.
	 * @return string
	 */
	private function path( int $id ): string {
		$post = get_post( $id );
		return $post instanceof WP_Post ? Paths::uri( $post ) : '';
	}

	/**
	 * Returns the label of a page. The method isn't called name(), because
	 * WP_UnitTestCase uses that name for the test's name.
	 *
	 * @param int $id Page ID, or 0 for none.
	 * @return string
	 */
	private function label( int $id ): string {
		return 0 === $id ? 'nothing' : ( $this->made[ $id ] ?? $this->docs[ $id ] ?? '#' . $id );
	}

	/**
	 * Describes the history and the final state for a failure message.
	 *
	 * @param int $seed Seed.
	 * @return string
	 */
	private function story( int $seed ): string {
		$ledger = new Ledger();
		$lines  = [ 'seed ' . $seed . ':' ];
		foreach ( $this->steps as $i => $step ) {
			$lines[] = sprintf( '  %d. %s', $i + 1, $step );
		}
		$lines[] = 'state:';
		foreach ( $this->made as $id => $label ) {
			$status  = (string) get_post_status( $id );
			$lines[] = sprintf(
				'  %s %s /%s/ history [%s] ledger [%s]',
				$label,
				'' !== $status ? $status : 'deleted',
				$this->path( $id ),
				implode( ', ', $this->history[ $id ] ?? [] ),
				implode( ', ', $ledger->paths_for( $id ) )
			);
		}
		foreach ( $this->others as $other ) {
			$lines[] = '  ' . $other;
		}
		$roots   = get_option( Root_List::OPTION, [] );
		$lines[] = '  root list [' . implode( ', ', (array) ( $roots['page'] ?? [] ) ) . ']';
		$lines[] = 'lists:';
		foreach ( $this->lists() as $name => $collected ) {
			$lines[] = sprintf(
				'  %s: %s | unresolved %s',
				$name,
				implode( ', ', array_map( fn( array $pair ): string => $pair['old'] . ' > ' . $this->label( $pair['id'] ), $collected['pairs'] ) ),
				implode( ', ', array_map( static fn( array $row ): string => $row['old'] . ' (' . $row['reason'] . ')', $collected['unresolved'] ) )
			);
		}
		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * Returns the plugin's registered handler.
	 *
	 * @return Trash_Handler
	 */
	private function handler(): Trash_Handler {
		$handler = Harness::handler();
		if ( null === $handler ) {
			$this->fail( 'No Trash_Handler registered on trashed_post.' );
		}
		return $handler;
	}
}
