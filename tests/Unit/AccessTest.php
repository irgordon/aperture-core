<?php
/**
 * Authorization tests.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Tests;

use ApertureCore\Projects\Access;
use PHPUnit\Framework\TestCase;

/** Access checks. */
final class AccessTest extends TestCase {
	/** Test solo ownership. */
	public function test_owner_can_run_a_job_alone(): void {
		$owner = new Access( 7, 7, true, true, true, true );
		self::assertTrue( $owner->is_owner() );
		self::assertTrue( $owner->can_open_projects() );
		self::assertTrue( $owner->can_prepare( false ) );
		self::assertTrue( $owner->can_manage_projects() );
		self::assertTrue( $owner->can_deliver( false ) );
		self::assertTrue( $owner->can_manage_payments() );
		self::assertTrue( $owner->can_manage_settings() );
	}

	/** Test missing permissions. */
	public function test_owner_without_permissions_is_denied(): void {
		$owner = new Access( 7, 7, false, false, false, false );
		self::assertTrue( $owner->is_owner() );
		self::assert_denied( $owner );
	}

	/** Test staff assignment. */
	public function test_staff_must_be_assigned(): void {
		$staff = new Access( 9, 7, true, false, false, false );
		self::assertTrue( $staff->can_open_projects() );
		self::assertFalse( $staff->can_prepare( false ) );
		self::assertTrue( $staff->can_prepare( true ) );
		self::assertFalse( $staff->can_deliver( true ) );
		self::assertFalse( $staff->can_manage_projects() );
		self::assertFalse( $staff->can_manage_payments() );
		self::assertFalse( $staff->can_manage_settings() );
	}

	/** Test delivery permission. */
	public function test_delivery_still_needs_project_access(): void {
		$staff = new Access( 9, 7, true, true, true, true );
		self::assertTrue( $staff->can_deliver( true ) );
		self::assertFalse( $staff->can_deliver( false ) );
		self::assertFalse( $staff->can_manage_settings() );
		self::assertFalse( $staff->can_manage_payments() );
		self::assertFalse( $staff->can_manage_projects() );
		$revoked = new Access( 9, 7, false, false, true, false );
		self::assertFalse( $revoked->can_deliver( true ) );
	}

	/** Test invalid identities. */
	public function test_invalid_identity_is_denied(): void {
		foreach ( array( array( 0, 0 ), array( 0, 7 ), array( 7, 0 ), array( -1, -1 ), array( 7, -1 ) ) as $ids ) {
			$access = new Access( $ids[0], $ids[1], true, true, true, true );
			self::assertFalse( $access->is_owner() );
			self::assert_denied( $access );
		}
	}

	/**
	 * Assert access denial.
	 *
	 * @param Access $access Account under test.
	 */
	private static function assert_denied( Access $access ): void {
		self::assertFalse( $access->can_open_projects() );
		self::assertFalse( $access->can_prepare( true ) );
		self::assertFalse( $access->can_deliver( true ) );
		self::assertFalse( $access->can_manage_projects() );
		self::assertFalse( $access->can_manage_payments() );
		self::assertFalse( $access->can_manage_settings() );
	}
}
