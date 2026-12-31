<?php
/**
 * Plugin uninstall handler.
 *
 * Preserves studio records and private photographs by default unless explicit
 * removal is enabled in settings.
 *
 * @package Aperture
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
