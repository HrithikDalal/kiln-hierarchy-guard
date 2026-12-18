<?php
/**
 * The Hierarchy box in the classic editor.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Admin;

use KilnHierarchyGuard\Overview;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Subtree;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A read-only box with the same data as the block editor panel. The
 * classic-editor script asks for confirmation when the form is submitted with
 * a slug or parent other than the saved ones the box prints, on a published
 * page with subpages.
 */
final class Meta_Box {

	/**
	 * Overview builder.
	 *
	 * @var Overview
	 */
	private Overview $overview;

	/**
	 * Constructor.
	 *
	 * @param Overview $overview Overview builder.
	 */
	public function __construct( Overview $overview ) {
		$this->overview = $overview;
	}

	/**
	 * Hooks into core.
	 */
	public function register(): void {
		add_action( 'add_meta_boxes', [ $this, 'add' ], 10, 2 );
	}

	/**
	 * Adds the box to supported types, in the classic editor only.
	 *
	 * @param mixed $post_type Post type of the screen.
	 * @param mixed $post      Post being edited.
	 */
	public function add( $post_type, $post = null ): void {
		if ( ! is_string( $post_type ) || ! Post_Types::is_supported( $post_type ) || ! $post instanceof WP_Post ) {
			return;
		}
		add_meta_box(
			'kiln-hierarchy-guard',
			__( 'Hierarchy', 'kiln-hierarchy-guard' ),
			[ $this, 'render' ],
			$post_type,
			'side',
			'default',
			[ '__back_compat_meta_box' => true ]
		);
	}

	/**
	 * Prints the box.
	 *
	 * @param WP_Post $post Post being edited.
	 */
	public function render( WP_Post $post ): void {
		$data = $this->overview->describe( $post );

		$facts = [
			Contract::DATA_DESCENDANTS => (int) $data['descendants']['count'],
			Contract::DATA_CAPPED      => $data['descendants']['capped'] ? 1 : 0,
			Contract::DATA_URLS_CHANGE => $data['urls_change'] ? 1 : 0,
			Contract::DATA_SERVED      => $data['redirects']['served'] ? 1 : 0,
			// The saved slug as core's Slug field first shows it, and the saved parent.
			/** This filter is documented in wp-admin/edit-tag-form.php */
			Contract::DATA_SLUG        => (string) apply_filters( 'editable_slug', $post->post_name, $post ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's own filter, as its Slug field applies it.
			Contract::DATA_PARENT      => (int) $post->post_parent,
		];
		printf( '<div class="%s"', esc_attr( Contract::CLASS_BOX ) );
		Contract::print_attributes( $facts );
		echo '>';
		self::parents( $data['ancestors'] );
		self::subpages( $data );
		if ( '' !== $data['trash_note'] ) {
			// Plain text that names a page, encoded as a page's name is (name_html()); esc_html() leaves its entities as they are.
			echo '<p class="description">' . esc_html( Overview::name_html( (string) $data['trash_note'] ) ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * A heading in the look of core's Page Attributes labels, at the level
	 * under the box's own title.
	 *
	 * @param string $text Heading.
	 */
	private static function heading( string $text ): void {
		echo '<p class="post-attributes-label-wrapper" role="heading" aria-level="3"><span class="post-attributes-label">' . esc_html( $text ) . '</span></p>';
	}

	/**
	 * The page's parent pages, top level first.
	 *
	 * @param array<int,array<string,mixed>> $ancestors Post references from Overview.
	 */
	private static function parents( array $ancestors ): void {
		self::heading( __( 'Parent pages', 'kiln-hierarchy-guard' ) );
		echo '<p>';
		if ( [] === $ancestors ) {
			esc_html_e( 'None.', 'kiln-hierarchy-guard' );
			echo ' ';
			esc_html_e( 'This is a top-level page.', 'kiln-hierarchy-guard' );
		} else {
			foreach ( array_values( $ancestors ) as $i => $ancestor ) {
				echo 0 < $i ? '<span aria-hidden="true"> › </span>' : '';
				self::link( $ancestor );
			}
		}
		echo '</p>';
	}

	/**
	 * The page's subpages: their counts, the first page of them, and the
	 * link to the list when it holds more.
	 *
	 * @param array<string,mixed> $data Overview.
	 */
	private static function subpages( array $data ): void {
		self::heading( __( 'Subpages', 'kiln-hierarchy-guard' ) );
		if ( 0 === (int) $data['children_total'] ) {
			echo '<p>' . esc_html__( 'No subpages.', 'kiln-hierarchy-guard' ) . '</p>';
			return;
		}
		echo '<p>' . esc_html( self::counts_line( $data ) ) . '</p><ul class="kiln-hierarchy-guard-box__children">';
		foreach ( $data['children'] as $child ) {
			self::child( $child );
		}
		echo '</ul>';
		if ( $data['show_all'] ) {
			$all = (int) $data['descendants']['count'];
			printf(
				'<p><a href="%1$s">%2$s</a></p>',
				esc_url( (string) $data['list_url'] ),
				/* translators: %s: number of subpages in all, such as 12 or 1,000+. */
				esc_html( sprintf( _n( 'View all %s subpage in the list', 'View all %s subpages in the list', $all, 'kiln-hierarchy-guard' ), Subtree::format_count( $all, (bool) $data['descendants']['capped'] ) ) )
			);
		}
	}

	/**
	 * One subpage: its title, its status unless published, and its own subpages' count.
	 *
	 * @param array<string,mixed> $child A child from Overview.
	 */
	private static function child( array $child ): void {
		$count = (int) $child['children_count'];
		$note  = $count > 0
			/* translators: %s: number of subpages, such as 3 or 1,000+. */
			? sprintf( _n( '%s subpage', '%s subpages', $count, 'kiln-hierarchy-guard' ), Subtree::format_count( $count, (bool) $child['children_capped'] ) )
			: '';
		$state = 'publish' !== $child['status'] ? (string) $child['status_label'] : '';
		echo '<li>';
		self::link( $child );
		printf(
			'%1$s%2$s</li>',
			'' !== $state ? '<span aria-hidden="true"> — </span>' . esc_html( $state ) : '',
			'' !== $note ? '<span aria-hidden="true"> · </span>' . esc_html( $note ) : ''
		);
	}

	/**
	 * "4 direct · 12 in total".
	 *
	 * @param array<string,mixed> $data Overview.
	 * @return string
	 */
	public static function counts_line( array $data ): string {
		$direct = Subtree::format_count( (int) $data['children_total'], (bool) $data['children_capped'] );
		$all    = Subtree::format_count( (int) $data['descendants']['count'], (bool) $data['descendants']['capped'] );
		/* translators: 1: number of direct subpages, 2: number of subpages at every level. */
		return sprintf( __( '%1$s direct · %2$s in total', 'kiln-hierarchy-guard' ), $direct, $all );
	}

	/**
	 * Prints a page's name, linked to its edit screen when the user may edit
	 * it. The name is encoded as name_html() encodes it, and esc_html()
	 * leaves its entities as they are.
	 *
	 * @param array<string,mixed> $ref Post reference from Overview.
	 */
	private static function link( array $ref ): void {
		if ( null === $ref['edit_link'] ) {
			echo esc_html( Overview::name_html( (string) $ref['title'] ) );
			return;
		}
		printf( '<a href="%1$s">%2$s</a>', esc_url( (string) $ref['edit_link'] ), esc_html( Overview::name_html( (string) $ref['title'] ) ) );
	}
}
