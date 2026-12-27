<?php
/**
 * Edit form and actions of the Redirects tab.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Admin;

use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Redirects\Overrides;
use KilnHierarchyGuard\Redirects\Records;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Subpage_Urls;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Displays the edit form for a recorded redirect, and handles saving, deleting
 * and bulk deleting. Each action checks its nonce and the
 * Settings_Page::CAPABILITY capability. Saving and deleting then redirect to
 * the list; a rejected save displays the form again.
 */
final class Redirect_Edit {

	public const ACTION_EDIT        = 'edit';
	public const ACTION_SAVE        = 'save';
	public const ACTION_DELETE      = 'delete';
	public const ACTION_BULK_DELETE = 'bulk_delete';

	public const NONCE_EDIT   = 'kiln_hierarchy_guard_edit_';
	public const NONCE_SAVE   = 'kiln_hierarchy_guard_save_';
	public const NONCE_DELETE = 'kiln_hierarchy_guard_delete_';
	public const NONCE_BULK   = 'bulk-kiln_hierarchy_guard_redirects';

	/**
	 * Settings error codes. Core uses them in the notices' element IDs, so they
	 * must differ.
	 */
	private const NOTICE_DONE        = 'kiln_hierarchy_guard_redirects';
	private const NOTICE_NOT_DELETED = 'kiln_hierarchy_guard_not_deleted';

	/**
	 * Redirect records.
	 *
	 * @var Records
	 */
	private Records $records;

	/**
	 * ID of the record being edited, or null.
	 *
	 * @var string|null
	 */
	private ?string $editing = null;

	/**
	 * Data of a rejected save, used to display the form again.
	 *
	 * @var array{id:string,url:string,code:int|null,message:string,invalid:bool}|null
	 */
	private ?array $refused = null;

	/**
	 * Constructor.
	 *
	 * @param Records $records Redirect records.
	 */
	public function __construct( Records $records ) {
		$this->records = $records;
	}

	/**
	 * Returns the URL of a record's edit form.
	 *
	 * @param string                    $id      Record ID.
	 * @param array<string,string>|null $listing List arguments from Redirects_Table::list_args(); null for the current request's.
	 * @return string
	 */
	public static function edit_url( string $id, ?array $listing = null ): string {
		return self::action_url( self::ACTION_EDIT, $id, $listing, self::NONCE_EDIT );
	}

	/**
	 * Returns the URL that deletes a record.
	 *
	 * @param string                    $id      Record ID.
	 * @param array<string,string>|null $listing List arguments from Redirects_Table::list_args(); null for the current request's.
	 * @return string
	 */
	public static function delete_url( string $id, ?array $listing = null ): string {
		return self::action_url( self::ACTION_DELETE, $id, $listing, self::NONCE_DELETE );
	}

	/**
	 * Returns the URL of an action on a record, with a nonce and the list's
	 * arguments.
	 *
	 * @param string                    $action  ACTION_EDIT or ACTION_DELETE.
	 * @param string                    $id      Record ID.
	 * @param array<string,string>|null $listing List arguments; null for the current request's.
	 * @param string                    $nonce   Prefix of the nonce action.
	 * @return string
	 */
	private static function action_url( string $action, string $id, ?array $listing, string $nonce ): string {
		$args = [
			Contract::CORE_BULK_ACTION => $action,
			Contract::PARAM_REDIRECT   => $id,
		];
		return wp_nonce_url( add_query_arg( $args + ( $listing ?? Redirects_Table::list_args() ), Settings_Page::url( Settings_Page::SLUG_REDIRECTS ) ), $nonce . $id );
	}

	/**
	 * Returns the confirmation text for deleting one record.
	 *
	 * @param string $old The record's old URL.
	 * @return string
	 */
	public static function confirm_one( string $old ): string {
		/* translators: %s: an old URL, such as /about/team/. */
		$question = sprintf( __( 'Delete the redirect from %s?', 'kiln-hierarchy-guard' ), $old );
		return $question . ' ' . __( 'This can’t be undone.', 'kiln-hierarchy-guard' );
	}

