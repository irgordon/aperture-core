<?php
/**
 * Plugin Name: Aperture Core
 * Description: Manage studio clients, draft projects and staff assignments in WordPress.
 * Version: 0.3.0
 * License: BSD-3-Clause
 * License URI: https://opensource.org/license/bsd-3-clause
 * Requires at least: 7.2
 * Requires PHP: 8.3
 * Update URI: false
 * Text Domain: aperture-core
 *
 * @package ApertureCore
 */

namespace ApertureCore;

use ApertureCore\Projects\Records;
use ApertureCore\Upload\Uploads;
use ApertureCore\WordPress\Admin;
use ApertureCore\WordPress\Database;
use ApertureCore\WordPress\Schema;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/src/Requirements.php';

/**
 * Get the compatibility result.
 *
 * @return string
 */
function aperture_requirement() {
	global $wp_version;

	return Requirements::problem( PHP_VERSION, is_string( $wp_version ) ? $wp_version : '0', is_multisite() );
}

/**
 * Format the compatibility message.
 *
 * @return string
 */
function aperture_environment_error() {
	$problem = aperture_requirement();
	switch ( $problem ) {
		case 'multisite':
			return __( 'Aperture Core requires a single WordPress site. Multisite is unsupported.', 'aperture-core' );
		case 'php':
			return __( 'Aperture Core requires PHP 8.3 or newer. Ask your host to update PHP.', 'aperture-core' );
		case 'wp':
			return __( 'Aperture Core requires WordPress 7.2 or newer. Update WordPress first.', 'aperture-core' );
		default:
			return '';
	}
}

/**
 * Handle plugin activation.
 */
function aperture_activate(): void {
	$message = aperture_environment_error();
	if ( '' !== $message ) {
		wp_die( esc_html( $message ), '', array( 'back_link' => true ) );
	}

	try {
		Schema::ensure( new Database(), true, true );
	} catch ( \RuntimeException $error ) {
		wp_die( esc_html( Admin::failure( $error->getMessage() ) ), '', 409 );
	}
}

/**
 * Remove assignments after WordPress deletes an account.
 *
 * @param int $user_id Deleted account.
 */
function aperture_user_deleted( int $user_id ): void {
	try {
		( new Records( new Database() ) )->remove_deleted_user( $user_id );
	} catch ( \Throwable ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Fixed redacted operational diagnostic for owner recovery.
		error_log( 'Aperture Core: deleted-account assignment cleanup failed.' );
	}
}

/**
 * Register admin hooks.
 */
function aperture_start(): void {
	if ( ! is_admin() ) {
		return;
	}
	$message = aperture_environment_error();
	if ( '' !== $message ) {
		add_action(
			'admin_notices',
			static function () use ( $message ) {
				if ( current_user_can( 'activate_plugins' ) ) {
					echo '<div class="notice notice-error"><p>' . esc_html( $message ) . '</p></div>';
				}
			}
		);
		return;
	}

	Admin::start();
}

register_activation_hook( __FILE__, __NAMESPACE__ . '\\aperture_activate' );

if ( '' === aperture_requirement() ) {
	require_once __DIR__ . '/src/Storage/Provider.php';
	require_once __DIR__ . '/src/Storage/Storage_Error.php';
	require_once __DIR__ . '/src/Storage/File_Identity.php';
	require_once __DIR__ . '/src/Storage/Local.php';
	require_once __DIR__ . '/src/Projects/Access.php';
	require_once __DIR__ . '/src/Projects/FieldError.php';
	require_once __DIR__ . '/src/Projects/Change.php';
	require_once __DIR__ . '/src/Projects/Audit.php';
	require_once __DIR__ . '/src/Projects/Records.php';
	require_once __DIR__ . '/src/WordPress/Database.php';
	require_once __DIR__ . '/src/WordPress/Schema.php';
	require_once __DIR__ . '/src/WordPress/Memberships.php';
	require_once __DIR__ . '/src/WordPress/Feedback.php';
	require_once __DIR__ . '/src/WordPress/Workspace.php';
	require_once __DIR__ . '/src/WordPress/Setup.php';
	require_once __DIR__ . '/src/WordPress/Studio.php';
	require_once __DIR__ . '/src/WordPress/Admin.php';

	require_once __DIR__ . '/src/Upload/Chunk_Plan.php';
	require_once __DIR__ . '/src/Upload/Request_Fields.php';
	require_once __DIR__ . '/src/Upload/Session_Rules.php';
	require_once __DIR__ . '/src/Upload/Host.php';
	require_once __DIR__ . '/src/Upload/Sessions.php';
	require_once __DIR__ . '/src/Upload/Uploads.php';
	require_once __DIR__ . '/src/Upload/Jpeg.php';
	require_once __DIR__ . '/src/Upload/Cron.php';

	register_deactivation_hook( __FILE__, array( Upload\Cron::class, 'clear' ) );

	if ( Uploads::enabled() ) {
		Upload\Cron::register();
		add_action( 'rest_api_init', array( Uploads::class, 'routes' ) );
	}
	add_action( 'deleted_user', __NAMESPACE__ . '\\aperture_user_deleted' );
}

add_action( 'init', __NAMESPACE__ . '\\aperture_start' );
