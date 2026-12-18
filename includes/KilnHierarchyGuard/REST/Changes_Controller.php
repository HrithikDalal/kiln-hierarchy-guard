<?php
/**
 * REST routes about the current user's last change.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\REST;

use KilnHierarchyGuard\Admin\Notices;
use KilnHierarchyGuard\Admin\Settings_Page;
use KilnHierarchyGuard\Export\Csv;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Read_Failed;
use KilnHierarchyGuard\Redirects\Pairs;
use KilnHierarchyGuard\Subtree;
use KilnHierarchyGuard\Trash\Change_Log;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Backs the "View redirects" link of the outcome notice, after a trash or a
 * save that changed URLs. A change is the current user's own and lives for
 * thirty minutes, so these routes read nothing another user wrote.
 */
final class Changes_Controller {

	/**
	 * Change log.
	 *
	 * @var Change_Log
	 */
	private Change_Log $log;

	/**
	 * Pairs.
	 *
	 * @var Pairs
	 */
	private Pairs $pairs;

	/**
	 * Notices.
	 *
	 * @var Notices
	 */
	private Notices $notices;

	/**
	 * Constructor.
	 *
	 * @param Change_Log $log     Change log.
	 * @param Pairs      $pairs   Pairs.
	 * @param Notices    $notices The notices, whose model of a change's notice the pairs carry.
	 */
	public function __construct( Change_Log $log, Pairs $pairs, Notices $notices ) {
		$this->log     = $log;
		$this->pairs   = $pairs;
		$this->notices = $notices;
	}

	/**
	 * Hooks into core.
	 */
	public function register(): void {
		add_action( 'rest_api_init', [ $this, 'routes' ] );
	}

	/**
	 * Registers the routes.
	 */
	public function routes(): void {
		$id = [
			'type'     => 'string',
			'format'   => 'uuid',
			'required' => true,
		];

		register_rest_route(
			Hierarchy_Controller::NAMESPACE,
			'/changes/(?P<id>[0-9a-f-]{36})/pairs',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'pairs' ],
				'permission_callback' => [ $this, 'can_read' ],
				'args'                => [
					'id'       => $id,
					'page'     => [
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					],
					'per_page' => [
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => max( Subtree::COUNT_CAP, Subtree::count_cap() ),
						'default' => Pairs::PER_PAGE,
					],
				],
			]
		);

		register_rest_route(
			Hierarchy_Controller::NAMESPACE,
			'/changes/(?P<id>[0-9a-f-]{36})/csv',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'csv' ],
				'permission_callback' => [ $this, 'can_read' ],
				'args'                => [
					'id'     => $id,
					'format' => [
						'type'    => 'string',
						'enum'    => array_keys( Csv::LAYOUTS ),
						'default' => Csv::GENERIC,
					],
				],
			]
		);
	}

	/**
	 * Whether the user may ask for a change: one who may edit posts of a
	 * supported type (can_edit_some()), or one who has made a change, as one
	 * who saved a page through a grant for that page alone. collected()
	 * answers any change but the user's latest as gone.
	 *
	 * @return bool
	 */
	public function can_read(): bool {
		return $this->can_edit_some() || null !== $this->log->latest( get_current_user_id() );
	}

	/**
	 * Whether the user may edit posts of a supported type: every change
	 * comes from a save or a trash of one. A change of another user's
	 * still answers as gone.
	 *
	 * @return bool
	 */
	public function can_edit_some(): bool {
		foreach ( Post_Types::supported() as $type ) {
			$object = get_post_type_object( $type );
			if ( null !== $object && current_user_can( $object->cap->edit_posts ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * GET /changes/{id}/pairs: one page of pairs, and the change's notice as
	 * Notices::change_notice() words it, which the scripts show.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function pairs( WP_REST_Request $request ) {
		$collected = $this->collected( (string) $request['id'] );
		if ( $collected instanceof WP_Error ) {
			return $collected;
		}
		$notice = [ 'notice' => $this->notices->change_notice( (array) $this->log->latest( get_current_user_id() ) ) ];
		return new WP_REST_Response( $this->pairs->page( $collected, (int) $request['page'], (int) $request['per_page'] ) + $notice );
	}

	/**
	 * GET /changes/{id}/csv.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function csv( WP_REST_Request $request ) {
		$collected = $this->collected( (string) $request['id'] );
		if ( $collected instanceof WP_Error ) {
			return $collected;
		}
		return Csv_Download::response( (string) $request['format'], $this->pairs->all( $collected ) );
	}

	/**
	 * The pairs of the current user's change with this ID. When the change is
	 * gone, the message says a later change replaced it only when the user
	 * has one; a change that expired, or that the cache dropped, has nothing
	 * newer. Its list is gone too once a page it lists redirects for is
	 * deleted for good: the page a save moved or renamed, or a trashed parent
	 * whose subpages moved up.
	 *
	 * @param string $change_id Change ID.
	 * @return array<string,mixed>|WP_Error
	 */
	private function collected( string $change_id ) {
		$change = $this->log->latest( get_current_user_id() );
		if ( null === $change || $change_id !== $change['id'] ) {
			$minutes = (int) ( Change_Log::TTL / MINUTE_IN_SECONDS );
			/* translators: "them" are the redirects the user asked for. */
			$message  = null !== $change ? __( 'A later change replaced them.', 'kiln-hierarchy-guard' ) . ' ' : '';
			$message .= sprintf(
				/* translators: %s: number of minutes. */
				_n( 'Each change’s redirects are listed for %s minute.', 'Each change’s redirects are listed for %s minutes.', $minutes, 'kiln-hierarchy-guard' ),
				number_format_i18n( $minutes )
			);
			if ( current_user_can( Settings_Page::CAPABILITY ) ) {
				/* translators: "them" are the redirects the user asked for. */
				$message .= ' ' . __( 'Find them on the Redirects tab.', 'kiln-hierarchy-guard' );
			}
			return self::gone( $message );
		}

		try {
			$collected = $this->pairs->collect_change( $change );
		} catch ( Read_Failed ) {
			// A ledger read failed: the scripts say the redirects couldn't be loaded, in their own words, and the next request builds the list again.
			return new WP_Error( 'kiln_hierarchy_guard_unreadable', '', [ 'status' => 503 ] );
		}
		if ( ! empty( $collected['gone'] ) ) {
			/* translators: Follows "These redirects are no longer available."; "they" are those redirects. */
			return self::gone( __( 'A page they belong to was deleted for good.', 'kiln-hierarchy-guard' ) );
		}
		return $collected;
	}

	/**
	 * The answer for redirects that are no longer available, and why.
	 *
	 * @param string $why What happened to them.
	 * @return WP_Error
	 */
	private static function gone( string $why ): WP_Error {
		return new WP_Error( 'kiln_hierarchy_guard_change_gone', __( 'These redirects are no longer available.', 'kiln-hierarchy-guard' ) . ' ' . $why, [ 'status' => 404 ] );
	}
}
