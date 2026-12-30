<?php
/**
 * Tests for detecting redirect plugins.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Export\Csv;
use KilnHierarchyGuard\Redirects\Providers;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Redirects\Providers
 */
final class ProvidersTest extends WP_UnitTestCase {

	public function test_known_providers_are_listed_with_the_required_shape(): void {
		$all = ( new Providers() )->all();

		foreach ( [ 'redirection', 'safe-redirect-manager', 'yoast-premium', 'rank-math', 'aioseo', 'seopress-pro', 'simple-301', 'eps-301' ] as $slug ) {
			$this->assertArrayHasKey( $slug, $all );
			$this->assertIsString( $all[ $slug ]['name'] );
			$this->assertIsBool( $all[ $slug ]['active'] );
			$this->assertStringStartsWith( admin_url(), $all[ $slug ]['url'] );
			$this->assertArrayHasKey( $all[ $slug ]['csv'], Csv::LAYOUTS );
		}
	}

	public function test_each_provider_gets_its_own_import_layout_or_the_generic_one(): void {
		$layouts = array_map( static fn( array $provider ): string => $provider['csv'], ( new Providers() )->all() );

		$this->assertSame(
			[
				'redirection'           => 'redirection',
				'safe-redirect-manager' => 'srm',
				'yoast-premium'         => 'yoast',
				'rank-math'             => 'rank-math',
				'aioseo'                => 'generic',
				'seopress-pro'          => 'generic',
				'simple-301'            => 'simple-301',
				'eps-301'               => 'eps-301',
			],
			$layouts
		);
	}

	public function test_a_provider_whose_import_needs_more_says_so(): void {
		$all = ( new Providers() )->all();

		$this->assertSame( 'Safe Redirect Manager imports a CSV only from WP-CLI: wp safe-redirect-manager import <file>', $all['safe-redirect-manager']['note'] );
		$this->assertSame( 'Rank Math imports a CSV only in its PRO version.', $all['rank-math']['note'] );
		$this->assertSame( 'Simple 301 Redirects imports every row as a 301.', $all['simple-301']['note'] );
		$this->assertArrayNotHasKey( 'note', $all['redirection'] );
	}

	public function test_the_import_notes_of_a_plugin_start_with_its_own(): void {
		$this->assertSame( [], Providers::import_notes( null ) );
		$this->assertSame(
			[
				'Rank Math imports a CSV only in its PRO version.',
				'If Rank Math already added any of these redirects itself, skip those rows.',
			],
			Providers::import_notes(
				[
					'name' => 'Rank Math',
					'note' => 'Rank Math imports a CSV only in its PRO version.',
				]
			)
		);
		$this->assertSame(
			[ 'If your redirect plugin already added any of these redirects itself, skip those rows.' ],
			Providers::import_notes(
				[
					'name' => '',
					'note' => '',
				]
			)
		);
	}

