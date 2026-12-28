<?php
/**
 * Tests for pages moved in the Nested Pages plugin.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Redirects\Resolver;
use KilnHierarchyGuard\Redirects\Server;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Trash\Change_Log;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Change_Listener
 */
final class NestedPagesTest extends WP_UnitTestCase {

	use Trash_Fixtures;

	/**
	 * Page IDs keyed by slug.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	private int $user;

	public function set_up(): void {
		parent::set_up();
		update_option( Settings::OPTION, [ 'mode' => 'redirect' ] );
		Post_Types::reset();
		$this->set_permalink_structure( '/%postname%/' );
		$this->user = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->user );
		$this->ids             = $this->make_tree();
		$this->ids['services'] = $this->page( 'services' );
		Harness::new_request();
	}

	public function tear_down(): void {
		$this->set_permalink_structure( '' );
		$this->go_to( home_url( '/' ) );
		parent::tear_down();
	}

	/**
	 * Writes the order and parents of a tree of pages like updateOrder() of Nested
	 * Pages 3.4.0.
	 *
	 * @param array<string,array> $tree      Subpages keyed by slug.
	 * @param int                 $parent_id Parent page ID.
	 * @param bool                $filtered  Whether the list was filtered, so that only the order is written.
	 */
	private function sort( array $tree, int $parent_id = 0, bool $filtered = false ): void {
		global $wpdb;
		$key = 0;
		foreach ( $tree as $slug => $children ) {
			$id = $this->ids[ $slug ];
			get_post_modified_time( 'Y-m-d H:i:s', false, $id );
			$values = $filtered ? [ 'menu_order' => $key ] : [
				'menu_order'  => $key,
				'post_parent' => $parent_id,
			];
			$wpdb->update( $wpdb->posts, $values, [ 'ID' => $id ] );
			// The page ID and its parent are strings, as in the request.
			do_action( 'nestedpages_post_order_updated', (string) $id, $parent_id > 0 ? (string) $parent_id : 0, $key, $filtered ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hook of Nested Pages.
			wp_cache_delete( $id, 'posts' );
			$this->sort( $children, $id, $filtered );
			++$key;
		}
	}

	/**
	 * Returns the redirect that a visitor gets for a URL.
	 *
	 * @param string $url URL relative to the home URL.
	 * @return string Target relative to the home URL, or an empty string.
	 */
	private function visit( string $url ): string {
		$this->go_to( home_url( $url ) );
		$sent = ( new Server( new Resolver( new Ledger() ) ) )->target_for_current_request();
		return null === $sent ? '' : Paths::relative( $sent['url'] );
	}

	public function test_a_moved_page_and_its_subpages_redirect(): void {
		$this->sort(
			[
				'company'  => [ 'about' => [ 'history' => [] ] ],
				'services' => [ 'team' => [ 'leadership' => [] ] ],
			]
		);
		$change = ( new Change_Log() )->latest( $this->user );
		Harness::new_request();

		$this->assertSame( [ 'company/about/team' ], ( new Ledger() )->paths_for( $this->ids['team'] ) );
		$this->assertSame( [], ( new Ledger() )->paths_for( $this->ids['leadership'] ) );
		$this->assertSame( [ $this->ids['team'] ], array_keys( $change['roots'] ) );
		$this->assertSame( '/services/team/', $this->visit( '/company/about/team/' ) );
		$this->assertSame( '/services/team/leadership/', $this->visit( '/company/about/team/leadership/' ) );
	}

	public function test_a_page_moved_out_of_a_moved_page_redirects(): void {
		$this->sort(
			[
				'services' => [ 'about' => [ 'history' => [] ] ],
				'company'  => [],
				'team'     => [ 'leadership' => [] ],
			]
		);
		Harness::new_request();

		$this->assertSame( '/services/about/history/', $this->visit( '/company/about/history/' ) );
		$this->assertSame( '/team/', $this->visit( '/company/about/team/' ) );
		$this->assertSame( '/team/leadership/', $this->visit( '/company/about/team/leadership/' ) );
	}

	public function test_the_published_pages_below_a_moved_private_page_redirect(): void {
		wp_update_post(
			[
				'ID'          => $this->ids['about'],
				'post_status' => 'private',
			]
		);
		Harness::new_request();
		$this->sort(
			[
				'services' => [
					'about' => [
						'history' => [],
						'team'    => [ 'leadership' => [] ],
					],
				],
				'company'  => [],
			]
		);
		Harness::new_request();

		$this->assertSame( [], ( new Ledger() )->paths_for( $this->ids['about'] ) );
		$this->assertSame( '/services/about/history/', $this->visit( '/company/about/history/' ) );
		$this->assertSame( '/services/about/team/leadership/', $this->visit( '/company/about/team/leadership/' ) );
	}

	/**
	 * @dataProvider orders
	 * @param array<string,array> $tree     Subpages keyed by slug.
	 * @param bool                $filtered Whether the list was filtered.
	 */
	public function test_a_new_order_records_nothing( array $tree, bool $filtered ): void {
		$this->sort( $tree, 0, $filtered );

		$this->assertNull( ( new Change_Log() )->latest( $this->user ) );
		foreach ( $this->ids as $id ) {
			$this->assertSame( [], ( new Ledger() )->paths_for( $id ) );
		}
	}

	/**
	 * @return array<string,array{0:array<string,array>,1:bool}>
	 */
	public function orders(): array {
		return [
			'same parents'  => [
				[
					'services' => [],
					'company'  => [
						'about' => [
							'history' => [],
							'team'    => [ 'leadership' => [] ],
						],
					],
				],
				false,
			],
			'filtered list' => [
				[
					'team'    => [],
					'history' => [],
				],
				true,
			],
		];
	}

	public function test_nothing_is_recorded_when_the_plugin_only_warns(): void {
		update_option( Settings::OPTION, [ 'mode' => 'warn' ] );
		$this->sort( [ 'team' => [] ] );

		$this->assertSame( [], ( new Ledger() )->paths_for( $this->ids['team'] ) );
		$this->assertNull( ( new Change_Log() )->latest( $this->user ) );
	}
}
