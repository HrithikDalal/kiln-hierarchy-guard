<?php
/**
 * Tests for writing the root list and its overrides.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Option_Writer;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Read_Failed;
use KilnHierarchyGuard\Root_List;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Write_Failed;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Ledger
 * @covers \KilnHierarchyGuard\Root_List
 * @covers \KilnHierarchyGuard\Option_Writer
 */
final class RootListTest extends WP_UnitTestCase {

	private Ledger $ledger;

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings::OPTION );
		delete_option( Root_List::OPTION );
		delete_option( Root_List::TARGETS );
		Post_Types::reset();
		$this->set_permalink_structure( '/%postname%/' );
		$this->ledger = new Ledger();
	}

	public function tear_down(): void {
		remove_all_filters( 'query' );
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	public function test_adding_to_the_root_list_keeps_an_entry_another_request_added(): void {
		$this->ledger->record_root( 'page', 'one' );
		get_option( Root_List::OPTION );
		// Another request adds an entry.
		$this->store( Root_List::OPTION, [ 'page' => [ 'one', 'other' ] ] );

		$this->assertTrue( $this->ledger->record_root( 'page', 'two' ) );

		$this->assertSame( [ 'page' => [ 'one', 'other', 'two' ] ], $this->stored( Root_List::OPTION ) );
		$this->assertSame( 0, $this->ledger->find( 'page', 'other' ), 'Its subpages still redirect.' );
	}

	public function test_adding_to_the_root_list_does_not_bring_back_an_entry_another_request_deleted(): void {
		$this->ledger->record_root( 'page', 'one' );
		$this->ledger->record_root( 'page', 'deleted' );
		get_option( Root_List::OPTION );
		// Another request deletes an entry.
		$this->store( Root_List::OPTION, [ 'page' => [ 'one' ] ] );

		$this->ledger->record_root( 'page', 'two' );

		$this->assertSame( [ 'page' => [ 'one', 'two' ] ], $this->stored( Root_List::OPTION ) );
	}

	public function test_removing_from_the_root_list_keeps_an_entry_another_request_added(): void {
		$this->ledger->record_root( 'page', 'one' );
		$this->ledger->record_root( 'page', 'two' );
		get_option( Root_List::OPTION );
		$this->store( Root_List::OPTION, [ 'page' => [ 'one', 'two', 'other' ] ] );

		$this->assertTrue( $this->ledger->forget_root( 'page', 'one' ) );

		$this->assertSame( [ 'page' => [ 'two', 'other' ] ], $this->stored( Root_List::OPTION ) );
	}

	public function test_an_entry_another_request_removed_meanwhile_is_not_removed_twice(): void {
		$this->ledger->record_root( 'page', 'one' );
		$this->ledger->record_root( 'page', 'two' );
		get_option( Root_List::OPTION );
		$this->store( Root_List::OPTION, [ 'page' => [ 'two' ] ] );

		$this->assertFalse( $this->ledger->forget_root( 'page', 'one' ), 'Already gone: nothing removed here.' );
		$this->assertSame( [ 'page' => [ 'two' ] ], $this->stored( Root_List::OPTION ) );
	}

	public function test_setting_a_root_override_keeps_one_another_request_set(): void {
		$this->ledger->record_root( 'page', 'one' );
		$this->ledger->record_root( 'page', 'two' );
		$this->ledger->set_target( 'page', 'one', 0, '', 302 );
		get_option( Root_List::TARGETS );
		$this->store(
			Root_List::TARGETS,
			[
				'page' => [
					'one' => [
						'url'  => '',
						'code' => 302,
					],
					'two' => [
						'url'  => 'https://example.org/',
						'code' => 0,
					],
				],
			]
		);

		$this->ledger->set_target( 'page', 'one', 0, '', 301 );

		$this->assertSame(
			[
				'page' => [
					'one' => [
						'url'  => '',
						'code' => 301,
					],
					'two' => [
						'url'  => 'https://example.org/',
						'code' => 0,
					],
				],
			],
			$this->stored( Root_List::TARGETS )
		);
	}

	public function test_a_root_override_saved_while_its_entry_is_deleted_is_not_kept(): void {
		$this->ledger->record_root( 'page', 'one' );
		$this->ledger->record_root( 'page', 'two' );
		// Another request deletes the entry just before the override is stored.
		$delete = function ( string $sql ): string {
			if ( 1 === preg_match( '/^\s*INSERT\b/i', $sql ) && str_contains( $sql, Root_List::TARGETS ) ) {
				$this->store( Root_List::OPTION, [ 'page' => [ 'two' ] ] );
			}
			return $sql;
		};
		add_filter( 'query', $delete );
		$saved = $this->ledger->set_target( 'page', 'one', 0, 'https://example.org/', 0 );
		remove_filter( 'query', $delete );

		$this->assertFalse( $saved );
		$this->assertNull( $this->stored( Root_List::TARGETS ) );
	}

	public function test_a_new_root_entry_never_uses_an_override_left_over_from_a_deleted_one(): void {
		$this->ledger->record_root( 'page', 'one' );
		$this->ledger->set_target( 'page', 'one', 0, 'https://example.org/stale/', 0 );
		$fails = static fn( string $sql ): bool => 1 === preg_match( '/^\s*(?:UPDATE|DELETE)\b/i', $sql ) && str_contains( $sql, Root_List::TARGETS );
		// The failed removal is reported with a warning.
		add_filter( 'wp_trigger_error_trigger_error', '__return_false' );
		Harness::while_failing( $fails, fn() => $this->ledger->forget_root( 'page', 'one' ) );
		$this->assertNotNull( Root_List::target( 'page', 'one' ), 'Precondition: the override could not be removed.' );

		$failed = false;
		try {
			Harness::while_failing( $fails, fn() => $this->ledger->record_root( 'page', 'one' ) );
		} catch ( Write_Failed ) {
			$failed = true;
		}
		$this->assertTrue( $failed, 'It still can’t be removed.' );
		$this->assertFalse( Root_List::holds( 'page', 'one' ), 'So no entry is added.' );

		$this->assertTrue( $this->ledger->record_root( 'page', 'one' ) );
		$this->assertNull( Root_List::target( 'page', 'one' ) );
	}

	public function test_a_write_that_lands_between_the_read_and_the_write_is_kept(): void {
		global $wpdb;

		$this->ledger->record_root( 'page', 'one' );
		$landed = false;
		add_filter(
			'query',
			function ( string $sql ) use ( &$landed, $wpdb ): string {
				if ( ! $landed && 1 === preg_match( '/^\s*UPDATE\b/i', $sql ) && str_contains( $sql, Root_List::OPTION ) ) {
					$landed = true;
					// Another request writes after this one has read the row.
					$this->store( Root_List::OPTION, [ 'page' => [ 'one', 'other' ] ] );
				}
				return $sql;
			}
		);

		$this->ledger->record_root( 'page', 'two' );

		$this->assertTrue( $landed, 'Precondition: the other write landed in between.' );
		$this->assertSame( [ 'page' => [ 'one', 'other', 'two' ] ], $this->stored( Root_List::OPTION ) );
		$this->assertSame( [ 'page' => [ 'one', 'other', 'two' ] ], get_option( Root_List::OPTION ), 'This request reads what it stored.' );
	}

	public function test_the_first_entry_keeps_the_row_another_request_added_after_this_one_found_none(): void {
		$landed = false;
		add_filter(
			'query',
			function ( string $sql ) use ( &$landed ): string {
				if ( ! $landed && 1 === preg_match( '/^\s*INSERT\b/i', $sql ) && str_contains( $sql, Root_List::OPTION ) ) {
					$landed = true;
					// Another request adds the row after this one has found none.
					$this->add_row( Root_List::OPTION, [ 'page' => [ 'other' ] ] );
				}
				return $sql;
			}
		);

		$this->ledger->record_root( 'page', 'two' );

		$this->assertTrue( $landed, 'Precondition: the other write landed in between.' );
		$this->assertSame( [ 'page' => [ 'other', 'two' ] ], $this->stored( Root_List::OPTION ) );
		$this->assertSame( [ 'page' => [ 'other', 'two' ] ], get_option( Root_List::OPTION ), 'This request reads what it stored.' );
	}

	public function test_removing_the_last_override_keeps_one_another_request_set_after_this_one_read_the_row(): void {
		$this->ledger->record_root( 'page', 'one' );
		$this->ledger->record_root( 'page', 'two' );
		$this->ledger->set_target( 'page', 'one', 0, '', 302 );
		$both   = [
			'page' => [
				'one' => [
					'url'  => '',
					'code' => 302,
				],
				'two' => [
					'url'  => 'https://example.org/',
					'code' => 0,
				],
			],
		];
		$landed = false;
		add_filter(
			'query',
			function ( string $sql ) use ( &$landed, $both ): string {
				if ( ! $landed && 1 === preg_match( '/^\s*DELETE\b/i', $sql ) && str_contains( $sql, Root_List::TARGETS ) ) {
					$landed = true;
					// Another request adds an override after this one has read the row.
					$this->store( Root_List::TARGETS, $both );
				}
				return $sql;
			}
		);

		$this->ledger->set_target( 'page', 'one', 0, '', 0 );

		$this->assertTrue( $landed, 'Precondition: the other write landed in between.' );
		$this->assertSame(
			[
				'page' => [
					'two' => [
						'url'  => 'https://example.org/',
						'code' => 0,
					],
				],
			],
			$this->stored( Root_List::TARGETS )
		);
		$this->assertSame( 'https://example.org/', $this->ledger->target( 'page', 'two', 0 )['url'] ?? null, 'This request reads what it stored.' );
	}

	public function test_a_write_that_never_lands_fails_loudly_and_leaves_the_other_writes(): void {
		$this->ledger->record_root( 'page', 'one' );
		$other = 0;
		$busy  = false;
		add_filter(
			'query',
			function ( string $sql ) use ( &$other, &$busy ): string {
				if ( ! $busy && 1 === preg_match( '/^\s*UPDATE\b/i', $sql ) && str_contains( $sql, Root_List::OPTION ) ) {
					// Another request writes before each write of this one.
					$busy = true;
					++$other;
					$this->store( Root_List::OPTION, [ 'page' => [ 'one', 'other-' . $other ] ] );
					$busy = false;
				}
				return $sql;
			}
		);

		$thrown = null;
		try {
			$this->ledger->record_root( 'page', 'two' );
		} catch ( \RuntimeException $e ) {
			$thrown = $e->getMessage();
		}

		$this->assertSame( 'kiln_hierarchy_guard_root_paths was changed by other requests on every try; nothing was written.', $thrown, 'A write that never lands is not reported as written.' );
		$this->assertSame( 10, $other, 'Ten tries, each read afresh.' );
		$this->assertSame( [ 'page' => [ 'one', 'other-10' ] ], $this->stored( Root_List::OPTION ) );
	}

	public function test_the_first_entry_and_the_last_override_create_and_remove_the_row_this_request_reads(): void {
		$this->assertFalse( get_option( Root_List::OPTION ), 'Precondition: this request cached that there is no row.' );
		$this->assertFalse( get_option( Root_List::TARGETS ), 'Precondition: none here either.' );

		$this->ledger->record_root( 'page', 'one' );
		$this->ledger->set_target( 'page', 'one', 0, '', 302 );

		$this->assertSame( [ 'page' => [ 'one' ] ], get_option( Root_List::OPTION ) );
		$this->assertSame( 302, $this->ledger->target( 'page', 'one', 0 )['code'] );
		$this->assertSame( 'off', $this->autoload( Root_List::OPTION ), 'Not autoloaded.' );
		$this->assertSame( 'off', $this->autoload( Root_List::TARGETS ), 'Not autoloaded.' );

		$this->ledger->set_target( 'page', 'one', 0, '', 0 );

		$this->assertNull( $this->stored( Root_List::TARGETS ), 'The last override gone, the row goes too.' );
		$this->assertFalse( get_option( Root_List::TARGETS ) );
		$this->assertNull( $this->ledger->target( 'page', 'one', 0 ) );
	}

	public function test_a_reader_that_read_the_row_before_a_write_cannot_cache_the_old_row_after_it(): void {
		$this->ledger->record_root( 'page', 'one' );
		wp_cache_delete( Root_List::OPTION, 'options' );
		// Another request reads the row before the write.
		$late = $this->raw( Root_List::OPTION );

		// This request writes.
		$this->ledger->record_root( 'page', 'two' );
		// The other request caches the old row, like get_option() does.
		wp_cache_add( Root_List::OPTION, $late, 'options' );

		$this->assertSame( [ 'page' => [ 'one', 'two' ] ], get_option( Root_List::OPTION ) );
		$this->assertSame( 0, $this->ledger->find( 'page', 'two' ) );
	}

	public function test_a_reader_that_read_the_row_before_it_was_removed_cannot_cache_it_after(): void {
		$this->ledger->record_root( 'page', 'one' );
		$this->ledger->set_target( 'page', 'one', 0, '', 302 );
		wp_cache_delete( Root_List::TARGETS, 'options' );
		$late = $this->raw( Root_List::TARGETS );

		$this->ledger->set_target( 'page', 'one', 0, '', 0 );
		wp_cache_add( Root_List::TARGETS, $late, 'options' );

		$this->assertFalse( get_option( Root_List::TARGETS ) );
		$this->assertNull( $this->ledger->target( 'page', 'one', 0 ) );
	}

	public function test_a_reader_that_read_the_row_before_it_was_removed_cannot_cache_it_after_even_once_the_options_known_missing_are_forgotten(): void {
		$this->ledger->record_root( 'page', 'one' );
		$this->ledger->set_target( 'page', 'one', 0, '', 302 );
		wp_cache_delete( Root_List::TARGETS, 'options' );
		$late = $this->raw( Root_List::TARGETS );

		$this->ledger->set_target( 'page', 'one', 0, '', 0 );
		wp_cache_add( Root_List::TARGETS, $late, 'options' );
		// The list of missing options can be evicted from the cache or overwritten by another request.
		wp_cache_delete( 'notoptions', 'options' );

		$this->assertFalse( get_option( Root_List::TARGETS ) );
		$this->assertNull( $this->ledger->target( 'page', 'one', 0 ) );
	}

	public function test_a_read_of_the_root_list_that_fails_is_not_kept_as_no_row(): void {
		$this->ledger->record_root( 'page', 'one' );
		$this->ledger->set_target( 'page', 'one', 0, '', 302 );
		foreach ( [ Root_List::OPTION, Root_List::TARGETS ] as $option ) {
			// Remove the option from the cache.
			wp_cache_delete( $option, 'options' );
		}
		$read = static fn( string $query ): bool => str_contains( $query, "option_name = '" . Root_List::OPTION . "'" ) || str_contains( $query, "option_name = '" . Root_List::TARGETS . "'" );

		$failed = Harness::while_failing( $read, static fn(): array => [ Root_List::paths( 'page' ), Root_List::target( 'page', 'one' ) ] );

		$this->assertSame( [ [], null ], $failed, 'This request reads none.' );
		$missing = (array) wp_cache_get( 'notoptions', 'options' );
		$this->assertArrayNotHasKey( Root_List::OPTION, $missing, 'Not listed as having no row, which a persistent cache would keep.' );
		$this->assertArrayNotHasKey( Root_List::TARGETS, $missing );
		$this->assertSame( [ 'one' ], Root_List::paths( 'page' ), 'The next read, on the same cache, reads the row.' );
		$this->assertSame(
			[
				'url'  => '',
				'code' => 302,
			],
			Root_List::target( 'page', 'one' )
		);
	}

	public function test_a_read_of_the_root_list_whose_connection_is_lost_is_not_kept_as_no_row(): void {
		// wpdb reports an error when it escapes a value without a connection.
		$this->setExpectedIncorrectUsage( 'wpdb' );
		global $wpdb;
		$this->ledger->record_root( 'page', 'one' );
		wp_cache_delete( Root_List::OPTION, 'options' );

		[ $read, $error ] = Harness::while_disconnected( static fn(): array => [ Root_List::paths( 'page' ), $wpdb->last_error ] );

		$this->assertSame( [ [], '' ], [ $read, $error ], 'Precondition: none read, and no error message.' );
		$this->assertArrayNotHasKey( Root_List::OPTION, (array) wp_cache_get( 'notoptions', 'options' ), 'Not listed as having no row.' );
		$this->assertSame( [ 'one' ], Root_List::paths( 'page' ) );

		$thrown = false;
		wp_cache_delete( Root_List::OPTION, 'options' );
		try {
			Harness::while_disconnected( static fn(): array => Root_List::lookup_paths( 'page' ) );
		} catch ( Read_Failed ) {
			$thrown = true;
		}
		$this->assertTrue( $thrown, 'The old-URL lookup throws it.' );
	}

	public function test_the_lost_connection_harness_puts_back_the_warnings_core_masks(): void {
		$before = error_reporting(); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- Restored below.
		try {
			// Change the error level, like wpdb::check_connection() with WP_DEBUG.
			Harness::while_disconnected( static fn(): int => error_reporting( $before & ~E_WARNING ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- Same call as in core.
			$after = error_reporting(); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- Reads the current value.
		} finally {
			error_reporting( $before ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- Restores the original value.
		}

		$this->assertSame( $before, $after, 'Warnings reach the tests after it.' );
	}

	public function test_the_old_url_lookup_s_read_of_the_root_list_that_fails_is_thrown(): void {
		$this->ledger->record_root( 'page', 'one' );
		wp_cache_delete( Root_List::OPTION, 'options' );
		$read = static fn( string $query ): bool => str_contains( $query, "option_name = '" . Root_List::OPTION . "'" );

		$thrown = false;
		try {
			Harness::while_failing( $read, static fn(): array => Root_List::lookup_paths( 'page' ) );
		} catch ( Read_Failed ) {
			$thrown = true;
		}

		$this->assertTrue( $thrown, 'Not read as an empty list.' );
		$this->assertSame( [ 'one' ], Root_List::lookup_paths( 'page' ) );
	}

	public function test_a_database_error_stops_the_write_at_once_with_its_message(): void {
		global $wpdb;

		$this->ledger->record_root( 'page', 'one' );
		$tries = 0;
		add_filter(
			'query',
			static function ( string $sql ) use ( &$tries, $wpdb ): string {
				if ( 1 === preg_match( '/^\s*UPDATE\b/i', $sql ) && str_contains( $sql, Root_List::OPTION ) ) {
					++$tries;
					return str_replace( "UPDATE {$wpdb->options} ", "UPDATE {$wpdb->options}_missing ", $sql );
				}
				return $sql;
			}
		);
		$errors = $wpdb->suppress_errors( true );

		$thrown = '';
		try {
			$this->ledger->record_root( 'page', 'two' );
		} catch ( \RuntimeException $e ) {
			$thrown = $e->getMessage();
		}
		$wpdb->suppress_errors( $errors );

		$this->assertSame( 1, $tries, 'Not tried again: no other request changed the row.' );
		$this->assertStringStartsWith( 'kiln_hierarchy_guard_root_paths could not be updated: Table &#039;', $thrown, 'The message is escaped where it is thrown.' );
		$this->assertStringEndsWith( 'options_missing&#039; doesn&#039;t exist', $thrown );
		$this->assertSame( [ 'page' => [ 'one' ] ], $this->stored( Root_List::OPTION ) );
	}

	public function test_each_site_of_a_network_keeps_its_own_root_list(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only: run with npm run test:php:multisite.' );
		}
		$this->ledger->record_root( 'page', 'main' );
		$site = self::factory()->blog->create();

		switch_to_blog( $site );
		$this->ledger->record_root( 'page', 'sub' );
		$this->ledger->set_target( 'page', 'sub', 0, '', 302 );
		$sub = [ $this->stored( Root_List::OPTION ), $this->ledger->find( 'page', 'main' ) ];
		restore_current_blog();

		$this->assertSame( [ [ 'page' => [ 'sub' ] ], null ], $sub );
		$this->assertSame( [ 'page' => [ 'main' ] ], $this->stored( Root_List::OPTION ) );
		$this->assertNull( $this->stored( Root_List::TARGETS ) );
	}

	/**
	 * Writes an option directly in the database, without updating the cache.
	 *
	 * @param string              $option Option name.
	 * @param array<string,mixed> $value  Value.
	 */
	private function store( string $option, array $value ): void {
		global $wpdb;
		$wpdb->update( $wpdb->options, [ 'option_value' => maybe_serialize( $value ) ], [ 'option_name' => $option ] );
	}

	/**
	 * Adds an option directly to the database, without updating the cache.
	 *
	 * @param string              $option Option name.
	 * @param array<string,mixed> $value  Value.
	 */
	private function add_row( string $option, array $value ): void {
		global $wpdb;
		$wpdb->insert(
			$wpdb->options,
			[
				'option_name'  => $option,
				'option_value' => maybe_serialize( $value ),
				'autoload'     => 'off',
			]
		);
	}

	/**
	 * Returns the value of an option from the database, or null when it doesn't
	 * exist.
	 *
	 * @param string $option Option name.
	 * @return mixed
	 */
	private function stored( string $option ) {
		global $wpdb;
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option ) );
		return null === $raw ? null : maybe_unserialize( $raw );
	}

	/**
	 * Returns the serialized value of an option from the database.
	 *
	 * @param string $option Option name.
	 * @return string|null
	 */
	private function raw( string $option ): ?string {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option ) );
	}

	/**
	 * Returns the autoload value of an option from the database.
	 *
	 * @param string $option Option name.
	 * @return string|null
	 */
	private function autoload( string $option ): ?string {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $option ) );
	}
}
