<?php
/**
 * Runtime requirements.
 *
 * @package ApertureCore
 */

namespace ApertureCore;

/** Compatibility checks. */
final class Requirements {
	/**
	 * Check the host environment.
	 *
	 * @param string $php_version       PHP runtime version.
	 * @param string $wordpress_version WordPress version.
	 * @param bool   $multisite         Whether this is a network installation.
	 * @return string
	 */
	public static function problem( $php_version, $wordpress_version, $multisite ) {
		if ( $multisite ) {
			return 'multisite';
		}
		if ( version_compare( $php_version, '8.3', '<' ) ) {
			return 'php';
		}
		if ( version_compare( $wordpress_version, '7.2', '<' ) ) {
			return 'wp';
		}
		return '';
	}
}
