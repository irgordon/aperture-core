<?php
/**
 * Plugin Name:       Aperture Core
 * Description:       Private client proofing, revision-bound approvals, audited manual payments, and controlled ZIP delivery for a photography studio.
 * Version:           1.0.0
 * Requires at least: 7.2
 * Requires PHP:      8.4
 * Author:            Ian R. Gordon
 * License:           BSD-3-Clause
 * Text Domain:       aperture-core
 * Network:           false
 *
 * @package ApertureCore
 */

declare(strict_types=1);

namespace ApertureCore;

defined( 'ABSPATH' ) || exit;

const VERSION      = '1.0.0';
const MIN_WP       = '7.2';
const MIN_PHP_ID   = 80400;
const MIN_PHP_TEXT = '8.4.0';

define( 'APERTURE_CORE_FILE', __FILE__ );
define( 'APERTURE_CORE_DIR', plugin_dir_path( __FILE__ ) );
define( 'APERTURE_CORE_URL', plugin_dir_url( __FILE__ ) );

/** JPEG and PNG use GD in Media; Imagick is optional for TIFF only. */
function gd_codecs_available(): bool {
	if ( ! extension_loaded( 'gd' ) || ! function_exists( 'gd_info' ) ) {
		return false;
	}
	// Media requires the full proof and watermark pipeline, including PNG transparency.
	$required = array(
		'getimagesize',
		'imagecreatefromjpeg',
		'imagejpeg',
		'imagecreatefrompng',
		'imagepng',
		'imagesx',
		'imagesy',
		'imagecreatetruecolor',
		'imagecopyresampled',
		'imagealphablending',
		'imagesavealpha',
		'imagecolorallocate',
		'imagecolorallocatealpha',
		'imagefilledrectangle',
		'imageline',
		'imagefontwidth',
		'imagefontheight',
		'imagestring',
	);
	foreach ( $required as $function ) {
		if ( ! function_exists( $function ) ) {
			return false;
		}
	}
	$info = gd_info();
	return true === ( $info['JPEG Support'] ?? false ) && true === ( $info['PNG Support'] ?? false );
}

/** TIFF proofs also need the JPEG encoder in Imagick. */
function imagick_tiff_available(): bool {
	if ( ! class_exists( \Imagick::class ) ) {
		return false;
	}
	try {
		return in_array( 'TIFF', \Imagick::queryFormats( 'TIFF' ), true ) && in_array( 'JPEG', \Imagick::queryFormats( 'JPEG' ), true );
	} catch ( \Throwable ) {
		return false;
	}
}

/**
 * Verify strict PHP 8.4+ and WordPress 7.2+ floor before loading code or touching schema (OP-2).
 */
function environment_errors(): array {
	global $wp_version;

	$errors = array();
	if ( MIN_PHP_ID > PHP_VERSION_ID ) {
		$errors[] = sprintf(
			/* translators: 1: Required PHP version, 2: Detected PHP version. */
			__( 'Aperture Core requires PHP %1$s or newer (current: %2$s).', 'aperture-core' ),
			MIN_PHP_TEXT,
			PHP_VERSION
		);
	}

	$detected_wp = is_string( $wp_version ?? null ) ? $wp_version : (string) get_bloginfo( 'version' );
	if ( version_compare( $detected_wp, MIN_WP, '<' ) ) {
		$errors[] = sprintf(
			/* translators: 1: Required WordPress version, 2: Detected WordPress version. */
			__( 'Aperture Core requires WordPress %1$s or newer (current: %2$s).', 'aperture-core' ),
			MIN_WP,
			$detected_wp
		);
	}

	if ( ! gd_codecs_available() ) {
		$errors[] = __( 'Aperture Core requires GD with JPEG and PNG decoding and encoding support.', 'aperture-core' );
	}

	if ( ! class_exists( \finfo::class ) ) {
		$errors[] = __( 'Aperture Core requires PHP Fileinfo for image content verification.', 'aperture-core' );
	}

	if ( ! class_exists( \ZipArchive::class ) ) {
		$errors[] = __( 'Aperture Core requires the PHP ZipArchive extension for gallery ZIP delivery.', 'aperture-core' );
	}

	return $errors;
}

