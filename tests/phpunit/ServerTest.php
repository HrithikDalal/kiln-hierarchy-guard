<?php
/**
 * Tests for redirecting 404s.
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
use KilnHierarchyGuard\Root_List;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Trash\Markers;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Redirects\Server
 */
final class ServerTest extends WP_UnitTestCase {

	private Server $server;

	private int $company;

	private int $about;

	private int $team;

	public function set_up(): void {
		parent::set_up();
		delete_option( Root_List::OPTION );
		delete_option( Root_List::TARGETS );
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		Post_Types::reset();
		$this->set_permalink_structure( '/%postname%/' );

		$this->server  = new Server( new Resolver( new Ledger() ) );
		$this->company = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'company',
			]
		);
		$this->about   = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => 'about',
				'post_parent' => $this->company,
			]
		);
		$this->team    = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => 'team',
				'post_parent' => $this->about,
			]
		);
	}

	public function tear_down(): void {
		unset( $_SERVER['REQUEST_METHOD'], $_SERVER['QUERY_STRING'], $_SERVER['PATH_INFO'] );
		unregister_post_type( 'hg_docs' );
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	public function test_server_is_registered_before_canonical_redirects(): void {
		$this->assertSame( 9, has_action( 'template_redirect', [ $this->server_from_plugin(), 'maybe_redirect' ] ) );
	}

	public function test_a_served_redirect_goes_out_through_wp_redirect_with_its_status(): void {
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'company-info',
			]
		);
		$this->go_to( '/company/about/team/' );
		$sent = [];
		$stop = static function ( $location, $status ) use ( &$sent ) {
			$sent = [ (string) $location, (int) $status ];
			return false;
		};
		add_filter( 'wp_redirect', $stop, 10, 2 );

		$this->server->maybe_redirect();

		remove_filter( 'wp_redirect', $stop, 10 );
		$this->assertSame( [ home_url( '/company/company-info/team/' ), 301 ], $sent );
	}

	/**
	 * Returns the location that maybe_redirect() sends for the current request, or
	 * null.
	 *
	 * @return string|null
	 */
	private function sent(): ?string {
		$sent = null;
		$stop = static function ( $location ) use ( &$sent ) {
			$sent = (string) $location;
			return false;
		};
		add_filter( 'wp_redirect', $stop );
		$this->server->maybe_redirect();
		remove_filter( 'wp_redirect', $stop );
		return $sent;
	}

	public function test_a_url_target_on_another_site_is_sent_and_its_host_is_allowed_for_that_redirect_only(): void {
		$ledger = new Ledger();
		$ledger->record( $this->about, 'old-about' );

		foreach ( [
			'https://jobs.example.org/about/'     => 'https://jobs.example.org/about/',
			'https://münchen.example/über/'       => 'https://m%C3%BCnchen.example/%C3%BCber/',
			'https://xn--mnchen-3ya.example/'     => 'https://xn--mnchen-3ya.example/',
			'HTTPS://Jobs.Example.ORG/About'      => 'https://Jobs.Example.ORG/About',
			'http://jobs.example.org:8080/about/' => 'http://jobs.example.org:8080/about/',
			home_url( '/careers/' )               => home_url( '/careers/' ),
		] as $url => $location ) {
			$ledger->set_target( 'page', 'old-about', $this->about, $url, 0 );
			$this->go_to( '/old-about/' );
			$this->assertSame( $location, $this->sent(), $url );
			$this->assertSame( str_starts_with( $url, home_url() ) ? $location : '', wp_validate_redirect( $location, '' ), 'Its host is not allowed afterwards.' );
		}
	}

	public function test_a_redirect_core_refuses_leaves_the_404_and_never_goes_to_wp_admin(): void {
		$ledger = new Ledger();
		$ledger->record( $this->about, 'old-about' );
		$ledger->set_target( 'page', 'old-about', $this->about, 'https://jobs.example.org/', 0 );
		$this->go_to( '/old-about/' );
		$this->assertSame( 'https://jobs.example.org/', $this->sent(), 'Precondition.' );

		$other = static fn(): string => 'https://evil.example/elsewhere';
		add_filter( 'kiln_hierarchy_guard_redirect_url', $other );
		$this->assertNull( $this->sent(), 'Only the host an administrator saved is allowed.' );
		$this->assertTrue( is_404() );
		$this->assertSame( '', wp_validate_redirect( 'https://jobs.example.org/', '' ), 'Nor is the saved host allowed afterwards.' );

		$allow = static fn( array $hosts ): array => array_merge( $hosts, [ 'evil.example' ] );
		add_filter( 'allowed_redirect_hosts', $allow );
		$this->assertSame( 'https://evil.example/elsewhere', $this->sent(), 'A site can allow another host, as for any redirect.' );
		remove_filter( 'allowed_redirect_hosts', $allow );
		remove_filter( 'kiln_hierarchy_guard_redirect_url', $other );
	}

	/**
	 * Runs in a separate process, because core sends headers only when nothing has
	 * been printed.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_core_s_no_cache_headers_replace_those_of_a_plugin_that_filters_the_redirect(): void {
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'company-info',
			]
		);
		$this->go_to( '/company/about/team/' );
		$order = [];
		$cache = static function ( array $headers ) use ( &$order ): array {
			$order[] = 'no-cache';
			return $headers;
		};
		$stop  = static function () use ( &$order ) {
			$order[] = 'redirect';
			return false;
		};
		add_filter( 'nocache_headers', $cache );
		add_filter( 'wp_redirect', $stop );

		$this->server->maybe_redirect();

		$this->assertSame( [ 'redirect', 'no-cache' ], $order );
		wp_redirect( home_url( '/' ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect,WordPressVIPMinimum.Security.ExitAfterRedirect.NoExit -- The filter above stops it.
		$this->assertSame( [ 'redirect', 'no-cache', 'redirect' ], $order, 'A later redirect of another plugin keeps its own headers.' );
	}

	/**
	 * Runs in a separate process, because the status code can't be reset.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_request_that_another_plugin_answered_with_410_is_not_redirected(): void {
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'company-info',
			]
		);
		$this->go_to( '/company/about/team/' );
		$this->assertNotNull( $this->server->target_for_current_request(), 'Precondition.' );

		http_response_code( 410 );

		$this->assertTrue( is_404(), 'Precondition.' );
		$this->assertNull( $this->server->target_for_current_request() );
	}

	public function test_redirects_an_old_subpage_url_to_the_new_permalink(): void {
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'company-info',
			]
		);
		$this->go_to( '/company/about/team/' );

		$this->assertTrue( is_404(), 'Precondition: the old URL no longer resolves.' );
		$target = $this->server->target_for_current_request();
		$this->assertNotNull( $target );
		$this->assertSame( home_url( '/company/company-info/team/' ), $target['url'] );
		$this->assertSame( 301, $target['status'] );
	}

	public function test_does_nothing_when_serving_is_off(): void {
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'company-info',
			]
		);
		$this->go_to( '/company/about/team/' );
		$this->assertSame( home_url( '/company/company-info/team/' ), $this->server->target_for_current_request()['url'] ?? null, 'Serving on: the old URL redirects.' );

		update_option( Settings::OPTION, [ 'serve_redirects' => false ] );

		$this->assertNull( $this->server->target_for_current_request() );
	}

	public function test_ignores_requests_that_are_not_get_or_head(): void {
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'company-info',
			]
		);
		$this->go_to( '/company/about/team/' );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->assertNull( $this->server->target_for_current_request() );

		$_SERVER['REQUEST_METHOD'] = 'HEAD';
		$this->assertNotNull( $this->server->target_for_current_request() );
	}

	public function test_does_nothing_for_pages_that_resolve(): void {
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'company-info',
			]
		);
		$this->go_to( '/company/about/team/' );
		$this->assertSame( home_url( '/company/company-info/team/' ), $this->server->target_for_current_request()['url'] ?? null, 'The old URL, a 404, redirects.' );

		$this->go_to( '/company/company-info/team/' );

		$this->assertFalse( is_404() );
		$this->assertNull( $this->server->target_for_current_request() );
	}

	public function test_a_new_page_at_the_old_path_is_served_not_redirected(): void {
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'company-info',
			]
		);
		$this->go_to( '/company/about/' );
		$this->assertSame( home_url( '/company/company-info/' ), $this->server->target_for_current_request()['url'] ?? null, 'Before a new page takes the old path, it redirects.' );

		self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => 'about',
				'post_parent' => $this->company,
			]
		);
		$this->go_to( '/company/about/' );

		$this->assertFalse( is_404() );
		$this->assertNull( $this->server->target_for_current_request() );
	}

	public function test_a_private_page_at_the_old_path_is_shown_to_its_readers_and_others_are_redirected(): void {
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'company-info',
			]
		);
		$this->go_to( '/company/about/' );
		$this->assertSame( home_url( '/company/company-info/' ), $this->server->target_for_current_request()['url'] ?? null, 'Before a private page takes the old path, it redirects.' );

		self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => 'about',
				'post_parent' => $this->company,
				'post_status' => 'private',
			]
		);
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->go_to( '/company/about/' );
		$this->assertFalse( is_404(), 'Precondition: an administrator may read the private page.' );
		$this->assertNull( $this->server->target_for_current_request(), 'The private page is shown, not redirected.' );

		wp_set_current_user( 0 );
		$this->go_to( '/company/about/' );
		$this->assertTrue( is_404(), 'Precondition: a visitor gets core’s 404.' );
		$this->assertSame( home_url( '/company/company-info/' ), $this->server->target_for_current_request()['url'] ?? null, 'A visitor is redirected.' );
	}

	public function test_preserves_pagination(): void {
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'company-info',
			]
		);
		$this->go_to( '/company/about/team/2/' );

		$this->assertTrue( is_404() );
		$target = $this->server->target_for_current_request();
		$this->assertSame( home_url( '/company/company-info/team/2/' ), $target['url'] );
	}

	public function test_preserves_the_query_string(): void {
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'company-info',
			]
		);
		$this->go_to( '/company/about/team/?utm_source=x' );

		$this->assertTrue( is_404() );
		$this->assertSame( home_url( '/company/company-info/team/?utm_source=x' ), $this->server->target_for_current_request()['url'] );
	}

	public function test_query_string_comes_from_the_request_uri(): void {
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'company-info',
			]
		);
		$this->go_to( '/company/about/team/?utm_source=x' );
		// QUERY_STRING as set by the nginx rule `/index.php?q=$uri&$args`.
		$_SERVER['QUERY_STRING'] = 'q=/company/about/team/&utm_source=x';

		$this->assertTrue( is_404() );
		$this->assertSame( home_url( '/company/company-info/team/?utm_source=x' ), $this->server->target_for_current_request()['url'] );
	}

	/**
	 * Query strings, the value that a filter on the redirect URL receives, and the
	 * value in the sent redirect.
	 *
	 * @return array<string,array{0:string,1:string,2:string}>
	 */
	public static function crafted_queries(): array {
		return [
			'markup'                => [ 'q=<script>alert(1)</script>', 'q=scriptalert(1)/script', 'q=scriptalert(1)/script' ],
			'encoded line break'    => [ 'a=1%0d%0aSet-Cookie:x=1', 'a=1Set-Cookie:x=1', 'a=1Set-Cookie:x=1' ],
			'quotes'                => [ 'a="b"&c=\'d\'', 'a=b&c=\'d\'', 'a=b&c=d' ],
			'space and braces'      => [ 'a=b c&d={e}', 'a=b%20c&d=e', 'a=b%20c&d=e' ],
			'percent-encoded UTF-8' => [ 'q=caf%C3%A9', 'q=caf%C3%A9', 'q=caf%C3%A9' ],
			'raw UTF-8'             => [ 'q=café', 'q=café', 'q=caf%C3%A9' ],
		];
	}

	/**
	 * @dataProvider crafted_queries
	 *
	 * @param string $query Query string of the request.
	 * @param string $seen  Query string that the filter receives.
	 * @param string $sent  Query string of the sent redirect.
	 */
	public function test_a_crafted_query_string_is_carried_over_only_as_url_characters( string $query, string $seen, string $sent ): void {
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'company-info',
			]
		);
		$this->go_to( '/company/about/team/' );
		$_SERVER['REQUEST_URI'] = '/company/about/team/?' . $query;
		$filtered               = '';
		$see                    = static function ( string $url ) use ( &$filtered ): string {
			$filtered = $url;
			return $url;
		};
		add_filter( 'kiln_hierarchy_guard_redirect_url', $see );

		$target = $this->server->target_for_current_request();
		remove_filter( 'kiln_hierarchy_guard_redirect_url', $see );

		$this->assertSame( home_url( '/company/company-info/team/?' . $seen ), $filtered, 'Read sanitized: a filter on the URL never sees the raw request.' );
		$this->assertSame( home_url( '/company/company-info/team/?' . $sent ), $target['url'] );
	}

	public function test_preserves_feed_and_embed_suffixes(): void {
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'company-info',
			]
		);

		$this->go_to( '/company/about/team/feed/' );
		$this->assertTrue( is_404() );
		$this->assertSame( home_url( '/company/company-info/team/feed/' ), $this->server->target_for_current_request()['url'] );

		$this->go_to( '/company/about/team/embed/' );
		$this->assertTrue( is_404() );
		$this->assertSame( home_url( '/company/company-info/team/embed/' ), $this->server->target_for_current_request()['url'] );
	}

	public function test_preserves_comment_page_suffix(): void {
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'company-info',
			]
		);

		$this->go_to( '/company/about/team/comment-page-2/' );
		$this->assertTrue( is_404() );
		$this->assertSame( home_url( '/company/company-info/team/comment-page-2/' ), $this->server->target_for_current_request()['url'] );
	}

	/**
	 * @testWith ["page"]
	 *           ["seite"]
	 *
	 * @param string $base The site's pagination base.
	 */
	public function test_preserves_the_page_number_with_the_site_s_pagination_base( string $base ): void {
		global $wp_rewrite;
		$before                      = $wp_rewrite->pagination_base;
		$wp_rewrite->pagination_base = $base;
		$wp_rewrite->flush_rules( false );
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'company-info',
			]
		);

		try {
			$this->go_to( "/company/about/team/{$base}/2/" );
			$sent = $this->server->target_for_current_request()['url'] ?? null;
		} finally {
			$wp_rewrite->pagination_base = $before;
			$wp_rewrite->flush_rules( false );
		}

		$this->assertSame( home_url( "/company/company-info/team/{$base}/2/" ), $sent );
	}

	public function test_preserves_trackback_suffix(): void {
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'company-info',
			]
		);

		$this->go_to( '/company/about/team/trackback/' );
		$this->assertTrue( is_404() );
		$this->assertSame( home_url( '/company/company-info/team/trackback/' ), $this->server->target_for_current_request()['url'] );
	}

	public function test_two_segment_old_url_redirects(): void {
		// Core's rule for attachments matches paths with two segments, so the query has the attachment variable and not pagename.
		$services = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'services',
			]
		);
		$design   = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => 'design',
				'post_parent' => $services,
			]
		);
		wp_update_post(
			[
				'ID'        => $services,
				'post_name' => 'solutions',
			]
		);

		$this->go_to( '/services/design/' );
		$this->assertTrue( is_404() );
		$this->assertSame( home_url( '/solutions/design/' ), $this->server->target_for_current_request()['url'] );
	}

	public function test_status_and_url_filters_apply_and_offsite_urls_are_refused(): void {
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'company-info',
			]
		);
		$this->go_to( '/company/about/team/' );

		$status = static fn(): int => 302;
		add_filter( 'kiln_hierarchy_guard_redirect_status', $status );
		$this->assertSame( 302, $this->server->target_for_current_request()['status'] );
		remove_filter( 'kiln_hierarchy_guard_redirect_status', $status );

		$offsite = static fn(): string => 'https://evil.example/elsewhere';
		add_filter( 'kiln_hierarchy_guard_redirect_url', $offsite );
		$this->assertNull( $this->server->target_for_current_request() );
		remove_filter( 'kiln_hierarchy_guard_redirect_url', $offsite );
	}

	public function test_unicode_slugs_resolve(): void {
		$cyrillic = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_title'  => 'О нас',
				'post_parent' => $this->company,
			]
		);
		$child    = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => 'team',
				'post_parent' => $cyrillic,
			]
		);
		$old_slug = get_post( $cyrillic )->post_name;
		$this->assertStringContainsString( '%', $old_slug, 'Precondition: core stores non-ASCII slugs percent-encoded.' );

		wp_update_post(
			[
				'ID'        => $cyrillic,
				'post_name' => 'about-us',
			]
		);

		$this->go_to( '/company/' . $old_slug . '/team/' );
		$this->assertTrue( is_404() );
		$this->assertSame( home_url( '/company/about-us/team/' ), $this->server->target_for_current_request()['url'] );

		$this->go_to( '/company/' . urldecode( $old_slug ) . '/team/' );
		$this->assertTrue( is_404() );
		$this->assertSame( home_url( '/company/about-us/team/' ), $this->server->target_for_current_request()['url'] );
	}

	public function test_index_php_permalink_structure(): void {
		$this->set_permalink_structure( '/index.php/%postname%/' );
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'company-info',
			]
		);
		$this->go_to( '/index.php/company/about/team/' );

		$this->assertTrue( is_404() );
		$target = $this->server->target_for_current_request();
		$this->assertSame( home_url( '/index.php/company/company-info/team/' ), $target['url'] );
	}

	public function test_hierarchical_custom_post_type_with_rewrite_prefix(): void {
		register_post_type(
			'hg_docs',
			[
				'public'       => true,
				'hierarchical' => true,
				'rewrite'      => [
					'slug'         => 'docs',
					'hierarchical' => true,
				],
			]
		);
		$this->set_permalink_structure( '/%postname%/' );

		$guide   = self::factory()->post->create(
			[
				'post_type' => 'hg_docs',
				'post_name' => 'guide',
			]
		);
		$install = self::factory()->post->create(
			[
				'post_type'   => 'hg_docs',
				'post_name'   => 'install',
				'post_parent' => $guide,
			]
		);
		$this->assertSame( home_url( '/docs/guide/install/' ), get_permalink( $install ), 'Precondition: the rewrite prefix is in the permalink.' );

		wp_update_post(
			[
				'ID'        => $guide,
				'post_name' => 'handbook',
			]
		);
		$this->go_to( '/docs/guide/install/' );

		$this->assertTrue( is_404() );
		$this->assertSame( home_url( '/docs/handbook/install/' ), $this->server->target_for_current_request()['url'] );
	}

	public function test_overlong_paths_are_ignored(): void {
		wp_update_post(
			[
				'ID'        => $this->about,
				'post_name' => 'company-info',
			]
		);
		$this->go_to( '/company/about/team' . str_repeat( '/x', 18 ) . '/' );

		$this->assertTrue( is_404() );
		$before = get_num_queries();
		$this->assertNull( $this->server->target_for_current_request() );
		$this->assertSame( 0, get_num_queries() - $before, 'The cap must stop the lookup before any query.' );

		$raise  = static fn(): int => 25;
		add_filter( 'kiln_hierarchy_guard_max_segments', $raise );
		$before = get_num_queries();
		$this->assertNull( $this->server->target_for_current_request() );
		$this->assertGreaterThan( 0, get_num_queries() - $before, 'With the cap raised the resolver runs and finds nothing.' );
		remove_filter( 'kiln_hierarchy_guard_max_segments', $raise );
	}

	public function test_never_redirects_to_the_requested_url(): void {
		$about = $this->page_whose_old_path_is_its_current_path();
		$this->assertSame( home_url( '/x/about/' ), get_permalink( $about ), 'Precondition: about now lives at x/about.' );

		$this->go_to( '/x/about/3/' );
		$this->assertTrue( is_404() );
		$this->assertNull( $this->server->target_for_current_request() );

		$this->go_to( '/x/about/3/?utm_source=x' );
		$this->assertTrue( is_404() );
		$this->assertNull( $this->server->target_for_current_request(), 'The carried-over query string must not defeat the guard.' );
	}

	public function test_never_redirects_to_the_requested_url_on_path_info_permalinks(): void {
		$this->set_permalink_structure( '/index.php/%postname%/' );
		$about = $this->page_whose_old_path_is_its_current_path();
		$this->assertSame( home_url( '/index.php/x/about/' ), get_permalink( $about ), 'Precondition: about now lives at index.php/x/about.' );

		$this->go_to( '/index.php/x/about/3/' );
		$this->assertTrue( is_404() );

		// With PATH_INFO, core removes index.php from $wp->request.
		$_SERVER['REQUEST_URI'] = '/index.php/x/about/3/';
		$_SERVER['PATH_INFO']   = '/x/about/3/';
		$GLOBALS['wp']->parse_request();
		$this->assertSame( 'x/about/3', $GLOBALS['wp']->request, 'Precondition: the request path omits index.php.' );

		$this->assertNull( $this->server->target_for_current_request() );
	}

	/**
	 * Creates a page whose old path is the same as its current path: moves about
	 * from x to y, renames x, and gives its slug to y.
	 *
	 * @return int ID of the about page.
	 */
	private function page_whose_old_path_is_its_current_path(): int {
		$x     = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'x',
			]
		);
		$y     = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'y',
			]
		);
		$about = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => 'about',
				'post_parent' => $x,
			]
		);

		wp_update_post(
			[
				'ID'          => $about,
				'post_parent' => $y,
			]
		);
		wp_update_post(
			[
				'ID'        => $x,
				'post_name' => 'x-old',
			]
		);
		wp_update_post(
			[
				'ID'        => $y,
				'post_name' => 'x',
			]
		);
		return $about;
	}

	/**
	 * Returns the plugin's registered Server instance.
	 *
	 * @return Server
	 */
	private function server_from_plugin(): Server {
		global $wp_filter;
		foreach ( $wp_filter['template_redirect']->callbacks[9] ?? [] as $callback ) {
			if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof Server ) {
				return $callback['function'][0];
			}
		}
		$this->fail( 'No Server registered at template_redirect priority 9.' );
	}

	public function test_a_redirect_a_restore_can_undo_is_a_302(): void {
		global $wpdb;

		// The same data as after the trash of about: team is under company with a marker, company has an alias, and about has a record of its own path.
		add_filter( 'kiln_hierarchy_guard_trash_policy', static fn(): string => Settings::POLICY_KEEP );
		wp_trash_post( $this->about );
		$wpdb->update( $wpdb->posts, [ 'post_parent' => $this->company ], [ 'ID' => $this->team ] );
		clean_post_cache( $this->team );
		Markers::add( $this->team, Markers::moved_key( $this->about ), Markers::encode_moved( $this->company, 'team', 'team', time() ) );
		$ledger = new Ledger();
		$ledger->record_alias( 'page', $this->company, 'company/about' );
		$ledger->record( $this->about, 'company/about' );

		$this->go_to( '/company/about/team/' );
		$target = $this->server->target_for_current_request();

		$this->assertSame( home_url( '/company/team/' ), $target['url'] );
		$this->assertSame( 302, $target['status'], 'Browsers must not keep it: a restore moves team back.' );
	}

	public function test_a_request_whose_holder_lookup_fails_sends_nothing_and_keeps_nothing(): void {
		$ledger = new Ledger();
		$ledger->record( $this->team, 'old/team' );
		$ledger->record_root( 'page', 'old' );
		// The root list alone would lead /old/team/ to this page.
		self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'team',
			]
		);
		$seek = static fn( string $query ): bool => str_starts_with( $query, 'SELECT pm.meta_key, pm.post_id FROM' );

		$this->go_to( '/old/team/' );
		$this->assertNull( Harness::while_failing( $seek, [ $this->server, 'target_for_current_request' ] ), 'A lookup that failed sends nothing: WordPress\'s own 404 stands.' );

		// Don't call go_to() here, because it flushes the cache.
		$this->assertSame(
			[
				'url'    => home_url( '/company/about/team/' ),
				'status' => 301,
				'host'   => '',
			],
			$this->server->target_for_current_request(),
			'The next request looks again: the failure was not kept.'
		);
	}

	public function test_a_request_whose_override_read_fails_sends_nothing(): void {
		$ledger = new Ledger();
		$ledger->record( $this->about, 'old-offers' );
		$ledger->set_target( 'page', 'old-offers', $this->about, 'https://shop.example.com/sale/', 302 );
		$key  = Ledger::target_key( 'page', 'old-offers' );
		$read = static fn( string $query ): bool => str_starts_with( $query, 'SELECT meta_value FROM' ) && str_contains( $query, $key );

		$this->go_to( '/old-offers/' );
		$this->assertNull( Harness::while_failing( $read, [ $this->server, 'target_for_current_request' ] ), 'Not the holder page with a 301: the record\'s URL and code were never read.' );

		// Don't call go_to() here, because it flushes the cache.
		$this->assertSame(
			[
				'url'    => 'https://shop.example.com/sale/',
				'status' => 302,
				'host'   => 'shop.example.com',
			],
			$this->server->target_for_current_request(),
			'The next request reads it again.'
		);
	}

	public function test_a_request_whose_check_for_a_holder_in_the_trash_fails_sends_nothing(): void {
		global $wpdb;

		// The page of /old-x/ is in the Trash, and the root list has the same path. Restoring the page would undo the redirect.
		$ledger = new Ledger();
		$gone   = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'x',
			]
		);
		$ledger->record( $gone, 'old-x' );
		$wpdb->update( $wpdb->posts, [ 'post_status' => 'trash' ], [ 'ID' => $gone ] );
		clean_post_cache( $gone );
		$ledger->record_root( 'page', 'old-x' );
		self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'team',
			]
		);
		$check = static fn( string $query ): bool => str_starts_with( $query, 'SELECT 1 FROM' ) && str_contains( $query, "p.post_status = 'trash' LIMIT 1" );

		$this->go_to( '/old-x/team/' );
		$this->assertSame( 302, $this->server->target_for_current_request()['status'], 'Precondition: a redirect a restore could undo.' );

		$this->assertNull( Harness::while_failing( $check, [ $this->server, 'target_for_current_request' ] ), 'Not a 301 that browsers keep after the restore.' );
	}

	/**
	 * Queries that check whether a page in the Trash has the record of a path.
	 *
	 * @return array<string,array{0:callable}>
	 */
	public static function failing_trash_reads(): array {
		return [
			'the posts in the trash that hold it' => [ static fn( string $query ): bool => str_starts_with( $query, 'SELECT pm.post_id FROM' ) && str_contains( $query, "p.post_status = 'trash'" ) ],
			'whether its newest entry is theirs'  => [ static fn( string $query ): bool => str_starts_with( $query, 'SELECT p.post_status FROM' ) ],
		];
	}

	/**
	 * @dataProvider failing_trash_reads
	 *
	 * @param callable $read Checks whether a query should fail.
	 */
	public function test_a_request_whose_read_of_the_trash_s_hold_fails_sends_nothing( callable $read ): void {
		global $wpdb;

		// The newest record of /old-path/ belongs to a page in the Trash, so the URL isn't redirected.
		$ledger = new Ledger();
		$ledger->record( $this->about, 'old-path' );
		$gone = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'gone',
			]
		);
		$ledger->record( $gone, 'old-path' );
		$wpdb->update( $wpdb->posts, [ 'post_status' => 'trash' ], [ 'ID' => $gone ] );
		clean_post_cache( $gone );

		$this->go_to( '/old-path/' );
		$this->assertNull( $this->server->target_for_current_request(), 'Precondition: left alone.' );

		$this->assertNull( Harness::while_failing( $read, [ $this->server, 'target_for_current_request' ] ), 'Not a redirect to About, which a restore would make wrong.' );
	}

	public function test_a_url_target_whose_chained_check_fails_is_not_sent(): void {
		$ledger = new Ledger();
		$ledger->record( $this->about, 'old-a' );
		$ledger->set_target( 'page', 'old-a', $this->about, home_url( '/careers/' ), 0 );
		$careers = Ledger::key( 'page', 'careers' );
		$seek    = static fn( string $query ): bool => str_starts_with( $query, 'SELECT pm.meta_key, pm.post_id FROM' ) && str_contains( $query, $careers );

		$this->go_to( '/old-a/' );
		$this->assertSame( home_url( '/careers/' ), $this->server->target_for_current_request()['url'], 'Precondition: /careers/ is no old URL, so it is sent.' );

		$this->assertNull( Harness::while_failing( $seek, [ $this->server, 'target_for_current_request' ] ), 'Whether /careers/ is another old URL was never read.' );
	}

	/**
	 * Returns a function that checks whether a query reads an option.
	 *
	 * @param string $option Option name.
	 * @return callable
	 */
	private static function reads_option( string $option ): callable {
		return static fn( string $query ): bool => str_contains( $query, "option_name = '" . $option . "'" );
	}

	public function test_a_request_whose_root_list_read_fails_sends_nothing_and_keeps_nothing(): void {
		( new Ledger() )->record_root( 'page', 'old' );
		$this->go_to( '/old/company/' );
		// Remove the option from the cache.
		wp_cache_delete( Root_List::OPTION, 'options' );

		$this->assertNull( Harness::while_failing( self::reads_option( Root_List::OPTION ), [ $this->server, 'target_for_current_request' ] ) );

		$this->assertArrayNotHasKey( Root_List::OPTION, (array) wp_cache_get( 'notoptions', 'options' ), 'Not listed as having no row.' );
		$this->assertSame(
			[
				'url'    => home_url( '/company/' ),
				'status' => 301,
				'host'   => '',
			],
			$this->server->target_for_current_request(),
			'The next request, on the same cache, reads the list again.'
		);
	}

	public function test_a_request_whose_read_of_a_root_record_s_override_fails_sends_nothing_and_keeps_nothing(): void {
		$ledger = new Ledger();
		$ledger->record_root( 'page', 'old' );
		$ledger->set_target( 'page', 'old', 0, '', 302 );
		$this->go_to( '/old/company/' );
		wp_cache_delete( Root_List::TARGETS, 'options' );

		$this->assertNull( Harness::while_failing( self::reads_option( Root_List::TARGETS ), [ $this->server, 'target_for_current_request' ] ), 'Not a 301 for the chosen 302 it never read.' );

		$this->assertArrayNotHasKey( Root_List::TARGETS, (array) wp_cache_get( 'notoptions', 'options' ), 'Not listed as having no row.' );
		$this->assertSame(
			[
				'url'    => home_url( '/company/' ),
				'status' => 302,
				'host'   => '',
			],
			$this->server->target_for_current_request(),
			'The next request, on the same cache, reads the override again.'
		);
	}

	public function test_a_request_whose_read_of_the_moved_markers_fails_sends_nothing_and_keeps_nothing(): void {
		// Restoring About could move Team back.
		( new Ledger() )->record( $this->team, 'old-team' );
		Markers::add( $this->team, Markers::moved_key( $this->about ), Markers::encode_moved( $this->about, 'team', 'team', time() ) );
		$this->go_to( '/old-team/' );
		$this->assertSame( 302, $this->server->target_for_current_request()['status'], 'Precondition: a restore could still move it back.' );
		// Remove the markers from the cache.
		wp_cache_delete( $this->team, 'post_meta' );
		$meta = static fn( string $query ): bool => 1 === preg_match( '/FROM \S*postmeta WHERE post_id IN \(/', $query );

		$this->assertNull( Harness::while_failing( $meta, [ $this->server, 'target_for_current_request' ] ), 'Not a 301 that browsers keep after the restore.' );

		$this->assertSame( 302, $this->server->target_for_current_request()['status'], 'The next request, on the same cache, reads the markers again.' );
	}

	public function test_a_url_target_is_sent_for_its_exact_old_url_only(): void {
		$ledger = new Ledger();
		$ledger->record( $this->company, 'old/sub' );
		$ledger->record( $this->about, 'old/sub/about' );
		$ledger->set_target( 'page', 'old/sub/about', $this->about, 'https://jobs.example.org/about/', 0 );

		$this->go_to( '/old/sub/about/?ref=mail' );
		$this->assertTrue( is_404() );
		$this->assertSame(
			[
				'url'    => 'https://jobs.example.org/about/?ref=mail',
				'status' => 301,
				'host'   => 'jobs.example.org',
			],
			$this->server->target_for_current_request(),
			'Another host: the one saved, which maybe_redirect() allows.'
		);

		$this->go_to( '/old/sub/about/feed/' );
		$this->assertTrue( is_404() );
		$this->assertSame( 'https://jobs.example.org/about/', $this->server->target_for_current_request()['url'], 'Suffixes are re-applied to pages only.' );

		$this->go_to( '/old/sub/about/team/' );
		$this->assertSame( home_url( '/company/about/team/' ), $this->server->target_for_current_request()['url'], 'A longer path goes past the URL target to the shorter prefix.' );
	}

	public function test_a_same_site_url_target_is_sent_with_the_scheme_core_gives_permalinks(): void {
		$https = $_SERVER['HTTPS'] ?? null;
		$home  = static fn(): string => 'http://example.org';
		add_filter( 'pre_option_home', $home );
		try {
			$ledger = new Ledger();
			$ledger->record( $this->about, 'old-about' );
			$ledger->set_target( 'page', 'old-about', $this->about, 'http://example.org/careers/', 0 );
			$this->assertSame( '/careers/', get_post_meta( $this->about, Ledger::target_key( 'page', 'old-about' ), true )['url'], 'Precondition: stored as its path.' );

			$this->go_to( '/old-about/' );
			$_SERVER['HTTPS'] = 'on';
			$this->assertSame( 'https://example.org/careers/', $this->server->target_for_current_request()['url'], 'An https visitor stays on https, as a page target does.' );

			unset( $_SERVER['HTTPS'] );
			$this->assertSame( 'http://example.org/careers/', $this->server->target_for_current_request()['url'], 'Otherwise the home URL\'s scheme.' );

			$ledger->set_target( 'page', 'old-about', $this->about, 'http://jobs.example.net/careers/', 0 );
			$_SERVER['HTTPS'] = 'on';
			$this->assertSame( 'http://jobs.example.net/careers/', $this->server->target_for_current_request()['url'], 'Another site keeps its own scheme.' );
		} finally {
			remove_filter( 'pre_option_home', $home );
			if ( null === $https ) {
				unset( $_SERVER['HTTPS'] );
			} else {
				$_SERVER['HTTPS'] = $https;
			}
		}
	}

	public function test_a_chosen_code_is_sent_as_chosen(): void {
		$ledger = new Ledger();
		$ledger->record( $this->about, 'old-about' );
		$ledger->set_target( 'page', 'old-about', $this->about, '', 302 );

		$this->go_to( '/old-about/team/' );
		$this->assertSame(
			[
				'url'    => home_url( '/company/about/team/' ),
				'status' => 302,
				'host'   => '',
			],
			$this->server->target_for_current_request()
		);

		$ledger->set_target( 'page', 'old-about', $this->about, '', 301 );
		$this->go_to( '/old-about/team/' );
		$this->assertSame( 301, $this->server->target_for_current_request()['status'] );
	}

	public function test_a_url_target_that_is_not_http_is_never_sent(): void {
		$ledger = new Ledger();
		$ledger->record( $this->about, 'old-about' );
		$ledger->set_target( 'page', 'old-about', $this->about, 'https://example.org/', 0 );
		$this->go_to( '/old-about/' );

		$scheme = static fn(): string => 'javascript:alert(1)';
		add_filter( 'kiln_hierarchy_guard_redirect_url', $scheme );
		$this->assertNull( $this->server->target_for_current_request() );
		remove_filter( 'kiln_hierarchy_guard_redirect_url', $scheme );

		$passed = [];
		$spy    = static function ( $value, $target ) use ( &$passed ) {
			$passed[ current_filter() ] = $target;
			return $value;
		};
		add_filter( 'kiln_hierarchy_guard_redirect_status', $spy, 10, 2 );
		add_filter( 'kiln_hierarchy_guard_redirect_url', $spy, 10, 2 );
		$this->assertSame( 'https://example.org/', $this->server->target_for_current_request()['url'] );
		remove_filter( 'kiln_hierarchy_guard_redirect_status', $spy );
		remove_filter( 'kiln_hierarchy_guard_redirect_url', $spy );
		$this->assertSame(
			[
				'kiln_hierarchy_guard_redirect_status' => null,
				'kiln_hierarchy_guard_redirect_url'    => null,
			],
			$passed,
			'Both filters get no post for a URL target.'
		);
	}

	public function test_a_url_target_filtered_to_a_url_with_no_scheme_is_never_sent(): void {
		$ledger = new Ledger();
		$ledger->record( $this->about, 'old-about' );
		$ledger->set_target( 'page', 'old-about', $this->about, 'https://example.org/', 0 );
		$this->go_to( '/old-about/' );

		foreach ( [ '//evil.example.org/x', '/relative/', 'evil.example.org/x', 'ftp://example.org/' ] as $url ) {
			$to = static fn(): string => $url;
			add_filter( 'kiln_hierarchy_guard_redirect_url', $to );
			$this->assertNull( $this->server->target_for_current_request(), $url . ' is not http(s).' );
			remove_filter( 'kiln_hierarchy_guard_redirect_url', $to );
		}
		$this->assertSame( 'https://example.org/', $this->server->target_for_current_request()['url'], 'Unfiltered, it is sent.' );
	}

	public function test_a_url_target_on_this_site_at_the_requested_path_is_not_sent(): void {
		$ledger = new Ledger();
		$ledger->record( $this->about, 'old-about' );
		$ledger->set_target( 'page', 'old-about', $this->about, home_url( '/old-about/' ), 0 );
		$this->go_to( '/old-about/' );

		$this->assertNull( $this->server->target_for_current_request(), 'That would loop.' );

		$ledger->set_target( 'page', 'old-about', $this->about, 'https://other.example.org/old-about/', 0 );
		$this->assertSame( 'https://other.example.org/old-about/', $this->server->target_for_current_request()['url'], 'The same path on another host does not.' );
	}

	public function test_a_url_target_on_another_port_is_sent_and_the_other_scheme_still_loops(): void {
		$ledger = new Ledger();
		$ledger->record( $this->about, 'old-about' );
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$port = wp_parse_url( home_url(), PHP_URL_PORT );
		$this->go_to( '/old-about/' );

		// The same URL with HTTPS, and with an explicit port.
		foreach ( [ set_url_scheme( home_url( '/old-about/' ), 'https' ), 'http://' . $host . ':' . ( $port ?? 80 ) . '/old-about/' ] as $url ) {
			$ledger->set_target( 'page', 'old-about', $this->about, $url, 0 );
			$this->assertNull( $this->server->target_for_current_request(), $url . ' is this site: that would loop.' );
		}

		$other = 'http://' . $host . ':' . ( 8080 === $port ? 8081 : 8080 ) . '/old-about/';
		$ledger->set_target( 'page', 'old-about', $this->about, $other, 0 );
		$this->assertSame( $other, $this->server->target_for_current_request()['url'] ?? null, 'Another port is another site.' );
	}

	public function test_url_targets_that_send_each_other_round_are_stopped_however_long_the_loop(): void {
		$ledger = new Ledger();
		foreach ( [ 2, 7 ] as $length ) {
			for ( $i = 1; $i <= $length; $i++ ) {
				$holder = self::factory()->post->create(
					[
						'post_type' => 'page',
						'post_name' => "holder-$length-$i",
					]
				);
				$ledger->record( $holder, "loop-$length-$i" );
				$ledger->set_target( 'page', "loop-$length-$i", $holder, home_url( '/loop-' . $length . '-' . ( $i % $length + 1 ) . '/' ), 0 );
			}
			for ( $i = 1; $i <= $length; $i++ ) {
				$this->go_to( "/loop-$length-$i/" );
				$this->assertTrue( is_404() );
				$this->assertNull( $this->server->target_for_current_request(), "A loop of $length: /loop-$length-$i/ sends nothing, so it is a plain 404." );
			}
		}
	}

	public function test_a_query_string_on_the_request_does_not_turn_the_loop_guard_off(): void {
		$ledger = new Ledger();
		foreach ( [
			'old-a' => '/old-b/',
			'old-b' => '/old-a/',
		] as $from => $to ) {
			$holder = self::factory()->post->create(
				[
					'post_type' => 'page',
					'post_name' => 'holder-' . $from,
				]
			);
			$ledger->record( $holder, $from );
			$ledger->set_target( 'page', $from, $holder, home_url( $to ), 0 );
		}
		$post = self::factory()->post->create();

		// url_to_postid() uses the p, page_id and attachment_id arguments before the path.
		foreach ( [ '?p=' . $post, '?page_id=' . $this->about ] as $query ) {
			foreach ( [ '/old-a/', '/old-b/' ] as $old ) {
				$this->go_to( $old . $query );
				$this->assertTrue( is_404(), 'Precondition: ' . $old . $query . ' is a 404.' );
				$this->assertNull( $this->server->target_for_current_request(), $old . $query . ' sends nothing.' );
			}
		}
	}

	public function test_a_url_target_on_this_site_at_a_live_page_or_post_is_still_sent(): void {
		$ledger = new Ledger();
		$ledger->record( $this->about, 'old-about' );
		$this->go_to( '/old-about/' );

		$ledger->set_target( 'page', 'old-about', $this->about, home_url( '/company/about/team/' ), 0 );
		$this->assertSame( home_url( '/company/about/team/' ), $this->server->target_for_current_request()['url'] ?? null );

		// A blog post uses a path that a page has a record of, so the target isn't redirected.
		self::factory()->post->create( [ 'post_name' => 'news' ] );
		$ledger->record( $this->team, 'news' );
		$ledger->set_target( 'page', 'old-about', $this->about, home_url( '/news/' ), 0 );
		$this->assertSame( home_url( '/news/' ), $this->server->target_for_current_request()['url'] ?? null );
	}

	public function test_a_url_target_at_the_requested_path_in_another_script_is_not_sent(): void {
		$ledger = new Ledger();
		$ledger->record( $this->about, Paths::normalize( 'café' ) );
		$ledger->set_target( 'page', 'caf%c3%a9', $this->about, home_url( '/careers/' ), 0 );
		$this->go_to( '/caf%C3%A9/' );
		$this->assertSame( home_url( '/careers/' ), $this->server->target_for_current_request()['url'] ?? null, 'A URL target at another path is sent.' );

		foreach ( [ home_url( '/café/' ), home_url( '/caf%C3%A9/' ), home_url( '/caf%c3%a9' ) ] as $url ) {
			$ledger->set_target( 'page', 'caf%c3%a9', $this->about, $url, 0 );
			foreach ( [ '/caf%C3%A9/', '/caf%c3%a9/' ] as $request ) {
				$this->go_to( $request );
				$this->assertNull( $this->server->target_for_current_request(), $url . ' from ' . $request . ' would loop.' );
			}
		}
	}

	public function test_a_url_target_filtered_to_a_url_with_no_host_is_never_sent(): void {
		$ledger = new Ledger();
		$ledger->record( $this->about, 'old-about' );
		$ledger->set_target( 'page', 'old-about', $this->about, 'https://example.org/', 0 );
		$this->go_to( '/old-about/' );

		foreach ( [ 'http:example.org', 'https:///x', 'http:/path' ] as $url ) {
			$to = static fn(): string => $url;
			add_filter( 'kiln_hierarchy_guard_redirect_url', $to );
			$this->assertNull( $this->server->target_for_current_request(), $url . ' has no host.' );
			remove_filter( 'kiln_hierarchy_guard_redirect_url', $to );
		}
		$this->assertSame( 'https://example.org/', $this->server->target_for_current_request()['url'] ?? null, 'Unfiltered, it is sent.' );
	}

	public function test_a_live_page_at_the_old_url_wins_over_a_url_target(): void {
		$ledger = new Ledger();
		$ledger->record( $this->about, 'news' );
		$ledger->set_target( 'page', 'news', $this->about, 'https://example.org/', 302 );
		$this->go_to( '/news/' );
		$this->assertSame(
			[
				'url'    => 'https://example.org/',
				'status' => 302,
				'host'   => 'example.org',
			],
			$this->server->target_for_current_request(),
			'While no page is at the old URL, the URL target is sent.'
		);

		self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'news',
			]
		);

		$this->go_to( '/news/' );
		$this->assertFalse( is_404() );
		$this->assertNull( $this->server->target_for_current_request() );
	}

	public function test_the_query_string_goes_before_a_url_target_s_fragment(): void {
		$ledger = new Ledger();
		$ledger->record( $this->about, 'old-about' );
		$ledger->set_target( 'page', 'old-about', $this->about, 'https://example.org/landing/#section', 0 );
		$this->go_to( '/old-about/?utm_source=news' );
		$this->assertSame( 'https://example.org/landing/?utm_source=news#section', $this->server->target_for_current_request()['url'] );

		$ledger->set_target( 'page', 'old-about', $this->about, 'https://example.org/landing/?ref=hg#section', 0 );
		$this->assertSame( 'https://example.org/landing/?ref=hg&utm_source=news#section', $this->server->target_for_current_request()['url'] );
	}

	/**
	 * Registers a hierarchical post type at /docs/.
	 */
	private function register_docs(): void {
		register_post_type(
			'hg_docs',
			[
				'public'       => true,
				'hierarchical' => true,
				'rewrite'      => [ 'slug' => 'docs' ],
			]
		);
		Post_Types::reset();
	}

	public function test_a_type_s_room_is_the_segment_cap_less_its_rewrite_prefix(): void {
		$this->register_docs();
		$this->set_permalink_structure( '/%postname%/' );
		add_filter( 'kiln_hierarchy_guard_max_segments', static fn(): int => 3 );

		$this->assertSame( 3, Server::room( 'page' ) );
		$this->assertSame( 2, Server::room( 'hg_docs' ) );
	}

	public function test_the_refusal_names_why_the_server_would_not_send_a_record_first_reason_first(): void {
		$this->register_docs();
		$this->set_permalink_structure( '/%postname%/' );
		add_filter( 'kiln_hierarchy_guard_max_segments', static fn(): int => 3 );
		$ledger = new Ledger();
		$ledger->record( $this->team, 'old-team' );

		$this->assertNull( Server::refusal( 'page', 'a/b/c', '' ), 'Three segments, at the cap.' );
		$this->assertSame( Server::REFUSAL_TOO_DEEP, Server::refusal( 'page', 'a/b/c/d', '' ) );
		$this->assertSame( Server::REFUSAL_TOO_DEEP, Server::refusal( 'page', 'a/b/c', '', 1 ), 'Counting the segment of the URLs under it.' );
		$this->assertNull( Server::refusal( 'hg_docs', 'a/b', '' ), 'docs/a/b: three segments, at the cap.' );
		$this->assertSame( Server::REFUSAL_TOO_DEEP, Server::refusal( 'hg_docs', 'a/b/c', '' ), 'docs/a/b/c: four.' );

		$this->assertSame( Server::REFUSAL_LOOP, Server::refusal( 'page', 'gone', home_url( '/gone/' ) ) );
		$this->assertSame( Server::REFUSAL_LOOP, Server::refusal( 'hg_docs', 'gone', home_url( '/docs/gone/' ) ) );
		$this->assertNull( Server::refusal( 'hg_docs', 'gone', home_url( '/gone/' ) ), 'Not the docs URL.' );
		$this->assertNull( Server::refusal( 'page', 'gone', '' ), 'A page target never loops here.' );
		$this->assertSame( Server::REFUSAL_CHAINED, Server::refusal( 'page', 'gone', home_url( '/old-team/' ) ), 'Another old URL this plugin redirects.' );
		$this->assertNull( Server::refusal( 'page', 'gone', 'https://example.org/gone/' ), 'Another host.' );

		update_option( Settings::OPTION, [ 'serve_redirects' => false ] );
		$this->assertSame( Server::REFUSAL_OFF, Server::refusal( 'page', 'gone', '' ) );
		$this->assertSame( Server::REFUSAL_LOOP, Server::refusal( 'page', 'gone', home_url( '/gone/' ) ), 'What the record itself makes unsendable comes first.' );

		$this->set_permalink_structure( '' );
		$this->assertSame( Server::REFUSAL_OFF, Server::refusal( 'page', 'gone', '' ), 'The switch is the first reason of the two.' );
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->assertSame( Server::REFUSAL_PLAIN, Server::refusal( 'page', 'gone', '' ) );
		$this->assertSame( Server::REFUSAL_LOOP, Server::refusal( 'page', 'gone', home_url( '/gone/' ) ), 'Read as the old URL it would have with pretty permalinks.' );
		$this->assertSame( Server::REFUSAL_LOOP, Server::refusal( 'hg_docs', 'gone', home_url( '/docs/gone/' ) ), 'With the type\'s rewrite slug.' );
	}

	public function test_a_url_target_at_its_own_old_url_is_not_sent_from_a_url_under_it(): void {
		$ledger = new Ledger();
		$ledger->record( $this->about, 'old-about' );
		$ledger->set_target( 'page', 'old-about', $this->about, home_url( '/old-about/' ), 0 );

		$this->go_to( '/old-about/2/' );
		$this->assertTrue( is_404() );
		$this->assertNull( $this->server->target_for_current_request(), 'It would send the visitor to its own old URL, which it refuses.' );
	}

	public function test_the_status_is_the_chosen_code_or_the_automatic_one_through_the_filter(): void {
		$this->assertSame( 301, Server::status_for( 0, false, null, 'old' ) );
		$this->assertSame( 302, Server::status_for( 0, true, null, 'old' ) );
		$this->assertSame( 301, Server::status_for( 301, true, null, 'old' ), 'A chosen code wins.' );
		$this->assertSame( 302, Server::status_for( 302, false, null, 'old' ) );

		$seen   = [];
		$filter = static function ( int $status, $post, string $path ) use ( &$seen ): int {
			$seen = [ $status, $post instanceof \WP_Post ? $post->ID : null, $path ];
			return 307;
		};
		add_filter( 'kiln_hierarchy_guard_redirect_status', $filter, 10, 3 );
		$this->assertSame( 307, Server::status_for( 0, true, get_post( $this->team ), 'company/old' ) );
		$this->assertSame( [ 302, $this->team, 'company/old' ], $seen );
		remove_filter( 'kiln_hierarchy_guard_redirect_status', $filter, 10 );

		add_filter( 'kiln_hierarchy_guard_redirect_status', static fn(): int => 200 );
		$this->assertSame( 301, Server::status_for( 302, false, null, 'old' ), 'Anything but a redirect status is 301.' );
	}

	public function test_a_type_is_served_while_built_in_redirects_are_on_permalinks_are_pretty_and_the_type_is_viewable(): void {
		register_post_type(
			'hg_hidden',
			[
				'public'             => true,
				'hierarchical'       => true,
				'publicly_queryable' => false,
			]
		);

		$this->assertTrue( Server::serves( 'page' ) );
		$this->assertFalse( Server::serves( 'hg_hidden' ), 'Not viewable.' );
		$this->assertFalse( Server::serves( '' ) );

		$this->set_permalink_structure( '' );
		$this->assertFalse( Server::serves( 'page' ), 'Plain permalinks.' );

		$this->set_permalink_structure( '/%postname%/' );
		update_option( Settings::OPTION, [ 'serve_redirects' => false ] );
		$this->assertFalse( Server::serves( 'page' ), 'Built-in redirects off.' );
		unregister_post_type( 'hg_hidden' );
	}
}
