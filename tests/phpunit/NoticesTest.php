<?php
/**
 * Tests for the admin notices.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Admin\Csv_Download;
use KilnHierarchyGuard\Admin\Notices;
use KilnHierarchyGuard\Batch\Queue;
use KilnHierarchyGuard\Redirects\Pairs;
use KilnHierarchyGuard\Redirects\Providers;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Trash\Change_Log;
use WP_HTML_Decoder;
use WP_HTML_Tag_Processor;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Admin\Notices
 */
final class NoticesTest extends WP_UnitTestCase {

	use Trash_Fixtures;

	/**
	 * Page IDs, keyed by slug.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	private int $admin;

	private Change_Log $log;

	private Notices $notice;

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings::OPTION );
		Post_Types::reset();
		Harness::new_request();
		$this->admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin );
		$this->log          = new Change_Log();
		$this->notice       = new Notices( $this->log, new Queue(), new Pairs(), new Providers() );
		$this->ids          = $this->make_tree();
		$GLOBALS['typenow'] = 'page';
	}

	public function tear_down(): void {
		unset( $GLOBALS['typenow'], $GLOBALS['post'] );
		$_GET = [];
		$this->set_permalink_structure( '' );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Trashes About with pretty permalinks and returns core's trash notice.
	 *
	 * @return string Text of the notice.
	 */
	private function trash_about(): string {
		$this->set_permalink_structure( '/%postname%/' );
		wp_trash_post( $this->ids['about'] );
		return sprintf( $this->appended( [ 'trashed' => 1 ] )['page']['trashed'], '1' );
	}

	/**
	 * Returns core's messages after append(), on a list screen whose URL links to a
	 * change.
	 *
	 * @param array<string,int> $counts Counts keyed by action.
	 * @param string|null       $change Change ID, or null for the user's latest change.
	 * @return array<string,array<string,string>>
	 */
	private function appended( array $counts, ?string $change = null ): array {
		$change = $change ?? (string) ( $this->log->latest( $this->admin )['id'] ?? '' );
		$_GET   = [
			Notices::ARG_CHANGE => $change,
			Notices::ARG_DRAFTS => '0',
			Notices::ARG_NONCE  => wp_create_nonce( Notices::ARG_CHANGE . '_' . $change . '_0' ),
		];
		return $this->notice->append( $this->core_messages(), $counts );
	}

	/**
	 * Redirects to the list screen as core does after a trash or restore, starts
	 * the next request there and returns core's message.
	 *
	 * @param string $slot   Core's message key: trashed or untrashed.
	 * @param int    ...$ids IDs of the pages.
	 * @return string
	 */
	private function landed( string $slot, int ...$ids ): string {
		$count = count( $ids );
		$url   = apply_filters( 'wp_redirect', admin_url( "edit.php?post_type=page&{$slot}={$count}&ids=" . implode( ',', $ids ) ), 302 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter.
		Harness::new_request();
		$this->land_on( $url );
		return sprintf( $this->notice->append( $this->core_messages(), [ $slot => $count ] )['page'][ $slot ], (string) $count );
	}

	/**
	 * Sets the query arguments of a URL.
	 *
	 * @param string $url URL.
	 */
	private function land_on( string $url ): void {
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $_GET );
	}

	/**
	 * Returns the notice about changed URLs for the administrator's latest change.
	 *
	 * @return array{type:string,message:string}|null
	 */
	private function urls_notice(): ?array {
		return $this->notice->urls_notice( $this->log->latest( $this->admin ) );
	}

	/**
	 * Returns the output of render() on the Pages list.
	 *
	 * @return string
	 */
	private function rendered(): string {
		set_current_screen( 'edit-page' );
		ob_start();
		$this->notice->render();
		return (string) ob_get_clean();
	}

	/**
	 * Renames About in the classic editor and returns the recorded change.
	 *
	 * @return array<string,mixed>
	 */
	private function save_about(): array {
		$this->set_permalink_structure( '/%postname%/' );
		$this->as_classic_save(
			fn() => wp_update_post(
				[
					'ID'        => $this->ids['about'],
					'post_name' => 'about-us',
				]
			)
		);
		return $this->log->latest( $this->admin );
	}

	/**
	 * Renames About outside the editors and the Pages list, as a plugin does, and
	 * returns the change recorded for the administrator.
	 *
	 * @param string $slug New slug.
	 * @return array<string,mixed>|null
	 */
	private function save_elsewhere( string $slug ): ?array {
		$this->set_permalink_structure( '/%postname%/' );
		Harness::new_request();
		wp_update_post(
			[
				'ID'        => $this->ids['about'],
				'post_name' => $slug,
			]
		);
		$change = $this->log->latest( $this->admin );
		Harness::new_request();
		return $change;
	}

	/**
	 * Returns the output of render() on the edit screen.
	 *
	 * @param int  $post_id Post ID.
	 * @param bool $blocks  Whether the screen uses the block editor.
	 * @return string
	 */
	private function rendered_on_edit( int $post_id, bool $blocks = false ): string {
		set_current_screen( 'page' );
		get_current_screen()->is_block_editor( $blocks );
		$GLOBALS['post'] = get_post( $post_id );
		ob_start();
		$this->notice->render();
		return (string) ob_get_clean();
	}

	/**
	 * Records an old URL.
	 */
	private function record_an_old_url(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$this->as_classic_save(
			fn() => wp_update_post(
				[
					'ID'        => $this->ids['history'],
					'post_name' => 'our-history',
				]
			)
		);
	}

	/**
	 * Adds an active redirect plugin.
	 */
	private function with_provider(): void {
		add_filter(
			'kiln_hierarchy_guard_redirect_providers',
			static fn(): array => [
				'redirection' => [
					'name'   => 'Redirection',
					'active' => true,
					'url'    => admin_url( 'tools.php?page=redirection.php' ),
					'csv'    => 'redirection',
				],
			]
		);
	}

	/**
	 * Returns core's messages for the list screen.
	 *
	 * @return array<string,array<string,string>>
	 */
	private function core_messages(): array {
		return [
			'post' => [
				'trashed'   => '%s post moved to the Trash.',
				'untrashed' => '%s post restored from the Trash.',
			],
			'page' => [
				'trashed'   => '%s page moved to the Trash.',
				'untrashed' => '%s page restored from the Trash.',
			],
		];
	}

	/**
	 * Records a change with one or more root pages.
	 *
	 * @param string                           $action  trash or restore.
	 * @param array<int,array<string,mixed>>   $entries Entries of the root pages.
	 * @return array<string,mixed>
	 */
	private function change( string $action, array $entries ): array {
		foreach ( $entries as $entry ) {
			$this->log->record( $this->admin, $action, 'page', $entry );
		}
		return $this->log->latest( $this->admin );
	}

	/**
	 * Returns an entry for About.
	 *
	 * @param array<string,mixed> $fields Fields to override.
	 * @return array<string,mixed>
	 */
	private function about( array $fields ): array {
		return array_merge(
			[
				'root'   => $this->ids['about'],
				'to'     => $this->ids['company'],
				'policy' => Settings::POLICY_REPARENT,
			],
			$fields
		);
	}

