<?php
/**
 * Grant failure fixture.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Tests;

defined( 'ABSPATH' ) || exit;

if ( 'local' === wp_get_environment_type() && defined( 'APERTURE_TEST_GRANT' ) && APERTURE_TEST_GRANT ) {
	add_filter(
		'update_user_metadata',
		static function ( mixed $check, int $user_id, string $key, mixed $value ): mixed {
			if ( is_array( $value ) && ! empty( $value['aperture_manage_settings'] )
				&& add_option( 'aperture_test_denied_once', $user_id, '', false ) ) {
				return false;
			}
			return $check;
		},
		10,
		4
	);
}
