<?php
/**
 * Tests for validating redirect overrides.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Redirects\Overrides;
use KilnHierarchyGuard\Settings;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Redirects\Overrides
 */
final class OverridesTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings::OPTION );
		Post_Types::reset();
		$this->set_permalink_structure( '/%postname%/' );
		// Use a fixed home URL.
		add_filter( 'pre_option_home', static fn(): string => 'http://example.org' );
	}

	public function tear_down(): void {
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	public function test_the_codes_are_automatic_301_and_302_in_that_order(): void {
		$this->assertSame( [ 0, 301, 302 ], Overrides::CODES );
	}

	/**
	 * Values and the redirect code that they are read as, or null.
	 *
	 * @return array<string,array{0:mixed,1:int|null}>
	 */
	public static function codes(): array {
		return [
			'Automatic, 0'          => [ 0, 0 ],
			'301 as a number'       => [ 301, 301 ],
			'302 as a number'       => [ 302, 302 ],
			'"0" as a form posts'   => [ '0', 0 ],
			'"301" as a form posts' => [ '301', 301 ],
			'"302" as a form posts' => [ '302', 302 ],
			'301abc'                => [ '301abc', null ],
			'minus 301'             => [ '-301', null ],
			'a space before 301'    => [ ' 301', null ],
			'a leading zero'        => [ '0301', null ],
			'307, not offered'      => [ '307', null ],
			'307 as a number'       => [ 307, null ],
			'301.0'                 => [ 301.0, null ],
			'an array'              => [ [ '302' ], null ],
			'empty'                 => [ '', null ],
			'null'                  => [ null, null ],
			'true'                  => [ true, null ],
		];
	}

	/**
	 * @dataProvider codes
	 *
	 * @param mixed    $value Value.
	 * @param int|null $code  Expected code, or null.
	 */
	public function test_a_code_is_one_of_the_three_written_exactly_or_none( $value, ?int $code ): void {
		$this->assertSame( $code, Overrides::code( $value ) );
	}

	/**
	 * URLs and the URL that is sent, or an empty string.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function sendable_urls(): array {
		return [
			'an IPv6 address'            => [ 'https://[::1]/x/', '' ],
			'a password with a colon'    => [ 'https://me:a:b@example.org/x/', '' ],
			'a user name and a password' => [ 'https://me:a@example.org/x/', 'https://me:a@example.org/x/' ],
			'https'                      => [ 'https://example.org/x', 'https://example.org/x' ],
			'spaces around it'           => [ ' https://jobs.example.org/open?team=web ', 'https://jobs.example.org/open?team=web' ],
			'upper-case scheme'          => [ 'HTTPS://EXAMPLE.ORG/x', 'https://EXAMPLE.ORG/x' ],
			'a space inside it'          => [ 'https://example.org/a b', 'https://example.org/a%20b' ],
			'characters a URL drops'     => [ 'https://example.org/<x>"y', 'https://example.org/xy' ],
			'percent-encoding kept'      => [ 'https://jobs.example.org/open?team=web%20design', 'https://jobs.example.org/open?team=web%20design' ],
			'no scheme typed'            => [ 'example.org/x', '' ],
			'a path'                     => [ '/careers/', '' ],
			'protocol-relative'          => [ '//evil.example/x', '' ],
			'http with no host'          => [ 'http:/path', '' ],
			'https with an empty host'   => [ 'https:///x', '' ],
			'http: and a name'           => [ 'http:example.org', '' ],
			'javascript'                 => [ 'javascript:alert(1)', '' ],
			'ftp'                        => [ 'ftp://example.org/', '' ],
			'empty'                      => [ '', '' ],
			'a space in the host'        => [ 'https://a b.example/', '' ],
			'an encoded space in it'     => [ 'https://a%20b.example/', '' ],
			'a no-break space in it'     => [ "https://a\u{A0}b.example/", '' ],
			'a pipe in the host'         => [ 'https://a|b.example/', '' ],
			'an encoded pipe in it'      => [ 'https://a%7Cb.example/', '' ],
			'an encoded slash in it'     => [ 'https://a%2Fb.example/', '' ],
			'an encoded percent sign'    => [ 'https://a%250ab.example/', '' ],
			'an asterisk in the host'    => [ 'https://*.example/', '' ],
			'bytes that aren’t UTF-8'    => [ 'https://m%FCller.example/', '' ],
			'an umlaut in the host'      => [ 'https://müller.example/', 'https://müller.example/' ],
			'an encoded umlaut in it'    => [ 'https://m%C3%BCller.example/', 'https://m%C3%BCller.example/' ],
			'a punycode host'            => [ 'https://xn--mller-kva.example/', 'https://xn--mller-kva.example/' ],
			'a host in Japanese'         => [ 'https://例え.テスト/', 'https://例え.テスト/' ],
			'a combining vowel sign'     => [ 'https://हिन्दी.example/', 'https://हिन्दी.example/' ],
			'an emoji in the host'       => [ 'https://☕.example/', 'https://☕.example/' ],
			'an underscore in the host'  => [ 'https://my_site.example/', 'https://my_site.example/' ],
			'a port'                     => [ 'https://jobs.example:8443/x', 'https://jobs.example:8443/x' ],
			'an IPv4 address'            => [ 'http://127.0.0.1:8080/x', 'http://127.0.0.1:8080/x' ],
			'a host without a dot'       => [ 'http://localhost/x', 'http://localhost/x' ],
			'upper case in the host'     => [ 'https://JOBS.example/X', 'https://JOBS.example/X' ],
			'encoded characters after'   => [ 'https://jobs.example/a%20b%7Cc/', 'https://jobs.example/a%20b%7Cc/' ],
		];
	}

	/**
	 * @dataProvider sendable_urls
	 *
	 * @param string $url  URL.
	 * @param string $sent Expected URL, or an empty string.
	 */
	public function test_only_an_http_url_typed_so_and_naming_a_host_can_be_sent( string $url, string $sent ): void {
		$this->assertSame( $sent, Overrides::sendable( $url ) );
		if ( '' !== $sent ) {
			$allow = static fn(): array => [ (string) wp_parse_url( wp_sanitize_redirect( $sent ), PHP_URL_HOST ) ];
			add_filter( 'allowed_redirect_hosts', $allow );
			$this->assertNotSame( '', wp_validate_redirect( $sent, '' ), 'Core sends it too, once its host is allowed.' );
			remove_filter( 'allowed_redirect_hosts', $allow );
		}
	}

	public function test_what_was_entered_is_read_without_the_spaces_around_it(): void {
		$this->assertSame( '', Overrides::entered( " \t\n\r\0\x0B" ) );
		$this->assertSame( '/a b/', Overrides::entered( "\t /a b/ \n" ) );
	}

	public function test_a_path_typed_or_stored_is_read_against_the_home_url_in_its_own_scheme(): void {
		$https = $_SERVER['HTTPS'] ?? null;
		try {
			$_SERVER['HTTPS'] = 'on';
			$this->assertTrue( is_ssl(), 'Precondition: a request over HTTPS, as an admin forced to SSL.' );
			$this->assertSame( 'http://example.org/careers/?team=web#top', Overrides::url( ' /careers/?team=web#top ' ) );
		} finally {
			if ( null === $https ) {
				unset( $_SERVER['HTTPS'] );
			} else {
				$_SERVER['HTTPS'] = $https;
			}
		}
		$this->assertSame( 'https://jobs.example.org/', Overrides::url( 'https://jobs.example.org/' ), 'A URL is read as it is.' );
		$this->assertSame( '', Overrides::url( '//evil.example/x' ), 'Two slashes start another host, not a path.' );
		$this->assertSame( '', Overrides::url( 'company/about' ), 'A path must start with a slash.' );
	}

	/**
	 * Stored values and the override that they are read as, or null.
	 *
	 * @return array<string,array{0:mixed,1:array{url:string,code:int}|null}>
	 */
	public static function stored(): array {
		return [
			'not an array'                   => [ 'https://example.org/', null ],
			'nothing valid'                  => [
				[
					'url'  => 'javascript:alert(1)',
					'code' => 307,
				],
				null,
			],
			'a code alone'                   => [
				[
					'url'  => 'ftp://example.org/',
					'code' => '302',
				],
				[
					'url'  => '',
					'code' => 302,
				],
			],
			'a URL read as it is sent'       => [
				[ 'url' => ' HTTP://example.org/ ' ],
				[
					'url'  => 'http://example.org/',
					'code' => 0,
				],
			],
			'a space, as it is sent'         => [
				[
					'url'  => 'https://example.org/a b',
					'code' => 301,
				],
				[
					'url'  => 'https://example.org/a%20b',
					'code' => 301,
				],
			],
			'a path on this site'            => [
				[ 'url' => '/careers/?team=web#top' ],
				[
					'url'  => 'http://example.org/careers/?team=web#top',
					'code' => 0,
				],
			],
			'protocol-relative'              => [ [ 'url' => '//evil.example/x' ], null ],
			'a space in the host'            => [ [ 'url' => 'https://a%20b.example/' ], null ],
			'no host'                        => [ [ 'url' => 'http:/path' ], null ],
			'a URL that is not a string'     => [
				[
					'url'  => [ 'https://example.org/' ],
					'code' => 301,
				],
				[
					'url'  => '',
					'code' => 301,
				],
			],
			'a code that is not exactly one' => [ [ 'code' => '301abc' ], null ],
		];
	}

	/**
	 * @dataProvider stored
	 *
	 * @param mixed                            $value Stored value.
	 * @param array{url:string,code:int}|null $read  Expected override, or null.
	 */
	public function test_a_stored_override_reads_as_the_server_sends_it( $value, ?array $read ): void {
		$this->assertSame( $read, Overrides::from_store( $value ) );
	}

	public function test_an_override_is_stored_with_a_url_on_this_site_as_its_path(): void {
		$this->assertNull( Overrides::to_store( '', 0 ), 'Nothing to store.' );
		$this->assertNull( Overrides::to_store( 'javascript:alert(1)', 307 ) );
		$this->assertSame(
			[
				'url'  => '/careers/?team=web#top',
				'code' => 302,
			],
			Overrides::to_store( 'https://example.org/careers/?team=web#top', 302 ),
			'This site, in either scheme, follows it to a new domain.'
		);
		$this->assertSame(
			[
				'url'  => 'https://jobs.example.org/open',
				'code' => 0,
			],
			Overrides::to_store( 'https://jobs.example.org/open', 307 )
		);
	}
}
