<?php
/**
 * Seeded random histories against the resolver: every pair a change lists is
 * one the site serves, every row it shows agrees with what a request gets,
 * a save or a trash lists the URLs it changed, and a list is gone once the page a save moved, or a trashed parent whose subpages
 * moved up, is deleted for good.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

// phpcs:disable WordPress.WP.AlternativeFunctions.rand_mt_rand,WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand -- A seeded history must replay from its seed.

use KilnHierarchyGuard\Batch\Queue;
use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Post_Types;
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
 * Each history starts from Company › { About › { Team › Leadership, History },
 * Services } and a top-level Studio, all published. On even seeds Studio has
 * a subpage Guide, beside the docs Manual › Intro: posts of a hierarchical
 * custom type whose rewrite prefix is Studio's path, with its rules flushed,
 * so its rule takes every URL under /studio/ and Manual sits at
 * /studio/guide/, Guide's URL. On odd seeds there are no docs, so no URL
 * under /studio/ is left out of the page checks. It runs a few
 * random renames, moves, moves with a rename in one save, new pages, trashes,
 * restores and deletes, each in a request of its own and small enough to run
 * inline. It also makes pages drafts or private, published subpages under
 * them or not, and publishes them again, renames docs and makes them drafts
 * or publishes them again,
 * adds draft twins (a draft at a published page's path: core keeps a draft's
 * slug as it is), blog posts named as a page's old one-segment path and
 * attachments named as the last segment of an old two-segment path. The
 * renames and moves are saves through wp_update_post() as the admin, so each
 * records a change, as a trash does. Every change is collected right after
 * the step that made it, and the admin's latest change again at the end.
 *
 * - Correct: every listed pair's old URL is a 404 the resolver sends to that
 *   pair's page, and a logged-out request for it is redirected there by the
 *   Server on a real main query.
 * - A save lists what it changed: the saved page and every published subpage
 *   under it, each at the URL it had right before the save, unless the
 *   server would not redirect that URL to it.
 * - A trash lists what it changed, while its pages are in the Trash: every
 *   published page under them, at the URL it had right before the trash,
 *   unless the server would not redirect that URL to it.
 * - Overrides: a step may send the record of one of the changes' own old
 *   URLs to a URL, as the Redirects tab's Edit does (Records::save()). Then,
 *   and at the end of such a history, every change made so far is collected
 *   again: every pair it lists, page or URL, is what a request gets, and
 *   each of its own old URLs a request is sent to a URL for is listed with
 *   that URL.
 * - Rows: right after the step that made it, and at the end for every
 *   change, each unresolved row agrees with what a request for its old URL
 *   gets: one "in use" is no redirect and something is shown there, any
 *   other is no redirect and a 404. And each of the change's own old URLs a
 *   request is redirected for is listed or shown as a row.
 * - Gone: at the end, the latest change's list is gone exactly when a page
 *   it lists redirects for was deleted for good: a save's page, or a trashed
 *   parent that moved subpages up.
 * - Taken: right after a step in which a page took a URL with its own
 *   save, creation, publish or restore, no other post outside the trash has
 *   a ledger entry for that URL, and the root list lacks it. Later, while
 *   that page showed the URL last and is live elsewhere, the newest live
 *   entry for it is that page's own or there is none. A page that came to a
 *   URL only because a page above it moved takes nothing, and where a
 *   shorter prefix leads is not checked.
 *
 * The resolver runs only on a 404, so a URL a published page, a blog post or
 * an attachment uses now is served by it and is no redirect at all, on
 * either side. Left out, as the spec states: an old URL another rule
 * answers first, as the docs' rule does under /studio/, which "is not
 * listed", and where a change's own old URL "reads 'shows other content
 * now', though the built-in redirects send it when nothing is shown there";
 * the page's URL again; a restored root's old URL; a URL a page held when a
 * restore within the hour moved it back; a list gone after a delete for
 * good; and a capped list. Nothing is created under a draft or
 * private page, and a doc's list is checked by real requests alone: for a
 * custom type, the server's candidates decide.
 *
 * Reproduce one history: --filter 'PairsFuzzTest.*seed 17"'.
 *
 * @covers \KilnHierarchyGuard\Redirects\Pairs
 * @covers \KilnHierarchyGuard\Redirects\Pairs_Blocks
 * @covers \KilnHierarchyGuard\Redirects\Batch_Resolver
 */
