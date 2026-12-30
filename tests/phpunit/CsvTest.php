<?php
/**
 * Tests for the CSV layouts.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Export\Csv;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Export\Csv
 */
final class CsvTest extends WP_UnitTestCase {

	/**
	 * Returns two redirects.
	 *
	 * @return array<int,array{old:string,new:string}>
	 */
	private function pairs(): array {
		return [
			[
				'old' => '/about/team/',
				'new' => '/company/team/',
			],
			[
				'old' => '/about/team/leadership/',
				'new' => '/company/team/leadership/',
			],
		];
	}

	public function test_redirection_reads_source_target_regex_and_code(): void {
		$this->assertSame(
			"source,target,regex,code\n/about/team/,/company/team/,0,301\n/about/team/leadership/,/company/team/leadership/,0,301\n",
			Harness::csv( 'redirection', $this->pairs() )
		);
	}

	public function test_safe_redirect_manager_uses_the_same_columns_with_full_url_targets(): void {
		$home = static fn(): string => 'http://example.org';
		add_filter( 'pre_option_home', $home );
		$file = Harness::csv( 'srm', $this->pairs() );
		remove_filter( 'pre_option_home', $home );

		$this->assertSame( "source,target,regex,code\n/about/team/,http://example.org/company/team/,0,301\n/about/team/leadership/,http://example.org/company/team/leadership/,0,301\n", $file );
	}

	public function test_on_a_site_in_a_subdirectory_each_layout_s_cells_lead_to_the_right_page(): void {
		$home  = static fn(): string => 'http://example.org/blog';
		add_filter( 'pre_option_home', $home );
		$pairs = [
			[
				'old' => '/about/team/',
				'new' => '/company/team/',
			],
			[
				'old' => '/old/',
				'new' => 'https://other.example/new/',
			],
			[
				'old' => '/cdn/',
				'new' => '//cdn.example/new/',
			],
		];

		$files = [];
		foreach ( array_keys( Csv::LAYOUTS ) as $layout ) {
			$files[ $layout ] = Harness::csv( $layout, $pairs );
		}
		remove_filter( 'pre_option_home', $home );

		$this->assertSame(
			[
				'redirection' => "source,target,regex,code\n/blog/about/team/,/blog/company/team/,0,301\n/blog/old/,https://other.example/new/,0,301\n/blog/cdn/,http://cdn.example/new/,0,301\n",
				'srm'         => "source,target,regex,code\n/about/team/,http://example.org/blog/company/team/,0,301\n/old/,https://other.example/new/,0,301\n/cdn/,http://cdn.example/new/,0,301\n",
				'yoast'       => "Origin,Target,Type,Format\n/about/team/,/company/team/,301,plain\n/old/,https://other.example/new/,301,plain\n/cdn/,http://cdn.example/new/,301,plain\n",
				'rank-math'   => "source,destination,type\n/about/team/,/company/team/,301\n/old/,https://other.example/new/,301\n/cdn/,http://cdn.example/new/,301\n",
				'simple-301'  => "request,destination\n/about/team/,/company/team/\n/old/,https://other.example/new/\n/cdn/,http://cdn.example/new/\n",
				'eps-301'     => "301,about/team/,/blog/company/team/\n301,old/,https://other.example/new/\n301,cdn/,http://cdn.example/new/\n",
				'generic'     => "source,target,code\n/about/team/,/company/team/,301\n/old/,https://other.example/new/,301\n/cdn/,http://cdn.example/new/,301\n",
			],
			$files,
			'Redirection matches the whole request path and sends a target as it is; Safe Redirect Manager strips the home path from the request only and sends a path target from the domain root; 301 Redirects adds the home path to the request only; the others strip it from both, and Yoast SEO Premium and Simple 301 Redirects read a protocol-relative target as a path.'
		);
	}

	public function test_full_url_targets_take_the_home_url_s_scheme_whatever_the_request_s(): void {
		$home  = static fn(): string => 'http://example.org';
		$https = $_SERVER['HTTPS'] ?? null;
		add_filter( 'pre_option_home', $home );
		$_SERVER['HTTPS'] = 'on';
		$pairs            = [
			[
				'old' => '/about/team/',
				'new' => '/company/team/',
			],
			[
				'old' => '/cdn/',
				'new' => '//cdn.example/new/',
			],
		];

		$this->assertTrue( is_ssl(), 'Precondition: a request over HTTPS, as an admin forced to SSL.' );
		$srm = Harness::csv( 'srm', $pairs );
		if ( null === $https ) {
			unset( $_SERVER['HTTPS'] );
		} else {
			$_SERVER['HTTPS'] = $https;
		}
		remove_filter( 'pre_option_home', $home );

		$this->assertSame( "source,target,regex,code\n/about/team/,http://example.org/company/team/,0,301\n/cdn/,http://cdn.example/new/,0,301\n", $srm );
	}

