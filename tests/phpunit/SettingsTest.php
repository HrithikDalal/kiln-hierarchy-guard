<?php
/**
 * Tests for reading and sanitizing the settings.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Settings;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Settings
 */
final class SettingsTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings::OPTION );
	}

	public function tear_down(): void {
		unregister_post_type( 'hg_docs' );
		unregister_post_type( 'hg_later' );
		Post_Types::reset();
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	public function test_defaults_when_nothing_is_stored(): void {
		$this->assertNull( Settings::post_types() );
		$this->assertSame( Settings::POLICY_REPARENT, Settings::saved_trash_policy() );
		$this->assertSame( Settings::POLICY_REPARENT, Settings::trash_policy() );
		$this->assertSame( Settings::MODE_HANDLE, Settings::mode() );
		$this->assertFalse( Settings::only_warns() );
		$this->assertFalse( Settings::serve_redirects() );
	}

	/**
	 * Stored settings and the mode they are read as.
	 *
	 * @return array<string,array{0:mixed,1:string}> Stored option and mode.
	 */
	public static function stored_modes(): array {
		return [
			'no mode, redirects on'              => [ [ 'serve_redirects' => true ], 'redirect' ],
			'no mode, redirects off'             => [ [ 'serve_redirects' => false ], 'handle' ],
			'no mode, redirects never saved'     => [ [ 'trash_policy' => 'keep' ], 'handle' ],
			'no array'                           => [ 'garbage', 'handle' ],
			'warn'                               => [ [ 'mode' => 'warn' ], 'warn' ],
			'handle'                             => [ [ 'mode' => 'handle' ], 'handle' ],
			'redirect'                           => [ [ 'mode' => 'redirect' ], 'redirect' ],
			'warn, redirects off'                => [
				[
					'mode'            => 'warn',
					'serve_redirects' => false,
				],
				'warn',
			],
			'warn, though redirects are on'      => [
				[
					'mode'            => 'warn',
					'serve_redirects' => true,
				],
				'redirect',
			],
			'handle, though redirects are on'    => [
				[
					'mode'            => 'handle',
					'serve_redirects' => true,
				],
				'redirect',
			],
			'redirect, though redirects are off' => [
				[
					'mode'            => 'redirect',
					'serve_redirects' => false,
				],
				'handle',
			],
			'warn, redirects unreadable'         => [
				[
					'mode'            => 'warn',
					'serve_redirects' => 'yes',
				],
				'warn',
			],
			'an unknown mode, redirects on'      => [
				[
					'mode'            => 'explode',
					'serve_redirects' => true,
				],
				'redirect',
			],
			'a list as the mode, redirects off'  => [ [ 'mode' => [ 'redirect' ] ], 'handle' ],
		];
	}

	/**
	 * @dataProvider stored_modes
	 *
	 * @param mixed  $stored Stored option.
	 * @param string $mode   Expected mode.
	 */
	public function test_the_mode_is_read_from_its_key_unless_the_redirects_setting_disagrees( $stored, string $mode ): void {
		$raw = static fn() => $stored;
		add_filter( 'pre_option_' . Settings::OPTION, $raw );

		$this->assertSame( $mode, Settings::mode() );
		$this->assertSame( 'redirect' === $mode, Settings::serve_redirects(), 'Follows from the mode.' );
		$this->assertSame( 'warn' === $mode, Settings::only_warns() );
		remove_filter( 'pre_option_' . Settings::OPTION, $raw );
	}

	/**
	 * Saved mode, the value that other code gives serve_redirects, and the mode
	 * after it.
	 *
	 * @return array<string,array{0:string,1:bool,2:string}>
	 */
	public static function changed_redirects(): array {
		return [
			'on under handle'    => [ 'handle', true, 'redirect' ],
			'on under warn'      => [ 'warn', true, 'redirect' ],
			'off under redirect' => [ 'redirect', false, 'handle' ],
			'off under warn'     => [ 'warn', false, 'warn' ],
		];
	}

	/**
	 * @dataProvider changed_redirects
	 *
	 * @param string $saved Saved mode.
	 * @param bool   $serve New value of serve_redirects.
	 * @param string $mode  Expected mode.
	 */
	public function test_redirects_changed_by_a_write_that_is_not_sanitized_select_the_mode( string $saved, bool $serve, string $mode ): void {
		update_option( Settings::OPTION, [ 'mode' => $saved ] );
		$written = array_merge( get_option( Settings::OPTION ), [ 'serve_redirects' => $serve ] );
		$this->store_raw( $written );

		$this->assertSame( $mode, Settings::mode() );
		$this->assertSame( $written, get_option( Settings::OPTION ), 'Reading writes nothing.' );

		update_option( Settings::OPTION, [ 'trash_policy' => 'keep' ] );
		$this->assertSame( [ $mode, 'redirect' === $mode ], [ get_option( Settings::OPTION )['mode'], get_option( Settings::OPTION )['serve_redirects'] ], 'The next save stores both in agreement.' );
	}

	/**
	 * @dataProvider changed_redirects
	 *
	 * @param string $saved Saved mode.
	 * @param bool   $serve Filtered value of serve_redirects.
	 * @param string $mode  Expected mode.
	 */
	public function test_redirects_changed_by_a_filter_on_the_option_select_the_mode( string $saved, bool $serve, string $mode ): void {
		update_option(
			Settings::OPTION,
			[
				'mode'         => $saved,
				'trash_policy' => 'keep',
			]
		);
		$filter = static fn( array $value ): array => array_merge( $value, [ 'serve_redirects' => $serve ] );
		add_filter( 'option_' . Settings::OPTION, $filter );

		$this->assertSame( $mode, Settings::mode() );
		remove_filter( 'option_' . Settings::OPTION, $filter );
		$this->assertSame( $saved, Settings::mode() );
	}

	public function test_reading_the_mode_of_an_updated_site_writes_nothing(): void {
		$this->store_raw( [ 'serve_redirects' => true ] );

		$this->assertSame( Settings::MODE_REDIRECT, Settings::mode() );
		$this->assertSame( [ 'serve_redirects' => true ], get_option( Settings::OPTION ) );
	}

	/**
	 * Stored settings, a submitted change, and the saved mode.
	 *
	 * @return array<string,array{0:array<string,mixed>,1:array<string,mixed>,2:string}>
	 */
	public static function saved_modes(): array {
		$option = static fn( string $mode ): array => [
			'mode'            => $mode,
			'serve_redirects' => 'redirect' === $mode,
		];
		return [
			'the form selects another mode'               => [ $option( 'handle' ), [ 'mode' => 'warn' ], 'warn' ],
			'the form leaves redirects on'                => [ $option( 'warn' ), [ 'mode' => 'redirect' ], 'redirect' ],
			'the form selects a mode on an updated site'  => [ [ 'serve_redirects' => true ], [ 'mode' => 'handle' ], 'handle' ],
			'another key on an updated site'              => [ [ 'serve_redirects' => true ], [ 'trash_policy' => 'keep' ], 'redirect' ],
			'code turns redirects on'                     => [ $option( 'handle' ), [ 'serve_redirects' => true ] + $option( 'handle' ), 'redirect' ],
			'code turns redirects on under only warn'     => [ $option( 'warn' ), [ 'serve_redirects' => true ] + $option( 'warn' ), 'redirect' ],
			'code turns redirects off'                    => [ $option( 'redirect' ), [ 'serve_redirects' => false ] + $option( 'redirect' ), 'handle' ],
			'code turns redirects off without the mode'   => [ $option( 'redirect' ), [ 'serve_redirects' => '0' ], 'handle' ],
			'code repeats redirects off under only warn'  => [ $option( 'warn' ), [ 'serve_redirects' => false ], 'warn' ],
			'a changed mode wins over changed redirects'  => [
				$option( 'handle' ),
				[
					'mode'            => 'warn',
					'serve_redirects' => true,
				],
				'warn',
			],
			'a changed mode wins over repeated redirects' => [ $option( 'redirect' ), [ 'mode' => 'warn' ] + $option( 'redirect' ), 'warn' ],
			'an unknown mode'                             => [ $option( 'warn' ), [ 'mode' => 'explode' ], 'warn' ],
			'a list as the mode'                          => [ $option( 'warn' ), [ 'mode' => [ 'redirect' ] ], 'warn' ],
			'the mode in capitals'                        => [ $option( 'warn' ), [ 'mode' => 'REDIRECT' ], 'redirect' ],
			'an unknown mode with changed redirects'      => [
				$option( 'handle' ),
				[
					'mode'            => 'explode',
					'serve_redirects' => true,
				],
				'redirect',
			],
		];
	}

	/**
	 * @dataProvider saved_modes
	 *
	 * @param array<string,mixed> $stored Stored settings.
	 * @param array<string,mixed> $input  Submitted settings.
	 * @param string              $mode   Expected mode.
	 */
	public function test_a_changed_mode_wins_and_else_changed_redirects_set_it( array $stored, array $input, string $mode ): void {
		$this->store_raw( $stored );

		update_option( Settings::OPTION, $input );

		$saved = get_option( Settings::OPTION );
		$this->assertSame( $mode, $saved['mode'] ?? null );
		$this->assertSame( 'redirect' === $mode, $saved['serve_redirects'], 'Always written along with the mode.' );
		$this->assertSame( $mode, Settings::mode() );
	}

	public function test_the_first_save_of_a_mode_is_kept(): void {
		$this->assertFalse( get_option( Settings::OPTION, false ), 'Precondition: core sanitizes a new option twice.' );

		update_option( Settings::OPTION, [ 'mode' => 'redirect' ] );

		$this->assertSame( Settings::MODE_REDIRECT, Settings::mode() );
		$this->assertTrue( get_option( Settings::OPTION )['serve_redirects'] );
	}

	public function test_selecting_only_warn_keeps_the_trash_policy(): void {
		update_option( Settings::OPTION, [ 'trash_policy' => 'trash_children' ] );
		update_option(
			Settings::OPTION,
			[
				'mode'         => 'warn',
				'trash_policy' => 'trash_children',
			]
		);

		$this->assertSame( 'trash_children', Settings::saved_trash_policy() );
	}

	/**
	 * Stores the option without the sanitize callback, as an earlier version did.
	 *
	 * @param array<string,mixed> $value Option value.
	 */
	private function store_raw( array $value ): void {
		remove_filter( 'sanitize_option_' . Settings::OPTION, [ Settings::class, 'sanitize' ] );
		update_option( Settings::OPTION, $value );
		add_filter( 'sanitize_option_' . Settings::OPTION, [ Settings::class, 'sanitize' ] );
	}

	public function test_each_mode_has_its_label_in_the_setting_s_order(): void {
		$this->assertSame( [ 'warn', 'handle', 'redirect' ], Settings::MODES );
		$this->assertSame( [ 'Only warn', 'Warn and list the redirects to add', 'Warn and redirect automatically' ], array_map( [ Settings::class, 'mode_label' ], Settings::MODES ) );
	}

	public function test_stored_values_override_defaults(): void {
		update_option(
			Settings::OPTION,
			[
				'serve_redirects' => true,
				'trash_policy'    => Settings::POLICY_TRASH_CHILDREN,
			]
		);
		$this->assertTrue( Settings::serve_redirects() );
		$this->assertSame( Settings::POLICY_TRASH_CHILDREN, Settings::trash_policy() );
		$this->assertNull( Settings::post_types(), 'Keys that were never saved keep their defaults.' );
	}

	public function test_each_setting_is_read_by_its_own_typed_accessor(): void {
		$this->register_docs();
		update_option(
			Settings::OPTION,
			[
				'post_types'      => [ 'page' ],
				'trash_policy'    => 'keep',
				'serve_redirects' => true,
			]
		);
		$filter = static fn(): string => 'trash_children';
		add_filter( 'kiln_hierarchy_guard_default_trash_policy', $filter );

		$this->assertSame( [ 'page' ], Settings::post_types() );
		$this->assertSame( 'keep', Settings::saved_trash_policy(), 'As saved, before the filter.' );
		$this->assertSame( 'trash_children', Settings::trash_policy(), 'After the filter.' );
		$this->assertTrue( Settings::serve_redirects() );
		remove_filter( 'kiln_hierarchy_guard_default_trash_policy', $filter );
		$this->assertSame( [ 'mode', 'post_types', 'trash_policy', 'serve_redirects' ], [ Settings::KEY_MODE, Settings::KEY_POST_TYPES, Settings::KEY_TRASH_POLICY, Settings::KEY_SERVE_REDIRECTS ], 'The stored keys.' );
	}

	public function test_sanitize_normalizes_input(): void {
		// With a second post type, the selection of only pages is a partial selection.
		register_post_type(
			'hg_docs',
			[
				'public'       => true,
				'hierarchical' => true,
			]
		);
		$clean = Settings::sanitize(
			[
				'post_types'      => [ 'page', 'bogus', '<script>' ],
				'trash_policy'    => 'nonsense',
				'serve_redirects' => '1',
			]
		);
		$this->assertSame( [ 'page' ], $clean['post_types'] );
		$this->assertSame( Settings::POLICY_REPARENT, $clean['trash_policy'] );
		$this->assertTrue( $clean['serve_redirects'] );
	}

	/**
	 * Stored values that sanitize() can't return, and how each is read.
	 *
	 * @return array<string,array{0:string,1:mixed,2:array{0:string[]|null,1:string,2:bool}}> Key, stored value, and the results of post_types(), saved_trash_policy() and serve_redirects().
	 */
	public static function stored_shapes(): array {
		$defaults = [ null, 'reparent', false ];
		return [
			'serving: true'            => [ 'serve_redirects', true, [ null, 'reparent', true ] ],
			'serving: false'           => [ 'serve_redirects', false, $defaults ],
			'serving: the string 1'    => [ 'serve_redirects', '1', $defaults ],
			'serving: the number 1'    => [ 'serve_redirects', 1, $defaults ],
			'serving: the string true' => [ 'serve_redirects', 'true', $defaults ],
			'policy: a known one'      => [ 'trash_policy', 'keep', [ null, 'keep', false ] ],
			'policy: the number 5'     => [ 'trash_policy', 5, $defaults ],
			'policy: null'             => [ 'trash_policy', null, $defaults ],
			'policy: unknown'          => [ 'trash_policy', 'delete', $defaults ],
			'policy: a list'           => [ 'trash_policy', [ 'keep' ], $defaults ],
			'types: a list of names'   => [ 'post_types', [ 'page' ], [ [ 'page' ], 'reparent', false ] ],
			'types: none'              => [ 'post_types', [], [ [], 'reparent', false ] ],
			'types: every one'         => [ 'post_types', null, $defaults ],
			'types: a string'          => [ 'post_types', 'page', $defaults ],
			'types: the number 5'      => [ 'post_types', 5, $defaults ],
			'types: a number in it'    => [ 'post_types', [ 'page', 5 ], $defaults ],
			'types: keyed by name'     => [ 'post_types', [ 'a' => 'page' ], $defaults ],
		];
	}

	/**
	 * @dataProvider stored_shapes
	 *
	 * @param string                                        $key    Key of the setting.
	 * @param mixed                                         $stored Stored value.
	 * @param array{0:string[]|null,1:string,2:bool}        $read   Results of the three methods.
	 */
	public function test_a_stored_value_is_read_only_in_the_shape_a_save_writes( string $key, $stored, array $read ): void {
		$this->register_docs();
		$raw = static fn(): array => [ $key => $stored ];
		add_filter( 'pre_option_' . Settings::OPTION, $raw );

		$this->assertSame( $read, [ Settings::post_types(), Settings::saved_trash_policy(), Settings::serve_redirects() ], 'A TypeError fails the test too.' );
		$this->assertFalse( Settings::overridden( Settings::KEY_TRASH_POLICY ), 'No code changes the policy.' );
		$this->assertFalse( Settings::overridden( Settings::KEY_POST_TYPES ), 'No code changes the types.' );
		remove_filter( 'pre_option_' . Settings::OPTION, $raw );
	}

	/**
	 * Submitted values and the saved value. The stored settings have only pages,
	 * the "keep" policy, and redirects turned off.
	 *
	 * @return array<string,array{0:array<string,mixed>,1:string,2:mixed}> Submitted values, key of the setting, and saved value.
	 */
	public static function crafted_inputs(): array {
		return [
			'types: a string'          => [ [ 'post_types' => 'hg_docs' ], 'post_types', [ 'page' ] ],
			'types: true'              => [ [ 'post_types' => true ], 'post_types', [ 'page' ] ],
			'types: a nested list'     => [ [ 'post_types' => [ [ 'hg_docs' ] ] ], 'post_types', [ 'page' ] ],
			'types: a number in it'    => [ [ 'post_types' => [ 'hg_docs', 5 ] ], 'post_types', [ 'page' ] ],
			'types: absent'            => [ [ 'trash_policy' => 'keep' ], 'post_types', [ 'page' ] ],
			'types: wrong case'        => [ [ 'post_types' => [ 'HG_DOCS' ] ], 'post_types', [ 'hg_docs' ] ],
			'types: slashed'           => [ [ 'post_types' => [ 'hg\\_docs' ] ], 'post_types', [ 'hg_docs' ] ],
			'types: sent twice'        => [ [ 'post_types' => [ '', 'hg_docs', 'hg_docs' ] ], 'post_types', [ 'hg_docs' ] ],
			'types: an unknown one'    => [ [ 'post_types' => [ '', 'hg_docs', 'bogus' ] ], 'post_types', [ 'hg_docs' ] ],
			'types: an empty list'     => [ [ 'post_types' => [] ], 'post_types', [] ],
			'types: none ticked'       => [ [ 'post_types' => [ '' ] ], 'post_types', [] ],
			'types: every one ticked'  => [ [ 'post_types' => [ '', 'page', 'hg_docs' ] ], 'post_types', null ],
			'types: null'              => [ [ 'post_types' => null ], 'post_types', null ],
			'policy: unknown'          => [ [ 'trash_policy' => 'delete' ], 'trash_policy', 'keep' ],
			'policy: a list'           => [ [ 'trash_policy' => [ 'trash_children' ] ], 'trash_policy', 'keep' ],
			'policy: a nested list'    => [ [ 'trash_policy' => [ [ 'trash_children' ] ] ], 'trash_policy', 'keep' ],
			'policy: empty'            => [ [ 'trash_policy' => '' ], 'trash_policy', 'keep' ],
			'policy: null'             => [ [ 'trash_policy' => null ], 'trash_policy', 'keep' ],
			'policy: true'             => [ [ 'trash_policy' => true ], 'trash_policy', 'keep' ],
			'policy: absent'           => [ [ 'post_types' => [ '' ] ], 'trash_policy', 'keep' ],
			'policy: wrong case'       => [ [ 'trash_policy' => 'TRASH_CHILDREN' ], 'trash_policy', 'trash_children' ],
			'policy: slashed'          => [ [ 'trash_policy' => 'trash\\_children' ], 'trash_policy', 'trash_children' ],
			'policy: a known one'      => [ [ 'trash_policy' => 'reparent' ], 'trash_policy', 'reparent' ],
			'serving: off'             => [ [ 'serve_redirects' => 'off' ], 'serve_redirects', false ],
			'serving: no'              => [ [ 'serve_redirects' => 'no' ], 'serve_redirects', false ],
			'serving: yes'             => [ [ 'serve_redirects' => 'yes' ], 'serve_redirects', false ],
			'serving: a list'          => [ [ 'serve_redirects' => [ '1' ] ], 'serve_redirects', false ],
			'serving: an empty string' => [ [ 'serve_redirects' => '' ], 'serve_redirects', false ],
			'serving: 2'               => [ [ 'serve_redirects' => 2 ], 'serve_redirects', false ],
			'serving: the form\'s 1'   => [ [ 'serve_redirects' => '1' ], 'serve_redirects', true ],
			'serving: wrong case'      => [ [ 'serve_redirects' => 'TRUE' ], 'serve_redirects', true ],
			'serving: the number 1'    => [ [ 'serve_redirects' => 1 ], 'serve_redirects', true ],
			'serving: true'            => [ [ 'serve_redirects' => true ], 'serve_redirects', true ],
			'serving: false'           => [ [ 'serve_redirects' => 'false' ], 'serve_redirects', false ],
			'serving: the form\'s 0'   => [ [ 'serve_redirects' => '0' ], 'serve_redirects', false ],
			'serving: absent'          => [ [ 'trash_policy' => 'keep' ], 'serve_redirects', false ],
		];
	}

	/**
	 * @dataProvider crafted_inputs
	 *
	 * @param array<string,mixed> $input Submitted values.
	 * @param string              $key   Key of the setting.
	 * @param mixed               $saved Saved value.
	 */
	public function test_each_setting_is_read_at_the_save_and_a_value_it_cannot_read_keeps_the_stored_one( array $input, string $key, $saved ): void {
		$this->register_docs();
		update_option(
			Settings::OPTION,
			[
				'post_types'      => [ 'page' ],
				'trash_policy'    => 'keep',
				'serve_redirects' => false,
			]
		);

		$this->assertSame( $saved, Settings::sanitize( $input )[ $key ], 'A PHP warning fails the test too.' );
	}

	public function test_a_value_a_save_cannot_read_keeps_serving_on_when_it_is_on(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );

		$this->assertTrue( Settings::sanitize( [ 'serve_redirects' => 'off' ] )['serve_redirects'] );
		$this->assertTrue( Settings::sanitize( [ 'trash_policy' => 'keep' ] )['serve_redirects'], 'A save that leaves the key out keeps it as stored.' );
		$this->assertFalse( Settings::sanitize( [ 'serve_redirects' => '0' ] )['serve_redirects'], 'A value it can read turns it off: the unticked box\'s 0.' );
	}

	public function test_with_nothing_stored_a_value_a_save_cannot_read_gets_the_default(): void {
		$this->assertFalse( get_option( Settings::OPTION, false ), 'Precondition: the option was never saved.' );

		$this->assertSame(
			[
				'mode'            => 'handle',
				'post_types'      => null,
				'trash_policy'    => 'reparent',
				'serve_redirects' => false,
			],
			Settings::sanitize(
				[
					'post_types'      => 'page',
					'trash_policy'    => 'delete',
					'serve_redirects' => 'off',
				]
			)
		);
	}

	public function test_sanitize_reads_the_string_false_as_off(): void {
		$this->assertFalse( Settings::sanitize( [ 'serve_redirects' => 'false' ] )['serve_redirects'] );
	}

	public function test_update_option_outside_admin_runs_the_sanitize_callback(): void {
		$this->assertFalse( is_admin(), 'Precondition: a WP-CLI or REST write, not a Settings screen save.' );
		$input = [
			'serve_redirects' => 'false',
			'trash_policy'    => 'nonsense',
		];

		update_option( Settings::OPTION, $input );

		$this->assertSame(
			[
				'mode'            => 'handle',
				'post_types'      => null,
				'trash_policy'    => 'reparent',
				'serve_redirects' => false,
			],
			get_option( Settings::OPTION ),
			'Every type, the default policy, and serving off.'
		);
		$this->assertFalse( Settings::serve_redirects() );
	}

	public function test_every_type_checked_keeps_the_all_types_default(): void {
		register_post_type(
			'hg_docs',
			[
				'public'       => true,
				'hierarchical' => true,
			]
		);
		$every = [ '', 'page', 'hg_docs' ];
		$this->assertNull( Settings::sanitize( [ 'post_types' => $every ] )['post_types'] );

		update_option( Settings::OPTION, [ 'post_types' => $every ] );
		register_post_type(
			'hg_later',
			[
				'public'       => true,
				'hierarchical' => true,
			]
		);
		$this->assertContains( 'hg_later', Post_Types::supported(), 'A type registered after saving with every box checked is supported.' );
	}

	/**
	 * Stores a selection of Pages and Docs without the third post type, and then
	 * unregisters Docs.
	 *
	 * @param bool $both Whether to unregister the third post type too.
	 */
	private function store_pages_and_docs_then_deactivate_docs( bool $both ): void {
		$this->register_docs();
		register_post_type(
			'hg_later',
			[
				'public'       => true,
				'hierarchical' => true,
			]
		);
		Post_Types::reset();
		update_option( Settings::OPTION, [ 'post_types' => [ 'page', 'hg_docs' ] ] );
		$this->assertSame( [ 'page', 'hg_docs' ], Settings::post_types(), 'Precondition: a partial choice.' );
		unregister_post_type( 'hg_docs' );
		if ( $both ) {
			unregister_post_type( 'hg_later' );
		}
		Post_Types::reset();
	}

	public function test_a_save_keeps_a_ticked_type_that_is_not_registered_now(): void {
		$this->store_pages_and_docs_then_deactivate_docs( false );

		$this->assertSame( [ 'page', 'hg_docs' ], Settings::sanitize( [ 'post_types' => [ '', 'page' ] ] )['post_types'], 'The form can\'t show Docs, so it can\'t untick it.' );
	}

	public function test_a_save_with_every_type_on_offer_ticked_keeps_a_partial_choice_while_a_ticked_type_is_missing(): void {
		$this->store_pages_and_docs_then_deactivate_docs( true );

		$this->assertSame( [ 'page', 'hg_docs' ], Settings::sanitize( [ 'post_types' => [ '', 'page' ] ] )['post_types'], 'Not every type: the type left out stays out once its plugin is back.' );
		$this->assertSame( [ 'hg_docs' ], Settings::sanitize( [ 'post_types' => [ '' ] ] )['post_types'], 'Unticking every type on offer keeps the one the form can\'t show.' );
	}

	public function test_sanitize_without_checkboxes_means_none_selected(): void {
		// A hidden input submits an empty value when no checkbox is selected.
		$clean = Settings::sanitize( [ 'post_types' => [ '' ] ] );
		$this->assertSame( [], $clean['post_types'] );
		$this->assertFalse( $clean['serve_redirects'] );
	}

	public function test_sanitize_keeps_post_types_null_when_absent_or_null(): void {
		$this->assertNull( Settings::sanitize( [] )['post_types'], 'A missing key means every public hierarchical type.' );
		$this->assertNull( Settings::sanitize( [ 'post_types' => null ] )['post_types'], 'The registered default round-trips unchanged.' );
	}

	public function test_partial_write_keeps_every_type_supported(): void {
		$this->assertFalse( get_option( Settings::OPTION, false ), 'Precondition: the option was never saved.' );

		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		Post_Types::reset();

		$this->assertContains( 'page', Post_Types::supported() );
		$this->assertTrue( Settings::serve_redirects() );
	}

	public function test_a_save_it_cannot_read_at_all_keeps_every_stored_value(): void {
		$this->register_docs();
		$stored = [
			'mode'            => 'redirect',
			'post_types'      => [ 'page' ],
			'trash_policy'    => 'keep',
			'serve_redirects' => true,
		];
		update_option( Settings::OPTION, $stored );

		$this->assertSame( $stored, Settings::sanitize( 'garbage' ), 'Serving stays on, as the other two stay as stored.' );
		$this->assertSame( $stored, Settings::sanitize( null ) );
	}

	/**
	 * Registers a second public hierarchical post type.
	 */
	private function register_docs(): void {
		register_post_type(
			'hg_docs',
			[
				'public'       => true,
				'hierarchical' => true,
			]
		);
	}

	public function test_a_setting_is_overridden_while_a_filter_makes_it_act_otherwise_than_saved(): void {
		$this->register_docs();
		register_post_type(
			'hg_later',
			[
				'public'       => true,
				'hierarchical' => true,
			]
		);
		update_option(
			Settings::OPTION,
			[
				'post_types'      => [ 'page', 'hg_docs' ],
				'trash_policy'    => 'keep',
				'serve_redirects' => true,
			]
		);
		$this->assertFalse( Settings::overridden( Settings::KEY_POST_TYPES ), 'No filter: two of the three types, as saved.' );
		$this->assertFalse( Settings::overridden( Settings::KEY_TRASH_POLICY ), 'No filter: keep, as saved.' );
		$this->assertFalse( Settings::overridden( Settings::KEY_SERVE_REDIRECTS ), 'No filter changes it.' );
		$this->assertFalse( Settings::overridden( Settings::KEY_MODE ), 'No filter changes it.' );

		$same   = static fn(): string => 'keep';
		$policy = static fn(): string => 'trash_children';
		$order  = static fn( array $types ): array => array_reverse( $types );
		$types  = static fn( array $types ): array => array_merge( $types, [ 'hg_later' ] );
		add_filter( 'kiln_hierarchy_guard_default_trash_policy', $same );
		add_filter( 'kiln_hierarchy_guard_post_types', $order );
		Post_Types::reset();
		$this->assertFalse( Settings::overridden( Settings::KEY_TRASH_POLICY ), 'A filter that answers as saved.' );
		$this->assertFalse( Settings::overridden( Settings::KEY_POST_TYPES ), 'The same types in another order.' );
		add_filter( 'kiln_hierarchy_guard_default_trash_policy', $policy, 20 );
		add_filter( 'kiln_hierarchy_guard_post_types', $types, 20 );
		Post_Types::reset();
		$this->assertTrue( Settings::overridden( Settings::KEY_TRASH_POLICY ) );
		$this->assertTrue( Settings::overridden( Settings::KEY_POST_TYPES ) );
		remove_filter( 'kiln_hierarchy_guard_default_trash_policy', $same );
		remove_filter( 'kiln_hierarchy_guard_default_trash_policy', $policy, 20 );
		remove_filter( 'kiln_hierarchy_guard_post_types', $order );
		remove_filter( 'kiln_hierarchy_guard_post_types', $types, 20 );
	}

	public function test_asking_whether_an_unknown_setting_is_overridden_fails_loudly(): void {
		$this->expectException( \UnhandledMatchError::class );
		Settings::overridden( 'post_type' );
	}

	public function test_each_policy_has_its_label_and_description_in_the_setting_s_order(): void {
		$this->set_permalink_structure( '/%postname%/' );

		$this->assertSame(
			[
				'reparent'       => [
					'label'       => 'Move subpages up one level',
					'description' => 'Their URLs change.',
				],
				'trash_children' => [
					'label'       => 'Trash subpages too',
					'description' => 'Restoring their parent restores them with their original status.',
				],
				'keep'           => [
					'label'       => 'Leave subpages where they are',
					'description' => 'Their URLs will contain “__trashed” until you move them.',
				],
			],
			Settings::policy_copy()
		);
		$this->assertSame( Settings::POLICIES, array_keys( Settings::policy_copy() ), 'One entry for each policy, none other.' );
	}

	public function test_under_plain_permalinks_no_policy_s_description_names_a_url(): void {
		$this->set_permalink_structure( '' );

		$this->assertSame(
			[
				'reparent'       => '',
				'trash_children' => 'Restoring their parent restores them with their original status.',
				'keep'           => '',
			],
			array_map( static fn( array $copy ): string => $copy['description'], Settings::policy_copy() )
		);
	}

	public function test_default_trash_policy_filter(): void {
		$filter = static fn(): string => Settings::POLICY_KEEP;
		add_filter( 'kiln_hierarchy_guard_default_trash_policy', $filter );
		$this->assertSame( Settings::POLICY_KEEP, Settings::trash_policy() );
		remove_filter( 'kiln_hierarchy_guard_default_trash_policy', $filter );
	}

	public function test_invalid_filtered_policy_falls_back_to_default(): void {
		$filter = static fn(): string => 'explode';
		add_filter( 'kiln_hierarchy_guard_default_trash_policy', $filter );
		$this->assertSame( Settings::POLICY_REPARENT, Settings::trash_policy() );
		remove_filter( 'kiln_hierarchy_guard_default_trash_policy', $filter );
	}
}