final class PairsFuzzTest extends WP_UnitTestCase {

	use Trash_Fixtures;

	/**
	 * Histories run.
	 */
	private const SEEDS = 150;

	/**
	 * Steps per history.
	 */
	private const STEPS = 8;

	/**
	 * Slugs a rename or a new page may take, so collisions happen and pages
	 * come to sit at other pages' old paths.
	 */
	private const POOL = [ 'about', 'team', 'history', 'services', 'studio', 'leadership', 'alpha' ];

	/**
	 * The docs' post type.
	 */
	private const DOCS = 'hg_docs';

	/**
	 * Pages the history created, in creation order, labelled.
	 *
	 * @var array<int,string>
	 */
	private array $made = [];

	/**
	 * Docs the history created, labelled: posts of a custom type whose
	 * rewrite prefix is the top-level page Studio's path.
	 *
	 * @var array<int,string>
	 */
	private array $docs = [];

	/**
	 * Every path each page had at the end of a step, oldest first.
	 *
	 * @var array<int,string[]>
	 */
	private array $history = [];

	/**
	 * The page that showed each path last, and whether it took the path with
	 * its own save, creation, publish or restore.
	 *
	 * @var array<string,array{0:int,1:bool}>
	 */
	private array $last = [];

	/**
	 * Pages this step saved, created, published or restored.
	 *
	 * @var int[]
	 */
	private array $actors = [];

	/**
	 * What the history did, one line per step.
	 *
	 * @var string[]
	 */
	private array $steps = [];

	private int $step = 0;

	/**
	 * The save this step made: the page, and its subtree by the paths it had
	 * right before the save; null when the step saved no URL.
	 *
	 * @var array{id:int,before:array<string,int>}|null
	 */
	private ?array $saved = null;

	/**
	 * The trash this step made: the published pages under the pages it
	 * trashed, by the paths they had right before it; null when the step
	 * trashed nothing.
	 *
	 * @var array<string,int>|null
	 */
	private ?array $trashed = null;

	/**
	 * The changes checked so far, by ID.
	 *
	 * @var array<string,true>
	 */
	private array $checked = [];

	/**
	 * Every page change checked so far, by ID, for the override checks.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $seen = [];

	/**
	 * Every doc change checked so far, by ID.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $seen_docs = [];

	/**
	 * The extra top rewrite rules before the docs' type added its own.
	 *
	 * @var array<string,string>
	 */
	private array $rules_top = [];

	/**
	 * Whether the history sent a record to a URL.
	 *
	 * @var bool
	 */
	private bool $overridden = false;

	/**
	 * What the checks found, step by step.
	 *
	 * @var string[]
	 */
	private array $failures = [];

	/**
	 * The blog posts and attachments the history added, for the story.
	 *
	 * @var string[]
	 */
	private array $others = [];

	/**
	 * Real requests made, for the report.
	 *
	 * @var int
	 */
	private static int $requests = 0;

	/**
	 * Steps run, by kind, for the report.
	 *
	 * @var array<string,int>
	 */
	private static array $kinds = [];

