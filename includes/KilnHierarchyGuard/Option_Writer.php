<?php
/**
 * Updates array options safely under concurrent requests.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard;

use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Updates an array option that several requests may write at the same time. The
 * new value is stored only if the row is unchanged since it was read; otherwise
 * the change is applied to a fresh read.
 */
final class Option_Writer {

	/**
	 * Maximum number of attempts per write.
	 */
	private const TRIES = 10;

	/**
	 * Applies a change to an array option and stores the result. An empty
	 * array removes the option's row.
	 *
	 * @param string   $option Option name.
	 * @param callable $change Receives the stored array, or [], and returns the array to store. May be called several times, so it must have no side effects.
	 * @return array<mixed> The stored array.
	 * @throws Write_Failed On a database error, or when every attempt fails.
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
		throw new Write_Failed( esc_html( $option ) . ' was changed by other requests on every try; nothing was written.' );
	}

	/**
	 * Returns an array option from the cache or the database. Unlike with
	 * get_option(), a failed read returns null and isn't cached.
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
	 * Reads the option's row, bypassing the object cache.
	 *
	 * @param string $option Option name.
	 * @return array{option_value:string}|null Null when there is no row.
	 * @throws Write_Failed On a database error.
	 */
	private static function read( string $option ): ?array {
		$rows = self::fetch( $option );
		if ( null === $rows ) {
			self::stop_on_error( $option );
		}
		return [] !== $rows ? [ 'option_value' => (string) $rows[0]['option_value'] ] : null;
	}

	/**
	 * Queries the option's row by name.
	 *
	 * @param string $option Option name.
	 * @return array<int,array<string,string|null>>|null Rows found, or null when the read failed.
	 */
	private static function fetch( string $option ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- get_option() can return a stale cached value and hides a failed read; stored() caches the row.
		$answered = $wpdb->query( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $option ) );
		return Database_Read::rows( $answered );
	}

	/**
	 * Writes the row only if it still has the value that was read.
	 *
	 * @param string                          $option Option name.
	 * @param array{option_value:string}|null $row    The row as read, or null when there was none.
	 * @param array<mixed>                    $value  The array to store; an empty array deletes the row.
	 * @return bool Whether the row was written; false when another request changed it first.
	 */
	private static function swap( string $option, ?array $row, array $value ): bool {
		global $wpdb;

		if ( null === $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- add_option() would overwrite a row added by another request; cache() updates the cache.
			$done = $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' ) ON DUPLICATE KEY UPDATE option_name = option_name", $option, maybe_serialize( $value ) ) );
		} elseif ( [] === $value ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- delete_option() can't delete only an unchanged row; cache() updates the cache.
			$done = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = BINARY %s", $option, $row['option_value'] ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- update_option() can't update only an unchanged row; cache() updates the cache.
			$done = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = BINARY %s", maybe_serialize( $value ), $option, $row['option_value'] ) );
		}
		if ( false === $done ) {
			self::stop_on_error( $option );
		}
		return 1 === $done;
	}

	/**
	 * Returns an error's message as plain text. The messages of the exceptions
	 * thrown in this class are HTML-escaped.
	 *
	 * @param Throwable $error The error.
	 * @return string
	 */
	public static function text( Throwable $error ): string {
		return wp_specialchars_decode( $error->getMessage(), ENT_QUOTES );
	}

	/**
	 * Reports a failed read or write under WP_DEBUG.
	 *
	 * @param string    $method Method that made the read or write.
	 * @param Throwable $error  The error.
	 */
	public static function report( string $method, Throwable $error ): void {
		wp_trigger_error( $method, self::text( $error ) );
	}

	/**
	 * Throws an exception with the last database error.
	 *
	 * @param string $option Option name.
	 * @throws Write_Failed Always.
	 */
	private static function stop_on_error( string $option ): void {
		global $wpdb;

		throw new Write_Failed( esc_html( $option . ' could not be updated: ' . (string) $wpdb->last_error ) );
	}

	/**
	 * Updates the option cache after a write. A deleted option is cached as false,
	 * so a concurrent request can't cache the old value with wp_cache_add().
	 *
	 * @param string       $option Option name.
	 * @param array<mixed> $value  The stored array; [] when the row was deleted.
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
