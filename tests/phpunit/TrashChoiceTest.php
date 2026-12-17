<?php
/**
 * The trash policy the Pages list dialog sends.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Admin\Trash_Choice;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Trash\Trash_Handler;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Admin\Trash_Choice
 */
final class TrashChoiceTest extends WP_UnitTestCase {

	use Trash_Fixtures;

	/**
	 * Page IDs.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings::OPTION );
		Post_Types::reset();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->ids = $this->make_tree();
		set_current_screen( 'edit-page' );
	}

	public function tear_down(): void {
		$_REQUEST = [];
		$_GET     = [];
		$_POST    = [];
		unset( $GLOBALS['pagenow'] );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Sets up a request from the row action's trash link.
	 *
	 * @param int    $post_id Page the link trashes.
	 * @param string $policy  Chosen policy.
	 * @param string $nonce   Nonce action, by default core's.
	 */
	private function row_request( int $post_id, string $policy, string $nonce = '' ): void {
		$GLOBALS['pagenow'] = 'post.php';
		$_REQUEST           = [
			'action'            => 'trash',
			'post'              => (string) $post_id,
			'_wpnonce'          => wp_create_nonce( '' !== $nonce ? $nonce : 'trash-post_' . $post_id ),
			Trash_Choice::PARAM => $policy,
		];
		// The link is a GET: every field is in the query.
		$_GET = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A test building the request.
	}

	public function test_the_row_link_s_choice_applies_to_its_page(): void {
		$this->row_request( $this->ids['about'], Settings::POLICY_KEEP );

		$this->assertSame( Settings::POLICY_KEEP, Trash_Choice::chosen( $this->ids['about'] ) );
		$this->assertSame( Settings::POLICY_KEEP, Trash_Handler::policy_for( get_post( $this->ids['about'] ) ), 'The plugin hooks the filter.' );
		$this->assertNull( Trash_Choice::chosen( $this->ids['team'] ), 'Another page keeps the default.' );
	}

	public function test_a_choice_without_core_s_nonce_is_ignored(): void {
		$this->row_request( $this->ids['about'], Settings::POLICY_KEEP, 'something-else' );

		$this->assertNull( Trash_Choice::chosen( $this->ids['about'] ) );
	}

	public function test_an_unknown_policy_is_ignored(): void {
		$this->row_request( $this->ids['about'], 'delete_everything' );

		$this->assertNull( Trash_Choice::chosen( $this->ids['about'] ) );
	}

	public function test_the_bulk_form_s_choice_applies_to_the_selected_pages(): void {
		$GLOBALS['pagenow'] = 'edit.php';
		$_REQUEST           = [
			'action'            => 'trash',
			'post'              => [ (string) $this->ids['about'], (string) $this->ids['history'] ],
			'_wpnonce'          => wp_create_nonce( 'bulk-posts' ),
			Trash_Choice::PARAM => Settings::POLICY_TRASH_CHILDREN,
		];

		$this->assertSame( Settings::POLICY_TRASH_CHILDREN, Trash_Choice::chosen( $this->ids['about'] ) );
		$this->assertNull( Trash_Choice::chosen( $this->ids['team'] ), 'Not selected.' );

		$_REQUEST['action'] = 'edit';
		$this->assertNull( Trash_Choice::chosen( $this->ids['about'] ), 'Not a trash.' );

		$_REQUEST['action']  = '-1';
		$_REQUEST['action2'] = 'trash';
		$this->assertNull( Trash_Choice::chosen( $this->ids['about'] ), 'Core reads only `action`, so this request trashes nothing.' );
	}

	public function test_a_bulk_selection_names_only_the_ids_it_lists(): void {
		$GLOBALS['pagenow'] = 'edit.php';
		$_REQUEST           = [
			'action'            => 'trash',
			'post'              => [ [ (string) $this->ids['about'] ], (string) $this->ids['history'] ],
			'_wpnonce'          => wp_create_nonce( 'bulk-posts' ),
			Trash_Choice::PARAM => 'KEEP',
		];

		$this->assertNull( Trash_Choice::chosen( $this->ids['about'] ), 'A list inside the selection does not name about: core reads it as post 1.' );
		$this->assertNull( Trash_Choice::chosen( $this->ids['history'] ), 'There is no post 1, so core stops there and never trashes history.' );

		$_REQUEST['post'] = [ (string) $this->ids['about'], (string) $this->ids['history'] ];
		$this->assertSame( Settings::POLICY_KEEP, Trash_Choice::chosen( $this->ids['history'] ) );
	}