	/**
	 * Changes checked by action, pairs checked, and the URLs saves changed,
	 * with those the server would not redirect, for the report.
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
		// The Server answers the real requests only while it serves redirects.
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		delete_option( Root_List::OPTION );
		Post_Types::reset();
		Harness::new_request();
		$this->set_permalink_structure( '/%postname%/' );
		$this->rules_top = $GLOBALS['wp_rewrite']->extra_rules_top;
		$this->admin     = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin );
		// A restored page comes back with the status it had, so every page stays published.
		add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
		$this->pairs   = new Pairs();
		$this->changes = new Change_Log();
	}

	public function tear_down(): void {
		global $wp_rewrite;
		$this->end_core_bulk();
		wp_unschedule_hook( Queue::HOOK );
		// A flush keeps a registered type's rules among the extra top rules, past its unregistering: they would reach the next test.
		$wp_rewrite->extra_rules_top = $this->rules_top;
		$this->set_permalink_structure( '' );
		// The test base keeps post types registered between tests; this one's would reach the next class.
		unregister_post_type( self::DOCS );
		parent::tear_down();
	}

	/**
	 * Registers the docs' type, hierarchical, with the top-level page
	 * Studio's path as its rewrite prefix, and flushes the rules, so its
	 * rule takes every URL under /studio/ before the page rules do.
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
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- A test report on stderr.
			fwrite( STDERR, sprintf( "real requests: %d\nsteps: %s\nchecked: %s\n", self::$requests, wp_json_encode( self::$kinds ), wp_json_encode( self::$tally ) ) );
		}
		parent::tear_down_after_class();
	}

	/**
	 * The seeds, one history each.
	 *
	 * @return array<string,array{int}>
	 */
	public function seeds(): array {
		$out = [];
		// HG_FUZZ_SEEDS runs more histories, to explore; the suite runs SEEDS.
		$count = (int) getenv( 'HG_FUZZ_SEEDS' );
		$count = $count > 0 ? $count : self::SEEDS;
		for ( $seed = 1; $seed <= $count; $seed++ ) {
			$out[ 'seed ' . $seed ] = [ $seed ];
		}
		return $out;
	}

