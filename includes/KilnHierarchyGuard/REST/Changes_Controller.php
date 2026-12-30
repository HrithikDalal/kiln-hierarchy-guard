<?php
/**
 * REST route for the current user's last change.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\REST;

use KilnHierarchyGuard\Admin\Notices;
use KilnHierarchyGuard\Admin\Settings_Page;
use KilnHierarchyGuard\Export\Csv;
use KilnHierarchyGuard\Ledger;
use KilnHierarchyGuard\Paths;
use KilnHierarchyGuard\Post_Types;
use KilnHierarchyGuard\Read_Failed;
use KilnHierarchyGuard\Recent_Records;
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
 * Returns the redirects of a trash or save, for the "View redirects" modal and
 * the CSV download. Users can read only their own latest change, for as long as
 * it is stored.
 */
final class Changes_Controller {

	/**
	 * Change log.
	 *
	 * @var Change_Log
	 */
	private Change_Log $log;

	/**
	 * Builds the redirect list.
	 *
	 * @var Pairs
	 */
	private Pairs $pairs;

	/**
	 * Admin notices.
	 *
	 * @var Notices
	 */
	private Notices $notices;

	/**
	 * Constructor.
	 *
	 * @param Change_Log $log     Change log.
	 * @param Pairs      $pairs   Builds the redirect list.
	 * @param Notices    $notices Admin notices.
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
	 * Registers the route.
	 */
	public function routes(): void {
		register_rest_route(
			Hierarchy_Controller::NAMESPACE,
			'/changes/(?P<id>[0-9a-f-]{36})/pairs',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'pairs' ],
				'permission_callback' => [ $this, 'can_read' ],
				'args'                => [
					'id'       => [
						'type'     => 'string',
						'format'   => 'uuid',
						'required' => true,
					],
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
	}

	/**
	 * Checks whether the user can edit posts of a supported type or has made a
	 * change. collected() checks that the change is the user's own.
	 *
	 * @return bool
	 */
	public function can_read(): bool {
		return $this->can_edit_some() || null !== $this->log->latest( get_current_user_id() );
	}

	/**
	 * Checks whether the user can edit posts of a supported type.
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
	 * Returns one page of a change's redirects, with its notice, its CSV download
	 * URL and whether a background job still moves subpages. On a site in a
	 * subfolder, the URLs are those of the CSV.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function pairs( WP_REST_Request $request ) {
		$change    = $this->log->latest( get_current_user_id() );
		$collected = $this->collect( (string) $request['id'], $change );
		if ( $collected instanceof WP_Error ) {
			return $collected;
		}
		$shown = [
			'notice' => $this->notices->change_notice( (array) $change ),
			'csv'    => $this->notices->csv_url( (string) $request['id'] ),
			'moving' => null !== $this->notices->running_root( (array) $change ),
		];
		$page  = $this->pairs->page( $collected, (int) $request['page'], (int) $request['per_page'] );
		return new WP_REST_Response( Csv::converted( $this->notices->csv_layout(), $page ) + $shown );
	}

	/**
	 * Returns the redirects of the current user's change, or an error when the
	 * change has been replaced, has expired or belongs to a deleted page.
	 *
	 * @param string $change_id Change ID.
	 * @return array<string,mixed>|WP_Error
	 */
	public function collected( string $change_id ) {
		return $this->collect( $change_id, $this->log->latest( get_current_user_id() ) );
	}

	/**
	 * Returns the redirects of a change if it is the requested one, or an error.
	 *
	 * @param string                   $change_id Requested change ID.
	 * @param array<string,mixed>|null $change    The current user's latest change.
	 * @return array<string,mixed>|WP_Error
	 */
	private function collect( string $change_id, ?array $change ) {
		if ( null === $change || $change_id !== $change['id'] ) {
			$minutes = (int) ( Change_Log::TTL / MINUTE_IN_SECONDS );
			/* translators: "them" are the redirects the user asked for. */
			$message  = null !== $change ? __( 'A later change replaced them.', 'kiln-hierarchy-guard' ) . ' ' : '';
			$message .= sprintf(
				/* translators: %s: number of minutes. */
				_n( 'Each change’s redirects are listed for %s minute.', 'Each change’s redirects are listed for %s minutes.', $minutes, 'kiln-hierarchy-guard' ),
				number_format_i18n( $minutes )
			);
			return self::gone( $message . self::where_to_find() );
		}

		try {
			$collected = $this->pairs->collect_change( $change );
		} catch ( Read_Failed ) {
			// The script displays its own message for this error.
			return new WP_Error( 'kiln_hierarchy_guard_unreadable', '', [ 'status' => 503 ] );
		}
		if ( ! empty( $collected['gone'] ) ) {
			/* translators: Follows "These redirects are no longer available."; "they" are those redirects. */
			return self::gone( __( 'A page they belong to was permanently deleted.', 'kiln-hierarchy-guard' ) );
		}
		return $collected;
	}

	/**
	 * Returns the sentences that send the user to the Redirects tab. Empty for users
	 * who can't open it and while it has no redirects. The CSV file isn't mentioned
	 * with plain permalinks, when it is empty, and while the tab's first list is
	 * built, when it has no button.
	 *
	 * @return string Starts with a space, unless empty.
	 */
	private static function where_to_find(): string {
		if ( ! current_user_can( Settings_Page::CAPABILITY ) || ! Ledger::has_any_record() ) {
			return '';
		}
		/* translators: "them" are the redirects the user asked for. */
		$text = ' ' . __( 'Find them in Settings › Hierarchy Guard, on the Redirects tab.', 'kiln-hierarchy-guard' );
		if ( Paths::pretty() && ! Recent_Records::building() ) {
			/* translators: "them" are the redirects the user asked for, "there" is the Redirects tab. */
			$text .= ' ' . __( 'You can download them there as a CSV.', 'kiln-hierarchy-guard' );
		}
		return $text;
	}

	/**
	 * Returns the error for redirects that are no longer available.
	 *
	 * @param string $why Reason, added to the message.
	 * @return WP_Error
	 */
	private static function gone( string $why ): WP_Error {
		return new WP_Error( 'kiln_hierarchy_guard_change_gone', __( 'These redirects are no longer available.', 'kiln-hierarchy-guard' ) . ' ' . $why, [ 'status' => 404 ] );
	}
}
