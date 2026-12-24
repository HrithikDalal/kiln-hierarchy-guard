<?php
/**
 * Tests for moving posts.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Trash\Mover;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Trash\Mover
 */
final class MoverTest extends WP_UnitTestCase {

	use Error_Reports;
	use Trash_Fixtures;

	/**
	 * Page IDs, keyed by slug.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	private Mover $mover;

	public function set_up(): void {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		$this->ids   = $this->make_tree();
		$this->mover = new Mover();
	}

	public function tear_down(): void {
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	public function test_a_move_the_database_refuses_is_reported_with_its_error(): void {
		global $wpdb;
		$team  = $this->ids['team'];
		$break = static function ( string $query ) use ( $wpdb, $team ): string {
			return str_starts_with( $query, "UPDATE `{$wpdb->posts}`" ) && str_ends_with( $query, "`ID` = {$team}" ) ? "UPDATE `{$wpdb->posts}` SET no_such_column = 1 WHERE `ID` = {$team}" : $query;
		};
		add_filter( 'query', $break );
		$suppressed = $wpdb->suppress_errors();

		$reports = $this->reports(
			function () use ( &$moved, &$reparented ): void {
				$moved      = $this->mover->move( $this->ids['team'], 0 )['moved'];
				$reparented = $this->mover->reparent( $this->ids['team'], 0 );
			}
		);

		$wpdb->suppress_errors( $suppressed );
		remove_filter( 'query', $break );
		$this->assertFalse( $moved );
		$this->assertFalse( $reparented );
		$this->assertSame( $this->ids['about'], (int) get_post( $team )->post_parent );
		if ( null !== $reports ) {
			$this->assertCount( 2, $reports, 'Once for the move, once for the reparent.' );
			foreach ( $reports as $report ) {
				// The end of the message depends on the database server.
				$this->assertStringStartsWith( "KilnHierarchyGuard\\Trash\\Mover::report(): Post {$team} could not be moved: Unknown column 'no_such_column'", $report );
			}
		}
	}

	public function test_moves_a_post_without_touching_its_modified_date(): void {
		global $wpdb;
		$wpdb->update(
			$wpdb->posts,
			[
				'post_modified'     => '2001-01-01 00:00:00',
				'post_modified_gmt' => '2001-01-01 00:00:00',
			],
			[ 'ID' => $this->ids['team'] ]
		);
		clean_post_cache( $this->ids['team'] );

		$result = $this->mover->move( $this->ids['team'], $this->ids['company'] );

		$this->assertTrue( $result['moved'] );
		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['team'] )->post_parent );
		$this->assertSame( '2001-01-01 00:00:00', get_post( $this->ids['team'] )->post_modified );
		$this->assertSame( 'company/about/team', $result['old_path'] );
		$this->assertSame( 'team', $result['slug'] );
		$this->assertFalse( $result['renamed'] );
		$this->assertTrue( $result['recordable'] );
	}

	public function test_a_taken_slug_gets_a_number(): void {
		$this->page( 'team', $this->ids['company'] );

		$result = $this->mover->move( $this->ids['team'], $this->ids['company'] );

		$this->assertSame( 'team-2', get_post( $this->ids['team'] )->post_name );
		$this->assertTrue( $result['renamed'] );
		$this->assertSame( 'team', $result['old_slug'] );
		$this->assertSame( 'team-2', $result['slug'] );
	}

	public function test_a_draft_gets_a_unique_slug_too(): void {
		$this->page( 'team', $this->ids['company'] );
		$draft = $this->page( 'team', $this->ids['history'], 'draft' );

		$result = $this->mover->move( $draft, $this->ids['company'] );

		$this->assertSame( 'team-2', $result['slug'], 'A duplicate draft slug would hide the published page.' );
		$this->assertFalse( $result['recordable'], 'A draft has no public URL to record.' );
	}

	public function test_the_old_path_ignores_the_trash_suffix(): void {
		$this->trash_raw( $this->ids['about'] );
		$this->assertSame( 'company/about/team', $this->mover->move( $this->ids['team'], $this->ids['company'] )['old_path'] );
	}

	public function test_a_preferred_slug_is_used_when_free(): void {
		$taken = $this->page( 'team', $this->ids['company'] );
		$this->mover->move( $this->ids['team'], $this->ids['company'] );
		$this->assertSame( 'team-2', get_post( $this->ids['team'] )->post_name, 'Precondition.' );

		wp_delete_post( $taken, true );
		$this->mover->move( $this->ids['team'], $this->ids['about'], 'team' );

		$this->assertSame( 'team', get_post( $this->ids['team'] )->post_name );
	}

	public function test_reparent_changes_only_the_parent(): void {
		$this->trash_raw( $this->ids['team'] );

		$this->assertTrue( $this->mover->reparent( $this->ids['team'], $this->ids['company'] ) );

		$this->assertSame( $this->ids['company'], (int) get_post( $this->ids['team'] )->post_parent );
		$this->assertSame( 'team__trashed', get_post( $this->ids['team'] )->post_name );
	}

	public function test_a_missing_post_is_reported_unmoved(): void {
		$this->assertFalse( $this->mover->move( 999999, 0 )['moved'] );
	}

	public function test_a_reserved_slug_is_not_taken_under_the_new_parent(): void {
		$result = $this->mover->move( $this->ids['team'], $this->ids['company'], '', 'team' );

		$this->assertSame( 'team-2', $result['slug'] );
		$this->assertTrue( $result['renamed'] );
		$this->assertSame( 'history', $this->mover->move( $this->ids['history'], $this->ids['company'], '', 'team' )['slug'], 'Other slugs are unaffected.' );
	}

	public function test_a_move_or_reparent_of_a_page_changed_since_it_was_read_changes_nothing(): void {
		global $wpdb;
		$team = $this->ids['team'];
		$plan = $this->mover->plan( $team, 0 );
		$wpdb->update( $wpdb->posts, [ 'post_name' => 'people' ], [ 'ID' => $team ] );

		$this->assertNull( $this->mover->apply( $team, 0, $plan ) );
		$this->assertSame( [ 'people', $this->ids['about'] ], [ get_post( $team )->post_name, (int) get_post( $team )->post_parent ], 'The cached copy is refreshed too.' );

		$wpdb->update( $wpdb->posts, [ 'post_parent' => $this->ids['history'] ], [ 'ID' => $team ] );
		$this->assertNull( $this->mover->reparent( $team, 0 ) );
		$this->assertSame( $this->ids['history'], (int) get_post( $team )->post_parent );
	}

	public function test_a_move_keeps_a_slug_changed_while_it_runs(): void {
		global $wpdb;
		$team = $this->ids['team'];
		// The new slug is chosen after the page is read and before it is moved.
		$change = static function ( string $slug, int $id ) use ( $wpdb, $team ): string {
			if ( $id === $team ) {
				$wpdb->update( $wpdb->posts, [ 'post_name' => 'people' ], [ 'ID' => $team ] );
			}
			return $slug;
		};
		add_filter( 'wp_unique_post_slug', $change, 10, 2 );

		$this->mover->move( $team, 0 );

		$this->assertSame( [ 'people', $this->ids['about'] ], [ get_post( $team )->post_name, (int) get_post( $team )->post_parent ] );
	}

	public function test_a_move_to_where_the_page_already_is_succeeds(): void {
		$this->assertTrue( $this->mover->move( $this->ids['team'], $this->ids['about'] )['moved'], 'MySQL reports no changed rows.' );
		$this->assertTrue( $this->mover->reparent( $this->ids['team'], $this->ids['about'] ) );
	}
}