	/**
	 * One seeded history.
	 *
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

		$end = array_merge( $this->overridden ? $this->check_heads() : [], $this->check_seen_rows() );
		$this->assertSame( [], array_merge( $this->failures, $end, $this->violations() ), $this->story( $seed ) );
	}

	/**
	 * Runs one random step.
	 *
	 * @return string What it did.
	 */
	private function act(): string {
		// Each step with the highest roll that picks it, out of 164.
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
	 * Renames a live page, to a fresh slug or to one from the pool.
	 *
	 * @return string|null What it did, or null when it could not.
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
			// A rename to the slug the page has already saves no new URL.
			$this->actors[] = $id;
		}
		$this->saved( $id, $from, $tree );
		return sprintf( 'rename %s %s to %s: %s', $this->made[ $id ], $from, $slug, $this->path( $id ) );
	}

	/**
	 * Moves a live page under another live page that is not its descendant, or
	 * to the top level; with $rename, renames it in the same save, as Quick Edit does.
	 *
	 * @param bool $rename Whether the same save renames it.
	 * @return string|null What it did, or null when it could not.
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
	 * Creates a published page with a pool slug under a live page.
	 *
	 * @return string|null What it did, or null when it could not.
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
	 * Renames a published doc, to a fresh slug or to one from the pool, so
	 * its URL can be one a page under Studio had.
	 *
	 * @return string|null What it did, or null when it could not.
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
	 * Makes a published doc a draft, or publishes a draft doc again.
	 *
	 * @return string|null What it did, or null when there are no docs.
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
	 * Puts a live page in the trash.
	 *
	 * @return string|null What it did, or null when it could not.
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
	 * Trashes a live page and one of its subpages in one bulk request of the
	 * Pages list, the subpage's row first or the parent's.
	 *
	 * @return string|null What it did, or null when it could not.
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
		}
		$this->end_core_bulk();
		return $line;
	}

	/**
	 * Restores a page from the trash.
	 *
	 * @return string|null What it did, or null when it could not.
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
	 * Each page a restore moved back under the restored page no longer
	 * counts as having taken the URL it held just before: a restore within
	 * the hour, as every restore here is, records no interim URL, so an old
	 * URL of the restored page that the page took meanwhile leads to the
	 * restored page again, as the spec states.
	 *
	 * @param array<int,array{0:string,1:int}> $before   Each live page's path and parent just before the restore.
	 * @param int                              $restored The restored page.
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
	 * Deletes a page in the trash for good.
	 *
	 * @return string|null What it did, or null when it could not.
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
	 * Makes a published page a draft or private, whether or not published
	 * subpages sit under it.
	 *
	 * @return string|null What it did, or null when it could not.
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
	 * Publishes a draft or private page again.
	 *
	 * @return string|null What it did, or null when it could not.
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
	 * Adds a draft at a live page's path: core keeps a draft's slug as it is,
	 * so two pages share the full path, the draft the later.
	 *
	 * @return string|null What it did, or null when it could not.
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
	 * Publishes a blog post named as a page's old one-segment path, or with a pool slug.
	 *
	 * @return string|null What it did.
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
	 * Attaches a file to a live page, named as the last segment of an old
	 * two-segment path, or with a pool slug.
	 *
	 * @return string|null What it did.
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
	 * The last segment of a path of so many segments some page had and has no
	 * more, or a pool slug.
	 *
	 * @param int $length Segments.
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
	 * The page and every published subpage under it, by the path each has now.
	 *
	 * @param int $root Page.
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
	 * Notes the save this step made, when it changed the page's URL.
	 *
	 * @param int               $id   Page saved.
	 * @param string            $from Its path right before the save.
	 * @param array<string,int> $tree Its subtree by the paths it had right before the save.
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
	 * Notes the trash this step makes, right before it.
	 *
	 * @param int[] $roots Pages it trashes.
	 */
	private function trashing( array $roots ): void {
		$before = [];
		foreach ( $roots as $root ) {
			$before += $this->subtree( $root );
		}
		$this->trashed = array_filter( $before, static fn( int $id ): bool => ! in_array( $id, $roots, true ) );
	}

	/**
	 * Checks the admin's latest change right after the step that made it,
	 * while it is fresh: every pair it lists, and, for a save or a trash,
	 * that it lists what the step changed.
	 *
	 * @return string[] One line per failure.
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
	 * Whether a save's or a trash's pairs have every page it changed at the
	 * URL it had right before the step, wherever the site redirects that URL
	 * to it: for a save, the saved page and every published subpage; for a
	 * trash, every published page under the pages it trashed.
	 *
	 * @param string              $kind      save or trash.
	 * @param string              $name      The list's name.
	 * @param array<string,mixed> $collected The change's pairs.
	 * @param array<string,int>   $before    The pages by the paths they had right before the step.
	 * @return string[] One line per URL the site redirects and the list lacks.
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
			// A blog post or an attachment the 404 test says is shown there: a real request says whether it is.
			$there = get_page_by_path( $old, OBJECT, 'page' );
			if ( ! ( $there instanceof WP_Post && is_post_publicly_viewable( $there ) ) && $this->resolved( $resolver, $old ) === $id ) {
				$doubts[ $old ] = $id;
			}
		}
		return array_merge( $out, $this->check_doubts( $code, $name, $doubts ) );
	}

	/**
	 * Every doubted old URL a real request is redirected to its page for, one line each.
	 *
	 * @param string            $code   B or T.
	 * @param string            $name   The list's name.
	 * @param array<string,int> $doubts Page by old path.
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
	 * Sends the record of one of the changes' own old URLs to a URL, as the
	 * Redirects tab's Edit does.
	 *
	 * @return string|null What it did, or null when no change has an old URL a record holds.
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
	 * Every change's own old URLs: each root's path from just before it.
	 *
	 * @param array<string,mixed>|null $change One change, or null for every change seen.
	 * @return string[] Normalized paths, sorted.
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
	 * Every change made so far, collected again after a record was sent to
	 * a URL: every pair it lists is what a request gets, and each of its own
	 * old URLs a request is sent to a URL for is listed with that URL.
	 *
	 * @return string[] One line per failure.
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
			// A restored root's old URL is left out of its trash's list, as the spec states.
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
	 * Every change made so far, collected again at the end of the history:
	 * its rows still agree with what a request gets.
	 *
	 * @return string[] One line per failure.
	 */
	private function check_seen_rows(): array {
		$out = [];
		foreach ( $this->seen + $this->seen_docs as $id => $change ) {
			$out = array_merge( $out, $this->check_rows( sprintf( 'the %s %s at the end', $change['action'], $id ), $change, $this->pairs->collect_change( $change ) ) );
		}
		return $out;
	}

	/**
	 * Whether a list's unresolved rows agree with what a logged-out request
	 * for each old URL gets, and whether each of the change's own old URLs a
	 * request is redirected for is listed or shown as a row.
	 *
	 * @param string              $name      The list's name.
	 * @param array<string,mixed> $change    The change.
	 * @param array<string,mixed> $collected Its pairs.
	 * @return string[] One line per failure.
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
	 * Every unresolved row whose reason a request for its old URL
	 * contradicts: a row "in use" where the request is redirected, or is a
	 * 404 with nothing redirected; any other row where the request is
	 * redirected, or where something is shown.
	 *
	 * @param Server              $server    Server.
	 * @param string              $name      The list's name.
	 * @param array<string,mixed> $collected The change's pairs.
	 * @return string[] One line per failure.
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
	 * What contradicts a row's reason, or an empty string.
	 *
	 * @param string $reason One of Pairs::REASONS.
	 * @param string $got    Where a request for its old URL is redirected, or an empty string.
	 * @param bool   $is_404 Whether WordPress answered the request with a 404.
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
	 * Every own old URL of a change, a root's path from just before it, that
	 * a request is redirected for though the list neither lists it nor shows
	 * it as a row. A list gone after a delete for good, a capped list, a
	 * restored root's old URL and the page's URL again, a root back at the
	 * path it had, are left out, as the spec states.
	 *
	 * @param Server              $server    Server.
	 * @param string              $name      The list's name.
	 * @param array<string,mixed> $change    The change.
	 * @param array<string,mixed> $collected Its pairs.
	 * @return string[] One line per failure.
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
	 * Whether WordPress hands a request for a path of a type to a rule the
	 * 404 model does not look into, as the docs' type's rule takes every URL
	 * under /studio/. The spec states that such an old URL "is not listed",
	 * and that a change's own old URL there "reads 'shows other content
	 * now', though the built-in redirects send it when nothing is shown
	 * there", as when that rule's query finds nothing.
	 *
	 * @param string $path Normalized path, without the type's rewrite prefix.
	 * @param string $type Post type name.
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
	 * The old URLs of a trash's roots that are out of the Trash now.
	 *
	 * @param array<string,mixed> $change A change.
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
	 * Whether a root of a trash is out of the Trash now: the list leaves its
	 * old URL out, though the server may still redirect it.
	 *
	 * @param array<string,mixed> $change A change.
	 * @param int                 $root   One of its roots.
	 * @return bool
	 */
	private function restored( array $change, int $root ): bool {
		return 'trash' === $change['action'] && 'trash' !== get_post_status( $root );
	}

	/**
	 * Adds to a count of the report.
	 *
	 * @param string $key What is counted.
	 * @param int    $by  How many.
	 */
	private function tally( string $key, int $by = 1 ): void {
		self::$tally[ $key ] = ( self::$tally[ $key ] ?? 0 ) + $by;
	}

	/**
	 * Every pair the admin's latest change lists, as the redirects modal
	 * would show it at the end of the history, that the site does not serve,
	 * and whether the list is gone when it should be.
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
	 * Whether a page a change lists redirects for no longer exists: a save's
	 * page, or a trashed parent whose subpages moved up.
	 *
	 * @param array<string,mixed> $change A change from Change_Log.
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
	 * Every listed pair the site does not serve, or serves with another
	 * status than its CSV row gives it, one line each.
	 *
	 * @param array<string,array<string,mixed>> $lists Collected pairs by list.
	 * @return string[]
	 */
	private function check_pairs( array $lists ): array {
		$out                            = [];
		[ $asked, $asked_urls, $codes ] = $this->asked( $lists, $out );
		if ( [] === $asked && [] === $asked_urls ) {
			return $out;
		}

		// Last, real requests: each resets the query globals and flushes the object cache.
		$user = get_current_user_id();
		wp_set_current_user( 0 );
		$server = new Server( new Resolver( new Ledger() ) );
		$out    = array_merge( $out, $this->check_url_pairs( $server, $asked_urls ), $this->check_page_pairs( $server, $asked, $codes ) );
		wp_set_current_user( $user );

		return $out;
	}

	/**
	 * The listed pairs to request, each checked against the resolver first.
	 *
	 * @param array<string,array<string,mixed>> $lists Collected pairs by list.
	 * @param string[]                          $out   One line is added per page pair the resolver leads elsewhere.
	 * @return array{0:array<string,array<int,string>>,1:array<string,array<string,string>>,2:array<string,array<int,int>>} The list of each page pair by old path and page, of each URL pair by old path and URL, and each page pair's CSV status.
	 */
	private function asked( array $lists, array &$out ): array {
		$resolver   = new Resolver( new Ledger() );
		$asked      = [];
		$asked_urls = [];
		$codes      = [];
		foreach ( $lists as $name => $collected ) {
			$type = (string) $collected['post_type'];
			foreach ( $collected['pairs'] as $pair ) {
				// The URL a request asks for, the type's rewrite prefix in front.
				$old = Rules::request_path( $type, (string) $pair['old'] );
				if ( '' !== ( $pair['url'] ?? '' ) ) {
					$asked_urls[ $old ][ $pair['url'] ] = $name;
					continue;
				}
				// For another type, the server's candidates decide, which only the real request below tells.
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
	 * Every listed URL pair a request is not sent to its URL for, one line each.
	 *
	 * @param Server                              $server     Server.
	 * @param array<string,array<string,string>> $asked_urls The list of each URL pair, by old path and URL.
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
	 * Every listed page pair a request is not sent to its page for, or is
	 * sent with another status than its CSV row gives, one line each.
	 *
	 * @param Server                           $server Server.
	 * @param array<string,array<int,string>> $asked  The list of each page pair, by old path and page.
	 * @param array<string,array<int,int>>    $codes  Each page pair's CSV status, by old path and page.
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
	 * Where the Server redirects a logged-out request for a path, on a real main query.
	 *
	 * @param Server    $server Server.
	 * @param string    $path   Normalized path.
	 * @param int|null  $status Set to the redirect's status, 0 for none.
	 * @param string    $type   Post type the path is of.
	 * @param bool|null $is_404 Set to whether WordPress answered the request with a 404, which alone reaches the Server.
	 * @return string The target relative to the home URL, a URL on another site as it is, or an empty string for none.
	 */
	private function request( Server $server, string $path, ?int &$status = null, string $type = 'page', ?bool &$is_404 = null ): string {
		$this->go_to( Paths::url( $type, $path ) );
		$is_404 = is_404();
		$target = $server->target_for_current_request();
		$status = null === $target ? 0 : (int) $target['status'];
		if ( null === $target ) {
			return '';
		}
		// A URL target on another site stays absolute, so it is told apart from a path here.
		return str_starts_with( $target['url'], home_url( '/' ) ) ? Paths::relative( $target['url'] ) : $target['url'];
	}

	/**
	 * The resolver's rounds for a path, as Rules::rewrite_once() takes them on
	 * the live ledger: the prefix it rewrote and the post that holds it, 0 for
	 * the root list.
	 *
	 * @param string $path Normalized path.
	 * @return array<int,array{0:string,1:int,2:string}> Prefix, holder and the path it was rewritten to.
	 */
	private function rounds( string $path ): array {
		$trace     = [];
		$temporary = false;
		Rules::resolve( new Live_View( new Ledger() ), 'page', $path, $temporary, $trace );
		return $trace;
	}

	/**
	 * The resolver's rounds for a path, for a failure message.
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
	 * The list the redirects modal offers at the end of the history: the
	 * admin's latest change.
	 *
	 * @return array<string,array<string,mixed>> Collected pairs by list.
	 */
	private function lists(): array {
		$change = $this->changes->latest( $this->admin );
		return null === $change ? [] : [ 'the latest change' => $this->pairs->collect_change( $change ) ];
	}

	/**
	 * The page a request for a path is redirected to: none when WordPress
	 * shows something there, as Rules::is_404() tells it on live lookups,
	 * since only a 404 reaches the resolver.
	 *
	 * @param Resolver $resolver Resolver.
	 * @param string   $path     Normalized path.
	 * @return int Page ID, 0 for none.
	 */
	private function served( Resolver $resolver, string $path ): int {
		if ( ! Live_Model::is_404( $path ) ) {
			return 0;
		}
		return $this->resolved( $resolver, $path );
	}

	/**
	 * The page the resolver sends a path to, 404 or not.
	 *
	 * @param Resolver $resolver Resolver.
	 * @param string   $path     Normalized path.
	 * @return int Page ID, 0 for none.
	 */
	private function resolved( Resolver $resolver, string $path ): int {
		$target = $resolver->resolve( 'page', $path );
		return $target instanceof WP_Post ? (int) $target->ID : 0;
	}

	/**
	 * Creates a published page.
	 *
	 * @param string $label     Label for the story.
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
	 * @param string $label     Label for the story.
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
	 * Adds each live page's path to its history.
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
		$this->actors = [];
	}

	/**
	 * Every URL a page of this step took with its own save, creation,
	 * publish or restore that another post outside the trash still has a
	 * ledger entry for, or that the root list still holds.
	 *
	 * @param int[] $actors Pages this step saved, created, published or restored.
	 * @return string[] One line per such URL.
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
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A test oracle's point lookup on the meta_key index.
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
	 * Every URL a page took with its own save and showed last whose own
	 * ledger entry leads to another page.
	 *
	 * @return string[] One line per such URL.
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
	 * Published pages of the history that sit outside the trash.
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
	 * Pages of the history in the trash.
	 *
	 * @return int[]
	 */
	private function in_trash(): array {
		return array_values( array_filter( array_keys( $this->made ), static fn( int $id ): bool => 'trash' === get_post_status( $id ) ) );
	}

	/**
	 * Live subpages of a page.
	 *
	 * @param int $parent_id Page ID.
	 * @return int[]
	 */
	private function children( int $parent_id ): array {
		return array_values( array_filter( $this->live(), static fn( int $id ): bool => (int) get_post( $id )->post_parent === $parent_id ) );
	}

	/**
	 * A random element.
	 *
	 * @param int[] $ids Choices.
	 * @return int
	 */
	private function pick( array $ids ): int {
		return $ids[ mt_rand( 0, count( $ids ) - 1 ) ];
	}

	/**
	 * A page's path now.
	 *
	 * @param int $id Page ID.
	 * @return string
	 */
	private function path( int $id ): string {
		$post = get_post( $id );
		return $post instanceof WP_Post ? Paths::uri( $post ) : '';
	}

	/**
	 * A page's label, or none. Not name(): the WordPress 7.2 test case reads
	 * a test's name through a name() method when there is one.
	 *
	 * @param int $id Page ID, 0 for none.
	 * @return string
	 */
	private function label( int $id ): string {
		return 0 === $id ? 'nothing' : ( $this->made[ $id ] ?? $this->docs[ $id ] ?? '#' . $id );
	}

	/**
	 * The seed, what the history did, the state it left and every list, for a failure message.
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
	 * The handler the plugin registered.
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
