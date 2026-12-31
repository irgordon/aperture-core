<?php
/**
 * Core plugin lifecycle and hook registration.
 *
 * @package Aperture
 */

declare(strict_types=1);

namespace Aperture;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Coordinates plugin startup.
 */
final class Plugin {

	/**
	 * Register WordPress hooks.
	 */
	public static function boot(): void {
		register_activation_hook( FILE, array( self::class, 'activate' ) );
		if ( is_admin() ) {
			add_action( 'admin_menu', array( Admin::class, 'menu' ) );
			add_action( 'admin_init', array( Settings::class, 'register' ) );
		}
		add_action( 'admin_init', array( self::class, 'maybe_upgrade' ) );
		add_action( 'parse_request', array( Router::class, 'dispatch' ) );
	}

	/**
	 * Stop activation if the project tables could not be installed.
	 */
	public static function activate(): void {
		if ( ! Database::install() ) {
			wp_die( esc_html__( 'Aperture could not install its database tables.', 'aperture' ) );
		}
	}

	/**
	 * Plugin updates can bypass the activation hook.
	 */
	public static function maybe_upgrade(): void {
		if ( Database::is_current() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( ! Database::install() ) {
			add_action(
				'admin_notices',
				static function (): void {
					wp_admin_notice(
						__( 'Aperture could not update its database tables.', 'aperture' ),
						array( 'type' => 'error' )
					);
				}
			);
		}
	}
}