	/**
	 * Handles the requested action before the page is printed.
	 *
	 * @return string|null URL to redirect to, or null to display the page.
	 */
	public function handle(): ?string {
		$table  = new Redirects_Table( $this->records );
		$action = $table->current_action();
		// Remove the columns filter so that this table doesn't add a Screen Options tab.
		remove_filter( 'manage_' . $table->screen->id . '_columns', [ $table, 'get_columns' ], 0 );
		return match ( $action ) {
			self::ACTION_EDIT        => $this->open(),
			self::ACTION_SAVE        => $this->save(),
			self::ACTION_DELETE      => $this->delete_one(),
			self::ACTION_BULK_DELETE => $this->delete_selected(),
			default                  => $this->clean_address(),
		};
	}

	/**
	 * Opens the edit form. An expired nonce redirects to the list.
	 *
	 * @return string|null URL to redirect to, or null to display the form.
	 */
	private function open(): ?string {
		$id    = isset( $_GET['redirect'] ) ? sanitize_text_field( wp_unslash( $_GET['redirect'] ) ) : '';
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_EDIT . $id ) ) {
			return self::tab_url( false );
		}
		if ( ! current_user_can( Settings_Page::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change redirects.', 'kiln-hierarchy-guard' ), 403 );
		}
		if ( null === $this->records->find( $id ) ) {
			return $this->gone();
		}
		$this->editing = $id;
		return null;
	}

	/**
	 * Removes the list form's nonce and referer from the URL after a search or
	 * filter.
	 *
	 * @return string|null URL to redirect to, or null to display the page.
	 */
	private function clean_address(): ?string {
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		return wp_verify_nonce( $nonce, self::NONCE_BULK ) ? self::tab_url( false ) : null;
	}

	/**
	 * Prints the edit form when a record is being edited or a save was rejected.
	 *
	 * @return bool Whether the form was printed.
	 */
	public function render(): bool {
		$shown = $this->shown();
		if ( null === $shown ) {
			return false;
		}
		[ $record, $url, $code ] = $shown;
		$old                     = (string) $record['old'];

		echo '<h2>' . esc_html__( 'Edit redirect', 'kiln-hierarchy-guard' ) . '</h2>';
		printf( '<form method="post" action="%s">', esc_url( Settings_Page::url( Settings_Page::SLUG_REDIRECTS ) ) );
		printf( '<input type="hidden" name="%1$s" value="%2$s">', esc_attr( Contract::CORE_BULK_ACTION ), esc_attr( self::ACTION_SAVE ) );
		printf( '<input type="hidden" name="%1$s" value="%2$s">', esc_attr( Contract::PARAM_REDIRECT ), esc_attr( (string) $record['id'] ) );
		// Keep the list's search, filter and page after saving.
		foreach ( Redirects_Table::list_args() as $key => $value ) {
			printf( '<input type="hidden" name="%1$s" value="%2$s">', esc_attr( $key ), esc_attr( rawurldecode( $value ) ) );
		}
		wp_nonce_field( self::NONCE_SAVE . $record['id'] );
		echo '<table class="form-table" role="presentation"><tbody>';
		printf( '<tr><th scope="row">%s</th><td>', esc_html__( 'Old URL', 'kiln-hierarchy-guard' ) );
		Redirects_Table::print_old_label( $record );
		echo '</td></tr>';
		$this->target_row( $record, $url );
		echo '<tr><th scope="row">' . esc_html_x( 'Code', 'redirect code', 'kiln-hierarchy-guard' ) . '</th><td><fieldset><legend class="screen-reader-text"><span>' . esc_html_x( 'Code', 'redirect code', 'kiln-hierarchy-guard' ) . '</span></legend>';
		foreach ( Overrides::CODES as $choice ) {
			self::code_choice( $choice, $code );
		}
		echo '</fieldset></td></tr>';
		echo '</tbody></table>';
		echo '<p class="submit">';
		submit_button( __( 'Save', 'kiln-hierarchy-guard' ), 'primary', 'submit', false );
		printf( ' <a class="button" href="%1$s">%2$s</a>', esc_url( add_query_arg( Redirects_Table::list_args(), Settings_Page::url( Settings_Page::SLUG_REDIRECTS ) ) ), esc_html__( 'Cancel', 'kiln-hierarchy-guard' ) );
		printf( ' <span id="delete-link"><a class="delete" href="%s"', esc_url( self::delete_url( (string) $record['id'] ) ) );
		Contract::print_attributes( [ Contract::DATA_CONFIRM => self::confirm_one( $old ) ] );
		printf( '>%s</a></span>', esc_html__( 'Delete', 'kiln-hierarchy-guard' ) );
		echo '</p>';
		echo '</form>';
		return true;
	}

	/**
	 * Returns the record, target field value and status code to display in the form.
	 *
	 * @return array{0:array<string,mixed>,1:string,2:int}|null Null when there is no form to display.
	 */
	private function shown(): ?array {
		$id     = null !== $this->refused ? $this->refused['id'] : $this->editing;
		$record = null !== $id ? $this->records->find( $id ) : null;
		if ( null === $record ) {
			return null;
		}
		$code = null !== $record['target'] ? $record['target']['code'] : Overrides::CODE_AUTOMATIC;
		return null !== $this->refused ? [ $record, $this->refused['url'], $this->refused['code'] ?? $code ] : [ $record, '', $code ];
	}

	/**
	 * Prints the "Redirect to" row with the current target, the field and its help
	 * text.
	 *
	 * @param array<string,mixed> $record Redirect record.
	 * @param string              $url    Value of the field.
	 */
	private function target_row( array $record, string $url ): void {
		$refused = null !== $this->refused;
		printf( '<tr><th scope="row"><label for="kiln-hierarchy-guard-target">%s</label></th><td><p id="kiln-hierarchy-guard-target-now">', esc_html__( 'Redirect to', 'kiln-hierarchy-guard' ) );
		self::now( $record );
		echo '</p>';
		if ( $refused ) {
			echo '<span class="screen-reader-text" id="kiln-hierarchy-guard-target-error">' . esc_html( $this->refused['message'] ) . '</span>';
		}
		printf(
			'<input type="text" class="regular-text code" id="kiln-hierarchy-guard-target" name="target" value="%1$s" dir="ltr" aria-describedby="%2$skiln-hierarchy-guard-target-now kiln-hierarchy-guard-target-description"%3$s%4$s><div id="kiln-hierarchy-guard-target-description"><p class="description">',
			// esc_attr() would leave the & of a typed &lt; as it is.
			esc_textarea( $url ),
			$refused ? 'kiln-hierarchy-guard-target-error ' : '',
			$refused && $this->refused['invalid'] ? ' aria-invalid="true"' : '',
			$refused ? ' autofocus' : ''
		);
		self::help( $record );
		echo '</p></div></td></tr>';
	}

	/**
	 * Prints a sentence describing where the redirect points.
	 *
	 * @param array<string,mixed> $record Redirect record.
	 */
	private static function now( array $record ): void {
		$page = Records::unpublished_page( $record );
		if ( null !== $page ) {
			$format = Subpage_Urls::only_these_change( $page )
				? /* translators: %s: where the redirect points now, a URL such as https://example.org/about/team/. */
				__( 'This redirect now points to %s.', 'kiln-hierarchy-guard' )
				: /* translators: %s: the title of the page the redirect points to. */
				__( 'This redirect points to %s, which isn’t published, so it isn’t served.', 'kiln-hierarchy-guard' );
			printf( esc_html( $format ), esc_html( Redirects_Table::title( $page ) ) );
			return;
		}
		if ( ! Records::is_top_level( $record ) ) {
			$url = Records::target_url( $record );
			// Decode only the page's own URL. In a custom URL, %26 and & can differ.
			$url = '' === ( $record['target']['url'] ?? '' ) ? Paths::decoded( $url ) : $url;
			/* translators: %s: where the redirect points now, a URL such as https://example.org/about/team/. */
			printf( esc_html__( 'This redirect now points to %s.', 'kiln-hierarchy-guard' ), '<code>' . esc_html( $url ) . '</code>' );
			return;
		}
		$example = trailingslashit( (string) $record['old'] ) . 'example/';
		// The same page at the top level, including the post type's prefix.
		$top = Records::old_url( (string) $record['post_type'], 'example' );
		/* translators: 1: the old URL, such as /about/; 2: a URL under it, such as /about/example/; 3: where that one leads, such as /example/. */
		printf( esc_html__( 'URLs under %1$s now go to the same page at the top level, for example %2$s to %3$s.', 'kiln-hierarchy-guard' ), '<code>' . esc_html( (string) $record['old'] ) . '</code>', '<code>' . esc_html( $example ) . '</code>', '<code>' . esc_html( $top ) . '</code>' );
	}

	/**
	 * Prints the field's help text.
	 *
	 * @param array<string,mixed> $record Redirect record.
	 */
	private static function help( array $record ): void {
		if ( Records::is_top_level( $record ) ) {
			/* translators: "them" are the URLs under the old URL, which go to the same pages at the top level. */
			echo esc_html__( 'Leave this empty to keep sending them to the same page at the top level.', 'kiln-hierarchy-guard' ) . '</p><p class="description">';
			/* translators: "them" are the URLs under the old URL. */
			echo esc_html__( 'Or enter a URL to send them somewhere else.', 'kiln-hierarchy-guard' );
		} else {
			/* translators: "it" is the redirect being edited. */
			echo esc_html__( 'Leave this empty to keep where it points now.', 'kiln-hierarchy-guard' );
		}
		echo '</p><p class="description">';
		/* translators: %s: the old URL, such as /about/team/. */
		printf( esc_html__( 'If you enter a page on this site in the same language, the redirect follows that page when it moves, and URLs under %s go to the matching URLs under that page.', 'kiln-hierarchy-guard' ), '<code>' . esc_html( (string) $record['old'] ) . '</code>' );
		echo '</p><p class="description">';
		/* translators: %s: the old URL, such as /about/team/. */
		printf( esc_html__( 'If you enter any other URL, only %s itself redirects there, and this redirect no longer covers the URLs under it.', 'kiln-hierarchy-guard' ), '<code>' . esc_html( (string) $record['old'] ) . '</code>' );
		echo '</p><p class="description">';
		/* translators: %s: an example path, /about/team/. */
		printf( esc_html__( 'You can enter a path on this site, such as %s, instead of a full URL.', 'kiln-hierarchy-guard' ), '<code>/about/team/</code>' );
	}

	/**
	 * Prints the radio button of one status code.
	 *
	 * @param int $choice One of Overrides::CODES.
	 * @param int $code   Selected code.
	 */
	private static function code_choice( int $choice, int $code ): void {
		printf(
			'<label><input type="radio" name="code" value="%1$d"%2$s %3$s> ',
			(int) $choice,
			Overrides::CODE_AUTOMATIC === $choice ? ' aria-describedby="kiln-hierarchy-guard-code-automatic-description"' : '',
			checked( $choice, $code, false )
		);
		if ( Overrides::CODE_AUTOMATIC === $choice ) {
			echo esc_html_x( 'Automatic', 'redirect code', 'kiln-hierarchy-guard' ) . '</label><p class="description" id="kiln-hierarchy-guard-code-automatic-description">' . esc_html__( 'Uses 301 (permanent), or 302 (temporary) while a restore from the Trash can still undo the move.', 'kiln-hierarchy-guard' ) . '</p>';
		} elseif ( Overrides::CODE_301 === $choice ) {
			echo esc_html__( '301 (permanent)', 'kiln-hierarchy-guard' ) . '</label><br>';
		} else {
			echo esc_html__( '302 (temporary)', 'kiln-hierarchy-guard' ) . '</label>';
		}
	}

	/**
	 * Checks whether the edit form is displayed.
	 *
	 * @return bool
	 */
	public function is_editing(): bool {
		return null !== $this->refused || null !== $this->editing;
	}

	/**
	 * Saves the edit form.
	 *
	 * @return string|null URL to redirect to, or null to display the form again.
	 */
	private function save(): ?string {
		$id = isset( $_POST['redirect'] ) ? sanitize_text_field( wp_unslash( $_POST['redirect'] ) ) : '';
		check_admin_referer( self::NONCE_SAVE . $id );
		if ( ! current_user_can( Settings_Page::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change redirects.', 'kiln-hierarchy-guard' ), 403 );
		}
		$url = isset( $_POST['target'] ) && is_string( $_POST['target'] ) ? sanitize_url( wp_unslash( $_POST['target'] ), [ 'http', 'https' ] ) : '';
		// The same field as text, to compare with the URL and to display again.
		$typed  = isset( $_POST['target'] ) && is_string( $_POST['target'] ) ? wp_strip_all_tags( wp_unslash( $_POST['target'] ) ) : '';
		$refuse = self::differs( $typed, $url ) || ( '' === $url && '' !== $typed );
		// Null, for a missing or invalid code, keeps the record's current code.
		$code = isset( $_POST['code'] ) ? Overrides::code( sanitize_text_field( wp_unslash( $_POST['code'] ) ) ) : null;

		return $this->saved( $this->records->save( $id, $refuse ? '' : sanitize_url( $typed, [ 'http', 'https' ] ), $code, $refuse ? $typed : null ), $id, $typed, $code );
	}

	/**
	 * Checks whether sanitize_url() changed the meaning of a target. It returns an
	 * empty string for other schemes, adds http:// to plain text, and removes
	 * characters that aren't allowed in a URL. The case of the scheme, encoded
	 * spaces and brackets, and whitespace at the ends are ignored. Characters that
	 * are missing from both values aren't noticed.
	 *
	 * @param string $target Target as text, without tags.
	 * @param string $url    Result of sanitize_url().
	 * @return bool
	 */
	private static function differs( string $target, string $url ): bool {
		$plain = static fn( string $value ): string => trim( str_ireplace( [ '%20', '%5B', '%5D' ], [ ' ', '[', ']' ], $value ) );
		return 0 !== strcasecmp( $plain( $target ), $plain( $url ) );
	}

	/**
	 * Handles the result of a save: a notice when it succeeded, or the form again
	 * when it was rejected.
	 *
	 * @param true|WP_Error|null $result Result of Records::save().
	 * @param string             $id     Record ID.
	 * @param string             $typed  Target as text, without tags.
	 * @param int|null           $code   Submitted code, or null when invalid.
	 * @return string|null URL to redirect to, or null to display the form again.
	 */
	private function saved( $result, string $id, string $typed, ?int $code ): ?string {
		if ( null === $result ) {
			return $this->gone();
		}
		if ( is_wp_error( $result ) ) {
			add_settings_error( Settings::GROUP, $result->get_error_code(), esc_html( $result->get_error_message() ), 'error' );
			$this->refused = [
				'id'      => $id,
				'url'     => $typed,
				'code'    => $code,
				'message' => (string) $result->get_error_message(),
				'invalid' => [ 'invalid' => true ] === $result->get_error_data(),
			];
			return null;
		}
		return self::notice( esc_html__( 'Redirect updated.', 'kiln-hierarchy-guard' ), 'success' );
	}

	/**
	 * Deletes the record named in a Delete link.
	 *
	 * @return string URL to redirect to.
	 */
	private function delete_one(): string {
		$id = isset( $_GET['redirect'] ) ? sanitize_text_field( wp_unslash( $_GET['redirect'] ) ) : '';
		check_admin_referer( self::NONCE_DELETE . $id );
		if ( ! current_user_can( Settings_Page::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change redirects.', 'kiln-hierarchy-guard' ), 403 );
		}
		$record  = $this->records->find( $id );
		$outcome = null !== $record ? $this->records->delete( $record ) : Records::GONE;
		$in_code = null !== $record ? '<code>' . esc_html( $record['old'] ) . '</code>' : '';
		return match ( $outcome ) {
			Records::GONE    => $this->gone(),
			/* translators: %s: the redirect's old URL, such as /about/team/. */
			Records::REFUSED => self::notice( sprintf( esc_html__( 'The redirect from %s could not be deleted.', 'kiln-hierarchy-guard' ), $in_code ), 'error', self::NOTICE_NOT_DELETED ),
			// Another record may still redirect the same URL.
			/* translators: %s: the deleted redirect's old URL, such as /about/team/. */
			Records::DELETED => self::notice( sprintf( esc_html__( 'The redirect from %s was deleted.', 'kiln-hierarchy-guard' ), $in_code ), 'success' ),
		};
	}

	/**
	 * Deletes the selected records and adds notices with the number of deleted and
	 * failed ones.
	 *
	 * @return string URL to redirect to.
	 */
	private function delete_selected(): string {
		check_admin_referer( self::NONCE_BULK );
		if ( ! current_user_can( Settings_Page::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change redirects.', 'kiln-hierarchy-guard' ), 403 );
		}
		$ids = isset( $_GET['redirect'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_GET['redirect'] ) ) : [];
		$ids = array_slice( array_filter( $ids ), 0, Records::PER_PAGE );
		if ( [] === $ids ) {
			return self::tab_url( false );
		}
		$counts = [
			Records::DELETED => 0,
			Records::REFUSED => 0,
			Records::GONE    => 0,
		];
		foreach ( $ids as $id ) {
			$record = $this->records->find( $id );
			++$counts[ null !== $record ? $this->records->delete( $record ) : Records::GONE ];
		}
		if ( 0 === $counts[ Records::DELETED ] + $counts[ Records::REFUSED ] ) {
			return $this->gone( count( $ids ) );
		}
		if ( $counts[ Records::DELETED ] > 0 ) {
			/* translators: %s: number of redirects. */
			self::notice( esc_html( sprintf( _n( '%s redirect deleted.', '%s redirects deleted.', $counts[ Records::DELETED ], 'kiln-hierarchy-guard' ), number_format_i18n( $counts[ Records::DELETED ] ) ) ), 'success' );
		}
		if ( $counts[ Records::REFUSED ] > 0 ) {
			/* translators: %s: number of redirects. */
			self::notice( esc_html( sprintf( _n( '%s redirect could not be deleted.', '%s redirects could not be deleted.', $counts[ Records::REFUSED ], 'kiln-hierarchy-guard' ), number_format_i18n( $counts[ Records::REFUSED ] ) ) ), 'error', self::NOTICE_NOT_DELETED );
		}
		return self::tab_url( true );
	}

	/**
	 * Adds a notice for records that no longer exist.
	 *
	 * @param int $count Number of requested records.
	 * @return string URL to redirect to.
	 */
	private function gone( int $count = 1 ): string {
		return self::notice( esc_html( _n( 'This redirect no longer exists.', 'These redirects no longer exist.', $count, 'kiln-hierarchy-guard' ) ), 'error' );
	}

	/**
	 * Stores a notice for the next page load and returns the Redirects tab's URL.
	 *
	 * @param string $message Escaped HTML message.
	 * @param string $type    success or error.
	 * @param string $code    NOTICE_DONE or NOTICE_NOT_DELETED.
	 * @return string
	 */
	public static function notice( string $message, string $type, string $code = self::NOTICE_DONE ): string {
		add_settings_error( Settings::GROUP, $code, $message, $type );
		// Same transient as in wp-admin/options.php; settings_errors() displays it.
		set_transient( 'settings_errors', get_settings_errors(), 30 );
		return self::tab_url( true );
	}

	/**
	 * Returns the Redirects tab's URL with the current search, filter and page.
	 *
	 * @param bool $notice Whether the next page load displays the stored notice.
	 * @return string
	 */
	private static function tab_url( bool $notice ): string {
		$args = Redirects_Table::list_args() + ( $notice ? [ 'settings-updated' => 'true' ] : [] );
		return add_query_arg( $args, Settings_Page::url( Settings_Page::SLUG_REDIRECTS ) );
	}
}
