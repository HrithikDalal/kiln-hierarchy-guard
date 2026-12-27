<?php
/**
 * Tests for the plugin's setup and for rules that apply to all of its code.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Admin\Contract;
use KilnHierarchyGuard\Admin\Redirect_Edit;
use KilnHierarchyGuard\Admin\Settings_Page;
use KilnHierarchyGuard\Admin\Tree_View;
use KilnHierarchyGuard\Batch\Queue;
use KilnHierarchyGuard\Compat\Yoast;
use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Meta_Guard;
use KilnHierarchyGuard\Plugin;
use KilnHierarchyGuard\Recent_Records;
use KilnHierarchyGuard\Redirects\Pairs;
use KilnHierarchyGuard\Redirects\Records;
use KilnHierarchyGuard\Redirects\Server;
use KilnHierarchyGuard\Root_List;
use KilnHierarchyGuard\Settings;
use KilnHierarchyGuard\Subtree;
use KilnHierarchyGuard\Trash\Change_Log;
use KilnHierarchyGuard\Trash\Operations;
use WP_UnitTestCase;

/**
 * @covers \KilnHierarchyGuard\Plugin
 */
final class PluginTest extends WP_UnitTestCase {

	public function test_plugin_is_loaded(): void {
		$this->assertTrue( defined( 'KILN_HIERARCHY_GUARD_VERSION' ) );
		$this->assertSame( '1.1.0', KILN_HIERARCHY_GUARD_VERSION );
		$this->assertInstanceOf( Plugin::class, Plugin::instance() );
		$this->assertSame( Plugin::instance(), Plugin::instance() );
	}

	public function test_a_site_is_set_up_once_per_version_and_a_fresh_one_schedules_nothing(): void {
		delete_option( Plugin::VERSION_OPTION );
		wp_clear_scheduled_hook( Recent_Records::REBUILD_HOOK );
		wp_clear_scheduled_hook( Queue::WATCHDOG );

		Plugin::maybe_upgrade();

		$this->assertSame( KILN_HIERARCHY_GUARD_VERSION, get_option( Plugin::VERSION_OPTION ) );
		$this->assertFalse( wp_next_scheduled( Recent_Records::REBUILD_HOOK ), 'No entry, so no rebuild.' );
		$this->assertFalse( wp_next_scheduled( Queue::WATCHDOG ), 'No job, so no watchdog.' );
		$queries = get_num_queries();
		Plugin::maybe_upgrade();
		$this->assertSame( $queries, get_num_queries(), 'Set up already: an autoloaded read.' );
	}

	public function test_activation_sets_the_site_up(): void {
		$root = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$jobs = new Queue();
		$jobs->save( Operations::new_job( Operations::TYPE_REPARENT, $root, 'page', 0, [ 'to' => 0 ] ) );
		delete_option( Plugin::VERSION_OPTION );
		wp_clear_scheduled_hook( Queue::WATCHDOG );

		do_action( 'activate_' . plugin_basename( KILN_HIERARCHY_GUARD_FILE ), false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.

		$this->assertNotFalse( wp_next_scheduled( Queue::WATCHDOG ), 'The job waiting from before is resumed.' );
		$this->assertSame( KILN_HIERARCHY_GUARD_VERSION, get_option( Plugin::VERSION_OPTION ) );
		$jobs->delete( $root );
		wp_clear_scheduled_hook( Queue::WATCHDOG );
	}

	public function test_an_update_schedules_the_rebuild_a_site_with_entries_needs(): void {
		$page = self::factory()->post->create( [ 'post_type' => 'page' ] );
		Meta_Guard::writing( static fn() => add_post_meta( $page, Ledger::key( 'page', 'old' ), 'old', true ) );
		wp_clear_scheduled_hook( Recent_Records::REBUILD_HOOK );
		update_option( Plugin::VERSION_OPTION, '0.0.1', true );

		Plugin::maybe_upgrade();

		$this->assertNotFalse( wp_next_scheduled( Recent_Records::REBUILD_HOOK ) );
		$this->assertSame( KILN_HIERARCHY_GUARD_VERSION, get_option( Plugin::VERSION_OPTION ) );
	}

	public function test_a_subsite_is_set_up_again_after_the_plugin_is_network_activated_again(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only: run with npm run test:php:multisite.' );
		}
		$root = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$jobs = new Queue();
		$jobs->save( Operations::new_job( Operations::TYPE_REPARENT, $root, 'page', 0, [ 'to' => 0 ] ) );
		Plugin::setup();
		wp_clear_scheduled_hook( Queue::WATCHDOG );

		Plugin::maybe_upgrade();
		$this->assertFalse( wp_next_scheduled( Queue::WATCHDOG ), 'Same version, same network activation: nothing to do.' );

		$again = static fn(): array => [ plugin_basename( KILN_HIERARCHY_GUARD_FILE ) => 1700000000 ];
		add_filter( 'pre_site_option_active_sitewide_plugins', $again );
		Plugin::maybe_upgrade();
		remove_filter( 'pre_site_option_active_sitewide_plugins', $again );

		$this->assertNotFalse( wp_next_scheduled( Queue::WATCHDOG ), 'The job waiting here is resumed.' );
		$this->assertSame( 1700000000, (int) get_option( Plugin::NETWORK_OPTION ) );
		$jobs->delete( $root );
		wp_clear_scheduled_hook( Queue::WATCHDOG );
	}

	/**
	 * Deactivation on one site and on the whole network.
	 *
	 * @return array<string,array{0:bool}>
	 */
	public static function deactivations(): array {
		return [
			'on one site'           => [ false ],
			'for the whole network' => [ true ],
		];
	}

