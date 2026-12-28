<?php
/**
 * Role tests.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Tests;

use ApertureCore\WordPress\Setup;
use PHPUnit\Framework\TestCase;

/** Staff permissions. */
final class StaffRoleTest extends TestCase {
	private const REQUIRED = array(
		'read'                     => true,
		'aperture_manage_projects' => true,
	);

	/** Test default grants. */
	public function test_default_role_is_clean(): void {
		$result = Setup::staff_role_status( self::REQUIRED );
		self::assertSame( array(), $result['missing'] );
		self::assertSame( array(), $result['extra'] );
	}

	/** Test the media grant. */
	public function test_media_grant_is_reported_without_blocking(): void {
		$role   = self::REQUIRED + array( 'upload_files' => true );
		$result = Setup::staff_role_status( $role );
		self::assertSame( array(), $result['missing'] );
		self::assertSame( array( 'upload_files' ), $result['extra'] );
	}

	/** Test active grant ordering. */
	public function test_additions_are_sorted_and_denied_entries_are_omitted(): void {
		$role   = self::REQUIRED + array(
			'upload_files'             => true,
			'edit_posts'               => false,
			'aperture_manage_settings' => true,
		);
		$result = Setup::staff_role_status( $role );
		self::assertSame( array(), $result['missing'] );
		self::assertSame( array( 'aperture_manage_settings', 'upload_files' ), $result['extra'] );
	}

	/** Test missing and disabled grants. */
	public function test_missing_and_disabled_requirements_are_named(): void {
		$result = Setup::staff_role_status(
			array(
				'aperture_manage_projects' => false,
				'upload_files'             => true,
			)
		);
		self::assertSame( array( 'read', 'aperture_manage_projects' ), $result['missing'] );
		self::assertSame( array( 'upload_files' ), $result['extra'] );
	}

	/** Test disabled read access. */
	public function test_disabled_read_is_missing(): void {
		$role         = self::REQUIRED;
		$role['read'] = false;
		$result       = Setup::staff_role_status( $role );
		self::assertSame( array( 'read' ), $result['missing'] );
		self::assertSame( array(), $result['extra'] );
	}

	/** Test a missing role. */
	public function test_missing_role_reports_both_requirements(): void {
		$result = Setup::staff_role_status( array() );
		self::assertSame( array_keys( self::REQUIRED ), $result['missing'] );
		self::assertSame( array(), $result['extra'] );
	}
}