	public function test_the_filter_is_registered_by_the_plugin(): void {
		global $wp_filter;
		$found = false;
		foreach ( $wp_filter['bulk_post_updated_messages']->callbacks[10] ?? [] as $callback ) {
			if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof Notices ) {
				$found = true;
			}
		}
		$this->assertTrue( $found );
	}

	public function test_core_s_trash_notice_gains_one_sentence_once(): void {
		$this->change( 'trash', [ $this->about( [ 'counts' => [ 'moved' => 2 ] ] ) ] );

		$messages = $this->appended( [ 'trashed' => 1 ] );

		$this->assertSame( '“About” moved to the Trash. 2 subpages moved up under “Company”.', sprintf( $messages['page']['trashed'], '1' ) );
		$this->assertSame( $this->core_messages(), $this->appended( [ 'trashed' => 1 ] ), 'Shown once.' );
	}

	public function test_a_percent_sign_in_a_title_survives_core_s_sprintf(): void {
		wp_update_post(
			[
				'ID'         => $this->ids['company'],
				'post_title' => '100% Company',
			]
		);
		$this->change( 'trash', [ $this->about( [ 'counts' => [ 'moved' => 1 ] ] ) ] );

		$messages = $this->appended( [ 'trashed' => 1 ] );

		$this->assertSame( '“About” moved to the Trash. 1 subpage moved up under “100% Company”.', sprintf( $messages['page']['trashed'], '1' ) );
	}

	public function test_a_notice_for_something_else_is_left_alone(): void {
		$this->change( 'trash', [ $this->about( [ 'counts' => [ 'moved' => 2 ] ] ) ] );

		foreach ( [ 'updated', 'untrashed' ] as $slot ) {
			$this->assertSame( $this->core_messages(), $this->appended( [ $slot => 1 ] ), $slot );
		}

		$GLOBALS['typenow'] = 'post';
		$this->assertSame( $this->core_messages(), $this->appended( [ 'trashed' => 1 ] ), 'Another post type.' );
	}

	public function test_another_page_s_notice_is_left_alone(): void {
		$other = wp_generate_uuid4();
		$this->change( 'trash', [ $this->about( [ 'counts' => [ 'moved' => 2 ] ] ) ] );

		$this->assertSame( $this->core_messages(), $this->appended( [ 'trashed' => 1 ], $other ), 'Another change.' );
		$this->assertSame( $this->core_messages(), $this->appended( [ 'updated' => 1 ] ), 'Not a trash notice.' );
		$this->assertStringNotContainsString( 'About', $this->rendered(), 'No separate notice either.' );
		$this->assertFalse( $this->log->latest( $this->admin )['shown'], 'Its own notice is still to come.' );

		$GLOBALS['typenow'] = 'post';
		$this->assertSame( $this->core_messages(), $this->appended( [ 'trashed' => 1 ] ), 'Another post type.' );
	}

	public function test_two_trashes_in_two_tabs_never_swap_their_notices(): void {
		$moved = $this->page( 'contact' );
		$this->page( 'offices', $moved );
		wp_trash_post( $moved );
		$first = apply_filters( 'wp_redirect', admin_url( 'edit.php?post_type=page&trashed=1&ids=' . $moved ), 302 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter.
		Harness::new_request();
		wp_trash_post( $this->ids['about'] );
		$second = apply_filters( 'wp_redirect', admin_url( 'edit.php?post_type=page&trashed=1&ids=' . $this->ids['about'] ), 302 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter.
		Harness::new_request();

		$this->land_on( $first );
		$this->assertSame( $this->core_messages(), $this->notice->append( $this->core_messages(), [ 'trashed' => 1 ] ) );
		$this->land_on( $second );
		$this->assertStringStartsWith( '“About” moved to the Trash.', $this->notice->append( $this->core_messages(), [ 'trashed' => 1 ] )['page']['trashed'] );
	}

	public function test_a_link_with_a_wrong_nonce_tells_nothing(): void {
		$this->change( 'trash', [ $this->about( [ 'counts' => [ 'moved' => 2 ] ] ) ] );
		$this->appended( [ 'updated' => 1 ] );
		$_GET[ Notices::ARG_NONCE ] = 'aaaaaaaaaa';

		$this->assertSame( $this->core_messages(), $this->notice->append( $this->core_messages(), [ 'trashed' => 1 ] ) );
		$this->assertStringNotContainsString( 'About', $this->rendered() );

		$_GET[ Notices::ARG_NONCE ]  = wp_create_nonce( Notices::ARG_CHANGE . '__0' );
		$_GET[ Notices::ARG_DRAFTS ] = '1';
		$this->assertSame( $this->core_messages(), $this->notice->append( $this->core_messages(), [ 'untrashed' => 1 ] ), 'A changed number of drafts.' );
	}

	public function test_a_link_without_its_nonce_tells_nothing(): void {
		$this->change( 'trash', [ $this->about( [ 'counts' => [ 'moved' => 2 ] ] ) ] );
		$this->appended( [ 'updated' => 1 ] );
		unset( $_GET[ Notices::ARG_NONCE ] );
		$this->assertArrayHasKey( Notices::ARG_CHANGE, $_GET );

		$this->assertSame( $this->core_messages(), $this->notice->append( $this->core_messages(), [ 'trashed' => 1 ] ) );
		$this->assertStringNotContainsString( 'About', $this->rendered() );
		$this->assertFalse( $this->log->latest( $this->admin )['shown'] );
	}

	public function test_a_trash_in_the_block_editor_is_told_in_its_own_notice(): void {
		$this->set_permalink_structure( '/%postname%/' );
		wp_trash_post( $this->ids['about'] );
		Harness::new_request();

		// The block editor's script opens this URL.
		$this->land_on( admin_url( 'edit.php?post_type=page&trashed=1&ids=' . $this->ids['about'] ) );
		$this->assertSame( $this->core_messages(), $this->notice->append( $this->core_messages(), [ 'trashed' => 1 ] ) );

		$html = $this->rendered();
		$this->assertStringContainsString( '“About” moved to the Trash. 2 subpages moved up under “Company”.', $html );
		$this->assertStringContainsString( 'kiln-hierarchy-guard-urls', $html );
		$this->assertTrue( $this->log->latest( $this->admin )['shown'] );
	}

	public function test_core_removes_the_link_from_the_address_bar(): void {
		$this->assertSame( [], array_diff( [ Notices::ARG_CHANGE, Notices::ARG_DRAFTS, Notices::ARG_NONCE ], wp_removable_query_args() ) );
	}

	public function test_only_a_redirect_to_the_list_screen_after_a_trash_or_restore_is_linked(): void {
		$about = $this->ids['about'];
		$list  = admin_url( 'edit.php?trashed=1&ids=' . $about );
		$this->assertStringContainsString( Notices::ARG_CHANGE . '&', $this->notice->link( $list . '&' . Notices::ARG_CHANGE . '=a' ), 'Nothing was trashed in this request.' );

		$this->change( 'trash', [ $this->about( [ 'counts' => [ 'moved' => 2 ] ] ) ] );
		$others = [
			admin_url( 'edit.php?post_type=page' ),
			home_url( '/my-pages/?trashed=1&a.b=2&ids=' . $about ),
			home_url( '/my-pages/edit.php?trashed=1&ids=' . $about ),
			admin_url( 'admin.php?page=pages&trashed=1&a.b=2&ids=' . $about ),
			false,
		];
		foreach ( $others as $url ) {
			$this->assertSame( $url, $this->notice->link( $url ) );
		}
		$this->assertStringContainsString( Notices::ARG_CHANGE . '=' . $this->log->latest( $this->admin )['id'], $this->notice->link( $list ) );
	}

	public function test_a_page_without_subpages_never_takes_the_notice_of_a_page_trashed_in_another_tab(): void {
		$leaf = $this->page( 'contact' );
		wp_trash_post( $leaf );
		$first = apply_filters( 'wp_redirect', admin_url( 'edit.php?post_type=page&trashed=1&ids=' . $leaf ), 302 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter.
		Harness::new_request();
		wp_trash_post( $this->ids['about'] );
		$second = apply_filters( 'wp_redirect', admin_url( 'edit.php?post_type=page&trashed=1&ids=' . $this->ids['about'] ), 302 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter.
		Harness::new_request();

		$this->land_on( $first );
		$this->assertSame( $this->core_messages(), $this->notice->append( $this->core_messages(), [ 'trashed' => 1 ] ) );
		$this->assertStringNotContainsString( 'About', $this->rendered() );
		$this->land_on( $second );
		$this->assertStringStartsWith( '“About” moved to the Trash.', $this->notice->append( $this->core_messages(), [ 'trashed' => 1 ] )['page']['trashed'] );
	}

	public function test_a_page_that_another_plugin_trashes_or_restores_too_is_not_told_as_the_user_s(): void {
		$leaf   = $this->page( 'contact' );
		$about  = $this->ids['about'];
		$follow = static function ( $post_id ) use ( $leaf, $about ): void {
			if ( $leaf === (int) $post_id ) {
				doing_action( 'trashed_post' ) ? wp_trash_post( $about ) : wp_untrash_post( $about );
			}
		};
		add_action( 'trashed_post', $follow );
		add_action( 'untrashed_post', $follow );

		wp_trash_post( $leaf );
		$this->assertSame( 'trash', get_post_status( $about ), 'Precondition: both pages are in the Trash.' );
		$this->assertSame( '1 page moved to the Trash.', $this->landed( 'trashed', $leaf ) );

		wp_untrash_post( $leaf );
		$this->assertSame( 'draft', get_post_status( $about ), 'Precondition: both pages are restored.' );
		$this->assertSame( '1 page restored from the Trash.', $this->landed( 'untrashed', $leaf ) );
	}

	/**
	 * Core's hooks in which another plugin can restore a page.
	 *
	 * @return array<string,array{string}>
	 */
	public static function restore_hooks(): array {
		return [
			'before the restore'      => [ 'untrash_post' ],
			'when the status changes' => [ 'transition_post_status' ],
			'on a save'               => [ 'save_post' ],
			'on a save of a page'     => [ 'save_post_page' ],
			'after the page is saved' => [ 'wp_after_insert_post' ],
			'after the restore'       => [ 'untrashed_post' ],
		];
	}

	/**
	 * @dataProvider restore_hooks
	 *
	 * @param string $hook Hook in which the other plugin restores its page.
	 */
	public function test_a_restore_is_explained_when_another_plugin_restores_a_second_page( string $hook ): void {
		$leaf   = $this->page( 'contact' );
		$about  = $this->ids['about'];
		$follow = static function ( ...$args ) use ( $leaf, $about ): void {
			// transition_post_status passes the post after the two statuses.
			$post = get_post( 3 === count( $args ) && $args[2] instanceof \WP_Post ? $args[2] : $args[0] );
			if ( $about === $post->ID ) {
				doing_action( 'trashed_post' ) ? wp_trash_post( $leaf ) : wp_untrash_post( $leaf );
			}
		};
		add_action( 'trashed_post', $follow );
		add_action( $hook, $follow, 10, 3 );

		wp_trash_post( $about );
		$this->assertSame( '“About” moved to the Trash. 2 subpages moved up under “Company”.', $this->landed( 'trashed', $about ) );

		wp_untrash_post( $about );
		$this->assertSame( 'draft', get_post_status( $leaf ), 'Precondition: both pages are restored.' );
		$this->assertStringStartsWith( '“About” restored from the Trash. 2 subpages moved back under “About”.', $this->landed( 'untrashed', $about ) );
	}

	public function test_a_change_of_more_pages_than_core_counts_is_left_alone(): void {
		$this->change(
			'trash',
			[
				$this->about( [ 'counts' => [ 'moved' => 2 ] ] ),
				$this->about(
					[
						'root'   => $this->ids['team'],
						'counts' => [ 'moved' => 1 ],
					]
				),
			]
		);

		$this->assertSame( $this->core_messages(), $this->appended( [ 'trashed' => 1 ] ) );
	}

	public function test_a_trash_of_a_page_without_subpages_never_tells_of_the_trash_before_it(): void {
		wp_trash_post( $this->ids['about'] );
		Harness::new_request();
		wp_trash_post( $this->ids['leadership'] );
		Harness::new_request();

		$this->assertSame( $this->core_messages(), $this->appended( [ 'trashed' => 1 ] ) );
	}

	public function test_a_restore_that_brings_nothing_back_never_tells_of_the_restore_before_it(): void {
		wp_trash_post( $this->ids['leadership'] );
		wp_trash_post( $this->ids['about'] );
		Harness::new_request();
		wp_untrash_post( $this->ids['about'] );
		Harness::new_request();
		wp_untrash_post( $this->ids['leadership'] );
		Harness::new_request();

		$this->assertSame( $this->core_messages(), $this->appended( [ 'untrashed' => 1 ] ) );
	}

	public function test_a_bulk_trash_tells_of_its_subpages_whatever_it_trashes_after_them(): void {
		$leaf = $this->page( 'contact' );
		wp_trash_post( $this->ids['about'] );
		wp_trash_post( $leaf );
		Harness::new_request();

		$messages = $this->appended( [ 'trashed' => 2 ] );

		$this->assertStringEndsWith( '2 subpages moved up under “Company”.', $messages['page']['trashed'] );
	}

	public function test_a_trash_that_changes_no_subpages_keeps_a_save_s_notice(): void {
		$this->save_about();
		Harness::new_request();

		wp_trash_post( $this->ids['leadership'] );

		$this->assertFalse( $this->log->latest( $this->admin )['shown'] );
	}

	public function test_a_save_change_leaves_core_s_trash_and_restore_notices_alone(): void {
		$change = $this->save_about();
		$this->assertSame( 'save', $change['action'] );

		foreach ( [ 'trashed', 'untrashed' ] as $slot ) {
			$this->assertSame( $this->core_messages(), $this->appended( [ $slot => 1 ] ), $slot );
		}
		$this->assertFalse( $this->log->latest( $this->admin )['shown'], 'The save’s own notice is still to come.' );
		$this->assertStringNotContainsString( 'kiln-hierarchy-guard-urls', $this->rendered(), 'The list screen prints no URLs notice for a save in the classic editor.' );
	}

	public function test_the_number_of_changed_urls_leaves_out_the_front_page(): void {
		$this->set_permalink_structure( '/%postname%/' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->ids['history'] );
		$this->with_provider();
		$rename = function ( string $slug ): array {
			Harness::new_request();
			$this->as_classic_save(
				fn() => wp_update_post(
					[
						'ID'        => $this->ids[ $slug ],
						'post_name' => $slug . '-new',
					]
				)
			);
			return $this->notice->change_notice( $this->log->latest( $this->admin ) );
		};

		$above = $rename( 'about' );
		$this->assertSame( '3 URLs changed. Add their redirects in Redirection.', $above['sentence'] );
		$this->assertSame( 'View redirects (4)', $above['view'], 'The front page’s old address redirects too.' );
		$this->assertSame( 'The front page’s old URL may now show “Page not found”. Add its redirect in Redirection.', $rename( 'history' )['sentence'] );

		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->assertSame( '1 old URL now redirects to its new page.', $this->notice->change_notice( $this->log->latest( $this->admin ) )['sentence'] );
	}

	public function test_the_front_page_s_old_urls_are_named_by_their_number_and_the_redirect_plugin(): void {
		$sentence = static fn( int $n, ?string $name ): string => Notices::notice_model( $n, (string) $n, 'page', null === $name ? null : [ 'name' => $name ], $n )['sentence'];

		$this->assertSame( 'The front page’s old URL may now show “Page not found”. Add its redirect in Redirection.', $sentence( 1, 'Redirection' ) );
		$this->assertSame( 'The front page’s old URL may now show “Page not found”. Add its redirect in your redirect plugin.', $sentence( 1, '' ) );
		$this->assertSame( '1 old URL may now show “Page not found”.', $sentence( 1, null ), 'Without a redirect plugin.' );
		$this->assertSame( '2 old URLs may now show “Page not found”.', $sentence( 2, 'Redirection' ) );
	}

	public function test_a_save_s_urls_notice_says_what_handles_its_redirects(): void {
		$change = $this->save_about();

		$notice = $this->notice->urls_notice( $change );
		$this->assertSame( 'warning', $notice['type'] );
		$this->assertStringStartsWith( '4 old URLs may now show “Page not found”. <a href="', $notice['message'] );
		$this->assertStringContainsString( '<a href="' . esc_url( Csv_Download::url( (string) $change['id'], 'generic' ) ) . '"', $notice['message'] );

		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->assertSame(
			[
				'type'    => 'success',
				'message' => '4 old URLs now redirect to their new pages.',
			],
			$this->notice->urls_notice( $change )
		);
		delete_option( Settings::OPTION );

		$this->with_provider();
		$this->assertStringStartsWith( '4 URLs changed. Add their redirects in Redirection. <a href="', $this->notice->urls_notice( $change )['message'] );
	}

	public function test_the_classic_editor_prints_the_save_s_urls_notice_once(): void {
		$change = $this->save_about();
		$before = did_action( 'kiln_hierarchy_guard_list_script' );

		$html = $this->rendered_on_edit( $this->ids['about'] );

		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( 'kiln-hierarchy-guard-urls', $html );
		$this->assertStringContainsString( 'is-dismissible', $html );
		$this->assertStringContainsString( '4 old URLs may now show “Page not found”.', $html );
		// The order of the attributes depends on the WordPress version.
		$link = new WP_HTML_Tag_Processor( $html );
		$this->assertTrue( $link->next_tag( [ 'class_name' => 'kiln-hierarchy-guard-view-redirects' ] ) );
		$this->assertTrue( $link->get_attribute( 'download' ) );
		$this->assertSame( Csv_Download::url( (string) $change['id'], 'generic' ), $link->get_attribute( 'href' ), 'Without JavaScript the link downloads the CSV.' );
		$this->assertStringContainsString( '>Download redirects (CSV)</a>', $html );
		$this->assertSame( 0, did_action( 'kiln_hierarchy_guard_list_script' ) - $before, 'The edit screen needs no list script.' );
		$this->assertTrue( $this->log->latest( $this->admin )['shown'] );

		$this->assertSame( '', $this->rendered_on_edit( $this->ids['about'] ), 'Shown once.' );
	}

	public function test_the_classic_notice_is_only_for_the_page_the_save_changed(): void {
		$this->save_about();

		$this->assertSame( '', $this->rendered_on_edit( $this->ids['team'] ), 'Its root is about.' );
		$this->assertSame( '', $this->rendered_on_edit( $this->ids['about'], true ), 'The block editor raises its own notice.' );
		$this->assertFalse( $this->log->latest( $this->admin )['shown'], 'Still to be shown on about’s edit screen.' );

		$this->trash_about();
		$this->assertSame( '', $this->rendered_on_edit( $this->ids['company'] ), 'A trash is no save.' );
	}

	public function test_a_save_made_elsewhere_prints_nothing_on_the_classic_screen(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$saves = [
			'Quick Edit'   => fn() => $this->as_quick_edit(
				fn() => wp_update_post(
					[
						'ID'        => $this->ids['about'],
						'post_name' => 'about-quick',
					]
				)
			),
			'block editor' => fn() => $this->assertSame( 200, $this->rest_save( $this->ids['about'], 'about-blocks' ) ),
			'Bulk Edit'    => fn() => $this->bulk_edit( [ $this->ids['about'] ], 0 ),
			'code'         => fn() => wp_update_post(
				[
					'ID'        => $this->ids['about'],
					'post_name' => 'about-code',
				]
			),
		];
		foreach ( $saves as $where => $save ) {
			Harness::new_request();
			$save();
			$change = $this->log->latest( $this->admin );
			$this->assertSame( 'save', $change['action'], $where );
			$this->assertNotNull( $this->notice->urls_notice( $change ), $where . ': the save changed URLs.' );

			Harness::new_request();
			$this->assertSame( '', $this->rendered_on_edit( $this->ids['about'] ), $where . ': a later visit to the classic edit screen.' );
		}
	}

	public function test_a_bulk_edit_s_urls_notice_prints_once_on_the_pages_list_core_returns_to(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$this->bulk_edit( [ $this->ids['about'] ], 0 );
		$change = $this->log->latest( $this->admin );
		// Core redirects to the Pages list.
		Harness::new_request();
		$before = did_action( 'kiln_hierarchy_guard_list_script' );

		$html = $this->rendered();

		$this->assertStringContainsString( 'kiln-hierarchy-guard-urls', $html );
		$this->assertStringContainsString( '4 old URLs may now show “Page not found”.', $html );
		$this->assertStringContainsString( 'data-change="' . $change['id'] . '"', $html );
		$this->assertSame( 1, did_action( 'kiln_hierarchy_guard_list_script' ) - $before, 'The list script turns its link into the modal’s button.' );
		$this->assertStringNotContainsString( 'kiln-hierarchy-guard-nudge', $html, 'Never beside the nudge.' );
		$this->assertTrue( $this->log->latest( $this->admin )['shown'] );

		$this->assertStringNotContainsString( 'kiln-hierarchy-guard-urls', $this->rendered(), 'Shown once.' );
		$this->assertSame( '', $this->rendered_on_edit( $this->ids['about'] ), 'Nor on the edit screen.' );
	}

	public function test_a_change_made_by_another_plugin_is_told_once_on_the_next_pages_list(): void {
		$change = $this->save_elsewhere( 'about-elsewhere' );
		$this->assertSame( Change_Log::ORIGIN_OTHER, $change['origin'] );
		$this->assertSame( '', $this->rendered_on_edit( $this->ids['about'] ) );
		$this->assertFalse( $this->log->latest( $this->admin )['shown'], 'The edit screen leaves it for the list.' );

		$html = $this->rendered();

		$this->assertStringContainsString( '4 old URLs may now show “Page not found”.', $html );
		$this->assertStringContainsString( 'data-change="' . $change['id'] . '"', $html );
		$this->assertTrue( $this->log->latest( $this->admin )['shown'] );
		$this->assertStringNotContainsString( 'kiln-hierarchy-guard-urls', $this->rendered(), 'Shown once.' );

		$newer = $this->save_elsewhere( 'about-again' );
		$this->assertStringContainsString( 'data-change="' . $newer['id'] . '"', $this->rendered(), 'A newer change has its own notice.' );
	}

	public function test_a_change_made_by_another_plugin_is_told_only_when_the_redirects_are_listed(): void {
		foreach ( [ Settings::MODE_REDIRECT, Settings::MODE_WARN ] as $mode ) {
			update_option( Settings::OPTION, [ Settings::KEY_MODE => $mode ] );
			$this->save_elsewhere( 'about-' . $mode );
			$this->assertStringNotContainsString( 'kiln-hierarchy-guard-urls', $this->rendered(), $mode );
		}
	}

	public function test_a_change_made_without_a_user_is_not_told(): void {
		wp_set_current_user( 0 );
		$this->assertNull( $this->save_elsewhere( 'about-cron' ) );
		wp_set_current_user( $this->admin );
		$this->assertStringNotContainsString( 'kiln-hierarchy-guard-urls', $this->rendered() );
	}

	public function test_the_pages_list_prints_no_urls_notice_for_a_quick_edit_or_another_type(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$this->as_quick_edit(
			fn() => wp_update_post(
				[
					'ID'        => $this->ids['about'],
					'post_name' => 'about-quick',
				]
			)
		);
		Harness::new_request();
		$this->assertStringNotContainsString( 'kiln-hierarchy-guard-urls', $this->rendered(), 'Quick Edit showed it in place.' );

		$this->bulk_edit( [ $this->ids['about'] ], 0 );
		Harness::new_request();
		register_post_type(
			'doc',
			[
				'public'       => true,
				'hierarchical' => true,
			]
		);
		add_filter( 'kiln_hierarchy_guard_post_types', static fn(): array => [ 'page', 'doc' ] );
		Post_Types::reset();
		try {
			set_current_screen( 'edit-doc' );
			ob_start();
			$this->notice->render();
			$this->assertStringNotContainsString( 'kiln-hierarchy-guard-urls', (string) ob_get_clean(), 'Only the list of its own type.' );
			$this->assertFalse( $this->log->latest( $this->admin )['shown'] );
		} finally {
			unregister_post_type( 'doc' );
			Post_Types::reset();
		}
	}

	public function test_subpages_moved_under_a_page_the_user_may_not_read_are_told_without_its_title(): void {
		$company = $this->ids['company'];
		add_filter(
			'map_meta_cap',
			static function ( array $caps, string $cap, int $user_id, array $args ) use ( $company ): array {
				return 'read_post' === $cap && isset( $args[0] ) && $company === (int) $args[0] ? [ 'do_not_allow' ] : $caps;
			},
			10,
			4
		);

		$this->assertSame( [ '2 subpages moved up one level.' ], Notices::sentences( $this->change( 'trash', [ $this->about( [ 'counts' => [ 'moved' => 2 ] ] ) ] ) ) );
	}

	public function test_trash_sentences_for_one_page(): void {
		$this->assertSame( [ '1 subpage moved up under “Company”.' ], Notices::sentences( $this->change( 'trash', [ $this->about( [ 'counts' => [ 'moved' => 1 ] ] ) ] ) ) );
		Harness::new_request();
		$this->assertSame(
			[ '3 subpages are now top-level pages.' ],
			Notices::sentences(
				$this->change(
					'trash',
					[
						$this->about(
							[
								'to'     => 0,
								'counts' => [ 'moved' => 3 ],
							]
						),
					]
				)
			)
		);
		Harness::new_request();
		$this->assertSame(
			[ '4 subpages moved to the Trash too.', '1 subpage stayed where it is.' ],
			Notices::sentences(
				$this->change(
					'trash',
					[
						$this->about(
							[
								'policy' => Settings::POLICY_TRASH_CHILDREN,
								'counts' => [
									'trashed' => 4,
									'kept'    => 1,
								],
							]
						),
					]
				)
			)
		);
		Harness::new_request();
		$this->assertSame(
			[ 'Its 2 subpages stayed where they are.' ],
			Notices::sentences(
				$this->change(
					'trash',
					[
						$this->about(
							[
								'policy' => Settings::POLICY_KEEP,
								'counts' => [ 'kept' => 2 ],
							]
						),
					]
				)
			)
		);
		Harness::new_request();
		$this->assertSame(
			[ '1 subpage moved up under “Company”.', '1 subpage you don’t have permission to change stayed where it is.' ],
			Notices::sentences(
				$this->change(
					'trash',
					[
						$this->about(
							[
								'counts' => [
									'moved'  => 1,
									'kept'   => 1,
									'denied' => 1,
								],
								'job'    => true,
							]
						),
					]
				)
			)
		);
		Harness::new_request();
		$this->assertSame(
			[ '1,200 subpages moved up under “Company”.', 'There were more than 1,000 subpages, so they moved up instead of going to the Trash.' ],
			Notices::sentences(
				$this->change(
					'trash',
					[
						$this->about(
							[
								'fallback' => true,
								'counts'   => [ 'moved' => 1200 ],
							]
						),
					]
				)
			)
		);
	}

	public function test_trash_sentences_for_several_pages(): void {
		$change = $this->change(
			'trash',
			[
				$this->about( [ 'counts' => [ 'moved' => 2 ] ] ),
				[
					'root'   => $this->ids['team'],
					'to'     => $this->ids['company'],
					'policy' => Settings::POLICY_REPARENT,
					'counts' => [ 'moved' => 1 ],
				],
			]
		);

		$this->assertSame( [ '3 subpages moved up one level.' ], Notices::sentences( $change ) );
	}

	public function test_a_change_neither_trash_nor_restore_is_never_told_as_a_trash(): void {
		$change = $this->change( Change_Log::ACTION_TRASH, [ $this->about( [ 'counts' => [ 'moved' => 1 ] ] ) ] );
		$this->assertSame( [ '1 subpage moved up under “Company”.' ], Notices::sentences( $change ), 'Precondition: a trash is told.' );
		$change['action'] = Change_Log::ACTION_SAVE;

		$this->expectException( \UnhandledMatchError::class );
		Notices::sentences( $change );
	}

	public function test_restore_sentences(): void {
		$this->assertSame(
			[ '2 subpages moved back under “About”.', '3 subpages were restored with it.', '1 subpage couldn’t be restored and stayed where it is.', '1 subpage couldn’t get its old URL back.' ],
			Notices::sentences(
				$this->change(
					'restore',
					[
						$this->about(
							[
								'counts' => [
									'moved'    => 2,
									'restored' => 3,
									'left'     => 1,
									'renamed'  => 1,
								],
							]
						),
					]
				)
			)
		);

		Harness::new_request();
		$change = $this->change(
			'restore',
			[
				$this->about( [ 'counts' => [ 'moved' => 1 ] ] ),
				[
					'root'   => $this->ids['team'],
					'counts' => [ 'restored' => 2 ],
				],
			]
		);
		$this->assertSame( [ '1 subpage moved back under its parent.', '2 subpages were restored too.' ], Notices::sentences( $change ) );
	}

	public function test_a_restore_that_leaves_the_parent_a_draft_says_visitors_can_t_see_it_until_it_is_published(): void {
		$restored = $this->change( 'restore', [ $this->about( [ 'counts' => [ 'moved' => 2 ] ] ) ] );
		$this->assertSame( [ '2 subpages moved back under “About”.' ], Notices::sentences( $restored ), 'Undo brings it back published.' );

		wp_update_post(
			[
				'ID'          => $this->ids['about'],
				'post_status' => 'draft',
			]
		);

		$this->assertSame(
			[ '2 subpages moved back under “About”.', 'It’s a draft now, so visitors can’t see it until you publish it.' ],
			Notices::sentences( $restored ),
			'Core’s Restore brings it back as a draft.'
		);
	}

	public function test_pages_restored_together_say_that_they_are_drafts(): void {
		$leaf = $this->page( 'contact' );
		foreach ( [ $this->ids['about'], $leaf ] as $id ) {
			wp_trash_post( $id );
		}
		Harness::new_request();
		foreach ( [ $this->ids['about'], $leaf ] as $id ) {
			wp_untrash_post( $id );
		}

		$this->assertSame( '2 page restored from the Trash. 2 subpages moved back under “About”. They’re drafts now, so visitors can’t see them until you publish them.', $this->landed( 'untrashed', $this->ids['about'], $leaf ) );
	}

	public function test_pages_restored_together_say_nothing_of_drafts_when_one_is_published(): void {
		$leaf = $this->page( 'contact' );
		foreach ( [ $this->ids['history'], $leaf ] as $id ) {
			wp_trash_post( $id );
			wp_untrash_post( $id );
		}
		wp_update_post(
			[
				'ID'          => $leaf,
				'post_status' => 'publish',
			]
		);

		$this->assertSame( '2 page restored from the Trash.', $this->landed( 'untrashed', $this->ids['history'], $leaf ) );
	}

	public function test_one_page_restored_above_subpages_that_stayed_says_that_it_is_a_draft(): void {
		update_option( Settings::OPTION, [ 'trash_policy' => Settings::POLICY_KEEP ] );
		foreach ( [ 'about', 'history' ] as $slug ) {
			wp_trash_post( $this->ids[ $slug ] );
		}
		Harness::new_request();
		wp_untrash_post( $this->ids['about'] );
		$this->assertSame( '1 page restored from the Trash. It’s a draft now, so visitors can’t see it until you publish it.', $this->landed( 'untrashed', $this->ids['about'] ) );

		Harness::new_request();
		wp_untrash_post( $this->ids['history'] );
		$this->assertSame( '1 page restored from the Trash.', $this->landed( 'untrashed', $this->ids['history'] ), 'A page without subpages.' );
	}

	public function test_an_undo_says_nothing_of_drafts(): void {
		update_option( Settings::OPTION, [ 'trash_policy' => Settings::POLICY_KEEP ] );
		wp_trash_post( $this->ids['about'] );
		Harness::new_request();
		add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
		wp_untrash_post( $this->ids['about'] );

		$this->assertSame( '1 page restored from the Trash.', $this->landed( 'untrashed', $this->ids['about'] ) );
	}

	/**
	 * Permalink structure, status of one subpage, and whether the trash of a page
	 * with only that subpage, and of one with another subpage, changes URLs.
	 *
	 * @return array<string,array{0:string,1:string,2:bool,3:bool}>
	 */
	public static function kept_urls(): array {
		return [
			'published subpages' => [ '/%postname%/', 'publish', true, true ],
			'a draft subpage'    => [ '/%postname%/', 'draft', false, true ],
			'plain permalinks'   => [ '', 'publish', false, false ],
		];
	}

	/**
	 * @dataProvider kept_urls
	 *
	 * @param string $structure Permalink structure.
	 * @param string $status    Status of one subpage.
	 * @param bool   $alone     Whether the sentence about the only subpage says that its URL changed.
	 * @param bool   $both      Whether the sentence about two subpages says that their URLs changed.
	 */
	public function test_subpages_left_in_place_are_told_with_their_changed_urls( string $structure, string $status, bool $alone, bool $both ): void {
		update_option( Settings::OPTION, [ 'trash_policy' => Settings::POLICY_KEEP ] );
		$this->set_permalink_structure( $structure );
		$parent = $this->page( 'contact' );
		$child  = $this->page( 'offices', $parent );
		wp_update_post(
			[
				'ID'          => $child,
				'post_status' => $status,
			]
		);
		wp_update_post(
			[
				'ID'          => $this->ids['team'],
				'post_status' => $status,
			]
		);
		Harness::new_request();

		wp_trash_post( $parent );
		$this->assertStringEndsWith( $alone ? ' Its 1 subpage stayed where it is, but its URL changed. Its old URL isn’t recorded.' : ' Its 1 subpage stayed where it is.', $this->landed( 'trashed', $parent ) );

		wp_trash_post( $this->ids['about'] );
		$this->assertStringEndsWith( $both ? ' Its 2 subpages stayed where they are, but their URLs changed. Their old URLs aren’t recorded.' : ' Its 2 subpages stayed where they are.', $this->landed( 'trashed', $this->ids['about'] ) );
	}

	public function test_under_only_warn_subpages_left_in_place_are_told_without_the_note_about_records(): void {
		update_option( Settings::OPTION, [ Settings::KEY_MODE => Settings::MODE_WARN ] );
		$this->set_permalink_structure( '/%postname%/' );
		Harness::new_request();

		wp_trash_post( $this->ids['about'] );

		$this->assertStringEndsWith( ' Its 2 subpages stayed where they are, but their URLs changed.', $this->landed( 'trashed', $this->ids['about'] ) );
	}

	public function test_under_only_warn_one_subpage_several_pages_and_the_front_page_are_told_without_the_note_about_records(): void {
		update_option( Settings::OPTION, [ Settings::KEY_MODE => Settings::MODE_WARN ] );
		$this->set_permalink_structure( '/%postname%/' );
		$contact = $this->page( 'contact' );
		$legal   = $this->page( 'legal' );
		$root    = $this->page( 'root' );
		$this->page( 'offices', $contact );
		$this->page( 'terms', $legal );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->page( 'home', $root ) );
		$this->page( 'news', $root );
		Harness::new_request();

		wp_trash_post( $contact );
		$this->assertStringEndsWith( ' Its 1 subpage stayed where it is, but its URL changed.', $this->landed( 'trashed', $contact ) );

		foreach ( [ $this->ids['about'], $legal ] as $id ) {
			wp_trash_post( $id );
		}
		$this->assertStringEndsWith( ' Trash. 3 subpages stayed where they are, but their URLs changed.', $this->landed( 'trashed', $this->ids['about'], $legal ) );

		wp_trash_post( $root );
		$this->assertStringEndsWith( ' Trash. The front page stayed where it is. 1 subpage stayed where it is, but its URL changed.', $this->landed( 'trashed', $root ) );
	}

	public function test_a_front_page_left_in_place_is_told_without_a_changed_url(): void {
		update_option( Settings::OPTION, [ 'trash_policy' => Settings::POLICY_KEEP ] );
		$this->set_permalink_structure( '/%postname%/' );
		$parent = $this->page( 'contact' );
		$child  = $this->page( 'offices', $parent );
		update_option( 'page_on_front', $child );

		foreach ( [ 'page', 'posts' ] as $front ) {
			update_option( 'show_on_front', $front );
			Harness::new_request();
			wp_trash_post( $parent );
			$this->assertStringEndsWith( 'page' === $front ? ' The front page stayed where it is.' : ' Its 1 subpage stayed where it is, but its URL changed. Its old URL isn’t recorded.', $this->landed( 'trashed', $parent ), $front );
			wp_untrash_post( $parent );
			wp_publish_post( $parent );
		}
	}

	/**
	 * Trash policies, the pages below the trashed page, and what the message says.
	 *
	 * @return array<string,array{0:string,1:string[],2:string}>
	 */
	public static function special_pages(): array {
		return [
			'left in place'              => [ Settings::POLICY_KEEP, [ 'home', 'news' ], ' Trash. The front page stayed where it is. The posts page stayed where it is, but its URL changed. Its old URL isn’t recorded.' ],
			'trashed too'                => [ Settings::POLICY_TRASH_CHILDREN, [ 'home', 'news' ], ' Trash. The front page stayed where it is. The posts page stayed where it is, but its URL changed.' ],
			'trashed too, no posts page' => [ Settings::POLICY_TRASH_CHILDREN, [ 'home' ], ' Trash. The front page stayed where it is.' ],
			'left, with a page below'    => [ Settings::POLICY_KEEP, [ 'home', 'below' ], ' Trash. The front page stayed where it is, but the URLs of its subpages changed. Their old URLs aren’t recorded.' ],
			'trashed, with a page below' => [ Settings::POLICY_TRASH_CHILDREN, [ 'home', 'below' ], ' Trash. The front page stayed where it is, but the URLs of its subpages changed.' ],
			'left, next to others'       => [ Settings::POLICY_KEEP, [ 'home', 'news', 'a', 'b' ], ' Trash. The front page stayed where it is. 2 subpages stayed where they are, but their URLs changed. The posts page stayed where it is, but its URL changed. Their old URLs aren’t recorded.' ],
			'trashed, next to others'    => [ Settings::POLICY_TRASH_CHILDREN, [ 'news', 'a', 'b' ], ' Trash. 2 subpages moved to the Trash too. The posts page stayed where it is, but its URL changed.' ],
		];
	}

	/**
	 * @dataProvider special_pages
	 *
	 * @param string   $policy Trash policy.
	 * @param string[] $slugs  Slugs of the subpages: the front page is "home", the posts page "news", and "below" is a subpage of the front page.
	 * @param string   $told   End of the message.
	 */
	public function test_the_front_page_and_posts_page_that_stay_are_named_with_their_changed_urls( string $policy, array $slugs, string $told ): void {
		update_option( Settings::OPTION, [ 'trash_policy' => $policy ] );
		$this->set_permalink_structure( '/%postname%/' );
		$parent = $this->page( 'root' );
		$pages  = [];
		foreach ( $slugs as $slug ) {
			$pages[ $slug ] = $this->page( $slug, 'below' === $slug ? $pages['home'] : $parent );
		}
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $pages['home'] ?? 0 );
		update_option( 'page_for_posts', $pages['news'] ?? 0 );
		Harness::new_request();

		wp_trash_post( $parent );

		$this->assertStringEndsWith( $told, $this->landed( 'trashed', $parent ) );
	}

	public function test_a_draft_left_next_to_the_posts_page_is_told_without_a_changed_url(): void {
		update_option( Settings::OPTION, [ 'trash_policy' => Settings::POLICY_KEEP ] );
		$this->set_permalink_structure( '/%postname%/' );
		$parent = $this->page( 'root' );
		$this->page( 'plans', $parent, 'draft' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_for_posts', $this->page( 'news', $parent ) );
		Harness::new_request();

		wp_trash_post( $parent );

		$this->assertStringEndsWith( ' Trash. 1 subpage stayed where it is. The posts page stayed where it is, but its URL changed. Its old URL isn’t recorded.', $this->landed( 'trashed', $parent ) );
	}

	public function test_a_draft_below_the_front_page_doesn_t_hide_the_changed_urls_of_the_others(): void {
		update_option( Settings::OPTION, [ 'trash_policy' => Settings::POLICY_KEEP ] );
		$this->set_permalink_structure( '/%postname%/' );
		$parent = $this->page( 'root' );
		$home   = $this->page( 'home', $parent );
		$this->page( 'plans', $home, 'draft' );
		$this->page( 'below', $home );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $home );
		Harness::new_request();

		wp_trash_post( $parent );

		$this->assertStringEndsWith( ' Trash. The front page stayed where it is, but the URLs of its subpages changed. Their old URLs aren’t recorded.', $this->landed( 'trashed', $parent ) );
	}

	public function test_a_draft_that_stays_next_to_the_posts_page_isn_t_told_to_have_a_changed_url(): void {
		update_option( Settings::OPTION, [ 'trash_policy' => Settings::POLICY_TRASH_CHILDREN ] );
		$this->set_permalink_structure( '/%postname%/' );
		$parent  = $this->page( 'root' );
		$privacy = $this->page( 'privacy', $parent );
		wp_update_post(
			[
				'ID'          => $privacy,
				'post_status' => 'draft',
			]
		);
		update_option( 'show_on_front', 'page' );
		update_option( 'page_for_posts', $this->page( 'news', $parent ) );
		update_option( 'wp_page_for_privacy_policy', $privacy );
		Harness::new_request();

		wp_trash_post( $parent );

		$this->assertStringEndsWith( ' Trash. The privacy policy page stayed where it is. The posts page stayed where it is, but its URL changed.', $this->landed( 'trashed', $parent ) );
	}

	/**
	 * Trash policies that leave these pages where they are.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function leaving_policies(): array {
		return [
			'left in place' => [ Settings::POLICY_KEEP ],
			'trashed too'   => [ Settings::POLICY_TRASH_CHILDREN ],
		];
	}

	/**
	 * @dataProvider leaving_policies
	 *
	 * @param string $policy Trash policy.
	 */
	public function test_the_front_page_and_posts_page_share_a_sentence_when_no_url_changes( string $policy ): void {
		update_option( Settings::OPTION, [ 'trash_policy' => $policy ] );
		$this->set_permalink_structure( '' );
		$parent = $this->page( 'root' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->page( 'home', $parent ) );
		update_option( 'page_for_posts', $this->page( 'news', $parent ) );
		update_option( 'wp_page_for_privacy_policy', $this->page( 'privacy', $parent ) );
		Harness::new_request();

		wp_trash_post( $parent );

		$this->assertStringEndsWith( ' Trash. The front page and the posts page stayed where they are. The privacy policy page stayed where it is.', $this->landed( 'trashed', $parent ) );
	}

	/**
	 * @dataProvider leaving_policies
	 *
	 * @param string $policy Trash policy.
	 */
	public function test_a_page_that_is_trashed_later_isn_t_named_as_left_where_it_is( string $policy ): void {
		$privacy = $this->page( 'privacy', $this->ids['about'] );
		update_option( 'wp_page_for_privacy_policy', $privacy );
		$change = $this->change(
			'trash',
			[
				$this->about(
					[
						'policy'   => $policy,
						'counts'   => [ 'kept' => 1 ],
						'kept_ids' => [ $privacy ],
					]
				),
			]
		);
		$this->assertSame( [ 'The privacy policy page stayed where it is.' ], Notices::sentences( $change ), 'Precondition: named while it is below the page.' );

		wp_trash_post( $privacy );

		$this->assertStringNotContainsString( 'privacy policy page', implode( ' ', Notices::sentences( $change ) ) );
	}

	public function test_several_pages_trashed_above_subpages_that_stay_are_told_with_the_changed_urls(): void {
		update_option( Settings::OPTION, [ 'trash_policy' => Settings::POLICY_KEEP ] );
		$this->set_permalink_structure( '/%postname%/' );
		$contact = $this->page( 'contact' );
		$this->page( 'offices', $contact );
		$legal = $this->page( 'legal' );
		$leaf  = $this->page( 'leaf' );
		Harness::new_request();

		foreach ( [ $contact, $leaf ] as $id ) {
			wp_trash_post( $id );
		}
		$this->assertStringEndsWith( ' Trash. 1 subpage stayed where it is, but its URL changed. Its old URL isn’t recorded.', $this->landed( 'trashed', $contact, $leaf ) );

		$this->page( 'terms', $legal );
		Harness::new_request();
		foreach ( [ $this->ids['about'], $legal ] as $id ) {
			wp_trash_post( $id );
		}
		$this->assertStringEndsWith( ' Trash. 3 subpages stayed where they are, but their URLs changed. Their old URLs aren’t recorded.', $this->landed( 'trashed', $this->ids['about'], $legal ) );
	}

	/**
	 * Selected pages of the tree company / about / { team / leadership, history },
	 * in the order in which core trashes them, a page that fails, and what the
	 * message says about the pages that stay.
	 *
	 * @return array<string,array{0:string[],1:string,2:string}>
	 */
	public static function overlapping_selections(): array {
		$one = ' 1 subpage stayed where it is, but its URL changed. Its old URL isn’t recorded.';
		$two = ' 2 subpages stayed where they are, but their URLs changed. Their old URLs aren’t recorded.';
		return [
			'all levels'                     => [ [ 'team', 'leadership' ], '', '' ],
			'all levels, lowest first'       => [ [ 'leadership', 'team' ], '', '' ],
			'every page'                     => [ [ 'company', 'about', 'team', 'leadership', 'history' ], '', '' ],
			'the lowest level not'           => [ [ 'about', 'team', 'history' ], '', $one ],
			'one of two subpages'            => [ [ 'about', 'history' ], '', $one ],
			'a level between them not'       => [ [ 'about', 'leadership' ], '', $two ],
			'one that a plugin keeps'        => [ [ 'about', 'team', 'history' ], 'history', $two ],
			'one with subpages that is kept' => [ [ 'about', 'team', 'history' ], 'team', $one ],
		];
	}

	/**
	 * @dataProvider overlapping_selections
	 *
	 * @param string[] $slugs  Slugs of the selected pages.
	 * @param string   $failed Slug of the page that a filter keeps out of the Trash, or an empty string.
	 * @param string   $told   End of the message.
	 */
	public function test_selected_subpages_are_not_told_as_left_where_they_are( array $slugs, string $failed, string $told ): void {
		update_option( Settings::OPTION, [ 'trash_policy' => Settings::POLICY_KEEP ] );
		$this->set_permalink_structure( '/%postname%/' );
		$ids   = array_map( fn( string $slug ): int => $this->ids[ $slug ], $slugs );
		$paths = array_map( 'get_page_uri', $this->ids );
		$keep  = $this->ids[ $failed ] ?? 0;
		// Core counts a page as trashed when this filter returns true.
		add_filter( 'pre_trash_post', static fn( $check, \WP_Post $post ) => $keep === $post->ID ? true : $check, 10, 2 );
		Harness::new_request();

		$this->start_core_bulk( 'trash', $ids );
		array_map( 'wp_trash_post', $ids );
		$this->end_core_bulk();
		$this->assertSame( count( $ids ) . ' page moved to the Trash.' . $told, $this->landed( 'trashed', ...$ids ) );

		$trashed = array_values( array_diff( $ids, [ $keep ] ) );
		add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
		Harness::new_request();
		$this->start_core_bulk( 'untrash', $trashed, true );
		array_map( 'wp_untrash_post', $trashed );
		$this->end_core_bulk();
		$this->assertSame( count( $trashed ) . ' page restored from the Trash.', $this->landed( 'untrashed', ...$trashed ) );
		$this->assertSame( $paths, array_map( 'get_page_uri', $this->ids ), 'Every page has its old URL back.' );
		$this->assertSame( array_fill_keys( array_keys( $this->ids ), 'publish' ), array_map( 'get_post_status', $this->ids ) );
	}

	public function test_a_selected_posts_page_is_not_told_as_left_where_it_is(): void {
		update_option( Settings::OPTION, [ 'trash_policy' => Settings::POLICY_KEEP ] );
		$this->set_permalink_structure( '/%postname%/' );
		$parent = $this->page( 'root' );
		$news   = $this->page( 'news', $parent );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_for_posts', $news );
		Harness::new_request();

		wp_trash_post( $parent );
		wp_trash_post( $news );

		$this->assertSame( '2 page moved to the Trash.', $this->landed( 'trashed', $parent, $news ) );
	}

	public function test_a_draft_next_to_a_selected_subpage_has_no_changed_url(): void {
		update_option( Settings::OPTION, [ 'trash_policy' => Settings::POLICY_KEEP ] );
		$this->set_permalink_structure( '/%postname%/' );
		$parent = $this->page( 'root' );
		$draft  = $this->page( 'plans', $parent, 'draft' );
		$this->page( 'offices', $parent );
		Harness::new_request();

		wp_trash_post( $parent );
		wp_trash_post( $draft );

		$this->assertSame( '2 page moved to the Trash. 1 subpage stayed where it is, but its URL changed. Its old URL isn’t recorded.', $this->landed( 'trashed', $parent, $draft ) );
	}

	public function test_a_bulk_trash_that_stops_at_a_page_counts_it_as_left(): void {
		update_option( Settings::OPTION, [ 'trash_policy' => Settings::POLICY_KEEP ] );
		$this->set_permalink_structure( '/%postname%/' );
		$about = $this->ids['about'];
		$team  = $this->ids['team'];
		add_filter( 'wp_insert_post_empty_content', static fn( $is_empty, array $data ): bool => ( (int) ( $data['ID'] ?? 0 ) === $team ) || $is_empty, 10, 2 );
		Harness::new_request();

		$this->start_core_bulk( 'trash', [ $about, $this->ids['history'], $team ] );
		$this->assertNotFalse( wp_trash_post( $about ) );
		$this->assertNotFalse( wp_trash_post( $this->ids['history'] ) );
		$this->assertFalse( wp_trash_post( $team ), 'Core stops here with an error page.' );
		$this->end_core_bulk();
		Harness::new_request();

		$change = $this->log->latest( $this->admin );
		$this->assertSame( [ $about ], array_keys( $change['roots'] ) );
		$this->assertSame( 1, $change['counts']['kept'], 'Team stayed.' );
		$this->assertTrue( $change['roots'][ $about ]['new_urls'] );
	}

	public function test_of_several_trashed_pages_only_the_changed_urls_are_told_as_changed(): void {
		update_option( Settings::OPTION, [ 'trash_policy' => Settings::POLICY_KEEP ] );
		$this->set_permalink_structure( '/%postname%/' );
		$contact = $this->page( 'contact' );
		wp_update_post(
			[
				'ID'          => $this->page( 'offices', $contact ),
				'post_status' => 'draft',
			]
		);
		Harness::new_request();

		foreach ( [ $this->ids['about'], $contact ] as $id ) {
			wp_trash_post( $id );
		}

		$this->assertStringEndsWith( ' Trash. 1 subpage stayed where it is. 2 subpages stayed where they are, but their URLs changed. Their old URLs aren’t recorded.', $this->landed( 'trashed', $this->ids['about'], $contact ) );
	}

	public function test_one_page_of_several_in_core_s_message_is_never_called_it(): void {
		$restored = $this->change( 'restore', [ $this->about( [ 'counts' => [ 'restored' => 2 ] ] ) ] );
		wp_update_post(
			[
				'ID'          => $this->ids['about'],
				'post_status' => 'draft',
			]
		);
		$this->assertSame(
			[ '2 subpages were restored with it.', 'It’s a draft now, so visitors can’t see it until you publish it.' ],
			$this->notice->told( $restored, 1 ),
			'Precondition: one page restored.'
		);
		$this->assertSame( [ '2 subpages were restored too.' ], $this->notice->told( $restored, 3 ), 'Three pages restored, one of them with subpages.' );
		$this->assertStringEndsWith(
			'%s page restored from the Trash. 2 subpages were restored too.',
			$this->appended( [ 'untrashed' => 3 ] )['page']['untrashed'],
			'As core’s message shows it.'
		);

		Harness::new_request();
		$kept = $this->change(
			'trash',
			[
				$this->about(
					[
						'policy' => Settings::POLICY_KEEP,
						'counts' => [ 'kept' => 2 ],
					]
				),
			]
		);
		$this->assertSame( [ 'Its 2 subpages stayed where they are.' ], $this->notice->told( $kept, 1 ), 'Precondition: one page trashed.' );
		$this->assertSame( [ '2 subpages stayed where they are.' ], $this->notice->told( $kept, 3 ), 'Three pages trashed, one of them with subpages.' );
	}

	public function test_the_fallback_sentence_agrees_with_the_cap(): void {
		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 1 );

		$change = $this->change(
			'trash',
			[
				$this->about(
					[
						'fallback' => true,
						'counts'   => [ 'moved' => 2 ],
					]
				),
			]
		);

		$this->assertContains( 'There was more than 1 subpage, so they moved up instead of going to the Trash.', Notices::sentences( $change ) );
	}

	public function test_a_background_trash_says_the_rest_are_going_to_the_trash(): void {
		$change = $this->change(
			'trash',
			[
				$this->about(
					[
						'policy' => Settings::POLICY_TRASH_CHILDREN,
						'counts' => [ 'trashed' => 25 ],
						'job'    => true,
					]
				),
			]
		);
		$queue  = new Queue();
		$queue->save( $this->waiting_job( $change['id'], 0, [ 'trashed' => 25 ] ) );

		$this->assertSame( [ '25 subpages moved to the Trash too.', 'The rest are still going to the Trash in the background.' ], $this->notice->told( $change ) );
		$this->assertSame( [ '25 subpages moved to the Trash too.' ], Notices::sentences( $change ), 'What happened, without what still runs.' );
		$queue->delete( $this->ids['about'] );
	}

	public function test_a_job_a_newer_offer_replaced_says_nothing_of_the_rest(): void {
		$change = $this->change(
			'restore',
			[
				$this->about(
					[
						'counts' => [ 'moved' => 2 ] ,
						'job'    => true,
					]
				),
			]
		);
		$queue  = new Queue();
		$queue->offer( $this->waiting_job( 'a-later-change', 40, [] ) );

		$this->assertSame( [ '2 subpages moved back under “About”.' ], $this->notice->told( $change ), 'The replaced restore never runs.' );
		$this->assertSame( [], $this->notice->progress_sentences( 'page' ) );

		$queue->offer( $this->waiting_job( $change['id'], 40, [] ) );
		$this->assertSame( [ '2 subpages moved back under “About”.', 'The rest are still moving in the background.' ], $this->notice->told( $change ), 'Its own offer still waits.' );
		$queue->discard_offer( $this->ids['about'] );
	}

	/**
	 * Returns a waiting job for About.
	 *
	 * @param string            $change_id Change ID.
	 * @param int               $total     Total number of subpages.
	 * @param array<string,int> $counts    Counts.
	 * @return array<string,mixed>
	 */
	private function waiting_job( string $change_id, int $total, array $counts ): array {
		return [
			'root'   => $this->ids['about'],
			'type'   => 'reparent',
			'user'   => $this->admin,
			'change' => $change_id,
			'total'  => $total,
			'counts' => array_merge( Change_Log::empty_counts(), $counts ),
		];
	}

	public function test_a_urls_notice_whose_pairs_could_not_be_read_is_left_out_and_not_kept(): void {
		$this->set_permalink_structure( '/%postname%/' );
		wp_trash_post( $this->ids['about'] );
		wp_cache_flush();
		$facts = static fn( string $query ): bool => str_starts_with( $query, 'SELECT pm.meta_key, pm.post_id, pm.meta_value, p.post_status FROM' );

		$this->assertNull( Harness::while_failing( $facts, fn(): ?array => $this->urls_notice() ), 'Nothing to say for this load.' );

		$this->assertSame( 'warning', $this->urls_notice()['type'] ?? null, 'The next load builds the list again: the failure was not kept.' );
	}

	public function test_core_s_notice_keeps_what_happened_and_leaves_the_urls_to_their_own_notice(): void {
		$text = $this->trash_about();

		$this->assertSame( '“About” moved to the Trash. 2 subpages moved up under “Company”.', $text, 'Core adds Undo after it.' );
	}

	public function test_a_rename_without_any_changed_url_has_no_urls_notice(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$urls = array_combine( $this->ids, array_map( 'get_permalink', $this->ids ) );
		add_filter( 'page_link', static fn( string $url, int $id ): string => $urls[ $id ] ?? $url, 10, 2 );

		$change = $this->save_elsewhere( 'about-us' );

		$this->assertNotNull( $change );
		$this->assertNull( $this->notice->urls_notice( $change ) );
		$this->assertStringNotContainsString( 'kiln-hierarchy-guard-urls', $this->rendered() );
	}

	public function test_with_a_redirect_plugin_the_urls_notice_says_where_to_add_them(): void {
		$this->with_provider();
		$this->trash_about();

		$notice = $this->urls_notice();

		$this->assertSame( 'info', $notice['type'] );
		$this->assertStringStartsWith( '3 URLs changed. Add their redirects in Redirection. <a href="', $notice['message'] );
		$this->assertStringContainsString( 'class="kiln-hierarchy-guard-view-redirects" data-change="', $notice['message'] );
		$this->assertStringContainsString( 'data-label="View redirects (3)" download>Download redirects (CSV)</a>', $notice['message'], 'Without JavaScript it downloads the CSV.' );
		$this->assertStringContainsString( 'format=redirection', $notice['message'] );
	}

	public function test_with_built_in_redirects_on_the_urls_notice_is_a_success(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->trash_about();

		$this->assertSame(
			[
				'type'    => 'success',
				'message' => '3 old URLs now redirect to their new pages.',
			],
			$this->urls_notice()
		);
	}

	public function test_with_nothing_handling_redirects_the_urls_notice_is_a_warning(): void {
		$this->trash_about();

		$notice = $this->urls_notice();

		$this->assertSame( 'warning', $notice['type'] );
		$this->assertStringStartsWith( '3 old URLs may now show “Page not found”. <a href="', $notice['message'] );
		$this->assertStringContainsString( 'class="kiln-hierarchy-guard-view-redirects"', $notice['message'] );
		$this->assertStringEndsWith( 'download>Download redirects (CSV)</a><span class="kiln-hierarchy-guard-divider" aria-hidden="true"> ·</span> <a href="' . esc_url( admin_url( 'options-general.php?page=kiln-hierarchy-guard#kiln-hierarchy-guard-mode-redirect' ) ) . '">Set up redirects</a>', $notice['message'], 'View comes first, as in the other two notices.' );
		$this->assertStringContainsString( 'format=generic', $notice['message'] );
	}

	public function test_the_notice_of_a_change_is_one_model_by_what_handles_the_type_s_redirects(): void {
		register_post_type(
			'hg_hidden',
			[
				'public'             => true,
				'hierarchical'       => true,
				'publicly_queryable' => false,
			]
		);
		$setup = admin_url( 'options-general.php?page=kiln-hierarchy-guard#kiln-hierarchy-guard-mode-redirect' );
		$this->trash_about();
		$change = $this->log->latest( $this->admin );

		$this->assertSame(
			[
				'status'   => 'warning',
				'sentence' => '3 old URLs may now show “Page not found”.',
				'view'     => 'View redirects (3)',
				'setup'    => $setup,
			],
			$this->notice->change_notice( $change )
		);

		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->assertSame(
			[
				'status'   => 'success',
				'sentence' => '3 old URLs now redirect to their new pages.',
				'view'     => '',
				'setup'    => '',
			],
			$this->notice->change_notice( $change )
		);
		$this->assertSame( 'warning', Notices::notice_model( 3, '3', 'hg_hidden', null )['status'], 'A type the server doesn\'t serve, though built-in redirects are on.' );
		$this->assertSame( '', Notices::notice_model( 3, '3', 'hg_hidden', null )['setup'], 'No setting changes that, so nothing is offered.' );

		$this->with_provider();
		$this->assertSame(
			[
				'status'   => 'success',
				'sentence' => '3 old URLs now redirect to their new pages.',
				'view'     => '',
				'setup'    => '',
			],
			$this->notice->change_notice( $change ),
			'Built-in redirects come first.'
		);
		delete_option( Settings::OPTION );
		$this->assertSame(
			[
				'status'   => 'info',
				'sentence' => '3 URLs changed. Add their redirects in Redirection.',
				'view'     => 'View redirects (3)',
				'setup'    => '',
			],
			$this->notice->change_notice( $change )
		);
		$this->assertSame( '3 URLs changed. Add their redirects in your redirect plugin.', Notices::notice_model( 3, '3', 'page', [ 'name' => '' ] )['sentence'], 'A plugin without a name.' );
		$this->assertSame( '1 URL changed. Add its redirect in Redirection.', Notices::notice_model( 1, '1', 'page', [ 'name' => 'Redirection' ] )['sentence'] );
		unregister_post_type( 'hg_hidden' );
	}

	public function test_setting_redirects_up_leads_to_what_stops_the_server_for_a_user_who_can(): void {
		$switch = admin_url( 'options-general.php?page=kiln-hierarchy-guard#kiln-hierarchy-guard-mode-redirect' );
		$tab    = admin_url( 'options-general.php?page=kiln-hierarchy-guard-redirects' );
		$this->set_permalink_structure( '/%postname%/' );

		$this->assertSame( $switch, Notices::setup_url( null ), 'Redirects off: the mode that turns them on.' );
		$this->assertSame( '', Notices::setup_url( [ 'name' => 'Redirection' ] ), 'A redirect plugin handles them.' );

		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->assertSame( '', Notices::setup_url( null ), 'Built-in redirects serve them.' );

		$this->set_permalink_structure( '' );
		$this->assertSame( $tab, Notices::setup_url( null ), 'Plain permalinks: the Redirects tab, whose notice names them and links to Permalink settings.' );
		delete_option( Settings::OPTION );
		$this->assertSame( $tab, Notices::setup_url( null ), 'Plain permalinks and built-in redirects off: the Redirects tab, which names both.' );
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->assertSame( '', Notices::setup_url( [ 'name' => 'Redirection' ] ) );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertSame( '', Notices::setup_url( null ), 'Only a user who can open the settings.' );
	}

	public function test_under_only_warn_nothing_leads_to_setting_redirects_up(): void {
		update_option( Settings::OPTION, [ 'mode' => 'warn' ] );
		$this->record_an_old_url();

		foreach ( [ '/%postname%/', '' ] as $structure ) {
			$this->set_permalink_structure( $structure );
			$this->assertSame( '', Notices::setup_url( null ) );
			$this->assertFalse( $this->notice->wants_nudge(), 'Though an old URL is recorded.' );
		}
	}

	public function test_under_plain_permalinks_the_nudge_leads_to_the_redirects_tab(): void {
		$this->record_an_old_url();
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->set_permalink_structure( '' );

		$this->assertSame( 1, preg_match( '#<a href="([^"]*)">Set up redirects</a>#', $this->rendered(), $link ) );
		// The ampersand is encoded differently in some WordPress versions, so compare the decoded URL.
		$this->assertSame( admin_url( 'options-general.php?page=kiln-hierarchy-guard-redirects' ), WP_HTML_Decoder::decode_attribute( $link[1] ) );
	}

	public function test_an_editor_is_not_offered_the_settings(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->admin = get_current_user_id();
		$this->trash_about();

		$notice = $this->urls_notice();

		$this->assertStringNotContainsString( 'Set up redirects', $notice['message'] );
		$this->assertStringContainsString( 'View redirects (3)', $notice['message'] );
	}

	public function test_a_restore_or_a_trash_without_moved_subpages_has_no_urls_notice(): void {
		$this->assertNull( $this->notice->urls_notice( $this->change( 'restore', [ $this->about( [ 'counts' => [ 'moved' => 2 ] ] ) ] ) ) );
	}

	public function test_the_landing_load_prints_the_urls_notice_and_nothing_else(): void {
		$this->record_an_old_url();
		$this->trash_about();

		$html = $this->rendered();

		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( 'kiln-hierarchy-guard-urls', $html );
		$this->assertStringNotContainsString( 'kiln-hierarchy-guard-nudge', $html, 'The URLs notice already offers to set up redirects.' );
	}

	public function test_a_root_title_with_a_percent_sign_survives_core_s_sprintf(): void {
		wp_update_post(
			[
				'ID'         => $this->ids['about'],
				'post_title' => '100% About',
			]
		);

		$this->assertStringStartsWith( '“100% About” moved to the Trash.', $this->trash_about() );
	}

	public function test_a_bulk_trash_keeps_core_s_count(): void {
		$this->change(
			'trash',
			[
				$this->about( [ 'counts' => [ 'moved' => 2 ] ] ),
				[
					'root'   => $this->ids['team'],
					'to'     => $this->ids['about'],
					'policy' => Settings::POLICY_REPARENT,
					'counts' => [ 'moved' => 1 ],
				],
			]
		);

		$messages = $this->appended( [ 'trashed' => 2 ] );

		$this->assertStringStartsWith( '2 page moved to the Trash. 3 subpages moved up one level.', sprintf( $messages['page']['trashed'], '2' ) );
	}

	public function test_a_waiting_job_shown_with_neither_its_run_nor_the_watchdog_scheduled_schedules_them(): void {
		$queue = new Queue();
		$id    = $this->change( 'trash', [ $this->about( [ 'job' => true ] ) ] )['id'];
		$queue->save(
			[
				'root'   => $this->ids['about'],
				'type'   => 'reparent',
				'user'   => $this->admin,
				'change' => $id,
				'total'  => 40,
				'counts' => array_merge( Change_Log::empty_counts(), [ 'moved' => 25 ] ),
			]
		);
		wp_unschedule_hook( Queue::HOOK );
		wp_unschedule_hook( Queue::WATCHDOG );

		$this->assertCount( 1, $this->notice->progress_sentences( 'page' ), 'Precondition: the job is shown.' );
		$this->assertFalse( wp_next_scheduled( Queue::WATCHDOG ), 'Building the sentences schedules nothing.' );
		$this->rendered();

		$this->assertTrue( $queue->is_scheduled() );
		$this->assertNotFalse( wp_next_scheduled( Queue::WATCHDOG ) );

		wp_unschedule_hook( Queue::HOOK );
		$this->rendered();
		$this->assertFalse( $queue->is_scheduled(), 'With the watchdog still scheduled, the job is not lost: nothing more is scheduled.' );

		$queue->delete( $this->ids['about'] );
		wp_unschedule_hook( Queue::WATCHDOG );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_waiting_jobs_shown_check_the_schedule_once_and_ask_action_scheduler_only_without_a_watchdog(): void {
		require_once __DIR__ . '/stubs/action-scheduler.php';
		Action_Scheduler_Stub::turn_on();
		$queue = new Queue();
		$team  = array_merge( $this->about( [ 'job' => true ] ), [ 'root' => $this->ids['team'] ] );
		$id    = $this->change( 'trash', [ $this->about( [ 'job' => true ] ), $team ] )['id'];
		foreach ( [ $this->ids['about'], $this->ids['team'] ] as $root ) {
			$queue->save(
				[
					'root'   => $root,
					'type'   => 'reparent',
					'user'   => $this->admin,
					'change' => $id,
					'total'  => 40,
					'counts' => array_merge( Change_Log::empty_counts(), [ 'moved' => 25 ] ),
				]
			);
		}
		wp_unschedule_hook( Queue::WATCHDOG );
		$render = function (): void {
			set_current_screen( 'edit-page' );
			ob_start();
			( new Notices( $this->log, new Queue(), new Pairs(), new Providers() ) )->render();
			ob_end_clean();
		};

		$this->assertCount( 2, $this->notice->progress_sentences( 'page' ), 'Precondition: both jobs are shown.' );
		$render();
		$this->assertSame( 1, Action_Scheduler_Stub::$asked, 'Once for both jobs.' );
		$this->assertSame( [ Queue::HOOK ], Action_Scheduler_Stub::$queued );

		Action_Scheduler_Stub::$asked = 0;
		$render();
		$this->assertSame( 0, Action_Scheduler_Stub::$asked, 'With the watchdog scheduled, Action Scheduler is not asked.' );

		foreach ( [ $this->ids['about'], $this->ids['team'] ] as $root ) {
			$queue->delete( $root );
		}
		wp_unschedule_hook( Queue::WATCHDOG );
	}

	public function test_progress_is_shown_while_the_batch_runs_and_not_on_the_landing_load(): void {
		$queue = new Queue();
		$id    = $this->change( 'trash', [ $this->about( [ 'job' => true ] ) ] )['id'];
		$queue->save(
			[
				'root'   => $this->ids['about'],
				'type'   => 'reparent',
				'user'   => $this->admin,
				'change' => $id,
				'total'  => 40,
				'counts' => array_merge( Change_Log::empty_counts(), [ 'moved' => 25 ] ),
			]
		);

		$this->assertSame( [ 'Still moving the subpages of “About” in the background: 25 of 40 done.' ], $this->notice->progress_sentences( 'page' ) );
		$this->assertSame( [], $this->notice->progress_sentences( 'post' ), 'Another list screen.' );

		global $wpdb;
		// Update the title directly, to skip the filters of a save.
		$wpdb->update( $wpdb->posts, [ 'post_title' => 'Q&A < 5' ], [ 'ID' => $this->ids['about'] ] );
		clean_post_cache( $this->ids['about'] );
		$this->assertSame( [ 'Still moving the subpages of “Q&amp;A &lt; 5” in the background: 25 of 40 done.' ], $this->notice->progress_sentences( 'page' ), 'Escaped for HTML.' );

		$this->appended( [ 'trashed' => 1 ] );
		$this->assertSame( [], $this->notice->progress_sentences( 'page' ), 'The outcome notice on this load already says so.' );
		$queue->delete( $this->ids['about'] );
	}

	public function test_a_restore_that_has_counted_nothing_yet_tells_no_progress_until_it_counts_one(): void {
		$queue = new Queue();
		$id    = $this->change( 'restore', [ $this->about( [ 'job' => true ] ) ] )['id'];
		$queue->save( $this->waiting_job( $id, 0, [] ) );
		$this->assertSame( [], $this->notice->progress_sentences( 'page' ), 'No total and nothing done: nothing is told.' );

		$queue->save( $this->waiting_job( $id, 0, [ 'moved' => 1 ] ) );
		$this->assertSame( [ 'Still restoring the subpages of “About” in the background: 1 done so far.' ], $this->notice->progress_sentences( 'page' ), 'Once it brought one back, it says so.' );

		Harness::new_request();
		$id = $this->change( 'trash', [ $this->about( [ 'job' => true ] ) ] )['id'];
		$queue->save( $this->waiting_job( $id, 0, [] ) );
		$this->assertSame( [ 'Still moving the subpages of “About” in the background: 0 done so far.' ], $this->notice->progress_sentences( 'page' ), 'A trash tells its progress even with nothing done yet.' );
		$queue->delete( $this->ids['about'] );
	}

	public function test_progress_of_a_trash_of_the_subpages_and_of_a_restore(): void {
		$queue = new Queue();
		$id    = $this->change(
			'trash',
			[
				$this->about(
					[
						'job'    => true,
						'policy' => Settings::POLICY_TRASH_CHILDREN,
					]
				),
			]
		)['id'];
		$queue->save(
			[
				'root'   => $this->ids['about'],
				'type'   => 'reparent',
				'user'   => $this->admin,
				'change' => $id,
				'total'  => 0,
				'counts' => array_merge( Change_Log::empty_counts(), [ 'trashed' => 7 ] ),
			]
		);
		$this->assertSame( [ 'Still moving the subpages of “About” to the Trash in the background: 7 done so far.' ], $this->notice->progress_sentences( 'page' ) );

		Harness::new_request();
		$id = $this->change( 'restore', [ $this->about( [ 'job' => true ] ) ] )['id'];
		$queue->save(
			[
				'root'   => $this->ids['about'],
				'type'   => 'reparent',
				'user'   => $this->admin,
				'change' => $id,
				'total'  => 9,
				'counts' => array_merge( Change_Log::empty_counts(), [ 'restored' => 3 ] ),
			]
		);
		$this->assertSame( [ 'Still restoring the subpages of “About” in the background: 3 of 9 done.' ], $this->notice->progress_sentences( 'page' ) );
		$queue->delete( $this->ids['about'] );
	}

	public function test_a_job_whose_step_keeps_failing_says_the_work_stopped_and_what_to_do(): void {
		$queue = new Queue();
		$id    = $this->change( 'trash', [ $this->about( [ 'job' => true ] ) ] )['id'];
		$job   = $this->waiting_job( $id, 40, [ 'moved' => 25 ] );
		$queue->save( $job );
		$this->log->update(
			array_merge(
				$job,
				[
					'user'     => $this->admin,
					'kept_ids' => [],
				]
			),
			true,
			true
		);

		$this->assertSame( [ 'Moving the subpages of “About” stopped because of an error: run <code>wp kiln-hierarchy-guard process-jobs</code> to try again, or restore the page.' ], $this->notice->progress_sentences( 'page' ) );
		$this->assertSame( [ '25 subpages moved up under “Company”.' ], $this->notice->told( $this->log->latest( $this->admin ) ), 'Nothing says the rest are still moving.' );

		Harness::new_request();
		$id  = $this->change( 'restore', [ $this->about( [ 'job' => true ] ) ] )['id'];
		$job = $this->waiting_job( $id, 9, [ 'restored' => 3 ] );
		$queue->save( $job );
		$this->log->update(
			array_merge(
				$job,
				[
					'user'     => $this->admin,
					'kept_ids' => [],
				]
			),
			true,
			true
		);
		$this->assertSame( [ 'Restoring the subpages of “About” stopped because of an error: run <code>wp kiln-hierarchy-guard process-jobs</code> to try again.' ], $this->notice->progress_sentences( 'page' ) );
		$queue->delete( $this->ids['about'] );
	}

	public function test_a_title_whose_text_spells_an_entity_reads_as_spelled_in_every_sentence(): void {
		global $wpdb;
		// Update the title directly, to skip the filters of a save.
		foreach ( [ 'about', 'company' ] as $page ) {
			$wpdb->update( $wpdb->posts, [ 'post_title' => 'Price &amp;times; 2' ], [ 'ID' => $this->ids[ $page ] ] );
			clean_post_cache( $this->ids[ $page ] );
		}
		$spelled = '“Price &amp;times; 2”';

		$this->assertSame( [ '1 subpage moved up under ' . $spelled . '.' ], Notices::sentences( $this->change( 'trash', [ $this->about( [ 'counts' => [ 'moved' => 1 ] ] ) ] ) ), 'Where a trash moved them.' );
		Harness::new_request();
		$this->assertSame( [ '2 subpages moved back under ' . $spelled . '.' ], Notices::sentences( $this->change( 'restore', [ $this->about( [ 'counts' => [ 'moved' => 2 ] ] ) ] ) ), 'Where a restore moved them.' );

		Harness::new_request();
		$queue = new Queue();
		$job   = array_merge(
			$this->waiting_job( $this->change( 'trash', [ $this->about( [ 'job' => true ] ) ] )['id'], 40, [ 'moved' => 25 ] ),
			[
				'user'     => $this->admin,
				'kept_ids' => [],
			]
		);
		$queue->save( $job );
		$this->assertSame( [ 'Still moving the subpages of ' . $spelled . ' in the background: 25 of 40 done.' ], $this->notice->progress_sentences( 'page' ), 'While its job runs.' );
		$this->log->update( $job, true, true );
		$this->assertSame( [ 'Moving the subpages of ' . $spelled . ' stopped because of an error: run <code>wp kiln-hierarchy-guard process-jobs</code> to try again, or restore the page.' ], $this->notice->progress_sentences( 'page' ), 'Once it stopped.' );

		$this->assertStringStartsWith( $spelled . ' moved to the Trash.', $this->appended( [ 'trashed' => 1 ] )['page']['trashed'], 'Core\'s first sentence.' );
		$queue->delete( $this->ids['about'] );
	}

	public function test_the_stopped_notice_shows_the_command_as_code(): void {
		$queue = new Queue();
		$id    = $this->change( 'trash', [ $this->about( [ 'job' => true ] ) ] )['id'];
		$job   = array_merge(
			$this->waiting_job( $id, 40, [ 'moved' => 25 ] ),
			[
				'user'     => $this->admin,
				'kept_ids' => [],
			]
		);
		$queue->save( $job );
		$this->log->update( $job, true, true );

		$this->assertStringContainsString( 'Moving the subpages of “About” stopped because of an error: run <code>wp kiln-hierarchy-guard process-jobs</code> to try again, or restore the page.', $this->rendered() );

		wp_update_post(
			[
				'ID'         => $this->ids['about'],
				'post_title' => 'Old `about` page',
			]
		);
		$this->assertStringContainsString( 'Moving the subpages of “Old `about` page” stopped because of an error: run <code>wp kiln-hierarchy-guard process-jobs</code> to try again, or restore the page.', $this->rendered(), 'Backticks in the title stay as they are.' );

		global $wpdb;
		// Update the title directly, to skip the filters of a save.
		$wpdb->update( $wpdb->posts, [ 'post_title' => 'Q&A < 5' ], [ 'ID' => $this->ids['about'] ] );
		clean_post_cache( $this->ids['about'] );
		$this->assertSame( [ 'Moving the subpages of “Q&amp;A &lt; 5” stopped because of an error: run <code>wp kiln-hierarchy-guard process-jobs</code> to try again, or restore the page.' ], $this->notice->progress_sentences( 'page' ), 'The title is escaped; only the command is markup.' );

		Harness::new_request();
		$id  = $this->change( 'restore', [ $this->about( [ 'job' => true ] ) ] )['id'];
		$job = array_merge(
			$this->waiting_job( $id, 9, [ 'restored' => 3 ] ),
			[
				'user'     => $this->admin,
				'kept_ids' => [],
			]
		);
		$queue->save( $job );
		$this->log->update( $job, true, true );
		$this->assertSame( [ 'Restoring the subpages of “Q&amp;A &lt; 5” stopped because of an error: run <code>wp kiln-hierarchy-guard process-jobs</code> to try again.' ], $this->notice->progress_sentences( 'page' ), 'The restore sentence escapes the title too.' );
		$queue->delete( $this->ids['about'] );
	}

	public function test_the_stopped_notice_shows_the_command_as_code_whatever_quotes_a_translation_uses(): void {
		add_filter(
			'gettext',
			static fn( string $translation, string $text, string $domain ): string => 'kiln-hierarchy-guard' === $domain && str_contains( $text, 'stopped because of an error' )
				? str_replace( [ '`wp kiln-hierarchy-guard process-jobs`', '“', '”' ], [ '„wp kiln-hierarchy-guard process-jobs“', '«', '»' ], $translation )
				: $translation,
			10,
			3
		);
		$queue = new Queue();
		$id    = $this->change( 'trash', [ $this->about( [ 'job' => true ] ) ] )['id'];
		$job   = array_merge(
			$this->waiting_job( $id, 40, [ 'moved' => 25 ] ),
			[
				'user'     => $this->admin,
				'kept_ids' => [],
			]
		);
		$queue->save( $job );
		$this->log->update( $job, true, true );

		$this->assertStringContainsString( 'Moving the subpages of «About» stopped because of an error: run <code>wp kiln-hierarchy-guard process-jobs</code> to try again, or restore the page.', $this->rendered() );
		$queue->delete( $this->ids['about'] );
	}

	public function test_a_job_still_waiting_as_an_offer_shows_its_progress(): void {
		$id    = $this->change( 'trash', [ $this->about( [ 'job' => true ] ) ] )['id'];
		$queue = new Queue();
		$queue->offer( $this->waiting_job( $id, 40, [] ) );

		$this->assertSame( [ 'Still moving the subpages of “About” in the background: 0 of 40 done.' ], $this->notice->progress_sentences( 'page' ) );
		$queue->discard_offer( $this->ids['about'] );
	}

	public function test_a_finished_or_replaced_job_shows_no_progress(): void {
		$this->change( 'trash', [ $this->about( [ 'job' => true ] ) ] );

		$this->assertSame( [], $this->notice->progress_sentences( 'page' ), 'No job in the queue.' );
	}

	public function test_the_nudge_needs_old_urls_and_an_admin_with_nothing_handling_redirects(): void {
		$this->assertFalse( $this->notice->wants_nudge(), 'Nothing recorded yet.' );

		$this->record_an_old_url();
		$this->assertTrue( $this->notice->wants_nudge() );

		update_user_option( $this->admin, 'kiln_hierarchy_guard_nudge_dismissed', '1' );
		$this->assertFalse( $this->notice->wants_nudge(), 'Dismissed.' );
		delete_user_option( $this->admin, 'kiln_hierarchy_guard_nudge_dismissed' );

		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->assertFalse( $this->notice->wants_nudge(), 'Built-in redirects are on.' );
		$this->set_permalink_structure( '' );
		$this->assertTrue( $this->notice->wants_nudge(), 'Under plain permalinks nothing redirects them.' );
		$this->set_permalink_structure( '/%postname%/' );
		delete_option( Settings::OPTION );

		$this->with_provider();
		$this->assertFalse( $this->notice->wants_nudge(), 'A redirect plugin is active.' );
	}

	public function test_an_editor_gets_no_nudge(): void {
		$this->record_an_old_url();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$this->assertFalse( $this->notice->wants_nudge() );
	}

	public function test_the_nudge_is_printed_on_a_supported_list_screen_only(): void {
		$this->record_an_old_url();

		$html = $this->rendered();
		$this->assertStringContainsString( 'kiln-hierarchy-guard-nudge', $html );
		$this->assertStringContainsString( 'Hierarchy Guard has recorded old page URLs, but it doesn’t redirect them, and no redirect plugin was found.', $html );
		$this->assertStringContainsString( 'is-dismissible', $html );
		$this->assertStringContainsString( ' data-kiln-hierarchy-guard-nonce="' . wp_create_nonce( 'kiln_hierarchy_guard_dismiss_nudge' ) . '"', $html, 'What the script sends to dismiss it.' );
		$this->assertStringContainsString( '<a href="' . esc_url( admin_url( 'options-general.php?page=kiln-hierarchy-guard#kiln-hierarchy-guard-mode-redirect' ) ) . '">Set up redirects</a>', $html );

		set_current_screen( 'dashboard' );
		ob_start();
		$this->notice->render();
		$this->assertSame( '', (string) ob_get_clean() );
	}

	public function test_progress_lists_three_pages_then_the_rest(): void {
		$queue   = new Queue();
		$entries = [];
		foreach ( [ 'one', 'two', 'three', 'four', 'five' ] as $slug ) {
			$entries[] = [
				'root'   => $this->page( $slug ),
				'to'     => 0,
				'policy' => Settings::POLICY_REPARENT,
				'job'    => true,
			];
		}
		$id = $this->change( 'trash', $entries )['id'];
		foreach ( $entries as $entry ) {
			$queue->save(
				[
					'root'   => $entry['root'],
					'type'   => 'reparent',
					'user'   => $this->admin,
					'change' => $id,
					'total'  => 10,
					'counts' => array_merge( Change_Log::empty_counts(), [ 'moved' => 4 ] ),
				]
			);
		}

		$sentences = $this->notice->progress_sentences( 'page' );

		$this->assertCount( 4, $sentences );
		$this->assertSame( 'Still moving the subpages of “One” in the background: 4 of 10 done.', $sentences[0] );
		$this->assertSame( 'The subpages of 2 more pages are still being processed in the background.', $sentences[3] );
		foreach ( $entries as $entry ) {
			$queue->delete( $entry['root'] );
		}
	}

	public function test_progress_names_stopped_pages_first_and_leaves_them_out_of_the_rest(): void {
		$queue   = new Queue();
		$entries = [];
		foreach ( [ 'one', 'two', 'three', 'four', 'five' ] as $slug ) {
			$entries[] = [
				'root'   => $this->page( $slug ),
				'to'     => 0,
				'policy' => Settings::POLICY_REPARENT,
				'job'    => true,
			];
		}
		$id = $this->change( 'trash', $entries )['id'];
		foreach ( $entries as $i => $entry ) {
			$job = [
				'root'     => $entry['root'],
				'type'     => 'reparent',
				'change'   => $id,
				'user'     => $this->admin,
				'total'    => 10,
				'counts'   => array_merge( Change_Log::empty_counts(), [ 'moved' => 4 ] ),
				'kept_ids' => [],
			];
			$queue->save( $job );
			if ( $i > 0 ) {
				$this->log->update( $job, true, true );
			}
		}

		$this->assertSame(
			[
				'Moving the subpages of “Two” stopped because of an error: run <code>wp kiln-hierarchy-guard process-jobs</code> to try again, or restore the page.',
				'Moving the subpages of “Three” stopped because of an error: run <code>wp kiln-hierarchy-guard process-jobs</code> to try again, or restore the page.',
				'Moving the subpages of “Four” stopped because of an error: run <code>wp kiln-hierarchy-guard process-jobs</code> to try again, or restore the page.',
				'The subpages of 1 more page are still being processed in the background.',
			],
			$this->notice->progress_sentences( 'page' ),
			'Five stopped, so not counted as still processing; one is.'
		);
		foreach ( $entries as $entry ) {
			$queue->delete( $entry['root'] );
		}
	}

	public function test_a_success_urls_notice_asks_for_the_list_script_when_printed(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->trash_about();

		$before = did_action( 'kiln_hierarchy_guard_list_script' );
		$html   = $this->rendered();

		$this->assertStringContainsString( 'kiln-hierarchy-guard-urls', $html );
		$this->assertStringContainsString( 'notice-success', $html );
		$this->assertGreaterThanOrEqual( 1, did_action( 'kiln_hierarchy_guard_list_script' ) - $before );
	}

	public function test_building_a_urls_notice_does_not_load_the_list_script(): void {
		$this->trash_about();

		$before = did_action( 'kiln_hierarchy_guard_list_script' );
		$this->urls_notice();

		$this->assertSame( 0, did_action( 'kiln_hierarchy_guard_list_script' ) - $before );
	}

	public function test_the_nudge_asks_for_the_list_script(): void {
		$this->record_an_old_url();

		$before = did_action( 'kiln_hierarchy_guard_list_script' );
		$html   = $this->rendered();

		$this->assertStringContainsString( 'kiln-hierarchy-guard-nudge', $html );
		$this->assertGreaterThanOrEqual( 1, did_action( 'kiln_hierarchy_guard_list_script' ) - $before );
	}
}
