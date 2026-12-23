<?php
/**
 * Reading core's bulk selection.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Trash\Request;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Trash\Request
 */
final class RequestTest extends WP_UnitTestCase {

	use Trash_Fixtures;

	/**
	 * Page IDs.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->ids = $this->make_tree();
	}

	public function tear_down(): void {
		$this->end_core_bulk();
		parent::tear_down();
	}

	public function test_reads_the_bulk_selection_of_a_trash(): void {
		$this->start_core_bulk( 'trash', [ $this->ids['about'], $this->ids['team'], $this->ids['about'] ] );
		$this->assertSame( [ $this->ids['about'], $this->ids['team'] ], Request::core_ids() );
	}

	public function test_reads_the_ids_list_of_an_undo(): void {
		$this->trash_raw( $this->ids['about'] );
		$this->trash_raw( $this->ids['team'] );
		$this->start_core_bulk( 'untrash', [ $this->ids['about'], $this->ids['team'] ], true );
		$this->assertSame( [ $this->ids['about'], $this->ids['team'] ], Request::core_ids() );
	}

	/**
	 * Selections core's list never sends, each with the IDs core's loop acts
	 * on: {slug} stands for that page's ID, and the selection goes in the
	 * post field unless the ids field is named. The pages named next are in
	 * the Trash when core's loop starts.
	 *
	 * @return array<string,array{mixed,string,mixed,string[],string[]}>
	 */
	public static function crafted_selections(): array {
		return [
			'as the list sends it'           => [ 'trash', 'post', [ '{about}', '{history}' ], [ 'about', 'history' ] ],
			'a negative ID'                  => [ 'trash', 'post', [ '{about}', '-{team}', '{history}' ], [ 'about' ] ],
			'zero'                           => [ 'trash', 'post', [ '0', '{about}' ], [] ],
			'letters after the number'       => [ 'trash', 'post', [ '{history}abc' ], [ 'history' ] ],
			'a page someone else is editing' => [ 'trash', 'post', [ '{about}', '{team}', '{history}' ], [ 'about', 'history' ] ],
			'a page the user may not trash'  => [ 'trash', 'post', [ '{about}', '{company}', '{history}' ], [ 'about' ] ],
			'an empty selection'             => [ 'trash', 'post', [], [] ],
			'an empty field'                 => [ 'trash', 'post', '', [] ],
			'the action as a list'           => [ [ 'trash' ], 'post', [ '{about}' ], [] ],
			'another action'                 => [ 'delete', 'post', [ '{about}' ], [] ],
			'a page already in the Trash'    => [ 'trash', 'post', [ '{about}', '{history}', '{leadership}' ], [ 'about' ], [ 'history' ] ],
			'a repeated ID'                  => [ 'trash', 'post', [ '{about}', '{history}', '{about}', '{leadership}' ], [ 'about', 'history' ] ],
			'a repeat someone else edits'    => [ 'trash', 'post', [ '{team}', '{about}', '{team}', '{history}' ], [ 'about', 'history' ] ],
			'a trashed page someone edits'   => [ 'trash', 'post', [ '{about}', '{team}', '{history}' ], [ 'about', 'history' ], [ 'team' ] ],
			'a restore of a page not in it'  => [ 'untrash', 'post', [ '{about}', '{history}', '{leadership}' ], [ 'about' ], [ 'about', 'leadership' ] ],
			'markup around a checked row'    => [ 'trash', 'post', [ '<b>{about}</b>', '{history}' ], [] ],
			'the list Undo sends'            => [ 'untrash', 'ids', '{about},{team}', [ 'about', 'team' ], [ 'about', 'team' ] ],
			'a space in the ids list'        => [ 'untrash', 'ids', '{about}, {team}', [ 'about', 'team' ], [ 'about', 'team' ] ],
			'an empty ids list'              => [ 'untrash', 'ids', '', [] ],
		];
	}

	/**
	 * @dataProvider crafted_selections
	 *
	 * @param mixed    $action   The action field.
	 * @param string   $field    post or ids.
	 * @param mixed    $value    The selection.
	 * @param string[] $expected Slugs of the pages core's loop acts on, in order.
	 * @param string[] $trashed  Slugs of the pages in the Trash when the loop starts.
	 */
	public function test_a_crafted_selection_names_only_the_pages_core_acts_on( $action, string $field, $value, array $expected, array $trashed = [] ): void {
		foreach ( $trashed as $slug ) {
			$this->trash_raw( $this->ids[ $slug ] );
		}
		$other = self::factory()->user->create( [ 'role' => 'editor' ] );
		update_post_meta( $this->ids['team'], '_edit_lock', time() . ':' . $other );
		add_filter(
			'map_meta_cap',
			fn( array $caps, string $cap, int $user_id, array $args ): array => 'delete_post' === $cap && (int) ( $args[0] ?? 0 ) === $this->ids['company'] ? [ 'do_not_allow' ] : $caps,
			10,
			4
		);
		$ids     = $this->ids;
		$replace = static fn( string $item ): string => (string) preg_replace_callback( '/\{(\w+)\}/', static fn( array $m ): string => (string) $ids[ $m[1] ], $item );

		$this->start_core_bulk( 'trash', [] );
		unset( $_REQUEST['post'] );
		$_REQUEST['action'] = $action;
		$_REQUEST[ $field ] = is_array( $value ) ? array_map( $replace, $value ) : $replace( $value );
		Request::read();

		$this->assertSame( array_map( static fn( string $slug ): int => $ids[ $slug ], $expected ), Request::core_ids() );
	}

