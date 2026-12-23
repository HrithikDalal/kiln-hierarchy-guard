<?php
/**
 * The Redirects tab's table.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Admin;

use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Recent_Records;
use KilnHierarchyGuard\Redirects\Overrides;
use KilnHierarchyGuard\Redirects\Records;
use KilnHierarchyGuard\Subtree;
use WP_List_Table;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( WP_List_Table::class ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Core's list table of the redirects the plugin recorded: Old URL,
 * Redirects to, Code and Status, 20 rows a page sorted by old URL, a search
 * on the old URL, a post type filter when more than one type is supported,
 * and Edit and Delete. There is nothing to add. The filter's request
 * argument is TYPE_ARG, never `post_type`: wp-admin/admin.php reads that one
 * before the page loads and, for a plugin page under Settings, refuses to
 * load it.
 */
final class Redirects_Table extends WP_List_Table {

	public const TYPE_ARG = 'kiln_hierarchy_guard_type';

	/**
	 * A field holding more than spaces: a character other than those trim()
	 * drops.
	 */
	public const TYPED = '/[^ \t\n\r\0\x0B]/';

	/**
	 * Records.
	 *
	 * @var Records
	 */
	private Records $records;

	/**
	 * Each row's status, by record ID.
	 *
	 * @var array<string,string>
	 */
	private array $statuses = [];

	/**
	 * Whether the listing stopped at the cap.
	 *
	 * @var bool
	 */
	private bool $capped = false;

	/**
	 * The page shown, which is the last one when the request asked for one past it.
	 *
	 * @var int|null
	 */
	private ?int $shown = null;

	/**
	 * The list's search, filter and page, which the row links carry.
	 *
	 * @var array<string,string>
	 */
	private array $list = [];

	/**
	 * Constructor.
	 *
	 * @param Records $records Records.
	 */
	public function __construct( Records $records ) {
		parent::__construct(
			[
				'singular' => 'kiln_hierarchy_guard_redirect',
				'plural'   => 'kiln_hierarchy_guard_redirects',
				'ajax'     => false,
				'screen'   => Settings_Page::redirects_screen(),
			]
		);
		$this->records = $records;
	}

	/**
	 * The search text, from the request: its tags stripped and the spaces
	 * around it trimmed where it is read, then decoded, as a pasted URL is
	 * percent-encoded, and sanitized. It is decoded first because
	 * sanitize_text_field() strips percent-encoded octets. '' for no search,
	 * and for one that sanitizing empties.
	 *
	 * @return string
	 */
	public static function search(): string {
		return self::read_search()[1];
	}

	/**
	 * Whether the request searches: the box holds more than spaces. A
	 * search that search() empties, as one of tags only, is still a search,
	 * which finds nothing.
	 *
	 * @return bool
	 */
	public static function searching(): bool {
		return self::read_search()[0];
	}

	/**
	 * The search box, read once: whether it holds more than spaces, and its
	 * text as search() gives it.
	 *
	 * @return array{0:bool,1:string}
	 */
	private static function read_search(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A search reads, it changes nothing.
		return isset( $_REQUEST['s'] ) && is_string( $_REQUEST['s'] ) ? (array) filter_var( wp_unslash( $_REQUEST['s'] ), FILTER_CALLBACK, [ 'options' => [ self::class, 'clean_search' ] ] ) : [ false, '' ];
	}

	/**
	 * What read_search() gives for the box's text.
	 *
	 * @param string $raw The box, unslashed.
	 * @return array{0:bool,1:string}
	 */
	private static function clean_search( string $raw ): array {
		return [ 1 === preg_match( self::TYPED, $raw ), trim( sanitize_text_field( rawurldecode( wp_strip_all_tags( $raw ) ) ) ) ];
	}

