<?php
/**
 * Reading core's bulk selection.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Trash\Request;
use WP_Post;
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
		unset( $_REQUEST['ids'], $_REQUEST['post'], $_REQUEST['media'] );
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
		$this->assertSame( [ $this->ids['about'], $this->ids['team'] ], Request::restored_ids() );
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
			'the selection as a string'      => [ 'trash', 'post', '{about}', [] ],
			'the ids as a list'              => [ 'untrash', 'ids', [ '{about}' ], [] ],
			'an action in capitals'          => [ 'TRASH', 'post', [ '{about}' ], [] ],
			'the action as a list'           => [ [ 'trash' ], 'post', [ '{about}' ], [] ],
			'a page already in the Trash'    => [ 'trash', 'post', [ '{about}', '{history}', '{leadership}' ], [ 'about' ], [ 'history' ] ],
			'a repeated ID'                  => [ 'trash', 'post', [ '{about}', '{history}', '{about}', '{leadership}' ], [ 'about', 'history' ] ],
			'a repeat someone else edits'    => [ 'trash', 'post', [ '{team}', '{about}', '{team}', '{history}' ], [ 'about', 'history' ] ],
			'a trashed page someone edits'   => [ 'trash', 'post', [ '{about}', '{team}', '{history}' ], [ 'about', 'history' ], [ 'team' ] ],
			'a restore of a page not in it'  => [ 'untrash', 'post', [ '{about}', '{history}', '{leadership}' ], [ 'about' ], [ 'about', 'leadership' ] ],
			'a repeated restore'             => [ 'untrash', 'ids', '{about},{about},{history}', [ 'about' ], [ 'about', 'history' ] ],
			'the media field'                => [ 'trash', 'media', [ '{about}', '{history}' ], [ 'about', 'history' ] ],
			'the media field as a string'    => [ 'trash', 'media', '{about}', [ 'about' ] ],
			'an empty media field'           => [ 'trash', 'media', '0', [] ],
			'markup around a checked row'    => [ 'trash', 'post', [ '<b>{about}</b>', '{history}' ], [] ],
			'markup around a media ID'       => [ 'trash', 'media', [ '<b>{about}</b>', '{history}' ], [] ],
			'a space before a media ID'      => [ 'trash', 'media', [ '{about}', ' {history}' ], [ 'about', 'history' ] ],
			'a space in the ids list'        => [ 'untrash', 'ids', '{about}, {team}', [ 'about', 'team' ], [ 'about', 'team' ] ],
			'markup in the ids list'         => [ 'untrash', 'ids', '{about},<b>{team}</b>', [ 'about' ], [ 'about', 'team' ] ],
		];
	}

	/**
	 * @dataProvider crafted_selections
	 *
	 * @param mixed    $action   The action field.
	 * @param string   $field    post, ids or media.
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
		$ids                = $this->ids;
		$replace            = static function ( $item ) use ( $ids ) {
			return is_string( $item ) ? preg_replace_callback( '/\{(\w+)\}/', static fn( array $m ): string => (string) $ids[ $m[1] ], $item ) : $item;
		};
		$GLOBALS['pagenow'] = 'edit.php';
		$_REQUEST['action'] = $action;
		$_REQUEST[ $field ] = is_array( $value ) ? array_map( $replace, $value ) : $replace( $value );

		$this->assertSame( array_map( static fn( string $slug ): int => $ids[ $slug ], $expected ), Request::core_ids() );
	}

	/**
	 * Selections with a value the plugin can't vouch for once it sanitizes
	 * it, though core may act on it: the pages core's loop acts on, the
	 * pages the plugin counts on, which stop before that value, and the
	 * pages in the Trash when the loop starts. Where core's get_post()
	 * reads letters after a number as that number's post, the last column
	 * is what the loop acts on instead.
	 *
	 * @return array<string,array{0:string,1:string,2:mixed,3:string[],4:string[],5:string[],6?:string[]}>
	 */
	public static function unvouched_selections(): array {
		return [
			'a leading zero in a media ID'  => [ 'trash', 'media', [ '{history}', '0{about}' ], [ 'history', 'about' ], [ 'history' ], [] ],
			'a number with a point'         => [ 'trash', 'media', [ '{history}', '{about}.0' ], [ 'history', 'about' ], [ 'history' ], [] ],
			// WordPress before 7.1 reads "12abc" as post 12, and core acts on the rest of the list; later versions stop there.
			'letters after a number in ids' => [ 'untrash', 'ids', '{about},{team}abc,{history}', [ 'about' ], [ 'about' ], [ 'about', 'team', 'history' ], [ 'about', 'team', 'history' ] ],
		];
	}

	/**
	 * @dataProvider unvouched_selections
	 *
	 * @param string        $action  The action field.
	 * @param string        $field   ids or media.
	 * @param mixed         $value   The selection.
	 * @param string[]      $core    Slugs of the pages core's loop acts on.
	 * @param string[]      $counted Slugs of the pages the plugin counts on.
	 * @param string[]      $trashed Slugs of the pages in the Trash when the loop starts.
	 * @param string[]|null $lenient Slugs of the pages core's loop acts on where get_post() reads "12abc" as post 12; null where it makes no difference.
	 */
	public function test_a_value_the_plugin_cannot_vouch_for_ends_what_it_counts_on( string $action, string $field, $value, array $core, array $counted, array $trashed, ?array $lenient = null ): void {
		// Core decides what counts as a post, and its answer for "12abc" changed in 7.1: ask it, rather than a version string.
		if ( null !== $lenient && get_post( $this->ids['team'] . 'abc' ) instanceof WP_Post ) {
			$core = $lenient;
		}
		foreach ( $trashed as $slug ) {
			$this->trash_raw( $this->ids[ $slug ] );
		}
		$ids     = $this->ids;
		$replace = static fn( string $item ): string => (string) preg_replace_callback( '/\{(\w+)\}/', static fn( array $m ): string => (string) $ids[ $m[1] ], $item );
		$value   = is_array( $value ) ? array_map( $replace, $value ) : $replace( $value );
		$values  = is_array( $value ) ? $value : explode( ',', $value );
		$read    = array_map( static fn( string $item ): int => (int) ( get_post( $item )->ID ?? 0 ), $values );

		$GLOBALS['pagenow'] = 'edit.php';
		$_REQUEST['action'] = $action;
		$_REQUEST[ $field ] = $value;

		$slugs = static fn( array $names ): array => array_map( static fn( string $slug ): int => $ids[ $slug ], $names );
		$stop  = array_search( 0, $read, true );
		$this->assertSame( $slugs( $core ), false === $stop ? $read : array_slice( $read, 0, $stop ), 'Core’s get_post() reads these values as those pages, and its loop stops at the first it finds no post for.' );
		$this->assertSame( $slugs( $counted ), Request::core_ids() );
	}

	public function test_the_loop_asks_about_each_page_by_its_integer_id(): void {
		$asked = [];
		add_filter(
			'map_meta_cap',
			static function ( array $caps, string $cap, int $user_id, array $args ) use ( &$asked ): array {
				if ( 'delete_post' === $cap ) {
					$asked[] = $args[0] ?? null;
				}
				return $caps;
			},
			10,
			4
		);
		$GLOBALS['pagenow'] = 'edit.php';
		$_REQUEST['action'] = 'trash';
		$_REQUEST['media']  = [ ' ' . $this->ids['about'], $this->ids['history'] . ' ' ];

		$this->assertSame( [ $this->ids['about'], $this->ids['history'] ], Request::core_ids() );
		$this->assertSame( [ $this->ids['about'], $this->ids['history'] ], $asked, 'Each capability check gets the ID as an integer.' );
	}

	public function test_a_media_value_the_plugin_cannot_vouch_for_never_reads_as_the_global_post(): void {
		// Core stops at "<b>x</b>": get_post() finds no post for it. Read as empty, it would be the global post.
		$GLOBALS['post']    = get_post( $this->ids['team'] );
		$GLOBALS['pagenow'] = 'edit.php';
		$_REQUEST['action'] = 'trash';
		$_REQUEST['media']  = [ (string) $this->ids['history'], '<b>x</b>', (string) $this->ids['about'] ];

		try {
			$this->assertNull( get_post( '<b>x</b>' ) );
			$this->assertSame( [ $this->ids['history'] ], Request::core_ids() );

			// Core reads 0 as the global post; the plugin can't vouch for that, so it stops there.
			$_REQUEST['media'] = [ (string) $this->ids['history'], '0', (string) $this->ids['about'] ];
			$this->assertSame( [ $this->ids['history'] ], Request::core_ids() );
		} finally {
			unset( $GLOBALS['post'] );
		}
	}

	public function test_core_s_media_field_comes_before_the_checked_rows_and_the_ids_list(): void {
		$GLOBALS['pagenow'] = 'edit.php';
		$_REQUEST['action'] = 'trash';
		$_REQUEST['media']  = [ (string) $this->ids['about'] ];
		$_REQUEST['ids']    = (string) $this->ids['team'];
		$_REQUEST['post']   = [ (string) $this->ids['team'], (string) $this->ids['history'] ];

		$this->assertSame( [ $this->ids['about'] ], Request::core_ids(), 'Core trashes only the page in media.' );

		$_REQUEST['media'] = [ (string) $this->ids['history'] ];
		$this->assertSame( [ $this->ids['history'] ], Request::core_ids(), 'A changed media field is read again.' );

		// get_post() would read "0" as the global post; core sees an empty field first and acts on nothing.
		$GLOBALS['post']   = get_post( $this->ids['history'] );
		$_REQUEST['media'] = '0';
		try {
			$this->assertSame( [], Request::core_ids(), 'An empty media field names nothing, and the other fields are not read.' );
		} finally {
			unset( $GLOBALS['post'] );
		}
	}

	public function test_an_empty_value_is_read_as_core_reads_it_through_get_post(): void {
		// Core's get_post() reads an empty value as the current global post, and its untrash restores that post.
		$this->trash_raw( $this->ids['history'] );
		$this->trash_raw( $this->ids['about'] );
		$GLOBALS['post']    = get_post( $this->ids['history'] );
		$GLOBALS['pagenow'] = 'edit.php';
		$_REQUEST['action'] = 'untrash';
		$_REQUEST['post']   = [ '0', (string) $this->ids['about'] ];

		try {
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
		$this->assertSame( [], Request::restored_ids(), 'Not a restore.' );
	}

	public function test_the_selection_is_read_on_the_list_s_load_before_core_s_loop_changes_it(): void {
		global $wp_filter;
		$registered = false;
		foreach ( $wp_filter['load-edit.php']->callbacks[10] ?? [] as $callback ) {
			$registered = $registered || [ Request::class, 'prime' ] === $callback['function'];
		}
		$this->assertTrue( $registered, 'The plugin reads it on load-edit.php.' );
		$GLOBALS['pagenow'] = 'edit.php';
		$_REQUEST['action'] = 'trash';
		$_REQUEST['post']   = [ (string) $this->ids['history'], (string) $this->ids['leadership'] ];

		Request::prime();
		$this->trash_raw( $this->ids['history'] );

		$this->assertSame( [ $this->ids['history'], $this->ids['leadership'] ], Request::core_ids(), 'Core trashing the first page doesn’t make it one core stops at.' );
	}

	public function test_a_selection_is_read_once_until_it_changes(): void {
		$checks = 0;
		add_filter(
			'map_meta_cap',
			static function ( array $caps, string $cap ) use ( &$checks ): array {
				if ( 'delete_post' === $cap ) {
					++$checks;
				}
				return $caps;
			},
			10,
			2
		);

		$this->start_core_bulk( 'trash', [ $this->ids['about'], $this->ids['team'] ] );
		Request::core_ids();
		Request::core_ids();

		$this->assertSame( 2, $checks, 'One check per page, for the first read only.' );
		$_REQUEST['post'] = [ (string) $this->ids['history'] ];
		$this->assertSame( [ $this->ids['history'] ], Request::core_ids(), 'A different selection is read again.' );
		$this->assertSame( 3, $checks );
	}

	public function test_reads_the_selection_of_a_bulk_edit_in_its_order(): void {
		$this->start_core_bulk( 'edit', [ 13, 12, 13 ] );
		$this->assertSame( [], Request::bulk_edit_ids(), 'Not the Bulk Edit form.' );

		$_REQUEST['bulk_edit'] = 'Update';
		$this->assertSame( [ 13, 12 ], Request::bulk_edit_ids() );
		$this->assertSame( [], Request::core_ids(), 'No trash or restore.' );

		$GLOBALS['pagenow'] = 'post.php';
		$this->assertSame( [], Request::bulk_edit_ids(), 'Only the list screen saves a selection.' );
	}

	public function test_a_bulk_edit_reads_its_selection_as_core_does(): void {
		$this->start_core_bulk( 'edit', [] );
		$_REQUEST['bulk_edit'] = 'Update';
		$_REQUEST['post']      = [ '-' . $this->ids['history'], (string) $this->ids['about'], '0', 'abc', '<b>' . $this->ids['team'] . '</b>' ];

		$this->assertSame( [ $this->ids['about'] ], Request::bulk_edit_ids(), 'Core reads -history as -history, which names no page, and <b>team</b> as 0.' );
	}

	public function test_a_bulk_edit_selection_is_read_once_until_it_changes(): void {
		$this->start_core_bulk( 'edit', range( 1, 999 ) );
		$_REQUEST['bulk_edit'] = 'Update';
		$this->assertSame( range( 1, 999 ), Request::bulk_edit_ids() );
		$this->assertSame( implode( ',', range( 1, 999 ) ), Request::bulk_edit_key() );

		// The IDs worked out from it are kept: what is kept is what comes back while the selection reads the same.
		$bulk = new \ReflectionProperty( Request::class, 'bulk' );
		$bulk->setAccessible( true );
		$kept        = $bulk->getValue();
		$kept['ids'] = [ 7 ];
		$bulk->setValue( null, $kept );
		$_REQUEST['post'] = array_map( static fn( int $id ): string => ' ' . $id, range( 1, 999 ) );

		for ( $i = 0; $i < 1998; $i++ ) {
			$ids = Request::bulk_edit_ids();
		}

		$this->assertSame( [ 7 ], $ids, 'A Bulk Edit of 999 pages asks twice per saved page; a selection that reads the same through intval() is worked out once.' );

		$_REQUEST['post'] = [ '5', '3', '5' ];
		$this->assertSame( [ 5, 3 ], Request::bulk_edit_ids(), 'A different selection is read again.' );
		$this->assertSame( '5,3', Request::bulk_edit_key() );
		unset( $_REQUEST['bulk_edit'] );
		$this->assertSame( [], Request::bulk_edit_ids(), 'Not the Bulk Edit form.' );
		$this->assertSame( '', Request::bulk_edit_key() );
	}

	public function test_other_screens_and_actions_are_ignored(): void {
		$this->start_core_bulk( 'edit', [ $this->ids['about'] ] );
		$this->assertSame( [], Request::core_ids(), 'Not a trash or untrash.' );

		$this->start_core_bulk( 'trash', [ $this->ids['about'] ] );
		$_REQUEST['filter_action'] = 'Filter';
		$this->assertSame( [], Request::core_ids(), 'The Filter button runs no bulk action.' );

		$this->end_core_bulk();
		$_REQUEST['action'] = 'trash';
		$_REQUEST['post']   = [ (string) $this->ids['about'] ];
		$this->assertSame( [], Request::core_ids(), 'Only the list screen loops over a selection.' );
	}
}
