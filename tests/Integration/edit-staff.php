<?php
/**
 * Role change fixture.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Tests;

defined( 'ABSPATH' ) || exit;

if ( 'local' === wp_get_environment_type() && defined( 'APERTURE_TEST_ROLE' ) && APERTURE_TEST_ROLE ) {
	add_action(
		'deactivate_aperture-core/aperture-core.php',
		static function (): void {
			$role = get_role( 'aperture_staff' );
			if ( null === $role ) {
				return;
			}
			if ( ! $role->has_cap( 'upload_files' ) ) {
				$role->add_cap( 'upload_files' );
				return;
			}
			$role->remove_cap( 'read' );
			$role->add_cap( 'aperture_manage_projects', false );
		}
	);
}