	/**
	 * @dataProvider deactivations
	 *
	 * @param bool $network_wide Whether the plugin is deactivated for the network.
	 */
	public function test_deactivation_clears_the_events_of_the_sites_it_covers( bool $network_wide ): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only: run with npm run test:php:multisite.' );
		}
		$hooks = [ Queue::HOOK, Queue::WATCHDOG, Recent_Records::REBUILD_HOOK, Yoast::HOOK ];
		$here  = get_current_blog_id();
		$sites = [ $here, self::factory()->blog->create(), self::factory()->blog->create() ];
		foreach ( $sites as $site ) {
			switch_to_blog( $site );
			foreach ( $hooks as $hook ) {
				wp_schedule_single_event( time() + HOUR_IN_SECONDS, $hook );
			}
			wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'hg_test_other_event' );
			restore_current_blog();
		}

		do_action( 'deactivate_' . plugin_basename( KILN_HIERARCHY_GUARD_FILE ), $network_wide ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.

		$this->assertSame( $here, get_current_blog_id() );
		foreach ( $sites as $site ) {
			switch_to_blog( $site );
			$left = array_values( array_filter( $hooks, 'wp_next_scheduled' ) );
			$this->assertSame( $network_wide || $here === $site ? [] : $hooks, $left, "Site {$site}." );
			$this->assertNotFalse( wp_next_scheduled( 'hg_test_other_event' ), 'Another plugin’s event stays.' );
			restore_current_blog();
		}
	}

	public function test_an_integration_can_reach_and_unhook_the_plugin_s_own_objects(): void {
		$server = Plugin::instance()->get( Server::class );

		$this->assertInstanceOf( Server::class, $server );
		$this->assertSame( $server, Plugin::instance()->get( '\\' . Server::class ), 'With or without the leading backslash.' );
		$this->assertSame( Server::PRIORITY, has_action( 'template_redirect', [ $server, 'maybe_redirect' ] ) );
		$this->assertTrue( remove_action( 'template_redirect', [ $server, 'maybe_redirect' ], Server::PRIORITY ) );
		add_action( 'template_redirect', [ $server, 'maybe_redirect' ], Server::PRIORITY );
		$this->assertInstanceOf( Ledger::class, Plugin::instance()->get( Ledger::class ) );
	}

	public function test_asking_for_a_class_the_plugin_has_no_object_of_says_so_in_development(): void {
		$this->setExpectedIncorrectUsage( 'KilnHierarchyGuard\\Plugin::get' );

		$this->assertNull( Plugin::instance()->get( 'KilnHierarchyGuard\\Redirects\\Sever' ), 'Null, as the signature says, with a notice naming the class.' );
	}

	public function test_every_public_hook_says_since_when(): void {
		$public    = [];
		$seen      = [];
		$elsewhere = 0;
		// The plugin's internal actions, keyed to the class that documents them.
		$internal = [
			"'kiln_hierarchy_guard_list_script'" => 'List_Table',
			"'kiln_hierarchy_guard_tree_script'" => 'Tree_View',
		];
		$root     = dirname( __DIR__, 2 ) . '/includes';
		$files    = [ dirname( __DIR__, 2 ) . '/kiln-hierarchy-guard.php' ];
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			$files[] = $file->getPathname();
		}
		foreach ( $files as $path ) {
			$code  = (string) file_get_contents( $path );
			$class = basename( $path, '.php' );
			preg_match_all( '#\b(?:apply_filters|do_action)(?:_ref_array|_deprecated)?\(\s*([^,)]+?)\s*[,)]#', $code, $calls, PREG_OFFSET_CAPTURE );
			foreach ( $calls[1] as [ $hook, $offset ] ) {
				$seen[] = $hook;
				// Find the docblock directly above the call.
				$before = substr( $code, 0, $offset );
				$end    = (int) strrpos( $before, '*/' );
				$doc    = substr( $before, (int) strrpos( substr( $before, 0, $end ), '/**' ), $end );
				$above  = 1 === preg_match( '#\A[ \t]*\n[^\n;{}]*\z#', substr( $before, $end + 2 ) );
				if ( isset( $internal[ $hook ] ) ) {
					$this->assertTrue( $above && str_contains( $doc, $internal[ $hook ] === $class ? '@internal' : 'This action is documented in includes/KilnHierarchyGuard/Admin/' . $internal[ $hook ] . '.php' ), $class . ' marks ' . $hook . ' internal, or points at the docblock that does.' );
					continue;
				}
				if ( 1 !== preg_match( "#^'(kiln_hierarchy_guard_[a-z_]+)'$#", $hook, $name ) ) {
					continue;
				}
				$this->assertTrue( $above, $name[1] . ' has a docblock right above it.' );
				if ( str_contains( $doc, 'is documented in' ) ) {
					++$elsewhere;
					$this->assertSame( 'kiln_hierarchy_guard_children_reparented', $name[1], 'Only the restore\'s second call refers to another docblock.' );
					continue;
				}
				$this->assertStringContainsString( '@since 1.0.0', $doc, $name[1] );
				$public[] = $name[1];
			}
		}

		sort( $public );
		$this->assertSame(
			[
				'kiln_hierarchy_guard_batch_threshold',
				'kiln_hierarchy_guard_children_reparented',
				'kiln_hierarchy_guard_core_call_threshold',
				'kiln_hierarchy_guard_count_cap',
				'kiln_hierarchy_guard_default_trash_policy',
				'kiln_hierarchy_guard_job_finished',
				'kiln_hierarchy_guard_max_segments',
				'kiln_hierarchy_guard_post_types',
				'kiln_hierarchy_guard_redirect_providers',
				'kiln_hierarchy_guard_redirect_status',
				'kiln_hierarchy_guard_redirect_url',
				'kiln_hierarchy_guard_should_record',
				'kiln_hierarchy_guard_trash_policy',
			],
			$public,
			'The 13 public hooks, each documented once.'
		);
		$this->assertSame( 1, $elsewhere );

		// Hooks of core and the plugin's internal actions, with the number of calls.
		$others = array_count_values( array_diff( $seen, array_map( static fn( string $hook ): string => "'{$hook}'", $public ), [ "'kiln_hierarchy_guard_children_reparented'" ] ) );
		ksort( $others );
		$this->assertSame(
			[
				'"edit_{$post_type}_per_page"'       => 1,
				"'edit_posts_per_page'"              => 1,
				"'editable_slug'"                    => 1,
				"'kiln_hierarchy_guard_list_script'" => 6,
				"'kiln_hierarchy_guard_tree_script'" => 1,
				"'the_title'"                        => 1,
				"'wp_check_post_lock_window'"        => 1,
			],
			$others
		);
	}

	public function test_every_level_by_level_walk_stops_at_the_one_named_depth_limit(): void {
		$named = 0;
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/includes', \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			$code = (string) file_get_contents( $file->getPathname() );
			$this->assertSame( 0, preg_match( '/\$depth\s*<=?\s*\d/', $code ), $file->getFilename() . ' bounds a walk with a bare number.' );
			$named += preg_match_all( '/\$depth < (?:Subtree|self)::WALK_DEPTH\b/', $code );
		}
		$this->assertSame( 9, $named, 'The subtree counts and walks, the published pages below a page, the pages above a published one, the search\'s parent paths, the batch resolver\'s ancestors, the pairs\' levels, and the levels and paths of the list of all redirects.' );
		$this->assertSame( 50, Subtree::WALK_DEPTH );
	}

	public function test_a_record_s_hash_is_worked_out_in_one_place(): void {
		$counted = self::calls( [ 'md5', 'hash', 'sha1', 'crc32' ] );

		$this->assertSame(
			[
				'Former_Paths::key calls hash'  => 1,
				'Ledger::hash calls md5'        => 1,
				'Ledger::holders calls hash'    => 1,
				'Ledger::key calls hash'        => 1,
				'Ledger::target calls hash'     => 1,
				'Ledger::target_key calls hash' => 1,
				'Pairs::cached calls md5'       => 1,
				'Records::find calls hash'      => 1,
				'Records::id calls hash'        => 1,
			],
			$counted,
			'Ledger::hash() is the one md5 of a type and path, read by the three keys, the two cache keys, and the record IDs and their check. The one other md5, the pairs\' cache key, hashes the permalink structure.'
		);
	}

	public function test_the_redirect_codes_are_written_only_in_overrides(): void {
		$found = [];
		self::each_token(
			static function ( array $tokens, int $i, string $owner, string $method ) use ( &$found ): void {
				$token = $tokens[ $i ];
				if ( is_array( $token ) && in_array( $token[0], [ T_LNUMBER, T_CONSTANT_ENCAPSED_STRING ], true ) && in_array( trim( $token[1], '\'"' ), [ '301', '302' ], true ) ) {
					$at           = $method . ' ' . $token[1];
					$found[ $at ] = ( $found[ $at ] ?? 0 ) + 1;
				}
			}
		);
		ksort( $found );

		$this->assertSame(
			[
				'Overrides::CODE_301 301' => 1,
				'Overrides::CODE_302 302' => 1,
				// Status codes in the check of the kiln_hierarchy_guard_redirect_status filter.
				'Server::status_for 301'  => 2,
				'Server::status_for 302'  => 1,
			],
			$found,
			'Overrides names the codes; the Edit view, the Code column, the resolver, the pairs, the CSV and the server read its constants.'
		);
	}

	public function test_who_manages_the_plugin_is_written_once(): void {
		$found = [];
		self::each_token(
			static function ( array $tokens, int $i, string $owner, string $method ) use ( &$found ): void {
				$token = $tokens[ $i ];
				if ( is_array( $token ) && in_array( $token[0], [ T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE ], true ) && str_contains( $token[1], 'manage_options' ) ) {
					$at           = $method . ' ' . $token[1];
					$found[ $at ] = ( $found[ $at ] ?? 0 ) + 1;
				}
			}
		);
		ksort( $found );

		$this->assertSame(
			[ "Settings_Page::CAPABILITY 'manage_options'" => 1 ],
			$found,
			'The page, the Plugins row link, the Redirects tab\'s actions, the Settings tab\'s save, the nudge, the policy link and the REST message all read Settings_Page::CAPABILITY.'
		);
	}

	public function test_the_post_types_on_offer_are_read_in_one_place(): void {
		$this->assertSame( [ 'Post_Types::candidates calls get_post_types' => 1 ], self::calls( [ 'get_post_types' ] ), 'The Settings tab, its save and the supported list all ask Post_Types::candidates().' );
	}

	public function test_which_statuses_are_live_is_written_once(): void {
		$found = [];
		self::each_token(
			static function ( array $tokens, int $i, string $owner, string $method ) use ( &$found ): void {
				$token = $tokens[ $i ];
				if ( is_array( $token ) && in_array( $token[0], [ T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE ], true ) && 1 === preg_match( '/auto-draft|\binherit\b|NOT IN/i', $token[1] ) ) {
					$found[] = $method . ' ' . $token[1];
				}
			}
		);

		$this->assertSame(
			[
				"Yoast::with_children  c WHERE c.post_parent = p.ID AND c.post_type <> 'revision' AND c.post_status <> 'auto-draft' )",
				"Pairs_Blocks::rows ' ) AND post_type = %s AND post_status NOT IN ( '",
				"Subtree::NOT_LIVE 'auto-draft'",
				"Subtree::NOT_LIVE 'inherit'",
				// Queries for posts that are neither in the Trash nor in an internal status, in file order.
				"Subtree::unpublished_children \" ) AND post_type = %s AND ( post_status <> 'publish' OR ID = %d ) AND post_status NOT IN ( \"",
				'Subtree::live_children  WHERE post_parent = %d AND post_type = %s AND post_status NOT IN ( ',
				"Subtree::without_live_parent ' ) ) AND p.post_type = %s AND p.post_status NOT IN ( '",
				'Subtree::children_to_trash  WHERE post_parent = %d AND post_type = %s AND ID > %d AND ( post_status NOT IN ( ',
				'Subtree::count_live_children  WHERE post_parent = %d AND post_type = %s AND post_status NOT IN ( ',
				"Subtree::count_live_below ' ) AND post_type = %s AND post_status NOT IN ( '",
				'Subtree::with_live_children  c WHERE c.post_parent = p.ID AND c.post_type = %s AND c.post_status NOT IN ( ',
				'Subtree::child_counts  WHERE post_parent = %d AND post_type = %s AND post_status NOT IN ( ',
				"Subtree::children_read ' ) AND post_type = %s AND post_status NOT IN ( '",
			],
			$found,
			'Subtree::NOT_LIVE is the one place the statuses are named; the queries and the pairs\' rows pass them as prepared values, one %s each, and is_live() reads them. The one exception is Yoast\'s own rule, not liveness: which children it keeps indexables for.'
		);
	}

	public function test_which_page_a_redirect_is_served_to_is_decided_once(): void {
		$reads = [];
		self::each_token(
			static function ( array $tokens, int $i, string $owner, string $method ) use ( &$reads ): void {
				$token = $tokens[ $i ];
				if ( is_array( $token ) && T_STRING === $token[0] && in_array( $token[1], [ 'is_post_publicly_viewable', 'has_trashed_segment' ], true ) ) {
					$reads[ $method ][ $token[1] ] = true;
				}
			}
		);

		$this->assertSame(
			[ 'Rules::accepts' ],
			array_keys( array_filter( $reads, static fn( array $read ): bool => 2 === count( $read ) ) ),
			'Rules::accepts() is the one rule for a page a redirect may be sent to, viewable by anyone and not under the Trash; the Redirects tab\'s statuses and the Edit view read it.'
		);
	}

	public function test_what_follows_from_the_switches_that_stop_the_server_reads_their_one_owner(): void {
		$reads = [];
		self::each_token(
			static function ( array $tokens, int $i, string $owner, string $method ) use ( &$reads ): void {
				$token = $tokens[ $i ];
				if ( in_array( $method, [ 'Notices::setup_url', 'Settings_Page::mode_notices' ], true ) && is_array( $token ) && T_STRING === $token[0] && in_array( $token[1], [ 'serve_redirects', 'pretty', 'switch_refusal', 'switch_refusals' ], true ) ) {
					$reads[] = $method . ' ' . $token[1];
				}
			}
		);

		$this->assertSame(
			[
				'Notices::setup_url switch_refusals',
				'Settings_Page::mode_notices switch_refusals',
			],
			$reads,
			'Server::switch_refusals() lists every switch that stops the server; where "Set up redirects" leads and the Redirects tab\'s notices follow each one it lists.'
		);
	}

	public function test_the_root_list_its_overrides_and_the_newest_records_are_written_only_by_their_owners_through_the_option_writer(): void {
		$this->assertSame(
			[
				"Recent_Records::OPTION uses 'kiln_hierarchy_guard_recent_records'"       => 1,
				'Recent_Records::names_any get_option Recent_Records::OPTION'        => 1,
				'Recent_Records::newest get_option Recent_Records::OPTION'           => 1,
				'Recent_Records::rebuild Option_Writer::apply Recent_Records::OPTION' => 1,
				'Recent_Records::write Option_Writer::apply Recent_Records::OPTION'  => 1,
				"Root_List::OPTION uses 'kiln_hierarchy_guard_root_paths'"                => 1,
				"Root_List::TARGETS uses 'kiln_hierarchy_guard_root_targets'"             => 1,
				'Root_List::add Option_Writer::apply Root_List::OPTION'              => 1,
				'Root_List::any Option_Writer::stored Root_List::OPTION'             => 1,
				'Root_List::drop_targets Option_Writer::apply Root_List::TARGETS'    => 1,
				'Root_List::holds_now Option_Writer::apply Root_List::OPTION'    => 1,
				'Root_List::lookup_paths self::looked_up Root_List::OPTION'          => 1,
				'Root_List::lookup_target self::looked_up Root_List::TARGETS'        => 1,
				'Root_List::paths Option_Writer::stored Root_List::OPTION'           => 1,
				'Root_List::remove Option_Writer::apply Root_List::OPTION'           => 1,
				'Root_List::set_target Option_Writer::apply Root_List::TARGETS'      => 1,
				'Root_List::target Option_Writer::stored Root_List::TARGETS'         => 1,
			],
			self::option_uses(),
			'Root_List and Recent_Records each write their options only through Option_Writer::apply(), which reads the row as stored before it writes; every other use is a read: the root list\'s through Option_Writer::stored(), which keeps no failed read, directly or for the old-URL lookup, the newest records\' through get_option().'
		);
	}

	/**
	 * Counts the uses of the options that Option_Writer writes, by method and
	 * called function.
	 *
	 * @return array<string,int> "Class::method call name" => uses.
	 */
	private static function option_uses(): array {
		$options = [
			Root_List::OPTION      => 'Root_List::OPTION',
			Root_List::TARGETS     => 'Root_List::TARGETS',
			Recent_Records::OPTION => 'Recent_Records::OPTION',
		];
		$found   = [];
		self::each_token(
			static function ( array $tokens, int $i, string $owner, string $method ) use ( $options, &$found ): void {
				$name = self::option_named_at( $tokens, $i, $owner, $options );
				if ( null === $name ) {
					return;
				}
				// The class name is two tokens before the constant.
				$at           = $method . ' ' . self::called_with( $tokens, str_starts_with( $name, "'" ) ? $i : $i - 2 ) . ' ' . $name;
				$found[ $at ] = ( $found[ $at ] ?? 0 ) + 1;
			}
		);
		ksort( $found );
		return $found;
	}

	/**
	 * Returns the constant of the option that a token refers to, or null.
	 *
	 * @param array<int,mixed>     $tokens  Tokens of the file.
	 * @param int                  $i       Index of the token.
	 * @param string               $owner   Class name.
	 * @param array<string,string> $options Constants, keyed by option name.
	 * @return string|null
	 */
	private static function option_named_at( array $tokens, int $i, string $owner, array $options ): ?string {
		$token = $tokens[ $i ];
		if ( is_array( $token ) && in_array( $token[0], [ T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE ], true ) ) {
			foreach ( array_keys( $options ) as $option ) {
				if ( str_contains( $token[1], $option ) ) {
					return "'" . $option . "'";
				}
			}
			return null;
		}
		if ( ! is_array( $token ) || T_STRING !== $token[0] || '::' !== self::text_at( $tokens, $i - 1 ) ) {
			return null;
		}
		$class = self::text_at( $tokens, $i - 2 );
		$class = in_array( strtolower( $class ), [ 'self', 'static' ], true ) ? $owner : substr( (string) strrchr( '\\' . $class, '\\' ), 1 );
		$name  = $class . '::' . $token[1];
		return in_array( $name, $options, true ) ? $name : null;
	}

	/**
	 * Returns the function whose first argument starts at the given token, or
	 * "uses".
	 *
	 * @param array<int,mixed> $tokens Tokens of the file.
	 * @param int              $start  Index of the first token of the argument.
	 * @return string
	 */
	private static function called_with( array $tokens, int $start ): string {
		if ( '(' !== self::text_at( $tokens, $start - 1 ) ) {
			return 'uses';
		}
		$callee = self::text_at( $tokens, $start - 2 );
		return '::' === self::text_at( $tokens, $start - 3 ) ? self::text_at( $tokens, $start - 4 ) . '::' . $callee : $callee;
	}

	public function test_each_closed_set_s_values_are_written_only_where_its_constants_are_declared(): void {
		$this->assertSame(
			[
				// Names of script bundles.
				"Assets::enqueue_admin 'classic'"          => 1,
				"Assets::enqueue_editor 'editor'"          => 1,
				// Core's screen base of the Pages list.
				"Assets::enqueue_list_table 'edit'"        => 1,
				// Name of a script bundle.
				"Assets::enqueue_list_table 'tree'"        => 1,
				// Core's post status or trash action.
				"Batch_Resolver::fold_rows 'trash'"        => 2,
				// Array key.
				"Batch_Resolver::holders 'trashed'"        => 1,
				// Array key.
				"Batch_Resolver::ledger_facts 'trashed'"   => 1,
				// Core's post status or action, here and below unless another comment follows.
				"Change_Listener::on_post_updated 'trash'" => 2,
				"Change_Listener::on_status_changed 'trash'" => 2,
				"Change_Listener::record_on_children 'trash'" => 1,
				// Array keys of the counts.
				"Change_Log::COUNT_KEYS 'moved'"           => 1,
				"Change_Log::COUNT_KEYS 'trashed'"         => 1,
				// Core's names for its Trash action and Quick Edit.
				"Contract::CORE_BULK_TRASH 'trash'"        => 1,
				"Contract::CORE_QUICK_EDIT 'edit'"         => 1,
				"Contract::CORE_TRASH_ACTION 'trash'"      => 1,
				// Request argument for the ID of a record.
				"Contract::PARAM_REDIRECT 'redirect'"      => 1,
				// Name of an export format.
				"Csv::row 'plain'"                         => 1,
				// Argument of the REST route.
				"Hierarchy_Controller::routes 'tree'"      => 1,
				"Hierarchy_Controller::trashable 'trash'"  => 1,
				"Ledger::answer 'trash'"                   => 1,
				"Ledger::newest_in_trash 'trash'"          => 1,
				"List_Table::count_parts 'trash'"          => 1,
				"List_Table::parent_name 'trash'"          => 1,
				"List_Table::screen_counts 'trash'"        => 1,
				"List_Table::trail 'trash'"                => 1,
				// Array key.
				"Mover::move 'moved'"                      => 2,
				// Core's request argument for its trash message.
				"Notices::core_message 'trashed'"          => 1,
				"Notices::core_slot 'trashed'"             => 1,
				"Notices::first_sentence 'trashed'"        => 1,
				// Core's screen base of the Pages list.
				"Notices::render 'edit'"                   => 1,
				"Operations::bring_back 'trash'"           => 1,
				"Operations::restore_row 'trash'"          => 1,
				"Operations::step_reparent 'trash'"        => 1,
				"Operations::step_restore 'trash'"         => 1,
				"Operations::step_trash_children 'trash'"  => 1,
				"Operations::trash_child 'trash'"          => 1,
				"Operations::trash_level 'trash'"          => 1,
				"Operations::untrash_child 'trash'"        => 1,
				// Core's post status.
				"Overview::lock_holder 'trash'"            => 1,
				"Overview::ref 'trash'"                    => 1,
				// Core's CSS class for posts of other authors.
				"Overview::row_classes 'other'"            => 1,
				"Overview::trash_link 'trash'"             => 1,
				"Pairs_Blocks::live_target 'trash'"        => 1,
				"Pairs_Blocks::trash_blocks 'trash'"       => 1,
				// Core's post status, which is part of the slug in the Trash.
				"Paths::trashed_slug 'trash'"              => 1,
				// Method name.
				"Processor::register 'handle'"             => 1,
				// Field of each redirect plugin.
				"Providers::all 'active'"                  => 7,
				"Records::page_reason 'trash'"             => 1,
				"Records::reachable 'trash'"               => 1,
				"Request::loop 'trash'"                    => 1,
				// Core's bulk actions.
				"Request::read 'edit'"                     => 1,
				"Request::read 'trash'"                    => 1,
				// Kinds of rewrite rules, which are a separate set of values.
				"Rules::KIND_NONE 'none'"                  => 1,
				"Rules::KIND_OTHER 'other'"                => 1,
				"Rules::holder_base 'trash'"               => 1,
				"Special_Pages::stayed 'trash'"            => 1,
				// Core's post status.
				"Subtree::NOT_LIVE 'trash'"                => 1,
				"Subtree::trashed_above 'trash'"           => 1,
				"Trash_Handler::leaves_changed_urls 'trash'" => 1,
				"Trash_Handler::on_transition 'trash'"     => 2,
				// Query argument of the Tree view.
				"Tree_View::VIEW 'tree'"                   => 1,
				"Tree_View::chain 'trash'"                 => 1,
			],
			self::set_literals_outside_their_owners(),
			'Each value of a closed set is written once, as its constant; every other literal that spells one is counted here, by method.'
		);
	}

	public function test_each_name_the_scripts_read_is_written_only_in_the_contract(): void {
		$this->assertContains( 'data-kiln-hierarchy-guard-confirm', self::contract_names(), 'The guard reads the names Contract declares.' );
		$this->assertContains( 'kiln_hierarchy_guard_under', self::contract_names(), 'And those it takes from another class.' );
		$this->assertArrayHasKey( 'List_Table::QUERY_VAR', self::contract_owners(), 'Whose own declaration is the one literal.' );
		$this->assertNotContains( 'inline-edit-save', self::contract_names(), 'Core’s own names are core’s.' );
		$this->assertSame(
			[
				// Names with the same value as the key of the Hierarchy column.
				"Ledger::CACHE_GROUP 'kiln_hierarchy_guard'" => 1,
				// Job type with the same value as the trash policy.
				"Operations::TYPE_TRASH 'trash_children'" => 1,
				// Redirect status with the same value as the reason for an unresolved row.
				"Records::STATUS_IN_USE 'in_use'"         => 1,
				"Settings::GROUP 'kiln_hierarchy_guard'"  => 1,
				"Settings_Page::SECTION 'kiln_hierarchy_guard'" => 1,
				// Request field that is read where its nonce is checked.
				"Trash_Choice::chosen 'kiln_hierarchy_guard_policy'" => 2,
			],
			self::contract_names_outside_the_contract(),
			'Each class, data attribute, argument and key the server prints for the scripts is written once, where it is declared, and printed through its constant; the other literals that spell one are counted here, by method.'
		);
	}

	/**
	 * Counts the strings that contain a name of the Contract class, except in the
	 * declaration of that name.
	 *
	 * @return array<string,int> "Class::method 'name'" => uses.
	 */
	private static function contract_names_outside_the_contract(): array {
		$names  = self::contract_names();
		$owners = self::contract_owners();
		$found  = [];
		self::each_token(
			static function ( array $tokens, int $i, string $owner, string $method ) use ( $names, $owners, &$found ): void {
				$token = $tokens[ $i ];
				if ( ! is_array( $token ) || ! in_array( $token[0], [ T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE ], true ) ) {
					return;
				}
				if ( '=' === self::text_at( $tokens, $i - 1 ) && 'const' === strtolower( self::text_at( $tokens, $i - 3 ) ) && isset( $owners[ $method ] ) ) {
					return;
				}
				foreach ( $names as $name ) {
					if ( 1 === preg_match( '/(?<![\w-])' . preg_quote( $name, '/' ) . '(?![\w-])/', $token[1] ) ) {
						$at           = $method . " '" . $name . "'";
						$found[ $at ] = ( $found[ $at ] ?? 0 ) + 1;
					}
				}
			}
		);
		ksort( $found );
		return $found;
	}

	/**
	 * Returns the names in the Contract class that contain a hyphen or an
	 * underscore, except core's names.
	 *
	 * @return string[]
	 */
	private static function contract_names(): array {
		$names = [];
		foreach ( ( new \ReflectionClass( Contract::class ) )->getConstants() as $constant => $value ) {
			if ( ! str_starts_with( $constant, 'CORE_' ) && is_string( $value ) && 1 === preg_match( '/[-_]/', $value ) ) {
				$names[] = $value;
			}
		}
		return array_values( array_unique( $names ) );
	}

	/**
	 * Returns the constants that declare the names in the Contract class.
	 *
	 * @return array<string,true>
	 */
	private static function contract_owners(): array {
		$owners = [];
		self::each_token(
			static function ( array $tokens, int $i, string $owner ) use ( &$owners ): void {
				if ( 'Contract' !== $owner || ! is_array( $tokens[ $i ] ) || T_CONST !== $tokens[ $i ][0] ) {
					return;
				}
				$taken = '::' === self::text_at( $tokens, $i + 4 );
				$owners[ $taken ? self::text_at( $tokens, $i + 3 ) . '::' . self::text_at( $tokens, $i + 5 ) : 'Contract::' . self::text_at( $tokens, $i + 1 ) ] = true;
			}
		);
		return $owners;
	}

	/**
	 * Returns the sets of constants to check. Each entry has the class, the prefix
	 * of the constants, and whether the values are array keys.
	 *
	 * @return array<int,array{0:class-string,1:string,2:bool}>
	 */
	private static function closed_sets(): array {
		return [
			[ Settings::class, 'KEY_', true ],
			[ Settings::class, 'POLICY_', false ],
			[ Settings::class, 'MODE_', false ],
			[ Operations::class, 'TYPE_', false ],
			[ Operations::class, 'PHASE_', false ],
			[ Change_Log::class, 'ACTION_', false ],
			[ Change_Log::class, 'ORIGIN_', false ],
			[ Records::class, 'STATUS_', false ],
			[ Server::class, 'REFUSAL_', false ],
			[ Pairs::class, 'REASON_', false ],
			[ Tree_View::class, 'MODE_', false ],
			[ Recent_Records::class, 'STATE_', false ],
			[ Records::class, 'ERROR_', false ],
			[ Redirect_Edit::class, 'ACTION_', false ],
		];
	}

	/**
	 * Counts the strings that repeat a value of a set of constants outside its
	 * declaration. Array indexes count only for sets of array keys.
	 *
	 * @return array<string,int> "Class::method 'value'" => uses.
	 */
	private static function set_literals_outside_their_owners(): array {
		[ $values, $declared ] = self::closed_set_values();
		$found                 = [];
		self::each_token(
			static function ( array $tokens, int $i, string $owner, string $method ) use ( $values, $declared, &$found ): void {
				if ( self::spells_set_value( $tokens, $i, $owner, $values, $declared ) ) {
					$at           = $method . ' ' . $tokens[ $i ][1];
					$found[ $at ] = ( $found[ $at ] ?? 0 ) + 1;
				}
			}
		);
		ksort( $found );
		return $found;
	}

	/**
	 * Returns the values of all sets, with whether each is an array key, and the
	 * constants that declare them.
	 *
	 * @return array{0:array<string,bool>,1:array<string,true>}
	 */
	private static function closed_set_values(): array {
		$values   = [];
		$declared = [];
		foreach ( self::closed_sets() as [ $class, $prefix, $keys ] ) {
			$short = substr( (string) strrchr( '\\' . $class, '\\' ), 1 );
			foreach ( ( new \ReflectionClass( $class ) )->getConstants() as $name => $value ) {
				if ( str_starts_with( $name, $prefix ) && is_string( $value ) && '' !== $value ) {
					$values[ $value ]                  = ( $values[ $value ] ?? false ) || $keys;
					$declared[ $short . '::' . $name ] = true;
				}
			}
		}
		return [ $values, $declared ];
	}

	/**
	 * Checks whether a token is a string that repeats a value of a set of
	 * constants.
	 *
	 * @param array<int,mixed>   $tokens   Tokens of the file.
	 * @param int                $i        Index of the token.
	 * @param string             $owner    Class name.
	 * @param array<string,bool> $values   Values, with whether each is an array key.
	 * @param array<string,true> $declared Constants that declare the values.
	 * @return bool
	 */
	private static function spells_set_value( array $tokens, int $i, string $owner, array $values, array $declared ): bool {
		$token = $tokens[ $i ];
		if ( ! is_array( $token ) || T_CONSTANT_ENCAPSED_STRING !== $token[0] ) {
			return false;
		}
		$value = self::key_in_field_name( substr( $token[1], 1, -1 ), $values );
		if ( ! isset( $values[ $value ] ) ) {
			return false;
		}
		if ( '=' === self::text_at( $tokens, $i - 1 ) && 'const' === strtolower( self::text_at( $tokens, $i - 3 ) ) && isset( $declared[ $owner . '::' . self::text_at( $tokens, $i - 2 ) ] ) ) {
			return false;
		}
		// Skip array indexes, such as $counts['moved'], unless the value is an array key.
		$into  = $tokens[ $i - 2 ] ?? '';
		$index = '[' === self::text_at( $tokens, $i - 1 ) && ']' === self::text_at( $tokens, $i + 1 ) && ( in_array( $into, [ ']', ')' ], true ) || ( is_array( $into ) && in_array( $into[0], [ T_VARIABLE, T_STRING ], true ) ) );
		return ! $index || $values[ $value ];
	}

	/**
	 * Returns the array key in a form field name such as option[key], or the string
	 * itself.
	 *
	 * @param string             $value  String to check.
	 * @param array<string,bool> $values Values, with whether each is an array key.
	 * @return string
	 */
	private static function key_in_field_name( string $value, array $values ): string {
		foreach ( array_keys( array_filter( $values ) ) as $name ) {
			if ( str_contains( $value, '[' . $name . ']' ) ) {
				$value = (string) $name;
			}
		}
		return $value;
	}

	/**
	 * Counts the calls of functions and of methods with the same names.
	 *
	 * @param string[] $functions Function names in lowercase.
	 * @return array<string,int> "Class::method calls function" => calls.
	 */
	private static function calls( array $functions ): array {
		$calls = [];
		self::each_token(
			static function ( array $tokens, int $i, string $owner, string $method ) use ( $functions, &$calls ): void {
				$token = $tokens[ $i ];
				// Function name, with or without a leading backslash.
				if ( ! is_array( $token ) || ! in_array( $token[0], [ T_STRING, T_NAME_FULLY_QUALIFIED ], true ) || '(' !== $tokens[ $i + 1 ] ) {
					return;
				}
				$function = strtolower( ltrim( $token[1], '\\' ) );
				if ( in_array( $function, $functions, true ) && 'function' !== self::text_at( $tokens, $i - 1 ) ) {
					$at           = $method . ' calls ' . $function;
					$calls[ $at ] = ( $calls[ $at ] ?? 0 ) + 1;
				}
			}
		);
		ksort( $calls );
		return $calls;
	}

	/**
	 * Calls a function for each token in the PHP files of includes/, except
	 * comments and whitespace.
	 *
	 * @param callable(array<int,mixed>,int,string,string):void $visit Receives the tokens of the file, the index, the class name, and the method or constant that contains the token.
	 */
	private static function each_token( callable $visit ): void {
		foreach ( self::source_files() as $path ) {
			$tokens = self::code_tokens( $path );
			$class  = basename( $path, '.php' );
			$scope  = [
				'class'  => $class,
				'method' => $class,
				'depth'  => 0,
				'body'   => null,
				'opens'  => false,
			];
			foreach ( $tokens as $i => $token ) {
				$scope = self::scope_at( $tokens, $i, $scope );
				$visit( $tokens, $i, $class, $scope['method'] );
				if ( ';' === $token && $scope['depth'] === $scope['body'] ) {
					// End of a constant or property.
					$scope['method'] = $class;
				}
			}
		}
	}

	/**
	 * Returns the class, method and brace depth of a token.
	 *
	 * @param array<int,mixed>                                                       $tokens Tokens of the file.
	 * @param int                                                                    $i      Index of the token.
	 * @param array{class:string,method:string,depth:int,body:int|null,opens:bool} $scope  Scope of the previous token.
	 * @return array{class:string,method:string,depth:int,body:int|null,opens:bool}
	 */
	private static function scope_at( array $tokens, int $i, array $scope ): array {
		$kind = is_array( $tokens[ $i ] ) ? $tokens[ $i ][0] : $tokens[ $i ];
		$at   = $tokens[ $i - 1 ] ?? '';
		if ( in_array( $kind, [ '{', '}', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ], true ) ) {
			return self::brace( $kind, $scope );
		}
		if ( in_array( $kind, [ T_CLASS, T_INTERFACE, T_TRAIT ], true ) && ! ( is_array( $at ) && in_array( $at[0], [ T_DOUBLE_COLON, T_NEW ], true ) ) ) {
			$scope['opens'] = true;
		} elseif ( T_STRING === $kind && is_array( $at ) && T_FUNCTION === $at[0] ) {
			$scope['method'] = $scope['class'] . '::' . $tokens[ $i ][1];
		} elseif ( T_CONST === $kind && $scope['depth'] === $scope['body'] ) {
			$scope['method'] = $scope['class'] . '::' . self::text_at( $tokens, $i + 1 );
		}
		return $scope;
	}

	/**
	 * Returns the scope after an opening or closing brace.
	 *
	 * @param int|string                                                             $kind  Brace token.
	 * @param array{class:string,method:string,depth:int,body:int|null,opens:bool} $scope Scope of the previous token.
	 * @return array{class:string,method:string,depth:int,body:int|null,opens:bool}
	 */
	private static function brace( $kind, array $scope ): array {
		if ( '}' !== $kind ) {
			++$scope['depth'];
			$scope['body']  = $scope['opens'] ? $scope['depth'] : $scope['body'];
			$scope['opens'] = false;
			return $scope;
		}
		--$scope['depth'];
		$inside          = null !== $scope['body'];
		$scope['method'] = $inside && $scope['depth'] <= $scope['body'] ? $scope['class'] : $scope['method'];
		$scope['body']   = $inside && $scope['depth'] < $scope['body'] ? null : $scope['body'];
		return $scope;
	}

	/**
	 * Returns the text of a token, or an empty string when there is none.
	 *
	 * @param array<int,mixed> $tokens Tokens.
	 * @param int              $at     Index of the token.
	 * @return string
	 */
	private static function text_at( array $tokens, int $at ): string {
		if ( ! isset( $tokens[ $at ] ) ) {
			return '';
		}
		return is_array( $tokens[ $at ] ) ? $tokens[ $at ][1] : $tokens[ $at ];
	}

	/**
	 * Returns the PHP files in includes/, sorted by path.
	 *
	 * @return array<string,string> Full paths, keyed by the path inside includes/.
	 */
	private static function source_files(): array {
		$root  = dirname( __DIR__, 2 ) . '/includes/';
		$files = [];
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$files[ substr( $file->getPathname(), strlen( $root ) ) ] = $file->getPathname();
			}
		}
		ksort( $files, SORT_STRING );
		return $files;
	}

	/**
	 * Returns the tokens of a file without comments and whitespace.
	 *
	 * @param string $path Full path.
	 * @return array<int,mixed>
	 */
	private static function code_tokens( string $path ): array {
		return array_values(
			array_filter(
				token_get_all( (string) file_get_contents( $path ) ),
				static fn( $token ): bool => ! is_array( $token ) || ! in_array( $token[0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true )
			)
		);
	}

	public function test_every_post_meta_write_runs_inside_meta_guard_writing_and_every_key_starts_from_its_prefix(): void {
		$wrapped   = [];
		$unwrapped = [];
		$keys      = [];
		$literals  = [];
		foreach ( self::source_files() as $name => $path ) {
			$tokens            = self::code_tokens( $path );
			[ $inside, $out ]  = self::meta_writes( $name, $tokens );
			[ $key, $literal ] = self::meta_keys( $name, $tokens );
			$wrapped[ $name ]  = $inside;
			$unwrapped         = array_merge( $unwrapped, $out );
			$keys              = array_merge( $keys, $key );
			$literals          = array_merge( $literals, $literal );
		}
		$wrapped = array_filter( $wrapped );
		ksort( $wrapped );
		sort( $keys );

		$this->assertSame(
			[
				'KilnHierarchyGuard/Compat/Yoast.php'     => 2,
				'KilnHierarchyGuard/Ledger.php'           => 4,
				'KilnHierarchyGuard/Trash/Operations.php' => 2,
			],
			$wrapped,
			'Each of the plugin\'s meta writes, found inside Meta_Guard::writing().'
		);
		$this->assertSame(
			[
				"KilnHierarchyGuard/Trash/Markers.php:add_post_meta('_wp_desired_post_slug')",
				"KilnHierarchyGuard/Trash/Mover.php:delete_post_meta('_wp_desired_post_slug')",
				"KilnHierarchyGuard/Trash/Mover.php:delete_post_meta('_wp_trash_meta_status')",
				"KilnHierarchyGuard/Trash/Mover.php:delete_post_meta('_wp_trash_meta_time')",
				"KilnHierarchyGuard/Trash/Operations.php:update_post_meta('_wp_desired_post_slug')",
			],
			$unwrapped,
			'Only core\'s own keys are written outside writing().'
		);
		$this->assertSame( [ "KilnHierarchyGuard/Meta_Guard.php:'_kiln_hierarchy_guard_'" ], $literals, 'The prefix is written out once; every key is built from it.' );
		$this->assertSame(
			[
				'KilnHierarchyGuard/Compat/Yoast.php:PENDING',
				'KilnHierarchyGuard/Former_Paths.php:BELOW',
				'KilnHierarchyGuard/Former_Paths.php:PREFIX',
				'KilnHierarchyGuard/Ledger.php:KEY_PREFIX',
				'KilnHierarchyGuard/Ledger.php:TARGET_PREFIX',
				'KilnHierarchyGuard/Trash/Markers.php:ALIASES',
				'KilnHierarchyGuard/Trash/Markers.php:MOVED_PREFIX',
				'KilnHierarchyGuard/Trash/Markers.php:TRASHED_PREFIX',
				'KilnHierarchyGuard/Trash/Markers.php:UNRECORDED',
			],
			$keys,
			'The plugin\'s nine meta keys and key prefixes, each starting from Meta_Guard::PREFIX.'
		);
	}

	/**
	 * Returns the number of post meta writes inside Meta_Guard::writing(), and a
	 * list of the writes outside it.
	 *
	 * @param string           $name   Path inside includes/.
	 * @param array<int,mixed> $tokens Tokens of the file.
	 * @return array{0:int,1:string[]}
	 */
	private static function meta_writes( string $name, array $tokens ): array {
		$writes  = [ 'add_post_meta', 'update_post_meta', 'delete_post_meta', 'delete_post_meta_by_key', 'add_metadata', 'update_metadata', 'delete_metadata', 'update_metadata_by_mid', 'delete_metadata_by_mid' ];
		$inside  = 0;
		$outside = [];
		$parens  = [];
		foreach ( $tokens as $i => $token ) {
			if ( '(' === $token ) {
				// Whether the parenthesis opens a Meta_Guard::writing() call.
				$parens[] = 'writing' === self::text_at( $tokens, $i - 1 ) && '::' === self::text_at( $tokens, $i - 2 ) && str_ends_with( self::text_at( $tokens, $i - 3 ), 'Meta_Guard' );
				continue;
			}
			if ( ')' === $token ) {
				array_pop( $parens );
				continue;
			}
			$function = is_array( $token ) ? strtolower( ltrim( $token[1], '\\' ) ) : '';
			if ( ! in_array( $function, $writes, true ) || '(' !== self::text_at( $tokens, $i + 1 ) || in_array( self::text_at( $tokens, $i - 1 ), [ '->', '?->', '::', 'function' ], true ) ) {
				continue;
			}
			if ( in_array( true, $parens, true ) ) {
				++$inside;
				continue;
			}
			$outside[] = $name . ':' . $function . '(' . self::text_at( $tokens, $i + 4 ) . ')';
		}
		return [ $inside, $outside ];
	}

	/**
	 * Returns the constants built from Meta_Guard::PREFIX, and the strings that
	 * contain the prefix.
	 *
	 * @param string           $name   Path inside includes/.
	 * @param array<int,mixed> $tokens Tokens of the file.
	 * @return array{0:string[],1:string[]}
	 */
	private static function meta_keys( string $name, array $tokens ): array {
		$keys     = [];
		$literals = [];
		foreach ( $tokens as $i => $token ) {
			if ( is_array( $token ) && T_CONSTANT_ENCAPSED_STRING === $token[0] && 1 === preg_match( '/^[\'"]_kiln_hierarchy_guard_/', $token[1] ) ) {
				$literals[] = $name . ':' . $token[1];
			}
			if ( is_array( $token ) && T_CONST === $token[0] && str_ends_with( self::text_at( $tokens, $i + 3 ), 'Meta_Guard' ) && '::' === self::text_at( $tokens, $i + 4 ) && 'PREFIX' === self::text_at( $tokens, $i + 5 ) ) {
				$keys[] = $name . ':' . self::text_at( $tokens, $i + 1 );
			}
		}
		return [ $keys, $literals ];
	}

	public function test_the_main_file_and_every_file_in_includes_stop_when_requested_directly(): void {
		$root  = dirname( __DIR__, 2 );
		$files = array_merge( [ $root . '/kiln-hierarchy-guard.php' ], array_values( self::source_files() ) );
		$this->assertGreaterThan( 40, count( $files ) );

		foreach ( $files as $file ) {
			$code  = (string) file_get_contents( $file );
			$guard = preg_match( "/if \\( ! defined\\( 'ABSPATH' \\) \\) \\{\\s*exit;\\s*\\}/", $code, $match, PREG_OFFSET_CAPTURE ) ? $match[0][1] : false;
			$this->assertNotFalse( $guard, $file );
			$this->assertLessThan( 50, substr_count( substr( $code, 0, (int) $guard ), "\n" ), $file . ': within the first 50 lines, where Plugin Check looks.' );
			if ( preg_match( '/^(?:final class|class|interface|trait|require|spl_autoload_register|if \\( ! class_exists)/m', $code, $first, PREG_OFFSET_CAPTURE ) ) {
				$this->assertLessThan( $first[0][1], $guard, $file . ': before any code runs.' );
			}
		}
	}

	public function test_every_phpcs_ignore_in_the_plugin_says_why_on_its_own_line(): void {
		$root  = dirname( __DIR__, 2 );
		$files = array_merge( [ $root . '/kiln-hierarchy-guard.php', $root . '/uninstall.php' ], array_values( self::source_files() ) );
		$bare  = [];
		foreach ( $files as $file ) {
			foreach ( (array) file( $file ) as $number => $line ) {
				if ( str_contains( (string) $line, 'phpcs:ignore' ) && ! preg_match( '/phpcs:ignore [\w.,]+ -- \S/', (string) $line ) ) {
					$bare[] = substr( $file, strlen( $root ) + 1 ) . ':' . ( $number + 1 );
				}
			}
		}
		$this->assertSame( [], $bare );
	}
}
