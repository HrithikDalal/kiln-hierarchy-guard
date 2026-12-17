<?php
/**
 * The names the server prints and the scripts read: one PHP owner, one JSON
 * mirror the scripts import.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Admin\Assets;
use KilnHierarchyGuard\Admin\Contract;
use KilnHierarchyGuard\Redirects\Providers;
use DOMDocument;
use DOMXPath;
use ReflectionClass;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Admin\Contract
 */
final class ContractTest extends WP_UnitTestCase {

	/**
	 * The mirror the scripts import, as written.
	 *
	 * @return array<string,mixed>
	 */
	private static function mirror(): array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local source file.
		$json = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/common/contract.json' );
		return (array) json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
	}

	public function test_printed_attributes_are_the_attributes_escaped_as_they_print(): void {
		$values = [
			Contract::DATA_CONFIRM => 'Delete "/a&b/" <now>?',
			Contract::DATA_PAGE    => 2,
		];

		ob_start();
		Contract::print_attributes( $values );
		$printed = (string) ob_get_clean();

		$this->assertSame( ' ' . Contract::DATA_CONFIRM . '="Delete &quot;/a&amp;b/&quot; &lt;now&gt;?" ' . Contract::DATA_PAGE . '="2"', $printed );
		$this->assertSame( Contract::attributes( $values ), $printed );
	}

	public function test_the_scripts_import_every_name_with_the_value_php_prints(): void {
		$this->assertSame(
			( new ReflectionClass( Contract::class ) )->getConstants(),
			self::mirror(),
			'src/common/contract.json lists each Contract constant, in order, with its value: a name changed on one side only fails here.'
		);
	}

	public function test_the_settings_printed_for_the_scripts_are_keyed_by_the_contract_s_names(): void {
		$keys = array_values( array_filter( ( new ReflectionClass( Contract::class ) )->getConstants(), static fn( string $name ): bool => str_starts_with( $name, 'CONFIG_' ), ARRAY_FILTER_USE_KEY ) );
		$sent = array_keys( ( new Assets( new Providers() ) )->config() );
		sort( $keys );
		sort( $sent );

		$this->assertSame( $keys, $sent );
		$this->assertSame( [ 'cap', 'locale', 'namespace', 'policy', 'policyCopy', 'policyUrl', 'postTypes', 'provider', 'restNonce', 'restUrl', 'served', 'setupUrl', 'urlsChange' ], $sent );
	}

	public function test_core_prints_each_of_its_names_the_scripts_read(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$company = self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_title' => 'Company',
			]
		);
		$about   = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_title'  => 'About',
				'post_parent' => $company,
			]
		);
		self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_title'  => 'Team',
				'post_parent' => $about,
			]
		);
		set_current_screen( 'edit-page' );
		$table = _get_list_table( 'WP_Posts_List_Table', [ 'screen' => 'edit-page' ] );

		// A row as the list prints it, with its hidden data and its row actions, then core's Quick Edit and Bulk Edit forms after the rows' loop.
		ob_start();
		$table->single_row( get_post( $about ) );
		$GLOBALS['post'] = get_post( $about ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The list's loop leaves its last row there.
		$table->inline_edit();
		$html = (string) ob_get_clean();
		unset( $GLOBALS['post'] );

		// The whole table as edit.php prints it: the bulk selectors above and below the rows, Filter, and the rows' body.
		$_GET['post_type'] = 'page';
		$table->prepare_items();
		ob_start();
		$table->display();
		$listing = (string) ob_get_clean();
		unset( $_GET['post_type'] );

		// An untitled page with content, with the Author column hidden in Screen Options, in a fresh table.
		$untitled = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_title'   => '',
				'post_content' => 'Words of an untitled page.',
			]
		);
		update_user_option( get_current_user_id(), 'manageedit-pagecolumnshidden', [ 'author' ] );
		ob_start();
		_get_list_table( 'WP_Posts_List_Table', [ 'screen' => 'edit-page' ] )->single_row( get_post( $untitled ) );
		$plain = (string) ob_get_clean();
		delete_user_option( get_current_user_id(), 'manageedit-pagecolumnshidden' );
		set_current_screen( 'front' );

		$doc = new DOMDocument();
		libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="utf-8"?><div>' . $html . '</div>' );
		libxml_clear_errors();
		$xpath   = new DOMXPath( $doc );
		$class   = static fn( string $name ): string => "contains(concat(' ', normalize-space(@class), ' '), ' " . $name . " ')";
		$actions = '//div[' . $class( Contract::CORE_ROW_ACTIONS ) . ']';
		$row     = '//tr[@id="' . Contract::CORE_ROW_ID . $about . '"]';
		$queries = [
			// The row: its id, its checkbox, and its Title cell with the title link.
			'CORE_ROW_ID'           => $row,
			'CORE_ROW_BOX'          => $row . '//input[@type="checkbox"][@name="' . Contract::CORE_ROW_BOX . '"][@value="' . $about . '"]',
			'CORE_TITLE_COLUMN'     => $row . '/*[' . $class( Contract::CORE_TITLE_COLUMN ) . ']',
			// The title link inside the cell's strong, the title's line, which the Tree view's toggle joins.
			'CORE_ROW_TITLE'        => $row . '/*[' . $class( Contract::CORE_TITLE_COLUMN ) . ']/strong/a[' . $class( Contract::CORE_ROW_TITLE ) . '][.="About"]',
			// Each cell but the checkbox's names its column for small screens: Title, Author, Comments and Date. The Tree view copies them onto its rows.
			'CORE_COLUMN_NAME'      => $row . '/td[@' . Contract::CORE_COLUMN_NAME . '] | ' . $row . '/th[@' . Contract::CORE_COLUMN_NAME . ']',
			// The Bulk Edit form, its Parent field and its save bar.
			'CORE_BULK_EDIT'        => '//*[@id="' . Contract::CORE_BULK_EDIT . '"]//select[@name="' . Contract::CORE_PARENT_FIELD . '"]',
			// The Quick Edit form core's script copies for each row: its Slug, its Parent and its save bar.
			'CORE_SLUG_FIELD'       => '//*[@id="inline-edit"]//input[@name="' . Contract::CORE_SLUG_FIELD . '"]',
			'CORE_PARENT_FIELD'     => '//*[@id="inline-edit"]//select[@name="' . Contract::CORE_PARENT_FIELD . '"]',
			'CORE_SAVE_BAR'         => '//*[@id="inline-edit"]//*[' . $class( Contract::CORE_SAVE_BAR ) . '] | //*[@id="' . Contract::CORE_BULK_EDIT . '"]//*[' . $class( Contract::CORE_SAVE_BAR ) . ']',
			// The row actions, the Trash link in them, and the separator after each action but the last.
			'CORE_ROW_ACTIONS'      => $actions . '/span',
			'CORE_TRASH_ACTION'     => $actions . '/span[' . $class( Contract::CORE_TRASH_ACTION ) . ']/a',
			'CORE_ACTION_SEPARATOR' => $actions . '/span[not(position()=last())]/text()[last()][.="' . Contract::CORE_ACTION_SEPARATOR . '"]',
		];
		$found   = [];
		foreach ( $queries as $name => $query ) {
			$found[ $name ] = $xpath->query( $query )->length;
		}

		$whole = new DOMDocument();
		libxml_use_internal_errors( true );
		$whole->loadHTML( '<?xml encoding="utf-8"?><div>' . $listing . '</div>' );
		libxml_clear_errors();
		$around = [
			// The rows' body, the bulk selectors and the bulk Trash in each, and Filter.
			'CORE_LIST'               => '//tbody[@id="' . Contract::CORE_LIST . '"]/tr[@id="' . Contract::CORE_ROW_ID . $about . '"]',
			'CORE_BULK_ACTION'        => '//select[@name="' . Contract::CORE_BULK_ACTION . '"]',
			'CORE_BULK_ACTION_BOTTOM' => '//select[@name="' . Contract::CORE_BULK_ACTION_BOTTOM . '"]',
			'CORE_BULK_TRASH'         => '//select[@name="' . Contract::CORE_BULK_ACTION . '" or @name="' . Contract::CORE_BULK_ACTION_BOTTOM . '"]/option[@value="' . Contract::CORE_BULK_TRASH . '"]',
			'CORE_FILTER'             => '//input[@type="submit"][@name="' . Contract::CORE_FILTER . '"]',
			// The checkbox column's select-all boxes, in the head and the foot.
			'CORE_CHECK_COLUMN'       => '//*[' . $class( Contract::CORE_CHECK_COLUMN ) . ']/input[@type="checkbox"][starts-with(@id, "' . Contract::CORE_SELECT_ALL . '")]',
			'CORE_SELECT_ALL'         => '//input[@id="' . Contract::CORE_SELECT_ALL . '1" or @id="' . Contract::CORE_SELECT_ALL . '2"]',
		];
		foreach ( $around as $name => $query ) {
			$found[ $name ] = ( new DOMXPath( $whole ) )->query( $query )->length;
		}
		$queries += $around;

		// The classic editor's Slug and Parent boxes, for a page under Company.
		require_once ABSPATH . 'wp-admin/includes/meta-boxes.php';
		ob_start();
		post_slug_meta_box( get_post( $about ) );
		page_attributes_meta_box( get_post( $about ) );
		$boxes = new DOMDocument();
		libxml_use_internal_errors( true );
		$boxes->loadHTML( '<?xml encoding="utf-8"?><div>' . (string) ob_get_clean() . '</div>' );
		libxml_clear_errors();
		$classic = [
			'CORE_SLUG_ID'   => '//input[@id="' . Contract::CORE_SLUG_ID . '"][@value="about"]',
			// Its selected option is Company; "(no parent)" is the empty value.
			'CORE_PARENT_ID' => '//select[@id="' . Contract::CORE_PARENT_ID . '"][option[@selected][@value="' . $company . '"]][option[1][@value=""]]',
		];
		foreach ( $classic as $name => $query ) {
			$found[ $name ] = ( new DOMXPath( $boxes ) )->query( $query )->length;
		}
		$queries += $classic;

		$untitled_row = new DOMDocument();
		libxml_use_internal_errors( true );
		$untitled_row->loadHTML( '<?xml encoding="utf-8"?><div>' . $plain . '</div>' );
		libxml_clear_errors();
		$cells = [
			// Each cell but the checkbox's names its column after the prefix; a hidden column's cell is marked so.
			'CORE_COLUMN'        => '//tr/*[self::td or self::th][starts-with(@class, "' . Contract::CORE_COLUMN . '") or contains(@class, " ' . Contract::CORE_COLUMN . '")]',
			'CORE_HIDDEN_COLUMN' => '//tr/td[' . $class( Contract::CORE_COLUMN . 'author' ) . '][' . $class( Contract::CORE_HIDDEN_COLUMN ) . ']',
		];
		foreach ( $cells as $name => $query ) {
			$found[ $name ] = ( new DOMXPath( $untitled_row ) )->query( $query )->length;
		}
		$queries += $cells;

		// Names only core's Quick Edit script makes: found in its source, as each is written there.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Core's own script file.
		$script  = (string) file_get_contents( ABSPATH . 'wp-admin/js/inline-edit-post.js' );
		$written = [
			// The × button of each page in Bulk Edit's list.
			'CORE_BULK_REMOVE'    => '/class="[^"]*\b' . preg_quote( Contract::CORE_BULK_REMOVE, '/' ) . '\b[^"]*"/',
			// The method that opens Bulk Edit, and the call to it on Apply.
			'CORE_SET_BULK'       => '/\b' . preg_quote( Contract::CORE_SET_BULK, '/' ) . '\s*(?::\s*function\b|\(\))/',
			// The class the script gives the Bulk Edit and Quick Edit forms it opens.
			'CORE_OPEN_EDITOR'    => "/\\.addClass\\(\\s*'" . preg_quote( Contract::CORE_OPEN_EDITOR, '/' ) . "'\\s*\\)/",
			// The methods that open a row's Quick Edit and read its post ID.
			'CORE_QUICK_EDIT'     => '/\b' . preg_quote( Contract::CORE_QUICK_EDIT, '/' ) . '\s*:\s*function\b/',
			'CORE_GET_ID'         => '/\b' . preg_quote( Contract::CORE_GET_ID, '/' ) . '\s*:\s*function\b/',
			// The id the form's copy gets, before the post ID.
			'CORE_QUICK_EDIT_ROW' => "/'id',\\s*'" . preg_quote( Contract::CORE_QUICK_EDIT_ROW, '/' ) . "'\\s*\\+\\s*id\\b/",
			// The save's Ajax action and its post ID.
			'CORE_QUICK_SAVE'     => "/\\baction:\\s*'" . preg_quote( Contract::CORE_QUICK_SAVE, '/' ) . "'/",
			'CORE_POST_ID'        => '/\b' . preg_quote( Contract::CORE_POST_ID, '/' ) . ':\s*id\b/',
		];
		foreach ( $written as $name => $pattern ) {
			$found[ $name ] = (int) preg_match_all( $pattern, $script );
		}
		$queries += $written;

		// Names core's admin templates and post.js print, found in their source, as each is written there.
		$sources   = [
			'edit'     => 'wp-admin/edit.php',
			'advanced' => 'wp-admin/edit-form-advanced.php',
			'boxes'    => 'wp-admin/includes/meta-boxes.php',
			'post'     => 'wp-admin/js/post.js',
		];
		$templates = [
			'CORE_LIST_FORM'     => [ 'edit', '/<form id="' . preg_quote( Contract::CORE_LIST_FORM, '/' ) . '" method="get">/' ],
			'CORE_HEADER_END'    => [ 'edit', '/<hr class="' . preg_quote( Contract::CORE_HEADER_END, '/' ) . '">/' ],
			// The updated notice's id, given to wp_admin_notice().
			'CORE_MESSAGE'       => [ 'edit', "/'id'\\s*=>\\s*'" . preg_quote( Contract::CORE_MESSAGE, '/' ) . "'/" ],
			'CORE_WRAP'          => [ 'edit', '/<div class="' . preg_quote( Contract::CORE_WRAP, '/' ) . '">/' ],
			// The search's "Search results for", which the Tree view's way back joins.
			'CORE_SUBTITLE'      => [ 'edit', '/<span class="' . preg_quote( Contract::CORE_SUBTITLE, '/' ) . '">/' ],
			'CORE_EDIT_FORM'     => [ 'advanced', '/<form name="post"[^>]* id="' . preg_quote( Contract::CORE_EDIT_FORM, '/' ) . '"/' ],
			'CORE_PREVIEW_FIELD' => [ 'boxes', '/<input type="hidden" name="wp-preview" id="' . preg_quote( Contract::CORE_PREVIEW_FIELD, '/' ) . '" value="" \/>/' ],
			// Preview Changes writes it into the preview field before it submits the form.
			'CORE_PREVIEW_VALUE' => [ 'post', "/\\\$previewField\\.val\\(\\s*'" . preg_quote( Contract::CORE_PREVIEW_VALUE, '/' ) . "'\\s*\\)/" ],
		];
		foreach ( $templates as $name => [ $file, $pattern ] ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Core's own source file.
			$found[ $name ]   = (int) preg_match_all( $pattern, (string) file_get_contents( ABSPATH . $sources[ $file ] ) );
			$queries[ $name ] = $pattern;
		}

		$this->assertSame(
			[
				'CORE_ROW_ID'             => 1,
				'CORE_ROW_BOX'            => 1,
				'CORE_TITLE_COLUMN'       => 1,
				'CORE_ROW_TITLE'          => 1,
				'CORE_COLUMN_NAME'        => 4,
				'CORE_BULK_EDIT'          => 1,
				'CORE_SLUG_FIELD'         => 1,
				'CORE_PARENT_FIELD'       => 1,
				'CORE_SAVE_BAR'           => 2,
				'CORE_ROW_ACTIONS'        => 5,
				'CORE_TRASH_ACTION'       => 1,
				'CORE_ACTION_SEPARATOR'   => 4,
				'CORE_LIST'               => 1,
				'CORE_BULK_ACTION'        => 1,
				'CORE_BULK_ACTION_BOTTOM' => 1,
				'CORE_BULK_TRASH'         => 2,
				'CORE_FILTER'             => 1,
				'CORE_CHECK_COLUMN'       => 2,
				'CORE_SELECT_ALL'         => 2,
				'CORE_SLUG_ID'            => 1,
				'CORE_PARENT_ID'          => 1,
				'CORE_COLUMN'             => 4,
				'CORE_HIDDEN_COLUMN'      => 1,
				'CORE_BULK_REMOVE'        => 1,
				'CORE_SET_BULK'           => 2,
				'CORE_OPEN_EDITOR'        => 2,
				'CORE_QUICK_EDIT'         => 1,
				'CORE_GET_ID'             => 1,
				'CORE_QUICK_EDIT_ROW'     => 1,
				'CORE_QUICK_SAVE'         => 1,
				'CORE_POST_ID'            => 1,
				'CORE_LIST_FORM'          => 1,
				'CORE_HEADER_END'         => 1,
				'CORE_MESSAGE'            => 1,
				'CORE_WRAP'               => 1,
				'CORE_SUBTITLE'           => 1,
				'CORE_EDIT_FORM'          => 1,
				'CORE_PREVIEW_FIELD'      => 1,
				'CORE_PREVIEW_VALUE'      => 1,
			],
			$found,
			'Each name the scripts read from core\'s markup, found where they read it; the row actions are Edit, Quick Edit, Trash, View and View subpages, with a separator after all but the last.'
		);
		$this->assertSame( 1, $xpath->query( $actions . '/span[' . $class( Contract::ACTION_SUBPAGES ) . ']/a' )->length, 'View subpages sits among them under its own key.' );
		$names = array_keys( array_filter( ( new ReflectionClass( Contract::class ) )->getConstants(), static fn( string $name ): bool => str_starts_with( $name, 'CORE_' ), ARRAY_FILTER_USE_KEY ) );
		sort( $names );
		$checked = array_keys( $queries );
		sort( $checked );
		$this->assertSame( $names, $checked, 'Every core name in the contract is looked for in core\'s markup.' );
	}
}
