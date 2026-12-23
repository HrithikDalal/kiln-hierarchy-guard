<?php
/**
 * Writes an array option from the row as stored.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard;

use RuntimeException;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Applies a change to an option other requests may write at the same time.
 * The change is applied to the row as the database holds it, and stored
 * only if the row still holds that value: when another request wrote it
 * meanwhile, the row is read again and the change applied again to what it
 * wrote. So no request's write is lost, or undone by a later write from an
 * older copy. A database error stops the write at once. Once written, the
 * cache holds the new value, as update_option() leaves it, so a request
 * that read the row before the write can't cache the old one after it.
 */
final class Option_Writer {

	/**
	 * Most times a change is applied before the write gives up: each try that
	 * fails means another request's write landed in between.
	 */
	private const TRIES = 10;

	/**
	 * Applies a change to an array option and stores the result. An empty
	 * array removes the option's row.
	 *
	 * @param string   $option Option name.
	 * @param callable $change Takes the array as stored, [] for none, and returns the array to store. It can be called more than once, each time with a fresh read, so it only computes.
	 * @return array<mixed> What is stored now.
	 * @throws RuntimeException On a database error, or when other requests changed the row before every try.
	 */
	public static function apply( string $option, callable $change ): array {
		for ( $try = 0; $try < self::TRIES; $try++ ) {
			$row = self::read( $option );
			$old = null === $row ? [] : maybe_unserialize( $row['option_value'] );
			$old = is_array( $old ) ? $old : [];
			$new = $change( $old );
			if ( $new === $old ) {
				return $old;
			}
			if ( self::swap( $option, $row, $new ) ) {
				self::cache( $option, $new );
				return $new;
			}
		}
		throw new RuntimeException( esc_html( $option ) . ' was changed by other requests on every try; nothing was written.' );
	}

	/**
	 * The array an option of these holds, as get_option() reads it: from
	 * the cache, else from its row, which is then cached as get_option()
	 * caches it: a row with wp_cache_add(), so a writer's newer entry stays,
	 * and no row in the list of options with none. A read that failed
	 * caches nothing, where get_option() would list the option as having no
	 * row until it is next written.
	 *
	 * @param string $option Option name.
	 * @return array<mixed>|null [] when there is no row; null when the read failed.
	 */
	public static function stored( string $option ): ?array {
		$missing = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $missing ) && isset( $missing[ $option ] ) ) {
			return [];
		}
		$cached = wp_cache_get( $option, 'options' );
		if ( false === $cached ) {
			$rows = self::fetch( $option );
			if ( null === $rows ) {
				return null;
			}
			if ( [] === $rows ) {
				$missing            = is_array( $missing ) ? $missing : [];
				$missing[ $option ] = true;
				wp_cache_set( 'notoptions', $missing, 'options' );
				return [];
			}
			$cached = (string) $rows[0]['option_value'];
			wp_cache_add( $option, $cached, 'options' );
		}
		$value = maybe_unserialize( $cached );
		return is_array( $value ) ? $value : [];
	}

	/**
	 * The option's row as the database holds it, past this request's cache.
	 *
	 * @param string $option Option name.
	 * @return array{option_value:string}|null Null when there is no row.
	 * @throws RuntimeException On a database error.
	 */
	private static function read( string $option ): ?array {
		$rows = self::fetch( $option );
		if ( null === $rows ) {
			self::stop_on_error( $option );
		}
		return [] !== $rows ? [ 'option_value' => (string) $rows[0]['option_value'] ] : null;
	}

	/**
	 * One read of an option's row on its primary key, through
	 * Database_Read::rows(), the one rule for a read that failed: before a
	 * write, or on a cache miss, cached by stored().
	 *
	 * @param string $option Option name.
	 * @return array<int,array<string,string|null>>|null Its row, none when there is none; null when the read failed.
	 */
	private static function fetch( string $option ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_option() may answer from an outdated cache, and hides a failed read; stored() caches the row.
		$answered = $wpdb->query( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $option ) );
		return Database_Read::rows( $answered );
	}

	/**
	 * Writes the row if it still holds what was read, byte for byte: adds it
	 * when there was none, removes it for an empty array.
	 *
	 * @param string                          $option Option name.
	 * @param array{option_value:string}|null $row    The row as read, null for none.
	 * @param array<mixed>                    $value  The array to store.
	 * @return bool Whether the row was written; false when another request changed it first.
	 */
	private static function swap( string $option, ?array $row, array $value ): bool {
		global $wpdb;

		if ( null === $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- add_option() would overwrite a row another request added first; the cache is set after.
			$done = $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' ) ON DUPLICATE KEY UPDATE option_name = option_name", $option, maybe_serialize( $value ) ) );
		} elseif ( [] === $value ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- delete_option() can't check that the row is still as it was read; the cache is set after.
			$done = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = BINARY %s", $option, $row['option_value'] ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- update_option() can't check that the row is still as it was read; the cache is set after.
			$done = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = BINARY %s", maybe_serialize( $value ), $option, $row['option_value'] ) );
		}
		if ( false === $done ) {
			self::stop_on_error( $option );
		}
		return 1 === $done;
	}

	/**
	 * An error's message as text, for a terminal or a log: a failed write's
	 * message is escaped where it is thrown (stop_on_error()).
	 *
	 * @param Throwable $error The error.
	 * @return string
	 */
	public static function text( Throwable $error ): string {
		return wp_specialchars_decode( $error->getMessage(), ENT_QUOTES );
	}

	/**
	 * Stops the write of a query that failed, as its caller found by what
	 * $wpdb->query() answered (Database_Read::rows()), with the database's
	 * error when it gave one.
	 *
	 * @param string $option Option name.
	 * @throws RuntimeException Always.
	 */
	private static function stop_on_error( string $option ): void {
		global $wpdb;

		throw new RuntimeException( esc_html( $option . ' could not be written: ' . (string) $wpdb->last_error ) );
	}

	/**
	 * Leaves the new value in the cache as update_option() leaves it for an
	 * option that isn't autoloaded, as no option written here is: in the
	 * option's own entry. Once the row is gone, the option is listed as
	 * having no row, as get_option() lists one it finds no row for, and its
	 * own entry holds false, which get_option() reads as no value. A request
	 * that read the row before the write then can't cache the old value
	 * after it: its wp_cache_add() finds the entry taken. Older cores read
	 * the option's own entry before that list, and the list can be evicted,
	 * so an entry left empty would take the old value and serve it.
	 *
	 * @param string       $option Option name.
	 * @param array<mixed> $value  What is stored now; [] when the row is gone.
	 */
	private static function cache( string $option, array $value ): void {
		wp_cache_set( $option, [] !== $value ? maybe_serialize( $value ) : false, 'options' );

		$missing = wp_cache_get( 'notoptions', 'options' );
		$missing = is_array( $missing ) ? $missing : [];
		unset( $missing[ $option ] );
		if ( [] === $value ) {
			$missing[ $option ] = true;
		}
		wp_cache_set( 'notoptions', $missing, 'options' );
	}
}
