<?php
/**
 * Stub of Yoast SEO's service container.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use RuntimeException;
use Yoast\WP\SEO\Integrations\Watchers\Indexable_Post_Watcher;

/**
 * Returns the stub of the post watcher.
 */
final class Yoast_Container {

	/**
	 * Watcher stub.
	 *
	 * @var Indexable_Post_Watcher
	 */
	private Indexable_Post_Watcher $watcher;

	/**
	 * Whether get() throws an exception.
	 *
	 * @var bool
	 */
	public bool $unreachable = false;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->watcher = new Indexable_Post_Watcher();
	}

	/**
	 * Returns the watcher stub.
	 *
	 * @param string $name Class name.
	 * @return Indexable_Post_Watcher
	 * @throws RuntimeException When the class is unknown or $unreachable is true.
	 */
	public function get( string $name ): Indexable_Post_Watcher {
		if ( $this->unreachable ) {
			throw new RuntimeException( 'The container is not ready.' );
		}
		if ( Indexable_Post_Watcher::class !== $name ) {
			throw new RuntimeException( 'No such service.' );
		}
		return $this->watcher;
	}
}
