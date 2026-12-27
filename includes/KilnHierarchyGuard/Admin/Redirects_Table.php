<?php
/**
 * List table of the Redirects tab.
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
use KilnHierarchyGuard\Settings;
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
 * Displays the recorded redirects. The post type filter has its own argument,
 * because wp-admin doesn't load a settings page with `post_type` in its URL.
 */
final class Redirects_Table extends WP_List_Table {

	public const TYPE_ARG = 'kiln_hierarchy_guard_type';

	/**
	 * Nonce for the list's search, filter and page arguments. It has its own
	 * argument name because the bulk actions and row links use _wpnonce.
	 */
	public const NONCE     = 'kiln_hierarchy_guard_list';
	public const NONCE_ARG = 'kiln_hierarchy_guard_list_nonce';

	/**
	 * Redirect records.
	 *
	 * @var Records
	 */
	private Records $records;

	/**
	 * Status of each row, keyed by record ID.
	 *
	 * @var array<string,string>
	 */
	private array $statuses = [];

	/**
	 * Whether the list was limited by the cap.
	 *
	 * @var bool
	 */
	private bool $capped = false;

	/**
	 * Current page number, once the records are loaded.
	 *
	 * @var int|null
	 */
	private ?int $shown = null;

	/**
	 * The list's search, filter and page arguments, added to the row links.
	 *
	 * @var array<string,string>
	 */
	private array $list = [];

	/**
	 * Constructor.
	 *
	 * @param Records $records Redirect records.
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
	 * Reads the search, filter and page from the request. Returns empty values when
	 * the nonce is missing or invalid.
	 *
	 * @return array{s:string,type:string,paged:int} Search text, post type and page number.
	 */
	private static function listing(): array {
		$nonce = isset( $_REQUEST['kiln_hierarchy_guard_list_nonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['kiln_hierarchy_guard_list_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE ) ) {
			return [
				's'     => '',
				'type'  => '',
				'paged' => 0,
			];
		}
		// Decode URLs pasted from the browser's address bar.
		$search = isset( $_REQUEST['s'] ) && is_string( $_REQUEST['s'] ) ? wp_strip_all_tags( wp_unslash( $_REQUEST['s'] ) ) : '';
		$type   = isset( $_REQUEST['kiln_hierarchy_guard_type'] ) ? sanitize_key( wp_unslash( $_REQUEST['kiln_hierarchy_guard_type'] ) ) : '';
		return [
			's'     => sanitize_text_field( rawurldecode( $search ) ),
			'type'  => Post_Types::is_supported( $type ) ? $type : '',
			'paged' => isset( $_REQUEST['paged'] ) ? absint( wp_unslash( $_REQUEST['paged'] ) ) : 0,
		];
	}

	/**
	 * Returns the search text.
	 *
	 * @return string
	 */
	public static function search(): string {
		return self::listing()['s'];
	}

	/**
	 * Returns the list's search, filter and page as query arguments, including the
	 * nonce.
	 *
	 * @param int|null $page Page number, or null for the current request's.
	 * @return array<string,string> Empty for the first page of the unfiltered list.
	 */
	public static function list_args( ?int $page = null ): array {
		$listing = self::listing();
		$page    = $page ?? $listing['paged'];
		$args    = array_filter(
			[
				's'            => rawurlencode( $listing['s'] ),
				self::TYPE_ARG => $listing['type'],
				'paged'        => $page > 1 ? (string) $page : '',
			]
		);
		return [] !== $args ? $args + [ self::NONCE_ARG => wp_create_nonce( self::NONCE ) ] : [];
	}

	/**
	 * Returns the button type for the list's controls: compact in WordPress 7.1 and
	 * later, which added it.
	 *
	 * @return string
	 */
	public static function list_button(): string {
		return str_contains( get_submit_button( '', 'compact', '', false ), 'button-compact' ) ? 'compact' : '';
	}

	/**
	 * Prints the search box with the decoded search text.
	 *
	 * @param string $text     Button label.
	 * @param string $input_id ID of the field, without the -search-input suffix.
	 */
	public function search_box( $text, $input_id ): void {
		$search = self::search();
		if ( '' === $search && ! $this->has_items() ) {
			return;
		}
		$input_id .= '-search-input';
		printf( '<p class="search-box"><label class="screen-reader-text" for="%1$s">%2$s:</label><input type="search" id="%1$s" name="s" value="%3$s" />', esc_attr( $input_id ), esc_html( $text ), esc_attr( $search ) );
		submit_button( $text, self::list_button(), '', false, [ 'id' => 'search-submit' ] );
		echo '</p>';
	}