	public function test_the_generic_layout_has_source_target_and_code(): void {
		$this->assertSame( "source,target,code\n/about/team/,/company/team/,301\n", Harness::csv( 'generic', [ $this->pairs()[0] ] ) );
	}

	public function test_a_redirect_a_restore_could_undo_is_a_302_in_every_layout(): void {
		$pairs                 = $this->pairs();
		$pairs[0]['temporary'] = false;
		$pairs[1]['temporary'] = true;

		$this->assertSame(
			"source,target,regex,code\n/about/team/,/company/team/,0,301\n/about/team/leadership/,/company/team/leadership/,0,302\n",
			Harness::csv( 'redirection', $pairs )
		);
		$home = static fn(): string => 'http://example.org';
		add_filter( 'pre_option_home', $home );
		$srm  = Harness::csv( 'srm', $pairs );
		remove_filter( 'pre_option_home', $home );
		$this->assertSame( "source,target,regex,code\n/about/team/,http://example.org/company/team/,0,301\n/about/team/leadership/,http://example.org/company/team/leadership/,0,302\n", $srm );
		$this->assertSame(
			"source,target,code\n/about/team/,/company/team/,301\n/about/team/leadership/,/company/team/leadership/,302\n",
			Harness::csv( 'generic', $pairs )
		);
	}

	public function test_yoast_reads_origin_target_type_and_a_plain_format(): void {
		$pairs                 = $this->pairs();
		$pairs[1]['temporary'] = true;

		$this->assertSame(
			"Origin,Target,Type,Format\n/about/team/,/company/team/,301,plain\n/about/team/leadership/,/company/team/leadership/,302,plain\n",
			Harness::csv( 'yoast', $pairs )
		);
	}

	public function test_rank_math_reads_source_destination_and_type(): void {
		$this->assertSame( "source,destination,type\n/about/team/,/company/team/,301\n", Harness::csv( 'rank-math', [ $this->pairs()[0] ] ) );
	}

	public function test_simple_301_reads_request_and_destination_only(): void {
		$pairs                 = $this->pairs();
		$pairs[1]['temporary'] = true;

		$this->assertSame(
			"request,destination\n/about/team/,/company/team/\n/about/team/leadership/,/company/team/leadership/\n",
			Harness::csv( 'simple-301', $pairs )
		);
	}

	public function test_301_redirects_reads_status_source_and_target_without_a_header(): void {
		$pairs                 = $this->pairs();
		$pairs[1]['temporary'] = true;

		$this->assertSame(
			"301,about/team/,/company/team/\n302,about/team/leadership/,/company/team/leadership/\n",
			Harness::csv( 'eps-301', $pairs ),
			'It finds an existing redirect only without the first slash.'
		);
	}

	public function test_only_simple_301_gets_decoded_urls(): void {
		$pair = [
			'old' => '/%c3%bcber/%d9%81%d8%b1%d9%8a%d9%82/',
			'new' => '/%d9%81%d8%b1%d9%8a%d9%82/',
		];

		$this->assertSame( "request,destination\n/über/فريق/,/فريق/\n", Harness::csv( 'simple-301', [ $pair ] ) );
		foreach ( array_diff( array_keys( Csv::LAYOUTS ), [ 'simple-301' ] ) as $layout ) {
			$this->assertStringContainsString( ltrim( $pair['old'], '/' ), Harness::csv( $layout, [ $pair ] ), $layout );
			$this->assertStringContainsString( $pair['new'], Harness::csv( $layout, [ $pair ] ), $layout );
		}
	}

	public function test_a_cell_with_a_comma_or_a_quote_reads_back_as_it_was(): void {
		$file = Harness::csv(
			'simple-301',
			[
				[
					'old' => '/b,c/',
					'new' => 'https://example.org/?say="hi"',
				],
			]
		);

		$this->assertSame( "request,destination\n\"/b,c/\",\"https://example.org/?say=\"\"hi\"\"\"\n", $file );
	}

	public function test_a_cell_a_spreadsheet_would_read_as_a_formula_is_defused(): void {
		$this->assertSame( [ "'=1+1", "'+1", "'-2", "'@x", "'\tx", "'\rx" ], array_map( [ Csv::class, 'cell' ], [ '=1+1', '+1', '-2', '@x', "\tx", "\rx" ] ) );
		$this->assertSame( [ '/a=1/', '0', '' ], array_map( [ Csv::class, 'cell' ], [ '/a=1/', '0', '' ] ) );
		$this->assertSame(
			"request,destination\n'=1+1,'@x\n",
			Harness::csv(
				'simple-301',
				[
					[
						'old' => '=1+1',
						'new' => '@x',
					],
				]
			)
		);
	}

	public function test_the_file_name_names_the_layout_and_the_day(): void {
		$this->assertSame( 'kiln-hierarchy-guard-redirects-redirection-' . gmdate( 'Y-m-d' ) . '.csv', Csv::filename( 'redirection' ) );
	}
}