	/**
	 * Requests whose bulk-posts nonce core would refuse.
	 *
	 * @return array<string,array{string|null}>
	 */
	public static function refused_nonces(): array {
		return [
			'none'             => [ null ],
			'empty'            => [ '' ],
			'a wrong one'      => [ 'abcdef1234' ],
			'another action’s' => [ 'trash-post_1' ],
		];
	}

	/**
	 * @dataProvider refused_nonces
	 *
	 * @param string|null $nonce The nonce, or the action to make one for.
	 */
	public function test_a_selection_without_core_s_nonce_is_not_read( ?string $nonce ): void {
		foreach ( [ 'trash', 'edit' ] as $action ) {
			$this->start_core_bulk( $action, [ $this->ids['about'] ] );
			$_REQUEST['_wpnonce'] = 'trash-post_1' === $nonce ? wp_create_nonce( $nonce ) : $nonce;

			Request::read();

			$this->assertSame( [], Request::core_ids(), $action );
			$this->assertSame( [], Request::bulk_edit_ids(), $action );
		}
	}

	public function test_an_empty_value_is_read_as_core_reads_it_through_get_post(): void {
		// Core's get_post() reads an empty value as the current global post, and its untrash restores that post.
		$this->trash_raw( $this->ids['history'] );
		$this->trash_raw( $this->ids['about'] );
		$GLOBALS['post'] = get_post( $this->ids['history'] );

		try {
			$this->start_core_bulk( 'untrash', [ 0, $this->ids['about'] ] );
			$this->assertSame( [ $this->ids['history'], $this->ids['about'] ], Request::core_ids() );
		} finally {
			unset( $GLOBALS['post'] );
		}
	}

	public function test_a_restore_passes_no_page_over_for_being_edited(): void {
		update_post_meta( $this->ids['team'], '_edit_lock', time() . ':' . self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->trash_raw( $this->ids['about'] );
		$this->trash_raw( $this->ids['team'] );

		$this->start_core_bulk( 'untrash', [ $this->ids['about'], $this->ids['team'] ] );

		$this->assertSame( [ $this->ids['about'], $this->ids['team'] ], Request::core_ids(), 'Core’s untrash loop has no lock check.' );
		$this->untrash_raw( $this->ids['about'] );
		$this->untrash_raw( $this->ids['team'] );
		$this->start_core_bulk( 'trash', [ $this->ids['about'], $this->ids['team'] ] );
		$this->assertSame( [ $this->ids['about'] ], Request::core_ids() );
	}

	public function test_the_selection_is_read_once_on_the_list_s_load_before_core_s_loop_changes_it(): void {
		$this->assertSame( 10, has_action( 'load-edit.php', [ Request::class, 'read' ] ), 'The plugin reads it on load-edit.php.' );

		$this->start_core_bulk( 'trash', [ $this->ids['history'], $this->ids['leadership'] ] );
		$this->trash_raw( $this->ids['history'] );

		$this->assertSame( [ $this->ids['history'], $this->ids['leadership'] ], Request::core_ids(), 'Core trashing the first page doesn’t make it one core stops at.' );
	}

	public function test_reads_the_selection_of_a_bulk_edit_in_its_order(): void {
		$this->start_core_bulk( 'edit', [ 13, 12, 13 ] );
		$this->assertSame( [ 13, 12 ], Request::bulk_edit_ids() );
		$this->assertSame( [], Request::core_ids(), 'No trash or restore.' );

		unset( $_REQUEST['bulk_edit'] );
		Request::read();
		$this->assertSame( [], Request::bulk_edit_ids(), 'Not the Bulk Edit form.' );
	}

	public function test_a_bulk_edit_reads_its_selection_as_core_does(): void {
		$this->start_core_bulk( 'edit', [] );
		$_REQUEST['post'] = [ '-' . $this->ids['history'], (string) $this->ids['about'], '0', 'abc', '<b>' . $this->ids['team'] . '</b>' ];
		Request::read();

		$this->assertSame( [ $this->ids['about'] ], Request::bulk_edit_ids(), 'Core reads -history as -history, which names no page, and <b>team</b> as 0.' );
	}

	public function test_the_filter_button_runs_no_bulk_action(): void {
		foreach ( [ 'trash', 'edit' ] as $action ) {
			$this->start_core_bulk( $action, [ $this->ids['about'] ] );
			$_REQUEST['filter_action'] = 'Filter';
			Request::read();

			$this->assertSame( [], Request::core_ids(), $action );
			$this->assertSame( [], Request::bulk_edit_ids(), $action );
			$this->end_core_bulk();
		}
	}
}