	/**
	 * Returns the columns. The status code column isn't named "code", because
	 * core's CSS styles the class `.code`.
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
	 * Returns the bulk actions.
	 *
	 * @return array<string,string>
	 */
	protected function get_bulk_actions(): array {
		return [ Redirect_Edit::ACTION_BULK_DELETE => __( 'Delete', 'kiln-hierarchy-guard' ) ];
	}

	/**
	 * Returns the name of the primary column, which displays the row actions.
	 *
	 * @return string
	 */
	protected function get_primary_column_name(): string {
		return 'old';
	}

	/**
	 * Loads the current page of records and their statuses.
	 */
	public function prepare_items(): void {
		$this->_column_headers = [ $this->get_columns(), [], [], 'old' ];

		$listing        = self::listing();
		$page           = $this->records->page( $listing['type'], $listing['s'], $this->get_pagenum() );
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
	 * Checks whether the list was limited by the cap.
	 *
	 * @return bool
	 */
	public function is_capped(): bool {
		return $this->capped;
	}

	/**
	 * Returns the current page number. Records::page() may lower a number that is
	 * too high.
	 *
	 * @return int
	 */
	public function get_pagenum(): int {
		return $this->shown ?? (int) parent::get_pagenum();
	}

	/**
	 * Prints the pagination, with a total such as "1,000+" when the list is capped.
	 *
	 * @param string $which Position: top or bottom.
	 */
	protected function pagination( $which ): void {
		if ( ! $this->capped ) {
			parent::pagination( $which );
			return;
		}
		$cap = Subtree::count_cap();
		/* translators: %s: number of redirects, such as 1,000+. */
		$count = sprintf( _n( '%s item', '%s items', $cap, 'kiln-hierarchy-guard' ), Subtree::format_count( $cap, true ) );
		// Replace core's "%s item" text while the pagination prints.
		$swap = static fn( $translation, $single, $plural ) => '%s item' === $single && '%s items' === $plural ? str_replace( '%', '%%', esc_html( $count ) ) : $translation;
		add_filter( 'ngettext_default', $swap, 10, 3 );
		parent::pagination( $which );
		remove_filter( 'ngettext_default', $swap, 10 );
	}

	/**
	 * Prints the message for an empty list.
	 */
	public function no_items(): void {
		if ( [] === Post_Types::supported() ) {
			esc_html_e( 'No post types are selected in Settings, so there are no redirects to show.', 'kiln-hierarchy-guard' );
			return;
		}
		$listing = self::listing();
		if ( '' !== $listing['type'] ) {
			esc_html_e( 'No redirects found.', 'kiln-hierarchy-guard' );
			return;
		}
		if ( '' !== $listing['s'] ) {
			esc_html_e( 'No redirects match your search.', 'kiln-hierarchy-guard' );
			return;
		}
		if ( Recent_Records::building() ) {
			// A notice above the table explains that the list is being built.
			esc_html_e( 'No redirects are listed yet.', 'kiln-hierarchy-guard' );
			return;
		}
		if ( Settings::only_warns() ) {
			/* translators: %s: the option “Only warn”. */
			printf( esc_html__( 'No redirects have been recorded. While “%s” is selected, Hierarchy Guard doesn’t record old URLs.', 'kiln-hierarchy-guard' ), esc_html( Settings::mode_label( Settings::MODE_WARN ) ) );
			return;
		}
		esc_html_e( 'No redirects have been recorded yet.', 'kiln-hierarchy-guard' );
		echo ' ';
		if ( Paths::pretty() ) {
			esc_html_e( 'When a page’s URL changes, you can view and download its redirect here.', 'kiln-hierarchy-guard' );
		} else {
			esc_html_e( 'Permalinks are set to Plain, so URL changes aren’t recorded.', 'kiln-hierarchy-guard' );
		}
	}

	/**
	 * Prints the post type filter when more than one type is supported.
	 *
	 * @param string $which Position: top or bottom.
	 */
	protected function extra_tablenav( $which ): void {
		$types = Post_Types::supported();
		if ( 'top' !== $which || count( $types ) < 2 ) {
			return;
		}
		$current = self::listing()['type'];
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
	 * Returns the row's checkbox. The markup matches core's, where the label fills
	 * the cell.
	 *
	 * @param array<string,mixed> $item Redirect record.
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
	 * Returns the old URL, linked to the edit form.
	 *
	 * @param array<string,mixed> $item Redirect record.
	 * @return string
	 */
	protected function column_old( $item ): string {
		$label = self::old_label( $item, Redirect_Edit::edit_url( (string) $item['id'], $this->list ) );
		if ( 0 === (int) $item['holder'] ) {
			// Root-list records aren't linked to a page, so they aren't removed when one is deleted.
			$label .= '<p class="description">' . esc_html__( 'This redirect stays even after the pages under it are gone, so delete it once you no longer need it.', 'kiln-hierarchy-guard' ) . '</p>';
		}
		return $label;
	}

	/**
	 * Returns the redirect's target: a page, a URL or the top level.
	 *
	 * @param array<string,mixed> $item Redirect record.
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
		return $name . _post_states( $post, false ) . ( is_string( $now ) ? '<br><span dir="ltr">' . esc_html( Paths::decoded( Paths::relative( $now ) ) ) . '</span>' : '' );
	}

	/**
	 * Returns a page's title, or "(no title)" when it is empty.
	 *
	 * @param WP_Post $post The page.
	 * @return string Unescaped title.
	 */
	public static function title( WP_Post $post ): string {
		$title = get_the_title( $post );
		return ! empty( $title ) ? $title : __( '(no title)', 'kiln-hierarchy-guard' );
	}

	/**
	 * Returns the redirect's status code.
	 *
	 * @param array<string,mixed> $item Redirect record.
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
	 * Returns the redirect's status.
	 *
	 * @param array<string,mixed> $item Redirect record.
	 * @return string
	 */
	protected function column_status( $item ): string {
		$status = $this->statuses[ (string) $item['id'] ] ?? null;
		return null !== $status ? esc_html( self::status_label( $status ) ) : '';
	}

	/**
	 * Returns the Edit and Delete links.
	 *
	 * @param array<string,mixed> $item        Redirect record.
	 * @param string              $column_name Current column name.
	 * @param string              $primary     Primary column name.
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
	 * Returns the output of print_old_label().
	 *
	 * @param array<string,mixed> $item Redirect record.
	 * @param string              $edit URL of the edit form, or '' for no link.
	 * @return string
	 */
	public static function old_label( array $item, string $edit = '' ): string {
		ob_start();
		self::print_old_label( $item, $edit );
		return (string) ob_get_clean();
	}

	/**
	 * Prints a record's old URL and whether the redirect includes the URLs under
	 * it. A root-list entry redirects only the URLs under it.
	 *
	 * @param array<string,mixed> $item Redirect record.
	 * @param string              $edit URL of the edit form, or '' for no link.
	 */
	public static function print_old_label( array $item, string $edit = '' ): void {
		$old    = (string) $item['old'];
		$format = '%s';
		if ( null === $item['target'] || '' === (string) $item['target']['url'] ) {
			$format = Records::is_top_level( $item )
				? /* translators: %s: an old URL, such as /about/; its subpages are top-level pages now. */
				__( 'The URLs under %s', 'kiln-hierarchy-guard' )
				: /* translators: %s: an old URL, such as /about/team/. */
				__( '%s and the URLs under it', 'kiln-hierarchy-guard' );
		}
		printf(
			esc_html( $format ),
			'' !== $edit
				// Core's `.code` class is used here because the background of `code` reduces the link's contrast.
				? sprintf( '<a class="row-title" href="%1$s"><span class="code">%2$s</span></a>', esc_url( $edit ), esc_html( $old ) )
				: '<code>' . esc_html( $old ) . '</code>'
		);
	}

	/**
	 * Returns the label of a status.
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
			Records::STATUS_OFF         => __( 'Not redirected by Hierarchy Guard', 'kiln-hierarchy-guard' ),
			Records::STATUS_PLAIN       => __( 'Not active: permalinks are set to Plain', 'kiln-hierarchy-guard' ),
			Records::STATUS_ACTIVE      => _x( 'Active', 'redirect status', 'kiln-hierarchy-guard' ),
		};
	}
}