register_activation_hook(
	__FILE__,
	static function ( $network_wide = false ): void {
		if ( is_multisite() && $network_wide ) {
			deactivate_plugins( plugin_basename( __FILE__ ) );
			wp_die(
				esc_html__( 'Aperture Core is single-site only and cannot be network activated. Activate it on an individual site instead.', 'aperture-core' ),
				esc_html__( 'Aperture Core — Unsupported Activation', 'aperture-core' ),
				array( 'back_link' => true )
			);
		}

		$errors = environment_errors();
		if ( array() !== $errors ) {
			deactivate_plugins( plugin_basename( __FILE__ ) );
			wp_die(
				esc_html( implode( ' ', $errors ) ),
				esc_html__( 'Aperture Core — Unsupported Environment', 'aperture-core' ),
				array( 'back_link' => true )
			);
		}

		require_once APERTURE_CORE_DIR . 'includes/class-schema.php';
		require_once APERTURE_CORE_DIR . 'includes/class-security.php';

		$schema = Schema::install();
		if ( is_wp_error( $schema ) ) {
			deactivate_plugins( plugin_basename( __FILE__ ) );
			wp_die( esc_html( $schema->get_error_message() ), esc_html__( 'Aperture Core — Schema unavailable', 'aperture-core' ), array( 'back_link' => true ) );
		}

		$existing_owner = (int) get_option( 'aperture_core_owner_id', 0 );
		$activating_uid = get_current_user_id();
		if ( 0 >= $existing_owner && 0 < $activating_uid && current_user_can( 'manage_options' ) ) {
			Security::provision_roles_and_owner( $activating_uid );
		} else {
			Security::ensure_staff_role();
		}

		if ( ! wp_next_scheduled( 'aperture_core_daily_maintenance' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'aperture_core_daily_maintenance' );
		}
	}
);

register_deactivation_hook(
	__FILE__,
	static function (): void {
		require_once APERTURE_CORE_DIR . 'includes/class-schema.php';
		if ( 'current' !== Schema::inspect_compatibility() ) {
			return;
		}
		$timestamp = wp_next_scheduled( 'aperture_core_daily_maintenance' );
		if ( false !== $timestamp ) {
			wp_unschedule_event( $timestamp, 'aperture_core_daily_maintenance' );
		}
	}
);

$aperture_boot_errors = environment_errors();
if ( array() !== $aperture_boot_errors ) {
	add_action(
		'admin_notices',
		static function () use ( $aperture_boot_errors ): void {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Aperture Core paused:', 'aperture-core' ) . '</strong> '
			. esc_html( implode( ' ', $aperture_boot_errors ) )
			. '</p></div>';
		}
	);
	return;
}

require_once APERTURE_CORE_DIR . 'includes/class-schema.php';
require_once APERTURE_CORE_DIR . 'includes/class-security.php';
require_once APERTURE_CORE_DIR . 'includes/class-media.php';
require_once APERTURE_CORE_DIR . 'includes/class-admin.php';
require_once APERTURE_CORE_DIR . 'includes/class-portal.php';
require_once APERTURE_CORE_DIR . 'includes/class-privacy.php';

add_action(
	'plugins_loaded',
	static function (): void {
		$schema = Schema::maybe_upgrade();
		if ( is_wp_error( $schema ) ) {
			add_action(
				'admin_notices',
				static function (): void {
					if ( current_user_can( 'activate_plugins' ) ) {
						echo '<div class="notice notice-error"><p>' . esc_html__( 'Aperture Core schema is unavailable or incompatible. No automatic repair is attempted. Contact the site administrator.', 'aperture-core' ) . '</p></div>';
					}
				}
			);
			return;
		}
		Admin::register();
		Portal::register();
		Privacy::register();
	}
);
