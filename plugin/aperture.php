<?php
/**
 * Plugin Name:       Aperture Core
 * Description:       Client photography sessions, proofing galleries, and delivery coordination.
 * Version:           0.1.1
 * Requires at least: 7.2
 * Requires PHP:      8.4
 * Author:            Ian Gordon
 * License:           BSD-3-Clause
 * License URI:       https://opensource.org/license/bsd-3-clause
 * Text Domain:       aperture
 *
 * @package Aperture
 */

declare(strict_types=1);

namespace Aperture;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const VERSION = '0.1.1';
const FILE    = __FILE__;

require_once __DIR__ . '/includes/class-database.php';
require_once __DIR__ . '/includes/class-session.php';
require_once __DIR__ . '/includes/class-invitation.php';
require_once __DIR__ . '/includes/class-media.php';
require_once __DIR__ . '/includes/class-asset.php';
require_once __DIR__ . '/includes/class-access.php';
require_once __DIR__ . '/includes/class-router.php';
if ( is_admin() ) {
	require_once __DIR__ . '/includes/class-admin.php';
	require_once __DIR__ . '/includes/class-admin-list.php';
	require_once __DIR__ . '/includes/class-admin-form.php';
	require_once __DIR__ . '/includes/class-admin-booking.php';
	require_once __DIR__ . '/includes/class-admin-invitation.php';
	require_once __DIR__ . '/includes/class-jpeg.php';
	require_once __DIR__ . '/includes/class-admin-cover.php';
	require_once __DIR__ . '/includes/class-settings.php';
}
require_once __DIR__ . '/includes/class-plugin.php';

Plugin::boot();
