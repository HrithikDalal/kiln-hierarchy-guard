<?php
/**
 * Purging old URLs from WordPress VIP's edge cache.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Edge_Purge;
use WP_UnitTestCase;

/**
 * Each test runs in a process of its own, so VIP's functions exist for it
 * alone.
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
		$this->forget_purges();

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
		$this->forget_purges();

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
		$this->forget_purges();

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
		$this->forget_purges();

		Edge_Purge::old_url( 'page', '' );

		$this->assertSame( [], $GLOBALS['kiln_hierarchy_guard_purged'], 'The home page is no old URL.' );
	}

	/**
	 * Each old URL is purged where visitors reach it, as the post type's
	 * permalinks build it.
	 *
	 * @return array<string,array{0:string,1:array<string,mixed>|null,2:string[]}> The permalink structure, the type registered (null for pages), the URLs purged.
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
	 * @param array<string,mixed>|null  $type      The hierarchical type's registration, null for pages.
	 * @param string[]                  $urls      What is purged, from the home URL.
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
		$this->forget_purges();

		Edge_Purge::old_url( null !== $type ? 'hg_docs' : 'page', 'old-about' );

		$this->assertSame( array_map( 'home_url', $urls ), $GLOBALS['kiln_hierarchy_guard_purged'] );
	}

	/**
	 * Clears what the VIP stubs recorded and what this request purged.
	 */
	private function forget_purges(): void {
		$GLOBALS['kiln_hierarchy_guard_purged']            = [];
		$GLOBALS['kiln_hierarchy_guard_purged_deprecated'] = [];
		$purged = new \ReflectionProperty( Edge_Purge::class, 'purged' );
		$purged->setAccessible( true );
		$purged->setValue( null, [] );
	}
}