	public function test_a_bulk_selection_leaves_out_a_page_someone_else_is_editing(): void {
		$GLOBALS['pagenow'] = 'edit.php';
		$_REQUEST           = [
			'action'            => 'trash',
			'post'              => [ (string) $this->ids['about'], (string) $this->ids['history'] ],
			'_wpnonce'          => wp_create_nonce( 'bulk-posts' ),
			Trash_Choice::PARAM => Settings::POLICY_KEEP,
		];
		update_post_meta( $this->ids['history'], '_edit_lock', time() . ':' . self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$this->assertSame( Settings::POLICY_KEEP, Trash_Choice::chosen( $this->ids['about'] ) );
		$this->assertNull( Trash_Choice::chosen( $this->ids['history'] ), 'Core passes over it, so this request never trashes it.' );
	}

	public function test_outside_the_two_screens_the_choice_is_ignored(): void {
		$this->row_request( $this->ids['about'], Settings::POLICY_KEEP );
		$GLOBALS['pagenow'] = 'admin-ajax.php';

		$this->assertNull( Trash_Choice::chosen( $this->ids['about'] ) );
	}

	public function test_a_trash_from_the_row_link_uses_the_chosen_policy(): void {
		$this->row_request( $this->ids['about'], Settings::POLICY_KEEP );

		wp_trash_post( $this->ids['about'] );

		$this->assertSame( $this->ids['about'], (int) get_post_field( 'post_parent', $this->ids['team'] ), 'Kept where it was.' );
	}

	/**
	 * Requests the dialog never sends, each a change to a row link's request
	 * for about with "keep": {about} and {nonce} stand for the page's ID and
	 * core's nonce for it, and null leaves the field out. A field is changed
	 * in the link's query, or, named "body:" first, sent in a POST body.
	 *
	 * @return array<string,array{array<string,mixed>,string|null}>
	 */
	public static function crafted_requests(): array {
		return [
			'the policy as a list'        => [ [ Trash_Choice::PARAM => [ 'keep' ] ], null ],
			'the policy as a nested list' => [ [ Trash_Choice::PARAM => [ [ 'keep' ] ] ], null ],
			'the policy in capitals'      => [ [ Trash_Choice::PARAM => 'KEEP' ], 'keep' ],
			'the policy slashed'          => [ [ Trash_Choice::PARAM => 'trash\\_children' ], 'trash_children' ],
			'the policy empty'            => [ [ Trash_Choice::PARAM => '' ], null ],
			'the policy left out'         => [ [ Trash_Choice::PARAM => null ], null ],
			'an unknown policy'           => [ [ Trash_Choice::PARAM => 'delete_everything' ], null ],
			'the page as a list'          => [ [ 'post' => [ '{about}' ] ], null ],
			'another page'                => [ [ 'post' => '1' ], null ],
			'the page as a negative ID'   => [ [ 'post' => '-{about}' ], null ],
			'the page only in a body'     => [
				[
					'post'      => null,
					'body:post' => '{about}',
				],
				null,
			],
			'the page as a body post_ID'  => [
				[
					'post'         => null,
					'body:post_ID' => '{about}',
				],
				'keep',
			],
			'a body post_ID that differs' => [ [ 'body:post_ID' => '1' ], null ],
			'the nonce as a list'         => [ [ '_wpnonce' => [ '{nonce}' ] ], null ],
			'the nonce left out'          => [ [ '_wpnonce' => null ], null ],
			'the action as a list'        => [ [ 'action' => [ 'trash' ] ], null ],
			'the action in capitals'      => [ [ 'action' => 'TRASH' ], 'keep' ],
			'the nonce padded'            => [ [ '_wpnonce' => ' {nonce} ' ], 'keep' ],
			'another action'              => [ [ 'action' => 'untrash' ], null ],
			'as the dialog sends it'      => [ [], 'keep' ],
		];
	}

	/**
	 * @dataProvider crafted_requests
	 *
	 * @param array<string,mixed> $changes  Fields changed in the row link's request.
	 * @param string|null         $expected The policy chosen for about.
	 */
	public function test_a_crafted_request_chooses_nothing_it_does_not_name( array $changes, ?string $expected ): void {
		$this->row_request( $this->ids['about'], Settings::POLICY_KEEP );
		$values = [
			'{about}' => (string) $this->ids['about'],
			'{nonce}' => wp_create_nonce( 'trash-post_' . $this->ids['about'] ),
		];
		foreach ( $changes as $name => $value ) {
			$body  = str_starts_with( $name, 'body:' );
			$field = $body ? substr( $name, 5 ) : $name;
			if ( null === $value ) {
				unset( $_REQUEST[ $field ], $_GET[ $field ] );
				continue;
			}
			$wrapped = [ $value ];
			array_walk_recursive(
				$wrapped,
				static function ( &$item ) use ( $values ): void {
					$item = is_string( $item ) ? strtr( $item, $values ) : $item;
				}
			);
			$_REQUEST[ $field ] = $wrapped[0];
			if ( $body ) {
				$_POST[ $field ] = $wrapped[0];
			} else {
				$_GET[ $field ] = $wrapped[0];
			}
		}

		$this->assertSame( $expected, Trash_Choice::chosen( $this->ids['about'] ) );
	}

	public function test_a_trash_sent_twice_keeps_the_choice_and_does_nothing_more(): void {
		$this->row_request( $this->ids['about'], Settings::POLICY_KEEP );
		wp_trash_post( $this->ids['about'] );

		$this->assertSame( Settings::POLICY_KEEP, Trash_Choice::chosen( $this->ids['about'] ), 'The same request asks the same.' );
		$this->assertFalse( wp_trash_post( $this->ids['about'] ), 'Core trashes a page once.' );
		$this->assertSame( $this->ids['about'], (int) get_post_field( 'post_parent', $this->ids['team'] ), 'Its subpages stay where the first request left them.' );
		$this->assertSame( 'publish', get_post_status( $this->ids['team'] ) );
	}

	public function test_an_explicit_choice_wins_over_other_filters(): void {
		add_filter( 'kiln_hierarchy_guard_trash_policy', static fn(): string => Settings::POLICY_REPARENT );
		$this->row_request( $this->ids['about'], Settings::POLICY_KEEP );

		$this->assertSame( Settings::POLICY_KEEP, Trash_Handler::policy_for( get_post( $this->ids['about'] ) ) );
	}
}
