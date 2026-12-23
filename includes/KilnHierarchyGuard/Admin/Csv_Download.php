<?php
/**
 * The CSV download of a change's redirects.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Admin;

use KilnHierarchyGuard\Export\Csv;
use KilnHierarchyGuard\Redirects\Pairs;
use KilnHierarchyGuard\REST\Changes_Controller;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends the redirects of the current user's latest change as a CSV file,
 * through admin-post.php: the link in the URLs notice and the button in the
 * redirects modal both lead here.
 */
final class Csv_Download {

	/**
	 * The admin-post action, which its nonce is made for too.
	 */
	public const ACTION = 'kiln_hierarchy_guard_csv';

	/**
	 * The changes, and who may read them.
	 *
	 * @var Changes_Controller
	 */
	private Changes_Controller $changes;

	/**
	 * Pairs.
	 *
	 * @var Pairs
	 */
	private Pairs $pairs;

	/**
	 * Constructor.
	 *
	 * @param Changes_Controller $changes The changes, and who may read them.
	 * @param Pairs              $pairs   Pairs.
	 */
	public function __construct( Changes_Controller $changes, Pairs $pairs ) {
		$this->changes = $changes;
		$this->pairs   = $pairs;
	}

	/**
	 * Hooks into core.
	 */
	public function register(): void {
		add_action( 'admin_post_kiln_hierarchy_guard_csv', [ $this, 'send' ] );
	}

	/**
	 * The download URL for a change's redirects, with its nonce.
	 *
	 * @param string $change_id Change ID.
	 * @param string $layout    One of the Csv::LAYOUTS names.
	 * @return string Not escaped.
	 */
	public static function url( string $change_id, string $layout ): string {
		return add_query_arg(
			[
				'action'   => self::ACTION,
				'change'   => rawurlencode( $change_id ),
				'format'   => $layout,
				'_wpnonce' => wp_create_nonce( self::ACTION ),
			],
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Sends the file.
	 */
	public function send(): void {
		check_admin_referer( self::ACTION );
		if ( ! $this->changes->can_read() ) {
			wp_die( esc_html__( 'These redirects are no longer available.', 'kiln-hierarchy-guard' ), 403 );
		}
		$change = isset( $_GET['change'] ) ? sanitize_text_field( wp_unslash( $_GET['change'] ) ) : '';
		$format = isset( $_GET['format'] ) ? sanitize_key( wp_unslash( $_GET['format'] ) ) : '';
		$layout = isset( Csv::LAYOUTS[ $format ] ) ? $format : Csv::GENERIC;

		$collected = $this->changes->collected( $change );
		if ( $collected instanceof WP_Error ) {
			$why = $collected->get_error_message();
			wp_die( esc_html( '' !== $why ? $why : __( 'The redirects couldn’t be loaded.', 'kiln-hierarchy-guard' ) ), (int) $collected->get_error_data()['status'] );
		}

		nocache_headers();
		send_nosniff_header();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . Csv::filename( $layout ) . '"' );
		$output = fopen( 'php://output', 'w' );
		foreach ( Csv::rows( $layout, $this->pairs->all( $collected ) ) as $row ) {
			fputcsv( $output, $row, ',', '"', '' ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fputcsv -- Writes to the response, not to a file.
		}
		exit;
	}
}
