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
		add_action( 'parse_request', array( Router::class, 'dispatch' ) );
	}
}