	/**
	 * The list's search, filter and page from the request, as query
	 * arguments, the search as search() reads it, percent-encoded: what a
	 * link from the list carries, so the list comes back as it was.
	 *
	 * @param int|null $page The page shown, or null for the request's.
	 * @return array<string,string>
	 */
	public static function list_args( ?int $page = null ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only carried into the next address.
		$page = $page ?? ( isset( $_REQUEST['paged'] ) && is_string( $_REQUEST['paged'] ) ? absint( wp_unslash( $_REQUEST['paged'] ) ) : 0 );
		return array_filter(
			[
				's'            => rawurlencode( self::search() ),
				self::TYPE_ARG => self::post_type(),
				'paged'        => $page > 1 ? (string) $page : '',
			]
		);
	}

	/**
	 * The type of core's own list buttons: compact where core has a compact
	 * button, as from WordPress 7.1, and plain before.
	 *
	 * @return string
	 */
	private static function list_button(): string {
		return str_contains( get_submit_button( '', 'compact', '', false ), 'button-compact' ) ? 'compact' : '';
	}

	/**
	 * Core's search box, holding the search as search() reads it rather
	 * than as it was typed.
	 *
	 * @param string $text     The button's text.
	 * @param string $input_id The field's ID, before its -search-input suffix.
	 */
	public function search_box( $text, $input_id ): void {
		if ( ! self::searching() && ! $this->has_items() ) {
			return;
		}
		$input_id .= '-search-input';
		printf( '<p class="search-box"><label class="screen-reader-text" for="%1$s">%2$s:</label><input type="search" id="%1$s" name="s" value="%3$s" />', esc_attr( $input_id ), esc_html( $text ), esc_attr( self::search() ) );
		submit_button( $text, self::list_button(), '', false, [ 'id' => 'search-submit' ] );
		echo '</p>';
	}

	/**
	 * The post type filtered on, from the request: a supported type or ''.
	 *
	 * @return string
	 */
	public static function post_type(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A filter reads, it changes nothing.
		$type = isset( $_REQUEST[ self::TYPE_ARG ] ) && is_string( $_REQUEST[ self::TYPE_ARG ] ) ? sanitize_key( wp_unslash( $_REQUEST[ self::TYPE_ARG ] ) ) : '';
		return Post_Types::is_supported( $type ) ? $type : '';
	}

	/**
	 * Columns. A cell carries its column's key as a class, and core's admin
	 * CSS sets `.code` in a monospace font, so the Code column's key is http_code.
	 *
	 * @return array<string,string>
	 */
	public function get_columns(): array {
		return [
			'cb'        => '<input type="checkbox" />',
			'old'       => __( 'Old URL', 'kiln-hierarchy-guard' ),
			'target'    => __( 'Redirects to', 'kiln-hierarchy-guard' ),
			'http_code' => _x( 'Code', 'redirect code', 'kiln-hierarchy-guard' ),
			'status'    => __( 'Status', 'kiln-hierarchy-guard' ),
		];
	}

	/**
	 * Bulk actions: Delete.
	 *
	 * @return array<string,string>
	 */
	protected function get_bulk_actions(): array {
		return [ Redirect_Edit::ACTION_DELETE => __( 'Delete', 'kiln-hierarchy-guard' ) ];
	}

	/**
	 * The column with the row actions.
	 *
	 * @return string
	 */
	protected function get_primary_column_name(): string {
		return 'old';
	}

	/**
	 * Reads one page of records and their statuses.
	 */
	public function prepare_items(): void {
		$this->_column_headers = [ $this->get_columns(), [], [], 'old' ];

		if ( self::searching() && '' === self::search() ) {
			// Nothing is left to search for once sanitized: no record matches it.
			$page = [
				'rows'   => [],
				'total'  => 0,
				'page'   => 1,
				'capped' => false,
			];
		} else {
			$page = $this->records->page( self::post_type(), self::search(), $this->get_pagenum() );
		}
		$this->shown    = $page['page'];
		$this->list     = self::list_args( $this->shown );
		$this->items    = $page['rows'];
		$this->capped   = $page['capped'];
		$this->statuses = $this->records->statuses( $this->items );
		$this->set_pagination_args(
			[
				'total_items' => $page['total'],
				'per_page'    => Records::PER_PAGE,
			]
		);
	}

	/**
	 * Whether the listing stopped at the cap.
	 *
	 * @return bool
	 */
	public function is_capped(): bool {
		return $this->capped;
	}

