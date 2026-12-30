<?php
/**
 * Tests for the Hierarchy meta box.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Admin\Meta_Box;
use KilnHierarchyGuard\Overview;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Redirects\Providers;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Trash\Change_Log;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Admin\Meta_Box
 */
final class MetaBoxTest extends WP_UnitTestCase {

	use Trash_Fixtures;

	/**
	 * Page IDs, keyed by slug.
	 *
	 * @var array<string,int>
	 */
	private array $ids;

	private Meta_Box $box;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/template.php';
		delete_option( Settings::OPTION );
		Post_Types::reset();
		$this->set_permalink_structure( '/%postname%/' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->ids = $this->make_tree();
		$this->box = new Meta_Box( new Overview( new Providers(), new Change_Log() ) );
	}

	public function tear_down(): void {
		global $wp_meta_boxes;
		$wp_meta_boxes = [];
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	/**
	 * Returns the HTML of the meta box.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private function html( int $post_id ): string {
		ob_start();
		$this->box->render( get_post( $post_id ) );
		return (string) ob_get_clean();
	}

	public function test_the_box_is_added_for_supported_types_in_the_classic_editor_only(): void {
		global $wp_meta_boxes;

		$this->box->add( 'page', get_post( $this->ids['about'] ) );
		$this->box->add( 'post', get_post( self::factory()->post->create() ) );

		$box = $wp_meta_boxes['page']['side']['default']['kiln-hierarchy-guard'] ?? null;
		$this->assertIsArray( $box );
		$this->assertTrue( $box['args']['__back_compat_meta_box'], 'The block editor shows the panel instead.' );
		$this->assertArrayNotHasKey( 'post', $wp_meta_boxes );
	}

	public function test_the_box_shows_parents_children_and_the_trash_policy(): void {
		$html = $this->html( $this->ids['about'] );

		$this->assertStringContainsString( 'data-served="0"', $html, 'The classic confirmation reads whether the type is served.' );
		$this->assertStringContainsString( 'data-recorded="1"', $html );

		$this->assertStringContainsString( 'data-descendants="3"', $html );
		$this->assertStringContainsString( 'data-urls-change="1"', $html );
		$this->assertStringNotContainsString( 'data-status', $html );
		$this->assertStringContainsString( '>Company</a>', $html );
		$this->assertStringContainsString( '<p class="post-attributes-label-wrapper" role="heading" aria-level="3"><span class="post-attributes-label">Parent pages</span></p>', $html, 'Headings under the box’s own title, styled as core’s Page Attributes labels.' );
		$this->assertStringContainsString( '<p class="post-attributes-label-wrapper" role="heading" aria-level="3"><span class="post-attributes-label">Subpages</span></p>', $html );
		$this->assertStringNotContainsString( '<h3>', $html, 'A bare h3 would print larger than the box’s title.' );
		$this->assertStringNotContainsString( '<strong>', $html );
		$this->assertStringContainsString( '2 direct · 3 in total', $html );
		$this->assertStringContainsString( '>Team</a><span aria-hidden="true"> · </span>1 subpage</li>', $html );
		$this->assertStringContainsString( 'Trashing this page moves its 2 subpages under “Company” and changes their URLs.', $html );
	}

	public function test_the_box_holds_the_saved_slug_and_parent_as_core_s_fields_first_show_them(): void {
		$this->assertStringContainsString( 'data-slug="about" data-parent="' . $this->ids['company'] . '"', $this->html( $this->ids['about'] ) );
		$this->assertStringContainsString( 'data-slug="company" data-parent="0"', $this->html( $this->ids['company'] ), 'A top-level page: its Parent field shows "(no parent)".' );

		// Core's Slug field displays the decoded slug.
		$cafe = $this->page( 'caf%c3%a9', $this->ids['company'] );
		$this->assertSame( 'caf%c3%a9', get_post( $cafe )->post_name );
		$this->assertStringContainsString( 'data-slug="café"', $this->html( $cafe ) );
	}

	public function test_separators_are_not_read_aloud(): void {
		$html = $this->html( $this->ids['leadership'] );

		$this->assertStringContainsString( '>Company</a><span aria-hidden="true"> › </span><a ', $html );
		$this->assertStringNotContainsString( '</a> › ', $html );

		wp_update_post(
			[
				'ID'          => $this->ids['history'],
				'post_status' => 'draft',
			]
		);
		$this->assertStringContainsString( '>History</a><span aria-hidden="true"> — </span>Draft</li>', $this->html( $this->ids['about'] ) );
	}

	public function test_a_title_whose_text_spells_an_entity_reads_as_spelled(): void {
		global $wpdb;
		// Update the title directly, to skip the filters of a save.
		$wpdb->update( $wpdb->posts, [ 'post_title' => 'Price &amp;times; 2' ], [ 'ID' => $this->ids['company'] ] );
		clean_post_cache( $this->ids['company'] );

		$html = $this->html( $this->ids['about'] );

		$this->assertStringContainsString( '>Price &amp;times; 2</a>', $html, 'Its parent.' );
		$this->assertStringContainsString( 'Trashing this page moves its 2 subpages under “Price &amp;times; 2” and changes their URLs.', $html, 'The trash note.' );
	}

	public function test_a_parent_in_the_trash_is_not_linked(): void {
		add_filter( 'kiln_hierarchy_guard_trash_policy', static fn(): string => Settings::POLICY_KEEP );
		wp_trash_post( $this->ids['team'] );

		$html = $this->html( $this->ids['leadership'] );

		$this->assertStringContainsString( '<span aria-hidden="true"> › </span>Team</p>', $html, 'Core refuses to edit a page in the Trash.' );
		$this->assertStringContainsString( '>About</a>', $html );
	}

	public function test_the_box_says_whether_the_page_is_redirected_to(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );

		$this->assertStringContainsString( 'data-served="1"', $this->html( $this->ids['about'] ) );
	}

	public function test_the_box_says_that_only_warn_records_no_old_urls(): void {
		update_option( Settings::OPTION, [ Settings::KEY_MODE => Settings::MODE_WARN ] );

		$html = $this->html( $this->ids['about'] );

		$this->assertStringContainsString( 'data-recorded="0"', $html );
		$this->assertStringContainsString( 'data-served="0"', $html );
	}

	public function test_under_plain_permalinks_the_box_says_no_url_changes_and_nothing_is_served(): void {
		update_option( Settings::OPTION, [ 'serve_redirects' => true ] );
		$this->set_permalink_structure( '' );

		$html = $this->html( $this->ids['about'] );

		$this->assertStringContainsString( 'data-urls-change="0"', $html );
		$this->assertStringContainsString( 'data-served="0"', $html );
	}

	public function test_the_box_says_whether_the_page_is_the_front_page_or_above_it(): void {
		$this->assertStringContainsString( 'data-front=""', $this->html( $this->ids['about'] ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->ids['team'] );

		$this->assertStringContainsString( 'data-front="below"', $this->html( $this->ids['about'] ) );
		$this->assertStringContainsString( 'data-front="self"', $this->html( $this->ids['team'] ) );
	}

	public function test_a_capped_count_links_to_the_list(): void {
		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 2 );

		$html = $this->html( $this->ids['about'] );

		remove_all_filters( 'kiln_hierarchy_guard_count_cap' );
		$this->assertStringContainsString( 'View all 2+ subpages in the list', $html );
	}

	public function test_a_top_level_page_without_subpages(): void {
		$html = $this->html( $this->page( 'lonely' ) );

		$this->assertStringContainsString( 'None. This is a top-level page.', $html );
		$this->assertStringContainsString( 'No subpages.', $html );
		$this->assertStringNotContainsString( 'Trashing this page', $html );
	}

	public function test_the_trash_note_is_the_server_s_by_the_policy_that_applies(): void {
		foreach (
			[
				Settings::POLICY_TRASH_CHILDREN => 'Trashing this page moves its 3 subpages to the Trash too.',
				Settings::POLICY_KEEP           => 'Trashing this page leaves its 2 subpages where they are, but changes their URLs.',
				Settings::POLICY_REPARENT       => 'Trashing this page moves its 2 subpages under “Company” and changes their URLs.',
			] as $policy => $note
		) {
			update_option( Settings::OPTION, [ Settings::KEY_TRASH_POLICY => $policy ] );

			$this->assertStringContainsString( '<p class="description">' . $note . '</p></div>', $this->html( $this->ids['about'] ), $policy );
		}

		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 2 );
		update_option( Settings::OPTION, [ Settings::KEY_TRASH_POLICY => Settings::POLICY_TRASH_CHILDREN ] );
		$this->assertStringContainsString( '<p class="description">Trashing this page moves its 2 subpages under “Company” and changes their URLs.</p>', $this->html( $this->ids['about'] ), 'Past the cap they move up.' );
	}

	public function test_view_all_follows_the_server(): void {
		$this->assertStringNotContainsString( 'View all', $this->html( $this->ids['team'] ), 'Its one subpage is listed.' );
		$this->assertStringContainsString( 'View all 3 subpages in the list', $this->html( $this->ids['about'] ) );
	}

	public function test_a_long_list_of_children_links_to_the_list(): void {
		for ( $i = 1; $i <= 10; $i++ ) {
			$this->page( 'extra-' . $i, $this->ids['about'] );
		}

		$this->assertStringContainsString( 'View all 13 subpages in the list', $this->html( $this->ids['about'] ) );
	}

	public function test_a_capped_count_in_the_trash_sentence_is_a_lower_bound(): void {
		$this->page( 'extra', $this->ids['about'] );
		add_filter( 'kiln_hierarchy_guard_count_cap', static fn(): int => 2 );
		add_filter( 'kiln_hierarchy_guard_trash_policy', static fn(): string => Settings::POLICY_KEEP );

		$html = $this->html( $this->ids['about'] );

		remove_all_filters( 'kiln_hierarchy_guard_count_cap' );
		remove_all_filters( 'kiln_hierarchy_guard_trash_policy' );
		$this->assertStringContainsString( 'Trashing this page leaves its 2+ subpages where they are, but changes their URLs.', $html );
	}

	public function test_the_box_shows_where_the_page_is_not_its_old_urls(): void {
		wp_update_post(
			[
				'ID'        => $this->ids['about'],
				'post_name' => 'about-us',
			]
		);

		$html = $this->html( $this->ids['about'] );

		$this->assertStringNotContainsString( 'Old URLs', $html );
		$this->assertStringNotContainsString( '/company/about/', $html );
		$this->assertStringNotContainsString( '/csv', $html );
	}

	public function test_the_list_link_shows_when_subpages_outnumber_the_children_listed(): void {
		$this->assertStringContainsString( 'View all 3 subpages in the list', $this->html( $this->ids['about'] ) );
	}
}
