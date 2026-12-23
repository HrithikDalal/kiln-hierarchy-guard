<?php
/**
 * Resolves an old path to a post or URL.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Redirects;

use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Trash\Markers;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Applies the redirect rules to a single request.
 */
final class Resolver {

	/**
	 * Reads the ledger and posts.
	 *
	 * @var Live_View
	 */
	private Live_View $view;

	/**
	 * Constructor.
	 *
	 * @param Ledger $ledger Old URL records.
	 */
	public function __construct( Ledger $ledger ) {
		$this->view = new Live_View( $ledger );
	}

	/**
	 * Returns the publicly viewable post or the custom URL that an old path
	 * redirects to.
	 *
	 * @param string    $post_type Post type name.
	 * @param string    $path      Requested path.
	 * @param bool|null $temporary Set to true when restoring a page from the Trash could still undo the move.
	 * @param int|null  $code      Set to the custom status code, or 0 for the automatic one.
	 * @param string    $front     Segments that the request has in front of the path, or an empty string. If there are any, there is no redirect unless the permalink has the same ones.
	 * @return WP_Post|string|null A post, an http(s) URL, or null.
	 */
	public function resolve( string $post_type, string $path, ?bool &$temporary = null, ?int &$code = null, string $front = '' ): WP_Post|string|null {
		$temporary = false;
		$code      = 0;
		$trace     = null;
		$target    = Rules::resolve( $this->view, $post_type, Paths::normalize( $path ), $temporary, $trace, $code );
		if ( null === $target ) {
			return null;
		}
		// A custom URL belongs to the post that the record is on.
		$holder = is_string( $target ) ? (int) end( $trace )[1] : (int) $target->ID;
		// Allow a request without front segments: the URL can be older than the plugin that adds them.
		if ( '' !== $front && Server::front( $holder ) !== $front ) {
			return null;
		}
		if ( is_string( $target ) ) {
			return $target;
		}

		// Restoring the page moves the target or its ancestor back.
		$temporary = $temporary || [] !== Markers::moved_among( array_merge( [ (int) $target->ID ], get_post_ancestors( $target ) ) );
		return $target;
	}
}