	/**
	 * The page shown: the records' own, once read, so the pagination links
	 * agree with the rows when the request asked for a page past the last.
	 *
	 * @return int
	 */
	public function get_pagenum(): int {
		return $this->shown ?? (int) parent::get_pagenum();
	}

	/**
	 * Core's pagination, with the count shown as "1,000+" once older
	 * records exist than the listing read, as the plugin's other counts show it.
	 *
	 * @param string $which Top or bottom.
	 */
	protected function pagination( $which ): void {
		if ( ! $this->capped ) {
			parent::pagination( $which );
			return;
		}
		$cap = Subtree::count_cap();
		/* translators: %s: number of redirects, such as 1,000+. */
		$count = sprintf( _n( '%s item', '%s items', $cap, 'kiln-hierarchy-guard' ), Subtree::format_count( $cap, true ) );
		// Core's "%s item" count, while it prints, reads as this one, escaped, its % doubled for core's sprintf().
		$swap = static fn( $translation, $single, $plural ) => '%s item' === $single && '%s items' === $plural ? str_replace( '%', '%%', esc_html( $count ) ) : $translation;
		add_filter( 'ngettext_default', $swap, 10, 3 );
		parent::pagination( $which );
		remove_filter( 'ngettext_default', $swap, 10 );
	}

	/**
	 * The message for an empty table.
	 */
	public function no_items(): void {
		if ( '' !== self::post_type() ) {
			esc_html_e( 'No redirects found.', 'kiln-hierarchy-guard' );
			return;
		}
		if ( self::searching() ) {
			esc_html_e( 'No redirects match your search.', 'kiln-hierarchy-guard' );
			return;
		}
		if ( Recent_Records::building() ) {
			// Records may exist that the list does not hold yet; the notice above says so.
			esc_html_e( 'No redirects are listed yet.', 'kiln-hierarchy-guard' );
			return;
		}
		esc_html_e( 'No redirects have been recorded yet.', 'kiln-hierarchy-guard' );
	}

