<?php
/**
 * CSV downloads of redirects.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Admin;

use KilnHierarchyGuard\Export\Csv;
use KilnHierarchyGuard\Read_Failed;
use KilnHierarchyGuard\Redirects\All_Pairs;
use KilnHierarchyGuard\Redirects\Pairs;
use KilnHierarchyGuard\REST\Changes_Controller;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends redirects as a CSV file through admin-post.php: those of the current
 * user's latest change, or all of them.
 */
final class Csv_Download {

	/**
	 * Names of the admin-post actions and their nonces: the redirects of a change,
	 * and all redirects.
	 */
	public const ACTION     = 'kiln_hierarchy_guard_csv';
	public const ACTION_ALL = 'kiln_hierarchy_guard_csv_all';

	/**
	 * Settings error code of the notice about a file that wasn't sent.
	 */
	private const NOTICE = 'kiln_hierarchy_guard_csv';

	/**
	 * REST controller that provides the changes.
	 *
	 * @var Changes_Controller
	 */
	private Changes_Controller $changes;

	/**
	 * Builds the redirect list.
	 *
	 * @var Pairs
	 */
	private Pairs $pairs;

	/**
	 * Constructor.
	 *
	 * @param Changes_Controller $changes REST controller that provides the changes.
	 * @param Pairs              $pairs   Builds the redirect list.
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
		add_action( 'admin_post_kiln_hierarchy_guard_csv_all', [ self::class, 'send_all' ] );
	}

	/**
	 * Returns the download URL for a change, including the nonce.
	 *
	 * @param string $change_id Change ID.
	 * @param string $layout    One of the Csv::LAYOUTS names.
	 * @return string Unescaped URL.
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
	 * Returns the download URL for all redirects, including the nonce.
	 *
	 * @param string $layout One of the Csv::LAYOUTS names.
	 * @return string Unescaped URL.
	 */
	public static function all_url( string $layout ): string {
		return add_query_arg(
			[
				'action'   => self::ACTION_ALL,
				'format'   => $layout,
				'_wpnonce' => wp_create_nonce( self::ACTION_ALL ),
			],
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Returns the requested layout.
	 *
	 * @param string $format Name from the URL.
	 * @return string One of the Csv::LAYOUTS names.
	 */
	private static function layout( string $format ): string {
		return isset( Csv::LAYOUTS[ $format ] ) ? $format : Csv::GENERIC;
	}

	/**
	 * Sends the CSV file of a change.
	 */
	public function send(): void {
		check_admin_referer( self::ACTION );
		if ( ! $this->changes->can_read() ) {
			wp_die( esc_html__( 'These redirects are no longer available.', 'kiln-hierarchy-guard' ), 403 );
		}
		$change = isset( $_GET['change'] ) ? sanitize_text_field( wp_unslash( $_GET['change'] ) ) : '';
		$format = isset( $_GET['format'] ) ? sanitize_key( wp_unslash( $_GET['format'] ) ) : '';
		$layout = self::layout( $format );

		$collected = $this->changes->collected( $change );
		if ( $collected instanceof WP_Error ) {
			$why = $collected->get_error_message();
			wp_die( esc_html( '' !== $why ? $why : __( 'The redirects couldn’t be loaded.', 'kiln-hierarchy-guard' ) ), (int) $collected->get_error_data()['status'] );
		}

		self::send_headers( $layout );
		$output = fopen( 'php://output', 'w' );
		foreach ( Csv::rows( $layout, $this->pairs->all( $collected ) ) as $row ) {
			fputcsv( $output, $row, ',', '"', '' );
		}
		exit;
	}

	/**
	 * Sends the CSV file of all redirects once it is complete. If it is empty or
	 * couldn't be built, redirects to the Redirects tab with a notice instead.
	 */
	public static function send_all(): void {
		check_admin_referer( self::ACTION_ALL );
		if ( ! current_user_can( Settings_Page::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to download redirects.', 'kiln-hierarchy-guard' ), 403 );
		}
		$format = isset( $_GET['format'] ) ? sanitize_key( wp_unslash( $_GET['format'] ) ) : '';
		$layout = self::layout( $format );
		wp_raise_memory_limit( 'admin' );
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 );
		}

		try {
			$file = self::all( $layout );
		} catch ( Read_Failed ) {
			self::leave( __( 'The redirects couldn’t be loaded.', 'kiln-hierarchy-guard' ), 'error' );
		}
		if ( null === $file ) {
			self::leave( __( 'None of these redirects is needed or possible right now.', 'kiln-hierarchy-guard' ) . ' ' . __( 'There’s nothing to download.', 'kiln-hierarchy-guard' ), 'info' );
		}
		self::send_headers( $layout );
		fpassthru( $file );
		exit;
	}

	/**
	 * Redirects to the Redirects tab with a notice.
	 *
	 * @param string $message Message as plain text.
	 * @param string $type    Notice type.
	 * @return never
	 */
	private static function leave( string $message, string $type ): void {
		wp_safe_redirect( Redirect_Edit::notice( esc_html( $message ), $type, self::NOTICE ) );
		exit;
	}

	/**
	 * Returns the CSV file of all redirects.
	 *
	 * @param string $layout One of the Csv::LAYOUTS names.
	 * @return resource|null Stream at its start, or null when there are no redirects.
	 * @throws Read_Failed When a query or a write failed.
	 */
	public static function all( string $layout ) {
		// Keeps small files in memory and larger ones in a temporary file.
		$file  = fopen( 'php://temp', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- A PHP stream without a path.
		$empty = true;
		foreach ( ( new All_Pairs() )->batches() as $pairs ) {
			// The first row is the header.
			foreach ( array_slice( Csv::rows( $layout, $pairs ), $empty ? 0 : 1 ) as $row ) {
				if ( false === fputcsv( $file, $row, ',', '"', '' ) ) {
					throw new Read_Failed( 'The CSV file could not be written.' );
				}
			}
			$empty = false;
		}
		if ( $empty ) {
			return null;
		}
		rewind( $file );
		return $file;
	}

	/**
	 * Sends the headers of a CSV file.
	 *
	 * @param string $layout One of the Csv::LAYOUTS names.
	 */
	private static function send_headers( string $layout ): void {
		nocache_headers();
		send_nosniff_header();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . Csv::filename( $layout ) . '"' );
	}
}
