<?php
/**
 * Keeps other plugins from copying the plugin's post meta.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard;

use KilnHierarchyGuard\Trash\Markers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Blocks changes to the plugin's post meta made by other code, such as plugins
 * that duplicate posts with all their meta. A copied entry would redirect an
 * old URL to the copy. Rows added by a WordPress import are allowed.
 */
final class Meta_Guard {

	public const PREFIX = '_kiln_hierarchy_guard_';

	/**
	 * Nesting depth of writing() calls.
	 *
	 * @var int
	 */
	private static int $writing = 0;

	/**
	 * Hooks into core and Yoast Duplicate Post.
	 */
	public function register(): void {
		add_filter( 'add_post_metadata', [ $this, 'refuse_copies' ], 10, 3 );
		add_action( 'added_post_meta', [ $this, 'imported' ], 10, 3 );
		add_filter( 'update_post_metadata', [ $this, 'refuse_changes' ], 10, 3 );
		add_filter( 'delete_post_metadata', [ $this, 'refuse_changes' ], 10, 3 );
		add_filter( 'duplicate_post_excludelist_filter', [ $this, 'exclude_from_duplicates' ] );
	}

	/**
	 * Runs one of the plugin's own meta writes.
	 *
	 * @param callable $write The write.
	 * @return mixed What the write returns.
	 */
	public static function writing( callable $write ) {
		++self::$writing;
		try {
			return $write();
		} finally {
			--self::$writing;
		}
	}

	/**
	 * Blocks adding one of the plugin's meta keys from outside the plugin.
	 *
	 * @param mixed $check     Null to let the write go ahead, or an earlier callback's answer.
	 * @param mixed $object_id Post ID.
	 * @param mixed $meta_key  Meta key.
	 * @return mixed False to refuse the row, else $check.
	 */
	public function refuse_copies( $check, $object_id, $meta_key ) {
		return $this->check( $check, (string) $meta_key, defined( 'WP_IMPORTING' ) && WP_IMPORTING );
	}

	/**
	 * Returns the result for refuse_copies().
	 *
	 * @param mixed  $check     Null to let the write go ahead, or an earlier callback's answer.
	 * @param string $key       Meta key.
	 * @param bool   $importing Whether a WordPress import is running.
	 * @return mixed False to refuse the row, else $check.
	 */
	public function check( $check, string $key, bool $importing ) {
		if ( ! str_starts_with( $key, self::PREFIX ) ) {
			return $check;
		}
		if ( ! self::allowed( $key, self::$writing > 0, $importing ) ) {
			return false;
		}
		return $check;
	}

	/**
	 * Passes an added meta row to note_import().
	 *
	 * @param mixed $meta_id   Meta ID.
	 * @param mixed $object_id Post ID.
	 * @param mixed $meta_key  Meta key.
	 */
	public function imported( $meta_id, $object_id, $meta_key ): void {
		$this->note_import( (string) $meta_key, defined( 'WP_IMPORTING' ) && WP_IMPORTING );
	}

	/**
	 * Clears cached lookups and schedules a rebuild of the newest-records list when
	 * an import adds a ledger entry.
	 *
	 * @param string $key       Meta key of the row just added.
	 * @param bool   $importing Whether a WordPress import is running.
	 */
	public function note_import( string $key, bool $importing ): void {
		if ( $importing && 0 === self::$writing && str_starts_with( $key, Ledger::KEY_PREFIX ) ) {
			wp_cache_set_last_changed( Ledger::CACHE_GROUP );
			Recent_Records::rebuild_soon();
		}
	}

	/**
	 * Blocks updating or deleting one of the plugin's meta keys from outside the
	 * plugin. Permanently deleting a post isn't affected, because core deletes its
	 * meta by meta ID.
	 *
	 * @param mixed $check     Null to let the write go ahead, or an earlier callback's answer.
	 * @param mixed $object_id Post ID.
	 * @param mixed $meta_key  Meta key.
	 * @return mixed False to refuse the write, else $check.
	 */
	public function refuse_changes( $check, $object_id, $meta_key ) {
		return str_starts_with( (string) $meta_key, self::PREFIX ) && 0 === self::$writing ? false : $check;
	}

	/**
	 * Checks whether a key belongs to a marker or a former path. The plugin inserts
	 * these rows directly, not through the meta API.
	 *
	 * @param string $key Meta key.
	 * @return bool
	 */
	public static function is_inserted_directly( string $key ): bool {
		foreach ( [ Markers::UNRECORDED, Markers::MOVED_PREFIX, Markers::TRASHED_PREFIX, Former_Paths::PREFIX, Former_Paths::BELOW ] as $prefix ) {
			if ( str_starts_with( $key, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Checks whether one of the plugin's keys may be added through the meta API.
	 *
	 * @param string $key       Meta key.
	 * @param bool   $writing   Whether the plugin is writing it.
	 * @param bool   $importing Whether a WordPress import is running.
	 * @return bool
	 */
	public static function allowed( string $key, bool $writing, bool $importing ): bool {
		return ( $writing || $importing ) && ! self::is_inserted_directly( $key );
	}

	/**
	 * Excludes the plugin's keys from Yoast Duplicate Post's New Draft and Clone
	 * copies. Rewrite & Republish skips this filter; refuse_copies() blocks its
	 * rows.
	 *
	 * @param mixed $excluded Meta keys the duplicate leaves out.
	 * @return string[]
	 */
	public function exclude_from_duplicates( $excluded ): array {
		$excluded   = is_array( $excluded ) ? $excluded : [];
		$excluded[] = self::PREFIX . '*';
		return $excluded;
	}
}