	public function test_the_scripts_get_a_detected_provider_with_its_import_notes_and_without_its_slug(): void {
		$this->assertNull( Providers::described( null ) );
		$this->assertSame(
			[
				'name'  => 'Custom',
				'url'   => 'https://example.org/wp-admin/admin.php?page=custom',
				'csv'   => 'generic',
				'notes' => [ 'If Custom already added any of these redirects itself, skip those rows.' ],
			],
			Providers::described(
				[
					'slug' => 'custom',
					'name' => 'Custom',
					'url'  => 'https://example.org/wp-admin/admin.php?page=custom',
					'csv'  => 'generic',
					'note' => '',
				]
			)
		);
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_301_redirects_is_detected(): void {
		$this->assertNull( ( new Providers() )->detect(), 'Precondition.' );
		Providers::reset();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- That plugin's constant.
		define( 'EPS_REDIRECT_VERSION', '2.85' );

		$this->assertSame(
			[
				'slug' => 'eps-301',
				'name' => '301 Redirects',
				'url'  => admin_url( 'options-general.php?page=eps_redirects' ),
				'csv'  => 'eps-301',
				'note' => '',
			],
			( new Providers() )->detect()
		);
	}

	/**
	 * Filtered provider fields and the result of detect().
	 *
	 * @return array<string,array{0:array<string,mixed>,1:array<string,string>,2:bool}> Provider, expected fields, and whether an error is reported.
	 */
	public static function filtered_providers(): array {
		$good = [
			'name'   => 'Custom Redirects',
			'active' => true,
			'url'    => 'https://example.org/wp-admin/admin.php?page=custom',
			'csv'    => 'srm',
			'note'   => 'Import it from WP-CLI.',
		];
		$kept = [
			'slug' => 'custom',
			'name' => 'Custom Redirects',
			'url'  => 'https://example.org/wp-admin/admin.php?page=custom',
			'csv'  => 'srm',
			'note' => 'Import it from WP-CLI.',
		];
		return [
			'as documented'             => [ $good, $kept, false ],
			'a name with spaces'        => [ [ 'name' => '  Custom Redirects ' ] + $good, $kept, false ],
			'no note, no csv'           => [
				array_diff_key(
					$good,
					[
						'note' => 1,
						'csv'  => 1,
					]
				),
				array_merge(
					$kept,
					[
						'csv'  => 'generic',
						'note' => '',
					]
				),
				false,
			],
			'a name that is a list'     => [ [ 'name' => [ 'x' ] ] + $good, array_merge( $kept, [ 'name' => '' ] ), true ],
			'a layout it doesn\'t know' => [ [ 'csv' => 'rankmath' ] + $good, array_merge( $kept, [ 'csv' => 'generic' ] ), true ],
			'a note that is a list'     => [ [ 'note' => [ 'not text' ] ] + $good, array_merge( $kept, [ 'note' => '' ] ), true ],
			'a screen that is a script' => [ array_merge( $good, [ 'url' => 'javascript:alert(1)' ] ), array_merge( $kept, [ 'url' => '' ] ), false ],
			'a screen that is a list'   => [ [ 'url' => [ 'x' ] ] + $good, array_merge( $kept, [ 'url' => '' ] ), true ],
		];
	}

	/**
	 * @dataProvider filtered_providers
	 *
	 * @param array<string,mixed>  $provider Provider from the filter.
	 * @param array<string,string> $cleaned  Expected fields.
	 * @param bool                 $told     Whether an error is reported.
	 */
	public function test_a_detected_provider_is_read_once_and_a_field_it_cannot_use_is_told( array $provider, array $cleaned, bool $told ): void {
		if ( $told ) {
			$this->setExpectedIncorrectUsage( 'KilnHierarchyGuard\\Redirects\\Providers::detect' );
		}
		$filter = static function ( array $providers ) use ( $provider ): array {
			return [ 'custom' => $provider ] + $providers;
		};
		add_filter( 'kiln_hierarchy_guard_redirect_providers', $filter );
		$detected = ( new Providers() )->detect();
		remove_filter( 'kiln_hierarchy_guard_redirect_providers', $filter );

		$this->assertSame( $cleaned, $detected );
	}

	public function test_detect_returns_null_when_no_provider_is_active(): void {
		$active = static function ( array $providers ): array {
			$providers['redirection']['active'] = true;
			return $providers;
		};
		add_filter( 'kiln_hierarchy_guard_redirect_providers', $active );
		$this->assertSame( 'redirection', ( new Providers() )->detect()['slug'] ?? null, 'Once a provider is active, it is detected.' );
		remove_filter( 'kiln_hierarchy_guard_redirect_providers', $active );

		$this->assertNull( ( new Providers() )->detect() );
	}

	public function test_filter_can_add_an_active_provider(): void {
		$filter = static function ( array $providers ): array {
			$providers['custom'] = [
				'name'   => 'Custom Redirects',
				'active' => true,
				'url'    => admin_url( 'admin.php?page=custom-redirects' ),
				'csv'    => 'generic',
			];
			return $providers;
		};
		add_filter( 'kiln_hierarchy_guard_redirect_providers', $filter );

		$detected = ( new Providers() )->detect();
		$this->assertSame( 'custom', $detected['slug'] );
		$this->assertSame( 'Custom Redirects', $detected['name'] );

		remove_filter( 'kiln_hierarchy_guard_redirect_providers', $filter );
	}

	public function test_detect_ignores_entries_without_an_active_flag(): void {
		$flagged = static function ( array $providers ): array {
			$providers['broken'] = [
				'name'   => 'Broken',
				'active' => true,
			];
			return $providers;
		};
		add_filter( 'kiln_hierarchy_guard_redirect_providers', $flagged );
		$this->assertSame( 'broken', ( new Providers() )->detect()['slug'] ?? null, 'With the flag, the same entry is detected.' );
		remove_filter( 'kiln_hierarchy_guard_redirect_providers', $flagged );

		$filter = static function ( array $providers ): array {
			$providers['broken'] = [ 'name' => 'Broken' ];
			return $providers;
		};
		add_filter( 'kiln_hierarchy_guard_redirect_providers', $filter );
		$this->assertNull( ( new Providers() )->detect() );
		remove_filter( 'kiln_hierarchy_guard_redirect_providers', $filter );
	}

	public function test_a_bad_filter_is_told_once_a_request_however_often_the_provider_is_asked_for(): void {
		$this->setExpectedIncorrectUsage( 'KilnHierarchyGuard\\Redirects\\Providers::detect' );
		$told   = 0;
		$said   = [];
		$count  = static function ( string $function_name, string $message ) use ( &$told, &$said ): void {
			++$told;
			$said[] = $message;
		};
		$filter = static function ( array $providers ): array {
			$providers['custom'] = [
				'name'   => [ 'x' ],
				'active' => true,
			];
			return $providers;
		};
		add_action( 'doing_it_wrong_run', $count, 10, 2 );
		add_filter( 'kiln_hierarchy_guard_redirect_providers', $filter );

		$first  = ( new Providers() )->detect();
		$second = ( new Providers() )->detect();
		$names  = [ $first['name'] ?? null, $second['name'] ?? null ];
		remove_filter( 'kiln_hierarchy_guard_redirect_providers', $filter );
		$after = ( new Providers() )->detect();
		remove_action( 'doing_it_wrong_run', $count );

		$this->assertSame( 1, $told, 'Read once while the filter is the same.' );
		$this->assertSame( [ 'The kiln_hierarchy_guard_redirect_providers filter gives the redirect plugin “custom” a “name” value Hierarchy Guard can’t use.' ], $said );
		$this->assertSame( [ '', '' ], $names );
		$this->assertNull( $after, 'A change to the filter is read again.' );
		$this->assertSame( 10, has_action( 'switch_blog', [ Providers::class, 'reset' ] ), 'And another site, whose active plugins may differ.' );
	}
}
