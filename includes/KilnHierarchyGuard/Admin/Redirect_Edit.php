<?php
/**
 * The Redirects tab's actions.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Admin;

use KilnHierarchyGuard\Redirects\Overrides;
use KilnHierarchyGuard\Redirects\Records;
use KilnHierarchyGuard\Settings;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Edit view of a recorded redirect, and the Redirects tab's actions:
 * save an edit, delete one record from its row or the Edit view, or delete
 * in bulk. The view and every action check a nonce, then
 * Settings_Page::CAPABILITY. An action ends on the Redirects tab, with the list's search,
 * filter and page it came from, and a core notice that core's options
 * header prints; a save the records refuse prints the form again, with
 * what was entered and why it was not saved.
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
	 * The codes of the notices an action keeps for the next load: core
	 * prints each as the element setting-error-{code}, so a bulk Delete's
	 * two notices have one each.
	 */
	private const NOTICE_DONE        = 'kiln_hierarchy_guard_redirects';
	private const NOTICE_NOT_DELETED = 'kiln_hierarchy_guard_not_deleted';

	/**
	 * Records.
	 *
	 * @var Records
	 */
	private Records $records;

	/**
	 * The ID of the record the Edit view shows, once open() has checked the
	 * request, or null for no view.
	 *
	 * @var string|null
	 */
	private ?string $editing = null;

	/**
	 * A save the records refused: the record's ID, what was entered, the
	 * code posted or null for none it could read, why, and whether what was
	 * entered is at fault.
	 *
	 * @var array{id:string,url:string,code:int|null,message:string,invalid:bool}|null
	 */
	private ?array $refused = null;

	/**
	 * Constructor.
	 *
	 * @param Records $records Records.
	 */
	public function __construct( Records $records ) {
		$this->records = $records;
	}

	/**
	 * The Edit view's link for a record, behind its own nonce, carrying the
	 * list's search, filter and page so Save, Cancel and Delete return to it.
	 *
	 * @param string                    $id      Record ID.
	 * @param array<string,string>|null $listing The list's arguments, from Redirects_Table::list_args(); null for the request's.
	 * @return string
	 */
	public static function edit_url( string $id, ?array $listing = null ): string {
		return self::action_url( self::ACTION_EDIT, $id, $listing, self::NONCE_EDIT );
	}

	/**
	 * The Delete link for a record, behind its own nonce, carrying the
	 * list's search, filter and page so it returns to that list.
	 *
	 * @param string                    $id      Record ID.
	 * @param array<string,string>|null $listing The list's arguments, from Redirects_Table::list_args(); null for the request's.
	 * @return string
	 */
	public static function delete_url( string $id, ?array $listing = null ): string {
		return self::action_url( self::ACTION_DELETE, $id, $listing, self::NONCE_DELETE );
	}

	/**
	 * A link that runs an action on one record, behind the action's nonce.
	 *
	 * @param string                    $action  ACTION_EDIT or ACTION_DELETE.
	 * @param string                    $id      Record ID.
	 * @param array<string,string>|null $listing The list's arguments; null for the request's.
	 * @param string                    $nonce   The action's nonce prefix.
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
	 * What a Delete asks before it runs, for one record.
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
	 * Runs the Redirects tab's action, before the page prints anything. The
	 * action is the one core's list table reads: none when Filter was pressed.
	 *
	 * @return string|null Where to send the browser, or null to print the page.
	 */
	public function handle(): ?string {
		$table  = new Redirects_Table( $this->records );
		$action = $table->current_action();
		// This table only reads the action. Left hooked, its columns would add a Screen Options tab.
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
	 * Opens the Edit view of a record. It changes nothing, so a link whose
	 * nonce has expired leads to the list.
	 *
	 * @return string|null The Redirects tab, or null to print the view.
	 */
	private function open(): ?string {
		$id    = isset( $_GET['redirect'] ) ? sanitize_text_field( wp_unslash( $_GET['redirect'] ) ) : '';
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_EDIT . $id ) ) {
			return $this->tab_url( false );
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
	 * After a search, a filter or an Apply with no action chosen: drops the
	 * table form's own nonce and referer from the address.
	 *
	 * @return string|null The Redirects tab, or null to print it.
	 */
	private function clean_address(): ?string {
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		return wp_verify_nonce( $nonce, self::NONCE_BULK ) ? $this->tab_url( false ) : null;
	}

	/**
	 * Prints the Edit view when open() opened it, or when a save was
	 * refused: the old URL, read only; where the redirect points now, as
	 * text; one field for a URL or a path, empty to keep where it points,
	 * or after a refused save holding what was entered; the code; Save,
	 * Cancel and Delete. It works without JavaScript; with it, Delete asks
	 * first.
	 *
	 * @return bool Whether it printed.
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
		// The list's search, filter and page, for Save to return to.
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
	 * What the Edit view shows: the record as stored now, what the field
	 * holds and the code. After a refused save, what was entered and the
	 * code posted; otherwise an empty field, which keeps where the redirect
	 * points, and the code it has.
	 *
	 * @return array{0:array<string,mixed>,1:string,2:int}|null Null when there is no view to print.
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
	 * The Redirect to row: where the redirect points now, the field and its
	 * help. After a refused save the field is described by why and focused,
	 * and marked invalid when what was entered is at fault. Core's notice
	 * says it too, but describing the field by the notice would read its
	 * Dismiss button as well.
	 *
	 * @param array<string,mixed> $record Record.
	 * @param string              $url    What the field holds.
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
			esc_attr( $url ),
			$refused ? 'kiln-hierarchy-guard-target-error ' : '',
			$refused && $this->refused['invalid'] ? ' aria-invalid="true"' : '',
			$refused ? ' autofocus' : ''
		);
		self::help( $record );
		echo '</p></div></td></tr>';
	}

	/**
	 * Prints where the redirect points now, as one sentence: for a top-level
	 * root-list entry, where the URLs under it go, with an example built
	 * from its own old URL; for a page target the server can't serve, the
	 * page by its title and why; otherwise the URL it points to.
	 *
	 * @param array<string,mixed> $record Record.
	 */
	private static function now( array $record ): void {
		$page = Records::unpublished_page( $record );
		if ( null !== $page ) {
			/* translators: %s: the title of the page the redirect points to. */
			printf( esc_html__( 'This redirect points to %s, which isn’t published, so it isn’t served.', 'kiln-hierarchy-guard' ), esc_html( Redirects_Table::title( $page ) ) );
			return;
		}
		if ( ! Records::is_top_level( $record ) ) {
			/* translators: %s: where the redirect points now, a URL such as https://example.org/about/team/. */
			printf( esc_html__( 'This redirect now points to %s.', 'kiln-hierarchy-guard' ), '<code>' . esc_html( Records::target_url( $record ) ) . '</code>' );
			return;
		}
		$example = trailingslashit( (string) $record['old'] ) . 'example/';
		// The same page at the top level, under the type's own prefix, if it has one.
		$top = Records::old_url( (string) $record['post_type'], 'example' );
		/* translators: 1: the old URL, such as /about/; 2: a URL under it, such as /about/example/; 3: where that one leads, such as /example/. */
		printf( esc_html__( 'URLs under %1$s now go to the same page at the top level, for example %2$s to %3$s.', 'kiln-hierarchy-guard' ), '<code>' . esc_html( (string) $record['old'] ) . '</code>', '<code>' . esc_html( $example ) . '</code>', '<code>' . esc_html( $top ) . '</code>' );
	}

	/**
	 * Prints the field's help, one sentence a line: what an empty field
	 * keeps, then what a page on this site does, what any other URL does,
	 * and that a path works instead of a full URL.
	 *
	 * @param array<string,mixed> $record Record.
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
		printf( esc_html__( 'If you enter a page on this site, the redirect follows that page when it moves, and URLs under %s go to the matching URLs under that page.', 'kiln-hierarchy-guard' ), '<code>' . esc_html( (string) $record['old'] ) . '</code>' );
		echo '</p><p class="description">';
		/* translators: %s: the old URL, such as /about/team/. */
		printf( esc_html__( 'If you enter any other URL, only %s itself redirects there, and this redirect no longer covers the URLs under it.', 'kiln-hierarchy-guard' ), '<code>' . esc_html( (string) $record['old'] ) . '</code>' );
		echo '</p><p class="description">';
		/* translators: %s: an example path, /about/team/. */
		printf( esc_html__( 'You can enter a path on this site, such as %s, instead of a full URL.', 'kiln-hierarchy-guard' ), '<code>/about/team/</code>' );
	}

	/**
	 * Prints one code's radio button, with its words.
	 *
	 * @param int $choice The code it chooses, one of Overrides::CODES.
	 * @param int $code   The code chosen now.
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
	 * Whether this load shows the Edit view: asked for, or a save refused.
	 *
	 * @return bool
	 */
	public function is_editing(): bool {
		return null !== $this->refused || null !== $this->editing;
	}

	/**
	 * Saves an edit; a refused one is kept for the form to print again.
	 *
	 * The target is a URL or a path. esc_url_raw() keeps its
	 * percent-encoding, but it empties a URL of another scheme and puts
	 * http:// before text that is neither. The text as typed tells those
	 * apart, and they are refused.
	 *
	 * @return string|null The Redirects tab, or null to print the form again.
	 */
	private function save(): ?string {
		$id = isset( $_POST['redirect'] ) ? sanitize_text_field( wp_unslash( $_POST['redirect'] ) ) : '';
		check_admin_referer( self::NONCE_SAVE . $id );
		if ( ! current_user_can( Settings_Page::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change redirects.', 'kiln-hierarchy-guard' ), 403 );
		}
		$typed = isset( $_POST['target'] ) && is_string( $_POST['target'] ) ? sanitize_text_field( wp_unslash( $_POST['target'] ) ) : '';
		$url   = isset( $_POST['target'] ) && is_string( $_POST['target'] ) ? esc_url_raw( wp_unslash( $_POST['target'] ), [ 'http', 'https' ] ) : '';
		// A space after the URL, which esc_url_raw() encodes.
		$url    = (string) preg_replace( '/(%20)+$/', '', $url );
		$refuse = '' === $url ? '' !== $typed : 1 !== preg_match( '#^(/|https?://)#i', $typed );
		// One of Overrides::CODES, or null, which keeps the record's code.
		$code = isset( $_POST['code'] ) ? Overrides::code( absint( wp_unslash( $_POST['code'] ) ) ) : null;

		return $this->saved( $this->records->save( $id, $refuse ? '' : $url, $code, $refuse ), $id, $typed, $code );
	}

	/**
	 * Says what a save did, or keeps a refused one for the form to print again.
	 *
	 * @param true|WP_Error|null $result What Records::save() returned.
	 * @param string             $id     Record ID.
	 * @param string             $typed  The target as typed.
	 * @param int|null           $code   The code posted, or null for none it could read.
	 * @return string|null The Redirects tab, or null to print the form again.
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
		return $this->notice( esc_html__( 'Redirect updated.', 'kiln-hierarchy-guard' ), 'success' );
	}

	/**
	 * Deletes the record a Delete link names.
	 *
	 * @return string The Redirects tab.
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
			Records::REFUSED => $this->notice( sprintf( esc_html__( 'The redirect from %s could not be deleted.', 'kiln-hierarchy-guard' ), $in_code ), 'error', self::NOTICE_NOT_DELETED ),
			// Says what was deleted, not what is no longer served: another record may still serve the same old URL.
			/* translators: %s: the deleted redirect's old URL, such as /about/team/. */
			Records::DELETED => $this->notice( sprintf( esc_html__( 'The redirect from %s was deleted.', 'kiln-hierarchy-guard' ), $in_code ), 'success' ),
		};
	}

	/**
	 * Deletes the records ticked in the table, at most a page of them, and
	 * says how many were deleted and how many could not be. Those gone
	 * since are named only when none of the others is there.
	 *
	 * @return string The Redirects tab.
	 */
	private function delete_selected(): string {
		check_admin_referer( self::NONCE_BULK );
		if ( ! current_user_can( Settings_Page::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change redirects.', 'kiln-hierarchy-guard' ), 403 );
		}
		$ids = isset( $_GET['redirect'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_GET['redirect'] ) ) : [];
		$ids = array_slice( array_filter( $ids ), 0, Records::PER_PAGE );
		if ( [] === $ids ) {
			return $this->tab_url( false );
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
			$this->notice( esc_html( sprintf( _n( '%s redirect deleted.', '%s redirects deleted.', $counts[ Records::DELETED ], 'kiln-hierarchy-guard' ), number_format_i18n( $counts[ Records::DELETED ] ) ) ), 'success' );
		}
		if ( $counts[ Records::REFUSED ] > 0 ) {
			/* translators: %s: number of redirects. */
			$this->notice( esc_html( sprintf( _n( '%s redirect could not be deleted.', '%s redirects could not be deleted.', $counts[ Records::REFUSED ], 'kiln-hierarchy-guard' ), number_format_i18n( $counts[ Records::REFUSED ] ) ) ), 'error', self::NOTICE_NOT_DELETED );
		}
		return $this->tab_url( true );
	}

	/**
	 * The notice for records that are no longer there.
	 *
	 * @param int $count How many the request named.
	 * @return string The Redirects tab.
	 */
	private function gone( int $count = 1 ): string {
		return $this->notice( esc_html( _n( 'This redirect no longer exists.', 'These redirects no longer exist.', $count, 'kiln-hierarchy-guard' ) ), 'error' );
	}

	/**
	 * Keeps a notice for the next page load, as options.php does, and gives
	 * the Redirects tab's URL that shows it.
	 *
	 * @param string $message Message, escaped HTML.
	 * @param string $type    success or error.
	 * @param string $code    The notice's code, which names its element: NOTICE_DONE, or NOTICE_NOT_DELETED beside it.
	 * @return string
	 */
	private function notice( string $message, string $type, string $code = self::NOTICE_DONE ): string {
		add_settings_error( Settings::GROUP, $code, $message, $type );
		// Core's own transient, set as wp-admin/options.php sets it, for settings_errors() to show on the next load.
		set_transient( 'settings_errors', get_settings_errors(), 30 );
		return $this->tab_url( true );
	}

	/**
	 * The Redirects tab, keeping the search, filter and page the request had.
	 *
	 * @param bool $notice Whether the next load shows the notice kept for it.
	 * @return string
	 */
	private function tab_url( bool $notice ): string {
		$args = Redirects_Table::list_args() + ( $notice ? [ 'settings-updated' => 'true' ] : [] );
		return add_query_arg( $args, Settings_Page::url( Settings_Page::SLUG_REDIRECTS ) );
	}
}
