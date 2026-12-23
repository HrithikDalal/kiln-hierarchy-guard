<?php
/**
 * Tests for dismissing the setup notice.
 *
 * @package KilnHierarchyGuard
 */

declare( strict_types=1 );

namespace KilnHierarchyGuard\Tests;

use KilnHierarchyGuard\Admin\Notices;
use WP_Ajax_UnitTestCase;
use WPAjaxDieContinueException;
use WPAjaxDieStopException;

/**
 * @covers \KilnHierarchyGuard\Admin\Notices
 */
final class DismissNudgeTest extends WP_Ajax_UnitTestCase {

	/**
	 * Sends the Ajax request as a user. Returns the response or the error message.
	 *
	 * @param string      $role  The user's role.
	 * @param string|null $nonce Action of the nonce, or null for no nonce.
	 * @return string
	 */
	private function dismiss( string $role, ?string $nonce ): string {
		$this->_last_response = '';
		wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );
		$_POST['_ajax_nonce'] = null !== $nonce ? wp_create_nonce( $nonce ) : '';
		try {
			$this->_handleAjax( 'kiln_hierarchy_guard_dismiss_nudge' );
		} catch ( WPAjaxDieContinueException $printed ) {
			return $this->_last_response;
		} catch ( WPAjaxDieStopException $stopped ) {
			return $stopped->getMessage();
		}
		return '';
	}

	/**
	 * Returns the stored dismissal of the current user, or an empty string.
	 *
	 * @return mixed
	 */
	private static function stored() {
		return get_user_meta( get_current_user_id(), Notices::NUDGE_META, true );
	}

	public function test_an_administrator_dismisses_it_for_good(): void {
		$this->assertSame( '{"success":true}', $this->dismiss( 'administrator', 'kiln_hierarchy_guard_dismiss_nudge' ) );
		$this->assertSame( '1', self::stored() );
	}

	public function test_without_its_nonce_nothing_is_stored(): void {
		foreach ( [ null, 'wp_rest', 'dismiss-pointer' ] as $nonce ) {
			$this->assertSame( '-1', $this->dismiss( 'administrator', $nonce ) );
			$this->assertSame( '', self::stored() );
		}
	}

	public function test_a_user_who_never_sees_it_stores_nothing(): void {
		$this->assertSame( '{"success":false}', $this->dismiss( 'editor', 'kiln_hierarchy_guard_dismiss_nudge' ) );
		$this->assertSame( '', self::stored() );
	}
}
