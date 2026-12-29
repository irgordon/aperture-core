<?php
/**
 * Fresh site encoding check.
 *
 * @package ApertureCore
 */

use ApertureCore\WordPress\Database;
use ApertureCore\WordPress\Schema;

defined( 'ABSPATH' ) || exit;

if ( 'cli' !== PHP_SAPI || 'local' !== wp_get_environment_type() ) {
	return;
}

$aperture_db = new Database();
Schema::ensure( $aperture_db );
$aperture_tables = $aperture_db->rows(
	'SELECT TABLE_COLLATION AS collation_name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s,%s,%s,%s,%s,%s,%s,%s)',
	$aperture_db->options,
	$aperture_db->prefix . 'clients',
	$aperture_db->prefix . 'projects',
	$aperture_db->prefix . 'project_members',
	$aperture_db->prefix . 'audit_events',
	$aperture_db->prefix . 'upload_sessions',
	$aperture_db->prefix . 'images',
	$aperture_db->prefix . 'variants'
);
if ( 8 !== count( $aperture_tables ) || 1 !== count( array_unique( array_column( $aperture_tables, 'collation_name' ) ) ) ) {
	throw new RuntimeException( 'Fresh studio tables must match the WordPress options table.' );
}