	/**
	 * The post type filter, when more than one type is supported.
	 *
	 * @param string $which Top or bottom.
	 */
	protected function extra_tablenav( $which ): void {
		$types = Post_Types::supported();
		if ( 'top' !== $which || count( $types ) < 2 ) {
			return;
		}
		$current = self::post_type();
		echo '<div class="alignleft actions">';
		echo '<label class="screen-reader-text" for="kiln-hierarchy-guard-post-type">' . esc_html__( 'Filter by post type', 'kiln-hierarchy-guard' ) . '</label>';
		printf( '<select name="%s" id="kiln-hierarchy-guard-post-type">', esc_attr( self::TYPE_ARG ) );
		echo '<option value="">' . esc_html__( 'All post types', 'kiln-hierarchy-guard' ) . '</option>';
		foreach ( $types as $type ) {
			$object = get_post_type_object( $type );
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $type ), selected( $current, $type, false ), esc_html( null !== $object ? $object->labels->name : $type ) );
		}
		echo '</select>';
		submit_button( __( 'Filter', 'kiln-hierarchy-guard' ), self::list_button(), Contract::CORE_FILTER, false, [ 'id' => 'kiln-hierarchy-guard-filter' ] );
		echo '</div>';
	}

	/**
	 * The row's checkbox, in core's markup: the label after the box fills
	 * the cell, so a click anywhere in it ticks the box.
	 *
	 * @param array<string,mixed> $item Record.
	 * @return string
	 */
	protected function column_cb( $item ): string {
		/* translators: %s: an old URL, such as /about/team/. */
		$label = sprintf( __( 'Select the redirect from %s', 'kiln-hierarchy-guard' ), (string) $item['old'] );
		return sprintf(
			'<input id="cb-select-%1$s" type="checkbox" name="%3$s[]" value="%1$s"%4$s /><label for="cb-select-%1$s"><span class="screen-reader-text">%2$s</span></label>',
			esc_attr( (string) $item['id'] ),
			esc_html( $label ),
			esc_attr( Contract::PARAM_REDIRECT ),
			Contract::attributes( [ Contract::DATA_CONFIRM_ONE => Redirect_Edit::confirm_one( (string) $item['old'] ) ] )
		);
	}

	/**
	 * The old URL, linked to Edit as core's row titles are, and for a page
	 * target the URLs under it.
	 *
	 * @param array<string,mixed> $item Record.
	 * @return string
	 */
	protected function column_old( $item ): string {
		$label = self::old_label( $item, Redirect_Edit::edit_url( (string) $item['id'], $this->list ) );
		if ( 0 === (int) $item['holder'] ) {
			// A root-list record stands for every page that once sat under it, and nothing records which, so it outlives them.
			$label .= '<p class="description">' . esc_html__( 'This redirect stays even after the pages under it are gone, so delete it once you no longer need it.', 'kiln-hierarchy-guard' ) . '</p>';
		}
		return $label;
	}

	/**
	 * Where it redirects: the page, with its states and current URL; the URL
	 * target; or "Top level" for a root-list entry.
	 *
	 * @param array<string,mixed> $item Record.
	 * @return string
	 */
	protected function column_target( $item ): string {
		$url = null !== $item['target'] ? (string) $item['target']['url'] : '';
		if ( '' !== $url ) {
			return '<span dir="ltr">' . esc_html( $url ) . '</span>';
		}
		if ( 0 === (int) $item['holder'] ) {
			return esc_html__( 'Top level', 'kiln-hierarchy-guard' );
		}
		$post = get_post( (int) $item['holder'] );
		if ( ! $post instanceof WP_Post ) {
			return '';
		}
		$title = self::title( $post );
		$link  = get_edit_post_link( $post );
		$name  = null !== $link ? sprintf( '<a href="%1$s">%2$s</a>', esc_url( $link ), esc_html( $title ) ) : esc_html( $title );
		$now   = get_permalink( $post );
		return $name . _post_states( $post, false ) . ( is_string( $now ) ? '<br><span dir="ltr">' . esc_html( Paths::relative( $now ) ) . '</span>' : '' );
	}

	/**
	 * A page's title as the tab names it; as _draft_or_post_title(), a title
	 * of "0" is no title either.
	 *
	 * @param WP_Post $post Page.
	 * @return string Not escaped.
	 */
	public static function title( WP_Post $post ): string {
		$title = get_the_title( $post );
		return ! empty( $title ) ? $title : __( '(no title)', 'kiln-hierarchy-guard' );
	}

	/**
	 * Automatic, or the code chosen on Edit.
	 *
	 * @param array<string,mixed> $item Record.
	 * @return string
	 */
	protected function column_http_code( $item ): string {
		$code = null !== $item['target'] ? $item['target']['code'] : Overrides::CODE_AUTOMATIC;
		return match ( $code ) {
			Overrides::CODE_AUTOMATIC => esc_html_x( 'Automatic', 'redirect code', 'kiln-hierarchy-guard' ),
			Overrides::CODE_301, Overrides::CODE_302 => (string) $code,
		};
	}

	/**
	 * Active, or why the redirect isn't served. A row whose status was not
	 * computed reads nothing: never Active.
	 *
	 * @param array<string,mixed> $item Record.
	 * @return string
	 */
	protected function column_status( $item ): string {
		$status = $this->statuses[ (string) $item['id'] ] ?? null;
		return null !== $status ? esc_html( self::status_label( $status ) ) : '';
	}

	/**
	 * Edit and Delete, under the old URL.
	 *
	 * @param array<string,mixed> $item        Record.
	 * @param string              $column_name Column.
	 * @param string              $primary     Primary column.
	 * @return string
	 */
	protected function handle_row_actions( $item, $column_name, $primary ): string {
		if ( $primary !== $column_name ) {
			return '';
		}
		$id  = (string) $item['id'];
		$old = (string) $item['old'];
		/* translators: %s: an old URL, such as /about/team/. */
		$delete = sprintf( __( 'Delete the redirect from %s', 'kiln-hierarchy-guard' ), $old );
		return $this->row_actions(
			[
				Redirect_Edit::ACTION_EDIT   => sprintf(
					'<a href="%1$s" aria-label="%2$s">%3$s</a>',
					esc_url( Redirect_Edit::edit_url( $id, $this->list ) ),
					/* translators: %s: an old URL, such as /about/team/. */
					esc_attr( sprintf( __( 'Edit the redirect from %s', 'kiln-hierarchy-guard' ), $old ) ),
					esc_html__( 'Edit', 'kiln-hierarchy-guard' )
				),
				Redirect_Edit::ACTION_DELETE => sprintf(
					'<a href="%1$s" class="submitdelete" aria-label="%2$s"%3$s>%4$s</a>',
					esc_url( Redirect_Edit::delete_url( $id, $this->list ) ),
					esc_attr( $delete ),
					Contract::attributes( [ Contract::DATA_CONFIRM => Redirect_Edit::confirm_one( $old ) ] ),
					esc_html__( 'Delete', 'kiln-hierarchy-guard' )
				),
			]
		);
	}

	/**
	 * print_old_label() as HTML, for the table's column, which core prints.
	 *
	 * @param array<string,mixed> $item Record.
	 * @param string              $edit The record's Edit link, or '' for none.
	 * @return string
	 */
	public static function old_label( array $item, string $edit = '' ): string {
		ob_start();
		self::print_old_label( $item, $edit );
		return (string) ob_get_clean();
	}

	/**
	 * Prints a record's old URL, in code so it reads left to right in a
	 * right-to-left language too; as a row title, core's monospace .code
	 * without code's grey fill, which takes the link below AA contrast on a
	 * striped row. With "and the URLs under it" for a page
	 * target, or as "The URLs under it" for a top-level root-list entry,
	 * which never redirects the old URL itself; linked, as a row title, when
	 * a link is given.
	 *
	 * @param array<string,mixed> $item Record.
	 * @param string              $edit The record's Edit link, or '' for none.
	 */
	public static function print_old_label( array $item, string $edit = '' ): void {
		$old    = (string) $item['old'];
		$format = '%s';
		if ( null === $item['target'] || '' === (string) $item['target']['url'] ) {
			$format = Records::is_top_level( $item )
				/* translators: %s: an old URL, such as /about/; its subpages are top-level pages now. */
				? __( 'The URLs under %s', 'kiln-hierarchy-guard' )
				/* translators: %s: an old URL, such as /about/team/. */
				: __( '%s and the URLs under it', 'kiln-hierarchy-guard' );
		}
		printf(
			esc_html( $format ),
			'' !== $edit
				// Named by its own text, the old URL, as core's row titles are.
				? sprintf( '<a class="row-title" href="%1$s"><span class="code">%2$s</span></a>', esc_url( $edit ), esc_html( $old ) )
				: '<code>' . esc_html( $old ) . '</code>'
		);
	}

	/**
	 * The words for a status.
	 *
	 * @param string $status One of Records::STATUSES.
	 * @return string
	 */
	public static function status_label( string $status ): string {
		return match ( $status ) {
			Records::STATUS_IN_USE      => __( 'Not active: a page uses this URL', 'kiln-hierarchy-guard' ),
			/* translators: "it" is the redirect. */
			Records::STATUS_UNPUBLISHED => __( 'Not active: the page it points to isn’t published', 'kiln-hierarchy-guard' ),
			Records::STATUS_TOO_DEEP    => __( 'Not active: the URL has too many levels', 'kiln-hierarchy-guard' ),
			/* translators: "it" is the redirect. */
			Records::STATUS_LOOP        => __( 'Not active: it points back to its own old URL', 'kiln-hierarchy-guard' ),
			/* translators: "it" is the redirect. */
			Records::STATUS_CHAINED     => __( 'Not active: it points to another redirected URL', 'kiln-hierarchy-guard' ),
			Records::STATUS_OFF         => __( 'Not active: built-in redirects are off', 'kiln-hierarchy-guard' ),
			Records::STATUS_PLAIN       => __( 'Not active: permalinks are set to Plain', 'kiln-hierarchy-guard' ),
			Records::STATUS_ACTIVE      => _x( 'Active', 'redirect status', 'kiln-hierarchy-guard' ),
		};
	}
}
