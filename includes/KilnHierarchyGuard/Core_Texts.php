<?php
/**
 * Texts of core's list rows, in WordPress's own translation.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard;

use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.WP.I18n.TextDomainMismatch -- WordPress translates these texts.

/**
 * Returns texts that core prints in the rows of a list, as plain text.
 *
 * @since 1.2.0
 */
final class Core_Texts {

	/**
	 * Loads WordPress's translation of the admin screens, which REST requests
	 * don't load.
	 */
	public static function load(): void {
		if ( ! is_admin() ) {
			$locale = determine_locale();
			load_textdomain( 'default', WP_LANG_DIR . "/admin-{$locale}.mo", $locale );
		}
	}

	/**
	 * Returns the texts that are the same in every row. "%s" stands for a title or
	 * a name.
	 *
	 * @return array<string,string>
	 */
	public static function row(): array {
		return array_map(
			[ self::class, 'decode' ],
			[
				'edit_text'   => __( 'Edit', 'default' ),
				/* translators: %s: Post title. */
				'edit_label'  => __( 'Edit &#8220;%s&#8221;', 'default' ),
				'trash_text'  => _x( 'Trash', 'verb', 'default' ),
				/* translators: %s: Post title. */
				'trash_label' => __( 'Move &#8220;%s&#8221; to the Trash', 'default' ),
				'view_text'   => __( 'View', 'default' ),
				/* translators: %s: Post title. */
				'view_label'  => __( 'View &#8220;%s&#8221;', 'default' ),
				'details'     => __( 'Show more details', 'default' ),
				'no_author'   => __( '(no author)', 'default' ),
				'no_title'    => __( 'no title', 'default' ),
				/* translators: %s: Parent post title. */
				'child_of'    => __( 'Child of %s', 'default' ),
				/* translators: %s: User's display name. */
				'locked'      => __( '%s is currently editing', 'default' ),
			]
		);
	}

	/**
	 * Returns the title of a post without a title.
	 *
	 * @return string
	 */
	public static function untitled(): string {
		return self::decode( __( '(no title)', 'default' ) );
	}

	/**
	 * Returns the screen reader texts of the Comments column.
	 *
	 * @param int $approved Number of approved comments.
	 * @param int $pending  Number of pending comments.
	 * @return array{approved_text:string,pending_text:string}
	 */
	public static function comments( int $approved, int $pending ): array {
		$none = __( 'No comments', 'default' );
		if ( 0 === $approved ) {
			$approved_text = 0 === $pending ? $none : __( 'No approved comments', 'default' );
		} else {
			$approved_text = 0 === $pending
				/* translators: %s: Number of comments. */
				? _n( '%s comment', '%s comments', $approved, 'default' )
				/* translators: %s: Number of comments. */
				: _n( '%s approved comment', '%s approved comments', $approved, 'default' );
		}
		if ( 0 === $pending ) {
			$pending_text = 0 === $approved ? $none : __( 'No pending comments', 'default' );
		} else {
			/* translators: %s: Number of comments. */
			$pending_text = _n( '%s pending comment', '%s pending comments', $pending, 'default' );
		}
		return [
			'approved_text' => self::decode( sprintf( $approved_text, number_format_i18n( $approved ) ) ),
			'pending_text'  => self::decode( sprintf( $pending_text, number_format_i18n( $pending ) ) ),
		];
	}

	/**
	 * Returns the label and date shown in core's Date column.
	 *
	 * @param WP_Post $post Post.
	 * @return array{label:string,date:string,missed:bool}
	 */
	public static function date( WP_Post $post ): array {
		if ( '0000-00-00 00:00:00' === $post->post_date ) {
			$date = __( 'Unpublished', 'default' );
			$late = false;
		} else {
			$date = sprintf(
				/* translators: 1: post date, 2: post time. */
				__( '%1$s at %2$s', 'default' ),
				/* translators: Post date format. See https://www.php.net/manual/datetime.format.php */
				get_the_time( __( 'Y/m/d', 'default' ), $post ),
				/* translators: Post time format. See https://www.php.net/manual/datetime.format.php */
				get_the_time( __( 'g:i a', 'default' ), $post )
			);
			$late = time() > (int) get_post_timestamp( $post );
		}

		$missed = 'future' === $post->post_status && $late;
		if ( 'publish' === $post->post_status ) {
			$label = __( 'Published', 'default' );
		} elseif ( 'future' === $post->post_status ) {
			$label = $missed ? __( 'Missed schedule', 'default' ) : __( 'Scheduled', 'default' );
		} else {
			$label = __( 'Last Modified', 'default' );
		}

		return [
			'label'  => self::decode( $label ),
			'date'   => self::decode( $date ),
			'missed' => $missed,
		];
	}

	/**
	 * Decodes the HTML entities of a text.
	 *
	 * @param string $text Text with entities.
	 * @return string
	 */
	private static function decode( string $text ): string {
		return html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
	}
}
