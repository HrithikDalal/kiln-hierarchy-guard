<?php
/**
 * Tests for purging old URLs from the edge cache of WordPress VIP.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Edge_Purge;
use KilnHierarchyGuard\Ledger;
use WP_UnitTestCase;

/**
 * Each test runs in a separate process, because it loads stubs of VIP's
 * functions.
 *
 * @covers \KilnHierarchyGuard\Edge_Purge
 */
final class EdgePurgeTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
	}

	public function tear_down(): void {
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_request_purges_an_old_url_once(): void {
		require_once __DIR__ . '/stubs/vip.php';
		self::forget_purges();

		Edge_Purge::old_url( 'page', 'old-about' );
		Edge_Purge::old_url( 'page', 'old-about' );
		Edge_Purge::old_url( 'page', 'old-about' );

		$this->assertSame( [ home_url( '/old-about/' ) ], $GLOBALS['kiln_hierarchy_guard_purged'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_vip_site_with_only_the_deprecated_purge_function_still_purges(): void {
		require_once __DIR__ . '/stubs/vip-deprecated.php';
		self::forget_purges();

		Edge_Purge::old_url( 'page', 'old-about' );

		$this->assertFalse( function_exists( 'wpvip_purge_edge_cache_for_url' ), 'Precondition: an older VIP platform.' );
		$this->assertSame( [ home_url( '/old-about/' ) ], $GLOBALS['kiln_hierarchy_guard_purged_deprecated'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_request_purges_at_most_fifty_old_urls_so_vip_keeps_its_own(): void {
		require_once __DIR__ . '/stubs/vip.php';
		self::forget_purges();

		for ( $i = 1; $i <= 60; $i++ ) {
			Edge_Purge::old_url( 'page', "old-{$i}" );
		}

		$this->assertCount( 50, $GLOBALS['kiln_hierarchy_guard_purged'] );
		$this->assertSame( home_url( '/old-50/' ), end( $GLOBALS['kiln_hierarchy_guard_purged'] ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_root_path_is_never_purged(): void {
		require_once __DIR__ . '/stubs/vip.php';
		self::forget_purges();

		Edge_Purge::old_url( 'page', '' );

		$this->assertSame( [], $GLOBALS['kiln_hierarchy_guard_purged'], 'The home page is no old URL.' );
	}

	/**
	 * Permalink structures and post types, with the URLs that are purged.
	 *
	 * @return array<string,array{0:string,1:array<string,mixed>|null,2:string[]}> Permalink structure, post type arguments (null for pages) and purged URLs.
	 */
	public static function purge_urls(): array {
		return [
			'a page'                     => [ '/%postname%/', null, [ '/old-about/' ] ],
			'a page under PATHINFO'      => [ '/index.php/%postname%/', null, [ '/index.php/old-about/' ] ],
			'a type with its own prefix' => [ '/%postname%/', [ 'rewrite' => [ 'slug' => 'docs' ] ], [ '/docs/old-about/' ] ],
			'a type with no public URLs' => [ '/%postname%/', [ 'rewrite' => false ], [] ],
		];
	}

	/**
	 * @dataProvider purge_urls
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @param string                    $structure Permalink structure.
	 * @param array<string,mixed>|null  $type      Post type arguments, or null for pages.
	 * @param string[]                  $urls      Purged URLs, relative to the home URL.
	 */
	public function test_an_old_url_is_purged_where_its_type_s_permalinks_put_it( string $structure, ?array $type, array $urls ): void {
		require_once __DIR__ . '/stubs/vip.php';
		$this->set_permalink_structure( $structure );
		if ( null !== $type ) {
			register_post_type(
				'hg_docs',
				$type + [
					'public'       => true,
					'hierarchical' => true,
				]
			);
		}
		self::forget_purges();

		Edge_Purge::old_url( null !== $type ? 'hg_docs' : 'page', 'old-about' );

		$this->assertSame( array_map( 'home_url', $urls ), $GLOBALS['kiln_hierarchy_guard_purged'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_an_old_url_is_purged_with_the_language_in_front_of_it(): void {
		require_once __DIR__ . '/stubs/vip.php';
		$page = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'firma',
			]
		);
		add_filter( 'page_link', static fn( string $url ): string => str_replace( home_url( '/' ), home_url( '/de/' ), $url ) );
		$ledger = new Ledger();

		foreach (
			[
				'record'     => static fn() => $ledger->record( $page, 'company' ),
				'set_target' => static fn() => $ledger->set_target( 'page', 'company', $page, '', 302 ),
				'forget'     => static fn() => $ledger->forget( $page, 'company' ),
				'claim'      => static function () use ( $ledger, $page ): void {
					$other = self::factory()->post->create( [ 'post_type' => 'page' ] );
					$ledger->record( $other, 'firma' );
					self::forget_purges();
					$ledger->claim( get_post( $page ) );
				},
			] as $name => $change
		) {
			self::forget_purges();
			$change();
			$this->assertSame( [ home_url( 'claim' === $name ? '/de/firma/' : '/de/company/' ) ], $GLOBALS['kiln_hierarchy_guard_purged'], $name );
		}
	}

	/**
	 * Clears the purged URLs and the calls recorded by the stubs.
	 */
	private static function forget_purges(): void {
		$GLOBALS['kiln_hierarchy_guard_purged']            = [];
		$GLOBALS['kiln_hierarchy_guard_purged_deprecated'] = [];
		$purged = new \ReflectionProperty( Edge_Purge::class, 'purged' );
		Harness::open( $purged );
		$purged->setValue( null, [] );
	}
}
