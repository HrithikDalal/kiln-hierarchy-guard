<?php
/**
 * Smoke test: the plugin loads inside the test suite.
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
		$this->assertSame( '1.0.0', KILN_HIERARCHY_GUARD_VERSION );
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

		do_action( 'activate_' . plugin_basename( KILN_HIERARCHY_GUARD_FILE ), false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's activation hook for this plugin.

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
	 * Network-wide or not, and whether the other site's events go.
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

		do_action( 'deactivate_' . plugin_basename( KILN_HIERARCHY_GUARD_FILE ), $network_wide ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's deactivation hook for this plugin.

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
		// The two signals between the plugin's own classes, and the class that declares each.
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
				// The docblock right above the call's own line.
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

		// Every other call is a core hook or one of the two internal signals, each counted.
		$others = array_count_values( array_diff( $seen, array_map( static fn( string $hook ): string => "'{$hook}'", $public ), [ "'kiln_hierarchy_guard_children_reparented'" ] ) );
		ksort( $others );
		$this->assertSame(
			[
				'"edit_{$post_type}_per_page"'       => 1,
				"'edit_posts_per_page'"              => 1,
				"'editable_slug'"                    => 1,
				"'kiln_hierarchy_guard_list_script'" => 5,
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
		$this->assertSame( 5, $named, 'The subtree counts and walks, the search\'s parent paths, the batch resolver\'s ancestors and the pairs\' levels.' );
		$this->assertSame( 50, Subtree::WALK_DEPTH );
	}

	public function test_a_record_s_hash_is_worked_out_in_one_place(): void {
		$counted = self::calls( [ 'md5', 'hash', 'sha1', 'crc32' ] );

		$this->assertSame(
			[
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
			'Ledger::hash() is the one md5 of a type and path, read by the two keys, the two cache keys, and the record IDs and their check. The one other md5, the pairs\' cache key, hashes the permalink structure.'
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
				// The statuses the server takes from its status filter, and the one it falls back to.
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
				// Each query that keeps to live posts (Pairs_Blocks::rows above, then Subtree's, in file order): one %s per status, the statuses passed as its values.
				'Subtree::live_children  WHERE post_parent = %d AND post_type = %s AND post_status NOT IN ( ',
				'Subtree::children_to_trash  WHERE post_parent = %d AND post_type = %s AND ID > %d AND ( post_status NOT IN ( ',
				'Subtree::count_live_children  WHERE post_parent = %d AND post_type = %s AND post_status NOT IN ( ',
				"Subtree::count_live_descendants ' ) AND post_type = %s AND post_status NOT IN ( '",
				"Subtree::with_live_children ' ) AND post_type = %s AND post_status NOT IN ( '",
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
				if ( in_array( $method, [ 'Notices::setup_url', 'Settings_Page::redirects_notices' ], true ) && is_array( $token ) && T_STRING === $token[0] && in_array( $token[1], [ 'serve_redirects', 'pretty', 'switch_refusal', 'switch_refusals' ], true ) ) {
					$reads[] = $method . ' ' . $token[1];
				}
			}
		);

		$this->assertSame(
			[
				'Notices::setup_url switch_refusals',
				'Settings_Page::redirects_notices switch_refusals',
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
	 * Every use in includes/ of the options Option_Writer writes, by the
	 * method it sits in and the call it is the first argument of, or
	 * "uses" for any other place: a constant that names one, read through
	 * its class, self or static, or a string that spells one.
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
				// A constant's use starts at its class, two tokens back.
				$at           = $method . ' ' . self::called_with( $tokens, str_starts_with( $name, "'" ) ? $i : $i - 2 ) . ' ' . $name;
				$found[ $at ] = ( $found[ $at ] ?? 0 ) + 1;
			}
		);
		ksort( $found );
		return $found;
	}

	/**
	 * The option a token names: "Class::CONSTANT" for a constant, the
	 * option's name in quotes for a string that spells it; null for none.
	 *
	 * @param array<int,mixed>     $tokens  The file's code tokens.
	 * @param int                  $i       Index.
	 * @param string               $owner   The class it sits in.
	 * @param array<string,string> $options Option name => the constant that names it.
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
	 * The call an expression is the first argument of, as written, such as
	 * get_option or Option_Writer::apply; "uses" when it is not one.
	 *
	 * @param array<int,mixed> $tokens The file's code tokens.
	 * @param int              $start  Where the expression starts.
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
				// The script bundles named classic, redirects, editor and tree.
				"Assets::enqueue_admin 'classic'"          => 1,
				"Assets::enqueue_editor 'editor'"          => 1,
				// Core's screen base edit, the Pages list.
				"Assets::enqueue_list_table 'edit'"        => 1,
				// The script bundle named tree.
				"Assets::enqueue_list_table 'tree'"        => 1,
				// Core's own trash: a post status, or core's trash request.
				"Batch_Resolver::fold_rows 'trash'"        => 2,
				// A ledger fact's trashed holders, an array key.
				"Batch_Resolver::holders 'trashed'"        => 1,
				// A ledger fact's trashed holders, an array key.
				"Batch_Resolver::ledger_facts 'trashed'"   => 1,
				// Core's own trash again, here and below unless stated.
				"Change_Listener::on_post_updated 'trash'" => 2,
				"Change_Listener::on_status_changed 'trash'" => 2,
				"Change_Listener::record_on_children 'trash'" => 1,
				// The count keys moved and trashed.
				"Change_Log::COUNT_KEYS 'moved'"           => 1,
				"Change_Log::COUNT_KEYS 'trashed'"         => 1,
				// Core's own Trash bulk action and row action, and its Quick Edit's edit(), which the scripts read.
				"Contract::CORE_BULK_TRASH 'trash'"        => 1,
				"Contract::CORE_QUICK_EDIT 'edit'"         => 1,
				"Contract::CORE_TRASH_ACTION 'trash'"      => 1,
				// Yoast's import format named plain.
				"Csv::row 'plain'"                         => 1,
				// The hierarchy route's tree argument.
				"Hierarchy_Controller::routes 'tree'"      => 1,
				"Hierarchy_Controller::trash_preview 'trash'" => 1,
				"Ledger::answer 'trash'"                   => 1,
				"Ledger::newest_in_trash 'trash'"          => 1,
				"List_Table::count_parts 'trash'"          => 1,
				"List_Table::parent_name 'trash'"          => 1,
				"List_Table::screen_counts 'trash'"        => 1,
				"List_Table::trail 'trash'"                => 1,
				// A move's result, an array key.
				"Mover::move 'moved'"                      => 2,
				// Core's trashed message.
				"Notices::core_slot 'trashed'"             => 1,
				"Notices::first_sentence 'trashed'"        => 1,
				// Core's screen base edit, the Pages list.
				"Notices::render 'edit'"                   => 1,
				"Operations::restore_row 'trash'"          => 1,
				"Operations::restore_trashed 'trash'"      => 2,
				"Operations::step_reparent 'trash'"        => 1,
				"Operations::step_restore 'trash'"         => 1,
				"Operations::step_trash_children 'trash'"  => 1,
				"Operations::trash_child 'trash'"          => 1,
				// The editor model's redirects field.
				"Overview::lock_holder 'trash'"            => 1,
				"Overview::ref 'trash'"                    => 1,
				// Core's author-other row class.
				"Overview::row_classes 'other'"            => 1,
				"Overview::trash_link 'trash'"             => 1,
				"Pairs_Blocks::live_target 'trash'"        => 1,
				"Pairs_Blocks::trash_blocks 'trash'"       => 1,
				// Core's trash status, for the slug core gives a page it trashes.
				"Paths::trashed_slug 'trash'"              => 1,
				// Each redirect plugin's active field.
				"Providers::all 'active'"                  => 7,
				"Records::page_reason 'trash'"             => 1,
				"Records::reachable 'trash'"               => 1,
				"Request::loop 'trash'"                    => 1,
				// Core's bulk actions, as its form sends them.
				"Request::read 'edit'"                     => 1,
				"Request::read 'trash'"                    => 1,
				// The route kinds none and other, a closed set of their own, which share their values with the unresolved reason and the origin.
				"Rules::KIND_NONE 'none'"                  => 1,
				"Rules::KIND_OTHER 'other'"                => 1,
				"Rules::holder_base 'trash'"               => 1,
				// Core's key for a plugin's Settings link.
				"Subtree::NOT_LIVE 'trash'"                => 1,
				"Trash_Handler::on_transition 'trash'"     => 2,
				// The Tree view's query value, Tree_View::VIEW.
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
				// Other names that share a value with the Hierarchy column's key: the object cache group, and the settings group, which is the settings-error slug too, and section.
				"Ledger::CACHE_GROUP 'kiln_hierarchy_guard'" => 1,
				// The job type that trashes subpages, a closed set of its own, which shares its value with the policy.
				"Operations::TYPE_TRASH 'trash_children'" => 1,
				// The redirect status in use, a closed set of its own, which shares its value with the unresolved reason.
				"Records::STATUS_IN_USE 'in_use'"         => 1,
				"Settings::GROUP 'kiln_hierarchy_guard'"  => 1,
				"Settings_Page::SECTION 'kiln_hierarchy_guard'" => 1,
				// A request field, read by its literal name where its nonce is checked.
				"Trash_Choice::chosen 'kiln_hierarchy_guard_policy'" => 2,
			],
			self::contract_names_outside_the_contract(),
			'Each class, data attribute, argument and key the server prints for the scripts is written once, where it is declared, and printed through its constant; the other literals that spell one are counted here, by method.'
		);
	}

	/**
	 * Every string in includes/ that spells a name of the Contract, by the
	 * method it sits in: a whole literal, or a name inside a longer string
	 * such as markup, with no letter, digit, - or _ on either side. The one
	 * literal allowed is each name's own declaration: in Contract, or in the
	 * class Contract takes it from. Core's own names are core's.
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
	 * The Contract's names that hold a - or an _, and so can be found inside a
	 * longer string, whether Contract declares them or takes them from
	 * another class; not core's CORE_ names.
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
	 * Where each Contract name is declared, as "Class::CONSTANT": Contract's
	 * own constant for a name it declares, the other class's for a name it
	 * takes from there.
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
	 * The closed sets: each is the constants of a class that start with a
	 * prefix, and whether its values are array keys, so a key or index
	 * spelling one counts as a use.
	 *
	 * @return array<int,array{0:class-string,1:string,2:bool}>
	 */
	private static function closed_sets(): array {
		return [
			[ Settings::class, 'KEY_', true ],
			[ Settings::class, 'POLICY_', false ],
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
	 * Every string literal in includes/ that spells a value of a closed set,
	 * outside the declaration of that set's constant, by the method it sits
	 * in. A value inside a longer string, such as SQL, and comments are not
	 * such a literal, except a key written as a form field's name spells it,
	 * [key]. For a set whose values are not keys, an index into an array
	 * that is read or written is another set's key, and is not counted; a
	 * literal in an array literal, a key before =>, and a match arm are.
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
	 * The closed sets' values, each with whether it is some set's key, and
	 * the constants that declare them, as "Class::CONSTANT".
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
	 * Whether a token is a string literal that spells a closed set's value
	 * outside the declaration of its constant, and counts as a use of it.
	 *
	 * @param array<int,mixed>   $tokens   The file's code tokens.
	 * @param int                $i        Index.
	 * @param string             $owner    The class it sits in.
	 * @param array<string,bool> $values   The values, each with whether it is some set's key.
	 * @param array<string,true> $declared The constants that declare them.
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
		// An index into an array that is read or written, such as $counts['moved'], is another set's key.
		$into  = $tokens[ $i - 2 ] ?? '';
		$index = '[' === self::text_at( $tokens, $i - 1 ) && ']' === self::text_at( $tokens, $i + 1 ) && ( in_array( $into, [ ']', ')' ], true ) || ( is_array( $into ) && in_array( $into[0], [ T_VARIABLE, T_STRING ], true ) ) );
		return ! $index || $values[ $value ];
	}

	/**
	 * The key a form field's name spells inside a longer string, option[key],
	 * or the string as it is.
	 *
	 * @param string             $value  The string.
	 * @param array<string,bool> $values The values, each with whether it is some set's key.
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
	 * Every call in includes/ of the named functions, or of methods of the
	 * same names, by the method it sits in.
	 *
	 * @param string[] $functions Function names, lower case.
	 * @return array<string,int> "Class::method calls function" => calls.
	 */
	private static function calls( array $functions ): array {
		$calls = [];
		self::each_token(
			static function ( array $tokens, int $i, string $owner, string $method ) use ( $functions, &$calls ): void {
				$token = $tokens[ $i ];
				// A name as written, or written from the global namespace, such as \md5.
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
	 * Visits every code token of every PHP file in includes/, comments and
	 * whitespace left out, with the class and the member it sits in:
	 * Class::method inside a method, Class::CONSTANT inside a constant's
	 * declaration, and the class's name elsewhere.
	 *
	 * @param callable(array<int,mixed>,int,string,string):void $visit Gets the file's tokens, the index, the class and the method.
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
					// The end of a constant or a property: what follows belongs to the class.
					$scope['method'] = $class;
				}
			}
		}
	}

	/**
	 * Where a token sits: the member it opens or belongs to, and how deep
	 * in braces it is, from where the token before it sat.
	 *
	 * @param array<int,mixed>                                                       $tokens The file's code tokens.
	 * @param int                                                                    $i      Index.
	 * @param array{class:string,method:string,depth:int,body:int|null,opens:bool} $scope  Where the token before sat; body is the depth of the class's body.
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
	 * Where a brace leaves the scope: an opening one goes a level deeper,
	 * into the class's body if it opens one; a closing one comes back out,
	 * and past a method's closing brace or the class's, what follows
	 * belongs to the class.
	 *
	 * @param int|string                                                             $kind  The brace's token.
	 * @param array{class:string,method:string,depth:int,body:int|null,opens:bool} $scope Where the token before sat.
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
	 * A token's text: an array token's, or the character itself; '' past
	 * either end.
	 *
	 * @param array<int,mixed> $tokens Tokens.
	 * @param int              $at     Index.
	 */
	private static function text_at( array $tokens, int $at ): string {
		if ( ! isset( $tokens[ $at ] ) ) {
			return '';
		}
		return is_array( $tokens[ $at ] ) ? $tokens[ $at ][1] : $tokens[ $at ];
	}

	/**
	 * Every PHP file in includes/, sorted by its path there, so what the
	 * guards list reads the same on every filesystem.
	 *
	 * @return array<string,string> Path from includes/ => full path.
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
	 * A file's code tokens: comments and whitespace left out.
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
				'KilnHierarchyGuard/Ledger.php'           => 5,
				'KilnHierarchyGuard/Trash/Operations.php' => 2,
			],
			$wrapped,
			'Each of the plugin\'s meta writes, found inside Meta_Guard::writing().'
		);
		$this->assertSame( [ "KilnHierarchyGuard/Trash/Operations.php:update_post_meta('_wp_desired_post_slug')" ], $unwrapped, 'Only core\'s own key is written outside writing(), exactly once.' );
		$this->assertSame( [ "KilnHierarchyGuard/Meta_Guard.php:'_kiln_hierarchy_guard_'" ], $literals, 'The prefix is written out once; every key is built from it.' );
		$this->assertSame(
			[
				'KilnHierarchyGuard/Compat/Yoast.php:PENDING',
				'KilnHierarchyGuard/Ledger.php:KEY_PREFIX',
				'KilnHierarchyGuard/Ledger.php:TARGET_PREFIX',
				'KilnHierarchyGuard/Trash/Markers.php:ALIASES',
				'KilnHierarchyGuard/Trash/Markers.php:MOVED_PREFIX',
				'KilnHierarchyGuard/Trash/Markers.php:TRASHED_PREFIX',
			],
			$keys,
			'The plugin\'s six meta keys and key prefixes, each starting from Meta_Guard::PREFIX.'
		);
	}

	/**
	 * A file's meta writes: how many run inside Meta_Guard::writing(), and
	 * each one outside it, named by the key it writes, its second argument.
	 *
	 * @param string           $name   The file's path from includes/.
	 * @param array<int,mixed> $tokens Its code tokens.
	 * @return array{0:int,1:string[]}
	 */
	private static function meta_writes( string $name, array $tokens ): array {
		$writes  = [ 'add_post_meta', 'update_post_meta', 'delete_post_meta', 'delete_post_meta_by_key', 'add_metadata', 'update_metadata', 'delete_metadata', 'update_metadata_by_mid', 'delete_metadata_by_mid' ];
		$inside  = 0;
		$outside = [];
		$parens  = [];
		foreach ( $tokens as $i => $token ) {
			if ( '(' === $token ) {
				// Open inside a Meta_Guard::writing( call, or not.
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
	 * A file's meta keys and key prefixes built from Meta_Guard::PREFIX, and
	 * the literals that spell the prefix.
	 *
	 * @param string           $name   The file's path from includes/.
	 * @param array<int,mixed> $tokens Its code tokens.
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
